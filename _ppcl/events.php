<?php
/**
 * Process Parameters (PPCL) - event history: every PPCL event in the shared audit trail (audit_log, module
 * 'ppcl'), newest first, filtered by person, date range, action and text. ppcl.audit.view. Replaces the studio's
 * configurator "Event history", which read the server only under a module login (never under single sign-on) and
 * fell back to a browser-local ring buffer. The query and the table are inc/module_events.php's.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.audit.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/module_events.php';

$pdo = get_wcc_db_connection();
$pg = wcc_page_params(50);
$filters = wcc_module_events_filters();
[$rows, $total] = wcc_module_events_query($pdo, 'ppcl', $filters, $pg);
$opts = wcc_module_events_options($pdo, 'ppcl');

$page_title = __('ppcl.page.events');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.events') ?></h1>
        <p><?= __e('modadmin.events.intro_ppcl') ?></p>
    </header>

<?= wcc_module_events_html('ppcl', '/_ppcl/events.php', $rows, $total, $pg, $filters, $opts) ?>
</main>
</body>
</html>
