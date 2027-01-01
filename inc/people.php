<?php
/**
 * WCC - who belongs in a people picker.
 *
 * The app used to answer this four different ways, none of which asked the permission system:
 * `role_level >= 2` (227 of 428 users, 73 of whom cannot act on a work order), an unfiltered
 * list, and - on the two ticket pickers - `department LIKE 'technical%'`, which matched
 * NOBODY once the departments became Quality / Engineering / Facilities / Maintenance /
 * Production / Tooling / Logistics. That last one did not degrade gracefully: the picker
 * rendered one empty option, and register.php refuses to submit without a PIC, so ticket
 * registration was impossible in a browser while every HTTP-level test passed.
 *
 * So the rule here is the one the rest of the system already uses: resolve people through
 * `wcc_get_permissions()` - the same resolver RBAC and the notification fan-out use - and
 * name the PICKER, not the permission, on the wire. A client that could name its own
 * permission would be choosing its own audience.
 */

require_once __DIR__ . '/../rbac.php';

/**
 * Picker -> permission. Server-side on purpose: the client asks for an audience by name and
 * the server decides who that is.
 *
 * ticket.pic / ticket.escalation resolve to takeover_tickets because the person put in charge
 * of an intervention is exactly the person who can take it over. Since OP-66 the person picked
 * here is notified by name (inc/ticket_notify.php), not as one of every takeover_tickets holder.
 */
const WCC_PEOPLE_AUDIENCES = [
    'ticket.pic'        => 'takeover_tickets',
    'ticket.escalation' => 'takeover_tickets',
    'ticket.closeout'   => 'closeout_tickets',
    'wo.assignee'       => 'manage_work_orders',
    'boards.member'     => 'boards.view',   /* DR-02: who a board's owner may add (inc/boards.php also requires boards.view) */
];

/**
 * What each picker is, in the words of the person configuring it (E7, 2026-09-16). David:
 * "We make that search a configurable option, what to include, in the admin panel."
 */
const WCC_PEOPLE_AUDIENCE_LABELS = [
    'ticket.pic'        => ['people.audience.ticket_pic', 'people.audience.ticket_pic_help'],
    'ticket.escalation' => ['people.audience.ticket_escalation', 'people.audience.ticket_escalation_help'],
    'ticket.closeout'   => ['people.audience.ticket_closeout', 'people.audience.ticket_closeout_help'],
    'wo.assignee'       => ['people.audience.wo_assignee', 'people.audience.wo_assignee_help'],
    'boards.member'     => ['people.audience.boards_member', 'people.audience.boards_member_help'],
];

/** app_settings row holding the admin's overrides. Absent = the defaults above. */
const WCC_PEOPLE_SETTING_KEY = 'people_picker_config';

/**
 * The effective rule for every picker: defaults, overlaid with whatever admin has configured.
 *
 * Shape per audience: ['perms' => string[], 'include_roles' => int[], 'exclude_roles' => int[]]
 *
 *  - perms          ANY of these permissions puts a person in the list (any-of, not all-of:
 *                   "can take over a ticket OR can close one out" is a real audience).
 *  - include_roles  role levels always shown, whatever their permissions say. This is what
 *                   the old `role_level >= 2` lists were really expressing, and it stays
 *                   available - explicitly, per picker, instead of as a hidden rank test.
 *  - exclude_roles  role levels never shown. Checked LAST, so it beats both of the above.
 *
 * Unknown audiences, unknown permission keys and non-numeric levels are dropped here rather
 * than at the point of use: a saved configuration that no longer matches the permission
 * catalogue must degrade to the default, not to an empty picker.
 *
 * @return array<string,array{perms:string[],include_roles:int[],exclude_roles:int[]}>
 */
function wcc_people_picker_config(PDO $pdo): array
{
    $config = [];
    foreach (WCC_PEOPLE_AUDIENCES as $audience => $permission) {
        $config[$audience] = ['perms' => [$permission], 'include_roles' => [], 'exclude_roles' => []];
    }

    $raw = null;
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_PEOPLE_SETTING_KEY]);
        $raw = $st->fetchColumn();
    } catch (Throwable $e) {
        return $config;                      // no settings table yet (fresh install, migrations)
    }
    if (!is_string($raw) || $raw === '') {
        return $config;
    }
    $saved = json_decode($raw, true);
    if (!is_array($saved)) {
        return $config;
    }

    $validPerms = array_keys(PERMISSION_LABELS);
    foreach ($saved as $audience => $rule) {
        if (!isset($config[$audience]) || !is_array($rule)) { continue; }
        $perms = array_values(array_intersect(
            array_map('strval', (array)($rule['perms'] ?? [])),
            $validPerms
        ));
        $inc = array_values(array_unique(array_map('intval', array_filter((array)($rule['include_roles'] ?? []), 'is_numeric'))));
        $exc = array_values(array_unique(array_map('intval', array_filter((array)($rule['exclude_roles'] ?? []), 'is_numeric'))));
        /* A picker with no permissions AND no included roles can only ever be empty, which is
           the failure this whole file exists because of. Keep the default in that case. */
        if ($perms === [] && $inc === []) { continue; }
        $config[$audience] = ['perms' => $perms, 'include_roles' => $inc, 'exclude_roles' => $exc];
    }
    return $config;
}

/**
 * Store an admin's configuration. Returns the normalised set that was written, so the caller
 * can render exactly what will now be used rather than what was posted.
 *
 * @param array<string,array{perms?:array,include_roles?:array,exclude_roles?:array}> $posted
 * @return array<string,array{perms:string[],include_roles:int[],exclude_roles:int[]}>
 */
function wcc_people_save_picker_config(PDO $pdo, array $posted): array
{
    $validPerms = array_keys(PERMISSION_LABELS);
    $clean = [];
    foreach (WCC_PEOPLE_AUDIENCES as $audience => $_default) {
        $rule  = is_array($posted[$audience] ?? null) ? $posted[$audience] : [];
        $perms = array_values(array_intersect(array_map('strval', (array)($rule['perms'] ?? [])), $validPerms));
        $inc   = array_values(array_unique(array_map('intval', array_filter((array)($rule['include_roles'] ?? []), 'is_numeric'))));
        $exc   = array_values(array_unique(array_map('intval', array_filter((array)($rule['exclude_roles'] ?? []), 'is_numeric'))));
        if ($perms === [] && $inc === []) { continue; }   // never store an empty-by-construction picker
        $clean[$audience] = ['perms' => $perms, 'include_roles' => $inc, 'exclude_roles' => $exc];
    }

    $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value)
                   VALUES ('Maintenance', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
        ->execute([WCC_PEOPLE_SETTING_KEY, json_encode($clean, JSON_UNESCAPED_SLASHES)]);

    return wcc_people_picker_config($pdo);
}

/** Legacy `?role=` values kept working, so the companion app and older pages are not broken. */
const WCC_PEOPLE_LEGACY_ROLES = [
    'technical' => 'ticket.pic',
];

/**
 * Every ACTIVE user holding any of the given permissions, resolved through the real RBAC
 * pipeline (role default + per-user overrides), ordered for display.
 *
 * Deliberately does NOT filter on full_name: notification fan-out must reach a user whose
 * display name is blank. Callers that render a list apply that filter themselves.
 *
 * @param string[] $permissions
 * @return array<int,array{user_id:int,badge_number:string,full_name:string,role_level:int}>
 */
function wcc_users_with_permissions(PDO $pdo, array $permissions): array
{
    $permissions = array_values(array_filter(array_map('strval', $permissions), static fn($p) => $p !== ''));
    if ($permissions === []) {
        return [];
    }

    $rows = $pdo->query("SELECT user_id, badge_number, full_name, role_level, permissions_json
                           FROM users
                          WHERE status = 'active'
                          ORDER BY full_name ASC, user_id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $u) {
        $perms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
        foreach ($permissions as $permission) {
            if (!empty($perms[$permission])) {
                $out[] = [
                    'user_id'       => (int)$u['user_id'],
                    'badge_number'  => (string)($u['badge_number'] ?? ''),
                    'full_name'     => (string)($u['full_name'] ?? ''),
                    'role_level'    => (int)$u['role_level'],
                ];
                break;
            }
        }
    }
    return $out;
}

/**
 * The people for a named picker, ready to render: badge + name only, and never a nameless row.
 *
 * @return array<int,array{badge_number:string,full_name:string}>|null  null when the audience is unknown
 */
function wcc_people_for_audience(PDO $pdo, string $audience): ?array
{
    $rows = wcc_people_rows_for_audience($pdo, $audience);
    if ($rows === null) {
        return null;
    }
    $people = [];
    foreach ($rows as $u) {
        if (trim((string)$u['full_name']) === '') { continue; }   // unrenderable in a <select>
        $people[] = ['badge_number' => $u['badge_number'], 'full_name' => $u['full_name']];
    }
    return $people;
}

/**
 * Whether a name sent for a picker is one the picker offers (OP-69): a person in the audience by badge number or full
 * name, the way the ticket form submits it - case and outer spaces ignored. An empty name is not judged here (true).
 * An unknown audience answers true: nothing to judge against.
 */
function wcc_people_listed(PDO $pdo, string $audience, string $who): bool
{
    $who = mb_strtolower(trim($who));
    if ($who === '') { return true; }
    $rows = wcc_people_for_audience($pdo, $audience);
    if ($rows === null) { return true; }
    foreach ($rows as $r) {
        if ($who === mb_strtolower(trim((string)$r['badge_number'])) || $who === mb_strtolower(trim((string)$r['full_name']))) { return true; }
    }
    return false;
}

/**
 * The same audience, with the fields a server-rendered <select> needs (user_id, username).
 *
 * The three pick-lists that used `role_level >= 2` call this: work orders, and the two PM
 * schedule forms. That predicate was the rank fallacy in list form - it returned 227 of 428
 * users including every custom role above Admin - and it is now a configurable audience, so
 * an admin who wants a wider list says so in the Admin Panel instead of the app guessing.
 *
 * @return array<int,array{user_id:int,username:string,badge_number:string,full_name:string,role_level:int}>|null
 */
function wcc_people_rows_for_audience(PDO $pdo, string $audience): ?array
{
    $audience = trim($audience);
    if ($audience === '') {
        return null;
    }
    if (isset(WCC_PEOPLE_LEGACY_ROLES[$audience])) {
        $audience = WCC_PEOPLE_LEGACY_ROLES[$audience];
    }
    if (!isset(WCC_PEOPLE_AUDIENCES[$audience])) {
        return null;
    }

    $rule = wcc_people_picker_config($pdo)[$audience];
    $rows = $pdo->query("SELECT user_id, username, badge_number, full_name, role_level, permissions_json
                           FROM users
                          WHERE status = 'active'
                          ORDER BY full_name ASC, user_id ASC")->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    $rights = [];   /* same role and same exceptions, same rights: looked up once, not once per account (430 queries a list, 2026-12-25) */
    foreach ($rows as $u) {
        $level = (int)$u['role_level'];
        if (in_array($level, $rule['exclude_roles'], true)) { continue; }   // exclusion wins

        $included = in_array($level, $rule['include_roles'], true);
        if (!$included && $rule['perms'] !== []) {
            $perms = $rights[$level . '|' . ($u['permissions_json'] ?? '')] ??= wcc_get_permissions($level, $u['permissions_json'] ?? null);
            foreach ($rule['perms'] as $p) {
                if (!empty($perms[$p])) { $included = true; break; }
            }
        }
        if (!$included) { continue; }

        $out[] = [
            'user_id'      => (int)$u['user_id'],
            'username'     => (string)($u['username'] ?? ''),
            'badge_number' => (string)($u['badge_number'] ?? ''),
            'full_name'    => (string)($u['full_name'] ?? ''),
            'role_level'   => $level,
        ];
    }
    return $out;
}
