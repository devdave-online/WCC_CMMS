<?php
/* Correct a ticket's event type before it closes (OP-99 H): the pages' door. The rule is inc/ticket_event_class.php. */
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';
/* the guard answers 401 itself and also takes a paired phone's token */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('closeout_tickets');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ticket_event_class.php';

$pdo = get_wcc_db_connection();

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) { $data = []; }
    wcc_csrf_require_json($data['csrf'] ?? null);

    $ticketId = $data['ticket_id'] ?? null;
    if ((!is_string($ticketId) && !is_int($ticketId)) || trim((string)$ticketId) === '') {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __('ticket.invalid_or_missing_id')]);
        exit;
    }
    $res = wcc_ticket_event_class_set($pdo, trim((string)$ticketId), $data['event_class'] ?? null);
    if (!$res['ok']) {
        [$code, $key] = match ($res['error']) {
            'bad_class' => [422, 'ticket.event_class_bad'],
            'not_found' => [404, 'ticket.not_found'],
            'voided'    => [409, 'ticket.is_voided'],
            default     => [409, 'ticket.event_class_closed'],
        };
        http_response_code($code);
        echo json_encode(['status' => 'error', 'message' => __($key)]);
        exit;
    }
    echo json_encode(['status' => 'success', 'changed' => $res['changed'],
                      'message' => __($res['changed'] ? 'ticket.event_class_saved' : 'ticket.event_class_same')]);
} catch (PDOException $e) {
    error_log('[WCC submit_event_class] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.database_error')]);
}
