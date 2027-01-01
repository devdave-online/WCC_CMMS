<?php
header('Content-Type: application/json');

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/notifications.php';
require_once __DIR__ . '/../inc/html_report_builder.php';
require_once __DIR__ . '/../inc/ticket_close.php';
$pdo = get_wcc_db_connection();

require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/techident.php';
require_once __DIR__ . '/../inc/i18n.php';

try {
    /* OP-80: the guard answers 401 itself and also takes a paired phone's token */
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_perm('closeout_tickets');
    require_once __DIR__ . '/../inc/csrf.php';

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = [];
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    if (!isset($data['ticket_id'])) { 
        echo json_encode(['status' => 'error', 'message' => __('ticket.invalid_or_missing_id')]); 
        exit; 
    }

    $locked_supervisor = wcc_tech_name();
    $ticketId = (string)$data['ticket_id'];
    $effectiveness = isset($data['repair_effectiveness']) ? (string)$data['repair_effectiveness'] : null;

    $tk = $pdo->prepare("SELECT status, CONCAT(report_date, ' ', IFNULL(report_time, '00:00:00')) AS reported FROM active_tickets WHERE ticket_id = ?");
    $tk->execute([$ticketId]);
    $tkRow = $tk->fetch(PDO::FETCH_ASSOC);
    if ($tkRow === false) {
        http_response_code(404);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.not_found')]);
        exit;
    }
    /* X-09 step 8 (David 2026-10-22): a sign-off the phone queued is taken once and stamps the close when it was made
       (Q4). One arriving after the ticket was voided is kept and marked - it closes nothing (Q1); a second sign-off of a
       closed ticket is kept as "also signed off by" (Q4). A close made before a newer entry on the ticket still closes,
       stamped now, as it always has - whether it should is David's open question B. */
    require_once __DIR__ . '/../inc/client_actions.php';
    $ca = wcc_client_action_start($pdo, 'ticket.closeout', (int)($_SESSION['user_id'] ?? 0), (string)$tkRow['reported']);
    $prior = strtoupper((string)$tkRow['status']);
    if ($ca !== null && $prior === 'VOIDED') {
        wcc_ticket_signoff_also($pdo, $ticketId, $locked_supervisor, $effectiveness, $ca, 'voided');
        wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, 'voided');
        echo json_encode(['status' => 'success', 'message' => __('ticket.late_entry_voided'), 'already_closed' => false,
                          'status_now' => 'VOIDED', 'after_state' => 'voided']);
        exit;
    }
    $closedAt = null;
    if ($ca !== null && $prior !== 'CLOSED' && wcc_client_action_superseded($pdo, $ca, $ticketId) === null) {
        $closedAt = (string)$ca['made_at'];
    }

    /* The close itself - status, audit row, bell - lives in inc/ticket_close.php,
       because a technician finishing a job in the two-pass workflow reaches exactly the same
       outcome by a different door (inc/ticket_workflow.php). Two copies of this list would have
       drifted into two kinds of closed ticket. */
    $res = wcc_ticket_close(
        $pdo,
        $ticketId,
        $locked_supervisor,
        $effectiveness,
        'Supervisor sign-off',
        $closedAt
    );

    if ($res['error'] === 'not_found') {
        http_response_code(404);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.not_found')]);
        exit;
    }
    if ($res['error'] === 'voided') {
        http_response_code(409);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.is_voided')]);
        exit;
    }
    if ($res['already']) {
        $also = wcc_ticket_signoff_also($pdo, $ticketId, $locked_supervisor, $effectiveness, $ca, 'closed');
        wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, 'closed');
        echo json_encode([
            'status' => 'success',
            'message' => __($also ? 'ticket.signoff_also_recorded' : 'ticket.already_closed'),
            'already_closed' => true,
            'also_signed' => $also,
            'status_now' => 'CLOSED',
            'after_state' => 'closed',
        ]);
        exit;
    }
    wcc_client_action_link($pdo, $ca, 'ticket', $ticketId, null);

    echo json_encode(['status' => 'success', 'message' => __('ticket.closed_ok'), 'already_closed' => false, 'status_now' => 'CLOSED', 'after_state' => null]);
} catch (PDOException $e) {
    error_log('[WCC submit_closeout] ' . $e->getMessage());
    http_response_code(500);   /* not a 200: a queued sign-off that failed must be retried, not kept as done */
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_close')]);
}
?>
