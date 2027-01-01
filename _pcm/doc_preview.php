<?php
/**
 * People & Competence - the editor's Preview: an unsaved draft rendered by the same code that renders the
 * saved document (pcm_wi_render), so what an author previews is what readers will see.
 *
 *   POST /_pcm/doc_preview.php   csrf, version_id, title, wi_json, theme (dark|light)  ->  an HTML page
 *
 * The editor posts its form INTO a sandboxed frame (<iframe sandbox="allow-same-origin">: no scripts run in
 * it, and its photo requests still carry the session). So no HTML is ever built in JavaScript, and even an
 * escaping slip in the renderer could not run code here. Authors only, drafts only; nothing is stored.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_documents.php';

wcc_i18n_boot();
header('Cache-Control: no-store');
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$page = static function (int $code, string $body, string $theme = 'dark') use ($e): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="' . $e(wcc_locale()) . '" dir="' . $e(wcc_locale_dir()) . '"' . ($theme === 'light' ? ' class="light-theme"' : '') . '><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>' . __e('pcm.wi.tab_preview') . '</title>'
       . '<link rel="stylesheet" href="' . $e(wcc_asset('/css/global.css')) . '"><link rel="stylesheet" href="' . $e(wcc_asset('/css/pcm-wi.css')) . '">'
       . '</head><body class="pcm-wi-frame' . ($theme === 'light' ? ' light-theme' : '') . '">' . $body . '</body></html>';
    exit;
};
$say = static fn(string $msg): string => '<p class="pcm-wi-frame-msg" role="alert">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { $page(405, $say(__('pcm.wi.preview_failed'))); }
$theme = ($_POST['theme'] ?? '') === 'light' ? 'light' : 'dark';
if (!wcc_csrf_valid(wcc_csrf_from_request())) { $page(403, $say(__('pcm.wi.err_session')), $theme); }

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];
if (!pcm_doc_can_author(pcm_perms_of($pdo, $self))) { $page(403, $say(__('pcm.doc.err_not_author')), $theme); }
$v = pcm_doc_version($pdo, (int)($_POST['version_id'] ?? 0));
if ($v === null || $v['status'] !== 'draft') { $page(422, $say(__('pcm.doc.err_not_draft')), $theme); }
$raw = (string)($_POST['wi_json'] ?? '');
$wi  = strlen($raw) <= 4 * 1024 * 1024 ? pcm_wi_parse($raw) : null;
if ($wi === null) { $page(422, $say(__('pcm.wi.err_invalid')), $theme); }
$meta  = pcm_doc_meta($pdo, $v);
$title = trim((string)($_POST['title'] ?? ''));
if ($title !== '') { $meta['title'] = mb_substr($title, 0, 200); }
$page(200, pcm_wi_render($wi, pcm_doc_images($pdo, (int)$v['version_id']), $meta, 'preview'), $theme);
