<?php
/**
 * Scrap reason codes CRUD (categories operators must pick when they log scrap).
 * GET: list (ppr.view)  |  POST/PUT/DELETE: ppr.config.edit
 *
 * Shares its implementation with downtime.php: the list is ppr_reason_codes_request() in inc/ppr_core.php, the writes
 * ppr_setup_api_reason_write() in inc/ppr_setup.php (the reasons page's rules and audit, since 2026-10-14).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = (string)$_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        ppr_reason_codes_request($pdo, 'scrap', 'sc', 'scrap');   /* answers and exits */
    }
    $actor = ppr_require_perm('ppr.config.edit');
    [$status, $out] = ppr_setup_api_reason_write($pdo, 'scrap', $method, ppr_json_input(), $_GET, $actor);
    if ($status >= 400) ppr_err((string)($out['message'] ?? ''), $status);
    ppr_ok($out, $status);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
