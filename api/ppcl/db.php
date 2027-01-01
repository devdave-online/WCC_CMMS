<?php
/**
 * PPCL Studio — shared PDO connection (XAMPP defaults).
 */
require_once __DIR__ . '/../../inc/api_fatal.php';  // uncaught -> JSON 500 + log, not an empty body
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Same origin as the app. The previous version echoed $_SERVER['HTTP_ORIGIN'] back
// with Allow-Credentials: true, so any site could name itself an allowed origin and
// read authenticated responses. Matching the request's own Host keeps the intended
// LAN behaviour intact, since the studio and this API share a host. Audit 2026-09-06.
$ppcl_origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($ppcl_origin !== '') {
    $ppcl_host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ppcl_host !== '' && in_array($ppcl_origin, ['https://' . $ppcl_host, 'http://' . $ppcl_host], true)) {
        header('Access-Control-Allow-Origin: ' . $ppcl_origin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-PPCL-Session, X-API-Key, X-HTTP-Method-Override, X-Request-Id');
    }
}
header('Vary: Origin');
if ((PHP_SAPI !== 'cli') && ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* the module's functions (2026-10-13): everything below the preamble moved to inc/ppcl_core.php */
require_once dirname(__DIR__, 2) . '/inc/ppcl_core.php';
