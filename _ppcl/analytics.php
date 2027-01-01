<?php
/**
 * Process Parameters (PPCL) - Analytics: parameter readings over time against their limits (rebuild of
 * 2026-10-13; replaces the studio's Analytics tab, which filtered a browser copy of the records and drew a
 * hand-built SVG).
 *
 *   /_ppcl/analytics.php?project=&family=&product=&process=&set=&from=YYYY-MM-DD&to=YYYY-MM-DD&type=number&p[]=<paramId>...
 *   ...&export=csv      the value table as a file (every reading, not only the rows the page shows)
 *
 * The filters are a GET form, validated top-down on the server (inc/ppcl_insight.php); js/ppcl-analytics.js only
 * submits a select when it changes and draws the chart (Chart.js, vendored) from the JSON block below. Every
 * reading drawn is also in the table. ppcl.records.view - the registry's rule and the API's (api/ppcl/analytics.php).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.records.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_insight.php';

$pdo   = get_wcc_db_connection();
$today = date('Y-m-d');
$an    = ppcl_ins_analytics($pdo, ppcl_ins_an_filters($_GET, $today));
$f     = $an['f'];
$flat  = ppcl_ins_flat($an['series']);
$numeric = $f['type'] === 'number';

/* the current filter as a query string (from/to always present, so an empty bound stays empty) */
$filterQs = http_build_query(array_filter([
    'project' => $f['project'], 'family' => $f['family'], 'product' => $f['product'], 'process' => $f['process'], 'set' => $f['set'],
], static fn($v) => $v !== '') + ['from' => $f['from'], 'to' => $f['to'], 'type' => $f['type'], 'p' => $f['params']]);

/* ---- export: every reading of the chosen parameters, newest first ---- */
if (($_GET['export'] ?? '') === 'csv') {
    @set_time_limit(300);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ppcl-analytics-' . date('Y-m-d') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo "\xEF\xBB\xBF", ppcl_ins_csv_line(ppcl_ins_csv_header());
    foreach ($flat as $p) { echo ppcl_ins_csv_line(ppcl_ins_csv_row($p)); }
    try {
        $actor = ppcl_current_user();
        unset($f['fresh']);
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? ($_SESSION['user_id'] ?? null), 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            'action' => 'analytics.export', 'entityType' => 'analytics', 'entityId' => '', 'entityLabel' => 'CSV',
            'summary' => ($actor['username'] ?? 'user') . ' exported ' . count($flat) . ' reading(s) of ' . count($an['series']) . ' parameter(s) as CSV',
            'meta' => ['format' => 'csv', 'readings' => count($flat), 'filter' => $f],
        ]);
    } catch (Throwable $e) { /* the file is already sent; a lost audit row must not turn it into an error page */ }
    exit;
}

$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$statusText = static fn(string $s): string => $s === 'PASS' ? __('ppcl.records.st.pass') : ($s === 'FAIL' ? __('ppcl.records.st.fail') : ($s === 'N/A' ? __('ppcl.records.st.na') : $s));
$valueText = static function (array $p): string {
    if ($p['bool'] !== null) { return __($p['bool'] ? 'ppcl.analytics.yes' : 'ppcl.analytics.no'); }
    $v = (string)$p['display'];
    return $v === '' ? '—' : $v . ($p['unit'] !== '' ? ' ' . $p['unit'] : '');
};
$limitsText = static function (array $p): string {
    if ($p['min'] !== null && $p['max'] !== null) { return ppcl_ins_fmt((float)$p['min']) . ' – ' . ppcl_ins_fmt((float)$p['max']); }
    if ($p['min'] !== null) { return '≥ ' . ppcl_ins_fmt((float)$p['min']); }
    if ($p['max'] !== null) { return '≤ ' . ppcl_ins_fmt((float)$p['max']); }
    return '—';
};
$slotOf = [];
foreach ($an['series'] as $s) { $slotOf[$s['id']] = $s; }
$swatch = static fn(array $s): string => '<span class="ppcl-sw s' . (int)$s['slot'] . ($s['marker'] === 'rectRot' ? ' is-diamond' : '') . '" aria-hidden="true"></span>';

/* the chart's data (numbers only): readings and the limits stored with each of them */
$points = count($flat);
$chart = null;
if ($numeric && $points > 0) {
    $chart = ['tz' => date_default_timezone_get(), 'series' => []];
    foreach ($an['series'] as $s) {
        $label = $s['label'] . ($s['unit'] !== '' ? ' (' . $s['unit'] . ')' : '');
        $row = ['label' => $label, 'slot' => $s['slot'], 'marker' => $s['marker'], 'points' => [], 'min' => [], 'max' => [],
                'minLabel' => __('ppcl.analytics.limit_min', ['label' => $label]), 'maxLabel' => __('ppcl.analytics.limit_max', ['label' => $label])];
        foreach ($s['points'] as $p) {
            $x = $p['ts'] * 1000;
            $row['points'][] = ['x' => $x, 'y' => $p['value'], 'd' => wcc_date('j M Y H:i', $p['ts']), 'o' => $p['override'],
                                't' => __('ppcl.analytics.tip', ['no' => $p['no'], 'value' => $valueText($p), 'status' => $statusText($p['status'])])
                                       . ($p['override'] ? ' · ' . __('ppcl.analytics.approved') : '')];
            if ($p['min'] !== null) { $row['min'][] = ['x' => $x, 'y' => $p['min']]; }
            if ($p['max'] !== null) { $row['max'][] = ['x' => $x, 'y' => $p['max']]; }
        }
        $chart['series'][] = $row;
    }
}
$hasLimits = $chart !== null && array_sum(array_map(static fn(array $s): int => count($s['min']) + count($s['max']), $chart['series'])) > 0;
$opt = $an['options'];
$typeKey = static fn(string $t): string => 'ppcl.params.type.' . str_replace('-', '_', $t);

$page_title = __('ppcl.page.analytics');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-insight.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide ppcl-ins">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppcl.page.analytics') ?></h1>
            <p><?= __e('ppcl.analytics.intro') ?></p>
        </div>
        <?php if ($points > 0): ?>
            <a class="pill-btn pill-info" href="/_ppcl/analytics.php?<?= $e($filterQs . '&export=csv') ?>">⬇ <?= __e('ppcl.analytics.export_csv') ?></a>
        <?php endif; ?>
    </header>

    <form method="GET" action="/_ppcl/analytics.php" class="pcm-panel ppcl-an-form" data-ppcl-autosubmit="1">
        <h2><?= __e('ppcl.analytics.h_scope') ?></h2>
        <div class="ppcl-an-grid">
            <label><?= __e('ppcl.analytics.f_project') ?>
                <select name="project" data-cascade="1">
                    <option value=""><?= __e('ppcl.analytics.all_projects') ?></option>
                    <?php foreach ($opt['projects'] as $id => $l): ?><option value="<?= $e($id) ?>"<?= $f['project'] === (string)$id ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppcl.analytics.f_family') ?>
                <select name="family" data-cascade="2">
                    <option value=""><?= __e('ppcl.analytics.all_families') ?></option>
                    <?php foreach ($opt['families'] as $id => $l): ?><option value="<?= $e($id) ?>"<?= $f['family'] === (string)$id ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppcl.analytics.f_product') ?>
                <select name="product" data-cascade="3">
                    <option value=""><?= __e('ppcl.analytics.all_products') ?></option>
                    <?php foreach ($opt['products'] as $id => $l): ?><option value="<?= $e($id) ?>"<?= $f['product'] === (string)$id ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppcl.analytics.f_config') ?>
                <select name="process" data-cascade="4">
                    <option value=""><?= __e('ppcl.analytics.all_configs') ?></option>
                    <?php foreach ($opt['processes'] as $id => $l): ?><option value="<?= $e($id) ?>"<?= $f['process'] === (string)$id ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppcl.analytics.f_set') ?>
                <?php if ($f['process'] === ''): ?>
                    <select name="set" disabled><option value=""><?= __e('ppcl.analytics.set_needs_config') ?></option></select>
                <?php else: ?>
                    <select name="set" data-cascade="5">
                        <option value=""><?= __e('ppcl.analytics.all_sets') ?></option>
                        <?php foreach ($opt['sets'] as $id => $l): ?><option value="<?= $e($id) ?>"<?= $f['set'] === (string)$id ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
                    </select>
                <?php endif; ?></label>
            <label><?= __e('ppcl.analytics.f_from') ?> <input type="date" name="from" value="<?= $e($f['from']) ?>"></label>
            <label><?= __e('ppcl.analytics.f_to') ?> <input type="date" name="to" value="<?= $e($f['to']) ?>"></label>
            <label><?= __e('ppcl.analytics.f_type') ?>
                <select name="type" data-autosubmit="1" data-clears="p[]">
                    <?php foreach (PPCL_INS_TYPES as $t): ?><option value="<?= $e($t) ?>"<?= $f['type'] === $t ? ' selected' : '' ?>><?= __e($typeKey($t)) ?></option><?php endforeach; ?>
                </select></label>
        </div>

        <fieldset class="ppcl-an-params">
            <legend><?= __e('ppcl.analytics.h_params') ?>
                <span class="pcm-chip" id="ppclAnCount" data-max="<?= PPCL_INS_MAX_PARAMS ?>"><?= __e('ppcl.analytics.n_selected', ['n' => count($f['params']), 'max' => PPCL_INS_MAX_PARAMS]) ?></span></legend>
            <p class="pcm-empty"><?= __e('ppcl.analytics.params_hint', ['n' => PPCL_INS_MAX_PARAMS]) ?></p>
            <?php if ($an['available'] === []): ?>
                <p class="pcm-empty ppcl-an-none"><?= __e('ppcl.analytics.params_none') ?></p>
            <?php else: ?>
            <div class="ppcl-an-plist" role="group" aria-label="<?= __e('ppcl.analytics.h_params') ?>" data-max="<?= PPCL_INS_MAX_PARAMS ?>">
                <?php foreach ($an['available'] as $p): $on = isset($slotOf[$p['id']]); $where = implode(' · ', array_filter([$p['set'], $p['config']], static fn($x) => $x !== '')); ?>
                <label class="ppcl-an-param">
                    <input type="checkbox" name="p[]" value="<?= $e($p['id']) ?>"<?= $on ? ' checked' : '' ?><?= !$on && count($f['params']) >= PPCL_INS_MAX_PARAMS ? ' disabled' : '' ?>>
                    <?= $on ? $swatch($slotOf[$p['id']]) : '' ?>
                    <span><strong><?= $e($p['label']) ?></strong><?= $p['unit'] !== '' ? ' <span class="pcm-empty">(' . $e($p['unit']) . ')</span>' : '' ?>
                        <?php if ($where !== ''): ?><small><?= $e($where) ?></small><?php endif; ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </fieldset>
        <div class="pcm-toolbar ppcl-an-actions">
            <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.analytics.apply') ?></button>
            <a class="pill-btn" href="/_ppcl/analytics.php"><?= __e('ppcl.analytics.clear') ?></a>
            <span class="pcm-empty grow"><?= $e(__n('ppcl.analytics.s_scanned', $an['scanned'])) ?></span>
        </div>
    </form>

    <?php if ($an['capped']): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppcl.analytics.capped', ['n' => number_format(PPCL_INS_SCAN_CAP)]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclAnChartT">
        <h2 id="ppclAnChartT"><?= __e('ppcl.analytics.h_chart') ?> <span class="pcm-chip"><?= $e(__n('ppcl.analytics.n_readings', $points)) ?></span></h2>
        <?php if ($an['series'] === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.analytics.pick_params') ?></p>
        <?php elseif ($points === 0): ?>
            <p class="pcm-empty"><?= __e('ppcl.analytics.no_points') ?></p>
        <?php else: ?>
            <?php if ($chart !== null): ?>
                <div class="ppcl-an-chart"><canvas id="ppclAnChart" role="img" aria-label="<?= $e(__n('ppcl.analytics.chart_alt', count($an['series']))) ?>"></canvas></div>
                <?php if ($hasLimits): ?><p class="pcm-empty ppcl-an-note"><?= __e('ppcl.analytics.limits_note') ?></p><?php endif; ?>
            <?php else: ?>
                <p class="pcm-empty ppcl-an-note"><?= __e('ppcl.analytics.non_numeric', ['type' => __($typeKey($f['type']))]) ?></p>
            <?php endif; ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack ppcl-an-legend">
                    <caption class="sr-only"><?= __e('ppcl.analytics.legend') ?></caption>
                    <thead><tr>
                        <th><?= __e('ppcl.analytics.c_param') ?></th>
                        <th><?= __e('ppcl.analytics.c_n') ?></th>
                        <?php if ($numeric): ?><th><?= __e('ppcl.analytics.c_min') ?></th><th><?= __e('ppcl.analytics.c_mean') ?></th><th><?= __e('ppcl.analytics.c_max') ?></th><?php endif; ?>
                        <th><?= __e('ppcl.records.st.pass') ?></th>
                        <th><?= __e('ppcl.records.st.fail') ?></th>
                        <th><?= __e('ppcl.analytics.c_override') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($an['series'] as $s): $x = $s['stats']; ?>
                        <tr data-param="<?= $e($s['id']) ?>">
                            <td data-label="<?= __e('ppcl.analytics.c_param') ?>"><?= $swatch($s) ?> <strong><?= $e($s['label']) ?></strong><?= $s['unit'] !== '' ? ' <span class="pcm-empty">(' . $e($s['unit']) . ')</span>' : '' ?></td>
                            <td data-label="<?= __e('ppcl.analytics.c_n') ?>" class="pcm-num"><?= (int)$x['n'] ?></td>
                            <?php if ($numeric): ?>
                            <td data-label="<?= __e('ppcl.analytics.c_min') ?>" class="pcm-num"><?= $x['min'] !== null ? $e(ppcl_ins_fmt((float)$x['min'])) : '—' ?></td>
                            <td data-label="<?= __e('ppcl.analytics.c_mean') ?>" class="pcm-num"><?= $x['mean'] !== null ? $e(ppcl_ins_fmt((float)$x['mean'])) : '—' ?></td>
                            <td data-label="<?= __e('ppcl.analytics.c_max') ?>" class="pcm-num"><?= $x['max'] !== null ? $e(ppcl_ins_fmt((float)$x['max'])) : '—' ?></td>
                            <?php endif; ?>
                            <td data-label="<?= __e('ppcl.records.st.pass') ?>" class="pcm-num"><?= (int)$x['pass'] ?></td>
                            <td data-label="<?= __e('ppcl.records.st.fail') ?>" class="pcm-num"><?= (int)$x['fail'] ?></td>
                            <td data-label="<?= __e('ppcl.analytics.c_override') ?>" class="pcm-num"><?= (int)$x['override'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($points > 0): ?>
    <section class="pcm-panel" aria-labelledby="ppclAnValues">
        <h2 id="ppclAnValues"><?= __e('ppcl.analytics.h_values') ?> <span class="pcm-chip"><?= (int)$points ?></span></h2>
        <?php if ($points > PPCL_INS_TABLE_CAP): ?>
            <p class="pcm-empty"><?= __e('ppcl.analytics.table_capped', ['n' => number_format(PPCL_INS_TABLE_CAP), 'total' => number_format($points)]) ?></p>
        <?php endif; ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppcl-an-values">
                <thead><tr>
                    <th><?= __e('ppcl.analytics.c_when') ?></th>
                    <th><?= __e('ppcl.analytics.c_param') ?></th>
                    <th><?= __e('ppcl.analytics.c_record') ?></th>
                    <th><?= __e('ppcl.analytics.c_batch') ?></th>
                    <th><?= __e('ppcl.analytics.c_value') ?></th>
                    <th><?= __e('ppcl.analytics.c_limits') ?></th>
                    <th><?= __e('ppcl.analytics.c_status') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_slice($flat, 0, PPCL_INS_TABLE_CAP) as $p):
                    $href = '/_ppcl/record.php?id=' . rawurlencode((string)$p['id']) . '&back=' . rawurlencode('/_ppcl/records.php?q=' . rawurlencode((string)$p['no'])); ?>
                    <tr data-rec="<?= $e($p['no']) ?>" data-param="<?= $e($p['paramId']) ?>"<?= $p['status'] === 'FAIL' ? ' class="is-fail"' : '' ?>>
                        <td data-label="<?= __e('ppcl.analytics.c_when') ?>"><span class="pcm-num"><?= $e(wcc_date('j M Y H:i', $p['ts'])) ?></span></td>
                        <td data-label="<?= __e('ppcl.analytics.c_param') ?>"><?= $swatch($slotOf[$p['paramId']]) ?> <?= $e($p['label']) ?><?= $p['set'] !== '' ? '<br><span class="pcm-empty">' . $e($p['set']) . '</span>' : '' ?></td>
                        <td data-label="<?= __e('ppcl.analytics.c_record') ?>"><a class="ppcl-an-rec" href="<?= $e($href) ?>"><?= $e($p['no']) ?></a></td>
                        <td data-label="<?= __e('ppcl.analytics.c_batch') ?>"><?= $p['batch'] !== '' ? $e($p['batch']) : '—' ?></td>
                        <td data-label="<?= __e('ppcl.analytics.c_value') ?>" class="ppcl-an-val"><span class="pcm-num"><?= $e($valueText($p)) ?></span></td>
                        <td data-label="<?= __e('ppcl.analytics.c_limits') ?>"><span class="pcm-num"><?= $e($limitsText($p)) ?></span></td>
                        <td data-label="<?= __e('ppcl.analytics.c_status') ?>">
                            <?php if ($p['status'] === 'FAIL' && $p['override']): ?><span class="pcm-chip is-warn"><?= $e($statusText('FAIL')) ?> · <?= __e('ppcl.analytics.approved') ?></span>
                            <?php elseif ($p['status'] === 'FAIL'): ?><span class="pcm-chip is-err"><?= $e($statusText('FAIL')) ?></span>
                            <?php elseif ($p['status'] === 'PASS'): ?><span class="pcm-chip is-ok"><?= $e($statusText('PASS')) ?></span>
                            <?php else: ?><span class="pcm-chip"><?= $e($statusText($p['status'])) ?></span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</main>
<?php if ($chart !== null): ?>
<script type="application/json" id="ppclAnData" nonce="<?= WCC_CN ?>"><?= json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= wcc_asset('/js/chart.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
<?php endif; ?>
<script src="<?= wcc_asset('/js/ppcl-analytics.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
