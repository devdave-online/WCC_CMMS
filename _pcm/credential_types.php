<?php
/**
 * People & Competence - credential types: what can be held (a forklift licence, LOTO authorisation, a
 * first-aid certificate), how long it lasts, and whether evidence and an approval are needed. Also the
 * two settings that belong to credentials: when expiry warnings go out, and how large evidence may be.
 * pcm.certs.manage. Writes go through inc/pcm_credentials.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.certs.manage');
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
        [$id, $errs] = pcm_cred_type_save($pdo, $_POST, $actor);
        if ($errs) {
            $_SESSION['pcm_notice'] = ['err', implode(' ', $errs)];
            $_SESSION['pcm_form'] = $_POST;
            header('Location: /_pcm/credential_types.php?' . ((int)($_POST['type_id'] ?? 0) > 0 ? 'edit=' . (int)$_POST['type_id'] : 'new=1'));
            exit;
        }
        $_SESSION['pcm_notice'] = ['ok', __('pcm.cred.type_saved', ['name' => (string)($_POST['name'] ?? '')])];
    } elseif ($action === 'toggle') {
        $tid = (int)($_POST['type_id'] ?? 0);
        $cur = $pdo->prepare('SELECT active, name FROM pcm_credential_types WHERE type_id = ?');
        $cur->execute([$tid]);
        if ($row = $cur->fetch(PDO::FETCH_ASSOC)) {
            $to = (int)$row['active'] === 1 ? 0 : 1;
            $pdo->prepare('UPDATE pcm_credential_types SET active = ? WHERE type_id = ?')->execute([$to, $tid]);
            pcm_audit($pdo, $actor, $to ? 'pcm.cred_type.reactivate' : 'pcm.cred_type.deactivate', 'pcm_credential_types', (string)$tid);
            $_SESSION['pcm_notice'] = ['ok', __($to ? 'pcm.cred.type_reactivated' : 'pcm.cred.type_deactivated', ['name' => (string)$row['name']])];
        }
    } elseif ($action === 'settings') {
        $errs = pcm_cred_settings_save($pdo, (string)($_POST['lead'] ?? ''), (string)($_POST['max_mb'] ?? ''), $actor);
        $_SESSION['pcm_notice'] = $errs ? ['err', implode(' ', $errs)] : ['ok', __('pcm.cred.settings_saved')];
    } elseif ($action === 'sweep') {
        $r = pcm_cred_expiry_sweep($pdo);
        pcm_setting_put($pdo, PCM_CRED_SWEEP_KEY, date('Y-m-d'));
        $_SESSION['pcm_notice'] = ['ok', __('pcm.cred.swept', ['n' => $r['scanned'], 'sent' => $r['sent']])];
    }
    header('Location: /_pcm/credential_types.php');
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
$form   = $_SESSION['pcm_form'] ?? null;
unset($_SESSION['pcm_notice'], $_SESSION['pcm_form']);

$types = pcm_cred_types($pdo, true);
$today = date('Y-m-d');
$held = [];
$st = $pdo->prepare("SELECT type_id, SUM(status = 'active' AND (expires_on IS NULL OR expires_on >= ?)) AS valid, SUM(status = 'pending') AS pending
                       FROM pcm_credentials GROUP BY type_id");
$st->execute([$today]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $held[(int)$r['type_id']] = $r; }
$needs = [];
foreach ($pdo->query('SELECT p.type_id, s.name FROM pcm_skill_prereqs p JOIN pcm_skills s ON s.skill_id = p.skill_id AND s.active = 1 ORDER BY s.name')->fetchAll(PDO::FETCH_NUM) as [$t, $n]) {
    $needs[(int)$t][] = (string)$n;
}

$editId = isset($_GET['edit']) && ctype_digit((string)$_GET['edit']) ? (int)$_GET['edit'] : 0;
$showForm = $editId > 0 || isset($_GET['new']);
$f = $form ?? ($editId > 0 && isset($types[$editId]) ? $types[$editId] : [
    'type_id' => 0, 'code' => '', 'name' => '', 'category' => '', 'description' => '', 'validity_months' => '',
    'evidence_required' => 1, 'approval_required' => 1,
]);
$categories = array_values(array_unique(array_filter(array_map(static fn($t) => (string)$t['category'], $types))));
sort($categories);
$lastSweep = pcm_setting($pdo, PCM_CRED_SWEEP_KEY);

$page_title = __('pcm.page.credential_types');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$v = static fn(string $k): string => htmlspecialchars((string)($f[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('pcm.page.credential_types') ?></h1>
            <p><?= __e('pcm.cred.types_intro') ?></p>
        </div>
        <?php if (!$showForm): ?><a class="pill-btn pill-success" href="/_pcm/credential_types.php?new=1">+ <?= __e('pcm.cred.type_new') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <?php if ($showForm): ?>
    <section class="pcm-panel" aria-labelledby="pcmTypeForm">
        <h2 id="pcmTypeForm"><?= __e((int)($f['type_id'] ?? 0) > 0 ? 'pcm.cred.type_edit' : 'pcm.cred.type_new') ?></h2>
        <form method="POST" class="pcm-form" action="/_pcm/credential_types.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="type_id" value="<?= (int)($f['type_id'] ?? 0) ?>">
            <label><?= __e('pcm.cred.t_name') ?>
                <input type="text" name="name" maxlength="150" required value="<?= $v('name') ?>"></label>
            <label><?= __e('pcm.skills.f_code') ?>
                <input type="text" name="code" maxlength="40" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{0,39}" value="<?= $v('code') ?>">
                <span class="hint"><?= __e('pcm.skills.f_code_hint') ?></span></label>
            <label><?= __e('pcm.skills.f_category') ?>
                <input type="text" name="category" maxlength="80" list="pcmTypeCats" value="<?= $v('category') ?>">
                <datalist id="pcmTypeCats"><?php foreach ($categories as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?></datalist></label>
            <label><?= __e('pcm.cred.t_validity') ?>
                <input type="number" name="validity_months" min="1" max="240" value="<?= $v('validity_months') ?>">
                <span class="hint"><?= __e('pcm.cred.t_validity_hint') ?></span></label>
            <label class="full"><?= __e('pcm.skills.f_description') ?>
                <textarea name="description" rows="2"><?= $v('description') ?></textarea></label>
            <label class="check"><input type="checkbox" name="evidence_required" value="1"<?= !empty($f['evidence_required']) ? ' checked' : '' ?>> <?= __e('pcm.cred.t_evidence') ?></label>
            <label class="check"><input type="checkbox" name="approval_required" value="1"<?= !empty($f['approval_required']) ? ' checked' : '' ?>> <?= __e('pcm.cred.t_approval') ?></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('pcm.cred.type_save') ?></button>
                <a class="pill-btn" href="/_pcm/credential_types.php"><?= __e('btn.cancel') ?></a>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmTypeList">
        <h2 id="pcmTypeList"><?= __e('pcm.cred.types') ?> <span class="pcm-chip"><?= count($types) ?></span></h2>
        <?php if ($types === []): ?>
            <p class="pcm-empty"><?= __e('pcm.cred.types_empty') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table">
            <thead><tr>
                <th><?= __e('pcm.cred.t_name') ?></th>
                <th><?= __e('pcm.cred.t_validity') ?></th>
                <th><?= __e('pcm.cred.t_rules') ?></th>
                <th><?= __e('pcm.cred.t_held') ?></th>
                <th><?= __e('pcm.cred.t_needed_by') ?></th>
                <th><?= __e('pcm.skills.c_actions') ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($types as $tid => $t): $h = $held[$tid] ?? ['valid' => 0, 'pending' => 0]; ?>
                <tr<?= (int)$t['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                    <td><strong><?= htmlspecialchars((string)$t['name']) ?></strong>
                        <?php if ((int)$t['active'] !== 1): ?> <span class="pcm-chip"><?= __e('pcm.skills.inactive') ?></span><?php endif; ?>
                        <br><span class="pcm-empty"><?= htmlspecialchars((string)$t['code']) ?><?= $t['category'] ? ' · ' . htmlspecialchars((string)$t['category']) : '' ?></span></td>
                    <td><?= $t['validity_months'] !== null ? htmlspecialchars(__n('pcm.skills.months', (int)$t['validity_months'])) : __e('pcm.cred.no_expiry') ?></td>
                    <td><?= __e((int)$t['evidence_required'] === 1 ? 'pcm.cred.hint_evidence' : 'pcm.cred.hint_no_evidence') ?><br>
                        <span class="pcm-empty"><?= __e((int)$t['approval_required'] === 1 ? 'pcm.cred.hint_approval' : 'pcm.cred.hint_no_approval') ?></span></td>
                    <td class="pcm-num"><?= (int)$h['valid'] ?><?php if ((int)$h['pending'] > 0): ?> <span class="pcm-chip is-info"><?= htmlspecialchars(__n('pcm.cred.n_waiting', (int)$h['pending'])) ?></span><?php endif; ?></td>
                    <td><?= isset($needs[$tid]) ? htmlspecialchars(implode(', ', $needs[$tid])) : '—' ?></td>
                    <td class="pcm-row-actions">
                        <a class="pill-btn pill-sm" href="/_pcm/credential_types.php?edit=<?= (int)$tid ?>"><?= __e('pcm.skills.edit_short') ?></a>
                        <form method="POST" action="/_pcm/credential_types.php" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="type_id" value="<?= (int)$tid ?>">
                            <button type="submit" class="pill-btn pill-sm"><?= __e((int)$t['active'] === 1 ? 'pcm.skills.deactivate' : 'pcm.skills.reactivate') ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmCredSettings">
        <h2 id="pcmCredSettings"><?= __e('pcm.cred.settings') ?></h2>
        <form method="POST" action="/_pcm/credential_types.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="settings">
            <label><?= __e('pcm.cred.s_lead') ?>
                <input type="text" name="lead" required maxlength="40" value="<?= htmlspecialchars(implode(', ', pcm_cred_lead_days($pdo)), ENT_QUOTES, 'UTF-8') ?>">
                <span class="hint"><?= __e('pcm.cred.s_lead_hint') ?></span></label>
            <label><?= __e('pcm.cred.s_maxmb') ?>
                <input type="number" name="max_mb" required min="1" max="50" value="<?= pcm_cred_max_mb($pdo) ?>">
                <span class="hint"><?= __e('pcm.cred.s_maxmb_hint', ['php' => (string)ini_get('upload_max_filesize')]) ?></span></label>
            <div class="full"><button type="submit" class="pill-btn pill-info"><?= __e('pcm.cred.s_save') ?></button></div>
        </form>
        <form method="POST" action="/_pcm/credential_types.php" class="pcm-toolbar pcm-sweep">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="sweep">
            <button type="submit" class="pill-btn"><?= __e('pcm.cred.sweep_now') ?></button>
            <span class="pcm-empty grow"><?= __e('pcm.cred.sweep_hint', ['date' => $lastSweep ? wcc_date('j M Y', (int)strtotime($lastSweep)) : '—']) ?></span>
        </form>
    </section>
</main>
</body>
</html>
