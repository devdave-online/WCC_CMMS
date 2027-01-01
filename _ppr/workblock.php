<?php
/**
 * Production Performance - one WorkBlock, read-only: who opened and closed it, its totals, every hour with its
 * segments (runs, changeovers, downtime) and every scrap find. Reached from the Live board, the Reports list and the
 * Archive's exception snapshots. ppr.view; a snapshot (?exc=) also needs ppr.reports or ppr.supervise.
 *
 *   GET ?id=<log id>[&back=<a _ppr page>]      a live WorkBlock (open or closed)
 *   GET ?exc=<exception id>[&back=...]         the WorkBlock an exception snapshot holds
 *
 * Project scope as everywhere in PPR: a block outside the viewer's projects answers 404, as if it did not exist,
 * unless the viewer holds ppr.supervise. Nothing on this page writes; changes happen on the hour board.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.view');
$excId = trim((string)($_GET['exc'] ?? ''));
if ($excId !== '' && !can('ppr.supervise') && !can('ppr.reports')) {
    require_perm('ppr.supervise');
}
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';
require_once __DIR__ . '/../inc/ppr_reports.php';

$pdo   = get_wcc_db_connection();
$actor = ppr_current_user();
$scope = ppr_analytics_page_scope($actor);
$back  = (string)($_GET['back'] ?? '');
if (!preg_match('#^/_ppr/(dashboard|reports|archive|logging)\.php(\?[A-Za-z0-9_=&%.\-+]*)?$#', $back)) { $back = '/_ppr/dashboard.php'; }

$log = [];
$exception = null;
if ($excId !== '') {
    $snap = ppr_reports_exception($pdo, $excId);
    if ($snap !== null) { $exception = $snap['exception']; $log = $snap['log']; }
} else {
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id !== '' && strlen($id) <= 64) {
        $log = ppr_fetch_log($pdo, $id);
        if ($log && !empty($log['voided'])) { $log = []; }
    }
}
$projectOf = (string)($exception['projectId'] ?? $log['projectId'] ?? '');
$visible = $log !== [] && ($scope === null || ppr_user_can_project($actor, $projectOf));
if (!$visible) { http_response_code(404); }

$shiftName = '';
$lineCode = '';
$scrapEvents = [];
$dtCodes = [];
if ($visible) {
    $st = $pdo->prepare('SELECT name FROM ppr_shifts WHERE id = ?');
    $st->execute([(string)$log['shiftId']]);
    $shiftName = (string)($st->fetchColumn() ?: $log['shiftId']);
    $st = $pdo->prepare('SELECT code FROM ppr_lines WHERE id = ?');
    $st->execute([(string)$log['lineId']]);
    $lineCode = (string)($st->fetchColumn() ?: '');
    $scrapMap = ppr_scrap_code_map($pdo);
    $dtCodes = $pdo->query("SELECT id, code, name FROM ppr_reason_codes WHERE kind = 'downtime'")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC) ?: [];
    $scrapEvents = ppr_report_event_details($log['hours'] ?? [], $scrapMap)['scrap'];
}
$bandKey = static fn(string $b): string => in_array($b, ['behind', 'on', 'above'], true) ? $b : 'none';
/* a stop names its reason code; a segment saved with only the code id gets the code's words from ppr_reason_codes */
$dtReason = static function (array $seg) use ($dtCodes): string {
    $rc = $dtCodes[(string)($seg['codeId'] ?? '')] ?? null;
    $code = trim((string)($rc['code'] ?? $seg['code'] ?? ''));
    $name = trim((string)($rc['name'] ?? $seg['name'] ?? ''));
    if ($code !== '' && $name !== '' && $code !== $name) { return $code . ' · ' . $name; }
    return $name !== '' ? $name : ($code !== '' ? $code : __('ppr.workblock.no_reason'));
};
$prodLabel = static function (string $pid) use ($log): string {
    $p = $log['productMap'][$pid] ?? null;
    return is_array($p) ? (string)(($p['label'] ?? '') !== '' ? $p['label'] : $p['name']) : ($pid !== '' ? $pid : '—');
};

$page_title = __('ppr.workblock.title');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-reports.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$when = static fn(?string $s): string => ($s !== null && $s !== '' && strtotime($s)) ? wcc_date('j M Y, H:i', (int)strtotime($s)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <p><a class="pill-btn pill-sm" href="<?= $h($back) ?>">← <?= __e('ppr.workblock.back') ?></a></p>
<?php if (!$visible): ?>
    <header class="pcm-head"><h1><?= __e('ppr.workblock.title') ?></h1></header>
    <div class="pcm-notice is-err" role="status"><?= __e('ppr.workblock.not_found') ?></div>
<?php else:
    $status = $exception !== null ? 'exception' : ((string)$log['status'] === 'closed' ? 'closed' : 'open');
    $band = $bandKey((string)($log['band'] ?? ''));
    $good = $log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'];
?>
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= $h(trim(($lineCode !== '' ? $lineCode . ' · ' : '') . ($log['lineName'] ?? $log['lineId']))) ?></h1>
            <p><?= __e('ppr.workblock.subtitle', ['date' => wcc_date('j M Y', (int)strtotime((string)$log['businessDate'])), 'shift' => $shiftName]) ?></p>
        </div>
        <p>
            <span class="pcm-chip <?= $status === 'open' ? 'is-info' : ($status === 'closed' ? 'is-ok' : 'is-warn') ?>" data-status="<?= $status ?>"><?= __e('ppr.workblock.status.' . $status) ?></span>
            <span class="ppr-band is-<?= $band ?>" title="<?= __e('ppr.rpt.band_help') ?>"><?= __e('ppr.rpt.band.' . $band) ?></span>
        </p>
    </header>

    <?php if ($exception !== null): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppr.workblock.exception_note', [
            'reason' => (string)($exception['reason'] ?? ''), 'by' => (string)($exception['archivedByName'] ?? '—'), 'when' => $when((string)($exception['archivedAt'] ?? ''))]) ?></div>
    <?php elseif ($status === 'open'): ?>
        <p class="ppr-hint"><?= __e('ppr.workblock.open_note') ?></p>
    <?php endif; ?>

    <dl class="ppr-kpis">
        <div class="ppr-kpi" data-kpi="good" data-value="<?= $h($good) ?>"><dt><?= __e('ppr.rpt.good') ?></dt><dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($good)) ?></span>
            <span class="ppr-kpi-s"><?= $log['planQuantity'] !== null ? __e('ppr.workblock.of_plan', ['n' => ppr_analytics_num($log['planQuantity'])]) : __e('ppr.dashboard.k_output_noplan') ?></span></dd></div>
        <div class="ppr-kpi<?= (float)($log['scrapQuantity'] ?? 0) > 0 ? ' is-err' : '' ?>" data-kpi="scrap" data-value="<?= $h($log['scrapQuantity'] ?? 0) ?>"><dt><?= __e('ppr.rpt.scrap') ?></dt><dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($log['scrapQuantity'] ?? 0)) ?></span>
            <span class="ppr-kpi-s"><?= __e('ppr.workblock.rework', ['n' => ppr_analytics_num($log['reworkQuantity'] ?? 0)]) ?></span></dd></div>
        <div class="ppr-kpi"><dt><?= __e('ppr.dashboard.k_pace') ?></dt><dd><span class="ppr-kpi-v"><?= $h(ppr_analytics_num($log['uph'], 1)) ?></span>
            <span class="ppr-kpi-s"><?= __e('ppr.workblock.range', ['min' => ppr_analytics_num($log['targetUphMin'], 1), 'max' => ppr_analytics_num($log['targetUphMax'], 1)]) ?></span></dd></div>
        <div class="ppr-kpi"><dt><?= __e('ppr.workblock.net') ?></dt><dd><span class="ppr-kpi-v"><?= __e('ppr.rpt.hours', ['n' => ppr_analytics_num(($log['netSeconds'] ?? 0) / 3600, 2)]) ?></span>
            <span class="ppr-kpi-s"><?= __e('ppr.workblock.cycle', ['n' => ppr_analytics_num($log['cycleSeconds'], 1)]) ?></span></dd></div>
        <div class="ppr-kpi<?= (int)($log['downtimeSeconds'] ?? 0) > 0 ? ' is-warn' : '' ?>" data-kpi="downtime" data-value="<?= (int)($log['downtimeSeconds'] ?? 0) ?>"><dt><?= __e('ppr.rpt.downtime') ?></dt><dd><span class="ppr-kpi-v"><?= __e('ppr.rpt.min', ['n' => ppr_analytics_num((int)($log['downtimeSeconds'] ?? 0) / 60)]) ?></span>
            <span class="ppr-kpi-s"><?= __e('ppr.dashboard.k_changeover', ['n' => ppr_analytics_num((int)($log['changeoverSeconds'] ?? 0) / 60)]) ?></span></dd></div>
        <div class="ppr-kpi"><dt><?= __e('ppr.rpt.oee') ?></dt><dd><span class="ppr-kpi-v"><?= $log['oee'] !== null ? __e('ppr.rpt.pct', ['n' => ppr_analytics_num((float)$log['oee'] * 100)]) : '—' ?></span>
            <span class="ppr-kpi-s"><?= $log['oeeQuality'] !== null ? __e('ppr.workblock.quality', ['n' => ppr_analytics_num((float)$log['oeeQuality'] * 100)]) : '—' ?></span></dd></div>
    </dl>

    <section class="pcm-panel" aria-labelledby="pprWbFacts">
        <h2 id="pprWbFacts"><?= __e('ppr.workblock.facts') ?></h2>
        <dl class="pcm-facts">
            <dt><?= __e('ppr.rpt.project') ?></dt><dd><?= $h(($log['projectName'] ?? '') !== '' ? $log['projectName'] : ($log['projectId'] ?: '—')) ?></dd>
            <dt><?= __e('ppr.rpt.products') ?></dt><dd><ul class="ppr-products"><?php foreach (ppr_analytics_log_products($log) as $p): ?><li><?= $h($p['label']) ?> <span class="ppr-muted ppr-num">× <?= $h(ppr_analytics_num($p['qty'])) ?></span></li><?php endforeach; ?></ul></dd>
            <dt><?= __e('ppr.rpt.started') ?></dt><dd class="ppr-num"><?= $h($when($log['startAt'] ?? null)) ?></dd>
            <dt><?= __e('ppr.workblock.finished') ?></dt><dd class="ppr-num"><?= $h($when($log['endAt'] ?? null)) ?></dd>
            <dt><?= __e('ppr.workblock.opened_by') ?></dt><dd><?= $h($log['openedByName'] ?: '—') ?></dd>
            <dt><?= __e('ppr.workblock.signed_by') ?></dt><dd><?= ($log['signedByName'] ?? '') !== '' ? __e('ppr.workblock.signed_at', ['name' => (string)$log['signedByName'], 'when' => $when($log['signedAt'] ?? null)]) : '—' ?></dd>
            <dt><?= __e('ppr.workblock.remarks') ?></dt><dd><?= $h(($log['remarks'] ?? '') !== '' ? $log['remarks'] : '—') ?></dd>
            <?php if ((int)($log['overtimeHours'] ?? 0) > 0): ?><dt><?= __e('ppr.workblock.overtime') ?></dt><dd><?= $h(__n('ppr.workblock.overtime_n', (int)$log['overtimeHours'])) ?></dd><?php endif; ?>
        </dl>
    </section>

    <section class="pcm-panel" aria-labelledby="pprWbHours">
        <h2 id="pprWbHours"><?= __e('ppr.workblock.hours') ?> <span class="pcm-chip"><?= count($log['hours'] ?? []) ?></span></h2>
        <?php if (($log['hours'] ?? []) === []): ?>
            <p class="pcm-empty"><?= __e('ppr.workblock.no_hours') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table">
            <thead><tr>
                <th><?= __e('ppr.workblock.hour') ?></th>
                <th><?= __e('ppr.rpt.pace') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.good') ?></th>
                <th class="ppr-num"><?= __e('ppr.rpt.scrap') ?></th>
                <th><?= __e('ppr.workblock.events') ?></th>
                <th><?= __e('ppr.workblock.note') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($log['hours'] as $hr): if (!is_array($hr)) { continue; } $hb = $bandKey((string)($hr['band'] ?? '')); ?>
                <tr data-hour="<?= $h($hr['hourStart'] ?? '') ?>" data-band="<?= $hb ?>">
                    <td data-label="<?= __e('ppr.workblock.hour') ?>" class="ppr-num"><strong><?= $h(ppr_report_hour_label($hr)) ?></strong>
                        <?php if (!empty($hr['backfilled'])): ?><span class="ppr-sub"><?= __e('ppr.workblock.backfilled') ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('ppr.rpt.pace') ?>"><span class="ppr-band is-<?= $hb ?>"><?= __e('ppr.rpt.band.' . $hb) ?></span>
                        <span class="ppr-sub ppr-num"><?= __e('ppr.rpt.uph', ['n' => ppr_analytics_num($hr['uph'] ?? null, 1)]) ?></span></td>
                    <td data-label="<?= __e('ppr.rpt.good') ?>" class="ppr-num"><?= $h(ppr_analytics_num($hr['quantity'] ?? null)) ?></td>
                    <td data-label="<?= __e('ppr.rpt.scrap') ?>" class="ppr-num"><?= $h(ppr_analytics_num($hr['scrapQuantity'] ?? null)) ?></td>
                    <td data-label="<?= __e('ppr.workblock.events') ?>"><ul class="ppr-segs">
                    <?php foreach (ppr_hour_segments_from_raw($hr, (string)($hr['productId'] ?? '')) as $seg): $t = (string)($seg['type'] ?? 'run'); ?>
                        <?php if ($t === 'changeover'): ?>
                            <li class="ppr-seg-co"><?= __e('ppr.workblock.seg_co', ['n' => ppr_analytics_num((int)($seg['durationSec'] ?? 0) / 60, 1)]) ?></li>
                        <?php elseif ($t === 'downtime'): ?>
                            <li class="ppr-seg-dt"><?= __e('ppr.workblock.seg_dt', ['n' => ppr_analytics_num((int)($seg['durationSec'] ?? 0) / 60, 1),
                                'reason' => $dtReason($seg)]) ?><?php if (trim((string)($seg['note'] ?? '')) !== ''): ?> — <?= $h($seg['note']) ?><?php endif; ?></li>
                        <?php else: ?>
                            <li><?= __e('ppr.workblock.seg_run', ['pn' => $prodLabel((string)($seg['productId'] ?? '')), 'n' => ppr_analytics_num($seg['quantity'] ?? null)]) ?></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </ul></td>
                    <td data-label="<?= __e('ppr.workblock.note') ?>"><?= $h(($hr['note'] ?? '') !== '' ? $hr['note'] : '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pprWbScrap">
        <h2 id="pprWbScrap"><?= __e('ppr.workblock.scrap_finds') ?> <span class="pcm-chip<?= $scrapEvents ? ' is-err' : '' ?>"><?= count($scrapEvents) ?></span></h2>
        <?php if ($scrapEvents === []): ?>
            <p class="pcm-empty"><?= __e('ppr.workblock.no_scrap') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table">
            <thead><tr><th><?= __e('ppr.workblock.found_at') ?></th><th><?= __e('ppr.workblock.hour') ?></th><th><?= __e('ppr.rpt.product') ?></th><th><?= __e('ppr.workblock.scrap_type') ?></th><th><?= __e('ppr.workblock.note') ?></th></tr></thead>
            <tbody>
            <?php foreach ($scrapEvents as $e): ?>
                <tr data-scrap-find="1">
                    <td data-label="<?= __e('ppr.workblock.found_at') ?>" class="ppr-num"><?= $h($e['at'] !== '' ? $e['at'] : '—') ?></td>
                    <td data-label="<?= __e('ppr.workblock.hour') ?>" class="ppr-num"><?= $h($e['hour']) ?></td>
                    <td data-label="<?= __e('ppr.rpt.product') ?>"><?= $h($prodLabel((string)$e['productId'])) ?></td>
                    <td data-label="<?= __e('ppr.workblock.scrap_type') ?>"><?= $h(trim($e['code'] . ($e['name'] !== '' ? ' · ' . $e['name'] : '')) ?: __('ppr.workblock.uncategorised')) ?></td>
                    <td data-label="<?= __e('ppr.workblock.note') ?>"><?= $h($e['note'] !== '' ? $e['note'] : '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
</main>
</body>
</html>
