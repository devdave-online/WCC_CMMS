<?php
/**
 * One open ticket per machine (OP-104).
 *
 * Reporting a machine that already had an open ticket used to raise a second one, and the repair history of one fault was
 * split over both. Now the person reporting is shown the open ticket and decides: add the report to it, or - with the
 * void_tickets permission and a reason - void it and open a new one.
 *
 * "Open" is every ticket that is not deleted, CLOSED or VOIDED, and not PENDING: there the repair is done and only the
 * sign-off is missing, so a new fault is a new ticket.
 *
 * The doors that ask this file:
 *   api/submit_ticket.php             the full rule, with the choice
 *   api/v1/resources/tickets.php      POST: refused with 409, naming the open ticket
 *   api/submit_stage1.php             refused when it escalates (a finished one-pass record leaves nothing open)
 *   api/open_tickets.php              the early notice on the report forms; decides nothing
 * Not these, on purpose: Quick Resolve writes finished records, and an inventory check needs its own ticket for a machine
 * that was not found (inc/inventory_checks.php).
 *
 * The caller owns the transaction: wcc_ticket_guard_lock() first in it, then wcc_open_tickets($pdo, $id, true), then the
 * insert. The lock is on the machine's row, so it also holds when there is no ticket yet: of two people reporting at the
 * same second, the second one sees the first one's ticket. Bells and other notices go out after the commit.
 * Nothing here echoes, sends a header or exits.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/techident.php';
require_once __DIR__ . '/ticketid.php';              /* WCC_TICKET_PRIORITIES, most urgent first */
require_once __DIR__ . '/ticket_report_floor.php';   /* the report moment */
require_once __DIR__ . '/ticket_workflow.php';       /* WCC_VOID_REASON_MIN */

/** A ticket in one of these is not open: finished, disposed of, or worked and waiting for the sign-off. */
const WCC_TICKET_NOT_OPEN = ['CLOSED', 'VOIDED', 'PENDING'];

/** Hold the machine's row until the caller's transaction ends. False when there is no such machine. */
function wcc_ticket_guard_lock(PDO $pdo, int $equipId): bool
{
    $st = $pdo->prepare('SELECT equip_id FROM equipment WHERE equip_id = ? FOR UPDATE');
    $st->execute([$equipId]);
    return $st->fetchColumn() !== false;
}

/**
 * The machine's open tickets, newest first. $lock (inside a transaction): their rows are held too, so none is closed or
 * voided between the check and what the caller does with it.
 * @return list<array<string,mixed>>
 */
function wcc_open_tickets(PDO $pdo, int $equipId, bool $lock = false): array
{
    $st = $pdo->prepare('SELECT ticket_id, equip_id, status, priority, event_class, fault_desc, report_date, report_time, created_at, announced_by, pic
                           FROM active_tickets
                          WHERE equip_id = ? AND deleted_at IS NULL AND COALESCE(status, \'\') NOT IN (' . implode(',', array_fill(0, count(WCC_TICKET_NOT_OPEN), '?')) . ')
                          ORDER BY created_at DESC, ticket_id DESC' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$equipId, ...WCC_TICKET_NOT_OPEN]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The open tickets as a person is shown them: names instead of badges, labels in their language, and a link only for
 * someone who may open the page behind it.
 * @param list<array<string,mixed>> $rows  wcc_open_tickets()
 * @return list<array<string,mixed>>
 */
function wcc_open_tickets_view(PDO $pdo, array $rows): array
{
    require_once __DIR__ . '/../rbac.php';
    require_once __DIR__ . '/ticket_notify.php';   /* wcc_ticket_escalated_to() */
    $name = static function (mixed $stored): ?string {
        $v = trim((string)$stored);
        return $v === '' || strcasecmp($v, 'None') === 0 ? null : wcc_resolve_badge_to_name($v);
    };
    $out = [];
    foreach ($rows as $t) {
        $id = (string)$t['ticket_id'];
        $status = strtoupper(trim((string)$t['status']));
        $priority = strtolower(trim((string)$t['priority'])) ?: 'normal';
        $at = wcc_ticket_reported_ts($t['report_date'] ?? null, $t['report_time'] ?? null) ?? (int)strtotime((string)$t['created_at']);
        $out[] = [
            'ticket_id'      => $id,
            'status'         => $status,
            'status_label'   => __enum('ticket.state', $status),
            'priority'       => $priority,
            'priority_label' => __enum('ticket.prio', $priority),
            'fault_desc'     => (string)$t['fault_desc'],
            'reported_at'    => date('Y-m-d H:i:s', $at),
            'reported_label' => wcc_date('d M Y, H:i', $at),
            'reported_by'    => $name($t['announced_by']),
            'pic'            => $name($t['pic']),
            'escalated_to'   => $status === 'ESCALATED' ? $name(wcc_ticket_escalated_to($pdo, $id)) : null,
            'url'            => can('view_tickets') ? '/_maint/active_tickets.php?ticket=' . rawurlencode($id) : null,
        ];
    }
    return $out;
}

/** The names of the roles that may void a ticket, for "who may do this". Personal exceptions are not listed. @return list<string> */
function wcc_ticket_void_roles(): array
{
    require_once __DIR__ . '/../rbac.php';
    $out = [];
    foreach (get_all_roles() as $level => $role) {
        if (!empty(get_role_permissions((int)$level)['void_tickets'])) {
            $out[] = (string)$role;
        }
    }
    return $out;
}

/**
 * What the person chose about the open tickets, read from a request:
 *   open_choice 'add'   + open_ticket_id                 add this report to that ticket
 *   open_choice 'void'  + open_ticket_ids + void_reason  void exactly these - the ones they were shown - and open a new one
 * Null: no choice was made. ['choice' => 'invalid']: something else was sent.
 * @param array<string,mixed> $data
 * @return array{choice:string, ticket_id:string, ticket_ids:list<string>, reason:string}|null
 */
function wcc_ticket_guard_choice(array $data): ?array
{
    $raw = $data['open_choice'] ?? null;
    if ($raw === null || $raw === '') {
        return null;
    }
    $c = ['choice' => 'invalid', 'ticket_id' => '', 'ticket_ids' => [], 'reason' => ''];
    $text = static fn(mixed $v): string => is_string($v) ? trim($v) : '';
    if ($raw === 'add' && $text($data['open_ticket_id'] ?? null) !== '') {
        $c['choice'] = 'add';
        $c['ticket_id'] = $text($data['open_ticket_id']);
    } elseif ($raw === 'void' && is_array($data['open_ticket_ids'] ?? null)) {
        $c['choice'] = 'void';
        $c['ticket_ids'] = array_values(array_unique(array_filter(array_map($text, $data['open_ticket_ids']), static fn(string $v): bool => $v !== '')));
        $c['reason'] = $text($data['void_reason'] ?? null);
    }
    return $c;
}

/**
 * What to do with a new report on a machine, given its open tickets and the person's choice.
 *   create   no open ticket and no choice left to honour, or the shown ones may be voided ('void' lists them)
 *   add      onto 'ticket'
 *   ask      the person has to choose (again): 'changed' says the tickets are no longer the ones they were shown
 *   refuse   'error' names why: choice_invalid | void_forbidden | need_reason
 * @param list<array<string,mixed>> $open  wcc_open_tickets(), locked
 * @param array{choice:string, ticket_id:string, ticket_ids:list<string>, reason:string}|null $choice
 * @return array{do:string, ticket:?array<string,mixed>, void:list<string>, changed:bool, error:?string}
 */
function wcc_ticket_guard_decide(array $open, ?array $choice, bool $mayVoid): array
{
    $r = ['do' => 'create', 'ticket' => null, 'void' => [], 'changed' => false, 'error' => null];
    if ($choice === null) {
        return $open === [] ? $r : ['do' => 'ask'] + $r;
    }
    if ($choice['choice'] === 'add') {
        foreach ($open as $t) {
            if ((string)$t['ticket_id'] === $choice['ticket_id']) {
                return ['do' => 'add', 'ticket' => $t] + $r;
            }
        }
        return ['do' => 'ask', 'changed' => true] + $r;
    }
    if ($choice['choice'] !== 'void') {
        return ['do' => 'refuse', 'error' => 'choice_invalid'] + $r;
    }
    if (!$mayVoid) {
        return ['do' => 'refuse', 'error' => 'void_forbidden'] + $r;
    }
    if (mb_strlen((string)$choice['reason']) < WCC_VOID_REASON_MIN) {
        return ['do' => 'refuse', 'error' => 'need_reason'] + $r;
    }
    /* only what was shown is voided: a ticket raised or finished meanwhile sends the question back */
    $now = array_map(static fn(array $t): string => (string)$t['ticket_id'], $open);
    $shown = $choice['ticket_ids'];
    sort($now);
    sort($shown);
    return $now === $shown ? ['void' => $now] + $r : ['do' => 'ask', 'changed' => true] + $r;
}

/** How a 'refuse' of wcc_ticket_guard_decide() is answered. @return array{0:int, 1:string}  HTTP code, text key */
function wcc_ticket_guard_refusal(string $error): array
{
    return match ($error) {
        'void_forbidden' => [403, 'ticket.void_needs_perm'],
        'need_reason'    => [422, 'ticket.void_need_reason'],
        default          => [422, 'ticket.guard.choice_invalid'],
    };
}

/** "This machine already has an open ticket: TK-..." in the reader's language. @param list<array<string,mixed>> $open */
function wcc_ticket_guard_message(array $open): string
{
    return __n('ticket.guard.has_open', count($open), ['ids' => implode(', ', array_map(static fn(array $t): string => (string)$t['ticket_id'], $open))]);
}

/**
 * The 409 body: the question, and what is needed to answer it.
 * @param list<array<string,mixed>> $open
 * @return array<string,mixed>
 */
function wcc_ticket_guard_question(PDO $pdo, array $open, bool $changed, bool $mayVoid): array
{
    $message = $open === [] ? __('ticket.guard.gone') : ($changed ? __('ticket.guard.changed') . ' ' : '') . wcc_ticket_guard_message($open);
    return [
        'status'          => 'open_ticket',
        'reason'          => 'open_ticket',
        'message'         => $message,
        'changed'         => $changed,
        'open_tickets'    => wcc_open_tickets_view($pdo, $open),
        'can_void'        => $mayVoid,
        'void_roles'      => $mayVoid ? [] : wcc_ticket_void_roles(),
        'void_reason_min' => WCC_VOID_REASON_MIN,
    ];
}

/** Is priority $a more urgent than $b? A value outside the list counts as normal. */
function wcc_ticket_priority_above(string $a, string $b): bool
{
    $rank = static function (string $p): int {
        $i = array_search(strtolower(trim($p)), WCC_TICKET_PRIORITIES, true);
        return $i === false ? (int)array_search('normal', WCC_TICKET_PRIORITIES, true) : (int)$i;
    };
    return $rank($a) < $rank($b);
}

/**
 * Add a new report to an open ticket: a comment that carries everything the form said and the ticket does not, and the
 * priority when the new one is more urgent. Inside the caller's transaction, with the ticket's row locked.
 * @param array<string,mixed> $ticket  the row wcc_open_tickets() returned
 * @param array{report_date:string, report_time:string, fault_desc:string, priority:string, event_class:string, pic:string} $report
 * @param array{id:string, made_at:string, made_claimed:?string, made_flag:string}|null $ca  a queued phone action, or null
 * @return array{comment_id:int, priority:string, raised:bool}
 */
function wcc_ticket_report_add(PDO $pdo, array $ticket, array $report, string $author, ?array $ca = null): array
{
    require_once __DIR__ . '/ticket_comments.php';
    require_once __DIR__ . '/audit.php';
    $id = (string)$ticket['ticket_id'];
    $was = strtolower(trim((string)$ticket['priority'])) ?: 'normal';
    $raised = wcc_ticket_priority_above($report['priority'], $was);

    $lines = [__('ticket.guard.comment_head', ['when' => wcc_date('d M Y, H:i', (int)strtotime($report['report_date'] . ' ' . $report['report_time']))]), $report['fault_desc']];
    if ($report['priority'] !== $was) {
        $lines[] = __('ticket.guard.comment_priority', ['priority' => __enum('ticket.prio', $report['priority'])]);
    }
    if ($report['event_class'] !== (string)$ticket['event_class']) {
        $lines[] = __('ticket.guard.comment_type', ['type' => __enum('ticket.event_class', $report['event_class'])]);
    }
    if (trim((string)$report['pic']) !== '' && strcasecmp(trim((string)$report['pic']), trim((string)$ticket['pic'])) !== 0) {
        $lines[] = __('ticket.guard.comment_pic', ['name' => wcc_resolve_badge_to_name(trim((string)$report['pic']))]);
    }
    $c = wcc_ticket_comment_add($pdo, $id, implode("\n", $lines), $author, $ca);
    if (!$c['ok']) {
        throw new RuntimeException('the report could not be added to ' . $id . ': ' . $c['error']);
    }
    wcc_audit_log('ticket.report_added', 'active_tickets', $id, null,
        ['comment_id' => $c['comment_id'], 'reported_by' => $author, 'priority' => $report['priority']], 'A second report of the machine was added to its open ticket (OP-104)');

    if ($raised) {
        $pdo->prepare('UPDATE active_tickets SET priority = ? WHERE ticket_id = ?')->execute([$report['priority'], $id]);
        wcc_audit_log('ticket.update', 'active_tickets', $id, ['priority' => $was], ['priority' => $report['priority']], 'Raised by a second report (OP-104)');
    }
    return ['comment_id' => $c['comment_id'], 'priority' => $raised ? $report['priority'] : $was, 'raised' => $raised];
}

/** The bell after the commit: the ticket's people hear that it was reported again, never the one who did. Never throws. */
function wcc_ticket_report_announce(PDO $pdo, string $ticketId, string $author, string $faultDesc, string $priority): void
{
    require_once __DIR__ . '/ticket_notify.php';
    wcc_ticket_notify($pdo, 'report_added', $ticketId, (int)($_SESSION['user_id'] ?? 0), 'ticket_report_added',
        ['key' => 'notify.ticket.report_added', 'vars' => ['id' => $ticketId, 'by' => wcc_resolve_badge_to_name($author), 'desc' => mb_substr($faultDesc, 0, 60)]],
        '/_maint/active_tickets.php?ticket=' . rawurlencode($ticketId), in_array($priority, ['critical', 'high'], true) ? 'warning' : 'info');
}
