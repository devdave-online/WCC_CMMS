<?php
/**
 * PPCL REST API v1
 *
 * Base: /api/ppcl/v1/
 * Auth: Bearer <session> | X-PPCL-Session | X-API-Key | Authorization: ApiKey <key>
 *
 * Legacy studio endpoints under /api/ppcl/*.php remain supported.
 */
require_once dirname(__DIR__, 2) . '/_rest_kit.php';
require_once dirname(__DIR__) . '/db.php';

rest_cors('ppcl');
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
    rest_note_gone('ppcl', $method . ' ' . $path);
    rest_err('Gone: account administration through the PPCL API was withdrawn on 2026-10-14 and nothing was read or changed. '
        . 'People - accounts, roles, permissions and passwords - are managed in People & Competence (/_pcm/).', 410, [
        'use' => '/_pcm/',
        'replacements' => ['people' => '/_pcm/people.php', 'roles' => '/_pcm/roles.php'],
    ]);
}

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
} catch (Throwable $e) {
    /* the connection error names the database user and host: it goes to the log, not to the caller (P3-114) */
    error_log('[WCC ppcl v1] database unavailable: ' . $e->getMessage());
    rest_err('Database unavailable', 503);
}

$query = rest_query();
$body = rest_json_body();
$legacyDir = dirname(__DIR__);

function ppcl_v1_legacy(string $file, string $method, array $query = [], ?array $body = null): void {
    global $legacyDir;
    $json = rest_legacy_call($legacyDir . DIRECTORY_SEPARATOR . $file, $method, $query, $body);
    rest_emit_legacy_json($json);
}

/** An upload: the multipart body as it came (the file and the form fields) to the module endpoint (OP-54). */
function ppcl_v1_upload(string $file, array $query = []): void {
    global $legacyDir;
    $json = rest_legacy_call($legacyDir . DIRECTORY_SEPARATOR . $file, 'POST', $query, null, [], rest_multipart_body());
    rest_emit_legacy_json($json);
}

// Root
if ($path === '/' || $path === '') {
    if ($method === 'GET' || $method === 'HEAD') {
        rest_ok([
            'name' => 'PPCL REST API',
            'version' => 'v1',
            'module' => 'ppcl',
            'documentation' => '/api/ppcl/v1/openapi.json',
            'health' => '/api/ppcl/v1/health',
            'auth' => [
                'login' => 'POST /api/ppcl/v1/auth/login',
                'sessionHeader' => 'Authorization: Bearer <token> or X-PPCL-Session: <token>',
                'apiKeyHeader' => 'X-API-Key: <key> or Authorization: ApiKey <key>',
            ],
            'resources' => [
                'auth', 'health', 'store', 'records', 'drafts', 'entities',
                'buildings', 'projects', 'families', 'products', 'processes', 'lines',
                'api-keys', 'webhooks', 'attachments',
                'analytics', 'audit', 'flush',
            ],
            'legacyBase' => '/api/ppcl/',
            'time' => date('c'),
        ]);
    }
    rest_err('Method not allowed', 405);
}

if (rest_match('openapi.json', $path) !== null && $method === 'GET') {
    $file = __DIR__ . '/openapi.json';
    if (!is_file($file)) rest_err('OpenAPI document missing', 404);
    header('Content-Type: application/json; charset=UTF-8');
    readfile($file);
    exit;
}

if (rest_match('health', $path) !== null) {
    if ($method === 'GET' || $method === 'HEAD') ppcl_v1_legacy('health.php', 'GET');
    rest_err('Method not allowed', 405);
}

// Auth
if (rest_match('auth/login', $path) !== null) {
    if ($method === 'POST') ppcl_v1_legacy('auth.php', 'POST', [], array_merge($body, ['action' => 'login']));
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/logout', $path) !== null) {
    if ($method === 'POST') ppcl_v1_legacy('auth.php', 'POST', [], ['action' => 'logout']);
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/password', $path) !== null) {
    if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        ppcl_v1_legacy('auth.php', 'POST', [], array_merge($body, ['action' => 'changePassword']));
    }
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/verify-approver', $path) !== null) {
    if ($method === 'POST') ppcl_v1_legacy('auth.php', 'POST', [], array_merge($body, ['action' => 'verifyApprover']));
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/approvers', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('auth.php', 'GET', ['approvers' => '1']);
    rest_err('Method not allowed', 405);
}
if (rest_match('auth/me', $path) !== null || rest_match('auth', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('auth.php', 'GET');
    rest_err('Method not allowed', 405);
}

// API keys
if (rest_match('api-keys', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('api_keys.php', 'GET', $query);
    if ($method === 'POST') ppcl_v1_legacy('api_keys.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('api-keys/{id}', $path)) !== null) {
    if ($method === 'DELETE') ppcl_v1_legacy('api_keys.php', 'DELETE', [], array_merge($body, ['id' => $p['id']]));
    if ($method === 'PATCH' || $method === 'PUT') {
        ppcl_v1_legacy('api_keys.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['id' => $p['id']]));
    }
    rest_err('Method not allowed', 405);
}

// Webhooks
if (rest_match('webhooks', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('webhooks.php', 'GET', $query);
    if ($method === 'POST') ppcl_v1_legacy('webhooks.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('webhooks/{id}', $path)) !== null) {
    if ($method === 'DELETE') ppcl_v1_legacy('webhooks.php', 'DELETE', [], array_merge($body, ['id' => $p['id']]));
    if ($method === 'PATCH' || $method === 'PUT') {
        ppcl_v1_legacy('webhooks.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['id' => $p['id']]));
    }
    rest_err('Method not allowed', 405);
}

// Attachments
if (rest_match('attachments', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('attachments.php', 'GET', $query);
    if ($method === 'POST') {
        /* an upload is multipart: the file and the fields go on as they came; a JSON body is forwarded as before
           (and answered by the module endpoint: it carries no file) */
        if (rest_is_multipart()) ppcl_v1_upload('attachments.php', $query);
        ppcl_v1_legacy('attachments.php', 'POST', $query, $body);
    }
    if ($method === 'DELETE') ppcl_v1_legacy('attachments.php', 'DELETE', $query, $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('attachments/{id}', $path)) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('attachments.php', 'GET', array_merge($query, ['id' => $p['id'], 'download' => '1']));
    if ($method === 'DELETE') ppcl_v1_legacy('attachments.php', 'DELETE', [], ['id' => $p['id']]);
    rest_err('Method not allowed', 405);
}

// Entity-level CRUD
if (rest_match('entities', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('entities.php', 'GET', $query);
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        ppcl_v1_legacy('entities.php', $method === 'PUT' ? 'PUT' : $method, $query, $body);
    }
    rest_err('Method not allowed', 405);
}

// Analytics
if (rest_match('analytics', $path) !== null || ($p = rest_match('analytics/{view}', $path)) !== null) {
    if ($method === 'GET') {
        $q = $query;
        if (!empty($p['view'])) $q['view'] = $p['view'];
        ppcl_v1_legacy('analytics.php', 'GET', $q);
    }
    rest_err('Method not allowed', 405);
}

// Store
if (rest_match('store', $path) !== null) {
    if ($method === 'GET' || $method === 'HEAD') ppcl_v1_legacy('store.php', 'GET', $query);
    if ($method === 'PUT' || $method === 'POST' || $method === 'PATCH') {
        $payload = $body;
        if (!isset($payload['store']) && (isset($payload['buildings']) || isset($payload['processes']))) {
            $payload = ['store' => $body];
        }
        ppcl_v1_legacy('store.php', 'POST', [], $payload);
    }
    rest_err('Method not allowed', 405);
}

// Hierarchy resource aliases — entity CRUD when possible, else store slice
$entityAliases = [
    'buildings' => 'buildings',
    'projects' => 'projects',
    'products' => 'products',
    'processes' => 'processes',
    'lines' => 'lines',
    'families' => 'families',
];
foreach ($entityAliases as $route => $etype) {
    if (rest_match($route, $path) !== null) {
        if ($method === 'GET') ppcl_v1_legacy('entities.php', 'GET', array_merge($query, ['type' => $etype]));
        if ($method === 'POST') ppcl_v1_legacy('entities.php', 'POST', [], array_merge($body, ['type' => $etype]));
        if (in_array($method, ['PUT', 'PATCH'], true)) {
            ppcl_v1_legacy('entities.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['type' => $etype]));
        }
        if ($method === 'DELETE') ppcl_v1_legacy('entities.php', 'DELETE', [], array_merge($body, ['type' => $etype]));
        rest_err('Method not allowed', 405);
    }
    if (($p = rest_match($route . '/{id}', $path)) !== null) {
        if ($method === 'GET') ppcl_v1_legacy('entities.php', 'GET', array_merge($query, ['type' => $etype, 'id' => $p['id']]));
        if (in_array($method, ['PUT', 'PATCH'], true)) {
            ppcl_v1_legacy('entities.php', $method === 'PUT' ? 'PUT' : 'PATCH', [], array_merge($body, ['type' => $etype, 'id' => $p['id']]));
        }
        if ($method === 'DELETE') ppcl_v1_legacy('entities.php', 'DELETE', [], ['type' => $etype, 'id' => $p['id']]);
        rest_err('Method not allowed', 405);
    }
}

// Records
if (rest_match('records', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('records.php', 'GET', $query);
    if ($method === 'POST') {
        $payload = $body;
        if (!isset($payload['record']) && !empty($payload['id'])) $payload = ['record' => $body];
        ppcl_v1_legacy('records.php', 'POST', [], $payload);
    }
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('records/{id}', $path)) !== null) {
    if ($method === 'GET') {
        $json = rest_legacy_call($legacyDir . '/records.php', 'GET', array_merge($query, ['includeVoided' => '1', 'limit' => '5000']), null);
        /* the legacy refusal IS the answer: an anonymous caller (401) or one without permission (403) used to be told
           "Record not found", because the error body has no records to search (2026-10-14) */
        if (($json['status'] ?? '') === 'error') { rest_emit_legacy_json($json); }
        foreach ($json['records'] ?? [] as $rec) {
            if (($rec['id'] ?? '') === $p['id'] || ($rec['recordNumber'] ?? '') === $p['id']) {
                rest_ok(['record' => $rec]);
            }
        }
        rest_err('Record not found', 404);
    }
    if ($method === 'PATCH' || $method === 'PUT') {
        $payload = array_merge($body, ['id' => $p['id']]);
        if (empty($payload['action'])) $payload['action'] = 'void';
        ppcl_v1_legacy('records.php', 'PATCH', [], $payload);
    }
    if ($method === 'DELETE') {
        ppcl_v1_legacy('records.php', 'DELETE', ['id' => $p['id']], ['id' => $p['id']]);
    }
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('records/{id}/void', $path)) !== null) {
    if ($method === 'POST') {
        ppcl_v1_legacy('records.php', 'PATCH', [], [
            'id' => $p['id'],
            'action' => 'void',
            /* no default reason (OP-53): a void needs one, so a call without it gets the endpoint's 400 "Void reason required" */
            'reason' => $body['reason'] ?? $body['voidReason'] ?? '',
        ]);
    }
    rest_err('Method not allowed', 405);
}

// Drafts
if (rest_match('drafts', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('drafts.php', 'GET', $query);
    if ($method === 'POST' || $method === 'PUT') ppcl_v1_legacy('drafts.php', 'POST', [], $body);
    if ($method === 'DELETE') ppcl_v1_legacy('drafts.php', 'DELETE', $query, $body);
    rest_err('Method not allowed', 405);
}
if (($p = rest_match('drafts/{processId}', $path)) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('drafts.php', 'GET', ['processId' => $p['processId']]);
    if ($method === 'PUT' || $method === 'POST') {
        ppcl_v1_legacy('drafts.php', 'POST', [], [
            'processId' => $p['processId'],
            'draft' => $body['draft'] ?? $body,
        ]);
    }
    if ($method === 'DELETE') ppcl_v1_legacy('drafts.php', 'DELETE', ['processId' => $p['processId']], ['processId' => $p['processId']]);
    rest_err('Method not allowed', 405);
}

/* /users is withdrawn (410 at the top, 2026-10-14): people are managed in People & Competence.
   /roles is gone (2026-09-16): roles and permissions are CMMS Access & Roles only. */

// Audit / flush / import
if (rest_match('audit', $path) !== null) {
    if ($method === 'GET') ppcl_v1_legacy('audit.php', 'GET', $query);
    if ($method === 'POST') ppcl_v1_legacy('audit.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
if (rest_match('flush', $path) !== null) {
    if ($method === 'POST') ppcl_v1_legacy('flush.php', 'POST', [], $body);
    rest_err('Method not allowed', 405);
}
/**
 * import — 410 Gone, deliberately.
 *
 * This proxied to api/ppcl/import_csv.php, which took its file path from $_GET['file']
 * with no authentication and would read and import any server-readable file. The audit
 * made it cli_only.php, and this route was left pointing at it - so it answered a plain
 * "403 CLI only" that the proxy turned into an opaque HTTP 500 for every caller,
 * anonymous or admin. Found by verify_rest_routes.php on 2026-09-10.
 *
 * 410 rather than 404: the resource existed and was withdrawn on purpose, and saying so
 * is more useful to a client than pretending it was never there.
 */
if (rest_match('import', $path) !== null || rest_match('import/csv', $path) !== null) {
    rest_err('Gone: CSV import is a command-line tool, not an API endpoint.', 410, [
        'reason' => 'The HTTP form accepted an arbitrary server file path without authentication.',
        'use'    => 'php api/ppcl/import_csv.php <path-to.csv>',
    ]);
}

rest_err('Not found: ' . $path, 404, [
    'hint' => 'See GET /api/ppcl/v1/ for resource list or /api/ppcl/v1/openapi.json',
]);
