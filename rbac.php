<?php

require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/inc/i18n.php';  /* permission names, the denied page and the lockout reasons are translated */
require_once __DIR__ . '/inc/pcm_permissions.php';   /* DR-04: every permission key, label and default - People & Competence's list */
// ============================================================
// rbac.php — WCC Role-Based Access Control Engine
// ============================================================
// Usage:
//   require_once 'rbac.php';     (after session_start / auth.php)
//   can('view_statistics')       → bool
//   require_perm('manage_users') → exits with denied block if false
// ============================================================

// ------------------------------------------------------------
// ROLE NAMES (centralized - used across nav, profiles, user lists)
// These are the base names; actual names can come from role_definitions table.
// ------------------------------------------------------------
const ROLE_NAMES = [
    1 => 'Operator',
    2 => 'Technician',
    3 => 'Supervisor',
    4 => 'Admin'
];

// ------------------------------------------------------------
// get_role_permissions()
// Loads role defaults from DB (role_definitions table) if present.
// Falls back to the hardcoded ROLE_PERMISSIONS const for levels 1-4 (for safety).
// New custom levels (5+) will return whatever is stored or empty array.
// This powers the "presets" and "Reset Perms to Role".
// ------------------------------------------------------------
function get_role_permissions(int $role_level): array {
    $level = max(1, $role_level);

    // Try database first (the editable source of truth)
    try {
        if (function_exists('get_wcc_db_connection')) {
            $pdo = get_wcc_db_connection();
        } else {
            require_once __DIR__ . '/inc/db.php';
            $pdo = get_wcc_db_connection();
        }

        $stmt = $pdo->prepare("SELECT permissions_json FROM role_definitions WHERE role_level = ?");
        $stmt->execute([$level]);
        if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $decoded = json_decode((string)$row['permissions_json'], true);
            if (is_array($decoded)) {
                return wcc_backfill_module_perms(
                    wcc_backfill_session_timeout_perm(
                        wcc_backfill_pto_perm(wcc_backfill_line_perms(wcc_backfill_tooling_perms($decoded)), $level),
                        $level
                    ),
                    $level
                );
            }
        }
    } catch (Exception $e) {
        // table may not exist or DB down — fall through
    }

    /* Hardcoded fallback, classic levels 1-4 only. Reaching this means the
       role_definitions row was missing, undecodable, or unreachable - a data problem,
       not a normal path - so say so. It used to happen silently, which is how the
       constant was able to drift more permissive than the rows without anyone
       noticing a Supervisor occasionally getting nine extra permissions.
       The same five backfills as the database branch above are applied here, so a
       future backfill cannot land on one path and not the other. */
    if ($level <= 4 && isset(ROLE_PERMISSIONS[$level])) {
        error_log("[WCC RBAC] role_definitions unusable for level {$level}; using the hardcoded fallback");
        return wcc_backfill_module_perms(
            wcc_backfill_session_timeout_perm(
                wcc_backfill_pto_perm(
                    wcc_backfill_line_perms(wcc_backfill_tooling_perms(ROLE_PERMISSIONS[$level])),
                    $level
                ),
                $level
            ),
            $level
        );
    }

    return wcc_backfill_module_perms(wcc_backfill_session_timeout_perm([], $level), $level);
}

/**
 * Older role_definitions / user overrides lack tooling keys. Until an admin
 * re-saves presets, inherit from equipment so nobody silently loses access.
 * Once view_toolings / manage_toolings appear in the JSON (even as false),
 * those explicit values win — so checkboxes can flush access independently.
 */
function wcc_backfill_tooling_perms(array $perms): array
{
    if (!array_key_exists('view_toolings', $perms) && array_key_exists('view_equipment', $perms)) {
        $perms['view_toolings'] = !empty($perms['view_equipment']);
    }
    if (!array_key_exists('manage_toolings', $perms) && array_key_exists('manage_equipment', $perms)) {
        $perms['manage_toolings'] = !empty($perms['manage_equipment']);
    }
    /* OP-67 (David 2026-10-22): PM has its own permission. A role that never had the key keeps what manage_equipment
       gave it before (custom roles keep what they have); an explicit manage_pm, true or false, wins. */
    if (!array_key_exists('manage_pm', $perms) && array_key_exists('manage_equipment', $perms)) {
        $perms['manage_pm'] = !empty($perms['manage_equipment']);
    }
    /* OP-97 C (David 2026-11-04): closing or reassigning someone else's work order has its own permission. A custom role
       or a person that never had the key gets it when they hold both work orders and ticket sign-off; an explicit
       supervise_work_orders, true or false, wins. Built-in roles: migration 0089. */
    if (!array_key_exists('supervise_work_orders', $perms) && !empty($perms['manage_work_orders']) && !empty($perms['closeout_tickets'])) {
        $perms['supervise_work_orders'] = true;
    }
    /* OP-64 (David 2026-10-22): putting a ticket on hold has its own permission. A role that never had the key keeps
       what takeover_tickets gave it before; an explicit hold_tickets, true or false, wins. */
    if (!array_key_exists('hold_tickets', $perms) && array_key_exists('takeover_tickets', $perms)) {
        $perms['hold_tickets'] = !empty($perms['takeover_tickets']);
    }
    /* OP-66 (David 2026-10-22): who hears which notification is its own permission. A role that never had the key keeps
       what manage_settings gave it (the Admin Panel held it before); an explicit manage_notifications wins. */
    if (!array_key_exists('manage_notifications', $perms) && array_key_exists('manage_settings', $perms)) {
        $perms['manage_notifications'] = !empty($perms['manage_settings']);
    }
    /* OP-99 M (David 2026-11-04): Process Parameters' Module settings has its own permission, and whoever holds Edit
       configurator keeps the page. A role or a person that never had the key follows ppcl.config.edit; an explicit
       ppcl.settings, true or false, wins. */
    if (!array_key_exists('ppcl.settings', $perms) && array_key_exists('ppcl.config.edit', $perms)) {
        $perms['ppcl.settings'] = !empty($perms['ppcl.config.edit']);
    }
    return $perms;
}

/** If manage_pto was never stored, use the hardcoded role default (Admin true). */
function wcc_backfill_pto_perm(array $perms, int $role_level): array
{
    if (!array_key_exists('manage_pto', $perms)) {
        $perms['manage_pto'] = !empty(ROLE_PERMISSIONS[$role_level]['manage_pto']);
    }
    return $perms;
}

/** If personal_session_timeout was never stored, use the hardcoded role default (Admin true). */
function wcc_backfill_session_timeout_perm(array $perms, int $role_level): array
{
    if (!array_key_exists('personal_session_timeout', $perms)) {
        $perms['personal_session_timeout'] = !empty(ROLE_PERMISSIONS[$role_level]['personal_session_timeout']);
    }
    return $perms;
}

function wcc_global_lockout_minutes(PDO $pdo): int
{
    try {
        $v = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'session_lockout_time'")->fetchColumn();
        if ($v !== false && $v !== null && $v !== '') {
            return max(1, min(1440, (int)$v));
        }
    } catch (Exception $e) { /* missing table */ }
    return 15;
}

function wcc_can_personal_session_timeout(?array $permissions = null): bool
{
    $p = $permissions ?? ($_SESSION['permissions'] ?? null);
    return is_array($p) && !empty($p['personal_session_timeout']);
}

/** Minutes until the browser lockout fires: personal override only if RBAC allows it. */
function wcc_resolve_session_minutes(PDO $pdo, $personalMins, ?array $permissions = null): int
{
    $global = wcc_global_lockout_minutes($pdo);
    if (!wcc_can_personal_session_timeout($permissions)) {
        return $global;
    }
    if ($personalMins === null || $personalMins === '') {
        return $global;
    }
    $n = (int)$personalMins;
    if ($n < 1) {
        return $global;
    }
    return max(1, min(1440, $n));
}

function wcc_session_expiry_js(int $minutes): string
{
    $minutes = max(1, min(1440, $minutes));
    $expiry = (time() + $minutes * 60) * 1000;
    return 'try{localStorage.setItem("sessionDurationMins","' . $minutes . '");localStorage.setItem("sessionExpiry","' . $expiry . '");}catch(e){}';
}

/**
 * Older role_definitions / user overrides lack production-line keys.
 * Inherit view from view_equipment and manage from manage_equipment until
 * an admin saves the new keys (even as false).
 */
function wcc_backfill_line_perms(array $perms): array
{
    if (!array_key_exists('view_production_lines', $perms) && array_key_exists('view_equipment', $perms)) {
        $perms['view_production_lines'] = !empty($perms['view_equipment']);
    }
    if (!array_key_exists('manage_production_lines', $perms) && array_key_exists('manage_equipment', $perms)) {
        $perms['manage_production_lines'] = !empty($perms['manage_equipment']);
    }
    return $perms;
}

// Get all defined roles from DB (or fallback for 1-4)
function get_all_roles(): array {
    $roles = [];
    try {
        if (function_exists('get_wcc_db_connection')) {
            $pdo = get_wcc_db_connection();
        } else {
            require_once __DIR__ . '/inc/db.php';
            $pdo = get_wcc_db_connection();
        }

        $rows = $pdo->query("SELECT role_level, name FROM role_definitions ORDER BY role_level ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $lvl = (int)$row['role_level'];
            $roles[$lvl] = $row['name'] ?: (ROLE_NAMES[$lvl] ?? "Custom Level $lvl");
        }
    } catch (Exception $e) {
        /* Fails LOUDLY (2026-10-21). It used to swallow the error and return Admin alone: every role picker then
           offered only Admin, a select whose current role was not among the options posted Admin, and the save
           accepted it - fixing someone's e-mail promoted them to Admin. An unreadable role list stops the page. */
        error_log('[WCC rbac] the role list could not be read: ' . $e->getMessage());
        throw $e;
    }

    // An EMPTY role table (nothing to read, no error): Admin is still offered, so the system isn't locked out
    if (!isset($roles[4])) {
        $roles[4] = ROLE_NAMES[4] ?? 'Admin';
    }
    ksort($roles);
    return $roles;
}

// Get role name (prefers DB)
function get_role_name(int $role_level): string {
    $all = get_all_roles();
    return $all[$role_level] ?? (ROLE_NAMES[$role_level] ?? __('rbac.level_n', ['n' => $role_level]));
}

/* Declared ABOVE the functions below on purpose: PHPStan's directory scanner reads the __enum( call in
   wcc_perm_group() as an `enum` keyword and files every later top-level `const` as a class constant - so a
   whole-tree run reported WCC_ACCESS_MODULES "not found" (explicit-path runs parse fully and did not). */
/* ppr_role / ppcl_role (a per-user module role slug) are retired with migration 0058: module authority is
   permissions only. ppr_project_ids - which PPR projects a person may log against - stays. */
const WCC_ACCESS_RESERVED_KEYS = ['ppr_project_ids'];

/** What a person reads for a permission: lang perm.<key>, falling back to the label above. */
function wcc_perm_label(string $key): string
{
    $k = 'perm.' . str_replace('.', '_', $key);
    $s = __($k);
    return $s !== $k ? $s : (string)(PERMISSION_LABELS[$key]['label'] ?? $key);
}

/** What a person reads for a permission group ('Tickets', 'Assets' ...): lang perm.group.<group>. */
function wcc_perm_group(string $group): string
{
    return __enum('perm.group', $group);
}

function wcc_perm_module(string $key): string
{
    if (str_starts_with($key, 'ppr.')) return 'ppr';
    if (str_starts_with($key, 'ppcl.')) return 'ppcl';
    if (str_starts_with($key, 'pcm.')) return 'pcm';
    return 'cmms';
}

function wcc_access_decode_json(?string $json): array
{
    $d = json_decode((string)$json, true);
    return is_array($d) ? $d : [];
}

function wcc_access_reserved_slice(array $blob): array
{
    $out = [];
    foreach (WCC_ACCESS_RESERVED_KEYS as $k) {
        if (array_key_exists($k, $blob)) {
            $out[$k] = $blob[$k];
        }
    }
    return $out;
}

function wcc_access_encode_user_json(array $labelOverrides, array $reserved): ?string
{
    $blob = [];
    foreach ($labelOverrides as $k => $v) {
        if (isset(PERMISSION_LABELS[$k])) {
            $blob[$k] = (bool)$v;
        }
    }
    foreach ($reserved as $k => $v) {
        $blob[$k] = $v;
    }
    if ($blob === []) {
        return null;
    }
    return json_encode($blob, JSON_UNESCAPED_UNICODE);
}

function wcc_access_is_customized(?string $json, int $roleLevel): bool
{
    $blob = wcc_access_decode_json($json);
    $defaults = get_role_permissions($roleLevel);
    foreach (array_keys(PERMISSION_LABELS) as $k) {
        if (!array_key_exists($k, $blob)) {
            continue;
        }
        if ((bool)$blob[$k] !== (bool)($defaults[$k] ?? false)) {
            return true;
        }
    }
    return false;
}

function wcc_backfill_module_perms(array $perms, int $role_level): array
{
    if ($role_level > 4) {
        return $perms;
    }
    $defs = wcc_module_default_flags($role_level);
    foreach ($defs as $k => $v) {
        if (!array_key_exists($k, $perms)) {
            $perms[$k] = $v;
        }
    }
    return $perms;
}

// ------------------------------------------------------------
// wcc_get_permissions()
// Resolves the final permission set for a user.
//
// Build order (so incomplete role_definitions JSON never drops keys forever,
// and Custom Viewer with [] can still receive per-user grants):
//   1. Full registry skeleton (every PERMISSION_LABELS key → false)
//   2. Role defaults from DB (or ROLE_PERMISSIONS fallback for 1–4)
//   3. Per-user permissions_json overrides (only registry keys)
// ------------------------------------------------------------
function wcc_get_permissions(int $role_level, ?string $permissions_json): array {
    // 1. Full registry — guarantees every known key exists
    $resolved = [];
    foreach (array_keys(PERMISSION_LABELS) as $key) {
        $resolved[$key] = false;
    }

    // 2. Role defaults overlay (may be partial / empty for custom levels)
    $defaults = get_role_permissions($role_level);
    if (is_array($defaults)) {
        foreach ($defaults as $key => $value) {
            if (array_key_exists($key, $resolved)) {
                $resolved[$key] = (bool)$value;
            }
        }
    }

    // 3. Per-user overrides — keys must be in the registry (not only in role defaults)
    if (!empty($permissions_json)) {
        $overrides = json_decode($permissions_json, true);
        if (is_array($overrides)) {
            $overrides = wcc_backfill_tooling_perms($overrides);
            foreach ($overrides as $key => $value) {
                if (array_key_exists($key, $resolved)) {
                    $resolved[$key] = (bool)$value;
                }
            }
        }
    }

    return $resolved;
}

// ------------------------------------------------------------
// can()
// Returns true if the current session user has the permission.
// Falls back gracefully if permissions aren't in session yet.
// ------------------------------------------------------------
function can(string $permission): bool {
    if (!isset($_SESSION['permissions'])) {
        // Fallback: full registry merge from role only (no per-user JSON available here)
        $level = (int)($_SESSION['role_level'] ?? 1);
        $defaults = wcc_get_permissions($level, null);
        return (bool)($defaults[$permission] ?? false);
    }
    return (bool)($_SESSION['permissions'][$permission] ?? false);
}

/** OP-99 A: does this person hold a permission that opens the Admin Panel (time-locked inventory checks aside)? */
function wcc_admin_panel_opens(): bool
{
    foreach (wcc_admin_door_perms() as $key) {
        if (can($key)) { return true; }
    }
    return false;
}

/** OP-99 A: does this person hold a permission of this Admin Panel tile? An unknown tile is nobody's. */
function wcc_admin_tile_held(string $tile): bool
{
    foreach (WCC_ADMIN_TILE_PERMS[$tile] ?? [] as $key) {
        if (can($key)) { return true; }
    }
    return false;
}

// ------------------------------------------------------------
// require_perm()
// Hard gate — exits with a styled "Access Denied" block if
// the current user lacks the specified permission.
// Call AFTER nav.php is included if you want the sidebar shown,
// or BEFORE if you want a bare error page.
// ------------------------------------------------------------
function require_perm(string $permission, bool $show_nav = true): void {
    if (!can($permission)) {
        /* 403, not 200. A16 fixed this for the API endpoints; every PAGE-level refusal still
           answered 200 with an "Access Denied" body (found 2026-09-27, release check R11), so a
           monitor, a proxy cache or a scanner saw a successful page. The status has to be set
           before nav.php prints anything. */
        if (!headers_sent()) { http_response_code(403); }
        /* Most pages call this before printing their head, so the refusal had no doctype, no <title>, no lang and no
           viewport: quirks mode, read out untitled, and laid out at desktop width on a phone (OP-39). The shared head
           first, when nothing has been printed yet. */
        if (!defined('WCC_HEAD') && (ob_get_level() === 0 ? !headers_sent() : ob_get_length() === 0)) {
            $page_title = __('rbac.access_denied');
            require __DIR__ . '/inc/head.php';
        }
        if ($show_nav) {
            require_once __DIR__ . '/nav.php';
        }
        $label = htmlspecialchars(wcc_perm_label($permission), ENT_QUOTES, 'UTF-8');
        $title = __e('rbac.access_denied');
        $body  = __('rbac.denied_body', ['perm' => "<strong data-cn='{$GLOBALS['WCC_CN']}' data-css='color:#f87171;'>{$label}</strong>"]);
        $back  = __e('rbac.return_to_hub');
        echo "
        <div class='dashboard-container' data-cn='{$GLOBALS['WCC_CN']}' data-css='margin: 50px auto; max-width: 600px; text-align: center;'>
            <div data-cn='{$GLOBALS['WCC_CN']}' data-css='font-size: 3em; margin-bottom: 15px;'>🔒</div>
            <h2 data-cn='{$GLOBALS['WCC_CN']}' data-css='color:#ef4444; margin-bottom: 10px;'>{$title}</h2>
            <p data-cn='{$GLOBALS['WCC_CN']}' data-css='color:#94a3b8; margin-bottom: 20px;'>
                {$body}
            </p>
            <a href='/index.php?unlock=1' class='nav-btn'>← {$back}</a>
        </div>
        </body></html>";
        exit;
    }
}

/**
 * The accounts that can still administer this installation: active, and holding manage_users
 * through their role preset or their own override.
 *
 * Asked as a question about PERMISSION, not about a name or a level. `username = 'admin'` protects
 * an account that a site need never create (the setup wizard lets them choose), and `role_level = 4`
 * is an identifier, not a rank - see the note on role levels above.
 *
 * @return array<int,int> user_id list
 */
function wcc_admin_account_ids(PDO $pdo): array
{
    $ids = [];
    try {
        $rows = $pdo->query('SELECT user_id, role_level, permissions_json, status FROM users')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    foreach ($rows as $u) {
        $status = strtolower(trim((string)($u['status'] ?? 'active')));
        if ($status !== '' && $status !== 'active') { continue; }
        $perms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
        if (!empty($perms['manage_users'])) { $ids[] = (int)$u['user_id']; }
    }
    return $ids;
}

/**
 * Would removing (or disabling) these accounts leave nobody able to administer the installation?
 * Returns the reason to refuse, or null when it is safe.
 *
 * @param array<int,int> $removing
 */
function wcc_admin_lockout_reason(PDO $pdo, array $removing): ?string
{
    $admins = wcc_admin_account_ids($pdo);
    if ($admins === []) { return null; }                    /* already none: not this change's doing */
    $left = array_diff($admins, array_map('intval', $removing));
    if ($left !== []) { return null; }
    return count($admins) === 1
        ? __('rbac.lockout_last_admin')
        : __('rbac.lockout_all_admins');
}
