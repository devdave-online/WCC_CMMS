<?php
/**
 * WCC CMMS — Shared <head> partial
 *
 * Usage at the very top of a page's HTML output (after PHP logic):
 *   $page_title = 'Active Tickets';          // required (falls back to WCC CMMS)
 *   $body_class = 'some-page';               // optional
 *   require_once $_SERVER['DOCUMENT_ROOT'] . '/inc/head.php';
 *   ... page content ...
 *
 * Emits: doctype, <html>, full <head> (charset → viewport → title → theme
 * anti-flash → stylesheet → deferred shared JS) and the opening <body> tag.
 * Defines WCC_HEAD so nav.php skips its fallback shell emission.
 */
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/i18n.php';
/* The policy header and WCC_CN. Usually already sent by inc/session.php; repeated here for the
   pages that print a head without starting a session. Idempotent. */
require_once __DIR__ . '/csp.php';
wcc_csp_send();
if (session_status() === PHP_SESSION_ACTIVE) {
    wcc_i18n_boot();
} else {
    wcc_i18n_boot('en');
}
// CSRF token for session-cookie fetch/forms (safe no-op if session not started yet).
if (session_status() === PHP_SESSION_ACTIVE || session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/csrf.php';
}
if (!defined('WCC_HEAD')) {
    define('WCC_HEAD', 1);
}
$__wcc_lang = wcc_locale();
$__wcc_dir  = wcc_locale_dir();

// Markdown Sideloading for Headless Agents
if ((isset($_GET['format']) && $_GET['format'] === 'markdown') || 
    (isset($_SERVER['HTTP_ACCEPT']) && strpos((string)$_SERVER['HTTP_ACCEPT'], 'text/markdown') !== false)) {
    
    if (!function_exists('wcc_markdown_sideload_ob')) {
        function wcc_markdown_sideload_ob($buffer) {
            // Remove scripts and styles
            $buffer = preg_replace('#<script(.*?)>(.*?)</script>#is', '', $buffer);
            $buffer = preg_replace('#<style(.*?)>(.*?)</style>#is', '', $buffer);
            
            // Remove navigation
            $buffer = preg_replace('#<nav(.*?)>(.*?)</nav>#is', '', $buffer);
            $buffer = preg_replace('#<div class="sidebar(.*?)>(.*?)</div>#is', '', $buffer);
            
            // Convert headers
            $buffer = preg_replace('#<h1.*?>(.*?)</h1>#i', "\n# $1\n", $buffer);
            $buffer = preg_replace('#<h2.*?>(.*?)</h2>#i', "\n## $1\n", $buffer);
            $buffer = preg_replace('#<h3.*?>(.*?)</h3>#i', "\n### $1\n", $buffer);
            
            // Convert lists
            $buffer = preg_replace('#<li.*?>(.*?)</li>#i', "- $1\n", $buffer);
            
            // Convert formatting
            $buffer = preg_replace('#<strong.*?>(.*?)</strong>#i', "**$1**", $buffer);
            $buffer = preg_replace('#<b\b.*?>(.*?)</b>#i', "**$1**", $buffer);
            
            // Convert block elements to newlines
            $buffer = preg_replace('#</p>#i', "\n\n", $buffer);
            $buffer = preg_replace('#<br\s*/?>#i', "\n", $buffer);
            $buffer = preg_replace('#</div>#i', "\n", $buffer);
            
            // Strip remaining tags
            $buffer = strip_tags($buffer);
            
            // Clean up entities and whitespace
            $buffer = html_entity_decode($buffer, ENT_QUOTES, 'UTF-8');
            $buffer = preg_replace("/^[ \t]+/m", "", $buffer); // Trim leading spaces on each line
            $buffer = preg_replace("/\n{3,}/", "\n\n", $buffer);
            
            header('Content-Type: text/markdown; charset=utf-8');
            return trim($buffer);
        }
    }
    ob_start('wcc_markdown_sideload_ob');
}

?><!DOCTYPE html>
<html lang="<?= htmlspecialchars($__wcc_lang, ENT_QUOTES, 'UTF-8') ?>" dir="<?= htmlspecialchars($__wcc_dir, ENT_QUOTES, 'UTF-8') ?>">
<head>
<meta charset="UTF-8">
<?php /* FIRST script, synchronous: it snapshots the browser's own globals before any page script
         defines one, and installs the data-css / data-on-* runtime before the body is parsed. */ ?>
<?= wcc_csp_script_tag() ?>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars(($page_title ?? '') !== '' ? $page_title . ' — WCC' : 'WCC CMMS') ?></title>
<meta name="description" content="<?= htmlspecialchars($page_description ?? 'WCC CMMS - Maintenance & Asset Management System', ENT_QUOTES, 'UTF-8') ?>">
<?php if (function_exists('wcc_csrf_token') && session_status() === PHP_SESSION_ACTIVE): ?>
<meta name="csrf-token" content="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
<script nonce="<?= WCC_CN ?>">window.WCC_CSRF = <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php endif; ?>
<script nonce="<?= WCC_CN ?>">window.WCC_LOCALE=<?=json_encode($__wcc_lang,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>
<?php /* the dictionary is cached for a day, so its URL changes when the pack changes - new
         translations are seen at once, without anyone remembering to bump WCC_UI_VERSION */ ?>
<script src="<?= htmlspecialchars(wcc_i18n_js_url($__wcc_lang), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= wcc_asset('/js/wcc-i18n.js') ?>" defer></script>
<link rel="icon" type="image/png" href="/img/wcc-orb.png">
<link rel="apple-touch-icon" href="/img/wcc-orb.png">
<script nonce="<?= WCC_CN ?>">!function(){try{if("light"===localStorage.getItem("wcc-theme"))document.documentElement.classList.add("light-theme");if(window.innerWidth>768){var e="open"===localStorage.getItem("sidebarState")?"240px":"60px",t=document.createElement("style");t.nonce=window.WCC&&WCC.cn||"";t.textContent="body { margin-left: "+e+" !important; transition: none !important; }",document.head.appendChild(t),window.__sidebarSnapStyle=t}}catch(e){}}();</script>
<link rel="preload" href="<?= wcc_asset('/css/global.css') ?>" as="style">
<link rel="stylesheet" href="<?= wcc_asset('/css/global.css') ?>">
<?php if (!empty($extra_css) && is_array($extra_css)): foreach ($extra_css as $__href):
    $__href = trim((string)$__href);
    if ($__href === '') continue; ?>
<link rel="stylesheet" href="<?= htmlspecialchars($__href, ENT_QUOTES, 'UTF-8') ?>">
<?php endforeach; endif; ?>
<?php if (!empty($extra_head) && is_string($extra_head)) echo $extra_head; ?>
<script src="<?= wcc_asset('/js/wcc-ui.js') ?>" defer></script>
<script src="<?= wcc_asset('/js/modals.js') ?>" defer></script>
<script src="<?= wcc_asset('/js/xmb-wave.js') ?>" defer></script>
</head>
<body<?= isset($body_class) && $body_class !== '' ? ' class="' . htmlspecialchars($body_class) . '"' : '' ?>>
<script nonce="<?= WCC_CN ?>">document.documentElement.classList.contains("light-theme")&&document.body.classList.add("light-theme");</script>
