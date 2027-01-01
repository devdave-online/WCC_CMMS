<?php
/**
 * Process Parameters (PPCL) - one configuration's checklist: its parameter sets and parameters in run order, the
 * lines that may run it, per-line limits, and the must-check schedule Coverage reads. Rebuild of 2026-10-13: this
 * replaces the studio's configurator detail, which edited a copy in the browser and saved the whole store.
 *
 *   /_ppcl/configuration.php?id=<process id>            the configuration (structure.php links here)
 *   ...&set=<set id> | &add=<set id> | &param=<param id> one inline form open
 *   ...&copy=1                                           "Make a copy" inside the same product (OP-112, action cfg.duplicate)
 *
 * ppcl.config.view or ppcl.config.edit to look; ppcl.config.edit to change anything. Every change is one POST
 * (PRG), one revision and its audit rows - see inc/ppcl_params.php, which also documents the stored JSON.
 * Sign-off and registration limit (OP-12, 0064): "sign off the record" (mandate the final signature or show no pad)
 * and the allowance the daily schedule is multiplied by before a registration is flagged (action signoff.save).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppcl.config.view') && !can('ppcl.config.edit')) { require_perm('ppcl.config.view'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/error.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_params.php';
require_once __DIR__ . '/../inc/ppcl_structure.php';
require_once __DIR__ . '/../inc/ppcl_overrate.php';

$pdo     = get_wcc_db_connection();
$canEdit = can('ppcl.config.edit');
$id      = is_string($_GET['id'] ?? null) ? trim((string)$_GET['id']) : '';
$cfg     = ppcl_cfg_get($pdo, $id);
if ($cfg === null) {
    wcc_user_error(__('ppcl.configuration.not_found'), '', 404);
}
$self = '/_ppcl/configuration.php?id=' . rawurlencode($id);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    if (!$canEdit) { require_perm('ppcl.config.edit'); }
    $actor  = ppcl_params_actor($pdo, (int)$_SESSION['user_id']);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $rev    = is_string($_POST['rev'] ?? null) && ctype_digit($_POST['rev']) ? (int)$_POST['rev'] : -1;
    if ($action === 'cfg.duplicate') {   /* OP-112: a new configuration beside this one; this one is not changed */
        $r = ppcl_cfg_duplicate($pdo, $actor, $id, $rev, $_POST['name'] ?? '', !empty($_POST['copy_lines']), !empty($_POST['copy_limits']));
        if (!$r['ok']) {
            $_SESSION['ppcl_notice'] = ['err', (string)$r['error']];
            $_SESSION['ppcl_form'] = $_POST;
            header('Location: ' . $self . '&copy=1#ppclCopy');
            exit;
        }
        $_SESSION['ppcl_notice'] = ['ok', __('ppcl.configuration.copied', ['name' => $r['name']])
            . ($r['skipped'] > 0 ? ' ' . __n('ppcl.configuration.copied_skipped', $r['skipped']) : '')];
        header('Location: /_ppcl/configuration.php?id=' . rawurlencode((string)$r['id']));
        exit;
    }
    $choices = ppcl_cfg_line_choices($pdo, $cfg['row']['building_id'] !== null ? (string)$cfg['row']['building_id'] : null, $cfg['model']['lines']);

    $fn = match ($action) {
        'set.create', 'set.update', 'set.move', 'set.delete', 'param.save', 'param.move', 'param.delete'
            => static fn(array $m): array => ppcl_params_edit($m, $action, $_POST),
        'lines.save'
            => static fn(array $m): array => ppcl_cfg_assign_lines($m, is_array($_POST['lines'] ?? null) ? $_POST['lines'] : [], $choices),
        'limits.save'
            => static function (array $m) use ($choices): array {
                $lid = is_string($_POST['line_id'] ?? null) ? $_POST['line_id'] : '';
                $name = $lid;
                foreach ($choices as $c) { if ($c['id'] === $lid) { $name = $c['name']; } }
                return ppcl_cfg_set_overrides($m, $lid, $name, is_array($_POST['ovr'] ?? null) ? $_POST['ovr'] : []);
            },
        'schedule.save'
            => static fn(array $m): array => ppcl_cfg_set_schedule($m, $_POST),
        'signoff.save'   /* OP-12: "sign off the record" and the registration allowance */
            => static fn(array $m): array => ppcl_cfg_set_signoff($m, $_POST),
        default => null,
    };
    if ($fn === null) {
        $_SESSION['ppcl_notice'] = ['err', __('ppcl.params.err_action')];
        header('Location: ' . $self);
        exit;
    }
    $r = ppcl_params_mutate($pdo, 'process', $id, $rev, $actor, $fn);
    $anchor = $r['anchor'] !== '' ? '#' . rawurlencode((string)$r['anchor']) : '';
    if (!$r['ok']) {
        $_SESSION['ppcl_notice'] = ['err', (string)$r['error']];
        $_SESSION['ppcl_form'] = $_POST;
        $reopen = '';
        if ($action === 'param.save') {
            $pid = is_string($_POST['param_id'] ?? null) ? $_POST['param_id'] : '';
            $sid = is_string($_POST['set_id'] ?? null) ? $_POST['set_id'] : '';
            $reopen = $pid !== '' ? '&param=' . rawurlencode($pid) : '&add=' . rawurlencode($sid);
            $anchor = '#ppclParamForm';
        } elseif ($action === 'set.update') {
            $sid = is_string($_POST['set_id'] ?? null) ? $_POST['set_id'] : '';
            $reopen = '&set=' . rawurlencode($sid);
        }
        header('Location: ' . $self . $reopen . $anchor);
        exit;
    }
    $_SESSION['ppcl_notice'] = $r['changed'] ? ['ok', __('ppcl.params.saved', ['rev' => $r['revision']])] : ['ok', __('ppcl.params.unchanged')];
    header('Location: ' . $self . $anchor);
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$form   = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_form']);

$row     = $cfg['row'];
$model   = $cfg['model'];
$sets    = $model['sets'];
$rev     = (int)$row['revision'];
$bid     = $row['building_id'] !== null ? (string)$row['building_id'] : null;
$choices = ppcl_cfg_line_choices($pdo, $bid, $model['lines']);
$lineName = [];
foreach ($choices as $c) { $lineName[$c['id']] = $c['name'] . ($c['code'] !== '' ? ' (' . $c['code'] . ')' : ''); }
$numParams = [];
foreach ($sets as $s) {
    foreach ($s['parameters'] as $p) {
        if ($p['type'] === 'number') { $numParams[] = ['set' => (string)$s['name'], 'p' => $p]; }
    }
}
$ovrCount = [];
foreach ($model['overrides'] as $map) {
    foreach (array_keys($map) as $pid) { $ovrCount[(string)$pid] = ($ovrCount[(string)$pid] ?? 0) + 1; }
}
$dups = ppcl_params_duplicate_ids($sets);
$hasSchedule = ppcl_params_has_schedule($pdo);
$sched = $model['schedule'];
$getStr = static fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$structHref = is_file(__DIR__ . '/structure.php') ? '/_ppcl/structure.php' : '/ppcl-studio/index.php?view=config';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
$h = static fn(mixed $s): string => htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES, 'UTF-8');
$hidden = static fn(string $act): string => '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="'
    . $act . '"><input type="hidden" name="rev" value="' . $rev . '">';
$dayName = static fn(int $d): string => __('cal.dow_short.' . ($d % 7));
$schedText = static function (?array $s) use ($dayName): string {
    if ($s === null) { return __('ppcl.configuration.sched_none'); }
    $days = count($s['days']) === 7 ? __('ppcl.configuration.sched_every_day') : implode(', ', array_map($dayName, $s['days']));
    return match ($s['mode']) {
        'shift' => __('ppcl.configuration.sched_text_shift', ['days' => $days, 'shifts' => implode(', ', $s['shifts'])]),
        'hours' => __('ppcl.configuration.sched_text_hours', ['days' => $days, 'hours' => (int)$s['hours']]),
        default => __('ppcl.configuration.sched_text_daily', ['days' => $days]),
    };
};

require_once __DIR__ . '/param_editor.php';
$page_title = (string)$row['name'] . ' · ' . __('ppcl.configuration.title');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppcl-config.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap ppcl-config">
    <header class="pcm-head pcm-person-head">
        <div>
            <nav class="ppcl-crumbs" aria-label="<?= __e('ppcl.configuration.path') ?>">
                <a href="<?= $h($structHref) ?>"><?= __e('ppcl.page.structure') ?></a>
                <?php foreach (['building', 'project', 'family', 'product'] as $k): ?>
                    <span aria-hidden="true">›</span> <span><?= $cfg['path'][$k] !== null ? $h($cfg['path'][$k]) : '—' ?></span>
                <?php endforeach; ?>
            </nav>
            <h1><?= $h($row['name']) ?></h1>
            <?php if ((string)($row['description'] ?? '') !== ''): ?><p><?= $h($row['description']) ?></p><?php endif; ?>
            <p class="ppcl-meta">
                <span class="pcm-chip is-info"><?= __e('ppcl.configuration.revision', ['rev' => $rev]) ?></span>
                <?php if ($row['source_template_id'] !== null): ?>
                    <span class="pcm-chip"><?= $row['template_name'] !== null
                        ? __e('ppcl.configuration.from_template', ['name' => (string)$row['template_name'], 'rev' => (int)$row['source_template_revision']])
                        : __e('ppcl.configuration.from_template_gone') ?></span>
                <?php endif; ?>
                <?php if ($model['lines'] === []): ?>
                    <span class="pcm-chip is-warn"><?= __e('ppcl.configuration.no_lines') ?></span>
                <?php else: ?>
                    <span class="pcm-chip is-ok"><?= $h(__n('ppcl.configuration.n_lines', count($model['lines']))) ?></span>
                <?php endif; ?>
                <span class="pcm-chip"><?= $h($schedText($sched)) ?></span>
                <span class="pcm-chip<?= $model['recordSignature'] ? ' is-info' : '' ?>"><?= __e($model['recordSignature'] ? 'ppcl.configuration.chip_record_sig' : 'ppcl.configuration.chip_record_nosig') ?></span>
            </p>
        </div>
        <?php if ($canEdit): ?>
            <div class="pcm-row-actions">
                <a class="pill-btn" href="<?= $h($self) ?>&amp;copy=1#ppclCopy"><?= __e('ppcl.configuration.duplicate') ?></a>
                <a class="pill-btn" href="/_ppcl/templates.php?copy=1&amp;source=<?= $h(rawurlencode((string)$row['product_id'])) ?>&amp;cfg=<?= $h(rawurlencode($id)) ?>"><?= __e('ppcl.configuration.copy') ?></a>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $h($notice[1]) ?></div>
    <?php endif; ?>
    <?php if (!$canEdit): ?>
        <div class="pcm-notice is-ok ppcl-readonly" role="note"><?= __e('ppcl.configuration.read_only') ?></div>
    <?php endif; ?>
    <?php if ($dups !== []): ?>
        <div class="pcm-notice is-err" role="alert"><?= __e('ppcl.configuration.dup_ids', ['ids' => implode(', ', $dups)]) ?></div>
    <?php endif; ?>

    <?php if ($canEdit && $getStr('copy') === '1'):   /* OP-112 */
        $useForm = is_array($form) && ($form['action'] ?? '') === 'cfg.duplicate';
        $fName = $useForm ? (string)(is_scalar($form['name'] ?? null) ? $form['name'] : '') : ppcl_cfg_copy_name($pdo, (string)$row['product_id'], (string)$row['name']);
        $fLines = $useForm ? !empty($form['copy_lines']) : true;
        $fLimits = $useForm ? !empty($form['copy_limits']) : true; ?>
    <section class="pcm-panel" id="ppclCopy" aria-labelledby="ppclCopyTitle">
        <h2 id="ppclCopyTitle"><?= __e('ppcl.configuration.duplicate_title', ['name' => (string)$row['name']]) ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.configuration.duplicate_intro') ?></p>
        <form method="POST" action="<?= $h($self) ?>" class="pcm-form"><?= $hidden('cfg.duplicate') ?>
            <label class="full"><?= __e('ppcl.structure.f_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_STRUCT_NAME_MAX ?>" value="<?= $h($fName) ?>">
                <span class="hint"><?= __e('ppcl.structure.f_name_hint', ['max' => PPCL_STRUCT_NAME_MAX]) ?></span></label>
            <?php if ($model['lines'] !== []): ?>
            <label class="check full"><input type="checkbox" name="copy_lines" value="1" id="ppclCopyLines"<?= $fLines ? ' checked' : '' ?>>
                <?= $h(__n('ppcl.configuration.duplicate_lines', count($model['lines']))) ?></label>
                <?php if ($model['overrides'] !== []): ?>
            <label class="check full"><input type="checkbox" name="copy_limits" value="1" id="ppclCopyLimits"<?= $fLimits ? ' checked' : '' ?>>
                <?= __e('ppcl.configuration.duplicate_limits') ?> <span class="hint"><?= __e('ppcl.configuration.duplicate_limits_hint') ?></span></label>
                <?php endif; ?>
            <?php endif; ?>
            <div class="full pcm-row-actions">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.configuration.duplicate_submit') ?></button>
                <a class="pill-btn" href="<?= $h($self) ?>"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
        <script nonce="<?= WCC_CN ?>">
        (function () {   /* limits belong to lines: without the lines there is nothing to take over */
            var l = document.getElementById('ppclCopyLines'), m = document.getElementById('ppclCopyLimits');
            if (!l || !m) { return; }
            function sync() { m.disabled = !l.checked; }
            l.addEventListener('change', sync); sync();
        })();
        </script>
    </section>
    <?php endif; ?>

    <?php ppcl_param_editor_render([
        'action' => $self, 'rev' => $rev, 'sets' => $sets, 'canEdit' => $canEdit,
        'editParam' => $getStr('param'), 'addTo' => $getStr('add'), 'editSet' => $getStr('set'),
        'form' => is_array($form) ? $form : null, 'ovrCount' => $ovrCount,
    ]); ?>

    <section class="pcm-panel" id="ppclLines" aria-labelledby="ppclLinesTitle">
        <h2 id="ppclLinesTitle"><?= __e('ppcl.configuration.lines') ?> <span class="pcm-chip"><?= count($model['lines']) ?></span></h2>
        <p class="pcm-empty"><?= __e('ppcl.configuration.lines_intro', ['building' => (string)($cfg['path']['building'] ?? '—')]) ?></p>
        <?php if ($canEdit): ?>
            <?php if ($choices === []): ?>
                <p class="pcm-notice is-err"><?= __e('ppcl.configuration.lines_none') ?></p>
            <?php else: ?>
            <form method="POST" action="<?= $h($self) ?>" class="ppcl-lines-form"><?= $hidden('lines.save') ?>
                <div class="ppcl-checklist">
                <?php foreach ($choices as $c): ?>
                    <label class="check"><input type="checkbox" name="lines[]" value="<?= $h($c['id']) ?>"<?= $c['assigned'] ? ' checked' : '' ?>>
                        <span><?= $h($c['name']) ?><?= $c['code'] !== '' ? ' <span class="pcm-empty">(' . $h($c['code']) . ')</span>' : '' ?></span>
                        <?php if (!$c['active']): ?><span class="pcm-chip is-warn"><?= __e('ppcl.configuration.line_inactive') ?></span><?php endif; ?>
                        <?php if ($c['active'] && !$c['allowed']): ?><span class="pcm-chip is-warn"><?= __e('ppcl.configuration.line_other_building', ['building' => $c['building_name'] !== '' ? $c['building_name'] : '—']) ?></span><?php endif; ?>
                    </label>
                <?php endforeach; ?>
                </div>
                <p class="pcm-empty"><?= __e('ppcl.configuration.lines_hint') ?></p>
                <button type="submit" class="pill-btn pill-success"><?= __e('ppcl.configuration.lines_save') ?></button>
            </form>
            <?php endif; ?>
        <?php elseif ($model['lines'] === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.configuration.no_lines') ?></p>
        <?php else: ?>
            <ul class="ppcl-line-list">
                <?php foreach ($model['lines'] as $lid): ?><li><?= $h($lineName[$lid] ?? $lid) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" id="ppclLimits" aria-labelledby="ppclLimitsTitle">
        <h2 id="ppclLimitsTitle"><?= __e('ppcl.configuration.limits') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.configuration.limits_intro') ?></p>
        <?php if ($model['lines'] === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.configuration.limits_no_lines') ?></p>
        <?php elseif ($numParams === []): ?>
            <p class="pcm-empty"><?= __e('ppcl.configuration.limits_no_numbers') ?></p>
        <?php else: foreach ($model['lines'] as $lid): $ovr = $model['overrides'][$lid] ?? []; ?>
            <h3 class="pcm-sub" id="limits-<?= $h($lid) ?>"><?= $h($lineName[$lid] ?? $lid) ?></h3>
            <?php if ($canEdit): ?><form method="POST" action="<?= $h($self) ?>"><?= $hidden('limits.save') ?>
                <input type="hidden" name="line_id" value="<?= $h($lid) ?>"><?php endif; ?>
            <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack ppcl-limits">
                <thead><tr>
                    <th><?= __e('ppcl.params.c_param') ?></th>
                    <th><?= __e('ppcl.configuration.c_base') ?></th>
                    <th><?= __e('ppcl.configuration.c_line_min') ?></th>
                    <th><?= __e('ppcl.configuration.c_line_max') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($numParams as $np): $p = $np['p']; $pid = (string)$p['id']; $o = $ovr[$pid] ?? [];
                    $oMin = array_key_exists('min', $o) ? ppcl_ed_num($o['min']) : '';
                    $oMax = array_key_exists('max', $o) ? ppcl_ed_num($o['max']) : ''; ?>
                    <tr<?= $o !== [] ? ' class="is-current"' : '' ?>>
                        <td data-label="<?= __e('ppcl.params.c_param') ?>"><strong><?= $h($p['label']) ?></strong><br><span class="pcm-empty"><?= $h($np['set']) ?></span></td>
                        <td data-label="<?= __e('ppcl.configuration.c_base') ?>"><?= $h(ppcl_ed_limits($p)) ?></td>
                        <?php if ($canEdit): ?>
                        <td data-label="<?= __e('ppcl.configuration.c_line_min') ?>"><input type="text" inputmode="decimal" maxlength="32" class="ppcl-num-input"
                            name="ovr[<?= $h($pid) ?>][min]" value="<?= $h($oMin) ?>" placeholder="<?= $p['min'] !== null ? $h(ppcl_ed_num($p['min'])) : '—' ?>"
                            aria-label="<?= __e('ppcl.configuration.aria_line_min', ['label' => (string)$p['label']]) ?>"></td>
                        <td data-label="<?= __e('ppcl.configuration.c_line_max') ?>"><input type="text" inputmode="decimal" maxlength="32" class="ppcl-num-input"
                            name="ovr[<?= $h($pid) ?>][max]" value="<?= $h($oMax) ?>" placeholder="<?= $p['max'] !== null ? $h(ppcl_ed_num($p['max'])) : '—' ?>"
                            aria-label="<?= __e('ppcl.configuration.aria_line_max', ['label' => (string)$p['label']]) ?>"></td>
                        <?php else: ?>
                        <td data-label="<?= __e('ppcl.configuration.c_line_min') ?>"><?= $oMin !== '' ? $h($oMin) : '—' ?></td>
                        <td data-label="<?= __e('ppcl.configuration.c_line_max') ?>"><?= $oMax !== '' ? $h($oMax) : '—' ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php if ($canEdit): ?>
                <p class="pcm-toolbar"><button type="submit" class="pill-btn pill-info"><?= __e('ppcl.configuration.limits_save', ['line' => $lineName[$lid] ?? $lid]) ?></button>
                    <span class="pcm-empty grow"><?= __e('ppcl.configuration.limits_hint') ?></span></p>
            </form><?php endif; ?>
        <?php endforeach; endif; ?>
    </section>

    <section class="pcm-panel" id="ppclSchedule" aria-labelledby="ppclScheduleTitle">
        <h2 id="ppclScheduleTitle"><?= __e('ppcl.configuration.schedule') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.configuration.sched_intro') ?></p>
        <?php if (!$hasSchedule): ?>
            <p class="pcm-notice is-err"><?= __e('ppcl.configuration.sched_missing_column') ?></p>
        <?php elseif ($canEdit):
            $useForm = is_array($form) && ($form['action'] ?? '') === 'schedule.save';
            $fMode = $useForm ? (string)($form['mode'] ?? 'none') : ($sched['mode'] ?? 'none');
            $fDays = $useForm ? array_map('intval', is_array($form['days'] ?? null) ? $form['days'] : []) : ($sched['days'] ?? [1, 2, 3, 4, 5, 6, 7]);
            $fShifts = $useForm ? (string)($form['shifts'] ?? '') : implode(', ', $sched['shifts'] ?? []);
            $fHours = $useForm ? (string)($form['hours'] ?? '') : (string)($sched['hours'] ?? 8);
            $suggest = ppcl_params_shift_suggestions($pdo); ?>
        <form method="POST" action="<?= $h($self) ?>" class="pcm-form"><?= $hidden('schedule.save') ?>
            <label><?= __e('ppcl.configuration.sched_mode') ?>
                <select name="mode" data-ppcl-switch="1">
                    <?php foreach (['none' => __('ppcl.configuration.sched_mode_none'), 'daily' => __('ppcl.configuration.sched_mode_daily'),
                                       'shift' => __('ppcl.configuration.sched_mode_shift'), 'hours' => __('ppcl.configuration.sched_mode_hours')] as $mo => $moLabel): ?><option value="<?= $mo ?>"<?= $fMode === $mo ? ' selected' : '' ?>><?= $h($moLabel) ?></option><?php endforeach; ?>
                </select></label>
            <fieldset class="full ppcl-days" data-ppcl-for="daily shift hours">
                <legend><?= __e('ppcl.configuration.sched_days') ?></legend>
                <?php for ($d = 1; $d <= 7; $d++): ?>
                    <label class="check"><input type="checkbox" name="days[]" value="<?= $d ?>"<?= in_array($d, $fDays, true) ? ' checked' : '' ?>> <?= $h(__('cal.dow_long.' . ($d % 7))) ?></label>
                <?php endfor; ?>
            </fieldset>
            <label class="full" data-ppcl-for="shift"><?= __e('ppcl.configuration.sched_shifts') ?>
                <input type="text" name="shifts" maxlength="400" value="<?= $h($fShifts) ?>" placeholder="<?= __e('ppcl.configuration.sched_shifts_ph') ?>">
                <span class="hint"><?= __e('ppcl.configuration.sched_shifts_hint', ['max' => PPCL_SHIFTS_MAX]) ?><?= $suggest !== [] ? ' ' . __e('ppcl.configuration.sched_shifts_known', ['list' => implode(', ', $suggest)]) : '' ?></span></label>
            <label data-ppcl-for="hours"><?= __e('ppcl.configuration.sched_hours') ?>
                <input type="text" inputmode="numeric" name="hours" maxlength="3" value="<?= $h($fHours) ?>">
                <span class="hint"><?= __e('ppcl.configuration.sched_hours_hint') ?></span></label>
            <p class="full pcm-empty"><?= __e('ppcl.configuration.sched_coverage') ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('ppcl.configuration.sched_save') ?></button></div>
        </form>
        <?php else: ?>
            <p><?= $h($schedText($sched)) ?></p>
        <?php endif; ?>
    </section>

    <?php /* OP-12: the record's sign-off signature (mandate or nothing) and the registration limit */
    $hasSignoff = ppcl_params_has_signoff($pdo);
    $expected = ppcl_rate_expected($sched);
    $allow = (float)$model['rateAllowance']; ?>
    <section class="pcm-panel" id="ppclSignoff" aria-labelledby="ppclSignoffTitle">
        <h2 id="ppclSignoffTitle"><?= __e('ppcl.configuration.signoff') ?></h2>
        <p class="pcm-empty"><?= __e('ppcl.configuration.signoff_intro') ?></p>
        <?php if (!$hasSignoff): ?>
            <p class="pcm-notice is-err"><?= __e('ppcl.configuration.signoff_missing_column') ?></p>
        <?php else: ?>
            <p class="ppcl-meta"><span class="pcm-chip<?= $expected !== null ? ' is-info' : '' ?>" id="ppclRateNow"><?= $expected !== null
                ? __e('ppcl.configuration.allowance_now', ['limit' => ppcl_rate_num($expected * $allow), 'expected' => $expected, 'allowance' => ppcl_rate_num($allow)])
                : __e('ppcl.configuration.allowance_no_schedule') ?></span></p>
            <?php if ($canEdit):
                $useForm = is_array($form) && ($form['action'] ?? '') === 'signoff.save';
                $fSig = $useForm ? !empty($form['record_sig']) : (bool)$model['recordSignature'];
                $fAllow = $useForm ? (string)($form['allowance'] ?? '') : ppcl_rate_num($allow); ?>
            <form method="POST" action="<?= $h($self) ?>" class="pcm-form"><?= $hidden('signoff.save') ?>
                <label class="check full"><input type="checkbox" name="record_sig" value="1"<?= $fSig ? ' checked' : '' ?>> <?= __e('ppcl.configuration.f_record_sig') ?></label>
                <label><?= __e('ppcl.configuration.f_allowance') ?>
                    <input type="text" inputmode="decimal" name="allowance" maxlength="5" required value="<?= $h($fAllow) ?>" class="ppcl-num-input">
                    <span class="hint"><?= __e('ppcl.configuration.allowance_hint', ['min' => '1', 'max' => '10']) ?></span></label>
                <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('ppcl.configuration.signoff_save') ?></button></div>
            </form>
            <?php else: ?>
                <p><?= __e($model['recordSignature'] ? 'ppcl.configuration.chip_record_sig' : 'ppcl.configuration.chip_record_nosig') ?> ·
                   <?= __e('ppcl.configuration.allowance_is', ['allowance' => ppcl_rate_num($allow)]) ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
<?php ppcl_param_editor_script(); ?>
</body>
</html>
