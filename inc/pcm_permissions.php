<?php
/**
 * Every permission key, in one place, owned by People & Competence (DR-04, David 2026-10-17: "migrate perm keys in
 * PCM"; OP-86: "every permission is set from People & Competence").
 *
 * What is here: each key with its label, group and module (PERMISSION_LABELS), the modules (WCC_ACCESS_MODULES), the
 * module keys' role defaults (wcc_module_default_flags) and the emergency role fallback (ROLE_PERMISSIONS). What reads
 * it: rbac.php (can(), require_perm(), the resolution), Roles & Permissions in People & Competence, the REST roles
 * resource, the API-key scope pickers, the people pickers. The PPR and PPCL key lists (ppr_all_permissions(),
 * ppcl_all_permissions()) are views of this one; they used to be copies, and copies drifted (C12, and ppr.manage /
 * ppcl.manage on 2026-10-17). _audit/verify_module_perm_inventories.php fails if a copy appears again.
 *
 * Adding a key: one line in PERMISSION_LABELS (label, group, and 'module' for a module key), a default for a module
 * key in wcc_module_default_flags(), then the check in the code - and the lang key perm.<key> for its name.
 * Constants and two pure functions; no side effects on include.
 */

// ------------------------------------------------------------
// DEFAULT PERMISSION SETS BY ROLE LEVEL
// These are the baseline / fallback. 
// The DB table `role_definitions` (populated via Role Presets UI) is preferred when available.
// Per-user permissions_json can still override any individual key.
// ------------------------------------------------------------
const ROLE_PERMISSIONS = [
    /*
     * EMERGENCY FALLBACK ONLY. get_role_permissions() reads role_definitions first;
     * this is used only when that row is missing, its permissions_json does not
     * decode, or the database is unreachable.
     *
     * Regenerated from role_definitions on 2026-09-09 because it had drifted
     * MORE PERMISSIVE than the rows it stands in for: a Supervisor resolved to 23
     * permissions normally and 32 when this fallback fired, gaining manage_equipment,
     * manage_work_orders and seven others. That path is reachable from one corrupt
     * save, not just an outage, and the escalation was silent.
     *
     * KEEP THIS IN STEP WITH role_definitions. _audit/verify_permission_registries.php
     * compares the two and fails if this one ever grants more than the database does.
     */
    // Level 1 - Operator
    1 => [
        'approve_purchase_orders'  => false,
        'closeout_tickets'         => false,   /* OP-65 (2026-10-21): sign-off is Supervisor and Admin */
        'create_purchase_requests' => false,
        'create_tickets'           => true,
        'delete_users'             => false,
        'fulfill_purchase_orders'  => false,
        'hold_tickets'             => false,   /* OP-64 (2026-10-22): its own key - takers-over + Supervisor */
        'manage_equipment'         => false,
        'manage_equipment_categories' => false,   /* 0098 */
        'manage_inventory'         => false,
        'manage_inventory_checks'  => false,   /* 0063 */
        'tick_equipment_checks'    => false,   /* 0063 */
        'count_stock_checks'       => false,   /* 0063 */
        'approve_stock_counts'     => false,   /* 0063 */
        'manage_currencies'        => false,   /* 0063 */
        'batch_sensitive_fields'   => false,   /* 0068 */
        'manage_pto'               => false,
        'manage_settings'          => false,
        'manage_toolings'          => false,
        'manage_users'             => false,
        'manage_vendors'           => false,
        'manage_work_orders'       => false,
        'supervise_work_orders'    => false,
        'personal_session_timeout' => false,
        'reset_passwords'          => false,
        'takeover_tickets'         => false,
        'view_equipment'           => true,
        'view_history'             => true,
        'view_inventory'           => false,
        'view_purchase_requests'   => false,
        'view_statistics'          => false,
        'view_tickets'             => true,
        'view_toolings'            => true,
        'view_vendors'             => false,
        'view_work_orders'         => true,
        'void_tickets'             => false,
    ],
    // Level 2 - Technician
    2 => [
        'approve_purchase_orders'  => false,
        'closeout_tickets'         => false,   /* OP-65 (2026-10-21): sign-off is Supervisor and Admin */
        'create_purchase_requests' => true,
        'create_tickets'           => true,
        'delete_users'             => false,
        'fulfill_purchase_orders'  => false,
        'hold_tickets'             => true,
        'manage_equipment'         => false,
        'manage_equipment_categories' => false,   /* 0098 */
        'manage_inventory'         => false,
        'manage_inventory_checks'  => false,   /* 0063 */
        'tick_equipment_checks'    => false,   /* 0063 */
        'count_stock_checks'       => false,   /* 0063 */
        'approve_stock_counts'     => false,   /* 0063 */
        'manage_currencies'        => false,   /* 0063 */
        'batch_sensitive_fields'   => false,   /* 0068 */
        'manage_pto'               => false,
        'manage_settings'          => false,
        'manage_toolings'          => false,
        'manage_users'             => false,
        'manage_vendors'           => false,
        'manage_work_orders'       => true,
        'supervise_work_orders'    => false,
        'personal_session_timeout' => false,
        'reset_passwords'          => false,
        'takeover_tickets'         => true,
        'view_equipment'           => true,
        'view_history'             => true,
        'view_inventory'           => true,
        'view_purchase_requests'   => true,
        'view_statistics'          => false,
        'view_tickets'             => true,
        'view_toolings'            => true,
        'view_vendors'             => false,
        'view_work_orders'         => true,
        'void_tickets'             => false,
    ],
    // Level 3 - Supervisor
    3 => [
        'approve_purchase_orders'  => false,
        'closeout_tickets'         => true,
        'create_purchase_requests' => false,
        'create_tickets'           => true,
        'delete_users'             => false,
        'fulfill_purchase_orders'  => false,
        'hold_tickets'             => true,
        'manage_equipment'         => false,
        'manage_equipment_categories' => false,   /* 0098 */
        'manage_inventory'         => false,
        'manage_inventory_checks'  => false,   /* 0063 */
        'tick_equipment_checks'    => false,   /* 0063 */
        'count_stock_checks'       => false,   /* 0063 */
        'approve_stock_counts'     => false,   /* 0063 */
        'manage_currencies'        => false,   /* 0063 */
        'batch_sensitive_fields'   => false,   /* 0068 */
        'manage_pto'               => false,
        'manage_settings'          => false,
        'manage_toolings'          => false,
        'manage_users'             => false,
        'manage_vendors'           => false,
        'manage_work_orders'       => false,
        'supervise_work_orders'    => true,
        'personal_session_timeout' => false,
        'reset_passwords'          => false,
        'takeover_tickets'         => false,
        'view_equipment'           => true,
        'view_history'             => true,
        'view_inventory'           => true,
        'view_purchase_requests'   => false,
        'view_statistics'          => true,    /* David 2026-10-14: supervisors see Statistics (migration 0061) */
        'view_tickets'             => true,
        'view_toolings'            => true,
        'view_vendors'             => false,
        'view_work_orders'         => true,
        'void_tickets'             => false,
    ],
    // Level 4 - Admin
    4 => [
        'approve_purchase_orders'  => true,
        'closeout_tickets'         => true,
        'create_purchase_requests' => true,
        'create_tickets'           => true,
        'delete_users'             => true,
        'fulfill_purchase_orders'  => true,
        'manage_api_keys'          => true,
        'hold_tickets'             => true,
        'manage_equipment'         => true,
        'manage_equipment_categories' => true,   /* 0098 */
        'manage_inventory'         => true,
        'manage_inventory_checks'  => true,   /* 0063 */
        'tick_equipment_checks'    => true,   /* 0063 */
        'count_stock_checks'       => true,   /* 0063 */
        'approve_stock_counts'     => true,   /* 0063 */
        'manage_currencies'        => true,   /* 0063 */
        'batch_sensitive_fields'   => true,   /* 0068 */
        'manage_pto'               => true,
        'manage_settings'          => true,
        'manage_toolings'          => true,
        'manage_users'             => true,
        'manage_vendors'           => true,
        'manage_work_orders'       => true,
        'supervise_work_orders'    => true,
        'personal_session_timeout' => true,
        'reset_passwords'          => true,
        'takeover_tickets'         => true,
        'view_equipment'           => true,
        'view_history'             => true,
        'view_inventory'           => true,
        'view_purchase_requests'   => true,
        'view_statistics'          => true,
        'view_tickets'             => true,
        'view_toolings'            => true,
        'view_vendors'             => true,
        'view_work_orders'         => true,
        'void_tickets'             => true,
    ],
];

// ------------------------------------------------------------
// Human-readable labels for the permissions editor UI
// ------------------------------------------------------------
const PERMISSION_LABELS = [
    'view_tickets'             => ['label' => 'View Tickets',              'group' => 'Tickets'],
    'create_tickets'           => ['label' => 'Create Tickets',            'group' => 'Tickets'],
    'takeover_tickets'         => ['label' => 'Takeover Tickets',          'group' => 'Tickets'],
    'hold_tickets'             => ['label' => 'Put Tickets on Hold',       'group' => 'Tickets'],
    'closeout_tickets'         => ['label' => 'Closeout Tickets',          'group' => 'Tickets'],
    'void_tickets'             => ['label' => 'Void Tickets',              'group' => 'Tickets'],
    'view_history'             => ['label' => 'View Event History',   'group' => 'Tickets'],
    'view_statistics'          => ['label' => 'View Analytics / KPIs',     'group' => 'Reports'],
    'view_equipment'           => ['label' => 'View Equipment Ledger',      'group' => 'Assets'],
    'manage_equipment'         => ['label' => 'Manage Equipment Vault',     'group' => 'Assets'],
    'manage_equipment_categories' => ['label' => 'Manage equipment categories', 'group' => 'Assets'],   /* OP-109 */
    'view_toolings'            => ['label' => 'View Tooling Registry',      'group' => 'Assets'],
    'manage_toolings'          => ['label' => 'Manage Tooling Vault',       'group' => 'Assets'],
    'view_production_lines'    => ['label' => 'View Production Lines',      'group' => 'Assets'],
    'manage_production_lines'  => ['label' => 'Manage Workshops & Lines',   'group' => 'Assets'],
    'view_inventory'           => ['label' => 'View Inventory',             'group' => 'Assets'],
    'manage_inventory'         => ['label' => 'Manage Inventory (Add Parts)','group' => 'Assets'],
    'manage_inventory_checks'  => ['label' => 'Manage inventory checks (start, scope, close)', 'group' => 'Assets'],
    'tick_equipment_checks'    => ['label' => 'Tick machines in an inventory check',           'group' => 'Assets'],
    'count_stock_checks'       => ['label' => 'Count spare parts in an inventory check',       'group' => 'Assets'],
    'approve_stock_counts'     => ['label' => 'Approve stock count differences',               'group' => 'Assets'],
    'view_vendors'             => ['label' => 'View Vendors Directory',     'group' => 'Procurement'],
    'manage_vendors'           => ['label' => 'Manage Vendors',             'group' => 'Procurement'],
    'view_purchase_requests'   => ['label' => 'View Purchase Requests',     'group' => 'Procurement'],
    'create_purchase_requests' => ['label' => 'Create Purchase Requests',   'group' => 'Procurement'],
    'approve_purchase_orders'  => ['label' => 'Approve Purchase Orders (cost sign-off)', 'group' => 'Procurement'],
    'fulfill_purchase_orders'  => ['label' => 'Fulfill POs (ship / receive / close)',    'group' => 'Procurement'],
    'manage_currencies'        => ['label' => 'Manage currencies and exchange rates',          'group' => 'Procurement'],
    'view_work_orders'         => ['label' => 'View Work Orders',           'group' => 'Maintenance'],
    'manage_work_orders'       => ['label' => 'Manage Work Orders',         'group' => 'Maintenance'],
    /* OP-97 C (David 2026-11-04): closing or reassigning an order someone else holds */
    'supervise_work_orders'    => ['label' => 'Supervise Work Orders',      'group' => 'Maintenance'],
    /* OP-67 (David 2026-10-22): PM schedules, checklists and the PM setup steps - apart from editing machines */
    'manage_pm'                => ['label' => 'Manage PM schedules',        'group' => 'Maintenance'],
    'manage_users'             => ['label' => 'Manage Users (RBAC)',        'group' => 'Admin'],
    'manage_settings'          => ['label' => 'Admin Panel & System Settings', 'group' => 'Admin'],
    'manage_notifications'     => ['label' => 'Manage notifications (who hears what)', 'group' => 'Admin'],   /* OP-66 */
    'manage_api_keys'          => ['label' => 'Manage System API Keys',       'group' => 'Admin'],
    'reset_passwords'          => ['label' => 'Reset User Passwords',       'group' => 'Admin'],
    'delete_users'             => ['label' => 'Delete Users',               'group' => 'Admin'],
    'manage_pto'               => ['label' => 'Manage PTO Ledgers',         'group' => 'Admin'],
    'personal_session_timeout' => ['label' => 'Personal session lockout override', 'group' => 'Admin'],
    /* DR-01 (0068): changing a sensitive field in a batch - criticality, active/status, budget, role - on top of the page's permission */
    'batch_sensitive_fields'   => ['label' => 'Batch-change sensitive fields (criticality, status, budget, role)', 'group' => 'Admin'],
    /* DR-02 Boards (David 2026-10-28, migration 0087): open the boards one is on; create boards; manage every board.
       CMMS keys (no 'module'): the CMMS tab of Roles & Permissions, group Boards (perm.group.boards). */
    'boards.view'              => ['label' => 'Open Boards (the boards you are on)', 'group' => 'Boards'],
    'boards.create'            => ['label' => 'Create boards',              'group' => 'Boards'],
    'boards.admin'             => ['label' => 'Manage every board (members, lock, close, delete)', 'group' => 'Boards'],
    /* PPR and PPCL (2026-10-13, migration 0058). Accounts live in People & Competence; ppr.users.manage
       and ppcl.users.manage - "module master", which meant editing anybody's hours, exceptions, backups,
       flushes, API keys, webhooks AND user scopes - are split into the keys below. */
    'ppr.view'                 => ['label' => 'Open Production Reporting',  'group' => 'PPR',  'module' => 'ppr'],
    'ppr.execute'              => ['label' => 'Log production blocks',      'group' => 'PPR',  'module' => 'ppr'],
    'ppr.supervise'            => ['label' => 'Edit anyone\'s blocks and hours, manage exceptions', 'group' => 'PPR', 'module' => 'ppr'],
    /* David 2026-10-14: continuing another person's OPEN block (shift handover) is granted per account - off for
       every role by default; ppr.supervise covers it anyway */
    'ppr.blocks.others'        => ['label' => 'Log on and close other people\'s open blocks (shift handover)', 'group' => 'PPR', 'module' => 'ppr'],
    'ppr.reports'              => ['label' => 'Generate / view reports',    'group' => 'PPR',  'module' => 'ppr'],
    'ppr.config.view'          => ['label' => 'View config (lines, shifts)', 'group' => 'PPR', 'module' => 'ppr'],
    'ppr.config.edit'          => ['label' => 'Edit config',                'group' => 'PPR',  'module' => 'ppr'],
    'ppr.audit.view'           => ['label' => 'Event history',              'group' => 'PPR',  'module' => 'ppr'],
    'ppr.settings'             => ['label' => 'Module settings (public URL, limits)', 'group' => 'PPR', 'module' => 'ppr'],
    'ppr.planning'             => ['label' => 'Scheduling',                 'group' => 'PPR',  'module' => 'ppr'],
    'ppr.integrations'         => ['label' => 'API keys and webhooks',      'group' => 'PPR',  'module' => 'ppr', 'never_on_key' => true],
    'ppr.data'                 => ['label' => 'Backup, restore and delete data', 'group' => 'PPR', 'module' => 'ppr', 'never_on_key' => true],
    /* OP-86 (David 2026-10-17): each module has an admin panel; this key opens it. The tools on it keep their own keys. */
    'ppr.manage'               => ['label' => 'Open the PPR admin panel',   'group' => 'PPR',  'module' => 'ppr', 'never_on_key' => true],
    'ppcl.view'                => ['label' => 'Open Process Checklists',    'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.execute'             => ['label' => 'Execute process sheets',     'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.records.view'        => ['label' => 'View records',               'group' => 'PPCL', 'module' => 'ppcl'],
    /* OP-111: beside the right to see the record; a browser's own printing needs no key */
    'ppcl.records.print'       => ['label' => 'Save records as PDF and send them to printers', 'group' => 'PPCL', 'module' => 'ppcl', 'never_on_key' => true],
    /* David 2026-10-14: voiding a registered checklist (a quality record) is its own permission - Supervisor+ by
       default, granted or removed per account in People & Competence; it used to be every ppcl.execute account */
    'ppcl.records.void'        => ['label' => 'Void checklist records',     'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.coverage.view'       => ['label' => 'View coverage',              'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.config.view'         => ['label' => 'View configurator',          'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.config.edit'         => ['label' => 'Edit configurator',          'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.config.delete'       => ['label' => 'Delete config entities',     'group' => 'PPCL', 'module' => 'ppcl'],
    /* OP-99 M (David 2026-11-04): the module's settings page has its own permission, as Production Performance's has. A key opens no page. */
    'ppcl.settings'            => ['label' => 'Module settings (record retention)', 'group' => 'PPCL', 'module' => 'ppcl', 'never_on_key' => true],
    'ppcl.audit.view'          => ['label' => 'Event history',              'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.override.approve'    => ['label' => 'Approve OOS overrides',      'group' => 'PPCL', 'module' => 'ppcl'],
    'ppcl.integrations'        => ['label' => 'API keys and webhooks',      'group' => 'PPCL', 'module' => 'ppcl', 'never_on_key' => true],
    'ppcl.data'                => ['label' => 'Delete records and data',    'group' => 'PPCL', 'module' => 'ppcl', 'never_on_key' => true],
    'ppcl.manage'              => ['label' => 'Open the PPCL admin panel',  'group' => 'PPCL', 'module' => 'ppcl', 'never_on_key' => true],   /* OP-86 */
    /* People & Competence (PCM) - DTMS reworked, 2026-10-01. The four dtms.* keys were mapped by
       migration 0045: dtms.view / dtms.sign -> pcm.view, dtms.manage -> pcm.docs.author,
       dtms.admin -> pcm.docs.approve. Accounts keep manage_users / reset_passwords / delete_users /
       manage_pto - only their pages moved. */
    'pcm.view'                 => ['label' => 'Open People & Competence (own record, assigned training)', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.people.view'          => ['label' => 'See other people\'s profiles, skills and training', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.skills.assess'        => ['label' => 'Assess and validate skill levels',  'group' => 'PCM', 'module' => 'pcm'],
    'pcm.skills.manage'        => ['label' => 'Manage the skills catalog and enforcement', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.certs.approve'        => ['label' => 'Approve certifications and evidence', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.certs.manage'         => ['label' => 'Manage certification types',        'group' => 'PCM', 'module' => 'pcm'],
    'pcm.docs.author'          => ['label' => 'Write and assign training documents', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.docs.approve'         => ['label' => 'Approve, reject and void training documents', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.resp.manage'          => ['label' => 'Manage the responsibility matrix',  'group' => 'PCM', 'module' => 'pcm'],
    'pcm.gate.override'        => ['label' => 'Override a blocked competence check', 'group' => 'PCM', 'module' => 'pcm'],
    'pcm.manage'               => ['label' => 'People & Competence settings',      'group' => 'PCM', 'module' => 'pcm'],
];

/**
 * The keys an API key may never hold ('never_on_key' above): managing keys and webhooks, deleting a module's data,
 * and opening a module's admin panel (a key opens no page). The module API-key endpoints and the Integrations pages
 * read this; none keeps its own list (DR-04).
 * @return list<string>
 */
function wcc_perm_never_on_key(?string $module = null): array
{
    $out = [];
    foreach (PERMISSION_LABELS as $key => $meta) {
        /* every key tagged 'never_on_key' is a module key, so 'module' is always there */
        if (!empty($meta['never_on_key']) && ($module === null || $meta['module'] === $module)) { $out[] = $key; }
    }
    return $out;
}

/**
 * Who sees which Admin Panel tile (OP-99 A, David 2026-11-04: "open the Admin Panel to anyone holding one of its tiles'
 * permissions, showing only their tiles"): each tile of $ADMIN_TILES (_mgmt/admin_panel.php) with the permissions its own
 * page lets in. Inventory checks names only the manager, who may open it at any time; the three other check permissions
 * open it through the time lock (invc_can_open_page). _audit/verify_op99_access.php holds this against the panel and the pages.
 */
const WCC_ADMIN_TILE_PERMS = [
    'equipment_vault'  => ['manage_equipment'],
    'equipment_categories' => ['manage_equipment_categories'],
    'tooling_vault'    => ['manage_toolings'],
    'vendors'          => ['manage_vendors'],
    'departments'      => ['approve_purchase_orders'],
    'parts_vault'      => ['manage_inventory'],
    'inventory_audit'  => ['view_inventory'],
    'inventory_checks' => ['manage_inventory_checks'],
    'inventory_health' => ['manage_settings'],
    'purchase_orders'  => ['approve_purchase_orders', 'fulfill_purchase_orders'],
    'currencies'       => ['manage_currencies'],
    'notifications'    => ['manage_notifications'],
    'production_lines' => ['manage_production_lines'],
    'line_equip_audit' => ['manage_production_lines'],
    'pm_checklists'    => ['manage_pm'],
    'pm_plan'          => ['manage_pm'],   /* OP-105: a link; who only reads finds the plan on the PM calendar */
    'adhoc_wo'         => ['manage_settings'],
    'kpi_targets'      => ['manage_settings'],
    'quick_resolve'    => ['manage_settings'],
    'ticket_workflow'  => ['manage_settings'],
    'people_pickers'   => ['manage_settings'],
    'schedule_manager' => ['manage_settings'],
    'mfa_config'       => ['manage_settings'],
    'agent_access'     => ['manage_settings'],
    'app_settings'     => ['manage_settings'],
    'data_admin'       => ['manage_settings'],
];
/* View Inventory is held by most roles and its one tile, the stock history, is linked from the Inventory page: it shows to
   someone already in, and opens the panel for nobody - or every Technician and Supervisor would get an Administration menu. */
const WCC_ADMIN_TILES_NO_DOOR = ['inventory_audit'];

/**
 * The permissions that open the Admin Panel, for inc/landing.php and wcc_admin_panel_opens().
 * @return list<string>
 */
function wcc_admin_door_perms(): array
{
    $out = [];
    foreach (WCC_ADMIN_TILE_PERMS as $tile => $anyOf) {
        if (in_array($tile, WCC_ADMIN_TILES_NO_DOOR, true)) { continue; }
        foreach ($anyOf as $key) { $out[$key] = true; }
    }
    return array_keys($out);
}

const WCC_ACCESS_MODULES = [
    'cmms' => 'CMMS',
    'ppr'  => 'PPR',
    'ppcl' => 'PPCL',
    'pcm'  => 'PCM',
];

/**
 * Studio/DTMS defaults:
 * L1–L4 all operate (log / run sheets). L3+ supervise. L4 also admins config.
 * Plant Admin must be able to log in PPR — execute is not operator-only.
 */
function wcc_module_default_flags(int $level): array
{
    $level = max(1, min(4, $level));
    $op = true;
    $sup = $level >= 3;
    $adm = $level >= 4;
    return [
        'ppr.view' => true,
        'ppr.execute' => $op,
        'ppr.supervise' => $sup,
        'ppr.blocks.others' => $adm,    /* granted per account in People & Competence (David 2026-10-14); Admin holds every key */
        'ppr.reports' => true,
        'ppr.config.view' => $sup,
        'ppr.config.edit' => $adm,
        'ppr.audit.view' => $sup,
        'ppr.settings' => $adm,
        'ppr.planning' => $adm,
        'ppr.integrations' => $adm,
        'ppr.data' => $adm,
        'ppr.manage' => $adm,   /* OP-86: the PPR admin panel - Admin, like every module admin key */
        'ppcl.view' => true,
        'ppcl.execute' => $op,
        'ppcl.records.view' => true,
        'ppcl.records.print' => true,   /* OP-111: who may see a record may print it */
        'ppcl.coverage.view' => $sup,
        'ppcl.config.view' => $sup,
        'ppcl.config.edit' => $adm,
        'ppcl.config.delete' => $adm,
        'ppcl.settings' => $adm,
        'ppcl.audit.view' => $sup,
        'ppcl.override.approve' => $adm,
        'ppcl.records.void' => $sup,
        'ppcl.integrations' => $adm,
        'ppcl.data' => $adm,
        'ppcl.manage' => $adm,   /* OP-86 */
        /* PCM: everyone sees their own record and assigned training; supervisors assess, approve
           evidence, author documents and may override a block; admins own the catalogs and settings */
        'pcm.view' => true,
        'pcm.people.view' => $sup,
        'pcm.skills.assess' => $sup,
        'pcm.skills.manage' => $adm,
        'pcm.certs.approve' => $sup,
        'pcm.certs.manage' => $adm,
        'pcm.docs.author' => $sup,
        'pcm.docs.approve' => $adm,
        'pcm.resp.manage' => $adm,
        'pcm.gate.override' => $sup,
        'pcm.manage' => $adm,
        /* DR-02 Boards (David 2026-10-28): everyone opens the boards they are on, Supervisor and Admin create boards, Admin
           manages every board - by an explicit role list, never a rank (role_level is an identifier). This function serves
           levels 1-4; the built-in Storekeeper and Engineer get boards.view from migration 0087. */
        'boards.view' => true,
        'boards.create' => in_array($level, [3, 4], true),
        'boards.admin' => $level === 4,
    ];
}
