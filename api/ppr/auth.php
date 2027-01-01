<?php
require_once __DIR__ . '/db.php';
try {
    $pdo = ppr_pdo();
    /* No ppr_ensure_schema() here (OP-51, 2026-10-14): it ran the module's DDL - CREATE TABLE IF NOT EXISTS, column
       checks, an implicit commit - on every token sign-in. A fresh install gets every PPR table from schema.sql (the
       install wizard's import), an upgrade from migrations/; every other api/ppr endpoint still runs the check first. */
    $method = $_SERVER['REQUEST_METHOD'];
    global $PPR_SESSION_TTL;

    if ($method === 'GET') {
        $u = ppr_current_user();
        if (!$u) ppr_err('Not logged in', 401);
        ppr_ok(['user' => $u]);
    }

    if ($method === 'POST') {
        $input = ppr_json_input();
        $action = $input['action'] ?? 'login';

        if ($action === 'login') {
            $username = trim((string)($input['username'] ?? ''));
            $password = (string)($input['password'] ?? '');
            if ($username === '' || $password === '') ppr_err('Username and password required');
            /* inc/signin.php: the throttle every sign-in surface shares (this endpoint had none - 2026-10-12),
               the lookup, the check and the active-account rule */
            require_once dirname(__DIR__, 2) . '/inc/signin.php';
            $chk = wcc_signin_check($pdo, $username, $password);
            if ($chk['reason'] === 'throttled') {
                ppr_err('Too many failed sign-ins from this address. Try again in ' . (int)ceil($chk['retry_in'] / 60) . ' minute(s).', 429);
            }
            if (!$chk['ok']) ppr_err('Invalid username or password', 401);
            $row = $chk['row'];
            /* The CMMS session exactly as login.php sets it up: new session id, forced password change,
               picture-passcode decision, permissions, timeout (this wrote five fields and nothing else). */
            ppr_boot_session();
            $est = wcc_signin_establish($pdo, $row, $password, '/_ppr/index.php');
            if ($est['go'] !== '/_ppr/index.php') {
                /* a password change or the passcode is pending: no module token, which would let this
                   account use the module API without answering either */
                ppr_err('Finish signing in first: ' . ($est['go'] === '/change_password.php' ? 'change your password' : 'answer the picture passcode') . '.', 403, ['redirect' => $est['go']]);
            }
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + (int)$PPR_SESSION_TTL);
            $pdo->prepare('INSERT INTO module_sessions (module, token, user_id, expires_at) VALUES (\'ppr\', ?,?,?)')
                ->execute([$token, (string)$row['user_id'], $expires]);

            $user = ppr_user_from_cmms_row($row);
            $user['active'] = true;
            ppr_ok(['token' => $token, 'expiresAt' => $expires, 'user' => $user]);
        }

        if ($action === 'logout') {
            $token = ppr_session_token_from_request();
            if ($token !== '') {
                $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppr\' AND token = ?')->execute([$token]);
            }
            ppr_ok(['message' => 'Logged out']);
        }

        if ($action === 'changePassword') {
            $u = ppr_require_login();
            $current = (string)($input['currentPassword'] ?? '');
            $new = (string)($input['newPassword'] ?? '');
            if (strlen($new) < 4) ppr_err('New password must be at least 4 characters');
            require_once dirname(__DIR__, 2) . '/inc/signin.php';
            if (!wcc_signin_reauth($pdo, (int)$u['id'], $current)) {   /* throttled: a stolen session cannot guess it */
                ppr_err('Current password is incorrect', 403);
            }
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            ppr_ok(['message' => 'Password updated']);
        }

        ppr_err('Unknown action');
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
