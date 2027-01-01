<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
if (isset($_COOKIE['wcc-lighthouse']) && extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}
require_perm('manage_users');
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../rbac.php';

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/techident.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/batch_rules.php';   /* the rules the single and the batch actions share (OP-60) */

// Public demo: the RBAC console stays fully browsable — the permission matrix is
// one of the things worth showing — but account changes are blocked. Otherwise a
// visitor could delete the demo accounts, reset a password and lock everyone out,
// or mint themselves an admin login. Enforced server-side, not by hiding buttons.
// The batch bar's actions are listed with the single ones they repeat: they post JSON,
// which the guard reads too since OP-60 (it read the form only, so both walked past).
wcc_demo_guard_post(
    [   // matched on the 'action' of the form or of the JSON body
        'create_user'                => 'Creating users',
        'delete_user'                => 'Deleting users',
        'batch_delete_users'         => 'Deleting users',
        'save_user'                  => 'Editing user accounts',
        'batch_change_role'          => 'Changing user roles',
        'reset_permissions'          => 'Resetting permissions',
        'save_registration_config'   => 'Changing the registration configuration',
        'reset_passcode'             => 'Resetting picture passcodes',
    ],
    [   // matched on the mere presence of a POST key (flag-triggered handlers)
        'trigger_reset_password'     => 'Resetting passwords',
    ]
);

$pdo = get_wcc_db_connection();

/* The one-time temporary password for new accounts and resets: wcc_generate_temp_password() in
   inc/signin.php, shared with REST v1 since 2026-10-12. Shown once to the admin (session flash); the
   person is forced to change it at first sign-in. */
require_once __DIR__ . '/../inc/signin.php';

try {
    require_once __DIR__ . '/../inc/user_access.php';   /* DR-07 A8: role, exceptions and PPR scope - one writer */

    // --- Batch JSON Handlers ---
    $contentType = isset($_SERVER["CONTENT_TYPE"]) ? trim((string)$_SERVER["CONTENT_TYPE"]) : '';
    if (strpos($contentType, 'application/json') !== false) {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (isset($input['action']) && $input['action'] === 'batch_change_role') {
            if (!isset($input['csrf']) || !is_string($input['csrf']) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $input['csrf'])) {
                http_response_code(403); exit;
            }
            header('Content-Type: application/json');
            $target_role = (int)($input['role_level'] ?? 0);
            $user_ids = wcc_batch_ids($input['user_ids'] ?? null);

            /* The same two questions the single-user save asks (release check R17: this path had
               neither, so one request could move every administrator to Operator and lock the whole
               installation out). A role that does not exist is refused rather than written. */
            $roleErr = wcc_access_role_error($target_role);   /* DR-07 A8: a role of role_definitions, never the agent role */
            if ($roleErr !== null) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => $roleErr === 'unknown_role' ? __('admin.users.batch_role_unknown') : wcc_access_error_text(['error' => $roleErr])]);
                exit;
            }
            $losing = [];
            foreach ($user_ids as $uid) {
                $st = $pdo->prepare('SELECT permissions_json FROM users WHERE user_id = ?');
                $st->execute([$uid]);
                $reserved = wcc_access_reserved_slice(wcc_access_decode_json((string)$st->fetchColumn()));
                $after = wcc_get_permissions($target_role, wcc_access_encode_user_json([], $reserved));
                if (empty($after['manage_users'])) { $losing[] = $uid; }
            }
            $lockout = $losing ? wcc_admin_lockout_reason($pdo, $losing) : null;
            if ($lockout !== null) {
                http_response_code(409);
                echo json_encode(['status' => 'error', 'message' => $lockout]);
                exit;
            }
            $changed = 0;
            if (count($user_ids) > 0) {
                /* one audit row per account, as the single save writes one (OP-60: the batch wrote none) */
                $pdo->beginTransaction();
                $refused = null;
                foreach ($user_ids as $uid) {
                    /* the one access writer (DR-07 A8): an agent account in the selection refuses the whole batch */
                    $acc = wcc_user_save_access($pdo, $uid, $target_role, null, ' (batch)');
                    if (!$acc['ok'] && $acc['error'] !== 'gone') { $refused = $acc; break; }
                    if ($acc['changed']) { $changed++; }
                }
                if ($refused !== null) {
                    $pdo->rollBack();
                    http_response_code(409);
                    echo json_encode(['status' => 'error', 'message' => wcc_access_error_text($refused)]);
                    exit;
                }
                $pdo->commit();
            }
            echo json_encode(['status' => 'success', 'changed' => $changed]);
            exit;
        }

        /* Batch delete: exactly the single delete's checks (OP-60). The REQUEST needs delete_users, as the single
           delete does - this used to delete with manage_users alone. Each ACCOUNT then gets the single delete's
           questions, in its order and with its messages (wcc_user_delete_refusal): not yourself (this deleted its
           own author), not the last administrator, nothing that still owns records. An account that fails one is
           skipped and named in the answer; the others go, each with its audit row (this wrote none). */
        if (isset($input['action']) && $input['action'] === 'batch_delete_users') {
            if (!isset($input['csrf']) || !is_string($input['csrf']) || !hash_equals((string)($_SESSION['csrf_token'] ?? ''), $input['csrf'])) {
                http_response_code(403); exit;
            }
            header('Content-Type: application/json');
            if (!can(WCC_USER_DELETE_PERM)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => __('mgmt.users.err_no_delete_perm')]);
                exit;
            }
            $user_ids = wcc_batch_ids($input['user_ids'] ?? null);
            if ($user_ids === []) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => __('pcm.people.batch_none_selected')]);
                exit;
            }
            $actor = (int)($_SESSION['user_id'] ?? 0);
            $deleted = 0;
            $skipped = [];
            $nameOf = $pdo->prepare('SELECT username FROM users WHERE user_id = ?');
            $pdo->beginTransaction();
            foreach ($user_ids as $uid) {
                $nameOf->execute([$uid]);
                $uname = (string)($nameOf->fetchColumn() ?: '');
                /* asked inside the transaction, so the last-administrator question sees the accounts this batch
                   already deleted */
                $why = wcc_user_delete_refusal($pdo, $actor, $uid);
                if ($why === null) {
                    try {
                        if (wcc_user_delete($pdo, $uid, ' (batch)') !== null) { $deleted++; continue; }
                        $why = __('mgmt.users.err_user_not_found');
                    } catch (PDOException $e) {
                        $why = __('mgmt.users.err_still_referenced');
                    }
                }
                $skipped[] = ['id' => $uid, 'name' => $uname, 'reason' => $why];
            }
            $pdo->commit();
            echo json_encode(['status' => 'success', 'deleted' => $deleted, 'skipped' => $skipped,
                              'notice' => wcc_batch_skipped_notice('pcm.people.batch_not_deleted', $skipped)]);
            exit;
        }
    }

    // All state-changing POSTs require CSRF (forms + JS-built form posts).
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require($_POST['csrf'] ?? null);
    }

    // Load registration config
    $configStmt = $pdo->query("SELECT * FROM user_registration_config ORDER BY display_order, id");
    $regConfig = [];
    foreach ($configStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $regConfig[$row['field_name']] = $row;
    }

    // Load current role definitions (editable presets)
    $roleDefs = [];
    try {
        $roleRows = $pdo->query("SELECT * FROM role_definitions ORDER BY role_level")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($roleRows as $r) {
            $roleDefs[(int)$r['role_level']] = [
                'name' => $r['name'],
                'permissions' => json_decode($r['permissions_json'] ?? '{}', true) ?: []
            ];
        }
    } catch (Exception $e) {
        // table may not exist yet — will fall back in UI
    }

    // Handle config save from Registration Configurator
    if (isset($_POST['action']) && $_POST['action'] === 'save_registration_config') {
        foreach ($_POST['config'] ?? [] as $field => $data) {
            $is_enabled = isset($data['enabled']) ? 1 : 0;
            $is_required = isset($data['required']) ? 1 : 0;
            $pdo->prepare("UPDATE user_registration_config SET is_enabled = ?, is_required = ? WHERE field_name = ?")
                ->execute([$is_enabled, $is_required, $field]);
        }
        header("Location: people.php?config_saved=1");
        exit;
    }

    // Handle new user creation - respect config, use defaults for missing
    if (isset($_POST['action']) && $_POST['action'] === 'create_user') {
        $username = trim($_POST['username'] ?? '');
        $badge = trim($_POST['badge_number'] ?? '');
        if (empty($badge)) {
            // Generate default if not provided
            $badge = 'IB-' . str_pad((string)rand(10000, 99999), 5, '0', STR_PAD_LEFT);
        }

        $data = [];
        /* `status` is deliberately NOT in this list. These are free-text columns, and an omitted
           one is filled with the placeholder 'N/A' or 'TBD' - which is fine for a phone number
           and impossible for an enum. users.status is enum('active','inactive','pending'), so
           'N/A' was coerced to '' by MariaDB (no STRICT_TRANS_TABLES here) and then refused by
           chk_users_status, which is why creating a user answered 422 "One of the values is not
           allowed for that field". Before that CHECK constraint existed the row would have been
           written with status = '' and login.php's status gate would have refused the new account
           at sign-in, silently, forever. */
        $fields = ['email', 'full_name', 'phone', 'department', 'workshop_id', 'notes'];
        /* A field left out stays EMPTY (NULL). It used to be filled with the placeholder 'N/A' (field
           switched off) or 'TBD' (switched on, left blank) - and users.email is UNIQUE, so the SECOND
           account created without an address failed on a duplicate 'N/A' (HTTP 409). A fresh install
           ships no registration settings, so an admin could create exactly one account from this form.
           The same 'N/A' then sat in the edit panel's <input type="email">, and the browser refused to
           save that person's profile at all. */
        foreach ($fields as $f) {
            $val = trim((string)($_POST[$f] ?? ''));
            $data[$f] = $val === '' ? null : $val;
        }
        $wsChecked = wcc_user_workshop_check($pdo, $data['workshop_id']);   /* OP-99 F: one rule for the create and the save */
        if (!$wsChecked['ok']) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.unknown_workshop')];
            header('Location: people.php');
            exit;
        }
        $data['workshop_id'] = $wsChecked['workshop'];
        if ($data['email'] !== null && filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.invalid_email')];
            header('Location: people.php');
            exit;
        }
        if ($username === '') {   /* the form requires it; the server did not */
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.username_required')];
            header('Location: people.php');
            exit;
        }
        /* say WHICH value is taken, instead of the generic "not saved" the constraint error produced */
        require_once __DIR__ . '/../inc/signin.php';
        foreach (['username' => $username, 'badge_number' => $badge, 'email' => $data['email']] as $col => $v) {
            if ($v === null) { continue; }   /* a blank e-mail was turned into null above; username and badge are never blank here */
            if ($col === 'email') {
                $dup = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
                $dup->execute([$v]);
                $taken = (bool)$dup->fetchColumn();
            } else {
                $taken = wcc_login_name_taken($pdo, $v);   /* a sign-in name: neither another username nor another badge */
            }
            if ($taken) {
                $fieldKey = ['username' => 'pcm.people.field_username', 'badge_number' => 'pcm.people.field_badge', 'email' => 'pcm.people.field_email'][$col];
                $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.duplicate_account', ['field' => __($fieldKey)])];
                header('Location: people.php');
                exit;
            }
        }

        /* Validated against the column's own values, and defaulted to the column's own default.
           A value outside the enum is refused rather than coerced. */
        $status = trim((string)($_POST['status'] ?? ''));
        $data['status'] = in_array($status, ['active', 'inactive', 'pending'], true) ? $status : 'active';

        $role     = (int)($_POST['role_level'] ?? 1);
        if (wcc_access_role_error($role) !== null) {   /* DR-07 A8: agents are made on Agent access */
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.unknown_role')];
            header('Location: people.php');
            exit;
        }
        // One-time temporary password (never the fixed string "password").
        // Shown once via session flash so the admin can hand it to the user.
        $temp_plain = wcc_generate_temp_password();
        $pw         = password_hash($temp_plain, PASSWORD_DEFAULT);

        // New users inherit their role defaults purely. (Overrides are managed via edit)
        $perms_json = null;

        $stmt = $pdo->prepare("INSERT INTO users (username, badge_number, email, full_name, phone, department, password_hash, role_level, permissions_json, status, workshop_id, notes, must_change_password) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->execute([
            $username, $badge,
            $data['email'], $data['full_name'], $data['phone'], $data['department'],
            $pw, $role, $perms_json, $data['status'], $data['workshop_id'] ?: null, $data['notes'], 
        ]);
        wcc_audit_log('user.create', 'user', (string)$pdo->lastInsertId(), null, ['username' => $username, 'role_level' => $role], 'Account created on the People page');
        $_SESSION['wcc_temp_pw_flash'] = [
            'username' => $username,
            'password' => $temp_plain,
            'reason'   => 'created',
        ];
        header("Location: people.php?temp_pw=1");
        exit;
    }

    // Handle password reset
    if (isset($_POST['trigger_reset_password'])) {
        if (!can('reset_passwords')) {
            die(__e('mgmt.users.denied_reset_password'));
        }
        $edit_uid = (int)($_POST['edit_user_id'] ?? 0);
        if ($edit_uid > 0) {
            $temp_plain = wcc_generate_temp_password();
            $pw = password_hash($temp_plain, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 1 WHERE user_id = ?")
                ->execute([$pw, $edit_uid]);
            /* a reset means the old trust is gone: paired companion phones go with the old password */
            require_once __DIR__ . '/../inc/devices.php';
            wcc_device_revoke_all($pdo, $edit_uid, (int)$_SESSION['user_id'], 'Password reset by an administrator');
            wcc_audit_log('user.password_reset', 'user', (string)$edit_uid, null, null, 'Temporary password issued on the People page');   /* never the password */
            $uname = $pdo->prepare("SELECT username FROM users WHERE user_id = ?");
            $uname->execute([$edit_uid]);
            $_SESSION['wcc_temp_pw_flash'] = [
                'username' => (string)($uname->fetchColumn() ?: $edit_uid),
                'password' => $temp_plain,
                'reason'   => 'reset',
            ];
        }
        header("Location: people.php?temp_pw=1");
        exit;
    }

    // Reset a person's picture passcode (OP-99 E, David 2026-11-04): whoever manages accounts - this page's own gate
    if (isset($_POST['action']) && $_POST['action'] === 'reset_passcode') {
        $edit_uid = (int)($_POST['edit_user_id'] ?? 0);
        $who = wcc_access_row($pdo, $edit_uid, false);
        if ($who === null) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('mgmt.users.err_user_not_found')];
            header('Location: people.php');
            exit;
        }
        require_once __DIR__ . '/../inc/lite2fa_gate.php';
        $_SESSION['users_notice'] = wcc_lite2fa_reset($pdo, $edit_uid, ' on the People page')
            ? ['kind' => 'ok', 'text' => __('mgmt.users.passcode_reset_for', ['name' => (string)$who['username']])]
            : ['kind' => 'error', 'text' => __('mgmt.users.passcode_none_for', ['name' => (string)$who['username']])];
        header('Location: people.php?q=' . rawurlencode((string)$who['username']) . '&open=' . $edit_uid);
        exit;
    }

    // Handle API Key Generation
    if (isset($_POST['action']) && $_POST['action'] === 'generate_api_key') {
        $edit_uid = (int)($_POST['edit_user_id'] ?? 0);
        if ($edit_uid > 0 && (can('manage_users') || $edit_uid === (int)$_SESSION['user_id'])) {
            /* one issuing function for the page, Agent Access and REST v1 (inc/crypto.php) */
            require_once __DIR__ . '/../inc/crypto.php';
            $api_key_plain = wcc_issue_api_key($pdo, $edit_uid);
            if ($api_key_plain === null) { die(__e('common.access_denied')); }
                
            $uname = $pdo->prepare("SELECT username FROM users WHERE user_id = ?");
            $uname->execute([$edit_uid]);
            
            $_SESSION['wcc_temp_pw_flash'] = [
                'username' => (string)($uname->fetchColumn() ?: $edit_uid),
                'password' => $api_key_plain,
                'reason'   => 'api_key_generated',
            ];
            header("Location: people.php?api_key_generated=1");
            exit;
        }
        die(__e('common.access_denied'));
    }

    // Handle API Key Revocation
    if (isset($_POST['action']) && $_POST['action'] === 'revoke_api_key') {
        $edit_uid = (int)($_POST['edit_user_id'] ?? 0);
        if ($edit_uid > 0 && (can('manage_users') || $edit_uid === (int)$_SESSION['user_id'])) {
            require_once __DIR__ . '/../inc/crypto.php';
            wcc_revoke_api_key($pdo, $edit_uid);   /* audited (DR-07: the revoke left no record) */
            header("Location: people.php?api_key_revoked=1");
            exit;
        }
        die(__e('common.access_denied'));
    }

    // Handle full user save (profile + permissions) - industry standard inline editor
    if (isset($_POST['action']) && $_POST['action'] === 'save_user') {
        $edit_uid   = (int)($_POST['edit_user_id'] ?? 0);
        
        // Get current role before update (for override comparison)
        $edit_role  = (int)$pdo->query("SELECT role_level FROM users WHERE user_id = $edit_uid")->fetchColumn();

        // Profile fields + optional role change
        $email = trim($_POST['email'] ?? '');
        $full_name = trim($_POST['full_name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $status = $_POST['status'] ?? 'active';
        $notes = trim($_POST['notes'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $badge_number = trim($_POST['badge_number'] ?? '');
        $new_role_level = (int)($_POST['role_level'] ?? $edit_role);
        require_once __DIR__ . '/../inc/signin.php';
        if (wcc_login_name_taken($pdo, $badge_number, $edit_uid)) {   /* a sign-in name: neither another username nor another badge */
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.duplicate_account', ['field' => __('pcm.people.field_badge')])];
            header('Location: people.php');
            exit;
        }
        if (!in_array($status, ['active', 'inactive', 'pending'], true)) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.unknown_role')];
            header('Location: people.php');
            exit;
        }
        /* DR-07 A8: a new role must be one a person may hold (role_definitions, never the System Agent role), and an
           agent account keeps its role (Agent access manages it) */
        if ($new_role_level !== $edit_role) {
            $roleErr = $edit_role === WCC_AGENT_ROLE ? 'agent_account' : wcc_access_role_error($new_role_level);
            if ($roleErr !== null) {
                $_SESSION['users_notice'] = ['kind' => 'error', 'text' => wcc_access_error_text(['error' => $roleErr])];
                header('Location: people.php');
                exit;
            }
        }

        /* Deactivating the last administrator, or moving it to a role without manage_users, locks
           everyone out exactly as deleting it would - so the same question is asked here. The check
           runs against what the row WOULD become, not what it is. */
        $wouldLoseAdmin = false;
        if (strtolower(trim((string)$status)) !== 'active') {
            $wouldLoseAdmin = true;
        } else {
            /* asked about what the row WOULD be: a new role clears the person's exceptions (the PPR scope stays). This
               read the OLD exceptions, so a role change could demote the last administrator who held manage_users only
               as an exception (DR-07 A8). */
            $exception = $pdo->prepare('SELECT permissions_json FROM users WHERE user_id = ?');
            $exception->execute([$edit_uid]);
            $ownJson = (string)$exception->fetchColumn();
            $wouldJson = $new_role_level !== $edit_role
                ? wcc_access_encode_user_json([], wcc_access_reserved_slice(wcc_access_decode_json($ownJson)))
                : ($ownJson !== '' ? $ownJson : null);
            $wouldLoseAdmin = empty(wcc_get_permissions($new_role_level, $wouldJson)['manage_users']);
        }
        if ($wouldLoseAdmin) {
            $lockout = wcc_admin_lockout_reason($pdo, [$edit_uid]);
            if ($lockout !== null) {
                $_SESSION['users_notice'] = ['kind' => 'error', 'text' => $lockout];
                header('Location: people.php');
                exit;
            }
        }

        /* the row as it was, for the audit row's before/after (2026-10-21) */
        $profileCols = ['email', 'full_name', 'phone', 'status', 'notes', 'department', 'badge_number', 'workshop_id'];   /* the role: access.user_override */
        $pb = $pdo->prepare('SELECT ' . implode(', ', $profileCols) . ' FROM users WHERE user_id = ?');
        $pb->execute([$edit_uid]);
        $profileBefore = $pb->fetch(PDO::FETCH_ASSOC) ?: [];
        /* OP-99 F (David 2026-11-04): the workshop decides who hears of new tickets, so whoever manages accounts sets it here.
           Not sent = kept (a form from before this field, a caller that does not send it); empty = no workshop. */
        $workshop = isset($profileBefore['workshop_id']) ? (int)$profileBefore['workshop_id'] : null;
        if (isset($_POST['workshop_id'])) {
            $wsChecked = wcc_user_workshop_check($pdo, is_string($_POST['workshop_id']) ? $_POST['workshop_id'] : 'x', $workshop);
            if (!$wsChecked['ok']) {
                $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('pcm.people.unknown_workshop')];
                header('Location: people.php');
                exit;
            }
            $workshop = $wsChecked['workshop'];
        }
        $profileAfter = ['email' => $email ?: null, 'full_name' => $full_name ?: null, 'phone' => $phone ?: null, 'status' => $status,
                         'notes' => $notes ?: null, 'department' => $department ?: null, 'badge_number' => $badge_number ?: null, 'workshop_id' => $workshop];

        $pdo->beginTransaction();   /* the profile and its role change land together, or neither */
        try {
            $pdo->prepare("UPDATE users SET email = ?, full_name = ?, phone = ?, status = ?, notes = ?, department = ?, badge_number = ?, workshop_id = ? WHERE user_id = ?")
                ->execute([$email ?: null, $full_name ?: null, $phone ?: null, $status, $notes ?: null, $department ?: null, $badge_number ?: null, $workshop, $edit_uid]);
            /* the role through the one access writer (DR-07 A8): a new role applies cleanly - the person's exceptions
               cleared, the PPR scope kept - and is audited as access.user_override */
            if ($new_role_level !== $edit_role) {
                $acc = wcc_user_save_access($pdo, $edit_uid, $new_role_level, null, ' (People page)');
                if (!$acc['ok']) {
                    $pdo->rollBack();
                    $_SESSION['users_notice'] = ['kind' => 'error', 'text' => wcc_access_error_text($acc)];
                    header('Location: people.php');
                    exit;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }

        // PTO balance and monthly rate (manage_pto), through the one rule (inc/pto_requests.php, DR-07 A14): negative
        // allowed, the difference on the ledger, audited, and refused when the balance moved since the page was opened -
        // a value typed over a stale page used to undo an accepted request's deduction silently. The holder's own too.
        if (isset($_POST['pto_year']) && can('manage_pto')) {
            require_once __DIR__ . '/../inc/pto_requests.php';
            $ptoWas = $_POST['pto_balance_was'] ?? null;
            try {
                $ptoSet = wcc_pto_balance_set($pdo, (int)$edit_uid, (int)$_POST['pto_year'], (float)($_POST['pto_balance'] ?? 0),
                    (float)($_POST['pto_replenish_rate'] ?? 0), is_numeric($ptoWas) ? (float)$ptoWas : null, (int)$_SESSION['user_id'], ' (People page)');
                if (!$ptoSet['ok']) {
                    $_SESSION['pto_save_error'] = wcc_pto_error_text($ptoSet['error']);
                }
            } catch (Throwable $e) {
                error_log('[WCC PTO] users save: ' . $e->getMessage());
                $_SESSION['pto_save_error'] = __('mgmt.users.pto_save_failed');
            }
        }

        /* The audit row, with what changed (2026-10-21). It was an inline INSERT in an empty catch with no before or
           after: a failed write left a role or status change unrecorded and unlogged, and a Technician-to-Admin change
           read only "Profile/permissions updated by admin". wcc_audit_log() logs its own failures. */
        require_once __DIR__ . '/../inc/audit.php';
        $changedBefore = [];
        $changedAfter = [];
        foreach ($profileCols as $col) {
            if ((string)($profileBefore[$col] ?? '') !== (string)($profileAfter[$col] ?? '')) {
                $changedBefore[$col] = $profileBefore[$col] ?? null;
                $changedAfter[$col] = $profileAfter[$col];
            }
        }
        wcc_audit_log('user.update', 'user', (string)$edit_uid, $changedBefore, $changedAfter,
            'Profile saved on the People page' . ($new_role_level !== $edit_role ? ' - role changed, personal permission exceptions cleared' : ''));

        header("Location: people.php?profile_saved=1");
        exit;
    }

    /* DR-07 A8 (David 2026-10-22: "People page owns it"): a person's exceptions, their reset to the role's defaults and
       their PPR projects are set here, on the person's row, through inc/user_access.php. Roles & Permissions edits role
       definitions only. */
    if (isset($_POST['action']) && in_array($_POST['action'], ['save_user_access', 'reset_permissions', 'save_ppr_scope'], true)) {
        $edit_uid = (int)($_POST['edit_user_id'] ?? 0);
        $who = wcc_access_row($pdo, $edit_uid, false);
        if ($who === null) {
            $acc = ['ok' => false, 'error' => 'gone', 'message' => '', 'changed' => false];
        } elseif ($_POST['action'] === 'save_user_access') {
            $acc = wcc_user_save_access($pdo, $edit_uid, (int)$who['role_level'], wcc_access_posted_overrides($_POST['perm'] ?? []), ' (People page)');
        } elseif ($_POST['action'] === 'reset_permissions') {
            $acc = wcc_user_reset_access($pdo, $edit_uid, ' (People page)');
        } else {
            $acc = wcc_user_set_ppr_scope($pdo, $edit_uid, (string)($_POST['ppr_scope'] ?? ''), (array)($_POST['ppr_projects'] ?? []), ' (People page)');
        }
        $_SESSION['users_notice'] = $acc['ok']
            ? ['kind' => 'ok', 'text' => __(match ($_POST['action']) { 'save_user_access' => 'access.saved', 'reset_permissions' => 'access.reset_done', default => 'access.scope_saved' })]
            : ['kind' => 'error', 'text' => wcc_access_error_text($acc)];
        header('Location: people.php' . ($who !== null ? '?q=' . rawurlencode((string)$who['username']) . '&open=' . $edit_uid : ''));
        exit;
    }

    // Delete a user — gated by the dedicated delete_users permission, with guards.
    if (isset($_POST['action']) && $_POST['action'] === 'delete_user') {
        $del_uid = (int)($_POST['edit_user_id'] ?? 0);

        if (!can(WCC_USER_DELETE_PERM)) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('mgmt.users.err_no_delete_perm')];
            header("Location: people.php");
            exit;
        }

        /* The account's own questions - valid id, not yourself, exists, not the last account that can administer
           this installation (asked by permission: role_level 4 is an identifier, not a rank), no purchase orders or
           work orders whose history it holds - live in inc/batch_rules.php, so the batch delete asks the same ones
           (OP-60). Same order, same messages as before. */
        $refusal = wcc_user_delete_refusal($pdo, (int)($_SESSION['user_id'] ?? 0), $del_uid);
        if ($refusal !== null) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => $refusal];
            header("Location: people.php");
            exit;
        }

        try {
            $target = wcc_user_delete($pdo, $del_uid);   /* the delete and its audit row (user.delete) */
            if ($target === null) {
                $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('mgmt.users.err_user_not_found')];
                header("Location: people.php");
                exit;
            }
            $_SESSION['users_notice'] = ['kind' => 'deleted', 'name' => $target['username']];
            header("Location: people.php");
            exit;
        } catch (PDOException $e) {
            $_SESSION['users_notice'] = ['kind' => 'error', 'text' => __('mgmt.users.err_still_referenced')];
            header("Location: people.php");
            exit;
        }
    }

    /* The CSV import that stood here is gone (PCM, 2026-10-01): no page offered it - no form, no link -
       it gave every row without a password the shared password "Welcome123!", accepted any role number,
       and sent its result to a page that never read it. Bulk import, if wanted, is built new. */

    /* OB1.5.0 (P1): this rendered every account on every request. Measured at 428
       users the page was 7,091,328 bytes - 16.5 KB per user - while the query itself
       took 3 ms. The payload was the cost, not the database. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'username', 'full_name', 'badge_number', 'email', 'department', 'phone',
    ]);
    $where = $searchSql ? (' WHERE ' . $searchSql) : '';
    $c = $pdo->prepare('SELECT COUNT(*) FROM users' . $where);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $limit_clause = wcc_limit_clause($pg);
    if (isset($_COOKIE['wcc-lighthouse'])) $limit_clause = ' LIMIT 1 OFFSET 0';
    $stmt = $pdo->prepare('SELECT * FROM users' . $where . ' ORDER BY user_id ASC' . $limit_clause);
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* PTO balances, booked days and logs are loaded per person by person_frag.php; the list loaded every person's
       ledger here for nothing (removed with DR-07 A14). */

    // For location select in add form
    $workshops = [];
    $workshopNames = [];
    try {
        $workshops = $pdo->query("SELECT workshop_id, name FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $workshopNames = array_column($workshops, 'name', 'workshop_id');
    } catch (Exception $e) { /* workshops table may not exist yet */ }

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
$page_title = __('pcm.page.people');
$wcc_nav_module = 'pcm';   /* People & Competence (moved from _mgmt/users.php, 2026-10-01) */
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>"> .filter-token{background: var(--panel-bg);border: 1px solid var(--text-accent);border-radius: 16px;padding: 4px 12px;font-size: 0.85em;color: var(--text-primary);display: flex;align-items: center;gap: 8px;box-shadow: 0 2px 5px rgba(0,0,0,0.1);backdrop-filter: blur(10px);animation: fadeIn 0.2s ease-out} .filter-token span{font-weight: bold;color: var(--text-accent)} .filter-token-close{cursor: pointer;color: #ef4444;font-weight: bold;transition: transform 0.2s} .filter-token-close:hover{transform: scale(1.2)} @keyframes fadeIn{from{opacity: 0;transform: translateY(-5px)} to{opacity: 1;transform: translateY(0)} }  .config-list{display: flex;flex-direction: column;gap: 4px;margin: 12px 0} .config-header{display: flex;align-items: center;font-size: 0.72em;color: var(--text-secondary);text-transform: uppercase;letter-spacing: 0.5px;padding: 2px 8px 4px 8px;margin-bottom: 2px} .config-header .field-col{flex: 1;padding-left: 30px} .config-header .req-col{min-width: 100px;text-align: center} .config-row{display: flex;align-items: center;gap: 10px;padding: 9px 10px;border: 1px solid var(--panel-border);border-radius: 8px;background: rgba(255,255,255,0.025);transition: background 0.1s ease} .config-row:hover{background: rgba(255,255,255,0.06)} .config-row input[type="checkbox"]{width: 18px;height: 18px;accent-color: var(--text-accent);margin: 0;flex-shrink: 0;cursor: pointer}  .config-row label, .config-row .field-name, .config-row .req-label{display: inline-flex !important;align-items: center;margin: 0 !important;padding: 0 !important;font-weight: 400 !important;color: inherit;line-height: 1.1} .config-row .field-toggle{display: flex;align-items: center;gap: 9px;flex: 1;cursor: pointer;min-width: 0} .config-row .field-name{font-weight: 500;color: var(--text-primary);font-size: 0.95em;white-space: nowrap;overflow: hidden;text-overflow: ellipsis} .config-row .req-toggle{display: flex;align-items: center;gap: 5px;font-size: 0.78em;color: var(--text-secondary);min-width: 100px;cursor: pointer;white-space: nowrap} .config-row .req-toggle input{width: 15px;height: 15px;accent-color: var(--text-accent);margin: 0} .config-row .req-label{font-size: 0.95em} .config-actions button{width: auto !important;margin: 0 !important;min-width: 110px}  #rolePresetsModal .modal-content label{margin-top: 0 !important;font-weight: normal !important;display: flex !important;font-size: 0.82em} .role-card{border: 1px solid var(--panel-border);border-radius: 10px;padding: 12px 14px;background: rgba(255,255,255,0.02);margin-bottom: 12px} .role-card-header{display: flex;align-items: center;gap: 10px;margin-bottom: 8px;padding-bottom: 6px;border-bottom: 1px solid rgba(255,255,255,0.08)} .role-level-badge{font-size: 0.7em;background: var(--text-accent);color: #0f172a;padding: 2px 8px;border-radius: 4px;font-weight: 700;flex-shrink: 0} .role-name-input{flex: 1;font-weight: 600;background: var(--input-bg);border: 1px solid var(--input-border);color: var(--text-primary);padding: 4px 8px;border-radius: 4px;font-size: 0.95em}  .perm-category details{border: 1px solid rgba(255,255,255,0.1);border-radius: 6px;margin-bottom: 4px;background: rgba(0,0,0,0.1)} .perm-category summary{cursor: pointer;padding: 6px 10px;font-size: 0.8em;font-weight: 600;color: var(--text-secondary);text-transform: uppercase;letter-spacing: 0.5px;list-style: none;user-select: none} .perm-category summary:hover{background: rgba(255,255,255,0.05)} .perm-category summary::marker, .perm-category summary::-webkit-details-marker{display: none} .perm-category details[open] summary{border-bottom: 1px solid rgba(255,255,255,0.1);margin-bottom: 4px} .perm-grid{display: grid;grid-template-columns: 1fr 1fr;gap: 3px 10px;padding: 4px 10px 8px;font-size: 0.82em} .perm-grid label{display: flex;align-items: center;gap: 5px;cursor: pointer} .new-preset-section{margin-top: 20px;padding-top: 12px;border-top: 2px dashed var(--panel-border)} </style>
    <script nonce="<?= WCC_CN ?>">
        function handleSearchInput(ev) {
            filterTable();
        }

        function filterTable() {
            var globalInput = document.getElementById("ledgerSearch");
            var globalFilter = globalInput ? globalInput.value.toUpperCase() : "";
            var table = document.querySelector(".data-table");
            if(!table) return;
            var tr = table.getElementsByClassName("parent-row");
            var colFilters = document.querySelectorAll(".col-filter");

            for (let i = 0; i < tr.length; i++) {
                let matchFound = true;
                let tds = tr[i].getElementsByTagName("td");

                const cellMatch = (typeof wccTableCellMatches === 'function')
                    ? wccTableCellMatches
                    : function (cell, q) {
                        const txt = (cell.textContent || cell.innerText || '').toUpperCase();
                        return txt.indexOf(String(q || '').toUpperCase()) !== -1;
                    };

                // Column filters
                for (let input of colFilters) {
                    let colIdx = parseInt(input.getAttribute("data-col"));
                    let q = input.value.toUpperCase();
                    if (q !== "") {
                        let cell = tds[colIdx];
                        if (cell && !cellMatch(cell, q)) { matchFound = false; break; }
                    }
                }

                // Global filter
                if (matchFound && globalFilter !== "") {
                    let globalMatch = false;
                    for (let j = 0; j < tds.length; j++) {
                        if (tds[j] && cellMatch(tds[j], globalFilter)) { globalMatch = true; break; }
                    }
                    if (!globalMatch) matchFound = false;
                }

                if (matchFound) {
                    tr[i].style.display = "";
                } else {
                    tr[i].style.display = "none";
                    tr[i].classList.remove('is-expanded');
                    let nextRow = tr[i].nextElementSibling;
                    if (nextRow && nextRow.classList.contains('child-row')) {
                        nextRow.style.display = "none";
                    }
                }
            }
        
            if (typeof wccRefreshSearchMatchCount === 'function') {
                let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
                wccRefreshSearchMatchCount(tr, globalFilter !== '' || anyColFilter);
            }
        }
function exportUsers(){const table=document.getElementById('usersTable'); let csv=[]; const rows=table.querySelectorAll('tr'); rows.forEach(row =>{const cols=row.querySelectorAll('th,td'); let rowData=[]; cols.forEach(col =>{let text=col.innerText.trim().replace(/"/g,'""'); rowData.push('"' + text + '"'); }); csv.push(rowData.join(',')); }); const csvContent=csv.join('\n'); const blob=new Blob([csvContent],{type: 'text/csv;charset=utf-8;' }); const link=document.createElement('a'); const url=URL.createObjectURL(blob); link.href=url; link.download='users_export.csv'; link.click(); URL.revokeObjectURL(url);}function wccUsersCsrfField(){const t=(typeof wccCsrfToken === 'function' ? wccCsrfToken() : (window.WCC_CSRF || '')); return `<input type="hidden" name="csrf" value="${t.replace(/"/g,'&quot;')}">`;}function resetPassword(userId){document.getElementById('globalResetPwUserId').value=userId; document.getElementById('globalResetPwForm').submit();}function resetPasscode(userId){document.getElementById('globalResetPasscodeUserId').value=userId; document.getElementById('globalResetPasscodeForm').submit();}function deleteUser(userId){document.getElementById('globalDeleteUserId').value=userId; document.getElementById('globalDeleteUserForm').submit();}function generateApiKey(userId){document.getElementById('globalGenerateApiKeyUserId').value=userId; document.getElementById('globalGenerateApiKeyForm').submit();}function revokeApiKey(userId){document.getElementById('globalRevokeApiKeyUserId').value=userId; document.getElementById('globalRevokeApiKeyForm').submit();}(function (){function wccInitSearchMatchCount(){if (typeof filterTable === 'function') filterTable();}if (document.readyState === 'loading'){document.addEventListener('DOMContentLoaded',wccInitSearchMatchCount);}else{wccInitSearchMatchCount();}})();</script>
    <style nonce="<?= WCC_CN ?>">  #usersTable th, #usersTable td{padding: 10px 8px;font-size: 0.9em}
        /* DR-07 A8: a person's access editors, on their row */
        .pa-notice-ok{background: var(--success-bg);color: var(--success);padding: 10px 14px;border-radius: 8px;margin-bottom: 16px;font-size: 0.9em;border: 1px solid var(--success-border)}
        .pa-access{margin-top: 12px;display: flex;flex-direction: column;gap: 8px}
        .pa-block{border: 1px solid var(--panel-border);border-radius: 8px;background: rgba(255,255,255,0.02)}
        .pa-block > summary{cursor: pointer;padding: 10px 12px;font-weight: 600;color: var(--text-accent)}
        .pa-block > form{padding: 0 12px 10px}
        .pa-group{border: 1px solid var(--panel-border);border-radius: 6px;margin-bottom: 4px}
        .pa-group > summary{cursor: pointer;padding: 6px 10px;font-size: 0.8em;font-weight: 600;color: var(--text-secondary);text-transform: uppercase;letter-spacing: 0.5px}
        .pa-grid{display: grid;grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));gap: 3px 10px;padding: 4px 10px 8px;font-size: 0.85em}
        .pa-grid label{display: flex;align-items: center;gap: 6px;cursor: pointer}
        .pa-hint{font-size: 0.82em;color: var(--text-secondary);margin: 4px 0 8px}
        .pa-actions{display: flex;gap: 8px;flex-wrap: wrap;margin-top: 8px}
        .pa-count{display: inline-block;min-width: 1.6em;text-align: center;padding: 0 6px;border-radius: 10px;font-size: 0.8em;background: rgba(255,255,255,0.08);color: var(--text-secondary)}
        .pa-count.is-on{background: rgba(251,191,36,0.15);color: #fbbf24}
        .pa-on{color: #10b981;font-weight: 600} .pa-off{color: var(--text-secondary)} .pa-ex{color: #fbbf24}
    </style>
<form id="globalResetPwForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="trigger_reset_password" value="1">
    <input type="hidden" name="edit_user_id" id="globalResetPwUserId" value="">
</form>
<form id="globalResetPasscodeForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="reset_passcode">
    <input type="hidden" name="edit_user_id" id="globalResetPasscodeUserId" value="">
</form>
<form id="globalDeleteUserForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="delete_user">
    <input type="hidden" name="edit_user_id" id="globalDeleteUserId" value="">
</form>
<form id="globalGenerateApiKeyForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="generate_api_key">
    <input type="hidden" name="edit_user_id" id="globalGenerateApiKeyUserId" value="">
</form>
<form id="globalRevokeApiKeyForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="revoke_api_key">
    <input type="hidden" name="edit_user_id" id="globalRevokeApiKeyUserId" value="">
</form>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <?php
    if (isset($_GET['api_key_revoked']) && $_GET['api_key_revoked'] == 1) {
        echo '<div data-cn="' . WCC_CN . '" data-css="background:var(--panel-bg); border:1px solid #ef4444; color:#ef4444; padding:15px; margin:20px; border-radius:8px; font-weight:bold; box-shadow:0 4px 15px rgba(239, 68, 68, 0.2);">✅ ' . __e('mgmt.users.api_key_revoked') . '</div>';
    }
    ?>
    <?php
    $temp_flash = $_SESSION['wcc_temp_pw_flash'] ?? null;
    if ($temp_flash && (isset($_GET['temp_pw']) || isset($_GET['api_key_generated']))):
        unset($_SESSION['wcc_temp_pw_flash']);
        $is_api_key = ($temp_flash['reason'] === 'api_key_generated');
        $msg = '';
        if ($is_api_key) {
            $msg = __('mgmt.users.api_key_generated_for', ['name' => '<strong>' . htmlspecialchars((string)$temp_flash['username']) . '</strong>']);
        } elseif ($temp_flash['reason'] === 'created') {
            $msg = __('mgmt.users.user_created', ['name' => '<strong>' . htmlspecialchars((string)$temp_flash['username']) . '</strong>']);
        } else {
            $msg = __('mgmt.users.password_reset_for', ['name' => '<strong>' . htmlspecialchars((string)$temp_flash['username']) . '</strong>']);
        }
        ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:var(--panel-bg); border:1px solid <?= $is_api_key ? '#10b981' : '#f59e0b' ?>; color:<?= $is_api_key ? '#10b981' : '#f59e0b' ?>; padding:15px; margin:20px; border-radius:8px; box-shadow:0 4px 15px rgba(245, 158, 11, 0.1);">
            <div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; margin-bottom:8px; display:flex; align-items:center; gap:8px;">
                <span data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em;">⚠️</span> <?= $msg ?>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px; color:var(--text-primary);">
                <?= $is_api_key ? __('mgmt.users.copy_api_key_now') : __('mgmt.users.copy_temp_password_now') ?>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
                <code id="tempPwBox" data-cn="<?= WCC_CN ?>" data-css="background:#0f172a; border:1px dashed <?= $is_api_key ? '#10b981' : '#f59e0b' ?>; padding:8px 15px; border-radius:6px; font-size:1.1em; letter-spacing:1px; user-select:all;"><?= htmlspecialchars((string)$temp_flash['password']) ?></code>
                <button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="wccCopyFrom(this, 'tempPwBox')"><?= __e('common.copy') ?></button>
            </div>
            <?php if (!$is_api_key): ?>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-top:8px; font-size:0.85em; opacity:0.9;">
                <?= __e('mgmt.users.the_user_will_be_forced') ?>
            </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['reset_success'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(16, 185, 129, 0.2); color: #10b981; padding: 10px; border-radius: 8px; margin-bottom: 20px; text-align: center;">
            ✅ <?= __e('mgmt.users.password_reset_completed') ?>
        </div>

    <?php endif; ?>
    <?php
    /* The outcome of a delete / edit travels in the session, never in the URL: the page used to
       print ?delete_err= / ?edit_err= / ?user_deleted= verbatim, so any link could make it say anything. */
    $wcc_notice = $_SESSION['users_notice'] ?? null;
    unset($_SESSION['users_notice']);
    ?>
    <?php if (is_array($wcc_notice) && ($wcc_notice['kind'] ?? '') === 'deleted'): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: var(--success-bg); color: var(--success); padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; font-size:0.9em; border:1px solid var(--success-border);">
            🗑 <?= __('mgmt.users.user_deleted_notice', ['name' => '<strong>' . htmlspecialchars((string)($wcc_notice['name'] ?? '')) . '</strong>']) ?>
        </div>
    <?php elseif (is_array($wcc_notice) && ($wcc_notice['kind'] ?? '') === 'ok'): ?>
        <div class="pa-notice-ok" role="status">✅ <?= htmlspecialchars((string)($wcc_notice['text'] ?? '')) ?></div>
    <?php elseif (is_array($wcc_notice) && ($wcc_notice['kind'] ?? '') === 'error'): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: var(--danger-bg); color: var(--danger); padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; font-size:0.9em; border:1px solid var(--danger-border);">
            ⛔ <?= htmlspecialchars((string)($wcc_notice['text'] ?? '')) ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['config_saved'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(16, 185, 129, 0.15); color: #10b981; padding: 9px 14px; border-radius: 8px; margin-bottom: 16px; font-size:0.9em; border:1px solid rgba(16,185,129,0.3);">
            ✅ <?= __e('mgmt.users.registration_configuration_saved_new_user') ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['profile_saved'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(16, 185, 129, 0.15); color: #10b981; padding: 9px 14px; border-radius: 8px; margin-bottom: 16px; font-size:0.9em; border:1px solid rgba(16, 185, 129, 0.3);">
            ✅ <?= __e('mgmt.users.user_profile_updated_successfully') ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['pto_save_error'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: var(--danger-bg); color: var(--danger); padding: 9px 14px; border-radius: 8px; margin-bottom: 16px; font-size:0.9em; border:1px solid var(--danger-border);">
            ⛔ <?= htmlspecialchars((string)$_SESSION['pto_save_error']) ?>
        </div>
        <?php unset($_SESSION['pto_save_error']); ?>
    <?php endif; ?>
    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
        <h1><?= __e('pcm.page.people') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" aria-label="<?= __e('search.placeholder_users') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_users') ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>
            </div>
        </div>
    </div>
    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; margin-bottom:15px; flex-wrap:wrap;">
        <button class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addModal').style.display='block'">+ <?= __e('mgmt.users.add_user') ?></button>
        <button class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="showRegistrationConfigurator()"><?= __e('mgmt.users.registration_configurator') ?></button>
        <a class="pill-btn pill-info" href="/_pcm/roles.php" data-cn="<?= WCC_CN ?>" data-css="text-decoration:none;"><?= __e('pcm.page.roles') ?></a>
        <button class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="exportUsers()"><?= __e('mgmt.users.export_csv') ?></button>
    </div>
    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
    
    <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
        <?= wcc_pager_html($pg, $totalItems, 'accounts') ?>
        <table class="data-table" id="usersTable">
            <thead>
                <tr>
                    <th data-cn="<?= WCC_CN ?>" data-css="width: 40px; text-align: center;" class="col-min"><input type="checkbox" id="selectAllUsers" aria-label="<?= __e('mgmt.users.select_all_users') ?>" data-cn="<?= WCC_CN ?>" data-on-change="toggleAllSelection(this)"></th>
                    <th  class="col-min"><?= __e('mgmt.users.badge') ?></th>
                    <th  class="col-main"><?= __e('mgmt.users.full_name') ?></th>
                    <th  class="col-main"><?= __e('mgmt.users.username') ?></th>
                    <th  class="col-min"><?= __e('mgmt.users.role') ?></th>
                    <th  class="col-min"><?= __e('mgmt.users.status') ?></th>
                    <th  class="col-min"><?= __e('mgmt.users.last_login') ?></th>
                    <th  class="col-min"><?= __e('mgmt.users.location') ?></th>
                    <th  class="col-min"><?= __e('mgmt.users.created') ?></th>
                </tr>
                <tr class="filter-row">
                    <th></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="6" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="7" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="8" placeholder="<?= __e('mgmt.users.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
            </thead>
            <tbody>
        <?php
        /* The account first-run setup created is an ordinary row and is listed like any other -
           David, 2026-09-19: "it needs to be shown inside the users table as well, its just not
           deletable". What makes it undeletable is not a name or a level: it is being the last
           account that can manage users. */
        $wcc_admin_ids = wcc_admin_account_ids($pdo);
        $wcc_sole_admin = count($wcc_admin_ids) === 1 ? (int)$wcc_admin_ids[0] : 0;
        ?>
        <?php foreach($items as $u): 
            $role_name = get_role_name((int)$u['role_level']);
            $perms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json']);
            $isSoleAdmin = $wcc_sole_admin > 0 && (int)$u['user_id'] === $wcc_sole_admin;
        ?>
            <tr class="parent-row" data-id="<?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                <td data-cn="<?= WCC_CN ?>" data-css="text-align: center;">
                    <input type="checkbox" class="user-checkbox" <?= $isSoleAdmin ? 'disabled title="' . __e('mgmt.users.sole_admin_no_delete') . '"' : '' ?>
                           aria-label="<?= __e('mgmt.users.select_user_named', ['name' => $u['full_name'] ?? $u['username'] ?? '']) ?>" value="<?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateBatchBar()">
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">
                    <span class="row-arrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </span>
                    <?= htmlspecialchars($u['badge_number'] ?? __('common.na')) ?>
                </td>
                <td><?= htmlspecialchars($u['full_name'] ?? '—') ?></td>
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-accent);"><?= htmlspecialchars((string)$u['username']) ?>
                    <?php if ($isSoleAdmin): ?>
                        <span title="<?= __e('mgmt.users.sole_admin_title') ?>"
                              data-cn="<?= WCC_CN ?>" data-css="margin-left:6px; background:var(--warning-bg); color:var(--warning); border-radius:10px;
                                     padding:2px 8px; font-size:0.72em; font-weight:700; white-space:nowrap;">&#128274; <?= __e('mgmt.users.sole_admin') ?></span>
                    <?php endif; ?>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><span data-cn="<?= WCC_CN ?>" data-css="background:rgba(255,255,255,0.1); padding:4px 8px; border-radius:12px; font-size:0.85em; font-weight:600; color:var(--text-accent);">L<?= htmlspecialchars((string)($u['role_level']), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string)($role_name), ENT_QUOTES, 'UTF-8') ?></span></td>
                <td>
                    <?php $st = $u['status'] ?? 'active'; $stColor = $st === 'active' ? '#34d399' : ($st === 'inactive' ? '#f87171' : '#fbbf24'); $stBg = $st === 'active' ? 'rgba(52,211,153,0.18)' : ($st === 'inactive' ? 'rgba(248,113,113,0.18)' : 'rgba(251,191,36,0.18)'); ?>
                    <span data-cn="<?= WCC_CN ?>" data-css="background:<?= htmlspecialchars((string)($stBg), ENT_QUOTES, 'UTF-8') ?>; color:<?= htmlspecialchars((string)($stColor), ENT_QUOTES, 'UTF-8') ?>; padding:2px 8px; border-radius:10px; font-size:0.8em; font-weight:600; text-transform:uppercase;"><?= htmlspecialchars(__enum('mgmt.users', $st)) ?></span>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><?= !empty($u['last_login']) ? date('Y-m-d H:i', strtotime((string)$u['last_login'])) : '—' ?></td>
                <td><?= htmlspecialchars($u['workshop_id'] ? ($workshopNames[(int)$u['workshop_id']] ?? '#' . $u['workshop_id']) : __('common.na')) ?></td>
                <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"><?= htmlspecialchars((string)$u['created_at']) ?></td>
            </tr>
            <tr class="child-row" id="details-<?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>">
                <td colspan="9">

                    <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="padding:20px; text-align:center; color:var(--text-secondary);">
                        <div class="spinner"></div> <?= __e('mgmt.users.loading_details') ?>
                    </div>

                </td>
            </tr>
        <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>


<?php if (!isset($_COOKIE["wcc-lighthouse"])): ?>
<!-- Add User Modal -->
<div id="addModal" class="modal">
  <div class="modal-content">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addModal').style.display='none'">&times;</span>
    <h2 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary); margin-top:0;"><?= __e('mgmt.users.register_new_user') ?></h2>
    <form method="POST">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="create_user">
        
        <!-- Always collect badge and username + role -->
        <div data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
            <div>
                <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-top:10px;"><?= __e('mgmt.users.badge_number_label') ?></label>
                <input type="text" name="badge_number" placeholder="<?= __e('common.example', ['value' => 'IB-01234']) ?>" required data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            </div>
            <div>
                <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-top:10px;"><?= __e('mgmt.users.username_login_label') ?></label>
                <input type="text" name="username" required data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            </div>
        </div>

        <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-top:10px;"><?= __e('mgmt.users.role_level_label') ?></label>
        <select name="role_level" required data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            <?php 
            $roleList = wcc_access_person_roles();   /* never the System Agent role (DR-07 A8) */
            foreach ($roleList as $lvl => $nm):
            ?>
                <option value="<?= htmlspecialchars((string)($lvl), ENT_QUOTES, 'UTF-8') ?>"> <?= htmlspecialchars((string)($lvl), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($nm) ?></option>
            <?php endforeach; ?>
        </select>

        <?php 
        // Dynamic fields based on config
        $dynamicFields = [
            'full_name' => ['label' => __('mgmt.users.full_name'), 'type' => 'text'],
            'email' => ['label' => __('mgmt.users.email'), 'type' => 'email'],
            'phone' => ['label' => __('mgmt.users.phone'), 'type' => 'text'],
            'department' => ['label' => __('mgmt.users.department'), 'type' => 'text'],
            'workshop_id' => ['label' => __('mgmt.users.location_workshop'), 'type' => 'select'],
            'notes' => ['label' => __('mgmt.users.notes'), 'type' => 'textarea'],
            'status' => ['label' => __('mgmt.users.status'), 'type' => 'select'],
        ];
        foreach ($dynamicFields as $fname => $fmeta):
          $cfg = $regConfig[$fname] ?? ['is_enabled' => 0, 'is_required' => 0];
          if (empty($cfg['is_enabled'])) continue;
          $req = !empty($cfg['is_required']) ? 'required' : '';
        ?>
        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
          <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= htmlspecialchars((string)$fmeta['label']) ?> <?= $req ? '*' : '' ?></label>
          <?php if ($fmeta['type'] === 'select' && $fname === 'workshop_id'): ?>
            <select name="<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" <?= htmlspecialchars((string)($req), ENT_QUOTES, 'UTF-8') ?> data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
              <option value=""><?= __e('common.na') ?></option>
              <?php foreach ($workshops as $w): ?>
                <option value="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$w['name']) ?></option>
              <?php endforeach; ?>
            </select>
          <?php elseif ($fmeta['type'] === 'select' && $fname === 'status'): ?>
            <select name="<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" <?= htmlspecialchars((string)($req), ENT_QUOTES, 'UTF-8') ?> data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
              <option value="active"><?= __e('mgmt.users.active') ?></option>
              <option value="pending"><?= __e('mgmt.users.pending') ?></option>
              <option value="inactive"><?= __e('mgmt.users.inactive') ?></option>
            </select>
          <?php elseif ($fmeta['type'] === 'textarea'): ?>
            <textarea name="<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" rows="2" <?= htmlspecialchars((string)($req), ENT_QUOTES, 'UTF-8') ?> data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);"></textarea>
          <?php else: ?>
            <input type="<?= htmlspecialchars((string)($fmeta['type']), ENT_QUOTES, 'UTF-8') ?>" name="<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" <?= htmlspecialchars((string)($req), ENT_QUOTES, 'UTF-8') ?> data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:8px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
          <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.3); padding: 10px; border-radius: 8px; margin-bottom: 15px;">
            <span data-cn="<?= WCC_CN ?>" data-css="color:#ef4444; font-size:0.9em;"><?= __('pcm.people.new_user_note') ?></span>
        </div>

        <button type="submit" class="nav-btn primary" data-cn="<?= WCC_CN ?>" data-css="width:100%;"><?= __e('mgmt.users.create_invite') ?></button>
    </form>
  </div>
</div>

<!-- Registration Configurator Modal -->
<div id="configModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width: 560px; width: 100%; padding: 22px 24px;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('configModal').style.display='none'">&times;</span>
    <h2 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 4px 0; font-size:1.15em; color: var(--text-primary);"><?= __e('mgmt.users.registration_configurator') ?></h2>
    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.88em; margin:4px 0 10px; line-height:1.35;">
      <?= __e('mgmt.users.select_fields_to_include_in') ?>
    </p>
    <form method="POST">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="save_registration_config">

      <div class="config-list">
        <div class="config-header">
          <div class="field-col"><?= __e('mgmt.users.field_to_collect') ?></div>
          <div class="req-col"><?= __e('mgmt.users.required') ?></div>
        </div>
        <?php 
        $allFields = [
          'full_name' => __('mgmt.users.full_name'),
          'email' => __('mgmt.users.email'),
          'phone' => __('mgmt.users.phone'),
          'department' => __('mgmt.users.department'),
          'workshop_id' => __('mgmt.users.location_workshop'),
          'notes' => __('mgmt.users.notes'),
          'status' => __('mgmt.users.status')
        ];
        foreach ($allFields as $fname => $flabel):
          $cfg = $regConfig[$fname] ?? ['is_enabled'=>1, 'is_required'=>0];
        ?>
        <div class="config-row">
          <label class="field-toggle" for="cfg_<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>">
            <input type="checkbox" name="config[<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>][enabled]" id="cfg_<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" <?= !empty($cfg['is_enabled']) ? 'checked' : '' ?>>
            <span class="field-name"><?= htmlspecialchars($flabel) ?></span>
          </label>

          <label class="req-toggle" for="req_<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>">
            <input type="checkbox" name="config[<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>][required]" id="req_<?= htmlspecialchars((string)($fname), ENT_QUOTES, 'UTF-8') ?>" <?= !empty($cfg['is_required']) ? 'checked' : '' ?>>
            <span class="req-label"><?= __e('mgmt.users.required') ?></span>
          </label>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="config-actions" data-cn="<?= WCC_CN ?>" data-css="margin-top:16px; display:flex; gap:10px; justify-content:flex-end;">
        <button type="submit" class="nav-btn primary" data-cn="<?= WCC_CN ?>" data-css="padding:9px 18px;"><?= __e('mgmt.users.save_configuration') ?></button>
        <button type="button" class="nav-btn" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('configModal').style.display='none'" data-css="padding:9px 18px;"><?= __e('btn.cancel') ?></button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= WCC_CN ?>">
  function showRegistrationConfigurator() {
    const modal = document.getElementById('configModal');
    modal.style.display = 'block';
    wireConfiguratorSync(modal);
  }

  function wireConfiguratorSync(modal) {
    // Prevent "required" when the field is not enabled. Clean + professional UX.
    modal.querySelectorAll('.config-row').forEach(row => {
      const enabledInput = row.querySelector('input[name$="[enabled]"]');
      const reqInput = row.querySelector('input[name$="[required]"]');
      if (!enabledInput || !reqInput) return;

      const updateReqState = () => {
        if (!enabledInput.checked) {
          reqInput.checked = false;
          reqInput.disabled = true;
          row.style.opacity = '0.65';
        } else {
          reqInput.disabled = false;
          row.style.opacity = '1';
        }
      };

      // initial
      updateReqState();

      enabledInput.addEventListener('change', updateReqState);
      // also allow clicking the req label to auto-enable if trying to require
      reqInput.addEventListener('change', () => {
        if (reqInput.checked && !enabledInput.checked) {
          enabledInput.checked = true;
          updateReqState();
        }
      });
    });
  }

  function showRolePresets() {
    document.getElementById('rolePresetsModal').style.display = 'block';
  }

  // If modal already visible on load (rare), wire it
  document.addEventListener('DOMContentLoaded', () => {
    const existing = document.getElementById('configModal');
    if (existing && existing.style.display === 'block') {
      wireConfiguratorSync(existing);
    }
  });
</script>

<!-- Role Presets Modal (defines the default permissions for each role level) -->
<div id="rolePresetsModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width: 860px; width: 96%; padding: 18px 22px; max-height: 92vh; overflow-y: auto;">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('rolePresetsModal').style.display='none'">&times;</span>
    <h2 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 2px 0; font-size:1.1em; color: var(--text-primary);"><?= __e('mgmt.users.role_presets') ?></h2>
    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.82em; margin:2px 0 12px; line-height:1.3;">
      <?= __e('mgmt.users.where_roles_are_configured') ?>
    </p>

    <!-- The role editor lives on _mgmt/setup_access.php, and ONLY there (G60).
     There used to be a full second copy of it here, in a <form> with no action attribute - so it
     posted to users.php, whose only mention of save_role_presets was its own hidden input. No
     handler. The POST passed CSRF, fell through every branch and the page re-rendered: an
     administrator could edit role permissions, press save, and believe it had worked.

     Pointing it at the real handler was tried and rejected on measurement. setup_access.php
     rebuilds each role from the checkboxes it receives, and this form did not render every CMMS
     permission it would then write - submitting it unchanged stripped view_toolings from
     Storekeeper. That trades a silent discard for a silent permission LOSS, which is worse. Two
     editors over one permission model is the defect; this is the copy that goes. -->
<p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em; line-height:1.5;">
      <?= __('mgmt.users.role_permission_presets_are_edited') ?>
    </p>
    <div data-cn="<?= WCC_CN ?>" data-css="margin-top:18px; display:flex; gap:10px; justify-content:center;">
      <a class="nav-btn pill-info" href="/_pcm/roles.php?tab=roles"
         data-cn="<?= WCC_CN ?>" data-css="text-decoration:none; padding:8px 16px;"><?= __e('mgmt.users.open_access_roles') ?></a>
      <button type="button" class="nav-btn"
              data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('rolePresetsModal').style.display='none'"
              data-css="padding:8px 16px;"><?= __e('common.close') ?></button>
    </div>
  </div>
</div>

<style nonce="<?= WCC_CN ?>">  .batch-action-bar{position: fixed;bottom: -100px;left: 50%;transform: translateX(-50%);background: var(--card-bg, #1e293b);border: 1px solid var(--panel-border);padding: 15px 25px;border-radius: 30px;box-shadow: 0 10px 30px rgba(0,0,0,0.5);display: flex;align-items: center;gap: 20px;z-index: 1000;transition: bottom 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275)} .batch-action-bar.show{bottom: 30px} .batch-count{font-weight: 600;color: var(--text-accent)} </style>

<!-- Floating Batch Action Bar -->
<div class="batch-action-bar" id="batchActionBar">
    <div class="batch-count"><?= __('mgmt.users.n_users_selected', ['n' => '<span id="batchCountNum">0</span>']) ?></div>
    <select id="batchTargetRole" aria-label="<?= __e('mgmt.users.batch_target_role') ?>" data-cn="<?= WCC_CN ?>" data-css="padding: 8px 12px; border-radius: 6px; background: var(--bg-main, #0f172a); border: 1px solid var(--panel-border); color: var(--text-primary);">
        <option value=""><?= __e('mgmt.users.change_role_to') ?></option>
        <?php foreach (wcc_access_person_roles() as $rl => $rn): ?>
            <option value="<?= htmlspecialchars((string)($rl), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($rl), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($rn) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="executeBatchRoleChange()"><?= __e('mgmt.users.change_role') ?></button>
    <?php if (can(WCC_USER_DELETE_PERM)): /* offered to whom the single delete is offered (person_frag.php); the server asks again */ ?>
    <button class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="executeBatchDelete()">🗑 <?= __e('mgmt.users.delete_selected') ?></button>
    <?php endif; ?>
    <button class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="clearBatchSelection()"><?= __e('btn.cancel') ?></button>
</div>
<script nonce="<?= WCC_CN ?>">
/* The batch bar's behaviour. Every control above and every row checkbox already called these
   functions, and none of them existed anywhere (release check R17): ticking a user threw a
   ReferenceError and the bar never appeared, while the server handlers they post to did exist.
   Declared as plain functions so the row and bar handlers can reach them by name. */
function wccBatchSelected() {
    return Array.from(document.querySelectorAll('.user-checkbox:checked:not(:disabled)'))
        .map(function (cb) { return parseInt(cb.value, 10); })
        .filter(function (n) { return n > 0; });
}
function updateBatchBar() {
    var n = wccBatchSelected().length;
    var bar = document.getElementById('batchActionBar');
    var num = document.getElementById('batchCountNum');
    if (num) { num.textContent = String(n); }
    if (bar) { bar.classList.toggle('show', n > 0); }
    var all = document.getElementById('selectAllUsers');
    if (all && n === 0) { all.checked = false; }
}
function toggleAllSelection(master) {
    /* only rows the current filter shows - selecting hidden rows would surprise whoever acts on them */
    document.querySelectorAll('.user-checkbox').forEach(function (cb) {
        var row = cb.closest('tr');
        if (!cb.disabled && (!row || row.offsetParent !== null)) { cb.checked = !!master.checked; }
    });
    updateBatchBar();
}
function clearBatchSelection() {
    document.querySelectorAll('.user-checkbox').forEach(function (cb) { cb.checked = false; });
    var all = document.getElementById('selectAllUsers');
    if (all) { all.checked = false; }
    updateBatchBar();
}
function wccBatchPost(payload) {
    payload.csrf = (typeof wccCsrfToken === 'function') ? wccCsrfToken() : (window.WCC_CSRF || '');
    return fetch('/_pcm/people.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload)
    }).then(function (r) {
        return r.json().then(function (j) { return { ok: r.ok, j: j || {} }; }, function () { return { ok: false, j: {} }; });
    });
}
function wccBatchReport(res) {
    if (res.ok && res.j.status === 'success') { return true; }
    showToast(res.j.message || t('admin.users.batch_failed'), 'error', 8000);
    return false;
}
function executeBatchRoleChange() {
    var ids = wccBatchSelected();
    var sel = document.getElementById('batchTargetRole');
    if (!ids.length) { return; }
    if (!sel || !sel.value) { showToast(t('admin.users.batch_pick_role'), 'warning'); return; }
    var roleName = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : sel.value;
    openWccConfirm(t('admin.users.batch_role_confirm', { n: ids.length, role: roleName }), function () {
        wccBatchPost({ action: 'batch_change_role', role_level: parseInt(sel.value, 10), user_ids: ids })
            .then(function (res) { if (wccBatchReport(res)) { location.reload(); } });
    }, t('admin.users.batch_role_button'));
}
function executeBatchDelete() {
    var ids = wccBatchSelected();
    if (!ids.length) { return; }
    openWccConfirm(t('admin.users.batch_delete_confirm', { n: ids.length }), function () {
        wccBatchPost({ action: 'batch_delete_users', user_ids: ids }).then(function (res) {
            if (!wccBatchReport(res)) { return; }
            try {
                sessionStorage.setItem('wcc_users_flash', t('admin.users.batch_deleted', { n: res.j.deleted || 0 }));
                /* the accounts the single delete would also have refused (yourself, the last administrator,
                   one that still owns records), each with that refusal's own reason */
                if (typeof res.j.notice === 'string' && res.j.notice !== '') { sessionStorage.setItem('wcc_users_flash_warn', res.j.notice); }
            } catch (e) {}
            location.reload();
        });
    }, t('admin.users.batch_delete_button'));
}
document.addEventListener('DOMContentLoaded', function () {
    var msg = null, warn = null;
    try {
        msg = sessionStorage.getItem('wcc_users_flash'); sessionStorage.removeItem('wcc_users_flash');
        warn = sessionStorage.getItem('wcc_users_flash_warn'); sessionStorage.removeItem('wcc_users_flash_warn');
    } catch (e) {}
    if (msg && typeof showToast === 'function') { showToast(msg, 'success'); }
    if (warn && typeof showToast === 'function') { showToast(warn, 'warning', 12000); }
});
</script>
<?php endif; ?>

<?= wcc_pager_script($pg, $totalItems) ?>

<script nonce="<?= WCC_CN ?>">
document.addEventListener("DOMContentLoaded", function() {
    document.querySelectorAll('.parent-row').forEach(function(row) {
        row.addEventListener('click', function(e) {
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'BUTTON' || e.target.closest('button')) return;
            var id = this.getAttribute('data-id');
            var detailsRow = document.getElementById("details-" + id);
            if (detailsRow && !detailsRow.hasAttribute("data-loaded")) {
                detailsRow.setAttribute("data-loaded", "1");
                fetch('/_pcm/person_frag.php?id=' + id)
                    .then(res => res.text())
                    .then(html => {
                        detailsRow.innerHTML = '<td colspan="9"><div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr; gap: 20px;">' + html + '</div></td>';
                    })
                    .catch(err => {
                        /* nodes and textContent: only the server's own fragment above is inserted as HTML */
                        const td = document.createElement('td');
                        td.colSpan = 9;
                        const box = document.createElement('div');
                        box.className = 'child-content';
                        box.setAttribute('data-cn', '<?= WCC_CN ?>');
                        box.setAttribute('data-css', 'color:#ef4444;');
                        box.textContent = t('mgmt.users.error_loading_details');
                        td.appendChild(box);
                        detailsRow.replaceChildren(td);
                        detailsRow.removeAttribute("data-loaded");
                    });
            }
        });
    });
    /* ?open=<id> (DR-07 A8): open that person's row - after saving their access, or from a link on Roles & Permissions */
    var openId = new URLSearchParams(window.location.search).get('open');
    if (openId && /^\d+$/.test(openId)) {
        var openRow = document.querySelector('.parent-row[data-id="' + openId + '"]');
        if (openRow) { openRow.click(); openRow.scrollIntoView({ block: 'start' }); }
    }
});
</script>
</body>
</html>
