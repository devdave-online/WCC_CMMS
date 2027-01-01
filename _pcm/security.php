<?php
/**
 * People & Competence - sign-in and security: the picture passcode and the idle lockout, for every module's sign-in.
 *
 * Moved here from the CMMS on 2026-10-20 (OP-86 phase C, David: "Move to People & Competence"): the passcode settings
 * were the Admin Panel's "Security & MFA" dialog, the lockout a form on System Settings. Same settings, same gate
 * (manage_settings), now checked on the server (the dialog relied on the browser's min/max) and audited.
 *
 *   /_pcm/security.php
 *
 * Settings (app_settings, category Security): mfa_enabled, mfa_shift_hours (1-72, the installer's range),
 * mfa_reprompt_on_new_ip, mfa_reprompt_on_lockout, the challenge style (inc/lite2fa_style.php), session_lockout_time (1-1440 minutes, what
 * rbac.php wcc_global_lockout_minutes() reads). Readers: inc/lite2fa_gate.php, rbac.php, timer.js.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('manage_settings');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/pcm_skills.php';
require_once __DIR__ . '/../inc/lite2fa_gate.php';
require_once __DIR__ . '/../inc/lite2fa_style.php';

$pdo  = get_wcc_db_connection();
$self = (int)$_SESSION['user_id'];

/** @return array<string,string> the stored Security settings this page edits */
function pcm_security_settings(PDO $pdo): array
{
    $keys = ['mfa_enabled', 'mfa_shift_hours', 'mfa_reprompt_on_new_ip', 'mfa_reprompt_on_lockout', 'session_lockout_time'];
    $st = $pdo->prepare('SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $st->execute($keys);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $set = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Security', ?, ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $before = pcm_security_settings($pdo) + ['style' => wcc_passcode_style($pdo)];
    $r = ['ok' => false, 'error' => __('pcm.ladder.err_action')];
    switch ((string)($_POST['action'] ?? '')) {
        case 'passcode':
            $hours = trim((string)($_POST['mfa_shift_hours'] ?? ''));
            $style = (string)($_POST['mfa_style'] ?? '');
            if (!ctype_digit($hours) || (int)$hours < 1 || (int)$hours > 72) {
                $r = ['ok' => false, 'error' => __('pcm.security.err_hours')];
                break;
            }
            if (!isset(WCC_PASSCODE_STYLES[$style])) {
                $r = ['ok' => false, 'error' => __('pcm.security.err_style')];
                break;
            }
            $set->execute(['mfa_enabled', isset($_POST['mfa_enabled']) ? '1' : '0']);
            $set->execute(['mfa_shift_hours', (string)(int)$hours]);
            $set->execute(['mfa_reprompt_on_new_ip', isset($_POST['mfa_reprompt_on_new_ip']) ? '1' : '0']);
            $set->execute(['mfa_reprompt_on_lockout', isset($_POST['mfa_reprompt_on_lockout']) ? '1' : '0']);
            wcc_passcode_style_set($pdo, $style);
            pcm_audit($pdo, $self, 'pcm.security.passcode', 'app_settings', 'mfa', $before,
                pcm_security_settings($pdo) + ['style' => wcc_passcode_style($pdo)]);
            $r = ['ok' => true, 'msg' => __('pcm.security.passcode_saved')];
            break;
        case 'lockout':
            $mins = trim((string)($_POST['session_lockout_time'] ?? ''));
            if (!ctype_digit($mins) || (int)$mins < 1 || (int)$mins > 1440) {
                $r = ['ok' => false, 'error' => __('pcm.security.err_lockout')];
                break;
            }
            $set->execute(['session_lockout_time', (string)(int)$mins]);
            pcm_audit($pdo, $self, 'pcm.security.lockout', 'app_settings', 'session_lockout_time',
                ['minutes' => $before['session_lockout_time'] ?? null], ['minutes' => (int)$mins]);
            /* everyone else gets the new value at their next sign-in; the person saving gets it now, as the old
               System Settings form did (the browser timer keeps the minutes it was given at sign-in) */
            $own = $pdo->prepare('SELECT session_timeout_mins FROM users WHERE user_id = ?');
            $own->execute([$self]);
            $_SESSION['pcm_security_timer'] = wcc_resolve_session_minutes($pdo, $own->fetchColumn() ?: null, $_SESSION['permissions'] ?? []);
            $r = ['ok' => true, 'msg' => __('pcm.security.lockout_saved')];
            break;
    }
    $_SESSION['pcm_notice'] = $r['ok'] ? ['ok', (string)$r['msg']] : ['err', (string)$r['error']];
    header('Location: /_pcm/security.php');
    exit;
}
$notice = $_SESSION['pcm_notice'] ?? null;
unset($_SESSION['pcm_notice']);
$timerMins = (int)($_SESSION['pcm_security_timer'] ?? 0);
unset($_SESSION['pcm_security_timer']);

$mfaOn   = wcc_mfa_enabled($pdo);
$hours   = wcc_mfa_shift_hours($pdo);
$newIp   = wcc_mfa_reprompt_on_new_ip($pdo);
$onLock  = wcc_mfa_reprompt_on_lockout($pdo);
$style   = wcc_passcode_style($pdo);
$lockout = wcc_global_lockout_minutes($pdo);

$page_title = __('pcm.page.security');
$extra_css = [wcc_asset('/css/pcm.css')];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');
$e = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('pcm.page.security') ?></h1>
        <p><?= __e('pcm.security.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <?php if ($timerMins > 0): ?>
        <script nonce="<?= WCC_CN ?>">try { localStorage.setItem('sessionDurationMins', '<?= $timerMins ?>'); localStorage.setItem('sessionExpiry', String(Date.now() + <?= $timerMins ?> * 60000)); } catch (e) {}</script>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pcmSecPasscode">
        <h2 id="pcmSecPasscode"><?= __e('pcm.security.passcode_title') ?>
            <span class="pcm-chip <?= $mfaOn ? 'is-ok' : '' ?>"><?= __e($mfaOn ? 'pcm.security.state_on' : 'pcm.security.state_off') ?></span></h2>
        <form method="POST" action="/_pcm/security.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="passcode">
            <label class="check full"><input type="checkbox" name="mfa_enabled" value="1" <?= $mfaOn ? 'checked' : '' ?>> <?= __e('pcm.security.passcode_on') ?></label>
            <p class="pcm-form-note full"><?= __e('pcm.security.passcode_on_help') ?></p>
            <label><?= __e('pcm.security.style') ?>
                <select name="mfa_style">
                    <?php foreach (WCC_PASSCODE_STYLES as $k => $st): ?>
                        <option value="<?= $e($k) ?>" <?= $k === $style ? 'selected' : '' ?>><?= __e($st['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label><?= __e('pcm.security.hours') ?>
                <input type="number" name="mfa_shift_hours" min="1" max="72" required value="<?= $e(max(1, min(72, $hours))) ?>">
            </label>
            <p class="pcm-form-note full"><?= __e('pcm.security.style_help') ?>
                <a href="/lite_2fa.php?style=<?= $e($style) ?>" target="_blank" rel="noopener"><?= __e('pcm.security.preview') ?></a></p>
            <p class="pcm-form-note full"><?= __e('pcm.security.hours_help') ?></p>
            <label class="check full"><input type="checkbox" name="mfa_reprompt_on_new_ip" value="1" <?= $newIp ? 'checked' : '' ?>> <?= __e('pcm.security.new_ip') ?></label>
            <label class="check full"><input type="checkbox" name="mfa_reprompt_on_lockout" value="1" <?= $onLock ? 'checked' : '' ?>> <?= __e('pcm.security.on_lockout') ?></label>
            <p class="pcm-form-note full"><?= __e('pcm.security.on_lockout_help') ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('pcm.security.save_passcode') ?></button></div>
        </form>
    </section>

    <section class="pcm-panel" aria-labelledby="pcmSecLockout">
        <h2 id="pcmSecLockout"><?= __e('pcm.security.lockout_title') ?></h2>
        <form method="POST" action="/_pcm/security.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="lockout">
            <label><?= __e('pcm.security.lockout') ?>
                <input type="number" name="session_lockout_time" min="1" max="1440" required value="<?= $e($lockout) ?>">
            </label>
            <p class="pcm-form-note full"><?= __e('pcm.security.lockout_help') ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('pcm.security.save_lockout') ?></button></div>
        </form>
    </section>
</main>
</body>
</html>
