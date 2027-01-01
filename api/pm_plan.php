<?php
/**
 * The planner's buttons of the yearly plan (OP-105): move, skip or set back one job or a selection. manage_pm.
 *
 * POST JSON {csrf, action: move|skip|back, items: [[job id, version], ...], to: "YYYY-MM-DD" or "YYYY-MM" (move), reason (skip)}
 * -> {status, message, done, failed: [{job, text}]}; a job that cannot be changed is named and stops no other.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_login();
api_guard_perm('manage_pm');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pm_plan.php';

$in = json_decode((string)file_get_contents('php://input'), true);
$in = is_array($in) ? $in : [];
wcc_csrf_require_json($in['csrf'] ?? null);
$no = static function (int $code, string $m): never {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $m], JSON_UNESCAPED_UNICODE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { $no(405, __('pm_plan.err.none')); }
$items = [];
foreach (is_array($in['items'] ?? null) ? $in['items'] : [] as $i) {
    if (is_array($i) && is_int($i[0] ?? null) && is_int($i[1] ?? null)) { $items[$i[0]] = [$i[0], $i[1]]; }
}
if (count($items) > 1000) { $no(422, __('pm_plan.err.too_many_items', ['max' => 1000])); }
try {
    $r = wcc_pm_plan_act(get_wcc_db_connection(), is_string($in['action'] ?? null) ? $in['action'] : '', array_values($items), $in, (int)($_SESSION['user_id'] ?? 0));
} catch (Throwable $e) {
    error_log('[WCC pm_plan] ' . $e->getMessage());
    $no(500, __('api.msg.database_error'));
}
if (!$r['ok']) { $no(422, $r['message']); }
$text = [__n('pm_plan.done_n', $r['done'])];
if ($r['free'] > 0) { $text[] = __n('pm_plan.on_free_day', $r['free']); }
echo json_encode(['status' => 'success', 'message' => implode(' ', $text), 'done' => $r['done'], 'failed' => $r['failed']], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
