<?php
/**
 * Ticket Actions Resource Handler
 *
 * POST books a piece of repair work (wrench time) against a live ticket, with the rules the web forms apply
 * (audited 2026-10-12 against _maint/takeover.php + api/submit_takeover.php and api/submit_stage1.php):
 *   - not on a CLOSED ticket, and not on a VOIDED one: a voided ticket was disposed of, not worked on, and
 *     only CLOSED used to be refused;
 *   - the window is required and must be true: both ends readable, the end not before the start, neither in
 *     the future - refused and named, never clamped (the one-pass endpoint's rule, submit_stage1.php:80-85).
 *     A missing end, a backwards window or unparseable text used to be stored, and inc/kpi.php then dropped
 *     the row from Repair-Labour and MTTR without reporting it;
 *   - what the takeover form requires (fault type from its list, root cause, action taken) is required here.
 * It books time only. Escalating, finishing and consuming stock move the ticket or the stores, and those stay
 * with the takeover screen, which also rings the bell: this route used to accept an
 * escalated_to that no one was ever told about.
 */

function handle_ticket_actions($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('view_tickets');
            if ($id) {
                $stmt = $pdo->prepare("SELECT * FROM ticket_actions WHERE action_id = ?");
                $stmt->execute([$id]);
                $action = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$action) api_error('Action not found', 404);
                api_response(true, $action);
            } else {
                $ticket_id = $_GET['ticket_id'] ?? null;
                if (!$ticket_id) api_error('ticket_id query param required for list');
                $stmt = $pdo->prepare("SELECT * FROM ticket_actions WHERE ticket_id = ? ORDER BY action_start ASC");
                $stmt->execute([$ticket_id]);
                $actions = $stmt->fetchAll(PDO::FETCH_ASSOC);
                api_response(true, $actions);
            }
            break;

        case 'POST':
            require_api_perm('takeover_tickets');
            $input = (array)$input;
            unset($input['csrf']);   /* a cookie session's token may ride in the body; it is not a field */
            /* 2026-10-12: the takeover screen does these, with the side effects that belong to them */
            $screen = ' Use the takeover screen (/_maint/takeover.php?id=<ticket_id>).';
            if (array_key_exists('parts_consumed_data', $input)) {
                api_error('Parts that leave stock are consumed by the takeover screen, which moves the stock, writes the ledger and reorders.'
                    . $screen . ' Here parts_used is a description only.', 422);
            }
            if (array_key_exists('action_type', $input)) {
                api_error('Finishing or escalating moves the ticket and tells people; this API only books time.' . $screen, 422);
            }
            if (array_key_exists('tech_name', $input) || array_key_exists('tech_user_id', $input)) {
                api_error('The technician is always the signed-in account; tech_name and tech_user_id are not accepted', 422);
            }
            $actionFields = ['ticket_id', 'action_start', 'action_end', 'fault_type', 'root_cause', 'action_taken', 'notes', 'parts_used', 'escalated_to', 'backfill_mode', 'backfill_reason'];
            $unknown = array_values(array_diff(array_keys($input), $actionFields));
            if ($unknown) api_error('Not accepted: ' . implode(', ', $unknown) . '. Accepted: ' . implode(', ', $actionFields), 422);
            foreach ($input as $k => $v) {
                if ($v !== null && !is_scalar($v)) api_error("'$k' must be a single value", 422);
            }

            if (empty($input['ticket_id'])) {
                api_error('ticket_id required');
            }
            $ticketId = (string)$input['ticket_id'];
            $st = $pdo->prepare("SELECT status, equip_id, report_date, report_time FROM active_tickets WHERE ticket_id = ?");
            $st->execute([$ticketId]);
            $ticket = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ticket) api_error('Ticket not found', 404);
            $cur = strtoupper((string)$ticket['status']);
            if ($cur === 'CLOSED') api_error('Ticket is already closed', 409);
            if ($cur === 'VOIDED') api_error('Ticket was voided: it was disposed of, not worked on, so no time can be booked against it', 409);

            /* The window. Refused, never clamped - the three checks and the messages of api/submit_stage1.php:80-85.
               No shared helper exists yet (see the notes: wcc_action_window()); keep the two copies identical. */
            require_once __DIR__ . '/../../../inc/i18n.php';
            require_once __DIR__ . '/../../../inc/action_window.php';   /* the one rule every door applies */
            $win = wcc_action_window($input['action_start'] ?? '', $input['action_end'] ?? '');
            if (!$win['ok']) api_error(__(wcc_action_window_message_key((string)$win['error'])), 422);
            /* a start before the report - the take-over form's rule (OP-71, inc/ticket_backfill.php): backfill_mode and
               backfill_reason decide it; refused (422 with data.code) without them, or before the machine's previous
               close where that limit applies. Applied only after every other check below. */
            require_once __DIR__ . '/../../../inc/ticket_report_floor.php';
            $bf = null;
            if (wcc_action_starts_before_report((string)$win['start'], $ticket['report_date'] ?? null, $ticket['report_time'] ?? null)) {
                require_once __DIR__ . '/../../../inc/ticket_backfill.php';
                $bf = wcc_backfill_decide($pdo, $ticket + ['ticket_id' => $ticketId], (string)$win['start'], $input);
                if (!$bf['ok']) {
                    $body = wcc_backfill_refusal_body($bf);
                    api_response(false, array_diff_key($body, ['status' => 1, 'message' => 1]), $bf['message'], 422);
                }
            }
            $isBackfill = $bf !== null && $bf['mode'] === 'backfill';
            $startTs = (int)strtotime((string)$win['start']);
            $endTs   = (int)strtotime((string)$win['end']);
            $start = date('Y-m-d H:i:s', $startTs);
            $end   = date('Y-m-d H:i:s', $endTs);

            /* what the takeover form requires (_maint/takeover.php:119-142, 229), with its fault-type list */
            static $faultTypes = ['Mechanical', 'Electrical', 'Pneumatic/Hydraulic', 'Software/Controls', 'Tooling/Fixture', 'Operator Error', 'Other'];
            $faultType = trim((string)($input['fault_type'] ?? ''));
            if (!in_array($faultType, $faultTypes, true)) api_error('fault_type must be one of: ' . implode(', ', $faultTypes), 422);
            $rootCause = trim((string)($input['root_cause'] ?? ''));
            // Schema: fault_type, root_cause, action_taken, parts_used, escalated_to (no `notes` column)
            $actionTaken = trim((string)($input['action_taken'] ?? $input['notes'] ?? ''));
            if ($rootCause === '' || $actionTaken === '') api_error('root_cause and action_taken are required', 422);

            /* escalating is a status move with a bell (api/submit_takeover.php); a name here
               alone told nobody */
            $escalatedTo = trim((string)($input['escalated_to'] ?? ''));
            if ($escalatedTo !== '' && strcasecmp($escalatedTo, 'None') !== 0) {
                api_error('Escalating moves the ticket to ESCALATED and alerts the people who take over and close out tickets.' . $screen, 422);
            }
            /* "ID: n | name" is the form's pick from stock, which it consumes; free text it does not */
            $partsUsed = trim((string)($input['parts_used'] ?? ''));
            if (preg_match('/^ID:\s*\d+\s*\|/', $partsUsed)) {
                api_error('A part picked from stock is consumed by the takeover screen.' . $screen . ' Here parts_used is a description only.', 422);
            }

            require_once __DIR__ . '/../../../inc/techident.php';
            $techName = wcc_tech_name();
            /* the correction, the entry and the flag land together or not at all */
            $pdo->beginTransaction();
            if ($bf !== null && $bf['mode'] === 'correct_report') {
                wcc_backfill_correct_report($pdo, $ticketId, $ticket, $start, $bf['reason']);
            }
            $stmt = $pdo->prepare("INSERT INTO ticket_actions (ticket_id, tech_name, tech_user_id, action_start, action_end, duration_source, fault_type, root_cause, action_taken, parts_used, escalated_to, backfill, backfill_reason) VALUES (?, ?, ?, ?, ?, 'measured', ?, ?, ?, ?, 'None', ?, ?)");
            $stmt->execute([
                $ticketId,
                $techName,
                wcc_tech_user_id(),
                $start,
                $end,
                $faultType,
                $rootCause,
                $actionTaken,
                $partsUsed !== '' ? $partsUsed : 'None',
                $isBackfill ? 1 : 0,
                $isBackfill ? $bf['reason'] : null,
            ]);
            $actionId = $pdo->lastInsertId();
            if ($isBackfill) {
                wcc_backfill_flag_ticket($pdo, $ticketId, (int)$actionId, $bf['reason']);
            }
            $pdo->commit();
            /* recorded after the fact: never refused, but what the qualification check finds is logged */
            require_once __DIR__ . '/../../../inc/pcm_gate.php';
            pcm_gate_recorded($pdo, (int)($_SESSION['user_id'] ?? 0), ['equip_id' => (int)$ticket['equip_id']], 'ticket.action', $ticketId);
            api_response(true, ['action_id' => $actionId, 'backfill' => $bf !== null ? $bf['mode'] : null], 'Action logged', 201);
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
