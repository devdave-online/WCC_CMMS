<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/* OB1.5.0: was '/../inc/auth.php', which does not exist - auth.php lives at the
   webroot root. Every fetch of this fragment fataled, so expanding a user row on
   _mgmt/users.php showed "Error loading details." It failed as an empty-bodied 500,
   the one failure class that leaves nothing on screen and nothing in the response. */
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/techident.php';   // wcc_tech_aliases()
require_once __DIR__ . '/../inc/csrf.php';        // wcc_csrf_token() for the inline edit form
require_once __DIR__ . '/../inc/user_access.php'; // DR-07 A8: the person's access editors below
$pdo = get_wcc_db_connection();   // explicit: inc/db.php also sets it as an include side effect
/* require_login() does not exist in this codebase - the generator that wrote this
   fragment assumed an API that is not here, which is the second reason it never
   worked. auth.php already redirects an unauthenticated caller (verified: anonymous
   GET returns 302 to /login.php), so the can() check below is the remaining gate. */
if (!can('manage_users')) {   /* view_users never existed in the registry */
    echo '<div data-cn="' . WCC_CN . '" data-css="color:red; padding:20px;">' . __e('rbac.access_denied') . '</div>';
    exit;
}

$user_id = (int)($_GET['id'] ?? 0);
if (!$user_id) {
    echo '<div data-cn="' . WCC_CN . '" data-css="color:red; padding:20px;">' . __e('mgmt.user_detail_frag.invalid_user_id') . '</div>';
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$user_id]);
$u = $stmt->fetch();
if (!$u) {
    echo '<div data-cn="' . WCC_CN . '" data-css="color:red; padding:20px;">' . __e('mgmt.user_detail_frag.user_not_found') . '</div>';
    exit;
}

$roleList = get_all_roles();
$role_name = $roleList[$u['role_level']] ?? __('mgmt.user_detail_frag.unknown_role');

/* OP-99 F: the person's workshop. One no longer on the list stays offered as its number, so saving the profile cannot clear it. */
$wsOptions = array_column($pdo->query('SELECT workshop_id, name FROM workshops ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC), 'name', 'workshop_id');
if (!empty($u['workshop_id']) && !isset($wsOptions[(int)$u['workshop_id']])) { $wsOptions[(int)$u['workshop_id']] = '#' . (int)$u['workshop_id']; }

$ptoLogs = [];
$ptoBalances = [];
$ptoBooked   = [];
$ptoYearNow  = (int)date('Y');

/* PTO history for this user. */
$stmt = $pdo->prepare("SELECT * FROM pto_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC");
$stmt->execute([$user_id]);
$ptoLogs[$user_id] = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Balances live in user_pto_balances, keyed by year. */
$stmt = $pdo->prepare("SELECT * FROM user_pto_balances WHERE user_id = ? ORDER BY pto_year DESC");
$stmt->execute([$user_id]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
    $ptoBalances[$user_id][$b['pto_year']] = $b;
}

require_once __DIR__ . '/../inc/pto_requests.php';   /* wcc_pto_days_text */
require_once __DIR__ . '/../inc/pto_monthly.php';
$ptoHint = wcc_pto_monthly_hint($pdo);   /* OP-110: when the next monthly days come */
/* Days taken this year, by the ledger (a half day is 0.5) - it counted PTO cells until DR-07 A14. */
$stmt = $pdo->prepare("SELECT COALESCE(-SUM(amount), 0) FROM pto_logs
                       WHERE user_id = ? AND pto_year = ? AND action_type IN ('consume', 'refund')");
$stmt->execute([$user_id, $ptoYearNow]);
$ptoBooked[$user_id] = round((float)$stmt->fetchColumn(), 2);

?>
                        <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; color:var(--text-secondary);"><?= __('mgmt.user_detail_frag.header', [
                            'badge' => '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-primary);">' . htmlspecialchars($u['badge_number'] ?? __('common.na')) . '</strong>',
                            'id'    => '<strong>' . htmlspecialchars((string)$u['user_id']) . '</strong>',
                            'role'  => '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-accent);">' . htmlspecialchars((string)($role_name), ENT_QUOTES, 'UTF-8') . '</strong>',
                        ]) ?></span>
                        <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="save_user">
                            <input type="hidden" name="edit_user_id" value="<?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>">

                            <!-- Quick Profile Edit (industry leading: editable core fields inline) -->
                            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px; padding:10px; background:var(--panel-bg); border-radius:8px; border:1px solid var(--panel-border);">
                                <div data-cn="<?= WCC_CN ?>" data-css="font-weight:600; margin-bottom:6px; color:var(--text-accent);"><?= __e('mgmt.user_detail_frag.profile') ?></div>
                                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:8px; font-size:0.85em;">
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.role_level') ?></label>
                                        <select name="role_level" aria-label="<?= __e('mgmt.user_detail_frag.role_level') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                            <?php foreach (wcc_access_person_roles((int)$u['role_level']) as $rl => $rn): /* never the agent role for a person (DR-07 A8) */ ?>
                                                <option value="<?= htmlspecialchars((string)($rl), ENT_QUOTES, 'UTF-8') ?>" <?= (int)$u['role_level'] === $rl ? 'selected' : '' ?>><?= htmlspecialchars((string)($rl), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($rn) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.email') ?></label>
                                        <input type="email" name="email" aria-label="<?= __e('mgmt.user_detail_frag.email') ?>" value="<?= htmlspecialchars($u['email'] ?? '') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.full_name') ?></label>
                                        <input type="text" name="full_name" aria-label="<?= __e('mgmt.user_detail_frag.full_name') ?>" value="<?= htmlspecialchars($u['full_name'] ?? '') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.badge_number') ?></label>
                                        <input type="text" name="badge_number" aria-label="<?= __e('mgmt.user_detail_frag.badge_number') ?>" value="<?= htmlspecialchars($u['badge_number'] ?? '') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.phone') ?></label>
                                        <input type="text" name="phone" aria-label="<?= __e('mgmt.user_detail_frag.phone') ?>" value="<?= htmlspecialchars($u['phone'] ?? '') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.department') ?></label>
                                        <input type="text" name="department" aria-label="<?= __e('mgmt.user_detail_frag.department') ?>" value="<?= htmlspecialchars($u['department'] ?? '') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.users.location_workshop') ?></label>
                                        <select name="workshop_id" aria-label="<?= __e('mgmt.users.location_workshop') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                            <option value=""><?= __e('common.na') ?></option>
                                            <?php foreach ($wsOptions as $wsId => $wsName): ?>
                                                <option value="<?= (int)$wsId ?>" <?= (int)($u['workshop_id'] ?? 0) === (int)$wsId ? 'selected' : '' ?>><?= htmlspecialchars((string)$wsName) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label><?= __e('mgmt.user_detail_frag.status') ?></label>
                                        <select name="status" aria-label="<?= __e('mgmt.user_detail_frag.status') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                            <option value="active" <?= ($u['status'] ?? 'active') == 'active' ? 'selected' : '' ?>><?= __e('mgmt.users.active') ?></option>
                                            <option value="inactive" <?= ($u['status'] ?? '') == 'inactive' ? 'selected' : '' ?>><?= __e('mgmt.users.inactive') ?></option>
                                            <option value="pending" <?= ($u['status'] ?? '') == 'pending' ? 'selected' : '' ?>><?= __e('mgmt.users.pending') ?></option>
                                        </select>
                                    </div>
                                </div>
                                <div data-cn="<?= WCC_CN ?>" data-css="margin-top:6px;">
                                    <label data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em;"><?= __e('mgmt.user_detail_frag.notes') ?></label>
                                    <textarea name="notes" rows="1" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary); font-size:0.8em;"><?= htmlspecialchars($u['notes'] ?? '') ?></textarea>
                                </div>
                            </div>
                            
                            <!-- PTO Management Box -->
                            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px; padding:10px; background:var(--panel-bg); border-radius:8px; border:1px solid var(--panel-border);">
                                <div data-cn="<?= WCC_CN ?>" data-css="font-weight:600; margin-bottom:10px; color:var(--text-accent);"><?= __e('mgmt.user_detail_frag.pto_ledger') ?></div>
                                <?php
                                    $currentYear = (int)date('Y');
                                    $userPtoThisYear = $ptoBalances[$u['user_id']][$currentYear] ?? ['balance' => 0, 'replenish_rate' => 0];
                                    $userPtoBooked = (float)($ptoBooked[$u['user_id']] ?? 0);
                                    $userPtoBal = (float)$userPtoThisYear['balance'];
                                    $userYearLogs = array_values(array_filter($ptoLogs[$u['user_id']] ?? [], static function ($log) use ($currentYear) {
                                        return (int)($log['pto_year'] ?? 0) === $currentYear;
                                    }));
                                ?>
                                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:15px;">
                                    <div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; margin-bottom:5px;"><?= __e('mgmt.user_detail_frag.update_current_year', ['year' => $currentYear]) ?></div>
                                        <?php if (can('manage_pto')): ?>
                                        <input type="hidden" name="pto_year" value="<?= htmlspecialchars((string)($currentYear), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="pto_balance_was" value="<?= htmlspecialchars((string)$userPtoThisYear['balance'], ENT_QUOTES, 'UTF-8') ?>"><!-- the save is refused if this moved meanwhile -->
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-start; margin-bottom:10px;">
                                            <div data-cn="<?= WCC_CN ?>" data-css="flex:1 1 90px;">
                                                <label data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.pto_balance_days') ?></label>
                                                <input type="number" step="0.01" name="pto_balance" value="<?= htmlspecialchars((string)$userPtoThisYear['balance']) ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.72em; color:var(--text-muted); margin-top:2px;"><?= __e('mgmt.user_detail_frag.may_be_negative') ?></div>
                                            </div>
                                            <div data-cn="<?= WCC_CN ?>" data-css="flex:1 1 90px;">
                                                <label data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.monthly_replenish_rate') ?></label>
                                                <input type="number" step="0.01" name="pto_replenish_rate" value="<?= htmlspecialchars((string)$userPtoThisYear['replenish_rate']) ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:4px; border:1px solid var(--input-border); border-radius:4px; background:var(--input-bg); color:var(--text-primary);">
                                                <?php if ((float)$userPtoThisYear['replenish_rate'] > 0 && $ptoHint !== ''): ?><div class="pto-rate-hint" data-cn="<?= WCC_CN ?>" data-css="font-size:0.72rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($ptoHint, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                                            </div>
                                        </div>
                                        <?php else: ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; margin-bottom:10px;">
                                            <div data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.pto_balance_days') ?></div>
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em; font-weight:bold; color:<?= $userPtoBal < 0 ? 'var(--danger)' : 'var(--text-primary)' ?>;"><?= htmlspecialchars((string)$userPtoThisYear['balance']) ?></div>
                                            </div>
                                            <div data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.user_detail_frag.monthly_replenish_rate') ?></div>
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-size:1.2em; color:var(--text-primary); font-weight:bold;"><?= htmlspecialchars((string)$userPtoThisYear['replenish_rate']) ?></div>
                                                <?php if ((float)$userPtoThisYear['replenish_rate'] > 0 && $ptoHint !== ''): ?><div class="pto-rate-hint" data-cn="<?= WCC_CN ?>" data-css="font-size:0.72rem; color:var(--text-muted); margin-top:2px;"><?= htmlspecialchars($ptoHint, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endif; ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __n('mgmt.user_detail_frag.booked_this_year', $userPtoBooked, ['count' => '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-primary);">' . htmlspecialchars(wcc_pto_days_text($userPtoBooked)) . '</strong>'])?></div>
                                    </div>
                                    <div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; margin-bottom:5px;"><?= __e('mgmt.user_detail_frag.pto_log', ['year' => $currentYear]) ?></div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="max-height: 120px; overflow-y:auto; border: 1px solid var(--panel-border); border-radius:4px; padding:5px; background: rgba(0,0,0,0.2); font-size: 0.8em; color:var(--text-secondary);">
                                            <?php if (!empty($userYearLogs)): ?>
                                                <?php foreach ($userYearLogs as $log): ?>
                                                    <div data-cn="<?= WCC_CN ?>" data-css="border-bottom: 1px solid rgba(255,255,255,0.05); padding-bottom:3px; margin-bottom:3px;">
                                                        <strong><?= date('Y-m-d', strtotime((string)$log['created_at'])) ?></strong> - 
                                                        <span data-cn="<?= WCC_CN ?>" data-css="color: <?= $log['amount'] < 0 ? '#ef4444' : '#10b981' ?>; font-weight:bold;">
                                                            <?= $log['amount'] > 0 ? '+' : '' ?><?= htmlspecialchars((string)($log['amount']), ENT_QUOTES, 'UTF-8') ?>
                                                        </span> 
                                                        (<?= htmlspecialchars(__enum('pto.action', $log['action_type'])) ?>) - <?= htmlspecialchars(wcc_pto_log_text($log), ENT_QUOTES, 'UTF-8') ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <div data-cn="<?= WCC_CN ?>" data-css="font-style:italic;"><?= __e('mgmt.user_detail_frag.no_pto_history') ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <?php
                            $has_custom_access = !empty($u['permissions_json']) && $u['permissions_json'] !== 'null';
                            ?>
                            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin:12px 0; padding:10px 12px; border:1px solid var(--panel-border); border-radius:8px; background:rgba(255,255,255,0.03);">
                                <div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;"><?= __e('mgmt.user_detail_frag.access') ?></div>
                                    <div data-cn="<?= WCC_CN ?>" data-css="margin-top:4px;">
                                        L<?= (int)$u['role_level'] ?> — <?= htmlspecialchars($role_name) ?>
                                        <?php if ($has_custom_access): ?>
                                            <span data-cn="<?= WCC_CN ?>" data-css="margin-left:8px; font-size:0.75em; color:#fbbf24;"><?= __e('mgmt.user_detail_frag.customized') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <a class="pill-btn pill-info" href="#access-<?= (int)$u['user_id'] ?>"><?= __e('mgmt.user_detail_frag.edit_access') ?></a>
                            </div>



                            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-top: 15px; gap: 8px; flex-wrap: wrap;">
                                <button type="submit" class="pill-btn pill-success">💾 <?= __e('mgmt.user_detail_frag.save_profile') ?></button>
                                <?php if(can('reset_passwords')): ?>
                                <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('mgmt.user_detail_frag.confirm_reset') ?>, <?= __jsa('mgmt.user_detail_frag.reset_password') ?>, resetPassword, <?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>)"><?= __e('mgmt.user_detail_frag.reset_password') ?></button>
                                <?php endif; ?>
                                <?php /* OP-99 E: this fragment is manage_users-only (the check at the top); the server asks again */ ?>
                                <?php if (trim((string)($u['lite_2fa_secret'] ?? '')) !== ''): ?>
                                <button type="button" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('mgmt.user_detail_frag.confirm_reset_passcode') ?>, <?= __jsa('mgmt.user_detail_frag.reset_passcode') ?>, resetPasscode, <?= (int)$u['user_id'] ?>)"><?= __e('mgmt.user_detail_frag.reset_passcode') ?></button>
                                <?php endif; ?>
                                <?php /* API key controls: this fragment is manage_users-only (the check at the top) */ ?>
                                    <?php if(empty($u['api_key'])): ?>
                                        <button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('mgmt.user_detail_frag.confirm_generate_key') ?>, <?= __jsa('mgmt.user_detail_frag.generate_api_key') ?>, generateApiKey, <?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>)">🔑 <?= __e('mgmt.user_detail_frag.generate_api_key') ?></button>
                                    <?php else: ?>
                                        <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('mgmt.user_detail_frag.confirm_revoke_key') ?>, <?= __jsa('mgmt.user_detail_frag.revoke_api_key') ?>, revokeApiKey, <?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>)">🚫 <?= __e('mgmt.user_detail_frag.revoke_api_key') ?></button>
                                    <?php endif; ?>
                                <?php if(can('delete_users') && (int)$u['user_id'] !== (int)($_SESSION['user_id'] ?? 0)): ?>
                                <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmThen(<?= __jsa('mgmt.user_detail_frag.confirm_delete', ['name' => (string)$u['username']]) ?>, <?= __jsa('mgmt.user_detail_frag.delete_user') ?>, deleteUser, <?= htmlspecialchars((string)($u['user_id']), ENT_QUOTES, 'UTF-8') ?>)">🗑 <?= __e('mgmt.user_detail_frag.delete_user') ?></button>
                                <?php endif; ?>
                            </div>
                        </form>
                        <?php
                        /* DR-07 A8 (David 2026-10-22: "People page owns it"): the person's exceptions, their reset and their PPR
                           projects - moved here from Roles & Permissions, which edits role definitions only */
                        $accUid = (int)$u['user_id'];
                        $accIsAgent = (int)$u['role_level'] === WCC_AGENT_ROLE;
                        $accDefaults = get_role_permissions((int)$u['role_level']);
                        $accPerms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
                        $accBlob = wcc_access_decode_json($u['permissions_json'] ?? null);
                        $accScope = null;   /* null = all projects, [] = none, a list = only those */
                        if (array_key_exists('ppr_project_ids', $accBlob) && $accBlob['ppr_project_ids'] !== null) {
                            $raw = $accBlob['ppr_project_ids'];
                            if (is_string($raw)) { $raw = json_decode($raw, true); }   /* older rows hold the list as a JSON string */
                            $accScope = is_array($raw) ? array_values(array_map('strval', $raw)) : null;
                        }
                        $accProjects = [];
                        try {
                            foreach ($pdo->query('SELECT id, name, active FROM ppr_projects ORDER BY active DESC, name')->fetchAll(PDO::FETCH_ASSOC) as $p) {
                                $accProjects[(string)$p['id']] = ['name' => (string)$p['name'], 'active' => (int)$p['active'] === 1];
                            }
                        } catch (Throwable $e) {
                            error_log('[WCC people] PPR projects unreadable: ' . $e->getMessage());
                        }
                        $accExceptions = 0;
                        foreach (array_keys(PERMISSION_LABELS) as $k) {
                            if (!empty($accPerms[$k]) !== !empty($accDefaults[$k])) { $accExceptions++; }
                        }
                        $accScopeMode = $accScope === null ? 'all' : ($accScope === [] ? 'none' : 'chosen');
                        ?>
                        <div class="pa-access" id="access-<?= $accUid ?>">
                        <?php if ($accIsAgent): ?>
                            <p class="pa-hint"><?= __e('access.agent_managed') ?> <a href="/_pcm/agent_access.php"><?= __e('pcm.page.agent_access') ?></a></p>
                        <?php else: ?>
                            <details class="pa-block">
                                <summary><?= __e('access.exceptions_title') ?> <span class="pa-count<?= $accExceptions ? ' is-on' : '' ?>"><?= $accExceptions ?></span></summary>
                                <form method="POST" action="/_pcm/people.php">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="save_user_access">
                                    <input type="hidden" name="edit_user_id" value="<?= $accUid ?>">
                                    <p class="pa-hint"><?= __e('access.exceptions_hint', ['role' => 'L' . (int)$u['role_level'] . ' — ' . $role_name]) ?></p>
                                    <?php foreach (wcc_access_grouped_labels() as $groupName => $permsInGroup): ?>
                                    <details class="pa-group">
                                        <summary><?= htmlspecialchars(wcc_perm_group((string)$groupName)) ?></summary>
                                        <div class="pa-grid">
                                            <?php foreach ($permsInGroup as $pkey => $plabel):
                                                $on = !empty($accPerms[$pkey]);
                                                $ex = $on !== !empty($accDefaults[$pkey]); ?>
                                            <label><input type="checkbox" name="perm[<?= htmlspecialchars($pkey, ENT_QUOTES, 'UTF-8') ?>]" <?= $on ? 'checked' : '' ?>>
                                                <span class="<?= $ex ? 'pa-ex' : ($on ? 'pa-on' : 'pa-off') ?>"><?= $ex ? __e('mgmt.setup_access.exception_suffix', ['perm' => $plabel]) : htmlspecialchars($plabel) ?></span></label>
                                            <?php endforeach; ?>
                                        </div>
                                    </details>
                                    <?php endforeach; ?>
                                    <div class="pa-actions">
                                        <button type="submit" class="pill-btn pill-success">💾 <?= __e('mgmt.setup_access.save_access') ?></button>
                                    </div>
                                </form>
                                <form method="POST" action="/_pcm/people.php" id="resetAccessForm<?= $accUid ?>" class="pa-actions">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="reset_permissions">
                                    <input type="hidden" name="edit_user_id" value="<?= $accUid ?>">
                                    <button type="button" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('resetAccessForm<?= $accUid ?>', <?= __jsa('mgmt.setup_access.confirm_reset') ?>, <?= __jsa('mgmt.setup_access.reset_to_role') ?>)">↺ <?= __e('mgmt.setup_access.reset_to_role') ?></button>
                                </form>
                            </details>
                            <details class="pa-block" id="pprScopeEditor<?= $accUid ?>">
                                <summary><?= __e('mgmt.setup_access.ppr_scope_title') ?></summary>
                                <form method="POST" action="/_pcm/people.php">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="save_ppr_scope">
                                    <input type="hidden" name="edit_user_id" value="<?= $accUid ?>">
                                    <p class="pa-hint"><?= __e('mgmt.setup_access.ppr_scope_hint') ?></p>
                                    <div class="pa-grid">
                                        <label><input type="radio" name="ppr_scope" value="all"<?= $accScopeMode === 'all' ? ' checked' : '' ?>> <span><?= __e('mgmt.setup_access.ppr_scope_all') ?></span></label>
                                        <label><input type="radio" name="ppr_scope" value="none"<?= $accScopeMode === 'none' ? ' checked' : '' ?>> <span><?= __e('mgmt.setup_access.ppr_scope_none') ?></span></label>
                                        <label><input type="radio" name="ppr_scope" value="chosen"<?= $accScopeMode === 'chosen' ? ' checked' : '' ?>> <span><?= __e('mgmt.setup_access.ppr_scope_chosen') ?></span></label>
                                    </div>
                                    <div class="pa-grid">
                                        <?php if ($accProjects === []): ?>
                                            <span class="pa-off"><?= __e('mgmt.setup_access.ppr_scope_no_projects') ?></span>
                                        <?php endif; ?>
                                        <?php foreach ($accProjects as $pid => $p): ?>
                                        <label><input type="checkbox" name="ppr_projects[]" value="<?= htmlspecialchars((string)$pid, ENT_QUOTES, 'UTF-8') ?>"<?= is_array($accScope) && in_array((string)$pid, $accScope, true) ? ' checked' : '' ?>>
                                            <span class="<?= $p['active'] ? '' : 'pa-off' ?>"><?= htmlspecialchars((string)$p['name']) ?></span></label>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="pa-actions">
                                        <button type="submit" class="pill-btn pill-success">💾 <?= __e('mgmt.setup_access.ppr_scope_save') ?></button>
                                    </div>
                                </form>
                            </details>
                        <?php endif; ?>
                        </div>