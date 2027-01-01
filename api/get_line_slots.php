<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_equipment');

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

if (empty($_GET['line_id'])) {
    echo json_encode(['status' => 'error', 'message' => __('api.msg.missing_line_id')]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT s.slot_id, s.slot_name, s.equipment_type,
               e.equip_id AS allocated_equip_id, e.equip_name, e.asset_uuid, COALESCE(e.is_placeholder, 0) AS is_placeholder,
               (SELECT COUNT(*) FROM active_tickets t WHERE t.equip_id = e.equip_id AND t.created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND t.status <> 'VOIDED') as recent_count
        FROM line_equipment_slots s
        /* DR-06: a retired machine is not offered - its slot reads as empty (A17) */
        LEFT JOIN equipment e ON s.allocated_equip_id = e.equip_id AND e.deleted_at IS NULL
        WHERE s.line_id = ?
        ORDER BY s.display_order ASC, s.slot_id ASC
    ");
    $stmt->execute([(int)($_GET['line_id'] ?? 0)]);
    $slots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['status' => 'success', 'data' => $slots]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_error')]);
}
