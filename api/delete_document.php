<?php
/**
 * Delete one equipment or tooling document (DR-07 A16, David 2026-10-21: "owner: each vault"). Nothing could delete a
 * document before; uploading was only possible from an Admin Panel dialog.
 *
 * POST JSON { csrf, entity: equipment | tooling, doc_id }
 *   equipment needs manage_equipment, tooling manage_toolings - the vault's own permission, as the upload asks.
 * The row and its file go; the delete is audited with what the row held. A file outside _doc/ is never touched.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/api_guard.php';
require_once __DIR__ . '/../inc/i18n.php';
api_guard_login();
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../inc/csrf.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => __('api.msg.use_post')]);
    exit;
}
$in = json_decode((string)file_get_contents('php://input'), true);
$in = is_array($in) ? $in : [];
wcc_csrf_require_json(is_string($in['csrf'] ?? null) ? $in['csrf'] : null);

$entity = (string)($in['entity'] ?? '');
$docId = (is_int($in['doc_id'] ?? null) || (is_string($in['doc_id'] ?? null) && ctype_digit($in['doc_id']))) ? (int)$in['doc_id'] : 0;
$tables = ['equipment' => ['equipment_documents', 'equip_id', 'manage_equipment'], 'tooling' => ['tooling_documents', 'tooling_id', 'manage_toolings']];
if (!isset($tables[$entity]) || $docId <= 0) {
    http_response_code(422);
    echo json_encode(['status' => 'error', 'message' => __('eam.docs.bad_request')]);
    exit;
}
[$table, $fk, $perm] = $tables[$entity];
if (!can($perm)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => __('eam.docs.no_permission')]);
    exit;
}

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/audit.php';
$pdo = get_wcc_db_connection();
try {
    $st = $pdo->prepare("SELECT * FROM $table WHERE doc_id = ?");   /* $table: one of the two fixed names above */
    $st->execute([$docId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => __('eam.docs.gone')]);
        exit;
    }
    $pdo->prepare("DELETE FROM $table WHERE doc_id = ?")->execute([$docId]);
    /* the file, only when it really lies under _doc/ */
    $base = realpath(__DIR__ . '/../_doc');
    $file = realpath(__DIR__ . '/../_doc/' . (string)$row['file_path']);
    $fileGone = false;
    if ($base !== false && $file !== false && is_file($file) && str_starts_with($file, $base . DIRECTORY_SEPARATOR)) {
        $fileGone = @unlink($file);
        if (!$fileGone) { error_log('[WCC delete_document] could not remove ' . $file); }
    }
    wcc_audit_log($entity . '_document.delete', $table, (string)$docId, $row, ['file_removed' => $fileGone], 'Document deleted (' . $fk . ' ' . (int)$row[$fk] . ')');
    echo json_encode(['status' => 'success']);
} catch (Throwable $e) {
    error_log('[WCC delete_document] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('eam.docs.failed')]);
}
