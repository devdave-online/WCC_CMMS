<?php
/**
 * Equipment categories (OP-109): the one list machines are sorted by - add, rename, merge, retire, bring back.
 *
 * manage_equipment_categories (Admin from the start); everybody else picks a category on the machine's form, its batch bar or
 * over REST and cannot make a new one. All rules are in inc/equipment_categories.php. A rename and a merge first show what
 * they take along (GET ?impact=); the count shown travels with the form, and when it changed meanwhile nothing is done.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('manage_equipment_categories');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/equipment_categories.php';

$pdo = get_wcc_db_connection();
$self = '/_eam/equipment_categories.php';
wcc_demo_guard_post(['add' => 'Equipment categories', 'rename' => 'Equipment categories', 'merge' => 'Equipment categories',
                     'retire' => 'Equipment categories', 'restore' => 'Equipment categories']);
$num = static fn(mixed $v): int => is_string($v) && ctype_digit($v) && strlen($v) <= 9 ? (int)$v : 0;

/* what a rename (into = 0) or a merge takes along, as sentences for the dialog */
if (isset($_GET['impact'])) {
    header('Content-Type: application/json; charset=utf-8');
    $im = wcc_eqcat_impact($pdo, $num($_GET['impact']), $num($_GET['into'] ?? '0'));
    if ($im === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => __('eam.categories.err_gone')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lines = [__n('eam.categories.impact_machines', $im['live'])];
    if ($im['retired'] > 0) { $lines[] = __n('eam.categories.impact_retired_machines', $im['retired']); }
    if ($im['rules'] - $im['code_dropped'] > 0) { $lines[] = __n('eam.categories.impact_rules', $im['rules'] - $im['code_dropped']); }
    if ($im['code_dropped'] > 0) { $lines[] = __n('eam.categories.impact_rules_dropped', $im['code_dropped']); }
    if ($im['skills'] > 0) { $lines[] = __n('eam.categories.impact_skills', $im['skills']); }
    if ($im['people'] > 0) { $lines[] = __n('eam.categories.impact_people', $im['people']); }
    if ($im['backups'] > 0) { $lines[] = __n('eam.categories.impact_backups', $im['backups']); }
    if ($im['standards'] > 0) { $lines[] = __n('eam.categories.impact_standards', $im['standards']); }
    if ($im['standards_dropped'] > 0) { $lines[] = __n('eam.categories.impact_standards_dropped', $im['standards_dropped']); }
    echo json_encode(['ok' => true, 'seen' => $im['live'], 'lines' => $lines,
                      'warning' => $im['alike'] !== [] ? __('eam.categories.impact_alike', ['names' => '"' . implode('", "', $im['alike']) . '"']) : null], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    $id = $num($_POST['category_id'] ?? '');
    $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
    $seen = isset($_POST['seen']) && is_string($_POST['seen']) && ctype_digit($_POST['seen']) ? (int)$_POST['seen'] : -1;   /* without a count nothing matches */
    $st = $pdo->prepare('SELECT name FROM equipment_categories WHERE category_id = ?');
    $st->execute([$id]);
    $was = (string)$st->fetchColumn();
    $st->execute([$num($_POST['into'] ?? '')]);
    $into = (string)$st->fetchColumn();
    [$err, $ok] = match ($action) {
        'add'     => [wcc_eqcat_add($pdo, $name, (int)$_SESSION['user_id']), __('eam.categories.added', ['name' => wcc_eqcat_clean($name)])],
        'rename'  => [wcc_eqcat_rename($pdo, $id, $name, $seen), __('eam.categories.renamed', ['old' => $was, 'new' => wcc_eqcat_clean($name)])],
        'merge'   => [wcc_eqcat_merge($pdo, $id, $num($_POST['into'] ?? ''), $seen), __('eam.categories.merged', ['old' => $was, 'new' => $into])],
        'retire'  => [wcc_eqcat_set_active($pdo, $id, false), __('eam.categories.retired_done', ['name' => $was])],
        'restore' => [wcc_eqcat_set_active($pdo, $id, true), __('eam.categories.restored', ['name' => $was])],
        default   => [__('eam.categories.err_gone'), ''],
    };
    $_SESSION['eqcat_notice'] = $err !== null ? ['err', $err, $action === 'add' ? $name : ''] : ['ok', $ok, ''];
    header('Location: ' . $self);
    exit;
}
$notice = $_SESSION['eqcat_notice'] ?? null;
unset($_SESSION['eqcat_notice']);

$cats = wcc_eqcat_all($pdo);
$unlisted = wcc_eqcat_unlisted($pdo);
$alike = [];
foreach ($cats as $c) { if ($c['alike'] !== []) { $alike[wcc_eqcat_fold($c['name'])][] = $c; } }
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/* two look-alikes that differ in a space at the end read the same: the quotes show it */
$quoted = static fn(array $c): string => '"' . $c['name'] . '" (' . __n('eam.categories.n_machines', $c['live']) . ')';
$csrf = $e(wcc_csrf_token());

$page_title = __('eam.categories.title');
$extra_css = [wcc_asset('/css/pcm.css')];
$extra_head = '<script src="' . $e(wcc_asset('/js/wcc-combo.js')) . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('eam.categories.title') ?></h1>
            <p><?= __e('eam.categories.intro') ?></p>
        </div>
        <?php if (can('manage_equipment')): ?><a class="pill-btn" href="/_eam/setup_vault_equipment.php"><?= __e('admin.tile.equipment_vault') ?></a><?php endif; ?>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" id="eqcatNotice"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($alike !== []): ?>
    <section class="pcm-panel" aria-labelledby="eqcatAlike" id="eqcatAlikePanel">
        <h2 id="eqcatAlike"><?= __e('eam.categories.alike_title') ?> <span class="pcm-chip is-warn"><?= count($alike) ?></span></h2>
        <p><?= __e('eam.categories.alike_text') ?></p>
        <ul>
            <?php foreach ($alike as $group): ?>
            <li><?= $e(implode(' · ', array_map($quoted, $group))) ?></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if ($unlisted !== []): ?>
    <div class="pcm-notice is-err" id="eqcatUnlisted"><?= __e('eam.categories.unlisted', ['names' => implode(', ', array_map(static fn($u): string => '"' . $u['name'] . '" (' . $u['n'] . ')', $unlisted))]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="eqcatAdd">
        <h2 id="eqcatAdd"><?= __e('eam.categories.add_title') ?></h2>
        <form method="POST" action="<?= $self ?>" class="pcm-toolbar">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="add">
            <label for="eqcatNew" class="sr-only"><?= __e('eam.categories.name') ?></label>
            <input type="text" name="name" id="eqcatNew" maxlength="<?= WCC_EQCAT_MAX ?>" required placeholder="<?= __e('eam.categories.name') ?>" value="<?= $e($notice[2] ?? '') ?>">
            <button type="submit" class="pill-btn pill-success">+ <?= __e('eam.categories.add') ?></button>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="eqcatList">
        <h2 id="eqcatList"><?= __e('eam.categories.list_title') ?> <span class="pcm-chip"><?= count($cats) ?></span></h2>
        <?php if ($cats === []): ?>
            <p class="pcm-empty"><?= __e('eam.categories.empty') ?></p>
        <?php else: ?>
        <div class="pcm-toolbar">
            <label for="eqcatSearch" class="sr-only"><?= __e('common.search') ?></label>
            <input type="search" id="eqcatSearch" placeholder="<?= __e('common.search') ?>">
        </div>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table" id="eqcatTable">
            <thead><tr>
                <th><?= __e('eam.categories.name') ?></th>
                <th><?= __e('eam.categories.machines') ?></th>
                <th><?= __e('eam.categories.used_by') ?></th>
                <th><?= __e('pcm.skills.c_actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($cats as $id => $c):
                $uses = array_filter([$c['rules'] > 0 ? __n('eam.categories.n_rules', $c['rules']) : '', $c['skills'] > 0 ? __n('eam.categories.n_skills', $c['skills']) : '',
                                      $c['people'] > 0 ? __n('eam.categories.n_people', $c['people']) : '']); ?>
                <tr data-id="<?= $id ?>" data-name="<?= $e($c['name']) ?>">
                    <td><strong><?= $e($c['name']) ?></strong>
                        <?php if (!$c['active']): ?> <span class="pcm-chip"><?= __e('eam.categories.retired_chip') ?></span><?php endif; ?>
                        <?php if ($c['alike'] !== []): ?> <span class="pcm-chip is-warn"><?= __e('eam.categories.alike_chip') ?></span><?php endif; ?></td>
                    <td class="pcm-num"><?= $c['live'] ?></td>
                    <td><?= $uses === [] ? '—' : $e(implode(', ', $uses)) ?></td>
                    <td class="pcm-row-actions">
                        <button type="button" class="pill-btn pill-sm" data-eqcat="rename"><?= __e('eam.categories.rename') ?></button>
                        <button type="button" class="pill-btn pill-sm" data-eqcat="merge"><?= __e('eam.categories.merge') ?></button>
                        <form method="POST" action="<?= $self ?>" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>">
                            <input type="hidden" name="action" value="<?= $c['active'] ? 'retire' : 'restore' ?>">
                            <input type="hidden" name="category_id" value="<?= $id ?>">
                            <button type="submit" class="pill-btn pill-sm"><?= __e($c['active'] ? 'eam.categories.retire' : 'eam.categories.restore') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="pcm-empty"><?= __e('eam.categories.retire_hint') ?></p>
        <?php endif; ?>
    </section>
</main>

<div class="wcc-modal" id="eqcatRename" role="dialog" aria-modal="true" aria-labelledby="eqcatRenameTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="eqcatRenameTitle"><?= __e('eam.categories.rename_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-close aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <form method="POST" action="<?= $self ?>" class="pcm-form-note">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="rename">
            <input type="hidden" name="category_id" value="">
            <input type="hidden" name="seen" value="">
            <label for="eqcatRenameName"><?= __e('eam.categories.new_name') ?></label>
            <input type="text" name="name" id="eqcatRenameName" maxlength="<?= WCC_EQCAT_MAX ?>" required>
            <div class="eqcat-impact" aria-live="polite"></div>
            <div class="wcc-modal-footer">
                <button type="button" class="pill-btn" data-close><?= __e('btn.cancel') ?></button>
                <button type="submit" class="pill-btn pill-success" disabled><?= __e('eam.categories.rename') ?></button>
            </div>
        </form>
    </div>
</div>

<div class="wcc-modal" id="eqcatMerge" role="dialog" aria-modal="true" aria-labelledby="eqcatMergeTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="eqcatMergeTitle"></h3>
            <button type="button" class="wcc-close-btn" data-close aria-label="<?= __e('common.close') ?>">✕</button>
        </div>
        <form method="POST" action="<?= $self ?>" class="pcm-form-note">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="merge">
            <input type="hidden" name="category_id" value="">
            <input type="hidden" name="seen" value="">
            <label for="eqcatInto"><?= __e('eam.categories.merge_into') ?></label>
            <select name="into" id="eqcatInto" required data-wcc-combo>
                <option value=""><?= __e('common.select') ?></option>
                <?php foreach ($cats as $id => $c): if ($c['active']): ?><option value="<?= $id ?>"><?= $e($c['name'] . ' · ' . __n('eam.categories.n_machines', $c['live'])) ?></option><?php endif; endforeach; ?>
            </select>
            <div class="eqcat-impact" aria-live="polite"></div>
            <div class="wcc-modal-footer">
                <button type="button" class="pill-btn" data-close><?= __e('btn.cancel') ?></button>
                <button type="submit" class="pill-btn pill-warning" disabled><?= __e('eam.categories.merge') ?></button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
(function () {
    'use strict';
    var rename = document.getElementById('eqcatRename'), merge = document.getElementById('eqcatMerge');
    var into = document.getElementById('eqcatInto');
    var asked = 0;   /* only the answer to the last question is shown */

    /** What the change takes along; the button opens once it is on screen. */
    function impact(dlg, id, target) {
        var box = dlg.querySelector('.eqcat-impact'), go = dlg.querySelector('button[type="submit"]'), mine = ++asked;
        go.disabled = true;
        box.replaceChildren();
        if (dlg === merge && !target) { return; }
        fetch('<?= $self ?>?impact=' + encodeURIComponent(id) + '&into=' + encodeURIComponent(target || 0), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (mine !== asked) { return; }
                if (!r.ok) { var p = document.createElement('p'); p.textContent = r.message; box.appendChild(p); return; }
                var ul = document.createElement('ul');
                r.lines.forEach(function (s) { var li = document.createElement('li'); li.textContent = s; ul.appendChild(li); });
                box.appendChild(ul);
                if (r.warning) { var w = document.createElement('p'); w.className = 'pcm-notice is-err'; w.textContent = r.warning; box.appendChild(w); }
                dlg.querySelector('[name="seen"]').value = r.seen;
                go.disabled = false;
            })
            .catch(function () { if (mine === asked) { showToast(t('common.network_error'), 'error'); } });
    }
    document.querySelectorAll('[data-eqcat]').forEach(function (b) {
        b.addEventListener('click', function () {
            var row = b.closest('tr'), dlg = b.dataset.eqcat === 'rename' ? rename : merge;
            dlg.querySelector('[name="category_id"]').value = row.dataset.id;
            if (dlg === rename) {
                document.getElementById('eqcatRenameName').value = row.dataset.name;
            } else {
                document.getElementById('eqcatMergeTitle').textContent = t('eam.categories.merge_title', { name: row.dataset.name });
                Array.prototype.forEach.call(into.options, function (o) { o.hidden = o.disabled = o.value === row.dataset.id; });
                into.value = '';
                WccCombo.sync(into);
            }
            impact(dlg, row.dataset.id, '');
            openWccModal(dlg.id);
            dlg.querySelector(dlg === rename ? '#eqcatRenameName' : '#eqcatInto_box').focus();
        });
    });
    into.addEventListener('change', function () { impact(merge, merge.querySelector('[name="category_id"]').value, into.value); });
    document.querySelectorAll('#eqcatRename [data-close], #eqcatMerge [data-close]').forEach(function (b) {
        b.addEventListener('click', function () { closeWccModal(b.closest('.wcc-modal').id); });
    });
    var search = document.getElementById('eqcatSearch');
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            document.querySelectorAll('#eqcatTable tbody tr').forEach(function (r) { r.hidden = q !== '' && r.dataset.name.toLowerCase().indexOf(q) === -1; });
        });
    }
})();
</script>
</body>
</html>
