<?php
/**
 * Production Performance (PPR) - the module's page registry (rebuild of 2026-10-13, David: "re-write UI/UX to
 * MATCH CMMS base style across PPR and PPCL"). The sidebar (_ppr/nav_sections.php) and the landing tiles
 * (_ppr/index.php) read this ONE list - see inc/module_pages.php. Until a page of the rebuild exists its entry
 * falls back to the studio view that does the job today (ppr-studio/index.php?view=...).
 *
 * Permissions are the 0058 set: ppr.supervise (anybody's blocks and hours, exceptions), ppr.integrations (API
 * keys, webhooks) and ppr.data (backup, restore, delete) replaced the old "module master" ppr.users.manage.
 * Accounts are not here at all: People & Competence.
 */
require_once __DIR__ . '/module_pages.php';

/** @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}> */
function ppr_pages(): array
{
    $studio = '/ppr-studio/index.php?view=';
    return [
        ['section' => 'overview',   'key' => 'overview',     'href' => '/_ppr/index.php',        'icon' => '🏭', 'any_of' => ['ppr.view']],
        ['section' => 'production', 'key' => 'dashboard',    'href' => '/_ppr/dashboard.php',    'icon' => '📊', 'any_of' => ['ppr.view'],                    'fallback' => $studio . 'dashboard'],
        ['section' => 'production', 'key' => 'logging',      'href' => '/_ppr/logging.php',      'icon' => '⏱️', 'any_of' => ['ppr.execute', 'ppr.supervise'], 'fallback' => $studio . 'logging'],
        ['section' => 'production', 'key' => 'schedule',     'href' => '/_ppr/schedule.php',     'icon' => '🗓️', 'any_of' => ['ppr.planning'],                'fallback' => $studio . 'planning'],
        ['section' => 'reports',    'key' => 'reports',      'href' => '/_ppr/reports.php',      'icon' => '📈', 'any_of' => ['ppr.reports'],                 'fallback' => $studio . 'reports'],
        ['section' => 'reports',    'key' => 'archive',      'href' => '/_ppr/archive.php',      'icon' => '🗄️', 'any_of' => ['ppr.reports', 'ppr.supervise'], 'fallback' => $studio . 'archive'],
        ['section' => 'setup',      'key' => 'catalog',      'href' => '/_ppr/catalog.php',      'icon' => '🧱', 'any_of' => ['ppr.config.view', 'ppr.config.edit'], 'fallback' => $studio . 'config'],
        ['section' => 'setup',      'key' => 'shifts',       'href' => '/_ppr/shifts.php',       'icon' => '🕘', 'any_of' => ['ppr.config.view', 'ppr.config.edit']],
        ['section' => 'setup',      'key' => 'reasons',      'href' => '/_ppr/reasons.php',      'icon' => '🏷️', 'any_of' => ['ppr.config.view', 'ppr.config.edit']],
        ['section' => 'admin',      'key' => 'admin_panel',  'href' => '/_ppr/admin.php',        'icon' => '🧭', 'any_of' => ['ppr.manage']],
        ['section' => 'admin',      'key' => 'settings',     'href' => '/_ppr/settings.php',    'icon' => '⚙️', 'any_of' => ['ppr.settings'],                'fallback' => $studio . 'settings'],
        ['section' => 'admin',      'key' => 'integrations', 'href' => '/_ppr/integrations.php', 'icon' => '🔌', 'any_of' => ['ppr.integrations'],            'fallback' => $studio . 'accounts'],
        ['section' => 'admin',      'key' => 'data',         'href' => '/_ppr/data.php',         'icon' => '💾', 'any_of' => ['ppr.data']],
        ['section' => 'admin',      'key' => 'events',       'href' => '/_ppr/events.php',       'icon' => '🧾', 'any_of' => ['ppr.audit.view'],              'fallback' => $studio . 'audit'],
    ];
}

/** Sections in display order; each is a lang key ppr.section.<name>. */
const PPR_SECTIONS = ['overview', 'production', 'reports', 'setup', 'admin'];

/** @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}> */
function ppr_visible_pages(): array
{
    return wcc_module_visible_pages(ppr_pages());
}
