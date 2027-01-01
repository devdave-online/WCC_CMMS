<?php
/**
 * Closing a ticket - everything that has to happen, in one place.
 *
 * There used to be exactly one way a ticket reached CLOSED: a supervisor signed it off in
 * api/submit_closeout.php. From 2026-09-22 there are two, because in the two-pass workflow a
 * technician pressing Finish archives the ticket outright (see inc/ticket_workflow.php).
 *
 * A close is not one UPDATE. It is a status, a name, a timestamp, an audit row and a
 * notification, and if the second path had been written as a second copy of that list the two
 * would have drifted - one of them quietly not notifying, or not audited, and history would hold
 * two kinds of closed ticket that are not the same kind of record. So both call this.
 *
 * Everything here was lifted from api/submit_closeout.php, including its defensive catch for
 * half-migrated installs missing closed_at/closed_by. The one behaviour that stayed behind is
 * that endpoint's HTTP plumbing.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/techident.php';

/**
 * Close a ticket and fire everything a close fires.
 *
 * Idempotent on purpose: closing an already-closed ticket reports 'already' and does NOT
 * re-notify or re-audit. A second bell for the same event is noise, and a second audit row is a
 * lie about how many times it happened.
 *
 * @param string  $closedBy      display name (wcc_tech_name()), never a raw username
 * @param ?string $effectiveness supervisor's rating, or null when the workflow has no sign-off
 * @param string  $auditNote     what kind of close this was, for the audit trail
 * @param ?string $closedAt      when the close was made, 'Y-m-d H:i:s' on the database clock: a close the phone queued
 *                               offline is stamped when it was made (X-09 Q4); null = now
 *
 * @return array{ok:bool, already:bool, error:?string}
 */
function wcc_ticket_close(PDO $pdo, string $ticketId, string $closedBy,
                          ?string $effectiveness, string $auditNote, ?string $closedAt = null): array
{
    $chk = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ?');
    $chk->execute([$ticketId]);
    $priorStatus = $chk->fetchColumn();

    if ($priorStatus === false) {
        return ['ok' => false, 'already' => false, 'error' => 'not_found'];
    }
    $prior = strtoupper(trim((string)$priorStatus));
    if ($prior === 'CLOSED') {
        return ['ok' => true, 'already' => true, 'error' => null];
    }
    if ($prior === 'VOIDED') {
        /* A voided ticket is a disposal decision someone made and signed their name to.
           Closing it afterwards would overwrite that record with a repair that never happened. */
        return ['ok' => false, 'already' => false, 'error' => 'voided'];
    }

    $sql = "UPDATE active_tickets SET status = 'CLOSED', closed_by = ?, closed_at = COALESCE(?, NOW())
            WHERE ticket_id = ? AND status NOT IN ('CLOSED', 'VOIDED')";
    try {
        $stmtUpdate = $pdo->prepare($sql);
        $stmtUpdate->execute([$closedBy, $closedAt, $ticketId]);
    } catch (PDOException $eCol) {
        /* Self-heal missing columns on half-migrated installs (carried over from closeout) */
        if (str_contains($eCol->getMessage(), 'closed_at')) {
            try { $pdo->exec('ALTER TABLE active_tickets ADD COLUMN closed_at TIMESTAMP NULL DEFAULT NULL'); } catch (Throwable $eIgn) {}
        }
        if (str_contains($eCol->getMessage(), 'closed_by')) {
            try { $pdo->exec("ALTER TABLE active_tickets ADD COLUMN closed_by VARCHAR(255) DEFAULT 'Unknown'"); } catch (Throwable $eIgn) {}
        }
        $stmtUpdate = $pdo->prepare($sql);
        $stmtUpdate->execute([$closedBy, $closedAt, $ticketId]);
    }
    require_once __DIR__ . '/ticket_draft.php';
    wcc_ticket_draft_drop($pdo, $ticketId);   /* DR-12: a closed ticket keeps nobody's draft */

    /**
     * Repair effectiveness rides on the last action row, not on the ticket - there is no such
     * column on active_tickets, and a second UPDATE against one failed silently on every closeout
     * until 2026-09-11. Every reader already resolves it from ticket_actions.
     */
    if ($effectiveness !== null && $effectiveness !== '') {
        try {
            $pdo->prepare('UPDATE ticket_actions SET repair_effectiveness = ?
                            WHERE ticket_id = ? ORDER BY action_id DESC LIMIT 1')
                ->execute([$effectiveness, $ticketId]);
        } catch (Throwable $eIgn) {
            error_log('[WCC ticket_close] could not record repair_effectiveness for ' . $ticketId
                    . ': ' . $eIgn->getMessage());
        }
    }

    if ($stmtUpdate->rowCount() < 1) {
        /* Race: another session closed it between the pre-check and the update. */
        return ['ok' => true, 'already' => true, 'error' => null];
    }

    wcc_audit_log(
        'ticket.close',
        'active_tickets',
        $ticketId,
        ['status' => $prior],
        ['status' => 'CLOSED', 'closed_by' => $closedBy] + ($closedAt !== null ? ['closed_at' => $closedAt] : []),
        $auditNote
    );

    wcc_ticket_close_announce($pdo, $ticketId, $closedBy, $auditNote);

    return ['ok' => true, 'already' => false, 'error' => null];
}

/**
 * X-09 Q4 (David 2026-10-22): a second sign-off of a ticket that is already closed - or a sign-off the phone queued that
 * arrives after the ticket was voided ($after 'voided', Q1) - is kept in the ticket's history as "also signed off by",
 * never as a second close: the status, the close time, who closed it and the rating stay. One per person: the person who
 * closed it, or who is already recorded, adds nothing (a resend). Written directly, not through wcc_audit_log(), which
 * swallows its errors - this row IS the record. Rings nobody here (Q5); the late-entry bell, inc/client_action_bell.php, covers it.
 * @param array{id:string, made_at:string}|null $ca  the phone's queued action (inc/client_actions.php), null on the PC
 * @return bool  whether it was recorded
 */
function wcc_ticket_signoff_also(PDO $pdo, string $ticketId, string $by, ?string $effectiveness, ?array $ca, string $after): bool
{
    $st = $pdo->prepare('SELECT closed_by FROM active_tickets WHERE ticket_id = ?');
    $st->execute([$ticketId]);
    $closer = $st->fetchColumn();
    if ($after === 'closed' && is_string($closer) && strcasecmp(trim($closer), trim($by)) === 0) {
        return false;
    }
    $dup = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'ticket.signoff_also' AND entity_type = 'active_tickets'
                            AND entity_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.by')) = ?");
    $dup->execute([$ticketId, $by]);
    if ((int)$dup->fetchColumn() > 0) {
        return false;
    }
    $pdo->prepare('INSERT INTO audit_log (actor_user_id, action, entity_type, entity_id, after_json, notes) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$_SESSION['user_id'] ?? null, 'ticket.signoff_also', 'active_tickets', $ticketId,
                   json_encode(['by' => $by, 'made_at' => $ca['made_at'] ?? null, 'effectiveness' => $effectiveness,
                                'after_state' => $after, 'client_action_id' => $ca['id'] ?? null], JSON_UNESCAPED_UNICODE),
                   'also signed off by']);
    return true;
}

/**
 * The bell and the ladder. Split out so a failure to announce a close can never undo one -
 * the ticket is already closed by the time this runs, and staying closed matters more than
 * telling anyone about it. $bell false: the caller rings its own bell (Quick Resolve's
 * "closed with Quick Resolve"), so only the ladder is left to do here.
 */
function wcc_ticket_close_announce(PDO $pdo, string $ticketId, string $closedBy,
                                   string $auditNote, bool $bell = true): void
{
    if ($bell) try {
        /* OP-72: how it was closed, as a text key where it is one of the known ways */
        if ($auditNote === 'Supervisor sign-off') {
            $how = ['t' => 'notify.how.signoff'];
        } elseif (preg_match('/^Finished by technician \((\d)-pass workflow\)$/', $auditNote, $hm) === 1) {
            $how = ['t' => 'notify.how.finished', 'v' => ['n' => $hm[1]]];
        } elseif ($auditNote === 'REST v1 close') {
            $how = ['t' => 'notify.how.rest'];
        } elseif ($auditNote === 'logged complete') {
            $how = ['t' => 'notify.how.logged'];
        } else {
            $how = $auditNote;
        }
        $msg = ['key' => 'notify.ticket.closed', 'vars' => ['id' => $ticketId, 'how' => $how, 'by' => wcc_resolve_badge_to_name($closedBy)]];
        /* OP-66: the reporter and the person in charge, never the one who closed it */
        require_once __DIR__ . '/ticket_notify.php';
        wcc_ticket_notify($pdo, 'closed', $ticketId, (int)($_SESSION['user_id'] ?? 0), 'ticket_closed', $msg, '/_rpt/history.php', 'success');
    } catch (Throwable $e) {
        error_log('[WCC ticket_close] notify failed for ' . $ticketId . ': ' . $e->getMessage());
    }

    /* the proficiency ladder of everyone who worked it. Same contract as the bell: it logs, never throws,
       and the next refresh of each person (their ladder page, or scripts/pcm_rebuild_ladder.php) repairs anything
       it missed - there is no nightly job unless the site schedules that script. */
    require_once __DIR__ . '/pcm_experience.php';
    pcm_experience_after_ticket($pdo, $ticketId);
}
