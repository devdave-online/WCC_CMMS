<?php
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('create_tickets');
require_once __DIR__ . '/../inc/csrf.php';

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = [];
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    /* OP-69 (David 2026-10-22): what was done is this ticket's fault description too - empty or blank is refused
       with 422 (it answered 200 with an error, and spaces passed) */
    require_once __DIR__ . '/../inc/ticket_report_floor.php';
    $qrAction = wcc_ticket_fault_desc($data['action_taken'] ?? null);
    if (empty($data['equip_id']) || $qrAction === null) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __('ticket.missing_fields'),
                          'missing' => array_values(array_filter([empty($data['equip_id']) ? 'equip_id' : null, $qrAction === null ? 'action_taken' : null]))]);
        exit;
    }
    $data['action_taken'] = $qrAction;

    /* The feature switch is enforced HERE, not by hiding the hub tile: this endpoint is
       reachable by anyone who knows the URL, so the page's absence disables nothing. */
    require_once __DIR__ . '/../inc/quick_resolve.php';
    $qr = wcc_quick_resolve_settings($pdo);
    if (!$qr['enabled']) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => __('ticket.quick_resolve_disabled')]);
        exit;
    }

    /* Duration: the technician states it, the server re-checks it. An omitted value takes
       the configured default (the companion app and older clients send nothing), but a
       PRESENT value that fails validation is refused rather than quietly defaulted - the
       two outcomes must not look alike. */
    $rawMinutes = array_key_exists('duration_minutes', $data) ? $data['duration_minutes'] : $qr['default_minutes'];
    $minutes    = wcc_quick_resolve_valid_minutes($rawMinutes, $qr);
    if ($minutes === null) {
        http_response_code(422);
        echo json_encode([
            'status'  => 'error',
            'message' => __('ticket.invalid_duration', ['max' => $qr['max_minutes']]),
        ]);
        exit;
    }

    
    // EVIL MAID PROTECTION: Hard-lock to logged in user
    require_once __DIR__ . '/../inc/techident.php';
    require_once __DIR__ . '/../inc/ticketid.php';
    $tech_name = wcc_tech_name();

    // The workframe is counted back from now: the fix is taken to have started $minutes
    // ago. Report + action_start = window open; action_end + closed_at = now.
    // created_at stays the DB insert clock so history can show Reported vs Created.
    // This window is STATED, not timed - ticket_actions.duration_source records that.
    $endTs = time();
    $startTs = $endTs - ($minutes * 60);
    $end = date('Y-m-d H:i:s', $endTs);
    $start = date('Y-m-d H:i:s', $startTs);
    $dateOnly = date('Y-m-d', $startTs);
    $timeOnly = date('H:i:s', $startTs);
    $ticket_id = wcc_insert_ticket($pdo, function($id) use ($pdo, $data, $dateOnly, $timeOnly, $tech_name, $end) {
        try {
            $stmt = $pdo->prepare("INSERT INTO active_tickets (ticket_id, equip_id, report_date, report_time, announced_by, pic, fault_desc, priority, status, closed_by, closed_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'low', 'CLOSED', ?, ?)");
            $stmt->execute([
                $id, $data['equip_id'], $dateOnly, $timeOnly,
                $tech_name, $tech_name, $data['action_taken'], $tech_name, $end
            ]);
        } catch (PDOException $eCol) {
            // Re-throw if it's duplicate key so wcc_insert_ticket can retry
            if ($eCol->getCode() === '23000') throw $eCol;
            
            // Older schema without closed_at
            $stmt = $pdo->prepare("INSERT INTO active_tickets (ticket_id, equip_id, report_date, report_time, announced_by, pic, fault_desc, priority, status, closed_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'low', 'CLOSED', ?)");
            $stmt->execute([
                $id, $data['equip_id'], $dateOnly, $timeOnly,
                $tech_name, $tech_name, $data['action_taken'], $tech_name
            ]);
        }
    });

    // 2. Log the instant action across the stated window
    $stmtAction = $pdo->prepare("INSERT INTO ticket_actions (ticket_id, tech_name, tech_user_id, action_start, action_end, duration_source, fault_type, root_cause, action_taken, parts_used, escalated_to) VALUES (?, ?, ?, ?, ?, 'estimated', 'Quick Fix', 'Minor Adjustment', ?, 'None', 'None')");
    $stmtAction->execute([
        $ticket_id, $tech_name, wcc_tech_user_id(), $start, $end, $data['action_taken']
    ]);

    // 3. OP-66: a closed ticket tells its reporter and its person in charge (here usually the actor, who is never told)
    require_once __DIR__ . '/../inc/ticket_notify.php';
    $msg = ['key' => 'notify.ticket.quick_closed', 'vars' => ['id' => (string)$ticket_id, 'by' => wcc_resolve_badge_to_name($tech_name)]];   /* the name, not the badge */
    $actor = (int)($_SESSION['user_id'] ?? 0);
    $told = wcc_ticket_notify($pdo, 'closed', (string)$ticket_id, $actor, 'ticket_closed', $msg, '/_rpt/history.php', 'success');

    /* a close like every other door's (2026-10-29): it is in the audit trail - this ticket is born CLOSED, so it never
       passed through wcc_ticket_close(). The announcement refreshes the ladder, which keeps the stated minutes apart
       (estimated); its bell is the one rung above. */
    require_once __DIR__ . '/../inc/ticket_close.php';   /* loads inc/audit.php too */
    wcc_audit_log('ticket.close', 'active_tickets', (string)$ticket_id, null,
                  ['status' => 'CLOSED', 'closed_by' => $tech_name], 'Quick Resolve');
    wcc_ticket_close_announce($pdo, (string)$ticket_id, $tech_name, 'Quick Resolve', false);
    /* the Accountable and the Informed of the machine's scopes (People & Competence RACI) */
    require_once __DIR__ . '/../inc/pcm_resp.php';
    pcm_raci_ticket_raised($pdo, (string)$ticket_id, (int)$data['equip_id'], $actor, true, $told);
    /* recorded after the fact: never refused, but what the qualification check finds is logged (People & Competence) */
    require_once __DIR__ . '/../inc/pcm_gate.php';
    pcm_gate_recorded($pdo, $actor, ['equip_id' => (int)$data['equip_id']], 'ticket.quick_resolve', (string)$ticket_id);

    echo json_encode([
        'status'           => 'success',
        'message'          => __('ticket.instant_logged'),
        'ticket_id'        => $ticket_id,
        'duration_minutes' => $minutes,
    ]);
} catch (PDOException $e) {
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    error_log('[WCC submit_instant_resolve] ' . $e->getMessage());
    http_response_code($driverCode === 1452 ? 422 : 500);
    echo json_encode([
        'status'  => 'error',
        'message' => __($driverCode === 1452 ? 'ticket.equipment_not_found' : 'ticket.could_not_resolve'),
    ]);
} catch (Throwable $e) {
    error_log('[WCC submit_instant_resolve] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_resolve')]);
}
?>
