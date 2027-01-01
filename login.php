<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
// login.php - Global Authentication Gate
require_once __DIR__ . '/inc/session.php'; // hardened session bootstrap

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/ratelimit.php';
require_once __DIR__ . '/inc/csrf.php';   /* the sign-in form's token - login CSRF, below */
require_once __DIR__ . '/inc/install.php';
$pdo = wcc_entry_connection();

$error = "";
$message = "";

// Brute-force throttle: 10 failed attempts per address per 15 minutes - WCC_SIGNIN_MAX_TRIES /
// WCC_SIGNIN_WINDOW in inc/signin.php, one counter shared by every sign-in surface.

/* Not set up yet? A login form cannot succeed against a database with no accounts, so route to
   the wizard. The decision is app_settings.installed (0 = wizard, 1 = application); an install
   made before that toggle existed is judged by whether it has an administrator, so upgrading
   never drops anyone into setup. */
require_once __DIR__ . '/inc/install.php';
if (!wcc_install_completed($pdo)) {
    header('Location: /install/');
    exit;
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    header("Location: /login.php");
    exit;
}

/* OP-58 (2026-10-15): an address the request NAMES - ?next= on the link, or the form's own next - always wins, even
   when it is /hub.php. Only a sign-in that names none may be offered the page remembered at a session timeout (the
   script under the form), so the form's hidden next stays EMPTY in that case: that is how the script tells "nothing
   asked for" from "the hub asked for". It used to treat both as the hub and replace them. A non-string next (next[]=)
   is no address; it used to reach wcc_safe_login_next() as an array and end the request with a TypeError. */
$wcc_next_raw   = $_POST['next'] ?? ($_GET['next'] ?? null);
$wcc_next_named = is_string($wcc_next_raw) && trim($wcc_next_raw) !== '';
/* OP-68: nothing named = '' here, and the sign-in picks the person's landing page once their permissions are known */
$wcc_login_next = $wcc_next_named ? wcc_safe_login_next($wcc_next_raw) : '';

if (empty($_GET['logout']) && empty($_GET['expired']) && !empty($_SESSION['user_id']) && ctype_digit((string)$_SESSION['user_id'])) {
    header('Location: ' . ($wcc_login_next !== '' ? $wcc_login_next : wcc_landing_page()), true, 302);
    exit;
}

if (isset($_GET['expired'])) {
    /* OP-99 K: where timer.js sends a locked-out page; a session already past the server's own idle check was noted in inc/session.php */
    if (!empty($_SESSION['user_id'])) {
        require_once __DIR__ . '/inc/lite2fa_gate.php';
        wcc_mfa_note_lockout($pdo, (int)$_SESSION['user_id']);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    require_once __DIR__ . '/inc/i18n.php';
    wcc_i18n_boot('en');
    $message = __('login.session_expired');
    echo '<script nonce="' . WCC_CN . '">try{localStorage.removeItem("sessionExpiry");localStorage.removeItem("ppr_session_token");localStorage.removeItem("ppr_session_user");sessionStorage.removeItem("ppr_session_token");sessionStorage.removeItem("ppr_session_user");}catch(e){}</script>';
}

// Use the centralized connection (inc/db.php already loaded above)
try {
    /* The auto-seed that used to live here created `admin` / `password` whenever the users table
       was empty - a credential anybody could look up, recreated on every wiped or freshly imported
       database. First-run setup replaces it: /install/ asks for a username and a password of the
       operator's choosing, and this page redirects there while app_settings.installed is 0.
       Removed 2026-09-19. */

    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['username']) && isset($_POST['password'])) {
        $username = trim((string)$_POST['username']);
        $password = (string)$_POST['password'];

        /* The throttle (10 failures per address per 15 minutes, checked BEFORE the password), the
           lookup by username or badge, the check and the session set-up live in inc/signin.php since
           2026-10-12 - shared with the PPR/PPCL logins and every Basic-auth surface, which had
           password checks with no throttle and sessions with no new id. */
        /* LOGIN CSRF (ZAP active scan, 2026-10-15): a page on another site could post this form and sign a
           visitor's browser into the ATTACKER's account. A request the browser marks as cross-site - Sec-Fetch-Site
           other than same-origin, or an Origin that is not this site - must carry this form's token. A same-origin
           sign-in (even from a page left open overnight, whose token may have expired) and a client that sends
           neither header (scripts, the test harness) are unchanged. */
        $fetchSite = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        $origin    = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $self      = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . (string)($_SERVER['HTTP_HOST'] ?? '');
        $crossSite = ($fetchSite !== '' && !in_array($fetchSite, ['same-origin', 'none'], true))
                  || ($origin !== '' && strcasecmp($origin, $self) !== 0);
        if ($crossSite && !wcc_csrf_valid(isset($_POST['csrf']) ? (string)$_POST['csrf'] : null)) {
            $chk = ['ok' => false, 'reason' => 'cross_site'];
            http_response_code(403);
        } else {
            require_once __DIR__ . '/inc/signin.php';
            $chk = wcc_signin_check($pdo, $username, $password);
        }
        if (!$chk['ok']) {
            require_once __DIR__ . '/inc/i18n.php';
            if ($chk['reason'] === 'cross_site') {
                wcc_i18n_boot(isset($_SESSION['locale']) ? (string)$_SESSION['locale'] : 'en');
                $error = __('login.cross_site');
            } elseif ($chk['reason'] === 'throttled') {
                wcc_i18n_boot(isset($_SESSION['locale']) ? (string)$_SESSION['locale'] : 'en');
                $error = __('login.throttled', ['mins' => max(1, (int)ceil($chk['retry_in'] / 60))]);
            } elseif ($chk['reason'] === 'inactive') {
                /* correct password, account disabled or pending: no session */
                wcc_i18n_boot('en');
                $error = __('login.inactive');
            } else {
                /* Deliberately identical for "no such user" and "wrong password" -
                   a different message would confirm which usernames exist. */
                wcc_i18n_boot(isset($_SESSION['locale']) ? (string)$_SESSION['locale'] : 'en');
                $error = __('login.invalid');
            }
        } else {
            $est = wcc_signin_establish($pdo, $chk['row'], $password, $wcc_login_next);
            $session_minutes = $est['session_minutes'];
            $go = $est['go'];
            /* $go is a same-site path (wcc_safe_login_next: [A-Za-z0-9/_.?=&-%] only), but it is written into a
               script block, so encode as if it could hold "</script>" anyway */
            $goJson = json_encode($go, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            /* OP-58: the page remembered at a timeout is used ONCE. When this sign-in was offered it, it travelled in
               the form's next and the server now holds it in $go (and in the session, for the picture-passcode step);
               either way it is forgotten here, so no later sign-in can be sent back to it. This script used to read it
               again and send any sign-in bound for the hub there - whatever the link had asked for, however old. */
            echo '<script nonce="' . WCC_CN . '">' . wcc_session_expiry_js($session_minutes) . '
(function(){
  var go = ' . $goJson . ';
  try { localStorage.removeItem("wcc_resume_path"); sessionStorage.removeItem("wcc_login_next"); } catch (e) {}
  window.location.replace(go);
})();
</script>';
            exit;
        }
    }
} catch (PDOException $e) {
    // Never echo the driver message: it leaks table names, SQL and file paths.
    error_log('[WCC Login] ' . $e->getMessage());
    require_once __DIR__ . '/inc/i18n.php';
    wcc_i18n_boot('en');
    $error = __('login.unavailable');
}

require_once __DIR__ . '/inc/i18n.php';
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['locale'])) {
    wcc_i18n_boot((string)$_SESSION['locale']);
} else {
    wcc_i18n_boot('en');
}
$page_title = __('login.title');
require_once __DIR__ . '/inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    /* Standalone page (no sidebar): perfect centering, neutralize shell margins */
    html, body { height: 100%; margin: 0 !important; padding: 0 !important; }
    body {
        display: flex !important;
        justify-content: center !important;
        align-items: center !important;
        min-height: 100vh;
        background: var(--bg-gradient);
    }
    .auth-container { margin: 0 auto !important; max-width: 420px; width: calc(100% - 32px); }

    .login-alert {
        padding: 10px 14px;
        border-radius: var(--radius-sm);
        margin-bottom: 18px;
        text-align: center;
        font-size: var(--fs-sm);
        border: 1px solid transparent;
    }
    .login-alert.is-warning { background: var(--warning-bg); color: var(--warning); border-color: var(--warning-border); }
    .login-alert.is-error   { background: var(--danger-bg);  color: var(--danger);  border-color: var(--danger-border); }

    .login-field { margin-bottom: 15px; text-align: left; position: relative; }
    .login-field label { display: block; color: var(--text-secondary); margin-bottom: 5px; font-size: var(--fs-sm); font-weight: 600; }
    .login-field input { font-size: 1.05em !important; }
    .login-field input#loginPassword { padding-right: 42px !important; }
    #togglePassword {
        position: absolute; right: 8px; top: 31px;
        background: none; border: none; cursor: pointer;
        color: var(--text-secondary);
        display: flex; align-items: center; justify-content: center;
        width: 32px; height: 32px; border-radius: var(--radius-sm);
    }
    #togglePassword:hover { color: var(--text-primary); }

    #loginThemeToggle {
        position: fixed; top: 16px; right: 16px;
        background: var(--btn-bg); border: 1px solid var(--btn-border);
        color: var(--text-primary);
        width: 44px; height: 44px; border-radius: var(--radius-md);
        font-size: 1.2em; cursor: pointer;
        display: flex; align-items: center; justify-content: center;
        transition: border-color var(--transition-fast);
    }
    #loginThemeToggle:hover { border-color: var(--btn-hover-border); }

    .login-footer {
        position: fixed; bottom: 12px; left: 50%; transform: translateX(-50%);
        font-size: var(--fs-xs); color: var(--text-muted);
    }
    /* Orb mark (Companion ic_launcher) — also in global.css for shell pages */
    .wcc-login-mark {
        width: 80px;
        height: 80px;
        border-radius: 18px;
        object-fit: cover;
        display: block;
        margin: 0 auto 14px;
        box-shadow: 0 8px 28px rgba(0,0,0,0.35), 0 0 0 1px rgba(255,255,255,0.1);
    }
    .login-docs-link {
        text-align: center;
        margin: 18px 0 0;
        font-size: 0.95em;
    }
    .login-docs-link a {
        color: var(--text-accent);
        font-weight: 700;
        text-decoration: none;
    }
    .login-docs-link a:hover { text-decoration: underline; }
</style>

<button type="button" id="loginThemeToggle" data-cn="<?= WCC_CN ?>" data-on-click="toggleTheme()" aria-label="<?= __e('login.switch_theme') ?>" title="<?= __e('nav.switch_theme') ?>">
    <span id="wccThemeIcon" aria-hidden="true">🌙</span>
</button>

<div class="auth-container">
    <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; margin-bottom: 20px;">
        <img src="/img/wcc-orb.png" alt="" class="wcc-login-mark" width="80" height="80" decoding="async">
        <h1 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin:0; font-size: 2.5em;"><?= __e('app.short') ?></h1>
        <p class="text-muted" data-cn="<?= WCC_CN ?>" data-css="margin-top: 6px;"><?= __e('login.subtitle') ?></p>
    </div>

    <?php if ($message): ?>
        <div class="login-alert is-warning" role="status">⚠️ <?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="login-alert is-error" role="alert">❌ <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="login.php">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="next" id="loginNext" value="<?= htmlspecialchars($wcc_next_named ? $wcc_login_next : '', ENT_QUOTES, 'UTF-8') ?>">
        <div class="login-field">
            <label for="loginUsername"><?= __e('login.username') ?></label>
            <input type="text" id="loginUsername" name="username" required autofocus autocomplete="username">
        </div>
        <div class="login-field">
            <label for="loginPassword"><?= __e('login.password') ?></label>
            <input type="password" id="loginPassword" name="password" required autocomplete="current-password">
            <button type="button" id="togglePassword" aria-label="<?= __e('login.show_password') ?>" title="<?= __e('login.show_password') ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="18" height="18" aria-hidden="true">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                </svg>
            </button>
        </div>
        <button type="submit" class="btn btn-primary btn-block" data-cn="<?= WCC_CN ?>" data-css="font-size:1.05em; padding:12px;"><?= __e('btn.login') ?></button>
    </form>
    <p class="login-docs-link">
        <a href="/docs.php"><?= __e('login.open_docs') ?></a>
    </p>
    <?php /* only where a certificate was placed: cert.crt never ships, so a new site's link found nothing (2026-10-29) */ ?>
    <?php if (is_file(__DIR__ . '/cert.crt')): ?>
    <p class="login-docs-link" data-cn="<?= WCC_CN ?>" data-css="margin-top: 12px; margin-bottom: 8px;">
        <a href="/cert.crt" download data-cn="<?= WCC_CN ?>" data-css="display: inline-block; padding: 6px 12px; background: rgba(34, 197, 94, 0.1); color: #22c55e; border: 1px solid rgba(34, 197, 94, 0.3); border-radius: 6px;">🔒 <?= __e('login.download_certificate') ?></a>
        <br><span data-cn="<?= WCC_CN ?>" data-css="display: block; margin-top: 6px; font-size: 0.8em; color: var(--text-muted); line-height: 1.3;"><?= __('login.certificate_hint') ?></span>
    </p>
    <?php endif; ?>
</div>

<script nonce="<?= WCC_CN ?>">
    /*
     * The page remembered at a session timeout (OP-58, 2026-10-15) - timer.js writes it at the lockout as
     * {v:1, path, at, exp} under localStorage 'wcc_resume_path'. Its only reader.
     *
     * Offered ONLY when this sign-in names no address: #loginNext is empty unless the link said ?next= (an
     * explicit next=, /hub.php included, always wins). Then the record must be
     *   - in the current format - a bare string is from before 2026-10-15 and carries no date;
     *   - a same-site path into PPR or PPCL: one leading "/", never "//", and only the characters
     *     wcc_safe_login_next() accepts (the server checks the posted value again with it). The retired
     *     ppr-studio, ppcl-studio and dtms are no longer offered: they are 301 stubs that load no timer.js,
     *     so a record naming them can only predate their retirement - the stale case this exists to stop.
     *     A link that names them (?next=) still works; the server still accepts them;
     *   - fresh: written at most 60 minutes ago, by a session that ran out at most 60 minutes ago. Long
     *     enough to come back from a break to the page the timeout took away; a shift later, the hub.
     * Anything else is deleted on sight. A usable record goes into the form's next - the server keeps that
     * through the picture-passcode step - and the sign-in's own script forgets it: it is used once.
     */
    (function () {
        var KEY = 'wcc_resume_path', LEGACY = 'wcc_login_next', MAX_AGE = 60 * 60 * 1000;
        function remembered() {
            var raw = null, rec = null;
            try { sessionStorage.removeItem(LEGACY); } catch (e) {}   /* pre-OP-58 copy, never read */
            try { raw = localStorage.getItem(KEY); } catch (e) { return ''; }
            if (!raw) return '';
            try { rec = JSON.parse(raw); } catch (e) { rec = null; }
            var now = Date.now();
            var p = (rec && rec.v === 1 && typeof rec.path === 'string') ? rec.path : '';
            var at = (rec && typeof rec.at === 'number') ? rec.at : NaN;
            var exp = (rec && typeof rec.exp === 'number') ? rec.exp : 0;
            var fresh = isFinite(at) && at <= now + 60000 && now - at <= MAX_AGE && (!(exp > 0) || now - exp <= MAX_AGE);
            var safe = p.charAt(0) === '/' && p.indexOf('//') !== 0
                && /^\/[A-Za-z0-9\/_.?=&%-]*$/.test(p) && /^\/(_ppr|_ppcl)(\/|\?|$)/.test(p);
            if (fresh && safe) return p;
            try { localStorage.removeItem(KEY); } catch (e) {}
            return '';
        }
        function offer() {
            var el = document.getElementById('loginNext');
            if (!el || el.value) return;            /* an address was named: it wins */
            var p = remembered();
            if (p) el.value = p;
        }
        offer();
        var form = document.querySelector('form[method="POST"]');
        if (form) form.addEventListener('submit', offer);
    })();
</script>
<script nonce="<?= WCC_CN ?>">
    const toggle = document.getElementById('togglePassword');
    if (toggle) {
        toggle.addEventListener('click', function() {
            const pwd = document.getElementById('loginPassword');
            if (!pwd) return;
            const type = pwd.getAttribute('type') === 'password' ? 'text' : 'password';
            pwd.setAttribute('type', type);
            const showL = (typeof t === 'function') ? t('login.show_password') : <?= __js('login.show_password') ?>;
            const hideL = (typeof t === 'function') ? t('login.hide_password') : <?= __js('login.hide_password') ?>;
            this.setAttribute('aria-label', type === 'password' ? showL : hideL);
            this.setAttribute('title', type === 'password' ? showL : hideL);
            this.innerHTML = type === 'password'
                ? '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="18" height="18" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>'
                : '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="18" height="18" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
        });
    }

    /* Arrival from first-run setup. The wizard plays WCC 2.1's module-change transition on the
       way here and leaves a marker; this is the other half of that cut - the orb the veil was
       spinning settles into the one above this form, and the card rises behind it.

       Nothing is hidden by default. If the marker is absent, if this script never runs, if the
       browser has no Web Animations API, the sign-in page is simply the sign-in page. */
    (function () {
        var mark = null;
        try {
            mark = sessionStorage.getItem('wccSetupHandover');
            sessionStorage.removeItem('wccSetupHandover');
        } catch (e) { return; }
        if (!mark) { return; }
        if (Date.now() - (parseInt(mark, 10) || 0) > 30000) { return; }   /* stale tab, not a hand-over */
        try { if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; } } catch (e2) {}

        var card = document.querySelector('.auth-container');
        if (!card || typeof card.animate !== 'function') { return; }
        card.animate(
            [{ opacity: 0, transform: 'translateY(22px) scale(.975)' }, { opacity: 1, transform: 'none' }],
            { duration: 620, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'backwards' });

        var orb = document.querySelector('.wcc-login-mark');
        if (orb && typeof orb.animate === 'function') {
            var accent = '#38bdf8';
            try {
                accent = getComputedStyle(document.documentElement)
                    .getPropertyValue('--accent').trim() || accent;
            } catch (e3) {}
            orb.animate(
                [{ transform: 'scale(1.45)', filter: 'drop-shadow(0 0 26px ' + accent + ')' },
                 { transform: 'none', filter: 'drop-shadow(0 0 0 rgba(0,0,0,0))' }],
                { duration: 900, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'backwards' });
        }
    })();

    // Keep the standalone toggle icon in sync with the active theme
    (function () {
        var icon = document.getElementById('wccThemeIcon');
        function sync() {
            if (icon) icon.textContent = document.documentElement.classList.contains('light-theme') ? '☀️' : '🌙';
        }
        window.addEventListener('wcc:themechange', sync);
        document.addEventListener('DOMContentLoaded', sync);
    })();
</script>

<div class="login-footer"><?= __e('app.short') ?> CMMS • XAMPP</div>
</body>
</html>
