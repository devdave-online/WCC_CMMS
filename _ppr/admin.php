<?php
/**
 * Production Performance - the module's admin panel (OP-86, David 2026-10-17): the module's setup and admin pages
 * in groups, behind the drawer of the CMMS Admin Panel (inc/drawer.php). Reached from the sidebar.
 *
 * Opened with ppr.manage. Each tile keeps its own page's permission (inc/ppr.php), so the panel shows a person the
 * tools they may open and nothing else. Production lines belong to the CMMS and accounts and permissions to People &
 * Competence: they appear here as link tiles, marked 🔗. Read-only: the panel writes nothing.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.manage');
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/module_panel.php';

$groups = [
    'setup'  => ['icon' => '🧱', 'title_key' => 'ppr.panel.group.setup',  'hint_key' => 'ppr.panel.group.setup_hint',  'accent' => 'sky'],
    'access' => ['icon' => '⚙️', 'title_key' => 'ppr.panel.group.access', 'hint_key' => 'ppr.panel.group.access_hint', 'accent' => 'violet'],
    'data'   => ['icon' => '💾', 'title_key' => 'ppr.panel.group.data',   'hint_key' => 'ppr.panel.group.data_hint',   'accent' => 'amber'],
];
$tools = wcc_module_panel_tools('ppr', ppr_visible_pages(), [
    ['group' => 'setup', 'page' => 'catalog'],
    ['group' => 'setup', 'page' => 'shifts'],
    ['group' => 'setup', 'page' => 'reasons'],
    ['group' => 'setup', 'id' => 'link_production_lines', 'href' => '/_mgmt/setup_workshops_lines.php', 'icon' => '🏭',
     'title_key' => 'admin.tile.workshops_lines', 'desc_key' => 'admin.tile.production_lines_desc',
     'any_of' => ['manage_production_lines'], 'lives_key' => 'drawer.lives.cmms_assets'],
    ['group' => 'access', 'page' => 'settings'],
    ['group' => 'access', 'page' => 'integrations'],
    ['group' => 'access', 'id' => 'link_roles', 'href' => '/_pcm/roles.php', 'icon' => '🔐',
     'title_key' => 'pcm.page.roles', 'desc_key' => 'pcm.page.roles_desc',
     'any_of' => ['manage_users'], 'lives_key' => 'drawer.lives.pcm_access'],
    ['group' => 'data', 'page' => 'data'],
    ['group' => 'data', 'page' => 'events'],
]);

$page_title = __('ppr.page.admin_panel');
$assets = wcc_drawer_assets();
$extra_css = array_merge([wcc_asset('/css/pcm.css')], $assets['css']);
$extra_head = $assets['head'];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

echo wcc_module_panel_html('ppr', $groups, $tools);
?>
</body>
</html>
