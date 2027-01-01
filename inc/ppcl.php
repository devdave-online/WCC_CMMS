<?php
/**
 * Process Parameters (PPCL) - the module's page registry (rebuild of 2026-10-13, David: "re-write UI/UX to MATCH
 * CMMS base style across PPR and PPCL"). The sidebar (_ppcl/nav_sections.php) and the landing tiles
 * (_ppcl/index.php) read this ONE list - see inc/module_pages.php. Until a page of the rebuild exists its entry
 * falls back to the studio view that does the job today (ppcl-studio/index.php?view=...).
 *
 * The rebuilt module is server-authoritative (David, 2026-10-13): the server numbers a record, decides PASS/FAIL
 * and the approver, "filled by" is the signed-in account, and nothing of the configuration or the register is
 * kept in a browser. Permissions are the 0058 set (ppcl.integrations, ppcl.data replaced ppcl.users.manage);
 * accounts are People & Competence's.
 */
require_once __DIR__ . '/module_pages.php';

/** @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}> */
function ppcl_pages(): array
{
    $studio = '/ppcl-studio/index.php?view=';
    return [
        ['section' => 'overview',      'key' => 'overview',     'href' => '/_ppcl/index.php',        'icon' => '✅', 'any_of' => ['ppcl.view']],
        ['section' => 'checklists',    'key' => 'execute',      'href' => '/_ppcl/execute.php',      'icon' => '▶️', 'any_of' => ['ppcl.execute'],                         'fallback' => $studio . 'execute'],
        ['section' => 'checklists',    'key' => 'records',      'href' => '/_ppcl/records.php',      'icon' => '🗂️', 'any_of' => ['ppcl.records.view', 'ppcl.execute'],   'fallback' => $studio . 'records'],
        ['section' => 'checklists',    'key' => 'approvals',    'href' => '/_ppcl/approvals.php',    'icon' => '🖊️', 'any_of' => ['ppcl.override.approve', 'ppcl.audit.view']],   /* X-10 */
        ['section' => 'insight',       'key' => 'coverage',     'href' => '/_ppcl/coverage.php',     'icon' => '🟢', 'any_of' => ['ppcl.coverage.view'],                   'fallback' => $studio . 'coverage'],
        ['section' => 'insight',       'key' => 'analytics',    'href' => '/_ppcl/analytics.php',    'icon' => '📈', 'any_of' => ['ppcl.records.view'],                    'fallback' => $studio . 'analytics'],
        ['section' => 'configuration', 'key' => 'structure',    'href' => '/_ppcl/structure.php',    'icon' => '🌳', 'any_of' => ['ppcl.config.view', 'ppcl.config.edit'], 'fallback' => $studio . 'config'],
        ['section' => 'configuration', 'key' => 'templates',    'href' => '/_ppcl/templates.php',    'icon' => '🧩', 'any_of' => ['ppcl.config.view', 'ppcl.config.edit']],
        ['section' => 'configuration', 'key' => 'lines',        'href' => '/_ppcl/lines.php',        'icon' => '🏗️', 'any_of' => ['ppcl.config.view', 'ppcl.config.edit']],
        ['section' => 'admin',         'key' => 'admin_panel',  'href' => '/_ppcl/admin.php',        'icon' => '🧭', 'any_of' => ['ppcl.manage']],
        ['section' => 'admin',         'key' => 'settings',     'href' => '/_ppcl/settings.php',    'icon' => '⚙️', 'any_of' => ['ppcl.settings']],
        ['section' => 'admin',         'key' => 'integrations', 'href' => '/_ppcl/integrations.php', 'icon' => '🔌', 'any_of' => ['ppcl.integrations']],
        ['section' => 'admin',         'key' => 'data',         'href' => '/_ppcl/data.php',         'icon' => '💾', 'any_of' => ['ppcl.data']],
        ['section' => 'admin',         'key' => 'events',       'href' => '/_ppcl/events.php',       'icon' => '🧾', 'any_of' => ['ppcl.audit.view']],
    ];
}

/** Sections in display order; each is a lang key ppcl.section.<name>. */
const PPCL_SECTIONS = ['overview', 'checklists', 'insight', 'configuration', 'admin'];

/** @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}> */
function ppcl_visible_pages(): array
{
    return wcc_module_visible_pages(ppcl_pages());
}
