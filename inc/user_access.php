<?php
/**
 * A person's access - their role, their personal exceptions, the PPR projects they may log against - set in ONE place
 * (DR-07 A8, David 2026-10-22: "People page owns it"; REST "same rules as the page"; the agent role "refuse for people").
 *
 * Four doors used to write it, each with its own checks: the People page (role only, and its last-administrator check
 * read the OLD exceptions when the role changed), Roles & Permissions (exceptions and PPR scope, with no check that the
 * role exists), REST v1 PUT /users (role only) and the PPR users API (scope only). They all call these now; Roles &
 * Permissions edits role DEFINITIONS only.
 *
 *   wcc_access_role_error($role)                          why a person may not hold this role, or null
 *   wcc_user_save_access($pdo, $uid, $role, $overrides)   role + exceptions, checked on what the row WOULD be
 *   wcc_user_reset_access($pdo, $uid)                     back to the role's defaults
 *   wcc_user_set_ppr_scope($pdo, $uid, $mode, $ids)       all / none / chosen PPR projects
 *   wcc_access_error_text($result)                        the words for a refusal
 * Each refuses by returning ['ok' => false, 'error' => code] and writes nothing; each success is audited
 * (access.user_override) and refreshes the editor's own session when they edit themselves.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/../rbac.php';

/** The System Agent role (_pcm/agent_access.php): headless accounts only, never a person. */
const WCC_AGENT_ROLE = 99;

/** A save refused for a reason the person must read. Nothing is written. (Kept for callers that throw it.) */
if (!class_exists('WccAccessRefused')) {
    final class WccAccessRefused extends RuntimeException {}
}

function wcc_access_refresh_session_if_self(int $userId, int $roleLevel, ?string $permsJson): void
{
    if ((int)($_SESSION['user_id'] ?? 0) !== $userId) {
        return;
    }
    $_SESSION['role_level'] = $roleLevel;
    $_SESSION['permissions'] = wcc_get_permissions($roleLevel, $permsJson);
}

/** @return array<string, array<string,string>> group => key => what a person reads */
function wcc_access_grouped_labels(): array
{
    $grouped = [];
    foreach (PERMISSION_LABELS as $key => $meta) {
        $grouped[$meta['group']][$key] = wcc_perm_label($key);
    }
    return $grouped;
}

/**
 * OP-99 F (David 2026-11-04): what a submitted workshop becomes - the People page's create and save and REST v1 ask this.
 * Empty = no workshop; otherwise a workshop that exists. users.workshop_id is no foreign key, so nothing else checks. The
 * value the account holds stays allowed: a profile save must not fail on an old row whose workshop has gone.
 *
 * @return array{ok:bool, workshop:?int}
 */
function wcc_user_workshop_check(PDO $pdo, mixed $value, ?int $current = null): array
{
    if (is_string($value)) { $value = trim($value); }
    if ($value === null || $value === '') {
        return ['ok' => true, 'workshop' => null];
    }
    $id = (is_int($value) || (is_string($value) && ctype_digit($value))) ? (int)$value : 0;
    if ($id > 0 && $id !== $current) {
        $st = $pdo->prepare('SELECT 1 FROM workshops WHERE workshop_id = ?');
        $st->execute([$id]);
        if (!$st->fetchColumn()) { $id = 0; }
    }
    return $id > 0 ? ['ok' => true, 'workshop' => $id] : ['ok' => false, 'workshop' => null];
}

/** Why a PERSON may not hold $role: 'agent_role' (agents are made on Agent access), 'unknown_role', or null. */
function wcc_access_role_error(int $role): ?string
{
    if ($role === WCC_AGENT_ROLE) {
        return 'agent_role';
    }
    return array_key_exists($role, get_all_roles()) ? null : 'unknown_role';
}

/**
 * The roles a person may be given, for a picker: every role but the System Agent's. $current is added when it is that
 * role, so an agent's own row still shows what it is (a picker missing the current value posts another one).
 * @return array<int,string>
 */
function wcc_access_person_roles(?int $current = null): array
{
    $roles = get_all_roles();
    if ($current !== WCC_AGENT_ROLE) {
        unset($roles[WCC_AGENT_ROLE]);
    }
    return $roles;
}

/** The ticks of an exceptions grid (perm[key] present = on) as key => bool for every known permission. @return array<string,bool> */
function wcc_access_posted_overrides($posted): array
{
    $posted = is_array($posted) ? $posted : [];
    $out = [];
    foreach (array_keys(PERMISSION_LABELS) as $k) {
        $out[$k] = isset($posted[$k]);
    }
    return $out;
}

/** @return array{user_id:int, role_level:int, permissions_json:?string, username:string}|null  locked when $lock */
function wcc_access_row(PDO $pdo, int $uid, bool $lock = true): ?array
{
    $st = $pdo->prepare('SELECT user_id, role_level, permissions_json, username FROM users WHERE user_id = ?' . ($lock && $pdo->inTransaction() ? ' FOR UPDATE' : ''));
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Write one person's access after the last-administrator question, asked about what the row WOULD be. Shared tail of
 * the three writers below. @return array{ok:bool, error:string, message:string, changed:bool}
 */
function wcc_access_write(PDO $pdo, array $before, int $role, ?string $json, string $note): array
{
    $uid = (int)$before['user_id'];
    $oldJson = ($before['permissions_json'] ?? '') !== '' ? (string)$before['permissions_json'] : null;
    if ((int)$before['role_level'] === $role && $oldJson === $json) {
        return ['ok' => true, 'error' => '', 'message' => '', 'changed' => false];
    }
    $wasAdmin = !empty(wcc_get_permissions((int)$before['role_level'], $oldJson)['manage_users']);
    $isAdmin = !empty(wcc_get_permissions($role, $json)['manage_users']);
    $lockout = ($wasAdmin && !$isAdmin) ? wcc_admin_lockout_reason($pdo, [$uid]) : null;
    if ($lockout !== null) {
        return ['ok' => false, 'error' => 'lockout', 'message' => $lockout, 'changed' => false];
    }
    $pdo->prepare('UPDATE users SET role_level = ?, permissions_json = ? WHERE user_id = ?')->execute([$role, $json, $uid]);
    wcc_audit_log('access.user_override', 'user', (string)$uid,
        ['role_level' => (int)$before['role_level'], 'permissions_json' => $oldJson],
        ['role_level' => $role, 'permissions_json' => $json], $note);
    wcc_access_refresh_session_if_self($uid, $role, $json);
    return ['ok' => true, 'error' => '', 'message' => '', 'changed' => true];
}

/**
 * Set a person's role and personal exceptions. $overrides holds the permissions the person should have ON or OFF
 * (key => bool, unknown keys ignored); a key equal to the role's default is no exception and is dropped. null keeps the
 * current exceptions - unless the role changes: a new role applies cleanly, its exceptions cleared (the PPR scope kept).
 * Exceptions sent WITH a role change are applied to the new role.
 * @param array<string,bool>|null $overrides
 * @return array{ok:bool, error:string, message:string, changed:bool}
 */
function wcc_user_save_access(PDO $pdo, int $uid, int $role, ?array $overrides, string $how = ''): array
{
    $roleErr = wcc_access_role_error($role);
    if ($roleErr !== null) {
        return ['ok' => false, 'error' => $roleErr, 'message' => '', 'changed' => false];
    }
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $before = wcc_access_row($pdo, $uid);
        if ($before === null || (int)$before['role_level'] === WCC_AGENT_ROLE) {
            /* an agent account is not a person: Agent access manages it */
            if ($own) { $pdo->rollBack(); }
            return ['ok' => false, 'error' => $before === null ? 'gone' : 'agent_account', 'message' => '', 'changed' => false];
        }
        $blob = wcc_access_decode_json($before['permissions_json'] ?? null);
        $reserved = wcc_access_reserved_slice($blob);
        if ($overrides === null) {
            $exceptions = (int)$before['role_level'] === $role ? array_diff_key($blob, $reserved) : [];
        } else {
            $defaults = get_role_permissions($role);
            $exceptions = [];
            foreach ($overrides as $k => $on) {
                if (isset(PERMISSION_LABELS[$k]) && (bool)$on !== !empty($defaults[$k])) {
                    $exceptions[$k] = (bool)$on;
                }
            }
        }
        $json = wcc_access_encode_user_json($exceptions, $reserved);
        $roleChanged = (int)$before['role_level'] !== $role;
        $r = wcc_access_write($pdo, $before, $role, $json,
            trim(($roleChanged ? ($overrides === null ? 'Role changed; exceptions cleared' : 'Role changed; exceptions set') : 'Access exceptions saved') . $how));
        if ($own) { $r['ok'] ? $pdo->commit() : $pdo->rollBack(); }
        return $r;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/** Back to the role's defaults: every exception goes, the PPR scope stays. @return array{ok:bool, error:string, message:string, changed:bool} */
function wcc_user_reset_access(PDO $pdo, int $uid, string $how = ''): array
{
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $before = wcc_access_row($pdo, $uid);
        if ($before === null || (int)$before['role_level'] === WCC_AGENT_ROLE) {
            if ($own) { $pdo->rollBack(); }
            return ['ok' => false, 'error' => $before === null ? 'gone' : 'agent_account', 'message' => '', 'changed' => false];
        }
        $json = wcc_access_encode_user_json([], wcc_access_reserved_slice(wcc_access_decode_json($before['permissions_json'] ?? null)));
        $r = wcc_access_write($pdo, $before, (int)$before['role_level'], $json, trim('Reset to role defaults' . $how));
        if ($own) { $r['ok'] ? $pdo->commit() : $pdo->rollBack(); }
        return $r;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/**
 * Which PPR projects a person may log against - the reserved key ppr_project_ids: 'all' (the key absent), 'none' ([]),
 * or 'chosen' (those ids, each a ppr_projects row, at least one). Every permission exception stays as it is.
 * @param list<string|int> $ids
 * @return array{ok:bool, error:string, message:string, changed:bool}
 */
function wcc_user_set_ppr_scope(PDO $pdo, int $uid, string $mode, array $ids = [], string $how = ''): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'message' => '', 'changed' => false];
    if (!in_array($mode, ['all', 'none', 'chosen'], true)) { return $fail('scope_pick'); }
    $chosen = [];
    if ($mode === 'chosen') {
        $known = array_map('strval', $pdo->query('SELECT id FROM ppr_projects')->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $pid) {
            $pid = trim((string)$pid);
            if (!in_array($pid, $known, true)) { return $fail('scope_unknown'); }
            $chosen[$pid] = true;
        }
        if ($chosen === []) { return $fail('scope_pick'); }
    }
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $before = wcc_access_row($pdo, $uid);
        if ($before === null || (int)$before['role_level'] === WCC_AGENT_ROLE) {
            if ($own) { $pdo->rollBack(); }
            return $fail($before === null ? 'gone' : 'agent_account');
        }
        $blob = wcc_access_decode_json($before['permissions_json'] ?? null);
        if ($mode === 'all') {
            unset($blob['ppr_project_ids']);
        } else {
            $blob['ppr_project_ids'] = array_keys($chosen);
        }
        $json = $blob === [] ? null : json_encode($blob, JSON_UNESCAPED_UNICODE);
        $r = wcc_access_write($pdo, $before, (int)$before['role_level'], $json, trim('PPR project scope saved' . $how));
        if ($own) { $r['ok'] ? $pdo->commit() : $pdo->rollBack(); }
        return $r;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/** The words for a refusal of this file - each key written out, so the translation check sees every one. */
function wcc_access_error_text(array $r): string
{
    return match ((string)($r['error'] ?? '')) {
        'lockout'       => (string)($r['message'] ?? ''),
        'agent_role'    => __('access.err.agent_role'),
        'agent_account' => __('access.err.agent_account'),
        'unknown_role'  => __('access.err.unknown_role'),
        'scope_pick'    => __('mgmt.setup_access.ppr_scope_err_pick'),
        'scope_unknown' => __('mgmt.setup_access.ppr_scope_err_unknown'),
        default         => __('access.err.gone'),
    };
}
