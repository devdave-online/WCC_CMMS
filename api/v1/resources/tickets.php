<?php
/**
 * Tickets Resource Handler
 *
 * The writes follow the web app's rules (audited 2026-10-12, route by route against the UI handler):
 *   POST    creates exactly as api/submit_ticket.php does - one of the four priorities, an audit row,
 *           the bell, the RACI notice; a machine that does not exist is a 422, not a 500. A machine that already
 *           has an open ticket is a 409 naming it (OP-104): {"data": {"reason": "open_ticket", "open_ticket_ids": [..]}}.
 *   PUT     edits the DESCRIPTION and the PRIORITY of a live ticket. It used to write any status and
 *           any person in charge: a Technician (takeover_tickets, not void_tickets) could void a ticket
 *           with no reason, void a finished repair, reopen closed or voided work, and set HOLD without
 *           the hold marker the KPIs read - none of it audited. Status moves only through the workflow
 *           endpoints (takeover, hold, close-out, void), which own their rules.
 *   DELETE  closes through wcc_ticket_close() - the same function the close-out and the two-pass
 *           workflow use - so a REST close is the same record as any other: closed_by, audit row,
 *           bell, ladder. It used to UPDATE status directly: closed_by stayed 'Unknown' and
 *           a VOIDED ticket could be turned into a CLOSED repair by any account with closeout_tickets.
 */

function handle_tickets($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            if ($id) {
                require_api_perm('view_tickets');
                $stmt = $pdo->prepare("SELECT * FROM active_tickets WHERE ticket_id = ?");
                $stmt->execute([$id]);
                $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$ticket) api_error('Ticket not found', 404);
                api_response(true, $ticket);
            } else {
                require_api_perm('view_tickets');
                list($page, $per_page, $offset) = get_pagination();
                $status = $_GET['status'] ?? null;
                $equip_id = $_GET['equip_id'] ?? null;
                $sql = "SELECT * FROM active_tickets WHERE 1=1";
                $params = [];
                if ($status) {
                    $sql .= " AND status = ?";
                    $params[] = strtoupper($status);
                }
                if ($equip_id) {
                    $sql .= " AND equip_id = ?";
                    $params[] = $equip_id;
                }
                // History (CLOSED): most recently closed first. Live board: newest opened first.
                $orderStatus = strtoupper((string)($status ?? ''));
                if ($orderStatus === 'CLOSED') {
                    $sql .= " ORDER BY COALESCE(closed_at, created_at) DESC LIMIT ? OFFSET ?";
                } else {
                    $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
                }
                $params[] = $per_page;
                $params[] = $offset;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $meta = ['page' => $page, 'per_page' => $per_page, 'returned' => count($tickets)];
                api_response(true, $tickets, '', 200, $meta);
            }
            break;

        case 'POST':
            require_api_perm('create_tickets');
            /* OP-69 (David 2026-10-22): a missing machine or an empty, blank or non-text fault is a 422, named */
            require_once __DIR__ . '/../../../inc/ticket_report_floor.php';
            if (empty($input['equip_id'])) {
                api_error('equip_id is required', 422);
            }
            $fault = wcc_ticket_fault_desc($input['fault_desc'] ?? null);
            if ($fault === null) {
                api_error('fault_desc is required: describe the fault', 422);
            }
            $input['fault_desc'] = $fault;
            $priority = (string)($input['priority'] ?? 'normal');
            if (!in_array($priority, WCC_TICKET_PRIORITIES, true)) {
                api_error('priority must be one of: ' . implode(', ', WCC_TICKET_PRIORITIES), 422);
            }
            $eq = $pdo->prepare('SELECT 1 FROM equipment WHERE equip_id = ?');
            $eq->execute([(int)$input['equip_id']]);
            if (!$eq->fetchColumn()) api_error('equip_id does not name a machine', 422);
            // Was 'TK-API-' . date('YmdHis') — second-resolution, and ticket_id is the
            // primary key, so two API calls in the same second collided. Now uses the
            // shared allocator (retries on contention) and the same TK-YYMMDD-HHMMSS
            // format as the web app, so IDs are indistinguishable by origin.
            //
            // announced_by previously fell back to $_SESSION['user_id'] — an integer —
            // which matched neither a username nor a full name, so those tickets were
            // orphaned from every "my work" stat. It now carries the display name.
            $stmt = $pdo->prepare("INSERT INTO active_tickets (ticket_id, equip_id, report_date, report_time, priority, fault_desc, announced_by, status) VALUES (?, ?, CURDATE(), CURTIME(), ?, ?, ?, 'OPEN')");
            $reporter = wcc_tech_name();
            /* OP-104: one open ticket per machine (inc/ticket_guard.php). An integration cannot be asked what to do, so it is
               told which ticket is open; the machine's row is held for the check and the insert */
            require_once __DIR__ . '/../../../inc/ticket_guard.php';
            $pdo->beginTransaction();
            try {
                wcc_ticket_guard_lock($pdo, (int)$input['equip_id']);
                $open = wcc_open_tickets($pdo, (int)$input['equip_id'], true);
                if ($open !== []) {
                    $pdo->rollBack();
                    $ids = array_map(static fn(array $t): string => (string)$t['ticket_id'], $open);
                    api_response(false, ['reason' => 'open_ticket', 'open_ticket_ids' => $ids],
                        'The machine already has an open ticket: ' . implode(', ', $ids) . '. Add to it instead of raising a second one', 409);
                }
                $ticketId = wcc_insert_ticket($pdo, function (string $id) use ($stmt, $input, $reporter, $priority) {
                    $stmt->execute([
                        $id,
                        (int)$input['equip_id'],
                        $priority,
                        $input['fault_desc'],
                        $reporter
                    ]);
                });
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            // Parity with web submit_ticket.php: the audit row, the bell, the RACI notice
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('ticket.create', 'active_tickets', (string)$ticketId, null,
                ['equip_id' => (int)$input['equip_id'], 'priority' => $priority, 'announced_by' => $reporter], 'New ticket (REST v1)');
            /* OP-66: the person in charge, the technicians and the supervisors of the machine's workshop */
            require_once __DIR__ . '/../../../inc/ticket_notify.php';
            $actor = (int)($_SESSION['user_id'] ?? 0);
            $told = wcc_ticket_notify($pdo, 'new', (string)$ticketId, $actor, 'ticket_new',
                ['key' => 'notify.ticket.new', 'vars' => ['desc' => mb_substr((string)$input['fault_desc'], 0, 60), 'id' => (string)$ticketId]],
                '/_maint/active_tickets.php',
                (in_array($priority, ['critical', 'high'], true) ? 'warning' : 'info'));
            /* the Accountable and the Informed of the machine's scopes (People & Competence RACI) */
            require_once __DIR__ . '/../../../inc/pcm_resp.php';
            pcm_raci_ticket_raised($pdo, (string)$ticketId, (int)$input['equip_id'], $actor, false, $told);
            api_response(true, ['ticket_id' => $ticketId], 'Ticket created', 201);
            break;

        case 'PUT':
            /* OP-99 H: the event type alone is a supervisor's correction (closeout_tickets, below); the rest stays takeover_tickets */
            $wantsClass = array_key_exists('event_class', (array)$input);
            if (!$wantsClass || array_key_exists('priority', (array)$input) || array_key_exists('fault_desc', (array)$input)) {
                require_api_perm('takeover_tickets');
            }
            if (!$id) api_error('Ticket ID required');
            foreach (['status', 'pic'] as $refused) {
                if (array_key_exists($refused, (array)$input)) {
                    api_error("'$refused' is not editable here: status and the person in charge change through the "
                        . 'workflow (takeover, hold, close-out, void), which apply their own rules', 422);
                }
            }
            $cur = $pdo->prepare('SELECT status, priority, fault_desc FROM active_tickets WHERE ticket_id = ?');
            $cur->execute([$id]);
            $before = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$before) api_error('Ticket not found', 404);
            if (in_array(strtoupper((string)$before['status']), ['CLOSED', 'VOIDED'], true)) {
                api_error('A ' . strtolower((string)$before['status']) . ' ticket is a finished record and cannot be edited', 409);
            }
            $set = [];
            if (array_key_exists('priority', (array)$input)) {
                if (!in_array($input['priority'], WCC_TICKET_PRIORITIES, true)) {
                    api_error('priority must be one of: ' . implode(', ', WCC_TICKET_PRIORITIES), 422);
                }
                $set['priority'] = (string)$input['priority'];
            }
            if (array_key_exists('fault_desc', (array)$input)) {
                $desc = trim((string)$input['fault_desc']);
                if ($desc === '') api_error('fault_desc cannot be empty', 422);
                $set['fault_desc'] = $desc;
            }
            if ($wantsClass) {   /* the pages' one writer */
                require_api_perm('closeout_tickets');
                require_once __DIR__ . '/../../../inc/ticket_event_class.php';
                $res = wcc_ticket_event_class_set($pdo, (string)$id, $input['event_class']);
                if ($res['error'] === 'bad_class') api_error('event_class must be one of: ' . implode(', ', array_keys(WCC_EVENT_CLASSES)), 422);
                if (!$res['ok']) api_error('The ticket was closed or voided meanwhile: its event type can no longer change', 409);
                if (!$set) api_response(true, null, $res['changed'] ? 'Ticket updated' : 'Nothing to change');
            }
            if (!$set) api_error('No fields to update (editable: priority, fault_desc, event_class)');
            $sql = 'UPDATE active_tickets SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set)))
                 . " WHERE ticket_id = ? AND status NOT IN ('CLOSED', 'VOIDED')";
            $upd = $pdo->prepare($sql);
            $upd->execute([...array_values($set), $id]);
            if ($upd->rowCount() > 0) {
                require_once __DIR__ . '/../../../inc/audit.php';
                wcc_audit_log('ticket.update', 'active_tickets', (string)$id,
                    array_intersect_key($before, $set), $set, 'REST v1');
            }
            api_response(true, null, 'Ticket updated');
            break;

        case 'DELETE':
            require_api_perm('closeout_tickets');
            if (!$id) api_error('Ticket ID required');
            require_once __DIR__ . '/../../../inc/ticket_close.php';
            $res = wcc_ticket_close($pdo, (string)$id, wcc_tech_name(),
                isset($input['repair_effectiveness']) ? (string)$input['repair_effectiveness'] : null, 'REST v1 close');
            if ($res['error'] === 'not_found') api_error('Ticket not found', 404);
            if ($res['error'] === 'voided') api_error('A voided ticket cannot be closed: it was disposed of, not repaired', 409);
            api_response(true, ['already_closed' => (bool)$res['already']], $res['already'] ? 'Ticket was already closed' : 'Ticket closed');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
