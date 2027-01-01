<?php
/**
 * The open tickets of one machine (OP-104), for the early notice on the report forms: as soon as a machine is picked, the
 * person sees that it is already reported. Read only; it decides nothing - api/submit_ticket.php checks again, under a lock.
 *
 * GET ?equip_id=N  -> {status, open_tickets: [...], message}   the tickets as in the 409 of api/submit_ticket.php; message
 *                                                              is null when there is none
 * Permission create_tickets: whoever may report the machine is shown the same tickets when they press Submit. The link in
 * a ticket ('url') is null for someone who may not open Active Tickets.
 */
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('create_tickets');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ticket_guard.php';

try {
    $equipId = is_string($_GET['equip_id'] ?? null) ? (int)$_GET['equip_id'] : 0;
    if ($equipId <= 0) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __('ticket.equipment_not_found')]);
        exit;
    }
    $pdo = get_wcc_db_connection();
    $open = wcc_open_tickets($pdo, $equipId);
    echo json_encode(['status' => 'success', 'open_tickets' => wcc_open_tickets_view($pdo, $open),
                      'message' => $open === [] ? null : wcc_ticket_guard_message($open)], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('[WCC open_tickets] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.database_error')]);
}
