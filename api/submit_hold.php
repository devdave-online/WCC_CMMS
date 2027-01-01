<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';

/* The quick hold button (Active Tickets, the phone app): a reason and an explanation, no work entry. The rules live in
   inc/ticket_hold.php, shared with the take-over form's hold (OP-64, David 2026-10-22). */
$fail = static function (int $code, string $message): never {
    http_response_code($code);   /* OP-74: a refusal is not a 200 */
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
};

try {
    /* OP-80: the guard answers 401 itself and also takes a paired phone's token */
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_perm('hold_tickets');   /* OP-64: its own permission - takers-over and Supervisors by default */
    require_once __DIR__ . '/../inc/csrf.php';

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = [];
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    $ticket_id = $data['ticket_id'] ?? null;
    if ((!is_string($ticket_id) && !is_int($ticket_id)) || trim((string)$ticket_id) === '') {
        $fail(422, __('ticket.invalid_data'));
    }
    $ticket_id = trim((string)$ticket_id);

    require_once __DIR__ . '/../inc/ticket_hold.php';
    /* X-09 step 6 (David 2026-10-22): a hold the phone queued is taken once and keeps when it was made; one that arrives
       after the ticket was closed or voided is kept as a marked entry - it does not hold the ticket or ring anyone (Q1,
       Q5: record only). A hold pressed on the PC on a closed ticket is still refused: it is live, not late. */
    require_once __DIR__ . '/../inc/client_actions.php';
    $rep = $pdo->prepare("SELECT CONCAT(report_date, ' ', IFNULL(report_time, '00:00:00')) FROM active_tickets WHERE ticket_id = ?");
    $rep->execute([$ticket_id]);
    $reported = $rep->fetchColumn();
    $ca = wcc_client_action_start($pdo, 'ticket.hold', (int)($_SESSION['user_id'] ?? 0), $reported !== false ? (string)$reported : null);
    $pdo->beginTransaction();
    $lock = wcc_ticket_hold_lock($pdo, $ticket_id);
    $late = $ca !== null && $lock['status'] !== null ? wcc_client_action_after_state($lock['status']) : null;
    if ($lock['refusal'] !== null && $late === null) {
        $pdo->rollBack();
        $fail($lock['refusal'][0], __($lock['refusal'][1]));
    }
    $in = wcc_ticket_hold_input($data['reason'] ?? null, $data['explanation'] ?? null);
    if (!$in['ok']) {
        $pdo->rollBack();
        $fail(422, (string)$in['message']);
    }
    $reasonUpdate = $lock['status'] === 'HOLD';   /* already on hold: a new reason, the hold keeps counting from its start */
    /* X-09 step 7 (Q3): a queued hold made before the newest entry already on the ticket is kept as a marked marker
       ('superseded') - the ticket keeps the status that newer entry gave it, nobody is rung */
    $mark = $late ?? wcc_client_action_superseded($pdo, $ca, $ticket_id);
    wcc_ticket_hold_write($pdo, $ticket_id, (string)$in['reason'], (string)$in['explanation'], $ca, $mark);
    $pdo->commit();
    wcc_client_action_link($pdo, $ca, 'ticket', $ticket_id, $mark);
    /* recorded after the fact: never refused, but what the qualification check finds is logged (People & Competence).
       Before the marked exit: a queued entry that arrived late is work recorded too. */
    require_once __DIR__ . '/../inc/pcm_gate.php';
    pcm_gate_recorded($pdo, (int)($_SESSION['user_id'] ?? 0), ['equip_id' => pcm_gate_ticket_equip($pdo, $ticket_id)], 'ticket.hold', $ticket_id);
    if ($mark !== null) {
        echo json_encode(['status' => 'success', 'reason_update' => false, 'after_state' => $mark, 'status_now' => (string)$lock['status'],
                          'message' => __(match ($mark) { 'voided' => 'ticket.late_entry_voided', 'superseded' => 'ticket.entry_superseded', default => 'ticket.late_entry_closed' })]);
        exit;
    }

    // OP-66: on hold - the reporter, the person in charge and the supervisors of the machine's workshop
    wcc_ticket_hold_announce($pdo, $ticket_id, (string)$in['reason'], $reasonUpdate);

    echo json_encode(['status' => 'success', 'reason_update' => $reasonUpdate,
                      'message' => __($reasonUpdate ? 'ticket.hold_reason_updated' : 'ticket.put_on_hold'), 'after_state' => null]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[WCC submit_hold] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('api.database_error')]);
}
