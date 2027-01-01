<?php
/**
 * Who hears about a ticket (OP-66, David 2026-10-21: "build it as suggested").
 *
 * Every ticket event used to go to everyone holding a permission: a new ticket to every account that may take
 * tickets over (about 154 here), a hold or an escalation to everyone who may take over or sign off (about 400), a
 * close or a void to everyone who may see the history or the statistics (about 400). Each event now goes to the
 * people it concerns:
 *
 *   new         the person in charge + the technicians of the machine's workshop + its supervisors
 *   finished    the reporter + the person in charge          (worked, now waiting for the sign-off)
 *   escalated   the person it is escalated to + the supervisors
 *   hold        the reporter + the person in charge + the supervisors + the person it stands escalated to (OP-66 gap)
 *   resumed     the reporter + the person in charge + the supervisors   (worked again after a hold)
 *   closed      the reporter + the person in charge
 *   voided      the reporter + the person in charge
 *   report_added  the reporter + the person in charge + the person it stands escalated to   (reported again, OP-104)
 * and never the person who did it (rule 7) - so the one who voids, always the actor, is never told.
 * That table is the DEFAULT since OP-66: a site changes it per event on the Notifications page (inc/notify_events.php).
 *
 *  - "the supervisors" (rule 8a): the Accountable person - primary, in force today - in People & Competence →
 *    Responsibilities for the machine's line and for its workshop.
 *  - "the technicians of the workshop": active accounts that may take tickets over whose workshop is the machine's.
 *    While a workshop has none on record - users.workshop_id is empty for every technician until a site fills it in -
 *    a new ticket goes to every account that may take tickets over, as before, or it could reach nobody at all.
 *  - the reporter (announced_by), the person in charge (pic) and an escalation target are stored as text: a badge, a
 *    username or a name. A text that matches no active account, or more than one, notifies nobody - never a guess.
 *  - the RACI notice (inc/pcm_resp.php pcm_raci_ticket_raised) still tells the Informed of the machine's scopes, and
 *    skips whoever this notice already reached.
 *
 *   wcc_ticket_notify($pdo, $event, $ticketId, $actor, $type, $message, $link, $severity, $escalatedTo)
 *       sends it; returns who was told (never throws - telling people is not the ticket)
 *   wcc_ticket_audience(...)          who an event reaches, without sending anything
 *   wcc_ticket_person_id($pdo, $text) the one active account a stored badge / username / name names, or null
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/pcm_resp.php';   /* pcm_resp_rows(); pcm_holders_of() through pcm_skills.php */

const WCC_TICKET_EVENTS = ['new', 'finished', 'escalated', 'hold', 'resumed', 'closed', 'voided', 'report_added'];

/** The one active account a stored badge, username or name names - in that order - or null when none or several do. */
function wcc_ticket_person_id(PDO $pdo, string $text): ?int
{
    $text = trim($text);
    if ($text === '' || strcasecmp($text, 'None') === 0) {
        return null;
    }
    foreach (['badge_number', 'username', 'full_name'] as $col) {
        $st = $pdo->prepare("SELECT user_id FROM users WHERE status = 'active' AND $col = ? LIMIT 2");
        $st->execute([$text]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) {
            return (int)$ids[0];
        }
        if (count($ids) > 1) {
            return null;   /* two accounts answer to it: telling the wrong one is worse than telling none */
        }
    }
    return null;
}

/**
 * The machine's workshop and line: its own workshop, else its line's.
 * @return array{0:?int, 1:?int} [workshop_id, line_id]
 */
function wcc_ticket_place(PDO $pdo, int $equipId): array
{
    $st = $pdo->prepare('SELECT COALESCE(e.workshop_id, l.workshop_id) AS ws, e.line_id FROM equipment e
                           LEFT JOIN production_lines l ON l.line_id = e.line_id WHERE e.equip_id = ?');
    $st->execute([$equipId]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [isset($r['ws']) ? (int)$r['ws'] : null, isset($r['line_id']) ? (int)$r['line_id'] : null];
}

/**
 * The supervisors of a machine's place: the primary Accountable, in force today, for its line and for its workshop.
 * @return list<int>
 */
function wcc_ticket_supervisors(PDO $pdo, int $equipId): array
{
    [$ws, $line] = wcc_ticket_place($pdo, $equipId);
    $out = [];
    foreach ([['line', $line], ['workshop', $ws]] as [$type, $ref]) {
        if ($ref === null) {
            continue;
        }
        foreach (pcm_resp_rows($pdo, $type, (string)$ref, null, true) as $r) {
            if ($r['raci'] === 'A' && (int)$r['is_backup'] === 0) {
                $out[(int)$r['user_id']] = true;
            }
        }
    }
    return array_keys($out);
}

/**
 * The technicians of a machine's workshop: active accounts that may take tickets over and belong to it; every such
 * account while the workshop has none on record.
 * @return list<int>
 */
function wcc_ticket_technicians(PDO $pdo, int $equipId): array
{
    [$ws] = wcc_ticket_place($pdo, $equipId);
    $holders = pcm_holders_of($pdo, 'takeover_tickets');
    $mine = $ws === null ? [] : array_keys(array_filter($holders, static fn(array $h): bool => $h['workshop_id'] === $ws));
    return $mine !== [] ? $mine : array_keys($holders);
}

/**
 * Who an event on a ticket reaches - active accounts only, never the actor.
 * @return list<int>
 */
function wcc_ticket_audience(PDO $pdo, string $event, string $ticketId, int $actor, string $escalatedTo = ''): array
{
    if (!in_array($event, WCC_TICKET_EVENTS, true)) {
        throw new InvalidArgumentException('unknown ticket event: ' . $event);
    }
    $st = $pdo->prepare('SELECT equip_id, announced_by, pic FROM active_tickets WHERE ticket_id = ?');
    $st->execute([$ticketId]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) {
        return [];
    }
    $equipId = (int)$t['equip_id'];
    /* OP-66 (David 2026-10-22): which groups an event reaches is the site's choice on the Notifications page
       (inc/notify_events.php, default = the table above, plus the escalation target on a hold); this function supplies
       the people each group names on this ticket. Each is looked up only when the event uses it. */
    $from = [
        'reporter'             => static fn(): array => [wcc_ticket_person_id($pdo, (string)($t['announced_by'] ?? ''))],
        'pic'                  => static fn(): array => [wcc_ticket_person_id($pdo, (string)($t['pic'] ?? ''))],
        'escalation_target'    => static fn(): array => [wcc_ticket_person_id($pdo, $escalatedTo !== '' ? $escalatedTo : wcc_ticket_escalated_to($pdo, $ticketId))],
        'workshop_technicians' => static fn(): array => wcc_ticket_technicians($pdo, $equipId),
        'supervisors'          => static fn(): array => wcc_ticket_supervisors($pdo, $equipId),
    ];
    require_once __DIR__ . '/notify_events.php';
    return wcc_notify_audience($pdo, 'ticket.' . $event, $from, $actor);
}

/**
 * Whom the ticket stands escalated to: the target of its latest real work entry (a hold marker is not work), or '' when
 * that entry escalated to nobody - a take-over after an escalation ends it.
 */
function wcc_ticket_escalated_to(PDO $pdo, string $ticketId): string
{
    require_once __DIR__ . '/kpi.php';
    $st = $pdo->prepare('SELECT root_cause, action_taken, escalated_to FROM ticket_actions WHERE ticket_id = ? ORDER BY action_id DESC LIMIT 20');
    $st->execute([$ticketId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if (wcc_kpi_is_hold_marker($a)) {
            continue;
        }
        $to = trim((string)($a['escalated_to'] ?? ''));
        return strcasecmp($to, 'None') === 0 ? '' : $to;
    }
    return '';
}

/**
 * Tell the people an event on a ticket concerns. Returns who was told. Never throws: a failure is logged and the
 * ticket carries on.
 * @return list<int>
 */
function wcc_ticket_notify(PDO $pdo, string $event, string $ticketId, int $actor, string $type, string|array $message,
                           string $link, string $severity, string $escalatedTo = '', array $skip = []): array
{
    try {
        /* $skip: people another bell of the same moment already told (one bell per person per event) */
        $to = array_values(array_diff(wcc_ticket_audience($pdo, $event, $ticketId, $actor, $escalatedTo), array_map('intval', $skip)));
    } catch (Throwable $e) {
        error_log('[WCC ticket_notify] ' . $event . ' ' . $ticketId . ': ' . $e->getMessage());
        return [];
    }
    foreach ($to as $u) {
        if (is_array($message)) {   /* OP-72: ['key' => text key, 'vars' => values] - shown in each reader's language */
            wcc_notify_key($u, $type, (string)$message['key'], (array)($message['vars'] ?? []), $link, $severity);
        } else {
            wcc_notify($u, $type, $message, $link, $severity);
        }
    }
    return $to;
}
