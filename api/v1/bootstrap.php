<?php
/**
 * REST API Bootstrap for WCC CMMS
 * Provides auth, DB, helpers for v1 API
 */

require_once __DIR__ . '/../../inc/error.php';
require_once __DIR__ . '/../../inc/db.php';
// Shared identity + id allocation, so REST writes follow exactly the same rules as
// the web app (display-name stamping, collision-safe ticket ids, alias matching).
require_once __DIR__ . '/../../inc/techident.php';
require_once __DIR__ . '/../../inc/ticketid.php';
// NOTE: do NOT include auth.php here — it redirects browser-less requests to
// /login.php, which pre-empts this API's own X-API-Key / Basic auth
// (api_authenticate()). We only need a session + the RBAC engine.
if (session_status() === PHP_SESSION_NONE) {
require_once __DIR__ . '/../../inc/session.php'; // hardened session bootstrap
}
require_once __DIR__ . '/../../rbac.php';

header('Content-Type: application/json');
// Same-origin only. This was 'Access-Control-Allow-Origin: *' with an "Adjust in
// production" note; bootstrap.php:101-103 accepts a plain browser session as auth,
// so a wildcard let any page read v1 responses. Audit 2026-09-06.
header('Vary: Origin');
$v1_origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$v1_host   = $_SERVER['HTTP_HOST'] ?? '';
if ($v1_origin !== '' && $v1_host !== ''
    && in_array($v1_origin, ['https://' . $v1_host, 'http://' . $v1_host], true)) {
    header('Access-Control-Allow-Origin: ' . $v1_origin);
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function api_response($success, $data = null, $message = '', $status = 200, $meta = null) {
    http_response_code($status);
    $response = [
        'success' => $success,
        'data' => $data,
        'message' => $message,
        'timestamp' => date('c')
    ];
    if ($meta) {
        $response['meta'] = $meta;
    }
    echo json_encode($response);
    exit;
}

function api_error($message, $status = 400) {
    api_response(false, null, $message, $status);
}

/**
 * True if the user row may authenticate (status active, or legacy NULL/empty).
 */
function api_user_is_active(array $user): bool {
    $status = strtolower(trim((string)($user['status'] ?? 'active')));
    return $status === '' || $status === 'active';
}

/**
 * How the current request was authenticated: 'api_key', 'basic' or 'cookie'.
 * Set by api_authenticate() and read by api_require_csrf_if_cookie_auth() below.
 * The three branches cannot be told apart after the fact - api_authenticate() populates
 * $_SESSION on ALL of them - so it has to be recorded as it happens.
 */
$GLOBALS['wcc_v1_auth_mode'] = null;

/**
 * A18: require a CSRF token for state-changing requests authenticated by the CMMS
 * session COOKIE. Header-borne credentials are exempt - they cannot be sent
 * cross-origin without a preflight, so they are not CSRF-reachable.
 */
function api_require_csrf_if_cookie_auth(): void {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET' || $method === 'HEAD' || $method === 'OPTIONS') {
        return;   // safe methods change nothing
    }
    if (($GLOBALS['wcc_v1_auth_mode'] ?? '') !== 'cookie') {
        return;   // API key or Basic: not cookie-borne
    }
    require_once __DIR__ . '/../../inc/csrf.php';
    if (!function_exists('wcc_csrf_valid') || !function_exists('wcc_csrf_from_request')) {
        return;   // csrf library unavailable - do not lock the API out
    }
    if (!wcc_csrf_valid(wcc_csrf_from_request())) {
        api_error('CSRF token missing or invalid. Reload the page and retry.', 403);
    }
}

/* OP-84 (2026-10-21): the 401 names every way in, the paired device first - it predated pairing */
const API_V1_UNAUTHORIZED = 'Unauthorized. Send a paired device token (X-WCC-Device), an X-API-Key, or Basic auth.';

// Simple auth for API: paired device token, X-API-Key or Basic Auth
function api_authenticate() {
    global $pdo;

    /* A paired companion device (inc/devices.php, migration 0057): its token was issued inside a full sign-in,
       passcode included, so it is accepted while the passcode is on - unlike Basic. Request-only identity. */
    require_once __DIR__ . '/../../inc/devices.php';
    if (wcc_device_token_from_request() !== '') {
        $dev = wcc_device_auth($pdo);
        if (!$dev['ok']) { [$code, $msg] = wcc_device_refusal($dev); api_error($msg, $code); }
        $GLOBALS['wcc_v1_auth_mode'] = 'device';
        return true;
    }

    // Try X-API-Key header
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? null;
    if ($apiKey && preg_match('/^WCC-(\d+)-[a-f0-9]+$/i', $apiKey, $matches)) {
        require_once __DIR__ . '/../../inc/crypto.php';
        $userId = (int)$matches[1];
        
        $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? AND api_key IS NOT NULL");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($user) {
            $decrypted = wcc_decrypt_api_key($user['api_key']);
            if ($decrypted === $apiKey) {
                if (!api_user_is_active($user)) {
                    api_error('Forbidden: account is inactive or pending.', 403);
                }
                /* OP-84 (2026-10-21): an account told to change its password is refused here as on Basic */
                if (!empty($user['must_change_password'])) {
                    require_once __DIR__ . '/../../inc/signin.php';
                    api_error(wcc_signin_basic_message(['reason' => 'password_change', 'retry_in' => 0]), 403);
                }
                /* the key is presented on every request, so the identity lives for this request only:
                   it used to be written into a cookie session that then worked on every page */
                require_once __DIR__ . '/../../inc/signin.php';
                wcc_signin_request_only($user);
                $GLOBALS['wcc_v1_auth_mode'] = 'api_key';
                return true;
            }
        }
    }

    // Try Basic Auth
    if (isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW'])) {
        /* the sign-in throttle every surface shares (Basic auth here had none - 2026-10-12), and an
           identity for this request only: no cookie, so a password check never becomes a web session */
        require_once __DIR__ . '/../../inc/signin.php';
        $basic = wcc_signin_basic($pdo);
        if (!$basic['ok']) {
            $code = wcc_signin_basic_status($basic);
            api_error($basic['reason'] === 'invalid' ? API_V1_UNAUTHORIZED : wcc_signin_basic_message($basic), $code);
        }
        $GLOBALS['wcc_v1_auth_mode'] = 'basic';
        return true;
    }

    // Fallback to session if browser-based. This branch is only reached when NEITHER
    // header was presented, so it is unambiguously the cookie - which is why A18's CSRF
    // check hangs off it and off nothing else.
    if (isset($_SESSION['user_id'])) {
        $GLOBALS['wcc_v1_auth_mode'] = 'cookie';
        /* the checks auth.php applies to every page: account still active, password change, picture
           passcode. v1 never includes auth.php, so a deactivated account's cookie kept working here. */
        require_once __DIR__ . '/../../inc/session_gate.php';
        $gate = wcc_session_gate('api_v1');
        if ($gate !== null) {
            api_error($gate['message'], $gate['status']);
        }
        api_require_csrf_if_cookie_auth();
        return true;
    }

    api_error(API_V1_UNAUTHORIZED, 401);
}

// Get JSON input.
// An empty request body (e.g. every GET, and bodyless DELETEs) is treated as
// "no payload" -> [] rather than a malformed-JSON error. Only a non-empty body
// that fails to parse is rejected.
function get_json_input() {
    $input = file_get_contents('php://input');
    if ($input === false || trim($input) === '') {
        return [];
    }
    $data = json_decode($input, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        api_error('Invalid JSON body', 400);
    }
    return $data ?? [];
}

// Get current user
function current_api_user() {
    if (!isset($_SESSION['user_id'])) {
        api_error('Authentication required', 401);
    }
    return $_SESSION;
}

// Require specific permission
function require_api_perm($permission) {
    if (!can($permission)) {
        api_error('Forbidden: insufficient permissions', 403);
    }
}

// Simple pagination helper
function get_pagination() {
    $page = max(1, intval($_GET['page'] ?? 1));
    $per_page = min(100, max(1, intval($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $per_page;
    return [$page, $per_page, $offset];
}

// Helper to build meta
function build_meta($page, $per_page, $returned, $total = null) {
    $meta = [
        'page' => $page,
        'per_page' => $per_page,
        'returned' => $returned
    ];
    if ($total !== null) $meta['total'] = $total;
    return $meta;
}
