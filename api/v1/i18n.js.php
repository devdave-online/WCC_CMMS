<?php
/**
 * Client-side translation dictionary, served as JavaScript.
 *
 * Antigravity moved the dictionary out of the inline page payload (~180 KB) and into this
 * endpoint on 2026-09-07. Two things were wrong with the first version:
 *
 *  1. It required inc/bootstrap.php, which does not exist in this codebase. Every request
 *     fataled, so window.WCC_I18N was never defined and t() fell through to returning the
 *     key itself - which is why the sidebar read "nav.theme_light" instead of "Theme:
 *     Light". The functions it needs live in inc/i18n.php.
 *
 *  2. It sent "Cache-Control: public, max-age=86400" from a URL with no locale in it. One
 *     visitor's language would then be cached and served to everyone behind any shared
 *     cache. The locale is now part of the URL (?l=xx), so the cache key varies with it,
 *     and the response still caches for a day.
 */
require_once __DIR__ . '/../../inc/i18n.php';

/* Two or three letters: Filipino is "fil", and until 2026-12-30 it was refused here, so every text drawn by a script was English.
   Locale from the query string so the cached copy is per-language. Anything unexpected is
   ignored and the session/default locale is used instead - wcc_i18n_boot() validates. */
$requested = (string)($_GET['l'] ?? '');
if ($requested !== '' && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z]{2,4})?$/', $requested)) {
    wcc_i18n_boot($requested);
}

$dict     = wcc_i18n_js_dict();
$fallback = wcc_i18n_js_fallback();

$flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$jsDict = json_encode($dict, $flags);
$jsFall = json_encode($fallback, $flags);

/* If either fails to encode, send a valid empty object rather than a broken script - a
   syntax error here would take down every t() call on the page. */
if ($jsDict === false) { $jsDict = '{}'; error_log('[WCC i18n] dict encode failed: ' . json_last_error_msg()); }
if ($jsFall === false) { $jsFall = '{}'; error_log('[WCC i18n] fallback encode failed: ' . json_last_error_msg()); }

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');

echo 'window.WCC_I18N = ' . $jsDict . ";\n";
echo 'window.WCC_I18N_FALLBACK = ' . $jsFall . ";\n";
echo "if (typeof document !== 'undefined') { document.dispatchEvent(new CustomEvent('wcc-i18n-loaded')); }\n";
