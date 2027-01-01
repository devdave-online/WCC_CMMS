<?php
/**
 * Putting a ticket on hold - one writer for both doors (OP-64, David 2026-10-22).
 *
 *   api/submit_hold.php        the quick button: only the reason and the explanation
 *   api/submit_takeover.php    the take-over form's third choice (action_type 'hold'): the work so far is saved as an
 *                              entry first, then the ticket is held - in one transaction
 *
 * Rules:
 *  - any ticket that is not CLOSED or VOIDED may be held, in every workflow mode (an untouched OPEN ticket too, and a
 *    stranded one in mode 1); the permission is hold_tickets;
 *  - the reason is one of the five below (422 otherwise); the stored value is the English text, which every reader
 *    already maps to its key (the marker text, inc/kpi.php and the phone app use it), so it shows translated;
 *  - the explanation is required and at most WCC_HOLD_EXPLANATION_MAX characters;
 *  - holding a ticket that is already on hold is a reason update: a new marker with the new reason, the status stays
 *    HOLD and the hold still counts from when it began (inc/kpi.php merges the waiting that follows each marker).
 *
 * The caller owns the transaction: wcc_ticket_hold_lock() inside it, then wcc_ticket_hold_write(), commit, then
 * wcc_ticket_hold_announce(). Nothing here echoes, sends a header or exits.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/techident.php';

/** stored value => its text key (ticket.hold.*) */
const WCC_HOLD_REASONS = [
    'Waiting for Parts'                => 'ticket.hold.waiting_parts',
    'Waiting for External Vendor'      => 'ticket.hold.waiting_vendor',
    'Waiting for Production Clearance' => 'ticket.hold.waiting_production',
    'End of Shift / Handover'          => 'ticket.hold.end_of_shift',
    'Other'                            => 'ticket.hold.other',
];
const WCC_HOLD_EXPLANATION_MAX = 1000;

/** The stored reason for what a client sent - the English text in any case, or its key or the key's last part - or null. */
function wcc_ticket_hold_reason(mixed $raw): ?string
{
    if (!is_string($raw)) {
        return null;
    }
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    foreach (WCC_HOLD_REASONS as $stored => $key) {
        if (strcasecmp($raw, $stored) === 0 || $raw === $key || $raw === substr($key, strlen('ticket.hold.'))) {
            return $stored;
        }
    }
    return null;
}

/** The reason in the reader's language; a value from before the list was enforced is shown as it was stored. */
function wcc_ticket_hold_reason_label(string $stored): string
{
    return isset(WCC_HOLD_REASONS[$stored]) ? __(WCC_HOLD_REASONS[$stored]) : $stored;
}

/**
 * The latest hold among a ticket's entries, oldest first, read back from the marker wcc_ticket_hold_write() leaves: when it
 * began and why; null without one. The stored text stays as written (inc/kpi.php recognises the marker by it).
 * @param list<array<string,mixed>> $acts
 * @return array{since:string, reason:string, explanation:string, parsed:bool}|null
 */
function wcc_ticket_hold_info(array $acts): ?array
{
    require_once __DIR__ . '/kpi.php';   /* wcc_kpi_is_hold_marker() */
    $rev = array_reverse($acts);
    foreach ($rev as $i => $act) {
        if (!wcc_kpi_is_hold_marker($act)) {
            continue;
        }
        /* OP-64: a hold on a held ticket changes the reason; the hold still began at the first marker of that run */
        $since = (string)($act['timestamp_logged'] ?? '');
        for ($j = $i + 1; $j < count($rev) && wcc_kpi_is_hold_marker($rev[$j]); $j++) { $since = (string)($rev[$j]['timestamp_logged'] ?? $since); }
        $txt = (string)($act['action_taken'] ?? '');
        $reason = preg_match('/^Reason:[ \t]*(.*)$/mu', $txt, $m) === 1 ? trim((string)$m[1]) : '';
        $explanation = preg_match('/^Explanation:[ \t]*(.*)\z/msu', $txt, $m) === 1 ? trim((string)$m[1]) : '';
        return ['since' => $since, 'reason' => $reason, 'explanation' => $explanation,
                'parsed' => $reason !== '' || $explanation !== ''];
    }
    return null;
}

/**
 * Check a hold request's reason and explanation.
 * @return array{ok:bool, reason:?string, explanation:?string, message:?string}  message: why it is refused (422)
 */
function wcc_ticket_hold_input(mixed $reason, mixed $explanation): array
{
    $r = wcc_ticket_hold_reason($reason);
    if ($r === null) {
        return ['ok' => false, 'reason' => null, 'explanation' => null, 'message' => __('ticket.hold_reason_invalid')];
    }
    $e = is_string($explanation) ? trim($explanation) : '';
    if ($e === '') {
        return ['ok' => false, 'reason' => $r, 'explanation' => null, 'message' => __('ticket.hold_explain')];
    }
    if (mb_strlen($e) > WCC_HOLD_EXPLANATION_MAX) {
        return ['ok' => false, 'reason' => $r, 'explanation' => null,
                'message' => __('ticket.hold_explain_too_long', ['max' => WCC_HOLD_EXPLANATION_MAX])];
    }
    return ['ok' => true, 'reason' => $r, 'explanation' => $e, 'message' => null];
}

/**
 * Lock the ticket's row for the hold (call inside the caller's transaction) and say whether it may be held.
 * @return array{status:?string, refusal:?array{0:int,1:string}}  refusal: [HTTP code, text key]
 */
function wcc_ticket_hold_lock(PDO $pdo, string $ticketId): array
{
    $st = $pdo->prepare('SELECT status FROM active_tickets WHERE ticket_id = ? FOR UPDATE');
    $st->execute([$ticketId]);
    $status = $st->fetchColumn();
    if ($status === false) {
        return ['status' => null, 'refusal' => [404, 'ticket.not_found']];
    }
    $status = strtoupper((string)$status);
    if ($status === 'VOIDED') {   /* holding it used to un-void it (2026-10-12) */
        return ['status' => $status, 'refusal' => [409, 'ticket.is_voided']];
    }
    if ($status === 'CLOSED') {
        return ['status' => $status, 'refusal' => [409, 'ticket.already_closed']];
    }
    return ['status' => $status, 'refusal' => null];
}

/** The marker's text - the shape inc/kpi.php wcc_kpi_is_hold_marker() and the Active Tickets page read back. */
function wcc_ticket_hold_text(string $reason, string $explanation): string
{
    return "\u{23F8}\u{FE0F} PLACED ON HOLD\nReason: $reason\nExplanation: $explanation";
}

/**
 * Put the ticket on hold: status HOLD and a zero-minute marker entry (start = end = now), so the waiting that follows
 * it is named in the timeline without adding hands-on time. The caller holds the row lock from wcc_ticket_hold_lock().
 */
/**
 * X-09 (David 2026-10-22): a hold the phone queued ($ca, inc/client_actions.php) is marked when it was made and
 * carries its action id; one that arrives after the ticket was closed or voided ($after 'closed' / 'voided'), or that
 * was made before a newer entry ('superseded', Q3), is kept as a marked marker only - the status is not touched (Q1, Q5).
 * @param array{id:string, made_at:string}|null $ca
 */
function wcc_ticket_hold_write(PDO $pdo, string $ticketId, string $reason, string $explanation, ?array $ca = null, ?string $after = null): void
{
    if ($after === null) {
        $pdo->prepare("UPDATE active_tickets SET status = 'HOLD' WHERE ticket_id = ? AND status NOT IN ('CLOSED', 'VOIDED')")
            ->execute([$ticketId]);
    }
    $at = $ca !== null ? (string)$ca['made_at'] : date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO ticket_actions (ticket_id, tech_name, tech_user_id, action_start, action_end, fault_type,
                                               root_cause, action_taken, parts_used, escalated_to, made_at, client_action_id, after_state)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$ticketId, wcc_tech_name(), wcc_tech_user_id(), $at, $at, 'Other', 'On Hold',
                   wcc_ticket_hold_text($reason, $explanation), 'None', 'None', $ca['made_at'] ?? null, $ca['id'] ?? null, $after]);
}

/** The bell after the commit: the people a hold concerns (inc/ticket_notify.php), never the one who held it. */
function wcc_ticket_hold_announce(PDO $pdo, string $ticketId, string $reason, bool $reasonUpdate): void
{
    require_once __DIR__ . '/ticket_notify.php';
    $by = wcc_resolve_badge_to_name(wcc_tech_name());   /* the name, not the badge (2026-10-15) */
    $msg = ['key' => $reasonUpdate ? 'notify.ticket.hold_changed' : 'notify.ticket.hold',
            'vars' => ['id' => $ticketId, 'by' => $by,
                       'reason' => isset(WCC_HOLD_REASONS[$reason]) ? ['t' => WCC_HOLD_REASONS[$reason]] : $reason]];   /* OP-72 */
    wcc_ticket_notify($pdo, 'hold', $ticketId, (int)($_SESSION['user_id'] ?? 0), 'ticket_hold', $msg, '/_maint/active_tickets.php', 'warning');
}
