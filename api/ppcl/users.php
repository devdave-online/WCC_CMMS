<?php
/**
 * PPCL users API
 * GET  — list CMMS users (mapped PPCL roles)
 * PATCH — optional ppcl_role override / password reset on `users`
 * POST/DELETE — rejected (accounts live in CMMS)
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    /* accounts are People & Competence's (0058): CMMS manage_users, never a module key or token */
    $actor = ppcl_require_login();
    if (!can('manage_users')) {
        ppcl_err('Accounts are managed in People & Competence (needs manage_users).', 403);
    }

    if ($method === 'GET') {
        ppcl_ok(['users' => ppcl_list_cmms_users($pdo)]);
    }

    if ($method === 'POST') {
        ppcl_err('User management is centralized in CMMS. Create accounts in the Admin panel.', 403);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $input = ppcl_json_input();
        $id = trim((string)($input['id'] ?? ''));
        if ($id === '') ppcl_err('User id required');
        $row = ppcl_cmms_find_by_id($pdo, $id);
        if (!$row) ppcl_err('User not found', 404);

        $mapped = ppcl_user_from_cmms_row($row);
        if (array_key_exists('role', $input)) {
            ppcl_err('Roles and permissions are managed in People & Competence: Roles & permissions.', 403);
        }
        $sets = [];
        $vals = [];
        if (!empty($input['password'])) {
            /* this writes the person's ONE password (users.password_hash): the People page's rule applies -
               reset_passwords, and a change forced at next sign-in. It needed only the module's user
               permission and never forced a change (2026-10-12). */
            if (!function_exists('can')) { require_once dirname(__DIR__, 2) . '/rbac.php'; }
            if (!can('reset_passwords')) ppcl_err('Setting a password needs the reset-passwords permission (People page).', 403);
            if (strlen((string)$input['password']) < 8) ppcl_err('Password must be at least 8 characters');
            $sets[] = 'password_hash = ?';
            $vals[] = password_hash((string)$input['password'], PASSWORD_DEFAULT);
            $sets[] = 'must_change_password = 1';
            /* paired companion phones go with the old password (inc/devices.php) */
            require_once dirname(__DIR__, 2) . '/inc/devices.php';
            wcc_device_revoke_all($pdo, (int)$row['user_id'], (int)($_SESSION['user_id'] ?? 0), 'Password set on the ppcl user screen');
            $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppcl\' AND user_id = ?')->execute([(string)$row['user_id']]);
        }
        if ($sets === []) {
            ppcl_ok(['message' => 'No changes']);
        }
        $vals[] = $row['user_id'];
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE user_id = ?')->execute($vals);

        ppcl_audit_log($pdo, [
            'userId' => $actor['id'],
            'username' => $actor['username'],
            'displayName' => $actor['displayName'],
            'action' => 'user.update',
            'entityType' => 'user',
            'entityId' => (string)$row['user_id'],
            'entityLabel' => $row['username'],
            'summary' => "{$actor['username']} updated CMMS user “{$row['username']}”",
        ]);
        ppcl_ok(['message' => 'User updated']);
    }

    if ($method === 'DELETE') {
        ppcl_err('User management is centralized in CMMS. Deactivate accounts in the Admin panel.', 403);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
