<?php
/**
 * GET /api/plant_map.php - the tree the Plant map page draws (OP-113, inc/plant_map.php). Read only.
 * Permission view_equipment; the ticket marks are left out for whoever may not see tickets.
 */
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_equipment');
require_once __DIR__ . '/../inc/plant_map.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    exit;
}
try {
    $map = wcc_plant_map(get_wcc_db_connection(), can('view_tickets'));
    echo json_encode(['ok' => true, 'at' => wcc_date('j M Y, H:i')] + $map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('[WCC plant map] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => __('plant_map.err_load')]);
}
