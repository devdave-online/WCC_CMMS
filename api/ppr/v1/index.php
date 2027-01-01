<?php
/**
 * PPR REST API v1
 *
 * Base: /api/ppr/v1/
 * Auth: Bearer <session> | X-PPR-Session | X-API-Key | Authorization: ApiKey <key>
 *
 * Legacy studio endpoints under /api/ppr/*.php remain supported.
 */
require_once dirname(__DIR__, 2) . '/_rest_kit.php';
require_once dirname(__DIR__) . '/db.php';

rest_cors('ppr');
rest_request_id();

$path = rest_request_path();
$method = rest_method();

/**
 * /users and /users/{id} - withdrawn: 410 Gone since 2026-10-14 (OP-54), to every method and every caller, before
 * the database or a session is read (the way api/ppcl/store.php answers the retired store save). People - accounts,
 * roles, permissions, passwords - are managed in People & Competence (/_pcm/). Through the gateway these routes could
 * never work: they need the CMMS permission manage_users, which only a browser session carries and the gateway does
 * not forward, so /users answered 403 to every token and key - and GET /users/{id} turned that 403 into a 404.
 */
if (rest_match('users', $path) !== null || rest_match('users/{id}', $path) !== null) {
    rest_note_gone('ppr', $method . ' ' . $path);
    rest_err('Gone: account administration through the PPR API was withdrawn on 2026-10-14 and nothing was read or changed. '
        . 'People - accounts, roles, permissions and passwords - are managed in People & Competence (/_pcm/).', 410, [
        'use' => '/_pcm/',
        'replacements' => ['people' => '/_pcm/people.php', 'roles' => '/_pcm/roles.php'],
    ]);
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
} catch (Throwable $e) {
    /* the connection error names the database user and host: it goes to the log, not to the caller (P3-114) */
    error_log('[WCC ppr v1] database unavailable: ' . $e->getMessage());
    rest_err('Database unavailable', 503);
}

$query = rest_query();
$body = rest_json_body();
$legacyDir = dirname(__DIR__);

// ---------- helpers ----------
function ppr_v1_headers(): array {
    return []; // rest_legacy_call forwards auth automatically
}

function ppr_v1_legacy(string $file, string $method, array $query = [], ?array $body = null): void {
    global $legacyDir;
    $json = rest_legacy_call($legacyDir . DIRECTORY_SEPARATOR . $file, $method, $query, $body, ppr_v1_headers());
    rest_emit_legacy_json($json);
}

/** An upload: the multipart body as it came (the file and the form fields) to the module endpoint (OP-54). */
function ppr_v1_upload(string $file, array $query = []): void {
    global $legacyDir;
    $json = rest_legacy_call($legacyDir . DIRECTORY_SEPARATOR . $file, 'POST', $query, null, ppr_v1_headers(), rest_multipart_body());
    rest_emit_legacy_json($json);
}

/**
 * The gateway's own permission check, with ppr_require_perm()'s messages in the gateway's envelope (apiVersion,
 * error {code, message}). Used only by GET routes answered here, so no CSRF question arises.
 */
function ppr_v1_require_perm(string $perm): array {
    $u = ppr_current_user();
    if (!$u) rest_err('Login required', 401);
    if (!ppr_user_has_perm($u, $perm)) rest_err('Permission denied: ' . $perm, 403);
    return $u;
}

// ---------- routes ----------
if ($path === '/' || $path === '') {
    if ($method === 'GET' || $method === 'HEAD') {
        rest_ok([
            'name' => 'PPR REST API',
            'version' => 'v1',
            'module' => 'ppr',
            'documentation' => '/api/ppr/v1/openapi.json',
            'health' => '/api/ppr/v1/health',
            'auth' => [
                'login' => 'POST /api/ppr/v1/auth/login',
                'sessionHeader' => 'Authorization: Bearer <token> or X-PPR-Session: <token>',
                'apiKeyHeader' => 'X-API-Key: <key> or Authorization: ApiKey <key>',
            ],
            'resources' => [
                'auth', 'health', 'api-keys', 'webhooks',
                'lines', 'projects', 'products', 'shifts', 'breaks', 'downtime-codes',
                'logs', 'reports', 'analytics', 'attachments', 'config', 'audit', 'backup', 'flush', 'ppcl-sync', 'cmms-line-sync', 'shift-lines',
            ],
            'legacyBase' => '/api/ppr/',
            'time' => date('c'),
        ]);
    }
    rest_err('Method not allowed', 405);
}

// OpenAPI document (public)
if (rest_match('openapi.json', $path) !== null && $method === 'GET') {
    $file = __DIR__ . '/openapi.json';
    if (!is_file($file)) rest_err('OpenAPI document missing', 404);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: public, max-age=300');
    readfile($file);
    exit;
}

// Health (public)
if (rest_match('health', $path) !== null) {
    if ($method === 'GET' || $method === 'HEAD') ppr_v1_legacy('health.php', 'GET');
    rest_err('Method not allowed', 405);
}

// Auth
if (($p = rest_match('auth/login', $path)) !== null) {
    if ($method === 'POST') ppr_v1_legacy('auth.php', 'POST', [], array_merge($body, ['action' => 'login']));
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/logout', $path) !== null) {
    if ($method === 'POST') ppr_v1_legacy('auth.php', 'POST', [], ['action' => 'logout']);
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/password', $path) !== null) {
    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        ppr_v1_legacy('auth.php', 'POST', [], array_merge($body, ['action' => 'changePassword']));
    }
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/me', $path) !== null || rest_match('auth', $path) !== null) {
    if ($method === 'GET') ppr_v1_legacy('auth.php', 'GET');
    rest_err('Method not allowed', 405);
}

// API Keys management (legacy + REST)
if (rest_match('api-keys', $path) !== null) {
    if ($method === 'GET') ppr_v1_legacy('api_keys.php', 'GET', $query);
    if ($method === 'POST') ppr_v1_legacy('api_keys.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('api-keys/{id}', $path)) !== null) {
    if ($method === 'DELETE') ppr_v1_legacy('api_keys.php', 'DELETE', [], array_merge($body, ['id' => $p['id']]));
    if ($method === 'PATCH' || $method === 'PUT') {
        ppr_v1_legacy('api_keys.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['id' => $p['id']]));
    }
    rest_err('Method not allowed', 405);
}

// Webhooks
if (rest_match('webhooks', $path) !== null) {
    if ($method === 'GET') ppr_v1_legacy('webhooks.php', 'GET', $query);
    if ($method === 'POST') ppr_v1_legacy('webhooks.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('webhooks/{id}', $path)) !== null) {
    if ($method === 'DELETE') ppr_v1_legacy('webhooks.php', 'DELETE', [], array_merge($body, ['id' => $p['id']]));
    if ($method === 'PATCH' || $method === 'PUT') {
        ppr_v1_legacy('webhooks.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['id' => $p['id']]));
    }
    rest_err('Method not allowed', 405);
}

// Attachments
if (rest_match('attachments', $path) !== null) {
    if ($method === 'GET') ppr_v1_legacy('attachments.php', 'GET', $query);
    if ($method === 'POST') {
        /* an upload is multipart: the file and the fields go on as they came; a JSON body is forwarded as before
           (and answered by the module endpoint: it carries no file) */
        if (rest_is_multipart()) ppr_v1_upload('attachments.php', $query);
        ppr_v1_legacy('attachments.php', 'POST', $query, $body);
    }
    if ($method === 'DELETE') ppr_v1_legacy('attachments.php', 'DELETE', $query, $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('attachments/{id}', $path)) !== null) {
    if ($method === 'GET') ppr_v1_legacy('attachments.php', 'GET', array_merge($query, ['id' => $p['id'], 'download' => '1']));
    if ($method === 'DELETE') ppr_v1_legacy('attachments.php', 'DELETE', [], ['id' => $p['id']]);
    rest_err('Method not allowed', 405);
}

// Simple resource map: collection path => legacy file
$collections = [
    /* 'users' is withdrawn (410 above, 2026-10-14): people are managed in People & Competence.
       'roles' is gone (2026-09-16): roles and permissions are CMMS Access & Roles only. */
    'lines' => ['file' => 'lines.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.config.edit'],
    'projects' => ['file' => 'projects.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.config.edit'],
    'products' => ['file' => 'products.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.config.edit'],
    'shifts' => ['file' => 'shifts.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.config.edit'],
    /* breaks.php has never answered GET (the breaks come with GET /shifts): since 2026-10-14 the gateway does not route
       or permission-check a GET here at all ('get' => false) - it answers the 405 breaks.php gave, in its shape. Writes stay. */
    'breaks' => ['file' => 'breaks.php', 'get' => false, 'permWrite' => 'ppr.config.edit'],
    'downtime-codes' => ['file' => 'downtime.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.config.edit'],
    'audit' => ['file' => 'audit.php', 'permGet' => 'ppr.audit.view'],
    'config' => ['file' => 'config.php', 'permGet' => 'ppr.view', 'permWrite' => 'ppr.settings'],
];

foreach ($collections as $name => $meta) {
    if (rest_match($name, $path) !== null) {
        if ($method === 'GET' || $method === 'HEAD') {
            if (($meta['get'] ?? true) === false) rest_err('Method not allowed', 405);
            if (!empty($meta['permGet'])) ppr_v1_require_perm($meta['permGet']);
            ppr_v1_legacy($meta['file'], 'GET', $query);
        }
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            /* the write permission ('permWrite') is the module endpoint's to enforce */
            ppr_v1_legacy($meta['file'], $method === 'PUT' ? 'PUT' : $method, $query, $body);
        }
        rest_err('Method not allowed', 405);
    }
    // item by id where legacy uses body id
    if (($p = rest_match($name . '/{id}', $path)) !== null) {
        if ($method === 'GET') {
            if (($meta['get'] ?? true) === false) rest_err('Method not allowed', 405);
            $listKeyMap = [
                'lines' => ['lines', 'line'],
                'projects' => ['projects', 'project'],
                'products' => ['products', 'product'],
                'shifts' => ['shifts', 'shift'],
                'downtime-codes' => ['codes', 'code'],
                'audit' => ['events', 'event'],
                'config' => ['meta', 'meta'],
            ];
            if (!isset($listKeyMap[$name])) {
                rest_err('GET by id not supported for this resource', 501);
            }
            if (!empty($meta['permGet'])) ppr_v1_require_perm($meta['permGet']);
            $json = rest_legacy_call($legacyDir . '/' . $meta['file'], 'GET', $query, null, ppr_v1_headers());
            /* the endpoint's refusal IS the answer - a refusal has no list to search, and used to become "Not found" */
            if (($json['status'] ?? '') === 'error' || (int)($json['_http'] ?? 200) >= 400) rest_emit_legacy_json($json);
            [$listKey, $itemKey] = $listKeyMap[$name];
            $found = null;
            /* config is one object: config.php answers its fields at the top level. Only those go in {config} - the
               whole answer, status and _http included, did until 2026-10-14 (OP-54). */
            if ($name === 'config') {
                $cfg = $json;
                unset($cfg['status'], $cfg['apiVersion'], $cfg['message'], $cfg['_http'], $cfg['_headers']);
                rest_ok(['config' => $cfg]);
            }
            foreach ($json[$listKey] ?? [] as $item) {
                if (($item['id'] ?? '') === $p['id']
                    || ($item['slug'] ?? '') === $p['id']
                    || ($item['code'] ?? '') === $p['id']) {
                    $found = $item;
                    break;
                }
            }
            if (!$found) rest_err('Not found', 404);
            rest_ok([$itemKey => $found]);
        }
        if (in_array($method, ['PUT', 'PATCH'], true)) {
            $body['id'] = $p['id'];
            ppr_v1_legacy($meta['file'], $method === 'PUT' ? 'PUT' : 'PATCH', $query, $body);
        }
        if ($method === 'DELETE') {
            ppr_v1_legacy($meta['file'], 'DELETE', array_merge($query, ['id' => $p['id']]), ['id' => $p['id']]);
        }
        rest_err('Method not allowed', 405);
    }
}

// Logs
if (rest_match('logs', $path) !== null) {
    if ($method === 'GET' || $method === 'HEAD') ppr_v1_legacy('logs.php', 'GET', $query);
    if ($method === 'POST') ppr_v1_legacy('logs.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('logs/{id}', $path)) !== null) {
    if ($method === 'GET') {
        ppr_v1_require_perm('ppr.view');
        $log = ppr_fetch_log($pdo, $p['id']);
        if (!$log) rest_err('WorkBlock not found', 404);
        // project scope
        $u = ppr_current_user();
        if ($u && empty($u['allProjects']) && is_array($u['projectIds'] ?? null)) {
            if (!in_array($log['projectId'] ?? '', $u['projectIds'], true)) {
                rest_err('Not allowed for this project', 403);
            }
        }
        rest_ok(['log' => $log]);
    }
    if ($method === 'PATCH' || $method === 'PUT') {
        $body['id'] = $p['id'];
        if (empty($body['action'])) $body['action'] = 'update';
        ppr_v1_legacy('logs.php', 'PATCH', [], $body);
    }
    if ($method === 'DELETE') {
        // soft: void
        ppr_v1_legacy('logs.php', 'PATCH', [], [
            'id' => $p['id'],
            'action' => 'void',
            'voidReason' => $body['reason'] ?? $body['voidReason'] ?? 'voided via REST',
        ]);
    }
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('logs/{id}/actions/{action}', $path)) !== null) {
    if ($method === 'POST') {
        $action = strtolower((string)$p['action']);
        $payload = array_merge($body, ['id' => $p['id'], 'action' => $action]);
        if ($action === 'overtime') {
            $payload['action'] = 'addOvertime';
            $payload['addOvertime'] = true;
        }
        ppr_v1_legacy('logs.php', 'PATCH', [], $payload);
    }
    rest_err('Method not allowed', 405);
}

// Reports
if (rest_match('reports', $path) !== null || rest_match('reports/generate', $path) !== null) {
    if ($method === 'POST') {
        $payload = $body;
        if (empty($payload['action'])) $payload['action'] = 'generate';
        ppr_v1_legacy('reports.php', 'POST', [], $payload);
    }
    rest_err('Method not allowed', 405);
}
if (rest_match('reports/export', $path) !== null) {
    if ($method === 'POST') {
        ppr_v1_legacy('reports.php', 'POST', [], array_merge($body, ['action' => 'export']));
    }
    rest_err('Method not allowed', 405);
}

// Analytics
if (($p = rest_match('analytics/{view}', $path)) !== null) {
    if ($method === 'GET') {
        ppr_v1_legacy('analytics.php', 'GET', array_merge($query, ['view' => $p['view']]));
    }
    rest_err('Method not allowed', 405);
}
if (rest_match('analytics', $path) !== null && $method === 'GET') {
    ppr_v1_legacy('analytics.php', 'GET', array_merge($query, ['view' => $query['view'] ?? 'dashboard']));
}

// Backup
if (rest_match('backup', $path) !== null || rest_match('backup/export', $path) !== null) {
    if ($method === 'GET' || $method === 'POST') {
        ppr_v1_legacy('backup.php', 'GET', array_merge($query, ['action' => 'export']));
    }
    rest_err('Method not allowed', 405);
}
if (rest_match('backup/restore', $path) !== null) {
    if ($method === 'POST') ppr_v1_legacy('backup.php', 'POST', [], array_merge($body, ['action' => 'restore']));
    rest_err('Method not allowed', 405);
}

// Flush
if (rest_match('flush', $path) !== null) {
    if ($method === 'POST') ppr_v1_legacy('flush.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}

// PPCL sync
if (rest_match('ppcl-sync', $path) !== null) {
    if ($method === 'POST' || $method === 'GET') ppr_v1_legacy('ppcl_sync.php', $method === 'GET' ? 'GET' : 'POST', $query, $body);
    rest_err('Method not allowed', 405);
}

// CMMS production line sync
if (rest_match('cmms-line-sync', $path) !== null) {
    if ($method === 'POST' || $method === 'GET') ppr_v1_legacy('cmms_line_sync.php', $method === 'GET' ? 'GET' : 'POST', $query, $body);
    rest_err('Method not allowed', 405);
}

// Shift line on/off roster
if (rest_match('shift-lines', $path) !== null) {
    if ($method === 'POST' || $method === 'GET' || $method === 'PUT' || $method === 'PATCH') {
        ppr_v1_legacy('shift_lines.php', $method === 'GET' ? 'GET' : 'POST', $query, $body);
    }
    rest_err('Method not allowed', 405);
}

rest_err('Not found: ' . $path, 404, [
    'hint' => 'See GET /api/ppr/v1/ for resource list or /api/ppr/v1/openapi.json',
]);
