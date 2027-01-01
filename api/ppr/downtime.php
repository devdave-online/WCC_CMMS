<?php
/**
 * Downtime reason codes CRUD (why a line stopped).
 * GET: list (ppr.view)  |  POST/PUT/DELETE: ppr.config.edit
 *
 * The implementation is shared with scrap.php: one table (ppr_reason_codes, keyed by kind). The list is still
 * ppr_reason_codes_request() (inc/ppr_core.php); the writes go through inc/ppr_setup.php since 2026-10-14 - the
 * reasons page's rules and audit: a code a production record names (inside its hours) or a built-in code answers 409
 * and stays, a code that is not 1-32 letters, digits, dots, dashes or underscores or that another code of the list
 * already has answers 422, and every edit and delete is audited.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = (string)$_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        ppr_reason_codes_request($pdo, 'downtime', 'dt', 'downtime');   /* answers and exits */
    }
    $actor = ppr_require_perm('ppr.config.edit');
    [$status, $out] = ppr_setup_api_reason_write($pdo, 'downtime', $method, ppr_json_input(), $_GET, $actor);
    if ($status >= 400) ppr_err((string)($out['message'] ?? ''), $status);
    ppr_ok($out, $status);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
