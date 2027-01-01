<?php
/**
 * People & Competence - qualification checks: the master switch, the skills that are checked, the supervisor's
 * grants that record a person's work as allowed, and what the checks have found. Nobody is stopped (OP-101 D).
 *
 *   /_pcm/gate.php                          everything
 *   /_pcm/gate.php?user=N&scope=T:REF       the grant form filled in (the link in a "blocked" notice)
 *
 * The switch: pcm.manage. Grants: pcm.gate.override - never one's own. Viewing: either. Rules: inc/pcm_gate.php.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('pcm.gate.override') && !can('pcm.manage')) { require_perm('pcm.gate.override'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_gate.php';

$pdo   = get_wcc_db_connection();
$self  = (int)$_SESSION['user_id'];
$perms = pcm_perms_of($pdo, $self);
$canMode  = !empty($perms['pcm.manage']);
$canGrant = !empty($perms['pcm.gate.override']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    switch ((string)($_POST['action'] ?? '')) {
        case 'mode':   $r = pcm_gate_mode_save($pdo, $self, $perms, (string)($_POST['mode'] ?? '')); $msg = __('pcm.gate.mode_saved'); break;
        case 'grant':  $r = pcm_gate_grant($pdo, $self, $perms, $_POST); $msg = __('pcm.gate.granted'); break;
        case 'revoke': $r = pcm_gate_revoke($pdo, $self, $perms, (int)($_POST['override_id'] ?? 0)); $msg = __('pcm.gate.revoked'); break;
        default:       $r = ['ok' => false, 'error' => __('pcm.ladder.err_action')]; $msg = '';
    }
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', $msg] : ['err', (string)($r['error'] ?? '')];
    header('Location: /_pcm/gate.php');
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);

$mode = pcm_gate_mode($pdo);
$options = pcm_resp_scope_options($pdo);
$checked = array_filter(pcm_skills($pdo), static fn($s) => in_array((string)$s['enforcement'], ['warn', 'block'], true));
$ctxOptions = pcm_context_options($pdo);
$grants = pcm_gate_overrides($pdo);
$events = $pdo->query("SELECT a.created_at, a.action, a.entity_type, a.entity_id, a.after_json, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS person, a.actor_user_id
                         FROM audit_log a LEFT JOIN users u ON u.user_id = a.actor_user_id
                        WHERE a.module = 'pcm' AND a.action IN ('pcm.gate.block', 'pcm.gate.warn', 'pcm.gate.override_used', 'pcm.gate.recorded_unqualified')
                        ORDER BY a.log_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
$people = $canGrant ? $pdo->query("SELECT user_id, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name, username FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) : [];
$preUser  = isset($_GET['user']) && ctype_digit((string)$_GET['user']) ? (int)$_GET['user'] : 0;
$preScope = (string)($_GET['scope'] ?? '');
$defaultUntil = date('Y-m-d\T18:00', strtotime(date('H') >= 17 ? '+1 day' : 'today'));

$page_title = __('pcm.page.gate');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmt = static fn(?string $d): string => $d ? wcc_date('j M Y, H:i', (int)strtotime($d)) : '—';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.gate') ?></h1>
        <p><?= __e('pcm.gate.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmGateMode">
        <h2 id="pcmGateMode"><?= __e('pcm.gate.mode_title') ?> <span class="pcm-chip <?= ['off' => '', 'warn' => 'is-warn', 'enforce' => 'is-err'][$mode] ?>"><?= __e('pcm.gate.mode.' . $mode) ?></span></h2>
        <?php if (!$canMode): ?><p class="pcm-empty"><?= __e('pcm.gate.mode_help.' . $mode) ?></p><?php endif; ?>
        <?php if ($canMode): ?>
        <form method="POST" action="/_pcm/gate.php" class="pcm-gate-modes">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="mode">
            <?php foreach (PCM_GATE_MODES as $m): ?>
                <label class="pcm-gate-mode<?= $m === $mode ? ' is-current' : '' ?>"><input type="radio" name="mode" value="<?= $m ?>"<?= $m === $mode ? ' checked' : '' ?>>
                    <span><strong><?= __e('pcm.gate.mode.' . $m) ?></strong> <span class="pcm-empty"><?= __e('pcm.gate.mode_help.' . $m) ?></span></span></label>
            <?php endforeach; ?>
            <div><button type="submit" class="pill-btn pill-info"><?= __e('pcm.gate.mode_save') ?></button></div>
        </form>
        <?php endif; ?>
        <p class="pcm-empty"><?= __e('pcm.gate.where_rule') ?></p>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmGateSkills">
        <h2 id="pcmGateSkills"><?= __e('pcm.gate.skills_title') ?> <span class="pcm-chip"><?= count($checked) ?></span></h2>
        <?php if ($checked === []): ?>
            <p class="pcm-empty"><?= __e('pcm.gate.no_skills') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('pcm.gate.c_skill') ?></th><th><?= __e('pcm.gate.c_covers') ?></th><th><?= __e('pcm.gate.c_check') ?></th></tr></thead>
                <tbody>
                <?php foreach ($checked as $s): ?>
                    <tr>
                        <td data-label="<?= __e('pcm.gate.c_skill') ?>"><?= $e($s['name']) ?><?= (int)$s['critical'] === 1 ? ' <span class="pcm-chip is-err">' . __e('pcm.gate.critical') . '</span>' : '' ?></td>
                        <td data-label="<?= __e('pcm.gate.c_covers') ?>"><?= $e(pcm_context_label($s, $ctxOptions)) ?></td>
                        <td data-label="<?= __e('pcm.gate.c_check') ?>"><span class="pcm-chip <?= $s['enforcement'] === 'block' ? 'is-err' : 'is-warn' ?>"><?= __e('pcm.gate.enf.' . $s['enforcement']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if (can('pcm.skills.manage')): ?><p><a href="/_pcm/skills.php"><?= __e('pcm.gate.edit_skills') ?></a></p><?php endif; ?>
    </section>

    <section class="pcm-panel" id="pcmGateGrant" aria-labelledby="pcmGateGrants">
        <h2 id="pcmGateGrants"><?= __e('pcm.gate.grants_title') ?> <span class="pcm-chip"><?= count($grants) ?></span></h2>
        <?php if ($grants === []): ?>
            <p class="pcm-empty"><?= __e('pcm.gate.no_grants') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('pcm.ladder.person') ?></th><th><?= __e('pcm.gate.c_where') ?></th><th><?= __e('pcm.gate.c_until') ?></th><th><?= __e('pcm.gate.c_reason') ?></th><th><?= __e('pcm.gate.c_by') ?></th><?php if ($canGrant): ?><th><span class="sr-only"><?= __e('pcm.resp.c_actions') ?></span></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($grants as $g): ?>
                    <tr>
                        <td data-label="<?= __e('pcm.ladder.person') ?>"><a href="/_pcm/person.php?id=<?= (int)$g['user_id'] ?>"><?= $e($g['person']) ?></a></td>
                        <td data-label="<?= __e('pcm.gate.c_where') ?>"><?= $e(pcm_resp_scope_label($g['scope_type'], $g['scope_ref'], $options)) ?></td>
                        <td class="pcm-num" data-label="<?= __e('pcm.gate.c_until') ?>"><?= $e($fmt($g['valid_until'])) ?></td>
                        <td data-label="<?= __e('pcm.gate.c_reason') ?>" dir="auto"><?= $e($g['reason']) ?></td>
                        <td data-label="<?= __e('pcm.gate.c_by') ?>"><?= $e($g['granted_by_name']) ?><br><span class="pcm-empty"><?= $e($fmt($g['granted_at'])) ?></span></td>
                        <?php if ($canGrant): ?>
                        <td><form method="POST" action="/_pcm/gate.php" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="override_id" value="<?= (int)$g['override_id'] ?>">
                            <button type="submit" class="pill-btn pill-sm pill-danger"><?= __e('pcm.gate.revoke') ?></button></form></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <?php if ($canGrant): ?>
        <h3 class="pcm-sub"><?= __e('pcm.gate.grant_title') ?></h3>
        <form method="POST" action="/_pcm/gate.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="grant">
            <label><?= __e('pcm.ladder.person') ?>
                <select name="user_id" required>
                    <option value=""><?= __e('common.select') ?></option>
                    <?php foreach ($people as $p): if ((int)$p['user_id'] === $self) { continue; } ?><option value="<?= (int)$p['user_id'] ?>"<?= $preUser === (int)$p['user_id'] ? ' selected' : '' ?>><?= $e($p['name']) ?> (<?= $e($p['username']) ?>)</option><?php endforeach; ?>
                </select></label>
            <label><?= __e('pcm.gate.c_where') ?>
                <select name="scope" required>
                    <option value=""><?= __e('common.select') ?></option>
                    <?php foreach (PCM_GATE_SCOPES as $t): if (($options[$t] ?? []) === []) { continue; } ?>
                        <optgroup label="<?= __e('pcm.resp.scope.' . $t) ?>">
                        <?php foreach ($options[$t] as $ref => $label): $v = $t . ':' . $ref; ?><option value="<?= $e($v) ?>"<?= $preScope === $v ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select></label>
            <label><?= __e('pcm.gate.c_until') ?><input type="datetime-local" name="valid_until" required value="<?= $e($defaultUntil) ?>"></label>
            <label class="full"><?= __e('pcm.gate.c_reason') ?><input type="text" name="reason" required maxlength="255" dir="auto" placeholder="<?= __e('pcm.gate.reason_ph') ?>"></label>
            <p class="full hint"><?= __e('pcm.gate.grant_hint', ['days' => PCM_GATE_MAX_DAYS]) ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('pcm.gate.grant') ?></button></div>
        </form>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmGateEvents">
        <h2 id="pcmGateEvents"><?= __e('pcm.gate.events_title') ?> <span class="pcm-chip"><?= count($events) ?></span></h2>
        <?php if ($events === []): ?>
            <p class="pcm-empty"><?= __e('pcm.gate.no_events') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
            <table class="data-table pcm-table pcm-stack">
                <thead><tr><th><?= __e('pcm.gate.c_when') ?></th><th><?= __e('pcm.ladder.person') ?></th><th><?= __e('pcm.gate.c_what') ?></th><th><?= __e('pcm.gate.c_where') ?></th></tr></thead>
                <tbody>
                <?php foreach ($events as $ev): $after = json_decode((string)$ev['after_json'], true) ?: []; $kind = substr((string)$ev['action'], 9); ?>
                    <tr>
                        <td class="pcm-num" data-label="<?= __e('pcm.gate.c_when') ?>"><?= $e($fmt($ev['created_at'])) ?></td>
                        <td data-label="<?= __e('pcm.ladder.person') ?>"><?= $ev['actor_user_id'] ? '<a href="/_pcm/person.php?id=' . (int)$ev['actor_user_id'] . '">' . $e($ev['person']) . '</a>' : '—' ?></td>
                        <td data-label="<?= __e('pcm.gate.c_what') ?>"><span class="pcm-chip <?= in_array($kind, ['block', 'recorded_unqualified'], true) ? 'is-err' : ($kind === 'warn' ? 'is-warn' : 'is-info') ?>"><?= __e('pcm.gate.ev.' . $kind) ?></span>
                            <span class="pcm-empty"><?= __e('pcm.gate.door.' . str_replace('.', '_', (string)$ev['entity_type'])) ?> <?= $e($ev['entity_id']) ?></span></td>
                        <td data-label="<?= __e('pcm.gate.c_where') ?>"><?= $e($after['place'] ?? '') ?: '—' ?></td>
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
