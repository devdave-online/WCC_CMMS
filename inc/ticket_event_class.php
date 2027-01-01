<?php
/**
 * Correcting a ticket's event type (OP-99 H, David 2026-11-04: "supervisors may correct it until the ticket closes, audited").
 *
 * The type decides whether a closed ticket counts as a failure (inc/kpi.php wcc_kpi_counts_as_failure()), and every figure
 * reads the column when it is drawn and counts CLOSED tickets only, so a correction before the close needs nothing else.
 * "Supervisor" for tickets is closeout_tickets: sign-off is Supervisor and Admin (OP-65, role_definitions).
 * The one writer: api/submit_event_class.php (the pages) and REST v1 PUT /tickets/{id}, each behind closeout_tickets.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/kpi.php';   /* WCC_EVENT_CLASSES */

/**
 * @param mixed $class what the request sent
 * @return array{ok:bool, changed:bool, error:?string}  error: bad_class | not_found | closed | voided
 */
function wcc_ticket_event_class_set(PDO $pdo, string $ticketId, mixed $class): array
{
    if (!is_string($class) || !isset(WCC_EVENT_CLASSES[$class])) {
        return ['ok' => false, 'changed' => false, 'error' => 'bad_class'];
    }
    $st = $pdo->prepare('SELECT status, event_class FROM active_tickets WHERE ticket_id = ?');
    $st->execute([$ticketId]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if ($t === false) {
        return ['ok' => false, 'changed' => false, 'error' => 'not_found'];
    }
    $status = strtoupper(trim((string)$t['status']));
    if ($status === 'CLOSED' || $status === 'VOIDED') {
        return ['ok' => false, 'changed' => false, 'error' => strtolower($status)];
    }
    if ((string)$t['event_class'] === $class) {
        return ['ok' => true, 'changed' => false, 'error' => null];
    }
    $up = $pdo->prepare("UPDATE active_tickets SET event_class = ? WHERE ticket_id = ? AND status NOT IN ('CLOSED', 'VOIDED')");
    $up->execute([$class, $ticketId]);
    if ($up->rowCount() < 1) {   /* closed or voided between the read and the write */
        return ['ok' => false, 'changed' => false, 'error' => 'closed'];
    }
    wcc_audit_log('ticket.event_class', 'active_tickets', $ticketId, ['event_class' => (string)$t['event_class']], ['event_class' => $class], 'Event type corrected before the close');
    return ['ok' => true, 'changed' => true, 'error' => null];
}
