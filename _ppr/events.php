<?php
/**
 * Production Performance (PPR) - event history: every PPR event in the shared audit trail (audit_log, module
 * 'ppr'), newest first, filtered by person, date range, action and text. ppr.audit.view. Replaces the studio's
 * "Events" view, which showed the last 100 rows. The query and the table are inc/module_events.php's.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.audit.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/module_events.php';

$pdo = get_wcc_db_connection();
$pg = wcc_page_params(50);
$filters = wcc_module_events_filters();
[$rows, $total] = wcc_module_events_query($pdo, 'ppr', $filters, $pg);
$opts = wcc_module_events_options($pdo, 'ppr');

$page_title = __('ppr.page.events');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head">
        <h1><?= __e('ppr.page.events') ?></h1>
        <p><?= __e('modadmin.events.intro_ppr') ?></p>
    </header>

<?= wcc_module_events_html('ppr', '/_ppr/events.php', $rows, $total, $pg, $filters, $opts) ?>
</main>
</body>
</html>
