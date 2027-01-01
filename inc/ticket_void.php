<?php
/**
 * Voiding a ticket - the one writer (OP-104). Two doors call it: api/submit_void.php, and api/submit_ticket.php when a
 * person voids the machine's open ticket and opens a new one. The rules, and why a void is not a close, are described in
 * api/submit_void.php.
 *
 * wcc_ticket_void() writes the ticket and its audit row and may run inside the caller's transaction;
 * wcc_ticket_void_announce() rings the bell and belongs after the commit. The permission (void_tickets) is the caller's.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/techident.php';
require_once __DIR__ . '/ticket_workflow.php';   /* WCC_VOID_REASON_MIN */

/**
 * @param string $by  who voids it, as stamped on records (wcc_tech_name())
 * @return array{ok:bool, already:bool, error:?string}  error: 'missing_id' | 'need_reason' | 'not_found' | 'closed'
 */
function wcc_ticket_void(PDO $pdo, string $ticketId, string $by, string $reason): array
{
    $no = static fn(string $e): array => ['ok' => false, 'already' => false, 'error' => $e];
    $ticketId = trim($ticketId);
    $reason = trim($reason);
    if ($ticketId === '') {
        return $no('missing_id');
    }
    if (mb_strlen($reason) < WCC_VOID_REASON_MIN) {
        return $no('need_reason');
    }

    $chk = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ?');
    $chk->execute([$ticketId]);
    $prior = $chk->fetchColumn();
    if ($prior === false) {
        return $no('not_found');
    }
    $priorStatus = strtoupper(trim((string)$prior));
    if ($priorStatus === 'CLOSED') {
        return $no('closed');   /* a finished repair is a record of work somebody did */
    }
    if ($priorStatus === 'VOIDED') {
        return ['ok' => true, 'already' => true, 'error' => null];
    }

    $upd = $pdo->prepare("UPDATE active_tickets
                             SET status = 'VOIDED', voided_by = ?, voided_at = NOW(), void_reason = ?
                           WHERE ticket_id = ? AND COALESCE(status, '') NOT IN ('CLOSED', 'VOIDED')");
    $upd->execute([$by, $reason, $ticketId]);
    if ($upd->rowCount() < 1) {
        /* Race: somebody closed or voided it between the read and the write. */
        return ['ok' => true, 'already' => true, 'error' => null];
    }

    wcc_audit_log(
        'ticket.void',
        'active_tickets',
        $ticketId,
        ['status' => $priorStatus],
        ['status' => 'VOIDED', 'voided_by' => $by, 'void_reason' => $reason],
        'Voided - no longer to be worked'
    );
    require_once __DIR__ . '/ticket_draft.php';
    wcc_ticket_draft_drop($pdo, $ticketId);   /* DR-12: a voided ticket keeps nobody's draft */
    return ['ok' => true, 'already' => false, 'error' => null];
}

/**
 * How a refusal of wcc_ticket_void() is answered.
 * @return array{0:int, 1:string}  HTTP code, text key
 */
function wcc_ticket_void_refusal(string $error): array
{
    return match ($error) {
        'not_found'   => [404, 'ticket.not_found'],
        'closed'      => [409, 'ticket.void_closed_refused'],
        'need_reason' => [422, 'ticket.void_need_reason'],
        default       => [422, 'ticket.invalid_or_missing_id'],
    };
}

/** OP-66: the bell - the reporter and the person in charge; the one who voided it is the actor, never told. Never throws. */
function wcc_ticket_void_announce(PDO $pdo, string $ticketId, string $by, string $reason): void
{
    require_once __DIR__ . '/ticket_notify.php';
    wcc_ticket_notify($pdo, 'voided', $ticketId, (int)($_SESSION['user_id'] ?? 0), 'ticket_voided',
        ['key' => 'notify.ticket.voided', 'vars' => ['id' => $ticketId, 'by' => wcc_resolve_badge_to_name($by), 'reason' => $reason]],
        '/_rpt/history.php', 'warning');
}
