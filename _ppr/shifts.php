<?php
/**
 * Production Performance - shifts and the breaks inside them. A shift that ends at or before its start crosses
 * midnight; a break must lie inside its shift and must not overlap another. Replaces the studio's Config tab
 * "Shifts & breaks".
 *
 *   /_ppr/shifts.php   ?new=1 | ?edit=<shift id> | ?break=<break id>
 *
 * View: ppr.config.view or ppr.config.edit (inc/ppr.php). Every write: ppr.config.edit, POST + CSRF + PRG. Deleting a
 * shift removes its breaks only after a confirm, and only while no production record, schedule row, plan or
 * line-state row uses the shift - otherwise it is deactivated. Rules: inc/ppr_setup.php.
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
    $id     = (string)($_POST['id'] ?? '');
    $r = match ($action) {
        'shift_save'   => ppr_setup_shift_save($pdo, $_POST, $actor),
        'shift_toggle' => ppr_setup_shift_toggle($pdo, $id, $actor),
        'shift_delete' => ppr_setup_shift_delete($pdo, $id, (string)($_POST['cascade'] ?? '') === '1', $actor),
        'break_save'   => ppr_setup_break_save($pdo, $_POST, $actor),
        'break_delete' => ppr_setup_break_delete($pdo, $id, $actor),
        default        => ppr_setup_fail(__('ppr.setup.err_action')),
    };
    $_SESSION['ppr_notice'] = $r['ok'] ? ['ok', (string)($r['msg'] ?? '')] : ['err', (string)($r['error'] ?? '')];
    $shiftOf = static function (string $breakId) use ($pdo): string {
        $b = ppr_setup_row($pdo, 'ppr_breaks', $breakId);
        return $b !== null ? (string)$b['shift_id'] : '';
    };
    $to = '/_ppr/shifts.php';
    if (!$r['ok'] && $action === 'shift_save') {
        $_SESSION['ppr_form'] = $_POST;
        $to .= '?' . ($id !== '' ? 'edit=' . rawurlencode($id) : 'new=1');
    } elseif (!$r['ok'] && $action === 'break_save') {
        $_SESSION['ppr_form'] = $_POST;
        $to .= ($id !== '' ? '?break=' . rawurlencode($id) : '') . '#shift-' . rawurlencode($id !== '' ? $shiftOf($id) : (string)($_POST['shift_id'] ?? ''));
    } elseif (in_array($action, ['break_save', 'break_delete'], true)) {
        $sid = (string)($_POST['shift_id'] ?? '');
        if (preg_match(PPR_SETUP_ID_RE, $sid)) { $to .= '#shift-' . $sid; }
    } elseif ($r['ok'] && in_array($action, ['shift_save', 'shift_toggle'], true)) {
        $to .= '#shift-' . rawurlencode((string)($r['id'] ?? ''));
    }
    header('Location: ' . $to);
    exit;
}

/* ------------------------------------------------------------------ read */
$notice = $_SESSION['ppr_notice'] ?? null;
$form   = $_SESSION['ppr_form'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_form']);

$shifts = ppr_setup_shifts($pdo);
$editId = (string)($_GET['edit'] ?? '');
if (!preg_match(PPR_SETUP_ID_RE, $editId)) { $editId = ''; }
$breakId = (string)($_GET['break'] ?? '');
if (!preg_match(PPR_SETUP_ID_RE, $breakId)) { $breakId = ''; }

$editShift = $canEdit && $editId !== '' ? ppr_setup_row($pdo, 'ppr_shifts', $editId) : null;
$formIsShift = is_array($form) && ($form['action'] ?? '') === 'shift_save';
$formIsBreak = is_array($form) && ($form['action'] ?? '') === 'break_save';
$showForm = $canEdit && ($editShift !== null || isset($_GET['new']) || $formIsShift);
$f = $formIsShift ? $form : ($editShift ?? ['id' => '', 'name' => '', 'code' => '', 'start_time' => '', 'end_time' => '']);
$editBreak = $canEdit && $breakId !== '' ? ppr_setup_row($pdo, 'ppr_breaks', $breakId) : null;
$refs = [];
foreach ($shifts as $s) { $refs[(string)$s['id']] = ppr_setup_refs($pdo, 'shift', (string)$s['id']); }

$page_title = __('ppr.page.shifts');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-setup.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$e = static fn(mixed $v): string => htmlspecialchars((string)(is_scalar($v) ? $v : ''), ENT_QUOTES, 'UTF-8');
$v = static fn(string $k): string => htmlspecialchars(ppr_setup_hm_or((string)(is_scalar($f[$k] ?? null) ? $f[$k] : ''), $k), ENT_QUOTES, 'UTF-8');
$csrf = $e(wcc_csrf_token());

?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.shifts') ?></h1>
            <p><?= __e('ppr.shifts.intro') ?></p>
        </div>
        <?php if ($canEdit && !$showForm): ?><a class="pill-btn pill-success" href="/_ppr/shifts.php?new=1">+ <?= __e('ppr.shifts.new') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <?php if (!$canEdit): ?><p class="pcm-empty ppr-setup-readonly"><?= __e('ppr.setup.read_only') ?></p><?php endif; ?>

    <?php if ($showForm): ?>
    <section class="pcm-panel" aria-labelledby="pprShiftForm">
        <h2 id="pprShiftForm"><?= __e((string)($f['id'] ?? '') !== '' ? 'ppr.shifts.edit' : 'ppr.shifts.new') ?></h2>
        <form method="POST" class="pcm-form" action="/_ppr/shifts.php">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="shift_save">
            <input type="hidden" name="id" value="<?= $v('id') ?>">
            <label><?= __e('common.name') ?>
                <input type="text" name="name" maxlength="120" required value="<?= $v('name') ?>"></label>
            <label><?= __e('ppr.shifts.f_code') ?>
                <input type="text" name="code" maxlength="40" value="<?= $v('code') ?>">
                <span class="hint"><?= __e('ppr.shifts.f_code_hint') ?></span></label>
            <label><?= __e('ppr.shifts.f_start') ?>
                <input type="time" name="start_time" required value="<?= $v('start_time') ?>"></label>
            <label><?= __e('ppr.shifts.f_end') ?>
                <input type="time" name="end_time" required value="<?= $v('end_time') ?>">
                <span class="hint"><?= __e('ppr.shifts.f_end_hint') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('btn.save') ?></button>
                <a class="pill-btn" href="/_ppr/shifts.php"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($shifts === []): ?>
        <section class="pcm-panel"><p class="pcm-empty"><?= __e('ppr.shifts.empty') ?></p></section>
    <?php endif; ?>

    <?php foreach ($shifts as $i => $s):
        $sid = (string)$s['id'];
        $len = ppr_setup_shift_length((string)$s['start_time'], (string)$s['end_time']);
        $brk = 0;
        foreach ($s['breaks'] as $b) {
            $brk += max(0, ppr_setup_offset((string)$s['start_time'], (string)$b['end_time']) - ppr_setup_offset((string)$s['start_time'], (string)$b['start_time']));
        }
        $nBreaks = count($s['breaks']);
        $used = $refs[$sid] !== [];
        $thisBreak = $editBreak !== null && (string)$editBreak['shift_id'] === $sid ? $editBreak : null;
        $bf = ['id' => '', 'name' => '', 'start_time' => '', 'end_time' => ''];
        if ($formIsBreak && is_array($form) && ((string)($form['shift_id'] ?? '') === $sid || ($thisBreak !== null && (string)($form['id'] ?? '') === (string)$thisBreak['id']))) {
            $bf = $form;
        } elseif ($thisBreak !== null) {
            $bf = $thisBreak;
        }
        $bv = static fn(string $k): string => htmlspecialchars(ppr_setup_hm_or((string)(is_scalar($bf[$k] ?? null) ? $bf[$k] : ''), $k), ENT_QUOTES, 'UTF-8');
    ?>
    <section class="pcm-panel ppr-shift" id="shift-<?= $e($sid) ?>" aria-labelledby="pprShift<?= (int)$i ?>">
        <div class="ppr-shift-head">
            <h2 id="pprShift<?= (int)$i ?>"><?= $e($s['name']) ?><?php if ((string)($s['code'] ?? '') !== ''): ?> <span class="pcm-chip"><?= $e($s['code']) ?></span><?php endif; ?></h2>
            <div class="ppr-shift-meta">
                <span class="ppr-shift-time"><?= $e(ppr_setup_hm((string)$s['start_time']) . ' – ' . ppr_setup_hm((string)$s['end_time'])) ?></span>
                <?php if ((int)$s['crosses_midnight'] === 1): ?><span class="pcm-chip is-info"><?= __e('ppr.shifts.crosses_midnight') ?></span><?php endif; ?>
                <span class="pcm-chip"><?= __e('ppr.shifts.length', ['total' => ppr_setup_duration($len), 'net' => ppr_setup_duration(max(0, $len - $brk))]) ?></span>
                <?= (int)$s['active'] === 1 ? '<span class="pcm-chip is-ok">' . __e('common.active') . '</span>' : '<span class="pcm-chip">' . __e('common.inactive') . '</span>' ?>
                <?php if ($used): ?><span class="pcm-chip is-warn" title="<?= $e(ppr_setup_in_use((string)$s['name'], $refs[$sid])) ?>"><?= __e('ppr.setup.in_use_short') ?></span><?php endif; ?>
            </div>
            <?php if ($canEdit): ?>
            <div class="ppr-shift-actions">
                <a class="pill-btn pill-sm" href="/_ppr/shifts.php?edit=<?= $e(rawurlencode($sid)) ?>"><?= __e('common.edit') ?></a>
                <form method="POST" action="/_ppr/shifts.php" class="pcm-inline-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="shift_toggle">
                    <input type="hidden" name="id" value="<?= $e($sid) ?>">
                    <button type="submit" class="pill-btn pill-sm"><?= __e((int)$s['active'] === 1 ? 'ppr.setup.deactivate' : 'ppr.setup.reactivate') ?></button>
                </form>
                <?php if (!$used): /* a shift something uses is deactivated, never deleted - the server refuses it too */ ?>
                <form method="POST" action="/_ppr/shifts.php" class="pcm-inline-form">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="shift_delete">
                    <input type="hidden" name="id" value="<?= $e($sid) ?>">
                    <input type="hidden" name="cascade" value="1">
                    <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= $nBreaks > 0 ? __jsa('ppr.shifts.confirm_delete_breaks', ['n' => $nBreaks]) : __jsa('ppr.shifts.confirm_delete') ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($s['breaks'] === []): ?>
            <p class="pcm-empty"><?= __e('ppr.shifts.no_breaks') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr>
                    <th><?= __e('ppr.shifts.c_break') ?></th>
                    <th><?= __e('ppr.shifts.f_from') ?></th>
                    <th><?= __e('ppr.shifts.f_to') ?></th>
                    <th><?= __e('ppr.shifts.c_minutes') ?></th>
                    <?php if ($canEdit): ?><th><?= __e('common.actions') ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($s['breaks'] as $b):
                    $mins = intdiv(max(0, ppr_setup_offset((string)$s['start_time'], (string)$b['end_time']) - ppr_setup_offset((string)$s['start_time'], (string)$b['start_time'])), 60); ?>
                    <tr<?= $thisBreak !== null && (string)$thisBreak['id'] === (string)$b['id'] ? ' class="is-current"' : '' ?>>
                        <td data-label="<?= __e('ppr.shifts.c_break') ?>"><?= $e($b['name']) ?></td>
                        <td data-label="<?= __e('ppr.shifts.f_from') ?>" class="pcm-num"><?= $e(ppr_setup_hm((string)$b['start_time'])) ?></td>
                        <td data-label="<?= __e('ppr.shifts.f_to') ?>" class="pcm-num"><?= $e(ppr_setup_hm((string)$b['end_time'])) ?></td>
                        <td data-label="<?= __e('ppr.shifts.c_minutes') ?>" class="pcm-num"><?= (int)$mins ?></td>
                        <?php if ($canEdit): ?>
                        <td data-label="<?= __e('common.actions') ?>" class="pcm-row-actions">
                            <a class="pill-btn pill-sm" href="/_ppr/shifts.php?break=<?= $e(rawurlencode((string)$b['id'])) ?>#shift-<?= $e($sid) ?>"><?= __e('common.edit') ?></a>
                            <form method="POST" action="/_ppr/shifts.php" class="pcm-inline-form">
                                <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                <input type="hidden" name="action" value="break_delete">
                                <input type="hidden" name="id" value="<?= $e($b['id']) ?>">
                                <input type="hidden" name="shift_id" value="<?= $e($sid) ?>">
                                <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppr.shifts.confirm_delete_break') ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if ($canEdit): $editing = (string)($bf['id'] ?? '') !== ''; ?>
        <form method="POST" action="/_ppr/shifts.php" class="ppr-row-form">
            <h3><?= __e($editing ? 'ppr.shifts.edit_break' : 'ppr.shifts.add_break') ?></h3>
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="break_save">
            <input type="hidden" name="id" value="<?= $bv('id') ?>">
            <input type="hidden" name="shift_id" value="<?= $e($sid) ?>">
            <label><?= __e('common.name') ?>
                <input type="text" name="name" maxlength="120" value="<?= $bv('name') ?>" placeholder="<?= __e('ppr.shifts.break_placeholder') ?>"></label>
            <label><?= __e('ppr.shifts.f_from') ?>
                <input type="time" name="start_time" required value="<?= $bv('start_time') ?>"></label>
            <label><?= __e('ppr.shifts.f_to') ?>
                <input type="time" name="end_time" required value="<?= $bv('end_time') ?>"></label>
            <button type="submit" class="pill-btn pill-info"><?= __e($editing ? 'btn.save' : 'ppr.shifts.add_break_btn') ?></button>
            <?php if ($editing): ?><a class="pill-btn" href="/_ppr/shifts.php#shift-<?= $e($sid) ?>"><?= __e('btn.cancel') ?></a><?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</main>
</body>
</html>
