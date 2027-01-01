<?php
/**
 * Process Parameters (PPCL) - the Coverage Board (rebuild of 2026-10-13; replaces the studio's Coverage tab, which
 * built the month in the browser from a copy of the records and checked ppcl.coverage.view only there - the
 * server now enforces it).
 *
 *   /_ppcl/coverage.php?project=<id>&month=YYYY-MM&rows=product|config&all=1
 *
 * One row per product (or configuration), one cell per day of the month: no check, all OK, 1 FAIL parameter,
 * 2+ FAIL parameters, not yet (future), missed must-check (the configuration's schedule said a check was due and
 * none was registered). A cell with records links to the register filtered to that name and day. How records
 * and the schedule are read: the header of inc/ppcl_insight.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.coverage.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppcl.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_insight.php';

$pdo     = get_wcc_db_connection();
$today   = date('Y-m-d');
$project = ppcl_ins_id($_GET['project'] ?? null);
$month   = ppcl_ins_month($_GET['month'] ?? null, $today);
$mode    = ($_GET['rows'] ?? '') === 'config' ? 'config' : 'product';
$showAll = !empty($_GET['all']);
$board   = ppcl_ins_coverage($pdo, $project, $month, $mode, $showAll, $today);
$hasSchedule = ppcl_ins_has_schedule($pdo);
if ($project !== '' && !isset($board['projects'][$project])) { $board['projects'][$project] = $project; }

/* the register is linked only for people who may open it */
$recordsHref = null;
foreach (ppcl_visible_pages() as $p) {
    if ($p['key'] === 'records' && $p['href'] === '/_ppcl/records.php') { $recordsHref = $p['href']; }
}

$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$url = static function (array $over) use ($project, $month, $mode, $showAll): string {
    $q = array_filter(array_merge(['project' => $project, 'month' => $month['ym'], 'rows' => $mode === 'config' ? 'config' : '', 'all' => $showAll ? '1' : ''], $over),
        static fn($v) => $v !== '' && $v !== null);
    return '/_ppcl/coverage.php' . ($q !== [] ? '?' . http_build_query($q) : '');
};
$monthLabel = wcc_date('F Y', $month['ts']);
$dayNames = static function (array $days): string {
    if (count($days) === 7) { return __('ppcl.coverage.sched_every_day'); }
    return implode(', ', array_map(static fn(int $n): string => wcc_date('D', (int)strtotime('2026-09-13 12:00:00 +' . ($n % 7) . ' days')), $days));
};
$schedText = static function (?array $s) use ($dayNames): string {
    if ($s === null) { return ''; }
    $days = $dayNames($s['days']);
    if ($s['mode'] === 'shift') { return __('ppcl.coverage.sched_shift', ['shifts' => implode(', ', $s['shifts']), 'days' => $days]); }
    if ($s['mode'] === 'hours') { return __('ppcl.coverage.sched_hours', ['h' => $s['hours'], 'days' => $days]); }
    return __('ppcl.coverage.sched_daily', ['days' => $days]);
};
$glyph = ['ok' => '✓', 'fail1' => '!', 'fail2' => '!!', 'none' => '–', 'missed' => '×', 'future' => ''];
$what = static function (array $c): string {
    $parts = [];
    switch ($c['state']) {
        case 'future': $parts[] = __('ppcl.coverage.st.future'); break;
        case 'none':   $parts[] = __('ppcl.coverage.st.none'); break;
        case 'missed': $parts[] = __('ppcl.coverage.st.missed'); break;
        case 'ok':     $parts[] = __n('ppcl.coverage.cell_ok', $c['n']); break;
        default:       $parts[] = __n('ppcl.coverage.cell_records', $c['n']) . ', ' . __n('ppcl.coverage.cell_fails', $c['fails']);
    }
    if ($c['missing'] !== []) { $parts[] = __('ppcl.coverage.cell_missing', ['list' => implode(', ', $c['missing'])]); }
    if ($c['short'] > 0) { $parts[] = __n('ppcl.coverage.cell_short', $c['short']); }
    return implode(' · ', $parts);
};
$st = $board['stats'];

$page_title = __('ppcl.page.coverage');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-insight.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide ppcl-ins">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.coverage') ?></h1>
        <p><?= __e('ppcl.coverage.intro') ?></p>
    </header>

    <form method="GET" action="/_ppcl/coverage.php" class="pcm-toolbar ppcl-ins-filters" data-ppcl-autosubmit="1">
        <label><?= __e('ppcl.coverage.f_project') ?>
            <select name="project" data-autosubmit="1">
                <option value=""><?= __e('ppcl.coverage.all_projects') ?></option>
                <?php foreach ($board['projects'] as $pid => $label): ?><option value="<?= $e($pid) ?>"<?= $project === (string)$pid ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
            </select></label>
        <label><?= __e('ppcl.coverage.f_month') ?>
            <input type="month" name="month" value="<?= $e($month['ym']) ?>" min="2000-01" max="2100-12" data-autosubmit="1"></label>
        <label><?= __e('ppcl.coverage.f_rows') ?>
            <select name="rows" data-autosubmit="1">
                <option value="product"<?= $mode === 'product' ? ' selected' : '' ?>><?= __e('ppcl.coverage.rows_product') ?></option>
                <option value="config"<?= $mode === 'config' ? ' selected' : '' ?>><?= __e('ppcl.coverage.rows_config') ?></option>
            </select></label>
        <label class="check"><input type="checkbox" name="all" value="1"<?= $showAll ? ' checked' : '' ?> data-autosubmit="1"> <?= __e('ppcl.coverage.show_all') ?></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.coverage.apply') ?></button>
    </form>

    <?php if (!$hasSchedule): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppcl.coverage.no_schedule_column') ?></div>
    <?php endif; ?>
    <?php if ($st['capped']): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppcl.coverage.capped', ['n' => number_format(PPCL_INS_MONTH_CAP)]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclCovTitle">
        <div class="ppcl-cov-head">
            <h2 id="ppclCovTitle"><?= __e('ppcl.coverage.h_month', ['month' => $monthLabel]) ?></h2>
            <nav class="ppcl-cov-months" aria-label="<?= __e('ppcl.coverage.f_month') ?>">
                <a class="pill-btn pill-sm" href="<?= $e($url(['month' => $month['prev']])) ?>" rel="prev"><span aria-hidden="true">‹</span> <?= __e('ppcl.coverage.prev_month') ?></a>
                <?php if ($month['ym'] !== substr($today, 0, 7)): ?><a class="pill-btn pill-sm" href="<?= $e($url(['month' => substr($today, 0, 7)])) ?>"><?= __e('ppcl.coverage.this_month') ?></a><?php endif; ?>
                <a class="pill-btn pill-sm" href="<?= $e($url(['month' => $month['next']])) ?>" rel="next"><?= __e('ppcl.coverage.next_month') ?> <span aria-hidden="true">›</span></a>
            </nav>
        </div>

        <ul class="ppcl-cov-stats" aria-label="<?= __e('ppcl.coverage.summary') ?>">
            <li><b class="pcm-num"><?= (int)$st['records'] ?></b> <?= $e(__n('ppcl.coverage.s_records', (int)$st['records'])) ?></li>
            <li><b class="pcm-num"><?= (int)$st['days_checked'] ?></b> <?= $e(__n('ppcl.coverage.s_days_checked', (int)$st['days_checked'])) ?></li>
            <li<?= $st['days_fail'] > 0 ? ' class="is-bad"' : '' ?>><b class="pcm-num"><?= (int)$st['days_fail'] ?></b> <?= $e(__n('ppcl.coverage.s_days_fail', (int)$st['days_fail'])) ?></li>
            <?php if ($hasSchedule): ?>
            <li<?= $st['missed'] > 0 ? ' class="is-bad"' : '' ?>><b class="pcm-num"><?= (int)$st['missed'] ?></b> <?= $e(__n('ppcl.coverage.s_missed', (int)$st['missed'])) ?></li>
            <?php if ($st['partial'] > 0): ?><li><b class="pcm-num"><?= (int)$st['partial'] ?></b> <?= $e(__n('ppcl.coverage.s_partial', (int)$st['partial'])) ?></li><?php endif; ?>
            <?php endif; ?>
            <?php if ($board['hidden'] > 0): ?><li><b class="pcm-num"><?= (int)$board['hidden'] ?></b> <?= $e(__n('ppcl.coverage.s_hidden', (int)$board['hidden'])) ?></li><?php endif; ?>
            <?php if ($st['unplaced'] > 0): ?><li><b class="pcm-num"><?= (int)$st['unplaced'] ?></b> <?= $e(__n('ppcl.coverage.s_unplaced', (int)$st['unplaced'])) ?></li><?php endif; ?>
        </ul>

        <?php if ($board['rows'] === []): ?>
            <p class="pcm-empty ppcl-cov-empty"><?= __e($board['hidden'] > 0 ? 'ppcl.coverage.empty_hidden' : 'ppcl.coverage.empty') ?></p>
        <?php else: ?>
        <div class="ppcl-cov-scroll" role="region" tabindex="0" aria-labelledby="ppclCovTitle">
            <table class="ppcl-cov" data-month="<?= $e($month['ym']) ?>" data-mode="<?= $e($mode) ?>">
                <caption class="sr-only"><?= __e('ppcl.coverage.caption', ['month' => $monthLabel]) ?></caption>
                <thead><tr>
                    <th scope="col" class="ppcl-cov-rowh"><?= __e($mode === 'config' ? 'ppcl.coverage.c_config' : 'ppcl.coverage.c_product') ?></th>
                    <?php foreach ($board['days'] as $d): $ts = (int)strtotime($d['day'] . ' 12:00:00'); ?>
                    <th scope="col" class="ppcl-cov-day<?= $d['weekend'] ? ' is-weekend' : '' ?><?= $d['today'] ? ' is-today' : '' ?>" abbr="<?= $e(wcc_date('D j M', $ts)) ?>">
                        <span class="pcm-num"><?= (int)$d['dom'] ?></span><small aria-hidden="true"><?= $e(mb_substr(wcc_date('D', $ts), 0, 2)) ?></small><?php if ($d['today']): ?><span class="sr-only"> <?= __e('ppcl.coverage.today') ?></span><?php endif; ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($board['rows'] as $row):
                    $rowName = $row['label'] . ($row['sub'] !== '' ? ' · ' . $row['sub'] : ''); ?>
                    <tr data-row="<?= $e($row['key']) ?>" data-kind="<?= $e($row['kind']) ?>"<?= $row['active'] ? '' : ' class="is-quiet"' ?>>
                        <th scope="row" class="ppcl-cov-rowh">
                            <strong><?= $e($row['label']) ?></strong>
                            <?php if ($row['sub'] !== ''): ?><small><?= $e($row['sub']) ?></small><?php endif; ?>
                            <?php if ($hasSchedule && $row['scheduled']): ?>
                                <span class="pcm-chip is-info ppcl-cov-must"<?= $row['schedule'] !== null ? ' title="' . $e($schedText($row['schedule'])) . '"' : '' ?>><?= __e('ppcl.coverage.must_check') ?></span>
                                <?php if ($row['schedule'] !== null): ?><span class="sr-only"><?= $e($schedText($row['schedule'])) ?></span><?php endif; ?>
                            <?php endif; ?>
                        </th>
                        <?php foreach ($row['cells'] as $i => $c):
                            $d = $board['days'][$i];
                            $tip = __('ppcl.coverage.cell_tip', ['row' => $rowName, 'date' => wcc_date('D j M Y', (int)strtotime($c['day'] . ' 12:00:00')), 'what' => $what($c)]);
                            $cls = 'ppcl-cov-cell is-' . $c['state'] . ($c['partial'] ? ' is-partial' : '');
                            $data = ' data-day="' . $e($c['day']) . '" data-state="' . $e($c['state']) . '" data-recs="' . (int)$c['n'] . '" data-fails="' . (int)$c['fails'] . '"' . ($c['partial'] ? ' data-partial="1"' : '');
                            $inner = '<span aria-hidden="true">' . $e($glyph[$c['state']]) . '</span>' . ($c['partial'] ? '<sup aria-hidden="true">*</sup>' : '');
                        ?><td class="ppcl-cov-td<?= $d['weekend'] ? ' is-weekend' : '' ?><?= $d['today'] ? ' is-today' : '' ?>"><?php if ($c['n'] > 0 && $recordsHref !== null):
                            $href = $recordsHref . '?' . http_build_query(['from' => $c['day'], 'to' => $c['day']] + ($row['kind'] === 'config' ? ['process' => $row['process']] : ['product' => $row['product']])); ?><a class="<?= $cls ?>" href="<?= $e($href) ?>"<?= $data ?> title="<?= $e($tip) ?>" aria-label="<?= $e($tip) ?>"><?= $inner ?></a><?php
                        else: ?><span class="<?= $cls ?>" role="img"<?= $data ?> title="<?= $e($tip) ?>" aria-label="<?= $e($tip) ?>"><?= $inner ?></span><?php endif; ?></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <ul class="ppcl-cov-legend" aria-label="<?= __e('ppcl.coverage.legend') ?>">
            <?php foreach (['ok', 'fail1', 'fail2', 'none', 'missed', 'future'] as $s):
                if ($s === 'missed' && !$hasSchedule) { continue; } ?>
                <li><span class="ppcl-cov-cell is-<?= $s ?>" aria-hidden="true"><span><?= $e($glyph[$s]) ?></span></span> <?= __e('ppcl.coverage.st.' . $s) ?></li>
            <?php endforeach; ?>
            <?php if ($hasSchedule): ?><li><span class="ppcl-cov-cell is-ok is-partial" aria-hidden="true"><span>✓</span><sup>*</sup></span> <?= __e('ppcl.coverage.st.partial') ?></li><?php endif; ?>
        </ul>
    </section>

    <details class="pcm-panel pcm-how">
        <summary><h2><?= __e('ppcl.coverage.how_title') ?></h2></summary>
        <ul class="pcm-rules">
            <li><?= __e('ppcl.coverage.how_day') ?></li>
            <li><?= __e('ppcl.coverage.how_fail') ?></li>
            <li><?= __e('ppcl.coverage.how_missed') ?></li>
            <li><?= __e('ppcl.coverage.how_rows') ?></li>
            <?php if ($recordsHref !== null): ?><li><?= __e('ppcl.coverage.how_link') ?></li><?php endif; ?>
        </ul>
    </details>
</main>
<script src="<?= wcc_asset('/js/ppcl-analytics.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
