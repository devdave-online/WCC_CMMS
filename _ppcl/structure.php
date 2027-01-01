<?php
/**
 * Process Parameters (PPCL) - the product structure: Building › Project › Product family › Product › Configuration.
 * Replaces the studio Configurator's "Hierarchy" tree (ppcl-studio/index.php?view=config); a configuration's
 * parameters are edited on its own page.
 *
 *   /_ppcl/structure.php?q=..                      search by name (matches, the path above them, what is below)
 *   /_ppcl/structure.php?do=add&type=project&parent=ID | do=edit&type=..&id=.. | do=move&type=..&id=..
 *   /_ppcl/structure.php?focus=type:id             open the tree down to one node (after a change)
 *
 * ppcl.config.view or ppcl.config.edit to see it; ppcl.config.edit to add, rename and move; ppcl.config.delete to
 * delete. Every write is one entity through inc/ppcl_structure.php (validated, audited, webhooks) - the studio
 * replaced the whole store instead. Nothing a register record still names is ever deleted.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.config.view') && !can('ppcl.config.edit')) { require_perm('ppcl.config.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_structure.php';

$pdo       = get_wcc_db_connection();
$canEdit   = can('ppcl.config.edit');
$canDelete = can('ppcl.config.delete');
$meta      = ppcl_struct_meta();
$self      = '/_ppcl/structure.php';
/** a request value as text - an array (name[]=x) is no value at all, never "Array" */
$in = static fn(array $src, string $k): string => isset($src[$k]) && is_string($src[$k]) ? $src[$k] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = $in($_POST, 'action');
    require_perm($action === 'delete' ? 'ppcl.config.delete' : 'ppcl.config.edit');
    $actor = ppcl_struct_actor(ppcl_current_user(), (int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['username'] ?? ''));
    $type  = $in($_POST, 'type');
    $id    = $in($_POST, 'id');
    $q     = mb_substr(trim($in($_POST, 'q')), 0, 120);
    $label = isset($meta[$type]) ? ppcl_struct_type_label($type) : '';
    $query = $q !== '' ? ['q' => $q] : [];
    $anchor = '';

    if ($action === 'create') {
        $parent = $in($_POST, 'parent_id');
        $r = ppcl_struct_create($pdo, $actor, $type, $parent, $_POST['name'] ?? null, $_POST['description'] ?? null);
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', __('ppcl.structure.created', ['type' => $label, 'name' => (string)$r['name']])];
            $query['focus'] = ppcl_struct_key($type, (string)$r['id']);
            $anchor = '#' . ppcl_struct_anchor($type, (string)$r['id']);
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            $_SESSION['ppcl_form'] = ['name' => $in($_POST, 'name'), 'description' => $in($_POST, 'description')];
            $query += ['do' => 'add', 'type' => $type, 'parent' => $parent];
            $anchor = '#ppclForm';
        }
    } elseif ($action === 'update') {
        $r = ppcl_struct_update($pdo, $actor, $type, $id, $_POST['name'] ?? null, $_POST['description'] ?? null);
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', !empty($r['unchanged']) ? __('ppcl.structure.unchanged')
                                                                      : __('ppcl.structure.updated', ['type' => $label, 'name' => (string)$r['name']])];
            $query['focus'] = ppcl_struct_key($type, $id);
            $anchor = '#' . ppcl_struct_anchor($type, $id);
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            $_SESSION['ppcl_form'] = ['name' => $in($_POST, 'name'), 'description' => $in($_POST, 'description')];
            $query += ['do' => 'edit', 'type' => $type, 'id' => $id];
            $anchor = '#ppclForm';
        }
    } elseif ($action === 'move') {
        $r = ppcl_struct_move($pdo, $actor, $type, $id, $in($_POST, 'parent_id'));
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', __('ppcl.structure.moved', ['type' => $label, 'name' => (string)$r['name'], 'parent' => (string)$r['parent']])];
            $query['focus'] = ppcl_struct_key($type, $id);
            $anchor = '#' . ppcl_struct_anchor($type, $id);
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            $query += ['do' => 'move', 'type' => $type, 'id' => $id];
            $anchor = '#ppclForm';
        }
    } elseif ($action === 'delete') {
        $before = isset($meta[$type]) ? ppcl_struct_row($pdo, $type, $id) : null;
        $r = ppcl_struct_delete($pdo, $actor, $type, $id);
        if ($r['ok']) {
            $below = (int)$r['deleted'] - 1;
            $_SESSION['ppcl_notice'] = ['ok', $below > 0 ? __n('ppcl.structure.deleted_tree', $below, ['name' => (string)$r['name']])
                                                          : __('ppcl.structure.deleted', ['name' => (string)$r['name']])];
            $ptype = $meta[$type]['parent'] ?? null;
            if ($ptype !== null && $before !== null && $before['parent_id'] !== null) {
                $query['focus'] = ppcl_struct_key($ptype, $before['parent_id']);
                $anchor = '#' . ppcl_struct_anchor($ptype, $before['parent_id']);
            }
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            if ($before !== null) {
                $query['focus'] = ppcl_struct_key($type, $id);
                $anchor = '#' . ppcl_struct_anchor($type, $id);
            }
        }
    } else {
        $_SESSION['ppcl_notice'] = ['err', __('ppcl.structure.err_type')];
    }
    header('Location: ' . $self . ($query !== [] ? '?' . http_build_query($query) : '') . $anchor);
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$form   = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_form']);

$tree    = ppcl_struct_load($pdo);
$records = ppcl_struct_record_counts($pdo);
$stats   = ppcl_struct_stats($tree, $records, ppcl_struct_pcm_ref_counts($pdo), ppcl_struct_lines_per_building($pdo));
$lineCount = (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_production_lines')->fetchColumn();

$q = mb_substr(trim($in($_GET, 'q')), 0, 120);
$filter = $q !== '' ? ppcl_struct_filter($tree, $q) : null;
$total = 0;
foreach ($tree['nodes'] as $rows) { $total += count($rows); }
$openKeys = [];
$focusKey = '';
$focus = $in($_GET, 'focus');
if ($focus !== '' && str_contains($focus, ':')) {
    [$ft, $fi] = explode(':', $focus, 2);
    if (isset($tree['nodes'][$ft][$fi])) {
        $focusKey = $focus;
        $openKeys = ppcl_struct_ancestry($tree, $ft, $fi);
    }
}
$openAll = $filter !== null || $total <= 150 || $in($_GET, 'open') === 'all';

/* the form panel: add a child, edit a node, move a node (ppcl.config.edit only) */
$do = $canEdit ? $in($_GET, 'do') : '';
$fType = $in($_GET, 'type');
$fNode = null;
$fParent = null;
if (!in_array($do, ['add', 'edit', 'move'], true) || !isset($meta[$fType])) {
    $do = '';
} elseif ($do === 'add') {
    $pt = $meta[$fType]['parent'];
    if ($pt !== null) {
        $pid = $in($_GET, 'parent');
        $fParent = $tree['nodes'][$pt][$pid] ?? null;
        if ($fParent === null) { $do = ''; }
    }
} else {
    $fNode = $tree['nodes'][$fType][$in($_GET, 'id')] ?? null;
    if ($fNode === null || ($do === 'move' && $meta[$fType]['parent'] === null)) { $do = ''; }
}
$fv = [
    'name'        => is_array($form) ? (string)($form['name'] ?? '') : ($do === 'edit' && $fNode !== null ? (string)$fNode['name'] : ''),
    'description' => is_array($form) ? (string)($form['description'] ?? '') : ($do === 'edit' && $fNode !== null ? (string)$fNode['description'] : ''),
];
$pathOf = static function (array $tree, string $type, string $id) use ($meta): string {
    $names = [];
    $t = $type;
    $i = $id;
    while ($t !== null && $i !== null && isset($tree['nodes'][$t][$i])) {
        array_unshift($names, (string)$tree['nodes'][$t][$i]['name']);
        $i = $tree['nodes'][$t][$i]['parent_id'];
        $t = $meta[$t]['parent'];
    }
    return implode(' › ', $names);
};

$cfgPage = is_file(__DIR__ . '/configuration.php');
$cfgHref = static fn(string $id): string => $cfgPage ? '/_ppcl/configuration.php?id=' . rawurlencode($id) : '/ppcl-studio/index.php?view=config';
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
/** the name with the searched text marked, everything escaped */
$marked = static function (string $name) use ($q, $h): string {
    $at = $q !== '' ? mb_stripos($name, $q, 0, 'UTF-8') : false;
    if ($at === false) { return $h($name); }
    $len = mb_strlen($q, 'UTF-8');
    return $h(mb_substr($name, 0, $at, 'UTF-8')) . '<mark>' . $h(mb_substr($name, $at, $len, 'UTF-8')) . '</mark>' . $h(mb_substr($name, $at + $len, null, 'UTF-8'));
};
$link = static fn(array $params, string $anchor = ''): string => $self . '?' . http_build_query($params) . $anchor;
$csrf = $h(wcc_csrf_token());

$renderNode = static function (string $key) use (&$renderNode, $tree, $meta, $stats, $filter, $openAll, $openKeys, $focusKey,
                                               $canEdit, $canDelete, $cfgHref, $h, $marked, $link, $csrf, $q): void {
    [$type, $id] = explode(':', $key, 2);
    if ($filter !== null && !isset($filter['visible'][$key])) { return; }
    $n = $tree['nodes'][$type][$id];
    $m = $meta[$type];
    $kids = $tree['kids'][$key] ?? [];
    $st = $stats[$key] ?? ['below' => 0, 'configs' => 0, 'records' => 0, 'pcm' => 0, 'lines' => 0];
    $anchor = ppcl_struct_anchor($type, $id);
    $isMatch = $filter !== null && isset($filter['matches'][$key]);
    $kept = ppcl_struct_block_reason((int)$st['records'], (int)$st['pcm'], (int)$st['lines']);
    $label = ppcl_struct_type_label($type);
    $cls = 'ppcl-node is-' . $type . ($key === $focusKey ? ' is-focus' : '') . ($isMatch ? ' is-match' : '');

    ob_start(); ?>
        <span class="ppcl-node-head">
            <span class="ppcl-node-icon" aria-hidden="true"><?= $h($m['icon']) ?></span>
            <span class="ppcl-node-name"><?= $marked((string)$n['name']) ?></span>
            <span class="ppcl-node-type"><?= $h($label) ?></span>
            <?php if ($m['child'] !== null): ?>
                <span class="pcm-chip"><?= $h(__n('ppcl.structure.n_' . $m['child'], count($kids))) ?></span>
            <?php else: ?>
                <span class="pcm-chip<?= (int)$st['records'] > 0 ? ' is-info' : '' ?>"><?= $h(__n('ppcl.structure.n_records', (int)$st['records'])) ?></span>
                <span class="pcm-chip<?= (int)$n['lines'] === 0 ? ' is-warn' : '' ?>"><?= $h(__n('ppcl.structure.n_lines', (int)$n['lines'])) ?></span>
                <span class="pcm-chip"><?= $h(__('ppcl.structure.revision', ['n' => (int)$n['revision']])) ?></span>
            <?php endif; ?>
        </span>
    <?php $head = (string)ob_get_clean();

    ob_start(); ?>
        <div class="ppcl-node-body">
            <?php if ((string)$n['description'] !== ''): ?><p class="ppcl-node-desc"><?= $h((string)$n['description']) ?></p><?php endif; ?>
            <?php if ($canDelete && $kept !== null): ?><p class="ppcl-node-kept"><span aria-hidden="true">🔒</span> <?= $h($kept) ?></p><?php endif; ?>
            <div class="pcm-row-actions">
                <?php if ($type === 'configuration'): ?>
                    <a class="pill-btn pill-sm pill-info" href="<?= $h($cfgHref($id)) ?>"><?= __e('ppcl.structure.parameters') ?></a>
                <?php endif; ?>
                <?php if ($canEdit && $m['child'] !== null): ?>
                    <a class="pill-btn pill-sm pill-success" href="<?= $h($link(['do' => 'add', 'type' => $m['child'], 'parent' => $id], '#ppclForm')) ?>">+ <?= __e('ppcl.structure.add_' . $m['child']) ?></a>
                <?php endif; ?>
                <?php if ($canEdit): ?>
                    <a class="pill-btn pill-sm" href="<?= $h($link(['do' => 'edit', 'type' => $type, 'id' => $id], '#ppclForm')) ?>"><?= __e('ppcl.structure.edit') ?></a>
                    <?php if ($type === 'configuration'): /* OP-112 */ ?>
                        <a class="pill-btn pill-sm" href="<?= $h($cfgHref($id)) ?>&amp;copy=1#ppclCopy"><?= __e('ppcl.configuration.duplicate') ?></a>
                    <?php endif; ?>
                    <?php if ($m['parent'] !== null): ?>
                        <a class="pill-btn pill-sm" href="<?= $h($link(['do' => 'move', 'type' => $type, 'id' => $id], '#ppclForm')) ?>"><?= __e('ppcl.structure.move') ?></a>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($canDelete && $kept === null): ?>
                    <form method="POST" action="/_ppcl/structure.php" class="pcm-inline-form">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="type" value="<?= $h($type) ?>">
                        <input type="hidden" name="id" value="<?= $h($id) ?>">
                        <input type="hidden" name="q" value="<?= $h($q) ?>">
                        <?php $below = (int)$st['below'];
                              $msg = $below > 0
                                  ? __jsa('ppcl.structure.confirm_delete_tree.' . ($below === 1 ? 'one' : 'other'), ['type' => $label, 'name' => (string)$n['name'], 'n' => $below])
                                  : __jsa('ppcl.structure.confirm_delete', ['type' => $label, 'name' => (string)$n['name']]); ?>
                        <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>"
                                data-on-click="wccConfirmSubmit(this.form, <?= $msg ?>, <?= __jsa('ppcl.structure.delete') ?>)"><?= __e('ppcl.structure.delete') ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php $body = (string)ob_get_clean(); ?>
    <li class="<?= $h($cls) ?>">
        <?php if ($m['child'] !== null): ?>
            <details id="<?= $h($anchor) ?>"<?= $openAll || isset($openKeys[$key]) ? ' open' : '' ?>>
                <summary><?= $head ?></summary>
                <?= $body ?>
                <?php if ($kids !== []): ?>
                    <ul class="ppcl-tree"><?php foreach ($kids as $k) { $renderNode($k); } ?></ul>
                <?php endif; ?>
            </details>
        <?php else: ?>
            <div class="ppcl-leaf" id="<?= $h($anchor) ?>"><?= $head ?><?= $body ?></div>
        <?php endif; ?>
    </li>
    <?php
};

$page_title = __('ppcl.page.structure');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-structure.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppcl.page.structure') ?></h1>
            <p><?= __e('ppcl.structure.intro') ?></p>
        </div>
        <?php if ($canEdit && $do === ''): ?>
            <a class="pill-btn pill-success" href="<?= $h($link(['do' => 'add', 'type' => 'building'], '#ppclForm')) ?>">+ <?= __e('ppcl.structure.add_building') ?></a>
        <?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h((string)$notice[1]) ?></div>
    <?php endif; ?>

    <p class="ppcl-totals">
        <?php foreach ($meta as $t => $m): ?>
            <span class="pcm-chip"><?= $h($m['icon']) ?> <?= $h(__n('ppcl.structure.n_' . $t, count($tree['nodes'][$t] ?? []))) ?></span>
        <?php endforeach; ?>
        <a class="pcm-chip is-info" href="/_ppcl/lines.php">🏗️ <?= $h(__n('ppcl.structure.n_line', $lineCount)) ?></a>
    </p>

    <?php if ($do !== ''): ?>
    <section class="pcm-panel" id="ppclForm" aria-labelledby="ppclFormTitle">
        <?php $tl = ppcl_struct_type_label($fType); ?>
        <h2 id="ppclFormTitle"><?php
            if ($do === 'add') {
                echo __e('ppcl.structure.add_' . $fType);
            } else {
                echo __e($do === 'edit' ? 'ppcl.structure.form_edit' : 'ppcl.structure.form_move', ['name' => (string)($fNode['name'] ?? '')]);
            } ?> <span class="pcm-chip"><?= $h($tl) ?></span></h2>
        <?php if ($do === 'add' && $fParent !== null): ?>
            <p class="pcm-empty ppcl-form-under"><?= __e('ppcl.structure.under', ['parent' => $pathOf($tree, (string)$meta[$fType]['parent'], (string)($fParent['id'] ?? ''))]) ?></p>
        <?php endif; ?>
        <form method="POST" action="/_ppcl/structure.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="type" value="<?= $h($fType) ?>">
            <input type="hidden" name="q" value="<?= $h($q) ?>">
            <?php if ($do === 'move'): ?>
                <?php $ptype = (string)$meta[$fType]['parent'];
                      $options = ppcl_struct_parent_options($tree, $ptype);
                      $current = (string)($fNode['parent_id'] ?? '');
                      unset($options[$current]); ?>
                <input type="hidden" name="action" value="move">
                <input type="hidden" name="id" value="<?= $h((string)($fNode['id'] ?? '')) ?>">
                <p class="full pcm-empty"><?= __e('ppcl.structure.current_parent', ['parent' => $pathOf($tree, $ptype, $current)]) ?></p>
                <?php if ($options === []): ?>
                    <p class="full pcm-empty"><?= __e('ppcl.structure.no_targets', ['type' => ppcl_struct_type_label($ptype)]) ?></p>
                    <div class="full pcm-toolbar"><a class="pill-btn" href="<?= $h($self . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '')) ?>"><?= __e('btn.cancel') ?></a></div>
                <?php else: ?>
                    <label class="full"><?= __e('ppcl.structure.f_new_parent', ['type' => ppcl_struct_type_label($ptype)]) ?>
                        <select name="parent_id" required>
                            <option value=""><?= __e('ppcl.structure.choose') ?></option>
                            <?php foreach ($options as $oid => $olabel): ?>
                                <option value="<?= $h((string)$oid) ?>"><?= $h($olabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($fType === 'configuration'): ?><span class="hint"><?= __e('ppcl.structure.move_config_hint') ?></span><?php endif; ?>
                    </label>
                    <div class="full pcm-toolbar">
                        <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.structure.move_submit') ?></button>
                        <a class="pill-btn" href="<?= $h($self . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '')) ?>"><?= __e('btn.cancel') ?></a>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <input type="hidden" name="action" value="<?= $do === 'add' ? 'create' : 'update' ?>">
                <?php if ($do === 'add'): ?>
                    <input type="hidden" name="parent_id" value="<?= $h($fParent !== null ? (string)($fParent['id'] ?? '') : '') ?>">
                <?php else: ?>
                    <input type="hidden" name="id" value="<?= $h((string)($fNode['id'] ?? '')) ?>">
                <?php endif; ?>
                <label class="full"><?= __e('ppcl.structure.f_name') ?>
                    <input type="text" name="name" required maxlength="<?= PPCL_STRUCT_NAME_MAX ?>" value="<?= $h($fv['name']) ?>">
                    <span class="hint"><?= __e('ppcl.structure.f_name_hint', ['max' => PPCL_STRUCT_NAME_MAX]) ?></span></label>
                <label class="full"><?= __e('ppcl.structure.f_description') ?>
                    <textarea name="description" rows="3" maxlength="<?= PPCL_STRUCT_DESC_MAX ?>"><?= $h($fv['description']) ?></textarea></label>
                <?php if ($fType === 'configuration'): ?>
                    <p class="full pcm-empty"><?= __e($do === 'add' ? 'ppcl.structure.config_create_hint' : 'ppcl.structure.config_edit_hint') ?></p>
                <?php endif; ?>
                <div class="full pcm-toolbar">
                    <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.structure.save') ?></button>
                    <a class="pill-btn" href="<?= $h($self . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '')) ?>"><?= __e('btn.cancel') ?></a>
                </div>
            <?php endif; ?>
        </form>
    </section>
    <?php endif; ?>

    <form method="GET" action="/_ppcl/structure.php" class="pcm-toolbar" role="search">
        <input type="search" name="q" maxlength="120" value="<?= $h($q) ?>" placeholder="<?= __e('ppcl.structure.search_ph') ?>" aria-label="<?= __e('ppcl.structure.search_ph') ?>">
        <button type="submit" class="pill-btn pill-info"><?= __e('ppcl.structure.search') ?></button>
        <?php if ($q !== ''): ?><a class="pill-btn" href="/_ppcl/structure.php"><?= __e('ppcl.structure.clear') ?></a><?php endif; ?>
        <span class="grow"></span>
        <?php if (!$openAll): ?><a class="pill-btn" href="<?= $h($link(['open' => 'all'])) ?>"><?= __e('ppcl.structure.expand_all') ?></a><?php endif; ?>
    </form>

    <section class="pcm-panel ppcl-tree-panel" aria-labelledby="ppclTreeTitle">
        <h2 id="ppclTreeTitle"><?= __e('ppcl.structure.tree') ?>
            <?php if ($filter !== null): ?><span class="pcm-chip is-info"><?= $h(__n('ppcl.structure.matches', count($filter['matches']))) ?></span><?php endif; ?></h2>
        <?php if ($total === 0): ?>
            <p class="pcm-empty"><?= __e($canEdit ? 'ppcl.structure.empty_edit' : 'ppcl.structure.empty') ?></p>
        <?php elseif ($filter !== null && $filter['matches'] === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.structure.no_match', ['q' => $q]) ?></p>
        <?php else: ?>
            <ul class="ppcl-tree ppcl-tree-root"><?php foreach ($tree['kids'][''] ?? [] as $k) { $renderNode($k); } ?></ul>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
