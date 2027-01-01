<?php
/**
 * PM setup (OP-86 phase D, David 2026-10-17: "One tile, steps inside"): everything preventive maintenance is built
 * from, in the order it is built, behind a numbered step bar.
 *
 *   /_eam/setup_vault_pm_actions.php?step=1   maintenance levels
 *                                    ?step=2   action codes
 *                                    ?step=3   checklists (per level)
 *                                    ?step=4   PMCS presets (how action codes are numbered)
 *                                    ?step=5   schedules: what counts as a cycle, and new schedules with a level, a day
 *                                              interval and an optional cycle interval (inc/pm_setup.php)
 *                                    ?step=6   step times: what tasks really take, and the targets learned from it (inc/wo_times.php)
 *
 * Step 5 is the configurator that was hidden in System Settings; the Admin Panel's simpler PM configurator and its
 * PM checklist dialog are retired. One gate for all of it: manage_pm (OP-67; it was manage_equipment) - the cycle unit followed the schedules
 * here from manage_settings, on David's rule that a feature's settings live on its page under its permission.
 */
require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_pm');   /* OP-67 (David 2026-10-22): PM setup is the PM permission's, apart from editing machines */
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/vault_saves.php';   /* OP-59: the action-code category is saved */
require_once __DIR__ . '/../inc/pm_setup.php';      /* step 5 */
require_once __DIR__ . '/../inc/pm_cycles.php';     /* step 5: what counts as a cycle */
require_once __DIR__ . '/../inc/parts_rules.php';   /* step 5: wcc_parts_pickable() */
require_once __DIR__ . '/../inc/wo_times.php';      /* step 6 */
require_once __DIR__ . '/../inc/pm_overlap.php';    /* OP-106: steps 1 and 3 */
require_once __DIR__ . '/pm_setup_levels.php';
$pdo = get_wcc_db_connection();

/* the step on screen; every save returns to its own step */
$step = (int)($_GET['step'] ?? 1);
if ($step < 1 || $step > 6) { $step = 1; }
$stepOf = ['action_code' => 2, 'save_pmcs_rule' => 4, 'pm_schedule' => 5, 'cycle_unit' => 5];   /* the others answer for themselves */
$back = static fn(int $s, string $q = ''): string => 'Location: setup_vault_pm_actions.php?step=' . $s . ($q !== '' ? '&' . $q : '');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();
        $postType = is_string($_POST['type'] ?? null) ? $_POST['type'] : '';
        /* OP-106: levels, their order, what happens when two fall due together, and checklists */
        if (in_array($postType, ['save_level', 'level_move', 'delete_level', 'pm_overlap'], true)) {
            $err = match ($postType) {
                'save_level' => wcc_pm_level_save($pdo, $_POST),
                'level_move' => wcc_pm_level_move($pdo, (int)($_POST['level_id'] ?? 0), ($_POST['dir'] ?? '') === 'down' ? -1 : 1),
                'delete_level' => wcc_pm_level_delete($pdo, (int)($_POST['level_id'] ?? 0)),
                default => wcc_pm_overlap_settings_save($pdo, $_POST),
            };
            $_SESSION['pm_setup_notice'] = $err === null ? ['ok', __('common.saved')] : ['err', $err];
            header($back(1));
            exit;
        }
        if ($postType === 'checklist') {
            $r = wcc_pm_checklist_save($pdo, $_POST);
            $_SESSION['pm_setup_notice'] = $r['ok'] ? ['ok', __('pm_levels.checklist_saved')] : ['err', $r['message']];
            header($back(3));
            exit;
        }
        if ($postType === 'pm_schedule') {
            $r = wcc_pm_schedule_create($pdo, $_POST, (int)$_SESSION['user_id']);
            $_SESSION['pm_setup_notice'] = $r['ok'] ? ['ok', __('pm_setup.schedule_saved')] : ['err', __('pm_setup.err.' . $r['error'])];
            header($back(5, $r['ok'] ? 'msg=pm_scheduled' : ''));
            exit;
        }
        if ($postType === 'cycle_unit') {
            $unitBefore = wcc_pm_cycle_unit($pdo);
            $unitAfter = wcc_pm_cycle_unit_set($pdo, (string)($_POST['pm_cycle_unit'] ?? 'good'));
            if ($unitAfter !== $unitBefore) {
                wcc_audit_log('pm.cycle_unit', 'app_settings', 'pm_cycle_unit', ['unit' => $unitBefore], ['unit' => $unitAfter], 'PM setup, step 5');
            }
            $_SESSION['pm_setup_notice'] = ['ok', __('pm_setup.cycle_unit_saved')];
            header($back(5));
            exit;
        }
        if (in_array($postType, ['wo_time_settings', 'wo_time_decide', 'wo_time_verdict'], true)) {
            $me = (int)$_SESSION['user_id'];
            if ($postType === 'wo_time_settings') {
                $r = wcc_wo_time_settings_save($pdo, $_POST);
                if ($r['ok']) { wcc_wo_time_run($pdo, $me); }   /* a shorter period may already be over */
                $notice = $r['ok'] ? ['ok', __('wo_time.saved')] : ['err', __('wo_time.err.' . $r['error'], ['max' => (string)WCC_WO_TIME_LIMIT_MAX])];
            } elseif ($postType === 'wo_time_decide') {
                $r = wcc_wo_time_decide($pdo, (int)($_POST['proposal_id'] ?? 0), ($_POST['do'] ?? '') === 'apply',
                    is_string($_POST['mins'] ?? null) ? $_POST['mins'] : null, $me);
                $notice = !$r['ok'] ? ['err', __('wo_time.err.' . $r['error'], ['max' => (string)WCC_WO_TIME_MINS_MAX])]
                    : ['ok', $r['mins'] > 0 ? __('wo_time.applied', ['mins' => (string)$r['mins']]) : __('wo_time.left')];
            } else {
                $ok = wcc_wo_time_verdict($pdo, (int)($_POST['step_id'] ?? 0), ($_POST['do'] ?? '') === 'count', $me);
                $notice = $ok ? ['ok', __('wo_time.step_decided')] : ['err', __('wo_time.err.decided')];
            }
            $_SESSION['pm_setup_notice'] = $notice;
            header($back(6));
            exit;
        }
        if (isset($_POST['type']) && $_POST['type'] === 'save_pmcs_rule') {
            $category = $_POST['category'] ?? 'GLOBAL_DEFAULT';
            $prefix = $_POST['prefix'] ?? '';
            $suffix = $_POST['suffix'] ?? '';
            $serial_length = $_POST['serial_length'] ?? 4;
            $random_chars = $_POST['random_chars'] ?? 0;
            $char_type = $_POST['char_type'] ?? 'NUMERIC';
            
            $stmt = $pdo->prepare("SELECT rule_id FROM uuid_rules WHERE target_entity = 'PM_Action_Code' AND category = ?");
            $stmt->execute([$category]);
            $existing = $stmt->fetch();
            
            if ($existing) {
                $update = $pdo->prepare("UPDATE uuid_rules SET prefix = ?, suffix = ?, serial_length = ?, random_chars = ?, char_type = ? WHERE rule_id = ?");
                $update->execute([$prefix, $suffix, $serial_length, $random_chars, $char_type, $existing['rule_id']]);
            } else {
                $insert = $pdo->prepare("INSERT INTO uuid_rules (target_entity, category, prefix, suffix, serial_length, random_chars, char_type, current_serial) VALUES ('PM_Action_Code', ?, ?, ?, ?, ?, ?, 1)");
                $insert->execute([$category, $prefix, $suffix, $serial_length, $random_chars, $char_type]);
            }
            header($back(4));
            exit;
        }

        if (isset($_POST['type']) && $_POST['type'] === 'action_code') {
            $code = trim((string)($_POST['action_code'] ?? ''));
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $mins = max(0, (int)($_POST['expected_time_mins'] ?? 0));   /* 0 = not known yet: measured (inc/wo_times.php) */
            $id = (int)($_POST['action_id'] ?? 0);

            /* OP-59: the category was read here and then never written. It is now stored, refused when it is
               neither a code-rule category nor one already in use, and kept when the form does not send it. */
            $storedAction = null;
            if ($id > 0) {
                $stStored = $pdo->prepare('SELECT * FROM pm_action_codes WHERE action_id = ?');
                $stStored->execute([$id]);
                $storedAction = $stStored->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $catIn = wcc_pm_action_category_input($pdo, $_POST, $storedAction['category'] ?? null, $id > 0);
            if (!$catIn['ok']) {
                header('Location: setup_vault_pm_actions.php?msg=category_refused');
                exit;
            }
            $catValue = $catIn['value'];
            $category = $catValue ?? 'GLOBAL_DEFAULT';   /* the code rule to generate with */

            if (empty($code)) {
                $stmtRule = $pdo->prepare("SELECT * FROM uuid_rules WHERE target_entity = 'PM_Action_Code' AND category = ? LIMIT 1");
                $stmtRule->execute([$category]);
                $rule = $stmtRule->fetch(PDO::FETCH_ASSOC);

                if (!$rule) {
                    $stmtRule = $pdo->prepare("SELECT * FROM uuid_rules WHERE target_entity = 'PM_Action_Code' AND category = 'GLOBAL_DEFAULT' LIMIT 1");
                    $stmtRule->execute();
                    $rule = $stmtRule->fetch(PDO::FETCH_ASSOC);
                }

                if ($rule) {
                    $serial = str_pad($rule['current_serial'], $rule['serial_length'], '0', STR_PAD_LEFT);
                    $random_str = '';
                    if ($rule['random_chars'] > 0) {
                        $chars = $rule['char_type'] === 'ALPHABETIC' ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' : ($rule['char_type'] === 'ALPHANUMERIC' ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' : '0123456789');
                        for ($i = 0; $i < $rule['random_chars']; $i++) {
                            $random_str .= $chars[random_int(0, strlen($chars) - 1)];
                        }
                    }
                    $code = $rule['prefix'] . $serial . $rule['suffix'] . $random_str;
                    $pdo->prepare("UPDATE uuid_rules SET current_serial = current_serial + 1 WHERE rule_id = ?")->execute([$rule['rule_id']]);
                } else {
                    $code = 'ACT-' . strtoupper(substr(uniqid(), -5));
                }
            }

            $written = ['action_code' => $code, 'title' => $title, 'description' => $desc,
                        'expected_time_mins' => $mins, 'category' => $catValue];
            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE pm_action_codes SET action_code=?, title=?, description=?, expected_time_mins=?, category=? WHERE action_id=?");
                $stmt->execute([$code, $title, $desc, $mins, $catValue, $id]);
                [$auditBefore, $auditAfter] = wcc_vault_diff($storedAction ?? [], $written);
                if ($storedAction !== null && $auditAfter) {
                    wcc_audit_log('pm_action.update', 'pm_action_codes', (string)$id, $auditBefore, $auditAfter, 'PM action codes');
                }
            } else {
                $stmt = $pdo->prepare("INSERT INTO pm_action_codes (action_code, title, description, expected_time_mins, category) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$code, $title, $desc, $mins, $catValue]);
                wcc_audit_log('pm_action.create', 'pm_action_codes', (string)$pdo->lastInsertId(), null, $written, 'PM action codes');
            }
        }

        header($back($stepOf[$postType] ?? $step));
        exit;
    }

    if (isset($_GET['delete_action'])) {
        wcc_csrf_require();
        $pdo->prepare("DELETE FROM pm_action_codes WHERE action_id=?")->execute([$_GET['delete_action']]);
        header($back(2));
        exit;
    }
    
    if (isset($_GET['delete_checklist'])) {
        wcc_csrf_require();
        /* Refused while a PM schedule uses it, as a role in use is (2026-10-21): pm_schedules.checklist_id has no
           foreign key, and the engine snapshots the checklist into each work order it raises - a schedule left
           pointing at a deleted checklist raised work orders with no tasks, and nothing said so. Deletes are audited. */
        $clId = (int)$_GET['delete_checklist'];
        $used = $pdo->prepare('SELECT COUNT(*) FROM pm_schedules WHERE checklist_id = ?');
        $used->execute([$clId]);
        $inUse = (int)$used->fetchColumn();
        if ($inUse > 0) {
            header($back(3, 'msg=checklist_in_use&n=' . $inUse));
            exit;
        }
        $clRow = $pdo->prepare('SELECT title, level_id FROM pm_checklists WHERE checklist_id = ?');
        $clRow->execute([$clId]);
        $clBefore = $clRow->fetch(PDO::FETCH_ASSOC);
        /* what it was the standard for and which levels it also did go with it (foreign keys) */
        $del = $pdo->prepare("DELETE FROM pm_checklists WHERE checklist_id=?");
        $del->execute([$clId]);
        if ($clBefore && $del->rowCount() > 0) {
            wcc_audit_log('pm_checklist.delete', 'pm_checklists', (string)$clId, $clBefore, null, 'PM setup, step 3');
        }
        header($back(3));
        exit;
    }

    if (isset($_GET['delete_rule'])) {
        wcc_csrf_require();
        $pdo->prepare("DELETE FROM uuid_rules WHERE rule_id=? AND target_entity='PM_Action_Code'")->execute([$_GET['delete_rule']]);
        header($back(4));
        exit;
    }
    

    $actions = $pdo->query("SELECT * FROM pm_action_codes ORDER BY action_code ASC")->fetchAll(PDO::FETCH_ASSOC);
    $checklists = $pdo->query("SELECT * FROM pm_checklists ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);
    
    /* GLOBAL_DEFAULT, the code-rule categories, and every category already in use - so an action code's stored
       category is always one of the choices and an edit can never drop it (OP-59) */
    $categories = wcc_pm_action_categories($pdo);

    $pmcs_rules = $pdo->query("SELECT * FROM uuid_rules WHERE target_entity = 'PM_Action_Code' ORDER BY category ASC")->fetchAll(PDO::FETCH_ASSOC);

    $maintenance_levels = $pdo->query("SELECT * FROM maintenance_levels ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $pm_levels = wcc_pm_levels($pdo);
    $cl_extras = wcc_pm_checklist_extras($pdo);

    // Load checklist items
    $cl_items = [];
    foreach ($checklists as $cl) {
        $stmt = $pdo->prepare("SELECT ci.*, ac.action_code, ac.title, ac.expected_time_mins as default_time FROM pm_checklist_items ci JOIN pm_action_codes ac ON ci.action_id = ac.action_id WHERE ci.checklist_id = ?");
        $stmt->execute([$cl['checklist_id']]);
        $cl_items[$cl['checklist_id']] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* step 5: machines that may get a schedule (not retired), the parts a schedule may list, and the schedules */
    $pm_equipment = $pdo->query('SELECT equip_id, equip_name, cycle_count FROM equipment WHERE deleted_at IS NULL ORDER BY equip_name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $pm_parts = wcc_parts_pickable($pdo);
    $cl_parts = [];
    foreach ($checklists as $cl) { $cl_parts[(int)$cl['checklist_id']] = wcc_pm_parts_named($pdo, $cl['parts_list']); }
    $pm_types = $step === 3 ? array_map('strval', $pdo->query("SELECT DISTINCT TRIM(equipment_type) FROM equipment WHERE deleted_at IS NULL AND TRIM(COALESCE(equipment_type, '')) <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN)) : [];
    $pm_categories = $step === 3 ? $pdo->query('SELECT category_id, name FROM equipment_categories WHERE is_active = 1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) : [];
    $pm_schedules = wcc_pm_setup_schedules($pdo);
    $pm_cycle_unit = wcc_pm_cycle_unit($pdo);
    $wo_times = $step === 6 ? wcc_wo_time_page($pdo) : null;

} catch (Exception $e) {
    wcc_user_error(__('error.load.page'), 'Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */
}

$page_title = __('pm_setup.title');
$extra_css = [wcc_asset('/css/pm-setup.css'), wcc_asset('/css/pm-levels.css')];
$extra_head = '';
foreach (['wcc-combo', 'pm-setup-levels', 'pm-preview'] as $__js) {   /* OP-106 */
    $extra_head .= '<script src="' . htmlspecialchars(wcc_asset('/js/' . $__js . '.js'), ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '" defer></script>' . "\n";
}
$pmNotice = $_SESSION['pm_setup_notice'] ?? null;
unset($_SESSION['pm_setup_notice']);
$steps = [1 => 'levels', 2 => 'codes', 3 => 'checklists', 4 => 'presets', 5 => 'schedules', 6 => 'times'];
include __DIR__ . '/../inc/head.php';
?>
<?php include __DIR__ . '/../nav.php'; ?>
    <main class="dashboard-container">
        <div class="page-header pm-setup" data-cn="<?= WCC_CN ?>" data-css="padding: 20px;">
        <div class="pm-setup-head">
            <?php /* the vault asks manage_equipment; PM setup asks manage_pm (OP-67) - an Engineer met "Access denied" (2026-10-28) */ ?>
            <?php if (can('manage_equipment')): ?>
            <a href="/_eam/setup_vault_equipment.php" class="pill-btn pill-outline">← <?= __e('eam.setup_vault_pm_actions.back_to_setup_vault') ?></a>
            <?php else: ?>
            <a href="/_maint/pm_calendar.php" class="pill-btn pill-outline">← <?= __e('pm.title') ?></a>
            <?php endif; ?>
            <h2>🛠️ <?= __e('pm_setup.title') ?> <button type="button" class="pill-btn pill-outline pill-sm pm-help-btn" data-cn="<?= WCC_CN ?>" data-on-click="openHelpModal()" title="<?= __e('eam.setup_vault_pm_actions.help_guide') ?>" aria-label="<?= __e('eam.setup_vault_pm_actions.help_guide') ?>">?</button></h2>
        </div>
        <nav class="pm-steps" aria-label="<?= __e('pm_setup.steps') ?>">
            <ol>
                <?php foreach ($steps as $__n => $__k): ?>
                <li><a href="?step=<?= $__n ?>" class="pm-step<?= $__n === $step ? ' is-current' : '' ?>"<?= $__n === $step ? ' aria-current="step"' : '' ?>><span class="pm-step-n"><?= $__n ?></span><span class="pm-step-t"><?= __e('pm_setup.step.' . $__k) ?></span></a></li>
                <?php endforeach; ?>
            </ol>
        </nav>
        <?php if ($pmNotice): ?>
        <div class="pm-notice <?= $pmNotice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$pmNotice[1], ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
        <p class="pm-step-intro"><?= __e('pm_setup.intro.' . $steps[$step]) ?></p>

        <section class="pm-step-panel" id="pmStep1" aria-label="<?= __e('pm_setup.step.levels') ?>"<?= $step === 1 ? '' : ' hidden' ?>>
            <div id="levelListView">
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-bottom:15px;">
                <button type="button" class="pill-btn pill-primary" data-cn="<?= WCC_CN ?>" data-on-click="showLevelForm()">+ <?= __e('eam.setup_vault_pm_actions.new_level') ?></button>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="max-height:300px; overflow-y:auto;">
                <table class="wcc-table" data-cn="<?= WCC_CN ?>" data-css="width:100%; text-align:left; border-collapse:collapse;">
                    <thead>
                        <tr data-cn="<?= WCC_CN ?>" data-css="border-bottom:1px solid var(--panel-border); color:var(--text-muted);">
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('pm_levels.order') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('eam.setup_vault_pm_actions.level_name') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('eam.setup_vault_pm_actions.default_days') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('eam.setup_vault_pm_actions.description') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px; text-align:right;"><?= __e('eam.setup_vault_pm_actions.action') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($maintenance_levels as $lvlAt => $lvl): ?>
                        <tr data-level="<?= (int)$lvl['id'] ?>" data-cn="<?= WCC_CN ?>" data-css="border-bottom:1px solid rgba(255,255,255,0.05);">
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; white-space:nowrap;">
                                <form method="POST" action="setup_vault_pm_actions.php?step=1" class="pm-order-btns">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="type" value="level_move">
                                    <input type="hidden" name="level_id" value="<?= (int)$lvl['id'] ?>">
                                    <button type="submit" name="dir" value="down" class="pill-btn pill-outline pill-sm" aria-label="<?= __e('pm_levels.make_lower', ['level' => (string)$lvl['level_name']]) ?>" title="<?= __e('pm_levels.make_lower', ['level' => (string)$lvl['level_name']]) ?>"<?= $lvlAt === 0 ? ' disabled' : '' ?>>↑</button>
                                    <button type="submit" name="dir" value="up" class="pill-btn pill-outline pill-sm" aria-label="<?= __e('pm_levels.make_higher', ['level' => (string)$lvl['level_name']]) ?>" title="<?= __e('pm_levels.make_higher', ['level' => (string)$lvl['level_name']]) ?>"<?= $lvlAt === count($maintenance_levels) - 1 ? ' disabled' : '' ?>>↓</button>
                                </form>
                            </td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; color:var(--text-accent); font-weight:600;"><?= htmlspecialchars((string)$lvl['level_name']) ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= (int)$lvl['default_days'] ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; font-size:0.9em; color:var(--text-muted);"><?= htmlspecialchars((string)$lvl['description']) ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; text-align:right;">
                                <button class="pill-btn pill-warning pill-sm" data-cn='<?= WCC_CN ?>' data-on-click='editLevel(<?= json_encode($lvl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= __e('common.edit') ?></button>
                                <button type="button" class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="deleteLevel(<?= (int)$lvl['id'] ?>)"><?= __e('eam.setup_vault_pm_actions.del') ?></button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($maintenance_levels)): ?>
                        <tr><td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><?= __e('eam.setup_vault_pm_actions.no_levels') ?></td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="pm-note"><?= __e('pm_levels.order_note') ?></p>
            <form method="POST" action="setup_vault_pm_actions.php?step=1" id="deleteLevelForm" hidden>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="type" value="delete_level">
                <input type="hidden" name="level_id" value="">
            </form>
            <?php pm_setup_overlap_card(wcc_pm_overlap_settings($pdo)); ?>
        </div>

        <div id="levelFormView" data-cn="<?= WCC_CN ?>" data-css="display:none; text-align:left;">
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
                <input type="hidden" name="type" value="save_level">
                <input type="hidden" name="level_id" id="edit_level_id" value="0">
                
                <label><?= __e('eam.setup_vault_pm_actions.level_name') ?></label>
                <input type="text" name="level_name" id="edit_level_name" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                
                <label><?= __e('eam.setup_vault_pm_actions.default_frequency_days') ?></label>
                <input type="number" name="default_days" id="edit_default_days" min="1" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">

                <label><?= __e('eam.setup_vault_pm_actions.description_optional') ?></label>
                <textarea name="description" id="edit_level_desc" rows="3" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;"></textarea>
                
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; margin-top: 20px;">
                    <button type="button" class="pill-btn pill-outline" data-cn="<?= WCC_CN ?>" data-on-click="showLevelList()"><?= __e('btn.cancel') ?></button>
                    <button type="submit" class="pill-btn pill-primary"><?= __e('eam.setup_vault_pm_actions.save_level') ?></button>
                </div>
            </form>
    </div>
        </section>

        <section class="pm-step-panel" id="pmStep2" aria-label="<?= __e('pm_setup.step.codes') ?>"<?= $step === 2 ? '' : ' hidden' ?>>
            <div class="pm-step-actions"><button type="button" class="pill-btn pill-secondary" data-cn="<?= WCC_CN ?>" data-on-click="openActionModal()">+ <?= __e('pm_setup.new_code') ?></button></div>
            <!-- ACTION CODES PANEL -->
            <div data-cn="<?= WCC_CN ?>" data-css="flex: 1; background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: var(--radius-lg); padding: var(--space-6);">
                <h3 data-cn="<?= WCC_CN ?>" data-css="margin-top:0; color:var(--text-primary);"><?= __e('eam.setup_vault_pm_actions.action_codes_library') ?></h3>
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom: 20px;"><?= __e('eam.setup_vault_pm_actions.action_codes_intro') ?></p>
                <div data-cn="<?= WCC_CN ?>" data-css="max-height: 600px; overflow-y: auto;">
                    <table class="wcc-table">
                        <thead>
                            <tr>
                                <th><?= __e('eam.setup_vault_pm_actions.code') ?></th>
                                <th><?= __e('eam.setup_vault_pm_actions.title') ?></th>
                                <th><?= __e('common.category') ?></th>
                                <th><?= __e('eam.setup_vault_pm_actions.time_m') ?></th>
                                <th><?= __e('eam.setup_vault_pm_actions.actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($actions as $act): ?>
                            <tr>
                                <td><span class="status-badge status-primary" data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= htmlspecialchars((string)$act['action_code']) ?></span></td>
                                <td><?= htmlspecialchars((string)$act['title']) ?></td>
                                <td data-category="<?= htmlspecialchars((string)($act['category'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= ($act['category'] ?? '') !== '' ? htmlspecialchars((string)$act['category'], ENT_QUOTES, 'UTF-8') : '—' ?></td>
                                <td><?= (int)$act['expected_time_mins'] ?></td>
                                <td>
                                    <button class="pill-btn pill-warning pill-sm" data-cn='<?= WCC_CN ?>' data-on-click='editAction(<?= json_encode($act, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= __e('common.edit') ?></button>
                                    <a href="?delete_action=<?= htmlspecialchars((string)($act['action_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>" class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('eam.setup_vault_pm_actions.confirm_delete_action') ?>)"><?= __e('common.delete') ?></a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($actions)): ?>
                            <tr><td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><?= __e('eam.setup_vault_pm_actions.no_action_codes') ?></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            
        </section>

        <section class="pm-step-panel" id="pmStep3" aria-label="<?= __e('pm_setup.step.checklists') ?>"<?= $step === 3 ? '' : ' hidden' ?>>
            <div class="pm-step-actions"><button type="button" class="pill-btn pill-primary" data-cn="<?= WCC_CN ?>" data-on-click="openChecklistModal()">+ <?= __e('pm_setup.new_checklist') ?></button></div>
            <!-- CHECKLISTS PANEL -->
            <div data-cn="<?= WCC_CN ?>" data-css="flex: 1; background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: var(--radius-lg); padding: var(--space-6);">
                <h3 data-cn="<?= WCC_CN ?>" data-css="margin-top:0; color:var(--text-primary);"><?= __e('eam.setup_vault_pm_actions.pm_checklists') ?></h3>
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom: 20px;"><?= __e('eam.setup_vault_pm_actions.checklists_intro') ?></p>
                
                <div data-cn="<?= WCC_CN ?>" data-css="max-height: 600px; overflow-y: auto;">
                    <?php foreach($checklists as $cl): ?>
                    <div data-cn="<?= WCC_CN ?>" data-css="border: 1px solid var(--input-border); border-radius: 5px; margin-bottom: 15px; padding: 15px; background: rgba(0,0,0,0.1);">
                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom: 10px;">
                            <h4 data-cn="<?= WCC_CN ?>" data-css="margin:0; color:var(--text-primary); flex:1; padding-right:15px; word-break:break-word;"><?= htmlspecialchars((string)$cl['title']) ?></h4>
                            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:5px; flex-shrink:0;">
                                <button class="pill-btn pill-warning pill-sm" data-cn='<?= WCC_CN ?>' data-on-click='editChecklist(<?= json_encode($cl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($cl_items[$cl['checklist_id']] ?? [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode(['includes' => $cl_extras['includes'][(int)$cl['checklist_id']] ?? [], 'standards' => $cl_extras['standards'][(int)$cl['checklist_id']] ?? [], 'parts' => $cl_parts[(int)$cl['checklist_id']], 'note' => (string)$cl['safety_note']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= __e('common.edit') ?></button>
                                <a href="?delete_checklist=<?= htmlspecialchars((string)($cl['checklist_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>" class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('eam.setup_vault_pm_actions.confirm_delete_checklist') ?>)"><?= __e('common.delete') ?></a>
                            </div>
                        </div>
                        <?php
                            $lvl_name = '';
                            if (!empty($cl['level_id'])) {
                                foreach ($maintenance_levels as $ml) {
                                    if ($ml['id'] == $cl['level_id']) { $lvl_name = $ml['level_name']; break; }
                                }
                            }
                        ?>
                        <?php if($lvl_name): ?>
                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:10px; flex-wrap:wrap;">
                            <span data-cn="<?= WCC_CN ?>" data-css="display:inline-block; padding:3px 10px; border-radius:12px; font-size:0.78em; font-weight:600; background:rgba(99,102,241,0.15); color:#818cf8; border:1px solid rgba(99,102,241,0.3);"><?= htmlspecialchars($lvl_name) ?></span>
                        </div>
                        <?php endif; ?>
                        <?php pm_setup_checklist_summary($pm_levels, $cl_extras['includes'][(int)$cl['checklist_id']] ?? [], $cl_extras['standards'][(int)$cl['checklist_id']] ?? [], $cl_parts[(int)$cl['checklist_id']], (string)$cl['safety_note']); ?>
                        <?php if(!empty($cl['description'])): ?>
                            <p data-cn="<?= WCC_CN ?>" data-css="margin: 0 0 10px 0; font-size: 0.9em; color: var(--text-secondary);"><?= htmlspecialchars((string)$cl['description']) ?></p>
                        <?php endif; ?>
                        <ul data-cn="<?= WCC_CN ?>" data-css="list-style-type:none; padding:0; margin:0; font-size: 0.9em;">
                            <?php foreach(($cl_items[$cl['checklist_id']] ?? []) as $itm): ?>
                                <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 5px; color:var(--text-muted);"><strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars((string)$itm['action_code']) ?>:</strong> <?= htmlspecialchars((string)$itm['title']) ?> 
                                <?php if($itm['expected_time_mins'] != $itm['default_time']): ?>
                                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--warning); font-size:0.85em; font-weight:600;" title="<?= __e('eam.setup_vault_pm_actions.custom_override') ?>">(<?= htmlspecialchars((string)($itm['expected_time_mins']), ENT_QUOTES, 'UTF-8') ?>m*)</span>
                                <?php else: ?>
                                    <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em;">(<?= htmlspecialchars((string)($itm['expected_time_mins']), ENT_QUOTES, 'UTF-8') ?>m)</span>
                                <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endforeach; ?>
                    <?php if (empty($checklists)): ?>
                        <p data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><?= __e('eam.setup_vault_pm_actions.no_checklists') ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <section class="pm-step-panel" id="pmStep4" aria-label="<?= __e('pm_setup.step.presets') ?>"<?= $step === 4 ? '' : ' hidden' ?>>
            <div id="pmcsListView">
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-bottom:15px;">
                <button type="button" class="pill-btn pill-primary" data-cn="<?= WCC_CN ?>" data-on-click="showPmcsForm()">+ <?= __e('eam.setup_vault_pm_actions.new_preset') ?></button>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="max-height:300px; overflow-y:auto;">
                <table class="wcc-table" data-cn="<?= WCC_CN ?>" data-css="width:100%; text-align:left; border-collapse:collapse;">
                    <thead>
                        <tr data-cn="<?= WCC_CN ?>" data-css="border-bottom:1px solid var(--panel-border); color:var(--text-muted);">
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('common.category') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('eam.setup_vault_pm_actions.prefix') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= __e('eam.setup_vault_pm_actions.format') ?></th>
                            <th data-cn="<?= WCC_CN ?>" data-css="padding:10px; text-align:right;"><?= __e('eam.setup_vault_pm_actions.action') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($pmcs_rules as $r): ?>
                        <tr data-cn="<?= WCC_CN ?>" data-css="border-bottom:1px solid rgba(255,255,255,0.05);">
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; color:var(--text-accent); font-weight:600;"><?= htmlspecialchars((string)$r['category']) ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px;"><?= htmlspecialchars((string)$r['prefix']) ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px;">[<?= htmlspecialchars((string)($r['serial_length']), ENT_QUOTES, 'UTF-8') ?> dig]<?= $r['suffix'] ? htmlspecialchars((string)$r['suffix']) : '' ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="padding:10px; text-align:right;">
                                <button class="pill-btn pill-outline pill-sm" data-cn='<?= WCC_CN ?>' data-on-click='editPmcsRule(<?= json_encode($r, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= __e('common.edit') ?></button>
                                <?php if($r['category'] !== 'GLOBAL_DEFAULT'): ?>
                                    <a href="?delete_rule=<?= htmlspecialchars((string)($r['rule_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>" class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('eam.setup_vault_pm_actions.confirm_delete_preset') ?>)"><?= __e('eam.setup_vault_pm_actions.del') ?></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
        <div id="pmcsFormView" data-cn="<?= WCC_CN ?>" data-css="display:none; text-align:left;">
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
                <input type="hidden" name="type" value="save_pmcs_rule">
                
                <label><?= __e('eam.setup_vault_pm_actions.category_use_global_default_for') ?></label>
                <input type="text" name="category" id="pmcs_category" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap: 15px; margin-bottom: 15px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                        <label><?= __e('eam.setup_vault_pm_actions.prefix') ?></label>
                        <input type="text" name="prefix" id="pmcs_prefix" placeholder="<?= __e('eam.setup_vault_pm_actions.e_g_lub') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                    </div>
                    <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                        <label><?= __e('eam.setup_vault_pm_actions.suffix') ?></label>
                        <input type="text" name="suffix" id="pmcs_suffix" placeholder="<?= __e('common.example', ['value' => '-A']) ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                    </div>
                </div>
                
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap: 15px; margin-bottom: 15px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                        <label><?= __e('eam.setup_vault_pm_actions.serial_length') ?></label>
                        <input type="number" name="serial_length" id="pmcs_serial" value="4" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                    </div>
                    <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                        <label><?= __e('eam.setup_vault_pm_actions.random_chars') ?></label>
                        <input type="number" name="random_chars" id="pmcs_random" value="0" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                    </div>
                    <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                        <label><?= __e('eam.setup_vault_pm_actions.char_type') ?></label>
                        <select name="char_type" id="pmcs_char_type" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                            <option value="NUMERIC"><?= __e('eam.setup_vault_pm_actions.numeric') ?></option>
                            <option value="ALPHABETIC"><?= __e('eam.setup_vault_pm_actions.alphabetic') ?></option>
                            <option value="ALPHANUMERIC"><?= __e('eam.setup_vault_pm_actions.alphanumeric') ?></option>
                        </select>
                    </div>
                </div>
                
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap: 10px; margin-top: 20px;">
                    <button type="button" class="pill-btn pill-outline" data-cn="<?= WCC_CN ?>" data-on-click="showPmcsList()"><?= __e('btn.cancel') ?></button>
                    <button type="submit" class="pill-btn pill-primary"><?= __e('eam.setup_vault_pm_actions.save_preset') ?></button>
                </div>
            </form>
        </div>
        </section>

        <?php require_once __DIR__ . '/pm_setup_step5.php';
              pm_setup_step5_render($step, $pm_equipment, $pm_parts, $pm_schedules, $pm_cycle_unit, $maintenance_levels, $checklists);
              require_once __DIR__ . '/pm_setup_step6.php';
              if ($wo_times !== null) { pm_setup_step6_render($wo_times); } ?>

    </div>

<!-- Action Code Modal -->
<div id="actionModal" class="wcc-modal">
    <div class="wcc-modal-content wcc-modal-lg" data-cn="<?= WCC_CN ?>" data-css="margin: 5% auto;">
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="actionModalTitle"><?= __e('eam.setup_vault_pm_actions.create_pm_action_code') ?></h3>
            <button type="button" data-cn="<?= WCC_CN ?>" data-css="background:none; border:none; font-size:1.5em; cursor:pointer; color:var(--text-secondary);" data-on-click="document.getElementById('actionModal').style.display='none'">&times;</button>
        </div>
        <form method="POST" data-cn="<?= WCC_CN ?>" data-css="text-align: left; margin-top: 20px;">
            <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
            <input type="hidden" name="type" value="action_code">
            <input type="hidden" name="action_id" id="action_id" value="0">
            
            <label><?= __e('eam.setup_vault_pm_actions.action_code_leave_blank_to') ?></label>
            <input type="text" name="action_code" id="action_code" placeholder="<?= __e('eam.setup_vault_pm_actions.auto_generate') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
            
            <label><?= __e('eam.setup_vault_pm_actions.category_for_auto_generation') ?></label>
            <select name="category" id="action_category" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                <option value="">—</option>
                <?php foreach($categories as $cat): ?>
                    <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                <?php endforeach; ?>
            </select>
            
            <label><?= __e('eam.setup_vault_pm_actions.title') ?></label>
            <input type="text" name="title" id="action_title" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
            
            <label><?= __e('eam.setup_vault_pm_actions.description_sop') ?></label>
            <textarea name="description" id="action_desc" rows="4" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;"></textarea>
            
            <label for="action_time"><?= __e('eam.setup_vault_pm_actions.expected_time_minutes') ?></label>
            <p class="pm-note"><?= __e('wo_time.zero_help') ?></p>
            <input type="number" name="expected_time_mins" id="action_time" min="0" value="0" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
            
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap: 10px; margin-top: 20px;">
                <button type="button" class="pill-btn pill-outline" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('actionModal').style.display='none'"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="pill-btn pill-primary"><?= __e('eam.setup_vault_pm_actions.save_action_code') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Checklist Modal -->
<div id="checklistModal" class="wcc-modal">
    <div class="wcc-modal-content wcc-modal-lg" data-cn="<?= WCC_CN ?>" data-css="margin: 5% auto;">
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center;">
            <h3 id="checklistModalTitle"><?= __e('eam.setup_vault_pm_actions.new_checklist') ?></h3>
            <button type="button" data-cn="<?= WCC_CN ?>" data-css="background:none; border:none; font-size:1.5em; cursor:pointer; color:var(--text-secondary);" data-on-click="document.getElementById('checklistModal').style.display='none'">&times;</button>
        </div>
        <form method="POST" data-cn="<?= WCC_CN ?>" data-css="text-align: left; margin-top: 20px;">
            <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
            <input type="hidden" name="type" value="checklist">
            <input type="hidden" name="checklist_id" id="checklist_id" value="0">
            
            <label><?= __e('eam.setup_vault_pm_actions.checklist_title') ?></label>
            <input type="text" name="title" id="checklist_title" required data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
            
            <label><?= __e('eam.setup_vault_pm_actions.maintenance_level') ?></label>
            <select name="level_id" id="checklist_level" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;">
                <option value=""><?= __e('eam.setup_vault_pm_actions.no_standard_level') ?></option>
                <?php foreach($maintenance_levels as $lvl): ?>
                    <option value="<?= htmlspecialchars((string)($lvl['id']), ENT_QUOTES, 'UTF-8') ?>" data-days="<?= htmlspecialchars((string)($lvl['default_days']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$lvl['level_name']) ?></option>
                <?php endforeach; ?>
            </select>
            
            <label><?= __e('eam.setup_vault_pm_actions.description') ?></label>
            <textarea name="description" id="checklist_desc" rows="2" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 15px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;"></textarea>
            
            <label><?= __e('eam.setup_vault_pm_actions.add_action_codes') ?></label>
            <div data-cn="<?= WCC_CN ?>" data-css="position: relative;">
                <input type="text" id="action_search" autocomplete="off" placeholder="<?= __e('eam.setup_vault_pm_actions.type_code_or_description_to') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 4px; border: 1px solid var(--panel-border); background: var(--bg-dark); color: white;" data-on-keyup="filterActions()" data-on-focus="filterActions()">
                <div id="action_search_dropdown" data-cn="<?= WCC_CN ?>" data-css="display:none; position:absolute; top: 100%; left:0; width:100%; max-height:200px; overflow-y:auto; background:var(--panel-bg); border:1px solid var(--panel-border); z-index:1001; border-radius:4px; box-shadow: 0 4px 12px rgba(0,0,0,0.5);"></div>
            </div>
            
            <label data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;"><?= __e('eam.setup_vault_pm_actions.included_actions') ?></label>
            <div id="checklist_actions_container" data-cn="<?= WCC_CN ?>" data-css="border:1px solid var(--panel-border); padding: 10px; min-height: 100px; margin-bottom: 10px; border-radius: 5px; background: var(--bg-dark);"></div>
            <?php pm_setup_checklist_fields($pm_levels, $pm_equipment, $pm_types, $pm_categories, $pm_parts); ?>
            
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap: 10px; margin-top: 20px;">
                <button type="button" class="pill-btn pill-outline" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('checklistModal').style.display='none'"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="pill-btn pill-primary"><?= __e('eam.setup_vault_pm_actions.save_checklist') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Help Guide Modal -->
<div id="helpModal" class="wcc-modal">
    <div class="wcc-modal-content wcc-modal-lg" data-cn="<?= WCC_CN ?>" data-css="margin: 5% auto;">
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center;">
            <h3>📖 <?= __e('eam.setup_vault_pm_actions.maintenance_workflow_guide') ?></h3>
            <button type="button" data-cn="<?= WCC_CN ?>" data-css="background:none; border:none; font-size:1.5em; cursor:pointer; color:var(--text-secondary);" data-on-click="document.getElementById('helpModal').style.display='none'">&times;</button>
        </div>
        
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 20px; text-align: left; line-height: 1.6; color: var(--text-secondary);">
            <p><?= __e('eam.setup_vault_pm_actions.welcome_to_the_pm_action') ?></p>
            
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #3b82f6;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('eam.setup_vault_pm_actions.guide_1_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __('eam.setup_vault_pm_actions.guide_1_text') ?></p>
            </div>
            
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #10b981;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('eam.setup_vault_pm_actions.guide_2_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __('eam.setup_vault_pm_actions.guide_2_text') ?></p>
            </div>

            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.03); padding: 15px; border-radius: 8px; margin-top: 15px; border-left: 4px solid #f59e0b;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color: white; margin-bottom: 5px;"><?= __e('eam.setup_vault_pm_actions.guide_3_title') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="margin: 0; font-size: 0.9em;"><?= __e('eam.setup_vault_pm_actions.guide_3_text') ?></p>
            </div>
        </div>
    </div>
</div>
</main>

<script nonce="<?= WCC_CN ?>">
const allActions = <?= json_encode($actions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const pmcsRules = <?= json_encode($pmcs_rules, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

/* step 5: narrow the parts list as you type; a ticked part always stays visible */
function filterPmParts(input) {
    const q = String(input.value || '').trim().toLowerCase();
    const list = input.closest('.pm-parts').querySelector('.pm-parts-list');
    list.querySelectorAll('label').forEach(function (row) {
        const box = row.querySelector('input');
        row.hidden = q !== '' && !(box && box.checked) && row.textContent.toLowerCase().indexOf(q) === -1;
    });
}

function openHelpModal() {
    document.getElementById('helpModal').style.display = 'flex';
}

function openLevelModal() {
    document.getElementById('levelModal').style.display = 'flex';
    showLevelList();
}

function showLevelForm() {
    document.getElementById('levelListView').style.display = 'none';
    document.getElementById('levelFormView').style.display = 'block';
    document.getElementById('edit_level_id').value = '0';
    document.getElementById('edit_level_name').value = '';
    document.getElementById('edit_default_days').value = '30';
    document.getElementById('edit_level_desc').value = '';
}

function showLevelList() {
    document.getElementById('levelListView').style.display = 'block';
    document.getElementById('levelFormView').style.display = 'none';
}

function deleteLevel(id) {
    openWccConfirm(<?= __js('eam.setup_vault_pm_actions.confirm_delete_level') ?>, function () {
        const f = document.getElementById('deleteLevelForm');
        f.elements.level_id.value = String(id);
        f.submit();
    }, <?= __js('eam.setup_vault_pm_actions.del') ?>);
}

function editLevel(lvl) {
    showLevelForm();
    document.getElementById('edit_level_id').value = lvl.id;
    document.getElementById('edit_level_name').value = lvl.level_name;
    document.getElementById('edit_default_days').value = lvl.default_days;
    document.getElementById('edit_level_desc').value = lvl.description;
}


function openRuleModal() {
    document.getElementById('ruleModal').style.display = 'flex';
    showPmcsList();
}

function showPmcsList() {
    document.getElementById('pmcsListView').style.display = 'block';
    document.getElementById('pmcsFormView').style.display = 'none';
}

function showPmcsForm() {
    document.getElementById('pmcsListView').style.display = 'none';
    document.getElementById('pmcsFormView').style.display = 'block';
    
    // Clear form for new
    document.getElementById('pmcs_category').value = '';
    document.getElementById('pmcs_prefix').value = '';
    document.getElementById('pmcs_suffix').value = '';
    document.getElementById('pmcs_serial').value = '4';
    document.getElementById('pmcs_random').value = '0';
    document.getElementById('pmcs_char_type').value = 'NUMERIC';
}

function editPmcsRule(r) {
    document.getElementById('pmcsListView').style.display = 'none';
    document.getElementById('pmcsFormView').style.display = 'block';
    
    document.getElementById('pmcs_category').value = r.category;
    document.getElementById('pmcs_prefix').value = r.prefix;
    document.getElementById('pmcs_suffix').value = r.suffix;
    document.getElementById('pmcs_serial').value = r.serial_length;
    document.getElementById('pmcs_random').value = r.random_chars;
    document.getElementById('pmcs_char_type').value = r.char_type;
}

function previewActionCode() {
    let cat = document.getElementById('action_category').value;
    let input = document.getElementById('action_code');
    
    // Only auto-fill if the input is empty or it matches a previous preview
    if (!cat) {
        if (input.dataset.previewed) { input.value = ''; input.dataset.previewed = ''; }
        return;
    }
    
    let rule = pmcsRules.find(r => r.category === cat) || pmcsRules.find(r => r.category === 'GLOBAL_DEFAULT');
    if (rule) {
        let serial = String(rule.current_serial || 1).padStart(rule.serial_length, '0');
        let rand = '';
        if (rule.random_chars > 0) {
            let chars = rule.char_type === 'ALPHABETIC' ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' : (rule.char_type === 'ALPHANUMERIC' ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' : '0123456789');
            for (let i = 0; i < rule.random_chars; i++) {
                rand += chars.charAt(Math.floor(Math.random() * chars.length));
            }
        }
        let generated = (rule.prefix || '') + serial + (rule.suffix || '') + rand;
        
        // If empty or already previewed a previous code, update it
        if (!input.value || input.dataset.previewed) {
            input.value = generated;
            input.dataset.previewed = '1';
        }
    }
}

function openActionModal() {
    document.getElementById('action_id').value = '0';
    document.getElementById('action_category').value = '';
    document.getElementById('action_code').value = '';
    document.getElementById('action_title').value = '';
    document.getElementById('action_desc').value = '';
    document.getElementById('action_time').value = '0';   /* not known yet: it will be measured */
    document.getElementById('actionModalTitle').innerText = <?= __js('eam.setup_vault_pm_actions.new_pm_action_code') ?>;
    document.getElementById('actionModal').style.display = 'flex';
}

function editAction(act) {
    document.getElementById('action_id').value = act.action_id;
    document.getElementById('action_code').value = act.action_code;
    document.getElementById('action_code').dataset.previewed = ''; // Don't overwrite existing
    document.getElementById('action_title').value = act.title;
    document.getElementById('action_desc').value = act.description;
    document.getElementById('action_time').value = act.expected_time_mins;
    
    /* OP-59: show the stored category (always one of the options), so saving does not change it */
    let select = document.getElementById('action_category');
    select.value = act.category || '';

    document.getElementById('actionModalTitle').innerText = <?= __js('eam.setup_vault_pm_actions.edit_pm_action_code') ?>;
    document.getElementById('actionModal').style.display = 'flex';
}

function openChecklistModal() {
    document.getElementById('checklist_id').value = '0';
    document.getElementById('checklist_title').value = '';
    document.getElementById('checklist_desc').value = '';
    document.getElementById('checklist_actions_container').innerHTML = '';
    document.getElementById('checklist_level').value = '';
    wccPmChecklistForm.fill({});
    document.getElementById('checklistModalTitle').innerText = <?= __js('eam.setup_vault_pm_actions.new_checklist') ?>;
    document.getElementById('checklistModal').style.display = 'flex';
}

function editChecklist(cl, items, more) {
    document.getElementById('checklist_id').value = cl.checklist_id;
    document.getElementById('checklist_title').value = cl.title;
    document.getElementById('checklist_desc').value = cl.description;
    document.getElementById('checklist_level').value = cl.level_id || '';
    wccPmChecklistForm.fill(more);
    document.getElementById('checklist_actions_container').innerHTML = '';
    
    items.forEach(itm => {
        addChecklistRow(itm.action_id, itm.expected_time_mins);
    });
    
    document.getElementById('checklistModalTitle').innerText = <?= __js('eam.setup_vault_pm_actions.edit_checklist') ?>;
    document.getElementById('checklistModal').style.display = 'flex';
}

function filterActions() {
    let q = document.getElementById('action_search').value.toLowerCase();
    let dropdown = document.getElementById('action_search_dropdown');
    dropdown.innerHTML = '';
    
    let matches = allActions.filter(a => a.action_code.toLowerCase().includes(q) || a.title.toLowerCase().includes(q) || (a.description && a.description.toLowerCase().includes(q)));
    
    if (matches.length === 0) {
        dropdown.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="padding:10px; color:var(--text-secondary);">' + escapeHtml(<?= __js('eam.setup_vault_pm_actions.no_actions_found') ?>) + '</div>';
    } else {
        matches.forEach(a => {
            let div = document.createElement('div');
            div.style.padding = '10px';
            div.style.cursor = 'pointer';
            div.style.borderBottom = '1px solid var(--panel-border)';
            div.onmouseover = () => div.style.background = 'rgba(255,255,255,0.05)';
            div.onmouseout = () => div.style.background = 'transparent';
            div.innerHTML = `<strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);">${escapeHtml(a.action_code)}</strong> - ${escapeHtml(a.title)} <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.8em;">(${escapeHtml(a.expected_time_mins)}m)</span>`;
            div.onclick = function() {
                addChecklistRow(a.action_id, a.expected_time_mins, a.action_code, a.title);
                document.getElementById('action_search').value = '';
                dropdown.style.display = 'none';
            };
            dropdown.appendChild(div);
        });
    }
    dropdown.style.display = 'block';
}

document.addEventListener('click', function(e) {
    if (e.target.id !== 'action_search') {
        let dropdown = document.getElementById('action_search_dropdown');
        if (dropdown) dropdown.style.display = 'none';
    }
});

function addChecklistRow(actId = '', time = '0', code = '', title = '') {
    if (!code) { 
        let found = allActions.find(a => a.action_id == actId);
        if (found) { code = found.action_code; title = found.title; }
    }

    let div = document.createElement('div');
    div.style.display = 'flex';
    div.style.gap = '10px';
    div.style.marginBottom = '10px';
    div.style.alignItems = 'center';
    div.style.padding = '8px';
    div.style.background = 'var(--panel-bg)';
    div.style.border = '1px solid var(--panel-border)';
    div.style.borderRadius = '4px';
    
    let info = document.createElement('div');
    info.style.flex = '1';
    info.innerHTML = `<input type="hidden" name="action_ids[]" value="${escapeHtml(actId)}"><strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);">${escapeHtml(code)}</strong> - ${escapeHtml(title)}`;
    
    let timeWrapper = document.createElement('div');
    timeWrapper.style.display = 'flex';
    timeWrapper.style.alignItems = 'center';
    timeWrapper.style.gap = '5px';
    
    let tInput = document.createElement('input');
    tInput.type = 'number';
    tInput.name = 'expected_time_mins[]';
    tInput.className = 'time-input';
    tInput.min = '0';
    tInput.value = time;
    tInput.style.width = '70px';
    tInput.style.padding = '6px';
    tInput.style.borderRadius = '4px';
    tInput.style.border = '1px solid var(--text-accent)';
    tInput.style.background = 'var(--bg-dark)';
    tInput.style.color = 'white';
    tInput.title = <?= __js('eam.setup_vault_pm_actions.override_time') ?>;
    
    let minLabel = document.createElement('span');
    minLabel.innerText = <?= __js('common.mins') ?>;
    minLabel.style.fontSize = '0.9em';
    minLabel.style.color = 'var(--text-secondary)';
    
    timeWrapper.appendChild(tInput);
    timeWrapper.appendChild(minLabel);
    
    let remBtn = document.createElement('button');
    remBtn.type = 'button';
    remBtn.className = 'pill-btn pill-danger pill-sm';
    remBtn.innerText = 'X';
    remBtn.onclick = () => div.remove();
    
    div.appendChild(info);
    div.appendChild(timeWrapper);
    div.appendChild(remBtn);
    
    document.getElementById('checklist_actions_container').appendChild(div);
}

document.querySelectorAll('.wcc-modal').forEach(m => {
    m.onmousedown = function(e) {
        if(e.target === m) m.style.display = 'none';
    };
});

/* OP-59: a save refused because its category is neither a code-rule category nor one in use */
document.addEventListener('DOMContentLoaded', function () {
    const params = new URLSearchParams(window.location.search);
    if (params.get('msg') === 'category_refused') {
        if (typeof showToast === 'function') showToast(t('eam.setup_vault_pm_actions.category_refused'), 'error');
        window.history.replaceState({}, document.title, window.location.pathname);
    }
    /* a checklist that PM schedules use is not deleted (the server refused it) */
    if (params.get('msg') === 'checklist_in_use') {
        const n = parseInt(params.get('n') || '0', 10) || 0;
        if (typeof showToast === 'function') showToast(t('pm_setup.checklist_in_use', { n: n }), 'error');
        window.history.replaceState({}, document.title, window.location.pathname + '?step=3');
    }
});
</script>

</body>
</html>
