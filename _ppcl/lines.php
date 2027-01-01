<?php
/**
 * Process Parameters (PPCL) - production lines: where checklists are filled. Replaces the studio Configurator's
 * "Lines" sub-tab (ppcl-studio/index.php?view=config).
 *
 *   /_ppcl/lines.php?new=1 | ?edit=ID
 *
 * A line tied to a building is offered only when that building is chosen; a line for all buildings everywhere.
 * Configurations are assigned to lines on the configuration's own page. A line that a record was filled on, or
 * that a configuration is assigned to, is deactivated rather than deleted - the studio deleted it and left the
 * assignments pointing at nothing.
 *
 * ppcl.config.view or ppcl.config.edit to see it; ppcl.config.edit to add, edit, deactivate; ppcl.config.delete
 * to delete an unused line. Writes go through inc/ppcl_structure.php (validated, audited, webhooks).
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
/** a request value as text - an array (name[]=x) is no value at all, never "Array" */
$in = static fn(array $src, string $k): string => isset($src[$k]) && is_string($src[$k]) ? $src[$k] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = $in($_POST, 'action');
    require_perm($action === 'delete' ? 'ppcl.config.delete' : 'ppcl.config.edit');
    $actor = ppcl_struct_actor(ppcl_current_user(), (int)($_SESSION['user_id'] ?? 0), (string)($_SESSION['username'] ?? ''));
    $id = $in($_POST, 'line_id');
    $to = '/_ppcl/lines.php';

    if ($action === 'save') {
        $r = ppcl_struct_line_save($pdo, $actor, $id, [
            'name' => $_POST['name'] ?? null, 'code' => $_POST['code'] ?? null,
            'building_id' => $in($_POST, 'building_id'), 'active' => $in($_POST, 'active') === '1',
        ]);
        if ($r['ok']) {
            $_SESSION['ppcl_notice'] = ['ok', !empty($r['unchanged']) ? __('ppcl.structure.unchanged')
                                                                      : __($id === '' ? 'ppcl.lines.created' : 'ppcl.lines.updated', ['name' => (string)$r['name']])];
            $to .= '#line-' . substr(hash('sha256', (string)$r['id']), 0, 16);
        } else {
            $_SESSION['ppcl_notice'] = ['err', $r['error']];
            $_SESSION['ppcl_form'] = ['name' => $in($_POST, 'name'), 'code' => $in($_POST, 'code'),
                                      'building_id' => $in($_POST, 'building_id'), 'active' => $in($_POST, 'active') === '1'];
            $to .= ($id === '' ? '?new=1' : '?' . http_build_query(['edit' => $id])) . '#ppclLineForm';
        }
    } elseif ($action === 'deactivate' || $action === 'reactivate') {
        $r = ppcl_struct_line_set_active($pdo, $actor, $id, $action === 'reactivate');
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __($action === 'reactivate' ? 'ppcl.lines.reactivated' : 'ppcl.lines.deactivated', ['name' => (string)$r['name']])]
                                            : ['err', $r['error']];
        $to .= '#line-' . substr(hash('sha256', $id), 0, 16);
    } elseif ($action === 'delete') {
        $r = ppcl_struct_line_delete($pdo, $actor, $id);
        $_SESSION['ppcl_notice'] = $r['ok'] ? ['ok', __('ppcl.lines.deleted', ['name' => (string)$r['name']])] : ['err', $r['error']];
    } else {
        $_SESSION['ppcl_notice'] = ['err', __('ppcl.structure.err_type')];
    }
    header('Location: ' . $to);
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$form   = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_form']);

$lines = ppcl_struct_lines($pdo);
$buildings = $pdo->query('SELECT id, name FROM ppcl_s_buildings')->fetchAll(PDO::FETCH_KEY_PAIR);
uasort($buildings, 'strnatcasecmp');

$editId = $in($_GET, 'edit');
$editing = null;
foreach ($lines as $l) { if ($editId !== '' && $l['id'] === $editId) { $editing = $l; } }
$showForm = $canEdit && ($editing !== null || $in($_GET, 'new') !== '');
$f = is_array($form) ? $form : ($editing !== null
    ? ['name' => $editing['name'], 'code' => $editing['code'], 'building_id' => (string)$editing['building_id'], 'active' => $editing['active']]
    : ['name' => '', 'code' => '', 'building_id' => '', 'active' => true]);

$cfgPage = is_file(__DIR__ . '/configuration.php');
$cfgHref = static fn(string $id): string => $cfgPage ? '/_ppcl/configuration.php?id=' . rawurlencode($id) : '/ppcl-studio/index.php?view=config';
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$csrf = $h(wcc_csrf_token());

$page_title = __('ppcl.page.lines');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-structure.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppcl.page.lines') ?></h1>
            <p><?= __e('ppcl.lines.intro') ?></p>
        </div>
        <?php if ($canEdit && !$showForm): ?>
            <a class="pill-btn pill-success" href="/_ppcl/lines.php?new=1#ppclLineForm">+ <?= __e('ppcl.lines.add') ?></a>
        <?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h((string)$notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($showForm): ?>
    <section class="pcm-panel" id="ppclLineForm" aria-labelledby="ppclLineFormTitle">
        <h2 id="ppclLineFormTitle"><?= $editing !== null ? __e('ppcl.lines.form_edit', ['name' => $editing['name']]) : __e('ppcl.lines.form_new') ?></h2>
        <form method="POST" action="/_ppcl/lines.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="line_id" value="<?= $h($editing !== null ? $editing['id'] : '') ?>">
            <label><?= __e('ppcl.lines.f_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_STRUCT_NAME_MAX ?>" value="<?= $h((string)($f['name'] ?? '')) ?>"></label>
            <label><?= __e('ppcl.lines.f_code') ?>
                <input type="text" name="code" maxlength="<?= PPCL_STRUCT_CODE_MAX ?>" value="<?= $h((string)($f['code'] ?? '')) ?>">
                <span class="hint"><?= __e('ppcl.lines.f_code_hint', ['max' => PPCL_STRUCT_CODE_MAX]) ?></span></label>
            <label><?= __e('ppcl.lines.f_building') ?>
                <select name="building_id">
                    <option value=""><?= __e('ppcl.lines.all_buildings') ?></option>
                    <?php foreach ($buildings as $bid => $bname): ?>
                        <option value="<?= $h((string)$bid) ?>"<?= (string)($f['building_id'] ?? '') === (string)$bid ? ' selected' : '' ?>><?= $h((string)$bname) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="hint"><?= __e('ppcl.lines.f_building_hint') ?></span></label>
            <label class="check"><input type="checkbox" name="active" value="1"<?= !empty($f['active']) ? ' checked' : '' ?>> <?= __e('ppcl.lines.f_active') ?></label>
            <?php if ($editing !== null): ?>
                <div class="full">
                    <p class="pcm-empty"><?= __e('ppcl.lines.assigned_title') ?></p>
                    <?php if ($editing['configs'] === []): ?>
                        <p class="pcm-empty"><?= __e('ppcl.lines.assigned_none') ?></p>
                    <?php else: ?>
                        <ul class="ppcl-line-configs">
                            <?php foreach ($editing['configs'] as $c): ?><li><a href="<?= $h($cfgHref($c['id'])) ?>"><?= $h($c['name']) ?></a></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="pcm-empty"><?= __e('ppcl.lines.assign_hint') ?></p>
                </div>
            <?php endif; ?>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.lines.save') ?></button>
                <a class="pill-btn" href="/_ppcl/lines.php"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclLineList">
        <h2 id="ppclLineList"><?= __e('ppcl.lines.list') ?> <span class="pcm-chip"><?= count($lines) ?></span></h2>
        <?php if ($lines === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.lines.empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('ppcl.lines.c_name') ?></th>
                    <th><?= __e('ppcl.lines.c_code') ?></th>
                    <th><?= __e('ppcl.lines.c_building') ?></th>
                    <th><?= __e('ppcl.lines.c_configs') ?></th>
                    <th><?= __e('ppcl.lines.c_records') ?></th>
                    <th><?= __e('ppcl.lines.c_status') ?></th>
                    <?php if ($canEdit || $canDelete): ?><th><?= __e('ppcl.lines.c_actions') ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($lines as $l): $used = $l['configs'] !== [] || $l['records'] > 0; ?>
                    <tr id="line-<?= $h(substr(hash('sha256', $l['id']), 0, 16)) ?>"<?= $l['active'] ? '' : ' class="is-inactive"' ?>>
                        <td data-label="<?= __e('ppcl.lines.c_name') ?>"><strong><?= $h($l['name']) ?></strong></td>
                        <td data-label="<?= __e('ppcl.lines.c_code') ?>"><?= $l['code'] !== '' ? '<code>' . $h($l['code']) . '</code>' : '—' ?></td>
                        <td data-label="<?= __e('ppcl.lines.c_building') ?>"><?= $l['building_id'] === null ? '<span class="pcm-empty">' . __e('ppcl.lines.all_buildings') . '</span>' : $h((string)$l['building_name']) ?></td>
                        <td data-label="<?= __e('ppcl.lines.c_configs') ?>" class="pcm-num"><?= count($l['configs']) ?></td>
                        <td data-label="<?= __e('ppcl.lines.c_records') ?>" class="pcm-num"><?= (int)$l['records'] ?></td>
                        <td data-label="<?= __e('ppcl.lines.c_status') ?>"><span class="pcm-chip <?= $l['active'] ? 'is-ok' : '' ?>"><?= __e($l['active'] ? 'ppcl.lines.active' : 'ppcl.lines.inactive') ?></span></td>
                        <?php if ($canEdit || $canDelete): ?>
                        <td data-label="<?= __e('ppcl.lines.c_actions') ?>">
                            <div class="pcm-row-actions">
                            <?php if ($canEdit): ?>
                                <a class="pill-btn pill-sm" href="<?= $h('/_ppcl/lines.php?' . http_build_query(['edit' => $l['id']]) . '#ppclLineForm') ?>"><?= __e('ppcl.lines.edit') ?></a>
                                <form method="POST" action="/_ppcl/lines.php" class="pcm-inline-form">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="<?= $l['active'] ? 'deactivate' : 'reactivate' ?>">
                                    <input type="hidden" name="line_id" value="<?= $h($l['id']) ?>">
                                    <button type="submit" class="pill-btn pill-sm<?= $l['active'] ? ' pill-warning' : '' ?>"><?= __e($l['active'] ? 'ppcl.lines.deactivate' : 'ppcl.lines.reactivate') ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if ($canDelete && !$used): ?>
                                <form method="POST" action="/_ppcl/lines.php" class="pcm-inline-form">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="line_id" value="<?= $h($l['id']) ?>">
                                    <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>"
                                            data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.lines.confirm_delete', ['name' => $l['name']]) ?>, <?= __jsa('ppcl.lines.delete') ?>)"><?= __e('ppcl.lines.delete') ?></button>
                                </form>
                            <?php elseif ($canDelete): ?>
                                <span class="pcm-empty ppcl-line-kept"><?= __e('ppcl.lines.in_use') ?></span>
                            <?php endif; ?>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
