<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
header('Content-Type: application/json');

// Asset list used by ticket registration and equipment search — not public.
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_equipment');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    /* Only what the pickers read (js/wcc-equip-picker.js for register.php and register_s1.php,
       _maint/quick_resolve.php): who the machine is, where it stands, and its 48-hour fault count.
       This used to be `e.*`, which sent every reporter the whole asset record - purchase value,
       vendor, serial, LOTO protocol - to fill a search box (usability walkthrough 2026-10-15). */
    $stmt = $pdo->query("
        SELECT e.equip_id, e.equip_name, e.asset_uuid, e.asset_purchase_id, e.workshop_id, e.line_id,
               w.name AS plant_name, l.name AS line_name,
        (SELECT COUNT(*) FROM active_tickets t WHERE t.equip_id = e.equip_id AND t.created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR) AND t.status <> 'VOIDED') as recent_count
        FROM equipment e
        LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
        LEFT JOIN production_lines l ON e.line_id = l.line_id
        WHERE (e.deleted_at IS NULL) AND (e.is_active = 1 OR e.is_active IS NULL)
        ORDER BY e.equip_id ASC
    ");
    $equipment = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['status' => 'success', 'data' => $equipment]);

} catch (PDOException $e) {
    error_log('[WCC get_equipment] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.msg.could_not_load_equipment')]);
}
?>