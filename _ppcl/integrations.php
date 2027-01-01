<?php
/**
 * Process Parameters (PPCL) - integrations: API keys (with the permissions each may use) and outbound webhooks with
 * their latest deliveries. ppcl.integrations. Replaces the API-key and webhook parts of the studio's Accounts view
 * (which minted every key with all permissions); the rules and the work are inc/module_integrations.php's.
 *
 * A new key and a new webhook's signing secret are shown once, on the page the redirect lands on, from the session
 * (as the device pairing on my_profile.php does); only the key's hash is stored.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.integrations');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/module_integrations.php';

$pdo = get_wcc_db_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor = ppcl_current_user();
    if (!is_array($actor)) {
        $_SESSION['ppcl_notice'] = ['err', __('modadmin.no_actor')];
    } else {
        $r = wcc_mi_handle_post($pdo, 'ppcl', $actor, $_POST);
        $_SESSION['ppcl_notice'] = $r['notice'];
        if (isset($r['flash'])) { $_SESSION['ppcl_secret_flash'] = $r['flash']; }
        if (isset($r['form'])) { $_SESSION['ppcl_form'] = $r['form']; }
    }
    header('Location: /_ppcl/integrations.php');
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
$flash = $_SESSION['ppcl_secret_flash'] ?? null;   /* shown on this one page view, then gone */
$form = $_SESSION['ppcl_form'] ?? null;
unset($_SESSION['ppcl_notice'], $_SESSION['ppcl_secret_flash'], $_SESSION['ppcl_form']);

$data = [
    'keys' => wcc_mi_keys($pdo, 'ppcl'),
    'hooks' => wcc_mi_webhooks($pdo, 'ppcl'),
    'deliveries' => wcc_mi_deliveries($pdo, 'ppcl'),
    'flash' => is_array($flash) ? $flash : null,
    'form' => is_array($form) ? $form : null,
];

$page_title = __('ppcl.page.integrations');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.integrations') ?></h1>
        <p><?= __e('modadmin.integrations.intro_ppcl') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

<?= wcc_mi_page_html($pdo, 'ppcl', '/_ppcl/integrations.php', $data) ?>
</main>
</body>
</html>
