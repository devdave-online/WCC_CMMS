<?php
/**
 * Process Parameters (PPCL) - the module's domain logic: PDO, schema, identity and RBAC bridge, and every function the
 * API endpoints, the REST v1 gateway and the rebuilt pages under _ppcl/ share.
 *
 * Split out of api/ppcl/db.php on 2026-10-13 for the rebuild: that file sends JSON and CORS headers and answers
 * OPTIONS the moment it is included, so a page could not use a single function from it. It keeps exactly that
 * preamble and requires this file; nothing here has a side effect when it is included.
 */
/* $PPCL_DB_HOST / _NAME / _USER / _PASS were here. Since the F2 consolidation ppcl_pdo()
   delegates to inc/db.php, so all four were assigned and never read - which is worse than
   dead code, because ppcl_docs.php documented them as live configuration. A deployer who
   changed $PPCL_DB_USER would have believed they had changed the connection while the app
   kept using inc/db.php and its WCC_DB_* environment overrides. Removed 2026-09-10 with
   $PPCL_CONFIG_PASSWORD, for the same reason: a hardcoded credential that controls nothing
   is still a hardcoded credential. Connection settings live in inc/db.php only.
*/

/* $PPCL_CONFIG_PASSWORD was here: a shared configurator password, default '1', paired
   with an X-PPCL-Config-Token header. Nothing had read it since ppcl_require_config_auth()
   started delegating to ppcl_require_perm('ppcl.config.edit'), but it stayed in source
   and was still published as a working credential in ppcl_docs.php. Removed 2026-09-10
   together with the studio's client-side unlock. Config authority is RBAC only. */

/** Session lifetime (seconds) — 12 hours */
$PPCL_SESSION_TTL = 12 * 3600;

function ppcl_pdo(): PDO {
    static $conn = null;
    if ($conn instanceof PDO) return $conn;
    /* F2: see the matching note in api/ppr/db.php. Same defect, same fix - this
       connection also ran with ATTR_EMULATE_PREPARES=1. */
    require_once dirname(__DIR__) . '/inc/db.php';
    $conn = get_wcc_db_connection();
    return $conn;
}

function ppcl_json_input(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function ppcl_ok($data = [], int $code = 200): never {
    http_response_code($code);
    echo json_encode(array_merge(['status' => 'success'], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function ppcl_err(string $message, int $code = 400, array $extra = []): never {
    /* a 5xx that carries an exception's text is logged with a reference instead of sent (inc/module_errors.php) */
    require_once __DIR__ . '/module_errors.php';
    [$code, $message, $ref] = wcc_module_error_safe('ppcl', $message, $code);
    if ($ref !== null) { $extra['ref'] = $ref; }
    http_response_code($code);
    echo json_encode(array_merge(['status' => 'error', 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function ppcl_require_config_auth(): void {
    ppcl_require_perm('ppcl.config.edit');
}

/** Read request header; falls back to getallheaders() (Apache often omits Authorization from $_SERVER). */
function ppcl_request_header(string $name): string {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    $v = trim((string)($_SERVER[$serverKey] ?? ''));
    if ($v !== '') return $v;
    if (strcasecmp($name, 'Authorization') === 0) {
        $v = trim((string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if ($v !== '') return $v;
    }
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $val) {
                if (strcasecmp((string)$k, $name) === 0) return trim((string)$val);
            }
        }
    }
    return '';
}

function ppcl_session_token_from_request(): string {
    $h = ppcl_request_header('X-PPCL-Session');
    if ($h !== '') return $h;
    $auth = ppcl_request_header('Authorization');
    if (preg_match('/^Bearer\s+(\S+)/i', $auth, $m)) return trim((string)$m[1]);
    return '';
}

function ppcl_api_key_from_request(): string {
    $k = ppcl_request_header('X-API-Key');
    if ($k !== '') return $k;
    $auth = ppcl_request_header('Authorization');
    if (preg_match('/^ApiKey\s+(\S+)/i', $auth, $m)) return trim((string)$m[1]);
    return '';
}

function ppcl_user_from_api_key(): ?array {
    $key = ppcl_api_key_from_request();
    if ($key === '' || strlen($key) < 16) return null;
    try {
        $pdo = ppcl_pdo();
        ppcl_ensure_schema($pdo);
        $hash = hash('sha256', $key);
        $stmt = $pdo->prepare('SELECT * FROM module_api_keys WHERE module = \'ppcl\' AND key_hash = ? AND active = 1 LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) return null;
        $pdo->prepare('UPDATE module_api_keys SET last_used_at = ? WHERE module = \'ppcl\' AND id = ?')->execute([date('c'), $row['id']]);
        $perms = ppcl_jdec($row['permissions_json'] ?? null, null);
        /* a key with no list used to get EVERY permission (0058): the floor's three instead */
        if (!is_array($perms) || !$perms) $perms = ['ppcl.view', 'ppcl.execute', 'ppcl.records.view'];
        /* a key never holds the permissions the list marks 'never_on_key' (integrations, data, the admin panel;
           rebuild 2026-10-13: the Integrations page refuses them; the old api_keys.php stored whatever it was sent,
           so a stored list is filtered here too). Read from the one list, not copied (2026-10-20). */
        require_once __DIR__ . '/pcm_permissions.php';
        $perms = array_values(array_diff(array_map('strval', $perms), wcc_perm_never_on_key('ppcl')));
        return [
            'id' => $row['id'],
            'username' => 'api:' . preg_replace('/\s+/', '_', strtolower((string)($row['name'] ?? 'key'))),
            'displayName' => (string)($row['name'] ?? 'API Key'),
            'role' => 'integration',
            'active' => true,
            'permissions' => array_values(array_unique(array_map('strval', $perms))),
            'authType' => 'api_key',
            'apiKeyId' => $row['id'],
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * The PPCL permission keys: a VIEW of the one list in inc/pcm_permissions.php (DR-04, 2026-10-17), never a copy -
 * this used to be a hand-kept list, and it lacked ppcl.manage until a guard caught it.
 * @return list<string>
 */
function ppcl_all_permissions(): array {
    require_once __DIR__ . '/pcm_permissions.php';
    return array_keys(array_filter(PERMISSION_LABELS, static fn(array $m): bool => ($m['module'] ?? '') === 'ppcl'));
}

function ppcl_user_has_perm(?array $user, string $perm): bool {
    if (!$user || empty($user['active'])) return false;
    /* OB1.5.0 (A25): a resolved permission list is authoritative EVEN WHEN EMPTY. */
    if (array_key_exists('permissions', $user) && is_array($user['permissions'])) {
        return in_array($perm, $user['permissions'], true);
    }
    /* No resolved list, no authority. This used to expand the role SLUG through ppcl_s_roles -
       a second source that disagreed with CMMS for most users (G23, tables dropped 2026-09-16). */
    return false;
}

function ppcl_boot_session(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    $boot = dirname(__DIR__) . '/inc/session.php';
    if (is_file($boot)) {
        require_once $boot;
        return;
    }
    @session_start();
}

function ppcl_cmms_row_active(array $row): bool {
    $s = strtolower(trim((string)($row['status'] ?? 'active')));
    return $s === '' || $s === 'active';
}

function ppcl_cmms_role_slug(array $row): string {
    /* the per-user override ppcl_role was retired with migration 0058 */
    /* OB1.5.0 (A25): role_level is an identifier, not a rank - custom roles sit at
       5/6/7 above Admin's 4, so '>= 4' handed them the master slug. The slug is now
       a LABEL derived from the authority CMMS resolved, never a source of it. */
    $caps = ppcl_cmms_capability_list($row);
    /* The ladder follows the retired default packs (G23, 2026-09-16): it used to call everyone
       with ppcl.execute an "engineer" - 345 operators - and the approver picker believed it. */
    if (in_array('ppcl.integrations', $caps, true) || in_array('ppcl.data', $caps, true)) return 'master';
    if (in_array('ppcl.override.approve', $caps, true) || in_array('ppcl.config.edit', $caps, true)) return 'engineer';
    if (in_array('ppcl.config.view', $caps, true) || in_array('ppcl.audit.view', $caps, true)
        || in_array('ppcl.coverage.view', $caps, true)) return 'supervisor';
    if (in_array('ppcl.execute', $caps, true)) return 'operator';
    if (in_array('ppcl.view', $caps, true) || in_array('ppcl.records.view', $caps, true)) return 'viewer';
    return '';
}

function ppcl_cmms_capability_list(array $row): array {
    $rbac = dirname(__DIR__) . '/rbac.php';
    if (is_file($rbac)) {
        require_once $rbac;
    }
    if (!function_exists('wcc_get_permissions')) {
        return [];  /* OB1.5.0 (A25): no CMMS authority available -> grant nothing. */
    }
    $lvl = (int)($row['role_level'] ?? 1);
    $resolved = wcc_get_permissions($lvl, $row['permissions_json'] ?? null);
    $out = [];
    foreach ($resolved as $k => $v) {
        if ($v && is_string($k) && str_starts_with($k, 'ppcl.')) {
            $out[] = $k;
        }
    }
    /* OB1.5.0 (A25): the blanket 'level >= 4 or manage_users grants every PPCL surface'
       shortcut is removed. The resolved ppcl.* keys ARE the answer - role_definitions
       plus the per-user permissions_json override, and nothing else. */
    return $out;
}

function ppcl_user_from_cmms_row(array $row): array {
    $role = ppcl_cmms_role_slug($row);
    return [
        'id' => (string)$row['user_id'],
        'username' => $row['username'],
        'displayName' => (($row['full_name'] ?? '') !== '') ? $row['full_name'] : $row['username'],
        'role' => $role,
        'active' => ppcl_cmms_row_active($row),
        'permissions' => ppcl_cmms_capability_list($row),
        'authType' => 'cmms',
    ];
}

function ppcl_cmms_find_by_login(PDO $pdo, string $login): ?array {
    /* the exact username first: a badge equal to another person's username must not reach that account (P3-268) */
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? OR badge_number = ? ORDER BY (username = ?) DESC, user_id LIMIT 1');
    $stmt->execute([$login, $login, $login]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function ppcl_users_has_uuid(PDO $pdo): bool {
    static $has = null;
    if ($has === null) {
        try {
            $has = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'uuid'")->fetch();
        } catch (Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

function ppcl_cmms_find_by_id(PDO $pdo, $id): ?array {
    if (ppcl_users_has_uuid($pdo)) {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? OR uuid = ? LIMIT 1');
        $stmt->execute([$id, (string)$id]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$id]);
    }
    $row = $stmt->fetch();
    return $row ?: null;
}

function ppcl_cmms_verify_password(PDO $pdo, $id, string $password): bool {
    /* "confirm with your password" (flush, restore, password change): the throttled re-authentication
       every such check shares (inc/signin.php) - none of these had a limit until 2026-10-12 */
    require_once dirname(__DIR__) . '/inc/signin.php';
    return wcc_signin_reauth($pdo, (int)$id, $password);
}

function ppcl_list_cmms_users(PDO $pdo): array {
    $rows = $pdo->query('SELECT user_id, username, full_name, role_level, permissions_json, status, created_at, updated_at, last_login FROM users ORDER BY username')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $u = ppcl_user_from_cmms_row($r);
        $out[] = [
            'id' => $u['id'],
            'username' => $u['username'],
            'displayName' => $u['displayName'],
            'role' => $u['role'],
            'active' => $u['active'],
            'permissions' => $u['permissions'],   // what CMMS actually grants - the studio shows this
            'createdAt' => $r['created_at'] ?? null,
            'updatedAt' => $r['updated_at'] ?? null,
            'lastLoginAt' => $r['last_login'] ?? null,
        ];
    }
    return $out;
}

function ppcl_count_cmms_mapped_role(PDO $pdo, string $role, bool $activeOnly = false, $exceptId = null): int {
    $n = 0;
    $role = strtolower($role);
    foreach ($pdo->query('SELECT user_id, role_level, permissions_json, status FROM users') as $r) {
        if ($exceptId !== null && (string)$r['user_id'] === (string)$exceptId) continue;
        if ($activeOnly && !ppcl_cmms_row_active($r)) continue;
        if (ppcl_cmms_role_slug($r) === $role) $n++;
    }
    return $n;
}

function ppcl_cmms_merge_prefs(array $row, array $patch): string {
    $perms = json_decode((string)($row['permissions_json'] ?? ''), true);
    if (!is_array($perms)) $perms = [];
    foreach ($patch as $k => $v) {
        if ($v === null) unset($perms[$k]);
        else $perms[$k] = $v;
    }
    return json_encode($perms, JSON_UNESCAPED_UNICODE);
}

/**
 * Active users who hold a permission, resolved exactly as ppcl_user_has_perm() resolves it:
 * from CMMS RBAC. Until 2026-09-16 this expanded the role SLUG through ppcl_s_roles, and the
 * slug for anyone with ppcl.execute WAS "engineer" - so the approver picker offered 355 people
 * of whom 10 could approve (G23).
 */
function ppcl_count_active_users_with_perm(PDO $pdo, string $perm): int {
    return count(ppcl_users_with_perm($pdo, $perm));
}

/** Active users who hold a permission (safe public fields) - CMMS RBAC, see above. */
function ppcl_users_with_perm(PDO $pdo, string $perm): array {
    $out = [];
    try {
        $rows = $pdo->query('SELECT user_id, username, full_name, role_level, permissions_json, status FROM users ORDER BY username')->fetchAll();
        foreach ($rows as $r) {
            $u = ppcl_user_from_cmms_row($r);
            if (!ppcl_user_has_perm($u, $perm)) continue;
            $out[] = [
                'id' => $u['id'],
                'username' => $u['username'],
                'displayName' => $u['displayName'],
                'role' => $u['role'],
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

/** @return array|null current user row (sans password) */
function ppcl_current_user(): ?array {
    static $cached = false;
    static $user = null;
    if ($cached) return $user;
    $cached = true;
    /* OP-80 / X-12 (David 2026-10-21): a paired phone's token (X-WCC-Device, or Authorization: Bearer WCD-...) first.
       It authenticates this request only, as on every CMMS endpoint (inc/devices.php), and is labelled 'device', so no
       CSRF token is asked of it. Checked before the module key and the cookie. */
    require_once dirname(__DIR__) . '/inc/devices.php';
    if (wcc_device_token_from_request() !== '') {
        ppcl_boot_session();
        $pdo = ppcl_pdo();
        $dev = wcc_device_auth($pdo);
        if (!$dev['ok']) { [$devCode, $devMsg] = wcc_device_refusal($dev); ppcl_err($devMsg, $devCode); }
        $row = ppcl_cmms_find_by_id($pdo, $_SESSION['user_id'] ?? 0);
        if ($row === null) { ppcl_err('Authentication required.', 401); }
        $user = ppcl_user_from_cmms_row($row);
        $user['authType'] = 'device';
        return $user;
    }
    $apiUser = ppcl_user_from_api_key();
    if ($apiUser) {
        $user = $apiUser;
        return $user;
    }

    ppcl_boot_session();
    if (isset($_SESSION['user_id'])) {
        try {
            $pdo = ppcl_pdo();
            $row = ppcl_cmms_find_by_id($pdo, $_SESSION['user_id']);
            if ($row && ppcl_cmms_row_active($row)) {
                /* the per-request checks auth.php applies to pages (password change, picture passcode);
                   the cookie used to be enough here while every page asked for both - 2026-10-12 */
                require_once dirname(__DIR__) . '/inc/session_gate.php';
                $gate = wcc_session_gate('ppcl_api');
                if ($gate !== null) { ppcl_err($gate['message'], $gate['status'], ['redirect' => $gate['redirect']]); }
                $user = ppcl_user_from_cmms_row($row);
                $user['authType'] = 'cmms_session';
                return $user;
            }
        } catch (Throwable $e) {}
    }

    $token = ppcl_session_token_from_request();
    if ($token === '') {
        $user = null;
        return null;
    }
    try {
        $pdo = ppcl_pdo();
        ppcl_ensure_schema($pdo);
        $stmt = $pdo->prepare('SELECT token, user_id, expires_at FROM module_sessions WHERE module = \'ppcl\' AND token = ? LIMIT 1');
        $stmt->execute([$token]);
        $sess = $stmt->fetch();
        if (!$sess) return null;
        if (strtotime((string)$sess['expires_at']) < time()) {
            $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppcl\' AND token = ?')->execute([$token]);
            return null;
        }
        $row = ppcl_cmms_find_by_id($pdo, $sess['user_id']);
        if (!$row || !ppcl_cmms_row_active($row)) return null;
        $user = ppcl_user_from_cmms_row($row);
        $user['authType'] = 'session';
        return $user;
    } catch (Throwable $e) {
        return null;
    }
}


/**
 * A18: require a CSRF token for state-changing requests that were authenticated by the
 * CMMS session COOKIE. Header-borne credentials (session token, API key) are exempt -
 * a custom header cannot be set cross-origin without a preflight, so those cannot be
 * driven by a hostile page in the first place.
 */
function ppcl_require_csrf_if_cookie_auth(array $u): void {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') {
        return;   // safe methods change nothing
    }
    if (($u['authType'] ?? '') !== 'cmms_session') {
        return;   // token or API key: not cookie-borne, so not CSRF-reachable
    }
    require_once dirname(__DIR__) . '/inc/csrf.php';
    if (!function_exists('wcc_csrf_valid') || !function_exists('wcc_csrf_from_request')) {
        return;   // csrf library unavailable - do not lock the module out
    }
    if (!wcc_csrf_valid(wcc_csrf_from_request())) {
        ppcl_err('CSRF token missing or invalid. Reload the page and retry.', 403);
    }
}

function ppcl_require_login(): array {
    $u = ppcl_current_user();
    if (!$u) ppcl_err('Login required', 401);
    ppcl_require_csrf_if_cookie_auth($u);
    return $u;
}

function ppcl_require_perm(string $perm): array {
    $u = ppcl_require_login();
    if (!ppcl_user_has_perm($u, $perm)) {
        ppcl_err('Permission denied: ' . $perm, 403);
    }
    return $u;
}

/**
 * PPCL's events go into the one audit_log table, tagged module='ppcl' (E10, migration 0036).
 * created_at comes from the database unless the caller backdates it - see ppr_audit_log() for
 * why the two clocks had to become one.
 */
function ppcl_audit_log(PDO $pdo, array $entry): void {
    $id = $entry['id'] ?? ('aud_' . bin2hex(random_bytes(8)));
    $stmt = $pdo->prepare('INSERT INTO audit_log
        (module, event_id, created_at, actor_ref, username, display_name, action, entity_type, entity_id, entity_label, path_label, field_name, old_value, new_value, summary, meta_json)
        VALUES (?,?,COALESCE(?, CURRENT_TIMESTAMP),?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        'ppcl',
        $id,
        isset($entry['createdAt']) ? date('Y-m-d H:i:s', strtotime((string)$entry['createdAt'])) : null,
        $entry['userId'] ?? null,
        $entry['username'] ?? null,
        $entry['displayName'] ?? null,
        $entry['action'] ?? 'modify',
        (string)($entry['entityType'] ?? ''),
        (string)($entry['entityId'] ?? ''),
        $entry['entityLabel'] ?? null,
        $entry['pathLabel'] ?? null,
        $entry['fieldName'] ?? null,
        isset($entry['oldValue']) ? (is_string($entry['oldValue']) ? $entry['oldValue'] : ppcl_jenc($entry['oldValue'])) : null,
        isset($entry['newValue']) ? (is_string($entry['newValue']) ? $entry['newValue'] : ppcl_jenc($entry['newValue'])) : null,
        $entry['summary'] ?? '',
        isset($entry['meta']) ? ppcl_jenc($entry['meta']) : null,
    ]);
}

/**
 * Create PPCL tables if missing (idempotent).
 */
function ppcl_ensure_schema(PDO $pdo): void {
    /* PPCL's four settings are rows in app_settings now (E10, migration 0034): no table to
       create, and no seed row - the readers supply defaults for keys never written. */

    /* E10: one table per concern for both modules, keyed by `module`. Creating it here
       as well as in migration 0037 keeps ensure_schema() self-sufficient, which is how
       a fresh install without the migration runner still works. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS module_api_keys (
        module VARCHAR(8) NOT NULL,
        id VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL,
        key_prefix VARCHAR(16) NOT NULL DEFAULT '',
        key_hash VARCHAR(64) NOT NULL,
        permissions_json LONGTEXT NULL,
        project_ids_json LONGTEXT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at VARCHAR(40) NULL,
        last_used_at VARCHAR(40) NULL,
        created_by VARCHAR(64) NULL,
        PRIMARY KEY (module, id),
        KEY idx_mak_hash (key_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_buildings (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_projects (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            building_id VARCHAR(64) NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL,
            INDEX idx_ppcl_proj_bldg (building_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_product_families (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            project_id VARCHAR(64) NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL,
            INDEX idx_ppcl_fam_proj (project_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_products (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            product_family_id VARCHAR(64) NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL,
            INDEX idx_ppcl_prod_fam (product_family_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_processes (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            product_id VARCHAR(64) NOT NULL,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            parameters_json LONGTEXT NULL,
            parameter_sets_json LONGTEXT NULL,
            assigned_line_ids_json TEXT NULL,
            line_param_overrides_json LONGTEXT NULL,
            pinned TINYINT(1) NOT NULL DEFAULT 0,
            use_count INT UNSIGNED NOT NULL DEFAULT 0,
            last_used_at VARCHAR(40) NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            source_template_id VARCHAR(64) NULL,
            source_template_revision INT UNSIGNED NULL,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL,
            INDEX idx_ppcl_proc_prod (product_id),
            INDEX idx_ppcl_proc_tmpl (source_template_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Migrate older process tables (add columns if missing)
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM ppcl_s_processes LIKE 'source_template_id'")->fetch();
        if (!$cols) {
            $pdo->exec("ALTER TABLE ppcl_s_processes
                ADD COLUMN source_template_id VARCHAR(64) NULL AFTER revision,
                ADD COLUMN source_template_revision INT UNSIGNED NULL AFTER source_template_id");
        }
    } catch (Throwable $e) { /* ignore */ }
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM ppcl_s_processes LIKE 'parameter_sets_json'")->fetch();
        if (!$cols) {
            $pdo->exec("ALTER TABLE ppcl_s_processes
                ADD COLUMN parameter_sets_json LONGTEXT NULL AFTER parameters_json");
        }
    } catch (Throwable $e) { /* ignore */ }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_config_templates (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            category VARCHAR(120) NULL,
            parameters_json LONGTEXT NULL,
            parameter_sets_json LONGTEXT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM ppcl_s_config_templates LIKE 'parameter_sets_json'")->fetch();
        if (!$cols) {
            $pdo->exec("ALTER TABLE ppcl_s_config_templates
                ADD COLUMN parameter_sets_json LONGTEXT NULL AFTER parameters_json");
        }
    } catch (Throwable $e) { /* ignore */ }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_production_lines (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            code VARCHAR(64) NULL,
            building_id VARCHAR(64) NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at VARCHAR(40) NULL,
            updated_at VARCHAR(40) NULL,
            INDEX idx_ppcl_line_bldg (building_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_records (
            id VARCHAR(64) NOT NULL PRIMARY KEY,
            record_number VARCHAR(64) NOT NULL,
            payload_json LONGTEXT NOT NULL,
            /* 0062: the configuration and product of the record, computed by the database from the payload - the
               register, insight and structure queries filter on them instead of JSON over payloads with signatures */
            process_id VARCHAR(64) AS (IF(CHAR_LENGTH(JSON_VALUE(payload_json, '$.hierarchy.processId')) <= 64, JSON_VALUE(payload_json, '$.hierarchy.processId'), NULL)) STORED,
            product_id VARCHAR(64) AS (IF(CHAR_LENGTH(JSON_VALUE(payload_json, '$.hierarchy.productId')) <= 64, JSON_VALUE(payload_json, '$.hierarchy.productId'), NULL)) STORED,
            overall_status VARCHAR(16) NULL,
            production_line_id VARCHAR(64) NULL,
            production_line_name VARCHAR(255) NULL,
            batch_or_lot VARCHAR(255) NULL,
            filled_by VARCHAR(255) NULL,
            started_at VARCHAR(40) NULL,
            completed_at VARCHAR(40) NULL,
            created_at VARCHAR(40) NULL,
            voided TINYINT(1) NOT NULL DEFAULT 0,
            INDEX idx_ppcl_rec_completed (completed_at),
            INDEX idx_ppcl_rec_line (production_line_id),
            INDEX idx_ppcl_rec_status (overall_status),
            INDEX idx_ppcl_rec_process (process_id, completed_at),
            INDEX idx_ppcl_rec_product (product_id, completed_at),
            UNIQUE KEY uq_ppcl_rec_number (record_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_drafts (
            draft_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            process_id VARCHAR(64) NOT NULL,
            user_id INT NULL,
            user_key INT AS (IFNULL(user_id, 0)) STORED,
            payload_json LONGTEXT NOT NULL,
            updated_at VARCHAR(40) NULL,
            UNIQUE KEY uq_ppcl_drafts_process_user (process_id, user_key),
            KEY idx_ppcl_drafts_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4   /* the 0060 shape: personal drafts (user_id) + shared ones (NULL) */
    ");

    /* 0065 (OP-53, OP-55): later notes on a void record, and who started a shared draft - the migration's statements */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppcl_s_record_void_notes (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            record_id VARCHAR(64) NOT NULL,
            note VARCHAR(500) NOT NULL,
            added_by VARCHAR(64) NULL,
            added_by_username VARCHAR(120) NULL,
            added_by_name VARCHAR(120) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_ppcl_void_notes_record (record_id, id),
            CONSTRAINT fk_ppcl_void_notes_record FOREIGN KEY (record_id) REFERENCES ppcl_s_records (id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
    $pdo->exec("ALTER TABLE ppcl_s_drafts
        ADD COLUMN IF NOT EXISTS started_by VARCHAR(64) NULL AFTER user_key,
        ADD COLUMN IF NOT EXISTS started_by_name VARCHAR(120) NULL AFTER started_by");

    // Retired: ppcl_s_users is not identity. Drop if a backup/old build recreated it.
    try { $pdo->exec('DROP TABLE IF EXISTS ppcl_s_users'); } catch (Throwable $e) { /* ignore */ }

    /* ppcl_s_roles is gone (migration 0039): module authority is CMMS RBAC only. */

    /* E10: one table per concern for both modules, keyed by `module`. Creating it here
       as well as in migration 0037 keeps ensure_schema() self-sufficient, which is how
       a fresh install without the migration runner still works. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS module_sessions (
        module VARCHAR(8) NOT NULL,
        token VARCHAR(64) NOT NULL,
        user_id VARCHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (module, token),
        KEY idx_msess_user (module, user_id),
        KEY idx_msess_exp (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    /* PPCL's event trail lives in the shared audit_log table (E10, migration 0036). */

    /* E10: one table per concern for both modules, keyed by `module`. Creating it here
       as well as in migration 0037 keeps ensure_schema() self-sufficient, which is how
       a fresh install without the migration runner still works. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS module_webhooks (
        module VARCHAR(8) NOT NULL,
        id VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL,
        url TEXT NOT NULL,
        secret VARCHAR(128) NULL,
        events_json LONGTEXT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at VARCHAR(40) NULL,
        last_fired_at VARCHAR(40) NULL,
        last_status_code INT NULL,
        last_error TEXT NULL,
        created_by VARCHAR(64) NULL,
        PRIMARY KEY (module, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    /* E10: one table per concern for both modules, keyed by `module`. Creating it here
       as well as in migration 0037 keeps ensure_schema() self-sufficient, which is how
       a fresh install without the migration runner still works. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS module_webhook_deliveries (
        module VARCHAR(8) NOT NULL,
        id VARCHAR(64) NOT NULL,
        webhook_id VARCHAR(64) NOT NULL,
        event VARCHAR(80) NOT NULL,
        payload_json LONGTEXT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0,
        status_code INT NULL,
        response_snippet VARCHAR(500) NULL,
        created_at VARCHAR(40) NULL,
        PRIMARY KEY (module, id),
        KEY idx_mwd_hook (module, webhook_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    /* E10: one table per concern for both modules, keyed by `module`. Creating it here
       as well as in migration 0037 keeps ensure_schema() self-sufficient, which is how
       a fresh install without the migration runner still works. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS module_attachments (
        module VARCHAR(8) NOT NULL,
        id VARCHAR(64) NOT NULL,
        entity_type VARCHAR(64) NOT NULL,
        entity_id VARCHAR(64) NOT NULL,
        filename VARCHAR(255) NOT NULL,
        original_name VARCHAR(255) NULL,
        mime VARCHAR(120) NULL,
        size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
        note VARCHAR(500) NULL,
        uploaded_by VARCHAR(64) NULL,
        uploaded_by_name VARCHAR(120) NULL,
        created_at VARCHAR(40) NULL,
        PRIMARY KEY (module, id),
        KEY idx_matt_entity (module, entity_type, entity_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

}

function ppcl_webhook_event_catalog(): array {
    return [
        'record.created',
        'record.voided',
        'record.deleted',
        'entity.created',
        'entity.updated',
        'entity.deleted',
        'api_key.created',
        'attachment.created',
        'test.ping',
    ];
}

function ppcl_upload_dir(): string {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'ppcl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function ppcl_uid(string $prefix = 'id'): string {
    return $prefix . '_' . bin2hex(random_bytes(6));
}

/**
 * Deliver an event to the module's active webhooks subscribed to it. Since 2026-10-13 every delivery goes through
 * inc/module_integrations.php wcc_mi_send(): the URL is checked against loopback, private, link-local and similar
 * addresses on every send, the connection is pinned to the checked address and redirects are not followed. This
 * used to curl any stored URL, and it ran ppcl_ensure_schema() on every event.
 */
function ppcl_dispatch_webhooks(PDO $pdo, string $event, array $data = []): array {
    require_once __DIR__ . '/module_integrations.php';
    return wcc_mi_dispatch($pdo, 'ppcl', $event, $data);
}

function ppcl_jenc($v): string {
    return json_encode($v, JSON_UNESCAPED_UNICODE);
}

function ppcl_jdec($s, $default = []) {
    if ($s === null || $s === '') return $default;
    $d = json_decode($s, true);
    return is_array($d) ? $d : $default;
}
