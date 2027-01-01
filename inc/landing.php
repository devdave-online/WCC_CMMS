<?php
/**
 * Where a person lands when no page was asked for (OP-68, David 2026-10-21: "land each role on its first useful page").
 *
 * Every sign-in used to land on the Tickets page, so a Storekeeper or a custom role met a page of things they may not
 * do. The landing page is now chosen by PERMISSION, never by role level (an identifier, not a rank), so a personal
 * exception and a role created later land right too:
 *
 *   ticket work (create / view tickets, history)      the Tickets page          Operator, Technician, Supervisor, Admin, Engineer
 *   work orders                                       Work orders
 *   stock                                             Inventory                 Storekeeper
 *   requisitions, then purchase orders                Purchasing
 *   machines, toolings, production lines              the asset registers
 *   vendors, statistics                               Vendors, Statistics
 *   administration, user management                   Admin Panel, Users
 *   Production Performance, Process Parameters, People & Competence
 *   nothing at all                                    My profile                Custom Role, System Agent as seeded
 *
 * Each page named is gated by exactly the permission that sends someone there. A page the sign-in NAMED (?next=, the
 * page remembered at a session timeout) still wins (OP-58); this is only for "nothing asked for".
 */

require_once __DIR__ . '/pcm_permissions.php';   /* wcc_admin_door_perms() */

/**
 * @param array<string,mixed>|null $perms  resolved permissions (wcc_get_permissions); the session's when null
 * @param bool $cmmsOnly  the module dial's CMMS entry: a CMMS page, or the Tickets page when the person has none
 */
function wcc_landing_page(?array $perms = null, bool $cmmsOnly = false): string
{
    $perms ??= (isset($_SESSION) && is_array($_SESSION['permissions'] ?? null)) ? $_SESSION['permissions'] : [];
    $has = static function (array $keys) use ($perms): bool {
        foreach ($keys as $k) { if (!empty($perms[$k])) { return true; } }
        return false;
    };
    foreach ([
        ['/hub.php',                     ['create_tickets', 'view_tickets', 'view_history']],
        ['/_maint/work_orders.php',      ['view_work_orders']],
        ['/_logi/inventory.php',         ['view_inventory']],
        ['/_logi/purchase_requests.php', ['view_purchase_requests']],
        ['/_logi/purchase_orders.php',   ['approve_purchase_orders', 'fulfill_purchase_orders']],
        ['/_eam/equipment.php',          ['view_equipment']],
        ['/_eam/toolings.php',           ['view_toolings']],
        ['/_prod/setup_vault_lines.php', ['view_production_lines']],
        ['/_logi/vendors.php',           ['view_vendors']],
        ['/_rpt/statistics.php',         ['view_statistics']],
        ['/_mgmt/admin_panel.php',       wcc_admin_door_perms()],   /* OP-99 A */
        ['/_mgmt/users_list.php',        ['manage_users']],
        ['/_boards/index.php',           ['boards.view']],   /* DR-02 */
    ] as [$page, $keys]) {
        if ($has($keys)) { return $page; }
    }
    if ($cmmsOnly) {
        return '/hub.php';
    }
    foreach ([['/_ppr/index.php', 'ppr.view'], ['/_ppcl/index.php', 'ppcl.view'], ['/_pcm/index.php', 'pcm.view']] as [$page, $key]) {
        if ($has([$key])) { return $page; }
    }
    return '/my_profile.php';
}
