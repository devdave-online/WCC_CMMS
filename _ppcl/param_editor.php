<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * PPCL - the parameter-set editor both _ppcl/configuration.php and _ppcl/templates.php show: the sets in run
 * order, their parameters, and the forms that add, rename, reorder, edit and delete them. Server-rendered; every
 * button is a POST form the page handles through inc/ppcl_params.php (ppcl_params_edit). A fragment, not a page.
 *
 *   ppcl_param_editor_render([
 *       'action'    => '/_ppcl/configuration.php?id=..',   form action and the base of every link (keeps ?id=)
 *       'rev'       => 7,                                   the revision the forms were built from
 *       'sets'      => [...],                               ppcl_params_model()['sets']
 *       'canEdit'   => true,
 *       'editParam' => '',  'addTo' => '',  'editSet' => '', which inline form is open (from the query string)
 *       'form'      => null|array,                          the values a refused form posted, to show them again
 *       'ovrCount'  => [paramId => lines overriding it],     configuration only
 *   ]);
 *   ppcl_param_editor_script();                             once per page, after the forms
 */
require_once __DIR__ . '/../inc/partial_only.php';
require_once __DIR__ . '/../inc/ppcl_params.php';

/** A stored number as a person reads it: 2, 2.5, 0.001 - never 2.0 or 1.0E-5. */
function ppcl_ed_num(mixed $n): string
{
    if (is_int($n)) { return (string)$n; }
    if (is_float($n)) {
        $s = rtrim(rtrim(sprintf('%.10F', $n), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
    return is_scalar($n) ? (string)$n : '';
}

function ppcl_ed_h(mixed $s): string
{
    return htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES, 'UTF-8');
}

/** The limits / options cell of one parameter. @param array<string,mixed> $p */
function ppcl_ed_limits(array $p): string
{
    if ($p['type'] === 'number') {
        $min = $p['min'] !== null ? ppcl_ed_num($p['min']) : '—';
        $max = $p['max'] !== null ? ppcl_ed_num($p['max']) : '—';
        $bits = [__('ppcl.params.limits_range', ['min' => $min, 'max' => $max]) . ($p['unit'] !== null ? ' ' . (string)$p['unit'] : '')];
        if ($p['step'] !== null) { $bits[] = __('ppcl.params.limits_step', ['step' => ppcl_ed_num($p['step'])]); }
        if ((int)$p['sampleCount'] > 1) { $bits[] = __('ppcl.params.limits_samples', ['n' => (int)$p['sampleCount']]); }
        return implode(' · ', $bits);
    }
    if ($p['type'] === 'select') {
        return implode(' / ', array_map('strval', is_array($p['options']) ? $p['options'] : []));
    }
    return $p['varLength'] !== null ? __('ppcl.params.limits_varlen', ['n' => (int)$p['varLength']]) : '—';
}

/** @param array<string,mixed> $ed */
function ppcl_param_editor_render(array $ed): void
{
    $sets = $ed['sets'];
    $action = (string)$ed['action'];
    $sep = str_contains($action, '?') ? '&' : '?';
    $canEdit = !empty($ed['canEdit']);
    $rev = (int)$ed['rev'];
    $csrf = ppcl_ed_h(wcc_csrf_token());
    $editParam = (string)($ed['editParam'] ?? '');
    $addTo = (string)($ed['addTo'] ?? '');
    $editSet = (string)($ed['editSet'] ?? '');
    $form = is_array($ed['form'] ?? null) ? $ed['form'] : null;
    $ovrCount = is_array($ed['ovrCount'] ?? null) ? $ed['ovrCount'] : [];
    $nParams = count(ppcl_params_flat($sets));
    $hidden = static function (string $act) use ($csrf, $rev): string {
        return '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="' . ppcl_ed_h($act)
             . '"><input type="hidden" name="rev" value="' . $rev . '">';
    };
    $actionH = ppcl_ed_h($action);
    ?>
    <section class="pcm-panel ppcl-sets-intro" id="ppclSets" aria-labelledby="ppclSetsTitle">
        <h2 id="ppclSetsTitle"><?= __e('ppcl.params.sets_title') ?>
            <span class="pcm-chip"><?= ppcl_ed_h(__n('ppcl.params.n_sets', count($sets))) ?></span>
            <span class="pcm-chip"><?= ppcl_ed_h(__n('ppcl.params.n_params', $nParams)) ?></span></h2>
        <p class="pcm-empty"><?= __e('ppcl.params.sets_intro') ?></p>
    </section>
    <?php foreach ($sets as $si => $s):
        $sid = (string)$s['id'];
        $params = $s['parameters'];
        $count = count($params);
        $isLast = $si === count($sets) - 1;
        $paramHere = null;
        foreach ($params as $p) { if ((string)$p['id'] === $editParam) { $paramHere = $p; } }
        $showParamForm = $canEdit && ($addTo === $sid || $paramHere !== null);
        ?>
    <section class="pcm-panel ppcl-set" id="set-<?= ppcl_ed_h($sid) ?>" aria-labelledby="set-<?= ppcl_ed_h($sid) ?>-h">
        <div class="ppcl-set-head">
            <h2 id="set-<?= ppcl_ed_h($sid) ?>-h"><span class="ppcl-set-no"><?= $si + 1 ?>.</span> <span class="ppcl-set-name"><?= ppcl_ed_h($s['name']) ?></span>
                <span class="pcm-chip"><?= ppcl_ed_h(__n('ppcl.params.n_params', $count)) ?></span>
                <?php if ($s['requireSignature']): ?><span class="pcm-chip is-warn"><?= __e('ppcl.params.sig_required') ?></span><?php endif; ?></h2>
            <?php if ($canEdit): ?>
            <div class="pcm-row-actions">
                <a class="pill-btn pill-sm" href="<?= ppcl_ed_h($action . $sep . 'set=' . rawurlencode($sid) . '#set-' . $sid) ?>"><?= __e('ppcl.params.set_edit') ?></a>
                <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('set.move') ?>
                    <input type="hidden" name="set_id" value="<?= ppcl_ed_h($sid) ?>"><input type="hidden" name="dir" value="up">
                    <button type="submit" class="pill-btn pill-sm" aria-label="<?= __e('ppcl.params.set_up') ?>" title="<?= __e('ppcl.params.set_up') ?>"<?= $si === 0 ? ' disabled' : '' ?>>↑</button></form>
                <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('set.move') ?>
                    <input type="hidden" name="set_id" value="<?= ppcl_ed_h($sid) ?>"><input type="hidden" name="dir" value="down">
                    <button type="submit" class="pill-btn pill-sm" aria-label="<?= __e('ppcl.params.set_down') ?>" title="<?= __e('ppcl.params.set_down') ?>"<?= $isLast ? ' disabled' : '' ?>>↓</button></form>
                <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('set.delete') ?>
                    <input type="hidden" name="set_id" value="<?= ppcl_ed_h($sid) ?>">
                    <?php if ($count === 0): ?>
                    <button type="submit" class="pill-btn pill-sm pill-danger"<?= count($sets) <= 1 ? ' disabled title="' . __e('ppcl.params.err_last_set') . '"' : '' ?>><?= __e('ppcl.params.set_delete') ?></button>
                    <?php else: ?>
                    <button type="button" class="pill-btn pill-sm pill-danger"<?= count($sets) <= 1 ? ' disabled title="' . __e('ppcl.params.err_last_set') . '"' : '' ?>
                        data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.params.confirm_set_delete', ['name' => (string)$s['name'], 'n' => $count]) ?>, <?= __jsa('ppcl.params.set_delete') ?>)"><?= __e('ppcl.params.set_delete') ?></button>
                    <?php endif; ?></form>
                <a class="pill-btn pill-sm pill-success" href="<?= ppcl_ed_h($action . $sep . 'add=' . rawurlencode($sid) . '#ppclParamForm') ?>">+ <?= __e('ppcl.params.param_add') ?></a>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($canEdit && $editSet === $sid):
            $fName = $form !== null && ($form['action'] ?? '') === 'set.update' ? (string)($form['name'] ?? '') : (string)$s['name'];
            $fSig = $form !== null && ($form['action'] ?? '') === 'set.update' ? !empty($form['require_sig']) : (bool)$s['requireSignature']; ?>
        <form method="POST" action="<?= $actionH ?>" class="pcm-form ppcl-subform"><?= $hidden('set.update') ?>
            <input type="hidden" name="set_id" value="<?= ppcl_ed_h($sid) ?>">
            <label><?= __e('ppcl.params.f_set_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_SET_NAME_MAX ?>" value="<?= ppcl_ed_h($fName) ?>"></label>
            <label class="check"><input type="checkbox" name="require_sig" value="1"<?= $fSig ? ' checked' : '' ?>> <?= __e('ppcl.params.f_require_sig') ?>
                <span class="hint"><?= __e('ppcl.params.f_require_sig_hint') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('btn.save') ?></button>
                <a class="pill-btn" href="<?= ppcl_ed_h($action . '#set-' . $sid) ?>"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
        <?php endif; ?>

        <?php if ($showParamForm) { ppcl_param_editor_form($action, $sid, $paramHere, $form, $hidden('param.save'), $ovrCount); } ?>

        <?php if ($count === 0): ?>
            <p class="pcm-empty"><?= __e('ppcl.params.set_empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppcl-params">
            <thead><tr>
                <th><?= __e('ppcl.params.c_param') ?></th>
                <th><?= __e('ppcl.params.c_type') ?></th>
                <th><?= __e('ppcl.params.c_limits') ?></th>
                <th><?= __e('ppcl.params.c_required') ?></th>
                <th><?= __e('ppcl.params.c_method') ?></th>
                <?php if ($canEdit): ?><th><?= __e('ppcl.params.c_actions') ?></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($params as $pi => $p): $pid = (string)$p['id']; ?>
                <tr id="param-<?= ppcl_ed_h($pid) ?>"<?= $pid === $editParam ? ' class="is-current"' : '' ?>>
                    <td data-label="<?= __e('ppcl.params.c_param') ?>"><span class="ppcl-set-no"><?= $pi + 1 ?>.</span> <strong class="ppcl-param-label"><?= ppcl_ed_h($p['label']) ?></strong>
                        <?php if ($p['isSpecialCharacteristic']): ?> <span class="pcm-chip is-warn" title="<?= __e('ppcl.params.sc_title') ?>"><?= __e('ppcl.params.sc') ?></span><?php endif; ?>
                        <?php if (!empty($ovrCount[$pid])): ?> <span class="pcm-chip is-info"><?= ppcl_ed_h(__n('ppcl.params.n_line_limits', (int)$ovrCount[$pid])) ?></span><?php endif; ?>
                        <br><code class="ppcl-code"><?= ppcl_ed_h($pid) ?></code>
                        <?php if ((string)$p['helpText'] !== ''): ?><br><span class="pcm-empty"><?= ppcl_ed_h($p['helpText']) ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('ppcl.params.c_type') ?>"><?= ppcl_ed_h(ppcl_params_type_label((string)$p['type'])) ?></td>
                    <td data-label="<?= __e('ppcl.params.c_limits') ?>"><?= ppcl_ed_h(ppcl_ed_limits($p)) ?></td>
                    <td data-label="<?= __e('ppcl.params.c_required') ?>"><?= $p['required'] ? __e('ppcl.params.yes') : '—' ?></td>
                    <td data-label="<?= __e('ppcl.params.c_method') ?>"><?= (string)$p['controlMethod'] !== '' ? ppcl_ed_h($p['controlMethod']) : '—' ?>
                        <?php if ((string)$p['measurementMethod'] !== ''): ?><br><span class="pcm-empty"><?= ppcl_ed_h($p['measurementMethod']) ?></span><?php endif; ?></td>
                    <?php if ($canEdit): ?>
                    <td class="pcm-row-actions" data-label="<?= __e('ppcl.params.c_actions') ?>">
                        <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('param.move') ?>
                            <input type="hidden" name="param_id" value="<?= ppcl_ed_h($pid) ?>"><input type="hidden" name="dir" value="up">
                            <button type="submit" class="pill-btn pill-sm" aria-label="<?= __e('ppcl.params.param_up') ?>" title="<?= __e('ppcl.params.param_up') ?>"<?= $pi === 0 ? ' disabled' : '' ?>>↑</button></form>
                        <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('param.move') ?>
                            <input type="hidden" name="param_id" value="<?= ppcl_ed_h($pid) ?>"><input type="hidden" name="dir" value="down">
                            <button type="submit" class="pill-btn pill-sm" aria-label="<?= __e('ppcl.params.param_down') ?>" title="<?= __e('ppcl.params.param_down') ?>"<?= $pi === $count - 1 ? ' disabled' : '' ?>>↓</button></form>
                        <a class="pill-btn pill-sm" href="<?= ppcl_ed_h($action . $sep . 'param=' . rawurlencode($pid) . '#ppclParamForm') ?>"><?= __e('common.edit') ?></a>
                        <form method="POST" action="<?= $actionH ?>" class="pcm-inline-form"><?= $hidden('param.delete') ?>
                            <input type="hidden" name="param_id" value="<?= ppcl_ed_h($pid) ?>">
                            <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>"
                                data-on-click="wccConfirmSubmit(this.form, <?= __jsa('ppcl.params.confirm_param_delete', ['label' => (string)$p['label']]) ?>, <?= __jsa('common.delete') ?>)"><?= __e('common.delete') ?></button></form>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>

    <?php if ($canEdit):
        $fNew = $form !== null && ($form['action'] ?? '') === 'set.create'; ?>
    <section class="pcm-panel" id="ppclSetNew" aria-labelledby="ppclSetNewTitle">
        <h2 id="ppclSetNewTitle"><?= __e('ppcl.params.set_add') ?></h2>
        <form method="POST" action="<?= $actionH ?>" class="pcm-form"><?= $hidden('set.create') ?>
            <label><?= __e('ppcl.params.f_set_name') ?>
                <input type="text" name="name" required maxlength="<?= PPCL_SET_NAME_MAX ?>" placeholder="<?= __e('ppcl.params.f_set_name_ph') ?>"
                       value="<?= $fNew ? ppcl_ed_h($form['name'] ?? '') : '' ?>"></label>
            <label class="check"><input type="checkbox" name="require_sig" value="1"<?= $fNew && !empty($form['require_sig']) ? ' checked' : '' ?>> <?= __e('ppcl.params.f_require_sig') ?>
                <span class="hint"><?= __e('ppcl.params.f_require_sig_hint') ?></span></label>
            <div class="full"><button type="submit" class="pill-btn pill-success">+ <?= __e('ppcl.params.set_add') ?></button></div>
        </form>
    </section>
    <?php endif;
}

/**
 * The add / edit form of one parameter.
 * @param array<string,mixed>|null $p the parameter being edited, null to add one
 * @param array<mixed>|null $form values a refused submission posted
 * @param array<mixed> $ovrCount
 */
function ppcl_param_editor_form(string $action, string $sid, ?array $p, ?array $form, string $hidden, array $ovrCount): void
{
    $isEdit = $p !== null;
    $useForm = $form !== null && ($form['action'] ?? '') === 'param.save' && (string)($form['param_id'] ?? '') === ($isEdit ? (string)$p['id'] : '');
    $num = static fn(mixed $n): string => $n === null ? '' : ppcl_ed_num($n);
    $v = [
        'label' => $isEdit ? (string)$p['label'] : '',
        'code' => $isEdit ? (string)$p['id'] : '',
        'type' => $isEdit ? (string)$p['type'] : 'number',
        'required' => $isEdit ? (bool)$p['required'] : true,
        'sc' => $isEdit && $p['isSpecialCharacteristic'],
        'unit' => $isEdit ? (string)($p['unit'] ?? '') : '',
        'min' => $isEdit ? $num($p['min']) : '',
        'max' => $isEdit ? $num($p['max']) : '',
        'step' => $isEdit ? $num($p['step']) : '',
        'samples' => $isEdit ? (string)(int)$p['sampleCount'] : '1',
        'varlen' => $isEdit ? $num($p['varLength']) : '',
        'options' => $isEdit && is_array($p['options']) ? implode("\n", array_map('strval', $p['options'])) : '',
        'control' => $isEdit ? (string)$p['controlMethod'] : '',
        'measure' => $isEdit ? (string)$p['measurementMethod'] : '',
        'help' => $isEdit ? (string)$p['helpText'] : '',
    ];
    if ($useForm) {
        foreach (['label', 'code', 'type', 'unit', 'min', 'max', 'step', 'samples', 'varlen', 'options', 'control', 'measure', 'help'] as $k) {
            $v[$k] = is_scalar($form[$k] ?? null) ? (string)$form[$k] : '';
        }
        $v['required'] = !empty($form['required']);
        $v['sc'] = !empty($form['sc']);
        if ($isEdit) { $v['code'] = (string)$p['id']; }
    }
    $e = static fn(string $k): string => ppcl_ed_h($v[$k]);
    ?>
    <form method="POST" action="<?= ppcl_ed_h($action) ?>" class="pcm-form ppcl-subform ppcl-param-form" id="ppclParamForm" aria-labelledby="ppclParamFormTitle">
        <?= $hidden ?>
        <input type="hidden" name="set_id" value="<?= ppcl_ed_h($sid) ?>">
        <input type="hidden" name="param_id" value="<?= $isEdit ? ppcl_ed_h($p['id']) : '' ?>">
        <h3 class="full ppcl-subform-title" id="ppclParamFormTitle"><?= $isEdit ? __e('ppcl.params.param_edit', ['label' => (string)$p['label']]) : __e('ppcl.params.param_new') ?></h3>
        <label><?= __e('ppcl.params.f_label') ?>
            <input type="text" name="label" required maxlength="<?= PPCL_LABEL_MAX ?>" value="<?= $e('label') ?>"></label>
        <label><?= __e('ppcl.params.f_code') ?>
            <?php if ($isEdit): ?>
            <input type="text" value="<?= $e('code') ?>" readonly aria-readonly="true">
            <span class="hint"><?= __e('ppcl.params.f_code_fixed') ?></span>
            <?php else: ?>
            <input type="text" name="code" maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}" value="<?= $e('code') ?>" placeholder="<?= __e('ppcl.params.f_code_ph') ?>">
            <span class="hint"><?= __e('ppcl.params.f_code_hint') ?></span>
            <?php endif; ?></label>
        <label><?= __e('ppcl.params.f_type') ?>
            <select name="type" data-ppcl-switch="1">
                <?php foreach (PPCL_PARAM_TYPES as $t): ?><option value="<?= ppcl_ed_h($t) ?>"<?= $v['type'] === $t ? ' selected' : '' ?>><?= ppcl_ed_h(ppcl_params_type_label($t)) ?></option><?php endforeach; ?>
            </select>
            <?php if ($isEdit && !empty($ovrCount[(string)$p['id']])): ?><span class="hint"><?= __e('ppcl.params.f_type_hint_limits') ?></span><?php endif; ?></label>
        <div class="ppcl-checks">
            <label class="check"><input type="checkbox" name="required" value="1"<?= $v['required'] ? ' checked' : '' ?>> <?= __e('ppcl.params.f_required') ?></label>
            <label class="check"><input type="checkbox" name="sc" value="1"<?= $v['sc'] ? ' checked' : '' ?>> <?= __e('ppcl.params.f_sc') ?></label>
        </div>
        <label data-ppcl-for="number"><?= __e('ppcl.params.f_min') ?>
            <input type="text" inputmode="decimal" name="min" maxlength="32" value="<?= $e('min') ?>"></label>
        <label data-ppcl-for="number"><?= __e('ppcl.params.f_max') ?>
            <input type="text" inputmode="decimal" name="max" maxlength="32" value="<?= $e('max') ?>"></label>
        <label data-ppcl-for="number"><?= __e('ppcl.params.f_unit') ?>
            <input type="text" name="unit" maxlength="<?= PPCL_UNIT_MAX ?>" value="<?= $e('unit') ?>" placeholder="<?= __e('ppcl.params.f_unit_ph') ?>"></label>
        <label data-ppcl-for="number"><?= __e('ppcl.params.f_step') ?>
            <input type="text" inputmode="decimal" name="step" maxlength="32" value="<?= $e('step') ?>" placeholder="<?= __e('ppcl.params.f_step_ph') ?>">
            <span class="hint"><?= __e('ppcl.params.f_step_hint') ?></span></label>
        <label data-ppcl-for="number"><?= __e('ppcl.params.f_samples') ?>
            <input type="text" inputmode="numeric" name="samples" maxlength="2" value="<?= $e('samples') ?>">
            <span class="hint"><?= __e('ppcl.params.f_samples_hint', ['max' => PPCL_SAMPLES_MAX]) ?></span></label>
        <label class="full" data-ppcl-for="select"><?= __e('ppcl.params.f_options') ?>
            <textarea name="options" rows="4"><?= $e('options') ?></textarea>
            <span class="hint"><?= __e('ppcl.params.f_options_hint') ?></span></label>
        <label><?= __e('ppcl.params.f_varlen') ?>
            <input type="text" inputmode="numeric" name="varlen" maxlength="4" value="<?= $e('varlen') ?>">
            <span class="hint"><?= __e('ppcl.params.f_varlen_hint') ?></span></label>
        <label><?= __e('ppcl.params.f_control') ?>
            <input type="text" name="control" maxlength="<?= PPCL_METHOD_MAX ?>" value="<?= $e('control') ?>" placeholder="<?= __e('ppcl.params.f_control_ph') ?>"></label>
        <label><?= __e('ppcl.params.f_measure') ?>
            <input type="text" name="measure" maxlength="<?= PPCL_METHOD_MAX ?>" value="<?= $e('measure') ?>" placeholder="<?= __e('ppcl.params.f_measure_ph') ?>"></label>
        <label><?= __e('ppcl.params.f_help') ?>
            <input type="text" name="help" maxlength="<?= PPCL_HELP_MAX ?>" value="<?= $e('help') ?>"></label>
        <div class="full pcm-toolbar">
            <button type="submit" class="pill-btn pill-success"><?= __e('btn.save') ?></button>
            <a class="pill-btn" href="<?= ppcl_ed_h($action . '#set-' . $sid) ?>"><?= __e('btn.cancel') ?></a>
        </div>
    </form>
    <?php
}

/**
 * The page's one script: a select carrying data-ppcl-switch shows only the fields of its form whose data-ppcl-for
 * lists the selected value (the parameter type; the schedule mode). Without JS every field stays visible and the
 * server ignores what the type does not use.
 */
function ppcl_param_editor_script(): void
{
    ?>
<script nonce="<?= WCC_CN ?>">
(function () {
    function sync(sel) {
        var form = sel.form;
        if (!form) { return; }
        form.querySelectorAll('[data-ppcl-for]').forEach(function (el) {
            el.hidden = el.getAttribute('data-ppcl-for').split(' ').indexOf(sel.value) < 0;
        });
    }
    document.querySelectorAll('select[data-ppcl-switch]').forEach(function (sel) {
        sel.addEventListener('change', function () { sync(sel); });
        sync(sel);
    });
})();
</script>
    <?php
}
