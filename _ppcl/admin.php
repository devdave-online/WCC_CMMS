<?php
/**
 * Process Parameters - the module's admin panel (OP-86, David 2026-10-17): the module's configuration and admin
 * pages in groups, behind the drawer of the CMMS Admin Panel (inc/drawer.php). Reached from the sidebar.
 *
 * Opened with ppcl.manage. Each tile keeps its own page's permission (inc/ppcl.php), so the panel shows a person the
 * tools they may open and nothing else. The module keeps lines of its own (not the CMMS ones); accounts and
 * permissions belong to People & Competence and appear here as a link tile, marked 🔗. Read-only: the panel writes
 * nothing.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.manage');
require_once __DIR__ . '/../inc/ppcl.php';
require_once __DIR__ . '/../inc/module_panel.php';

$groups = [
    'setup'  => ['icon' => '🌳', 'title_key' => 'ppcl.panel.group.setup',  'hint_key' => 'ppcl.panel.group.setup_hint',  'accent' => 'teal'],
    'access' => ['icon' => '⚙️', 'title_key' => 'ppcl.panel.group.access', 'hint_key' => 'ppcl.panel.group.access_hint', 'accent' => 'violet'],
    'data'   => ['icon' => '💾', 'title_key' => 'ppcl.panel.group.data',   'hint_key' => 'ppcl.panel.group.data_hint',   'accent' => 'amber'],
];
$tools = wcc_module_panel_tools('ppcl', ppcl_visible_pages(), [
    ['group' => 'setup', 'page' => 'structure'],
    ['group' => 'setup', 'page' => 'templates'],
    ['group' => 'setup', 'page' => 'lines'],
    ['group' => 'access', 'page' => 'settings'],
    ['group' => 'access', 'page' => 'integrations'],
    ['group' => 'access', 'id' => 'link_roles', 'href' => '/_pcm/roles.php', 'icon' => '🔐',
     'title_key' => 'pcm.page.roles', 'desc_key' => 'pcm.page.roles_desc',
     'any_of' => ['manage_users'], 'lives_key' => 'drawer.lives.pcm_access'],
    ['group' => 'data', 'page' => 'data'],
    ['group' => 'data', 'page' => 'events'],
]);

$page_title = __('ppcl.page.admin_panel');
$assets = wcc_drawer_assets();
$extra_css = array_merge([wcc_asset('/css/pcm.css')], $assets['css']);
$extra_head = $assets['head'];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

echo wcc_module_panel_html('ppcl', $groups, $tools);
?>
</body>
</html>
