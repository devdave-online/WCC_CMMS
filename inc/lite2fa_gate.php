<?php
/**
 * The visual passcode as an actual gate, and the re-prompt rules the admin panel promises.
 *
 * Three findings closed here, and they were one defect seen from three sides:
 *
 *   G52  lite2fa was a REDIRECT, not a gate. login.php set $_SESSION['2fa_verified'] = false and
 *        sent the browser to /lite_2fa.php - but by then the session was already fully
 *        authenticated, and NOTHING read that flag. Four writes, zero reads, across the whole
 *        tree. auth.php gated on isset($_SESSION['user_id']) alone, so typing /hub.php walked
 *        straight past the challenge, and every API endpoint did the same.
 *   G54  The admin panel told the administrator "users will only be prompted once per this number
 *        of hours; if they log in from a new IP they are always prompted". login.php challenged on
 *        EVERY login and read neither setting. mfa_shift_hours only decided whether to refresh a
 *        timestamp AFTER a correct answer, and lite_2fa_last_ip was written and never compared to
 *        anything. The setting did nothing it was described as doing, in either direction.
 *   G53  (in lite_2fa_setup.php) re-enrolling needed neither the old passcode nor a CSRF token,
 *        so the documented way past the challenge was to not answer it.
 *
 * WHAT DECIDES, AND WHERE. One function answers "must this session still answer a challenge?" and
 * auth.php asks it on every page. A gate that each surface re-implements is a gate with holes in
 * it; that is how the first version had none at all.
 *
 * WHAT IS DELIBERATELY EXEMPT:
 *   - API-key sessions. A headless client presents X-API-Key on every request and has no browser
 *     to show a picture grid to. auth.php marks those sessions and they are never challenged.
 *   - The challenge and enrolment pages themselves, and login/logout - or the redirect loops.
 *   - Sessions whose user has no passcode yet: they are sent to ENROL, not to an unanswerable
 *     challenge. That distinction is what turned a truncated secret into a lockout in September.
 */

require_once __DIR__ . '/db.php';
/* Eagerly, not lazily. The first version required this only inside wcc_mfa_redirect_for(), so
   login.php - which calls wcc_lite2fa_decode() to choose between the challenge and enrolment -
   fataled with "Call to undefined function" the moment MFA was switched on. That fatal is served
   as the friendly error page, so the symptom was a login that silently went nowhere. A file that
   hands out passcode decisions owns the passcode definitions. */
require_once __DIR__ . '/lite2fa.php';

const WCC_MFA_ENABLED_KEY = 'mfa_enabled';
const WCC_MFA_HOURS_KEY   = 'mfa_shift_hours';
const WCC_MFA_NEW_IP_KEY  = 'mfa_reprompt_on_new_ip';
const WCC_MFA_LOCKOUT_KEY = 'mfa_reprompt_on_lockout';

/** Pages that must stay reachable while a session is unverified, or nothing can ever be answered. */
const WCC_MFA_EXEMPT_PAGES = [
    'lite_2fa.php', 'lite_2fa_setup.php', 'login.php', 'logout.php', 'change_password.php',
];

/** Is the picture passcode switched on for this installation? Never throws. */
function wcc_mfa_enabled(PDO $pdo): bool
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_MFA_ENABLED_KEY]);
        $v = $st->fetchColumn();
        return $v !== false && (string)$v !== '' && (string)$v !== '0';
    } catch (PDOException $e) {
        error_log('[WCC mfa] settings read failed: ' . $e->getMessage());
        return false;                 /* an unreadable setting must not lock everybody out */
    }
}

/** How many hours a successful answer is good for. 0 disables the grace period entirely. */
function wcc_mfa_shift_hours(PDO $pdo): int
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_MFA_HOURS_KEY]);
        $v = $st->fetchColumn();
        if ($v === false || !ctype_digit(trim((string)$v))) { return 10; }
        return max(0, min(168, (int)$v));        /* a week is the most a grace period may mean */
    } catch (PDOException $e) {
        return 10;
    }
}

/** Does a login from an unfamiliar address always re-prompt? Defaults ON, which is the claim. */
function wcc_mfa_reprompt_on_new_ip(PDO $pdo): bool
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_MFA_NEW_IP_KEY]);
        $v = $st->fetchColumn();
        if ($v === false) { return true; }
        return (string)$v !== '' && (string)$v !== '0';
    } catch (PDOException $e) {
        return true;
    }
}

/** Does a lockout make the person answer the passcode again, also within the hours? Defaults OFF, as the wizard's box does (OP-99 K). */
function wcc_mfa_reprompt_on_lockout(PDO $pdo): bool
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_MFA_LOCKOUT_KEY]);
        $v = $st->fetchColumn();
        return $v !== false && (string)$v !== '' && (string)$v !== '0';
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * OP-99 K (David 2026-11-04): this account was just locked out - the idle lockout (inc/session.php, login.php?expired) or a
 * locked workstation (lock.php). With the setting on, the last answer is forgotten, so wcc_mfa_decide() asks at the next
 * sign-in whatever the hours say. Does nothing while the setting or the passcode is off, and never stops the lockout.
 */
function wcc_mfa_note_lockout(PDO $pdo, int $userId): void
{
    try {
        if ($userId > 0 && wcc_mfa_enabled($pdo) && wcc_mfa_reprompt_on_lockout($pdo)) {
            $pdo->prepare('UPDATE users SET lite_2fa_last_time = NULL WHERE user_id = ?')->execute([$userId]);
        }
    } catch (PDOException $e) {
        error_log('[WCC mfa] a lockout was not noted: ' . $e->getMessage());
    }
}

/**
 * Should this sign-in be challenged? This is the rule the admin panel describes, finally implemented.
 *
 * @param array $user  the users row, needing lite_2fa_secret, lite_2fa_last_time, lite_2fa_last_ip
 * @return array{challenge:bool,reason:string}
 */
function wcc_mfa_decide(PDO $pdo, array $user, string $ip): array
{
    if (!wcc_mfa_enabled($pdo)) {
        return ['challenge' => false, 'reason' => 'mfa is off'];
    }

    /* No passcode yet: enrolment is the next step, and it is not optional while MFA is on. */
    if (trim((string)($user['lite_2fa_secret'] ?? '')) === '') {
        return ['challenge' => true, 'reason' => 'no passcode enrolled'];
    }

    if (wcc_mfa_reprompt_on_new_ip($pdo)) {
        $lastIp = trim((string)($user['lite_2fa_last_ip'] ?? ''));
        if ($lastIp === '' || $lastIp !== $ip) {
            return ['challenge' => true, 'reason' => 'new address'];
        }
    }

    $hours = wcc_mfa_shift_hours($pdo);
    if ($hours === 0) {
        return ['challenge' => true, 'reason' => 'no grace period configured'];
    }

    $last = trim((string)($user['lite_2fa_last_time'] ?? ''));
    if ($last === '') {
        /* also after a lockout, with the setting on: wcc_mfa_note_lockout() forgot the last answer (OP-99 K) */
        return ['challenge' => true, 'reason' => 'never answered'];
    }

    /* Compared on the DATABASE clock, because lite_2fa_last_time is written with NOW(). PHP and
       MariaDB are an hour apart on this box, so comparing a SQL timestamp against PHP's time()
       silently grants or denies an extra hour of grace. */
    try {
        $st = $pdo->prepare('SELECT TIMESTAMPDIFF(MINUTE, ?, NOW())');
        $st->execute([$last]);
        $mins = $st->fetchColumn();
        if ($mins === false || $mins === null) {
            return ['challenge' => true, 'reason' => 'cannot age the last answer'];
        }
        if ((int)$mins < 0) {
            /* A future timestamp means the clock moved or the row was edited. Ask again rather
               than grant an open-ended pass. */
            return ['challenge' => true, 'reason' => 'last answer is in the future'];
        }
        if ((int)$mins >= $hours * 60) {
            return ['challenge' => true, 'reason' => 'grace period expired'];
        }
    } catch (PDOException $e) {
        return ['challenge' => true, 'reason' => 'could not read the clock'];
    }

    return ['challenge' => false, 'reason' => 'answered ' . (int)$mins . ' minute(s) ago from this address'];
}

/**
 * For auth.php: must this request be stopped and sent to the challenge?
 *
 * Returns the path to redirect to, or null to let the request through. Deliberately cheap when
 * the answer is no: one settings read, and nothing at all once the session is verified.
 */
function wcc_mfa_redirect_for(PDO $pdo, string $currentPage): ?string
{
    if (!empty($_SESSION['2fa_verified']))           { return null; }
    if (!empty($_SESSION['wcc_api_key_session']))    { return null; }
    if (empty($_SESSION['user_id']))                 { return null; }
    if (in_array($currentPage, WCC_MFA_EXEMPT_PAGES, true)) { return null; }
    if (!wcc_mfa_enabled($pdo))                      { return null; }

    /* Enrol or answer - never send somebody to a challenge they cannot possibly answer. */
    try {
        $st = $pdo->prepare('SELECT lite_2fa_secret FROM users WHERE user_id = ?');
        $st->execute([(int)$_SESSION['user_id']]);
        $secret = (string)$st->fetchColumn();
    } catch (PDOException $e) {
        error_log('[WCC mfa] could not read the passcode: ' . $e->getMessage());
        return null;          /* fail OPEN on a database fault: the password already authenticated */
    }

    require_once __DIR__ . '/lite2fa.php';
    return wcc_lite2fa_decode($secret === '' ? null : $secret) === null
        ? '/lite_2fa_setup.php'
        : '/lite_2fa.php';
}

/**
 * OP-99 E (David 2026-11-04): forget one person's passcode, so that they set up a new one at their next sign-in -
 * wcc_mfa_decide() and wcc_mfa_redirect_for() send somebody without one to enrol. The caller has checked who may
 * (the People page: manage_users). The audit row never holds the secret.
 *
 * @return bool false when the account holds no passcode: nothing was written
 */
function wcc_lite2fa_reset(PDO $pdo, int $userId, string $how = ''): bool
{
    $st = $pdo->prepare("UPDATE users SET lite_2fa_secret = NULL, lite_2fa_last_time = NULL, lite_2fa_last_ip = NULL
                          WHERE user_id = ? AND lite_2fa_secret <> ''");
    $st->execute([$userId]);
    if ($st->rowCount() < 1) { return false; }
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('user.passcode_reset', 'user', (string)$userId, ['enrolled' => true], ['enrolled' => false], 'Picture passcode reset' . $how);
    return true;
}
