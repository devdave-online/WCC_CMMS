<?php
/**
 * People & Competence - the skills catalog: what the plant tracks, what each skill is about, how many
 * qualified people it needs, how often it must be renewed, and what happens when someone without it
 * starts the work (inc/pcm_gate.php: warn, or warn and tell the supervisors; nobody is stopped).
 *
 * Writes go through pcm_skill_save() - validation and the audit row live there, not here.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.skills.manage');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/pcm_credentials.php';

$pdo   = get_wcc_db_connection();
$actor = (int)$_SESSION['user_id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        $in = $_POST;
        $type = (string)($in['context_type'] ?? 'task');
        $in['context_ref'] = (string)($in['context_ref_' . $type] ?? '');   /* one picker per kind; the chosen kind's value counts */
        [$id, $errs] = pcm_skill_save($pdo, $in, $actor);
        if ($errs) {
            $_SESSION['pcm_notice'] = ['err', implode(' ', $errs)];
            $_SESSION['pcm_form'] = $in;
            header('Location: /_pcm/skills.php?' . ((int)($in['skill_id'] ?? 0) > 0 ? 'edit=' . (int)$in['skill_id'] : 'new=1'));
            exit;
        }
        pcm_skill_prereqs_save($pdo, (int)$id, (array)($_POST['prereq'] ?? []), $actor);
        $_SESSION['pcm_notice'] = ['ok', __('pcm.skills.saved', ['name' => (string)$in['name']])];
    } elseif ($action === 'toggle') {
        $sid = (int)($_POST['skill_id'] ?? 0);
        $cur = $pdo->prepare('SELECT active, name FROM pcm_skills WHERE skill_id = ?');
        $cur->execute([$sid]);
        if ($row = $cur->fetch(PDO::FETCH_ASSOC)) {
            $to = (int)$row['active'] === 1 ? 0 : 1;
            $pdo->prepare('UPDATE pcm_skills SET active = ? WHERE skill_id = ?')->execute([$to, $sid]);
            pcm_audit($pdo, $actor, $to ? 'pcm.skill.reactivate' : 'pcm.skill.deactivate', 'pcm_skills', (string)$sid);
            $_SESSION['pcm_notice'] = ['ok', __($to ? 'pcm.skills.reactivated' : 'pcm.skills.deactivated', ['name' => (string)$row['name']])];
        }
    }
    header('Location: /_pcm/skills.php');
    exit;
}

$notice = $_SESSION['pcm_notice'] ?? null;
$form   = $_SESSION['pcm_form'] ?? null;
unset($_SESSION['pcm_notice'], $_SESSION['pcm_form']);

$skills  = pcm_skills($pdo, true);
$options = pcm_context_options($pdo);
$cov     = pcm_coverage($pdo);

$editId = isset($_GET['edit']) && ctype_digit((string)$_GET['edit']) ? (int)$_GET['edit'] : 0;
$showForm = $editId > 0 || isset($_GET['new']);
$f = $form ?? ($editId > 0 && isset($skills[$editId]) ? $skills[$editId] : [
    'skill_id' => 0, 'code' => '', 'name' => '', 'category' => '', 'description' => '', 'context_type' => 'task', 'context_ref' => '',
    'critical' => 0, 'target_level' => 2, 'min_qualified' => 2, 'recert_months' => '', 'enforcement' => 'off',
]);
$credTypes = pcm_cred_types($pdo);
$prereqs   = pcm_skill_prereqs($pdo);
$fPrereq   = isset($form['prereq']) ? array_map('intval', (array)$form['prereq']) : ($prereqs[(int)($f['skill_id'] ?? 0)] ?? []);
$categories = array_values(array_unique(array_filter(array_map(static fn($s) => (string)$s['category'], $skills))));
sort($categories);

$page_title = __('pcm.page.skills');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$v = static fn(string $k): string => htmlspecialchars((string)($f[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('pcm.page.skills') ?></h1>
            <p><?= __e('pcm.skills.intro') ?></p>
        </div>
        <?php if (!$showForm): ?><a class="pill-btn pill-success" href="/_pcm/skills.php?new=1">+ <?= __e('pcm.skills.new') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($showForm): ?>
    <section class="pcm-panel" aria-labelledby="pcmSkillForm">
        <h2 id="pcmSkillForm"><?= __e((int)$f['skill_id'] > 0 ? 'pcm.skills.edit' : 'pcm.skills.new') ?></h2>
        <form method="POST" class="pcm-form" action="/_pcm/skills.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="skill_id" value="<?= (int)$f['skill_id'] ?>">
            <label><?= __e('pcm.skills.f_name') ?>
                <input type="text" name="name" maxlength="150" required value="<?= $v('name') ?>"></label>
            <label><?= __e('pcm.skills.f_code') ?>
                <input type="text" name="code" maxlength="40" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{0,39}" value="<?= $v('code') ?>">
                <span class="hint"><?= __e('pcm.skills.f_code_hint') ?></span></label>
            <label><?= __e('pcm.skills.f_category') ?>
                <input type="text" name="category" maxlength="80" list="pcmSkillCats" value="<?= $v('category') ?>">
                <datalist id="pcmSkillCats"><?php foreach ($categories as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?></datalist></label>
            <label><?= __e('pcm.skills.f_context') ?>
                <select name="context_type" id="pcmContextType" data-cn="<?= WCC_CN ?>" data-on-change="pcmShowContext(this.value)">
                    <?php foreach (PCM_CONTEXT_TYPES as $t): ?>
                        <option value="<?= $t ?>"<?= $f['context_type'] === $t ? ' selected' : '' ?>><?= __e('pcm.context.' . $t) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php foreach (PCM_CONTEXT_TYPES as $t): if ($t === 'task') { continue; } ?>
            <label class="full pcm-ctx" data-ctx="<?= $t ?>"<?= $f['context_type'] === $t ? '' : ' hidden' ?>><?= __e('pcm.skills.f_which', ['what' => __('pcm.context.' . $t)]) ?>
                <?php if ($options[$t] === []): ?>
                    <span class="hint"><?= __e('pcm.skills.f_none_yet') ?></span>
                <?php else: ?>
                <select name="context_ref_<?= $t ?>">
                    <option value=""><?= __e('pcm.skills.f_choose') ?></option>
                    <?php foreach ($options[$t] as $ref => $label): ?>
                        <option value="<?= htmlspecialchars((string)$ref, ENT_QUOTES, 'UTF-8') ?>"<?= $f['context_type'] === $t && (string)$f['context_ref'] === (string)$ref ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?></label>
            <?php endforeach; ?>
            <label class="full"><?= __e('pcm.skills.f_description') ?>
                <textarea name="description" rows="2"><?= $v('description') ?></textarea></label>
            <fieldset class="full pcm-prereqs">
                <legend><?= __e('pcm.skills.f_prereqs') ?></legend>
                <?php if ($credTypes === []): ?>
                    <span class="hint"><?= __e('pcm.skills.f_prereqs_none') ?></span>
                <?php else: foreach ($credTypes as $tid => $t): ?>
                    <label class="check"><input type="checkbox" name="prereq[]" value="<?= (int)$tid ?>"<?= in_array((int)$tid, $fPrereq, true) ? ' checked' : '' ?>> <?= htmlspecialchars((string)$t['name']) ?></label>
                <?php endforeach; endif; ?>
                <span class="hint"><?= __e('pcm.skills.f_prereqs_hint') ?></span>
            </fieldset>
            <label><?= __e('pcm.skills.f_target') ?>
                <select name="target_level">
                    <?php for ($l = 1; $l <= PCM_LEVEL_MAX; $l++): ?>
                        <option value="<?= $l ?>"<?= (int)$f['target_level'] === $l ? ' selected' : '' ?>><?= $l ?> — <?= htmlspecialchars(pcm_level_name($l)) ?></option>
                    <?php endfor; ?>
                </select>
                <span class="hint"><?= __e('pcm.skills.f_target_hint') ?></span></label>
            <label><?= __e('pcm.skills.f_min') ?>
                <input type="number" name="min_qualified" min="0" max="999" value="<?= $v('min_qualified') ?>">
                <span class="hint"><?= __e('pcm.skills.f_min_hint') ?></span></label>
            <label><?= __e('pcm.skills.f_recert') ?>
                <input type="number" name="recert_months" min="1" max="240" value="<?= $v('recert_months') ?>">
                <span class="hint"><?= __e('pcm.skills.f_recert_hint') ?></span></label>
            <label class="check"><input type="checkbox" name="critical" value="1" id="pcmCritical"<?= !empty($f['critical']) ? ' checked' : '' ?>
                   data-cn="<?= WCC_CN ?>" data-on-change="pcmCriticalChanged(this.checked)"> <?= __e('pcm.skills.f_critical') ?></label>
            <label><?= __e('pcm.skills.f_enforcement') ?>
                <select name="enforcement" id="pcmEnforcement">
                    <option value="off"<?= $f['enforcement'] === 'off' ? ' selected' : '' ?>><?= __e('pcm.enforce.off') ?></option>
                    <option value="warn"<?= $f['enforcement'] === 'warn' ? ' selected' : '' ?>><?= __e('pcm.enforce.warn') ?></option>
                    <option value="block"<?= $f['enforcement'] === 'block' ? ' selected' : '' ?><?= empty($f['critical']) ? ' disabled' : '' ?>><?= __e('pcm.enforce.block') ?></option>
                </select>
                <span class="hint"><?= __e('pcm.skills.f_enforcement_hint_gate') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('pcm.skills.save') ?></button>
                <a class="pill-btn" href="/_pcm/skills.php"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmSkillList">
        <h2 id="pcmSkillList"><?= __e('pcm.skills.list') ?> <span class="pcm-chip"><?= count($skills) ?></span></h2>
        <?php if ($skills === []): ?>
            <p class="pcm-empty"><?= __e('pcm.skills.empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table">
            <thead><tr>
                <th><?= __e('pcm.skills.c_skill') ?></th>
                <th><?= __e('pcm.skills.c_about') ?></th>
                <th><?= __e('pcm.skills.c_target') ?></th>
                <th><?= __e('pcm.skills.c_qualified') ?></th>
                <th><?= __e('pcm.skills.c_recert') ?></th>
                <th><?= __e('pcm.skills.c_enforcement') ?></th>
                <th><?= __e('pcm.skills.c_actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($skills as $sid => $s): $c = $cov[$sid] ?? null; ?>
                <tr<?= (int)$s['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                    <td><strong><?= htmlspecialchars((string)$s['name']) ?></strong>
                        <?php if ((int)$s['critical'] === 1): ?> <span class="pcm-chip is-warn"><?= __e('pcm.skills.critical') ?></span><?php endif; ?>
                        <?php if ((int)$s['active'] !== 1): ?> <span class="pcm-chip"><?= __e('pcm.skills.inactive') ?></span><?php endif; ?>
                        <br><span class="pcm-empty"><?= htmlspecialchars((string)$s['code']) ?><?= $s['category'] ? ' · ' . htmlspecialchars((string)$s['category']) : '' ?></span></td>
                    <td><?= htmlspecialchars(pcm_context_label($s, $options)) ?>
                        <?php if (!empty($prereqs[$sid])): ?><br><span class="pcm-empty"><?= __e('pcm.skills.needs', ['list' => implode(', ', array_map(static fn($t) => (string)($credTypes[$t]['name'] ?? '#' . $t), $prereqs[$sid]))]) ?></span><?php endif; ?></td>
                    <td><?= pcm_level_glyph((int)$s['target_level']) ?></td>
                    <td><?php if ($c !== null && (int)$s['active'] === 1):
                            $cls = $c['gap'] > 0 ? 'is-gap' : ($c['spof'] ? 'is-spof' : 'is-ok'); ?>
                            <span class="pcm-cov <?= $cls ?>"><?= htmlspecialchars(__('pcm.skills.of_needed', ['n' => $c['count'], 'm' => (int)$s['min_qualified']])) ?></span>
                        <?php else: ?>—<?php endif; ?></td>
                    <td><?= $s['recert_months'] !== null ? htmlspecialchars(__n('pcm.skills.months', (int)$s['recert_months'])) : __e('pcm.skills.never') ?></td>
                    <td><?= __e('pcm.enforce.' . $s['enforcement']) ?></td>
                    <td class="pcm-row-actions">
                        <a class="pill-btn pill-sm" href="/_pcm/skills.php?edit=<?= (int)$sid ?>"><?= __e('pcm.skills.edit_short') ?></a>
                        <form method="POST" action="/_pcm/skills.php" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="skill_id" value="<?= (int)$sid ?>">
                            <button type="submit" class="pill-btn pill-sm"><?= __e((int)$s['active'] === 1 ? 'pcm.skills.deactivate' : 'pcm.skills.reactivate') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
</main>
<script nonce="<?= WCC_CN ?>">
/* one picker per kind of context: show the chosen kind's, hide the others */
function pcmShowContext(type) {
    document.querySelectorAll('.pcm-ctx').forEach(function (el) { el.hidden = el.getAttribute('data-ctx') !== type; });
}
/* "block" is only for a critical skill - the server refuses it otherwise; this keeps the form honest */
function pcmCriticalChanged(on) {
    var sel = document.getElementById('pcmEnforcement');
    if (!sel) { return; }
    var block = sel.querySelector('option[value="block"]');
    block.disabled = !on;
    if (!on && sel.value === 'block') { sel.value = 'warn'; }
}
</script>
</body>
</html>
