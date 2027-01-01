<?php
header('Content-Type: application/json');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/techident.php';
require_once __DIR__ . '/../inc/ticketid.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/notifications.php';
require_once __DIR__ . '/../inc/kpi.php';   // WCC_EVENT_CLASSES for event_class validation
require_once __DIR__ . '/../inc/html_report_builder.php';
$pdo = get_wcc_db_connection();

require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';

try {
    
    /* OP-80: the guard answers 401 itself and also takes a paired phone's token */
    require_once __DIR__ . '/../inc/api_guard.php';
    api_guard_perm('create_tickets');
    require_once __DIR__ . '/../inc/csrf.php';

    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        echo json_encode(['status' => 'error', 'message' => __('ticket.invalid_data')]);
        exit;
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    /* OP-69: the report moment the person chose - any past time, never the future, never unreadable */
    require_once __DIR__ . '/../inc/ticket_report_floor.php';
    $rep = wcc_report_moment_check($data['report_date'] ?? null, $data['report_time'] ?? null);
    if (!$rep['ok']) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'message' => __(wcc_report_moment_message_key((string)$rep['error']))]);
        exit;
    }
    $data['report_date'] = $rep['date'];
    $data['report_time'] = $rep['time'];

    /* OP-69 (David 2026-10-22): a ticket says what is wrong - an empty or blank description is refused, named */
    $fault = wcc_ticket_fault_desc($data['fault_desc'] ?? null);
    if ($fault === null) {
        http_response_code(422);
        $label = preg_replace('/[\s:\x{FF1A}]+$/u', '', __('ticket.fault_desc'));
        echo json_encode(['status' => 'error', 'message' => __('ticket.missing_fields_named', ['fields' => is_string($label) && $label !== '' ? $label : __('ticket.fault_desc')]),
                          'missing' => ['fault_desc']]);
        exit;
    }
    $data['fault_desc'] = $fault;

    // The form offers four priorities; anything else (or nothing) is stored as normal.
    $priority = in_array($data['priority'] ?? null, WCC_TICKET_PRIORITIES, true) ? $data['priority'] : 'normal';

    // Reliability event class — validated against the known taxonomy; anything else
    // (or missing) falls back to 'failure', matching the column default.
    $event_class = (isset($data['event_class']) && isset(WCC_EVENT_CLASSES[$data['event_class']]))
        ? $data['event_class'] : 'failure';

    // Server-side identity hard-lock
    $locked_announced_by = wcc_tech_name();

    /* OP-69 (David 2026-10-28, "Accept, but flag it"): a person in charge the form does not offer is kept as sent, and
       the ticket is marked (shown on the ticket, logged) */
    require_once __DIR__ . '/../inc/people.php';
    $picUnlisted = !wcc_people_listed($pdo, 'ticket.pic', (string)($data['pic'] ?? ''));

    /* X-09: a report the phone queued offline is taken once. Without this, a resend after a lost answer would meet the
       ticket it raised itself as "already open" (OP-104) */
    require_once __DIR__ . '/../inc/client_actions.php';
    $ca = wcc_client_action_start($pdo, 'ticket.create', (int)($_SESSION['user_id'] ?? 0));

    /* OP-104: one open ticket per machine (inc/ticket_guard.php). The machine's row is held for the check and the insert,
       so two people reporting it at the same second cannot both pass. */
    require_once __DIR__ . '/../inc/ticket_guard.php';
    $equipId = (int)($data['equip_id'] ?? 0);
    $data['equip_id'] = $equipId;
    $choice = wcc_ticket_guard_choice($data);
    $mayVoid = can('void_tickets');

    $pdo->beginTransaction();
    wcc_ticket_guard_lock($pdo, $equipId);
    $open = wcc_open_tickets($pdo, $equipId, true);
    $step = wcc_ticket_guard_decide($open, $choice, $mayVoid);
    if ($step['do'] === 'ask' || $step['do'] === 'refuse') {
        $pdo->rollBack();
        $GLOBALS['wcc_client_action_park'] = true;   /* a question, not the last word: the same action id may answer it */
        if ($step['do'] === 'refuse') {
            [$code, $key] = wcc_ticket_guard_refusal((string)$step['error']);
            http_response_code($code);
            echo json_encode(['status' => 'error', 'message' => __($key)]);
        } else {
            http_response_code(409);
            echo json_encode(wcc_ticket_guard_question($pdo, $open, $step['changed'], $mayVoid), JSON_INVALID_UTF8_SUBSTITUTE);
        }
        exit;
    }

    if ($step['do'] === 'add') {
        $ticketId = (string)$step['ticket']['ticket_id'];
        $added = wcc_ticket_report_add($pdo, $step['ticket'], [
            'report_date' => (string)$data['report_date'], 'report_time' => (string)$data['report_time'], 'fault_desc' => $fault,
            'priority' => (string)$priority, 'event_class' => (string)$event_class, 'pic' => is_string($data['pic'] ?? null) ? $data['pic'] : '',
        ], $locked_announced_by, $ca);
        $pdo->commit();
        wcc_ticket_report_announce($pdo, $ticketId, $locked_announced_by, $fault, $added['priority']);
        echo json_encode([
            'status'          => 'success',
            'ticket_id'       => $ticketId,
            'added'           => true,
            'priority'        => $added['priority'],
            'priority_raised' => $added['raised'],
            'message'         => __($added['raised'] ? 'ticket.guard.added_raised' : 'ticket.guard.added',
                                    ['id' => $ticketId, 'priority' => __enum('ticket.prio', $added['priority'])]),
        ]);
        exit;
    }

    if ($step['void'] !== []) {
        require_once __DIR__ . '/../inc/ticket_void.php';
        foreach ($step['void'] as $vid) {
            $v = wcc_ticket_void($pdo, $vid, $locked_announced_by, (string)$choice['reason']);
            if (!$v['ok'] || $v['already']) { throw new RuntimeException('void_failed:' . $vid . ':' . ($v['error'] ?? 'already')); }
        }
    }

    // The ticket ID is always allocated server-side and is never taken from the
    // request: a client-supplied key could collide with an existing ticket. The
    // helper retries if a concurrent registration claims the same sequence number.
    $stmt = $pdo->prepare("INSERT INTO active_tickets (ticket_id, equip_id, report_date, report_time, announced_by, pic, pic_unlisted, fault_desc, priority, event_class, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN')");
    $data['ticket_id'] = wcc_insert_ticket($pdo, function (string $ticketId) use ($stmt, $data, $locked_announced_by, $priority, $event_class, $picUnlisted) {
        $stmt->execute([
            $ticketId, $data['equip_id'], $data['report_date'], $data['report_time'],
            $locked_announced_by, $data['pic'], $picUnlisted ? 1 : 0, $data['fault_desc'], $priority, $event_class
        ]);
    });
    $pdo->commit();
    wcc_client_action_link($pdo, $ca, 'ticket', (string)$data['ticket_id']);
    if ($picUnlisted) {
        wcc_audit_log('ticket.pic_unlisted', 'active_tickets', (string)$data['ticket_id'], null, ['pic' => (string)$data['pic']],
            'Person in charge not in the ticket form\'s list - kept as sent (OP-69)');
    }

    // Phase 5 audit logging
    wcc_audit_log(
        'ticket.create',
        'active_tickets',
        $data['ticket_id'],
        null,
        [
            'equip_id' => $data['equip_id'],
            'priority' => $priority,
            'announced_by' => $locked_announced_by,
            'pic' => $data['pic']
        ] + ($step['void'] !== [] ? ['instead_of' => $step['void']] : []),
        'New ticket'
    );
    foreach ($step['void'] as $vid) {
        wcc_ticket_void_announce($pdo, $vid, $locked_announced_by, (string)$choice['reason']);
    }

    /* OP-66: the person in charge, the technicians and the supervisors of the machine's workshop (inc/ticket_notify.php) */
    require_once __DIR__ . '/../inc/ticket_notify.php';
    $told = wcc_ticket_notify($pdo, 'new', (string)$data['ticket_id'], (int)($_SESSION['user_id'] ?? 0), 'ticket_new',
        ['key' => 'notify.ticket.new', 'vars' => ['desc' => mb_substr((string)$data['fault_desc'], 0, 60), 'id' => (string)$data['ticket_id']]],
        '/_maint/active_tickets.php',
        (in_array($priority, ['critical', 'high'], true) ? 'warning' : 'info'));
    /* the Accountable and the Informed of the machine's scopes (People & Competence RACI) */
    require_once __DIR__ . '/../inc/pcm_resp.php';
    pcm_raci_ticket_raised($pdo, (string)$data['ticket_id'], (int)$data['equip_id'], (int)($_SESSION['user_id'] ?? 0), false, $told);
    
    /* `ticket_id` is returned as a field, not only interpolated into the message. Its
       sibling api/submit_instant_resolve.php already did this; without it a client could
       not link to the ticket it had just created without scraping prose out of a
       translated string. Added 2026-09-11. */
    echo json_encode([
        'status'    => 'success',
        'ticket_id' => $data['ticket_id'],
        'added'     => false,
        'voided'    => $step['void'],
        'message'   => __('ticket.registered', ['id' => $data['ticket_id']]),
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    /* A foreign-key failure is a bad equipment id, not a server fault: say so, because the
       operator can fix it by re-picking. */
    $driverCode = (int)($e->errorInfo[1] ?? 0);
    error_log('[WCC submit_ticket] ' . $e->getMessage());
    http_response_code($driverCode === 1452 ? 422 : 500);
    echo json_encode([
        'status'  => 'error',
        'message' => __($driverCode === 1452 ? 'ticket.equipment_not_found' : 'ticket.could_not_create'),
    ]);
} catch (Throwable $e) {
    /* wcc_insert_ticket() throws a RuntimeException when it cannot allocate an id. Without
       this the exception escaped a catch that only named PDOException and the caller got an
       empty 500 with a JSON content-type it could not parse. */
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('[WCC submit_ticket] ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => __('ticket.could_not_create')]);
}
?>
