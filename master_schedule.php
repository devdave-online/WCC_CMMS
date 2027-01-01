<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include 'auth.php';
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/version.php';
require_once __DIR__ . '/inc/i18n.php';
require_once __DIR__ . '/inc/schedule_lib.php';
$pdo = get_wcc_db_connection();
wcc_schedule_ensure_schema($pdo);

/* The page is titled by its own menu entry: the sidebar said "Master Schedule" (de: Gesamtplan) and the
   page "Master schedule" (de: Schichtplan), two names for one page (UX walkthrough 2026-10-15). */
$page_title = __('nav.master_schedule');
$extra_css = [wcc_asset('/css/schedule.css')];

/* The grid is built client-side, one row per person, so the number of people IS the
   render cost: 420 x 31 days is 13,020 cells. Narrow the people and the cells follow.
   Filter values are validated or bound, never interpolated. */
$fDept = trim((string)($_GET['dept'] ?? ''));
$fType = (string)($_GET['stype'] ?? '');
$fQ    = trim((string)($_GET['q'] ?? ''));
$fEveryone = ($_GET['everyone'] ?? '') === '1';
if (strlen($fQ) > 100) { $fQ = substr($fQ, 0, 100); }

$where = "WHERE status != 'inactive' AND in_master_schedule = 1";
$bind  = [];
if ($fDept !== '')                                  { $where .= ' AND department = ?';    $bind[] = $fDept; }
if (in_array($fType, ['shift', 'central'], true))   { $where .= ' AND schedule_type = ?'; $bind[] = $fType; }
if ($fQ !== '') {
    $where .= ' AND (full_name LIKE ? OR username LIKE ? OR department LIKE ?)';
    $like = '%' . $fQ . '%';
    $bind[] = $like; $bind[] = $like; $bind[] = $like;
}

$uStmt = $pdo->prepare("SELECT user_id, full_name, username, department, schedule_type
                         FROM users $where ORDER BY full_name ASC");
$uStmt->execute($bind);
$users = $uStmt->fetchAll(PDO::FETCH_ASSOC);

/* Totals and dropdown options come from the whole roster, not the filtered view -
   otherwise the department list would shrink to whatever you had already selected. */
$rosterTotal = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status != 'inactive' AND in_master_schedule = 1")->fetchColumn();
$schedDepts  = $pdo->query("SELECT DISTINCT department FROM users
                             WHERE status != 'inactive' AND in_master_schedule = 1
                               AND department IS NOT NULL AND department <> ''
                             ORDER BY department")->fetchAll(PDO::FETCH_COLUMN);

$colors_json = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'schedule_colors'")->fetchColumn() ?: '{}';
$colors = wcc_schedule_merge_colors($colors_json);
$extra_head = '<style nonce="' . WCC_CN . '">' . wcc_schedule_css_vars($colors) . '</style>';

$catalog = wcc_schedule_type_catalog();

/* Legend rows in the reader's language, a code that is its own name shown once (shared with the Admin Panel's editor) */
$legend = wcc_schedule_legend_rows($catalog);

require_once __DIR__ . '/inc/head.php';
include 'nav.php';
?>
<main class="dashboard-container sched-page">
    <div class="page-header">
        <h1><?= __e('nav.master_schedule') ?></h1>
    </div>

    <div class="sched-toolbar">
        <div class="month-nav">
            <button type="button" class="btn btn-sm" data-sched-month="-1" aria-label="<?= __e('schedule.prev') ?>">←</button>
            <input type="month" id="currentMonth" class="wcc-input" aria-label="<?= __e('schedule.month') ?>">
            <button type="button" class="btn btn-sm" data-sched-month="1" aria-label="<?= __e('schedule.next') ?>">→</button>
            <button type="button" class="btn btn-sm btn-ghost" data-sched-month="today"><?= __e('schedule.today') ?></button>
        </div>

        <form method="get" class="sched-people-filter" data-cn="<?= WCC_CN ?>" data-css="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-left:auto;">
            <select name="dept" class="wcc-input" aria-label="<?= __e('schedule.filter_department') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:6px;min-width:140px">
                <option value=""><?= __e('schedule.all_departments') ?></option>
                <?php foreach ($schedDepts as $d): ?>
                    <option value="<?= htmlspecialchars($d, ENT_QUOTES) ?>" <?= $fDept === $d ? 'selected' : '' ?>><?= htmlspecialchars($d) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="stype" class="wcc-input" aria-label="<?= __e('schedule.filter_type') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:6px;min-width:130px">
                <option value=""><?= __e('schedule.all_types') ?></option>
                <option value="shift" <?= $fType === 'shift' ? 'selected' : '' ?>><?= __e('schedule.worker.shift') ?></option>
                <option value="central" <?= $fType === 'central' ? 'selected' : '' ?>><?= __e('schedule.worker.central') ?></option>
            </select>
            <input type="search" name="q" value="<?= htmlspecialchars($fQ, ENT_QUOTES) ?>" placeholder="<?= __e('schedule.search_placeholder') ?>" aria-label="<?= __e('schedule.search_placeholder') ?>"
                   class="wcc-input" data-cn="<?= WCC_CN ?>" data-css="padding:6px;min-width:170px">
            <button type="submit" class="btn btn-sm"><?= __e('schedule.filter') ?></button>
            <?php if ($fDept !== '' || $fType !== '' || $fQ !== '' || $fEveryone): ?>
                <a class="btn btn-sm btn-ghost" href="?"><?= __e('schedule.clear') ?></a>
            <?php endif; ?>
            <?php /* OP-70 (David, 2026-10-21): the list shows the people with a shift in the month shown; "Show everyone"
                     lists the whole roster, for planning. A form field, so a filter submitted with it keeps it. */ ?>
            <label title="<?= __e('schedule.show_everyone_hint') ?>" data-cn="<?= WCC_CN ?>" data-css="display:flex;align-items:center;gap:6px;font-size:0.88em;white-space:nowrap;">
                <input type="checkbox" id="showEveryone" name="everyone" value="1"<?= $fEveryone ? ' checked' : '' ?>>
                <span><?= __e('schedule.show_everyone') ?></span>
            </label>
            <span class="text-muted" data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em;white-space:nowrap;">
                <span id="schedShownCount" data-total="<?= (int)$rosterTotal ?>"><?= __e('schedule.people_shown', ['shown' => count($users), 'total' => (int)$rosterTotal]) ?></span>
            </span>
        </form>
    </div>

    <div class="sched-legend" aria-label="<?= __e('schedule.legend') ?>">
        <span class="sched-legend-label"><?= __e('schedule.legend') ?></span>
        <?php foreach ($legend as $row): ?>
            <span class="sched-legend-item"><span class="sched-chip chip-<?= htmlspecialchars((string)$row['chip'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$row['short'], ENT_QUOTES, 'UTF-8') ?></span><?php if ($row['label'] !== ''): ?> <span class="sched-legend-text"><?= htmlspecialchars((string)$row['label'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></span>
        <?php endforeach; ?>
        <?php /* Weekend work has no code of its own in the grid - a weekend shift keeps its S1/S2 code and turns this
                 colour - so the legend shows the colour with its name. Its old code "WE" also read as Wednesday
                 next to the weekday headers. */ ?>
        <span class="sched-legend-item"><span class="sched-chip chip-weekend"><?= __e('schedule.type.weekend') ?></span> <span class="sched-legend-text"><?= __e('schedule.legend_weekend_hint') ?></span></span>
        <span class="sched-chip chip-off"><span class="note-dot" aria-hidden="true"></span> <?= __e('schedule.has_note') ?></span>
    </div>

    <p class="sched-note" id="schedEmptyNote" role="status" hidden></p>

    <div class="sched-grid-wrap" tabindex="0" role="region" aria-label="<?= __e('a11y.region.schedule') ?>">
        <table class="sched-grid" id="gridTable" data-filtered="<?= ($fDept !== '' || $fType !== '' || $fQ !== '') ? '1' : '0' ?>">
            <tr><td class="sched-empty"><?= __e('schedule.loading') ?></td></tr>
        </table>
    </div>
</main>
<script nonce="<?= WCC_CN ?>">
window.WCC_SCHEDULE_TYPES = <?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.WCC_SCHEDULE_USERS = <?= json_encode($users, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= wcc_asset('/js/wcc-schedule.js') ?>"></script>
<script nonce="<?= WCC_CN ?>">
(function () {
    var S = window.WccSchedule;
    var monthEl = document.getElementById('currentMonth');
    var table = document.getElementById('gridTable');

    async function loadGrid() {
        var parsed = S.parseYm(monthEl.value);
        if (!parsed) return;
        try {
            var res = await fetch('/api/schedule.php?year=' + parsed.y + '&month=' + parsed.m, { credentials: 'same-origin' });
            var json = await res.json();
            if (json.status !== 'success') {
                if (typeof showToast === 'function') showToast(json.message || t('schedule.error.load'), 'error');
                return;
            }
            /* OP-70: only the people with a shift in the month shown, unless "Show everyone" is ticked. Applied HERE,
               not on the server: the month navigator changes months without reloading the page, so a server-side
               version would be stale the moment you pressed an arrow. Filtering against the shifts just fetched
               always matches what is shown. */
            var allUsers = window.WCC_SCHEDULE_USERS || [];
            var shownUsers = allUsers;
            var everyoneEl = document.getElementById('showEveryone');
            if (!everyoneEl || !everyoneEl.checked) {
                var withShifts = new Set((json.data || []).map(function (s) { return String(s.user_id); }));
                shownUsers = allUsers.filter(function (u) { return withShifts.has(String(u.user_id)); });
            }
            var countEl = document.getElementById('schedShownCount');
            if (countEl) { countEl.textContent = t('schedule.people_shown', { shown: shownUsers.length, total: countEl.getAttribute('data-total') || allUsers.length }); }

            /* A month with no shifts said nothing: the grid simply stayed empty. Now it says so and where shifts are planned. */
            var note = document.getElementById('schedEmptyNote');
            if (note) {
                var noShifts = !(json.data || []).length && allUsers.length > 0;
                var monthName = (typeof wccFormatDate === 'function') ? wccFormatDate(new Date(parsed.y, parsed.m - 1, 1), { month: 'long', year: 'numeric' }) : monthEl.value;
                note.textContent = noShifts ? t('schedule.no_shifts_month', { month: monthName }) + ' ' + t('schedule.no_shifts_how') : '';
                note.hidden = !noShifts;
            }

            S.renderGrid({
                /* why the grid is empty: the filter above matched nobody, or nobody has a shift this month */
                emptyText: !allUsers.length ? (table.getAttribute('data-filtered') === '1' ? t('schedule.none_match_filter') : '')
                         : (!shownUsers.length ? t('schedule.none_with_shifts') + ' ' + t('schedule.tick_show_everyone') : ''),
                table: table,
                year: parsed.y,
                month: parsed.m,
                users: shownUsers,
                shifts: json.data || [],
                holidays: (json.settings && json.settings.plant_holidays) || [],
                holidayLabels: json.settings ? json.settings.plant_holiday_labels : {},
                showWeekends: json.settings ? json.settings.schedule_show_weekends : 1
            });
        } catch (e) {
            if (typeof showToast === 'function') showToast(t('schedule.error.network'), 'error');
        }
    }

    S.bindMonthNav(monthEl, loadGrid);
    var everyoneToggle = document.getElementById('showEveryone');
    if (everyoneToggle) { everyoneToggle.addEventListener('change', loadGrid); }
    /* after the deferred i18n scripts: a slow translation file left the grid's labels in English */
    document.addEventListener('DOMContentLoaded', function () { loadGrid(); });
})();
</script>
</body>
</html>
