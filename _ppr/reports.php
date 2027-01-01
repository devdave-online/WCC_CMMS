<?php
/**
 * Production Performance - Reports: plan against actual, the floor analytics (14-day trend, downtime Pareto, this
 * day against a week earlier, shift handoff) and the shift report builder (HTML report into the archive, CSV, Excel).
 * ppr.reports.
 *
 *   GET  ?date=Y-m-d&shift=<id>&line=<id>&exc=1&pw=<w0..w3|m0..m5>
 *   POST action=generate|csv|xlsx  date shift line exc  sel[]=log:<id>|exc:<id>  by_project=1   (PRG; downloads
 *        answer the file directly)
 *
 * The numbers are the API's: ppr_analytics_* (api/ppr/analytics.php) and ppr_reports_* (api/ppr/reports.php).
 * The selection is checked on the server against the WorkBlocks this person may see (project scope, ppr.supervise
 * sees all) - the generator itself does not scope, so a hand-built POST naming another project's block is refused
 * here. The HTML report document stays English (see inc/ppr_reports.php).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.reports');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';
require_once __DIR__ . '/../inc/ppr_reports.php';

$pdo    = get_wcc_db_connection();
$actor  = ppr_current_user();
$scope  = ppr_analytics_page_scope($actor);
$shifts = ppr_analytics_shifts($pdo);
$now    = ppr_analytics_current_shift($shifts);
$shiftById = [];
foreach ($shifts as $s) { $shiftById[(string)$s['id']] = $s; }
$lines = ppr_analytics_lines($pdo, $actor);
$lineIds = array_map(static fn($l) => (string)$l['id'], $lines);

/** the filter, from GET or from the POSTed hidden fields - always validated */
$filter = static function (array $src) use ($now, $shiftById, $lineIds): array {
    $date = ppr_analytics_valid_date(trim((string)($src['date'] ?? '')), $now['businessDate']);
    $shift = trim((string)($src['shift'] ?? ''));
    if (!isset($shiftById[$shift])) { $shift = isset($shiftById[$now['shiftId']]) ? $now['shiftId'] : (string)(array_key_first($shiftById) ?? ''); }
    $line = trim((string)($src['line'] ?? ''));
    if (!in_array($line, $lineIds, true)) { $line = ''; }
    return ['date' => $date, 'shift' => $shift, 'line' => $line, 'exc' => !empty($src['exc'])];
};
$selfUrl = static function (array $f, array $extra = []): string {
    return '/_ppr/reports.php?' . http_build_query(array_merge(['date' => $f['date'], 'shift' => $f['shift'], 'line' => $f['line']], $f['exc'] ? ['exc' => 1] : [], $extra));
};

/* ------------------------------------------------------------------ writes: build a report / export */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $f = $filter($_POST);
    $action = (string)($_POST['action'] ?? '');
    $back = $selfUrl($f);
    $fail = static function (string $msg) use ($back): never {
        $_SESSION['ppr_notice'] = ['err', $msg];
        header('Location: ' . $back . '#pprBuild');
        exit;
    };
    if ($f['shift'] === '' || !in_array($action, ['generate', 'csv', 'xlsx'], true)) {
        $fail(__('ppr.reports.err_request'));
    }
    $visible = [];
    foreach (ppr_reports_workblocks($pdo, $f['date'], $f['shift'], $f['line'], $scope, $f['exc']) as $wb) {
        $visible[(string)$wb['id']] = $wb;
    }
    $logIds = [];
    $excIds = [];
    $open = 0;
    $sel = is_array($_POST['sel'] ?? null) ? $_POST['sel'] : [];
    foreach ($sel as $raw) {
        $raw = (string)$raw;
        $key = str_starts_with($raw, 'log:') ? substr($raw, 4) : $raw;          /* exc:<id> is the list's own id */
        if (!isset($visible[$key])) {
            $fail(__('ppr.reports.err_outside'));
        }
        $wb = $visible[$key];
        if (!empty($wb['isException'])) { $excIds[] = (string)$wb['exceptionId']; }
        else { $logIds[] = (string)$wb['id']; if ($wb['status'] !== 'closed') { $open++; } }
    }
    if ($logIds === [] && $excIds === []) {
        $fail(__('ppr.reports.err_nothing'));
    }
    $in = ['businessDate' => $f['date'], 'shiftId' => $f['shift'], 'lineId' => $f['line'], 'includeExceptions' => $f['exc'],
           'logIds' => $logIds, 'exceptionIds' => $excIds];
    if ($action === 'generate') {
        if ($open > 0) {
            $fail(__n('ppr.reports.err_open', $open));
        }
        $r = ppr_reports_generate($pdo, $actor, $in + ['reportKind' => 'custom', 'breakdown' => !empty($_POST['by_project']) ? 'project' : 'line']);
        if (!$r['ok']) {
            $fail(__($r['status'] === 409 ? 'ppr.reports.err_changed' : ($r['status'] === 500 ? 'ppr.reports.err_write' : 'ppr.reports.err_generate')));
        }
        $_SESSION['ppr_notice'] = ['ok', __('ppr.reports.generated', ['file' => (string)$r['data']['fileName'], 'n' => (int)$r['data']['summary']['blockCount']])];
        $_SESSION['ppr_report_file'] = (string)$r['data']['fileName'];
        header('Location: ' . $back . '#pprBuild');
        exit;
    }
    $r = ppr_reports_export($pdo, $actor, $in + ['format' => $action === 'csv' ? 'csv' : 'xlsx'], $action === 'xlsx');
    if (!$r['ok']) {
        $fail(__('ppr.reports.err_export'));
    }
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: ' . $r['data']['contentType']);
    header('Content-Disposition: attachment; filename="' . $r['data']['fileName'] . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $r['data']['body'];
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
$madeFile = $_SESSION['ppr_report_file'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_report_file']);

/* ------------------------------------------------------------------ the page's data */
$f = $filter($_GET);
$here = $selfUrl($f);
$plan = ppr_reports_plan_history($pdo);
$pw = (string)($_GET['pw'] ?? '');
$planWindow = null;
foreach (array_merge($plan['weeks'], $plan['months']) as $b) { if ($b['key'] === $pw) { $planWindow = $b; } }
$planRows = $planWindow !== null ? ppr_reports_plan_rows($pdo, $planWindow['from'], $planWindow['to']) : [];
$names = ['line' => [], 'product' => []];
if ($planRows !== []) {
    $names['line'] = $pdo->query('SELECT id, COALESCE(NULLIF(code, \'\'), name) FROM ppr_lines')->fetchAll(PDO::FETCH_KEY_PAIR);
    $names['product'] = $pdo->query('SELECT id, COALESCE(NULLIF(code, \'\'), name) FROM ppr_products')->fetchAll(PDO::FETCH_KEY_PAIR);
}

$trends  = ppr_analytics_trends($pdo, $f['date'], $f['shift'], $f['line'], 14, $scope);
$compare = ppr_analytics_compare($pdo, $f['date'], $f['shift'], $f['line'], $scope);
$handoff = $f['shift'] !== '' ? ppr_analytics_handoff($pdo, $f['date'], $f['shift'], $f['line'], $scope) : null;
$wbs     = $f['shift'] !== '' ? ppr_reports_workblocks($pdo, $f['date'], $f['shift'], $f['line'], $scope, $f['exc']) : [];
$closedN = count(array_filter($wbs, static fn($w) => empty($w['isException']) && $w['status'] === 'closed'));
$openN   = count(array_filter($wbs, static fn($w) => empty($w['isException']) && $w['status'] !== 'closed'));
$excN    = count(array_filter($wbs, static fn($w) => !empty($w['isException'])));

/* a stop names its reason code; segments saved without the code's words get them from ppr_reason_codes */
$dtCodes = $pdo->query("SELECT id, code, name FROM ppr_reason_codes WHERE kind = 'downtime'")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC) ?: [];
$paretoLabel = static function (array $p) use ($dtCodes): string {
    $rc = $dtCodes[(string)($p['codeId'] ?? '')] ?? null;
    $code = trim((string)($rc['code'] ?? $p['code'] ?? ''));
    $name = trim((string)($rc['name'] ?? $p['name'] ?? ''));
    if ($code !== '' && $name !== '' && $code !== $name) { return $code . ' · ' . $name; }
    return $name !== '' ? $name : ($code !== '' ? $code : __('ppr.workblock.no_reason'));
};
$chart = [
    'trend' => ['labels' => array_map(static fn($s) => wcc_date('j M', (int)strtotime((string)$s['date'])), $trends['series']),
                'good' => array_map(static fn($s) => (float)$s['qty'], $trends['series']),
                'scrap' => array_map(static fn($s) => (float)$s['scrap'], $trends['series'])],
    'pareto' => ['labels' => array_map($paretoLabel, $trends['downtimePareto']),
                 'minutes' => array_map(static fn($p) => round((int)$p['seconds'] / 60, 1), $trends['downtimePareto'])],
];

$page_title = __('ppr.page.reports');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-reports.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$csrf = $h(wcc_csrf_token());
$day = static fn(string $d): string => wcc_date('j M Y', (int)strtotime($d));
$delta = static function ($a, $b, int $dec = 0): string {
    if ($a === null || $b === null) { return '—'; }
    $d = (float)$a - (float)$b;
    return ($d > 0 ? '+' : ($d < 0 ? '−' : '±')) . number_format(abs($d), $dec);
};
$bandKey = static fn(string $b): string => in_array($b, ['behind', 'on', 'above'], true) ? $b : 'none';
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.reports') ?></h1>
            <p><?= __e('ppr.reports.intro') ?></p>
        </div>
        <a class="pill-btn" href="/_ppr/archive.php">🗄️ <?= __e('ppr.page.archive') ?></a>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h($notice[1]) ?>
            <?php if ($notice[0] === 'ok' && is_string($madeFile) && ppr_export_safe_html_name($madeFile) === $madeFile): ?>
                · <a href="/ppr-exports/<?= $h(rawurlencode($madeFile)) ?>" target="_blank" rel="noopener" data-report-file="<?= $h($madeFile) ?>"><?= __e('ppr.reports.open_report') ?></a>
            <?php endif; ?></div>
    <?php endif; ?>

    <!-- ============================================================ plan against actual -->
    <section class="pcm-panel" aria-labelledby="pprPlan" id="pprPlanPanel">
        <h2 id="pprPlan"><?= __e('ppr.reports.plan_title') ?></h2>
        <p class="ppr-hint"><?= __e('ppr.reports.plan_intro') ?></p>
        <div class="ppr-plan-tiles">
        <?php foreach (['weeks' => 'ppr.reports.plan_weeks', 'months' => 'ppr.reports.plan_months'] as $kind => $title):
            $exp = array_sum(array_column($plan[$kind], 'expected'));
            $good = array_sum(array_column($plan[$kind], 'good'));
            $fill = $exp > 0 ? min(1, $good / $exp) : 0; ?>
            <div class="ppr-plan-tile" data-plan="<?= $kind ?>" data-expected="<?= $h($exp) ?>" data-good="<?= $h($good) ?>">
                <h3><?= __e($title) ?></h3>
                <span class="ppr-kpi-v"><?= $exp > 0 ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($fill * 100)]) : '—' ?></span>
                <meter class="ppr-meter" min="0" max="1" low="0.6" high="0.95" optimum="1" value="<?= $h(round($fill, 4)) ?>"></meter>
                <span class="ppr-sub"><?= $exp > 0 ? __e('ppr.reports.plan_sum', ['good' => ppr_analytics_num($good), 'exp' => ppr_analytics_num($exp)]) : __e('ppr.reports.plan_none') ?></span>
                <div class="pcm-table-wrap">
                <table class="data-table pcm-table ppr-table">
                    <thead><tr><th><?= __e('ppr.reports.window') ?></th><th class="ppr-num"><?= __e('ppr.reports.expected') ?></th><th class="ppr-num"><?= __e('ppr.rpt.good') ?></th><th><?= __e('ppr.reports.grains') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($plan[$kind] as $i => $b):
                        $label = $kind === 'weeks'
                            ? ($i === 0 ? __('ppr.reports.this_week') : ($i === 1 ? __('ppr.reports.last_week') : __('ppr.reports.week_ago', ['n' => $i])))
                            : wcc_date('M Y', (int)strtotime((string)$b['from'])); ?>
                        <tr<?= $pw === $b['key'] ? ' class="is-current"' : '' ?> data-window="<?= $h($b['key']) ?>" data-expected="<?= $h($b['expected']) ?>" data-good="<?= $h($b['good']) ?>">
                            <td><a href="<?= $h($selfUrl($f, ['pw' => $b['key']])) ?>#pprPlanPanel"><?= $h($label) ?></a>
                                <span class="ppr-sub ppr-num"><?= $h($day($b['from'])) ?> – <?= $h($day($b['to'])) ?></span></td>
                            <td class="ppr-num"><?= $h(ppr_analytics_num($b['expected'])) ?></td>
                            <td class="ppr-num"><?= $h(ppr_analytics_num($b['good'])) ?></td>
                            <td><?= $b['grains'] > 0 ? __e('ppr.reports.grain_counts', ['hit' => $b['hit'], 'partial' => $b['partial'], 'miss' => $b['miss']]) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <?php if ($planWindow !== null): ?>
            <h3 class="ppr-an"><?= __e('ppr.reports.plan_rows', ['from' => $day($planWindow['from']), 'to' => $day($planWindow['to'])]) ?></h3>
            <?php if ($planRows === []): ?>
                <p class="pcm-empty"><?= __e('ppr.reports.plan_rows_none') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppr-table">
                <thead><tr><th><?= __e('ppr.rpt.date') ?></th><th><?= __e('ppr.rpt.shift') ?></th><th><?= __e('ppr.rpt.line') ?></th><th><?= __e('ppr.rpt.product') ?></th>
                    <th class="ppr-num"><?= __e('ppr.reports.expected') ?></th><th class="ppr-num"><?= __e('ppr.rpt.good') ?></th><th><?= __e('ppr.reports.status') ?></th></tr></thead>
                <tbody>
                <?php foreach ($planRows as $r): $chip = ['hit' => 'is-ok', 'partial' => 'is-warn', 'miss' => 'is-err'][$r['status']] ?? ''; ?>
                    <tr data-plan-row="<?= $h($r['lineId'] . '|' . $r['productId']) ?>" data-expected="<?= $h($r['expected']) ?>" data-good="<?= $h($r['good']) ?>">
                        <td data-label="<?= __e('ppr.rpt.date') ?>" class="ppr-num"><?= $h($day($r['businessDate'])) ?></td>
                        <td data-label="<?= __e('ppr.rpt.shift') ?>"><?= $h($shiftById[$r['shiftId']]['name'] ?? $r['shiftId']) ?></td>
                        <td data-label="<?= __e('ppr.rpt.line') ?>"><?= $h($names['line'][$r['lineId']] ?? $r['lineId']) ?></td>
                        <td data-label="<?= __e('ppr.rpt.product') ?>"><?= $h($names['product'][$r['productId']] ?? $r['productId']) ?></td>
                        <td data-label="<?= __e('ppr.reports.expected') ?>" class="ppr-num"><?= $h(ppr_analytics_num($r['expected'])) ?></td>
                        <td data-label="<?= __e('ppr.rpt.good') ?>" class="ppr-num"><?= $h(ppr_analytics_num($r['good'])) ?></td>
                        <td data-label="<?= __e('ppr.reports.status') ?>"><span class="pcm-chip <?= $chip ?>"><?= __e('ppr.reports.st.' . $r['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- ============================================================ the filter for analytics and the builder -->
    <form method="GET" action="/_ppr/reports.php" class="pcm-toolbar ppr-toolbar" role="search" id="pprFilter">
        <label class="check"><?= __e('ppr.rpt.date') ?> <input type="date" name="date" value="<?= $h($f['date']) ?>" required></label>
        <select name="shift" aria-label="<?= __e('ppr.rpt.shift') ?>">
            <?php foreach ($shifts as $s): ?><option value="<?= $h($s['id']) ?>"<?= (string)$s['id'] === $f['shift'] ? ' selected' : '' ?>><?= $h($s['name']) ?></option><?php endforeach; ?>
        </select>
        <select name="line" aria-label="<?= __e('ppr.rpt.line') ?>">
            <option value=""><?= __e('ppr.rpt.all_lines') ?></option>
            <?php foreach ($lines as $l): ?><option value="<?= $h($l['id']) ?>"<?= (string)$l['id'] === $f['line'] ? ' selected' : '' ?>><?= $h(trim(($l['code'] ? $l['code'] . ' · ' : '') . $l['name'])) ?></option><?php endforeach; ?>
        </select>
        <label class="check"><input type="checkbox" name="exc" value="1"<?= $f['exc'] ? ' checked' : '' ?>> <?= __e('ppr.reports.include_exc') ?></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
    </form>
    <?php if ($scope !== null && is_array($actor['projectIds'] ?? null)): ?>
        <p class="ppr-hint"><?= __e(!empty($actor['noProjects']) ? 'ppr.rpt.no_projects' : 'ppr.rpt.scoped_hint') ?></p>
    <?php endif; ?>

    <!-- ============================================================ analytics -->
    <section class="pcm-panel" aria-labelledby="pprAn">
        <h2 id="pprAn"><?= __e('ppr.reports.analytics') ?></h2>

        <div class="ppr-an" data-analytics="trends" data-blocks="<?= (int)$trends['blockCount'] ?>">
            <h3><?= __e('ppr.reports.trends_title', ['from' => $day($trends['from']), 'to' => $day($trends['to'])]) ?></h3>
            <?php if ($trends['series'] === []): ?>
                <p class="pcm-empty"><?= __e('ppr.reports.trends_none') ?></p>
            <?php else: ?>
                <div class="ppr-chart"><canvas id="pprTrendChart" role="img" aria-label="<?= __e('ppr.reports.trends_chart') ?>"></canvas></div>
                <details>
                    <summary><?= __e('ppr.reports.as_table') ?></summary>
                    <div class="pcm-table-wrap">
                    <table class="data-table pcm-table ppr-table">
                        <thead><tr><th><?= __e('ppr.rpt.date') ?></th><th class="ppr-num"><?= __e('ppr.reports.blocks') ?></th><th class="ppr-num"><?= __e('ppr.rpt.good') ?></th><th class="ppr-num"><?= __e('ppr.rpt.scrap') ?></th>
                            <th class="ppr-num"><?= __e('ppr.reports.avg_uph') ?></th><th class="ppr-num"><?= __e('ppr.rpt.oee') ?></th><th class="ppr-num"><?= __e('ppr.rpt.downtime') ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($trends['series'] as $s): ?>
                            <tr data-date="<?= $h($s['date']) ?>" data-good="<?= $h($s['qty']) ?>">
                                <td class="ppr-num"><?= $h($day($s['date'])) ?></td><td class="ppr-num"><?= (int)$s['blocks'] ?></td>
                                <td class="ppr-num"><?= $h(ppr_analytics_num($s['qty'])) ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($s['scrap'])) ?></td>
                                <td class="ppr-num"><?= $h(ppr_analytics_num($s['avgUph'], 1)) ?></td>
                                <td class="ppr-num"><?= $s['avgOee'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($s['avgOee'] * 100)]) : '—' ?></td>
                                <td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($s['downtimeMin'], 1)]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </details>
            <?php endif; ?>
        </div>

        <div class="ppr-an" data-analytics="pareto">
            <h3><?= __e('ppr.reports.pareto_title') ?></h3>
            <p class="ppr-hint"><?= __e('ppr.reports.pareto_bands', ['behind' => (int)($trends['hourBands']['behind'] ?? 0), 'on' => (int)($trends['hourBands']['on'] ?? 0), 'above' => (int)($trends['hourBands']['above'] ?? 0)]) ?></p>
            <?php if ($trends['downtimePareto'] === []): ?>
                <p class="pcm-empty"><?= __e('ppr.reports.pareto_none') ?></p>
            <?php else: $dtTotal = array_sum(array_column($trends['downtimePareto'], 'seconds')); ?>
                <div class="ppr-chart is-short"><canvas id="pprParetoChart" role="img" aria-label="<?= __e('ppr.reports.pareto_chart') ?>"></canvas></div>
                <div class="pcm-table-wrap">
                <table class="data-table pcm-table ppr-table">
                    <thead><tr><th><?= __e('ppr.reports.reason') ?></th><th class="ppr-num"><?= __e('ppr.rpt.downtime') ?></th><th class="ppr-num"><?= __e('ppr.reports.stops') ?></th><th class="ppr-num"><?= __e('ppr.reports.share') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($trends['downtimePareto'] as $p): ?>
                        <tr data-reason="<?= $h($p['codeId'] ?: $p['code'] ?: $p['name']) ?>" data-seconds="<?= (int)$p['seconds'] ?>">
                            <td><?= $h($paretoLabel($p)) ?></td>
                            <td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num((int)$p['seconds'] / 60, 1)]) ?></td>
                            <td class="ppr-num"><?= (int)$p['count'] ?></td>
                            <td class="ppr-num"><?= $dtTotal > 0 ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($p['seconds'] / $dtTotal * 100)]) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="ppr-an" data-analytics="compare">
            <?php $c = $compare['current']['stats']; $p = $compare['previous']['stats']; ?>
            <h3><?= __e('ppr.reports.compare_title', ['now' => $day($compare['current']['date']), 'then' => $day($compare['previous']['date'])]) ?></h3>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table ppr-table">
                <thead><tr><th><?= __e('ppr.reports.measure') ?></th><th class="ppr-num"><?= $h($day($compare['current']['date'])) ?></th><th class="ppr-num"><?= $h($day($compare['previous']['date'])) ?></th><th class="ppr-num"><?= __e('ppr.reports.change') ?></th></tr></thead>
                <tbody>
                    <tr data-measure="blocks"><td><?= __e('ppr.reports.blocks') ?></td><td class="ppr-num"><?= (int)$c['blocks'] ?></td><td class="ppr-num"><?= (int)$p['blocks'] ?></td><td class="ppr-num"><?= $h($delta($c['blocks'], $p['blocks'])) ?></td></tr>
                    <tr data-measure="qty" data-value="<?= $h($c['qty']) ?>"><td><?= __e('ppr.rpt.good') ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($c['qty'])) ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($p['qty'])) ?></td><td class="ppr-num"><?= $h($delta($c['qty'], $p['qty'])) ?></td></tr>
                    <tr data-measure="scrap"><td><?= __e('ppr.rpt.scrap') ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($c['scrap'])) ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($p['scrap'])) ?></td><td class="ppr-num"><?= $h($delta($c['scrap'], $p['scrap'])) ?></td></tr>
                    <tr data-measure="uph"><td><?= __e('ppr.reports.avg_uph') ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($c['avgUph'], 1)) ?></td><td class="ppr-num"><?= $h(ppr_analytics_num($p['avgUph'], 1)) ?></td><td class="ppr-num"><?= $h($delta($c['avgUph'], $p['avgUph'], 1)) ?></td></tr>
                    <tr data-measure="oee"><td><?= __e('ppr.rpt.oee') ?></td><td class="ppr-num"><?= $c['avgOee'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($c['avgOee'] * 100)]) : '—' ?></td><td class="ppr-num"><?= $p['avgOee'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($p['avgOee'] * 100)]) : '—' ?></td>
                        <td class="ppr-num"><?= $h($delta($c['avgOee'] !== null ? $c['avgOee'] * 100 : null, $p['avgOee'] !== null ? $p['avgOee'] * 100 : null)) ?></td></tr>
                    <tr data-measure="downtime"><td><?= __e('ppr.rpt.downtime') ?></td><td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($c['downtimeMin'], 1)]) ?></td><td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($p['downtimeMin'], 1)]) ?></td><td class="ppr-num"><?= $h($delta($c['downtimeMin'], $p['downtimeMin'], 1)) ?></td></tr>
                    <tr data-measure="changeover"><td><?= __e('ppr.reports.changeover') ?></td><td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($c['changeoverMin'], 1)]) ?></td><td class="ppr-num"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($p['changeoverMin'], 1)]) ?></td><td class="ppr-num"><?= $h($delta($c['changeoverMin'], $p['changeoverMin'], 1)) ?></td></tr>
                </tbody>
            </table>
            </div>
            <?php if ($c['byProject'] !== []): ?>
                <p class="ppr-hint"><?= __e('ppr.reports.by_project') ?>
                    <?php foreach ($c['byProject'] as $bp): ?><span class="pcm-chip"><?= $h(($bp['projectName'] ?: $bp['projectId']) . ' · ' . ppr_analytics_num($bp['qty'])) ?></span> <?php endforeach; ?></p>
            <?php endif; ?>
        </div>

        <div class="ppr-an" data-analytics="handoff">
            <h3><?= __e('ppr.reports.handoff_title', ['shift' => (string)($handoff['shiftName'] ?? ''), 'date' => $day($f['date'])]) ?></h3>
            <?php if ($handoff === null): ?>
                <p class="pcm-empty"><?= __e('ppr.reports.handoff_pick') ?></p>
            <?php else: $hs = $handoff['summary']; ?>
                <dl class="ppr-kpis">
                    <div class="ppr-kpi" data-kpi="closedBlocks" data-value="<?= (int)$hs['closedBlocks'] ?>"><dt><?= __e('ppr.reports.closed_open') ?></dt><dd><span class="ppr-kpi-v"><?= (int)$hs['closedBlocks'] ?> / <?= (int)$hs['openBlocks'] ?></span></dd></div>
                    <div class="ppr-kpi" data-kpi="goodQuantity" data-value="<?= $h($hs['goodQuantity']) ?>"><dt><?= __e('ppr.reports.good_scrap') ?></dt><dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($hs['goodQuantity'])) ?> / <?= $h(ppr_analytics_num($hs['scrapQuantity'])) ?></span></dd></div>
                    <div class="ppr-kpi"><dt><?= __e('ppr.reports.co_dt') ?></dt><dd><span class="ppr-kpi-v"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($hs['changeoverMin'], 1)]) ?> / <?= __e('ppr.rpt.min', ['n' => ppr_analytics_num($hs['downtimeMin'], 1)]) ?></span></dd></div>
                    <div class="ppr-kpi"><dt><?= __e('ppr.reports.quality') ?></dt><dd><span class="ppr-kpi-v"><?= $hs['quality'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num($hs['quality'] * 100, 1)]) : '—' ?></span></dd></div>
                </dl>
                <?php if ((int)$hs['openBlocks'] > 0): ?>
                    <div class="pcm-notice is-err" role="status"><?= $h(__n('ppr.reports.handoff_open', (int)$hs['openBlocks'])) ?></div>
                <?php endif; ?>
                <?php if ($handoff['downtimePareto'] !== []): ?>
                    <p class="ppr-hint"><?= __e('ppr.reports.handoff_dt') ?>
                        <?php foreach ($handoff['downtimePareto'] as $dp): ?><span class="pcm-chip is-warn"><?= $h($paretoLabel($dp)) ?> · <?= __e('ppr.rpt.min', ['n' => ppr_analytics_num((int)$dp['seconds'] / 60, 1)]) ?></span> <?php endforeach; ?></p>
                <?php endif; ?>
                <?php if ($handoff['issues'] === []): ?>
                    <p class="pcm-empty"><?= __e('ppr.reports.issues_none') ?></p>
                <?php else: ?>
                <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack ppr-table">
                    <thead><tr><th><?= __e('ppr.rpt.line') ?></th><th><?= __e('ppr.workblock.hour') ?></th><th><?= __e('ppr.rpt.pace') ?></th><th><?= __e('ppr.workblock.note') ?></th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($handoff['issues'], 0, 12) as $is): [$a, $b] = array_pad(explode(' → ', (string)$is['interval'], 2), 2, ''); $ib = $bandKey((string)$is['band']); ?>
                        <tr data-issue="<?= $h($is['logId']) ?>">
                            <td data-label="<?= __e('ppr.rpt.line') ?>"><a href="/_ppr/workblock.php?<?= $h(http_build_query(['id' => $is['logId'], 'back' => $here])) ?>"><?= $h($is['lineName'] ?? '') ?></a></td>
                            <td data-label="<?= __e('ppr.workblock.hour') ?>" class="ppr-num"><?= $h(($a !== '' && strtotime($a) ? date('H:i', (int)strtotime($a)) : '—') . '–' . ($b !== '' && strtotime($b) ? date('H:i', (int)strtotime($b)) : '')) ?></td>
                            <td data-label="<?= __e('ppr.rpt.pace') ?>"><span class="ppr-band is-<?= $ib ?>"><?= __e('ppr.rpt.band.' . $ib) ?></span>
                                <?php if (in_array($is['flag'], ['warn', 'critical', 'info'], true)): ?><span class="pcm-chip <?= $is['flag'] === 'critical' ? 'is-err' : 'is-warn' ?>"><?= __e('ppr.reports.flag.' . $is['flag']) ?></span><?php endif; ?>
                                <span class="ppr-sub ppr-num"><?= __e('ppr.rpt.uph', ['n' => ppr_analytics_num($is['uph'], 1)]) ?></span></td>
                            <td data-label="<?= __e('ppr.workblock.note') ?>"><?= $h(($is['note'] ?? '') !== '' ? $is['note'] : __('ppr.reports.no_note')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- ============================================================ the report builder -->
    <section class="pcm-panel" aria-labelledby="pprBuild" id="pprBuildPanel">
        <h2 id="pprBuild"><?= __e('ppr.reports.build_title') ?>
            <span class="pcm-chip"><?= $h(__n('ppr.reports.n_closed', $closedN)) ?></span>
            <?php if ($openN > 0): ?><span class="pcm-chip is-warn"><?= $h(__n('ppr.reports.n_open', $openN)) ?></span><?php endif; ?>
            <?php if ($excN > 0): ?><span class="pcm-chip is-info"><?= $h(__n('ppr.reports.n_exc', $excN)) ?></span><?php endif; ?></h2>
        <p class="ppr-hint"><?= __e('ppr.reports.build_intro', ['date' => $day($f['date']), 'shift' => (string)($shiftById[$f['shift']]['name'] ?? '—')]) ?></p>
        <?php if ($wbs === []): ?>
            <p class="pcm-empty"><?= __e('ppr.reports.build_none') ?></p>
        <?php else: ?>
        <form method="POST" action="/_ppr/reports.php" id="pprBuildForm">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="date" value="<?= $h($f['date']) ?>">
            <input type="hidden" name="shift" value="<?= $h($f['shift']) ?>">
            <input type="hidden" name="line" value="<?= $h($f['line']) ?>">
            <?php if ($f['exc']): ?><input type="hidden" name="exc" value="1"><?php endif; ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppr-table">
                <thead><tr>
                    <th><span class="sr-only"><?= __e('ppr.reports.select') ?></span></th>
                    <th><?= __e('ppr.rpt.line') ?></th>
                    <th><?= __e('ppr.rpt.project') ?></th>
                    <th><?= __e('ppr.rpt.products') ?></th>
                    <th><?= __e('ppr.reports.time') ?></th>
                    <th class="ppr-num"><?= __e('ppr.rpt.good') ?></th>
                    <th class="ppr-num"><?= __e('ppr.reports.avg_uph') ?></th>
                    <th><?= __e('ppr.reports.status') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($wbs as $w):
                    $isExc = !empty($w['isException']);
                    $isClosed = !$isExc && $w['status'] === 'closed';
                    $val = $isExc ? (string)$w['id'] : 'log:' . $w['id'];
                    $link = $isExc ? ['exc' => (string)$w['exceptionId'], 'back' => $here] : ['id' => (string)$w['id'], 'back' => $here]; ?>
                    <tr data-wb="<?= $h($w['id']) ?>" data-status="<?= $isExc ? 'exception' : ($isClosed ? 'closed' : 'open') ?>">
                        <td data-label="<?= __e('ppr.reports.select') ?>"><input type="checkbox" name="sel[]" value="<?= $h($val) ?>"<?= $isClosed || $isExc ? ' checked' : '' ?>
                            aria-label="<?= __e('ppr.reports.select_one', ['line' => (string)($w['lineName'] ?? $w['lineId'])]) ?>"></td>
                        <td data-label="<?= __e('ppr.rpt.line') ?>"><a href="/_ppr/workblock.php?<?= $h(http_build_query($link)) ?>"><strong><?= $h(trim(($w['lineCode'] !== '' ? $w['lineCode'] . ' · ' : '') . ($w['lineName'] ?? $w['lineId']))) ?></strong></a>
                            <span class="ppr-sub"><?= __e('ppr.rpt.opened_by', ['name' => (string)(($w['openedByName'] ?? '') ?: '—')]) ?></span></td>
                        <td data-label="<?= __e('ppr.rpt.project') ?>"><?= $h(($w['projectName'] ?? '') !== '' ? $w['projectName'] : ($w['projectId'] ?: '—')) ?></td>
                        <td data-label="<?= __e('ppr.rpt.products') ?>"><ul class="ppr-products"><?php foreach (ppr_analytics_log_products($w) as $pp): ?><li><?= $h($pp['label']) ?></li><?php endforeach; ?></ul></td>
                        <td data-label="<?= __e('ppr.reports.time') ?>" class="ppr-num"><?= $h(($w['startAt'] ? date('H:i', (int)strtotime((string)$w['startAt'])) : '—') . ' – ' . ($w['endAt'] ? date('H:i', (int)strtotime((string)$w['endAt'])) : '…')) ?></td>
                        <td data-label="<?= __e('ppr.rpt.good') ?>" class="ppr-num"><?= $h(ppr_analytics_num($w['totalQuantity'] ?? $w['quantity'])) ?></td>
                        <td data-label="<?= __e('ppr.reports.avg_uph') ?>" class="ppr-num"><?= $h(ppr_analytics_num($w['uph'], 1)) ?></td>
                        <td data-label="<?= __e('ppr.reports.status') ?>"><?php if ($isExc): ?><span class="pcm-chip is-warn"><?= __e('ppr.workblock.status.exception') ?></span>
                            <span class="ppr-sub"><?= $h($w['exceptionReason'] ?? '') ?></span>
                            <?php elseif ($isClosed): ?><span class="pcm-chip is-ok"><?= __e('ppr.workblock.status.closed') ?></span>
                            <?php else: ?><span class="pcm-chip is-info"><?= __e('ppr.workblock.status.open') ?></span><span class="ppr-sub"><?= __e('ppr.reports.open_hint') ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <div class="ppr-wb-actions">
                <label class="check"><input type="checkbox" name="by_project" value="1"> <?= __e('ppr.reports.by_project_opt') ?></label>
                <span class="grow"></span>
                <button type="submit" name="action" value="generate" class="pill-btn pill-success"><?= __e('ppr.reports.generate') ?></button>
                <button type="submit" name="action" value="csv" class="pill-btn">⬇ <?= __e('ppr.reports.export_csv') ?></button>
                <button type="submit" name="action" value="xlsx" class="pill-btn">⬇ <?= __e('ppr.reports.export_xlsx') ?></button>
            </div>
            <p class="ppr-hint"><?= __e('ppr.reports.build_note') ?></p>
        </form>
        <?php endif; ?>
    </section>
</main>

<script type="application/json" id="pprChartData" nonce="<?= WCC_CN ?>"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= wcc_asset('/js/chart.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
<script nonce="<?= WCC_CN ?>">
/* Reports charts: Chart.js (vendored, v4 - no injected stylesheet; it sizes the canvas through the CSSOM, which
   the strict policy allows). Colours are the theme's own tokens, read again when the theme changes. */
var pprCharts = [];
function pprCssVar(name, fallback) {
    var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return v || fallback;
}
function pprDrawCharts() {
    if (typeof Chart === 'undefined') { return; }
    pprCharts.forEach(function (c) { c.destroy(); });
    pprCharts = [];
    var src = document.getElementById('pprChartData');
    var data = src ? JSON.parse(src.textContent) : null;
    if (!data) { return; }
    var ink = pprCssVar('--text-secondary', '#64748b');
    var grid = pprCssVar('--panel-border', 'rgba(127,127,127,.25)');
    Chart.defaults.color = ink;
    Chart.defaults.borderColor = grid;
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    var rtl = document.documentElement.dir === 'rtl';
    var trend = document.getElementById('pprTrendChart');
    if (trend && data.trend.labels.length) {
        pprCharts.push(new Chart(trend, {
            type: 'bar',
            data: { labels: data.trend.labels, datasets: [
                { label: t('ppr.reports.chart_good'), data: data.trend.good, backgroundColor: pprCssVar('--text-accent', '#0d9488'), borderRadius: 4, maxBarThickness: 32 },
                { label: t('ppr.reports.chart_scrap'), data: data.trend.scrap, backgroundColor: pprCssVar('--danger', '#e11d48'), borderRadius: 4, maxBarThickness: 32 }
            ] },
            options: { responsive: true, maintainAspectRatio: false, animation: false,
                interaction: { mode: 'index', intersect: false },
                scales: { x: { stacked: true, reverse: rtl, grid: { display: false } }, y: { stacked: true, beginAtZero: true, position: rtl ? 'right' : 'left' } },
                plugins: { legend: { position: 'bottom', rtl: rtl } } }
        }));
    }
    var pareto = document.getElementById('pprParetoChart');
    if (pareto && data.pareto.labels.length) {
        pprCharts.push(new Chart(pareto, {
            type: 'bar',
            data: { labels: data.pareto.labels, datasets: [
                { label: t('ppr.reports.chart_minutes'), data: data.pareto.minutes, backgroundColor: pprCssVar('--warning', '#d97706'), borderRadius: 4, maxBarThickness: 22 }
            ] },
            options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, animation: false,
                scales: { x: { beginAtZero: true, reverse: rtl }, y: { grid: { display: false }, position: rtl ? 'right' : 'left' } },
                plugins: { legend: { display: false } } }
        }));
    }
}
document.addEventListener('DOMContentLoaded', pprDrawCharts);
window.addEventListener('wcc:themechange', pprDrawCharts);
</script>
</body>
</html>
