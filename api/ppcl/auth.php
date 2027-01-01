<?php
/**
 * PPCL auth API
 * POST { action: login, username, password }
 * POST { action: logout }
 * POST { action: changePassword, currentPassword, newPassword }
 * POST { action: verifyApprover, username, password } — engineer password check (no session swap)
 * GET  — current session user (me)
 * GET  ?approvers=1 — list users who may approve OOS overrides
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    global $PPCL_SESSION_TTL;

    if ($method === 'GET') {
        if (!empty($_GET['approvers'])) {
            ppcl_require_login();
            $list = ppcl_users_with_perm($pdo, 'ppcl.override.approve');
            ppcl_ok(['approvers' => $list]);
        }
        $u = ppcl_current_user();
        if (!$u) ppcl_err('Not logged in', 401);
        ppcl_ok(['user' => $u]);
    }

    if ($method === 'POST') {
        $input = ppcl_json_input();
        $action = $input['action'] ?? 'login';

        if ($action === 'login') {
            $username = trim((string)($input['username'] ?? ''));
            $password = (string)($input['password'] ?? '');
            if ($username === '' || $password === '') ppcl_err('Username and password required');
            /* inc/signin.php: the throttle every sign-in surface shares (this endpoint had none - 2026-10-12),
               the lookup, the check and the active-account rule */
            require_once dirname(__DIR__, 2) . '/inc/signin.php';
            $chk = wcc_signin_check($pdo, $username, $password);
            if ($chk['reason'] === 'throttled') {
                ppcl_err('Too many failed sign-ins from this address. Try again in ' . (int)ceil($chk['retry_in'] / 60) . ' minute(s).', 429);
            }
            if (!$chk['ok']) ppcl_err('Invalid username or password', 401);
            $row = $chk['row'];
            /* The CMMS session exactly as login.php sets it up: new session id, forced password change,
               picture-passcode decision, permissions, timeout (this wrote five fields and nothing else). */
            ppcl_boot_session();
            $est = wcc_signin_establish($pdo, $row, $password, '/_ppcl/index.php');
            if ($est['go'] !== '/_ppcl/index.php') {
                /* a password change or the passcode is pending: no module token, which would let this
                   account use the module API without answering either */
                ppcl_err('Finish signing in first: ' . ($est['go'] === '/change_password.php' ? 'change your password' : 'answer the picture passcode') . '.', 403, ['redirect' => $est['go']]);
            }
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + (int)$PPCL_SESSION_TTL);
            $pdo->prepare('INSERT INTO module_sessions (module, token, user_id, expires_at) VALUES (\'ppcl\', ?,?,?)')
                ->execute([$token, (string)$row['user_id'], $expires]);

            $user = ppcl_user_from_cmms_row($row);
            $user['active'] = true;
            ppcl_ok([
                'token' => $token,
                'expiresAt' => $expires,
                'user' => $user,
            ]);
        }

        if ($action === 'logout') {
            $token = ppcl_session_token_from_request();
            if ($token !== '') {
                $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppcl\' AND token = ?')->execute([$token]);
            }
            ppcl_ok(['message' => 'Logged out']);
        }

        if ($action === 'changePassword') {
            $u = ppcl_require_login();
            $current = (string)($input['currentPassword'] ?? '');
            $new = (string)($input['newPassword'] ?? '');
            if (strlen($new) < 4) ppcl_err('New password must be at least 4 characters');
            require_once dirname(__DIR__, 2) . '/inc/signin.php';
            if (!wcc_signin_reauth($pdo, (int)$u['id'], $current)) {   /* throttled: a stolen session cannot guess it */
                ppcl_err('Current password is incorrect', 403);
            }
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            ppcl_ok(['message' => 'Password updated']);
        }

        /**
         * Verify an engineer's password for a one-shot OOS limit override.
         * Does NOT create or replace the caller's session.
         */
        if ($action === 'verifyApprover') {
            $caller = ppcl_require_login();
            $username = trim((string)($input['username'] ?? ''));
            $password = (string)($input['password'] ?? '');
            if ($username === '' || $password === '') {
                ppcl_err('Engineer username and password required');
            }
            /* what is being approved: one reading of one parameter of one configuration (inc/ppcl_override.php) */
            $apProcess = trim((string)($input['processId'] ?? ''));
            $apParam   = trim((string)($input['paramId'] ?? ''));
            $apValue   = $input['value'] ?? null;
            if ($apProcess === '' || $apParam === '' || $apValue === null || !is_scalar($apValue)) {
                ppcl_err('Say what is being approved: processId, paramId and value', 422);
            }
            /* another person's password, for any signed-in caller: the shared sign-in throttle applies
               (it had none - 2026-10-12). wcc_signin_check() never touches the caller's session. */
            require_once dirname(__DIR__, 2) . '/inc/signin.php';
            $chk = wcc_signin_check($pdo, $username, $password);
            if ($chk['reason'] === 'throttled') {
                ppcl_err('Too many failed checks from this address. Try again in ' . (int)ceil($chk['retry_in'] / 60) . ' minute(s).', 429);
            }
            $row = $chk['ok'] ? $chk['row'] : null;
            $mapped = $row ? ppcl_user_from_cmms_row($row) : null;
            $ok = $row
                && $mapped
                && in_array('ppcl.override.approve', $mapped['permissions'], true);

            if (!$ok) {
                try {
                    ppcl_audit_log($pdo, [
                        'action' => 'override.verify_fail',
                        'entityType' => 'override',
                        'entityId' => $username,
                        'entityLabel' => $username,
                        'summary' => ($caller['username'] ?? 'user') . ' failed engineer password check for “' . $username . '”',
                        'userId' => $caller['id'] ?? null,
                        'username' => $caller['username'] ?? null,
                        'displayName' => $caller['displayName'] ?? null,
                        'meta' => ['process_id' => $apProcess, 'param_id' => $apParam],
                    ]);
                } catch (Throwable $e) { /* ignore audit errors */ }
                ppcl_err('Invalid engineer credentials or no override permission', 401);
            }
            /* The approver is never the caller (David, 2026-10-14): the run page refuses an engineer approving their
               own reading (inc/ppcl_execute.php ppcl_exe_action_approve) and registration ignores such an approval
               (ppcl_exe_approval_valid) - this issued one. Refused and audited like a failed check. */
            if ((string)$mapped['id'] === (string)($caller['id'] ?? '')) {
                try {
                    ppcl_audit_log($pdo, [
                        'action' => 'override.verify_fail', 'entityType' => 'override', 'entityId' => $username, 'entityLabel' => $username,
                        'summary' => ($caller['username'] ?? 'user') . ' tried to approve their own reading of ' . $apParam,
                        'userId' => $caller['id'] ?? null, 'username' => $caller['username'] ?? null, 'displayName' => $caller['displayName'] ?? null,
                        'meta' => ['process_id' => $apProcess, 'param_id' => $apParam, 'self' => true],
                    ]);
                } catch (Throwable $e) { /* ignore audit errors */ }
                ppcl_err('You cannot approve your own reading. Ask another engineer.', 422);
            }

            $approver = [
                'id' => $mapped['id'],
                'username' => $mapped['username'],
                'displayName' => $mapped['displayName'],
                'role' => $mapped['role'],
            ];
            /* the record may claim this approval only through this signed token, for this caller and reading */
            require_once dirname(__DIR__, 2) . '/inc/ppcl_override.php';
            $approval = ppcl_approval_issue($approver, (string)($caller['id'] ?? ''), $apProcess, $apParam, $apValue);
            /* audited here: the studio's own audit push is refused for operators (it needs ppcl.config.edit) */
            ppcl_audit_log($pdo, [
                'action' => 'override.approve', 'entityType' => 'override', 'entityId' => $apProcess . '/' . $apParam,
                'entityLabel' => $apParam, 'newValue' => ppcl_approval_value($apValue),
                'summary' => $approver['username'] . ' approved the out-of-limit value ' . ppcl_approval_value($apValue)
                           . ' of parameter ' . $apParam . ' for ' . ($caller['username'] ?? 'user'),
                'userId' => $caller['id'] ?? null, 'username' => $caller['username'] ?? null,
                'displayName' => $caller['displayName'] ?? null,
                'meta' => ['approver_id' => $approver['id'], 'approver' => $approver['username'], 'process_id' => $apProcess],
            ]);
            ppcl_ok(['approver' => $approver, 'approval' => $approval]);
        }

        ppcl_err('Unknown action');
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
