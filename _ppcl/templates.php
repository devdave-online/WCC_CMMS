<?php
/**
 * Process Parameters (PPCL) - the template library: reusable parameter sets a configuration starts from, and the
 * two ways of making configurations in bulk. Rebuild of 2026-10-13 (the studio's Templates tab and clone manager).
 *
 *   /_ppcl/templates.php                    the list (search)
 *   /_ppcl/templates.php?new=1              a new template
 *   /_ppcl/templates.php?id=<template id>   one template: details, sets and parameters (the same editor as a configuration)
 *   /_ppcl/templates.php?apply=<id>         "Apply to products": a new configuration from the template under each chosen product
 *   /_ppcl/templates.php?copy=1&source=<product id>[&cfg=<process id>]
 *                                           "Copy a configuration to other products" (the studio's clone manager)
 *
 * ppcl.config.view or ppcl.config.edit to look; ppcl.config.edit to change, apply and copy; ppcl.config.delete to
 * delete a template - never one a configuration was made from. Rules and the stored shape: inc/ppcl_params.php.
 * "Sign off the record" (OP-12, 0064) is set with the template's details and copied to every configuration made from it.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.config.view') && !can('ppcl.config.edit')) { require_perm('ppcl.config.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/error.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_params.php';

$pdo       = get_wcc_db_connection();
$canEdit   = can('ppcl.config.edit');
$canDelete = can('ppcl.config.delete');
$getStr    = static fn(string $k): string => is_string($_GET[$k] ?? null) ? trim((string)$_GET[$k]) : '';
$postStr   = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim((string)$_POST[$k]) : '';
$base      = '/_ppcl/templates.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = $postStr('action');
    if ($action === 'tmpl.delete') {
        if (!$canDelete) { require_perm('ppcl.config.delete'); }
    } elseif (!$canEdit) {
        require_perm('ppcl.config.edit');
    }
    $actor = ppcl_params_actor($pdo, (int)$_SESSION['user_id']);
    $rev   = ctype_digit($postStr('rev')) ? (int)$postStr('rev') : -1;
    $back  = $base;

    if ($action === 'tmpl.create') {
        $r = ppcl_tmpl_create($pdo, $actor, $_POST);
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', __('ppcl.templates.created')];
            $back = $base . '?id=' . rawurlencode((string)$r['id']);
        } else {
            $_SESSION['ppcl_notice'] = ['err', (string)$r['error']];
            $_SESSION['ppcl_form'] = $_POST;
            $back = $base . '?new=1';
        }
    } elseif ($action === 'tmpl.delete') {
        $tid = $postStr('tid');
        $r = ppcl_tmpl_delete($pdo, $actor, $tid);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.templates.deleted')] : ['err', (string)$r['error']];
        $back = $r['ok'] ? $base : $base . '?id=' . rawurlencode($tid);
    } elseif ($action === 'tmpl.apply') {
        $tid = $getStr('apply');
        $r = ppcl_tmpl_apply($pdo, $actor, $tid, $rev, is_array($_POST['products'] ?? null) ? $_POST['products'] : [],
            is_array($_POST['lines'] ?? null) ? $_POST['lines'] : []);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __n('ppcl.templates.applied', count($r['created']))] : ['err', (string)$r['error']];
        $back = $r['ok'] ? $base . '?id=' . rawurlencode($tid) : $base . '?apply=' . rawurlencode($tid);
    } elseif ($action === 'cfg.copy') {
        $src = $getStr('source');
        $r = ppcl_cfg_copy($pdo, $actor, $src, is_array($_POST['configs'] ?? null) ? $_POST['configs'] : [],
            is_array($_POST['targets'] ?? null) ? $_POST['targets'] : [], !empty($_POST['copy_lines']));
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __n('ppcl.templates.copied', count($r['created']))] : ['err', (string)$r['error']];
        $back = $base . '?copy=1&source=' . rawurlencode($src);
    } else {
        $tid = $getStr('id');
        $back = $base . '?id=' . rawurlencode($tid);
        if ($action === 'tmpl.meta') {
            $r = ppcl_tmpl_update_meta($pdo, $actor, $tid, $rev, $_POST);
        } elseif (in_array($action, ['set.create', 'set.update', 'set.move', 'set.delete', 'param.save', 'param.move', 'param.delete'], true)) {
            $r = ppcl_params_mutate($pdo, 'template', $tid, $rev, $actor, static fn(array $m): array => ppcl_params_edit($m, $action, $_POST));
        } else {
            $r = ['ok' => false, 'error' => __('ppcl.params.err_action'), 'changed' => false, 'revision' => 0, 'anchor' => ''];
        }
        $anchor = $r['anchor'] !== '' ? '#' . rawurlencode((string)$r['anchor']) : '';
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = $r['changed'] ? ['ok', __('ppcl.templates.saved', ['rev' => $r['revision']])] : ['ok', __('ppcl.params.unchanged')];
            $back .= $anchor;
        } else {
            $_SESSION['ppcl_notice'] = ['err', (string)$r['error']];
            $_SESSION['ppcl_form'] = $_POST;
            if ($action === 'param.save') {
                $pid = $postStr('param_id');
                $back .= ($pid !== '' ? '&param=' . rawurlencode($pid) : '&add=' . rawurlencode($postStr('set_id'))) . '#ppclParamForm';
            } elseif ($action === 'set.update') {
                $back .= '&set=' . rawurlencode($postStr('set_id')) . $anchor;
            } else {
                $back .= $anchor;
            }
        }
    }
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$form   = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_form']);
$form = is_array($form) ? $form : null;

/* which view */
$view = 'list';
$tmpl = null;
if ($getStr('apply') !== '') {
    $view = 'apply';
} elseif ($getStr('copy') !== '') {
    $view = 'copy';
} elseif ($getStr('new') !== '') {
    $view = 'new';
} elseif ($getStr('id') !== '') {
    $view = 'detail';
}
if (in_array($view, ['apply', 'copy', 'new'], true) && !$canEdit) { require_perm('ppcl.config.edit'); }
if ($view === 'apply' || $view === 'detail') {
    $tmpl = ppcl_tmpl_get($pdo, $view === 'apply' ? $getStr('apply') : $getStr('id'));
    if ($tmpl === null) { wcc_user_error(__('ppcl.templates.not_found'), '', 404); }
}

$h = static fn(mixed $s): string => htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES, 'UTF-8');
$csrf = $h(wcc_csrf_token());

$list = ['rows' => [], 'total' => 0];
$pg = wcc_page_params(50);
if ($view === 'list') { $list = ppcl_tmpl_list($pdo, $pg); }
$pq = $getStr('pq');
$catalog = in_array($view, ['apply', 'copy'], true) ? ppcl_products_catalog($pdo, $pq) : [];
$lineGroups = [];
if ($view === 'apply') {
    foreach ($pdo->query('SELECT l.id, l.name, l.code, b.id AS bid, b.name AS bname FROM ppcl_s_production_lines l
                            JOIN ppcl_s_buildings b ON b.id = l.building_id WHERE l.active = 1 ORDER BY b.name, l.name, l.id')->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lineGroups[(string)$l['bname']][] = $l;
    }
}
$copySource = $view === 'copy' ? $getStr('source') : '';
$copyConfigs = $copySource !== '' ? ppcl_product_configs($pdo, $copySource) : [];
$copyPick = $getStr('cfg');
$sourceProducts = $view === 'copy' ? array_values(array_filter(ppcl_products_catalog($pdo), static fn(array $p): bool => $p['configs'] > 0)) : [];
$sourceName = '';
foreach ($sourceProducts as $sp) { if ($sp['id'] === $copySource) { $sourceName = $sp['name']; } }

require_once __DIR__ . '/param_editor.php';
$page_title = $tmpl !== null ? (string)$tmpl['row']['name'] . ' · ' . __('ppcl.page.templates') : __('ppcl.page.templates');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-config.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap ppcl-config">
<?php if ($view === 'list'): ?>
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppcl.page.templates') ?></h1>
            <p><?= __e('ppcl.templates.intro') ?></p>
        </div>
        <?php if ($canEdit): ?>
        <div class="pcm-row-actions">
            <a class="pill-btn" href="<?= $base ?>?copy=1"><?= __e('ppcl.templates.copy_title') ?></a>
            <a class="pill-btn pill-success" href="<?= $base ?>?new=1">+ <?= __e('ppcl.templates.new') ?></a>
        </div>
        <?php endif; ?>
    </header>
<?php elseif ($view === 'detail' && $tmpl !== null): $tr = $tmpl['row']; ?>
    <header class="pcm-head pcm-person-head">
        <div>
            <nav class="ppcl-crumbs" aria-label="<?= __e('ppcl.configuration.path') ?>"><a href="<?= $base ?>"><?= __e('ppcl.page.templates') ?></a></nav>
            <h1><?= $h($tr['name']) ?></h1>
            <?php if ((string)($tr['description'] ?? '') !== ''): ?><p class="ppcl-desc"><?= nl2br($h($tr['description'])) ?></p><?php endif; ?>
            <p class="ppcl-meta">
                <span class="pcm-chip is-info"><?= __e('ppcl.configuration.revision', ['rev' => (int)$tr['revision']]) ?></span>
                <?php if ((string)($tr['category'] ?? '') !== ''): ?><span class="pcm-chip"><?= $h($tr['category']) ?></span><?php endif; ?>
                <span class="pcm-chip<?= $tmpl['usedBy'] > 0 ? ' is-ok' : '' ?>"><?= $h(__n('ppcl.templates.used_by', $tmpl['usedBy'])) ?></span>
                <span class="pcm-chip<?= !empty($tmpl['model']['recordSignature']) ? ' is-info' : '' ?>"><?= __e(!empty($tmpl['model']['recordSignature']) ? 'ppcl.configuration.chip_record_sig' : 'ppcl.configuration.chip_record_nosig') ?></span>
            </p>
        </div>
        <div class="pcm-row-actions">
            <?php if ($canEdit): ?><a class="pill-btn pill-info" href="<?= $base ?>?apply=<?= $h(rawurlencode((string)$tr['id'])) ?>"><?= __e('ppcl.templates.apply') ?></a><?php endif; ?>
            <?php if ($canDelete): ?>
            <form method="POST" action="<?= $base ?>" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="tmpl.delete">
                <input type="hidden" name="tid" value="<?= $h($tr['id']) ?>">
                <button type="button" class="pill-btn pill-danger"<?= $tmpl['usedBy'] > 0 ? ' disabled title="' . $h(__n('ppcl.templates.err_in_use', $tmpl['usedBy'], ['name' => (string)$tr['name']])) . '"' : '' ?>
                    data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.templates.confirm_delete', ['name' => (string)$tr['name']]) ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
            </form>
            <?php endif; ?>
        </div>
    </header>
<?php elseif ($view === 'apply' && $tmpl !== null): $tr = $tmpl['row']; ?>
    <header class="pcm-head">
        <nav class="ppcl-crumbs" aria-label="<?= __e('ppcl.configuration.path') ?>"><a href="<?= $base ?>"><?= __e('ppcl.page.templates') ?></a>
            <span aria-hidden="true">›</span> <a href="<?= $base ?>?id=<?= $h(rawurlencode((string)$tr['id'])) ?>"><?= $h($tr['name']) ?></a></nav>
        <h1><?= __e('ppcl.templates.apply_title', ['name' => (string)$tr['name']]) ?></h1>
        <p><?= __e('ppcl.templates.apply_intro', ['rev' => (int)$tr['revision'], 'sets' => count($tmpl['model']['sets']), 'params' => count(ppcl_params_flat($tmpl['model']['sets']))]) ?></p>
    </header>
<?php elseif ($view === 'copy'): ?>
    <header class="pcm-head">
        <nav class="ppcl-crumbs" aria-label="<?= __e('ppcl.configuration.path') ?>"><a href="<?= $base ?>"><?= __e('ppcl.page.templates') ?></a></nav>
        <h1><?= __e('ppcl.templates.copy_title') ?></h1>
        <p><?= __e('ppcl.templates.copy_intro') ?></p>
    </header>
<?php else: ?>
    <header class="pcm-head">
        <nav class="ppcl-crumbs" aria-label="<?= __e('ppcl.configuration.path') ?>"><a href="<?= $base ?>"><?= __e('ppcl.page.templates') ?></a></nav>
        <h1><?= __e('ppcl.templates.new') ?></h1>
        <p><?= __e('ppcl.templates.new_intro') ?></p>
    </header>
<?php endif; ?>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h($notice[1]) ?></div>
    <?php endif; ?>

<?php if ($view === 'list'): ?>
    <form method="GET" action="<?= $base ?>" class="pcm-toolbar">
        <input type="search" name="q" value="<?= $h($pg['q']) ?>" placeholder="<?= __e('ppcl.templates.search') ?>" aria-label="<?= __e('ppcl.templates.search') ?>">
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.templates.search_go') ?></button>
    </form>
    <section class="pcm-panel" aria-labelledby="ppclTmplList">
        <h2 id="ppclTmplList"><?= __e('ppcl.templates.list') ?> <span class="pcm-chip"><?= (int)$list['total'] ?></span></h2>
        <?php if ($list['rows'] === []): ?>
            <p class="pcm-empty"><?= __e($pg['q'] !== '' ? 'ppcl.templates.none_match' : 'ppcl.templates.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack">
            <thead><tr>
                <th><?= __e('ppcl.templates.f_name') ?></th>
                <th><?= __e('ppcl.templates.f_category') ?></th>
                <th><?= __e('ppcl.templates.c_content') ?></th>
                <th><?= __e('ppcl.templates.c_revision') ?></th>
                <th><?= __e('ppcl.templates.c_used') ?></th>
                <th><?= __e('ppcl.params.c_actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($list['rows'] as $t): $tid = (string)$t['id']; ?>
                <tr>
                    <td data-label="<?= __e('ppcl.templates.f_name') ?>"><a href="<?= $base ?>?id=<?= $h(rawurlencode($tid)) ?>"><strong><?= $h($t['name']) ?></strong></a>
                        <?php if ((string)($t['description'] ?? '') !== ''): ?><br><span class="pcm-empty"><?= $h(ppcl_params_cut((string)$t['description'], 140)) ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('ppcl.templates.f_category') ?>"><?= (string)($t['category'] ?? '') !== '' ? $h($t['category']) : '—' ?></td>
                    <td data-label="<?= __e('ppcl.templates.c_content') ?>"><?= $h(__n('ppcl.params.n_sets', (int)$t['sets_count'])) ?> · <?= $h(__n('ppcl.params.n_params', (int)$t['params_count'])) ?></td>
                    <td class="pcm-num" data-label="<?= __e('ppcl.templates.c_revision') ?>"><?= (int)$t['revision'] ?></td>
                    <td class="pcm-num" data-label="<?= __e('ppcl.templates.c_used') ?>"><?= (int)$t['used_by'] ?></td>
                    <td class="pcm-row-actions" data-label="<?= __e('ppcl.params.c_actions') ?>">
                        <a class="pill-btn pill-sm" href="<?= $base ?>?id=<?= $h(rawurlencode($tid)) ?>"><?= __e($canEdit ? 'common.edit' : 'ppcl.templates.open') ?></a>
                        <?php if ($canEdit): ?><a class="pill-btn pill-sm pill-info" href="<?= $base ?>?apply=<?= $h(rawurlencode($tid)) ?>"><?= __e('ppcl.templates.apply') ?></a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?= wcc_pager_html($pg, (int)$list['total'], 'templates') ?>
        <?php endif; ?>
    </section>

<?php elseif ($view === 'new'):
    $fv = static fn(string $k): string => $form !== null && is_scalar($form[$k] ?? null) ? (string)$form[$k] : ''; ?>
    <section class="pcm-panel" aria-labelledby="ppclTmplNew">
        <h2 id="ppclTmplNew"><?= __e('ppcl.templates.details') ?></h2>
        <form method="POST" action="<?= $base ?>" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="tmpl.create">
            <label><?= __e('ppcl.templates.f_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_TMPL_NAME_MAX ?>" value="<?= $h($fv('name')) ?>" placeholder="<?= __e('ppcl.templates.f_name_ph') ?>"></label>
            <label><?= __e('ppcl.templates.f_category') ?>
                <input type="text" name="category" maxlength="<?= PPCL_TMPL_CATEGORY_MAX ?>" value="<?= $h($fv('category')) ?>" placeholder="<?= __e('ppcl.templates.f_category_ph') ?>"></label>
            <label class="full"><?= __e('ppcl.templates.f_description') ?>
                <textarea name="description" rows="3" maxlength="<?= PPCL_TMPL_DESC_MAX ?>"><?= $h($fv('description')) ?></textarea></label>
            <label class="check full"><input type="checkbox" name="record_sig" value="1"<?= $form !== null && !empty($form['record_sig']) ? ' checked' : '' ?>> <?= __e('ppcl.templates.f_record_sig') ?></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.templates.create') ?></button>
                <a class="pill-btn" href="<?= $base ?>"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>

<?php elseif ($view === 'detail' && $tmpl !== null):
    $tr = $tmpl['row'];
    $tid = (string)$tr['id'];
    $self = $base . '?id=' . rawurlencode($tid);
    if ($canEdit):
        $useForm = $form !== null && ($form['action'] ?? '') === 'tmpl.meta';
        $mv = static fn(string $k): string => $useForm && is_scalar($form[$k] ?? null) ? (string)$form[$k] : (string)($tr[$k] ?? ''); ?>
    <details class="pcm-panel pcm-how" id="ppclTmplMeta"<?= $useForm ? ' open' : '' ?>>
        <summary><h2><?= __e('ppcl.templates.details') ?></h2></summary>
        <form method="POST" action="<?= $h($self) ?>" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="tmpl.meta">
            <input type="hidden" name="rev" value="<?= (int)$tr['revision'] ?>">
            <label><?= __e('ppcl.templates.f_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_TMPL_NAME_MAX ?>" value="<?= $h($mv('name')) ?>"></label>
            <label><?= __e('ppcl.templates.f_category') ?>
                <input type="text" name="category" maxlength="<?= PPCL_TMPL_CATEGORY_MAX ?>" value="<?= $h($mv('category')) ?>"></label>
            <label class="full"><?= __e('ppcl.templates.f_description') ?>
                <textarea name="description" rows="3" maxlength="<?= PPCL_TMPL_DESC_MAX ?>"><?= $h($mv('description')) ?></textarea></label>
            <?php $mSig = $useForm ? !empty($form['record_sig']) : !empty($tmpl['model']['recordSignature']); ?>
            <label class="check full"><input type="checkbox" name="record_sig" value="1"<?= $mSig ? ' checked' : '' ?>> <?= __e('ppcl.templates.f_record_sig') ?></label>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('btn.save') ?></button></div>
        </form>
    </details>
    <?php else: ?>
        <div class="pcm-notice is-ok ppcl-readonly" role="note"><?= __e('ppcl.templates.read_only') ?></div>
    <?php endif; ?>
    <p class="pcm-empty"><?= __e('ppcl.templates.detail_hint') ?></p>
    <?php ppcl_param_editor_render([
        'action' => $self, 'rev' => (int)$tr['revision'], 'sets' => $tmpl['model']['sets'], 'canEdit' => $canEdit,
        'editParam' => $getStr('param'), 'addTo' => $getStr('add'), 'editSet' => $getStr('set'), 'form' => $form,
    ]); ?>

<?php elseif ($view === 'apply' && $tmpl !== null):
    $tr = $tmpl['row'];
    $tid = (string)$tr['id'];
    $self = $base . '?apply=' . rawurlencode($tid); ?>
    <form method="GET" action="<?= $base ?>" class="pcm-toolbar">
        <input type="hidden" name="apply" value="<?= $h($tid) ?>">
        <input type="search" name="pq" value="<?= $h($pq) ?>" placeholder="<?= __e('ppcl.templates.product_search') ?>" aria-label="<?= __e('ppcl.templates.product_search') ?>">
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.templates.search_go') ?></button>
    </form>
    <form method="POST" action="<?= $h($self) ?>" id="ppclApplyForm">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="tmpl.apply">
        <input type="hidden" name="rev" value="<?= (int)$tr['revision'] ?>">
        <section class="pcm-panel" aria-labelledby="ppclApplyProducts">
            <h2 id="ppclApplyProducts"><?= __e('ppcl.templates.products') ?> <span class="pcm-chip"><?= count($catalog) ?></span></h2>
            <?php if ($catalog === []): ?>
                <p class="pcm-empty"><?= __e('ppcl.templates.no_products') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('ppcl.templates.c_product') ?></th><th><?= __e('ppcl.templates.c_where') ?></th><th><?= __e('ppcl.templates.c_configs') ?></th></tr></thead>
                <tbody>
                <?php foreach ($catalog as $p): ?>
                    <tr>
                        <td data-label="<?= __e('ppcl.templates.c_product') ?>"><label class="ppcl-pick"><input type="checkbox" name="products[]" value="<?= $h($p['id']) ?>"> <strong><?= $h($p['name']) ?></strong></label></td>
                        <td data-label="<?= __e('ppcl.templates.c_where') ?>"><?= $h(implode(PPCL_PATH_SEP, [$p['building'], $p['project'], $p['family']])) ?></td>
                        <td class="pcm-num" data-label="<?= __e('ppcl.templates.c_configs') ?>"><?= (int)$p['configs'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>
        <section class="pcm-panel" aria-labelledby="ppclApplyLines">
            <h2 id="ppclApplyLines"><?= __e('ppcl.templates.apply_lines') ?></h2>
            <p class="pcm-empty"><?= __e('ppcl.templates.apply_lines_hint') ?></p>
            <?php if ($lineGroups === []): ?>
                <p class="pcm-empty"><?= __e('ppcl.configuration.lines_none') ?></p>
            <?php else: foreach ($lineGroups as $bname => $ls): ?>
                <h3 class="pcm-sub"><?= $h($bname) ?></h3>
                <div class="ppcl-checklist">
                <?php foreach ($ls as $l): ?>
                    <label class="check"><input type="checkbox" name="lines[]" value="<?= $h($l['id']) ?>"> <?= $h($l['name']) ?><?= (string)($l['code'] ?? '') !== '' ? ' <span class="pcm-empty">(' . $h($l['code']) . ')</span>' : '' ?></label>
                <?php endforeach; ?>
                </div>
            <?php endforeach; endif; ?>
        </section>
        <p class="pcm-toolbar">
            <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>"
                data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.templates.confirm_apply', ['name' => (string)$tr['name']]) ?>, <?= __jsa('ppcl.templates.apply_go') ?>)"><?= __e('ppcl.templates.apply_go') ?></button>
            <a class="pill-btn" href="<?= $base ?>?id=<?= $h(rawurlencode($tid)) ?>"><?= __e('btn.cancel') ?></a>
        </p>
    </form>

<?php elseif ($view === 'copy'): ?>
    <form method="GET" action="<?= $base ?>" class="pcm-toolbar">
        <input type="hidden" name="copy" value="1">
        <label class="ppcl-inline-label"><?= __e('ppcl.templates.copy_source') ?>
            <select name="source">
                <option value=""><?= __e('ppcl.templates.copy_source_pick') ?></option>
                <?php foreach ($sourceProducts as $sp): ?>
                    <option value="<?= $h($sp['id']) ?>"<?= $sp['id'] === $copySource ? ' selected' : '' ?>><?= $h($sp['name'] . ' — ' . $sp['building'] . PPCL_PATH_SEP . $sp['project'] . PPCL_PATH_SEP . $sp['family'] . ' (' . $sp['configs'] . ')') ?></option>
                <?php endforeach; ?>
            </select></label>
        <input type="search" name="pq" value="<?= $h($pq) ?>" placeholder="<?= __e('ppcl.templates.product_search') ?>" aria-label="<?= __e('ppcl.templates.product_search') ?>">
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.templates.copy_show') ?></button>
    </form>
    <?php if ($copySource === ''): ?>
        <p class="pcm-empty"><?= __e($sourceProducts === [] ? 'ppcl.templates.copy_nothing' : 'ppcl.templates.copy_pick_first') ?></p>
    <?php elseif ($copyConfigs === []): ?>
        <p class="pcm-empty"><?= __e('ppcl.templates.copy_no_configs') ?></p>
    <?php else: ?>
    <form method="POST" action="<?= $base ?>?copy=1&amp;source=<?= $h(rawurlencode($copySource)) ?>" id="ppclCopyForm">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="cfg.copy">
        <section class="pcm-panel" aria-labelledby="ppclCopyConfigs">
            <h2 id="ppclCopyConfigs"><?= __e('ppcl.templates.copy_configs', ['name' => $sourceName]) ?></h2>
            <div class="ppcl-checklist">
            <?php foreach ($copyConfigs as $c): ?>
                <label class="check"><input type="checkbox" name="configs[]" value="<?= $h($c['id']) ?>"<?= $copyPick === '' || $copyPick === $c['id'] ? ' checked' : '' ?>>
                    <strong><?= $h($c['name']) ?></strong> <span class="pcm-empty"><?= $h(__n('ppcl.params.n_sets', $c['sets']) . ' · ' . __n('ppcl.params.n_params', $c['params'])
                        . ' · ' . __('ppcl.configuration.revision', ['rev' => $c['revision']])) ?></span></label>
            <?php endforeach; ?>
            </div>
        </section>
        <section class="pcm-panel" aria-labelledby="ppclCopyTargets">
            <h2 id="ppclCopyTargets"><?= __e('ppcl.templates.copy_targets') ?></h2>
            <?php $targets = array_values(array_filter($catalog, static fn(array $p): bool => $p['id'] !== $copySource)); ?>
            <?php if ($targets === []): ?>
                <p class="pcm-empty"><?= __e('ppcl.templates.no_products') ?></p>
            <?php else: ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('ppcl.templates.c_product') ?></th><th><?= __e('ppcl.templates.c_where') ?></th><th><?= __e('ppcl.templates.c_configs') ?></th></tr></thead>
                <tbody>
                <?php foreach ($targets as $p): ?>
                    <tr>
                        <td data-label="<?= __e('ppcl.templates.c_product') ?>"><label class="ppcl-pick"><input type="checkbox" name="targets[]" value="<?= $h($p['id']) ?>"> <strong><?= $h($p['name']) ?></strong></label></td>
                        <td data-label="<?= __e('ppcl.templates.c_where') ?>"><?= $h(implode(PPCL_PATH_SEP, [$p['building'], $p['project'], $p['family']])) ?></td>
                        <td class="pcm-num" data-label="<?= __e('ppcl.templates.c_configs') ?>"><?= (int)$p['configs'] ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
            <p><label class="check"><input type="checkbox" name="copy_lines" value="1" checked> <?= __e('ppcl.templates.copy_lines') ?></label></p>
        </section>
        <p class="pcm-toolbar">
            <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>"
                data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.templates.confirm_copy') ?>, <?= __jsa('ppcl.templates.copy_go') ?>)"><?= __e('ppcl.templates.copy_go') ?></button>
            <a class="pill-btn" href="<?= $base ?>"><?= __e('btn.cancel') ?></a>
        </p>
    </form>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php ppcl_param_editor_script(); ?>
</body>
</html>
