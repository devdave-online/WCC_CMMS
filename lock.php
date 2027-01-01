<?php
/**
 * Lock this workstation - the screen locks, the session stays (F027).
 *
 * On a shared shop-floor PC somebody steps away mid-task: logging out loses their place, leaving the
 * screen open lets the next person act under their name. Locking keeps the session and asks for the
 * SAME person's password to continue; "Sign out" lets somebody else take the machine.
 *
 * How it holds:
 *   - POST action=lock (CSRF) sets $_SESSION['locked'] and remembers the page to return to. With a plain
 *     GET link any page could lock anybody's screen.
 *   - inc/session_gate.php refuses every other request of a locked session: pages are sent here,
 *     JSON endpoints and REST v1 answer 423. One rule for every surface, like the rest of the gate.
 *   - POST action=unlock (CSRF) checks the password with wcc_signin_reauth() - throttled, shared with
 *     every "type your password" check - then issues a new session id.
 *   - Locking, unlocking and refused unlocks are audited.
 */
require_once __DIR__ . '/inc/csp.php';
require_once __DIR__ . '/auth.php';          /* signed in; while locked the session gate lets only this page through */
require_once __DIR__ . '/inc/csrf.php';
require_once __DIR__ . '/inc/i18n.php';
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/audit.php';
require_once __DIR__ . '/inc/signin.php';
require_once __DIR__ . '/inc/lite2fa_gate.php';

$pdo = get_wcc_db_connection();
$uid = (int)$_SESSION['user_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    wcc_csrf_require();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'lock') {
        if (empty($_SESSION['locked'])) {
            $_SESSION['locked'] = time();
            $_SESSION['lock_return'] = wcc_safe_login_next((string)($_POST['return'] ?? ''));
            wcc_audit_log('session.lock', 'user', (string)$uid, null, null, 'Workstation locked');
            wcc_mfa_note_lockout($pdo, $uid);   /* OP-99 K: signing out from the lock screen must not keep the hours */
        }
        header('Location: /lock.php');
        exit;
    }

    if ($action === 'unlock' && !empty($_SESSION['locked'])) {
        if (wcc_rate_blocked('reauth', WCC_SIGNIN_MAX_TRIES, WCC_SIGNIN_WINDOW)) {
            $error = __('lock.throttled');
        } elseif (wcc_signin_reauth($pdo, $uid, (string)($_POST['password'] ?? ''))) {
            $back = wcc_safe_login_next((string)($_SESSION['lock_return'] ?? ''));
            unset($_SESSION['locked'], $_SESSION['lock_return']);
            session_regenerate_id(true);   /* a fresh id after re-authentication */
            /* OP-99 K: with "Always ask after a lockout" on, this session answers the passcode again. Set here and not at the lock:
               lock.php is no exempt page, so a session unanswered while locked would be sent away from its own lock screen.
               The gate (inc/session_gate.php, question 4) takes the next page to the challenge, on a freshly drawn rail. */
            if (wcc_mfa_enabled($pdo) && wcc_mfa_reprompt_on_lockout($pdo)) {
                $_SESSION['2fa_verified'] = false;
                unset($_SESSION['lite_2fa_challenge_set']);
            }
            wcc_audit_log('session.unlock', 'user', (string)$uid, null, null, 'Workstation unlocked');
            header('Location: ' . $back);
            exit;
        } else {
            $error = __('lock.wrong_password');
            wcc_audit_log('session.unlock_refused', 'user', (string)$uid, null, null, 'Wrong password on the lock screen');
        }
    }
}

if (empty($_SESSION['locked'])) {
    /* nothing to unlock: an old bookmark or a second tab after the unlock */
    header('Location: ' . wcc_landing_page());   /* OP-68 */
    exit;
}

$who = trim((string)($_SESSION['full_name'] ?? '')) ?: (string)($_SESSION['username'] ?? '');
$since = date('H:i', (int)$_SESSION['locked']);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= htmlspecialchars(wcc_locale_dir(), ENT_QUOTES, 'UTF-8') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= __e('lock.title') ?> — WCC</title>
<style nonce="<?= WCC_CN ?>">
  :root{color-scheme:dark}
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px;
       background:radial-gradient(1200px 600px at 50% -10%,#1e293b 0%,#0b1120 60%);color:#e2e8f0;
       font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
  .lock-card{width:100%;max-width:380px;background:rgba(15,23,42,.92);border:1px solid #334155;border-radius:16px;
       padding:28px 24px;box-shadow:0 20px 60px rgba(0,0,0,.45);text-align:center}
  .lock-icon{width:56px;height:56px;margin:0 auto 12px;border-radius:50%;display:flex;align-items:center;justify-content:center;
       background:rgba(16,185,129,.12);border:1px solid rgba(16,185,129,.4)}
  h1{font-size:1.15rem;margin:0 0 6px}
  .lock-who{color:#94a3b8;font-size:.9rem;margin:0 0 18px}
  .lock-who strong{color:#e2e8f0}
  label{display:block;text-align:start;font-size:.8rem;color:#94a3b8;margin:0 0 6px}
  input[type=password]{width:100%;padding:12px;border-radius:10px;border:1px solid #475569;background:#0f172a;color:#e2e8f0;font-size:1rem}
  input[type=password]:focus{outline:2px solid #10b981;outline-offset:1px}
  .lock-btn{width:100%;margin-top:14px;padding:12px;border:0;border-radius:10px;background:#10b981;color:#052e1f;font-weight:700;font-size:1rem;cursor:pointer}
  .lock-btn:focus-visible{outline:2px solid #e2e8f0;outline-offset:2px}
  .lock-error{margin:0 0 12px;padding:10px;border-radius:8px;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.4);color:#fecaca;font-size:.9rem}
  .lock-foot{margin-top:18px;font-size:.85rem;color:#94a3b8}
  .lock-foot a{color:#93c5fd}
</style>
</head>
<body>
<main class="lock-card" role="main">
  <div class="lock-icon" aria-hidden="true">
    <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#10b981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
  </div>
  <h1><?= __e('lock.heading') ?></h1>
  <p class="lock-who"><?= __('lock.signed_in_as', ['name' => '<strong>' . htmlspecialchars($who, ENT_QUOTES, 'UTF-8') . '</strong>', 'time' => htmlspecialchars($since, ENT_QUOTES, 'UTF-8')]) ?></p>
  <?php if ($error !== ''): ?>
    <p class="lock-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
  <?php endif; ?>
  <form method="post" action="/lock.php" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="unlock">
    <label for="lockPassword"><?= __e('lock.password') ?></label>
    <input type="password" id="lockPassword" name="password" autocomplete="current-password" required autofocus>
    <button type="submit" class="lock-btn"><?= __e('lock.unlock') ?></button>
  </form>
  <p class="lock-foot"><?= __e('lock.not_you') ?> <a href="/login.php?logout=1"><?= __e('lock.sign_out') ?></a></p>
</main>
</body>
</html>
