<?php
/**
 * Production Performance (PPR) - integrations: API keys (with the permissions and projects each may use) and
 * outbound webhooks with their latest deliveries. ppr.integrations. Replaces the API-key and webhook parts of the
 * studio's Accounts view; the rules and the work are inc/module_integrations.php's (shared with PPCL).
 *
 * A new key and a new webhook's signing secret are shown once, on the page the redirect lands on, from the session
 * (as the device pairing on my_profile.php does); only the key's hash is stored.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.integrations');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr_core.php';
require_once __DIR__ . '/../inc/module_integrations.php';

$pdo = get_wcc_db_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor = ppr_current_user();
    if (!is_array($actor)) {
        $_SESSION['ppr_notice'] = ['err', __('modadmin.no_actor')];
    } else {
        $r = wcc_mi_handle_post($pdo, 'ppr', $actor, $_POST);
        $_SESSION['ppr_notice'] = $r['notice'];
        if (isset($r['flash'])) { $_SESSION['ppr_secret_flash'] = $r['flash']; }
        if (isset($r['form'])) { $_SESSION['ppr_form'] = $r['form']; }
    }
    header('Location: /_ppr/integrations.php');
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
$flash = $_SESSION['ppr_secret_flash'] ?? null;   /* shown on this one page view, then gone */
$form = $_SESSION['ppr_form'] ?? null;
unset($_SESSION['ppr_notice'], $_SESSION['ppr_secret_flash'], $_SESSION['ppr_form']);

$data = [
    'keys' => wcc_mi_keys($pdo, 'ppr'),
    'hooks' => wcc_mi_webhooks($pdo, 'ppr'),
    'deliveries' => wcc_mi_deliveries($pdo, 'ppr'),
    'flash' => is_array($flash) ? $flash : null,
    'form' => is_array($form) ? $form : null,
];

$page_title = __('ppr.page.integrations');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head">
        <h1><?= __e('ppr.page.integrations') ?></h1>
        <p><?= __e('modadmin.integrations.intro_ppr') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

<?= wcc_mi_page_html($pdo, 'ppr', '/_ppr/integrations.php', $data) ?>
</main>
</body>
</html>
