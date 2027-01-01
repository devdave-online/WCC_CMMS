<?php
/**
 * Production Performance - the reason codes people pick on the shop floor: why a line stopped (downtime) and why a
 * part was scrapped (scrap categories). Replaces the studio's Config tab "Downtime & scrap".
 *
 *   /_ppr/reasons.php   ?kind=downtime|scrap&edit=<id>
 *
 * View: ppr.config.view or ppr.config.edit (inc/ppr.php). Every write: ppr.config.edit, POST + CSRF + PRG. A code is
 * unique within its kind; the built-in codes and any code a record uses are deactivated, never deleted.
 * Rules: inc/ppr_setup.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppr.config.view') && !can('ppr.config.edit')) { require_perm('ppr.config.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr_setup.php';

$pdo = get_wcc_db_connection();
$canEdit = can('ppr.config.edit');

/* ------------------------------------------------------------------ writes (PRG) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$canEdit) { require_perm('ppr.config.edit'); }
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor  = ppr_setup_actor();
    $action = (string)($_POST['action'] ?? '');
    $kind   = (string)($_POST['kind'] ?? '');
    $id     = (string)($_POST['id'] ?? '');
    $r = match ($action) {
        'reason_save'   => ppr_setup_reason_save($pdo, $kind, $_POST, $actor),
        'reason_toggle' => ppr_setup_reason_toggle($pdo, $kind, $id, $actor),
        'reason_delete' => ppr_setup_reason_delete($pdo, $kind, $id, $actor),
        default         => ppr_setup_fail(__('ppr.setup.err_action')),
    };
    $_SESSION['ppr_notice'] = $r['ok'] ? ['ok', (string)($r['msg'] ?? '')] : ['err', (string)($r['error'] ?? '')];
    $anchor = in_array($kind, PPR_REASON_KINDS, true) ? '#reasons-' . $kind : '';
    if (!$r['ok'] && $action === 'reason_save') {
        $_SESSION['ppr_form'] = $_POST;
        header('Location: /_ppr/reasons.php' . ($id !== '' && $anchor !== '' ? '?kind=' . $kind . '&edit=' . rawurlencode($id) : '') . $anchor);
        exit;
    }
    header('Location: /_ppr/reasons.php' . $anchor);
    exit;
}

/* ------------------------------------------------------------------ read */
$notice = $_SESSION['ppr_notice'] ?? null;
$form   = $_SESSION['ppr_form'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_form']);

$editKind = in_array($_GET['kind'] ?? '', PPR_REASON_KINDS, true) ? (string)$_GET['kind'] : '';
$editId = (string)($_GET['edit'] ?? '');
if (!preg_match(PPR_SETUP_ID_RE, $editId)) { $editId = ''; }
$lists = [];
$refs = [];
foreach (PPR_REASON_KINDS as $k) {
    $lists[$k] = ppr_setup_reasons($pdo, $k);
    foreach ($lists[$k] as $row) { $refs[$k][(string)$row['id']] = ppr_setup_refs($pdo, 'reason', (string)$row['id']); }
}

$page_title = __('ppr.page.reasons');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-setup.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$e = static fn(mixed $v): string => htmlspecialchars((string)(is_scalar($v) ? $v : ''), ENT_QUOTES, 'UTF-8');
$csrf = $e(wcc_csrf_token());
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppr.page.reasons') ?></h1>
        <p><?= __e('ppr.reasons.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <?php if (!$canEdit): ?><p class="pcm-empty ppr-setup-readonly"><?= __e('ppr.setup.read_only') ?></p><?php endif; ?>

    <?php foreach (PPR_REASON_KINDS as $kind):
        $rows = $lists[$kind];
        /* the form of this kind: an edit (?kind=&edit=), the values a refused save came back with, or a blank add */
        $editRow = $canEdit && $editKind === $kind && $editId !== '' ? ppr_setup_reason_row($pdo, $kind, $editId) : null;
        $rf = ['id' => '', 'code' => '', 'name' => '', 'sort_order' => ''];
        if (is_array($form) && ($form['action'] ?? '') === 'reason_save' && ($form['kind'] ?? '') === $kind) { $rf = $form; }
        elseif ($editRow !== null) { $rf = $editRow; }
        $editing = (string)($rf['id'] ?? '') !== '';
        $fv = static fn(string $k): string => htmlspecialchars((string)(is_scalar($rf[$k] ?? null) ? $rf[$k] : ''), ENT_QUOTES, 'UTF-8');
    ?>
    <section class="pcm-panel" id="reasons-<?= $e($kind) ?>" aria-labelledby="pprReasons-<?= $e($kind) ?>">
        <h2 id="pprReasons-<?= $e($kind) ?>"><?= __e('ppr.reasons.title_' . $kind) ?> <span class="pcm-chip"><?= count($rows) ?></span></h2>
        <p class="pcm-empty"><?= __e('ppr.reasons.hint_' . $kind) ?></p>
        <?php if ($rows === []): ?>
            <p class="pcm-empty"><?= __e('ppr.reasons.empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('ppr.reasons.f_code') ?></th>
                    <th><?= __e('ppr.reasons.f_label') ?></th>
                    <th><?= __e('ppr.setup.f_sort') ?></th>
                    <th><?= __e('common.status') ?></th>
                    <?php if ($canEdit): ?><th><?= __e('common.actions') ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $rid = (string)$row['id'];
                    $seed = ppr_setup_is_seed($kind, $rid);
                    $used = ($refs[$kind][$rid] ?? []) !== []; ?>
                    <tr class="<?= (int)$row['active'] === 1 ? '' : 'is-inactive' ?><?= $editRow !== null && (string)$editRow['id'] === $rid ? ' is-current' : '' ?>">
                        <td data-label="<?= __e('ppr.reasons.f_code') ?>"><span class="ppr-code"><?= $e($row['code']) ?></span></td>
                        <td data-label="<?= __e('ppr.reasons.f_label') ?>"><?= $e($row['name']) ?></td>
                        <td data-label="<?= __e('ppr.setup.f_sort') ?>" class="pcm-num"><?= (int)$row['sort_order'] ?></td>
                        <td data-label="<?= __e('common.status') ?>">
                            <?= (int)$row['active'] === 1 ? '<span class="pcm-chip is-ok">' . __e('common.active') . '</span>' : '<span class="pcm-chip">' . __e('common.inactive') . '</span>' ?>
                            <?php if ($seed): ?> <span class="pcm-chip is-info"><?= __e('ppr.reasons.builtin') ?></span><?php endif; ?>
                            <?php if ($used): ?> <span class="pcm-chip is-warn" title="<?= $e(ppr_setup_in_use((string)$row['code'], $refs[$kind][$rid])) ?>"><?= __e('ppr.setup.in_use_short') ?></span><?php endif; ?>
                        </td>
                        <?php if ($canEdit): ?>
                        <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions">
                            <a class="pill-btn pill-sm" href="/_ppr/reasons.php?kind=<?= $e($kind) ?>&amp;edit=<?= $e(rawurlencode($rid)) ?>#reasons-<?= $e($kind) ?>"><?= __e('common.edit') ?></a>
                            <form method="POST" action="/_ppr/reasons.php" class="pcm-inline-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="reason_toggle">
                                <input type="hidden" name="kind" value="<?= $e($kind) ?>">
                                <input type="hidden" name="id" value="<?= $e($rid) ?>">
                                <button type="submit" class="pill-btn pill-sm"><?= __e((int)$row['active'] === 1 ? 'ppr.setup.deactivate' : 'ppr.setup.reactivate') ?></button>
                            </form>
                            <?php if (!$seed && !$used): /* built-in or used: deactivate only - the server refuses the delete too */ ?>
                            <form method="POST" action="/_ppr/reasons.php" class="pcm-inline-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="reason_delete">
                                <input type="hidden" name="kind" value="<?= $e($kind) ?>">
                                <input type="hidden" name="id" value="<?= $e($rid) ?>">
                                <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppr.reasons.confirm_delete') ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
                            </form>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if ($canEdit): ?>
        <form method="POST" action="/_ppr/reasons.php" class="ppr-row-form">
            <h3><?= __e($editing ? 'ppr.reasons.edit_' . $kind : 'ppr.reasons.add_' . $kind) ?></h3>
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="reason_save">
            <input type="hidden" name="kind" value="<?= $e($kind) ?>">
            <input type="hidden" name="id" value="<?= $fv('id') ?>">
            <label><?= __e('ppr.reasons.f_code') ?>
                <input type="text" name="code" required maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{0,31}" value="<?= $fv('code') ?>" placeholder="<?= $kind === 'downtime' ? 'MAT' : 'VIS' ?>"></label>
            <label><?= __e('ppr.reasons.f_label') ?>
                <input type="text" name="name" required maxlength="160" value="<?= $fv('name') ?>"></label>
            <label><?= __e('ppr.setup.f_sort') ?>
                <input type="number" name="sort_order" step="1" min="-999999" max="999999" value="<?= $fv('sort_order') ?>" placeholder="50"></label>
            <button type="submit" class="pill-btn pill-info"><?= __e($editing ? 'btn.save' : 'common.add') ?></button>
            <?php if ($editing): ?><a class="pill-btn" href="/_ppr/reasons.php#reasons-<?= $e($kind) ?>"><?= __e('btn.cancel') ?></a><?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
</body>
</html>
