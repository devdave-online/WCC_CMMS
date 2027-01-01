<?php
/**
 * Companion App — one photo of evidence, to whoever may see what it belongs to (OP-81, David 2026-10-21).
 *
 * GET ?type=ticket|wo&id=N
 *   ticket: view_tickets   wo: view_work_orders   (a paired device's token accepted, as on every guarded endpoint)
 *
 * The photos live under uploads/companion_evidence/, which is closed over HTTP (its .htaccess denies everything):
 * they used to be served to anyone who knew the address. This reads the stored path from ticket_attachments /
 * wo_attachments, resolves it, and sends it only when it really lies inside that folder.
 */
require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';

$type = (string)($_GET['type'] ?? '');
$id = (is_string($_GET['id'] ?? null) && ctype_digit($_GET['id'])) ? (int)$_GET['id'] : 0;
$refuse = static function (int $code, string $message): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
};
if (!in_array($type, ['ticket', 'wo'], true) || $id <= 0) {
    $refuse(422, 'type (ticket or wo) and id required');
}
api_guard_perm($type === 'ticket' ? 'view_tickets' : 'view_work_orders');

$pdo = get_wcc_db_connection();
$st = $pdo->prepare($type === 'ticket' ? 'SELECT file_path FROM ticket_attachments WHERE id = ?' : 'SELECT file_path FROM wo_attachments WHERE id = ?');
$st->execute([$id]);
$rel = $st->fetchColumn();
if (!is_string($rel) || $rel === '') {
    $refuse(404, 'No such photo');
}
$base = realpath(__DIR__ . '/../../uploads/companion_evidence');
$file = realpath(__DIR__ . '/../..' . str_replace('/', DIRECTORY_SEPARATOR, $rel));
if ($base === false || $file === false || !is_file($file) || !str_starts_with($file, $base . DIRECTORY_SEPARATOR)) {
    $refuse(404, 'No such photo');
}
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    $refuse(404, 'No such photo');
}
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . (string)filesize($file));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="' . basename($file) . '"');
readfile($file);
