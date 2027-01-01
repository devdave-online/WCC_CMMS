<?php
/**
 * System Settings - the site's name (OP-100 F, David 2026-11-04), and where the settings that used to live here went.
 *
 * DR-07 (David, 2026-10-21, "as suggested"): every function on this page had another owner. Session security moved to
 * People & Competence (OP-86 phase C); plant holidays are set in Employee Schedules, which checks every date and keeps
 * its label (A9 - this page saved any text and no labels). The dialogs and handlers that stood here had no control left
 * to open them and still accepted writes (D): adding a part (A7: Admin Panel > Spare parts), an ad-hoc work order (A6:
 * the Admin Panel's dialog, through inc/workorders.php), workshops and lines and their deletes (A2: Workshops & Lines,
 * with the in-use checks of OP-90). The page stays, so the sidebar link and old bookmarks land on directions.
 */

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_perm('manage_settings');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/install.php';   /* wcc_site_name(), wcc_site_name_save() */

$pdo = get_wcc_db_connection();
wcc_demo_guard_post(['save_site_name' => 'Site name']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (($_POST['action'] ?? '') === 'save_site_name') {
        wcc_csrf_require($_POST['csrf'] ?? null);
        if (is_string($_POST['site_name'] ?? null)) {
            wcc_site_name_save($pdo, (string)$_POST['site_name']);
            $_SESSION['settings_flash'] = __('settings.site_name_saved');
        }
        header('Location: /_mgmt/app_settings.php');
        exit;
    }
    /* nothing else on this page writes: a stale form is told so, not silently dropped */
    http_response_code(410);
    header('Content-Type: text/plain; charset=utf-8');
    echo __('settings.nothing_saved_here');
    exit;
}

$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);

$page_title = __('admin.tile.app_settings');
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container">
    <div class="page-header">
        <h1>⚙️ <?= __e('admin.tile.app_settings') ?></h1>
        <a href="/_mgmt/admin_panel.php" class="nav-btn">← <?= __e('settings.return_admin') ?></a>
    </div>

    <section class="settings-moved" data-cn="<?= WCC_CN ?>" data-css="padding: 20px; background: var(--panel-bg); border-radius: 16px; border: 1px solid var(--panel-border); display: flex; flex-direction: column; gap: 18px;">
        <div>
            <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin: 0 0 6px; font-size: 1.1em;"><label for="siteName"><?= __e('settings.site_name') ?></label></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin: 0 0 10px;"><?= __e('settings.site_name_help') ?></p>
            <form method="POST" action="/_mgmt/app_settings.php" data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_site_name">
                <input type="text" id="siteName" name="site_name" maxlength="120" value="<?= htmlspecialchars(wcc_site_name($pdo), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="flex: 1 1 18rem; max-width: 30rem;">
                <button type="submit" class="pill-btn pill-success"><?= __e('settings.save_changes') ?></button>
            </form>
        </div>
        <div>
            <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin: 0 0 6px; font-size: 1.1em;"><?= __e('settings.security') ?></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin: 0;"><?= __e('settings.security_moved') ?>
                <a href="/_pcm/security.php" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);">🔗 <?= __e('pcm.page.security') ?></a></p>
        </div>
        <div>
            <h2 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin: 0 0 6px; font-size: 1.1em;">📅 <?= __e('settings.ops_calendar') ?></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin: 0;"><?= __e('settings.holidays_moved') ?>
                <a href="/_mgmt/setup_schedule.php" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);">🔗 <?= __e('settings.holidays_page') ?></a></p>
        </div>
    </section>
</main>
<?php if (is_string($flash)): ?>
<script nonce="<?= WCC_CN ?>">
    document.addEventListener('DOMContentLoaded', () => { if (typeof showToast === 'function') showToast(<?= json_encode($flash, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 'success', 7000); });
</script>
<?php endif; ?>
</body>
</html>
