<?php
/**
 * About / Support modal markup, fetched on demand by openAboutModal() in js/wcc-ui.js.
 *
 * Antigravity added this on 2026-09-07 to lazy-load the modal instead of shipping it in
 * every page. The first version required inc/bootstrap.php, which does not exist here, so
 * every request fataled with an empty-bodied 500 and the modal silently never opened.
 *
 * _about_modal.php defines its own $wcc_support_* variables but calls __()/__e() and
 * wcc_csrf_token(), so those two libraries are what it actually needs. auth.php is
 * included because the modal is only reachable from the application chrome, which is
 * authenticated - it also brings the session that wcc_csrf_token() needs.
 */
require_once __DIR__ . '/../../auth.php';
require_once __DIR__ . '/../../inc/i18n.php';
require_once __DIR__ . '/../../inc/csrf.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');   // carries a CSRF token - never cache it

include __DIR__ . '/../../_about_modal.php';
