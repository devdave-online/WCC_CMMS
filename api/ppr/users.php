<?php
require_once __DIR__ . '/db.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    /* accounts are People & Competence's (0058): CMMS manage_users, not a module key - and an API key or module
       token never holds it */
    $actor = ppr_require_login();
    if (!can('manage_users')) {
        ppr_err('Accounts are managed in People & Competence (needs manage_users).', 403);
    }

    if ($method === 'GET') {
        ppr_ok(['users' => ppr_list_cmms_users($pdo)]);
    }

    if ($method === 'POST') {
        ppr_err('User management is centralized in CMMS. Create accounts in the Admin panel.', 403);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $input = ppr_json_input();
        $id = (string)($input['id'] ?? '');
        if ($id === '') ppr_err('id required');
        $row = ppr_cmms_find_by_id($pdo, $id);
        if (!$row) ppr_err('User not found', 404);

        $mapped = ppr_user_from_cmms_row($row);
        if (array_key_exists('role', $input)) {
            ppr_err('Roles and permissions are managed in People & Competence: Roles & permissions.', 403);
        }
        /* the PPR project scope through the People page's rule (inc/user_access.php, DR-07 A8): known projects only,
           audited as access.user_override - this wrote any id it was sent, and only the module's own log knew */
        $scopeSaved = false;
        if (array_key_exists('projectIds', $input) || array_key_exists('allProjects', $input) || array_key_exists('noProjects', $input)) {
            require_once dirname(__DIR__, 2) . '/inc/user_access.php';
            $enc = ppr_encode_project_ids_input($input);
            $ids = $enc === null ? [] : (array)json_decode($enc, true);
            $acc = wcc_user_set_ppr_scope($pdo, (int)$row['user_id'], $enc === null ? 'all' : ($ids === [] ? 'none' : 'chosen'), $ids, ' (PPR users API)');
            if (!$acc['ok']) ppr_err(wcc_access_error_text($acc), 422);
            $scopeSaved = true;
        }

        $sets = [];
        $vals = [];
        if (!empty($input['password'])) {
            /* this writes the person's ONE password (users.password_hash): the People page's rule applies -
               reset_passwords, and a change forced at next sign-in. It needed only the module's user
               permission and never forced a change (2026-10-12). */
            if (!function_exists('can')) { require_once dirname(__DIR__, 2) . '/rbac.php'; }
            if (!can('reset_passwords')) ppr_err('Setting a password needs the reset-passwords permission (People page).', 403);
            if (strlen((string)$input['password']) < 8) ppr_err('Password must be at least 8 characters');
            $sets[] = 'password_hash = ?';
            $vals[] = password_hash((string)$input['password'], PASSWORD_DEFAULT);
            $sets[] = 'must_change_password = 1';
            /* paired companion phones go with the old password (inc/devices.php) */
            require_once dirname(__DIR__, 2) . '/inc/devices.php';
            wcc_device_revoke_all($pdo, (int)$row['user_id'], (int)($_SESSION['user_id'] ?? 0), 'Password set on the ppr user screen');
            $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppr\' AND user_id = ?')->execute([(string)$row['user_id']]);
        }
        if ($sets === []) {
            ppr_ok(['message' => $scopeSaved ? 'Updated' : 'No changes']);
        }
        $vals[] = $row['user_id'];
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE user_id = ?')->execute($vals);

        ppr_audit_log($pdo, [
            'action' => !empty($input['password']) ? 'user.password_reset' : 'user.update',
            'entityType' => 'user',
            'entityId' => (string)$row['user_id'],
            'entityLabel' => $row['username'],
            'summary' => "{$actor['username']} updated CMMS user {$row['username']}" . (!empty($input['password']) ? ' (password changed)' : ''),
            'userId' => $actor['id'],
            'username' => $actor['username'],
            'displayName' => $actor['displayName'],
        ]);
        ppr_ok(['message' => !empty($input['password']) ? 'Password reset' : 'Updated']);
    }

    if ($method === 'DELETE') {
        ppr_err('User management is centralized in CMMS. Deactivate accounts in the Admin panel.', 403);
    }

    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
