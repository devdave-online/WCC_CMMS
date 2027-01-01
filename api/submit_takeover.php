<?php
header('Content-Type: application/json');

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';

try {
    /* OP-80: the guard answers 401 itself and also takes a paired phone's token */
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_perm('takeover_tickets');
    require_once __DIR__ . '/../inc/csrf.php';

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = [];
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    if (!isset($data['ticket_id'])) { echo json_encode(['status' => 'error', 'message' => __('ticket.invalid_data')]); exit; }

    // Server-side identity hard-lock
    require_once __DIR__ . '/../inc/techident.php';
    // Stamp the display name (falls back to username) so history reads as people,
    // not logins.
    $locked_tech_name = wcc_tech_name();

    /* The ticket and the window are checked BEFORE anything is written (2026-10-12). The action row used
       to be inserted first: a reply of "already closed" still left new wrench time on the closed
       ticket, a VOIDED ticket took work and was moved back to PENDING, and the window was never
       checked - an end before the start or a time tomorrow went straight into the KPIs. */
    $chk = $pdo->prepare("SELECT status, report_date, report_time, equip_id FROM active_tickets WHERE ticket_id = ?");
    $chk->execute([$data['ticket_id']]);
    $tkRow = $chk->fetch(PDO::FETCH_ASSOC);
    if ($tkRow === false) {
        http_response_code(404);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.not_found')]);
        exit;
    }
    $cur = (string)$tkRow['status'];
    /* X-09 (David 2026-10-22): an entry the phone queued is taken once and keeps when it was made. One that arrives after
       the ticket was closed or voided is kept and marked - it never reopens the ticket, moves its status or rings anyone
       (Q1, Q5: record only). A PC entry on a closed ticket is still refused below: it is live, not late. */
    require_once __DIR__ . '/../inc/client_actions.php';
    $ca = wcc_client_action_start($pdo, 'ticket.takeover', (int)($_SESSION['user_id'] ?? 0),
        trim((string)$tkRow['report_date'] . ' ' . (string)($tkRow['report_time'] ?? '00:00:00')));
    $late = $ca !== null ? wcc_client_action_after_state($cur) : null;
    if ($late === null && strtoupper($cur) === 'CLOSED') {
        http_response_code(409);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.already_closed')]);
        exit;
    }
    if ($late === null && strtoupper($cur) === 'VOIDED') {
        http_response_code(409);   /* OP-74: a refusal is not a 200 */
        echo json_encode(['status' => 'error', 'message' => __('ticket.is_voided')]);
        exit;
    }

    /* X-15 (David 2026-12-11, in OB1.5.0): a take-over no longer puts the ticket on hold - not on the web (DR-10) and not
       from the phone. Holding is the ticket's own Hold (api/submit_hold.php, inc/ticket_hold.php). A take-over that asks
       for one is refused before anything is written - never saved without the hold it asked for; one a phone queued is
       kept for review like any refused entry (X-09). */
    if (($data['action_type'] ?? '') === 'hold') {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'reason' => 'hold_not_here', 'message' => __('ticket.hold_not_in_takeover')]);
        exit;
    }

    /* The record's required fields, named (2026-10-15). Only the form checked them: a post without a fault type,
       root cause or action stored an empty intervention, and escalating to nobody escalated to "None". Refused
       with the missing fields listed, so whoever sent it knows what to add. */
    $missing = [];
    foreach (['fault_type' => 'ticket.fault_type', 'root_cause' => 'ticket.root_cause', 'action_taken' => 'ticket.action_taken'] as $field => $labelKey) {
        if (!is_scalar($data[$field] ?? null) || trim((string)$data[$field]) === '') { $missing[$field] = $labelKey; }
    }
    $escTarget = is_scalar($data['escalated_to'] ?? null) ? trim((string)$data['escalated_to']) : '';
    if (($data['action_type'] ?? '') === 'escalate' && ($escTarget === '' || strcasecmp($escTarget, 'None') === 0)) {
        $missing['escalated_to'] = 'ticket.escalate_to';
    }
    if ($missing !== []) {
        /* the field labels the form shows, without their trailing colon (ASCII or full-width) */
        $names = array_map(static function (string $k): string {
            $n = preg_replace('/[\s:\x{FF1A}]+$/u', '', __($k));
            return is_string($n) && $n !== '' ? $n : __($k);
        }, array_values($missing));
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __('ticket.missing_fields_named', ['fields' => implode(', ', $names)]),
                          'missing' => array_keys($missing)]);
        exit;
    }

    require_once __DIR__ . '/../inc/action_window.php';
    $win = wcc_action_window($data['action_start'] ?? '', $data['action_end'] ?? '');
    if (!$win['ok']) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __(wcc_action_window_message_key((string)$win['error']))]);
        exit;
    }
    /* A start before the report (OP-71, David 2026-10-21): accepted with a reason, either by correcting the report
       time or by flagging the entry as a backfill; refused only without that choice, or before the machine's
       previous close where that limit applies (inc/ticket_backfill.php). Never clamped. */
    require_once __DIR__ . '/../inc/ticket_report_floor.php';
    $bf = null;
    if (wcc_action_starts_before_report((string)$win['start'], $tkRow['report_date'] ?? null, $tkRow['report_time'] ?? null)) {
        require_once __DIR__ . '/../inc/ticket_backfill.php';
        $bf = wcc_backfill_decide($pdo, $tkRow + ['ticket_id' => (string)$data['ticket_id']], (string)$win['start'], $data);
        if (!$bf['ok']) {
            http_response_code(422);
            echo json_encode(wcc_backfill_refusal_body($bf));
            exit;
        }
    }
    $isBackfill = $bf !== null && $bf['mode'] === 'backfill';

    /* Where Finish leaves the ticket is the workflow's decision, not this endpoint's.
       Three passes: it waits in PENDING for a supervisor to sign it off, as WCC has always done.
       One or two passes: the technician's word closes it, and it goes to history now.
       Escalation is the same in every mode - somebody else still has to finish the job. */
    require_once __DIR__ . '/../inc/ticket_workflow.php';
    $escalating = (($data['action_type'] ?? '') === 'escalate');
    $signoff    = wcc_ticket_requires_signoff($pdo);
    $closes     = !$escalating && !$signoff;

    /* the correction, the entry and the flag land together or not at all */
    $pdo->beginTransaction();
    /* X-09 step 7 (Q3): the newest entry by when it was made sets the status. A queued entry made before the newest one
       already on the ticket is kept and marked 'superseded' and changes nothing. Not for an entry that closes the ticket
       (Finish in one or two passes): whether a close made before a newer entry still closes is David's open question B,
       so it closes as it always has until he answers. */
    $older = null;
    $closeStamp = null;   /* X-09 step 8 (Q4): a close the phone queued is stamped when it was made */
    if ($ca !== null && $late === null) {
        $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ? FOR UPDATE')->execute([(string)$data['ticket_id']]);
        $verdict = wcc_client_action_superseded($pdo, $ca, (string)$data['ticket_id']);
        if ($closes) {
            $closeStamp = $verdict === null ? (string)$ca['made_at'] : null;   /* made before a newer entry: closes now (B) */
        } else {
            $older = $verdict;
        }
    }
    $mark = $late ?? $older;   /* what the entry is kept as, when it sets nothing */
    if ($bf !== null && $bf['mode'] === 'correct_report') {
        wcc_backfill_correct_report($pdo, (string)$data['ticket_id'], $tkRow, (string)$win['start'], $bf['reason']);
    }

    /* OP-96: the parts this entry used. With lines from the list the text is written here, so every door's history reads
       the same; without them the client's text is kept as a note, as it always was. */
    require_once __DIR__ . '/../inc/parts_consume.php';
    $partLines = wcc_parts_lines($data['parts_consumed_data'] ?? null);
    $partsText = is_scalar($data['parts_used'] ?? null) && trim((string)$data['parts_used']) !== '' ? (string)$data['parts_used'] : 'None';
    if ($partLines !== []) {
        $partsNote = is_scalar($data['parts_note'] ?? null) ? mb_substr(trim((string)$data['parts_note']), 0, 500) : '';
        $partsText = wcc_parts_text($pdo, $partLines, $partsNote);
    }

    $stmtAction = $pdo->prepare("INSERT INTO ticket_actions (ticket_id, tech_name, tech_user_id, action_start, action_end, fault_type, root_cause, action_taken, parts_used, escalated_to, backfill, backfill_reason, made_at, client_action_id, after_state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmtAction->execute([
        $data['ticket_id'], $locked_tech_name, wcc_tech_user_id(), $win['start'], $win['end'],
        $data['fault_type'], $data['root_cause'], $data['action_taken'],
        $partsText,
        $escTarget !== '' ? $escTarget : 'None',
        $isBackfill ? 1 : 0, $isBackfill ? $bf['reason'] : null,
        $ca['made_at'] ?? null, $ca['id'] ?? null, $mark,
    ]);
    $actionId = (int)$pdo->lastInsertId();   /* X-09 step 9: the parts name this entry (duplicates by overlapping work) */
    if ($isBackfill) {
        wcc_backfill_flag_ticket($pdo, (string)$data['ticket_id'], (int)$pdo->lastInsertId(), $bf['reason']);
    }

    $stNow = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ?');
    $stNow->execute([(string)$data['ticket_id']]);
    $statusNow = strtoupper((string)$stNow->fetchColumn());
    /* The rules - skip unknown parts, never drive stock negative, ledger what actually moved, take a duplicate once - are
       in inc/parts_consume.php. In this transaction: an entry never exists without its parts. A kept and marked entry's
       parts still come off the shelf. */
    $taken = wcc_parts_take($pdo, (string)$data['ticket_id'], $partLines, (int)($_SESSION['user_id'] ?? 0), $actionId);
    $pdo->commit();
    /* DR-12: the form went in, so this person's draft is spent. An entry from the phone leaves the draft on the web alone: it was typed apart. */
    if ($ca === null) {
        require_once __DIR__ . '/../inc/ticket_draft.php';
        wcc_ticket_draft_drop($pdo, (string)$data['ticket_id'], (int)($_SESSION['user_id'] ?? 0));
    }
    wcc_client_action_link($pdo, $ca, 'ticket', (string)$data['ticket_id'], $mark);
    wcc_parts_reorder($pdo, $taken['reorder'], (int)($_SESSION['user_id'] ?? 0));
    $partsNotice = $taken['notices'] !== [] ? implode(' ', $taken['notices']) : null;   /* a plain string: the phone reads a flat answer */

    /* recorded after the fact: never refused, but what the qualification check finds is logged (People & Competence).
       Before the marked exit: a queued entry that arrived late is work recorded too. */
    require_once __DIR__ . '/../inc/pcm_gate.php';
    pcm_gate_recorded($pdo, (int)($_SESSION['user_id'] ?? 0), ['equip_id' => pcm_gate_ticket_equip($pdo, (string)$data['ticket_id'])], 'ticket.takeover_record', (string)$data['ticket_id']);

    if ($mark !== null) {
        echo json_encode([
            'status'      => 'success',
            'message'     => __(match ($mark) { 'voided' => 'ticket.late_entry_voided', 'superseded' => 'ticket.entry_superseded', default => 'ticket.late_entry_closed' }),
            'status_now'  => $statusNow,
            'after_state' => $mark,
            'backfill'    => $bf !== null ? $bf['mode'] : null,
            'parts_notice' => $partsNotice,
        ]);
        exit;
    }

    if ($escalating) {
        $new_status = 'ESCALATED';
    } elseif ($signoff) {
        $new_status = 'PENDING';
    } else {
        $new_status = 'CLOSED';
    }

    if ($new_status === 'CLOSED') {
        /* Same door as the supervisor's, so the record is the same kind of record: closed_by,
           closed_at, the audit row, the webhook and the bell all fire exactly as they do for a
           sign-off. */
        require_once __DIR__ . '/../inc/ticket_close.php';
        $closeRes = wcc_ticket_close($pdo, (string)$data['ticket_id'], $locked_tech_name, null,
                                     'Finished by technician (' . wcc_ticket_mode($pdo) . '-pass workflow)', $closeStamp);
        if ($closeRes['error'] === 'not_found') {
            http_response_code(404);   /* OP-74: a refusal is not a 200 */
            echo json_encode(['status' => 'error', 'message' => __('ticket.not_found')]);
            exit;
        }
        if ($closeRes['error'] === 'voided') {
            http_response_code(409);   /* OP-74: a refusal is not a 200 */
            echo json_encode(['status' => 'error', 'message' => __('ticket.is_voided')]);
            exit;
        }
    } else {
        $stmtUpdate = $pdo->prepare("UPDATE active_tickets SET status = ? WHERE ticket_id = ? AND status NOT IN ('CLOSED', 'VOIDED')");
        $stmtUpdate->execute([$new_status, $data['ticket_id']]);
    }

    /* OP-66: escalated - the person it is escalated to and the supervisors; worked and waiting for the sign-off - the
       reporter and the person in charge, and the supervisors too when it was on hold (resumed). A close announces
       itself (inc/ticket_close.php). */
    require_once __DIR__ . '/../inc/ticket_notify.php';
    $actorUid = (int)($_SESSION['user_id'] ?? 0);

    if ($new_status === 'PENDING') {
        $resumed = strtoupper($cur) === 'HOLD';
        wcc_ticket_notify($pdo, $resumed ? 'resumed' : 'finished', (string)$data['ticket_id'], $actorUid,
            $resumed ? 'ticket_resumed' : 'ticket_finished',
            ['key' => $resumed ? 'notify.ticket.resumed' : 'notify.ticket.finished',
             'vars' => ['id' => (string)$data['ticket_id'], 'by' => wcc_resolve_badge_to_name($locked_tech_name)]],
            '/_maint/active_tickets.php', 'info');
    }
    if ($new_status === 'CLOSED' && strtoupper($cur) === 'HOLD') {
        /* OP-66 gap (David 2026-10-22): in modes 1 and 2 a held ticket worked again closes at once. Whoever heard of the
           hold (the supervisors) hears it resumed too; the reporter and the person in charge already have the close. */
        $tid = (string)$data['ticket_id'];
        wcc_ticket_notify($pdo, 'resumed', $tid, $actorUid, 'ticket_resumed',
            ['key' => 'notify.ticket.resumed', 'vars' => ['id' => $tid, 'by' => wcc_resolve_badge_to_name($locked_tech_name)]],
            '/_maint/active_tickets.php', 'info', '', wcc_ticket_audience($pdo, 'closed', $tid, $actorUid));
    }
    if ($new_status === 'ESCALATED') {
        $ticketId = (string)$data['ticket_id'];
        $escTo = trim((string)($data['escalated_to'] ?? ''));
        $hasTo = $escTo !== '' && strcasecmp($escTo, 'None') !== 0;   /* names, not badges (2026-10-15) */
        $msg = ['key' => $hasTo ? 'notify.ticket.escalated' : 'notify.ticket.escalated_nobody',
                'vars' => ['id' => $ticketId, 'by' => wcc_resolve_badge_to_name($locked_tech_name)] + ($hasTo ? ['to' => wcc_resolve_badge_to_name($escTo)] : [])];
        wcc_ticket_notify($pdo, 'escalated', $ticketId, $actorUid, 'ticket_escalated', $msg, '/_maint/active_tickets.php', 'warning', $escTo);
    }

    echo json_encode([
        'status'  => 'success',
        'message' => $new_status === 'CLOSED' ? __('ticket.finished_archived') : __('ticket.action_logged'),
        'status_now' => $new_status,
        'backfill' => $bf !== null ? $bf['mode'] : null,   /* OP-71: 'backfill', 'correct_report' or null */
        'after_state' => null,   /* X-09: 'closed' / 'voided' / 'superseded' when a queued entry set nothing; it answers above then */
        'parts_notice' => $partsNotice,   /* OP-96: what did not leave the shelf as entered, or null */
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('[WCC submit_takeover] ' . $e->getMessage());
    http_response_code(500);   /* not a 200: a queued entry that failed must be retried, not kept as done (X-09) */
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_takeover')]);
}
?>
