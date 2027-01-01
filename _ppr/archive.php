<?php
/**
 * Production Performance - Archive: the saved HTML shift reports (ppr-exports/) and the WorkBlock exception
 * snapshots. ppr.reports or ppr.supervise.
 *
 *   Reports    listed for ppr.reports (or ppr.data); deleting needs ppr.data - here AND in inc/ppr_reports.php,
 *              which api/ppr/reports.php uses too. Until the rebuild any ppr.reports holder could delete them.
 *   Exceptions ppr.supervise: list, open the snapshot read-only, delete for good (confirmed).
 *
 *   GET  ?q=<file name part>&page=&per=&xpage=
 *   POST action=delete files[]=<name>   |   action=purge exception=<id>     (PRG)
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppr.reports') && !can('ppr.supervise')) {
    require_perm('ppr.reports');
}
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';
require_once __DIR__ . '/../inc/ppr_reports.php';

$pdo   = get_wcc_db_connection();
$actor = ppr_current_user();
$canList   = can('ppr.reports') || can('ppr.data');
$canDelete = can('ppr.data');
$canExc    = can('ppr.supervise');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $back = (string)($_POST['back'] ?? '');
    if (!preg_match('#^/_ppr/archive\.php(\?[A-Za-z0-9_=&%.\-+]*)?$#', $back)) { $back = '/_ppr/archive.php'; }
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        require_perm('ppr.data');                       /* a forged form from a ppr.reports holder stops here */
        $files = array_values(array_filter(array_map('strval', is_array($_POST['files'] ?? null) ? $_POST['files'] : [])));
        $r = ppr_reports_delete($pdo, (array)$actor, ['files' => $files]);
        $_SESSION['ppr_notice'] = $r['ok']
            ? ['ok', __n('ppr.archive.deleted', count($r['data']['deleted']))]
            : ['err', __($r['status'] === 404 ? 'ppr.archive.err_missing' : ($r['status'] === 403 ? 'ppr.archive.err_perm' : 'ppr.archive.err_delete'))];
    } elseif ($action === 'purge') {
        require_perm('ppr.supervise');
        $r = ppr_reports_exception_purge($pdo, (array)$actor, (string)($_POST['exception'] ?? ''));
        $_SESSION['ppr_notice'] = $r['ok'] ? ['ok', __('ppr.archive.purged')] : ['err', __($r['status'] === 404 ? 'ppr.archive.err_exc_missing' : 'ppr.archive.err_purge')];
    }
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
unset($_SESSION['ppr_notice']);

/* ------------------------------------------------------------------ the reports on disk */
$pg = wcc_page_params(50);
$files = [];
$filesTotal = 0;
if ($canList) {
    $all = ppr_list_archived_reports();
    if ($pg['q'] !== '') {
        $all = array_values(array_filter($all, static fn($f) => stripos($f['file'], $pg['q']) !== false));
    }
    $filesTotal = count($all);
    $files = $pg['all'] ? $all : array_slice($all, $pg['offset'], $pg['per']);
}

/* ------------------------------------------------------------------ exception snapshots */
$xper = 50;
$xpage = max(1, (int)($_GET['xpage'] ?? 1));
$excRows = [];
$excTotal = 0;
if ($canExc) {
    [$excRows, $excTotal] = ppr_reports_exceptions($pdo, $xper, ($xpage - 1) * $xper);
}

$here = '/_ppr/archive.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
if (!preg_match('#^/_ppr/archive\.php(\?[A-Za-z0-9_=&%.\-+]*)?$#', $here)) { $here = '/_ppr/archive.php'; }

$page_title = __('ppr.page.archive');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-reports.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$csrf = $h(wcc_csrf_token());
$size = static fn(int $b): string => $b < 1024 ? __('ppr.archive.bytes', ['n' => $b])
    : ($b < 1048576 ? __('ppr.archive.kb', ['n' => number_format($b / 1024)]) : __('ppr.archive.mb', ['n' => number_format($b / 1048576, 1)]));
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.archive') ?></h1>
            <p><?= __e('ppr.archive.intro') ?></p>
        </div>
        <?php if (can('ppr.reports')): ?><a class="pill-btn pill-success" href="/_ppr/reports.php#pprBuild">+ <?= __e('ppr.archive.new_report') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h($notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($canList): ?>
    <section class="pcm-panel" aria-labelledby="pprArchFiles">
        <h2 id="pprArchFiles"><?= __e('ppr.archive.reports') ?> <span class="pcm-chip"><?= $filesTotal ?></span></h2>
        <form method="GET" action="/_ppr/archive.php" class="pcm-toolbar" role="search">
            <input type="search" name="q" value="<?= $h($pg['q']) ?>" placeholder="<?= __e('ppr.archive.search') ?>" aria-label="<?= __e('ppr.archive.search') ?>">
            <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
        </form>
        <?php if (!$canDelete): ?><p class="ppr-hint"><?= __e('ppr.archive.delete_needs') ?></p><?php endif; ?>
        <?php if ($files === []): ?>
            <p class="pcm-empty"><?= __e($pg['q'] !== '' ? 'ppr.archive.none_match' : 'ppr.archive.none') ?></p>
        <?php else: ?>
        <form method="POST" action="/_ppr/archive.php" id="pprArchDelete">
            <?php if ($canDelete): ?>
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="back" value="<?= $h($here) ?>">
            <?php endif; ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppr-table">
                <thead><tr>
                    <?php if ($canDelete): ?><th><span class="sr-only"><?= __e('ppr.reports.select') ?></span></th><?php endif; ?>
                    <th><?= __e('ppr.archive.file') ?></th>
                    <th><?= __e('ppr.archive.saved') ?></th>
                    <th class="ppr-num"><?= __e('ppr.archive.size') ?></th>
                    <th><?= __e('common.actions') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($files as $fl): $ts = (int)strtotime((string)$fl['mtime']); ?>
                    <tr data-file="<?= $h($fl['file']) ?>">
                        <?php if ($canDelete): ?><td data-label="<?= __e('ppr.reports.select') ?>"><input type="checkbox" name="files[]" value="<?= $h($fl['file']) ?>" aria-label="<?= __e('ppr.archive.select_one', ['file' => $fl['file']]) ?>"></td><?php endif; ?>
                        <td data-label="<?= __e('ppr.archive.file') ?>"><a href="<?= $h($fl['url']) ?>" target="_blank" rel="noopener"><code><?= $h($fl['file']) ?></code></a></td>
                        <td data-label="<?= __e('ppr.archive.saved') ?>" class="ppr-num"><?= $h(wcc_date('j M Y, H:i', $ts)) ?></td>
                        <td data-label="<?= __e('ppr.archive.size') ?>" class="ppr-num"><?= $h($size((int)$fl['bytes'])) ?></td>
                        <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions">
                            <a class="pill-btn pill-sm" href="<?= $h($fl['url']) ?>" target="_blank" rel="noopener"><?= __e('ppr.archive.open') ?></a>
                            <?php if ($canDelete): ?>
                            <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>"
                                    data-on-click="wccConfirmSubmit('pprDel<?= substr(md5((string)$fl['file']), 0, 10) ?>', <?= __jsa('ppr.archive.confirm_one', ['file' => $fl['file']]) ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php if ($canDelete): ?>
            <div class="ppr-wb-actions">
                <span class="grow"></span>
                <button type="button" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('pprArchDelete', <?= __jsa('ppr.archive.confirm_many') ?>, <?= __jsa('ppr.archive.delete_selected') ?>)"><?= __e('ppr.archive.delete_selected') ?></button>
            </div>
            <?php endif; ?>
        </form>
        <?php if ($canDelete): foreach ($files as $fl): ?>
            <form method="POST" action="/_ppr/archive.php" id="pprDel<?= substr(md5((string)$fl['file']), 0, 10) ?>" hidden>
                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="back" value="<?= $h($here) ?>">
                <input type="hidden" name="files[]" value="<?= $h($fl['file']) ?>">
            </form>
        <?php endforeach; endif; ?>
        <?= wcc_pager_html($pg, $filesTotal, 'reports') ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($canExc): ?>
    <section class="pcm-panel" aria-labelledby="pprArchExc">
        <h2 id="pprArchExc"><?= __e('ppr.archive.exceptions') ?> <span class="pcm-chip"><?= $excTotal ?></span></h2>
        <p class="ppr-hint"><?= __e('ppr.archive.exceptions_intro') ?></p>
        <?php if ($excRows === []): ?>
            <p class="pcm-empty"><?= __e('ppr.archive.exceptions_none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table">
            <thead><tr>
                <th><?= __e('ppr.rpt.date') ?></th>
                <th><?= __e('ppr.rpt.line') ?></th>
                <th><?= __e('ppr.rpt.project') ?></th>
                <th><?= __e('ppr.archive.was') ?></th>
                <th><?= __e('ppr.archive.reason') ?></th>
                <th><?= __e('ppr.archive.by') ?></th>
                <th><?= __e('common.actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($excRows as $x): $ats = strtotime((string)$x['archivedAt']); ?>
                <tr data-exception="<?= $h($x['id']) ?>">
                    <td data-label="<?= __e('ppr.rpt.date') ?>" class="ppr-num"><?= $x['businessDate'] ? $h(wcc_date('j M Y', (int)strtotime((string)$x['businessDate']))) : '—' ?></td>
                    <td data-label="<?= __e('ppr.rpt.line') ?>"><?= $h(trim(($x['lineCode'] !== '' ? $x['lineCode'] . ' · ' : '') . ($x['lineName'] !== '' ? $x['lineName'] : (string)$x['lineId']))) ?></td>
                    <td data-label="<?= __e('ppr.rpt.project') ?>"><?= $h($x['projectName'] !== '' ? $x['projectName'] : ((string)$x['projectId'] ?: '—')) ?></td>
                    <td data-label="<?= __e('ppr.archive.was') ?>"><span class="pcm-chip"><?= __e(in_array($x['status'], ['open', 'closed'], true) ? 'ppr.workblock.status.' . $x['status'] : 'ppr.archive.status_other') ?></span></td>
                    <td data-label="<?= __e('ppr.archive.reason') ?>"><?= $h($x['reason'] !== '' ? $x['reason'] : '—') ?></td>
                    <td data-label="<?= __e('ppr.archive.by') ?>"><?= $h($x['archivedByName'] !== '' ? $x['archivedByName'] : '—') ?>
                        <span class="ppr-sub ppr-num"><?= $ats ? $h(wcc_date('j M Y, H:i', (int)$ats)) : '' ?></span></td>
                    <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions">
                        <a class="pill-btn pill-sm" href="/_ppr/workblock.php?<?= $h(http_build_query(['exc' => $x['id'], 'back' => $here])) ?>"><?= __e('ppr.archive.view') ?></a>
                        <form method="POST" action="/_ppr/archive.php" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="purge">
                            <input type="hidden" name="back" value="<?= $h($here) ?>">
                            <input type="hidden" name="exception" value="<?= $h($x['id']) ?>">
                            <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppr.archive.confirm_purge') ?>, <?= __jsa('ppr.archive.purge') ?>)"><?= __e('ppr.archive.purge') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($excTotal > $xper): $q = $_GET; ?>
            <p class="pcm-toolbar">
                <?php if ($xpage > 1): $q['xpage'] = $xpage - 1; ?><a class="pill-btn pill-sm" href="/_ppr/archive.php?<?= $h(http_build_query($q)) ?>">← <?= __e('ppr.archive.newer') ?></a><?php endif; ?>
                <span class="ppr-muted"><?= __e('ppr.archive.x_page', ['page' => $xpage, 'pages' => (int)ceil($excTotal / $xper)]) ?></span>
                <?php if ($xpage * $xper < $excTotal): $q['xpage'] = $xpage + 1; ?><a class="pill-btn pill-sm" href="/_ppr/archive.php?<?= $h(http_build_query($q)) ?>"><?= __e('ppr.archive.older') ?> →</a><?php endif; ?>
            </p>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</main>
<?= $canList ? wcc_pager_script($pg, $filesTotal) : '' ?>
</body>
</html>
