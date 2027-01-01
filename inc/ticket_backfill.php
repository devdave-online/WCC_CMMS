<?php
/**
 * A repair entry that starts before its ticket was reported (OP-71, David 2026-10-21).
 *
 * It used to be refused. Now it is accepted in one of two ways, each with a short reason (Q6, Q7):
 *   - 'correct_report': the ticket's report time was wrong; it is moved to the start (audited, old -> new);
 *   - 'backfill': the report time stays; the entry and its ticket are flagged as a backfill, shown with a badge
 *     (Q2, Q3) and left out of MTTA only (Q4, inc/kpi.php).
 * Anyone who may take over may do either (Q8): the doors already require it.
 *
 * How far back: a site setting (Ticket workflow card, manage_settings) with a per-machine override (Q5):
 *   'none'       no limit (the default - a machine's first ticket has nothing before it anyway);
 *   'prev_close' not before the machine's previous closed ticket: the latest closed_at among the machine's other
 *                CLOSED tickets that is not later than this ticket's report moment, so overlapping tickets never
 *                block each other. A machine with no earlier closed ticket has no limit.
 * Tickets only. The same decision is used by the take-over form, the one-pass form and REST v1; the app reads the
 * site setting and the machine's override from REST v1 (/equipment) to apply it offline.
 *
 * Request fields: backfill_mode ('correct_report' | 'backfill'), backfill_reason (1-200 characters).
 * No side effects on include.
 */

require_once __DIR__ . '/i18n.php';   /* __() for the refusals */
require_once __DIR__ . '/ticket_report_floor.php';

const WCC_START_LIMIT_KEY     = 'ticket_start_limit';
const WCC_START_LIMITS        = ['none', 'prev_close'];
const WCC_START_LIMIT_DEFAULT = 'none';
const WCC_BACKFILL_MODES      = ['correct_report', 'backfill'];
const WCC_BACKFILL_REASON_MAX = 200;

/** The site setting: 'none' or 'prev_close'. An unknown stored value reads as the default. */
function wcc_start_limit_site(PDO $pdo): string
{
    $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $st->execute([WCC_START_LIMIT_KEY]);
    $v = $st->fetchColumn();
    return is_string($v) && in_array($v, WCC_START_LIMITS, true) ? $v : WCC_START_LIMIT_DEFAULT;
}

/**
 * Store the site setting; audited old -> new. An unknown value is refused, never rounded.
 *
 * @throws InvalidArgumentException
 */
function wcc_start_limit_set_site(PDO $pdo, $value): string
{
    $v = is_string($value) ? trim($value) : '';
    if (!in_array($v, WCC_START_LIMITS, true)) {
        throw new InvalidArgumentException('unknown start limit');
    }
    $old = wcc_start_limit_site($pdo);
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'Tickets\', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([WCC_START_LIMIT_KEY, $v]);
    if ($old !== $v) {
        require_once __DIR__ . '/audit.php';
        wcc_audit_log('settings.ticket_start_limit', 'app_settings', WCC_START_LIMIT_KEY, ['value' => $old], ['value' => $v], 'Repair start limit');
    }
    return $v;
}

/**
 * A machine's override and the limit that applies to it.
 *
 * @return array{override:?string, effective:string}
 */
function wcc_start_limit_machine(PDO $pdo, int $equipId): array
{
    $st = $pdo->prepare('SELECT start_limit FROM equipment WHERE equip_id = ?');
    $st->execute([$equipId]);
    $o = $st->fetchColumn();
    $override = is_string($o) && in_array($o, WCC_START_LIMITS, true) ? $o : null;
    return ['override' => $override, 'effective' => $override ?? wcc_start_limit_site($pdo)];
}

/**
 * Set or clear (null / '') a machine's override; audited old -> new.
 *
 * @throws InvalidArgumentException
 */
function wcc_start_limit_set_machine(PDO $pdo, int $equipId, $value): ?string
{
    $v = is_string($value) ? trim($value) : '';
    if ($v !== '' && !in_array($v, WCC_START_LIMITS, true)) {
        throw new InvalidArgumentException('unknown start limit');
    }
    $new = $v === '' ? null : $v;
    $old = wcc_start_limit_machine($pdo, $equipId)['override'];
    $pdo->prepare('UPDATE equipment SET start_limit = ? WHERE equip_id = ?')->execute([$new, $equipId]);
    if ($old !== $new) {
        require_once __DIR__ . '/audit.php';
        wcc_audit_log('equipment.start_limit', 'equipment', (string)$equipId, ['start_limit' => $old], ['start_limit' => $new], 'Repair start limit');
    }
    return $new;
}

/**
 * The machine's previous close for a ticket reported at $reportTs: the latest closed_at among the machine's other
 * CLOSED tickets that is not later than the report moment. Null when there is none.
 *
 * @return array{ticket_id:string, closed_at:string}|null
 */
function wcc_previous_close(PDO $pdo, int $equipId, ?string $ticketId, int $reportTs): ?array
{
    $st = $pdo->prepare("SELECT ticket_id, closed_at FROM active_tickets
                          WHERE equip_id = ? AND status = 'CLOSED' AND closed_at IS NOT NULL
                            AND closed_at <= ? AND ticket_id <> ?
                          ORDER BY closed_at DESC LIMIT 1");
    $st->execute([$equipId, date('Y-m-d H:i:s', $reportTs), (string)$ticketId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? ['ticket_id' => (string)$row['ticket_id'], 'closed_at' => (string)$row['closed_at']] : null;
}

/**
 * Decide a repair start against the report moment. Call only when wcc_action_starts_before_report() is true.
 *
 * @param array{ticket_id?:?string, equip_id:int|string, report_date:?string, report_time:?string} $ticket
 * @param array<string, mixed> $input the request body (backfill_mode, backfill_reason)
 * @return array{ok:true, mode:string, reason:string}
 *       | array{ok:false, code:string, message:string, previous?:array{ticket_id:string, closed_at:string}}
 */
function wcc_backfill_decide(PDO $pdo, array $ticket, string $start, array $input): array
{
    $reportTs = (int)wcc_ticket_reported_ts($ticket['report_date'] ?? null, $ticket['report_time'] ?? null);
    $startTs  = (int)strtotime($start);
    $equipId  = (int)($ticket['equip_id'] ?? 0);

    if ($equipId > 0 && wcc_start_limit_machine($pdo, $equipId)['effective'] === 'prev_close') {
        $prev = wcc_previous_close($pdo, $equipId, $ticket['ticket_id'] ?? null, $reportTs);
        if ($prev !== null && intdiv($startTs, 60) < intdiv((int)strtotime((string)$prev['closed_at']), 60)) {
            return ['ok' => false, 'code' => 'before_previous_close', 'previous' => $prev,
                    'message' => __('ticket.backfill.before_previous_close', [
                        'ticket' => $prev['ticket_id'], 'closed' => date('Y-m-d H:i', (int)strtotime((string)$prev['closed_at']))])];
        }
    }

    $mode = is_string($input['backfill_mode'] ?? null) ? trim((string)$input['backfill_mode']) : '';
    if (!in_array($mode, WCC_BACKFILL_MODES, true)) {
        return ['ok' => false, 'code' => 'backfill_mode_required',
                'message' => __('ticket.backfill.choose', [
                    'start' => date('Y-m-d H:i', $startTs), 'reported' => date('Y-m-d H:i', $reportTs)])];
    }
    $reason = is_string($input['backfill_reason'] ?? null) ? trim((string)$input['backfill_reason']) : '';
    if ($reason === '' || mb_strlen($reason) > WCC_BACKFILL_REASON_MAX) {
        return ['ok' => false, 'code' => 'backfill_reason_required',
                'message' => __('ticket.backfill.reason_required', ['max' => WCC_BACKFILL_REASON_MAX])];
    }
    return ['ok' => true, 'mode' => $mode, 'reason' => $reason];
}

/**
 * Move an existing ticket's report moment to the start minute (the 'correct_report' path); audited old -> new.
 * The caller has decided it (wcc_backfill_decide) and holds the ticket row.
 */
function wcc_backfill_correct_report(PDO $pdo, string $ticketId, array $ticket, string $start, string $reason): void
{
    $ts = (int)strtotime($start);
    $newDate = date('Y-m-d', $ts);
    $newTime = date('H:i:00', $ts);
    $pdo->prepare('UPDATE active_tickets SET report_date = ?, report_time = ? WHERE ticket_id = ?')
        ->execute([$newDate, $newTime, $ticketId]);
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('ticket.report_time_corrected', 'active_tickets', $ticketId,
        ['report_date' => $ticket['report_date'] ?? null, 'report_time' => $ticket['report_time'] ?? null],
        ['report_date' => $newDate, 'report_time' => $newTime, 'reason' => $reason],
        'Report time corrected to the repair start');
}

/** Flag a ticket as holding a backfilled entry (the 'backfill' path); audited with the reason. */
function wcc_backfill_flag_ticket(PDO $pdo, string $ticketId, int $actionId, string $reason): void
{
    $pdo->prepare('UPDATE active_tickets SET backfill = 1 WHERE ticket_id = ?')->execute([$ticketId]);
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('ticket.backfill', 'active_tickets', $ticketId, null, ['action_id' => $actionId, 'reason' => $reason],
        'Repair entry starts before the report');
}

/**
 * REST v1 equipment rows with what the app needs to apply the rule offline (CA-30): start_limit (the machine's
 * override, null = the site setting, as stored), start_limit_effective, and last_close - the machine's latest CLOSED
 * ticket {ticket_id, closed_at} or null. One query for the whole page of rows.
 *
 * @param list<array<string, mixed>> $items
 * @return list<array<string, mixed>>
 */
function wcc_start_limit_decorate(PDO $pdo, array $items): array
{
    if ($items === []) {
        return $items;
    }
    $site = wcc_start_limit_site($pdo);
    $ids = array_values(array_unique(array_map(static fn(array $r): int => (int)($r['equip_id'] ?? 0), $items)));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT t.equip_id, t.ticket_id, t.closed_at FROM active_tickets t
                           JOIN (SELECT equip_id, MAX(closed_at) AS mc FROM active_tickets
                                  WHERE status = 'CLOSED' AND closed_at IS NOT NULL AND equip_id IN ($in) GROUP BY equip_id) m
                             ON m.equip_id = t.equip_id AND m.mc = t.closed_at
                          WHERE t.status = 'CLOSED'
                          ORDER BY t.ticket_id");
    $st->execute($ids);
    $last = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $last[(int)$r['equip_id']] = ['ticket_id' => (string)$r['ticket_id'], 'closed_at' => (string)$r['closed_at']];
    }
    foreach ($items as &$it) {
        $o = $it['start_limit'] ?? null;
        $o = is_string($o) && in_array($o, WCC_START_LIMITS, true) ? $o : null;
        $it['start_limit'] = $o;
        $it['start_limit_effective'] = $o ?? $site;
        $it['last_close'] = $last[(int)($it['equip_id'] ?? 0)] ?? null;
    }
    unset($it);
    return $items;
}

/**
 * The refusal as the JSON the doors answer: 422, the message, and a code the app branches on.
 *
 * @param array{code:string, message:string, previous?:array{ticket_id:string, closed_at:string}} $d
 * @return array<string, mixed>
 */
function wcc_backfill_refusal_body(array $d): array
{
    $body = ['status' => 'error', 'code' => $d['code'], 'message' => $d['message']];
    if (isset($d['previous'])) {
        $body['previous_close'] = $d['previous'];
    }
    return $body;
}
