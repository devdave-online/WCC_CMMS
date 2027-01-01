<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_users');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/user_access.php';   /* the shared access helpers (DR-07 A8) */

wcc_demo_guard_post(
    [
        'save_role_presets'  => 'Changing role presets',
        'add_custom_role'    => 'Adding custom role',
        'delete_custom_role' => 'Deleting custom role',
    ]
);

$pdo = get_wcc_db_connection();

function wcc_access_ensure_roles_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS `role_definitions` (
        `role_level` INT NOT NULL PRIMARY KEY,
        `name` VARCHAR(50) NOT NULL,
        `permissions_json` TEXT NOT NULL,
        `description` VARCHAR(255) DEFAULT NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* wcc_access_refresh_session_if_self(), wcc_access_grouped_labels() and WccAccessRefused live in inc/user_access.php
   (DR-07 A8): the People page edits a person's access with them now. */

$flash = '';
$tab = ($_GET['tab'] ?? 'roles') === 'users' ? 'users' : 'roles';
/* DR-07 A8: a person's own access is set on the People page - an old link to a person here opens their row there */
$edit_user_id = (int)($_GET['user'] ?? 0);
if ($edit_user_id > 0) {
    $who = wcc_access_row($pdo, $edit_user_id, false);
    header('Location: /_pcm/people.php' . ($who !== null ? '?q=' . rawurlencode((string)$who['username']) . '&open=' . $edit_user_id : ''));
    exit;
}
$module = (string)($_GET['module'] ?? $_POST['module'] ?? 'cmms');
if (!isset(WCC_ACCESS_MODULES[$module])) {
    $module = 'cmms';
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require($_POST['csrf'] ?? null);
    }

    if (isset($_POST['action']) && $_POST['action'] === 'save_role_presets') {
        wcc_access_ensure_roles_table($pdo);

        $saveMod = (string)($_POST['module'] ?? 'cmms');
        if (!isset(WCC_ACCESS_MODULES[$saveMod])) $saveMod = 'cmms';
        /* Every role's new set first, written only if it leaves somebody able to administer the installation.
           B1 (2026-10-20): this save skipped the last-administrator rule that the People page, REST /users and
           REST /roles apply - unticking manage_users here could lock everybody out. Same rule as REST /roles: the
           accounts of a role that hold manage_users only through the role are the ones it would remove. */
        $plan = [];
        $removing = [];
        foreach ($_POST['role'] ?? [] as $lvl => $data) {
            $lvl = (int)$lvl;
            if ($lvl < 1) continue;
            $name = trim((string)($data['name'] ?? ''));
            if ($name === '') $name = get_role_name($lvl) ?: ('Level ' . $lvl);
            $keep = get_role_permissions($lvl);
            $perms = [];
            foreach (array_keys(PERMISSION_LABELS) as $pkey) {
                if (wcc_perm_module($pkey) === $saveMod) {
                    $perms[$pkey] = isset($data['perm'][$pkey]);
                } else {
                    $perms[$pkey] = !empty($keep[$pkey]);
                }
            }
            if (!empty($keep['manage_users']) && empty($perms['manage_users'])) {
                $st = $pdo->prepare('SELECT user_id, permissions_json FROM users WHERE role_level = ?');
                $st->execute([$lvl]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
                    if (empty(wcc_access_decode_json($u['permissions_json'])['manage_users'])) {
                        $removing[] = (int)$u['user_id'];
                    }
                }
            }
            $plan[] = [$lvl, $name, $perms];
        }
        $lockout = $removing ? wcc_admin_lockout_reason($pdo, $removing) : null;
        if ($lockout !== null) {
            throw new WccAccessRefused($lockout);
        }
        foreach ($plan as [$lvl, $name, $perms]) {
            $stmt = $pdo->prepare("
                INSERT INTO role_definitions (role_level, name, permissions_json)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE name = VALUES(name), permissions_json = VALUES(permissions_json)
            ");
            $stmt->execute([$lvl, $name, json_encode($perms)]);
        }

        if (isset($_POST['new_role']['level'], $_POST['new_role']['name'])) {
            $newLvl = (int)$_POST['new_role']['level'];
            $newName = trim((string)$_POST['new_role']['name']);
            if ($newLvl >= 5 && $newName !== '') {
                $newPerms = [];
                foreach (array_keys(PERMISSION_LABELS) as $pkey) {
                    $newPerms[$pkey] = isset($_POST['new_role']['perm'][$pkey]);
                }
                $stmt = $pdo->prepare("
                    INSERT INTO role_definitions (role_level, name, permissions_json)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE name = VALUES(name), permissions_json = VALUES(permissions_json)
                ");
                $stmt->execute([$newLvl, $newName, json_encode($newPerms)]);
            }
        }

        wcc_audit_log('access.role_update', 'role_definitions', 'all', null, null, 'Role presets saved');
        header('Location: /_pcm/roles.php?tab=roles&module=' . urlencode($saveMod) . '&saved=roles');
        exit;
    }

    /* DR-07 A8 (David 2026-10-22: "People page owns it"): a person's role, exceptions, their reset and PPR projects are
       set on the People page, through inc/user_access.php. This page edits role definitions only; a form still posting
       here is told where it went, not ignored. */
    if (isset($_POST['action']) && in_array($_POST['action'], ['save_user_access', 'save_ppr_scope', 'reset_permissions'], true)) {
        $flash = __('access.moved_to_people');
    }

    if (isset($_POST['action']) && $_POST['action'] === 'add_custom_role') {
        $newName = trim((string)($_POST['new_role_name'] ?? ''));
        $copyFrom = (int)($_POST['copy_from_role'] ?? 0);
        if ($newName !== '') {
            $nextLevel = (int)$pdo->query('SELECT COALESCE(MAX(role_level), 0) + 1 FROM role_definitions')->fetchColumn();
            $nextLevel = max(7, $nextLevel); // Ensure we don't collide with 1-6
            
            $permsJson = '{}';
            if ($copyFrom > 0) {
                $permsJson = json_encode(get_role_permissions($copyFrom));
            }

            $pdo->prepare('INSERT INTO role_definitions (role_level, name, permissions_json) VALUES (?, ?, ?)')
                ->execute([$nextLevel, $newName, $permsJson]);
            wcc_audit_log('access.role_add', 'role', (string)$nextLevel, null, ['name' => $newName], 'Custom role created');
            header('Location: /_pcm/roles.php?tab=roles&module=' . urlencode($module) . '&saved=role_added');
            exit;
        }
    }

    if (isset($_POST['action']) && $_POST['action'] === 'delete_custom_role') {
        $delLvl = (int)($_POST['delete_role_level'] ?? 0);
        if ($delLvl > 0 && $delLvl !== 4) { // Admin (4) is untouchable
            $inUseStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role_level = ?');
            $inUseStmt->execute([$delLvl]);
            if ($inUseStmt->fetchColumn() > 0) {
                $flash = __('mgmt.setup_access.cannot_delete_role_in_use');
            } else {
                $pdo->prepare('DELETE FROM role_definitions WHERE role_level = ?')->execute([$delLvl]);
                wcc_audit_log('access.role_delete', 'role', (string)$delLvl, null, null, 'Custom role deleted');
                header('Location: /_pcm/roles.php?tab=roles&module=' . urlencode($module) . '&saved=role_deleted');
                exit;
            }
        }
    }
} catch (WccAccessRefused $e) {
    $flash = $e->getMessage();
} catch (Exception $e) {
    error_log('[WCC setup_access] ' . $e->getMessage());
    $flash = __('mgmt.setup_access.save_failed');
}

$roleDefs = [];
try {
    foreach ($pdo->query('SELECT * FROM role_definitions ORDER BY role_level')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $roleDefs[(int)$r['role_level']] = [
            'name' => $r['name'],
            'permissions' => json_decode($r['permissions_json'] ?? '{}', true) ?: [],
        ];
    }
} catch (Exception $e) {}

$users = $pdo->query('SELECT user_id, username, full_name, badge_number, role_level, status, last_login, permissions_json FROM users ORDER BY full_name ASC, username ASC')->fetchAll(PDO::FETCH_ASSOC);
$allRoles = get_all_roles();
$groupedPerms = wcc_access_grouped_labels();

$page_title = __('pcm.page.roles');   /* the menu's own key: one name for this page everywhere (2026-10-28) */
$wcc_nav_module = 'pcm';   /* People & Competence (moved from _mgmt/setup_access.php, 2026-10-01) */
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .access-tabs { display:flex; gap:8px; margin-bottom:18px; flex-wrap:wrap; }
    .access-tab {
        padding:8px 14px; border-radius:8px; text-decoration:none;
        background:rgba(255,255,255,0.06); color:var(--text-secondary); font-weight:600; font-size:0.9em;
        border:1px solid var(--panel-border);
    }
    .access-tab.active { background:rgba(56,189,248,0.15); color:var(--text-accent); border-color:rgba(56,189,248,0.35); }
    .line-count-badge {
        font-size:0.68rem; font-weight:500; line-height:1.2; color:#94a3b8;
        background:rgba(148,163,184,0.12); border:1px solid rgba(148,163,184,0.28);
        padding:2px 8px; border-radius:999px; white-space:nowrap;
    }
    .badge-custom {
        font-size:0.68rem; font-weight:600; color:#fbbf24;
        background:rgba(245,158,11,0.12); border:1px solid rgba(245,158,11,0.3);
        padding:2px 8px; border-radius:999px;
    }
    .role-card {
        background:var(--panel-bg); border:1px solid var(--panel-border);
        border-radius:10px; padding:12px 14px; margin-bottom:12px;
    }
    .role-card-header { display:flex; align-items:center; gap:10px; margin-bottom:8px; }
    .role-level-badge { font-size:0.75em; font-weight:700; color:var(--text-accent); background:rgba(56,189,248,0.12); padding:3px 8px; border-radius:8px; }
    .role-name-input {
        flex:1; padding:6px 8px; border-radius:6px;
        background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);
    }
    .perm-category details {
        border:1px solid rgba(255,255,255,0.1); border-radius:6px; margin-bottom:4px; background:rgba(0,0,0,0.1);
    }
    .perm-category summary {
        cursor:pointer; padding:6px 10px; font-size:0.8em; font-weight:600;
        color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;
        list-style:none; user-select:none;
    }
    .perm-category summary::-webkit-details-marker, .perm-category summary::marker { display:none; }
    .perm-grid { display:grid; grid-template-columns:1fr 1fr; gap:3px 10px; padding:4px 10px 8px; font-size:0.82em; }
    .perm-grid label { display:flex; align-items:center; gap:5px; cursor:pointer; }
    .access-layout { display:grid; grid-template-columns: minmax(280px, 1fr) minmax(320px, 1.2fr); gap:18px; align-items:start; }
    @media (max-width: 960px) { .access-layout { grid-template-columns:1fr; } }
    .user-pick { cursor:pointer; }
    .user-pick:hover { background:rgba(255,255,255,0.04); }
    .user-pick.is-on { outline:1px solid rgba(56,189,248,0.4); }
    .chip-on { color:#10b981; font-weight:600; }
    .chip-off { color:var(--text-secondary); }
    .chip-ex { color:#fbbf24; }
    .new-preset-section { border:1px dashed rgba(255,255,255,0.15); border-radius:10px; padding:12px; margin-top:8px; }
    .module-bar { display:flex; align-items:center; gap:10px; margin:0 0 16px; flex-wrap:wrap; }
    .module-bar select {
        padding:8px 12px; border-radius:8px; background:var(--input-bg);
        border:1px solid var(--input-border); color:var(--text-primary); font-weight:600;
    }
    .perm-mod { }
    .perm-mod.is-hidden { display:none !important; }
</style>
<?php include __DIR__ . '/../nav.php'; ?>
<main class="dashboard-container">
    <div class="page-header">
        <h1>🔐 <?= __e('pcm.page.roles') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; margin-left:auto;">
            <a href="/_pcm/people.php" class="nav-btn">← <?= __e('mgmt.setup_access.users') ?></a>
        </div>
    </div>
    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-top:-8px; margin-bottom:16px; font-size:0.9em;">
        <?= __('mgmt.setup_access.two_ways_to_grant_access') ?>
    </p>

    <?php if ($flash): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:rgba(239,68,68,0.15); color:#ef4444; padding:9px 14px; border-radius:8px; margin-bottom:14px;"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['saved'])): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background:rgba(16,185,129,0.15); color:#10b981; padding:9px 14px; border-radius:8px; margin-bottom:14px; border:1px solid rgba(16,185,129,0.3);">
            <?php
            $s = (string)($_GET['saved'] ?? '');
            /* role_added / role_deleted used to fall through to "User access saved." */
            $savedKey = ['roles' => 'saved_roles', 'reset' => 'saved_reset', 'role_added' => 'saved_role_added', 'role_deleted' => 'saved_role_deleted', 'scope' => 'saved_scope'][$s] ?? 'saved_user';
            echo __e('mgmt.setup_access.' . $savedKey);
            ?>
        </div>
    <?php endif; ?>

    <div class="access-tabs">
        <a class="access-tab <?= $tab === 'roles' ? 'active' : '' ?>" href="/_pcm/roles.php?tab=roles&amp;module=<?= htmlspecialchars($module) ?>"><?= __e('mgmt.setup_access.tab_roles') ?></a>
        <a class="access-tab <?= $tab === 'users' ? 'active' : '' ?>" href="/_pcm/roles.php?tab=users&amp;module=<?= htmlspecialchars($module) ?>"><?= __e('mgmt.setup_access.tab_users') ?></a>
    </div>
    <div class="module-bar">
        <label for="moduleFilter" data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary);"><?= __e('mgmt.setup_access.module') ?></label>
        <select id="moduleFilter" data-cn="<?= WCC_CN ?>" data-on-change="filterAccessModule(this.value)">
            <?php foreach (WCC_ACCESS_MODULES as $mid => $mlabel): ?>
            <option value="<?= htmlspecialchars($mid) ?>" <?= $module === $mid ? 'selected' : '' ?>><?= htmlspecialchars($mlabel) ?></option>
            <?php endforeach; ?>
        </select>
        <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('mgmt.setup_access.editing_module', ['module' => WCC_ACCESS_MODULES[$module]]) ?></span>
    </div>

    <?php if ($tab === 'roles'): ?>
    <form method="POST">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="save_role_presets">
        <input type="hidden" name="module" id="roleModuleField" value="<?= htmlspecialchars($module) ?>">
        <?php
        $existingRoles = $allRoles;
        foreach ($existingRoles as $lvl => $defaultName):
            $current = $roleDefs[$lvl] ?? ['name' => $defaultName, 'permissions' => get_role_permissions($lvl)];
            /* tick what the role HOLDS, never the stored row: get_role_permissions() adds what a row does not store
               (hold_tickets after takeover_tickets, manage_pm, the line keys, manage_notifications, manage_pto, the
               PPR/PPCL/PCM module defaults), and the save writes every key of the view - so a box ticked from the row
               showed those unticked and one untouched save took them away (2026-10-29, _audit/verify_roles_page.php) */
            $rolePerms = get_role_permissions($lvl);
            $isCustom = $lvl > 4;
        ?>
        <div class="role-card">
            <div class="role-card-header">
                <div class="role-level-badge">L<?= (int)$lvl ?><?= $isCustom ? ' ' . __e('mgmt.setup_access.custom_suffix') : '' ?></div>
                <input type="text" name="role[<?= (int)$lvl ?>][name]" value="<?= htmlspecialchars((string)$current['name']) ?>" class="role-name-input" aria-label="<?= __e('a11y.role_name', ['level' => (int)$lvl]) ?>" <?= $lvl === 4 ? 'readonly data-cn="' . WCC_CN . '" data-css="opacity:0.7;" title="' . __e('mgmt.setup_access.admin_name_locked') . '"' : '' ?>>
                <?php if ((int)$lvl !== 4): ?>
                    <button type="button" class="btn btn-danger btn-sm" data-cn="<?= WCC_CN ?>" data-css="padding:4px 8px;" data-on-click="if(prompt(<?= __jsa('mgmt.setup_access.type_delete_to_confirm', ['name' => (string)$current['name']]) ?>) === 'DELETE') { document.getElementById('deleteRoleLevel').value = '<?= (int)$lvl ?>'; document.getElementById('deleteRoleForm').submit(); }" title="<?= __e('mgmt.setup_access.delete_role') ?>">🗑️</button>
                <?php endif; ?>
            </div>
            <div class="perm-category">
                <?php foreach ($groupedPerms as $groupName => $permsInGroup):
                    $gMod = wcc_perm_module((string)array_key_first($permsInGroup));
                    $anyChecked = false;
                    foreach ($permsInGroup as $pkey => $plabel) {
                        if (!empty($rolePerms[$pkey])) { $anyChecked = true; break; }
                    }
                ?>
                <details class="perm-mod" data-module="<?= htmlspecialchars($gMod) ?>" <?= $anyChecked ? 'open' : '' ?>>
                    <summary><?= htmlspecialchars(wcc_perm_group((string)$groupName)) ?> (<?= count($permsInGroup) ?>)</summary>
                    <div class="perm-grid">
                        <?php foreach ($permsInGroup as $pkey => $plabel): ?>
                        <label>
                            <input type="checkbox" name="role[<?= (int)$lvl ?>][perm][<?= htmlspecialchars($pkey) ?>]" <?= !empty($rolePerms[$pkey]) ? 'checked' : '' ?>>
                            <span><?= htmlspecialchars($plabel) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:14px; display:flex; gap:10px; justify-content:flex-end;">
            <button type="submit" class="pill-btn pill-success">💾 <?= __e('mgmt.setup_access.save_roles') ?></button>
        </div>
    </form>

    <div class="new-preset-section" data-cn="<?= WCC_CN ?>" data-css="margin-top: 24px; padding-top: 16px; border-top: 1px solid rgba(255,255,255,0.1);">
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_custom_role">
            <input type="hidden" name="module" value="<?= htmlspecialchars($module) ?>">
            <div data-cn="<?= WCC_CN ?>" data-css="font-weight:600; margin-bottom:8px; color:var(--text-accent);">+ <?= __e('mgmt.setup_access.add_custom_role') ?></div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                <input type="text" name="new_role_name" placeholder="<?= __e('mgmt.setup_access.custom_role_placeholder') ?>" data-cn="<?= WCC_CN ?>" data-css="flex:1; min-width:200px; max-width:300px; padding:6px 10px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary); border-radius:6px;" required>
                <select name="copy_from_role" aria-label="<?= __e('a11y.copy_from_role') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:6px 10px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary); border-radius:6px; max-width:250px;">
                    <option value="0"><?= __e('mgmt.setup_access.blank_no_permissions') ?></option>
                    <?php foreach ($allRoles as $rLvl => $rName): ?>
                        <option value="<?= (int)$rLvl ?>"><?= __e('mgmt.setup_access.copy_from', ['role' => (string)$rName]) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary"><?= __e('mgmt.setup_access.add_role_template') ?></button>
            </div>
            <p data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary); margin:8px 0 0;"><?= __e('mgmt.setup_access.add_role_hint') ?></p>
        </form>
    </div>

    <!-- Hidden Delete Role Form -->
    <form id="deleteRoleForm" method="POST" data-cn="<?= WCC_CN ?>" data-css="display:none;">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="delete_custom_role">
        <input type="hidden" name="module" value="<?= htmlspecialchars($module) ?>">
        <input type="hidden" name="delete_role_level" id="deleteRoleLevel" value="">
    </form>
    <?php else: ?>
    <div class="access-layout">
        <div>
            <input type="text" id="userFilter" placeholder="<?= __e('mgmt.setup_access.search_users') ?>" data-cn="<?= WCC_CN ?>" data-on-input="filterAccessUsers(this.value)" data-css="width:100%; margin-bottom:10px; padding:8px 12px; border-radius:8px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.2); color:var(--text-primary);">
            <table class="data-table" id="accessUsersTable">
                <thead>
                    <tr>
                        <th><?= __e('mgmt.setup_access.user') ?></th>
                        <th><?= __e('mgmt.setup_access.role') ?></th>
                        <th><?= __e('mgmt.setup_access.access') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u):
                    $custom = wcc_access_is_customized($u['permissions_json'] ?? null, (int)$u['role_level']);
                    $rname = $allRoles[(int)$u['role_level']] ?? get_role_name((int)$u['role_level']);
                    $hay = strtolower(($u['full_name'] ?? '') . ' ' . ($u['username'] ?? '') . ' ' . ($u['badge_number'] ?? '') . ' ' . $rname);
                ?>
                    <tr class="user-pick" data-search="<?= htmlspecialchars($hay, ENT_QUOTES) ?>" data-cn="<?= WCC_CN ?>" data-on-click="location.href='/_pcm/people.php?q=<?= rawurlencode((string)$u['username']) ?>&amp;open=<?= (int)$u['user_id'] ?>'">
                        <td>
                            <strong><?= htmlspecialchars($u['full_name'] ?: $u['username']) ?></strong>
                            <div data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= htmlspecialchars((string)$u['username']) ?></div>
                        </td>
                        <td>L<?= (int)$u['role_level'] ?> — <?= htmlspecialchars($rname) ?></td>
                        <td><?= $custom ? '<span class="badge-custom">' . __e('mgmt.setup_access.customized') . '</span>' : '<span class="line-count-badge">' . __e('mgmt.setup_access.role_default') . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div>
            <p class="access-moved"><?= __e('access.people_owns_it') ?> <a href="/_pcm/people.php"><?= __e('pcm.page.people') ?></a></p>
        </div>
    </div>
    <?php endif; ?>
</main>
<script nonce="<?= WCC_CN ?>">
function filterAccessUsers(q) {
    q = String(q || '').trim().toLowerCase();
    document.querySelectorAll('#accessUsersTable tbody tr').forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        row.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
    });
}
function filterAccessModule(mod) {
    document.querySelectorAll('.perm-mod').forEach(function (el) {
        var m = el.getAttribute('data-module') || 'cmms';
        el.classList.toggle('is-hidden', m !== mod);
    });
    var hid = document.getElementById('roleModuleField');
    if (hid) hid.value = mod;
    try {
        var u = new URL(window.location.href);
        u.searchParams.set('module', mod);
        history.replaceState({}, '', u.toString());
    } catch (e) {}
}
document.addEventListener('DOMContentLoaded', function () {
    var sel = document.getElementById('moduleFilter');
    if (sel) filterAccessModule(sel.value);
});
</script>
</body>
</html>
