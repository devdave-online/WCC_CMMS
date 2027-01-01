<?php
/**
 * People & Competence - the photo of a work-instruction step.
 *
 *   GET  /_pcm/doc_image.php?id=N     the photo, to whoever may read its version
 *   POST /_pcm/doc_image.php          add a photo to a draft (authors; multipart: csrf, version_id, photo)
 *                                     -> JSON {"ok":true,"id":N,"url":"..."} or {"ok":false,"error":"..."}
 *
 * uploads/pcm_docs denies every HTTP request; this is the only way out. pcm_doc_can_read() decides (authors
 * and approvers: any version; pcm.people.view: approved ones; anyone else: a version assigned to them). The
 * file must still hash to what was recorded - a signature names that hash. The editor uploads a photo the
 * moment it is picked; a photo no step shows is removed when the draft is saved.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $answer = static function (int $code, array $body): void {
        http_response_code($code);
        echo json_encode($body, JSON_UNESCAPED_UNICODE);
        exit;
    };
    if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {   /* over post_max_size: PHP dropped the body */
        $answer(413, ['ok' => false, 'error' => __('pcm.cred.err_too_big', ['mb' => PCM_DOC_IMAGE_MAX_MB])]);
    }
    if (!wcc_csrf_valid(wcc_csrf_from_request())) { $answer(403, ['ok' => false, 'error' => __('pcm.wi.err_session')]); }
    $r = pcm_doc_image_add($pdo, $self, pcm_perms_of($pdo, $self), (int)($_POST['version_id'] ?? 0), $_FILES['photo'] ?? null);
    if (!$r['ok']) { $answer(422, ['ok' => false, 'error' => (string)$r['error']]); }
    $answer(200, ['ok' => true, 'id' => (int)$r['image_id'], 'url' => '/_pcm/doc_image.php?id=' . (int)$r['image_id']]);
}

$id  = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$img = $id > 0 ? pcm_doc_image_get($pdo, $id) : null;
if ($img === null) {
    wcc_user_error(__('pcm.wi.err_photo_missing'), '', 404);
}
$v = pcm_doc_version($pdo, (int)$img['version_id']);
if ($v === null || !pcm_doc_can_read($pdo, $self, pcm_perms_of($pdo, $self), $v)) {
    require_perm('pcm.docs.author');   /* the standard 403 for someone this version is not assigned to */
}
$path = PCM_DOCS_DIR . '/' . (string)$img['file'];
if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', (string)$img['file']) || !is_file($path)) {
    wcc_user_error(__('pcm.wi.err_photo_missing'), '', 404);
}
if (!hash_equals((string)$img['sha256'], (string)hash_file('sha256', $path))) {
    error_log('[WCC pcm doc_image] photo ' . $id . ': the stored file no longer matches its recorded sha256 - refused');
    wcc_user_error(__('pcm.wi.err_photo_changed'), '', 409);
}
$etag = '"' . $img['sha256'] . '"';
header_remove('Content-Security-Policy');
header_remove('Content-Security-Policy-Report-Only');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'");
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=600');
header('ETag: ' . $etag);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {   /* checked AFTER the scope check: a 304 tells nothing to a reader without access */
    http_response_code(304);
    exit;
}
header('Content-Type: ' . (string)$img['mime']);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $v['code'] . '_' . pcm_doc_number($v) . '_' . $id) . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
readfile($path);
