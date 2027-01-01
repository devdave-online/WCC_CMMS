<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include 'auth.php';
// RBAC EXCEPTION: No require_perm() here.
// Per requirements, my_profile.php (and change_password.php) must be accessible to EVERY logged-in user
// because everyone owns their own profile and basic self-service settings (timeout, theme prefs).
// It only uses $_SESSION['user_id'] for the current user. Do not add RBAC gates.

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/techident.php';
require_once __DIR__ . '/inc/i18n.php';
require_once __DIR__ . '/inc/demo_mode.php';
require_once __DIR__ . '/inc/csrf.php';
$pdo = get_wcc_db_connection();

// Public demo only: the showcase accounts are shared, and their credentials are
// published. Without this, one visitor changing the password (they know the current
// one — it is in the README) locks out everyone else until the nightly reset, and
// editing the profile rewrites the persona the next visitor sees. Language and
// session timeout stay open: they are per-visit niceties and 34 languages is a
// feature worth letting people try. No effect on a normal install.
wcc_demo_guard_post([
    'change_password' => 'Changing the demo account password',
    'save_profile'    => 'Editing the demo account profile',
    'pair_device'     => 'Pairing a phone to the demo account',
    'revoke_device'   => 'Revoking a paired phone',
    'pto_request'     => 'Requesting time off',
    'pto_withdraw'    => 'Withdrawing a time-off request',
]);

$uid  = (int)$_SESSION['user_id'];
$msg  = '';
$msg_type = 'success';

try {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();
    }

    // --- Handle: time off (DR-07 A14, David 2026-10-28) - the person's own requests, through inc/pto_requests.php ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['pto_request', 'pto_withdraw'], true)) {
        require_once __DIR__ . '/inc/pto_requests.php';
        if ($_POST['action'] === 'pto_request') {
            $r = wcc_pto_request_submit($pdo, $uid, $_POST);
            $_SESSION['wcc_pto_flash'] = $r['ok']
                ? ['ok' => true, 'msg' => ($r['days'] > 0 ? __n('profile.pto.sent', $r['days'], ['days' => wcc_pto_days_text($r['days'])]) : __('profile.pto.sent_none'))
                    . ' ' . __((int)($r['told'] ?? 0) > 0 ? 'profile.pto.told' : 'profile.pto.told_nobody')]
                : ['ok' => false, 'msg' => wcc_pto_error_text($r['error']),
                   'form' => array_intersect_key($_POST, array_flip(['start_date', 'end_date', 'day_part', 'note']))];
        } else {
            $r = wcc_pto_request_withdraw($pdo, $uid, (int)($_POST['request_id'] ?? 0));
            $_SESSION['wcc_pto_flash'] = $r['ok']
                ? ['ok' => true, 'msg' => $r['days_back'] > 0 ? __n('profile.pto.withdrawn_back', $r['days_back'], ['days' => wcc_pto_days_text($r['days_back'])]) : __('profile.pto.withdrawn')]
                : ['ok' => false, 'msg' => wcc_pto_error_text($r['error'])];
        }
        header('Location: /my_profile.php#time-off', true, 303);
        exit;
    }

    // --- Handle: pair / revoke a companion-app device (inc/devices.php, migration 0057) ---
    /* Pairing happens here, inside a full sign-in (password and, when switched on, the picture passcode),
       which is why the token counts as the second factor when the phone presents it later. */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pair_device') {
        require_once __DIR__ . '/inc/devices.php';
        $label = trim((string)($_POST['device_label'] ?? ''));
        $res = wcc_device_pair($pdo, $uid, $label);
        if ($res['ok']) {
            /* shown ONCE, on the page this redirect lands on; only its hash is stored */
            $_SESSION['wcc_device_flash'] = ['token' => $res['token'], 'label' => $label];
            header('Location: /my_profile.php#devices');
            exit;
        }
        $msg = match ($res['error']) {
            'label' => __('profile.devices.err_label'),
            'limit' => __('profile.devices.err_limit'),
            default => __('profile.devices.err_db'),
        };
        $msg_type = 'error';
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_device') {
        require_once __DIR__ . '/inc/devices.php';
        $ok = wcc_device_revoke($pdo, $uid, (int)($_POST['device_id'] ?? 0), $uid, 'Revoked by its owner');
        $msg = $ok ? __('profile.devices.revoked') : __('profile.devices.err_revoke');
        $msg_type = $ok ? 'success' : 'error';
    }

    // --- Handle: Save UI language (profile only) ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_locale') {
        $newLoc = wcc_locale_normalize($_POST['locale'] ?? 'en');
        wcc_set_locale($newLoc, true, $uid);
        $msg = __('lang.saved');
        $msg_type = 'success';
    }

    // --- Handle: Save personal session timeout ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_timeout') {
        if (!can('personal_session_timeout')) {
            $msg = __('profile.timeout_locked_help');
            $msg_type = 'error';
        } else {
            $mins = isset($_POST['personal_timeout']) && $_POST['personal_timeout'] !== ''
                ? max(1, min(1440, (int)$_POST['personal_timeout']))
                : null;
            $pdo->prepare("UPDATE users SET session_timeout_mins = ? WHERE user_id = ?")->execute([$mins, $uid]);
            $_SESSION['personal_timeout'] = $mins;
            $msg = $mins ? __('profile.timeout_set', ['mins' => $mins]) : __('profile.timeout_global');
            $GLOBALS['wcc_sync_session_timer'] = true;
        }
    }

    // --- Handle: Update own basic profile (self-service, like industry leaders) ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_profile') {
        $full_name = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $department = trim($_POST['department'] ?? '');
        /* not the badge number (2026-10-28): it is the identity stamped on every intervention and comment and a way to
           sign in, so a person who set their own to someone else's badge or username wrote work in that person's name
           and could lock them out of signing in. An administrator sets it on the People page. */

        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $msg = __('profile.invalid_email');
            $msg_type = 'error';
        } else {
            $pdo->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, department = ? WHERE user_id = ?")
                ->execute([$full_name ?: null, $email ?: null, $phone ?: null, $department ?: null, $uid]);
            $msg = __('profile.details_updated');
            $msg_type = 'success';
        }
    }

    // --- Handle: Change own password ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
        $current  = $_POST['current_password'] ?? '';
        $new_pw   = $_POST['new_password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        /* throttled (inc/signin.php): a stolen session must not be able to guess the password that
           changing it requires - this check had no limit until 2026-10-12 */
        require_once __DIR__ . '/inc/signin.php';
        if (!wcc_signin_reauth($pdo, (int)$uid, (string)$current)) {
            $msg = __('profile.password_incorrect'); $msg_type = 'error';
        } elseif (strlen($new_pw) < 6) {
            $msg = __('profile.password_short'); $msg_type = 'error';
        } elseif ($new_pw !== $confirm) {
            $msg = __('profile.password_mismatch'); $msg_type = 'error';
        } elseif ($new_pw === 'password') {
            $msg = __('pw.cannot_default'); $msg_type = 'error';
        } else {
            $newHash = password_hash($new_pw, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE user_id = ?");
            $upd->execute([$newHash, $uid]);
            if ($upd->rowCount() < 1) {
                // Same hash edge case is rare; verify write by re-read
                $check = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ?");
                $check->execute([$uid]);
                $stored = (string)$check->fetchColumn();
                if (!password_verify($new_pw, $stored)) {
                    $msg = __('pw.db_error'); $msg_type = 'error';
                } else {
                    $_SESSION['must_change_password'] = false;
                    $msg = __('profile.password_updated');
                }
            } else {
                $_SESSION['must_change_password'] = false;
                $msg = __('profile.password_updated');
            }
        }
    }

    // Fetch current user data
    $me = $pdo->prepare("SELECT username, role_level, created_at, session_timeout_mins, email, full_name, phone, department, status, badge_number, locale FROM users WHERE user_id = ?");
    $me->execute([$uid]);
    $me = $me->fetch(PDO::FETCH_ASSOC);
    if ($me) {
        wcc_i18n_sync_from_user($me);
    }
    $currentLocale = wcc_locale();

    // Fetch global default timeout for display
    $global_timeout = wcc_global_lockout_minutes($pdo);
    $can_personal_timeout = can('personal_session_timeout');
    $resolved_timeout = wcc_resolve_session_minutes($pdo, $me['session_timeout_mins'] ?? null, $_SESSION['permissions'] ?? []);

    // --- Personal Stats ---
    $username = $me['username'];

    // Intervention records are filed under a display name today and under a username
    // in older rows, and announced_by / closed_by have the same split. Matching on a
    // single spelling silently zeroes a technician's whole profile, so every personal
    // stat below matches any alias this user's work could be recorded under.
    $myAliases = wcc_tech_aliases($me);
    $aliasPh   = wcc_tech_alias_placeholders($myAliases);

    // Total Interventions & Avg Wrench Time
    $statStmt = $pdo->prepare("
        SELECT COUNT(*) as total_interventions,
               AVG(CASE WHEN action_end > action_start THEN TIMESTAMPDIFF(MINUTE, action_start, action_end) ELSE NULL END) as avg_wrench_time
        FROM ticket_actions
        WHERE tech_name IN ($aliasPh)
          AND (fault_type IS NULL OR fault_type <> 'COMPANION_DEMO_SEED')
    ");
    $statStmt->execute($myAliases);
    $myStats = $statStmt->fetch(PDO::FETCH_ASSOC);
    $total_interventions = $myStats['total_interventions'] ?? 0;
    $avg_wrench_time = $myStats['avg_wrench_time'] ? round((float)$myStats['avg_wrench_time']) : 0;

    // Tickets Reported
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM active_tickets WHERE announced_by IN ($aliasPh)");
    $stmt->execute($myAliases);
    $tickets_reported = $stmt->fetchColumn();

    // Tickets Closed Out (previously referenced but never computed)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM active_tickets WHERE closed_by IN ($aliasPh) AND status = 'CLOSED'");
    $stmt->execute($myAliases);
    $tickets_closed = $stmt->fetchColumn();

    // --- Active Work Orders ---
    $stmt = $pdo->prepare("
        SELECT w.*, e.equip_name
        FROM work_orders w
        LEFT JOIN equipment e ON w.equipment_id = e.equip_id
        WHERE w.assigned_to = ? AND w.status IN ('Scheduled', 'In Progress')
        ORDER BY w.scheduled_date ASC
    ");
    $stmt->execute([$uid]);
    $myWorkOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Recent Activity ---
    $stmt = $pdo->prepare("
        SELECT ticket_id, action_taken, timestamp_logged
        FROM ticket_actions
        WHERE tech_name IN ($aliasPh)
        ORDER BY timestamp_logged DESC
        LIMIT 5
    ");
    $stmt->execute($myAliases);
    $myRecentActivity = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // --- PTO Ledger Data ---
    require_once __DIR__ . '/inc/schedule_lib.php';
    $currentYear = (int)date('Y');
    $ptoSnap = wcc_pto_snapshot($pdo, (int)$uid, $currentYear);
    $myPto = ['balance' => $ptoSnap['balance'], 'replenish_rate' => $ptoSnap['replenish_rate']];
    $myPtoBooked = $ptoSnap['booked'];
    $myPtoLogs = $ptoSnap['logs'];
    require_once __DIR__ . '/inc/pto_monthly.php';
    $ptoHint = wcc_pto_monthly_hint($pdo);   /* OP-110: when the next monthly days come */
    /* DR-07 A14: the person's own time-off requests, and the result of their last action (shown once) */
    require_once __DIR__ . '/inc/pto_requests.php';
    $myPtoRequests = wcc_pto_requests_of($pdo, (int)$uid, 20);
    $ptoFlash = is_array($_SESSION['wcc_pto_flash'] ?? null) ? $_SESSION['wcc_pto_flash'] : null;
    unset($_SESSION['wcc_pto_flash']);
    $ptoToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();

} catch (PDOException $e) { wcc_user_error(__('error.load.profile'), $e->getMessage()); }

require_once __DIR__ . '/rbac.php';
$role_name = get_role_name((int)$me['role_level']);

$page_title = __('nav.my_profile');
require_once __DIR__ . '/inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .profile-grid {
        display: grid;
        grid-template-columns: 320px 1fr;
        gap: var(--space-6);
        margin-top: var(--space-6);
        align-items: start;
    }
    @media (max-width: 900px) { .profile-grid { grid-template-columns: 1fr; } }

    /* DR-07 A14: requesting time off */
    .pto-head { margin-top: var(--space-6) !important; }
    .pto-form { display: flex; flex-wrap: wrap; gap: 12px 16px; align-items: flex-end; margin-bottom: 14px; }
    .pto-form .field { display: flex; flex-direction: column; gap: 4px; margin: 0; }
    .pto-form .pto-note { flex: 1 1 220px; }
    .pto-form .pto-note input { width: 100%; }
    .pto-form .pto-part { border: none; padding: 0; display: flex; flex-direction: row; gap: 12px; align-items: center; }
    .pto-form .pto-part legend { font-size: 14px; font-weight: 600; color: var(--text-accent); padding: 0; margin-bottom: 4px; }
    .pto-form .pto-part label { display: flex; align-items: center; gap: 6px; margin: 0; white-space: nowrap; cursor: pointer; color: var(--text-primary); font-weight: normal; }
    .pto-help { flex-basis: 100%; margin: 0; font-size: 0.85em; color: var(--text-secondary); }
    .pto-requests { width: 100%; border-collapse: collapse; font-size: 0.9em; }
    .pto-requests th, .pto-requests td { text-align: left; padding: 8px; border-bottom: 1px solid var(--panel-border); vertical-align: top; }
    .pto-requests .pto-st-withdrawn, .pto-requests .pto-st-rejected { opacity: 0.75; }

    .profile-card {
        background: var(--panel-bg);
        backdrop-filter: blur(15px);
        border: 1px solid var(--panel-border);
        border-radius: var(--radius-lg);
        padding: var(--space-6);
        box-shadow: var(--shadow-1);
    }
    .profile-card h3 {
        color: var(--text-accent);
        margin: 0 0 18px 0;
        font-size: 1.05em;
        text-transform: uppercase;
        letter-spacing: 1px;
        border-bottom: 1px solid var(--panel-border);
        padding-bottom: 10px;
    }
    .avatar-ring {
        width: 80px; height: 80px;
        border-radius: 50%;
        background: linear-gradient(135deg, var(--text-accent), #7c3aed);
        display: flex; align-items: center; justify-content: center;
        font-size: 2.2em;
        margin: 0 auto 16px;
        box-shadow: 0 0 0 4px var(--panel-border), 0 0 20px var(--focus-ring);
    }
    .stat-row {
        display: flex; justify-content: space-between; align-items: center;
        padding: 8px 0;
        border-bottom: 1px solid var(--panel-border);
        font-size: var(--fs-sm);
    }
    .stat-row:last-child { border-bottom: none; }
    .stat-row .lbl { color: var(--text-secondary); }
    .stat-row .val { color: var(--text-primary); font-weight: 600; }
    .role-badge {
        display: inline-block;
        padding: 4px 12px; border-radius: var(--radius-full);
        background: var(--info-bg);
        border: 1px solid var(--text-accent);
        color: var(--text-accent);
        font-size: var(--fs-sm); font-weight: 700;
    }

    /* Timeout slider */
    .timeout-display {
        font-size: 2em; font-weight: 800; color: var(--text-accent);
        text-align: center; margin: 10px 0 4px;
    }
    .timeout-label { text-align:center; color: var(--text-muted); font-size: var(--fs-sm); margin-bottom: 16px; }
    input[type="range"] {
        width: 100%; -webkit-appearance: none; appearance: none;
        height: 6px; border-radius: 3px;
        background: linear-gradient(to right, var(--text-accent) 0%, var(--panel-border) 0%);
        outline: none; cursor: pointer;
    }
    input[type="range"]::-webkit-slider-thumb {
        -webkit-appearance: none; appearance: none;
        width: 20px; height: 20px; border-radius: 50%;
        background: var(--text-accent);
        box-shadow: 0 0 8px var(--focus-ring);
        cursor: pointer;
    }
    .preset-btns { display: flex; gap: 8px; margin-top: 14px; flex-wrap: wrap; }
    .preset-btn {
        flex: 1; min-width: 60px;
        padding: 6px 10px; border-radius: var(--radius-sm); font-size: var(--fs-xs); font-weight: 600;
        background: var(--surface-1); border: 1px solid var(--panel-border);
        color: var(--text-secondary); cursor: pointer; transition: all var(--transition-fast);
        font-family: inherit;
    }
    .preset-btn:hover, .preset-btn.active {
        background: var(--text-accent); color: var(--slate-900); border-color: var(--text-accent);
    }

    .msg {
        padding: 12px 18px; border-radius: var(--radius-md); margin-bottom: 20px;
        font-weight: 600; font-size: var(--fs-sm);
        border: 1px solid transparent;
    }
    .msg.success { background: var(--success-bg); color: var(--success); border-color: var(--success-border); }
    .msg.error   { background: var(--danger-bg);  color: var(--danger);  border-color: var(--danger-border); }

    .section-sep { margin: 20px 0; border: none; border-top: 1px solid var(--panel-border); }

    /* Performance widgets */
    .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 15px; margin-bottom: 25px; }
    .stat-box {
        background: var(--surface-1); border: 1px solid var(--panel-border);
        border-radius: var(--radius-lg); padding: var(--space-5); text-align: center;
        transition: transform var(--transition-fast), box-shadow var(--transition-fast);
    }
    .stat-box:hover { transform: translateY(-3px); box-shadow: var(--shadow-1); }
    .stat-box .val, .stat-box .stat-value { font-size: 2.2em; font-weight: 800; color: var(--text-accent); margin-bottom: 5px; }
    .stat-box .lbl, .stat-box .stat-label { font-size: var(--fs-xs); color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px; font-weight: 700; }

    .timeline-scroll { max-height: 250px; overflow-y: auto; padding-right: 8px; }
    .timeline-item { border-left: 2px solid var(--panel-border); padding-left: 15px; position: relative; margin-bottom: 18px; }
    .timeline-item:last-child { margin-bottom: 0; }
    .timeline-item::before {
        content: ''; position: absolute; left: -6px; top: 0; width: 10px; height: 10px;
        border-radius: 50%; background: var(--text-accent); box-shadow: 0 0 8px var(--text-accent);
    }
    .timeline-time { font-size: var(--fs-xs); color: var(--text-muted); font-weight: bold; margin-bottom: 4px; display: block; }
    .timeline-desc { font-size: var(--fs-sm); color: var(--text-primary); }
    .timeline-desc strong { color: var(--text-accent); }

    .wo-card {
        background: var(--surface-1); border: 1px solid var(--panel-border); border-left: 4px solid var(--amber-500);
        padding: 12px 15px; border-radius: var(--radius-sm); margin-bottom: 10px;
        display: flex; justify-content: space-between; align-items: center; gap: var(--space-3);
    }
    .wo-card:hover { background: var(--surface-2); }

    .device-list { width: 100%; border-collapse: collapse; margin-top: 14px; font-size: 0.92em; }
    .device-list th, .device-list td { padding: 8px 6px; border-bottom: 1px solid var(--panel-border); text-align: start; vertical-align: middle; }
    .device-list th { color: var(--text-secondary); font-weight: 600; font-size: 0.85em; }
    .device-revoked td { color: var(--text-secondary); text-decoration: line-through; }
    .device-pair-form { display: flex; gap: 10px; flex-wrap: wrap; align-items: end; margin-top: 12px; }
    .device-pair-form .field { flex: 1 1 200px; margin: 0; }
    .device-pair-result { margin: 14px 0; padding: 16px; border: 1px solid var(--success); border-radius: var(--radius-md); background: var(--surface-1); text-align: center; }
    .device-qr { display: inline-block; padding: 10px; background: #ffffff; border-radius: 8px; margin: 10px auto; }
    .device-token { display: block; word-break: break-all; font-size: 0.85em; padding: 8px; user-select: all; }
    .device-help { color: var(--text-secondary); font-size: 0.9em; margin: 0 0 6px; }
</style>
<?php include 'nav.php'; ?>

<main class="dashboard-container">
    <div class="page-header">
        <h1>👤 <?= __e('nav.my_profile') ?></h1>
    </div>

    <?php if ($msg): ?>
        <div class="msg <?= htmlspecialchars((string)($msg_type), ENT_QUOTES, 'UTF-8') ?>" role="<?= $msg_type === 'error' ? 'alert' : 'status' ?>"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>

    <div class="profile-grid">

        <!-- LEFT COLUMN: Identity card -->
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-direction:column; gap:20px;">

            <div class="profile-card" data-cn="<?= WCC_CN ?>" data-css="text-align:center;">
                <div class="avatar-ring" aria-hidden="true">👤</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.4em; font-weight:800; color:var(--text-primary); margin-bottom:6px;">
                    <?= htmlspecialchars($me['full_name'] ?: strtoupper((string)$me['username'])) ?>
                    <span class="fs-xs text-muted" data-cn="<?= WCC_CN ?>" data-css="display:block; font-weight:600;"><?= __e('profile.badge', ['n' => $me['badge_number'] ?? __('common.na')]) ?></span>
                </div>
                <div class="role-badge">L<?= htmlspecialchars((string)($me['role_level']), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string)($role_name), ENT_QUOTES, 'UTF-8') ?></div>
                <hr class="section-sep">
                <div class="stat-row">
                    <span class="lbl"><?= __e('profile.user_id') ?></span>
                    <span class="val">#<?= htmlspecialchars((string)($uid), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="stat-row">
                    <span class="lbl"><?= __e('profile.member_since') ?></span>
                    <span class="val"><?= wcc_date('d M Y', strtotime((string)$me['created_at'])) ?></span>
                </div>
                <div class="stat-row">
                    <span class="lbl"><?= __e('profile.session_timeout_row') ?></span>
                    <span class="val">
                        <?= $me['session_timeout_mins']
                            ? __e('profile.min_personal', ['mins' => $me['session_timeout_mins']])
                            : __e('profile.min_global', ['mins' => $global_timeout]) ?>
                    </span>
                </div>
            </div>

            <!-- Self-service profile edit -->
            <div class="profile-card">
                <h2>✏️ <?= __e('profile.edit') ?></h2>
                <form method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_profile">
                    <div class="field">
                        <label for="pf_full_name"><?= __e('profile.full_name') ?></label>
                        <input type="text" id="pf_full_name" name="full_name" value="<?= htmlspecialchars($me['full_name'] ?? '') ?>" autocomplete="name">
                    </div>
                    <div class="field">
                        <label for="pf_email"><?= __e('profile.email') ?></label>
                        <input type="email" id="pf_email" name="email" value="<?= htmlspecialchars($me['email'] ?? '') ?>" autocomplete="email">
                    </div>
                    <div class="field">
                        <label for="pf_phone"><?= __e('profile.phone') ?></label>
                        <input type="text" id="pf_phone" name="phone" value="<?= htmlspecialchars($me['phone'] ?? '') ?>" autocomplete="tel">
                    </div>
                    <div class="field">
                        <label for="pf_department"><?= __e('profile.department') ?></label>
                        <input type="text" id="pf_department" name="department" value="<?= htmlspecialchars($me['department'] ?? '') ?>">
                    </div>
                    <div class="field">
                        <label for="pf_badge_number"><?= __e('profile.badge_number') ?></label>
                        <input type="text" id="pf_badge_number" value="<?= htmlspecialchars($me['badge_number'] ?? '') ?>" readonly aria-describedby="pf_badge_hint">
                        <span class="fs-xs text-muted" id="pf_badge_hint"><?= __e('profile.badge_admin_only') ?></span>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block"><?= __e('profile.save') ?></button>
                </form>
            </div>

            <!-- Change Password -->
            <div class="profile-card">
                <h2>🔑 <?= __e('profile.change_password') ?></h2>
                <form id="changePasswordForm" method="POST" action="/my_profile.php"
                      data-confirm-msg="<?= htmlspecialchars(__('profile.confirm_change_pw'), ENT_QUOTES, 'UTF-8') ?>"
                      data-confirm-btn="<?= htmlspecialchars(__('profile.update_password'), ENT_QUOTES, 'UTF-8') ?>"
                      data-cn="<?= WCC_CN ?>" data-on-submit="return wccSubmitPasswordChange(event);">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="change_password">
                    <div class="field">
                        <label for="pw_current"><?= __e('profile.current_password') ?></label>
                        <input type="password" id="pw_current" name="current_password" required autocomplete="current-password">
                    </div>
                    <div class="field">
                        <label for="pw_new"><?= __e('profile.new_password') ?></label>
                        <input type="password" id="pw_new" name="new_password" required minlength="6" autocomplete="new-password">
                    </div>
                    <div class="field">
                        <label for="pw_confirm"><?= __e('profile.confirm_password') ?></label>
                        <input type="password" id="pw_confirm" name="confirm_password" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary btn-block"><?= __e('profile.update_password') ?></button>
                </form>
            </div>
            <script nonce="<?= WCC_CN ?>">
            // Avoid embedding JSON strings inside onclick="..." (breaks HTML attributes).
            window.wccSubmitPasswordChange = function (e) {
                var form = e.target;
                if (form.dataset.pwConfirmed === '1') {
                    form.dataset.pwConfirmed = '0';
                    return true;
                }
                e.preventDefault();
                var msg = form.getAttribute('data-confirm-msg') || t('profile.change_password_q');
                var btn = form.getAttribute('data-confirm-btn') || t('profile.update_password');
                var go = function () {
                    form.dataset.pwConfirmed = '1';
                    // requestSubmit re-fires onsubmit with the flag set
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.submit();
                    }
                };
                if (typeof openWccConfirm === 'function') {
                    openWccConfirm(msg, go, btn);
                } else if (window.confirm(msg)) {
                    go();
                }
                return false;
            };
            </script>

            <!-- Companion app: paired devices (inc/devices.php) -->
            <?php
            require_once __DIR__ . '/inc/devices.php';
            $wccDevices = wcc_device_list($pdo, $uid);
            $wccDeviceFlash = $_SESSION['wcc_device_flash'] ?? null;
            unset($_SESSION['wcc_device_flash']);
            ?>
            <div class="profile-card" id="devices">
                <h2>📱 <?= __e('profile.devices.title') ?></h2>
                <p class="device-help"><?= __e('profile.devices.help') ?></p>
                <?php if (is_array($wccDeviceFlash) && !empty($wccDeviceFlash['token'])): ?>
                    <div class="device-pair-result" role="status">
                        <p><strong><?= __e('profile.devices.scan_now', ['label' => (string)$wccDeviceFlash['label']]) ?></strong></p>
                        <div id="wccDeviceQr" class="device-qr" data-token="<?= htmlspecialchars((string)$wccDeviceFlash['token'], ENT_QUOTES, 'UTF-8') ?>"></div>
                        <p class="device-help"><?= __e('profile.devices.or_type') ?></p>
                        <code class="device-token"><?= htmlspecialchars((string)$wccDeviceFlash['token'], ENT_QUOTES, 'UTF-8') ?></code>
                        <p class="device-help"><?= __e('profile.devices.shown_once') ?></p>
                    </div>
                    <script src="<?= wcc_asset('/js/qrcode.min.js') ?>" nonce="<?= WCC_CN ?>"></script>
                    <script nonce="<?= WCC_CN ?>">
                    (function () {
                        var box = document.getElementById('wccDeviceQr');
                        if (!box || typeof QRCode === 'undefined') { return; }
                        /* what the app reads: this server's address and the device token */
                        var payload = JSON.stringify({ wcc: 'pair', v: 1, url: location.origin, token: box.getAttribute('data-token') || '' });
                        new QRCode(box, { text: payload, width: 220, height: 220, colorDark: '#000000', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
                    })();
                    </script>
                <?php endif; ?>
                <form method="POST" action="/my_profile.php#devices" class="device-pair-form">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="pair_device">
                    <div class="field">
                        <label for="deviceLabel"><?= __e('profile.devices.label') ?></label>
                        <input type="text" id="deviceLabel" name="device_label" maxlength="80" required placeholder="<?= __e('profile.devices.label_placeholder') ?>">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= __e('profile.devices.pair') ?></button>
                </form>
                <?php if ($wccDevices): ?>
                    <div class="table-scroll">
                    <table class="device-list">
                        <thead><tr>
                            <th><?= __e('profile.devices.col_device') ?></th>
                            <th><?= __e('profile.devices.col_paired') ?></th>
                            <th><?= __e('profile.devices.col_last_used') ?></th>
                            <th></th>
                        </tr></thead>
                        <tbody>
                        <?php
                        /* the card is a narrow column: this year's dates without the year, older ones without the time
                           (a full "18 Oct 2026, 00:01" broke over three lines) */
                        $devWhen = static function (string $at): string {
                            $t = (int)strtotime($at);
                            return wcc_date(date('Y', $t) === date('Y') ? 'd M, H:i' : 'd M Y', $t);
                        };
                        foreach ($wccDevices as $d): $revoked = $d['revoked_at'] !== null; ?>
                            <tr class="<?= $revoked ? 'device-revoked' : '' ?>">
                                <td><?= htmlspecialchars((string)$d['label'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($devWhen((string)$d['created_at']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= $d['last_used_at'] !== null ? htmlspecialchars($devWhen((string)$d['last_used_at']), ENT_QUOTES, 'UTF-8') : __e('profile.devices.never_used') ?></td>
                                <td>
                                    <?php if ($revoked): ?>
                                        <?= __e('profile.devices.revoked_on', ['date' => $devWhen((string)$d['revoked_at'])]) ?>
                                    <?php else: ?>
                                        <form method="POST" action="/my_profile.php#devices"
                                              data-confirm-msg="<?= htmlspecialchars(__('profile.devices.revoke_confirm', ['label' => (string)$d['label']]), ENT_QUOTES, 'UTF-8') ?>"
                                              data-confirm-btn="<?= htmlspecialchars(__('profile.devices.revoke'), ENT_QUOTES, 'UTF-8') ?>"
                                              data-cn="<?= WCC_CN ?>" data-on-submit="return wccDeviceRevokeConfirm(event);">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="revoke_device">
                                            <input type="hidden" name="device_id" value="<?= (int)$d['device_id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm"><?= __e('profile.devices.revoke') ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
            </div>
            <script nonce="<?= WCC_CN ?>">
            window.wccDeviceRevokeConfirm = function (e) {
                var form = e.target;
                if (form.dataset.confirmed === '1') { return true; }
                e.preventDefault();
                var go = function () { form.dataset.confirmed = '1'; form.submit(); };
                if (typeof openWccConfirm === 'function') { openWccConfirm(form.getAttribute('data-confirm-msg') || '', go, form.getAttribute('data-confirm-btn') || ''); }
                else if (window.confirm(form.getAttribute('data-confirm-msg') || '')) { go(); }
                return false;
            };
            </script>
        </div>

        <!-- RIGHT COLUMN: Preferences & Dashboards -->
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-direction:column; gap:20px;">

            <!-- Performance Dashboard -->
            <div class="profile-card">
                <h2>📈 <?= __e('profile.performance') ?></h2>
                <div class="stats-grid">
                    <div class="stat-box">
                        <div class="val"><?= htmlspecialchars((string)($total_interventions), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="lbl"><?= __e('profile.interventions') ?></div>
                    </div>
                    <div class="stat-box">
                        <div class="val"><?= htmlspecialchars((string)($avg_wrench_time), ENT_QUOTES, 'UTF-8') ?><span data-cn="<?= WCC_CN ?>" data-css="font-size:0.5em;">m</span></div>
                        <div class="lbl"><?= __e('profile.avg_wrench') ?></div>
                    </div>
                    <div class="stat-box">
                        <div class="val"><?= htmlspecialchars((string)($tickets_reported), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="lbl"><?= __e('profile.tickets_reported') ?></div>
                    </div>
                    <div class="stat-box">
                        <div class="val"><?= htmlspecialchars((string)($tickets_closed), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="lbl"><?= __e('profile.tickets_closed') ?></div>
                    </div>
                </div>

            </div>

            <!-- PTO Box -->
            <div class="profile-card" id="time-off">
                <h2>🏖️ <?= __e('profile.pto_title', ['year' => $currentYear]) ?></h2>
                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:20px;">
                    <div>
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px;">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;"><?= __e('profile.current_balance') ?></div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:2.5em; font-weight:bold; color:<?= ((float)$myPto['balance'] < 0) ? 'var(--danger)' : 'var(--text-accent)' ?>; line-height:1;"><?= htmlspecialchars((string)$myPto['balance']) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.4em; color:var(--text-secondary); font-weight:normal;"><?= __e('profile.days_unit') ?></span></div>
                        </div>
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:12px;">
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;"><?= __e('profile.booked_this_year') ?></div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.5em; font-weight:bold; color:var(--text-primary);"><?= htmlspecialchars(wcc_pto_days_text((float)$myPtoBooked)) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.5em; color:var(--text-secondary); font-weight:normal;"><?= __e('profile.days_unit') ?></span></div>
                        </div>
                        <div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;"><?= __e('profile.monthly_replenish') ?></div>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.5em; font-weight:bold; color:var(--text-primary);"><?= htmlspecialchars((string)$myPto['replenish_rate']) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.5em; color:var(--text-secondary); font-weight:normal;"><?= __e('profile.days_per_month') ?></span></div>
                            <?php if ((float)$myPto['replenish_rate'] > 0 && $ptoHint !== ''): ?><div class="pto-rate-hint" data-cn="<?= WCC_CN ?>" data-css="font-size:0.72rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($ptoHint, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                        </div>
                    </div>
                    <div>
                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.9em; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px; margin-bottom:5px;"><?= __e('profile.recent_pto_activity') ?></div>
                        <div data-cn="<?= WCC_CN ?>" data-css="max-height: 140px; overflow-y:auto; border: 1px solid var(--panel-border); border-radius:var(--radius-md); padding:10px; background: rgba(0,0,0,0.2); font-size: 0.85em; color:var(--text-secondary);">
                            <?php if (!empty($myPtoLogs)): ?>
                                <?php foreach ($myPtoLogs as $log): ?>
                                    <div data-cn="<?= WCC_CN ?>" data-css="border-bottom: 1px solid rgba(255,255,255,0.05); padding-bottom:5px; margin-bottom:5px;">
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; margin-bottom:2px;">
                                            <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars(wcc_date('M j, Y', strtotime((string)$log['created_at']))) ?></strong>
                                            <span data-cn="<?= WCC_CN ?>" data-css="color: <?= $log['amount'] < 0 ? '#ef4444' : '#10b981' ?>; font-weight:bold; background:<?= $log['amount'] < 0 ? 'rgba(239,68,68,0.1)' : 'rgba(16,185,129,0.1)' ?>; padding:2px 6px; border-radius:12px;">
                                                <?= $log['amount'] > 0 ? '+' : '' ?><?= htmlspecialchars((string)($log['amount']), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-style:italic;"><?= htmlspecialchars(wcc_pto_log_text($log), ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div data-cn="<?= WCC_CN ?>" data-css="font-style:italic; text-align:center; padding:20px 0; opacity:0.6;"><?= __e('profile.no_pto_activity') ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- DR-07 A14: request time off - the person's own; a manage_pto holder accepts it -->
                <h3 class="pto-head"><?= __e('profile.pto.request_title') ?></h3>
                <?php if ($ptoFlash): ?>
                    <div class="msg <?= !empty($ptoFlash['ok']) ? 'success' : 'error' ?>" role="<?= !empty($ptoFlash['ok']) ? 'status' : 'alert' ?>"><?= htmlspecialchars((string)$ptoFlash['msg'], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php $ptoForm = is_array($ptoFlash['form'] ?? null) ? $ptoFlash['form'] : []; ?>
                <form method="POST" action="/my_profile.php#time-off" class="pto-form">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="pto_request">
                    <div class="field">
                        <label for="ptoFrom"><?= __e('profile.pto.from') ?></label>
                        <input type="date" id="ptoFrom" name="start_date" required min="<?= htmlspecialchars($ptoToday, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string)($ptoForm['start_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label for="ptoTo"><?= __e('profile.pto.to') ?></label>
                        <input type="date" id="ptoTo" name="end_date" required min="<?= htmlspecialchars($ptoToday, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string)($ptoForm['end_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <fieldset class="field pto-part">
                        <legend><?= __e('profile.pto.part') ?></legend>
                        <label><input type="radio" name="day_part" value="full" <?= ($ptoForm['day_part'] ?? 'full') !== 'half' ? 'checked' : '' ?>> <?= __e('profile.pto.full_days') ?></label>
                        <label><input type="radio" name="day_part" value="half" <?= ($ptoForm['day_part'] ?? '') === 'half' ? 'checked' : '' ?>> <?= __e('profile.pto.half_days') ?></label>
                    </fieldset>
                    <div class="field pto-note">
                        <label for="ptoNote"><?= __e('profile.pto.note') ?></label>
                        <input type="text" id="ptoNote" name="note" maxlength="255" value="<?= htmlspecialchars((string)($ptoForm['note'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <p class="pto-help"><?= __e('profile.pto.help') ?></p>
                    <button type="submit" class="btn btn-primary"><?= __e('profile.pto.send') ?></button>
                </form>
                <?php if ($myPtoRequests): ?>
                    <div class="table-scroll">
                    <table class="pto-requests">
                        <thead><tr>
                            <th><?= __e('profile.pto.col_dates') ?></th>
                            <th><?= __e('profile.pto.col_days') ?></th>
                            <th><?= __e('profile.pto.col_status') ?></th>
                            <th></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($myPtoRequests as $pr):
                            $prStatus = (string)$pr['status'];
                            $prCanWithdraw = $prStatus === 'pending' || ($prStatus === 'approved' && (string)$pr['start_date'] > $ptoToday);
                            $prStatusText = match ($prStatus) {
                                'pending'   => __('profile.pto.st_pending'),
                                'approved'  => __('profile.pto.st_approved', ['name' => (string)($pr['decided_by_name'] ?? '')])
                                               . ((string)($pr['decision_note'] ?? '') !== '' ? ': ' . (string)$pr['decision_note'] : ''),   /* the approver's note was stored, never shown */
                                'rejected'  => __('profile.pto.st_rejected', ['reason' => (string)($pr['decision_note'] ?? '')]),
                                default     => __('profile.pto.st_withdrawn'),
                            }; ?>
                            <tr class="pto-st-<?= htmlspecialchars($prStatus, ENT_QUOTES, 'UTF-8') ?>">
                                <td><?= htmlspecialchars(wcc_date('d M Y', (int)strtotime((string)$pr['start_date'])) . ' - ' . wcc_date('d M Y', (int)strtotime((string)$pr['end_date'])), ENT_QUOTES, 'UTF-8') ?><?= $pr['day_part'] === 'half' ? ' · ' . __e('profile.pto.half_days') : '' ?><?php if ((string)($pr['note'] ?? '') !== ''): ?><br><small><?= htmlspecialchars((string)$pr['note'], ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?></td>
                                <td><?= htmlspecialchars(wcc_pto_days_text((float)$pr['days']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($prStatusText, ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <?php if ($prCanWithdraw): ?>
                                        <form method="POST" action="/my_profile.php#time-off"
                                              data-confirm-msg="<?= htmlspecialchars(__($prStatus === 'approved' ? 'profile.pto.withdraw_confirm_approved' : 'profile.pto.withdraw_confirm'), ENT_QUOTES, 'UTF-8') ?>"
                                              data-confirm-btn="<?= htmlspecialchars(__('profile.pto.withdraw'), ENT_QUOTES, 'UTF-8') ?>"
                                              data-cn="<?= WCC_CN ?>" data-on-submit="return wccDeviceRevokeConfirm(event);">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="pto_withdraw">
                                            <input type="hidden" name="request_id" value="<?= (int)$pr['request_id'] ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm"><?= __e('profile.pto.withdraw') ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Personal Schedule Accordion -->
            <div class="profile-card">
                <details data-cn="<?= WCC_CN ?>" data-css="cursor: pointer;">
                    <summary data-cn="<?= WCC_CN ?>" data-css="font-size: 1.17em; font-weight: bold; margin-bottom: 0;">📅 <?= __e('profile.my_schedule') ?></summary>
                    <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center; margin-bottom: 10px;">
                            <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="changeMyMonth(-1)">&#8592;</button>
                            <span id="myMonthLabel" data-cn="<?= WCC_CN ?>" data-css="font-weight:bold;"></span>
                            <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="changeMyMonth(1)">&#8594;</button>
                        </div>
                        <div id="myScheduleGrid" data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(7, 1fr); gap:4px; text-align:center; font-size:0.85em;">
                            <!-- JS fills -->
                        </div>
                        <script nonce="<?= WCC_CN ?>">
                            let myCurrentDate = new Date();
                            myCurrentDate.setDate(1);
                            
                            function changeMyMonth(delta) {
                                myCurrentDate.setMonth(myCurrentDate.getMonth() + delta);
                                loadMySchedule();
                            }
                            
                            async function loadMySchedule() {
                                let y = myCurrentDate.getFullYear();
                                let m = myCurrentDate.getMonth() + 1;
                                document.getElementById('myMonthLabel').innerText = wccFormatDate(myCurrentDate, { month: 'long', year: 'numeric' });
                                
                                let res = await fetch(`/api/schedule.php?user_id=<?= $uid ?>&year=${y}&month=${m}`);
                                let json = await res.json();
                                if(json.status === 'success') renderMySchedule(y, m, json.data, json.settings);
                            }
                            
                            function renderMySchedule(year, month, shifts, settings) {
                                let grid = document.getElementById('myScheduleGrid');
                                grid.innerHTML = '';
                                wccWeekdayNames('short').forEach(function (n) {
                                    var h = document.createElement('div');
                                    h.textContent = n;
                                    grid.appendChild(h);
                                });
                                
                                let daysInMonth = new Date(year, month, 0).getDate();
                                let firstDay = new Date(year, month - 1, 1).getDay();
                                
                                let shiftMap = {};
                                shifts.forEach(s => shiftMap[s.shift_date] = s);
                                
                                let holidays = [];
                                try { holidays = JSON.parse(settings.plant_holidays || '[]'); } catch(e){}
                                
                                let colors = {
                                    day: {bg: '#3b82f6', text: '#fff'},
                                    night: {bg: '#1e3a8a', text: '#fff'},
                                    weekend: {bg: '#8b5cf6', text: '#fff'},
                                    central: {bg: '#10b981', text: '#fff'},
                                    pto: {bg: '#ec4899', text: '#fff'},
                                    sick: {bg: '#f43f5e', text: '#fff'},
                                    custom: {bg: '#8b5cf6', text: '#fff'},
                                    holiday: {bg: '#f59e0b', text: '#fff'},
                                    off: {bg: '#6b7280', text: '#fff'}
                                };
                                /* the stored colours go into data-css below: take only well-formed hex, per entry - the save
                                   endpoint validates, but a restored or migrated settings row would not have passed through it */
                                try {
                                    const stored = JSON.parse(settings.schedule_colors || '{}');
                                    const hex = (v) => typeof v === 'string' && /^#[0-9a-fA-F]{3,8}$/.test(v);
                                    Object.keys(colors).forEach((k) => {
                                        const c = stored && stored[k];
                                        if (c && hex(c.bg)) { colors[k].bg = c.bg; }
                                        if (c && hex(c.text)) { colors[k].text = c.text; }
                                    });
                                } catch(e){}
                                
                                for(let i=0; i<firstDay; i++) {
                                    let div = document.createElement('div');
                                    grid.appendChild(div);
                                }
                                
                                for(let d=1; d<=daysInMonth; d++) {
                                    let div = document.createElement('div');
                                    let curDate = new Date(year, month - 1, d);
                                    let isWe = (curDate.getDay()===0 || curDate.getDay()===6);
                                    let iso = `${year}-${String(month).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
                                    let isHol = holidays.includes(iso);
                                    
                                    div.style.border = '1px solid var(--panel-border)';
                                    div.style.padding = '4px';
                                    div.style.borderRadius = '4px';
                                    if(isWe) div.style.background = 'rgba(0,0,0,0.1)';
                                    
                                    let html = `<div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; ${isHol ? 'color:#f59e0b;' : ''}">${d}</div>`;
                                    let s = shiftMap[iso];
                                    if(s) {
                                        let bg = '', txt = '', label = '';
                                        if (s.shift_type === 'work' || s.shift_type === 'work_day' || s.shift_type === 'work_night' || s.shift_type === 'work_central') {
                                            if (s.shift_type === 'work_day') { label = escapeHtml(t('schedule.short.work_day')); bg = colors.day.bg; txt = colors.day.text; }
                                            else if (s.shift_type === 'work_night') { label = escapeHtml(t('schedule.short.work_night')); bg = colors.night.bg; txt = colors.night.text; }
                                            else if (s.shift_type === 'work_central') { label = escapeHtml(t('schedule.short.work_central')); bg = colors.central.bg; txt = colors.central.text; }
                                            else {
                                                label = `${(s.shift_start||'').substring(0,5)}<br>${(s.shift_end||'').substring(0,5)}`;
                                                if (s.shift_start === '14:00:00' && s.shift_end === '22:00:00') { bg = colors.night.bg; txt = colors.night.text; label = escapeHtml(t('schedule.short.work_night')); }
                                                else if (s.shift_start === '06:00:00' && s.shift_end === '14:00:00') { bg = colors.day.bg; txt = colors.day.text; label = escapeHtml(t('schedule.short.work_day')); }
                                                else if (s.shift_start === '08:00:00' && s.shift_end === '16:30:00') { bg = colors.central.bg; txt = colors.central.text; label = escapeHtml(t('schedule.short.work_central')); }
                                                else { bg = colors.day.bg; txt = colors.day.text; }
                                            }
                                            if (isWe) { bg = colors.weekend.bg; txt = colors.weekend.text; }
                                        } else if (s.shift_type === 'pto') {
                                            label = escapeHtml(t('schedule.short.pto')); bg = colors.pto.bg; txt = colors.pto.text;
                                        } else if (s.shift_type === 'sick') {
                                            label = escapeHtml(t('schedule.short.sick')); bg = colors.sick.bg; txt = colors.sick.text;
                                        } else if (s.shift_type === 'custom') {
                                            label = escapeHtml(t('schedule.short.custom')); bg = colors.custom.bg; txt = colors.custom.text;
                                        } else if (s.shift_type === 'off') {
                                            label = escapeHtml(t('schedule.short.off')); bg = colors.off.bg; txt = colors.off.text;
                                        } else if (s.shift_type === 'holiday') {
                                            label = escapeHtml(t('schedule.short.holiday')); bg = colors.holiday.bg; txt = colors.holiday.text;
                                        }
                                        
                                        if(label) {
                                            html += `<div data-cn="<?= WCC_CN ?>" data-css="background:${bg}; color:${txt}; font-size:0.75em; border-radius:2px; margin-top:2px;">${label}</div>`;
                                        }
                                    }
                                    div.innerHTML = html;
                                    grid.appendChild(div);
                                }
                            }
                            
                            document.addEventListener('DOMContentLoaded', loadMySchedule);
                        </script>
                    </div>
                </details>
            </div>

            <!-- Active Work Orders -->
            <div class="profile-card">
                <h2>📋 <?= __e('profile.active_wos') ?></h2>
                <?php if(empty($myWorkOrders)): ?>
                    <div class="wcc-empty"><span class="empty-icon" aria-hidden="true">🎉</span><p><?= __e('profile.no_active_wos') ?></p></div>
                <?php else: ?>
                    <div class="timeline-scroll">
                        <?php foreach($myWorkOrders as $wo): ?>
                            <div class="wo-card">
                                <div>
                                    <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('profile.wo_n', ['id' => $wo['wo_id']]) ?></strong> — <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); font-size:var(--fs-sm);"><?= htmlspecialchars(__enum('wo.status', $wo['status'])) ?></span><br>
                                    <span class="text-muted fs-sm"><?= htmlspecialchars($wo['equip_name'] ?? __('ticket.unknown_machine')) ?></span>
                                </div>
                                <a class="btn btn-sm" href="/_maint/work_orders.php"><?= __e('common.view') ?></a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Recent Activity -->
            <div class="profile-card">
                <h2>📜 <?= __e('profile.recent_activity') ?></h2>
                <?php if(empty($myRecentActivity)): ?>
                    <div class="wcc-empty"><span class="empty-icon" aria-hidden="true">📭</span><p><?= __e('profile.no_recent') ?></p></div>
                <?php else: ?>
                    <div class="timeline-scroll">
                        <?php foreach($myRecentActivity as $act): ?>
                            <div class="timeline-item">
                                <span class="timeline-time"><?= htmlspecialchars(wcc_date('d M Y - H:i', strtotime((string)$act['timestamp_logged']))) ?></span>
                                <div class="timeline-desc">
                                    <?= __e('profile.logged_action', ['id' => $act['ticket_id']]) ?><br>
                                    <span class="text-muted fs-sm">"<?= htmlspecialchars((string)$act['action_taken']) ?>"</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Session Timeout -->
            <div class="profile-card">
                <h2>⏱️ <?= __e('profile.session_timeout') ?></h2>
                <?php if ($can_personal_timeout): ?>
                <p class="text-muted fs-sm" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">
                    <?= __e('profile.timeout_help', ['mins' => $global_timeout]) ?>
                </p>
                <form method="POST" id="timeoutForm">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_timeout">
                    <input type="hidden" name="personal_timeout" id="timeoutHidden"
                        value="<?= htmlspecialchars((string)($me['session_timeout_mins'] ?? '')) ?>">

                    <div class="timeout-display" id="timeoutDisplay">
                        <?= $me['session_timeout_mins'] ? __e('profile.min_n', ['n' => $me['session_timeout_mins']]) : __e('profile.global_display', ['mins' => $global_timeout]) ?>
                    </div>
                    <div class="timeout-label" id="timeoutSublabel">
                        <?= $me['session_timeout_mins'] ? __e('profile.personal_active') : __e('profile.no_override') ?>
                    </div>

                    <input type="range" id="timeoutSlider" min="5" max="480" step="5"
                        aria-label="<?= __e('profile.timeout_label') ?>"
                        value="<?= $me['session_timeout_mins'] ?: $global_timeout ?>"
                        data-cn="<?= WCC_CN ?>" data-on-input="updateSlider(this.value)">

                    <div class="preset-btns">
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(15)"><?= __e('profile.preset_15') ?></button>
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(30)"><?= __e('profile.preset_30') ?></button>
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(60)"><?= __e('profile.preset_1h') ?></button>
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(120)"><?= __e('profile.preset_2h') ?></button>
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(240)"><?= __e('profile.preset_4h') ?></button>
                        <button type="button" class="preset-btn" data-cn="<?= WCC_CN ?>" data-on-click="setPreset(480)"><?= __e('profile.preset_8h') ?></button>
                    </div>

                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex;gap:10px;margin-top:18px;">
                        <button type="submit" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="flex:1;"><?= __e('profile.save_timeout') ?></button>
                        <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="clearPersonalTimeout()"
                            data-css="flex:1;border:1px solid var(--danger-border);color:var(--danger);background:transparent;">
                            <?= __e('profile.use_global') ?>
                        </button>
                    </div>
                </form>
                <?php else: ?>
                <p class="text-muted fs-sm" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">
                    <?= __e('profile.timeout_help', ['mins' => $global_timeout]) ?>
                </p>
                <div class="timeout-display" id="timeoutDisplay"><?= __e('profile.global_display', ['mins' => $global_timeout]) ?></div>
                <p data-cn="<?= WCC_CN ?>" data-css="margin:12px 0 0;padding:10px 12px;border-radius:10px;border:1px solid #fda4af;background:#fff1f2;color:#9f1239;font-weight:700;font-size:.9rem;line-height:1.4;">
                    <?= __e('profile.timeout_locked', ['mins' => $global_timeout]) ?>
                    <span data-cn="<?= WCC_CN ?>" data-css="display:block;margin-top:6px;font-weight:600;font-size:.82rem;">
                        <?= __e('profile.timeout_locked_help') ?>
                    </span>
                </p>
                <?php endif; ?>
            </div>

            <!-- Language (profile only — all 34 catalog locales) -->
            <div class="profile-card">
                <h2>🌐 <?= __e('lang.section') ?></h2>
                <p class="text-muted fs-sm" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">
                    <?= __e('lang.help') ?>
                </p>
                <form method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_locale">
                    <label for="profile_locale" data-cn="<?= WCC_CN ?>" data-css="display:block; margin-bottom:6px; font-weight:600;"><?= __e('lang.label') ?></label>
                    <select id="profile_locale" name="locale" data-cn="<?= WCC_CN ?>" data-css="width:100%; max-width:420px; padding:10px 12px; border-radius:8px; border:1px solid var(--panel-border); background:var(--input-bg); color:var(--text-primary); margin-bottom:12px;">
                        <?php
                        $catalog = wcc_locale_catalog();
                        $byGroup = [];
                        foreach ($catalog as $code => $meta) {
                            $g = $meta['group'] ?? 'Other';
                            if (!isset($byGroup[$g])) $byGroup[$g] = [];
                            $byGroup[$g][$code] = $meta;
                        }
                        foreach ($byGroup as $groupName => $items):
                        ?>
                        <optgroup label="<?= htmlspecialchars(__enum('lang.group', $groupName), ENT_QUOTES, 'UTF-8') ?>">
                            <?php foreach ($items as $code => $meta):
                                $ready = wcc_locale_pack_ready($code);
                                /* the language's name in the reader's language (CLDR), then in its own */
                                $nameKey = 'lang.name.' . str_replace('-', '_', strtolower($code));
                                $inReader = __($nameKey);
                                $label = ($inReader === $nameKey ? $meta['label'] : $inReader) . ' — ' . $meta['native'];
                                if (!$ready) {
                                    $label .= ' (' . __('lang.fallback_hint') . ')';
                                }
                            ?>
                            <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= $currentLocale === $code ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <div>
                        <button type="submit" class="btn btn-primary"><?= __e('lang.save') ?></button>
                    </div>
                </form>
            </div>

            <!-- Visual Preferences (per-device, localStorage) -->
            <div class="profile-card">
                <h2>🎨 <?= __e('profile.visual_prefs') ?></h2>
                <p class="text-muted fs-sm" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">
                    <?= __e('profile.visual_help') ?>
                </p>
                <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between; gap:14px; cursor:pointer; padding:6px 0;">
                    <span><strong><?= __e('profile.silk_ribbon') ?></strong></span>
                    <input type="checkbox" id="waveBgToggle"
                        data-cn="<?= WCC_CN ?>" data-on-change="if(typeof wccSetWaveBg==='function'){wccSetWaveBg(this.checked);} showToast(this.checked ? (typeof t==='function'?t('profile.ribbon_on'):'Ribbon background on.') : (typeof t==='function'?t('profile.ribbon_off'):'Ribbon background off.'), 'info');"
                        data-css="width:20px; height:20px; accent-color: var(--text-accent); cursor:pointer;">
                </label>
            </div>
            <script nonce="<?= WCC_CN ?>">
                // Reflect this device's saved preference into the toggle (reads localStorage directly,
                // so it works even before the deferred wave script has run).
                (function () {
                    var cb = document.getElementById('waveBgToggle');
                    if (!cb) return;
                    var on = true;
                    try { on = localStorage.getItem('wccWaveBg') !== 'off'; } catch (e) {}
                    cb.checked = on;
                })();
            </script>

        </div>
    </div>
</main>

<script nonce="<?= WCC_CN ?>">
    // ---- Session Timeout Slider ----
    const slider  = document.getElementById('timeoutSlider');
    const display = document.getElementById('timeoutDisplay');
    const sublbl  = document.getElementById('timeoutSublabel');
    const hidden  = document.getElementById('timeoutHidden');

    function updateSlider(val) {
        val = parseInt(val);
        slider.style.background = `linear-gradient(to right, var(--text-accent) ${((val-5)/(480-5))*100}%, var(--panel-border) ${((val-5)/(480-5))*100}%)`;
        display.textContent = val >= 60
            ? (val % 60 === 0 ? t('profile.hr_n', { n: val / 60 }) : t('profile.h_min', { h: Math.floor(val / 60), m: val % 60 }))
            : t('profile.min_n', { n: val });
        sublbl.textContent = t('profile.drag_timeout');
        hidden.value = val;
        highlightPreset(val);
    }

    function setPreset(val) {
        slider.value = val;
        updateSlider(val);
    }

    function highlightPreset(val) {
        document.querySelectorAll('.preset-btn').forEach(btn => {
            btn.classList.toggle('active', parseInt((btn.getAttribute('data-on-click') || '').match(/\d+/)[0]) === val);
        });
    }

    function clearPersonalTimeout() {
        hidden.value = '';
        display.textContent = t('profile.global_display', { mins: <?= (int)$global_timeout ?> });
        sublbl.textContent  = t('profile.using_global_short');
        document.getElementById('timeoutForm').submit();
    }

    /* not while the page parses: t() and the dictionary load with defer, and this readout used to be
       drawn before either existed - so its English fallback was all anyone ever saw */
    document.addEventListener('DOMContentLoaded', function () {
        if (slider) {
            updateSlider(slider.value);
            highlightPreset(<?= (int)($me['session_timeout_mins'] ?: $global_timeout) ?>);
        }
    });
</script>
<?php if (!empty($can_personal_timeout)): ?>
<script nonce="<?= WCC_CN ?>"><?= wcc_session_expiry_js((int)$resolved_timeout) ?></script>
<?php endif; ?>
</body>
</html>
