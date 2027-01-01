<?php
/**
 * Process Parameters (PPCL) - the register of registered checklists: search, filter, open, export (rebuild of
 * 2026-10-13; replaces the studio's Records tab, which filtered a copy of up to 2,000 records kept in the browser).
 *
 *   /_ppcl/records.php?q=..&status=PASS|FAIL|N/A&line=<id>&from=YYYY-MM-DD&to=YYYY-MM-DD&voided=1&over=1
 *                            over=1: only the registrations above the expected rate (OP-12, inc/ppcl_overrate.php)
 *   ...&export=csv|xlsx      the same filter as a file, one row per parameter result, at most 5,000 records
 *
 * Every holder of ppcl.records.view or ppcl.execute reads every record (the API's rule). Logic: inc/ppcl_records.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.records.view') && !can('ppcl.execute')) { require_perm('ppcl.records.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_records.php';
require_once __DIR__ . '/../inc/ppcl_overrate.php';
require_once __DIR__ . '/../inc/pagination.php';

$pdo   = get_wcc_db_connection();
$actor = ppcl_current_user();
$pg    = wcc_page_params(25);
$f     = ppcl_records_filters($_GET, $pg['q']);
/* "over the expected rate" only (0064 over_rate) - kept beside the register's own filters */
$overOnly = !empty($_GET['over']) && ppcl_rate_has_column($pdo);
/* the filter as a query string, for the export links and the "back to the list" link of a record */
$filterQs = http_build_query(array_filter([
    'q' => $f['q'], 'status' => $f['status'], 'line' => $f['line'], 'from' => $f['from'], 'to' => $f['to'], 'voided' => $f['voided'] ? '1' : '',
    'process' => $f['process'], 'product' => $f['product'], 'over' => $overOnly ? '1' : '',
], static fn($v) => $v !== ''));

/* ---- exports: the current filter, server-side ---- */
$export = (string)($_GET['export'] ?? '');
if ($export === 'csv' || $export === 'xlsx') {
    @set_time_limit(300);
    $ids = $overOnly ? ppcl_rate_export_ids($pdo, $f, PPCL_RECORDS_EXPORT_CAP) : ppcl_records_export_ids($pdo, $f, PPCL_RECORDS_EXPORT_CAP);
    $header = ppcl_records_export_header();
    $file = 'ppcl-records-' . date('Y-m-d') . '.' . $export;
    $nRec = 0;
    $nRows = 0;
    if ($export === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo "\xEF\xBB\xBF", ppcl_csv_line($header);
        foreach (ppcl_records_export_records($pdo, $ids) as $recRows) {
            foreach ($recRows as $r) { echo ppcl_csv_line($r); }
            $nRec++;
            $nRows += count($recRows);
        }
    } else {
        require_once __DIR__ . '/../inc/xlsx.php';
        $rows = [$header];
        foreach (ppcl_records_export_records($pdo, $ids) as $recRows) {
            if ($nRec > 0 && $nRows + count($recRows) > PPCL_RECORDS_XLSX_ROW_CAP) { break; }   /* memory: stop at a record boundary */
            foreach ($recRows as $r) { $rows[] = ppcl_records_xlsx_row($r); }
            $nRec++;
            $nRows += count($recRows);
        }
        $bin = wcc_xlsx_write($rows, 'PPCL records');
        unset($rows);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $bin;
    }
    try {
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? ($_SESSION['user_id'] ?? null), 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            'action' => 'record.export', 'entityType' => 'record', 'entityId' => '', 'entityLabel' => strtoupper($export),
            'summary' => ($actor['username'] ?? 'user') . ' exported ' . $nRec . ' record(s), ' . $nRows . ' row(s) as ' . strtoupper($export),
            'meta' => ['format' => $export, 'records' => $nRec, 'rows' => $nRows, 'filter' => $f + ['overRateOnly' => $overOnly]],
        ]);
    } catch (Throwable $e) { /* the file is already sent; a lost audit row must not turn it into an error page */ }
    exit;
}

$notice = $_SESSION['ppcl_notice'] ?? null;
unset($_SESSION['ppcl_notice']);

$total = $overOnly ? ppcl_rate_records_count($pdo, $f) : ppcl_records_count($pdo, $f);
$rows  = $overOnly ? ppcl_rate_records_list($pdo, $f, wcc_limit_clause($pg)) : ppcl_records_list($pdo, $f, wcc_limit_clause($pg));
$flagged = ppcl_rate_flagged_ids($pdo, array_map(static fn(array $r): string => (string)$r['id'], $rows));
$lines = ppcl_records_lines($pdo);
if ($f['line'] !== '' && !isset($lines[$f['line']])) { $lines[$f['line']] = $f['line']; }
$back  = '/_ppcl/records.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . (string)$_SERVER['QUERY_STRING'] : '');
$e     = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$when  = static fn(string $iso): string => $iso !== '' && strtotime($iso) !== false ? wcc_date('j M Y H:i', (int)strtotime($iso)) : ($iso !== '' ? $iso : '—');

$page_title = __('ppcl.page.records');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-records.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide ppcl-rec">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppcl.page.records') ?></h1>
            <p><?= __e('ppcl.records.intro') ?></p>
        </div>
        <div class="pcm-row-actions">
            <a class="pill-btn pill-info" href="/_ppcl/records.php?<?= $e($filterQs . ($filterQs !== '' ? '&' : '') . 'export=csv') ?>">⬇ <?= __e('ppcl.records.export_csv') ?></a>
            <a class="pill-btn pill-info" href="/_ppcl/records.php?<?= $e($filterQs . ($filterQs !== '' ? '&' : '') . 'export=xlsx') ?>">⬇ <?= __e('ppcl.records.export_xlsx') ?></a>
        </div>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <form method="GET" action="/_ppcl/records.php" class="pcm-toolbar ppcl-rec-filters">
        <input type="search" name="q" maxlength="100" value="<?= $e($f['q']) ?>" placeholder="<?= __e('ppcl.records.search_ph') ?>" aria-label="<?= __e('ppcl.records.search_ph') ?>">
        <select name="status" aria-label="<?= __e('ppcl.records.c_status') ?>">
            <option value=""><?= __e('ppcl.records.all_statuses') ?></option>
            <?php foreach (PPCL_RECORDS_STATUSES as $s): ?><option value="<?= $e($s) ?>"<?= $f['status'] === $s ? ' selected' : '' ?>><?= __e('ppcl.records.st.' . ($s === 'N/A' ? 'na' : strtolower($s))) ?></option><?php endforeach; ?>
        </select>
        <select name="line" aria-label="<?= __e('ppcl.records.c_line') ?>">
            <option value=""><?= __e('ppcl.records.all_lines') ?></option>
            <?php foreach ($lines as $lid => $label): ?><option value="<?= $e($lid) ?>"<?= $f['line'] === (string)$lid ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
        </select>
        <label class="ppcl-rec-date"><?= __e('ppcl.records.from') ?> <input type="date" name="from" value="<?= $e($f['from']) ?>"></label>
        <label class="ppcl-rec-date"><?= __e('ppcl.records.to') ?> <input type="date" name="to" value="<?= $e($f['to']) ?>"></label>
        <label class="check"><input type="checkbox" name="voided" value="1"<?= $f['voided'] ? ' checked' : '' ?>> <?= __e('ppcl.records.include_voided') ?></label>
        <label class="check"><input type="checkbox" name="over" value="1"<?= $overOnly ? ' checked' : '' ?>> <?= __e('ppcl.records.over_rate_only') ?></label>
        <?php if ($pg['per'] !== 25 || $pg['all']): ?><input type="hidden" name="per" value="<?= $pg['all'] ? 'all' : (int)$pg['per'] ?>"><?php endif; ?>
        <?php /* an exact configuration/product from a Coverage link stays in the filter, visible and removable */
        foreach (['process', 'product'] as $idKey): if ($f[$idKey] !== ''): ?>
            <input type="hidden" name="<?= $idKey ?>" value="<?= $e($f[$idKey]) ?>">
            <a class="pcm-chip is-info" href="/_ppcl/records.php?<?= $e(http_build_query(array_filter(['q' => $f['q'], 'status' => $f['status'], 'line' => $f['line'], 'from' => $f['from'], 'to' => $f['to'], 'voided' => $f['voided'] ? '1' : '', 'over' => $overOnly ? '1' : '', $idKey === 'process' ? 'product' : 'process' => $f[$idKey === 'process' ? 'product' : 'process']], static fn($v) => $v !== ''))) ?>"><?= __e('ppcl.records.only_' . $idKey) ?> ✕</a>
        <?php endif; endforeach; ?>
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.records.apply') ?></button>
        <?php if ($filterQs !== ''): ?><a class="pill-btn" href="/_ppcl/records.php"><?= __e('ppcl.records.clear') ?></a><?php endif; ?>
    </form>

    <?php if ($total > PPCL_RECORDS_EXPORT_CAP): ?>
        <div class="pcm-notice is-err" role="status"><?= __e('ppcl.records.export_capped', ['n' => number_format($total), 'cap' => number_format(PPCL_RECORDS_EXPORT_CAP)]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclRecList">
        <h2 id="ppclRecList"><?= __e('ppcl.records.list') ?> <span class="pcm-chip"><?= (int)$total ?></span></h2>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e($filterQs !== '' ? 'ppcl.records.none_match' : 'ppcl.records.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppcl-rec-table">
                <thead><tr>
                    <th><?= __e('ppcl.records.c_number') ?></th>
                    <th><?= __e('ppcl.records.c_completed') ?></th>
                    <th><?= __e('ppcl.records.c_line') ?></th>
                    <th><?= __e('ppcl.records.c_config') ?></th>
                    <th><?= __e('ppcl.records.c_batch') ?></th>
                    <th><?= __e('ppcl.records.c_filled_by') ?></th>
                    <th><?= __e('ppcl.records.c_status') ?></th>
                    <th><?= __e('ppcl.records.c_sets') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $void = (int)$r['voided'] === 1;
                    $st = (string)($r['overall_status'] ?? '');
                    $path = ppcl_records_row_path($r);
                    $lineLabel = (string)($r['production_line_name'] ?? '');
                    if ((string)($r['line_code'] ?? '') !== '') { $lineLabel .= ($lineLabel !== '' ? ' ' : '') . '(' . (string)$r['line_code'] . ')'; }
                    $href = '/_ppcl/record.php?id=' . rawurlencode((string)$r['id']) . '&back=' . rawurlencode($back);
                ?>
                    <tr<?= $void ? ' class="is-inactive"' : '' ?>>
                        <td data-label="<?= __e('ppcl.records.c_number') ?>"><a class="ppcl-rec-no" href="<?= $e($href) ?>"><?= $e($r['record_number']) ?></a></td>
                        <td data-label="<?= __e('ppcl.records.c_completed') ?>"><span class="pcm-num"><?= $e($when((string)($r['completed_at'] ?? ''))) ?></span></td>
                        <td data-label="<?= __e('ppcl.records.c_line') ?>"><?= $lineLabel !== '' ? $e($lineLabel) : '—' ?></td>
                        <td data-label="<?= __e('ppcl.records.c_config') ?>"><strong><?= $e((string)($r['process_name'] ?? '') !== '' ? $r['process_name'] : '—') ?></strong>
                            <?php if ($path !== '' && $path !== (string)($r['process_name'] ?? '')): ?><br><span class="pcm-empty ppcl-rec-path"><?= $e($path) ?></span><?php endif; ?></td>
                        <td data-label="<?= __e('ppcl.records.c_batch') ?>"><?= (string)($r['batch_or_lot'] ?? '') !== '' ? $e($r['batch_or_lot']) : '—' ?></td>
                        <td data-label="<?= __e('ppcl.records.c_filled_by') ?>"><?= (string)($r['filled_by'] ?? '') !== '' ? $e($r['filled_by']) : '—' ?></td>
                        <td data-label="<?= __e('ppcl.records.c_status') ?>">
                            <?php if ($void): ?><span class="pcm-chip is-warn"><?= __e('ppcl.records.voided') ?></span>
                            <?php elseif ($st === 'PASS'): ?><span class="pcm-chip is-ok"><?= __e('ppcl.records.st.pass') ?></span>
                            <?php elseif ($st === 'FAIL'): ?><span class="pcm-chip is-err"><?= __e('ppcl.records.st.fail') ?></span>
                            <?php else: ?><span class="pcm-chip"><?= $st === 'N/A' ? __e('ppcl.records.st.na') : $e($st !== '' ? $st : '—') ?></span><?php endif; ?>
                            <?php if (isset($flagged[(string)$r['id']])): ?><br><span class="pcm-chip is-warn ppcl-rec-overchip" data-over-rate="1"><?= __e('ppcl.records.over_rate') ?></span><?php endif; ?>
                        </td>
                        <td data-label="<?= __e('ppcl.records.c_sets') ?>" class="pcm-num"><?= ppcl_records_row_sets($r) ?>
                            <?php if (is_numeric($r['param_count'] ?? null)): ?><span class="pcm-empty"> · <?= $e(__n('ppcl.records.n_params', (int)$r['param_count'])) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= wcc_pager_html($pg, $total, 'records') ?>
        <?php endif; ?>
        <p class="pcm-empty ppcl-rec-hint"><?= __e('ppcl.records.export_hint', ['cap' => number_format(PPCL_RECORDS_EXPORT_CAP), 'rows' => number_format(PPCL_RECORDS_XLSX_ROW_CAP)]) ?></p>
    </section>
</main>
</body>
</html>
