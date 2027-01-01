<?php
/**
 * Voiding a ticket: this one is not going to be finished, and here is why.
 *
 * Changing the workflow can leave a ticket with no next step - the one-pass workflow has no
 * takeover, so a ticket sitting at OPEN from an earlier workflow has nobody to pick it up
 * (wcc_ticket_stranded() in inc/ticket_workflow.php decides). David's rule for those: fill in
 * what is missing, or void it, and a voided ticket is "also recorded in history with a note
 * VOIDED and its afferent data - who, when, why".
 *
 * A void is NOT a close. It writes status = 'VOIDED', and that single fact keeps it out of every
 * metric in the application for free: every KPI, report and export filters status = 'CLOSED'.
 * Closing it with a flag beside it would have meant finding all of those and excluding it in
 * each one correctly - and a voided ticket counted as a repair is a number nobody can explain
 * afterwards. history is widened to read both, and marks which is which.
 *
 * Three things this refuses:
 *   - anyone without void_tickets. It is its own permission because in this database Operators
 *     and Technicians both hold closeout_tickets, and disposal is not closeout.
 *   - a ticket that is already CLOSED. That is a finished repair and a real record; voiding it
 *     would erase work that happened.
 *   - a void with no reason, or a reason too short to mean anything. "why" is the entire point.
 */

require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('void_tickets');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/techident.php';
require_once __DIR__ . '/../inc/notifications.php';

require_once __DIR__ . '/../inc/ticket_void.php';   /* the one writer of a void */

$pdo = get_wcc_db_connection();

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) { $data = []; }
    wcc_csrf_require_json($data['csrf'] ?? null);

    $ticketId = trim((string)($data['ticket_id'] ?? ''));
    $reason   = trim((string)($data['reason'] ?? ''));
    $who      = wcc_tech_name();

    /* OP-104: the rules and the write live in inc/ticket_void.php - api/submit_ticket.php voids through it too */
    $res = wcc_ticket_void($pdo, $ticketId, $who, $reason);
    if (!$res['ok']) {
        [$code, $key] = wcc_ticket_void_refusal((string)$res['error']);
        http_response_code($code);
        echo json_encode(['status' => 'error', 'message' => __($key)]);
        exit;
    }
    if ($res['already']) {
        echo json_encode(['status' => 'success', 'message' => __('ticket.already_voided'), 'already' => true]);
        exit;
    }
    wcc_ticket_void_announce($pdo, $ticketId, $who, $reason);

    echo json_encode([
        'status'     => 'success',
        'message'    => __('ticket.voided_ok'),
        'ticket_id'  => $ticketId,
        'already'    => false,
    ]);
} catch (PDOException $e) {
    error_log('[WCC submit_void] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_void')]);
} catch (Throwable $e) {
    error_log('[WCC submit_void] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_void')]);
}
