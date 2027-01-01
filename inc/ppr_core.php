<?php
/**
 * Production Performance (PPR) - the module's domain logic: PDO, schema, identity and RBAC bridge, and every function the
 * API endpoints, the REST v1 gateway and the rebuilt pages under _ppr/ share.
 *
 * Split out of api/ppr/db.php on 2026-10-13 for the rebuild: that file sends JSON and CORS headers and answers
 * OPTIONS the moment it is included, so a page could not use a single function from it. It keeps exactly that
 * preamble and requires this file; nothing here has a side effect when it is included.
 */
/* $PPR_DB_HOST / _NAME / _USER / _PASS were here — assigned, never read, because ppr_pdo()
   delegates to inc/db.php since the F2 consolidation. See the matching note in
   api/ppcl/db.php. Connection settings live in inc/db.php only. Removed 2026-09-10. */
$PPR_SESSION_TTL = 12 * 3600;

/*
 * The web app sends no messages and keeps no reminder state. Chasing a line that has not
 * started its first shift belongs in the companion app, which can poll for lines with no
 * closed WorkBlock.
 */


function ppr_pdo(): PDO {
    static $conn = null;
    if ($conn instanceof PDO) return $conn;
    /* F2: one factory for the whole application. inc/db.php is the only path that reads
       WCC_DB_HOST/PORT/NAME/USER/PASS, so a deployment configured from the environment
       used to reach the CMMS core and miss PPR entirely. It also sets
       ATTR_EMULATE_PREPARES => false, which this connection did NOT - measured, not
       assumed: ppr_pdo() reported EMULATE_PREPARES=1 while inc/db.php reported 0.
       Required HERE rather than at the top of the file because inc/db.php connects at
       require time, and this accessor is lazy for 30 endpoint includes. The static is
       $conn, not $pdo, because require runs in this scope and inc/db.php ends with its
       own `$pdo = ...` line. */
    require_once dirname(__DIR__) . '/inc/db.php';
    $conn = get_wcc_db_connection();
    return $conn;
}

function ppr_json_input(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function ppr_ok($data = [], int $code = 200): never {
    http_response_code($code);
    echo json_encode(array_merge(['status' => 'success'], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function ppr_err(string $message, int $code = 400, array $extra = []): never {
    /* a 5xx that carries an exception's text is logged with a reference instead of sent (inc/module_errors.php) */
    require_once __DIR__ . '/module_errors.php';
    [$code, $message, $ref] = wcc_module_error_safe('ppr', $message, $code);
    if ($ref !== null) { $extra['ref'] = $ref; }
    http_response_code($code);
    echo json_encode(array_merge(['status' => 'error', 'message' => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

function ppr_jenc($v): string {
    return json_encode($v, JSON_UNESCAPED_UNICODE);
}

function ppr_jdec($s, $default = []) {
    if ($s === null || $s === '') return $default;
    $d = json_decode((string)$s, true);
    return is_array($d) ? $d : $default;
}

function ppr_uid(string $prefix = 'id'): string {
    return $prefix . '_' . bin2hex(random_bytes(6));
}

/**
 * The PPR permission keys: a VIEW of the one list in inc/pcm_permissions.php (DR-04, 2026-10-17), never a copy.
 * Until then this was a hand-kept list with its own labels (ppr_perm_labels(), removed), and it drifted twice: C12
 * (ppr.planning missing) and OP-86 (ppr.manage missing). Labels: wcc_perm_label().
 * @return list<string>
 */
function ppr_all_permissions(): array {
    require_once __DIR__ . '/pcm_permissions.php';
    return array_keys(array_filter(PERMISSION_LABELS, static fn(array $m): bool => ($m['module'] ?? '') === 'ppr'));
}

function ppr_user_has_perm(?array $user, string $perm): bool {
    if (!$user || empty($user['active'])) return false;
    // Explicit permission list (API keys / session user payload)
    /* OB1.5.0 (A25): a resolved permission list is authoritative EVEN WHEN EMPTY. The
       old "&& $user['permissions']" let a zero-permission user fall through to the
       role table - the second half of how L5-L7 reached master surfaces. */
    if (array_key_exists('permissions', $user) && is_array($user['permissions'])) {
        return in_array($perm, $user['permissions'], true);
    }
    /* No resolved list, no authority. This used to expand the role SLUG through ppr_roles -
       a second source of authority (G23, table dropped 2026-09-16). */
    return false;
}

/** Read request header; falls back to getallheaders() (Apache often omits Authorization from $_SERVER). */
function ppr_request_header(string $name): string {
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

function ppr_session_token_from_request(): string {
    $token = ppr_request_header('X-PPR-Session');
    if ($token !== '') return $token;
    $auth = ppr_request_header('Authorization');
    if (preg_match('/^Bearer\s+(\S+)/i', $auth, $m)) return trim((string)$m[1]);
    return '';
}

function ppr_api_key_from_request(): string {
    $k = ppr_request_header('X-API-Key');
    if ($k !== '') return $k;
    $auth = ppr_request_header('Authorization');
    if (preg_match('/^ApiKey\s+(\S+)/i', $auth, $m)) return trim((string)$m[1]);
    return '';
}

function ppr_user_from_api_key(): ?array {
    $key = ppr_api_key_from_request();
    if ($key === '' || strlen($key) < 16) return null;
    try {
        $pdo = ppr_pdo();
        ppr_ensure_schema($pdo);
        $hash = hash('sha256', $key);
        $stmt = $pdo->prepare('SELECT * FROM module_api_keys WHERE module = \'ppr\' AND key_hash = ? AND active = 1 LIMIT 1');
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) return null;
        $pdo->prepare('UPDATE module_api_keys SET last_used_at = ? WHERE module = \'ppr\' AND id = ?')->execute([date('c'), $row['id']]);
        $perms = ppr_jdec($row['permissions_json'] ?? null, null);
        /* a key with no list used to get EVERY permission - since 0058 that would include minting keys and
           flushing data; it gets the floor's three instead */
        if (!is_array($perms) || !$perms) $perms = ['ppr.view', 'ppr.execute', 'ppr.reports'];
        /* a key never holds the permissions the list marks 'never_on_key' (integrations, data, the admin panel;
           rebuild 2026-10-13: the Integrations page refuses them; the old api_keys.php stored whatever it was sent,
           so a stored list is filtered here too). Read from the one list, not copied (2026-10-20). */
        require_once __DIR__ . '/pcm_permissions.php';
        $perms = array_values(array_diff(array_map('strval', $perms), wcc_perm_never_on_key('ppr')));
        $projectIds = ppr_parse_project_ids($row['project_ids_json'] ?? null);
        return [
            'id' => $row['id'],
            'username' => 'api:' . preg_replace('/\s+/', '_', strtolower((string)($row['name'] ?? 'key'))),
            'displayName' => (string)($row['name'] ?? 'API Key'),
            'role' => 'integration',
            'active' => true,
            'permissions' => array_values(array_unique(array_map('strval', $perms))),
            'projectIds' => $projectIds,
            'allProjects' => $projectIds === null,
            'authType' => 'api_key',
            'apiKeyId' => $row['id'],
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function ppr_boot_session(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    $boot = dirname(__DIR__) . '/inc/session.php';
    if (is_file($boot)) {
        require_once $boot;
        return;
    }
    session_start();
}

function ppr_cmms_row_active(array $row): bool {
    $s = strtolower(trim((string)($row['status'] ?? 'active')));
    return $s === '' || $s === 'active';
}

function ppr_cmms_role_slug(array $row): string {
    /* OB1.5.0 (A25): role_level is an identifier, not a rank - custom roles sit at
       5/6/7 above Admin's 4, so '>= 4' handed them the master slug. The slug is now
       a LABEL derived from the authority CMMS resolved, never a source of it. The per-user
       override ppr_role was retired with migration 0058. */
    $caps = ppr_cmms_capability_list($row);
    if (in_array('ppr.integrations', $caps, true) || in_array('ppr.data', $caps, true)) return 'master';
    if (in_array('ppr.supervise', $caps, true) || in_array('ppr.config.view', $caps, true) || in_array('ppr.audit.view', $caps, true)) return 'supervisor';
    if (in_array('ppr.execute', $caps, true)) return 'operator';
    if (in_array('ppr.view', $caps, true)) return 'viewer';
    return '';
}

function ppr_cmms_project_ids(array $row): ?array {
    $perms = json_decode((string)($row['permissions_json'] ?? ''), true);
    if (!is_array($perms) || !array_key_exists('ppr_project_ids', $perms)) return null;
    $raw = $perms['ppr_project_ids'];
    if ($raw === null) return null;
    if (is_string($raw)) return ppr_parse_project_ids($raw);
    return ppr_parse_project_ids(json_encode($raw));
}

function ppr_cmms_capability_list(array $row): array {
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
        if ($v && is_string($k) && str_starts_with($k, 'ppr.')) {
            $out[] = $k;
        }
    }
    /* OB1.5.0 (A25): the blanket 'level >= 4 or manage_users grants every PPR surface'
       shortcut is removed. The resolved ppr.* keys ARE the answer - role_definitions
       plus the per-user permissions_json override, and nothing else. */
    return $out;
}

function ppr_user_from_cmms_row(array $row): array {
    $role = ppr_cmms_role_slug($row);
    $projectIds = ppr_cmms_project_ids($row);
    $caps = ppr_cmms_capability_list($row);
    return [
        'id' => (string)$row['user_id'],
        'username' => $row['username'],
        'displayName' => (($row['full_name'] ?? '') !== '') ? $row['full_name'] : $row['username'],
        'role' => $role,
        'active' => ppr_cmms_row_active($row),
        'permissions' => $caps,
        'projectIds' => $projectIds,
        'allProjects' => $projectIds === null,
        'noProjects' => is_array($projectIds) && $projectIds === [],
        'workshopId' => (isset($row['workshop_id']) && $row['workshop_id'] !== '' && $row['workshop_id'] !== null)
            ? (int)$row['workshop_id'] : null,
        'authType' => 'cmms',
    ];
}

function ppr_cmms_find_by_login(PDO $pdo, string $login): ?array {
    /* the exact username first: a badge equal to another person's username must not reach that account (P3-268) */
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? OR badge_number = ? ORDER BY (username = ?) DESC, user_id LIMIT 1');
    $stmt->execute([$login, $login, $login]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function ppr_users_has_uuid(PDO $pdo): bool {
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

function ppr_cmms_find_by_id(PDO $pdo, $id): ?array {
    if (ppr_users_has_uuid($pdo)) {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? OR uuid = ? LIMIT 1');
        $stmt->execute([$id, (string)$id]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$id]);
    }
    $row = $stmt->fetch();
    return $row ?: null;
}

function ppr_cmms_verify_password(PDO $pdo, $id, string $password): bool {
    /* "confirm with your password" (flush, restore, password change): the throttled re-authentication
       every such check shares (inc/signin.php) - none of these had a limit until 2026-10-12 */
    require_once dirname(__DIR__) . '/inc/signin.php';
    return wcc_signin_reauth($pdo, (int)$id, $password);
}

function ppr_list_cmms_users(PDO $pdo): array {
    $rows = $pdo->query('SELECT user_id, username, full_name, role_level, permissions_json, status, created_at, updated_at, last_login FROM users ORDER BY username')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $u = ppr_user_from_cmms_row($r);
        $out[] = [
            'id' => $u['id'],
            'username' => $u['username'],
            'displayName' => $u['displayName'],
            'role' => $u['role'],
            'active' => $u['active'],
            'projectIds' => $u['projectIds'],
            'allProjects' => $u['allProjects'],
            'noProjects' => !empty($u['noProjects']),
            'createdAt' => $r['created_at'] ?? null,
            'updatedAt' => $r['updated_at'] ?? null,
            'lastLoginAt' => $r['last_login'] ?? null,
        ];
    }
    return $out;
}

function ppr_count_cmms_mapped_role(PDO $pdo, string $role, bool $activeOnly = false, $exceptId = null): int {
    $n = 0;
    $role = strtolower($role);
    foreach ($pdo->query('SELECT user_id, role_level, permissions_json, status FROM users') as $r) {
        if ($exceptId !== null && (string)$r['user_id'] === (string)$exceptId) continue;
        if ($activeOnly && !ppr_cmms_row_active($r)) continue;
        if (ppr_cmms_role_slug($r) === $role) $n++;
    }
    return $n;
}

function ppr_cmms_merge_prefs(array $row, array $patch): string {
    $perms = json_decode((string)($row['permissions_json'] ?? ''), true);
    if (!is_array($perms)) $perms = [];
    foreach ($patch as $k => $v) {
        if ($v === null) unset($perms[$k]);
        else $perms[$k] = $v;
    }
    return json_encode($perms, JSON_UNESCAPED_UNICODE);
}

function ppr_current_user(): ?array {
    static $cached = false;
    static $user = null;
    if ($cached) return $user;
    $cached = true;

    ppr_boot_session();
    /* OP-80 / X-12 (David 2026-10-21): a paired phone's token (X-WCC-Device, or Authorization: Bearer WCD-...) first.
       It authenticates this request only, as on every CMMS endpoint (inc/devices.php), and is labelled 'device', so no
       CSRF token is asked of it. Checked before the cookie, which would label the phone a browser session. */
    require_once dirname(__DIR__) . '/inc/devices.php';
    if (wcc_device_token_from_request() !== '') {
        $pdo = ppr_pdo();
        $dev = wcc_device_auth($pdo);
        if (!$dev['ok']) { [$devCode, $devMsg] = wcc_device_refusal($dev); ppr_err($devMsg, $devCode); }
        $row = ppr_cmms_find_by_id($pdo, $_SESSION['user_id'] ?? 0);
        if ($row === null) { ppr_err('Authentication required.', 401); }
        $user = ppr_user_from_cmms_row($row);
        $user['authType'] = 'device';
        return $user;
    }
    if (isset($_SESSION['user_id'])) {
        try {
            $pdo = ppr_pdo();
            $row = ppr_cmms_find_by_id($pdo, $_SESSION['user_id']);
            if ($row && ppr_cmms_row_active($row)) {
                /* the per-request checks auth.php applies to pages (password change, picture passcode);
                   the cookie used to be enough here while every page asked for both - 2026-10-12 */
                require_once dirname(__DIR__) . '/inc/session_gate.php';
                $gate = wcc_session_gate('ppr_api');
                if ($gate !== null) { ppr_err($gate['message'], $gate['status'], ['redirect' => $gate['redirect']]); }
                $user = ppr_user_from_cmms_row($row);
                /* A18: this branch is the CMMS session COOKIE. It is labelled apart from
                   the X-PPR-Session header path below so CSRF can be required for one and
                   not the other. PPCL already used this value. */
                $user['authType'] = 'cmms_session';
                return $user;
            }
        } catch (Throwable $e) {}
    }

    $apiUser = ppr_user_from_api_key();
    if ($apiUser) {
        $user = $apiUser;
        return $user;
    }
    $token = ppr_session_token_from_request();
    if ($token === '') {
        $user = null;
        return null;
    }
    try {
        $pdo = ppr_pdo();
        ppr_ensure_schema($pdo);
        $stmt = $pdo->prepare('SELECT token, user_id, expires_at FROM module_sessions WHERE module = \'ppr\' AND token = ? LIMIT 1');
        $stmt->execute([$token]);
        $sess = $stmt->fetch();
        if (!$sess) return null;
        if (strtotime((string)$sess['expires_at']) < time()) {
            $pdo->prepare('DELETE FROM module_sessions WHERE module = \'ppr\' AND token = ?')->execute([$token]);
            return null;
        }
        $row = ppr_cmms_find_by_id($pdo, $sess['user_id']);
        if (!$row || !ppr_cmms_row_active($row)) return null;
        $user = ppr_user_from_cmms_row($row);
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
function ppr_require_csrf_if_cookie_auth(array $u): void {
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
        ppr_err('CSRF token missing or invalid. Reload the page and retry.', 403);
    }
}

function ppr_require_login(): array {
    $u = ppr_current_user();
    if (!$u) ppr_err('Login required', 401);
    ppr_require_csrf_if_cookie_auth($u);
    return $u;
}

function ppr_require_perm(string $perm): array {
    $u = ppr_require_login();
    if (!ppr_user_has_perm($u, $perm)) {
        ppr_err('Permission denied: ' . $perm, 403);
    }
    return $u;
}

/** Normalize project scope: null = all projects; [] = no projects; else allow-list. */
function ppr_parse_project_ids($json): ?array {
    if ($json === null || $json === '') return null; // all
    $arr = is_array($json) ? $json : ppr_jdec($json, null);
    if (!is_array($arr)) return null;
    $ids = [];
    foreach ($arr as $v) {
        $id = trim((string)$v);
        if ($id !== '') $ids[] = $id;
    }
    return array_values(array_unique($ids));
}

/** Request body → JSON list, '[]' (none), or null (all projects). */
function ppr_encode_project_ids_input(array $input): ?string {
    if (array_key_exists('allProjects', $input) && !empty($input['allProjects'])) {
        return null;
    }
    if (!empty($input['noProjects'])) {
        return '[]';
    }
    if (!array_key_exists('projectIds', $input)) {
        return null;
    }
    $raw = $input['projectIds'];
    if (!is_array($raw)) return '[]';
    $ids = [];
    foreach ($raw as $v) {
        $id = trim((string)$v);
        if ($id !== '') $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    return $ids ? ppr_jenc($ids) : '[]';
}

/** Can this user work on projectId? null projectIds = all; [] = none. */
function ppr_user_can_project(?array $user, string $projectId): bool {
    if (!$user) return false;
    if (!empty($user['noProjects'])) return false;
    if (!empty($user['allProjects']) || ($user['projectIds'] ?? null) === null) return true;
    if ($projectId === '') return false;
    $ids = $user['projectIds'] ?? [];
    if (!is_array($ids) || !$ids) return false;
    return in_array($projectId, $ids, true);
}

function ppr_require_project_access(array $user, string $projectId): void {
    if (!ppr_user_can_project($user, $projectId)) {
        ppr_err('You are not allowed to modify this project', 403, [
            'projectId' => $projectId,
            'allowedProjectIds' => $user['projectIds'] ?? null,
        ]);
    }
}

/** CMMS users.workshop_id (not the brand filter). Masters / account managers skip it. */
function ppr_user_workshop_id(?array $user): ?int {
    if (!$user) return null;
    /* OB1.5.0 (A25): slug test dropped - the permission below is the real authority. */
    if (ppr_user_has_perm($user, 'ppr.supervise')) return null;
    $w = $user['workshopId'] ?? $user['workshop_id'] ?? null;
    if ($w === null || $w === '' || (int)$w <= 0) return null;
    return (int)$w;
}

/** Exact PPR project id by display name, cached. */
function ppr_project_id_by_name(PDO $pdo, string $name): ?string {
    static $map = null;
    if ($map === null) {
        $map = [];
        try {
            foreach ($pdo->query('SELECT id, name FROM ppr_projects') as $r) {
                $map[strtolower(trim((string)$r['name']))] = (string)$r['id'];
            }
        } catch (Throwable $e) {
            $map = [];
        }
    }
    $k = strtolower(trim($name));
    return $map[$k] ?? null;
}

/**
 * CMMS workshop_id → PPR project ids (primary first).
 * Workshops are the brand names (SBR / steering wheel / heating mat / vent).
 */
function ppr_workshop_project_map(?PDO $pdo = null): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $pdo = $pdo ?: ppr_pdo();
    $sbr = ppr_project_id_by_name($pdo, 'SBR');
    $swh = ppr_project_id_by_name($pdo, 'SWH');
    $hmA = ppr_project_id_by_name($pdo, 'BK COMFORT+HM');
    $hmB = ppr_project_id_by_name($pdo, 'BK DELUXE HM');
    $sew = ppr_project_id_by_name($pdo, 'SEW');
    $vent = ppr_project_id_by_name($pdo, 'Vent/Fan');
    $cache = [];
    try {
        foreach ($pdo->query('SELECT workshop_id, name FROM workshops') as $w) {
            $wid = (int)$w['workshop_id'];
            $n = strtolower((string)$w['name']);
            $ids = [];
            if (str_contains($n, 'sbr')) {
                if ($sbr) $ids[] = $sbr;
            } elseif (str_contains($n, 'steering wheel') || preg_match('/\bswh\b/', $n)) {
                if ($swh) $ids[] = $swh;
            } elseif (str_contains($n, 'heating mat')) {
                if ($hmA) $ids[] = $hmA;
                if ($hmB) $ids[] = $hmB;
                // 4xxx assembly is internally SEW (BK / seat heating)
                if (str_contains($n, 'assembly') && $sew) $ids[] = $sew;
            } elseif (str_contains($n, 'ventill') || str_contains($n, 'ventilat') || str_contains($n, 'vent/')) {
                if ($vent) $ids[] = $vent;
            }
            $cache[$wid] = [
                'name' => (string)$w['name'],
                'ids' => array_values(array_unique($ids)),
                'primary' => $ids[0] ?? null,
            ];
        }
    } catch (Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** Brand projects for a line: allocated lock ∪ workshop map. */
function ppr_line_mapped_project_ids(array $line, ?array $wsMap = null): array {
    $out = [];
    $lock = trim((string)($line['project_id'] ?? $line['projectId'] ?? ''));
    if ($lock !== '') $out[$lock] = true;
    $wsMap = $wsMap ?? ppr_workshop_project_map();
    $wid = $line['cmms_workshop_id'] ?? $line['cmmsWorkshopId'] ?? null;
    if ($wid !== null && $wid !== '' && isset($wsMap[(int)$wid])) {
        foreach ($wsMap[(int)$wid]['ids'] as $id) {
            if ($id !== '') $out[$id] = true;
        }
    }
    return array_keys($out);
}

/** Stamp empty ppr_lines.project_id from workshop map. Never overwrites a manual lock. */
function ppr_backfill_line_projects_from_workshops(PDO $pdo): int {
    $map = ppr_workshop_project_map($pdo);
    if (!$map) return 0;
    $st = $pdo->prepare('UPDATE ppr_lines SET project_id = ?, updated_at = ? WHERE id = ? AND (project_id IS NULL OR project_id = \'\')');
    $n = 0;
    $now = date('c');
    foreach ($pdo->query('SELECT id, cmms_workshop_id FROM ppr_lines') as $r) {
        $wid = $r['cmms_workshop_id'] ?? null;
        if ($wid === null || $wid === '') continue;
        $primary = $map[(int)$wid]['primary'] ?? null;
        if (!$primary) continue;
        $st->execute([$primary, $now, $r['id']]);
        $n += $st->rowCount();
    }
    return $n;
}

/** True when this PPR project is one of the line’s workshop brands. Unmapped/trial lines accept none. */
function ppr_line_accepts_project(array $line, string $projectId): bool {
    $projectId = trim($projectId);
    if ($projectId === '') return false;
    $mapped = ppr_line_mapped_project_ids($line);
    if (!$mapped) return false;
    return in_array($projectId, $mapped, true);
}

/**
 * Line visibility: CMMS workshop name = PPR brand.
 * Restricted accounts only see lines whose mapped projects intersect their ticks.
 * users.workshop_id is not the brand filter. Trial/unmapped → all-projects only.
 */
function ppr_user_can_line(?array $user, array $line, bool $forLogging = false): bool {
    unset($forLogging);
    if (!$user) return false;
    if (!empty($user['noProjects']) || (is_array($user['projectIds'] ?? null) && $user['projectIds'] === [])) {
        return false;
    }
    $mapped = ppr_line_mapped_project_ids($line);
    $restricted = empty($user['allProjects']) && ($user['projectIds'] ?? null) !== null;
    if ($restricted) {
        if (!$mapped) return false;
        foreach ($mapped as $pid) {
            if (ppr_user_can_project($user, $pid)) return true;
        }
        return false;
    }
    return true;
}

function ppr_require_line_access(array $user, array $line, bool $forLogging = false): void {
    if (!ppr_user_can_line($user, $line, $forLogging)) {
        ppr_err('You are not allowed to log this line', 403, [
            'lineId' => $line['id'] ?? null,
            'projectId' => $line['project_id'] ?? $line['projectId'] ?? null,
            'workshopId' => $line['cmms_workshop_id'] ?? null,
        ]);
    }
}

/**
 * Log on / close / void / archive a live WorkBlock. ppr.supervise: any block. Everyone else: only within a project
 * they can use, and only their OWN block - unless they hold ppr.blocks.others (shift handover), granted per account
 * in People & Competence (David 2026-10-14; until then any ppr.execute account in the project could change anyone's
 * block). A block without a project: only its opener.
 */
function ppr_actor_can_mutate_workblock(?array $actor, array $row): bool {
    if (!$actor) return false;
    if (ppr_user_is_master($actor)) return true;
    $opener = (string)($row['opened_by'] ?? '');
    $own = $opener !== '' && $opener === (string)($actor['id'] ?? '');
    $pid = trim((string)($row['project_id'] ?? ''));
    if ($pid === '') return $own;
    if (!ppr_user_can_project($actor, $pid)) return false;
    return $own || ppr_user_has_perm($actor, 'ppr.blocks.others');
}

function ppr_require_mutate_workblock(array $actor, array $row): void {
    if (!ppr_actor_can_mutate_workblock($actor, $row)) {
        ppr_err('You cannot change a WorkBlock that is not in your project', 403, [
            'logId' => $row['id'] ?? null,
            'projectId' => $row['project_id'] ?? null,
            'openedBy' => $row['opened_by'] ?? null,
        ]);
    }
}

/** Line ids turned on for this date+shift. Missing row = off. */
function ppr_shift_enabled_line_ids(PDO $pdo, string $businessDate, string $shiftId): array {
    if ($businessDate === '' || $shiftId === '') return [];
    $stmt = $pdo->prepare('SELECT line_id FROM ppr_shift_line_state WHERE business_date = ? AND shift_id = ? AND enabled = 1');
    $stmt->execute([$businessDate, $shiftId]);
    $ids = [];
    foreach ($stmt->fetchAll() as $r) {
        $id = trim((string)($r['line_id'] ?? ''));
        if ($id !== '') $ids[] = $id;
    }
    return array_values(array_unique($ids));
}

/** Active lines that are not on (default off). */
function ppr_shift_disabled_line_ids(PDO $pdo, string $businessDate, string $shiftId): array {
    $on = array_fill_keys(ppr_shift_enabled_line_ids($pdo, $businessDate, $shiftId), true);
    $out = [];
    try {
        foreach ($pdo->query("SELECT id FROM ppr_lines WHERE active = 1") as $r) {
            $id = trim((string)($r['id'] ?? ''));
            if ($id !== '' && empty($on[$id])) $out[] = $id;
        }
    } catch (Throwable $e) {
        return array_keys($on) ? [] : $out;
    }
    return $out;
}

function ppr_line_enabled_for_shift(PDO $pdo, string $businessDate, string $shiftId, string $lineId): bool {
    if ($lineId === '') return false;
    return in_array($lineId, ppr_shift_enabled_line_ids($pdo, $businessDate, $shiftId), true);
}

function ppr_set_shift_line_enabled(PDO $pdo, string $businessDate, string $shiftId, string $lineId, bool $enabled, ?array $actor = null): void {
    $lineId = trim($lineId);
    if ($businessDate === '' || $shiftId === '' || $lineId === '') return;
    if (!$enabled) {
        $pdo->prepare('DELETE FROM ppr_shift_line_state WHERE business_date = ? AND shift_id = ? AND line_id = ?')
            ->execute([$businessDate, $shiftId, $lineId]);
        return;
    }
    $now = date('c');
    $uid = $actor['id'] ?? null;
    $pdo->prepare('INSERT INTO ppr_shift_line_state (business_date, shift_id, line_id, enabled, updated_by, updated_at)
        VALUES (?,?,?,1,?,?)
        ON DUPLICATE KEY UPDATE enabled=1, updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)')
        ->execute([$businessDate, $shiftId, $lineId, $uid, $now]);
}

/**
 * PPR's events go into the one audit_log table, tagged module='ppr' (E10, migration 0036).
 *
 * The timestamp is NOT sent: created_at defaults to the database's CURRENT_TIMESTAMP, which is
 * now the single clock for all three trails. PHP's clock and MariaDB's are an hour apart on
 * this machine, and in a merged, time-ordered trail that produced events that preceded their
 * own cause. A caller may still pass createdAt explicitly (the mock seeder backdates rows).
 */
function ppr_audit_log(PDO $pdo, array $entry): void {
    $id = $entry['id'] ?? ppr_uid('aud');
    $createdAt = isset($entry['createdAt'])
        ? date('Y-m-d H:i:s', strtotime((string)$entry['createdAt']))
        : null;
    $stmt = $pdo->prepare('INSERT INTO audit_log
        (module, event_id, created_at, actor_ref, username, display_name, action, entity_type, entity_id, entity_label, summary, meta_json)
        VALUES (?,?,COALESCE(?, CURRENT_TIMESTAMP),?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        'ppr',
        $id,
        $createdAt,
        $entry['userId'] ?? null,
        $entry['username'] ?? null,
        $entry['displayName'] ?? null,
        $entry['action'] ?? 'modify',
        (string)($entry['entityType'] ?? ''),
        (string)($entry['entityId'] ?? ''),
        $entry['entityLabel'] ?? null,
        $entry['summary'] ?? '',
        isset($entry['meta']) ? ppr_jenc($entry['meta']) : null,
    ]);
}

/** Plant 8h shifts used on the floor (only when the table is empty). */
function ppr_seed_default_shifts(PDO $pdo): void {
    $n = (int)$pdo->query('SELECT COUNT(*) FROM ppr_shifts')->fetchColumn();
    if ($n > 0) return;
    $now = date('c');
    $insS = $pdo->prepare('INSERT INTO ppr_shifts
        (id, name, code, start_time, end_time, crosses_midnight, active, created_at, updated_at)
        VALUES (?,?,?,?,?,?,1,?,?)');
    $insB = $pdo->prepare('INSERT INTO ppr_breaks
        (id, shift_id, name, start_time, end_time, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?)');
    $shifts = [
        [
            'id' => 'shift_am', 'name' => 'Morning shift', 'code' => 'AM',
            'start' => '06:00:00', 'end' => '14:00:00', 'cross' => 0,
            'breaks' => [
                ['Short break 1', '08:00:00', '08:05:00'],
                ['Lunch break', '10:10:00', '10:30:00'],
                ['Short break 2', '12:00:00', '12:05:00'],
            ],
        ],
        [
            'id' => 'shift_pm', 'name' => 'Afternoon shift', 'code' => 'PM',
            'start' => '14:00:00', 'end' => '22:00:00', 'cross' => 0,
            'breaks' => [
                ['Short break 1', '16:00:00', '16:05:00'],
                ['Lunch break', '18:10:00', '18:30:00'],
                ['Short break 2', '20:00:00', '20:05:00'],
            ],
        ],
        [
            'id' => 'shift_night', 'name' => 'Night shift', 'code' => 'NIGHT',
            'start' => '22:00:00', 'end' => '06:00:00', 'cross' => 1,
            'breaks' => [],
        ],
    ];
    foreach ($shifts as $s) {
        $insS->execute([$s['id'], $s['name'], $s['code'], $s['start'], $s['end'], $s['cross'], $now, $now]);
        $i = 0;
        foreach ($s['breaks'] as $b) {
            $i++;
            $insB->execute(['brk_' . $s['id'] . '_' . $i, $s['id'], $b[0], $b[1], $b[2], $now, $now]);
        }
    }
}

/**
 * The two reason-code lists an operator picks from: why a line stopped, and why a part was
 * scrapped. One table with a `kind` column since E10 (migration 0035) - they had identical
 * structure, identical CRUD endpoints and six rows each.
 */
const PPR_REASON_KINDS = ['downtime', 'scrap'];

const PPR_REASON_SEEDS = [
    'downtime' => [
        ['dt_mat', 'MAT', 'Waiting material', 10],
        ['dt_eqp', 'EQP', 'Equipment / breakdown', 20],
        ['dt_qlty', 'QLTY', 'Quality stop', 30],
        ['dt_ops', 'OPS', 'No operator / staffing', 40],
        ['dt_chg', 'SETUP', 'Setup (non-CO)', 50],
        ['dt_oth', 'OTHER', 'Other unplanned', 90],
    ],
    'scrap' => [
        ['sc_dim', 'DIM', 'Dimension / size', 10],
        ['sc_vis', 'VIS', 'Visual / cosmetic', 20],
        ['sc_func', 'FUNC', 'Function / test fail', 30],
        ['sc_mix', 'MIX', 'Wrong mix / wrong PN', 40],
        ['sc_drop', 'DROP', 'Drop / handling', 50],
        ['sc_oth', 'OTHER', 'Other scrap', 90],
    ],
];

function ppr_seed_reason_codes(PDO $pdo, string $kind): void {
    $st = $pdo->prepare('SELECT COUNT(*) FROM ppr_reason_codes WHERE kind = ?');
    $st->execute([$kind]);
    if ((int)$st->fetchColumn() > 0) return;
    $now = date('c');
    $ins = $pdo->prepare('INSERT IGNORE INTO ppr_reason_codes (kind, id, code, name, active, sort_order, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)');
    foreach (PPR_REASON_SEEDS[$kind] ?? [] as $r) {
        $ins->execute([$kind, $r[0], $r[1], $r[2], $r[3], $now, $now]);
    }
}

/**
 * The whole CRUD surface for one kind of reason code. downtime.php and scrap.php were the
 * same ninety lines twice, differing only in the table, the id prefix and the audit labels -
 * so a fix to one (validation, permissions, the audit entry) reached only half the feature.
 */
function ppr_reason_codes_request(PDO $pdo, string $kind, string $idPrefix, string $label): void
{
    if (!in_array($kind, PPR_REASON_KINDS, true)) { ppr_err('Unknown reason kind', 500); }
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $sql = 'SELECT * FROM ppr_reason_codes WHERE kind = ?' . (!empty($_GET['all']) ? '' : ' AND active = 1')
             . ' ORDER BY sort_order, name';
        $st = $pdo->prepare($sql);
        $st->execute([$kind]);
        ppr_ok(['codes' => array_map(static function ($r) {
            return [
                'id' => $r['id'],
                'code' => $r['code'],
                'name' => $r['name'],
                'active' => !empty($r['active']),
                'sortOrder' => (int)$r['sort_order'],
            ];
        }, $st->fetchAll())]);
    }

    /* Writes go through inc/ppr_setup.php (ppr_setup_api_reason_write - the catalog page's rules, reference checks and
       audit) since 2026-10-14; this function only lists. Its old POST/PUT/DELETE branches stored codes unchecked and
       deleted codes still named in production records - removed so nothing can route a write past the rules again. */
    ppr_err('Method not allowed', 405);
}

/** One scrap find: qty, code, note, found-at. Expands a lumped scrapQty into 1-unit rows. */
function ppr_scrap_items_from_seg(array $s, string $hourStart = '', bool $copyLegacyCode = true): array
{
    $items = [];
    $raw = $s['scrapItems'] ?? $s['scrap_items'] ?? null;
    if (is_array($raw)) {
        foreach ($raw as $it) {
            if (!is_array($it)) continue;
            $q = isset($it['qty']) && $it['qty'] !== '' && $it['qty'] !== null ? (float)$it['qty'] : 1.0;
            if ($q <= 0) continue;
            $at = trim((string)($it['at'] ?? $it['foundAt'] ?? $it['found_at'] ?? ''));
            if ($at !== '' && strtotime($at)) $at = date('Y-m-d H:i:s', strtotime($at));
            else $at = $hourStart;
            $items[] = [
                'qty' => $q,
                'codeId' => trim((string)($it['codeId'] ?? $it['scrapCodeId'] ?? '')),
                'note' => trim((string)($it['note'] ?? $it['scrapNote'] ?? '')),
                'at' => $at,
            ];
        }
    }
    $scrap = 0.0;
    if (array_key_exists('scrapQty', $s) && $s['scrapQty'] !== null && $s['scrapQty'] !== '') {
        $scrap = max(0, (float)$s['scrapQty']);
    }
    $code = trim((string)($s['scrapCodeId'] ?? ''));
    $note = trim((string)($s['scrapNote'] ?? ''));
    if (!$items && $scrap > 0) {
        $n = (int)floor($scrap + 1e-9);
        $rem = round($scrap - $n, 3);
        $base = $hourStart !== '' ? strtotime($hourStart) : false;
        $units = $n + ($rem > 0.0001 ? 1 : 0);
        $share = $copyLegacyCode || $units <= 1;
        for ($i = 0; $i < $n; $i++) {
            $at = $hourStart;
            if ($base) $at = date('Y-m-d H:i:s', $base + $i * 60);
            $items[] = ['qty' => 1.0, 'codeId' => $share ? $code : '', 'note' => $share ? $note : '', 'at' => $at];
        }
        if ($rem > 0.0001) {
            $at = $hourStart;
            if ($base) $at = date('Y-m-d H:i:s', $base + $n * 60);
            $items[] = ['qty' => $rem, 'codeId' => $share ? $code : '', 'note' => $share ? $note : '', 'at' => $at];
        }
    }
    return $items;
}

/** Hours that logged scrap without a category + issue on every unit (not one code for the qty). */
function ppr_hours_unexplained_scrap(array $hours): array {
    $miss = [];
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        $hs = (string)($h['hourStart'] ?? '');
        $need = 0.0;
        $coded = 0;
        $bad = 0;
        $segs = (isset($h['segments']) && is_array($h['segments'])) ? $h['segments'] : [];
        foreach ($segs as $s) {
            if (!is_array($s) || strtolower((string)($s['type'] ?? 'run')) !== 'run') continue;
            $qty = 0.0;
            if (array_key_exists('scrapQty', $s) && $s['scrapQty'] !== null && $s['scrapQty'] !== '') {
                $qty = max(0, (float)$s['scrapQty']);
            }
            $listed = $s['scrapItems'] ?? $s['scrap_items'] ?? null;
            if (!is_array($listed)) $listed = [];
            $need += $qty;
            if ($qty <= 0) continue;
            $want = max(1, (int)round($qty));
            if (count($listed) < $want) $bad += ($want - count($listed));
            foreach ($listed as $it) {
                if (!is_array($it)) { $bad++; continue; }
                $coded++;
                $c = trim((string)($it['codeId'] ?? $it['scrapCodeId'] ?? ''));
                $n = trim((string)($it['note'] ?? $it['scrapNote'] ?? ''));
                if ($c === '' || $n === '') $bad++;
            }
        }
        if ($need <= 0 && isset($h['scrapQuantity']) && $h['scrapQuantity'] !== null && (float)$h['scrapQuantity'] > 0) {
            $need = (float)$h['scrapQuantity'];
            if ($coded < (int)round($need)) $bad++;
        }
        if ($need > 0 && ($bad > 0 || $coded < (int)round($need))) {
            $miss[] = [
                'hourStart' => $hs,
                'hourEnd' => $h['hourEnd'] ?? '',
                'scrap' => $need,
            ];
        }
    }
    return $miss;
}

function ppr_scrap_code_map(PDO $pdo): array
{
    $out = [];
    try {
        $rows = $pdo->query("SELECT id, code, name FROM ppr_reason_codes WHERE kind = 'scrap'")->fetchAll() ?: [];
        foreach ($rows as $r) {
            $out[(string)$r['id']] = $r;
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

function ppr_report_hour_label(array $h): string
{
    $hs = $h['hourStart'] ?? '';
    $he = $h['hourEnd'] ?? '';
    $a = $hs ? date('H:i', strtotime((string)$hs)) : '—';
    $b = $he ? date('H:i', strtotime((string)$he)) : '';
    return $b !== '' ? ($a . '–' . $b) : $a;
}

/** Split a scrapItems list so qty 5 becomes five qty-1 finds (reports never group 5× TYPE). */
function ppr_report_expand_unit_scrap(array $items): array
{
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $q = isset($it['qty']) && $it['qty'] !== '' && $it['qty'] !== null ? (float)$it['qty'] : 1.0;
        if ($q <= 0) continue;
        $n = (int)floor($q + 1e-9);
        $rem = round($q - $n, 3);
        if ($n <= 0 && $rem > 0.0001) {
            $copy = $it;
            $copy['qty'] = $rem;
            $out[] = $copy;
            continue;
        }
        for ($i = 0; $i < $n; $i++) {
            $copy = $it;
            $copy['qty'] = 1.0;
            $out[] = $copy;
        }
        if ($rem > 0.0001) {
            $copy = $it;
            $copy['qty'] = $rem;
            $out[] = $copy;
        }
    }
    return $out;
}

/** Scrap / CHO / DT rows from a WorkBlock hour list. One scrap row per unit. */
function ppr_report_event_details(array $hours, array $scrapMap): array
{
    $scrap = [];
    $co = [];
    $dt = [];
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        $lab = ppr_report_hour_label($h);
        $hs = (string)($h['hourStart'] ?? '');
        $segs = (isset($h['segments']) && is_array($h['segments']) && $h['segments'])
            ? $h['segments']
            : ppr_hour_segments_from_raw($h);
        foreach ($segs as $s) {
            if (!is_array($s)) continue;
            $t = $s['type'] ?? 'run';
            if ($t === 'changeover' && (int)($s['durationSec'] ?? 0) > 0) {
                $co[] = ['hour' => $lab, 'min' => ((int)$s['durationSec']) / 60.0];
                continue;
            }
            if ($t === 'downtime' && (int)($s['durationSec'] ?? 0) > 0) {
                $dt[] = [
                    'hour' => $lab,
                    'min' => ((int)$s['durationSec']) / 60.0,
                    'name' => trim((string)($s['name'] ?? $s['code'] ?? 'Downtime')),
                    'note' => trim((string)($s['note'] ?? '')),
                ];
                continue;
            }
            if ($t === 'run') {
                $pid = trim((string)($s['productId'] ?? ''));
                foreach (ppr_report_expand_unit_scrap(ppr_scrap_items_from_seg($s, $hs, true)) as $it) {
                    $cid = trim((string)($it['codeId'] ?? ''));
                    $cm = $scrapMap[$cid] ?? null;
                    $at = trim((string)($it['at'] ?? ''));
                    $when = $at !== '' && strtotime($at) ? date('H:i', strtotime($at)) : $lab;
                    $scrap[] = [
                        'hour' => $lab,
                        'at' => $when,
                        'atFull' => $at,
                        'qty' => 1.0,
                        'code' => (string)($cm['code'] ?? ''),
                        'name' => (string)($cm['name'] ?? ''),
                        'note' => trim((string)($it['note'] ?? '')),
                        'productId' => $pid,
                    ];
                }
            }
        }
    }
    return ['scrap' => $scrap, 'co' => $co, 'dt' => $dt];
}

function ppr_ensure_schema(PDO $pdo): void {
    /* PPR settings used to live in a one-row ppr_meta table. They are rows in app_settings
       now (E10, migration 0034), so there is no table to create here - and no defaults to
       insert either: ppr_get_meta() supplies them when a key has never been written. */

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

    /* ppr_roles is gone (migration 0039): module authority is CMMS RBAC only. */

    // Retired: ppr_users is not identity. Drop if a backup/old build recreated it.
    try { $pdo->exec('DROP TABLE IF EXISTS ppr_users'); } catch (Throwable $e) { /* ignore */ }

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

    /* The PPR event trail is part of the single audit_log table now (E10, migration
       0036), so there is no ppr_audit_log to create - see ppr_audit_log(), which
       writes module='ppr' rows. */

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_lines (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        code VARCHAR(64) NULL,
        name VARCHAR(255) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        project_id VARCHAR(64) NULL,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_ensure_column($pdo, 'ppr_lines', 'project_id', 'VARCHAR(64) NULL');
    ppr_ensure_column($pdo, 'ppr_lines', 'cmms_line_id', 'VARCHAR(64) NULL');
    ppr_ensure_column($pdo, 'ppr_lines', 'cmms_workshop_id', 'INT NULL');
    try {
        $needStamp = (int)$pdo->query("SELECT COUNT(*) FROM ppr_lines WHERE (project_id IS NULL OR project_id='') AND cmms_workshop_id IS NOT NULL")->fetchColumn();
        if ($needStamp > 0) ppr_backfill_line_projects_from_workshops($pdo);
    } catch (Throwable $e) { /* map/workshops may be absent */ }
    try {
        $pdo->exec('CREATE UNIQUE INDEX uq_ppr_lines_cmms ON ppr_lines (cmms_line_id)');
    } catch (Throwable $e) { /* exists or duplicates */ }
    try {
        $pdo->exec('CREATE INDEX idx_ppr_lines_cmms_ws ON ppr_lines (cmms_workshop_id)');
    } catch (Throwable $e) { /* exists */ }

    // Per date+shift: which lines are on (missing row = off). Logging turns a line on.
    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_shift_line_state (
        business_date DATE NOT NULL,
        shift_id VARCHAR(64) NOT NULL,
        line_id VARCHAR(64) NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        updated_by VARCHAR(64) NULL,
        updated_at VARCHAR(40) NULL,
        PRIMARY KEY (business_date, shift_id, line_id),
        INDEX idx_ppr_sls_shift (business_date, shift_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_projects (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        description TEXT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        source VARCHAR(16) NOT NULL DEFAULT 'manual',
        ppcl_project_id VARCHAR(64) NULL,
        search_blob VARCHAR(512) NULL,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL,
        UNIQUE KEY uq_ppr_proj_ppcl (ppcl_project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_ensure_column($pdo, 'ppr_projects', 'source', "VARCHAR(16) NOT NULL DEFAULT 'manual'");
    ppr_ensure_column($pdo, 'ppr_projects', 'ppcl_project_id', 'VARCHAR(64) NULL');
    ppr_ensure_column($pdo, 'ppr_projects', 'search_blob', 'VARCHAR(512) NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_products (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        project_id VARCHAR(64) NOT NULL,
        name VARCHAR(255) NOT NULL,
        code VARCHAR(64) NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        target_uph DECIMAL(12,4) NULL,
        source VARCHAR(16) NOT NULL DEFAULT 'manual',
        ppcl_product_id VARCHAR(64) NULL,
        family_name VARCHAR(255) NULL,
        search_blob VARCHAR(768) NULL,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL,
        INDEX idx_ppr_prod_proj (project_id),
        UNIQUE KEY uq_ppr_prod_ppcl (ppcl_product_id),
        INDEX idx_ppr_prod_search (search_blob(191))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_ensure_column($pdo, 'ppr_products', 'source', "VARCHAR(16) NOT NULL DEFAULT 'manual'");
    ppr_ensure_column($pdo, 'ppr_products', 'ppcl_product_id', 'VARCHAR(64) NULL');
    ppr_ensure_column($pdo, 'ppr_products', 'family_name', 'VARCHAR(255) NULL');
    ppr_ensure_column($pdo, 'ppr_products', 'search_blob', 'VARCHAR(768) NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_shifts (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        code VARCHAR(40) NULL,
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        crosses_midnight TINYINT(1) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_breaks (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        shift_id VARCHAR(64) NOT NULL,
        name VARCHAR(120) NOT NULL DEFAULT 'Break',
        start_time TIME NOT NULL,
        end_time TIME NOT NULL,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL,
        INDEX idx_ppr_break_shift (shift_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_seed_default_shifts($pdo);

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_production_logs (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        line_id VARCHAR(64) NOT NULL,
        project_id VARCHAR(64) NOT NULL,
        product_id VARCHAR(64) NOT NULL,
        shift_id VARCHAR(64) NOT NULL,
        business_date DATE NOT NULL,
        start_at DATETIME NOT NULL,
        end_at DATETIME NULL,
        quantity DECIMAL(14,3) NOT NULL DEFAULT 0,
        remarks TEXT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'open',
        opened_by VARCHAR(64) NULL,
        opened_by_name VARCHAR(120) NULL,
        signed_by VARCHAR(64) NULL,
        signed_by_name VARCHAR(120) NULL,
        signed_at VARCHAR(40) NULL,
        gross_seconds INT UNSIGNED NULL,
        break_seconds INT UNSIGNED NULL,
        net_seconds INT UNSIGNED NULL,
        uph DECIMAL(14,4) NULL,
        cycle_seconds DECIMAL(14,4) NULL,
        anomaly TINYINT(1) NOT NULL DEFAULT 0,
        anomaly_note VARCHAR(255) NULL,
        voided TINYINT(1) NOT NULL DEFAULT 0,
        void_reason VARCHAR(255) NULL,
        items_json LONGTEXT NULL,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL,
        INDEX idx_ppr_log_line_start (line_id, start_at),
        INDEX idx_ppr_log_date_shift (business_date, shift_id),
        INDEX idx_ppr_log_status (status),
        INDEX idx_ppr_log_line_status (line_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_ensure_column($pdo, 'ppr_production_logs', 'items_json', 'LONGTEXT NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'target_uph', 'DECIMAL(12,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'target_band_pct', 'DECIMAL(6,2) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'target_uph_min', 'DECIMAL(12,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'target_uph_max', 'DECIMAL(12,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'hours_json', 'LONGTEXT NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'changeover_seconds', 'INT UNSIGNED NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'overtime_hours', 'INT UNSIGNED NOT NULL DEFAULT 0');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'plan_quantity', 'DECIMAL(14,3) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'good_quantity', 'DECIMAL(14,3) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'scrap_quantity', 'DECIMAL(14,3) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'rework_quantity', 'DECIMAL(14,3) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'downtime_seconds', 'INT UNSIGNED NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'oee_availability', 'DECIMAL(8,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'oee_performance', 'DECIMAL(8,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'oee_quality', 'DECIMAL(8,4) NULL');
    ppr_ensure_column($pdo, 'ppr_production_logs', 'oee', 'DECIMAL(8,4) NULL');
    ppr_ensure_column($pdo, 'ppr_products', 'target_uph_min', 'DECIMAL(12,4) NULL');
    ppr_ensure_column($pdo, 'ppr_products', 'target_uph_max', 'DECIMAL(12,4) NULL');
    ppr_ensure_column($pdo, 'ppr_products', 'ideal_cycle_seconds', 'DECIMAL(12,4) NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_workblock_exceptions (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        log_id VARCHAR(64) NOT NULL,
        line_id VARCHAR(64) NULL,
        project_id VARCHAR(64) NULL,
        product_id VARCHAR(64) NULL,
        shift_id VARCHAR(64) NULL,
        business_date DATE NULL,
        status VARCHAR(16) NULL,
        reason VARCHAR(500) NULL,
        snapshot_json LONGTEXT NULL,
        archived_by VARCHAR(64) NULL,
        archived_by_name VARCHAR(120) NULL,
        archived_at VARCHAR(40) NULL,
        INDEX idx_ppr_exc_date (business_date, shift_id),
        INDEX idx_ppr_exc_log (log_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_shift_plans (
        business_date DATE NOT NULL,
        shift_id VARCHAR(64) NOT NULL,
        line_id VARCHAR(64) NOT NULL,
        plan_quantity DECIMAL(14,3) NULL,
        product_id VARCHAR(64) NULL,
        notes VARCHAR(255) NULL,
        updated_by VARCHAR(64) NULL,
        updated_by_name VARCHAR(120) NULL,
        updated_at VARCHAR(40) NULL,
        PRIMARY KEY (business_date, shift_id, line_id),
        INDEX idx_ppr_plan_shift (business_date, shift_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_schedule_rows (
        business_date DATE NOT NULL,
        shift_id VARCHAR(64) NOT NULL,
        line_id VARCHAR(64) NOT NULL,
        product_id VARCHAR(64) NOT NULL,
        expected_qty DECIMAL(14,3) NOT NULL DEFAULT 0,
        sort_order INT NOT NULL DEFAULT 0,
        notes VARCHAR(255) NULL,
        updated_by VARCHAR(64) NULL,
        updated_by_name VARCHAR(120) NULL,
        updated_at VARCHAR(40) NULL,
        PRIMARY KEY (business_date, shift_id, line_id, product_id),
        INDEX idx_ppr_sch_day (business_date, shift_id),
        INDEX idx_ppr_sch_line (line_id, business_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ppr_ensure_column($pdo, 'ppr_schedule_rows', 'hour_qty_json', 'LONGTEXT NULL');
    ppr_ensure_column($pdo, 'ppr_schedule_rows', 'source', "VARCHAR(16) NOT NULL DEFAULT 'planner'");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ppr_reason_codes (
        kind VARCHAR(16) NOT NULL,
        id VARCHAR(64) NOT NULL,
        code VARCHAR(32) NOT NULL,
        name VARCHAR(160) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0,
        created_at VARCHAR(40) NULL,
        updated_at VARCHAR(40) NULL,
        PRIMARY KEY (kind, id),
        UNIQUE KEY uq_ppr_reason_code (kind, code),
        KEY idx_reason_kind_sort (kind, sort_order),
        CONSTRAINT chk_ppr_reason_kind CHECK (kind IN ('downtime', 'scrap'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (PPR_REASON_KINDS as $__kind) {
        ppr_seed_reason_codes($pdo, $__kind);
    }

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

    /* No per-shift reminder table: migration 0033 dropped ppr_shift_nags (E6) because nothing
       wrote to it, and creating it here would put it back on the next request. */

}

/*
 * The web app sends no messages to people; messaging belongs to the Android companion app
 * (docs/COMPANION_APP_CHANGES.md). Its only outbound calls are the generic webhooks
 * an administrator registers (ppr_dispatch_webhooks below).
 */

/** Known outbound webhook event names for integrations. */
function ppr_webhook_event_catalog(): array {
    return [
        'workblock.opened',
        'workblock.updated',
        'workblock.closed',
        'workblock.voided',
        'api_key.created',
        'attachment.created',
        'test.ping',
    ];
}

function ppr_upload_dir(): string {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'ppr';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/**
 * Deliver an event to the module's active webhooks subscribed to it. Since 2026-10-13 every delivery goes through
 * inc/module_integrations.php wcc_mi_send(): the URL is checked against loopback, private, link-local and similar
 * addresses on every send, the connection is pinned to the checked address and redirects are not followed. This
 * used to curl any stored URL, and it ran ppr_ensure_schema() on every event.
 */
function ppr_dispatch_webhooks(PDO $pdo, string $event, array $data = []): array {
    require_once __DIR__ . '/module_integrations.php';
    return wcc_mi_dispatch($pdo, 'ppr', $event, $data);
}

/** Parse TIME string to seconds from midnight */
function ppr_time_to_sec(string $t): int {
    $parts = array_map('intval', explode(':', $t));
    $h = $parts[0] ?? 0;
    $m = $parts[1] ?? 0;
    $s = $parts[2] ?? 0;
    return $h * 3600 + $m * 60 + $s;
}

/**
 * Intersection of [blockStart, blockEnd] with break windows on business_date for a shift.
 * Handles breaks that are clock times on that calendar day (and optional midnight cross for shift).
 */
function ppr_break_intersection_seconds(
    DateTimeImmutable $blockStart,
    DateTimeImmutable $blockEnd,
    string $businessDate,
    array $breaks,
    bool $shiftCrossesMidnight = false
): int {
    if ($blockEnd <= $blockStart) return 0;
    $total = 0;
    $day = $businessDate; // Y-m-d
    $nextDay = (new DateTimeImmutable($businessDate . ' 00:00:00'))->modify('+1 day')->format('Y-m-d');

    foreach ($breaks as $br) {
        $bs = ppr_time_to_sec((string)$br['start_time']);
        $be = ppr_time_to_sec((string)$br['end_time']);
        // Break windows as absolute datetimes on business date
        $windows = [];
        if ($be > $bs) {
            $windows[] = [
                new DateTimeImmutable($day . ' ' . substr((string)$br['start_time'], 0, 8)),
                new DateTimeImmutable($day . ' ' . substr((string)$br['end_time'], 0, 8)),
            ];
        } else {
            // Break crosses midnight
            $windows[] = [
                new DateTimeImmutable($day . ' ' . substr((string)$br['start_time'], 0, 8)),
                new DateTimeImmutable($nextDay . ' ' . substr((string)$br['end_time'], 0, 8)),
            ];
        }
        // If shift crosses midnight, also consider break on next calendar day portion
        if ($shiftCrossesMidnight && $be > $bs) {
            $windows[] = [
                new DateTimeImmutable($nextDay . ' ' . substr((string)$br['start_time'], 0, 8)),
                new DateTimeImmutable($nextDay . ' ' . substr((string)$br['end_time'], 0, 8)),
            ];
        }
        foreach ($windows as [$ws, $we]) {
            $is = $blockStart > $ws ? $blockStart : $ws;
            $ie = $blockEnd < $we ? $blockEnd : $we;
            if ($ie > $is) {
                $total += $ie->getTimestamp() - $is->getTimestamp();
            }
        }
    }
    return max(0, $total);
}

function ppr_compute_metrics(
    DateTimeImmutable $start,
    DateTimeImmutable $end,
    float $quantity,
    string $businessDate,
    array $breaks,
    bool $shiftCrossesMidnight = false,
    int $changeoverSeconds = 0
): array {
    $gross = max(0, $end->getTimestamp() - $start->getTimestamp());
    $brk = ppr_break_intersection_seconds($start, $end, $businessDate, $breaks, $shiftCrossesMidnight);
    if ($brk > $gross) $brk = $gross;
    $available = max(0, $gross - $brk); // after scheduled breaks
    $co = max(0, $changeoverSeconds);
    if ($co > $available) $co = $available;
    $net = max(0, $available - $co); // productive run time (excludes CO lost time)
    $uph = null;
    $cycle = null;
    $anomaly = 0;
    $note = null;
    if ($quantity > 0 && $net > 0) {
        $uph = $quantity / ($net / 3600.0);
        $cycle = $net / $quantity;
    } else {
        $anomaly = 1;
        if ($quantity <= 0 && $net > 0) $note = 'Zero quantity';
        elseif ($quantity > 0 && $net <= 0) $note = 'Zero productive net time';
        elseif ($quantity <= 0 && $net <= 0) $note = 'Zero quantity and net time';
    }
    return [
        'gross_seconds' => $gross,
        'break_seconds' => $brk,
        'changeover_seconds' => $co,
        'net_seconds' => $net,
        'uph' => $uph,
        'cycle_seconds' => $cycle,
        'anomaly' => $anomaly,
        'anomaly_note' => $note,
    ];
}

/**
 * PPR's settings, read from app_settings (E10: they were a one-row ppr_meta table).
 *
 * The clamps stay here rather than moving to the store: "a target band is 0..50%" is PPR's
 * knowledge, not the key/value table's, and a value written before a clamp changed must still
 * be read back safely.
 */
function ppr_get_meta(PDO $pdo): array {
    require_once dirname(__DIR__) . '/inc/module_settings.php';
    $row = wcc_module_settings($pdo, 'ppr');
    $band = isset($row['target_band_pct']) ? (float)$row['target_band_pct'] : 5.0;
    if ($band < 0) $band = 0;
    if ($band > 50) $band = 50;
    $maxLog = isset($row['max_log_hours']) ? (int)$row['max_log_hours'] : 8;
    if ($maxLog < 1) $maxLog = 1;
    if ($maxLog > 16) $maxLog = 16;
    return [
        'basePublicUrl' => $row['base_public_url'] ?? '',
        'retentionDays' => (int)($row['retention_days'] ?? 730),
        'targetBandPct' => $band,
        'maxLogHours' => $maxLog,
    ];
}

/** True for an http(s) base URL a report link may start with: scheme, host, optional port and path. */
function ppr_valid_public_base(string $url): bool
{
    return preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~%/\-]*)?$#D', $url) === 1;
}

/** Public origin for report links. Never 127.0.0.1 — phones and other PCs cannot open that. */
function ppr_public_base_url(?array $meta = null): string
{
    if ($meta === null) $meta = ppr_get_meta(ppr_pdo());
    $configured = rtrim(trim((string)($meta['basePublicUrl'] ?? '')), '/');
    if ($configured !== '' && ppr_valid_public_base($configured)
        && !preg_match('#^https?://(localhost|127\.0\.0\.1)(/|:|$)#i', $configured)) {
        return $configured;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if ($host !== '' && !preg_match('/^(localhost|127\.0\.0\.1)(:|$)/i', $host)) {
        return $scheme . '://' . $host;
    }
    $addr = (string)($_SERVER['SERVER_ADDR'] ?? '');
    if ($addr !== '' && !preg_match('/^(127\.|::1)/', $addr)) {
        return $scheme . '://' . $addr;
    }
    /* The last resort used to be a hardcoded LAN address - the plant this
       was first built for. On any other install that sends every report link to a machine
       that does not exist (or worse, one that does). With no configured URL, no usable Host
       header and no routable server address, the only honest answer is the local machine;
       set PPR's public URL in its settings for links other devices can open. 2026-09-16. */
    return 'http://localhost';
}

/** May edit any hour (past, current, future) and anybody's WorkBlock: ppr.supervise (0058; was ppr.users.manage). */
function ppr_user_is_master(?array $user): bool {
    return ppr_user_has_perm($user, 'ppr.supervise');
}

/** Normalize hourStart so '2026-08-24T07:00:00' and '2026-08-24 07:00:00' match. */
function ppr_hour_slot_key(string $hourStart): string {
    $t = strtotime($hourStart);
    return $t ? date('Y-m-d H:i:00', $t) : trim($hourStart);
}

/**
 * Non-master: may edit a slot only if the hour has started (start <= now).
 * Current hour is editable; pure future hours are locked.
 */
function ppr_hour_is_editable_for_user(?array $user, string $hourStart, ?int $nowTs = null): bool {
    if (ppr_user_is_master($user)) return true;
    $ts = $nowTs ?? time();
    $hs = strtotime($hourStart);
    if ($hs === false) return false;
    return $hs <= $ts;
}

/**
 * Band status vs explicit Min–Max UPH range (no ±%).
 * behind: uph < min | on: min ≤ uph ≤ max | above: uph > max | none: no range / no uph
 */
function ppr_band_status(?float $uph, ?float $minUph = null, ?float $maxUph = null, float $legacyBandPct = 5.0): string {
    if ($uph === null) return 'none';
    // New API: min/max range. Callers pass min as 2nd arg and max as 3rd.
    // Legacy: (uph, targetUph, bandPct) where 3rd was float band% — detect if 3rd arg looks like band% used wrongly.
    // Prefer explicit range only.
    $min = $minUph;
    $max = $maxUph;
    if ($min === null && $max === null) return 'none';
    if ($min !== null && $max !== null && $min > $max) {
        $t = $min; $min = $max; $max = $t;
    }
    if ($min !== null && $uph < $min) return 'behind';
    if ($max !== null && $uph > $max) return 'above';
    // Only min set: on if >= min
    // Only max set: on if <= max
    // Both set and within: on
    return 'on';
}

/** Normalize product / snapshot range from row fields. */
function ppr_range_from_fields(?float $min, ?float $max, ?float $legacyTarget = null): array {
    if ($min === null && $max === null && $legacyTarget !== null && $legacyTarget > 0) {
        // Back-compat: single target_uph becomes a point range (still works with Min–Max model)
        return ['min' => $legacyTarget, 'max' => $legacyTarget];
    }
    return ['min' => $min, 'max' => $max];
}

/**
 * Build clock-hour slots from the shift schedule.
 * - Always anchored at shift start (so late openers still get past hours to fill).
 * - Standard window: maxLogHours (default 8), not the full shift length if longer.
 * - Overtime hours extend beyond the standard window (may go past shift end).
 * - Optional endAt clips generation (closed blocks).
 *
 * @return list<array{hourStart:string,hourEnd:string}>
 */
function ppr_build_hour_slots(
    string $businessDate,
    array $shift,
    string $startAt,
    ?string $endAt = null,
    int $maxHours = 8,
    int $overtimeHours = 0
): array {
    $st = substr((string)($shift['start_time'] ?? '00:00:00'), 0, 8);
    $et = substr((string)($shift['end_time'] ?? '23:59:59'), 0, 8);
    $cross = !empty($shift['crosses_midnight']);
    $shiftStart = new DateTimeImmutable($businessDate . ' ' . $st);
    $shiftEnd = new DateTimeImmutable($businessDate . ' ' . $et);
    if ($cross || $shiftEnd <= $shiftStart) {
        $shiftEnd = $shiftEnd->modify('+1 day');
    }

    $maxHours = max(1, min(16, $maxHours));
    $overtimeHours = max(0, min(16, $overtimeHours));

    $blockEnd = null;
    if ($endAt) {
        try {
            $blockEnd = new DateTimeImmutable($endAt);
        } catch (Throwable $e) {
            $blockEnd = null;
        }
    }

    // Clock-hour aligned to shift start (e.g. 06:00 → 06:00–07:00, 07:00–08:00, …)
    $cursor = $shiftStart->setTime((int)$shiftStart->format('H'), 0, 0);
    // If shift starts mid-hour (06:30), include that clock hour from floor
    if ($cursor > $shiftStart) {
        $cursor = $cursor->modify('-1 hour');
    }

    /* The standard window: up to $maxHours, never starting an hour after the shift has ended. Overtime follows right
       after it - past the shift end if need be. Until 2026-10-14 one loop of $maxHours + $overtimeHours stopped at the
       shift end while still inside the standard count, so on a shift shorter than $maxHours (6 h of 8) "add an
       overtime hour" added nothing. A closed block stops generation at its end either way. */
    $slots = [];
    $add = static function () use (&$cursor, &$slots, $blockEnd): bool {
        if ($blockEnd !== null && $cursor >= $blockEnd) { return false; }
        $slotEnd = $cursor->modify('+1 hour');
        $slots[] = ['hourStart' => $cursor->format('Y-m-d H:i:s'), 'hourEnd' => $slotEnd->format('Y-m-d H:i:s')];
        $cursor = $slotEnd;
        return true;
    };
    $closed = false;
    for ($i = 0; $i < $maxHours && $cursor < $shiftEnd; $i++) {
        if (!$add()) { $closed = true; break; }
    }
    for ($i = 0; !$closed && $i < $overtimeHours; $i++) {
        if (!$add()) { break; }
    }

    if (!$slots) {
        // Fallback: at least one hour from shift start
        $slots[] = [
            'hourStart' => $shiftStart->format('Y-m-d H:i:s'),
            'hourEnd' => $shiftStart->modify('+1 hour')->format('Y-m-d H:i:s'),
        ];
    }
    return $slots;
}

/**
 * Normalize hour segments: run | changeover | downtime.
 * Run: quantity = good units; optional scrapQty, reworkQty.
 * Downtime: codeId + durationSec (+ note).
 */
function ppr_normalize_segments($raw, string $defaultProductId = '', string $hourStart = ''): array {
    if (!is_array($raw) || !$raw) {
        return [[
            'type' => 'run',
            'productId' => $defaultProductId,
            'quantity' => null,
            'scrapQty' => null,
            'reworkQty' => null,
        ]];
    }
    $out = [];
    foreach ($raw as $s) {
        if (!is_array($s)) continue;
        $type = strtolower(trim((string)($s['type'] ?? 'run')));
        $isCo = !empty($s['changeover']) || $type === 'changeover';
        $isDt = $type === 'downtime' || $type === 'down';
        if ($isCo) {
            $dur = 0;
            if (isset($s['durationSec']) && $s['durationSec'] !== '' && $s['durationSec'] !== null) {
                $dur = max(0, (int)$s['durationSec']);
            } elseif (isset($s['durationMin']) && $s['durationMin'] !== '' && $s['durationMin'] !== null) {
                $dur = max(0, (int)round((float)$s['durationMin'] * 60));
            }
            $out[] = [
                'type' => 'changeover',
                'durationSec' => $dur,
            ];
            continue;
        }
        if ($isDt) {
            $dur = 0;
            if (isset($s['durationSec']) && $s['durationSec'] !== '' && $s['durationSec'] !== null) {
                $dur = max(0, (int)$s['durationSec']);
            } elseif (isset($s['durationMin']) && $s['durationMin'] !== '' && $s['durationMin'] !== null) {
                $dur = max(0, (int)round((float)$s['durationMin'] * 60));
            }
            $out[] = [
                'type' => 'downtime',
                'codeId' => trim((string)($s['codeId'] ?? $s['code_id'] ?? '')),
                'code' => trim((string)($s['code'] ?? '')),
                'name' => trim((string)($s['name'] ?? $s['codeName'] ?? '')),
                'durationSec' => $dur,
                'note' => trim((string)($s['note'] ?? '')),
            ];
            continue;
        }
        $pid = trim((string)($s['productId'] ?? $s['product_id'] ?? $defaultProductId));
        $qty = null;
        if (array_key_exists('quantity', $s) && $s['quantity'] !== null && $s['quantity'] !== '') {
            $qty = (float)$s['quantity'];
            if ($qty < 0) $qty = 0;
        } elseif (array_key_exists('goodQty', $s) && $s['goodQty'] !== null && $s['goodQty'] !== '') {
            $qty = max(0, (float)$s['goodQty']);
        }
        $scrap = null;
        if (array_key_exists('scrapQty', $s) && $s['scrapQty'] !== null && $s['scrapQty'] !== '') {
            $scrap = max(0, (float)$s['scrapQty']);
        }
        $rework = null;
        if (array_key_exists('reworkQty', $s) && $s['reworkQty'] !== null && $s['reworkQty'] !== '') {
            $rework = max(0, (float)$s['reworkQty']);
        }
        $items = ($scrap !== null && $scrap > 0)
            ? ppr_scrap_items_from_seg($s, $hourStart, false)
            : [];
        $itemSum = 0.0;
        foreach ($items as $it) $itemSum += (float)$it['qty'];
        if ($itemSum > 0) $scrap = $itemSum;
        $out[] = [
            'type' => 'run',
            'productId' => $pid,
            'quantity' => $qty,
            'scrapQty' => $scrap,
            'reworkQty' => $rework,
            'scrapCodeId' => ($scrap !== null && $scrap > 0) ? trim((string)($s['scrapCodeId'] ?? ($items[0]['codeId'] ?? ''))) : '',
            'scrapNote' => ($scrap !== null && $scrap > 0) ? trim((string)($s['scrapNote'] ?? ($items[0]['note'] ?? ''))) : '',
            'scrapItems' => $items,
        ];
    }
    if (!$out) {
        $out[] = ['type' => 'run', 'productId' => $defaultProductId, 'quantity' => null, 'scrapQty' => null, 'reworkQty' => null];
    }
    return $out;
}

/** Lift legacy hour {productId, quantity, productChanged} into segments. */
function ppr_hour_segments_from_raw(array $h, string $defaultProductId = ''): array {
    if (!empty($h['segments']) && is_array($h['segments'])) {
        return ppr_normalize_segments($h['segments'], $defaultProductId, (string)($h['hourStart'] ?? ''));
    }
    $pid = trim((string)($h['productId'] ?? $h['product_id'] ?? $defaultProductId));
    $qty = null;
    if (array_key_exists('quantity', $h) && $h['quantity'] !== null && $h['quantity'] !== '') {
        $qty = (float)$h['quantity'];
    }
    $segs = [['type' => 'run', 'productId' => $pid ?: $defaultProductId, 'quantity' => $qty]];
    // Legacy productChanged alone: keep flag on hour; no synthetic CO duration
    return $segs;
}

/**
 * Seed hours array for a new WorkBlock (with multi-segment support).
 */
function ppr_seed_hours(
    string $businessDate,
    array $shift,
    string $startAt,
    string $primaryProductId,
    ?float $blockMinUph,
    ?float $blockMaxUph,
    array $breaks,
    ?string $endAt = null,
    ?array $existingHours = null,
    array $productRangeMap = [],
    int $maxHours = 8,
    int $overtimeHours = 0
): array {
    $slots = ppr_build_hour_slots($businessDate, $shift, $startAt, $endAt, $maxHours, $overtimeHours);
    $byKey = [];
    if (is_array($existingHours)) {
        foreach ($existingHours as $h) {
            if (!is_array($h)) continue;
            $k = (string)($h['hourStart'] ?? '');
            if ($k !== '') $byKey[$k] = $h;
        }
    }
    $hours = [];
    foreach ($slots as $slot) {
        $k = $slot['hourStart'];
        $prev = $byKey[$k] ?? null;
        $defaultPid = $primaryProductId;
        if ($prev) {
            $segs0 = ppr_hour_segments_from_raw($prev, $primaryProductId);
            foreach ($segs0 as $s) {
                if (($s['type'] ?? '') === 'run' && !empty($s['productId'])) {
                    $defaultPid = $s['productId'];
                    break;
                }
            }
        }
        $note = '';
        $flag = 'none';
        if ($prev) {
            $note = trim((string)($prev['note'] ?? $prev['hourNote'] ?? ''));
            $flag = strtolower(trim((string)($prev['flag'] ?? $prev['flagSeverity'] ?? 'none')));
            if (!in_array($flag, ['none', 'info', 'warn', 'critical'], true)) $flag = 'none';
        }
        $hours[] = [
            'hourStart' => $slot['hourStart'],
            'hourEnd' => $slot['hourEnd'],
            'segments' => $prev
                ? ppr_hour_segments_from_raw($prev, $defaultPid ?: $primaryProductId)
                : [['type' => 'run', 'productId' => $primaryProductId, 'quantity' => null, 'scrapQty' => null, 'reworkQty' => null]],
            'note' => $note,
            'flag' => $flag,
            'backfilled' => $prev ? !empty($prev['backfilled']) : false,
            'filledAt' => $prev ? ($prev['filledAt'] ?? $prev['filled_at'] ?? null) : null,
        ];
    }
    return ppr_recompute_hours(
        $hours, $startAt, $endAt, $businessDate, $breaks,
        !empty($shift['crosses_midnight']), $blockMinUph, $blockMaxUph, $productRangeMap
    );
}

/**
 * An hour's time inside a block: [gross, break, working] seconds, from the block's start on and up to its end when it has
 * one. The figures (ppr_recompute_hours) and the refusal of stops that do not fit (ppr_logs_hour_over) both ask this.
 *
 * @param list<array<string,mixed>> $breaks
 * @return array{0:int,1:int,2:int}
 */
function ppr_hour_working_seconds(DateTimeImmutable $slotStart, DateTimeImmutable $slotEnd, DateTimeImmutable $blockStart, ?DateTimeImmutable $blockEnd, string $businessDate, array $breaks, bool $cross): array
{
    $from = $slotStart > $blockStart ? $slotStart : $blockStart;
    $to = $blockEnd !== null && $blockEnd < $slotEnd ? $blockEnd : $slotEnd;
    if ($to <= $from) {
        return [0, 0, 0];
    }
    $gross = $to->getTimestamp() - $from->getTimestamp();
    $brk = min($gross, ppr_break_intersection_seconds($from, $to, $businessDate, $breaks, $cross));
    return [$gross, $brk, $gross - $brk];
}
/**
 * Recompute net/uph/cycle/band for each hour (segments + CO lost time).
 * $productRangeMap: productId => ['min'=>?float,'max'=>?float]
 *
 * Hourly UPH is always per-hour (never block average).
 * $closed=false (open WorkBlock): each hour uses the full clock-hour window
 *   (clipped only by WorkBlock start), so same qty → same UPH across hours.
 * $closed=true: clip last hour by real Finished-at (partial hour on close).
 */
function ppr_recompute_hours(
    array $hours,
    string $blockStartAt,
    ?string $blockEndAt,
    string $businessDate,
    array $breaks,
    bool $shiftCrossesMidnight,
    ?float $blockMinUph,
    ?float $blockMaxUph,
    array $productRangeMap = [],
    bool $closed = false
): array {
    try {
        $blockStart = new DateTimeImmutable($blockStartAt);
    } catch (Throwable $e) {
        $blockStart = new DateTimeImmutable('now');
    }
    $blockEnd = null;
    if ($closed && $blockEndAt) {
        try {
            $blockEnd = new DateTimeImmutable($blockEndAt);
        } catch (Throwable $e) {
            $blockEnd = null;
        }
    }

    $out = [];
    $prevRunPid = null;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        $hs = (string)($h['hourStart'] ?? '');
        $he = (string)($h['hourEnd'] ?? '');
        if ($hs === '' || $he === '') continue;
        try {
            $slotStart = new DateTimeImmutable($hs);
            $slotEnd = new DateTimeImmutable($he);
        } catch (Throwable $e) {
            continue;
        }
        // Per-hour window for Hourly UPH:
        // - always start at max(slotStart, blockStart)
        // - end at slotEnd while open (full hour)
        // - end at min(slotEnd, finishedAt) when closed
        [$gross, $brk, $available] = ppr_hour_working_seconds($slotStart, $slotEnd, $blockStart, $blockEnd, $businessDate, $breaks, $shiftCrossesMidnight);

        $defaultPid = trim((string)($h['productId'] ?? $h['product_id'] ?? ''));
        $segments = ppr_hour_segments_from_raw($h, $defaultPid);
        $coSec = 0;
        $dtSec = 0;
        $goodSum = 0.0;
        $scrapSum = 0.0;
        $reworkSum = 0.0;
        $hasGood = false;
        $runPids = [];
        $enrichedSegs = [];
        foreach ($segments as $s) {
            $stype = $s['type'] ?? 'run';
            if ($stype === 'changeover') {
                $dur = (int)($s['durationSec'] ?? 0);
                $coSec += max(0, $dur);
                $enrichedSegs[] = [
                    'type' => 'changeover',
                    'durationSec' => max(0, $dur),
                ];
                continue;
            }
            if ($stype === 'downtime') {
                $dur = (int)($s['durationSec'] ?? 0);
                $dtSec += max(0, $dur);
                $enrichedSegs[] = [
                    'type' => 'downtime',
                    'codeId' => (string)($s['codeId'] ?? ''),
                    'code' => (string)($s['code'] ?? ''),
                    'name' => (string)($s['name'] ?? ''),
                    'durationSec' => max(0, $dur),
                    'note' => (string)($s['note'] ?? ''),
                ];
                continue;
            }
            $pid = trim((string)($s['productId'] ?? ''));
            $q = $s['quantity'] ?? null;
            $sc = $s['scrapQty'] ?? null;
            $rw = $s['reworkQty'] ?? null;
            if ($q !== null && $q !== '') {
                $hasGood = true;
                $goodSum += (float)$q;
            }
            if ($sc !== null && $sc !== '') $scrapSum += (float)$sc;
            if ($rw !== null && $rw !== '') $reworkSum += (float)$rw;
            if ($pid !== '') $runPids[] = $pid;
            $scrapQtyN = ($sc === null || $sc === '') ? null : (float)$sc;
            $hs = (string)($h['hourStart'] ?? '');
            $scrapItems = ($scrapQtyN !== null && $scrapQtyN > 0) ? ppr_scrap_items_from_seg($s, $hs) : [];
            $itemSum = 0.0;
            foreach ($scrapItems as $it) $itemSum += (float)$it['qty'];
            if ($itemSum > 0) $scrapQtyN = $itemSum;
            $enrichedSegs[] = [
                'type' => 'run',
                'productId' => $pid,
                'quantity' => ($q === null || $q === '') ? null : (float)$q,
                'scrapQty' => $scrapQtyN,
                'reworkQty' => ($rw === null || $rw === '') ? null : (float)$rw,
                'scrapCodeId' => ($scrapQtyN !== null && $scrapQtyN > 0) ? trim((string)($s['scrapCodeId'] ?? ($scrapItems[0]['codeId'] ?? ''))) : '',
                'scrapNote' => ($scrapQtyN !== null && $scrapQtyN > 0) ? trim((string)($s['scrapNote'] ?? ($scrapItems[0]['note'] ?? ''))) : '',
                'scrapItems' => $scrapItems,
            ];
        }
        $lost = $coSec + $dtSec;
        if ($lost > $available) {
            // Prefer keeping CO, then cap downtime
            if ($coSec > $available) {
                $coSec = $available;
                $dtSec = 0;
            } else {
                $dtSec = max(0, $available - $coSec);
            }
        }
        $net = max(0, $available - $coSec - $dtSec); // productive run time
        $qty = $hasGood ? $goodSum : null; // good units drive UPH
        $scrap = $scrapSum > 0 || $hasGood ? $scrapSum : null;
        $rework = $reworkSum > 0 || $hasGood ? $reworkSum : null;
        // Primary product = last run segment
        $pid = $defaultPid;
        for ($i = count($enrichedSegs) - 1; $i >= 0; $i--) {
            if (($enrichedSegs[$i]['type'] ?? '') === 'run' && !empty($enrichedSegs[$i]['productId'])) {
                $pid = $enrichedSegs[$i]['productId'];
                break;
            }
        }
        $uniqueRuns = array_values(array_unique(array_filter($runPids)));
        $productChanged = count($uniqueRuns) > 1
            || ($prevRunPid !== null && $pid !== '' && $pid !== $prevRunPid)
            || $coSec > 0
            || count(array_filter($enrichedSegs, fn($x) => ($x['type'] ?? '') === 'changeover')) > 0;

        $uph = null;
        $cycle = null;
        if ($qty !== null && $qty > 0 && $net > 0) {
            $uph = $qty / ($net / 3600.0);
            $cycle = $net / $qty;
        } elseif ($qty !== null && $qty === 0.0) {
            $uph = 0.0;
        }

        $minU = $blockMinUph;
        $maxU = $blockMaxUph;
        if ($pid !== '' && isset($productRangeMap[$pid]) && is_array($productRangeMap[$pid])) {
            $r = $productRangeMap[$pid];
            if (array_key_exists('min', $r) && $r['min'] !== null && $r['min'] !== '') $minU = (float)$r['min'];
            if (array_key_exists('max', $r) && $r['max'] !== null && $r['max'] !== '') $maxU = (float)$r['max'];
        }
        $mid = null;
        if ($minU !== null && $maxU !== null) $mid = ($minU + $maxU) / 2.0;
        elseif ($minU !== null) $mid = $minU;
        elseif ($maxU !== null) $mid = $maxU;
        $pct = null;
        if ($uph !== null && $mid !== null && $mid > 0) {
            $pct = ($uph / $mid) * 100.0;
        }
        $band = ($qty === null) ? 'none' : ppr_band_status($uph, $minU, $maxU);

        $note = trim((string)($h['note'] ?? $h['hourNote'] ?? ''));
        $flag = strtolower(trim((string)($h['flag'] ?? $h['flagSeverity'] ?? 'none')));
        if (!in_array($flag, ['none', 'info', 'warn', 'critical'], true)) $flag = 'none';
        if ($band === 'behind' && $flag === 'none') $flag = 'warn';

        $hourGood = $hasGood ? $goodSum : null;
        $hourScrap = ($scrapSum > 0 || $hasGood) ? $scrapSum : null;
        $totalProduced = ($hourGood !== null ? $hourGood : 0) + ($hourScrap !== null ? $hourScrap : 0);
        $quality = null;
        if ($totalProduced > 0 && $hourGood !== null) {
            $quality = $hourGood / $totalProduced;
        }

        $out[] = [
            'hourStart' => $hs,
            'hourEnd' => $he,
            'segments' => $enrichedSegs,
            'productId' => $pid,
            'productIds' => $uniqueRuns,
            'productChanged' => $productChanged,
            'quantity' => $qty,
            'goodQuantity' => $hourGood,
            'scrapQuantity' => $hourScrap,
            'reworkQuantity' => ($reworkSum > 0 || $hasGood) ? $reworkSum : null,
            'grossSeconds' => $gross,
            'breakSeconds' => $brk,
            'changeoverSeconds' => $coSec,
            'downtimeSeconds' => $dtSec,
            'availableSeconds' => $available,
            'netSeconds' => $net,
            'uph' => $uph,
            'cycleSeconds' => $cycle,
            'quality' => $quality,
            'targetUphMin' => $minU,
            'targetUphMax' => $maxU,
            'targetUph' => $mid,
            'pctOfTarget' => $pct,
            'band' => $band,
            'note' => $note,
            'flag' => $flag,
            'backfilled' => !empty($h['backfilled']),
            'filledAt' => $h['filledAt'] ?? $h['filled_at'] ?? null,
        ];
        if ($pid !== '') $prevRunPid = $pid;
    }
    return $out;
}

/** Aggregate good/scrap/rework/downtime + lightweight OEE for a WorkBlock. */
function ppr_block_quality_and_oee(array $hours, ?float $idealUph = null, ?float $idealCycleSec = null): array {
    $good = 0.0;
    $scrap = 0.0;
    $rework = 0.0;
    $dt = 0;
    $co = 0;
    $available = 0;
    $net = 0;
    $hasAny = false;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        if (isset($h['goodQuantity']) && $h['goodQuantity'] !== null) {
            $good += (float)$h['goodQuantity'];
            $hasAny = true;
        } elseif (isset($h['quantity']) && $h['quantity'] !== null && $h['quantity'] !== '') {
            $good += (float)$h['quantity'];
            $hasAny = true;
        }
        if (isset($h['scrapQuantity']) && $h['scrapQuantity'] !== null) {
            $scrap += (float)$h['scrapQuantity'];
        }
        if (isset($h['reworkQuantity']) && $h['reworkQuantity'] !== null) {
            $rework += (float)$h['reworkQuantity'];
        }
        $dt += (int)($h['downtimeSeconds'] ?? 0);
        $co += (int)($h['changeoverSeconds'] ?? 0);
        $available += (int)($h['availableSeconds'] ?? 0);
        $net += (int)($h['netSeconds'] ?? 0);
    }
    $total = $good + $scrap;
    $quality = $total > 0 ? max(0.0, min(1.0, $good / $total)) : null;
    // A = productive net / available (available already excludes breaks; net excludes CHO + DT)
    $availability = ($available > 0) ? max(0.0, min(1.0, $net / $available)) : null;
    // P = actual output rate (good+scrap) vs ideal. Cap at 100% — extra speed is UPH, not OEE.
    $performance = null;
    if ($net > 0 && $total > 0) {
        $actualUph = $total / ($net / 3600.0);
        if ($idealUph !== null && $idealUph > 0) {
            $performance = min(1.0, $actualUph / $idealUph);
        } elseif ($idealCycleSec !== null && $idealCycleSec > 0) {
            $idealOut = $net / $idealCycleSec;
            $performance = $idealOut > 0 ? min(1.0, $total / $idealOut) : null;
        } else {
            $performance = 1.0;
        }
    }
    $oee = null;
    if ($availability !== null && $performance !== null && $quality !== null) {
        $oee = min(1.0, $availability * $performance * $quality);
    }
    return [
        'goodQuantity' => $hasAny ? $good : null,
        'scrapQuantity' => ($scrap > 0 || $hasAny) ? $scrap : null,
        'reworkQuantity' => ($rework > 0 || $hasAny) ? $rework : null,
        'downtimeSeconds' => $dt,
        'changeoverSeconds' => $co,
        'availableSeconds' => $available,
        'netSeconds' => $net,
        'oeeAvailability' => $availability,
        'oeePerformance' => $performance,
        'oeeQuality' => $quality,
        'oee' => $oee,
    ];
}

/*
 * OP-49 - the OEE of a RUNNING WorkBlock (David 2026-10-14): "A running block's OEE counts LOGGED HOURS ONLY. An hour
 * not yet filled in is left out, even if it has passed." Until then an open block's hour rows each counted a full hour
 * - the hours still ahead included - so performance was divided by run time that had not happened (a test block showed
 * 74 % while running and was stored as 95 % at close with the same 331 parts).
 *
 * The hours a running block's OEE counts: those with an entry (ppr_hour_has_entry() - the Hour board's own notion: good
 * quantity entered, scrap, downtime or changeover, or a note) that have begun by the cut. The hour in progress counts
 * up to the cut, an hour not begun yet (one a supervisor filled in ahead) not at all - exactly what closing at the cut
 * would keep and store (ppr_build_hour_slots stops at the end, ppr_recompute_hours $closed clips the last hour), so for
 * a block whose hours are all logged the running figure is the figure closing at that moment stores. Only availability,
 * performance, quality and OEE follow this rule; the hour rows (their UPH and band) and the block's sums do not change.
 * js/ppr-logging.js computeBlock() mirrors it while somebody types.
 */

/**
 * The moment a running block's OEE is cut at: now, or the block's Finished-at when one is set and earlier, or the
 * moment it stopped running (an exception snapshot: when it was set aside) when that is earlier. Server clock.
 */
function ppr_running_block_cut(?string $endAt = null, ?string $stoppedAt = null, ?int $now = null): string
{
    $cut = $now ?? time();
    foreach ([$endAt, $stoppedAt] as $t) {
        $t = trim((string)$t);
        if ($t === '') continue;
        $ts = strtotime($t);
        if ($ts !== false && $ts < $cut) $cut = $ts;
    }
    return date('Y-m-d H:i:s', $cut);
}

/**
 * The hours of a running block its OEE counts (see above), each recomputed as closing at $cutAt would recompute it.
 *
 * @param list<array<string,mixed>> $hours the block's hours (stored or freshly recomputed)
 * @param list<array<string,mixed>> $breaks the shift's ppr_breaks rows
 * @return list<array<string,mixed>>
 */
function ppr_running_block_oee_hours(array $hours, string $blockStartAt, string $cutAt, string $businessDate, array $breaks, bool $shiftCrossesMidnight): array
{
    $cut = strtotime($cutAt);
    if ($cut === false) return [];
    $keep = [];
    foreach ($hours as $h) {
        if (!is_array($h) || !ppr_hour_has_entry($h)) continue;
        $hs = strtotime((string)($h['hourStart'] ?? ''));
        if ($hs === false || $hs >= $cut) continue;
        $keep[] = $h;
    }
    if (!$keep) return [];
    return ppr_recompute_hours($keep, $blockStartAt, $cutAt, $businessDate, $breaks, $shiftCrossesMidnight, null, null, [], true);
}

/**
 * A running block's availability, performance, quality and OEE (the four keys ppr_block_quality_and_oee() answers
 * them under), by the rule above. Callers keep ppr_block_quality_and_oee() for the block's sums and take these four.
 *
 * @param list<array<string,mixed>> $hours
 * @param list<array<string,mixed>> $breaks
 * @return array{oeeAvailability:?float,oeePerformance:?float,oeeQuality:?float,oee:?float}
 */
function ppr_running_block_oee(array $hours, ?float $idealUph, string $blockStartAt, string $cutAt, string $businessDate, array $breaks, bool $shiftCrossesMidnight): array
{
    $qo = ppr_block_quality_and_oee(ppr_running_block_oee_hours($hours, $blockStartAt, $cutAt, $businessDate, $breaks, $shiftCrossesMidnight), $idealUph, null);
    return [
        'oeeAvailability' => $qo['oeeAvailability'],
        'oeePerformance' => $qo['oeePerformance'],
        'oeeQuality' => $qo['oeeQuality'],
        'oee' => $qo['oee'],
    ];
}

/*
 * OP-62 - the PACE of a RUNNING WorkBlock (David 2026-10-15): the OP-49 rule applied to the pace too. Until then a
 * running block's parts per hour (and its Below / On / Above band) counted every part logged in the block, the hours a
 * supervisor filled in ahead too, and divided by the time run so far minus ALL logged downtime, the downtime entered
 * for those future hours included: 90 parts and a 10-minute stop filled in for the next hour, 10 min 10 s after the
 * start, left 10 s of run time and showed 32,400 per hour, "Above target".
 *
 * The pace counts exactly the hours the OEE beside it counts - ppr_running_block_oee_hours(), the same filter, not a
 * copy: begun by the cut AND filled in, the hour in progress recomputed up to the cut. Its parts, its stops AND its run
 * time all come from those hours; an hour nobody filled in is left out even when it has passed, as the OEE leaves it
 * out (OP-49: "counts logged hours only. An hour not yet filled in is left out, even if it has passed"). A running block
 * with no such hour has no pace yet ("Not measured yet"). With every begun hour filled in it is the pace closing at the
 * cut stores; with an unfilled past hour it is not - closing counts that hour as time without parts - the same,
 * deliberate, difference as the OEE's. A closed block keeps what closing stored; nothing here reads or writes one.
 * js/ppr-logging.js computeBlock() mirrors it while somebody types.
 */

/**
 * A running block's pace by the rule above, cut at $cutAt (ppr_running_block_cut()), in ppr_compute_metrics()'s keys:
 * gross / break / net seconds summed over the counted hours, changeover_seconds = their changeovers + stops, uph = their
 * good parts per hour of their run time, cycle_seconds, anomaly (+ note) when there is no part or no run time.
 *
 * @param list<array<string,mixed>> $hours the block's hours (stored or freshly recomputed)
 * @param list<array<string,mixed>> $breaks the shift's ppr_breaks rows
 * @return array<string,mixed>
 */
function ppr_running_block_pace(array $hours, string $blockStartAt, string $cutAt, string $businessDate, array $breaks, bool $shiftCrossesMidnight): array
{
    $gross = 0;
    $brk = 0;
    $lost = 0;
    $net = 0;
    $kept = ppr_running_block_oee_hours($hours, $blockStartAt, $cutAt, $businessDate, $breaks, $shiftCrossesMidnight);
    foreach ($kept as $h) {
        $gross += (int)($h['grossSeconds'] ?? 0);
        $brk += (int)($h['breakSeconds'] ?? 0);
        $lost += (int)($h['changeoverSeconds'] ?? 0) + (int)($h['downtimeSeconds'] ?? 0);
        $net += (int)($h['netSeconds'] ?? 0);
    }
    $qty = ppr_hours_total_qty($kept);
    $uph = ($qty > 0 && $net > 0) ? $qty / ($net / 3600.0) : null;
    $note = null;
    if ($uph === null) {
        $note = $qty > 0 ? 'Zero productive net time' : ($net > 0 ? 'Zero quantity' : 'Zero quantity and net time');
    }
    return [
        'gross_seconds' => $gross,
        'break_seconds' => $brk,
        'changeover_seconds' => $lost,
        'net_seconds' => $net,
        'uph' => $uph,
        'cycle_seconds' => $uph !== null ? $net / $qty : null,
        'anomaly' => $uph === null ? 1 : 0,
        'anomaly_note' => $note,
    ];
}

/**
 * The running-block OEE of a stored WorkBlock row (DB shape) whose status is still 'open' - for code that rebuilds a
 * block's OEE from its stored hours (the shift report: a block set aside as an exception while it ran). Cut at the
 * row's Finished-at or the moment it was set aside (_archived_at, ppr_exception_as_production_row), else now.
 *
 * @param list<array<string,mixed>> $hours
 * @return array{oeeAvailability:?float,oeePerformance:?float,oeeQuality:?float,oee:?float}
 */
function ppr_running_row_oee(PDO $pdo, array $row, array $hours, ?float $idealUph): array
{
    [$shift, $breaks] = ppr_running_row_shift($pdo, (string)($row['shift_id'] ?? ''));
    return ppr_running_block_oee(
        $hours,
        $idealUph,
        (string)($row['start_at'] ?? ''),
        ppr_running_block_cut(isset($row['end_at']) ? (string)$row['end_at'] : null, isset($row['_archived_at']) ? (string)$row['_archived_at'] : null),
        (string)($row['business_date'] ?? ''),
        $breaks,
        !empty($shift['crosses_midnight'])
    );
}

/**
 * The shift row and its breaks for ppr_running_row_oee() / ppr_running_row_pace(), once per shift and request.
 *
 * @return array{0:array<string,mixed>,1:list<array<string,mixed>>}
 */
function ppr_running_row_shift(PDO $pdo, string $shiftId): array
{
    static $byShift = [];
    if (!isset($byShift[$shiftId])) {
        $s = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
        $s->execute([$shiftId]);
        $b = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ?');
        $b->execute([$shiftId]);
        $byShift[$shiftId] = [$s->fetch() ?: [], $b->fetchAll()];
    }
    return $byShift[$shiftId];
}

/**
 * OP-62: the running-block pace of a stored WorkBlock row (DB shape) whose status is still 'open' - for code that
 * rebuilds a block's figures from its stored hours (the shift report and the export: a block set aside as an exception
 * while it ran, or one still running). ppr_running_block_pace() over its stored hours at the cut ppr_running_row_oee()
 * uses (its Finished-at or the moment it was set aside, else now), plus the good parts and scrap of the same counted
 * hours, for a report's quality / performance basis. No counted hour: no pace, no run time, no parts.
 *
 * @param list<array<string,mixed>> $hours
 * @return array<string,mixed> ppr_running_block_pace()'s keys + good_quantity, scrap_quantity (floats)
 */
function ppr_running_row_pace(PDO $pdo, array $row, array $hours): array
{
    [$shift, $breaks] = ppr_running_row_shift($pdo, (string)($row['shift_id'] ?? ''));
    $start = (string)($row['start_at'] ?? '');
    $cut = ppr_running_block_cut(isset($row['end_at']) ? (string)$row['end_at'] : null, isset($row['_archived_at']) ? (string)$row['_archived_at'] : null);
    $day = (string)($row['business_date'] ?? '');
    $cross = !empty($shift['crosses_midnight']);
    $qo = ppr_block_quality_and_oee(ppr_running_block_oee_hours($hours, $start, $cut, $day, $breaks, $cross));
    return ppr_running_block_pace($hours, $start, $cut, $day, $breaks, $cross)
        + ['good_quantity' => (float)($qo['goodQuantity'] ?? 0), 'scrap_quantity' => (float)($qo['scrapQuantity'] ?? 0)];
}

function ppr_hours_downtime_seconds(array $hours): int {
    $s = 0;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        if (isset($h['downtimeSeconds'])) {
            $s += (int)$h['downtimeSeconds'];
            continue;
        }
        foreach (($h['segments'] ?? []) as $seg) {
            if (is_array($seg) && (($seg['type'] ?? '') === 'downtime')) {
                $s += max(0, (int)($seg['durationSec'] ?? 0));
            }
        }
    }
    return $s;
}

/** Pareto of downtime by code across hours. */
function ppr_hours_downtime_pareto(array $hours): array {
    $by = [];
    foreach ($hours as $h) {
        if (!is_array($h) || empty($h['segments'])) continue;
        foreach ($h['segments'] as $seg) {
            if (!is_array($seg) || ($seg['type'] ?? '') !== 'downtime') continue;
            $key = (string)($seg['codeId'] ?: $seg['code'] ?: $seg['name'] ?: 'other');
            if (!isset($by[$key])) {
                $by[$key] = [
                    'codeId' => (string)($seg['codeId'] ?? ''),
                    'code' => (string)($seg['code'] ?? ''),
                    'name' => (string)($seg['name'] ?: $seg['code'] ?: 'Other'),
                    'seconds' => 0,
                    'count' => 0,
                ];
            }
            $by[$key]['seconds'] += max(0, (int)($seg['durationSec'] ?? 0));
            $by[$key]['count']++;
        }
    }
    $list = array_values($by);
    usort($list, fn($a, $b) => $b['seconds'] <=> $a['seconds']);
    return $list;
}

/** Good qty keyed by productId from a production_logs row (hours first, else block product). */
function ppr_log_good_by_product(array $r): array
{
    $hours = ppr_jdec($r['hours_json'] ?? null, []);
    $by = [];
    $fromHours = false;
    if (is_array($hours)) {
        foreach ($hours as $h) {
            if (!is_array($h)) continue;
            $segs = ppr_hour_segments_from_raw($h, (string)($r['product_id'] ?? ''));
            foreach ($segs as $seg) {
                if (($seg['type'] ?? 'run') !== 'run') continue;
                $pid = trim((string)($seg['productId'] ?? ''));
                if ($pid === '') continue;
                if ($seg['quantity'] === null || $seg['quantity'] === '') continue;
                $fromHours = true;
                $by[$pid] = ($by[$pid] ?? 0.0) + (float)$seg['quantity'];
            }
        }
    }
    if ($fromHours) return $by;
    $pid = trim((string)($r['product_id'] ?? ''));
    if ($pid === '') return [];
    $good = $r['good_quantity'] ?? $r['quantity'] ?? 0;
    return [$pid => (float)$good];
}

/** Keep ppr_shift_plans as first-PN rollup so Logging Plan qty still has a line total. */
function ppr_schedule_rollup_line(PDO $pdo, string $date, string $shiftId, string $lineId, array $actor): void
{
    $st = $pdo->prepare('SELECT product_id, expected_qty FROM ppr_schedule_rows
        WHERE business_date=? AND shift_id=? AND line_id=? ORDER BY sort_order ASC, product_id ASC LIMIT 1');
    $st->execute([$date, $shiftId, $lineId]);
    $row = $st->fetch();
    if (!$row) {
        $pdo->prepare('DELETE FROM ppr_shift_plans WHERE business_date=? AND shift_id=? AND line_id=?')
            ->execute([$date, $shiftId, $lineId]);
        return;
    }
    $now = date('c');
    $pdo->prepare('INSERT INTO ppr_shift_plans
        (business_date, shift_id, line_id, plan_quantity, product_id, notes, updated_by, updated_by_name, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE plan_quantity=VALUES(plan_quantity), product_id=VALUES(product_id),
            updated_by=VALUES(updated_by), updated_by_name=VALUES(updated_by_name), updated_at=VALUES(updated_at)')
        ->execute([
            $date, $shiftId, $lineId,
            (float)$row['expected_qty'],
            $row['product_id'],
            null,
            $actor['id'] ?? null,
            $actor['displayName'] ?? $actor['username'] ?? '',
            $now,
        ]);
}

/**
 * Planner vs closed-good status for one line × shift.
 * Blue/upcoming = saved plan and no closed good yet (any calendar date; not shift-clock).
 */
function ppr_sched_grain_status(array $expByPn, array $goodByPn, string $source): string
{
    $source = $source === 'retro' ? 'retro' : ($source === 'unsked' ? 'unsked' : 'planner');
    $goodSum = 0.0;
    foreach ($goodByPn as $g) $goodSum += (float)$g;
    $hasGood = $goodSum > 0;
    $hasPlan = $expByPn !== [];

    if (!$hasPlan) {
        if ($source === 'retro' || $hasGood) return $source === 'retro' ? 'retro' : 'unsked';
        return 'empty';
    }
    if ($source === 'retro') return 'retro';
    if (!$hasGood) return 'upcoming';

    $hit = 0;
    $mismatch = 0;
    $pending = 0;
    foreach ($expByPn as $pid => $exp) {
        $exp = (float)$exp;
        if ($exp <= 0) continue;
        $g = (float)($goodByPn[$pid] ?? 0);
        if ($g >= $exp) $hit++;
        elseif ($g > 0) $mismatch++;
        else $pending++;
    }
    $extra = false;
    foreach ($goodByPn as $pid => $g) {
        if ((float)$g > 0 && !array_key_exists($pid, $expByPn)) {
            $extra = true;
            break;
        }
    }
    $n = $hit + $mismatch + $pending;
    if ($n === 0) return $hasGood ? 'mismatch' : 'upcoming';
    if ($extra) return $hit > 0 ? 'part_mismatch' : 'mismatch';
    if ($hit === $n) return 'hit';
    if ($hit > 0 && $mismatch > 0) return 'part_mismatch';
    if ($hit > 0 && $pending > 0) return 'part_hit';
    if ($mismatch > 0) return 'mismatch';
    return 'upcoming';
}

/** Day icon from per-line statuses. Empty lines do not paint the whole day red. */
function ppr_sched_day_dominant(array $lineStatuses): string
{
    $set = [];
    foreach ($lineStatuses as $st) {
        if ($st === '' || $st === 'off') continue;
        $set[$st] = true;
    }
    if (!$set) return 'empty';
    $onPlan = isset($set['hit']) || isset($set['part_hit']);
    $unsked = isset($set['retro']) || isset($set['unsked']);
    if ($onPlan && $unsked) return 'mixed';
    if (isset($set['part_mismatch']) || (isset($set['hit']) && isset($set['mismatch'])) || (isset($set['part_hit']) && isset($set['mismatch']))) {
        return 'part_mismatch';
    }
    if (isset($set['mismatch']) && !isset($set['hit']) && !isset($set['part_hit'])) return 'mismatch';
    if (isset($set['part_hit']) || (isset($set['hit']) && isset($set['upcoming']))) return 'part_hit';
    if (isset($set['hit']) && !isset($set['upcoming'])) return 'hit';
    if (isset($set['upcoming'])) return 'upcoming';
    if (isset($set['retro']) || isset($set['unsked'])) return isset($set['retro']) ? 'retro' : 'unsked';
    return 'empty';
}

/**
 * Plan + closed actuals + which lines run, for a date window. on: [date][shift_id][line_id] => true.
 * @return array{exp:array,src:array,good:array,on:array}
 */
function ppr_sched_window_plan_actuals(PDO $pdo, string $from, string $to, array $lineIds, array $shiftIds): array
{
    $exp = [];
    $src = [];
    $good = [];
    $on = [];
    if (!$lineIds || !$shiftIds) return ['exp' => $exp, 'src' => $src, 'good' => $good, 'on' => $on];
    $phL = implode(',', array_fill(0, count($lineIds), '?'));
    $phS = implode(',', array_fill(0, count($shiftIds), '?'));
    $st = $pdo->prepare(
        "SELECT business_date, shift_id, line_id, product_id, expected_qty, COALESCE(source,'planner') AS source
         FROM ppr_schedule_rows
         WHERE business_date BETWEEN ? AND ?
           AND line_id IN ($phL) AND shift_id IN ($phS)"
    );
    $st->execute(array_merge([$from, $to], $lineIds, $shiftIds));
    foreach ($st->fetchAll() as $r) {
        $d = (string)$r['business_date'];
        $lid = (string)$r['line_id'];
        $sid = (string)$r['shift_id'];
        $pid = (string)$r['product_id'];
        $exp[$d][$lid][$sid][$pid] = (float)$r['expected_qty'];
        $rowSrc = ((string)$r['source'] === 'retro') ? 'retro' : 'planner';
        if (!isset($src[$d][$lid][$sid]) || $rowSrc === 'planner') {
            $src[$d][$lid][$sid] = $rowSrc;
        }
    }
    $lg = $pdo->prepare(
        "SELECT * FROM ppr_production_logs
         WHERE voided=0 AND status='closed' AND business_date BETWEEN ? AND ?
           AND line_id IN ($phL) AND shift_id IN ($phS)"
    );
    $lg->execute(array_merge([$from, $to], $lineIds, $shiftIds));
    foreach ($lg->fetchAll() as $r) {
        $d = (string)$r['business_date'];
        $lid = (string)$r['line_id'];
        $sid = (string)$r['shift_id'];
        foreach (ppr_log_good_by_product($r) as $pid => $g) {
            $good[$d][$lid][$sid][(string)$pid] = ($good[$d][$lid][$sid][(string)$pid] ?? 0) + (float)$g;
        }
    }
    /* Which lines run on a date and shift. A line is OFF unless it was switched on: ppr_set_shift_line_enabled()
       keeps only enabled = 1 rows and deletes the row to switch a line off ("missing row = off", as
       ppr_shift_enabled_line_ids() reads it). Until 2026-10-14 this read enabled = 0 rows, which nothing writes, so
       the calendar counted every active line as running on every shift and a day showed "planned" only when every
       active line had a plan. A line with a plan or closed output there counts as running too, so recorded work
       is never hidden. */
    $onSt = $pdo->prepare(
        "SELECT business_date, shift_id, line_id
         FROM ppr_shift_line_state
         WHERE business_date BETWEEN ? AND ? AND enabled = 1
           AND line_id IN ($phL) AND shift_id IN ($phS)"
    );
    $onSt->execute(array_merge([$from, $to], $lineIds, $shiftIds));
    foreach ($onSt->fetchAll() as $r) {
        $on[(string)$r['business_date']][(string)$r['shift_id']][(string)$r['line_id']] = true;
    }
    foreach ([$exp, $good] as $map) {
        foreach ($map as $d => $byLine) {
            foreach ($byLine as $lid => $byShift) {
                foreach (array_keys($byShift) as $sid) { $on[$d][(string)$sid][(string)$lid] = true; }
            }
        }
    }
    return ['exp' => $exp, 'src' => $src, 'good' => $good, 'on' => $on];
}

function ppr_sched_line_shift_eval(array $win, string $date, string $lineId, string $shiftId): array
{
    $exp = $win['exp'][$date][$lineId][$shiftId] ?? [];
    $good = $win['good'][$date][$lineId][$shiftId] ?? [];
    $source = (string)($win['src'][$date][$lineId][$shiftId] ?? '');
    if ($source === '') $source = $exp ? 'planner' : 'planner';
    $st = ppr_sched_grain_status($exp, $good, $source);
    $eSum = 0.0;
    $gSum = 0.0;
    foreach ($exp as $q) $eSum += (float)$q;
    foreach ($good as $q) $gSum += (float)$q;
    return [
        'status' => $st,
        'source' => $source !== '' ? $source : ($exp ? 'planner' : ''),
        'expected' => $eSum,
        'good' => $gSum,
        'on' => !empty($win['on'][$date][$shiftId][$lineId]),
    ];
}

/**
 * After a shift: for ON lines with closed good and no planner rows, write source=retro.
 * Never overwrites planner. Idempotent.
 * @return array{filled:int,skipped:int,lines:array}
 */
function ppr_schedule_retrofill_shift(PDO $pdo, string $date, string $shiftId, array $actor, bool $dry = false): array
{
    $out = ['filled' => 0, 'skipped' => 0, 'lines' => []];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $shiftId === '') return $out;
    $lines = $pdo->query('SELECT id FROM ppr_lines WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $off = ppr_shift_disabled_line_ids($pdo, $date, $shiftId);
    $offSet = array_fill_keys($off, true);
    $findSrc = $pdo->prepare(
        "SELECT COALESCE(source,'planner') AS source FROM ppr_schedule_rows
         WHERE business_date=? AND shift_id=? AND line_id=? LIMIT 1"
    );
    $delRetro = $pdo->prepare(
        "DELETE FROM ppr_schedule_rows WHERE business_date=? AND shift_id=? AND line_id=? AND COALESCE(source,'planner')='retro'"
    );
    $ins = $pdo->prepare(
        'INSERT INTO ppr_schedule_rows
         (business_date, shift_id, line_id, product_id, expected_qty, sort_order, notes, hour_qty_json, source, updated_by, updated_by_name, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $lg = $pdo->prepare(
        "SELECT * FROM ppr_production_logs
         WHERE voided=0 AND status='closed' AND business_date=? AND shift_id=? AND line_id=?"
    );
    $now = date('c');
    foreach ($lines as $lid) {
        $lid = (string)$lid;
        if (isset($offSet[$lid])) continue;
        $findSrc->execute([$date, $shiftId, $lid]);
        $row = $findSrc->fetch();
        if ($row && (string)$row['source'] === 'planner') {
            $out['skipped']++;
            continue;
        }
        $lg->execute([$date, $shiftId, $lid]);
        $byPn = [];
        foreach ($lg->fetchAll() as $log) {
            foreach (ppr_log_good_by_product($log) as $pid => $g) {
                if ($g <= 0) continue;
                $byPn[(string)$pid] = ($byPn[(string)$pid] ?? 0) + (float)$g;
            }
        }
        if (!$byPn) continue;
        arsort($byPn);
        if ($dry) {
            $out['filled']++;
            $out['lines'][] = ['lineId' => $lid, 'products' => $byPn, 'dry' => true];
            continue;
        }
        $delRetro->execute([$date, $shiftId, $lid]);
        $ord = 0;
        foreach ($byPn as $pid => $qty) {
            $ins->execute([
                $date, $shiftId, $lid, $pid, $qty, $ord, null, null, 'retro',
                $actor['id'] ?? null,
                $actor['displayName'] ?? $actor['username'] ?? 'retrofill',
                $now,
            ]);
            $ord++;
        }
        ppr_schedule_rollup_line($pdo, $date, $shiftId, $lid, $actor);
        $out['filled']++;
        $out['lines'][] = ['lineId' => $lid, 'products' => $byPn];
    }
    if (!$dry && $out['filled'] > 0) {
        ppr_audit_log($pdo, [
            'action' => 'schedule.retrofill',
            'entityType' => 'schedule',
            'entityId' => $shiftId,
            'entityLabel' => $date . ' / ' . $shiftId,
            'summary' => ($actor['username'] ?? 'system') . " retro-filled {$out['filled']} line(s) for {$date} {$shiftId}",
            'userId' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? null,
            'displayName' => $actor['displayName'] ?? null,
        ]);
    }
    return $out;
}

/** Sum quantities from hours (segments preferred). */
function ppr_hours_total_qty(array $hours): float {
    $s = 0.0;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        if (!empty($h['segments']) && is_array($h['segments'])) {
            foreach ($h['segments'] as $seg) {
                if (!is_array($seg)) continue;
                $t = $seg['type'] ?? 'run';
                if ($t === 'changeover' || $t === 'downtime') continue;
                if ($seg['quantity'] === null || $seg['quantity'] === '') continue;
                $s += (float)$seg['quantity'];
            }
            continue;
        }
        if ($h['quantity'] === null || $h['quantity'] === '') continue;
        $s += (float)$h['quantity'];
    }
    return $s;
}

function ppr_hours_changeover_count(array $hours): int {
    $n = 0;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        if (!empty($h['segments']) && is_array($h['segments'])) {
            foreach ($h['segments'] as $seg) {
                if (is_array($seg) && (($seg['type'] ?? '') === 'changeover' || !empty($seg['changeover']))) {
                    $n++;
                }
            }
            continue;
        }
        if (!empty($h['productChanged'])) $n++;
    }
    return $n;
}

function ppr_hours_changeover_seconds(array $hours): int {
    $s = 0;
    foreach ($hours as $h) {
        if (!is_array($h)) continue;
        if (isset($h['changeoverSeconds'])) {
            $s += (int)$h['changeoverSeconds'];
            continue;
        }
        if (!empty($h['segments']) && is_array($h['segments'])) {
            foreach ($h['segments'] as $seg) {
                if (is_array($seg) && (($seg['type'] ?? '') === 'changeover')) {
                    $s += max(0, (int)($seg['durationSec'] ?? 0));
                }
            }
        }
    }
    return $s;
}

/**
 * Load product Min–Max UPH range map for given ids.
 * @return array<string, array{min:?float,max:?float}>
 */
function ppr_product_target_map(PDO $pdo, array $productIds): array {
    $ids = array_values(array_unique(array_filter(array_map('strval', $productIds))));
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, target_uph, target_uph_min, target_uph_max FROM ppr_products WHERE id IN ($ph)");
    $stmt->execute($ids);
    $map = [];
    while ($r = $stmt->fetch()) {
        $legacy = $r['target_uph'] !== null ? (float)$r['target_uph'] : null;
        $min = isset($r['target_uph_min']) && $r['target_uph_min'] !== null ? (float)$r['target_uph_min'] : null;
        $max = isset($r['target_uph_max']) && $r['target_uph_max'] !== null ? (float)$r['target_uph_max'] : null;
        $map[$r['id']] = ppr_range_from_fields($min, $max, $legacy);
    }
    return $map;
}

function ppr_normalize_hours_input($raw): array {
    if (!is_array($raw)) return [];
    $out = [];
    foreach ($raw as $h) {
        if (!is_array($h)) continue;
        $hs = trim((string)($h['hourStart'] ?? $h['hour_start'] ?? ''));
        $he = trim((string)($h['hourEnd'] ?? $h['hour_end'] ?? ''));
        if ($hs === '' || $he === '') continue;
        $defaultPid = trim((string)($h['productId'] ?? $h['product_id'] ?? ''));
        $segments = null;
        if (!empty($h['segments']) && is_array($h['segments'])) {
            $segments = ppr_normalize_segments($h['segments'], $defaultPid);
        } else {
            // Legacy flat hour → one run (+ optional synthetic CO not included without duration)
            $qty = null;
            if (array_key_exists('quantity', $h) && $h['quantity'] !== null && $h['quantity'] !== '') {
                $qty = (float)$h['quantity'];
                if ($qty < 0) $qty = 0;
            }
            $segments = [[
                'type' => 'run',
                'productId' => $defaultPid,
                'quantity' => $qty,
                'scrapQty' => null,
                'reworkQty' => null,
            ]];
        }
        $note = trim((string)($h['note'] ?? $h['hourNote'] ?? ''));
        $flag = strtolower(trim((string)($h['flag'] ?? $h['flagSeverity'] ?? 'none')));
        if (!in_array($flag, ['none', 'info', 'warn', 'critical'], true)) $flag = 'none';
        $out[] = [
            'hourStart' => date('Y-m-d H:i:s', strtotime($hs)),
            'hourEnd' => date('Y-m-d H:i:s', strtotime($he)),
            'segments' => $segments,
            'productId' => $defaultPid,
            'note' => $note,
            'flag' => $flag,
            'backfilled' => !empty($h['backfilled']),
            'filledAt' => $h['filledAt'] ?? $h['filled_at'] ?? null,
        ];
    }
    return $out;
}

/**
 * For non-master users: future hour slots keep existing data (cannot invent/edit upcoming hours).
 * Master always keeps the incoming seed.
 *
 * @param list<array> $seeded Hours after ppr_seed_hours / recompute path (new structure)
 * @param list<array> $existingHours Prior stored hours
 * @param list<array>|null $incoming Normalized client hours (preferred source for editable slots)
 */
function ppr_apply_hour_edit_locks(
    array $seeded,
    array $existingHours,
    ?array $incoming,
    ?array $actor
): array {
    $mergeMeta = static function (array &$slot, array $src): void {
        $slot['segments'] = $src['segments'] ?? $slot['segments'];
        if (!empty($src['productId'])) $slot['productId'] = $src['productId'];
        if (array_key_exists('note', $src)) $slot['note'] = (string)$src['note'];
        if (array_key_exists('flag', $src)) {
            $f = strtolower(trim((string)$src['flag']));
            $slot['flag'] = in_array($f, ['none', 'info', 'warn', 'critical'], true) ? $f : 'none';
        }
        if (array_key_exists('backfilled', $src)) $slot['backfilled'] = !empty($src['backfilled']);
        if (array_key_exists('filledAt', $src) || array_key_exists('filled_at', $src)) {
            $slot['filledAt'] = $src['filledAt'] ?? $src['filled_at'] ?? null;
        }
    };

    if (ppr_user_is_master($actor)) {
        // Master: prefer client payload when present for matching slots
        if ($incoming) {
            $byIn = [];
            foreach ($incoming as $h) {
                $k = ppr_hour_slot_key((string)($h['hourStart'] ?? ''));
                if ($k !== '') $byIn[$k] = $h;
            }
            foreach ($seeded as &$slot) {
                $k = ppr_hour_slot_key((string)($slot['hourStart'] ?? ''));
                if ($k !== '' && isset($byIn[$k])) {
                    $mergeMeta($slot, $byIn[$k]);
                }
            }
            unset($slot);
        }
        return $seeded;
    }

    $now = time();
    $byExist = [];
    foreach ($existingHours as $h) {
        if (!is_array($h)) continue;
        $k = ppr_hour_slot_key((string)($h['hourStart'] ?? ''));
        if ($k !== '') $byExist[$k] = $h;
    }
    $byIn = [];
    if (is_array($incoming)) {
        foreach ($incoming as $h) {
            $k = ppr_hour_slot_key((string)($h['hourStart'] ?? ''));
            if ($k !== '') $byIn[$k] = $h;
        }
    }

    foreach ($seeded as &$slot) {
        $k = ppr_hour_slot_key((string)($slot['hourStart'] ?? ''));
        $editable = ppr_hour_is_editable_for_user($actor, (string)($slot['hourStart'] ?? ''), $now);
        if ($editable && isset($byIn[$k])) {
            $mergeMeta($slot, $byIn[$k]);
        } elseif (!$editable && isset($byExist[$k])) {
            // Locked future: preserve server data
            $prev = $byExist[$k];
            $slot['segments'] = ppr_hour_segments_from_raw($prev, (string)($prev['productId'] ?? $slot['productId'] ?? ''));
            if (!empty($prev['productId'])) $slot['productId'] = $prev['productId'];
            $slot['note'] = trim((string)($prev['note'] ?? ''));
            $f = strtolower(trim((string)($prev['flag'] ?? 'none')));
            $slot['flag'] = in_array($f, ['none', 'info', 'warn', 'critical'], true) ? $f : 'none';
            $slot['backfilled'] = !empty($prev['backfilled']);
            $slot['filledAt'] = $prev['filledAt'] ?? $prev['filled_at'] ?? null;
        }
        // else: editable but no client data → keep seed defaults
    }
    unset($slot);
    return $seeded;
}

/** Add column if missing (MySQL). */
function ppr_ensure_column(PDO $pdo, string $table, string $column, string $definition): void {
    try {
        /* The column name is quoted into the statement, not bound: the connection uses native prepares
           (ATTR_EMULATE_PREPARES false, inc/db.php) and MariaDB refuses a placeholder in SHOW - "SHOW COLUMNS ... LIKE ?"
           threw, the catch below swallowed it, and no missing column was ever added (found 2026-10-14, OP-51, on a
           scratch install with one column dropped). $table and $column are this file's own literals. */
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
        if ($stmt !== false && $stmt->fetch()) return;
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    } catch (Throwable $e) { /* ignore */ }
}

/**
 * Copy/sync PPCL hierarchy products into isolated PPR tables.
 * Does not live-join PPCL at runtime for logs — PPR keeps its own rows.
 * @return array{projects:int,products:int,updated:int,skipped:int}
 */
function ppr_sync_from_ppcl(PDO $pdo): array {
    $stats = ['projects' => 0, 'products' => 0, 'updated' => 0, 'skipped' => 0];
    // Detect PPCL tables
    try {
        $pdo->query('SELECT 1 FROM ppcl_s_products LIMIT 1');
    } catch (Throwable $e) {
        throw new RuntimeException('PPCL product tables not found in workshop_db — open PPCL Studio once to create them');
    }

    $projects = $pdo->query('SELECT id, name, description FROM ppcl_s_projects ORDER BY name')->fetchAll();
    $families = $pdo->query('SELECT id, project_id, name FROM ppcl_s_product_families')->fetchAll();
    $products = $pdo->query('SELECT id, product_family_id, name, description FROM ppcl_s_products ORDER BY name')->fetchAll();

    $famById = [];
    foreach ($families as $f) {
        $famById[$f['id']] = $f;
    }
    $ppclProjToPpr = [];
    $now = date('c');

    $insProj = $pdo->prepare('INSERT INTO ppr_projects
        (id, name, description, active, source, ppcl_project_id, search_blob, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE name=VALUES(name), description=VALUES(description),
            search_blob=VALUES(search_blob), updated_at=VALUES(updated_at), active=1, source=\'ppcl\'');
    // Unique on ppcl_project_id — if null conflicts, handle find-by-ppcl
    $findProj = $pdo->prepare('SELECT id FROM ppr_projects WHERE ppcl_project_id = ? LIMIT 1');
    $updProj = $pdo->prepare('UPDATE ppr_projects SET name=?, description=?, search_blob=?, active=1, source=\'ppcl\', updated_at=? WHERE id=?');

    foreach ($projects as $pr) {
        $findProj->execute([$pr['id']]);
        $existing = $findProj->fetch();
        $blob = strtolower(trim($pr['name'] . ' ' . ($pr['description'] ?? '')));
        if ($existing) {
            $updProj->execute([$pr['name'], $pr['description'] ?? '', $blob, $now, $existing['id']]);
            $ppclProjToPpr[$pr['id']] = $existing['id'];
            $stats['updated']++;
        } else {
            $id = ppr_uid('proj');
            try {
                $insProj->execute([
                    $id, $pr['name'], $pr['description'] ?? '', 1, 'ppcl', $pr['id'], $blob, $now, $now,
                ]);
                $ppclProjToPpr[$pr['id']] = $id;
                $stats['projects']++;
            } catch (Throwable $e) {
                // fallback select again
                $findProj->execute([$pr['id']]);
                $ex2 = $findProj->fetch();
                if ($ex2) {
                    $ppclProjToPpr[$pr['id']] = $ex2['id'];
                } else {
                    $stats['skipped']++;
                }
            }
        }
    }

    $findProd = $pdo->prepare('SELECT id FROM ppr_products WHERE ppcl_product_id = ? LIMIT 1');
    $insProd = $pdo->prepare('INSERT INTO ppr_products
        (id, project_id, name, code, active, target_uph, source, ppcl_product_id, family_name, search_blob, created_at, updated_at)
        VALUES (?,?,?,?,1,NULL,?,?,?,?,?,?)');
    $updProd = $pdo->prepare('UPDATE ppr_products SET project_id=?, name=?, code=?, family_name=?, search_blob=?, active=1, source=\'ppcl\', updated_at=? WHERE id=?');

    foreach ($products as $pd) {
        $fam = $famById[$pd['product_family_id']] ?? null;
        $ppclProjId = $fam['project_id'] ?? null;
        $pprProjId = $ppclProjId ? ($ppclProjToPpr[$ppclProjId] ?? null) : null;
        if (!$pprProjId) {
            $stats['skipped']++;
            continue;
        }
        $familyName = $fam['name'] ?? '';
        // Internal PN: prefer description first line / whole description if short, else empty — also put in code if looks like PN
        $desc = trim((string)($pd['description'] ?? ''));
        $code = '';
        // Heuristic: if description is short (≤40) and has no spaces-heavy text, use as PN/code
        if ($desc !== '' && mb_strlen($desc) <= 48) {
            $code = $desc;
        }
        // Some plants put PN in the product name after " / " or " - "
        $name = trim((string)$pd['name']);
        $blob = strtolower(trim(implode(' ', array_filter([$name, $code, $familyName, $desc, $pd['id']]))));

        $findProd->execute([$pd['id']]);
        $ex = $findProd->fetch();
        if ($ex) {
            $updProd->execute([$pprProjId, $name, $code, $familyName, $blob, $now, $ex['id']]);
            $stats['updated']++;
        } else {
            $id = ppr_uid('prod');
            try {
                $insProd->execute([$id, $pprProjId, $name, $code, 'ppcl', $pd['id'], $familyName, $blob, $now, $now]);
                $stats['products']++;
            } catch (Throwable $e) {
                $stats['skipped']++;
            }
        }
    }

    return $stats;
}

/**
 * Upsert CMMS production_lines into ppr_lines. Does not create ppr_projects
 * (brands stay PPCL). Does not overwrite line.project_id brand lock.
 */
function ppr_sync_from_cmms_lines(PDO $pdo): array {
    $stats = ['inserted' => 0, 'updated' => 0, 'deactivated' => 0, 'skipped' => 0];
    try {
        $pdo->query('SELECT 1 FROM production_lines LIMIT 1');
    } catch (Throwable $e) {
        throw new RuntimeException('CMMS production_lines not found in workshop_db');
    }
    $hasSub = (bool)$pdo->query("SHOW COLUMNS FROM production_lines LIKE 'sub_segment_id'")->fetch();
    $sql = 'SELECT line_id, workshop_id, name, status';
    if ($hasSub) $sql .= ', sub_segment_id';
    $sql .= ' FROM production_lines ORDER BY line_id';
    $rows = $pdo->query($sql)->fetchAll();

    $findByCmms = $pdo->prepare('SELECT id FROM ppr_lines WHERE cmms_line_id = ? LIMIT 1');
    $findByCode = $pdo->prepare("SELECT id, cmms_line_id FROM ppr_lines WHERE code = ? AND (cmms_line_id IS NULL OR cmms_line_id = '') LIMIT 1");
    $ins = $pdo->prepare('INSERT INTO ppr_lines
        (id, code, name, active, sort_order, project_id, cmms_line_id, cmms_workshop_id, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?)');
    $upd = $pdo->prepare('UPDATE ppr_lines SET code=?, name=?, active=?, sort_order=?, cmms_line_id=?, cmms_workshop_id=?, updated_at=? WHERE id=?');

    $seen = [];
    $now = date('c');
    foreach ($rows as $r) {
        $cmmsId = (string)$r['line_id'];
        $code = $hasSub ? trim((string)($r['sub_segment_id'] ?? '')) : '';
        $name = trim(preg_replace('/\s+/', ' ', (string)($r['name'] ?? '')));
        if ($name === '') {
            $stats['skipped']++;
            continue;
        }
        $st = strtolower(trim((string)($r['status'] ?? 'active')));
        $active = ($st === '' || $st === 'active') ? 1 : 0;
        $ws = (isset($r['workshop_id']) && $r['workshop_id'] !== '' && $r['workshop_id'] !== null)
            ? (int)$r['workshop_id'] : null;
        $sort = ($code !== '' && ctype_digit($code)) ? (int)$code : (int)$r['line_id'];

        $findByCmms->execute([$cmmsId]);
        $ex = $findByCmms->fetch();
        if (!$ex && $code !== '') {
            $findByCode->execute([$code]);
            $ex = $findByCode->fetch();
        }
        if ($ex) {
            $upd->execute([$code !== '' ? $code : null, $name, $active, $sort, $cmmsId, $ws, $now, $ex['id']]);
            $seen[$ex['id']] = true;
            $stats['updated']++;
        } else {
            $id = ppr_uid('line');
            try {
                $ins->execute([$id, $code !== '' ? $code : null, $name, $active, $sort, null, $cmmsId, $ws, $now, $now]);
                $seen[$id] = true;
                $stats['inserted']++;
            } catch (Throwable $e) {
                $stats['skipped']++;
            }
        }
    }

    $synced = $pdo->query("SELECT id FROM ppr_lines WHERE cmms_line_id IS NOT NULL AND cmms_line_id <> ''")->fetchAll();
    $deact = $pdo->prepare('UPDATE ppr_lines SET active=0, updated_at=? WHERE id=?');
    foreach ($synced as $row) {
        if (!isset($seen[$row['id']])) {
            $deact->execute([$now, $row['id']]);
            $stats['deactivated']++;
        }
    }
    $stats['stamped'] = ppr_backfill_line_projects_from_workshops($pdo);
    return $stats;
}

function ppr_hour_has_entry(array $h): bool {
    if (isset($h['quantity']) && $h['quantity'] !== null && $h['quantity'] !== '') return true;
    if (isset($h['goodQuantity']) && $h['goodQuantity'] !== null && $h['goodQuantity'] !== '') return true;
    if (isset($h['scrapQuantity']) && $h['scrapQuantity'] !== null && (float)$h['scrapQuantity'] > 0) return true;
    if (trim((string)($h['note'] ?? '')) !== '') return true;
    foreach ($h['segments'] ?? [] as $s) {
        if (!is_array($s)) continue;
        $t = $s['type'] ?? 'run';
        if ($t === 'run') {
            if (isset($s['quantity']) && $s['quantity'] !== null && $s['quantity'] !== '') return true;
            if (isset($s['scrapQty']) && $s['scrapQty'] !== null && (float)$s['scrapQty'] > 0) return true;
        }
        if (($t === 'downtime' || $t === 'changeover') && (int)($s['durationSec'] ?? 0) > 0) return true;
    }
    return false;
}

/** Mark hours first filled after end + grace as backfilled. Preserve existing flags. */
function ppr_stamp_hour_backfill(array $hours, array $existingHours, int $graceSec = 1200): array {
    $byExist = [];
    foreach ($existingHours as $h) {
        if (!is_array($h)) continue;
        $k = (string)($h['hourStart'] ?? '');
        if ($k !== '') $byExist[$k] = $h;
    }
    $now = time();
    $nowIso = date('c');
    foreach ($hours as &$h) {
        if (!is_array($h)) continue;
        $k = (string)($h['hourStart'] ?? '');
        $prev = ($k !== '' && isset($byExist[$k])) ? $byExist[$k] : null;
        $had = $prev ? ppr_hour_has_entry($prev) : false;
        $has = ppr_hour_has_entry($h);
        $bf = !empty($prev['backfilled']) || !empty($h['backfilled']);
        $filledAt = $h['filledAt'] ?? $h['filled_at'] ?? ($prev['filledAt'] ?? $prev['filled_at'] ?? null);
        if ($has && !$had) {
            $end = strtotime((string)($h['hourEnd'] ?? ''));
            if ($end && $now > ($end + $graceSec)) {
                $bf = true;
            }
            if (!$filledAt) $filledAt = $nowIso;
        }
        $h['backfilled'] = $bf;
        $h['filledAt'] = $filledAt;
    }
    unset($h);
    return $hours;
}

/** @return array{count:int,labels:list<string>} */
function ppr_hours_backfill_summary(array $hours): array {
    $labels = [];
    foreach ($hours as $h) {
        if (!is_array($h) || empty($h['backfilled'])) continue;
        $hs = (string)($h['hourStart'] ?? '');
        $he = (string)($h['hourEnd'] ?? '');
        $lab = $hs ? date('H:i', strtotime($hs)) : '?';
        if ($he) $lab .= '–' . date('H:i', strtotime($he));
        $labels[] = $lab;
    }
    return ['count' => count($labels), 'labels' => $labels];
}

function ppr_looks_like_pn(?string $s): bool {
    $t = trim((string)$s);
    if ($t === '' || strlen($t) < 4 || strlen($t) > 40) return false;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\\-\\/]*$/', $t)) return false;
    return (bool)preg_match('/\d/', $t);
}

function ppr_product_row(array $r): array {
    $name = (string)($r['name'] ?? '');
    $code = (string)($r['code'] ?? '');
    // After PPCL sync, part number is often in name and description in code — prefer PN-first label
    $pn = ppr_looks_like_pn($name) ? $name : (ppr_looks_like_pn($code) ? $code : $code);
    $display = '';
    if (ppr_looks_like_pn($name) && $code !== '' && $code !== $name) {
        $display = $code;
    } elseif (ppr_looks_like_pn($code) && $name !== '' && $name !== $code) {
        $display = $name;
    } else {
        $display = $name !== '' ? $name : $code;
    }
    $labelParts = [];
    if ($pn !== '' && $pn !== $display) $labelParts[] = $pn;
    if ($display !== '') $labelParts[] = $display;
    elseif ($pn !== '') $labelParts[] = $pn;
    if (!empty($r['family_name'])) $labelParts[] = $r['family_name'];
    $legacyTarget = array_key_exists('target_uph', $r) && $r['target_uph'] !== null ? (float)$r['target_uph'] : null;
    $min = array_key_exists('target_uph_min', $r) && $r['target_uph_min'] !== null ? (float)$r['target_uph_min'] : null;
    $max = array_key_exists('target_uph_max', $r) && $r['target_uph_max'] !== null ? (float)$r['target_uph_max'] : null;
    $range = ppr_range_from_fields($min, $max, $legacyTarget);
    return [
        'id' => $r['id'],
        'projectId' => $r['project_id'] ?? null,
        'name' => $name,
        'code' => $code,
        'active' => !array_key_exists('active', $r) ? true : (bool)$r['active'],
        'targetUph' => $legacyTarget,
        'targetUphMin' => $range['min'],
        'targetUphMax' => $range['max'],
        'source' => $r['source'] ?? 'manual',
        'ppclProductId' => $r['ppcl_product_id'] ?? null,
        'familyName' => $r['family_name'] ?? '',
        'searchBlob' => $r['search_blob'] ?? '',
        'label' => implode(' · ', $labelParts),
        'createdAt' => $r['created_at'] ?? null,
        'updatedAt' => $r['updated_at'] ?? null,
    ];
}

function ppr_normalize_items($items): array {
    if (!is_array($items)) return [];
    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $pid = trim((string)($it['productId'] ?? $it['product_id'] ?? ''));
        $proj = trim((string)($it['projectId'] ?? $it['project_id'] ?? ''));
        if ($pid === '') continue;
        $out[] = [
            'projectId' => $proj,
            'productId' => $pid,
            'quantity' => isset($it['quantity']) ? (float)$it['quantity'] : 0,
            'remarks' => trim((string)($it['remarks'] ?? '')),
        ];
    }
    return $out;
}

/** Total quantity = primary qty + sum of extra items (items exclude primary if mirrored). */
function ppr_total_quantity(float $primaryQty, array $items): float {
    $sum = $primaryQty;
    foreach ($items as $it) {
        $sum += (float)($it['quantity'] ?? 0);
    }
    return $sum;
}

/**
 * Load product id → {name,code,label} for primary + items_json products on log rows.
 * @param array $logs rows with product_id and optional items_json
 */
function ppr_product_map_for_logs(PDO $pdo, array $logs): array {
    $ids = [];
    foreach ($logs as $r) {
        $pid = trim((string)($r['product_id'] ?? ''));
        if ($pid !== '') $ids[$pid] = true;
        $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
        foreach ($items as $it) {
            $ip = trim((string)($it['productId'] ?? ''));
            if ($ip !== '') $ids[$ip] = true;
        }
        $hours = ppr_jdec($r['hours_json'] ?? null, []);
        if (!is_array($hours)) continue;
        foreach ($hours as $h) {
            if (!is_array($h)) continue;
            $hp = trim((string)($h['productId'] ?? ''));
            if ($hp !== '') $ids[$hp] = true;
            $segs = $h['segments'] ?? [];
            if (!is_array($segs)) continue;
            foreach ($segs as $s) {
                if (!is_array($s)) continue;
                $sp = trim((string)($s['productId'] ?? ''));
                if ($sp !== '') $ids[$sp] = true;
            }
        }
    }
    if (!$ids) return [];
    $list = array_keys($ids);
    $placeholders = implode(',', array_fill(0, count($list), '?'));
    $stmt = $pdo->prepare("SELECT * FROM ppr_products WHERE id IN ($placeholders)");
    $stmt->execute($list);
    $map = [];
    while ($row = $stmt->fetch()) {
        $map[$row['id']] = ppr_product_row($row);
    }
    return $map;
}

/**
 * Human product line: prefer PN · name (from map), with quantity.
 */
function ppr_product_line_label(array $prodMap, string $productId, ?string $fallbackName = null, ?float $qty = null): string {
    $p = $prodMap[$productId] ?? null;
    if ($p) {
        $label = $p['label'] ?: ($p['name'] ?: $productId);
    } else {
        $label = $fallbackName ?: $productId;
    }
    if ($qty !== null) {
        $label .= ' × ' . rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }
    return $label;
}

/**
 * All products on a workblock (primary + extra items), for reports / display.
 * @return list<array{productId:string,label:string,quantity:float,isPrimary:bool}>
 */
function ppr_log_product_lines(array $r, array $prodMap = []): array {
    // Prefer hour segments (multi-PN + changeover) as source of truth for mix
    $hours = ppr_jdec($r['hours_json'] ?? null, []);
    $byPid = [];
    if (is_array($hours)) {
        foreach ($hours as $h) {
            if (!is_array($h)) continue;
            $segs = ppr_hour_segments_from_raw($h, (string)($h['productId'] ?? $r['product_id'] ?? ''));
            foreach ($segs as $seg) {
                if (($seg['type'] ?? '') === 'changeover') continue;
                $ip = trim((string)($seg['productId'] ?? ''));
                if ($ip === '') continue;
                $q = ($seg['quantity'] === null || $seg['quantity'] === '') ? 0.0 : (float)$seg['quantity'];
                if (!isset($byPid[$ip])) $byPid[$ip] = 0.0;
                $byPid[$ip] += $q;
            }
        }
    }
    if ($byPid) {
        $out = [];
        $first = true;
        foreach ($byPid as $ip => $q) {
            $out[] = [
                'productId' => $ip,
                'label' => ppr_product_line_label($prodMap, $ip, null, null),
                'quantity' => $q,
                'isPrimary' => $first,
            ];
            $first = false;
        }
        return $out;
    }
    $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
    $primaryId = trim((string)($r['product_id'] ?? ''));
    $primaryQty = (float)($r['quantity'] ?? 0);
    $out = [];
    if ($primaryId !== '') {
        $out[] = [
            'productId' => $primaryId,
            'label' => ppr_product_line_label($prodMap, $primaryId, $r['product_name'] ?? null, null),
            'quantity' => $primaryQty,
            'isPrimary' => true,
        ];
    }
    foreach ($items as $it) {
        $ip = trim((string)($it['productId'] ?? ''));
        if ($ip === '') continue;
        if ($ip === $primaryId && (float)($it['quantity'] ?? 0) == 0) continue;
        $out[] = [
            'productId' => $ip,
            'label' => ppr_product_line_label($prodMap, $ip, null, null),
            'quantity' => (float)($it['quantity'] ?? 0),
            'isPrimary' => false,
        ];
    }
    return $out;
}

/**
 * Shift end datetime + minutes remaining (for Logging report window ≤20 min).
 * @return array{shiftEndAt:?string,minutesToShiftEnd:?int,reportWindow:bool,serverNow:string}
 */
function ppr_shift_countdown(PDO $pdo, string $shiftId, string $businessDate): array {
    $serverNow = date('Y-m-d H:i:s');
    $empty = [
        'shiftEndAt' => null,
        'minutesToShiftEnd' => null,
        'reportWindow' => false,
        'serverNow' => $serverNow,
    ];
    if ($shiftId === '' || $businessDate === '') return $empty;
    $stmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
    $stmt->execute([$shiftId]);
    $shift = $stmt->fetch();
    if (!$shift) return $empty;

    $endTime = substr((string)$shift['end_time'], 0, 8);
    $cross = (int)$shift['crosses_midnight'] === 1
        || ppr_time_to_sec((string)$shift['end_time']) <= ppr_time_to_sec((string)$shift['start_time']);
    $endDate = $businessDate;
    if ($cross) {
        $endDate = (new DateTimeImmutable($businessDate . ' 00:00:00'))->modify('+1 day')->format('Y-m-d');
    }
    $shiftEndAt = $endDate . ' ' . $endTime;
    $mins = (int)floor((strtotime($shiftEndAt) - strtotime($serverNow)) / 60);
    // Logging shortcut: only while still in shift and ≤20 minutes left
    $reportWindow = ($mins >= 0 && $mins <= 20);
    return [
        'shiftEndAt' => $shiftEndAt,
        'minutesToShiftEnd' => $mins,
        'reportWindow' => $reportWindow,
        'serverNow' => $serverNow,
    ];
}

function ppr_log_row(array $r): array {
    $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
    $hours = ppr_jdec($r['hours_json'] ?? null, []);
    if (!is_array($hours)) $hours = [];
    $primaryQty = $r['quantity'] !== null ? (float)$r['quantity'] : 0;
    $hoursQty = ppr_hours_total_qty($hours);
    // Prefer sum of hourly qty when hours exist with data
    $totalFromHours = $hoursQty > 0 || (count($hours) > 0 && array_reduce($hours, function ($c, $h) {
        return $c || (is_array($h) && array_key_exists('quantity', $h) && $h['quantity'] !== null && $h['quantity'] !== '');
    }, false));
    $totalQty = $totalFromHours ? $hoursQty + ppr_total_quantity(0, $items) : ppr_total_quantity($primaryQty, $items);
    // If items are extras only and hours hold primary total, don't double-count primary
    if ($totalFromHours) {
        $totalQty = $hoursQty; // extras qty should be folded into hourly total by operators
        // still allow items as additional if hours empty of those — plan v1: hourly is total units
        $totalQty = $hoursQty;
    }
    $legacyTarget = isset($r['target_uph']) && $r['target_uph'] !== null ? (float)$r['target_uph'] : null;
    $minU = isset($r['target_uph_min']) && $r['target_uph_min'] !== null ? (float)$r['target_uph_min'] : null;
    $maxU = isset($r['target_uph_max']) && $r['target_uph_max'] !== null ? (float)$r['target_uph_max'] : null;
    $range = ppr_range_from_fields($minU, $maxU, $legacyTarget);
    $uph = $r['uph'] !== null ? (float)$r['uph'] : null;
    /* a stored row without a rate (older data) gets one from its parts and run time - never a running block whose pace
       ppr_log_row_enriched() just computed (OP-62): "no pace yet" stays no pace, not every hour's parts over its hours */
    if ($uph === null && $totalQty > 0 && !empty($r['net_seconds']) && empty($r['_running_pace'])) {
        $uph = $totalQty / (((int)$r['net_seconds']) / 3600.0);
    }
    $band = ppr_band_status($uph, $range['min'], $range['max']);
    $mid = null;
    if ($range['min'] !== null && $range['max'] !== null) $mid = ($range['min'] + $range['max']) / 2.0;
    elseif ($range['min'] !== null) $mid = $range['min'];
    elseif ($range['max'] !== null) $mid = $range['max'];
    return [
        'id' => $r['id'],
        'lineId' => $r['line_id'],
        'projectId' => $r['project_id'],
        'productId' => $r['product_id'],
        'shiftId' => $r['shift_id'],
        'businessDate' => $r['business_date'],
        'startAt' => $r['start_at'],
        'endAt' => $r['end_at'],
        'quantity' => $primaryQty,
        'totalQuantity' => $totalFromHours ? $hoursQty : ppr_total_quantity($primaryQty, $items),
        'remarks' => $r['remarks'],
        'items' => $items,
        'hours' => $hours,
        'targetUph' => $mid,
        'targetUphMin' => $range['min'],
        'targetUphMax' => $range['max'],
        'changeoverCount' => ppr_hours_changeover_count($hours),
        'changeoverSeconds' => isset($r['changeover_seconds']) && $r['changeover_seconds'] !== null
            ? (int)$r['changeover_seconds']
            : ppr_hours_changeover_seconds($hours),
        'band' => $band,
        'status' => $r['status'],
        'openedBy' => $r['opened_by'],
        'openedByName' => $r['opened_by_name'],
        'signedBy' => $r['signed_by'],
        'signedByName' => $r['signed_by_name'],
        'signedAt' => $r['signed_at'],
        'grossSeconds' => $r['gross_seconds'] !== null ? (int)$r['gross_seconds'] : null,
        'breakSeconds' => $r['break_seconds'] !== null ? (int)$r['break_seconds'] : null,
        'netSeconds' => $r['net_seconds'] !== null ? (int)$r['net_seconds'] : null,
        'uph' => $uph,
        'cycleSeconds' => $r['cycle_seconds'] !== null ? (float)$r['cycle_seconds'] : null,
        'anomaly' => (bool)$r['anomaly'],
        'anomalyNote' => $r['anomaly_note'],
        'voided' => (bool)$r['voided'],
        'voidReason' => $r['void_reason'],
        'createdAt' => $r['created_at'],
        'updatedAt' => $r['updated_at'],
        'projectName' => $r['project_name'] ?? null,
        'productName' => $r['product_name'] ?? null,
        'lineName' => $r['line_name'] ?? null,
        'overtimeHours' => isset($r['overtime_hours']) ? (int)$r['overtime_hours'] : 0,
        'planQuantity' => isset($r['plan_quantity']) && $r['plan_quantity'] !== null ? (float)$r['plan_quantity'] : null,
        'goodQuantity' => isset($r['good_quantity']) && $r['good_quantity'] !== null ? (float)$r['good_quantity'] : null,
        'scrapQuantity' => isset($r['scrap_quantity']) && $r['scrap_quantity'] !== null ? (float)$r['scrap_quantity'] : null,
        'reworkQuantity' => isset($r['rework_quantity']) && $r['rework_quantity'] !== null ? (float)$r['rework_quantity'] : null,
        'downtimeSeconds' => isset($r['downtime_seconds']) && $r['downtime_seconds'] !== null ? (int)$r['downtime_seconds'] : ppr_hours_downtime_seconds($hours),
        'oeeAvailability' => isset($r['oee_availability']) && $r['oee_availability'] !== null ? (float)$r['oee_availability'] : null,
        'oeePerformance' => isset($r['oee_performance']) && $r['oee_performance'] !== null ? (float)$r['oee_performance'] : null,
        'oeeQuality' => isset($r['oee_quality']) && $r['oee_quality'] !== null ? (float)$r['oee_quality'] : null,
        'oee' => isset($r['oee']) && $r['oee'] !== null ? (float)$r['oee'] : null,
        'planAttainment' => (isset($r['plan_quantity']) && $r['plan_quantity'] !== null && (float)$r['plan_quantity'] > 0)
            ? (($totalFromHours ? $hoursQty : $primaryQty) / (float)$r['plan_quantity'])
            : null,
        'downtimePareto' => ppr_hours_downtime_pareto($hours),
    ];
}

/**
 * A shift's span on a business date: [start, end] as 'Y-m-d H:i:s', the end on the next day when the shift crosses
 * midnight. Null for an unknown shift or an unreadable date.
 * @return array{0:string,1:string}|null
 */
function ppr_shift_span(PDO $pdo, string $shiftId, string $businessDate): ?array {
    if ($shiftId === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate) || strtotime($businessDate) === false) return null;
    $s = $pdo->prepare('SELECT start_time, end_time, crosses_midnight FROM ppr_shifts WHERE id = ?');
    $s->execute([$shiftId]);
    $shift = $s->fetch();
    if (!$shift) return null;
    $cross = (int)$shift['crosses_midnight'] === 1
        || ppr_time_to_sec((string)$shift['end_time']) <= ppr_time_to_sec((string)$shift['start_time']);
    $endDate = $cross ? (new DateTimeImmutable($businessDate . ' 00:00:00'))->modify('+1 day')->format('Y-m-d') : $businessDate;
    return [$businessDate . ' ' . substr((string)$shift['start_time'], 0, 8), $endDate . ' ' . substr((string)$shift['end_time'], 0, 8)];
}

/**
 * Where a new work block starts: where the line's last closed block of THIS shift ended, else the shift's start.
 * It took the last closed block on the line at any date (found 2026-10-28): a line idle for three days suggested a
 * start three days back, and a block started that way spanned the days at close and wrecked its pace.
 */
function ppr_suggest_start(PDO $pdo, string $lineId, string $shiftId, string $businessDate): string {
    $span = ppr_shift_span($pdo, $shiftId, $businessDate);
    if ($span === null) {
        return date('Y-m-d H:i:s');
    }
    $stmt = $pdo->prepare("SELECT end_at FROM ppr_production_logs
        WHERE line_id = ? AND status = 'closed' AND voided = 0 AND end_at >= ? AND end_at < ?
        ORDER BY end_at DESC LIMIT 1");
    $stmt->execute([$lineId, $span[0], $span[1]]);
    $prev = $stmt->fetchColumn();
    return is_string($prev) && $prev !== '' ? date('Y-m-d H:i:s', (int)strtotime($prev)) : $span[0];
}

function ppr_actor_is_master(?array $u): bool
{
    /* ppr.supervise since 0058 (was ppr.users.manage, which also meant keys, webhooks, backups and flushes) */
    return ppr_user_has_perm($u, 'ppr.supervise');
}

/** Archive live WorkBlocks as exceptions and purge those snapshots: ppr.supervise. ppr.settings used to open this
    too, a grant nobody could see in the role editor; 0058 carried explicit settings grants over to supervise. */
function ppr_can_manage_exceptions(?array $u): bool
{
    if (!$u) return false;
    return ppr_user_has_perm($u, 'ppr.supervise');
}

/** Snapshot row shaped like ppr_production_logs + join names, for HTML/CSV reports. */
function ppr_exception_as_production_row(PDO $pdo, array $excDbRow): ?array {
    $snap = ppr_jdec($excDbRow['snapshot_json'] ?? null, []);
    if (!is_array($snap) || trim((string)($snap['id'] ?? '')) === '') return null;
    if (empty($snap['line_name']) && !empty($excDbRow['line_name'])) $snap['line_name'] = $excDbRow['line_name'];
    if (empty($snap['line_code']) && !empty($excDbRow['line_code'])) $snap['line_code'] = $excDbRow['line_code'];
    if (empty($snap['project_name']) && !empty($excDbRow['project_name'])) $snap['project_name'] = $excDbRow['project_name'];
    if (empty($snap['product_name']) && !empty($snap['product_id'])) {
        try {
            $st = $pdo->prepare('SELECT name, code FROM ppr_products WHERE id = ?');
            $st->execute([(string)$snap['product_id']]);
            $pr = $st->fetch();
            if ($pr) {
                if (empty($snap['product_name'])) $snap['product_name'] = $pr['name'];
                if (empty($snap['product_code'])) $snap['product_code'] = $pr['code'];
            }
        } catch (Throwable $e) { /* keep snap */ }
    }
    $snap['_exception_id'] = (string)($excDbRow['id'] ?? '');
    $snap['_exception_reason'] = (string)($excDbRow['reason'] ?? '');
    /* OP-49: a block set aside while it ran stopped running then - its running OEE is cut there, not at "now" */
    $snap['_archived_at'] = (string)($excDbRow['archived_at'] ?? '');
    return $snap;
}

/** Public log card from an exception snapshot (Reports picker). */
function ppr_exception_to_public_log(PDO $pdo, array $excDbRow): ?array {
    $raw = ppr_exception_as_production_row($pdo, $excDbRow);
    if (!$raw) return null;
    $log = ppr_log_row_enriched($pdo, $raw);
    $log['isException'] = true;
    $log['exceptionId'] = (string)($excDbRow['id'] ?? '');
    $log['exceptionReason'] = (string)($excDbRow['reason'] ?? '');
    $log['id'] = 'exc:' . ($excDbRow['id'] ?? $log['id']);
    return $log;
}

function ppr_load_exception_production_rows(PDO $pdo, string $businessDate, string $shiftId, string $lineId = '', array $exceptionIds = []): array {
    $sql = "SELECT e.*, ln.code AS line_code, ln.name AS line_name, pr.name AS project_name
        FROM ppr_workblock_exceptions e
        LEFT JOIN ppr_lines ln ON ln.id = e.line_id
        LEFT JOIN ppr_projects pr ON pr.id = e.project_id
        WHERE e.business_date = ? AND e.shift_id = ?";
    $params = [$businessDate, $shiftId];
    if ($lineId !== '') {
        $sql .= ' AND e.line_id = ?';
        $params[] = $lineId;
    }
    if ($exceptionIds) {
        $ids = [];
        foreach ($exceptionIds as $id) {
            $id = trim((string)$id);
            if ($id !== '') $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $sql .= " AND e.id IN ($ph)";
        foreach ($ids as $id) $params[] = $id;
    }
    $sql .= ' ORDER BY e.line_id, e.archived_at';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $row = ppr_exception_as_production_row($pdo, $r);
        if ($row) $out[] = $row;
    }
    return $out;
}

function ppr_exception_public_row(array $r, bool $withSnap = false): array
{
    $out = [
        'id' => $r['id'] ?? '',
        'logId' => $r['log_id'] ?? '',
        'lineId' => $r['line_id'] ?? null,
        'lineCode' => $r['line_code'] ?? '',
        'lineName' => $r['line_name'] ?? '',
        'projectId' => $r['project_id'] ?? null,
        'projectName' => $r['project_name'] ?? '',
        'productId' => $r['product_id'] ?? null,
        'shiftId' => $r['shift_id'] ?? null,
        'businessDate' => $r['business_date'] ?? null,
        'status' => $r['status'] ?? null,
        'reason' => $r['reason'] ?? '',
        'archivedBy' => $r['archived_by'] ?? '',
        'archivedByName' => $r['archived_by_name'] ?? '',
        'archivedAt' => $r['archived_at'] ?? '',
    ];
    if ($withSnap) {
        $out['snapshot'] = ppr_jdec($r['snapshot_json'] ?? null, []);
    }
    return $out;
}

/**
 * Snapshot a live WorkBlock into exceptions, then delete it from production_logs.
 * @return array{ok:bool,id:?string,error:?string}
 */
function ppr_archive_workblock_exception(PDO $pdo, array $row, array $actor, string $reason): array
{
    $logId = (string)($row['id'] ?? '');
    if ($logId === '') return ['ok' => false, 'id' => null, 'error' => 'missing id'];
    $eid = ppr_uid('exc');
    $snap = $row;
    $pdo->prepare('INSERT INTO ppr_workblock_exceptions
        (id, log_id, line_id, project_id, product_id, shift_id, business_date, status, reason, snapshot_json,
         archived_by, archived_by_name, archived_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
        $eid,
        $logId,
        $row['line_id'] ?? null,
        $row['project_id'] ?? null,
        $row['product_id'] ?? null,
        $row['shift_id'] ?? null,
        $row['business_date'] ?? null,
        $row['status'] ?? null,
        $reason !== '' ? $reason : 'archived as exception',
        ppr_jenc($snap),
        (string)($actor['id'] ?? ''),
        (string)($actor['displayName'] ?? $actor['username'] ?? ''),
        date('c'),
    ]);
    $pdo->prepare('DELETE FROM ppr_production_logs WHERE id=?')->execute([$logId]);
    return ['ok' => true, 'id' => $eid, 'error' => null];
}

/* ppr_archive_open_workblocks_for_lines() - archive every open WorkBlock of lines switched off - was removed 2026-10-14
   (OP-51): nothing called it since switching a line off keeps a line that has WorkBlocks on (ppr_shift_lines_switch);
   only scripts/smoke_ppr_wb_ownership.php did. Snapshot: _wcc_snapshots/release_20260927/files/inc/ppr_core.php.before_ppx */

function ppr_fetch_log(PDO $pdo, string $id): array {
    $row = $pdo->prepare("SELECT l.*, pr.name AS project_name, pd.name AS product_name, ln.name AS line_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        LEFT JOIN ppr_products pd ON pd.id = l.product_id
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        WHERE l.id=?");
    $row->execute([$id]);
    $r = $row->fetch();
    if (!$r) return [];
    return ppr_log_row_enriched($pdo, $r);
}

/** Enrich log with live open metrics + product labels on hours */
function ppr_log_row_enriched(PDO $pdo, array $r): array {
    if (($r['status'] ?? '') === 'open' && empty($r['voided'])) {
        $hours = ppr_jdec($r['hours_json'] ?? null, []);
        if (is_array($hours) && $hours) {
            $shiftId = $r['shift_id'];
            $sstmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
            $sstmt->execute([$shiftId]);
            $shift = $sstmt->fetch() ?: [];
            $bstmt = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ?');
            $bstmt->execute([$shiftId]);
            $breaks = $bstmt->fetchAll();
            $pids = [$r['product_id']];
            foreach ($hours as $h) {
                if (!empty($h['productId'])) $pids[] = $h['productId'];
                foreach ($h['segments'] ?? [] as $seg) {
                    if (!empty($seg['productId'])) $pids[] = $seg['productId'];
                }
            }
            $prodRanges = ppr_product_target_map($pdo, $pids);
            $minU = isset($r['target_uph_min']) && $r['target_uph_min'] !== null ? (float)$r['target_uph_min'] : null;
            $maxU = isset($r['target_uph_max']) && $r['target_uph_max'] !== null ? (float)$r['target_uph_max'] : null;
            if ($minU === null && $maxU === null) {
                $rr = $prodRanges[$r['product_id']] ?? ['min' => null, 'max' => null];
                $minU = $rr['min'];
                $maxU = $rr['max'];
            }
            $hours = ppr_recompute_hours(
                $hours,
                $r['start_at'],
                null,
                $r['business_date'],
                $breaks,
                !empty($shift['crosses_midnight']),
                $minU,
                $maxU,
                $prodRanges,
                false
            );
            $r['hours_json'] = ppr_jenc($hours);
            $qty = ppr_hours_total_qty($hours);
            if ($qty > 0 || array_reduce($hours, fn($c, $h) => $c || (($h['quantity'] ?? null) !== null), false)) {
                $r['quantity'] = $qty;
            }
            $idealU = $minU !== null && $maxU !== null ? (($minU + $maxU) / 2) : ($minU ?? $maxU);
            $qo = ppr_block_quality_and_oee($hours, $idealU, null);
            /* one moment for the running block's OEE and its pace: now, or its Finished-at / the moment it was set aside
               when earlier */
            $cut = ppr_running_block_cut(isset($r['end_at']) ? (string)$r['end_at'] : null, isset($r['_archived_at']) ? (string)$r['_archived_at'] : null);
            /* OP-49: a running block's OEE counts its logged hours only, the hour in progress up to now (or up to its
               Finished-at / the moment it was set aside, when earlier) - what closing at that moment would store */
            $qo = array_merge($qo, ppr_running_block_oee(
                $hours,
                $idealU,
                (string)$r['start_at'],
                $cut,
                (string)$r['business_date'],
                $breaks,
                !empty($shift['crosses_midnight'])
            ));
            try {
                /* the block's sums: changeover and downtime of every hour, as the tiles show them */
                $co = ppr_hours_changeover_seconds($hours);
                $dt = (int)($qo['downtimeSeconds'] ?? 0);
                /* OP-62: the pace counts exactly the OEE's hours - begun and filled in, the hour in progress up to the
                   cut: their parts, their stops and their run time (ppr_running_block_pace). No such hour, no pace. */
                $m = ppr_running_block_pace(
                    $hours,
                    (string)$r['start_at'],
                    $cut,
                    (string)$r['business_date'],
                    $breaks,
                    !empty($shift['crosses_midnight'])
                );
                /* ppr_log_row() must not make a pace of its own from every hour's parts when this one is null */
                $r['_running_pace'] = true;
                $r['gross_seconds'] = $m['gross_seconds'];
                $r['break_seconds'] = $m['break_seconds'];
                $r['changeover_seconds'] = $co;
                $r['downtime_seconds'] = $dt;
                $r['net_seconds'] = $m['net_seconds'];
                $r['uph'] = $m['uph'];
                $r['cycle_seconds'] = $m['cycle_seconds'];
                $r['good_quantity'] = $qo['goodQuantity'];
                $r['scrap_quantity'] = $qo['scrapQuantity'];
                $r['oee'] = $qo['oee'];
                $r['oee_availability'] = $qo['oeeAvailability'];
                $r['oee_performance'] = $qo['oeePerformance'];
                $r['oee_quality'] = $qo['oeeQuality'];
            } catch (Throwable $e) { /* keep stored */ }
        }
    }
    $log = ppr_log_row($r);
    $pids = [];
    foreach ($log['hours'] as $h) {
        if (!empty($h['productId'])) $pids[] = $h['productId'];
        foreach ($h['segments'] ?? [] as $seg) {
            if (!empty($seg['productId'])) $pids[] = $seg['productId'];
        }
    }
    if ($log['productId']) $pids[] = $log['productId'];
    $pids = array_values(array_unique($pids));
    $prodMap = [];
    if ($pids) {
        $ph = implode(',', array_fill(0, count($pids), '?'));
        $st = $pdo->prepare("SELECT * FROM ppr_products WHERE id IN ($ph)");
        $st->execute($pids);
        while ($pr = $st->fetch()) {
            $prodMap[$pr['id']] = ppr_product_row($pr);
        }
    }
    $log['hours'] = array_map(function ($h) use ($prodMap) {
        $p = $prodMap[$h['productId'] ?? ''] ?? null;
        $h['productLabel'] = $p ? ($p['label'] ?: $p['name']) : ($h['productId'] ?? '');
        $h['productName'] = $p['name'] ?? '';
        $h['productCode'] = $p['code'] ?? '';
        if (!empty($h['segments']) && is_array($h['segments'])) {
            $h['segments'] = array_map(function ($seg) use ($prodMap) {
                if (($seg['type'] ?? '') === 'run' && !empty($seg['productId'])) {
                    $pp = $prodMap[$seg['productId']] ?? null;
                    $seg['productLabel'] = $pp ? ($pp['label'] ?: $pp['name']) : $seg['productId'];
                }
                return $seg;
            }, $h['segments']);
        }
        return $h;
    }, $log['hours']);
    $log['productMap'] = $prodMap;
    return $log;
}
