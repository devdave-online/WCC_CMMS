<?php
/**
 * Companion App — photo evidence upload (multipart).
 *
 * POST multipart:
 *   parent_type = TICKET | WO
 *   parent_id   = ticket_id or wo_id
 *   caption     = optional
 *   file        = image binary (JPEG / PNG / WebP / GIF, at most 12 MB)
 *
 * Stores the file under uploads/companion_evidence/{type}/{id}/ and records it in ticket_attachments or
 * wo_attachments. Answers the url to fetch it back: /api/companion/evidence_file.php?type=...&id=...
 *
 * OP-81 (David, 2026-10-21: "lock as the web proposed"). This endpoint loaded the API guard and never called it, so
 * any signed-in session - even one still owing its picture passcode or a password change - could upload; it had no
 * CSRF check; it ran CREATE / ALTER TABLE on every request; it sent the database's error text back; its audit call
 * went to a function that does not exist; and the stored photos could be fetched by anyone who knew the address.
 * Now: the guard (session gate included, a paired device's token accepted) and the permission of the parent -
 * view_tickets for a ticket, as a comment needs, manage_work_orders for a work order; the JSON CSRF check (a header-
 * authenticated app is exempt, as everywhere); the tables come from the schema; a plain error; an audit row; and the
 * photo folder is closed over HTTP - evidence_file.php serves a photo to whoever may see its ticket or work order.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';
require_once __DIR__ . '/../../inc/csrf.php';
require_once __DIR__ . '/../../inc/audit.php';
require_once __DIR__ . '/../../inc/client_actions.php';   /* X-09: a queued photo is stored once, with when it was taken */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}
api_guard_login();
wcc_csrf_require_json(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null);
$pdo = get_wcc_db_connection();

$parent_type = strtoupper(trim((string)($_POST['parent_type'] ?? '')));
$parent_id = trim((string)($_POST['parent_id'] ?? ''));
$caption = mb_substr(trim((string)($_POST['caption'] ?? '')), 0, 500);
$user_id = (int)($_SESSION['user_id'] ?? 0);

$fail = static function (int $code, string $message): never {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
};
if ($parent_type === '' || $parent_id === '') {
    $fail(422, 'parent_type and parent_id required');
}
if (!in_array($parent_type, ['TICKET', 'WO'], true)) {
    $fail(422, 'parent_type must be TICKET or WO');
}
/* the permission of the thing the photo belongs to */
api_guard_perm($parent_type === 'TICKET' ? 'view_tickets' : 'manage_work_orders');

if (!isset($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
    $fail(422, 'file required');
}
$f = $_FILES['file'];
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $fail(422, 'Upload error code ' . (int)($f['error'] ?? -1));
}
if (($f['size'] ?? 0) > 12 * 1024 * 1024) {
    $fail(413, 'File too large (max 12MB)');
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($f['tmp_name']) ?: '';
$allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
if (!isset($allowed[$mime])) {
    $fail(415, 'Only JPEG/PNG/WebP/GIF allowed');
}
$ext = $allowed[$mime];

/* the parent must exist before anything is written */
if ($parent_type === 'TICKET') {
    $chk = $pdo->prepare("SELECT status, CONCAT(report_date, ' ', IFNULL(report_time, '00:00:00')) AS reported FROM active_tickets WHERE ticket_id = ? LIMIT 1");
    $chk->execute([$parent_id]);
    $parent = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$parent) {
        $fail(404, 'Ticket not found for attachment');
    }
} else {
    if (!ctype_digit($parent_id) || (int)$parent_id <= 0) {
        $fail(422, 'Invalid wo_id');
    }
    $chk = $pdo->prepare('SELECT status, NULL AS reported FROM work_orders WHERE wo_id = ? LIMIT 1');
    $chk->execute([(int)$parent_id]);
    $parent = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$parent) {
        $fail(404, 'Work order not found for attachment');
    }
}

/* X-09: a photo the phone queued is taken once - a resend gets the first answer back and stores nothing again (a
   random file name used to store every resend as a new photo). It keeps when it was taken, and a photo arriving after
   the ticket or work order was closed, completed or voided is kept and marked, never refused (David 2026-10-22). */
$ca = wcc_client_action_start($pdo, 'photo', $user_id, $parent['reported'] !== null ? (string)$parent['reported'] : null);
$afterState = wcc_client_action_after_state((string)$parent['status']);

$safeParent = preg_replace('/[^A-Za-z0-9._-]/', '_', $parent_id);
/* The character class above keeps dots, so "." and ".." survive it and would climb out of
   the per-entity folder. Found 2026-09-12 by taint analysis (Psalm). A segment must be a
   NAME, so anything that is not one is replaced rather than sanitised in place. */
if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', (string)$safeParent)
    || str_contains((string)$safeParent, '..')) {
    $safeParent = 'unfiled';
}
$relDir = 'uploads/companion_evidence/' . strtolower($parent_type) . '/' . $safeParent;
$root = realpath(__DIR__ . '/../../');
if ($root === false) {
    $fail(500, 'The photo could not be stored.');
}
$absDir = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
$evidenceBase = $root . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'companion_evidence';
/* the folder serves nothing before anything is written into it (2026-10-29): on a new site it did not exist, and the
   mkdir below made it without the deny-all .htaccess this box has by hand - every phone photo would have been served
   straight from the web root */
require_once $root . '/inc/private_dir.php';
if (!wcc_private_dir_ready($evidenceBase, 'Companion photos: NOTHING here is served - /api/companion/evidence_file.php reads them for whoever may see the ticket or work order.')) {
    error_log('[WCC evidence_upload] uploads/companion_evidence could not be made safe: nothing stored');
    $fail(500, 'The photo could not be stored.');
}
if (!is_dir($absDir) && !mkdir($absDir, 0775, true) && !is_dir($absDir)) {
    error_log('[WCC evidence_upload] could not create ' . $absDir);
    $fail(500, 'The photo could not be stored.');
}
/* Containment, checked on the RESOLVED path rather than on the string that built it. */
$realDir  = realpath($absDir);
$realBase = realpath($evidenceBase);
if ($realDir === false || $realBase === false
    || ($realDir !== $realBase && !str_starts_with($realDir, $realBase . DIRECTORY_SEPARATOR))) {
    $fail(500, 'The photo could not be stored.');
}

$basename = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
$absPath = $absDir . DIRECTORY_SEPARATOR . $basename;
if (!move_uploaded_file($f['tmp_name'], $absPath)) {
    error_log('[WCC evidence_upload] move_uploaded_file failed for ' . $absPath);
    $fail(500, 'The photo could not be stored.');
}
$storedPath = '/' . $relDir . '/' . $basename;   /* where it lies; never served directly (OP-81) */

try {
    if ($parent_type === 'TICKET') {
        $pdo->prepare('INSERT INTO ticket_attachments (ticket_id, file_name, file_path, caption, uploaded_by, made_at, client_action_id, after_state) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$parent_id, $basename, $storedPath, $caption !== '' ? $caption : null, $user_id ?: null, $ca['made_at'] ?? null, $ca['id'] ?? null, $afterState]);
    } else {
        $pdo->prepare('INSERT INTO wo_attachments (wo_id, file_name, file_path, caption, uploaded_by, made_at, client_action_id, after_state) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(string)(int)$parent_id, $basename, $storedPath, $caption !== '' ? $caption : null, $user_id ?: null, $ca['made_at'] ?? null, $ca['id'] ?? null, $afterState]);
    }
    $dbId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    @unlink($absPath);
    error_log('[WCC evidence_upload] insert failed: ' . $e->getMessage());
    $fail(500, 'The photo could not be stored.');
}

$table = $parent_type === 'TICKET' ? 'ticket_attachments' : 'wo_attachments';
wcc_client_action_link($pdo, $ca, $parent_type === 'TICKET' ? 'ticket' : 'work_order', $parent_id, $afterState);
wcc_audit_log('evidence.upload', $table, (string)$dbId, null,
    ['parent_type' => $parent_type, 'parent_id' => $parent_id, 'file' => $basename, 'caption' => $caption !== '' ? $caption : null],
    'Companion app photo');

$url = '/api/companion/evidence_file.php?type=' . strtolower($parent_type) . '&id=' . $dbId;
echo json_encode([
    'status'  => 'success',
    'message' => 'Evidence stored',
    'url'     => $url,
    'path'    => $url,
    'db_id'   => $dbId,
    'after_state' => $afterState,   /* X-09: 'closed' / 'voided' / 'completed' when it came after; null otherwise */
]);
