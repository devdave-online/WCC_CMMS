<?php
/**
 * The one-pass workflow: report the fault and the repair together, in a single request.
 *
 * In mode 1 (inc/ticket_workflow.php) nobody comes after the person filling the form, so this
 * endpoint receives what register.php asks AND what takeover.php asks, and writes a finished
 * record: an active_tickets row already CLOSED, plus the ticket_actions row that carries the
 * repair. Nothing lands in the active hub.
 *
 * Unless it is escalated. Then the same request writes an ESCALATED ticket and the work already
 * done, and somebody else finishes it under the two-pass rules - which is what David asked for:
 * "if escalated a ticket actually will be created inside the active tickets hub but only when
 * escalated and from there it continues with a stage 2 ticketing closing".
 *
 * Two things this endpoint refuses to do quietly:
 *
 *   1. RUN IN THE WRONG WORKFLOW. Hiding register_s1.php disables nothing - this URL is still
 *      here. The mode is checked on this endpoint's own account, the way
 *      api/submit_instant_resolve.php checks the Quick Resolve switch.
 *   2. ACCEPT TIMES THAT CANNOT BE TRUE. An end before its start, or a window running into
 *      tomorrow, is REFUSED and named. It is never clamped: a clamp would file the mistake as a
 *      plausible repair duration and nothing would ever report it.
 *
 * Duration source is 'measured', not 'estimated' - a person is stating when the work actually
 * started and stopped. Quick Resolve's counted-back window stays 'estimated', so Statistics can
 * still tell the two apart.
 */

require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('create_tickets');
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ticket_workflow.php';

$pdo = get_wcc_db_connection();

/** Refuse with a sentence that says which rule failed. */
$refuse = static function (int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
};

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) { $data = []; }
    wcc_csrf_require_json($data['csrf'] ?? null);

    /* 1 - the workflow. This endpoint exists only for the one-pass site. */
    if (!wcc_ticket_stage1($pdo)) {
        $refuse(403, __('ticket.stage1_disabled'));
    }

    $escalating = (($data['action_type'] ?? 'finish') === 'escalate');
    $escalateTo = trim((string)($data['escalated_to'] ?? 'None'));

    /* 2 - the fault, as register.php asks for it */
    $equipId = (int)($data['equip_id'] ?? 0);
    if ($equipId <= 0)                                   { $refuse(422, __('ticket.missing_fields')); }
    if (trim((string)($data['fault_desc'] ?? '')) === '') { $refuse(422, __('ticket.missing_fields')); }

    /* 3 - the repair, as takeover.php asks for it. In this workflow nobody fills these in
           later, so an empty one is an empty history record, not a gap to be filled. */
    foreach (['fault_type', 'root_cause', 'action_taken'] as $need) {
        if (trim((string)($data[$need] ?? '')) === '') { $refuse(422, __('ticket.missing_fields')); }
    }
    if ($escalating && ($escalateTo === '' || strcasecmp($escalateTo, 'None') === 0)) {
        $refuse(422, __('ticket.escalate_need_name'));
    }

    /* 4 - the window. Refused, never clamped. */
    require_once __DIR__ . '/../inc/action_window.php';   /* the one rule every door applies */
    $win = wcc_action_window($data['action_start'] ?? '', $data['action_end'] ?? '');
    if (!$win['ok']) { $refuse(422, __(wcc_action_window_message_key((string)$win['error']))); }
    $start = (string)$win['start'];
    $end   = (string)$win['end'];
    $startTs = (int)strtotime($start);

    /* The report moment: what the form says, falling back to when work started. */
    $reportDate = trim((string)($data['report_date'] ?? '')) ?: date('Y-m-d', $startTs);
    $reportTime = trim((string)($data['report_time'] ?? '')) ?: date('H:i:s', $startTs);
    /* OP-69: a typed report moment is checked like register.php's - any past time, never the future or unreadable */
    require_once __DIR__ . '/../inc/ticket_report_floor.php';
    $rep = wcc_report_moment_check($reportDate, $reportTime);
    if (!$rep['ok']) { $refuse(422, __(wcc_report_moment_message_key((string)$rep['error']))); }
    $reportDate = (string)$rep['date'];
    $reportTime = (string)$rep['time'];

    /* A start before the typed report (OP-71, David 2026-10-21): the take-over form's rule. Correct the report time to
       the start, or keep it and flag the entry as a backfill, with a reason; refused without that choice or before the
       machine's previous close where that limit applies (inc/ticket_backfill.php). */
    $bf = null;
    if (wcc_action_starts_before_report($start, $reportDate, $reportTime)) {
        require_once __DIR__ . '/../inc/ticket_backfill.php';
        $bf = wcc_backfill_decide($pdo, ['ticket_id' => null, 'equip_id' => $equipId, 'report_date' => $reportDate, 'report_time' => $reportTime], $start, $data);
        if (!$bf['ok']) {
            http_response_code(422);
            echo json_encode(wcc_backfill_refusal_body($bf));
            exit;
        }
    }
    $isBackfill = $bf !== null && $bf['mode'] === 'backfill';
    $typedReport = ['report_date' => $reportDate, 'report_time' => $reportTime];

    $priority   = strtolower(trim((string)($data['priority'] ?? 'normal'))) ?: 'normal';
    /* the taxonomy, as api/submit_ticket.php: this door stored any text, and a correction could not show it (OP-99 H) */
    require_once __DIR__ . '/../inc/kpi.php';
    $eventClass = (is_string($data['event_class'] ?? null) && isset(WCC_EVENT_CLASSES[$data['event_class']])) ? $data['event_class'] : 'failure';

    require_once __DIR__ . '/../inc/techident.php';
    require_once __DIR__ . '/../inc/ticketid.php';
    $tech = wcc_tech_name();                      /* Evil Maid: the session decides who this is */
    $pic  = trim((string)($data['pic'] ?? '')) ?: $tech;
    /* OP-69 (David 2026-10-28, "Accept, but flag it"): a person in charge the form does not offer is kept and marked -
       judged only when one was sent (the reporter as the default is not a choice) */
    require_once __DIR__ . '/../inc/people.php';
    $picUnlisted = !wcc_people_listed($pdo, 'ticket.pic', trim((string)($data['pic'] ?? '')));

    $status   = $escalating ? 'ESCALATED' : 'CLOSED';
    $closedBy = $escalating ? null : $tech;
    $closedAt = $escalating ? null : $end;

    /* OP-104: an escalation leaves an open ticket behind, so the machine may not have one already (inc/ticket_guard.php);
       a finished record leaves nothing open and is not checked. The machine's row is held for the check and the insert. */
    if ($escalating) {
        require_once __DIR__ . '/../inc/ticket_guard.php';
        $pdo->beginTransaction();
        wcc_ticket_guard_lock($pdo, $equipId);
        $open = wcc_open_tickets($pdo, $equipId, true);
        if ($open !== []) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => 'error', 'reason' => 'open_ticket',
                'message' => wcc_ticket_guard_message($open) . ' ' . __('ticket.guard.stage1_refused'),
                'open_tickets' => wcc_open_tickets_view($pdo, $open)], JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    }

    $ticketId = wcc_insert_ticket($pdo, function ($id) use (
        $pdo, $equipId, $reportDate, $reportTime, $tech, $pic, $data,
        $priority, $status, $closedBy, $closedAt, $eventClass, $isBackfill, $picUnlisted
    ) {
        $stmt = $pdo->prepare('INSERT INTO active_tickets
            (ticket_id, equip_id, report_date, report_time, announced_by, pic, pic_unlisted, fault_desc,
             priority, status, closed_by, closed_at, event_class, backfill)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $id, $equipId, $reportDate, $reportTime, $tech, $pic, $picUnlisted ? 1 : 0,
            (string)$data['fault_desc'], $priority, $status, $closedBy, $closedAt, $eventClass, $isBackfill ? 1 : 0,
        ]);
    });
    if ($pdo->inTransaction()) { $pdo->commit(); }   /* the check and the insert; from here on as before */
    if ($picUnlisted) {
        require_once __DIR__ . '/../inc/audit.php';
        wcc_audit_log('ticket.pic_unlisted', 'active_tickets', (string)$ticketId, null, ['pic' => $pic],
            'Person in charge not in the ticket form\'s list - kept as sent (OP-69)');
    }
    if ($bf !== null && $bf['mode'] === 'correct_report') {
        wcc_backfill_correct_report($pdo, (string)$ticketId, $typedReport, $start, $bf['reason']);
    }

    /* The repair itself. 'measured' because a person stated when it started and stopped. */
    /* OP-96: with lines from the list the text is written here, as on the take-over; without them the typed text is the note */
    require_once __DIR__ . '/../inc/parts_consume.php';
    $partLines = wcc_parts_lines($data['parts_consumed_data'] ?? null);
    $partsText = trim((string)($data['parts_used'] ?? '')) ?: 'None';
    if ($partLines !== []) {
        $partsText = wcc_parts_text($pdo, $partLines, is_scalar($data['parts_note'] ?? null) ? mb_substr(trim((string)$data['parts_note']), 0, 500) : '');
    }
    $pdo->prepare("INSERT INTO ticket_actions
        (ticket_id, tech_name, tech_user_id, action_start, action_end, duration_source,
         fault_type, root_cause, action_taken, parts_used, escalated_to, backfill, backfill_reason)
        VALUES (?, ?, ?, ?, ?, 'measured', ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $ticketId, $tech, wcc_tech_user_id(), $start, $end,
            (string)$data['fault_type'], (string)$data['root_cause'], (string)$data['action_taken'],
            $partsText,
            $escalating ? $escalateTo : 'None',
            $isBackfill ? 1 : 0, $isBackfill ? $bf['reason'] : null,
        ]);
    $actionId = (int)$pdo->lastInsertId();   /* X-09 step 9: the parts name this entry */
    if ($isBackfill) {
        require_once __DIR__ . '/../inc/audit.php';
        wcc_audit_log('ticket.backfill', 'active_tickets', (string)$ticketId, null,
            ['action_id' => $actionId, 'reason' => $bf['reason']], 'Repair entry starts before the report');
    }

    $taken = wcc_consume_parts_for_ticket($pdo, $ticketId, $partLines, (int)($_SESSION['user_id'] ?? 0), $actionId);

    require_once __DIR__ . '/../inc/notifications.php';
    require_once __DIR__ . '/../inc/audit.php';
    $actor = (int)($_SESSION['user_id'] ?? 0);
    $told = [];   /* who the escalation notice reached (OP-66); the RACI notice skips them */

    if ($escalating) {
        wcc_audit_log('ticket.create', 'active_tickets', $ticketId, null,
                      ['status' => 'ESCALATED', 'escalated_to' => $escalateTo],
                      'One-pass workflow, escalated on creation');
        /* OP-66: the person it is escalated to and the supervisors of the machine's workshop */
        require_once __DIR__ . '/../inc/ticket_notify.php';
        $told = wcc_ticket_notify($pdo, 'escalated', $ticketId, $actor, 'ticket_escalated',
            ['key' => 'notify.ticket.escalated', 'vars' => ['id' => $ticketId, 'by' => wcc_resolve_badge_to_name($tech), 'to' => wcc_resolve_badge_to_name($escalateTo)]],
            '/_maint/active_tickets.php', 'warning', $escalateTo);
    } else {
        wcc_audit_log('ticket.close', 'active_tickets', $ticketId, null,
                      ['status' => 'CLOSED', 'closed_by' => $tech],
                      'One-pass workflow, logged complete');
        /* The same announcement a close makes by any other door. */
        require_once __DIR__ . '/../inc/ticket_close.php';
        wcc_ticket_close_announce($pdo, $ticketId, $tech, 'logged complete');
    }
    /* the Accountable and the Informed of the machine's scopes (People & Competence RACI) */
    require_once __DIR__ . '/../inc/pcm_resp.php';
    pcm_raci_ticket_raised($pdo, (string)$ticketId, $equipId, $actor, !$escalating, $told);
    /* recorded after the fact: never refused, but what the qualification check finds is logged (People & Competence) */
    require_once __DIR__ . '/../inc/pcm_gate.php';
    pcm_gate_recorded($pdo, $actor, ['equip_id' => $equipId], 'ticket.one_pass', (string)$ticketId);

    echo json_encode([
        'status'     => 'success',
        'message'    => $escalating ? __('ticket.stage1_escalated') : __('ticket.stage1_logged'),
        'ticket_id'  => $ticketId,
        'status_now' => $status,
        'backfill'   => $bf !== null ? $bf['mode'] : null,   /* OP-71 */
        'parts_notice' => $taken['notices'] !== [] ? implode(' ', $taken['notices']) : null,   /* OP-96 */
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    error_log('[WCC submit_stage1] ' . $e->getMessage());
    /* 1452 is a foreign key that does not resolve - an equip_id that is not a machine.
       It shares SQLSTATE 23000 with a duplicate key, which is how a bad equip_id once
       became a 3-second retry loop and an empty 500. */
    http_response_code($driverCode === 1452 ? 422 : 500);
    echo json_encode([
        'status'  => 'error',
        'message' => __($driverCode === 1452 ? 'ticket.equipment_not_found' : 'ticket.could_not_resolve'),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('[WCC submit_stage1] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_resolve')]);
}
