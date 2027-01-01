<?php
/**
 * Signing in, in ONE place. Every surface that turns a password into an identity calls this:
 *
 *   login.php                        the form                          wcc_signin_check + wcc_signin_establish
 *   api/ppr/auth.php, api/ppcl/auth.php  the module logins             wcc_signin_check + wcc_signin_establish
 *   api/v1 Basic, companion Basic    a password on every request       wcc_signin_check (no session kept)
 *   my_profile, agent_access, the module changePassword
 *                                    "type your current password"      wcc_signin_reauth
 *
 * Until 2026-10-12 only login.php was throttled (10 failures per address per 15 minutes) and only
 * login.php established a session properly. Found that day: the PPR and PPCL logins, REST v1 Basic
 * auth and two companion endpoints each ran password_verify() with no throttle at all - a guessing
 * script simply used one of them - and the module logins wrote a CMMS session without a new session
 * id (fixation), without the forced password change and without the picture-passcode decision.
 * One counter ('login') is shared by every surface, so a script gets ten tries in total, not ten each.
 */
require_once __DIR__ . '/ratelimit.php';

const WCC_SIGNIN_MAX_TRIES = 10;
const WCC_SIGNIN_WINDOW    = 900;

/**
 * Throttle, look up (username or badge number), verify, require an active account.
 * Failures count against this address; success clears its counter.
 *
 * @return array{ok:bool, reason:string, row:?array<string,mixed>, retry_in:int}
 *         reason: ok | throttled | invalid | inactive
 */
/**
 * Is $name already a sign-in name of ANOTHER account - its username or its badge number? (2026-10-28) A person signs in
 * with either, so a username equal to someone's badge, or a badge equal to someone's username, makes one of the two
 * reach the wrong account. Every writer of a username or a badge number asks this before it stores one.
 */
function wcc_login_name_taken(PDO $pdo, ?string $name, int $exceptUserId = 0): bool
{
    $name = trim((string)$name);
    if ($name === '') {
        return false;
    }
    $st = $pdo->prepare('SELECT 1 FROM users WHERE (username = ? OR badge_number = ?) AND user_id <> ? LIMIT 1');
    $st->execute([$name, $name, $exceptUserId]);
    return (bool)$st->fetchColumn();
}

function wcc_signin_check(PDO $pdo, string $login, string $password): array
{
    [$tries, $resetIn] = wcc_rate_status('login', WCC_SIGNIN_WINDOW);
    if ($tries >= WCC_SIGNIN_MAX_TRIES) {
        /* before the password is looked at: a locked-out address cannot keep testing candidates */
        return ['ok' => false, 'reason' => 'throttled', 'row' => null, 'retry_in' => max(1, $resetIn)];
    }
    $login = trim($login);
    $row = false;
    if ($login !== '' && $password !== '') {
        /* the account whose USERNAME this is comes first: a badge number equal to someone else's username must not
           stand in for that account (it could lock its owner out) - 2026-10-28 */
        $st = $pdo->prepare('SELECT * FROM users WHERE username = ? OR badge_number = ? ORDER BY (username = ?) DESC, user_id LIMIT 1');
        $st->execute([$login, $login, $login]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row || !password_verify($password, (string)$row['password_hash'])) {
        wcc_rate_hit('login', WCC_SIGNIN_WINDOW);
        return ['ok' => false, 'reason' => 'invalid', 'row' => null, 'retry_in' => 0];
    }
    /* missing status (legacy rows) counts as active, as it always has */
    $status = strtolower(trim((string)($row['status'] ?? 'active')));
    if ($status !== '' && $status !== 'active') {
        wcc_rate_hit('login', WCC_SIGNIN_WINDOW);
        return ['ok' => false, 'reason' => 'inactive', 'row' => null, 'retry_in' => 0];
    }
    wcc_rate_clear('login');
    return ['ok' => true, 'reason' => 'ok', 'row' => $row, 'retry_in' => 0];
}

/**
 * Turn a checked account into a signed-in CMMS session - exactly what login.php always did:
 * a NEW session id, identity, locale, last_login, the forced password change, permissions, the
 * session timeout and the picture-passcode decision (G54), which auth.php and the session gate then
 * enforce on every request (G52).
 *
 * @param array<string,mixed> $row  the row wcc_signin_check() returned
 * @return array{go:string, session_minutes:int, challenge:bool}  go: where the browser should go next
 */
function wcc_signin_establish(PDO $pdo, array $row, string $password, string $next = ''): array
{
    /* X-08 (David 2026-10-21): one picture passcode per session, whatever the module. A PPR or PPCL sign-in on a
       session that already belongs to this person, passcode answered, keeps it answered - it used to re-decide and
       could ask again. Another person signing in is decided afresh. */
    $alreadyVerified = (int)($_SESSION['user_id'] ?? 0) === (int)$row['user_id'] && !empty($_SESSION['2fa_verified']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);           /* fixation: a pre-login id never becomes an authenticated one */
    }
    $_SESSION['user_id']      = $row['user_id'];
    $_SESSION['username']     = $row['username'];
    $_SESSION['role_level']   = $row['role_level'];
    $_SESSION['badge_number'] = $row['badge_number'] ?? null;
    /* the display name stamps intervention records, so history reads as people rather than logins */
    $_SESSION['full_name']    = $row['full_name'] ?? null;

    require_once __DIR__ . '/i18n.php';
    wcc_i18n_sync_from_user($row);

    $pdo->prepare('UPDATE users SET last_login = NOW() WHERE user_id = ?')->execute([$row['user_id']]);

    /* the DB flag is authoritative; the seeded default password forces a change too */
    if (!empty($row['must_change_password']) || $password === 'password') {
        $_SESSION['must_change_password'] = true;
    } else {
        unset($_SESSION['must_change_password']);
    }

    require_once dirname(__DIR__) . '/rbac.php';
    $_SESSION['permissions'] = wcc_get_permissions((int)$row['role_level'], $row['permissions_json'] ?? null);
    /* OP-68: no page named - the person's first useful page, by permission */
    if ($next === '') {
        require_once __DIR__ . '/landing.php';
        $next = wcc_landing_page($_SESSION['permissions']);
    }

    $personal = (isset($row['session_timeout_mins']) && $row['session_timeout_mins'] !== '')
        ? (int)$row['session_timeout_mins'] : null;
    $_SESSION['personal_timeout'] = $personal;
    $minutes = wcc_resolve_session_minutes($pdo, $personal, $_SESSION['permissions']);
    $_SESSION['session_minutes'] = $minutes;
    $_SESSION['last_activity'] = time();
    $_SESSION['login_next'] = $next;

    require_once __DIR__ . '/lite2fa_gate.php';
    $mfa = $alreadyVerified ? ['challenge' => false] : wcc_mfa_decide($pdo, $row, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($mfa['challenge']) {
        $_SESSION['2fa_verified'] = false;
        /* never send somebody to a challenge built from an empty secret */
        require_once __DIR__ . '/lite2fa.php';
        $go = wcc_lite2fa_decode($row['lite_2fa_secret'] ?? null) === null ? '/lite_2fa_setup.php' : '/lite_2fa.php';
    } else {
        $_SESSION['2fa_verified'] = true;
        $go = $next;
    }
    if (!empty($_SESSION['must_change_password'])) {
        $go = '/change_password.php';
    }
    return ['go' => $go, 'session_minutes' => $minutes, 'challenge' => (bool)$mfa['challenge']];
}

/**
 * A credential that is checked on EVERY request (HTTP Basic) must not leave a session behind: the
 * identity lives for this request only. Without this, one Basic request minted a cookie that then
 * worked on every page as a normal sign-in - no form, no passcode decision.
 *
 * @param array<string,mixed> $row
 */
function wcc_signin_request_only(array $row): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_abort();                         /* nothing below is written back */
    }
    if (!headers_sent()) { header_remove('Set-Cookie'); }
    require_once dirname(__DIR__) . '/rbac.php';
    $_SESSION = [
        'user_id'      => $row['user_id'],
        'username'     => $row['username'],
        'role_level'   => $row['role_level'],
        'badge_number' => $row['badge_number'] ?? null,
        'full_name'    => $row['full_name'] ?? null,
        'permissions'  => wcc_get_permissions((int)$row['role_level'], $row['permissions_json'] ?? null),
    ];
}

/**
 * HTTP Basic for headless callers: the shared throttle and check, and an identity for this request only.
 * A password is one factor. While the picture passcode is switched on, Basic is refused - it would be
 * the way around the passcode; an API key is the headless credential.
 *
 * @return array{ok:bool, reason:string, retry_in:int}  reason: ok | none | mfa | throttled | invalid | inactive | password_change
 */
function wcc_signin_basic(PDO $pdo): array
{
    if (!isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
        return ['ok' => false, 'reason' => 'none', 'retry_in' => 0];
    }
    require_once __DIR__ . '/lite2fa_gate.php';
    if (wcc_mfa_enabled($pdo)) {
        return ['ok' => false, 'reason' => 'mfa', 'retry_in' => 0];
    }
    $chk = wcc_signin_check($pdo, (string)$_SERVER['PHP_AUTH_USER'], (string)$_SERVER['PHP_AUTH_PW']);
    /* an account told to change its password keeps the page sessions on /change_password.php; the same
       password must not keep working headless */
    if ($chk['ok'] && $chk['row'] !== null
        && (!empty($chk['row']['must_change_password']) || (string)$_SERVER['PHP_AUTH_PW'] === 'password')) {
        return ['ok' => false, 'reason' => 'password_change', 'retry_in' => 0];
    }
    if ($chk['ok'] && $chk['row'] !== null) {
        wcc_signin_request_only($chk['row']);
        $_SESSION['2fa_verified'] = true;        /* only reachable while the passcode is switched off */
    }
    return ['ok' => $chk['ok'], 'reason' => $chk['reason'], 'retry_in' => $chk['retry_in']];
}

/** The HTTP status a Basic-auth refusal answers with, per reason. */
function wcc_signin_basic_status(array $r): int
{
    return ['throttled' => 429, 'inactive' => 403, 'password_change' => 403][$r['reason']] ?? 401;
}

/** The message a Basic-auth refusal carries, per reason. */
function wcc_signin_basic_message(array $r): string
{
    return match ($r['reason']) {
        'mfa'       => 'Basic authentication is off while the picture passcode is switched on. Pair this device from My Profile, or use an API key.',
        'password_change' => 'This account must change its password first: sign in on the web.',
        'throttled' => 'Too many failed sign-ins from this address. Try again in ' . (int)ceil($r['retry_in'] / 60) . ' minute(s).',
        'inactive'  => 'Forbidden: account is inactive or pending.',
        default     => 'Unauthorized',
    };
}

/**
 * A one-time temporary password for a new account or an administrator's reset: 12 characters from an
 * alphabet without look-alikes (no 0/O, 1/l/I), from the CSPRNG. Moved here from _pcm/people.php on
 * 2026-10-12 so REST v1 issues the same kind of password rather than accepting one the caller chose.
 */
function wcc_generate_temp_password(int $length = 12): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/**
 * "Type your current password" for a signed-in user (password change, admin confirmations).
 * Throttled per address in its own bucket: a stolen session must not be able to guess the password
 * it would need to lock the owner out.
 */
function wcc_signin_reauth(PDO $pdo, int $userId, string $password): bool
{
    if (wcc_rate_blocked('reauth', WCC_SIGNIN_MAX_TRIES, WCC_SIGNIN_WINDOW)) { return false; }
    $st = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = ?');
    $st->execute([$userId]);
    $hash = $st->fetchColumn();
    if (!is_string($hash) || $hash === '' || !password_verify($password, $hash)) {
        wcc_rate_hit('reauth', WCC_SIGNIN_WINDOW);
        return false;
    }
    wcc_rate_clear('reauth');
    return true;
}
