<?php
/**
 * PPR — Production Performance Reporting (shared PDO, schema, RBAC).
 * Independent of PPCL. Tables prefixed ppr_ in workshop_db.
 */
require_once __DIR__ . '/../../inc/api_fatal.php';  // uncaught -> JSON 500 + log, not an empty body
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Same-origin only. This previously echoed $_SERVER['HTTP_ORIGIN'] straight back
// alongside Allow-Credentials: true, which lets any website name itself as an
// allowed origin and read authenticated responses. The studios and this API are
// served from the same host, so matching the request's own Host preserves every
// real use of the LAN setup this was written for. Audit 2026-09-06.
$ppr_origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($ppr_origin !== '') {
    $ppr_host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ppr_host !== '' && in_array($ppr_origin, ['https://' . $ppr_host, 'http://' . $ppr_host], true)) {
        header('Access-Control-Allow-Origin: ' . $ppr_origin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-PPR-Session, X-API-Key, X-HTTP-Method-Override, X-Request-Id');
    }
}
header('Vary: Origin');
if ((PHP_SAPI !== 'cli') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* the module's functions (2026-10-13): everything below the preamble moved to inc/ppr_core.php */
require_once dirname(__DIR__, 2) . '/inc/ppr_core.php';
