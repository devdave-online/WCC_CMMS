<?php
/**
 * People & Competence - one credential's evidence file, to the people allowed to see it.
 *
 *   /_pcm/evidence.php?id=N         shown in the browser
 *   /_pcm/evidence.php?id=N&dl=1    saved as a file
 *
 * uploads/pcm_evidence denies every HTTP request, so this is the only way out of it. Whose record it is
 * decides who may read it (pcm_cred_can_view: the holder, or pcm.certs.approve / pcm.people.view /
 * manage_users). The stored name must be the random one the upload wrote, and the content must still hash
 * to what was recorded - a file changed on disk is refused, not served. A read by anyone other than the
 * holder is written to the audit log.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
$id   = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$c    = $id > 0 ? pcm_cred_get($pdo, $id) : null;
if ($c === null) {
    wcc_user_error(__('pcm.cred.err_not_found'), '', 404);
}
if (!pcm_cred_can_view($self, pcm_perms_of($pdo, $self), $c)) {
    require_perm('pcm.people.view');   /* the standard 403 for this user, who holds none of the viewer permissions */
}
$file = (string)($c['evidence_file'] ?? '');
if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|webp)$/', $file) || !is_file(PCM_EVIDENCE_DIR . '/' . $file)) {
    wcc_user_error(__('pcm.cred.err_no_evidence'), '', 404);
}
$path = PCM_EVIDENCE_DIR . '/' . $file;
if (!hash_equals((string)$c['evidence_sha256'], (string)hash_file('sha256', $path))) {
    error_log('[WCC pcm evidence] credential ' . $id . ': the stored file no longer matches its recorded sha256 - refused');
    wcc_user_error(__('pcm.cred.err_evidence_changed'), '', 409);
}
if ((int)$c['user_id'] !== $self) {
    pcm_audit($pdo, $self, 'pcm.cred.evidence_view', 'pcm_credentials', (string)$id, null, ['sha256' => $c['evidence_sha256']]);
}

$mime = array_search(pathinfo($file, PATHINFO_EXTENSION), PCM_EVIDENCE_TYPES, true) ?: 'application/octet-stream';
$name = (string)($c['evidence_name'] ?: ('evidence.' . pathinfo($file, PATHINFO_EXTENSION)));
$ascii = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name) ?: 'evidence';

/* a document, not a page: none of the application's policy applies, and nothing in it may run */
header_remove('Content-Security-Policy');
header_remove('Content-Security-Policy-Report-Only');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'");
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
readfile($path);
