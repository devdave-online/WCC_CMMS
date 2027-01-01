<?php

require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_perm('manage_settings');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/schedule_lib.php';
$pdo = get_wcc_db_connection();
wcc_schedule_ensure_schema($pdo);

require_once __DIR__ . '/../inc/pagination.php';
$page_title = __('admin.tile.schedule_setup');
$extra_css = [wcc_asset('/css/schedule.css')];

/* The preview grid, its dropdowns and window.WCC_SCHEDULE_USERS all read $grid_users,
   and every one of them needs the WHOLE roster. It used to be filtered out of
   $all_users; now that $all_users is one page of the roster table, it gets its own
   query - otherwise the preview would quietly shrink to whatever page you were on. */
$grid_users = $pdo->query("SELECT user_id, full_name, username, department, in_master_schedule, schedule_type
                            FROM users WHERE status != 'inactive' AND in_master_schedule = 1
                            ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

/* Roster table: paginated and filterable. 428 active users rendered a 728 KB page. */
$pg = wcc_page_params(50);
[$searchSql, $searchBind] = wcc_search_clause($pg['q'], ['full_name', 'username', 'department']);

$rosterWhere = " WHERE status != 'inactive'";
$rosterBind  = [];
if ($searchSql) { $rosterWhere .= ' AND ' . $searchSql; $rosterBind = $searchBind; }

/* Filters. Each value is validated against a fixed list, never interpolated raw. */
$fDept = trim((string)($_GET['dept'] ?? ''));
if ($fDept !== '') { $rosterWhere .= ' AND department = ?'; $rosterBind[] = $fDept; }

$fType = (string)($_GET['stype'] ?? '');
if (in_array($fType, ['shift', 'central'], true)) { $rosterWhere .= ' AND schedule_type = ?'; $rosterBind[] = $fType; }

$fIn = (string)($_GET['inros'] ?? '');
if ($fIn === '1' || $fIn === '0') { $rosterWhere .= ' AND in_master_schedule = ?'; $rosterBind[] = (int)$fIn; }

$cnt = $pdo->prepare('SELECT COUNT(*) FROM users' . $rosterWhere);
$cnt->execute($rosterBind);
$totalItems = (int)$cnt->fetchColumn();

$rosterStmt = $pdo->prepare('SELECT user_id, full_name, username, department, in_master_schedule, schedule_type
                              FROM users' . $rosterWhere . ' ORDER BY full_name ASC' . wcc_limit_clause($pg));
$rosterStmt->execute($rosterBind);
$all_users = $rosterStmt->fetchAll(PDO::FETCH_ASSOC);

/* Dropdown options come from the whole table, not the current page. */
$rosterDepts = $pdo->query("SELECT DISTINCT department FROM users
                             WHERE status != 'inactive' AND department IS NOT NULL AND department <> ''
                             ORDER BY department")->fetchAll(PDO::FETCH_COLUMN);
/* How many are actually on the roster, for the wipe check below. */
$rosterOnTotal = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status != 'inactive' AND in_master_schedule = 1")->fetchColumn();

$settings = [];
foreach ($pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('plant_holidays', 'plant_holiday_labels', 'schedule_show_weekends', 'schedule_colors')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $settings[$row['setting_key']] = $row['setting_value'];
}
$holiday_labels = wcc_schedule_parse_holiday_labels($settings['plant_holiday_labels'] ?? '{}');
$holidays = [];
foreach (wcc_schedule_parse_holidays($settings['plant_holidays'] ?? '[]') as $d) {
    $holidays[] = [
        'date' => $d,
        'label' => $holiday_labels[$d] ?? '',
    ];
}
$show_weekends = $settings['schedule_show_weekends'] ?? '1';
$colors = wcc_schedule_merge_colors($settings['schedule_colors'] ?? '{}');
$extra_head = '<style nonce="' . WCC_CN . '">' . wcc_schedule_css_vars($colors) . '</style>';
$catalog = wcc_schedule_type_catalog();
/* the colour settings name each colour by its shift type, in the reader's language (they were English literals) */
$color_labels = [];
foreach (['day' => 'work_day', 'night' => 'work_night', 'central' => 'work_central', 'weekend' => 'weekend', 'pto' => 'pto',
          'sick' => 'sick', 'custom' => 'custom', 'holiday' => 'holiday', 'off' => 'off'] as $__ck => $__slug) {
    $color_labels[$__ck] = __('schedule.type.' . $__slug);
}
$legend = wcc_schedule_legend_rows($catalog);
$chip_for_color = [
    'day' => 'day', 'night' => 'night', 'central' => 'central',
    'weekend' => 'weekend', 'pto' => 'pto', 'sick' => 'sick',
    'custom' => 'custom', 'holiday' => 'holiday', 'off' => 'off',
];

require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<div class="dashboard-container sched-page">
    <div class="page-header">
        <h1><?= __e('admin.tile.schedule_setup') ?></h1>
        <div class="toolbar">
            <a href="/master_schedule.php" class="btn btn-ghost"><?= __e('schedule.view') ?></a>
        </div>
    </div>

    <div class="sched-toolbar">
        <div class="month-nav">
            <button type="button" class="btn btn-sm" data-sched-month="-1" aria-label="<?= __e('schedule.prev') ?>">←</button>
            <input type="month" id="currentMonth" class="wcc-input" aria-label="<?= __e('schedule.month') ?>">
            <button type="button" class="btn btn-sm" data-sched-month="1" aria-label="<?= __e('schedule.next') ?>">→</button>
            <button type="button" class="btn btn-sm btn-ghost" data-sched-month="today"><?= __e('schedule.today') ?></button>
        </div>
        <label class="sched-check">
            <input type="checkbox" id="batchModeToggle">
            <?= __e('schedule.batch') ?>
        </label>
        <span class="spacer"></span>
        <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('rosterModal')"><?= __e('schedule.roster') ?></button>
        <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openPatternModal()"><?= __e('schedule.pattern') ?></button>
        <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('cloneModal')"><?= __e('schedule.clone') ?></button>
        <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('settingsModal')"><?= __e('schedule.settings') ?></button>
    </div>

    <div class="sched-legend" aria-label="<?= __e('schedule.legend') ?>">
        <span class="sched-legend-label"><?= __e('schedule.legend') ?></span>
        <?php /* the master schedule's legend (wcc_schedule_legend_rows): it read "PTO - PTO" and "WE - Weekend work" here */ ?>
        <?php foreach ($legend as $row): ?>
            <span class="sched-legend-item"><span class="sched-chip chip-<?= htmlspecialchars((string)$row['chip'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$row['short'], ENT_QUOTES, 'UTF-8') ?></span><?php if ($row['label'] !== ''): ?> <span class="sched-legend-text"><?= htmlspecialchars((string)$row['label'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></span>
        <?php endforeach; ?>
        <span class="sched-legend-item"><span class="sched-chip chip-weekend"><?= __e('schedule.type.weekend') ?></span> <span class="sched-legend-text"><?= __e('schedule.legend_weekend_hint') ?></span></span>
        <span class="sched-chip chip-off"><span class="note-dot" aria-hidden="true"></span> <?= __e('schedule.has_note') ?></span>
    </div>

    <div class="sched-grid-wrap" tabindex="0" role="region" aria-label="<?= __e('a11y.region.schedule') ?>">
        <table class="sched-grid" id="gridTable">
            <tr><td class="sched-empty"><?= __e('schedule.loading') ?></td></tr>
        </table>
    </div>
</div>

<button type="button" id="batchFab" class="btn primary sched-fab" data-cn="<?= WCC_CN ?>" data-on-click="openBatchShiftModal()">
    <?= __e('schedule.batch_configure') ?> <span id="batchCount">0</span>
</button>

<div class="wcc-modal" id="shiftModal" role="dialog" aria-modal="true" aria-labelledby="shiftModalTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="shiftModalTitle"><?= __e('schedule.edit_shift') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('shiftModal')" aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <form id="shiftForm">
            <input type="hidden" id="s_user_id">
            <input type="hidden" id="s_date">
            <input type="hidden" id="s_is_batch" value="0">
            <div class="field">
                <label for="s_type"><?= __e('schedule.field.type') ?></label>
                <select id="s_type"></select>
            </div>
            <div id="s_time_fields" class="sched-time-row field">
                <div class="field">
                    <label for="s_start"><?= __e('schedule.field.start') ?></label>
                    <input type="time" id="s_start">
                </div>
                <div class="field">
                    <label for="s_end"><?= __e('schedule.field.end') ?></label>
                    <input type="time" id="s_end">
                </div>
            </div>
            <div class="field">
                <label for="s_notes"><?= __e('schedule.field.notes') ?></label>
                <input type="text" id="s_notes" maxlength="255">
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="btn btn-ghost" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('shiftModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn primary"><?= __e('schedule.save_shift') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="wcc-modal" id="patternModal" role="dialog" aria-modal="true" aria-labelledby="patternModalTitle">
    <div class="wcc-modal-content wcc-modal-lg">
        <div class="wcc-modal-header">
            <h3 id="patternModalTitle"><?= __e('schedule.pattern_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('patternModal')" aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <form id="patternForm">
            <div class="field">
                <label for="p_users"><?= __e('schedule.field.users') ?></label>
                <div class="sched-select-all">
                    <a href="#" id="pSelectAll"><?= __e('schedule.select_all') ?></a>
                    · <a href="#" id="pClear"><?= __e('schedule.clear') ?></a>
                </div>
                <select id="p_users" multiple size="6">
                    <?php foreach ($grid_users as $u): ?>
                        <option value="<?= (int)$u['user_id'] ?>"><?= htmlspecialchars((string)$u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help"><?= __e('schedule.help.multi') ?></span>
            </div>
            <div class="sched-time-row">
                <div class="field">
                    <label for="p_start"><?= __e('schedule.field.start_date') ?></label>
                    <input type="date" id="p_start" required>
                </div>
                <div class="field">
                    <label for="p_end"><?= __e('schedule.field.end_date') ?></label>
                    <input type="date" id="p_end" required>
                </div>
            </div>
            <div class="field">
                <label><?= __e('schedule.field.pattern') ?></label>
                <div id="patternDays"></div>
                <button type="button" class="btn btn-sm btn-ghost" id="addPatternDay"><?= __e('schedule.add_pattern_day') ?></button>
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="btn btn-ghost" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('patternModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn primary" id="patternSubmit"><?= __e('schedule.apply_rotation') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="wcc-modal" id="cloneModal" role="dialog" aria-modal="true" aria-labelledby="cloneModalTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="cloneModalTitle"><?= __e('schedule.clone_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('cloneModal')" aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <p class="help" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;"><?= __e('schedule.clone_help') ?></p>
        <form id="cloneForm">
            <div class="field">
                <label for="c_source_user"><?= __e('schedule.field.source') ?></label>
                <select id="c_source_user" required>
                    <option value=""><?= __e('schedule.pick_source') ?></option>
                    <?php foreach ($grid_users as $u): ?>
                        <option value="<?= (int)$u['user_id'] ?>"><?= htmlspecialchars((string)$u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sched-time-row">
                <div class="field">
                    <label for="c_source_start"><?= __e('schedule.field.source_start') ?></label>
                    <input type="date" id="c_source_start" required>
                </div>
                <div class="field">
                    <label for="c_source_end"><?= __e('schedule.field.source_end') ?></label>
                    <input type="date" id="c_source_end" required>
                </div>
            </div>
            <div class="field">
                <label for="c_target_users"><?= __e('schedule.field.targets') ?></label>
                <div class="sched-select-all">
                    <a href="#" id="cSelectAll"><?= __e('schedule.select_all') ?></a>
                    · <a href="#" id="cClear"><?= __e('schedule.clear') ?></a>
                </div>
                <select id="c_target_users" multiple size="6" required>
                    <?php foreach ($grid_users as $u): ?>
                        <option value="<?= (int)$u['user_id'] ?>"><?= htmlspecialchars((string)$u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help"><?= __e('schedule.clone_targets_help') ?></span>
            </div>
            <div class="field">
                <label for="c_roll_until"><?= __e('schedule.field.roll_until') ?></label>
                <input type="date" id="c_roll_until" required>
                <span class="help"><?= __e('schedule.roll_help') ?></span>
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="btn btn-ghost" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('cloneModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn primary" id="cloneSubmit"><?= __e('schedule.clone_run') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="wcc-modal" id="rosterModal" role="dialog" aria-modal="true" aria-labelledby="rosterModalTitle">
    <div class="wcc-modal-content wcc-modal-xl">
        <div class="wcc-modal-header">
            <h3 id="rosterModalTitle"><?= __e('schedule.roster_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('rosterModal')" aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <p class="help" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;"><?= __e('schedule.roster_help') ?></p>
        <form method="get" class="sched-roster-filters" data-cn="<?= WCC_CN ?>" data-css="display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin:10px 0;">
            <?php foreach (['per' => $_GET['per'] ?? null, 'q' => $pg['q']] as $k => $v): if ($v === null || $v === '') continue; ?>
                <input type="hidden" name="<?= htmlspecialchars($k, ENT_QUOTES) ?>" value="<?= htmlspecialchars((string)$v, ENT_QUOTES) ?>">
            <?php endforeach; ?>
            <label><?= __e('schedule.filter_department') ?><br>
                <select name="dept" class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="min-width:150px">
                    <option value=""><?= __e('mgmt.setup_schedule.all') ?></option>
                    <?php foreach ($rosterDepts as $d): ?>
                        <option value="<?= htmlspecialchars($d, ENT_QUOTES) ?>" <?= $fDept === $d ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= __e('mgmt.setup_schedule.worker_type') ?><br>
                <select name="stype" class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="min-width:140px">
                    <option value=""><?= __e('mgmt.setup_schedule.all') ?></option>
                    <option value="shift" <?= $fType === 'shift' ? 'selected' : '' ?>><?= __e('schedule.worker.shift') ?></option>
                    <option value="central" <?= $fType === 'central' ? 'selected' : '' ?>><?= __e('schedule.worker.central') ?></option>
                </select>
            </label>
            <label><?= __e('mgmt.setup_schedule.on_roster') ?><br>
                <select name="inros" class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="min-width:120px">
                    <option value=""><?= __e('mgmt.setup_schedule.all') ?></option>
                    <option value="1" <?= $fIn === '1' ? 'selected' : '' ?>><?= __e('mgmt.setup_schedule.roster_on') ?></option>
                    <option value="0" <?= $fIn === '0' ? 'selected' : '' ?>><?= __e('mgmt.setup_schedule.roster_off') ?></option>
                </select>
            </label>
            <button type="submit" class="btn btn-sm"><?= __e('mgmt.setup_schedule.apply') ?></button>
            <?php if ($fDept !== '' || $fType !== '' || $fIn !== '' || $pg['q'] !== ''): ?>
                <a class="btn btn-sm btn-ghost" href="?"><?= __e('mgmt.setup_schedule.clear') ?></a>
            <?php endif; ?>
        </form>
        <?= wcc_pager_html($pg, $totalItems, 'people') ?>
        <form id="rosterForm">
            <div class="sched-roster-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th data-cn="<?= WCC_CN ?>" data-css="width:70px; text-align:center;">
                                <input type="checkbox" id="rosterSelectAll" title="<?= __e('schedule.select_all') ?><?= __e('mgmt.setup_schedule.this_page') ?>">
                            </th>
                            <th><?= __e('schedule.employee') ?></th>
                            <th><?= __e('schedule.field.worker_type') ?></th>
                            <th><?= __e('schedule.field.department') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_users as $u): ?>
                            <tr class="roster-row" data-uid="<?= (int)$u['user_id'] ?>">
                                <td data-cn="<?= WCC_CN ?>" data-css="text-align:center;">
                                    <input type="checkbox" class="roster_inc" <?= (int)$u['in_master_schedule'] ? 'checked' : '' ?>>
                                </td>
                                <td><strong><?= htmlspecialchars((string)$u['full_name']) ?></strong></td>
                                <td>
                                    <select class="roster_type wcc-input" data-cn="<?= WCC_CN ?>" data-css="width:160px; padding:6px;">
                                        <option value="shift" <?= ($u['schedule_type'] ?? 'shift') === 'shift' ? 'selected' : '' ?>><?= __e('schedule.worker.shift') ?></option>
                                        <option value="central" <?= ($u['schedule_type'] ?? '') === 'central' ? 'selected' : '' ?>><?= __e('schedule.worker.central') ?></option>
                                    </select>
                                </td>
                                <td class="text-muted"><?= htmlspecialchars((string)$u['department']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="btn btn-ghost" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('rosterModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn primary"><?= __e('schedule.save_roster') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="wcc-modal" id="settingsModal" role="dialog" aria-modal="true" aria-labelledby="settingsModalTitle">
    <div class="wcc-modal-content wcc-modal-lg">
        <div class="wcc-modal-header">
            <h3 id="settingsModalTitle"><?= __e('schedule.settings_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('settingsModal')" aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <form id="settingsForm">
            <div class="field">
                <label for="set_weekends"><?= __e('schedule.show_weekends') ?></label>
                <select id="set_weekends">
                    <option value="1" <?= $show_weekends == '1' ? 'selected' : '' ?>><?= __e('common.yes') ?></option>
                    <option value="0" <?= $show_weekends == '0' ? 'selected' : '' ?>><?= __e('common.no') ?></option>
                </select>
            </div>
            <div class="field">
                <label><?= __e('schedule.plant_holidays') ?></label>
                <div id="holidayList" class="sched-holiday-list"></div>
                <div class="sched-holiday-add">
                    <div class="field">
                        <label for="holidayAddDate"><?= __e('schedule.add_holiday') ?></label>
                        <input type="date" id="holidayAddDate">
                    </div>
                    <div class="field">
                        <label for="holidayAddLabel"><?= __e('schedule.holiday_why') ?></label>
                        <input type="text" id="holidayAddLabel" maxlength="160" placeholder="<?= __e('schedule.holiday_why_ph') ?>">
                    </div>
                    <button type="button" class="btn btn-sm" id="holidayAddBtn"><?= __e('schedule.add') ?></button>
                </div>
                <span class="help"><?= __e('schedule.holidays_help') ?></span>
            </div>
            <h4><?= __e('schedule.colors') ?></h4>
            <div class="sched-color-grid">
                <?php foreach ($color_labels as $key => $label): ?>
                <div class="sched-color-card">
                    <div data-cn="<?= WCC_CN ?>" data-css="font-weight:700; margin-bottom:8px;"><?= htmlspecialchars($label) ?></div>
                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:12px; align-items:center;">
                        <label data-cn="<?= WCC_CN ?>" data-css="margin:0; font-size:0.85em;"><?= __e('schedule.color.bg') ?>
                            <input type="color" id="color_bg_<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars((string)$colors[$key]['bg']) ?>">
                        </label>
                        <label data-cn="<?= WCC_CN ?>" data-css="margin:0; font-size:0.85em;"><?= __e('schedule.color.text') ?>
                            <input type="color" id="color_txt_<?= htmlspecialchars($key) ?>" value="<?= htmlspecialchars((string)$colors[$key]['text']) ?>">
                        </label>
                    </div>
                    <span class="sched-chip chip-<?= htmlspecialchars((string)$chip_for_color[$key]) ?>"><?= htmlspecialchars($label) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="wcc-modal-footer">
                <button type="button" class="btn btn-ghost" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('settingsModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn primary"><?= __e('settings.save_changes') ?></button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
window.WCC_SCHEDULE_TYPES = <?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.WCC_SCHEDULE_USERS = <?= json_encode($grid_users, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.WCC_SCHEDULE_HOLIDAYS = <?= json_encode($holidays, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="/js/wcc-schedule.js?v=<?= WCC_UI_VERSION ?>"></script>
<script nonce="<?= WCC_CN ?>">
(function () {
    var S = window.WccSchedule;
    var monthEl = document.getElementById('currentMonth');
    var table = document.getElementById('gridTable');
    var users = window.WCC_SCHEDULE_USERS || [];
    var isBatchMode = false;
    var selectedCells = {};
    var holidays = (window.WCC_SCHEDULE_HOLIDAYS || []).map(function (h) {
        if (typeof h === 'string') return { date: h, label: '' };
        return { date: h.date, label: h.label || '' };
    });
    var patternIndex = 0;

    function toast(msg, type) {
        if (typeof showToast === 'function') showToast(msg, type || 'info');
        else window.alert(msg);
    }

    function selectedList(sel) {
        return Array.prototype.map.call(sel.selectedOptions, function (o) { return o.value; });
    }

    function toggleSelect(sel, on) {
        Array.prototype.forEach.call(sel.options, function (o) { o.selected = on; });
    }

    function updateBatchFab() {
        var count = Object.keys(selectedCells).length;
        var fab = document.getElementById('batchFab');
        document.getElementById('batchCount').textContent = String(count);
        fab.classList.toggle('visible', count > 0);
    }

    function applyTypeTimes(type, startEl, endEl, wrapEl) {
        var times = S.defaultTimes(type);
        if (times) {
            startEl.value = times[0];
            endEl.value = times[1];
        }
        wrapEl.style.display = S.typeAllowsTimes(type) ? '' : 'none';
    }

    async function loadGrid() {
        var parsed = S.parseYm(monthEl.value);
        if (!parsed) return;
        try {
            var res = await fetch('/api/schedule.php?year=' + parsed.y + '&month=' + parsed.m, { credentials: 'same-origin' });
            var json = await res.json();
            if (json.status !== 'success') {
                toast(json.message || t('schedule.error.load'), 'error');
                return;
            }
            S.renderGrid({
                table: table,
                year: parsed.y,
                month: parsed.m,
                users: users,
                shifts: json.data || [],
                holidays: (json.settings && json.settings.plant_holidays) || holidays,
                holidayLabels: json.settings ? json.settings.plant_holiday_labels : holidays,
                showWeekends: json.settings ? json.settings.schedule_show_weekends : 1,
                interactive: true,
                selectedKeys: selectedCells,
                onCellClick: function (ctx) {
                    if (isBatchMode) {
                        if (selectedCells[ctx.key]) {
                            delete selectedCells[ctx.key];
                            ctx.cell.classList.remove('cell-selected');
                        } else {
                            selectedCells[ctx.key] = { user_id: ctx.user.user_id, shift_date: ctx.date };
                            ctx.cell.classList.add('cell-selected');
                        }
                        updateBatchFab();
                    } else {
                        openShiftModal(ctx.user, ctx.date, ctx.shift);
                    }
                }
            });
        } catch (e) {
            toast(t('schedule.error.network'), 'error');
        }
    }

    function openShiftModal(user, date, existing) {
        document.getElementById('s_user_id').value = user.user_id;
        document.getElementById('s_date').value = date;
        document.getElementById('s_is_batch').value = '0';
        document.getElementById('shiftModalTitle').textContent =
            t('schedule.assign_named', { name: user.full_name || '' }) + ' · ' + date;
        var typeEl = document.getElementById('s_type');
        if (existing) {
            typeEl.value = S.inferType(existing) || 'work_day';
            document.getElementById('s_start').value = S.hhmm(existing.shift_start) || '06:00';
            document.getElementById('s_end').value = S.hhmm(existing.shift_end) || '14:00';
            document.getElementById('s_notes').value = existing.notes || '';
        } else {
            typeEl.value = 'work_day';
            document.getElementById('s_start').value = '06:00';
            document.getElementById('s_end').value = '14:00';
            document.getElementById('s_notes').value = '';
        }
        applyTypeTimes(typeEl.value, document.getElementById('s_start'), document.getElementById('s_end'), document.getElementById('s_time_fields'));
        if (existing && S.typeAllowsTimes(typeEl.value)) {
            document.getElementById('s_start').value = S.hhmm(existing.shift_start) || document.getElementById('s_start').value;
            document.getElementById('s_end').value = S.hhmm(existing.shift_end) || document.getElementById('s_end').value;
        }
        openWccModal('shiftModal');
    }

    window.openBatchShiftModal = function () {
        var count = Object.keys(selectedCells).length;
        if (!count) return;
        document.getElementById('s_user_id').value = '';
        document.getElementById('s_date').value = '';
        document.getElementById('s_is_batch').value = '1';
        document.getElementById('shiftModalTitle').textContent = t('schedule.batch_assign', { n: count });
        document.getElementById('s_type').value = 'work_day';
        document.getElementById('s_notes').value = '';
        applyTypeTimes('work_day', document.getElementById('s_start'), document.getElementById('s_end'), document.getElementById('s_time_fields'));
        openWccModal('shiftModal');
    };

    window.openPatternModal = function () {
        document.getElementById('patternDays').innerHTML = '';
        patternIndex = 0;
        addPatternDay();
        openWccModal('patternModal');
    };

    function addPatternDay() {
        var idx = ++patternIndex;
        var row = document.createElement('div');
        row.className = 'sched-pattern-row';
        row.dataset.idx = String(idx);
        var strong = document.createElement('strong');
        strong.textContent = t('schedule.pattern_day', { n: idx });
        var sel = document.createElement('select');
        sel.className = 'wcc-input';
        sel.style.width = '180px';
        sel.name = 'p_type[]';
        S.fillTypeSelect(sel, { includeHoliday: true });
        var times = document.createElement('div');
        times.id = 'p_times_' + idx;
        times.style.display = 'none';
        times.style.gap = '6px';
        times.innerHTML = '<input type="time" name="p_start[]" value="06:00" class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="width:110px;">' +
            '<input type="time" name="p_end[]" value="14:00" class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="width:110px;">';
        var rm = document.createElement('button');
        rm.type = 'button';
        rm.className = 'btn btn-sm btn-danger';
        rm.textContent = '×';
        rm.addEventListener('click', function () { row.remove(); });
        sel.addEventListener('change', function () {
            var def = S.defaultTimes(sel.value);
            var inputs = times.querySelectorAll('input');
            if (def) {
                inputs[0].value = def[0];
                inputs[1].value = def[1];
            }
            times.style.display = S.typeAllowsTimes(sel.value) ? 'flex' : 'none';
        });
        row.appendChild(strong);
        row.appendChild(sel);
        row.appendChild(times);
        row.appendChild(rm);
        document.getElementById('patternDays').appendChild(row);
    }

    function renderHolidayList() {
        var wrap = document.getElementById('holidayList');
        wrap.textContent = '';
        holidays.sort(function (a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : 0; });
        holidays.forEach(function (h) {
            var row = document.createElement('div');
            row.className = 'sched-holiday-row';
            var dateEl = document.createElement('span');
            dateEl.className = 'sched-holiday-date';
            dateEl.textContent = h.date;
            var why = document.createElement('input');
            why.type = 'text';
            why.className = 'wcc-input';
            why.maxLength = 160;
            why.value = h.label || '';
            why.placeholder = t('schedule.holiday_why_ph');
            why.addEventListener('input', function () { h.label = why.value; });
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-ghost';
            btn.textContent = t('schedule.remove');
            btn.addEventListener('click', function () {
                holidays = holidays.filter(function (x) { return x.date !== h.date; });
                renderHolidayList();
            });
            row.appendChild(dateEl);
            row.appendChild(why);
            row.appendChild(btn);
            wrap.appendChild(row);
        });
        if (!holidays.length) {
            var empty = document.createElement('div');
            empty.className = 'help';
            empty.textContent = t('schedule.no_holidays');
            wrap.appendChild(empty);
        }
    }

    S.bindMonthNav(monthEl, loadGrid);
    /* R23: this runs while the page is still parsing, but t() comes from the deferred i18n scripts -
       the first render threw "t is not defined" on every load and the holiday list stayed empty. */
    document.addEventListener('DOMContentLoaded', function () {
        S.fillTypeSelect(document.getElementById('s_type'));
        renderHolidayList();
        loadGrid();
    });

    document.getElementById('s_type').addEventListener('change', function () {
        applyTypeTimes(this.value, document.getElementById('s_start'), document.getElementById('s_end'), document.getElementById('s_time_fields'));
    });

    document.getElementById('batchModeToggle').addEventListener('change', function () {
        isBatchMode = this.checked;
        if (!isBatchMode) {
            selectedCells = {};
            document.querySelectorAll('.cell-selected').forEach(function (el) { el.classList.remove('cell-selected'); });
            updateBatchFab();
        }
    });

    document.getElementById('shiftForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        var type = document.getElementById('s_type').value;
        var start = document.getElementById('s_start').value;
        var end = document.getElementById('s_end').value;
        var notes = document.getElementById('s_notes').value;
        var isBatch = document.getElementById('s_is_batch').value === '1';
        var json;
        if (isBatch) {
            var cells = Object.keys(selectedCells).map(function (k) {
                return {
                    user_id: selectedCells[k].user_id,
                    shift_date: selectedCells[k].shift_date,
                    shift_type: type,
                    shift_start: start,
                    shift_end: end,
                    notes: notes
                };
            });
            json = await S.postAdmin({ action: 'batch_assign_shifts', shifts: cells });
            if (json.status === 'success') {
                document.getElementById('batchModeToggle').checked = false;
                isBatchMode = false;
                selectedCells = {};
                updateBatchFab();
            }
        } else {
            json = await S.postAdmin({
                action: 'assign_shift',
                user_id: document.getElementById('s_user_id').value,
                shift_date: document.getElementById('s_date').value,
                shift_type: type,
                shift_start: start,
                shift_end: end,
                notes: notes
            });
        }
        if (json.status === 'success') {
            closeWccModal('shiftModal');
            toast(t('schedule.saved'), 'success');
            loadGrid();
        } else {
            toast(json.message || t('schedule.error.save'), 'error');
        }
    });

    document.getElementById('addPatternDay').addEventListener('click', addPatternDay);
    document.getElementById('pSelectAll').addEventListener('click', function (e) {
        e.preventDefault();
        toggleSelect(document.getElementById('p_users'), true);
    });
    document.getElementById('pClear').addEventListener('click', function (e) {
        e.preventDefault();
        toggleSelect(document.getElementById('p_users'), false);
    });
    document.getElementById('cSelectAll').addEventListener('click', function (e) {
        e.preventDefault();
        toggleSelect(document.getElementById('c_target_users'), true);
    });
    document.getElementById('cClear').addEventListener('click', function (e) {
        e.preventDefault();
        toggleSelect(document.getElementById('c_target_users'), false);
    });

    document.getElementById('patternForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        var uids = selectedList(document.getElementById('p_users'));
        var start = document.getElementById('p_start').value;
        var end = document.getElementById('p_end').value;
        var rows = document.querySelectorAll('#patternDays .sched-pattern-row');
        var pattern = Array.prototype.map.call(rows, function (row) {
            var type = row.querySelector('[name="p_type[]"]').value;
            var inputs = row.querySelectorAll('input[type="time"]');
            return { type: type, start: inputs[0] ? inputs[0].value : '', end: inputs[1] ? inputs[1].value : '' };
        });
        if (!uids.length || !pattern.length) {
            toast(t('schedule.error.pattern_fields'), 'warning');
            return;
        }
        if (start > end) {
            toast(t('schedule.error.date_order'), 'warning');
            return;
        }
        var shifts = [];
        uids.forEach(function (uid) {
            var cur = start;
            var pIdx = 0;
            while (cur <= end) {
                var p = pattern[pIdx % pattern.length];
                shifts.push({
                    user_id: uid,
                    shift_date: cur,
                    shift_type: p.type,
                    shift_start: p.start,
                    shift_end: p.end,
                    notes: ''
                });
                cur = S.addDaysYmd(cur, 1);
                pIdx++;
            }
        });
        var btn = document.getElementById('patternSubmit');
        btn.disabled = true;
        var json = await S.postAdmin({ action: 'batch_assign_shifts', shifts: shifts });
        btn.disabled = false;
        if (json.status === 'success') {
            closeWccModal('patternModal');
            toast(t('schedule.saved'), 'success');
            loadGrid();
        } else {
            toast(json.message || t('schedule.error.save'), 'error');
        }
    });

    document.getElementById('cloneForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        var source_user = document.getElementById('c_source_user').value;
        var source_start = document.getElementById('c_source_start').value;
        var source_end = document.getElementById('c_source_end').value;
        var targets = selectedList(document.getElementById('c_target_users'));
        var roll_until = document.getElementById('c_roll_until').value;
        if (!source_user || !targets.length || !source_start || !source_end || !roll_until) {
            toast(t('schedule.error.clone_fields'), 'warning');
            return;
        }
        if (source_start > source_end) {
            toast(t('schedule.error.date_order'), 'warning');
            return;
        }
        var btn = document.getElementById('cloneSubmit');
        btn.disabled = true;
        var json = await S.postAdmin({
            action: 'clone_rolling_scheme',
            source_user: source_user,
            source_start: source_start,
            source_end: source_end,
            target_users: targets,
            roll_until: roll_until
        });
        btn.disabled = false;
        if (json.status === 'success') {
            closeWccModal('cloneModal');
            toast(t('schedule.saved'), 'success');
            loadGrid();
        } else {
            toast(json.message || t('schedule.error.save'), 'error');
        }
    });

    document.getElementById('rosterSelectAll').addEventListener('change', function () {
        var on = this.checked;
        /* Scoped to the rendered page, which is what the user can see. */
        document.querySelectorAll('.roster-row .roster_inc').forEach(function (b) { b.checked = on; });
    });

    document.getElementById('rosterForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        var rosterData = [];
        var onCount = 0;
        document.querySelectorAll('.roster-row').forEach(function (row) {
            var on = row.querySelector('.roster_inc').checked;
            if (on) onCount++;
            rosterData.push({
                user_id: row.getAttribute('data-uid'),
                in_master_schedule: on ? 1 : 0,
                schedule_type: row.querySelector('.roster_type').value
            });
        });
        var payload = { action: 'toggle_roster', roster_data: rosterData };
        /* This used to read "nobody is ticked" as "wipe the whole roster". With the
           table paginated, the rows in the DOM are one page, so unticking 50 people
           would have asked whether to clear all of them - and the answer would have
           been wrong either way. Only treat it as a wipe when this page holds the
           entire roster. The server keeps its own guard on an empty payload. */
        var ROSTER_ON_TOTAL = <?= (int)$rosterOnTotal ?>;
        var ROSTER_PAGE_COUNT = document.querySelectorAll('.roster-row').length;
        if (onCount === 0 && ROSTER_PAGE_COUNT >= ROSTER_ON_TOTAL) {
            if (!window.confirm(t('schedule.confirm_wipe'))) return;
            payload.confirm_wipe = 1;
        }
        var json = await S.postAdmin(payload);
        if (json.status === 'success') {
            toast(t('schedule.roster_saved'), 'success');
            window.location.reload();
        } else {
            toast(json.message || t('schedule.error.save'), 'error');
        }
    });

    document.getElementById('holidayAddBtn').addEventListener('click', function () {
        var d = document.getElementById('holidayAddDate').value;
        var why = (document.getElementById('holidayAddLabel').value || '').trim();
        if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) {
            toast(t('schedule.error.holiday_date'), 'warning');
            return;
        }
        var existing = holidays.find(function (x) { return x.date === d; });
        if (existing) {
            if (why) existing.label = why;
        } else {
            holidays.push({ date: d, label: why });
        }
        document.getElementById('holidayAddDate').value = '';
        document.getElementById('holidayAddLabel').value = '';
        renderHolidayList();
    });

    document.getElementById('settingsForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        var keys = ['day', 'night', 'central', 'weekend', 'pto', 'sick', 'custom', 'holiday', 'off'];
        var cols = {};
        keys.forEach(function (k) {
            cols[k] = {
                bg: document.getElementById('color_bg_' + k).value,
                text: document.getElementById('color_txt_' + k).value
            };
        });
        var json = await S.postAdmin({
            action: 'update_settings',
            show_weekends: document.getElementById('set_weekends').value,
            holidays: holidays,
            schedule_colors: JSON.stringify(cols)
        });
        if (json.status === 'success') {
            toast(t('schedule.settings_saved'), 'success');
            window.location.reload();
        } else {
            toast(json.message || t('schedule.error.save'), 'error');
        }
    });
})();
</script>
</body>
</html>
