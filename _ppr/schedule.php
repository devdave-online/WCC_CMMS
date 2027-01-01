<?php
/**
 * Production Performance - Scheduling: which lines run on each shift and what they should produce. ppr.planning.
 *
 *   GET ?month=Y-m                 the month calendar (default: this month, or the picked day's)
 *   GET ?date=Y-m-d&shift=<id>     that day's planner for one shift, under the calendar
 *       &ws=<workshop id>|none     workshop filter (calendar and planner)  &q=<text>  line search (planner)
 *   POST (JSON, same page)         { csrf, action: "save", date, shift, also: [shift ids], scope: "all" | lineId,
 *                                    lines: { lineId: { on, first, cuts, rows: [ { product, qty, hours } ] } } }
 *                                  -> { ok, error }; 422 when a rule refuses it, the notice is shown after the reload.
 *
 * The calendar's numbers are api/ppr/schedule.php?action=calendar's (ppr_schedule_calendar()); the planner reads the
 * day through ppr_schedule_day() and saves through ppr_schedule_page_save(), which checks more than the endpoint and
 * then calls the endpoint's own ppr_schedule_save() - the same rows, the same ppr_shift_plans rollup, the same audit.
 *
 * Why the save is JSON and not a form POST: a whole day is one product row per line and product with one input per
 * hour - 30 lines x 4 products x 11 inputs is past PHP's max_input_vars (1,000 here), and PHP drops the rest
 * WITHOUT an error. A "save all lines" would then have emptied the plans of the lines whose inputs were cut off.
 * A JSON body has no such limit. js/ppr-schedule.js only adds and removes product rows, fills the hour split and
 * sends the day; nothing is kept in the browser (no draft store): unsaved changes ask before the page is left, and a
 * refused save keeps every value on screen.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.planning');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_schedule.php';
require_once __DIR__ . '/../inc/ppr_page_message.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';

$pdo   = get_wcc_db_connection();
$actor = ppr_current_user();

/* ------------------------------------------------------------------ save (JSON) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $body = json_decode((string)file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    wcc_csrf_require_json(isset($body['csrf']) && is_string($body['csrf']) ? $body['csrf'] : null);
    if ($actor === null || !ppr_user_has_perm($actor, 'ppr.planning')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => __('ppr.schedule.err_denied')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $r = ($body['action'] ?? '') === 'save'
        ? ppr_schedule_page_save($pdo, $actor, $body)
        : ['ok' => false, 'error' => __('ppr.schedule.err_action')];
    if ($r['ok']) {
        $_SESSION['ppr_notice'] = ['ok', (string)($r['notice'] ?? '')];
    } else {
        http_response_code(422);
    }
    echo json_encode(['ok' => (bool)$r['ok'], 'error' => isset($r['error']) ? ppr_page_message((string)$r['error']) : null], JSON_UNESCAPED_UNICODE);
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
unset($_SESSION['ppr_notice']);

/* ------------------------------------------------------------------ what is asked for */
$today  = date('Y-m-d');
$date   = trim((string)($_GET['date'] ?? ''));
$date   = ppr_sch_real_date($date) ? $date : '';
$wsIn   = trim((string)($_GET['ws'] ?? ''));
$ws     = ($wsIn === 'none' || ($wsIn !== '' && ctype_digit($wsIn))) ? $wsIn : '';
$q      = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$monthIn = trim((string)($_GET['month'] ?? ''));
if ($date !== '') {
    $month = substr($date, 0, 7);
} elseif (preg_match('/^(\d{4})-(\d{2})$/', $monthIn, $mm) && (int)$mm[1] >= 2000 && (int)$mm[1] <= 2100 && (int)$mm[2] >= 1 && (int)$mm[2] <= 12) {
    $month = $monthIn;
} else {
    $month = substr($today, 0, 7);
}
[$year, $mon] = array_map('intval', explode('-', $month));

$shifts = ppr_schedule_shifts($pdo);
$shiftById = [];
foreach ($shifts as $s) { $shiftById[(string)$s['id']] = $s; }
$shiftId = trim((string)($_GET['shift'] ?? ''));
if (!isset($shiftById[$shiftId])) {
    $now = ppr_analytics_current_shift($shifts);
    $shiftId = ($now['running'] && $now['businessDate'] === $date && isset($shiftById[$now['shiftId']])) ? $now['shiftId'] : (string)($shifts[0]['id'] ?? '');
}

/** this page's URL with some parameters changed (null drops one) */
$url = static function (array $over = []) use ($month, $date, $shiftId, $ws, $q): string {
    $p = array_merge(['month' => $date === '' ? $month : null, 'date' => $date ?: null, 'shift' => $date !== '' ? $shiftId : null,
                      'ws' => $ws ?: null, 'q' => $q !== '' ? $q : null], $over);
    $p = array_filter($p, static fn($v) => $v !== null && $v !== '');
    return '/_ppr/schedule.php' . ($p ? '?' . http_build_query($p) : '');
};

/* ------------------------------------------------------------------ the calendar */
$cal = ppr_schedule_calendar($pdo, $actor, $year, $mon, $ws);
$days = [];
foreach ($cal['data']['days'] ?? [] as $d) { $days[(string)$d['date']] = $d; }
$workshops = ppr_schedule_workshops($pdo, $actor);
$prevMonth = date('Y-m', (int)strtotime($month . '-01 -1 month'));
$nextMonth = date('Y-m', (int)strtotime($month . '-01 +1 month'));
$stateIcon = ['planned' => '✓', 'partly' => '◐', 'none' => '○', 'past' => '◷'];
$outcomeOf = static function (string $status): string {
    return in_array($status, ['upcoming', 'hit', 'part_hit', 'mismatch', 'part_mismatch', 'mixed', 'unsked', 'retro', 'empty'], true) ? $status : 'empty';
};

/* ------------------------------------------------------------------ the day's planner */
$plannerLines = [];
$nH = 0;
$hourLabels = [];
$enabledBy = [];
$jsData = null;
$shift = $shiftById[$shiftId] ?? null;
if ($date !== '' && $shift !== null) {
    $nH = ppr_schedule_hour_count($shift);
    $hourLabels = ppr_schedule_hour_labels($shift);
    $lines = ppr_schedule_planner_lines($pdo, $actor, $ws, $q);
    $lineIds = array_map(static fn($l) => (string)$l['id'], $lines);

    $saved = [];
    $plannedOn = [];                       /* [lineId][shiftId] => true: a plan is saved for that line on that shift */
    foreach (ppr_schedule_day($pdo, $actor, $date, '')['data']['rows'] ?? [] as $r) {
        $plannedOn[(string)$r['lineId']][(string)$r['shiftId']] = true;
        if ((string)$r['shiftId'] === $shiftId) { $saved[(string)$r['lineId']][] = $r; }
    }
    $status = [];
    foreach (ppr_schedule_day_status($pdo, $actor, $date, '')['data']['lines'] ?? [] as $l) {
        $status[(string)$l['id']] = $l['shifts'];
    }
    $enabledBy = [];
    foreach ($shifts as $s) {
        $enabledBy[(string)$s['id']] = array_fill_keys(ppr_shift_enabled_line_ids($pdo, $date, (string)$s['id']), true);
    }
    $produced = [];
    if ($lineIds) {
        $ps = $pdo->prepare('SELECT DISTINCT line_id FROM ppr_production_logs WHERE voided = 0 AND business_date = ? AND shift_id = ? AND line_id IN ('
                            . implode(',', array_fill(0, count($lineIds), '?')) . ')');
        $ps->execute(array_merge([$date, $shiftId], $lineIds));
        $produced = array_fill_keys(array_map('strval', $ps->fetchAll(PDO::FETCH_COLUMN)), true);
    }
    $allProducts = ppr_schedule_products($pdo);
    $lowUph = [];
    foreach ($allProducts as $p) { $lowUph[(string)$p['id']] = ppr_schedule_low_uph($p); }

    foreach ($lines as $i => $l) {
        $lid = (string)$l['id'];
        $rows = $saved[$lid] ?? [];
        $nPn = count($rows);
        $cuts = ($nPn > 1 && count($rows[0]['mixCuts']) === $nPn - 1) ? $rows[0]['mixCuts'] : ppr_schedule_default_cuts($nPn, $nH);
        foreach ($rows as $k => $r) {
            $hq = $r['hourQty'];
            $rows[$k]['hoursShown'] = count($hq) === $nH ? $hq : ppr_schedule_autofill($cuts, $nPn, $nH, $k, (float)$r['expectedQty']);
            $rows[$k]['hoursRefilled'] = count($hq) !== $nH && $hq !== [];
        }
        /* OP-13 (David 2026-10-14): a line runs on a shift when it is switched on OR has a plan or closed output there -
           the calendar's rule (ppr_sched_window_plan_actuals, through the day status). A line switched off with a plan
           still runs, so the planner says so instead of showing it off while the calendar counts it. */
        $isOn = isset($enabledBy[$shiftId][$lid]);
        $plannerLines[] = [
            'line' => $l,
            'idx' => $i,
            'on' => $isOn,
            'runs' => $isOn || $rows !== [] || !empty($status[$lid][$shiftId]['on']),
            'offPlanned' => !$isOn && $rows !== [],
            'produced' => isset($produced[$lid]),
            'rows' => $rows,
            'cuts' => $cuts,
            'products' => ppr_schedule_products_for_line($allProducts, $l, $actor, array_map(static fn($r) => (string)$r['productId'], $rows)),
            'status' => $status[$lid] ?? [],
        ];
    }
    $jsData = [
        'url' => '/_ppr/schedule.php',
        'date' => $date,
        'shift' => $shiftId,
        'nH' => $nH,
        'start' => ppr_time_to_sec((string)$shift['start_time']),
        'hours' => ppr_schedule_shift_hours($shift),
        'uph' => $lowUph,
    ];
}
/* the summary counts RUNNING lines, as the calendar does (OP-13): switched on, or planned, or with closed output */
$onCount = count(array_filter($plannerLines, static fn($p) => $p['runs']));
$plannedCount = count(array_filter($plannerLines, static fn($p) => $p['rows'] !== []));
$onUnplanned = count(array_filter($plannerLines, static fn($p) => $p['runs'] && $p['rows'] === []));
$offPlanned = count(array_filter($plannerLines, static fn($p) => $p['offPlanned']));

$page_title = __('ppr.page.schedule');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-schedule.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$num = static fn($v): string => rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
$shiftTimes = static fn(array $s): string => substr((string)$s['start_time'], 0, 5) . '–' . substr((string)$s['end_time'], 0, 5);
$lineName = static fn(array $l): string => trim(((string)$l['code'] !== '' ? $l['code'] . ' · ' : '') . $l['name']);
?>
<main class="dashboard-container pcm-wrap pcm-wide ppr-sch">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.schedule') ?></h1>
            <p><?= __e('ppr.schedule.intro') ?></p>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= ($notice[0] ?? '') === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h($notice[1] ?? '') ?></div>
    <?php endif; ?>
    <?php if ($actor !== null && !empty($actor['noProjects'])): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppr.schedule.no_projects') ?></div>
    <?php endif; ?>

    <?php if ($workshops !== [] && (count($workshops) > 1 || $ws !== '')): ?>
    <nav class="ppr-sch-chips" aria-label="<?= __e('ppr.schedule.workshop') ?>">
        <span class="ppr-sch-chips-label"><?= __e('ppr.schedule.workshop') ?></span>
        <a class="ppr-sch-chip<?= $ws === '' ? ' is-on' : '' ?>" href="<?= $h($url(['ws' => null])) ?>"<?= $ws === '' ? ' aria-current="true"' : '' ?>><?= __e('ppr.schedule.all_workshops') ?></a>
        <?php foreach ($workshops as $wid => $wname): $wid = (string)$wid; ?>
            <a class="ppr-sch-chip<?= $ws === $wid ? ' is-on' : '' ?>" href="<?= $h($url(['ws' => $wid])) ?>"<?= $ws === $wid ? ' aria-current="true"' : '' ?>
               data-ws="<?= $h($wid) ?>"><?= $wid === 'none' ? __e('ppr.schedule.no_workshop') : ($wname !== '' ? $h($wname) : __e('ppr.schedule.workshop_n', ['n' => $wid])) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <section class="pcm-panel ppr-cal-panel" aria-labelledby="pprCalTitle">
        <div class="ppr-cal-nav">
            <a class="pill-btn pill-sm" href="<?= $h($url(['month' => $prevMonth, 'date' => null, 'shift' => null])) ?>" aria-label="<?= __e('ppr.schedule.prev_month') ?>">‹</a>
            <h2 id="pprCalTitle"><?= $h(wcc_date('F Y', (int)strtotime($month . '-01'))) ?></h2>
            <a class="pill-btn pill-sm" href="<?= $h($url(['month' => $nextMonth, 'date' => null, 'shift' => null])) ?>" aria-label="<?= __e('ppr.schedule.next_month') ?>">›</a>
            <?php if ($month !== substr($today, 0, 7)): ?>
                <a class="pill-btn pill-sm" href="<?= $h($url(['month' => substr($today, 0, 7), 'date' => null, 'shift' => null])) ?>"><?= __e('ppr.schedule.this_month') ?></a>
            <?php endif; ?>
        </div>
        <?php if (!$cal['ok']): ?>
            <p class="pcm-empty"><?= __e('ppr.schedule.cal_unavailable') ?></p>
        <?php else: ?>
        <table class="ppr-cal" data-month="<?= $h($month) ?>" data-lines="<?= (int)$cal['data']['lineCount'] ?>">
            <thead><tr>
                <?php for ($wd = 0; $wd < 7; $wd++): $ts = (int)strtotime('2024-01-01 +' . $wd . ' days'); ?>
                    <th scope="col"><abbr title="<?= $h(wcc_date('l', $ts)) ?>"><?= $h(wcc_date('D', $ts)) ?></abbr></th>
                <?php endfor; ?>
            </tr></thead>
            <tbody>
            <?php
            $first = (int)strtotime($month . '-01');
            $pad = (int)date('N', $first) - 1;
            $last = (int)date('t', $first);
            $cells = array_merge(array_fill(0, $pad, null), range(1, $last));
            while (count($cells) % 7 !== 0) { $cells[] = null; }
            foreach (array_chunk($cells, 7) as $week): ?>
                <tr>
                <?php foreach ($week as $dn):
                    if ($dn === null): ?><td class="ppr-cal-pad"></td><?php continue; endif;
                    $d = sprintf('%s-%02d', $month, $dn);
                    $day = $days[$d] ?? ['date' => $d, 'lineFilled' => 0, 'lineCount' => 0, 'status' => 'empty'];
                    $state = ppr_schedule_day_state($day, $today);
                    $outcome = $outcomeOf((string)$day['status']);
                    $showOutcome = $d <= $today && !in_array($outcome, ['empty'], true);
                    /* no line switched on, planned or with output: say so rather than "0/0 lines" */
                    $count = (int)$day['lineCount'] === 0 ? __('ppr.schedule.no_lines_running')
                           : __('ppr.schedule.n_of_lines', ['n' => (int)$day['lineFilled'], 'of' => (int)$day['lineCount']]);
                    $label = __('ppr.schedule.state.' . $state) . ' · ' . $count
                           . ($showOutcome ? ' · ' . __('ppr.schedule.outcome.' . $outcome) : '');
                    $cls = 'ppr-cal-day is-' . $state . ($d === $today ? ' is-today' : '') . ($d === $date ? ' is-selected' : ''); ?>
                    <td>
                        <a class="<?= $cls ?>" href="<?= $h($url(['date' => $d, 'month' => null, 'shift' => $d === $date ? $shiftId : null])) ?>"
                           data-date="<?= $h($d) ?>" data-state="<?= $state ?>" data-status="<?= $h($day['status']) ?>"
                           data-filled="<?= (int)$day['lineFilled'] ?>" data-lines="<?= (int)$day['lineCount'] ?>"
                           aria-label="<?= $h(wcc_date('l j F Y', (int)strtotime($d)) . ': ' . $label) ?>"<?= $d === $date ? ' aria-current="date"' : '' ?>>
                            <span class="ppr-cal-num"><?= (int)$dn ?></span>
                            <span class="ppr-cal-state"><span class="ppr-cal-ico" aria-hidden="true"><?= $stateIcon[$state] ?></span><span class="ppr-cal-word"><?= __e('ppr.schedule.state.' . $state) ?></span></span>
                            <span class="ppr-cal-count"><?= $h($count) ?></span>
                            <?php if ($showOutcome): ?><span class="ppr-cal-outcome"><?= __e('ppr.schedule.outcome.' . $outcome) ?></span><?php endif; ?>
                        </a>
                    </td>
                <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <ul class="ppr-cal-legend" aria-label="<?= __e('ppr.schedule.legend') ?>">
            <?php foreach (['planned', 'partly', 'none', 'past'] as $st): ?>
                <li class="is-<?= $st ?>"><span class="ppr-cal-ico" aria-hidden="true"><?= $stateIcon[$st] ?></span>
                    <strong><?= __e('ppr.schedule.state.' . $st) ?></strong> <span><?= __e('ppr.schedule.state_help.' . $st) ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <?php if ($date === ''): ?>
        <p class="ppr-sch-hint"><?= __e('ppr.schedule.pick_day') ?></p>
    <?php elseif ($shift === null): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e('ppr.schedule.no_shifts') ?></p></section>
    <?php else: ?>
    <section class="pcm-panel ppr-sch-day" id="pprSchDay" aria-labelledby="pprSchDayTitle" data-date="<?= $h($date) ?>" data-shift="<?= $h($shiftId) ?>">
        <div class="ppr-sch-dayhead">
            <h2 id="pprSchDayTitle"><?= __e('ppr.schedule.planner_for', ['date' => wcc_date('l j F Y', (int)strtotime($date))]) ?></h2>
            <a class="pill-btn pill-sm" href="<?= $h($url(['date' => null, 'shift' => null, 'month' => $month, 'q' => null])) ?>"><?= __e('ppr.schedule.close_day') ?></a>
        </div>
        <nav class="ppr-sch-chips" aria-label="<?= __e('ppr.schedule.shift') ?>">
            <span class="ppr-sch-chips-label"><?= __e('ppr.schedule.shift') ?></span>
            <?php foreach ($shifts as $s): $sid = (string)$s['id']; ?>
                <a class="ppr-sch-chip<?= $sid === $shiftId ? ' is-on' : '' ?>" href="<?= $h($url(['shift' => $sid])) ?>" data-shift="<?= $h($sid) ?>"<?= $sid === $shiftId ? ' aria-current="page"' : '' ?>>
                    <?= $h($s['name']) ?> <span class="ppr-sub"><?= $h($shiftTimes($s)) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <form method="GET" action="/_ppr/schedule.php" class="pcm-toolbar ppr-sch-search" role="search">
            <input type="hidden" name="date" value="<?= $h($date) ?>">
            <input type="hidden" name="shift" value="<?= $h($shiftId) ?>">
            <?php if ($ws !== ''): ?><input type="hidden" name="ws" value="<?= $h($ws) ?>"><?php endif; ?>
            <input type="search" name="q" value="<?= $h($q) ?>" maxlength="80" placeholder="<?= __e('ppr.schedule.search_lines') ?>" aria-label="<?= __e('ppr.schedule.search_lines') ?>">
            <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
            <?php if ($q !== ''): ?><a class="pill-btn" href="<?= $h($url(['q' => null])) ?>"><?= __e('common.clear') ?></a><?php endif; ?>
            <span class="grow"></span>
            <span class="ppr-sub" data-sch-summary data-on="<?= $onCount ?>" data-planned="<?= $plannedCount ?>" data-lines="<?= count($plannerLines) ?>" data-offplanned="<?= $offPlanned ?>">
                <?= __e('ppr.schedule.day_summary', ['on' => $onCount, 'n' => count($plannerLines), 'p' => $plannedCount]) ?></span>
        </form>
        <?php if ($date < $today): ?><p class="pcm-notice is-err ppr-sch-past" role="note"><?= __e('ppr.schedule.past_day') ?></p><?php endif; ?>
        <?php if ($onUnplanned > 0): ?><p class="ppr-sch-hint" data-sch-gaps="<?= $onUnplanned ?>"><?= $h(__n('ppr.schedule.on_without_plan', $onUnplanned)) ?></p><?php endif; ?>
        <?php if ($offPlanned > 0): ?><p class="pcm-notice is-err" role="note" data-sch-offplanned-n="<?= $offPlanned ?>"><?= $h(__n('ppr.schedule.off_planned_n', $offPlanned)) ?></p><?php endif; ?>
        <noscript><p class="pcm-notice is-err"><?= __e('ppr.schedule.needs_js') ?></p></noscript>
    </section>

    <div id="pprSchPlanner" class="ppr-sch-planner">
    <?php if ($plannerLines === []): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e($q !== '' || $ws !== '' ? 'ppr.schedule.no_lines_filter' : 'ppr.schedule.no_lines') ?></p></section>
    <?php endif; ?>
    <?php foreach ($plannerLines as $pl):
        $l = $pl['line']; $lid = (string)$l['id']; $radio = 'pprFirst' . $pl['idx']; $nPn = count($pl['rows']);
        $rowHtml = static function (?array $r, int $k, bool $isFirst) use ($pl, $nH, $hourLabels, $radio, $h, $num, $lid): string {
            ob_start(); ?>
            <tr data-sch-row<?= $r !== null ? ' data-plan-row="' . $h($lid . '|' . $r['productId']) . '" data-expected="' . $h($num($r['expectedQty'])) . '" data-hours="' . $h(implode(',', array_map($num, $r['hoursShown']))) . '"' : '' ?>>
                <td class="ppr-sch-prod">
                    <select data-sch-product aria-label="<?= __e('ppr.schedule.product') ?>">
                        <option value=""><?= __e('ppr.schedule.choose_product') ?></option>
                        <?php $group = null; foreach ($pl['products'] as $p):
                            $pg = (string)($p['project_name'] ?? '');
                            if ($pg !== $group): if ($group !== null): ?></optgroup><?php endif; $group = $pg; ?><optgroup label="<?= $h($pg !== '' ? $pg : __('ppr.schedule.no_project')) ?>"><?php endif; ?>
                            <option value="<?= $h($p['id']) ?>"<?= $r !== null && (string)$r['productId'] === (string)$p['id'] ? ' selected' : '' ?>><?= $h(ppr_schedule_product_label($p)) ?></option>
                        <?php endforeach; if ($group !== null): ?></optgroup><?php endif; ?>
                    </select>
                </td>
                <td class="ppr-sch-qty"><input type="number" min="0" step="any" inputmode="decimal" data-sch-qty value="<?= $r !== null ? $h($num($r['expectedQty'])) : '' ?>" aria-label="<?= __e('ppr.schedule.expected') ?>"></td>
                <?php for ($hh = 0; $hh < $nH; $hh++): ?>
                    <td class="ppr-sch-hour"><input type="number" min="0" step="any" inputmode="decimal" data-sch-hour="<?= $hh ?>"
                        value="<?= $r !== null ? $h($num($r['hoursShown'][$hh] ?? 0)) : '' ?>" aria-label="<?= __e('ppr.schedule.hour_qty', ['hour' => $hourLabels[$hh]]) ?>"></td>
                <?php endfor; ?>
                <td class="ppr-sch-first"><input type="radio" name="<?= $radio ?>" data-sch-first<?= $isFirst ? ' checked' : '' ?> aria-label="<?= __e('ppr.schedule.first') ?>"></td>
                <td class="ppr-sch-del"><button type="button" class="pill-btn pill-sm" data-sch-remove aria-label="<?= __e('ppr.schedule.remove') ?>">×</button></td>
            </tr>
            <?php return (string)ob_get_clean();
        }; ?>
        <section class="pcm-panel ppr-sch-line<?= $pl['on'] ? '' : ' is-off' ?>" data-line="<?= $h($lid) ?>" data-on="<?= $pl['on'] ? '1' : '0' ?>" aria-labelledby="pprLine<?= $pl['idx'] ?>">
            <div class="ppr-sch-line-head">
                <div class="ppr-sch-line-name">
                    <h3 id="pprLine<?= $pl['idx'] ?>"><?= $h($lineName($l)) ?></h3>
                    <span class="ppr-sub"><?= $h(implode(' · ', array_filter([(string)$l['workshop_name'], (string)$l['project_name'] !== '' ? __('ppr.schedule.allocated', ['project' => $l['project_name']]) : '']))) ?></span>
                    <?php if ($pl['offPlanned']): ?><span class="pcm-chip is-warn" data-sch-offplanned><span aria-hidden="true">⚠</span> <?= __e('ppr.schedule.off_planned') ?></span><?php endif; ?>
                </div>
                <ul class="ppr-sch-states" aria-label="<?= __e('ppr.schedule.per_shift') ?>">
                    <?php foreach ($shifts as $s): $sid = (string)$s['id']; $ev = $pl['status'][$sid] ?? ['status' => 'empty', 'expected' => 0, 'good' => 0, 'on' => false];
                        /* the chip says what the calendar counts (OP-13): a line switched off that has a plan there still runs,
                           and the chip warns instead of showing it simply "Off" */
                        $isOn = isset($enabledBy[$sid][$lid]); $runs = $isOn || !empty($ev['on']) || isset($plannedOn[$lid][$sid]);
                        $chipOffPlanned = !$isOn && isset($plannedOn[$lid][$sid]); $oc = $outcomeOf((string)$ev['status']); ?>
                        <li class="ppr-sch-st is-<?= $runs ? $oc : 'off' ?><?= $sid === $shiftId ? ' is-current' : '' ?>" data-shift="<?= $h($sid) ?>" data-status="<?= $h($ev['status']) ?>" data-on="<?= $isOn ? '1' : '0' ?>" data-runs="<?= $runs ? '1' : '0' ?>"<?= $chipOffPlanned ? ' data-offplanned="1"' : '' ?>>
                            <strong><?= $h((string)($s['code'] ?? '') !== '' ? $s['code'] : $s['name']) ?></strong>
                            <?php if ($chipOffPlanned): ?><span aria-hidden="true">⚠</span> <?= __e('ppr.schedule.off_planned') ?> · <?php elseif (!$isOn): ?><?= __e('ppr.schedule.off') ?> · <?php endif; ?><?= __e('ppr.schedule.outcome.' . $oc) ?>
                            <?php if ((float)$ev['expected'] > 0 || (float)$ev['good'] > 0): ?><span class="ppr-num"><?= $h($num($ev['good'])) ?>/<?= $h($num($ev['expected'])) ?></span><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <label class="ppr-sch-onoff"><input type="checkbox" data-sch-on<?= $pl['on'] ? ' checked' : '' ?>> <?= __e('ppr.schedule.runs_this_shift') ?></label>
            </div>
            <?php if ($pl['offPlanned']): ?><p class="ppr-sch-hint" data-sch-offplanned-hint><?= __e('ppr.schedule.off_planned_hint') ?></p><?php endif; ?>
            <?php if ($pl['produced']): ?><p class="ppr-sch-hint"><?= __e('ppr.schedule.has_production') ?></p><?php endif; ?>
            <?php foreach ($pl['rows'] as $r) { if ($r['hoursRefilled']) { ?><p class="ppr-sch-hint"><?= __e('ppr.schedule.hours_refilled') ?></p><?php break; } } ?>
            <div class="pcm-table-wrap">
            <table class="data-table ppr-sch-mix">
                <thead><tr>
                    <th scope="col"><?= __e('ppr.schedule.product') ?></th>
                    <th scope="col" class="ppr-num"><?= __e('ppr.schedule.expected') ?></th>
                    <?php foreach ($hourLabels as $hl): ?><th scope="col" class="ppr-sch-hourh"><?= $h($hl) ?></th><?php endforeach; ?>
                    <th scope="col"><abbr title="<?= __e('ppr.schedule.first_help') ?>"><?= __e('ppr.schedule.first_short') ?></abbr></th>
                    <th scope="col"><span class="sr-only"><?= __e('ppr.schedule.remove') ?></span></th>
                </tr></thead>
                <tbody data-sch-rows>
                <?php if ($pl['rows'] === []) { echo $rowHtml(null, 0, true); }
                      foreach ($pl['rows'] as $k => $r) { echo $rowHtml($r, $k, $k === 0); } ?>
                </tbody>
                <tfoot><tr>
                    <th scope="row"><?= __e('ppr.schedule.hour_total') ?></th>
                    <td class="ppr-num" data-sch-total><?= $h($num(array_sum(array_map(static fn($r) => (float)$r['expectedQty'], $pl['rows'])))) ?></td>
                    <?php for ($hh = 0; $hh < $nH; $hh++): ?>
                        <td class="ppr-num" data-sch-htotal="<?= $hh ?>"><?= $h($num(array_sum(array_map(static fn($r) => (float)($r['hoursShown'][$hh] ?? 0), $pl['rows'])))) ?></td>
                    <?php endfor; ?>
                    <td></td><td></td>
                </tr></tfoot>
            </table>
            </div>
            <template data-sch-template><?= $rowHtml(null, 0, false) ?></template>
            <div class="ppr-sch-cuts" data-sch-cuts>
                <?php foreach ($pl['cuts'] as $ci => $c): ?>
                    <label class="ppr-sch-cut"><?= __e('ppr.schedule.changeover', ['n' => $ci + 1]) ?>
                        <input type="number" min="0" max="<?= $nH ?>" step="0.05" data-sch-cut="<?= $ci ?>" value="<?= $h($num($c)) ?>" aria-label="<?= __e('ppr.schedule.changeover_hours', ['n' => $ci + 1]) ?>">
                        <output data-sch-clock><?= $h(ppr_schedule_clock($shift, (float)$c)) ?></output></label>
                <?php endforeach; ?>
            </div>
            <div class="pcm-toolbar ppr-sch-line-tools">
                <button type="button" class="pill-btn pill-sm" data-sch-add>+ <?= __e('ppr.schedule.add_product') ?></button>
                <button type="button" class="pill-btn pill-sm" data-sch-fill><?= __e('ppr.schedule.fill_hours') ?></button>
                <span class="grow"></span>
                <span class="ppr-sch-dirty" data-sch-dirty hidden><?= __e('ppr.schedule.unsaved') ?></span>
                <button type="button" class="pill-btn pill-sm pill-success" data-sch-save="<?= $h($lid) ?>"><?= __e('ppr.schedule.save_line') ?></button>
            </div>
        </section>
    <?php endforeach; ?>
    </div>

    <?php if ($plannerLines !== []): ?>
    <section class="ppr-sch-savebar" aria-label="<?= __e('ppr.schedule.save_bar') ?>">
        <fieldset class="ppr-sch-also">
            <legend><?= __e('ppr.schedule.save_for') ?></legend>
            <?php foreach ($shifts as $s): $sid = (string)$s['id']; $same = ppr_schedule_hour_count($s) === $nH; ?>
                <label<?= $same ? '' : ' title="' . __e('ppr.schedule.other_length', ['n' => ppr_schedule_hour_count($s)]) . '"' ?>>
                    <input type="checkbox" data-sch-also value="<?= $h($sid) ?>"<?= $sid === $shiftId ? ' checked disabled' : ($same ? '' : ' disabled') ?>>
                    <?= $h($s['name']) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="ppr-sch-savebar-actions">
            <button type="button" class="pill-btn" data-sch-all="1"><?= __e('ppr.schedule.all_on') ?></button>
            <button type="button" class="pill-btn" data-sch-all="0"><?= __e('ppr.schedule.all_off') ?></button>
            <button type="button" class="pill-btn pill-success" data-sch-save="all"><?= __e('ppr.schedule.save_all') ?></button>
        </div>
        <div class="pcm-notice is-err ppr-sch-error" id="pprSchError" role="alert" hidden></div>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <details class="pcm-panel pcm-how">
        <summary><h2><?= __e('ppr.schedule.how_title') ?></h2></summary>
        <ul class="pcm-rules">
            <?php foreach (['how_calendar', 'how_lines', 'how_onoff', 'how_mix', 'how_hours', 'how_first', 'how_shifts', 'how_outcome'] as $k): ?>
                <li><?= __e('ppr.schedule.' . $k) ?></li>
            <?php endforeach; ?>
        </ul>
        <dl class="ppr-sch-outcomes">
            <?php foreach (['upcoming', 'hit', 'part_hit', 'mismatch', 'part_mismatch', 'mixed', 'unsked', 'retro', 'empty'] as $oc): ?>
                <dt class="ppr-sch-st is-<?= $oc ?>"><?= __e('ppr.schedule.outcome.' . $oc) ?></dt>
                <dd><?= __e('ppr.schedule.outcome_help.' . $oc) ?></dd>
            <?php endforeach; ?>
        </dl>
    </details>
</main>
<?php if ($jsData !== null): ?>
<script type="application/json" id="pprSchData" nonce="<?= WCC_CN ?>"><?= json_encode($jsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= wcc_asset('/js/ppr-schedule.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
<?php endif; ?>
</body>
</html>
