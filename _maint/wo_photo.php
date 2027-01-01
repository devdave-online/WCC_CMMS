<?php
/**
 * A work order's checklist photo (2026-10-28).
 *
 *   GET /_maint/wo_photo.php?f=wo_<id>_task_<n>_<time>_<i>.<ext>
 *
 * uploads/checklists denies every HTTP request; this is the only way out: whoever may see work orders (view_work_orders)
 * sees their photos. The name is the server's own and must be one its work order lists - a guessed name of another
 * order, or a file nobody recorded, is not served. Sent as an image with nosniff and a sandbox policy.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_perm('view_work_orders');
require_once __DIR__ . '/../inc/db.php';

const WO_PHOTO_TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

$f = (string)($_GET['f'] ?? '');
if (!preg_match('/^wo_(\d+)_task_\d+_\d+_\d+\.(jpg|jpeg|png|gif|webp)$/', $f, $m)) {
    wcc_user_error(__('wo.photo_missing'), '', 404);
}
$st = get_wcc_db_connection()->prepare('SELECT checklist_data FROM work_orders WHERE wo_id = ? AND deleted_at IS NULL');
$st->execute([(int)$m[1]]);
$listed = (string)$st->fetchColumn();
$path = __DIR__ . '/../uploads/checklists/' . $f;
if ($listed === '' || !str_contains($listed, rawurlencode($f)) || !is_file($path)) {
    wcc_user_error(__('wo.photo_missing'), '', 404);
}
header('Content-Type: ' . WO_PHOTO_TYPES[$m[2]]);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
header('Cache-Control: private, max-age=300');
header('Content-Length: ' . filesize($path));
readfile($path);
exit;
