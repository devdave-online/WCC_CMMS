<?php
/**
 * Production Performance (PPR) - module settings: the public address report links start with, and the longest a
 * WorkBlock may log. ppr.settings. Stored in app_settings (ppr.base_public_url, ppr.max_log_hours) through
 * inc/module_settings.php, as api/ppr/config.php stores them; audited as settings.update.
 *
 * The studio also offered "retention days" and a "target band" - neither was ever enforced, so they are not offered
 * here; their stored values stay as they are.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.settings');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr_core.php';
require_once __DIR__ . '/../inc/ppr_data.php';

$pdo = get_wcc_db_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor = ppr_current_user();
    if (!is_array($actor)) {
        $_SESSION['ppr_notice'] = ['err', __('modadmin.no_actor')];
    } elseif (($_POST['action'] ?? '') === 'save') {
        $r = ppr_settings_save($pdo, $actor, (string)($_POST['base_public_url'] ?? ''), (string)($_POST['max_log_hours'] ?? ''));
        if ($r['ok']) {
            $_SESSION['ppr_notice'] = ['ok', __($r['changed'] ? 'ppr.settings.saved' : 'ppr.settings.unchanged')];
        } else {
            $_SESSION['ppr_notice'] = ['err', $r['error']];
            $_SESSION['ppr_form'] = ['base_public_url' => (string)($_POST['base_public_url'] ?? ''), 'max_log_hours' => (string)($_POST['max_log_hours'] ?? '')];
        }
    } elseif (($_POST['action'] ?? '') === 'save_live_scope') {
        /* OP-61: what the Live board shows, page and API alike - the site decides */
        $r = ppr_live_scope_save($pdo, $actor, (string)($_POST['live_board_scope'] ?? ''));
        $_SESSION['ppr_notice'] = $r['ok'] ? ['ok', __($r['changed'] ? 'ppr.settings.saved' : 'ppr.settings.unchanged')] : ['err', $r['error']];
    }
    header('Location: /_ppr/settings.php');
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
$form = $_SESSION['ppr_form'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_form']);

$cur = ppr_settings_current($pdo);
$f = is_array($form) ? $form : ['base_public_url' => $cur['base_public_url'], 'max_log_hours' => (string)$cur['max_log_hours']];
$effective = ppr_public_base_url(['basePublicUrl' => $cur['base_public_url']]);

$page_title = __('ppr.page.settings');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$v = static fn(string $k): string => htmlspecialchars((string)($f[$k] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppr.page.settings') ?></h1>
        <p><?= __e('ppr.settings.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pprSettingsForm">
        <h2 id="pprSettingsForm"><?= __e('ppr.settings.title') ?></h2>
        <form method="POST" action="/_ppr/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save">
            <label class="full"><?= __e('ppr.settings.base_url') ?>
                <input type="url" name="base_public_url" maxlength="255" value="<?= $v('base_public_url') ?>" placeholder="https://cmms.example.com" inputmode="url" autocomplete="off">
                <span class="hint"><?= __e('ppr.settings.base_url_hint') ?></span>
                <span class="hint"><?= __e('ppr.settings.base_url_now') ?> <code class="mad-code"><?= htmlspecialchars($effective, ENT_QUOTES, 'UTF-8') ?></code></span></label>
            <label><?= __e('ppr.settings.max_hours') ?>
                <input type="number" name="max_log_hours" min="1" max="16" step="1" required value="<?= $v('max_log_hours') ?>">
                <span class="hint"><?= __e('ppr.settings.max_hours_hint') ?></span></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppr.settings.save') ?></button>
            </div>
        </form>
    </section>

    <?php $liveScope = ppr_live_scope($pdo); /* OP-61 */ ?>
    <section class="pcm-panel" aria-labelledby="pprLiveScope">
        <h2 id="pprLiveScope"><?= __e('ppr.settings.live_scope_title') ?></h2>
        <?php if ($liveScope === ''): ?>
            <div class="pcm-notice is-err" role="status" data-live-scope="unset"><?= __e('ppr.settings.live_scope_unset') ?></div>
        <?php endif; ?>
        <form method="POST" action="/_ppr/settings.php" class="pcm-form">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_live_scope">
            <?php foreach (PPR_LIVE_SCOPES as $__s): ?>
            <label class="full"><span><input type="radio" name="live_board_scope" value="<?= htmlspecialchars($__s) ?>" <?= $liveScope === $__s ? 'checked' : '' ?> required>
                <strong><?= __e('ppr.settings.live_scope_' . $__s) ?></strong></span>
                <span class="hint"><?= __e('ppr.settings.live_scope_' . $__s . '_hint') ?></span></label>
            <?php endforeach; ?>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success"><?= __e('ppr.settings.live_scope_save') ?></button>
            </div>
        </form>
    </section>
</main>
</body>
</html>
