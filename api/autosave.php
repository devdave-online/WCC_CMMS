<?php
/**
 * api/autosave.php - the draft of the work-order completion form (_maint/wo_takeover.php).
 *
 * F021 from the plant's field fork, REBUILT, not copied. The fork's endpoint checked only that someone was
 * signed in, left its CSRF check commented out, stored whatever JSON arrived under a free-text reference, and
 * the page printed that JSON straight into a <script> block. Here:
 *   - api_guard_perm('manage_work_orders'): the page's own permission, plus the per-request session gate
 *     (deactivated account, forced password change, ...) that auth.php applies to pages;
 *   - a CSRF token on every action, reads included (body "csrf" or the X-CSRF-Token header);
 *   - OWNER-SCOPED: the account is always the session's, never a request field, so nobody can read, overwrite
 *     or discard another person's draft - asking for one simply finds none;
 *   - only an OPEN order (Scheduled / In Progress, not deleted) keeps a draft; a Completed, Cancelled or
 *     Missed one is refused with 409, asked again inside the write so a save racing the form's submission
 *     cannot bring a draft back after the order closed;
 *   - the draft is rebuilt field by field (wcc_autosave_normalize) - unknown keys are dropped, every value
 *     is typed - and refused with 413 above 32 KiB, the cap chk_user_drafts_size also enforces;
 *   - the page restores it from an escaped data-* attribute, never from a script block.
 *
 * Request (POST, JSON):  {"action": "save"|"load"|"discard", "wo_id": 123, "draft": {...}, "csrf": "..."}
 * Answers: 200 {status, success, ...}; 400 malformed; 401/403 auth, permission or CSRF; 404 no such order;
 *          405 not POST; 409 order closed; 413 too large; 500 storage failure (logged, not echoed).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('manage_work_orders');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';

const WCC_DRAFT_MAX_BYTES = 32768;    /* the stored draft - the same number as chk_user_drafts_size (migrations/0055) */
const WCC_DRAFT_MAX_BODY  = 98304;    /* the request as sent: the draft plus JSON quoting and the envelope */
const WCC_DRAFT_OPEN      = ['Scheduled', 'In Progress'];
const WCC_DRAFT_STATUSES  = ['Completed', 'In Progress', 'Missed', 'Cancelled'];   /* the form's "final status" options */

/** Answer and stop. Both response shapes this app's scripts read: status/message and success. */
function wcc_autosave_reply(int $code, array $body): never
{
    http_response_code($code);
    $ok = $code >= 200 && $code < 300;
    echo json_encode(['status' => $ok ? 'success' : 'error', 'success' => $ok] + $body, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * The draft as the server keeps it: every field typed, nothing else kept. A draft is a convenience, not a
 * record, so a value of the wrong shape becomes the field's empty value rather than an error - except size,
 * which is refused by the caller (a truncated note would silently lose the end of what was typed).
 *
 * @param array<mixed> $d
 * @return array{action_taken:string,status:string,retro_on:bool,retro_start:string,retro_end:string,used_parts:list<array{id:int,qty:int}>,consume:list<int>,checklist:list<int>,fast_reason:string}
 */
function wcc_autosave_normalize(array $d): array
{
    /* what a datetime-local input holds: 2026-10-12T09:15, seconds optional */
    $stamp = static function ($v): string {
        return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/', $v) === 1) ? $v : '';
    };
    $int = static function ($v, int $min, int $max): ?int {
        if (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,9}$/', $v) === 1)) { return null; }
        $n = (int)$v;
        return ($n >= $min && $n <= $max) ? $n : null;
    };

    $parts = [];
    foreach ((is_array($d['used_parts'] ?? null) ? $d['used_parts'] : []) as $p) {
        if (!is_array($p)) { continue; }
        $id  = $int($p['id'] ?? null, 1, 2147483647);
        $qty = $int($p['qty'] ?? 1, 1, 100000);
        if ($id === null || $qty === null || isset($parts[$id])) { continue; }
        $parts[$id] = ['id' => $id, 'qty' => $qty];
        if (count($parts) >= 200) { break; }
    }
    $consume = [];
    foreach ((is_array($d['consume'] ?? null) ? $d['consume'] : []) as $v) {
        $id = $int($v, 1, 2147483647);
        if ($id !== null) { $consume[$id] = $id; }
        if (count($consume) >= 200) { break; }
    }
    $ticks = [];
    foreach ((is_array($d['checklist'] ?? null) ? $d['checklist'] : []) as $v) {
        $i = $int($v, 0, 999);
        if ($i !== null) { $ticks[$i] = $i; }
    }
    ksort($ticks);

    $status = $d['status'] ?? 'Completed';
    return [
        'action_taken' => is_string($d['action_taken'] ?? null) ? $d['action_taken'] : '',
        'status'       => (is_string($status) && in_array($status, WCC_DRAFT_STATUSES, true)) ? $status : 'Completed',
        'retro_on'     => ($d['retro_on'] ?? false) === true,
        'retro_start'  => $stamp($d['retro_start'] ?? null),
        'retro_end'    => $stamp($d['retro_end'] ?? null),
        'used_parts'   => array_values($parts),
        'consume'      => array_values($consume),
        'checklist'    => array_values($ticks),
        'fast_reason'  => is_string($d['fast_reason'] ?? null) ? mb_substr((string)$d['fast_reason'], 0, 500) : '',
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wcc_autosave_reply(405, ['message' => __('api.autosave.bad_request')]);
}

/* read one byte past the limit, so "too large" is known without trusting Content-Length */
$raw  = (string)file_get_contents('php://input', false, null, 0, WCC_DRAFT_MAX_BODY + 1);
$data = json_decode($raw, true);
wcc_csrf_require_json((is_array($data) && is_string($data['csrf'] ?? null)) ? $data['csrf'] : null);

if (strlen($raw) > WCC_DRAFT_MAX_BODY) {
    wcc_autosave_reply(413, ['message' => __('api.autosave.too_large', ['kb' => (string)intdiv(WCC_DRAFT_MAX_BYTES, 1024)])]);
}
if (!is_array($data)) {
    wcc_autosave_reply(400, ['message' => __('api.autosave.bad_request')]);
}
$action = $data['action'] ?? '';
$woIdIn = $data['wo_id'] ?? null;
$woId   = (is_int($woIdIn) || (is_string($woIdIn) && preg_match('/^\d{1,10}$/', $woIdIn) === 1)) ? (int)$woIdIn : 0;
if (!in_array($action, ['save', 'load', 'discard'], true) || $woId <= 0) {
    wcc_autosave_reply(400, ['message' => __('api.autosave.bad_request')]);
}
/* a draft belongs to an account; a session that carries only a name (legacy) has no account to own one */
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    wcc_autosave_reply(401, ['message' => __('common.unauthorized')]);
}

try {
    $pdo = get_wcc_db_connection();
    $st = $pdo->prepare('SELECT status, deleted_at FROM work_orders WHERE wo_id = ?');
    $st->execute([$woId]);
    $wo = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($wo) || $wo['deleted_at'] !== null) {
        wcc_autosave_reply(404, ['message' => __('wo.not_found')]);
    }

    /* discarding one's own draft is always allowed - it is how a stale one is cleared */
    if ($action === 'discard') {
        $del = $pdo->prepare('DELETE FROM user_drafts WHERE user_id = ? AND wo_id = ?');
        $del->execute([$userId, $woId]);
        wcc_autosave_reply(200, ['deleted' => $del->rowCount()]);
    }

    if (!in_array((string)$wo['status'], WCC_DRAFT_OPEN, true)) {
        wcc_autosave_reply(409, ['message' => __('api.autosave.order_closed')]);
    }

    if ($action === 'load') {
        $ld = $pdo->prepare('SELECT draft_json, updated_at FROM user_drafts WHERE user_id = ? AND wo_id = ?');
        $ld->execute([$userId, $woId]);
        $row = $ld->fetch(PDO::FETCH_ASSOC);
        $draft = is_array($row) ? json_decode((string)$row['draft_json'], true) : null;
        wcc_autosave_reply(200, [
            'draft'    => is_array($draft) ? wcc_autosave_normalize($draft) : null,
            'saved_at' => is_array($row) ? (string)$row['updated_at'] : null,
        ]);
    }

    /* save */
    $draftIn = $data['draft'] ?? null;
    if (!is_array($draftIn)) {
        wcc_autosave_reply(400, ['message' => __('api.autosave.bad_request')]);
    }
    $json = json_encode(wcc_autosave_normalize($draftIn), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        wcc_autosave_reply(400, ['message' => __('api.autosave.bad_request')]);
    }
    if (strlen($json) > WCC_DRAFT_MAX_BYTES) {
        wcc_autosave_reply(413, ['message' => __('api.autosave.too_large', ['kb' => (string)intdiv(WCC_DRAFT_MAX_BYTES, 1024)])]);
    }
    /* the order's state is asked again INSIDE the write: if the form was submitted (and the order closed)
       while this save was in flight, the row is simply not written */
    $up = $pdo->prepare("INSERT INTO user_drafts (user_id, wo_id, draft_json)
                         SELECT ?, w.wo_id, ? FROM work_orders w
                          WHERE w.wo_id = ? AND w.deleted_at IS NULL AND w.status IN ('Scheduled', 'In Progress')
                         ON DUPLICATE KEY UPDATE draft_json = VALUES(draft_json), updated_at = CURRENT_TIMESTAMP");
    $up->execute([$userId, $json, $woId]);
    $chk = $pdo->prepare('SELECT updated_at FROM user_drafts WHERE user_id = ? AND wo_id = ?');
    $chk->execute([$userId, $woId]);
    $savedAt = $chk->fetchColumn();
    if ($savedAt === false) {
        wcc_autosave_reply(409, ['message' => __('api.autosave.order_closed')]);
    }
    wcc_autosave_reply(200, ['saved_at' => (string)$savedAt, 'bytes' => strlen($json)]);
} catch (Throwable $e) {
    error_log('[WCC autosave] wo ' . $woId . ' user ' . $userId . ' ' . $action . ': ' . $e->getMessage());
    wcc_autosave_reply(500, ['message' => __('api.autosave.failed')]);
}
