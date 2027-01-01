<?php
/**
 * Production Performance - the catalog: the lines that report, the projects they run and the products with their
 * UPH range, and the two catalog syncs (products from Process Parameters, lines from the CMMS), each previewed
 * before it runs. Replaces the master-data part of the studio's Config tab.
 *
 *   /_ppr/catalog.php?tab=lines|projects|products   &q=   &edit=<id> | &new=1   &preview=cmms|ppcl
 *   products also: &project=<id> &status=active|inactive &page= &per=
 *
 * View: ppr.config.view or ppr.config.edit (inc/ppr.php). Every write: ppr.config.edit, POST + CSRF + PRG. The rules
 * (references, UPH range, CMMS link, audit names) are inc/ppr_setup.php's.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppr.config.view') && !can('ppr.config.edit')) { require_perm('ppr.config.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/ppr_setup.php';

$pdo = get_wcc_db_connection();
$canEdit = can('ppr.config.edit');
const PPR_CATALOG_TABS = ['lines', 'projects', 'products'];

/* ------------------------------------------------------------------ writes (PRG) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$canEdit) { require_perm('ppr.config.edit'); }
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor  = ppr_setup_actor();
    $action = (string)($_POST['action'] ?? '');
    $id     = (string)($_POST['id'] ?? '');
    $back   = (string)($_POST['back'] ?? '');
    if (!preg_match('#^/_ppr/catalog\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $back)) { $back = '/_ppr/catalog.php'; }
    $confirmed = (string)($_POST['confirm'] ?? '') === '1';
    $r = match ($action) {
        'line_save'      => ppr_setup_line_save($pdo, $_POST, $actor),
        'line_toggle'    => ppr_setup_line_toggle($pdo, $id, $actor),
        'line_delete'    => ppr_setup_line_delete($pdo, $id, $actor),
        'project_save'   => ppr_setup_project_save($pdo, $_POST, $actor),
        'project_toggle' => ppr_setup_project_toggle($pdo, $id, $actor),
        'project_delete' => ppr_setup_project_delete($pdo, $id, $actor),
        'product_save'   => ppr_setup_product_save($pdo, $_POST, $actor),
        'product_toggle' => ppr_setup_product_toggle($pdo, $id, $actor),
        'product_delete' => ppr_setup_product_delete($pdo, $id, $actor),
        /* a sync runs only from its preview: the preview's form is the one that sends confirm=1 */
        'sync_cmms'      => $confirmed ? ppr_setup_sync_cmms($pdo, $actor) : ppr_setup_fail(__('ppr.catalog.err_preview_first')),
        'sync_ppcl'      => $confirmed ? ppr_setup_sync_ppcl($pdo, $actor) : ppr_setup_fail(__('ppr.catalog.err_preview_first')),
        default          => ppr_setup_fail(__('ppr.setup.err_action')),
    };
    $_SESSION['ppr_notice'] = $r['ok'] ? ['ok', (string)($r['msg'] ?? '')] : ['err', (string)($r['error'] ?? '')];
    if (!$r['ok'] && str_ends_with($action, '_save')) {
        /* back to the form with what was typed */
        $_SESSION['ppr_form'] = $_POST;
        $tab = ['line_save' => 'lines', 'project_save' => 'projects', 'product_save' => 'products'][$action] ?? 'lines';
        header('Location: /_ppr/catalog.php?tab=' . $tab . '&' . ($id !== '' ? 'edit=' . rawurlencode($id) : 'new=1'));
        exit;
    }
    header('Location: ' . $back);
    exit;
}

/* ------------------------------------------------------------------ read */
$notice = $_SESSION['ppr_notice'] ?? null;
$form   = $_SESSION['ppr_form'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_form']);

$actor = ppr_setup_actor();
$tab = in_array($_GET['tab'] ?? '', PPR_CATALOG_TABS, true) ? (string)$_GET['tab'] : 'lines';
$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) > 100) { $q = mb_substr($q, 0, 100); }
$editId = (string)($_GET['edit'] ?? '');
if (!preg_match(PPR_SETUP_ID_RE, $editId)) { $editId = ''; }
$isNew = isset($_GET['new']);
$preview = (string)($_GET['preview'] ?? '');
$prodProject = (string)($_GET['project'] ?? '');
if (!preg_match(PPR_SETUP_ID_RE, $prodProject)) { $prodProject = ''; }
$prodStatus = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? (string)$_GET['status'] : '';
$pg = wcc_page_params(50);

/** the list URL of the current tab with its filters - where a row action comes back to */
$listArgs = ['tab' => $tab];
if ($q !== '') { $listArgs['q'] = $q; }
if ($tab === 'products') {
    if ($prodProject !== '') { $listArgs['project'] = $prodProject; }
    if ($prodStatus !== '') { $listArgs['status'] = $prodStatus; }
    if ($pg['page'] > 1) { $listArgs['page'] = $pg['page']; }
    if (isset($_GET['per'])) { $listArgs['per'] = $pg['all'] ? 'all' : $pg['per']; }
}
$listUrl = '/_ppr/catalog.php?' . http_build_query($listArgs, '', '&', PHP_QUERY_RFC3986);
$tabUrl = static fn(string $t, array $extra = []): string => '/_ppr/catalog.php?' . http_build_query(['tab' => $t] + $extra, '', '&', PHP_QUERY_RFC3986);

$lines = ppr_setup_lines($pdo, $actor, $tab === 'lines' ? $q : '');
$allProjects = $pdo->query('SELECT id, name, active FROM ppr_projects ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$counts = [
    'lines'    => $tab === 'lines' && $q !== '' ? count(ppr_setup_lines($pdo, $actor)) : count($lines),
    'projects' => count($allProjects),
    'products' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_products')->fetchColumn(),
];

$projects = $tab === 'projects' ? ppr_setup_projects($pdo, $q) : [];
$products = ['total' => 0, 'rows' => []];
if ($tab === 'products') {
    $products = ppr_setup_products($pdo, ['q' => $q, 'project' => $prodProject, 'status' => $prodStatus], $pg);
}
/* the sync of this tab, read-only: the lines tab syncs from the CMMS, projects and products from Process Parameters */
if ($tab === 'lines') {
    $c = ppr_setup_preview_cmms($pdo);
    $s = $c['stats'];
    $upd = [];
    foreach ($c['update'] as $u) {
        $upd[] = $u['name'] . ' — ' . ($u['changes'] === [] ? __('ppr.catalog.no_change')
            : implode(', ', array_map(static fn(string $ch): string => __('ppr.catalog.change_' . $ch), $u['changes'])));
    }
    $sv = ['title' => 'ppr.catalog.sync_cmms', 'preview' => 'cmms', 'action' => 'sync_cmms', 'note' => 'ppr.catalog.cmms_note',
        'available' => $c['available'], 'unavailable' => __('ppr.catalog.cmms_unavailable'),
        'status' => __('ppr.catalog.cmms_status', ['active' => $c['cmms_active'], 'lines' => $c['cmms_lines'], 'ppr' => $c['ppr_lines'], 'linked' => $c['from_cmms']]),
        'chips' => [['is-ok', __('ppr.catalog.n_add', ['n' => $s['inserted']])], ['is-info', __('ppr.catalog.n_update', ['n' => $s['updated']])],
                    [$s['deactivated'] > 0 ? 'is-warn' : '', __('ppr.catalog.n_deactivate', ['n' => $s['deactivated']])],
                    ['', __('ppr.catalog.n_skip', ['n' => $s['skipped']])], ['', __('ppr.catalog.n_stamp', ['n' => $s['stamped']])]],
        'lists' => [['ppr.catalog.list_add', $c['add']], ['ppr.catalog.list_update', $upd], ['ppr.catalog.list_deactivate', $c['deactivate']], ['ppr.catalog.list_skip', $c['skip']]],
        'nothing' => $s['inserted'] + $s['updated'] + $s['deactivated'] === 0];
} else {
    $c = ppr_setup_preview_ppcl($pdo);
    $s = $c['stats'];
    $sv = ['title' => 'ppr.catalog.sync_ppcl', 'preview' => 'ppcl', 'action' => 'sync_ppcl', 'note' => 'ppr.catalog.ppcl_note',
        'available' => $c['available'], 'unavailable' => __('ppr.catalog.ppcl_unavailable'),
        'status' => __('ppr.catalog.ppcl_status', ['projects' => $c['ppcl_projects'], 'products' => $c['ppcl_products'], 'ppr' => $c['ppr_products'], 'synced' => $c['from_ppcl']]),
        'chips' => [['is-ok', __('ppr.catalog.n_add_projects', ['n' => $s['projects']])], ['is-ok', __('ppr.catalog.n_add_products', ['n' => $s['products']])],
                    ['is-info', __('ppr.catalog.n_update', ['n' => $s['updated']])], ['', __('ppr.catalog.n_skip', ['n' => $s['skipped']])]],
        'lists' => [['ppr.catalog.list_add_projects', $c['add_projects']], ['ppr.catalog.list_update_projects', $c['update_projects']],
                    ['ppr.catalog.list_add_products', $c['add_products']], ['ppr.catalog.list_update_products', $c['update_products']],
                    ['ppr.catalog.list_skip_products', $c['skip']]],
        'nothing' => $s['projects'] + $s['products'] + $s['updated'] === 0];
}
$showPreview = $preview === $sv['preview'];

/* the add / edit form of the current tab */
$table = ['lines' => 'ppr_lines', 'projects' => 'ppr_projects', 'products' => 'ppr_products'][$tab];
$editRow = $canEdit && $editId !== '' ? ppr_setup_row($pdo, $table, $editId) : null;
/* what a refused save came back with - only this tab's own form (the session key is the module's, shared by pages) */
if (!is_array($form) || ($form['action'] ?? '') !== rtrim($tab, 's') . '_save') { $form = null; }
$showForm = $canEdit && ($editRow !== null || $isNew || is_array($form));
$f = is_array($form) ? $form : ($editRow ?? []);
if ($editRow !== null && !is_array($form) && $tab === 'products') {
    $f['uph_min'] = $editRow['target_uph_min'] !== null ? rtrim(rtrim((string)$editRow['target_uph_min'], '0'), '.') : '';
    $f['uph_max'] = $editRow['target_uph_max'] !== null ? rtrim(rtrim((string)$editRow['target_uph_max'], '0'), '.') : '';
}
$formId = (string)($f['id'] ?? '');
$cmmsLines = $showForm && $tab === 'lines' ? ppr_setup_cmms_lines($pdo) : [];

$page_title = __('ppr.page.catalog');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-setup.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$e = static fn(mixed $v): string => htmlspecialchars((string)(is_scalar($v) ? $v : ''), ENT_QUOTES, 'UTF-8');
$v = static fn(string $k): string => htmlspecialchars((string)(is_scalar($f[$k] ?? null) ? $f[$k] : ''), ENT_QUOTES, 'UTF-8');
$csrf = $e(wcc_csrf_token());
$num = static fn(mixed $x): string => $x === null || $x === '' ? '' : rtrim(rtrim(number_format((float)$x, 2, '.', ''), '0'), '.');
$newKey = ['lines' => 'ppr.catalog.new_line', 'projects' => 'ppr.catalog.new_project', 'products' => 'ppr.catalog.new_product'][$tab];

/** the status chip of a row */
$statusChip = static fn(mixed $active): string => (int)$active === 1
    ? '<span class="pcm-chip is-ok">' . __e('common.active') . '</span>'
    : '<span class="pcm-chip">' . __e('common.inactive') . '</span>';

/**
 * A row's actions: edit, deactivate / reactivate, delete (the server refuses a delete while anything uses the row).
 * Printed in template mode so the strict-CSP gate can parse the delete button's handler.
 */
$rowActions = static function (string $kind, string $id, mixed $active, string $confirmKey) use ($canEdit, $csrf, $e, $listUrl, $tabUrl, $tab): void {
    if (!$canEdit) { echo '—'; return; }
    ?>
    <a class="pill-btn pill-sm" href="<?= $e($tabUrl($tab, ['edit' => $id])) ?>"><?= __e('common.edit') ?></a>
    <form method="POST" action="/_ppr/catalog.php" class="pcm-inline-form">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $e($id) ?>"><input type="hidden" name="back" value="<?= $e($listUrl) ?>">
        <input type="hidden" name="action" value="<?= $e($kind) ?>_toggle">
        <button type="submit" class="pill-btn pill-sm"><?= __e((int)$active === 1 ? 'ppr.setup.deactivate' : 'ppr.setup.reactivate') ?></button>
    </form>
    <form method="POST" action="/_ppr/catalog.php" class="pcm-inline-form">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= $e($id) ?>"><input type="hidden" name="back" value="<?= $e($listUrl) ?>">
        <input type="hidden" name="action" value="<?= $e($kind) ?>_delete">
        <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa($confirmKey) ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
    </form>
    <?php
};

/** one list of names in a preview, capped */
$nameList = static function (string $titleKey, array $names) use ($e): string {
    if ($names === []) { return ''; }
    $shown = array_slice($names, 0, 100);
    $h = '<details class="ppr-sync-list"><summary>' . __e($titleKey, ['n' => count($names)]) . '</summary><ul>';
    foreach ($shown as $n) { $h .= '<li>' . $e($n) . '</li>'; }
    if (count($names) > count($shown)) { $h .= '<li class="pcm-empty">' . __e('ppr.catalog.and_more', ['n' => count($names) - count($shown)]) . '</li>'; }
    return $h . '</ul></details>';
};
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.catalog') ?></h1>
            <p><?= __e('ppr.catalog.intro') ?></p>
        </div>
        <?php if ($canEdit && !$showForm): ?><a class="pill-btn pill-success" href="<?= $e($tabUrl($tab, ['new' => 1])) ?>">+ <?= __e($newKey) ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <?php if (!$canEdit): ?><p class="pcm-empty ppr-setup-readonly"><?= __e('ppr.setup.read_only') ?></p><?php endif; ?>

    <nav class="wcc-tabs ppr-setup-tabs" aria-label="<?= __e('ppr.page.catalog') ?>">
        <?php foreach (PPR_CATALOG_TABS as $t): ?>
            <a class="wcc-tab<?= $t === $tab ? ' active' : '' ?>" href="<?= $e($tabUrl($t)) ?>"<?= $t === $tab ? ' aria-current="page"' : '' ?>><?= __e('ppr.catalog.tab_' . $t) ?> <span class="pcm-chip"><?= (int)$counts[$t] ?></span></a>
        <?php endforeach; ?>
    </nav>

    <?php /* ---------------------------------------------------------------- sync */ ?>
    <section class="pcm-panel ppr-sync" aria-labelledby="pprSync">
        <h2 id="pprSync"><?= __e($sv['title']) ?></h2>
        <p class="pcm-empty"><?= $e($sv['available'] ? $sv['status'] : $sv['unavailable']) ?></p>
        <?php if ($sv['available'] && !$showPreview): ?>
            <p><a class="pill-btn pill-info" href="<?= $e($tabUrl($tab, ['preview' => $sv['preview']])) ?>"><?= __e('ppr.catalog.preview') ?></a></p>
        <?php elseif ($sv['available']): ?>
            <div class="ppr-sync-preview" role="region" aria-labelledby="pprSyncPreview">
                <h3 id="pprSyncPreview"><?= __e('ppr.catalog.preview_title') ?></h3>
                <p class="ppr-sync-chips">
                    <?php foreach ($sv['chips'] as [$cls, $text]): ?><span class="pcm-chip<?= $cls !== '' ? ' ' . $cls : '' ?>"><?= $e($text) ?></span> <?php endforeach; ?>
                </p>
                <?php foreach ($sv['lists'] as [$key, $names]): ?><?= $nameList($key, $names) ?><?php endforeach; ?>
                <p class="pcm-empty"><?= __e($sv['note']) ?></p>
                <?php if ($sv['nothing']): ?><p class="pcm-empty"><strong><?= __e('ppr.catalog.nothing_to_sync') ?></strong></p><?php endif; ?>
                <div class="pcm-toolbar">
                    <?php if ($canEdit && !$sv['nothing']): ?>
                    <form method="POST" action="/_ppr/catalog.php" class="pcm-inline-form">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="<?= $e($sv['action']) ?>">
                        <input type="hidden" name="confirm" value="1">
                        <input type="hidden" name="back" value="<?= $e($tabUrl($tab)) ?>">
                        <button type="submit" class="pill-btn pill-success"><?= __e('ppr.catalog.run_sync') ?></button>
                    </form>
                    <?php endif; ?>
                    <a class="pill-btn" href="<?= $e($tabUrl($tab)) ?>"><?= __e($canEdit && !$sv['nothing'] ? 'btn.cancel' : 'btn.close') ?></a>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <?php /* ---------------------------------------------------------------- the form */ ?>
    <?php if ($showForm): ?>
    <section class="pcm-panel" aria-labelledby="pprCatForm">
        <h2 id="pprCatForm"><?= __e($formId !== '' ? 'ppr.catalog.edit_' . rtrim($tab, 's') : $newKey) ?></h2>
        <form method="POST" class="pcm-form" action="/_ppr/catalog.php">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="<?= $e(rtrim($tab, 's')) ?>_save">
            <input type="hidden" name="id" value="<?= $e($formId) ?>">
            <input type="hidden" name="back" value="<?= $e($tabUrl($tab)) ?>">
            <?php if ($tab === 'lines'): $curCmms = (string)($f['cmms_line_id'] ?? ''); $curProj = (string)($f['project_id'] ?? ''); ?>
                <label><?= __e('common.name') ?>
                    <input type="text" name="name" maxlength="255" required value="<?= $v('name') ?>"></label>
                <label><?= __e('ppr.catalog.f_code') ?>
                    <input type="text" name="code" maxlength="64" value="<?= $v('code') ?>">
                    <span class="hint"><?= __e('ppr.catalog.f_code_hint') ?></span></label>
                <label><?= __e('ppr.catalog.f_cmms_line') ?>
                    <select name="cmms_line_id">
                        <option value=""><?= __e('ppr.catalog.not_linked') ?></option>
                        <?php foreach ($cmmsLines as $c): $taken = $c['linked_to'] !== '' && $c['linked_to'] !== $formId; ?>
                            <option value="<?= $e($c['line_id']) ?>"<?= $c['line_id'] === $curCmms ? ' selected' : '' ?><?= $taken ? ' disabled' : '' ?>><?= $e(($c['workshop'] !== '' ? $c['workshop'] . ' · ' : '') . $c['name'] . ($taken ? ' — ' . __('ppr.catalog.linked_to', ['name' => $c['linked_name']]) : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint"><?= __e('ppr.catalog.f_cmms_line_hint') ?></span></label>
                <label><?= __e('ppr.catalog.f_project_lock') ?>
                    <select name="project_id">
                        <option value=""><?= __e('ppr.catalog.any_project') ?></option>
                        <?php foreach ($allProjects as $p): if ((int)$p['active'] !== 1 && (string)$p['id'] !== $curProj) { continue; } ?>
                            <option value="<?= $e($p['id']) ?>"<?= (string)$p['id'] === $curProj ? ' selected' : '' ?>><?= $e($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="hint"><?= __e('ppr.catalog.f_project_lock_hint') ?></span></label>
                <label><?= __e('ppr.setup.f_sort') ?>
                    <input type="number" name="sort_order" step="1" min="-999999" max="999999" value="<?= $v('sort_order') ?>">
                    <span class="hint"><?= __e('ppr.setup.f_sort_hint') ?></span></label>
            <?php elseif ($tab === 'projects'): ?>
                <label><?= __e('ppr.catalog.f_project_name') ?>
                    <input type="text" name="name" maxlength="255" required value="<?= $v('name') ?>">
                    <span class="hint"><?= __e('ppr.catalog.f_project_name_hint') ?></span></label>
                <label><?= __e('common.description') ?>
                    <input type="text" name="description" maxlength="2000" value="<?= $v('description') ?>"></label>
                <?php if (($editRow['source'] ?? '') === 'ppcl'): ?><p class="full pcm-empty"><?= __e('ppr.catalog.synced_hint') ?></p><?php endif; ?>
            <?php else: $curProj = (string)($f['project_id'] ?? $prodProject); ?>
                <label><?= __e('ppr.catalog.f_project') ?>
                    <select name="project_id" required>
                        <option value=""><?= __e('ppr.catalog.pick_project') ?></option>
                        <?php foreach ($allProjects as $p): ?>
                            <option value="<?= $e($p['id']) ?>"<?= (string)$p['id'] === $curProj ? ' selected' : '' ?>><?= $e($p['name']) ?><?= (int)$p['active'] !== 1 ? ' (' . __e('common.inactive') . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label><?= __e('ppr.catalog.f_product_name') ?>
                    <input type="text" name="name" maxlength="255" required value="<?= $v('name') ?>"></label>
                <label><?= __e('ppr.catalog.f_pn') ?>
                    <input type="text" name="code" maxlength="64" value="<?= $v('code') ?>"></label>
                <span aria-hidden="true"></span>
                <label><?= __e('ppr.catalog.f_uph_min') ?>
                    <input type="number" name="uph_min" min="0" max="1000000" step="any" value="<?= $v('uph_min') ?>"></label>
                <label><?= __e('ppr.catalog.f_uph_max') ?>
                    <input type="number" name="uph_max" min="0" max="1000000" step="any" value="<?= $v('uph_max') ?>"></label>
                <p class="full hint pcm-empty"><?= __e('ppr.catalog.f_uph_hint') ?></p>
                <?php if (($editRow['source'] ?? '') === 'ppcl'): ?><p class="full pcm-empty"><?= __e('ppr.catalog.synced_hint') ?></p><?php endif; ?>
            <?php endif; ?>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('btn.save') ?></button>
                <a class="pill-btn" href="<?= $e($tabUrl($tab)) ?>"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php /* ---------------------------------------------------------------- the list */ ?>
    <section class="pcm-panel" aria-labelledby="pprCatList">
        <h2 id="pprCatList"><?= __e('ppr.catalog.tab_' . $tab) ?> <span class="pcm-chip"><?= $tab === 'products' ? (int)$products['total'] : ($tab === 'lines' ? count($lines) : count($projects)) ?></span></h2>
        <form method="GET" action="/_ppr/catalog.php" class="pcm-toolbar">
            <input type="hidden" name="tab" value="<?= $e($tab) ?>">
            <input type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= __e('ppr.catalog.search_' . $tab) ?>" aria-label="<?= __e('ppr.catalog.search_' . $tab) ?>">
            <?php if ($tab === 'products'): ?>
                <select name="project" aria-label="<?= __e('ppr.catalog.f_project') ?>">
                    <option value=""><?= __e('ppr.catalog.all_projects') ?></option>
                    <?php foreach ($allProjects as $p): ?><option value="<?= $e($p['id']) ?>"<?= (string)$p['id'] === $prodProject ? ' selected' : '' ?>><?= $e($p['name']) ?></option><?php endforeach; ?>
                </select>
                <select name="status" aria-label="<?= __e('common.status') ?>">
                    <option value=""><?= __e('ppr.setup.any_status') ?></option>
                    <option value="active"<?= $prodStatus === 'active' ? ' selected' : '' ?>><?= __e('common.active') ?></option>
                    <option value="inactive"<?= $prodStatus === 'inactive' ? ' selected' : '' ?>><?= __e('common.inactive') ?></option>
                </select>
            <?php endif; ?>
            <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
        </form>

        <?php if ($tab === 'lines'): ?>
            <?php if ($lines === []): ?>
                <p class="pcm-empty"><?= __e($q !== '' ? 'ppr.setup.no_match' : 'ppr.catalog.lines_empty') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack">
                    <thead><tr>
                        <th><?= __e('ppr.catalog.c_line') ?></th>
                        <th><?= __e('ppr.catalog.f_cmms_line') ?></th>
                        <th><?= __e('ppr.catalog.f_project_lock') ?></th>
                        <th><?= __e('ppr.setup.f_sort') ?></th>
                        <th><?= __e('common.status') ?></th>
                        <th><?= __e('common.actions') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($lines as $l): ?>
                        <tr<?= (int)$l['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                            <td data-label="<?= __e('ppr.catalog.c_line') ?>"><strong><?= $e($l['name']) ?></strong>
                                <?php if ((string)($l['code'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= $e($l['code']) ?></span><?php endif; ?></td>
                            <td data-label="<?= __e('ppr.catalog.f_cmms_line') ?>"><?php if ((string)($l['cmms_line_id'] ?? '') !== ''): ?><?= $e($l['cmms_name'] ?? ('#' . $l['cmms_line_id'])) ?><?php if ((string)($l['workshop_name'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= $e($l['workshop_name']) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
                            <td data-label="<?= __e('ppr.catalog.f_project_lock') ?>"><?php if ((string)($l['project_id'] ?? '') !== ''): ?><?= $e($l['project_name'] ?? $l['project_id']) ?><?php if ($l['project_active'] !== null && (int)$l['project_active'] !== 1): ?> <span class="pcm-chip is-warn"><?= __e('common.inactive') ?></span><?php endif; ?><?php else: ?><span class="pcm-empty"><?= __e('ppr.catalog.any_project') ?></span><?php endif; ?></td>
                            <td data-label="<?= __e('ppr.setup.f_sort') ?>" class="pcm-num"><?= (int)$l['sort_order'] ?></td>
                            <td data-label="<?= __e('common.status') ?>"><?= $statusChip($l['active']) ?></td>
                            <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions"><?php $rowActions('line', (string)$l['id'], $l['active'], 'ppr.catalog.confirm_delete_line'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

        <?php elseif ($tab === 'projects'): ?>
            <?php if ($projects === []): ?>
                <p class="pcm-empty"><?= __e($q !== '' ? 'ppr.setup.no_match' : 'ppr.catalog.projects_empty') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack">
                    <thead><tr>
                        <th><?= __e('ppr.catalog.c_project') ?></th>
                        <th><?= __e('ppr.catalog.c_products') ?></th>
                        <th><?= __e('ppr.catalog.c_locked_lines') ?></th>
                        <th><?= __e('ppr.catalog.c_source') ?></th>
                        <th><?= __e('common.status') ?></th>
                        <th><?= __e('common.actions') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($projects as $p): ?>
                        <tr<?= (int)$p['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                            <td data-label="<?= __e('ppr.catalog.c_project') ?>"><strong><?= $e($p['name']) ?></strong>
                                <?php if ((string)($p['description'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= $e($p['description']) ?></span><?php endif; ?></td>
                            <td data-label="<?= __e('ppr.catalog.c_products') ?>" class="pcm-num"><a href="<?= $e($tabUrl('products', ['project' => (string)$p['id']])) ?>"><?= (int)$p['n_products'] ?></a></td>
                            <td data-label="<?= __e('ppr.catalog.c_locked_lines') ?>" class="pcm-num"><?= (int)$p['n_lines'] ?></td>
                            <td data-label="<?= __e('ppr.catalog.c_source') ?>"><span class="pcm-chip<?= ($p['source'] ?? '') === 'ppcl' ? ' is-info' : '' ?>"><?= __e(($p['source'] ?? '') === 'ppcl' ? 'ppr.catalog.source_ppcl' : 'ppr.catalog.source_manual') ?></span></td>
                            <td data-label="<?= __e('common.status') ?>"><?= $statusChip($p['active']) ?></td>
                            <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions"><?php $rowActions('project', (string)$p['id'], $p['active'], 'ppr.catalog.confirm_delete_project'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

        <?php else: ?>
            <?php if ($products['rows'] === []): ?>
                <p class="pcm-empty"><?= __e($q !== '' || $prodProject !== '' || $prodStatus !== '' ? 'ppr.setup.no_match' : 'ppr.catalog.products_empty') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
                <table class="data-table pcm-table pcm-stack">
                    <thead><tr>
                        <th><?= __e('ppr.catalog.c_product') ?></th>
                        <th><?= __e('ppr.catalog.f_project') ?></th>
                        <th><?= __e('ppr.catalog.c_uph') ?></th>
                        <th><?= __e('ppr.catalog.c_source') ?></th>
                        <th><?= __e('common.status') ?></th>
                        <th><?= __e('common.actions') ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($products['rows'] as $p): $min = $num($p['target_uph_min']); $max = $num($p['target_uph_max']); ?>
                        <tr<?= (int)$p['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                            <td data-label="<?= __e('ppr.catalog.c_product') ?>"><?php if ((string)($p['code'] ?? '') !== ''): ?><strong class="ppr-pn"><?= $e($p['code']) ?></strong><br><?php endif; ?><?= $e($p['name']) ?>
                                <?php if ((string)($p['family_name'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= $e($p['family_name']) ?></span><?php endif; ?></td>
                            <td data-label="<?= __e('ppr.catalog.f_project') ?>"><?= $e($p['project_name'] ?? '—') ?></td>
                            <td data-label="<?= __e('ppr.catalog.c_uph') ?>" class="pcm-num"><?= $min === '' && $max === '' ? '—' : $e(($min !== '' ? $min : '…') . ' – ' . ($max !== '' ? $max : '…')) ?></td>
                            <td data-label="<?= __e('ppr.catalog.c_source') ?>"><span class="pcm-chip<?= ($p['source'] ?? '') === 'ppcl' ? ' is-info' : '' ?>"><?= __e(($p['source'] ?? '') === 'ppcl' ? 'ppr.catalog.source_ppcl' : 'ppr.catalog.source_manual') ?></span></td>
                            <td data-label="<?= __e('common.status') ?>"><?= $statusChip($p['active']) ?></td>
                            <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions"><?php $rowActions('product', (string)$p['id'], $p['active'], 'ppr.catalog.confirm_delete_product'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= wcc_pager_html($pg, (int)$products['total'], 'products') ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
