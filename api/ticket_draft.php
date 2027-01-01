<?php
/**
 * The draft of the ticket take-over form (_maint/takeover.php, DR-12). The rules are in inc/ticket_draft.php; the work orders' own
 * draft is api/autosave.php, which this follows: the page's permission, a CSRF token on every action, the account from the session.
 *
 * Request (POST, JSON):  {"action": "save"|"discard", "ticket_id": "...", "draft": {...}, "csrf": "..."}
 * Answers: 200 {status, success, saved_at | deleted}; 400 malformed; 401/403 auth, permission or CSRF; 404 no such ticket; 405 not POST;
 *          409 closed or voided; 413 too large; 500 storage failure (logged, not echoed).
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('takeover_tickets');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ticket_draft.php';

const WCC_TICKET_DRAFT_MAX_BODY = 98304;   /* the request as sent: the draft plus JSON quoting and the envelope */

/** Answer and stop, in both shapes this app's scripts read. */
function wcc_ticket_draft_reply(int $code, array $body): never
{
    http_response_code($code);
    $ok = $code === 200;
    echo json_encode(['status' => $ok ? 'success' : 'error', 'success' => $ok] + $body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    wcc_ticket_draft_reply(405, ['message' => __('api.autosave.bad_request')]);
}
$tooLarge = ['message' => __('api.autosave.too_large', ['kb' => (string)intdiv(WCC_TICKET_DRAFT_MAX_BYTES, 1024)])];
$raw = (string)file_get_contents('php://input', false, null, 0, WCC_TICKET_DRAFT_MAX_BODY + 1);
$data = json_decode($raw, true);
if (strlen($raw) > WCC_TICKET_DRAFT_MAX_BODY) { wcc_ticket_draft_reply(413, $tooLarge); }   /* first: cut short it is no JSON, and would read as a missing token */
wcc_csrf_require_json(is_array($data) && is_string($data['csrf'] ?? null) ? $data['csrf'] : null);

$action = is_array($data) ? ($data['action'] ?? '') : '';
$ticketId = is_array($data) && is_string($data['ticket_id'] ?? null) ? trim((string)$data['ticket_id']) : '';
if (!in_array($action, ['save', 'discard'], true) || $ticketId === '' || strlen($ticketId) > 50) {
    wcc_ticket_draft_reply(400, ['message' => __('api.autosave.bad_request')]);
}
$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) { wcc_ticket_draft_reply(401, ['message' => __('common.unauthorized')]); }

try {
    $pdo = get_wcc_db_connection();
    $st = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ? AND deleted_at IS NULL');
    $st->execute([$ticketId]);
    $status = $st->fetchColumn();
    if ($status === false) { wcc_ticket_draft_reply(404, ['message' => __('ticket.not_found')]); }
    if ($action === 'discard') { wcc_ticket_draft_reply(200, ['deleted' => wcc_ticket_draft_drop($pdo, $ticketId, $userId)]); }

    $done = strtoupper(trim((string)$status));
    $closed = ['message' => __($done === 'VOIDED' ? 'ticket.is_voided' : 'ticket.already_closed')];
    if (in_array($done, WCC_TICKET_DRAFT_DONE, true)) { wcc_ticket_draft_reply(409, $closed); }

    $json = is_array($data['draft'] ?? null) ? json_encode(wcc_ticket_draft_normalize($data['draft']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
    if ($json === false) { wcc_ticket_draft_reply(400, ['message' => __('api.autosave.bad_request')]); }
    if (strlen($json) > WCC_TICKET_DRAFT_MAX_BYTES) { wcc_ticket_draft_reply(413, $tooLarge); }
    $at = wcc_ticket_draft_store($pdo, $userId, $ticketId, $json);
    if ($at === null) { wcc_ticket_draft_reply(409, $closed); }
    wcc_ticket_draft_reply(200, ['saved_at' => $at]);
} catch (Throwable $e) {
    error_log('[WCC ticket_draft] ' . $ticketId . ' user ' . $userId . ' ' . $action . ': ' . $e->getMessage());
    wcc_ticket_draft_reply(500, ['message' => __('api.autosave.failed')]);
}
