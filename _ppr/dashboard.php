<?php
/**
 * Production Performance - the Live board: every open WorkBlock on the floor for a business date and shift, per
 * project, with output against plan, pace, scrap and downtime. ppr.view.
 *
 *   GET ?date=Y-m-d&shift=<id>&line=<id>      defaults: the shift running now and its business date
 *
 * The numbers come from ppr_analytics_dashboard() - the function api/ppr/analytics.php?view=dashboard answers
 * with - so the board and the API cannot disagree. The API's floor board is unscoped by design; this page shows a
 * person only the WorkBlocks of their own projects (ppr_project_ids), and everything to ppr.supervise.
 * Refreshes by the Refresh link, or every 60 s while the tab is visible (switchable, remembered per tab).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';

$pdo    = get_wcc_db_connection();
$actor  = ppr_current_user();
/* OP-61: the site's choice (PPR Settings) - 'floor' shows every open block to everyone; otherwise, and while the site has
   not chosen, a person's own projects (ppr.supervise sees all) */
require_once __DIR__ . '/../inc/ppr_data.php';
$scope  = ppr_live_scope($pdo) === 'floor' ? null : ppr_analytics_page_scope($actor);
$shifts = ppr_analytics_shifts($pdo);
$now    = ppr_analytics_current_shift($shifts);
$shiftById = [];
foreach ($shifts as $s) { $shiftById[(string)$s['id']] = $s; }

$date = ppr_analytics_valid_date(trim((string)($_GET['date'] ?? '')), $now['businessDate']);
if (!array_key_exists('shift', $_GET)) {
    $shiftId = $now['shiftId'];
} else {
    $shiftId = trim((string)($_GET['shift'] ?? ''));
    if (!isset($shiftById[$shiftId])) { $shiftId = ''; }      /* '' = every shift of the date */
}
$lines = ppr_analytics_lines($pdo, $actor);
$lineIds = array_map(static fn($l) => (string)$l['id'], $lines);
$lineId = trim((string)($_GET['line'] ?? ''));
if (!in_array($lineId, $lineIds, true)) { $lineId = ''; }

$board = ppr_analytics_dashboard($pdo, $date, $shiftId, $lineId, $scope);
$k = ppr_analytics_dashboard_kpis($pdo, $board);

/* one panel per project: most behind hours first, then most blocks, then name (as the studio board did) */
/** @var array<string, list<array<string,mixed>>> $byProject */
$byProject = [];
foreach ($board['logs'] as $log) {
    $byProject[(string)($log['projectId'] ?? '')][] = $log;
}
$groups = [];
foreach ($byProject as $pid => $logs) {
    $behind = 0;
    $good = 0.0;
    $uphS = 0.0;
    $uphN = 0;
    foreach ($logs as $log) {
        $good += (float)($log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'] ?? 0);
        if ($log['uph'] !== null) { $uphS += (float)$log['uph']; $uphN++; }
        foreach ($log['hours'] ?? [] as $hr) { if (($hr['band'] ?? '') === 'behind') { $behind++; } }
    }
    $groups[] = ['id' => (string)$pid, 'name' => (string)($logs[0]['projectName'] ?? ''), 'logs' => $logs,
                 'behind' => $behind, 'good' => $good, 'uphS' => $uphS, 'uphN' => $uphN];
}
usort($groups, static function (array $a, array $b): int {
    return [$b['behind'], count($b['logs']), $a['id'] === '' ? 1 : 0, $a['name']] <=> [$a['behind'], count($a['logs']), $b['id'] === '' ? 1 : 0, $b['name']];
});

$here = '/_ppr/dashboard.php?' . http_build_query(['date' => $date, 'shift' => $shiftId, 'line' => $lineId]);
$bandKey = static fn(string $b): string => in_array($b, ['behind', 'on', 'above'], true) ? $b : 'none';

$page_title = __('ppr.page.dashboard');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-reports.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$runningShift = $now['running'] && isset($shiftById[$now['shiftId']]) ? $shiftById[$now['shiftId']] : null;
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.dashboard') ?></h1>
            <p><?= __e('ppr.dashboard.intro') ?></p>
        </div>
        <div class="ppr-refresh">
            <a class="pill-btn pill-info" href="<?= $h($here) ?>">↻ <?= __e('ppr.dashboard.refresh') ?></a>
            <label><input type="checkbox" id="pprDashAuto" checked data-cn="<?= WCC_CN ?>" data-on-change="pprDashAuto(this.checked)"> <?= __e('ppr.dashboard.auto') ?></label>
            <span class="ppr-muted ppr-num" id="pprDashCountdown" aria-live="off"></span>
        </div>
    </header>

    <form method="GET" action="/_ppr/dashboard.php" class="pcm-toolbar ppr-toolbar" role="search">
        <label class="check"><?= __e('ppr.rpt.date') ?> <input type="date" name="date" value="<?= $h($date) ?>" required></label>
        <select name="shift" aria-label="<?= __e('ppr.rpt.shift') ?>">
            <option value=""><?= __e('ppr.rpt.all_shifts') ?></option>
            <?php foreach ($shifts as $s): ?><option value="<?= $h($s['id']) ?>"<?= (string)$s['id'] === $shiftId ? ' selected' : '' ?>><?= $h($s['name']) ?> (<?= $h(substr((string)$s['start_time'], 0, 5)) ?>–<?= $h(substr((string)$s['end_time'], 0, 5)) ?>)</option><?php endforeach; ?>
        </select>
        <select name="line" aria-label="<?= __e('ppr.rpt.line') ?>">
            <option value=""><?= __e('ppr.rpt.all_lines') ?></option>
            <?php foreach ($lines as $l): ?><option value="<?= $h($l['id']) ?>"<?= (string)$l['id'] === $lineId ? ' selected' : '' ?>><?= $h(trim(($l['code'] ? $l['code'] . ' · ' : '') . $l['name'])) ?></option><?php endforeach; ?>
        </select>
        <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
        <span class="grow"></span>
        <span class="ppr-muted"><?= $runningShift !== null
            ? __e('ppr.dashboard.running_now', ['shift' => (string)$runningShift['name'], 'from' => substr((string)$runningShift['start_time'], 0, 5), 'to' => substr((string)$runningShift['end_time'], 0, 5)])
            : __e('ppr.dashboard.none_running') ?></span>
    </form>

    <?php if ($scope !== null && !empty($actor['noProjects'])): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppr.rpt.no_projects') ?></div>
    <?php elseif ($scope !== null && is_array($actor['projectIds'] ?? null)): ?>
        <p class="ppr-hint"><?= __e('ppr.rpt.scoped_hint') ?></p>
    <?php endif; ?>

    <dl class="ppr-kpis" aria-label="<?= __e('ppr.dashboard.kpis') ?>">
        <div class="ppr-kpi" data-kpi="openCount" data-value="<?= (int)$k['openCount'] ?>">
            <dt><?= __e('ppr.dashboard.k_open') ?></dt>
            <dd><span class="ppr-kpi-v"><?= (int)$k['openCount'] ?></span><span class="ppr-kpi-s"><?= __e('ppr.dashboard.k_open_sub') ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['attainment'] !== null && $k['attainment'] < 1 ? '' : ($k['attainment'] !== null ? ' is-ok' : '') ?>" data-kpi="totalQty" data-value="<?= $h($k['totalQty']) ?>" data-expected="<?= $h($k['expectedQty']) ?>">
            <dt><?= __e('ppr.dashboard.k_output') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($k['totalQty'])) ?></span>
                <span class="ppr-kpi-s"><?= $k['expectedQty'] > 0
                    ? __e('ppr.dashboard.k_output_plan', ['plan' => ppr_analytics_num($k['expectedQty']), 'pct' => ppr_analytics_num((float)$k['attainment'] * 100)])
                    /* with nothing open there is nothing to measure against the plan - it is not that no plan exists (OP-39) */
                    : __e((int)$k['openCount'] === 0 ? 'ppr.dashboard.k_output_noblocks' : 'ppr.dashboard.k_output_noplan') ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['behindHours'] > 0 ? ' is-warn' : '' ?>" data-kpi="avgUph" data-value="<?= $k['avgUph'] === null ? '' : $h($k['avgUph']) ?>" data-behind="<?= (int)$k['behindHours'] ?>">
            <dt><?= __e('ppr.dashboard.k_pace') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($k['avgUph'], 1)) ?></span>
                <span class="ppr-kpi-s"><?= $h(__n('ppr.dashboard.k_below', (int)$k['behindHours'])) ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['scrapQty'] > 0 ? ' is-err' : '' ?>" data-kpi="scrapQty" data-value="<?= $h($k['scrapQty']) ?>">
            <dt><?= __e('ppr.dashboard.k_scrap') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($k['scrapQty'])) ?></span>
                <span class="ppr-kpi-s"><?= ($k['goodQty'] + $k['scrapQty']) > 0
                    ? __e('ppr.dashboard.k_scrap_rate', ['pct' => ppr_analytics_num($k['scrapQty'] / ($k['goodQty'] + $k['scrapQty']) * 100, 1)])
                    : '—' ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['downtimeSeconds'] > 0 ? ' is-warn' : '' ?>" data-kpi="downtimeSeconds" data-value="<?= (int)$k['downtimeSeconds'] ?>">
            <dt><?= __e('ppr.dashboard.k_downtime') ?></dt>
            <dd><span class="ppr-kpi-v"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($k['downtimeSeconds'] / 60)]) ?></span>
                <span class="ppr-kpi-s"><?= __e('ppr.dashboard.k_changeover', ['n' => ppr_analytics_num($k['changeoverSeconds'] / 60)]) ?></span></dd>
        </div>
    </dl>

    <?php if ($groups === []): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e('ppr.dashboard.empty') ?></p></section>
    <?php endif; ?>

    <?php foreach ($groups as $g): $gid = 'pprProj' . substr(md5((string)$g['id']), 0, 8); ?>
    <section class="pcm-panel" aria-labelledby="<?= $gid ?>" data-project="<?= $h($g['id']) ?>">
        <h2 id="<?= $gid ?>" class="ppr-board-head">
            <span><?= $h($g['name'] !== '' ? $g['name'] : ($g['id'] !== '' ? $g['id'] : __('ppr.rpt.no_project'))) ?></span>
            <span class="pcm-chip"><?= $h(__n('ppr.dashboard.n_open', count($g['logs']))) ?></span>
            <?php if ($g['behind'] > 0): ?><span class="pcm-chip is-warn"><?= $h(__n('ppr.dashboard.k_below', $g['behind'])) ?></span><?php endif; ?>
            <span class="pcm-chip is-info"><?= __e('ppr.dashboard.group_sum', ['good' => ppr_analytics_num($g['good']), 'uph' => $g['uphN'] ? ppr_analytics_num($g['uphS'] / $g['uphN'], 1) : '—']) ?></span>
        </h2>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table">
            <thead><tr>
                <th><?= __e('ppr.rpt.line') ?></th>
                <th><?= __e('ppr.rpt.products') ?></th>
                <th><?= __e('ppr.rpt.started') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.good') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.plan') ?></th>
                <th><?= __e('ppr.rpt.pace') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.scrap') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.downtime') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.oee') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($g['logs'] as $log): $band = $bandKey((string)($log['band'] ?? '')); ?>
                <tr data-log="<?= $h($log['id']) ?>">
                    <td data-label="<?= __e('ppr.rpt.line') ?>"><a href="/_ppr/workblock.php?<?= $h(http_build_query(['id' => $log['id'], 'back' => $here])) ?>"><strong><?= $h($log['lineName'] ?? $log['lineId']) ?></strong></a>
                        <span class="ppr-sub"><?= __e('ppr.rpt.opened_by', ['name' => (string)($log['openedByName'] ?? '—')]) ?></span></td>
                    <td data-label="<?= __e('ppr.rpt.products') ?>"><ul class="ppr-products">
                        <?php foreach (ppr_analytics_log_products($log) as $p): ?><li><?= $h($p['label']) ?> <span class="ppr-muted ppr-num">× <?= $h(ppr_analytics_num($p['qty'])) ?></span></li><?php endforeach; ?>
                    </ul></td>
                    <td data-label="<?= __e('ppr.rpt.started') ?>" class="ppr-num"><?= $h(wcc_date('H:i', (int)strtotime((string)$log['startAt']))) ?></td>
                    <td data-label="<?= __e('ppr.rpt.good') ?>" class="ppr-num"><?= $h(ppr_analytics_num($log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'])) ?></td>
                    <td data-label="<?= __e('ppr.rpt.plan') ?>" class="ppr-num"><?= $h(ppr_analytics_num($log['planQuantity'])) ?></td>
                    <td data-label="<?= __e('ppr.rpt.pace') ?>"><span class="ppr-band is-<?= $band ?>" title="<?= __e('ppr.rpt.band_help') ?>"><?= __e('ppr.rpt.band.' . $band) ?></span>
                        <span class="ppr-sub ppr-num"><?= __e('ppr.rpt.uph', ['n' => ppr_analytics_num($log['uph'], 1)]) ?></span></td>
                    <td data-label="<?= __e('ppr.rpt.scrap') ?>" class="ppr-num"><?= $h(ppr_analytics_num($log['scrapQuantity'] ?? 0)) ?></td>
                    <td data-label="<?= __e('ppr.rpt.downtime') ?>" class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num((int)($log['downtimeSeconds'] ?? 0) / 60)]) ?></td>
                    <td data-label="<?= __e('ppr.rpt.oee') ?>" class="ppr-num"><?= $log['oee'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num((float)$log['oee'] * 100)]) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
    <?php endforeach; ?>

    <p class="ppr-hint"><?= __e('ppr.dashboard.updated', ['time' => wcc_date('H:i:s', (int)strtotime((string)$board['serverNow']))]) ?> · <?= __e('ppr.rpt.band_help') ?></p>
</main>

<script nonce="<?= WCC_CN ?>">
/* the Live board's optional 60-second reload: counts down only while the tab is visible */
var pprDashLeft = 60, pprDashTimer = null;
function pprDashShow() {
    var el = document.getElementById('pprDashCountdown');
    if (el) { el.textContent = pprDashTimer ? t('ppr.dashboard.next_in', { n: pprDashLeft }) : ''; }
}
function pprDashTick() {
    if (document.hidden) { return; }
    pprDashLeft--;
    if (pprDashLeft <= 0) { clearInterval(pprDashTimer); location.reload(); return; }
    pprDashShow();
}
function pprDashAuto(on) {
    try { sessionStorage.setItem('ppr_dash_auto', on ? '1' : '0'); } catch (e) {}
    if (pprDashTimer) { clearInterval(pprDashTimer); pprDashTimer = null; }
    pprDashLeft = 60;
    if (on) { pprDashTimer = setInterval(pprDashTick, 1000); }
    pprDashShow();
}
document.addEventListener('DOMContentLoaded', function () {
    var on = true;
    try { on = sessionStorage.getItem('ppr_dash_auto') !== '0'; } catch (e) {}
    var box = document.getElementById('pprDashAuto');
    if (box) { box.checked = on; }
    pprDashAuto(on);
});
</script>
</body>
</html>
