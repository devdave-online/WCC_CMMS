<?php
/**
 * WCC CMMS — hardened session bootstrap.
 *
 * Every entry point starts its session through here instead of calling
 * session_start() raw. Doing it in code rather than php.ini means the hardening
 * ships with the app: a deploy to another host (or a XAMPP reinstall) can't
 * silently lose it.
 *
 * Idempotent — safe to include from a page that already started a session.
 */

/* The Content-Security-Policy and this response's nonce (inc/csp.php). Here because this file is
   the first include of nearly every entry point, so the header is sent before any output. */
require_once __DIR__ . '/csp.php';
wcc_csp_send();

if (session_status() === PHP_SESSION_NONE) {

    // Reject a session ID the server never issued. Without this an attacker can
    // plant a known ID in the victim's browser and inherit the session once they
    // log in (session fixation).
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    /* OP-99 K: a session file lives as long as the longest idle lockout allowed (1440 minutes, rbac.php). PHP's cleaner may
       delete it after 24 minutes by default, and a lockout that finds no session cannot tell whose it was. */
    @ini_set('session.gc_maxlifetime', '86400');

    // HTTPS is optional here on purpose: the shop-floor intranet has no TLS, and
    // a hard Secure flag would break login there. On a TLS host it turns itself on.
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
          || (($_SERVER['SERVER_PORT'] ?? null) == 443)
          || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $https,   // only when the request actually is TLS
        'httponly' => true,     // no JS can read the cookie -> XSS can't steal the session
        'samesite' => 'Lax',    // blocks cross-site POST CSRF while keeping normal links working
    ]);

    session_start();
}

// Idle lockout (global minutes from login). Visual timer in timer.js is the UX;
// this is the server-side backstop so APIs die too once the session is stale.
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
    $wccMins = (int)($_SESSION['session_minutes'] ?? 0);
    if ($wccMins >= 1) {
        $wccLast = (int)($_SESSION['last_activity'] ?? time());
        if (time() - $wccLast > $wccMins * 60) {
            $wccLockedOut = (int)$_SESSION['user_id'];
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            /* OP-99 K: "Always ask after a lockout" (inc/lite2fa_gate.php). Never stops the request: this runs on every entry point. */
            try {
                require_once __DIR__ . '/lite2fa_gate.php';
                wcc_mfa_note_lockout(get_wcc_db_connection(), $wccLockedOut);
            } catch (Throwable $e) {
                error_log('[WCC mfa] a lockout was not noted: ' . $e->getMessage());
            }
        } else {
            $_SESSION['last_activity'] = time();
        }
    }
}

require_once __DIR__ . '/landing.php';

/**
 * Same-site return path after login. Rejects protocol-relative and off-site URLs. Anything it rejects - or nothing at
 * all - goes to the person's landing page once they are signed in (OP-68, inc/landing.php), else to the Tickets page.
 */
function wcc_safe_login_next(?string $raw): string
{
    return wcc_login_next_named($raw)
        ?? ((isset($_SESSION) && !empty($_SESSION['user_id']) && is_array($_SESSION['permissions'] ?? null)) ? wcc_landing_page() : '/hub.php');
}

/**
 * The page a request NAMED for after sign-in, when it is one that may be returned to; null when it named none (OP-68).
 * The bare site address "/" names no page: a sign-in started there lands on the person's own landing page.
 *
 * What it returns is either null or the input after it passed every check below: a leading "/", not "//", none of
 * ":\\\r\n\t", only [A-Za-z0-9/_.?=&-%], and a page on the allow-list. No quote, angle bracket or line break can pass,
 * so it is safe in a Location header and in a JSON-encoded script value. The 2026-10-21 taint run flagged login.php:53
 * and lite_2fa_setup.php:474 once OP-68 made this function return the checked input instead of a literal.
 *
 * @psalm-taint-escape header
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function wcc_login_next_named(?string $raw): ?string
{
    $fallback = null;
    $raw = trim((string)$raw);
    if ($raw === '' || $raw[0] !== '/' || str_starts_with($raw, '//')) {
        return $fallback;
    }
    if (strpbrk($raw, ":\\\r\n\t") !== false) {
        return $fallback;
    }
    if (!preg_match('#^/[A-Za-z0-9/_.?=&\-%]*$#', $raw)) {
        return $fallback;
    }
    $path = parse_url($raw, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return $fallback;
    }
    $exact = [
        '/hub.php', '/index.php', '/dashboard.php', '/register.php', '/my_profile.php',
        '/docs.php', '/ppr_docs.php', '/ppcl_docs.php', '/master_schedule.php', '/history.php',
        '/statistics.php', '/quick_resolve.php', '/takeover.php',
    ];
    if (in_array($path, $exact, true)) {
        return $raw;
    }
    foreach (['/ppr-studio', '/ppcl-studio', '/_ppr', '/_ppcl', '/dtms', '/_maint', '/_eam', '/_logi', '/_mgmt', '/_pcm', '/_prod', '/_rpt', '/_trck'] as $prefix) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return $raw;
        }
    }
    return $fallback;
}
