<?php
require_once __DIR__ . '/../inc/self_request.php';
/**
 * Shared REST helpers for PPR/PPCL v1 gateways.
 * Path parsing, CORS, method override, JSON body cache.
 */

function rest_request_path(): string {
    // Prefer PATH_INFO: /api/ppr/v1/index.php/logs/123
    $pi = $_SERVER['PATH_INFO'] ?? '';
    if (is_string($pi) && $pi !== '' && $pi !== '/') {
        return '/' . trim($pi, '/');
    }
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    // Strip .../v1 or .../v1/index.php
    if (preg_match('#/v1(?:/index\.php)?(/.*)?$#i', $uri, $m)) {
        $rest = $m[1] ?? '';
        if ($rest === '' || $rest === '/') {
            return '/';
        }
        $trimmed = rtrim($rest, '/');
        return $trimmed !== '' ? $trimmed : '/';
    }
    return '/';
}

function rest_method(): string {
    $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($m === 'POST') {
        $override = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? '';
        if ($override !== '') return strtoupper(trim($override));
    }
    return $m;
}

function rest_json_body(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        $cached = [];
        return $cached;
    }
    $data = json_decode($raw, true);
    $cached = is_array($data) ? $data : [];
    return $cached;
}

function rest_query(): array {
    return $_GET;
}

function rest_cors(string $module): void {
    // Same-origin only. This previously reflected HTTP_ORIGIN and fell back to '*',
    // both alongside Allow-Credentials: true. Audit 2026-09-06.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host   = $_SERVER['HTTP_HOST'] ?? '';
    header('Vary: Origin');
    if ($origin !== '' && $host !== ''
        && in_array($origin, ['https://' . $host, 'http://' . $host], true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS, HEAD');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, X-PPR-Session, X-PPCL-Session, X-HTTP-Method-Override, X-Request-Id');
    header('Access-Control-Expose-Headers: X-Request-Id, X-API-Version, Content-Disposition');
    header('X-API-Version: v1');
    header('X-API-Module: ' . $module);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function rest_request_id(): string {
    $id = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
    if ($id === '') $id = bin2hex(random_bytes(8));
    header('X-Request-Id: ' . $id);
    return $id;
}

/**
 * Match route pattern like "logs/{id}/actions/{action}" against path segments.
 * @return array<string,string>|null
 */
function rest_match(string $pattern, string $path): ?array {
    $pattern = trim($pattern, '/');
    $path = trim($path, '/');
    if ($pattern === '' && ($path === '' || $path === '/')) return [];
    $pp = $pattern === '' ? [] : explode('/', $pattern);
    $ps = $path === '' ? [] : explode('/', $path);
    if (count($pp) !== count($ps)) return null;
    $params = [];
    for ($i = 0; $i < count($pp); $i++) {
        if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $pp[$i], $m)) {
            $params[$m[1]] = rawurldecode($ps[$i]);
        } elseif (strcasecmp($pp[$i], $ps[$i]) !== 0) {
            return null;
        }
    }
    return $params;
}

function rest_ok(array $data = [], int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(array_merge(['status' => 'success', 'apiVersion' => 'v1'], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function rest_err(string $message, int $code = 400, array $extra = []): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(array_merge([
        'status' => 'error',
        'apiVersion' => 'v1',
        'message' => $message,
        'error' => [
            'code' => $code,
            'message' => $message,
        ],
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * One server-log line for a call to a withdrawn route, so a forgotten client still calling it can be found. It does
 * not load inc/ratelimit.php for the client address: that file opens the database connection when it is loaded, and a
 * withdrawn route answers 410 without the database (with the database down, it answered 500).
 */
function rest_note_gone(string $module, string $what): void
{
    $ip = function_exists('wcc_client_ip') ? wcc_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '?');
    error_log('[WCC ' . $module . ' v1] withdrawn route called (410): ' . substr($what, 0, 200) . ' from ' . $ip);
}

/** Is the request being served a multipart/form-data body (an upload)? */
function rest_is_multipart(): bool
{
    return stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0;
}

/** "40M" (php.ini shorthand) -> bytes; 0 for no limit or a value that cannot be read. */
function rest_ini_bytes(string $v): int
{
    $v = trim($v);
    if ($v === '' || !preg_match('/^(\d+)\s*([kmg]?)$/i', $v, $m)) { return 0; }
    $n = (int)$m[1];
    return match (strtolower((string)$m[2])) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
}

/**
 * The upload being served, as CURLOPT_POSTFIELDS for the module endpoint (OP-54, 2026-10-14): every form field as it
 * came (nested names flattened to "a[b]") and every uploaded file as a CURLFile on PHP's temporary copy, under the
 * name the client gave it. The gateway judges nothing of what it passes on - the module endpoint's permission, type,
 * size (8 MB), record and storage checks are the only ones. It refuses only what it cannot pass on: a body PHP did not
 * take at all (over post_max_size, 413), a file PHP did not take (over upload_max_filesize 413, broken off 400), and a
 * field carrying several files (400 - the module endpoints read one, field "file").
 *
 * @return array<string, string|CURLFile>
 */
function rest_multipart_body(): array
{
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $max = rest_ini_bytes((string)ini_get('post_max_size'));
    if ($_POST === [] && $_FILES === [] && $max > 0 && $len > $max) {
        rest_err('The request body is larger than this server accepts (post_max_size ' . ini_get('post_max_size') . '): nothing was passed on.', 413);
    }
    $fields = [];
    $flat = static function (string $name, $value) use (&$flat, &$fields): void {
        if (is_array($value)) {
            foreach ($value as $k => $v) { $flat($name . '[' . $k . ']', $v); }
            return;
        }
        $fields[$name] = (string)$value;
    };
    foreach ($_POST as $k => $v) { $flat((string)$k, $v); }
    foreach ($_FILES as $k => $f) {
        if (!is_array($f) || is_array($f['name'] ?? null)) {
            rest_err('One file per field: the field "' . $k . '" carries several (the module endpoint reads one, field "file").', 400);
        }
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) { continue; }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            rest_err('The file is larger than this server accepts (upload_max_filesize ' . ini_get('upload_max_filesize') . '): nothing was passed on.', 413);
        }
        $tmp = (string)($f['tmp_name'] ?? '');
        if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
            rest_err('Upload failed', 400);
        }
        /* the type is the module endpoint's to decide (by extension): the client's claim is not passed on */
        $fields[(string)$k] = new CURLFile($tmp, 'application/octet-stream', (string)($f['name'] ?? 'file'));
    }
    return $fields;
}

/**
 * Internal sub-request to legacy PHP endpoint (same host filesystem).
 * Returns decoded JSON array or throws RuntimeException.
 * $multipart (rest_multipart_body()) sends a POST as multipart/form-data instead of the JSON body.
 *
 * @param array<string, string|CURLFile>|null $multipart
 */
function rest_legacy_call(
    string $scriptAbsolutePath,
    string $method,
    array $query = [],
    ?array $jsonBody = null,
    array $extraHeaders = [],
    ?array $multipart = null
): array {
    if (!is_file($scriptAbsolutePath)) {
        throw new RuntimeException('Legacy endpoint missing: ' . basename($scriptAbsolutePath));
    }
    $method = strtoupper($method);
    if ($multipart !== null && $method !== 'POST') {
        throw new RuntimeException('A multipart body is sent with POST only');
    }
    $qs = http_build_query($query);
    /* https, NOT http. A21 gave api/ its own RewriteEngine, which turned every plain-HTTP
       request to /api/* into a 301 - and this call sets no CURLOPT_FOLLOWLOCATION, so the
       whole v1 REST surface (every route that proxies to a legacy endpoint) started
       returning HTTP 500 on a failed JSON decode of a redirect page. Verified broken and
       then fixed on 2026-09-10 against /api/ppr/v1/health and /api/ppcl/v1/health.
       verify_peer is off: this is a loopback call to a locally-issued certificate.
       2026-10-12: no longer https://127.0.0.1 and a path cut at "/htdocs/" - both held only on the
       XAMPP box; behind the Docker demo's TLS proxy the app speaks plain HTTP. The call now mirrors
       the request being served (inc/self_request.php). */
    $url = wcc_self_url($scriptAbsolutePath, $qs);

    /* a multipart body sets its own Content-Type (with the boundary); "Expect:" keeps curl from waiting on a 100-continue */
    $headers = array_merge(['Accept: application/json'], $multipart === null ? ['Content-Type: application/json'] : ['Expect:'], wcc_self_headers());
    /* the client this gateway is serving - the legacy endpoint sees this loopback call, not the caller
       (inc/ratelimit.php wcc_client_ip believes the header only from loopback) */
    require_once __DIR__ . '/../inc/ratelimit.php';
    $headers[] = 'X-WCC-Gateway-Client: ' . wcc_client_ip();
    foreach ($extraHeaders as $h) $headers[] = $h;

    // Forward auth headers (getallheaders fallback — Apache often omits Authorization from $_SERVER)
    $authMap = [
        'X-PPR-Session' => null,
        'X-PPCL-Session' => null,
        'Authorization' => null,
        'X-API-Key' => null,
        'X-WCC-Device' => null,   /* OP-80: a paired phone's token, accepted by PPR and PPCL as by every CMMS endpoint */
    ];
    foreach (array_keys($authMap) as $hn) {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $hn));
        if (!empty($_SERVER[$serverKey])) {
            $authMap[$hn] = (string)$_SERVER[$serverKey];
        }
    }
    if (empty($authMap['Authorization']) && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authMap['Authorization'] = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('getallheaders')) {
        $all = getallheaders();
        if (is_array($all)) {
            foreach ($all as $k => $v) {
                foreach (array_keys($authMap) as $hn) {
                    if (strcasecmp((string)$k, $hn) === 0 && ($authMap[$hn] === null || $authMap[$hn] === '')) {
                        $authMap[$hn] = (string)$v;
                    }
                }
            }
        }
    }
    foreach ($authMap as $hn => $val) {
        if ($val !== null && $val !== '') {
            $headers[] = $hn . ': ' . $val;
        }
    }
    /* X-09: a queued action's id and when it was made belong to the request too - the module endpoint takes the action
       once only if it sees them (2026-10-28: the gateway dropped both, so a phone's resend through /v1 was taken twice) */
    foreach (['X-Client-Action-Id', 'X-Client-Made-At'] as $hn) {
        $val = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $hn))] ?? '';
        if (is_string($val) && $val !== '' && strpbrk($val, "\r\n") === false) {
            $headers[] = $hn . ': ' . $val;
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HEADER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    if ($multipart !== null) {
        /* the upload as it came: an array makes curl send multipart/form-data, each CURLFile as a file part (OP-54).
           Until 2026-10-14 only the JSON body below was forwarded, so POST /v1/attachments always answered 400. */
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    } elseif ($jsonBody !== null && !in_array($method, ['GET', 'HEAD'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Legacy call failed: ' . $err);
    }
    $headerBlob = substr($raw, 0, $hs);
    $body = substr($raw, $hs);

    // Pass through files (CSV/XLS/backup, attachment downloads). Any Content-Disposition counts, inline too: an attachment
    // image is sent inline, and went on to json_decode() below as an HTTP 500 until 2026-10-14. The endpoint's safety
    // headers travel with the file - nosniff and the download's sandbox policy (OP-17) were dropped here before.
    if (preg_match('/^Content-Disposition:/mi', $headerBlob)
        || preg_match('/^Content-Type:\s*(text\/csv|application\/vnd|application\/octet|application\/pdf|image\/)/mi', $headerBlob)) {
        foreach (explode("\r\n", $headerBlob) as $line) {
            foreach (['Content-Type:', 'Content-Disposition:', 'X-Content-Type-Options:', 'Content-Security-Policy:', 'Cache-Control:'] as $keep) {
                if (stripos($line, $keep) === 0) { header($line, true); }
            }
        }
        http_response_code($code ?: 200);
        echo $body;
        exit;
    }

    $json = json_decode($body, true);
    if (!is_array($json)) {
        /**
         * A legacy endpoint that answers a non-JSON ERROR used to become an uncaught
         * RuntimeException here, and therefore an opaque HTTP 500 - so a deliberately
         * hardened endpoint (api/ppcl/import_csv.php is cli_only.php now, and answers
         * "403 CLI only" in plain text) looked to every caller like a server crash.
         * Found by verify_rest_routes.php on 2026-09-10.
         *
         * Pass the legacy status through instead. A 4xx stays a 4xx, which is the truth;
         * only a genuinely unreadable success is a server fault worth throwing on.
         * 2026-10-14 (OP-54): in the gateway's own envelope (apiVersion, error {code, message}, a JSON Content-Type) -
         * it was sent without one, and with a stray "_http".
         */
        if ($code >= 400) {
            rest_err('Upstream endpoint refused the request: ' . trim(strip_tags(substr($body, 0, 160))), $code);
        }
        throw new RuntimeException('Legacy non-JSON response HTTP ' . $code . ': ' . substr($body, 0, 200));
    }
    $json['_http'] = $code;
    return $json;
}

function rest_legacy_url_path(string $scriptAbsolutePath): string {
    // .../api/ppr/logs.php -> /api/ppr/logs.php, relative to the application root wherever it is installed
    return wcc_self_path($scriptAbsolutePath);
}

/**
 * A module endpoint's answer, sent on as the gateway's. A refusal keeps the endpoint's status, message and fields
 * (ref, redirect, errors, needApproval ...) and carries apiVersion and error {code, message} like every refusal the
 * gateway makes itself - until 2026-10-14 (OP-54) only a success got apiVersion. An answer of 400 or more is a refusal
 * whatever its body says: it is never sent on as "success".
 */
function rest_emit_legacy_json(array $json): void {
    $code = (int)($json['_http'] ?? 200);
    unset($json['_http'], $json['_headers']);
    if (($json['status'] ?? '') === 'error' || $code >= 400) {
        $code = $code >= 400 ? $code : 400;
        http_response_code($code);
        $json['status'] = 'error';
        if (!isset($json['apiVersion'])) $json['apiVersion'] = 'v1';
        if (!isset($json['error'])) $json['error'] = ['code' => $code, 'message' => (string)($json['message'] ?? '')];
    } else {
        http_response_code($code >= 100 ? $code : 200);
        if (!isset($json['status'])) $json['status'] = 'success';
        if (!isset($json['apiVersion'])) $json['apiVersion'] = 'v1';
    }
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($json, JSON_UNESCAPED_UNICODE);
    exit;
}

function rest_page_meta(array $query, int $defaultLimit = 100, int $maxLimit = 1000): array {
    $limit = min($maxLimit, max(1, (int)($query['limit'] ?? $defaultLimit)));
    $offset = max(0, (int)($query['offset'] ?? 0));
    $page = max(1, (int)($query['page'] ?? 1));
    if (!isset($query['offset']) && isset($query['page'])) {
        $offset = ($page - 1) * $limit;
    }
    return compact('limit', 'offset', 'page');
}
