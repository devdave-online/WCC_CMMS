<?php
/**
 * WCC — the Content-Security-Policy, and the per-response nonce everything else hangs off.
 *
 * WCC_CN is minted once per request: 16 random bytes as hex (valid in a CSP nonce, and safe
 * unescaped in an HTML attribute, a PHP string and a JS string alike, which is what the markup
 * conversion needs). It goes on:
 *   - every inline <script> and <style> the server writes          nonce="<?= WCC_CN ?>"
 *   - js/wcc-csp.js, the first script in <head>, which reads it back as WCC.cn
 *   - every element that carries data-css or data-on-*            data-cn="<?= WCC_CN ?>"
 * so behaviour and styles are honoured only on markup the server wrote for THIS response.
 *
 * TWO PHASES, deliberately (release plan B3):
 *   transition  .htaccess keeps enforcing the old policy ('unsafe-inline') and this file adds
 *               the STRICT policy as Content-Security-Policy-Report-Only, so every page load
 *               - tests, walkthroughs, David's own use - reports what the strict policy would
 *               block, without blocking it. Nothing can break while the conversion is measured.
 *   strict      WCC_CSP_STRICT is true: this file sends the strict policy as the enforcing
 *               header, and .htaccess sets its own only where PHP did not (static files).
 * The flip happens only when the inline inventory is zero and report-only has been silent on
 * every page for every role.
 */

/* A FRAGMENT - markup a page fetches and inserts - must carry the nonce of the page it lands in,
   or js/wcc-csp.js ignores every handler and style in it and nothing says so. The runtime sends the
   page's nonce on its own same-origin fetch/XHR as X-WCC-CN, and it is adopted here. Only there:
   a navigation or a form post cannot carry a custom header, another site cannot send one without a
   CORS grant (none of WCC's CORS endpoints allows this header), and when the browser says what kind
   of request this is (Sec-Fetch-*), it must be a same-origin script request. */
if (!defined('WCC_CN')) {
    $__wcc_page_cn = $_SERVER['HTTP_X_WCC_CN'] ?? '';
    $__wcc_from_page = is_string($__wcc_page_cn) && preg_match('/^[0-9a-f]{32}$/', $__wcc_page_cn) === 1
        && in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'empty', ['empty'], true)
        && in_array($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin', ['same-origin'], true);
    define('WCC_CN', $__wcc_from_page ? $__wcc_page_cn : bin2hex(random_bytes(16)));
    unset($__wcc_page_cn, $__wcc_from_page);
}
/* The same value as a variable, because a constant cannot be interpolated: markup built inside a
   double-quoted string or a heredoc writes data-cn="{$GLOBALS['WCC_CN']}". */
$GLOBALS['WCC_CN'] = WCC_CN;
if (!defined('WCC_CSP_STRICT')) {
    define('WCC_CSP_STRICT', true);   /* flipped 2026-09-28: inventory 0, collector 0 on every page x role */
}

if (!function_exists('wcc_csp_nonce')) {

function wcc_csp_nonce(): string
{
    return WCC_CN;
}

/** The policy text. Strict: nonces only, no 'unsafe-inline' for scripts or styles. */
function wcc_csp_policy(bool $strict): string
{
    $n = "'nonce-" . WCC_CN . "'";
    $script = $strict ? "script-src 'self' $n" : "script-src 'self' 'unsafe-inline'";
    $style  = $strict ? "style-src 'self' $n"  : "style-src 'self' 'unsafe-inline'";
    return "default-src 'self'; $script; $style; img-src 'self' data: blob:; font-src 'self' data:; "
         . "connect-src 'self'; frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'";
}

/**
 * Send the header(s) for this response. Idempotent; a no-op on the CLI and once output started.
 *
 * The report destination is added only when the development collector exists. It is excluded
 * from the release package (release_manifest.php FORBIDDEN), so a shipped install never points
 * browsers at an endpoint that is not there.
 */
function wcc_csp_send(): void
{
    static $sent = false;
    if ($sent || PHP_SAPI === 'cli' || headers_sent()) { return; }
    $sent = true;

    /* No report-uri. Browsers send one POST per violation, and before the conversion a single page
       produced 723 of them - enough to keep a page "loading" for the test suite and to fill the
       collector in a hundred page views. js/wcc-csp.js collects them in the page instead, de-dups
       them, and sends one beacon when the page is left (only while the collector exists). */
    /* WCC_CSP_STRICT is a deployment switch: a constant by design, so its branch is "always" one way */
    // @phpstan-ignore-next-line
    if (WCC_CSP_STRICT) {
        header('Content-Security-Policy: ' . wcc_csp_policy(true));
    } else {
        header('Content-Security-Policy-Report-Only: ' . wcc_csp_policy(true));
    }
}

/**
 * A DOCUMENT - a report rendered to be read or printed, not an application page - gets its own policy
 * in place of the app's, report-only included: styles inline (a report is one self-contained file that
 * also has to survive "Save as"), scripts only by this response's nonce, no forms, no base. Call it
 * before any output, from the endpoint that serves the document (api/report.php).
 */
function wcc_csp_document(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) { return; }
    header_remove('Content-Security-Policy-Report-Only');
    header("Content-Security-Policy: default-src 'self'; script-src 'nonce-" . WCC_CN . "'; style-src 'self' 'unsafe-inline'; "
         . "font-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
}

/**
 * A VALUE as a string literal inside handler code in an HTML attribute: the argument of a call in a data-on-* value.
 * The counterpart of the translation helper __jsa. JSON with every HEX flag (no ' " < > & left), then HTML. Not
 * addslashes(htmlspecialchars()): htmlspecialchars turns ' into &#039; first, addslashes then has nothing to escape, and
 * the browser decodes &#039; back into a ' that closes the string - a button did nothing for "O'Brien" (2026-10-21).
 * Not addslashes() alone either: it leaves a raw " that ends the attribute.
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function wcc_jsa($value): string
{
    return htmlspecialchars((string)json_encode((string)$value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
}

/**
 * A VALUE as a string literal inside an inline <script>: the counterpart of the translation helper __js. The HEX flags
 * leave no < > & ' " inside it, so neither </script> nor a quote can end the literal; a broken byte becomes U+FFFD
 * instead of an empty result. For handler code in an attribute use wcc_jsa().
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function wcc_js(string $value): string
{
    return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Is the development violation collector present? (It never ships - release_manifest FORBIDDEN.) */
function wcc_csp_collecting(): bool
{
    return is_file(dirname(__DIR__) . '/api/csp_report.php');
}

/** The runtime's script tag, the same everywhere a page prints its own <head>. */
function wcc_csp_script_tag(): string
{
    $src = function_exists('wcc_asset') ? wcc_asset('/js/wcc-csp.js') : '/js/wcc-csp.js';
    return '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '"'
         . (wcc_csp_collecting() ? ' data-collect="/api/csp_report.php"' : '') . '></script>';
}

}

/* Any response that loads this file prints markup carrying WCC_CN, so it sends the policy that
   names that nonce - including the ones that never reach inc/session.php (the error page, the
   demo-mode page, a fragment). Idempotent, and a no-op on the CLI or once output has started. */
wcc_csp_send();
