<?php
/**
 * Users Resource Handler
 *
 * The writes follow the People page (_pcm/people.php), branch by branch (audited 2026-10-12):
 *   POST    creates the way create_user does (people.php:177-261): the role must exist, status comes
 *           from the enum, a username/badge/email that is already used is named, a badge is generated
 *           when none is given, and the account gets a ONE-TIME random password with
 *           must_change_password = 1. That password is returned once, in place of the People page's
 *           one-time flash. This route used to store a password the CALLER chose, which the person never
 *           had to change, and accepted any role number, including one with no role row.
 *   PUT     edits the profile fields save_user edits (people.php:325-436), with the same checks: role
 *           from get_all_roles(), status from the enum, no change that leaves nobody holding
 *           manage_users (wcc_admin_lockout_reason), and a role change clears the person's own
 *           permission exceptions. 'password' is refused. A reset is {"reset_password": true}: it needs
 *           reset_passwords and issues a temporary password, like the page's Reset button
 *           (people.php:264-284). This route used to set anyone's password, including an
 *           administrator's, under manage_users alone, with no audit row and no forced change.
 *   DELETE  deletes the way delete_user does (people.php:446-510): needs delete_users, never your own
 *           account, never the last administrator, and never a person that purchase orders or work
 *           orders point at (deactivate instead). It used to hard-delete anyone under manage_users.
 */

/* the one-time temporary password - the same function the People page uses */
require_once __DIR__ . '/../../../inc/signin.php';
require_once __DIR__ . '/../../../inc/user_access.php';   /* a person's role and exceptions: the People page's one writer (DR-07 A8) */

/* The public demo blocks these actions on the People page (people.php:24-35). The same switch and the
   same function block them here. v1 had no demo guard at all, so on the showcase a visitor with the demo
   login could delete or take over accounts through REST (2026-10-12). */
function v1_users_demo_guard(string $what): void {
    require_once __DIR__ . '/../../../inc/demo_mode.php';
    if (wcc_demo_mode()) {
        wcc_demo_block($what);
    }
}

/** A free-text field from the body: trimmed, and '' or null become NULL, as on the page (people.php:201-203, :370). */
function v1_users_text(array $input, string $key): ?string {
    $v = $input[$key] ?? null;
    if ($v !== null && !is_scalar($v)) {
        api_error("'$key' must be a string", 422);
    }
    $v = trim((string)$v);
    return $v === '' ? null : $v;
}

/** The role must be a row of role_definitions, the same list the page validates against and offers (people.php:235, :340). */
function v1_users_role($v): int {
    /* a role a PERSON may hold (DR-07 A8): never the System Agent role - agents are made on Agent access */
    $roles = wcc_access_person_roles();
    $lvl = (is_int($v) || (is_string($v) && ctype_digit($v))) ? (int)$v : 0;
    if ($lvl === WCC_AGENT_ROLE) {
        api_error('role_level ' . WCC_AGENT_ROLE . ' is the System Agent role: agent accounts are made on Agent access, not given to a person', 422);
    }
    if (!array_key_exists($lvl, $roles)) {
        api_error('role_level must be one of: ' . implode(', ', array_keys($roles)), 422);
    }
    return $lvl;
}

/**
 * permission_exceptions (DR-07 A8, "same rules as the page"): the person's exceptions as {permission: true|false} - the
 * whole set, as the People page's grid sends it; a key equal to the role's default is no exception and is dropped.
 * Unknown keys and non-boolean values are refused by name. @return array<string,bool>
 */
function v1_users_exceptions($v): array {
    if (!is_array($v) || ($v !== [] && array_is_list($v))) {
        api_error('permission_exceptions must be an object {"permission_key": true|false}', 422);
    }
    $out = [];
    foreach ($v as $k => $on) {
        if (!isset(PERMISSION_LABELS[$k])) {
            api_error("permission_exceptions: '$k' is not a permission", 422);
        }
        if (!is_bool($on)) {
            api_error("permission_exceptions: '$k' must be true or false", 422);
        }
        $out[$k] = $on;
    }
    return $out;
}

/* users.status is enum('active','inactive','pending'). Without STRICT_TRANS_TABLES a value outside it is
   coerced to '' and then refused by chk_users_status with a 500, so it is refused here first, by name. */
function v1_users_status($v): string {
    if (!is_string($v) || !in_array($v, ['active', 'inactive', 'pending'], true)) {
        api_error('status must be one of: active, inactive, pending', 422);
    }
    return (string)$v;
}

/** Name the value that is already taken (people.php:216-227). When editing, the person's own row does not count. */
function v1_users_refuse_taken(PDO $pdo, string $col, ?string $v, int $exceptId = 0): void {
    if ($v === null) {
        return;
    }
    $label = ['username' => 'username', 'badge_number' => 'badge number', 'email' => 'email address'][$col];
    if ($col === 'email') {
        $dup = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
        $dup->execute([$v, $exceptId]);
        $taken = (bool)$dup->fetchColumn();
    } else {
        require_once __DIR__ . '/../../../inc/signin.php';
        $taken = wcc_login_name_taken($pdo, $v, $exceptId);   /* a sign-in name: neither another username nor another badge (2026-10-28) */
    }
    if ($taken) {
        api_error("That $label is already used by another account", 409);
    }
}

function handle_users($method, $id, $input) {
    global $pdo;
    $input = is_array($input) ? $input : [];

    switch ($method) {
        case 'GET':
            if ($id) {
                require_api_perm('manage_users');
                $stmt = $pdo->prepare("SELECT user_id, username, badge_number, role_level, email, full_name, status, workshop_id, created_at, last_login FROM users WHERE user_id = ?");
                $stmt->execute([$id]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$user) api_error('User not found', 404);
                api_response(true, $user);
            } else {
                require_api_perm('manage_users');
                list($page, $per_page, $offset) = get_pagination();
                $status = $_GET['status'] ?? null;
                $sql = "SELECT user_id, username, badge_number, role_level, email, full_name, status, workshop_id, created_at, last_login FROM users WHERE 1=1";
                $params = [];
                if ($status) {
                    $sql .= " AND status = ?";
                    $params[] = $status;
                }
                $sql .= " ORDER BY user_id ASC LIMIT ? OFFSET ?";
                $params[] = $per_page;
                $params[] = $offset;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $meta = ['page' => $page, 'per_page' => $per_page, 'returned' => count($users)];
                api_response(true, $users, '', 200, $meta);
            }
            break;

        case 'POST':
            require_api_perm('manage_users');
            v1_users_demo_guard('Creating users');
            if (array_key_exists('password', $input)) {
                api_error("'password' cannot be chosen: the account gets a one-time temporary password, returned once in this "
                    . 'response, which the person must change at first sign-in (as on the People page)', 422);
            }
            $username = v1_users_text($input, 'username');
            if ($username === null) {
                api_error('username is required');
            }
            $email = v1_users_text($input, 'email');
            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                api_error('email is not a valid address', 422);
            }
            $badge = v1_users_text($input, 'badge_number');
            if ($badge === null) {
                // people.php:180-183 - the page generates a badge when the field is left blank
                $badge = 'IB-' . str_pad((string)rand(10000, 99999), 5, '0', STR_PAD_LEFT);
            }
            foreach (['username' => $username, 'badge_number' => $badge, 'email' => $email] as $col => $v) {
                v1_users_refuse_taken($pdo, $col, $v);
            }
            $status = array_key_exists('status', $input) ? v1_users_status($input['status']) : 'active';
            $role = v1_users_role($input['role_level'] ?? 1);   // the page's default is 1, validated like any other

            $temp = wcc_generate_temp_password();
            $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, role_level, badge_number, email, full_name, status, must_change_password) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([
                $username,
                password_hash($temp, PASSWORD_DEFAULT),
                $role,
                $badge,
                $email,
                v1_users_text($input, 'full_name'),
                $status
            ]);
            $newId = $pdo->lastInsertId();
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('user.create', 'user', (string)$newId, null,
                ['username' => $username, 'role_level' => $role, 'status' => $status, 'badge_number' => $badge],
                'Created via REST v1; temporary password issued');
            api_response(true, [
                'user_id'              => $newId,
                'username'             => $username,
                'badge_number'         => $badge,
                'temporary_password'   => $temp,   // shown once, as the page's flash is; only its hash is stored
                'must_change_password' => true
            ], 'User created', 201);
            break;

        case 'PUT':
        case 'PATCH':
            require_api_perm('manage_users');
            $uid = (int)$id;
            if ($uid <= 0) api_error('User ID required');
            if (array_key_exists('password', $input)) {
                api_error("'password' cannot be set here: send {\"reset_password\": true} on its own (needs reset_passwords) to "
                    . 'issue a one-time temporary password the person must change at next sign-in, like the People page\'s Reset', 422);
            }

            if (array_key_exists('reset_password', $input)) {
                // people.php:264-284 - a separate action on the page, with its own permission
                require_api_perm('reset_passwords');
                v1_users_demo_guard('Resetting passwords');
                if ($input['reset_password'] !== true || count($input) !== 1) {
                    api_error('Send {"reset_password": true} on its own: a reset and a profile edit are separate actions', 422);
                }
                $who = $pdo->prepare('SELECT username FROM users WHERE user_id = ?');
                $who->execute([$uid]);
                $uname = $who->fetchColumn();
                if ($uname === false) api_error('User not found', 404);
                $temp = wcc_generate_temp_password();
                $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1 WHERE user_id = ?")
                    ->execute([password_hash($temp, PASSWORD_DEFAULT), $uid]);
                /* paired companion phones go with the old password (inc/devices.php) */
                require_once __DIR__ . '/../../../inc/devices.php';
                wcc_device_revoke_all($pdo, $uid, (int)($_SESSION['user_id'] ?? 0), 'Password reset via REST v1');
                require_once __DIR__ . '/../../../inc/audit.php';
                wcc_audit_log('user.password_reset', 'user', (string)$uid, null, ['must_change_password' => 1],
                    'Temporary password issued via REST v1');
                api_response(true, [
                    'user_id'              => $uid,
                    'username'             => (string)$uname,
                    'temporary_password'   => $temp,
                    'must_change_password' => true
                ], 'Password reset');
            }

            v1_users_demo_guard('Editing user accounts');
            $cur = $pdo->prepare("SELECT role_level, permissions_json, status, email, full_name, phone, notes, badge_number, workshop_id FROM users WHERE user_id = ?");
            $cur->execute([$uid]);
            $before = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$before) api_error('User not found', 404);

            $set = [];
            foreach (['email', 'full_name', 'phone', 'notes', 'badge_number'] as $f) {
                if (array_key_exists($f, $input)) {
                    $set[$f] = v1_users_text($input, $f);
                }
            }
            if (array_key_exists('workshop_id', $input)) {   /* OP-99 F: the People page's rule */
                $wsChecked = wcc_user_workshop_check($pdo, $input['workshop_id'], isset($before['workshop_id']) ? (int)$before['workshop_id'] : null);
                if (!$wsChecked['ok']) api_error('workshop_id must be the id of a workshop, or null', 422);
                $set['workshop_id'] = $wsChecked['workshop'];
            }
            if (array_key_exists('status', $input)) $set['status'] = v1_users_status($input['status']);
            if (array_key_exists('role_level', $input)) $set['role_level'] = v1_users_role($input['role_level']);
            $exceptions = array_key_exists('permission_exceptions', $input) ? v1_users_exceptions($input['permission_exceptions']) : null;
            if (!$set && $exceptions === null) {
                api_error('No fields to update (editable: role_level, permission_exceptions, status, email, full_name, phone, notes, badge_number, workshop_id; or reset_password)');
            }
            if (isset($set['email']) && filter_var($set['email'], FILTER_VALIDATE_EMAIL) === false) {
                api_error('email is not a valid address', 422);
            }
            v1_users_refuse_taken($pdo, 'email', $set['email'] ?? null, $uid);
            v1_users_refuse_taken($pdo, 'badge_number', $set['badge_number'] ?? null, $uid);

            $oldRole = (int)$before['role_level'];
            $newRole = $set['role_level'] ?? $oldRole;
            unset($set['role_level']);   /* the role and the exceptions go through the one access writer below (DR-07 A8) */
            if (($newRole !== $oldRole || $exceptions !== null) && $oldRole === WCC_AGENT_ROLE) {
                api_error('This is an agent account: its access is managed on Agent access', 409);
            }
            /* what the row WOULD hold: a new role clears the exceptions (the PPR scope stays) unless new ones are sent */
            $reserved = wcc_access_reserved_slice(wcc_access_decode_json($before['permissions_json'] ?? null));
            $newJson = $exceptions !== null
                ? wcc_access_encode_user_json(array_filter($exceptions, static fn($on, $k) => $on !== !empty(get_role_permissions($newRole)[$k]), ARRAY_FILTER_USE_BOTH), $reserved)
                : ($newRole !== $oldRole ? wcc_access_encode_user_json([], $reserved) : (($before['permissions_json'] ?? '') !== '' ? (string)$before['permissions_json'] : null));

            /* people.php:346-367: deactivating the last administrator, or moving it to a role without
               manage_users, locks everyone out just as deleting it would. The question is asked about what
               the row WOULD become, so the exceptions a role change clears are left out
               (as batch_change_role does at people.php:78-85). */
            $newStatus = $set['status'] ?? (string)$before['status'];
            $wouldLoseAdmin = strtolower(trim($newStatus)) !== 'active'
                || empty(wcc_get_permissions($newRole, $newJson)['manage_users']);
            if ($wouldLoseAdmin) {
                $lockout = wcc_admin_lockout_reason($pdo, [$uid]);
                if ($lockout !== null) api_error($lockout, 409);
            }

            $norm = static fn($v) => $v === null ? null : (string)$v;
            $changed = array_filter($set, static fn($v, $k) => $norm($v) !== $norm($before[$k] ?? null), ARRAY_FILTER_USE_BOTH);
            $accessAsked = $newRole !== $oldRole || $exceptions !== null;
            if (!$changed && !$accessAsked) api_response(true, null, 'Nothing to change');
            $pdo->beginTransaction();   /* the profile and the access land together, or neither */
            try {
                if ($changed) {
                    $sql = 'UPDATE users SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($changed))) . ' WHERE user_id = ?';
                    $pdo->prepare($sql)->execute([...array_values($changed), $uid]);
                    // people.php writes the same action; the REST row also carries what changed
                    require_once __DIR__ . '/../../../inc/audit.php';
                    wcc_audit_log('user.update', 'user', (string)$uid, array_intersect_key($before, $changed), $changed, 'Profile updated via REST v1');
                }
                $acc = $accessAsked ? wcc_user_save_access($pdo, $uid, $newRole, $exceptions, ' (REST v1)') : ['ok' => true, 'changed' => false];
                if (!$acc['ok']) {
                    $pdo->rollBack();
                    api_error(wcc_access_error_text($acc), $acc['error'] === 'lockout' ? 409 : 422);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            if (!$changed && empty($acc['changed'])) api_response(true, null, 'Nothing to change');
            api_response(true, null, 'User updated');
            break;

        case 'DELETE':
            require_api_perm('manage_users');   // the People page's own gate (people.php:10)
            require_api_perm('delete_users');   // and the delete's (people.php:449)
            v1_users_demo_guard('Deleting users');
            $uid = (int)$id;
            if ($uid <= 0) api_error('User ID required');
            if ($uid === (int)($_SESSION['user_id'] ?? 0)) {
                api_error('You cannot delete your own account', 409);
            }
            $tstmt = $pdo->prepare("SELECT username, role_level, status FROM users WHERE user_id = ?");
            $tstmt->execute([$uid]);
            $target = $tstmt->fetch(PDO::FETCH_ASSOC);
            if (!$target) api_error('User not found', 404);

            /* people.php:475-483 - never the last account that can administer this installation, asked by
               PERMISSION: role_level is an identifier, not a rank */
            $lockout = wcc_admin_lockout_reason($pdo, [$uid]);
            if ($lockout !== null) api_error($lockout, 409);

            // people.php's guard - records that would lose their author or assignee: deactivate instead. The same count,
            // failing closed (inc/batch_rules.php): a count that cannot be made refuses the delete instead of reading 0.
            require_once __DIR__ . '/../../../inc/batch_rules.php';
            $refs = wcc_user_linked_records($pdo, $uid);
            if ($refs === null) {
                api_error('The records linked to this person could not be checked, so nothing was deleted. Try again; the server log says why.', 503);
            }
            $deactivate = 'deactivate the account instead: PATCH /users/' . $uid . ' {"status": "inactive"}';
            if ($refs > 0) {
                api_error("This person is linked to $refs record(s) - purchase orders, work orders, training assignments or signatures; $deactivate", 409);
            }
            try {
                $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$uid]);
            } catch (PDOException $e) {
                api_error("This person is still referenced by other records; $deactivate", 409);
            }
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('user.delete', 'user', (string)$uid, $target, null, 'Deleted user ' . $target['username'] . ' via REST v1');
            api_response(true, null, 'User deleted');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
