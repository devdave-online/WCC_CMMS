<?php
/**
 * People & Competence - the module's admin panel (OP-86, David 2026-10-17): accounts and permissions, the
 * competence setup and the training records, in groups, behind the drawer of the CMMS Admin Panel
 * (inc/drawer.php). Reached from the sidebar. "Every permission is set from People & Competence" (David).
 *
 * Opened with pcm.manage. Each tile keeps its own page's permission (inc/pcm.php), so the panel shows a person the
 * tools they may open and nothing else. The CMMS tools this module builds on (production lines, equipment and PM
 * codes as skill contexts, the master schedule for shift coverage) appear as link tiles, marked 🔗; they stay
 * CMMS pages. Read-only: the panel writes nothing.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('pcm.manage');
require_once __DIR__ . '/../inc/pcm.php';
require_once __DIR__ . '/../inc/module_panel.php';

$groups = [
    'access'     => ['icon' => '👥', 'title_key' => 'pcm.panel.group.access',     'hint_key' => 'pcm.panel.group.access_hint',     'accent' => 'violet'],
    'competence' => ['icon' => '📚', 'title_key' => 'pcm.panel.group.competence', 'hint_key' => 'pcm.panel.group.competence_hint', 'accent' => 'green'],
    'records'    => ['icon' => '🗄️', 'title_key' => 'pcm.panel.group.records',    'hint_key' => 'pcm.panel.group.records_hint',    'accent' => 'amber'],
    'cmms'       => ['icon' => '🔗', 'title_key' => 'pcm.panel.group.cmms',       'hint_key' => 'pcm.panel.group.cmms_hint',       'accent' => 'slate'],
];
$tools = wcc_module_panel_tools('pcm', pcm_visible_pages(), [
    ['group' => 'access', 'page' => 'people'],
    ['group' => 'access', 'page' => 'roles'],
    ['group' => 'access', 'page' => 'security'],
    ['group' => 'access', 'page' => 'agent_access'],
    ['group' => 'competence', 'page' => 'skills'],
    ['group' => 'competence', 'page' => 'credential_types'],
    ['group' => 'competence', 'page' => 'gate'],
    ['group' => 'competence', 'page' => 'raci'],
    ['group' => 'records', 'page' => 'records'],
    ['group' => 'records', 'page' => 'approvals'],
    ['group' => 'cmms', 'id' => 'link_production_lines', 'href' => '/_mgmt/setup_workshops_lines.php', 'icon' => '🏭',
     'title_key' => 'admin.tile.workshops_lines', 'desc_key' => 'admin.tile.production_lines_desc',
     'any_of' => ['manage_production_lines'], 'lives_key' => 'drawer.lives.cmms_assets'],
    ['group' => 'cmms', 'id' => 'link_equipment_vault', 'href' => '/_eam/setup_vault_equipment.php', 'icon' => '🔒',
     'title_key' => 'admin.tile.equipment_vault', 'desc_key' => 'admin.tile.equipment_vault_desc',
     'any_of' => ['manage_equipment'], 'lives_key' => 'drawer.lives.cmms_assets'],
    ['group' => 'cmms', 'id' => 'link_pm_actions', 'href' => '/_eam/setup_vault_pm_actions.php', 'icon' => '📋',
     'title_key' => 'admin.tile.pm_setup', 'desc_key' => 'admin.tile.pm_setup_desc',
     'any_of' => ['manage_pm'],   /* OP-67 */ 'lives_key' => 'drawer.lives.cmms_maintenance'],
    ['group' => 'cmms', 'id' => 'link_schedule', 'href' => '/_mgmt/setup_schedule.php', 'icon' => '📅',
     'title_key' => 'admin.tile.schedule_setup', 'desc_key' => 'admin.tile.schedule_setup_desc',
     'any_of' => ['manage_settings'], 'lives_key' => 'drawer.lives.cmms_people'],
]);

$page_title = __('pcm.page.admin_panel');
$assets = wcc_drawer_assets();
$extra_css = array_merge([wcc_asset('/css/pcm.css')], $assets['css']);
$extra_head = $assets['head'];
$wcc_nav_module = 'pcm';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';

echo wcc_module_panel_html('pcm', $groups, $tools);
?>
</body>
</html>
