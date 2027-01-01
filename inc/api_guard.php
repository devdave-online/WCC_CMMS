<?php
/**
 * WCC CMMS — JSON-safe auth guards for AJAX endpoints under /api/*.
 *
 * The legacy endpoints return JSON, so they can't use rbac.php's require_perm()
 * (which emits an HTML "Access Denied" block). These helpers emit a JSON error
 * and exit instead. Permissions come from $_SESSION['permissions'], populated at
 * login and persisted in the session, so can() works without auth.php.
 *
 * Usage (after the endpoint has started its session):
 *   require_once __DIR__ . '/../inc/api_guard.php';
 *   api_guard_perm('closeout_tickets');
 */

if (!function_exists('api_guard_login')) {

    function _api_guard_boot(): void {
        if (session_status() === PHP_SESSION_NONE) {
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
        }
        require_once __DIR__ . '/../rbac.php';
    }

    function _api_guard_fail(int $code, string $msg): void {
        http_response_code($code);
        // Keep the shape both response styles in this app understand.
        echo json_encode(['status' => 'error', 'success' => false, 'message' => $msg]);
        exit;
    }

    /** Require an authenticated session (any role) that still passes the per-request checks. */
    function api_guard_login(): void {
        _api_guard_boot();
        /* a paired companion device (inc/devices.php) authenticates the request by its token, request-only */
        require_once __DIR__ . '/devices.php';
        if (wcc_device_token_from_request() !== '') {
            $dev = wcc_device_auth(get_wcc_db_connection());
            if (!$dev['ok']) { [$code, $msg] = wcc_device_refusal($dev); _api_guard_fail($code, $msg); }
        }
        if (!isset($_SESSION['user_id']) && !isset($_SESSION['username'])) {
            require_once __DIR__ . '/i18n.php';   /* the refusal in the reader's language */
            _api_guard_fail(401, __('api.auth_required'));
        }
        /* The same checks auth.php applies to every page - account still active, API key presented,
           password change, picture passcode. These endpoints never include auth.php, so until
           2026-10-12 a deactivated account's cookie kept working here (api/get_team.php answered
           200 while every page sent the same cookie to /login.php?disabled=1). */
        require_once __DIR__ . '/session_gate.php';
        $gate = wcc_session_gate(basename((string)($_SERVER['PHP_SELF'] ?? '')));
        if ($gate !== null) {
            _api_guard_fail($gate['status'], $gate['message']);
        }
        /* X-09 step 12: a queued phone action refused from here on reaches the review list, whichever door refuses it */
        if (!empty($_SERVER['HTTP_X_CLIENT_ACTION_ID'])) {
            require_once __DIR__ . '/client_actions.php';
            wcc_client_action_watch(get_wcc_db_connection(), (int)($_SESSION['user_id'] ?? 0));
        }
    }

    /** Require an authenticated session AND a specific permission. */
    function api_guard_perm(string $perm): void {
        api_guard_login();
        if (!can($perm)) {
            require_once __DIR__ . '/i18n.php';
            _api_guard_fail(403, __('api.forbidden'));
        }
    }
}
