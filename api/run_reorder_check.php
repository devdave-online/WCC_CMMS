<?php
/**
 * Run the low-stock reorder sweep now - the Inventory page's "run reorder check" button.
 *
 * This used to be cron_requisition.php answering the web as well as the scheduler. The
 * scheduled jobs were deleted (G7, 2026-09-15); the logic lives in inc/reorder.php
 * (wcc_reorder_sweep) and this endpoint is its only web entry.
 *
 * POST only, CSRF-checked: it can raise purchase orders, so a GET must never trigger it.
 */
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/api_guard.php';
require_once __DIR__ . '/../inc/i18n.php';   /* messages are shown to the user as toasts */
api_guard_login();
require_once __DIR__ . '/../rbac.php';
if (!can('approve_purchase_orders') && !can('manage_inventory')) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => __('api.reorder.no_permission')]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['status' => 'error', 'message' => __('api.reorder.use_post')]);
    exit;
}
require_once __DIR__ . '/../inc/csrf.php';
wcc_csrf_require($_POST['csrf'] ?? null);

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/reorder.php';
$pdo = get_wcc_db_connection();

try {
    $actor = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $r = wcc_reorder_sweep($pdo, $actor);
    echo json_encode([
        'status'  => 'success',
        'message' => __n('api.reorder.done', count($r['created'])),
        'created' => $r['created'],
        'checked' => $r['checked'],
    ]);
} catch (Throwable $e) {
    error_log('[WCC run_reorder_check] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('logi.inventory.reorder_failed')]);
}
