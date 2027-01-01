<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * The checks EVERY request on an existing session must pass - pages, the legacy JSON endpoints and
 * REST v1 alike. One function, three callers:
 *
 *   auth.php                         pages: turns a verdict into a redirect
 *   inc/api_guard.php                /api/*.php: turns it into a JSON error
 *   api/v1/bootstrap.php             REST v1 when the browser cookie is the credential
 *
 * Until 2026-10-12 only auth.php asked these questions, and neither JSON surface includes it. Proven
 * that day over HTTPS: a signed-in account set to inactive was sent to /login.php?disabled=1 by every
 * page, while the SAME cookie still got HTTP 200 from api/get_team.php and from GET /api/v1/tickets -
 * and the write endpoints (submit_takeover, submit_closeout, submit_void, v1 PUT/DELETE...) sit behind
 * the same two guards. G48 had closed one door of three.
 *
 * The questions, in order:
 *   1. Does the account still exist, and is it still active? (G48)   -> 401, session ended
 *   2. An API-key session counts only on a request that presents a key verified on THIS request.
 *      The key used to mint a cookie that then worked without it, past revocation or deactivation,
 *      because such sessions were exempt from question 1.                -> 401, session ended
 *   2b. Is the workstation locked (lock.php)? Only the lock screen.     -> 423
 *   3. Must the password be changed first?                            -> 403
 *   4. Must the picture passcode still be answered? (G52)               -> 403
 *
 * A database fault fails OPEN, as before: the password already authenticated this person, and a
 * hiccup must not sign the whole plant out. A missing row is not a fault - it is the strongest case.
 *
 * @return array{status:int, reason:string, message:string, redirect:string}|null  null = carry on
 */
function wcc_session_gate(string $currentPage): ?array
{
    if (empty($_SESSION['user_id'])) { return null; }      /* not signed in: each caller has its own answer */

    $end = static function (string $reason, string $message): array {
        error_log('[WCC session gate] ending session for user ' . (int)($_SESSION['user_id'] ?? 0) . ' - ' . $reason);
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies') && !headers_sent()) {
                $cp = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $cp['path'], $cp['domain'], $cp['secure'], $cp['httponly']);
            }
            session_destroy();
        }
        return ['status' => 401, 'reason' => $reason, 'message' => $message, 'redirect' => '/login.php?disabled=1'];
    };

    /* 2 - before the database: an unverified API-key session has nothing left to check */
    if (!empty($_SESSION['wcc_api_key_session']) && empty($GLOBALS['wcc_api_key_verified_now'])) {
        return $end('API-key session without a verified key on this request',
            'Present the API key on every request; the session it opened has ended.');
    }

    /* 1 */
    try {
        require_once __DIR__ . '/db.php';
        $st = get_wcc_db_connection()->prepare('SELECT status FROM users WHERE user_id = ?');
        $st->execute([(int)$_SESSION['user_id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $status = strtolower(trim((string)($row['status'] ?? 'active')));
        if ($row === false) {
            return $end('the account no longer exists', __('api.msg.account_gone'));
        }
        if ($status !== '' && $status !== 'active') {
            return $end('status is ' . $status, __('api.msg.account_inactive'));
        }
    } catch (PDOException $e) {
        error_log('[WCC session gate] could not confirm the account is active: ' . $e->getMessage());
    }

    /* 2b - the workstation lock (lock.php, F027): a locked session reaches nothing but the lock screen.
       After question 1 on purpose: a deactivated account's locked session is ended, not kept. */
    if (!empty($_SESSION['locked']) && $currentPage !== 'lock.php') {
        return ['status' => 423, 'reason' => 'workstation_locked',
                'message' => __('api.msg.this_workstation_is_locked_unlock_it_with_your_f4db'), 'redirect' => '/lock.php'];
    }

    /* 3 */
    if ($currentPage !== 'change_password.php' && ($_SESSION['must_change_password'] ?? null) === true) {
        return ['status' => 403, 'reason' => 'password_change_required',
                'message' => __('api.msg.change_your_password_before_continuing'), 'redirect' => '/change_password.php'];
    }

    /* 4 */
    if (empty($_SESSION['2fa_verified'])) {
        require_once __DIR__ . '/lite2fa_gate.php';
        try {
            require_once __DIR__ . '/db.php';
            $to = wcc_mfa_redirect_for(get_wcc_db_connection(), $currentPage);
        } catch (Throwable $e) {
            error_log('[WCC mfa] gate failed open: ' . $e->getMessage());
            $to = null;
        }
        if ($to !== null) {
            return ['status' => 403, 'reason' => 'second_factor_required',
                    'message' => __('api.msg.answer_the_picture_passcode_before_continuing'), 'redirect' => $to];
        }
    }

    /* OP-110: the first signed-in request of the day adds the monthly leave days that are due; it never stops a request */
    if ((int)($_SESSION['wcc_pto_month_check'] ?? 0) <= time()) {
        try {
            require_once __DIR__ . '/pto_monthly.php';
            wcc_pto_monthly_if_due(get_wcc_db_connection());
        } catch (Throwable $e) {
            error_log('[WCC pto] adding the monthly days failed: ' . $e->getMessage());
        }
    }
    return null;
}
