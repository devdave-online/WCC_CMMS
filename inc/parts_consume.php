<?php
/**
 * Parts coming off the shelf because of a ticket.
 *
 * Lifted verbatim out of api/submit_takeover.php on 2026-09-22, when the one-pass workflow gave
 * a second endpoint the same job. Its rules are not obvious enough to be re-derived by whoever
 * writes the third caller, so they live here with the reasons attached:
 *
 *   - an unknown part is SKIPPED, not invented. A phantom consumption is worse than a missing one.
 *   - you cannot consume more than is on the shelf. Stock is floored at zero and the ledger
 *     records what was ACTUALLY taken, not what was claimed - a negative stock level is not
 *     information, it is a bug waiting to be found during a stock count.
 *   - every movement writes an inventory_ledger row referencing the ticket, so a part that left
 *     the store can always be traced back to the job that used it.
 *   - anything that drops to its minimum triggers the auto-reorder engine, once per part.
 *   - X-09 Q6 (David 2026-10-22): "while 2 submissions take place (PC and companion app) make sure it doesn't consume
 *     double the parts". Given the work entry ($actionId), the same part on the same ticket by the same person whose
 *     entry's work overlaps this one's is taken ONCE: the second is a ledger row 'ticket_consume_dup' with change_qty 0
 *     (duplicate, not consumed; the claimed quantity in its notes). Different people, or work that does not overlap,
 *     consume both. Every row names its work entry (inventory_ledger.action_id, migration 0085).
 *
 * OP-96 (David 2026-10-30, 'several parts with a quantity each'): now that a person types a quantity,
 *   - the entry says what was USED and the ledger what left the BOOKS; where they differ the ledger row says so (notes;
 *     'ticket_consume_short', change_qty 0, when the books show none) and the person is told in the same answer;
 *   - each part's row is locked while it is read and taken, in part_id order, and the duplicate check is a locking read:
 *     two submissions at the same moment cannot both read the same stock, and cannot both find no twin;
 *   - it happens in the transaction that writes the work entry, so an entry never exists without its parts or the reverse.
 *     The auto-reorder stays out of it: it opens its own transaction and rolls back whatever is open when it fails.
 *
 * OP-101 A (David 2026-11-03: warn and keep the record, one rule everywhere) reached work orders on 2026-12-24: the same
 * function takes their parts ($for = 'wo'; reasons 'wo_consume' and 'wo_consume_short'), and the order keeps what was
 * entered beside what left the shelf (wcc_parts_order_record(), wcc_parts_order_text()).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';

/**
 * What a request sent, as [part_id => qty] in part_id order (the order the rows are locked in). A line that is not a
 * part and a positive whole quantity is skipped, as it always was; the same part twice is added up.
 * @return array<int,int>
 */
function wcc_parts_lines(mixed $raw): array
{
    if (!is_array($raw)) { return []; }
    $out = [];
    foreach ($raw as $part) {
        if (!is_array($part)) { continue; }
        $qty    = (int)($part['qty'] ?? 0);
        $partId = (int)($part['part_id'] ?? 0);
        if ($qty <= 0 || $partId <= 0) { continue; }
        $out[$partId] = ($out[$partId] ?? 0) + $qty;
    }
    ksort($out);
    return $out;
}

/**
 * The entry's text for its parts: "Name (CODE) x2; Other (CODE) x1", then a typed note. Written here, not by the client,
 * so history reads the same from every door and never shows a stock id.
 * @param array<int,int> $lines
 */
function wcc_parts_text(PDO $pdo, array $lines, string $note = ''): string
{
    $names = [];
    if ($lines !== []) {
        $st = $pdo->prepare('SELECT part_id, part_name, internal_code FROM inventory_parts WHERE part_id IN (' . implode(',', array_fill(0, count($lines), '?')) . ')');
        $st->execute(array_keys($lines));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $names[(int)$p['part_id']] = trim((string)$p['part_name'] . ((string)$p['internal_code'] !== '' ? ' (' . (string)$p['internal_code'] . ')' : ''));
        }
    }
    $bits = [];
    foreach ($lines as $id => $qty) { $bits[] = ($names[$id] ?? ('Part #' . $id)) . ' x' . $qty; }
    if ($note !== '') { $bits[] = $note; }
    return $bits === [] ? 'None' : implode('; ', $bits);
}

/**
 * Take the lines off the shelf. The caller holds the transaction, and calls wcc_parts_reorder() after its commit.
 * @param array<int,int> $lines from wcc_parts_lines()
 * @param ?int $actionId the ticket_actions row this work was entered as (null: no duplicate check)
 * @param 'ticket'|'wo' $for what $ticketId names: a ticket, or a work order (its wo_id)
 * @return array{moved:int, reorder:list<int>, notices:list<string>, taken:array<int,int>} how many parts moved, which to
 *         check for a reorder, for the person one sentence per part that did not move as entered, and per known part how
 *         many left the shelf (0 included)
 */
function wcc_parts_take(PDO $pdo, string $ticketId, array $lines, int $actorUserId, ?int $actionId = null, string $for = 'ticket'): array
{
    $res = ['moved' => 0, 'reorder' => [], 'notices' => [], 'taken' => []];
    if ($lines === []) { return $res; }
    $why = $for === 'wo' ? 'wo_consume' : 'ticket_consume';

    $lookup = $pdo->prepare('SELECT stock_level, part_name, internal_code FROM inventory_parts WHERE part_id = ? FOR UPDATE');
    $decr   = $pdo->prepare('UPDATE inventory_parts SET stock_level = GREATEST(stock_level - ?, 0) WHERE part_id = ?');
    $ledger = $pdo->prepare("INSERT INTO inventory_ledger (part_id, change_qty, reason, reference_type, reference_id, action_id, actor_user_id, notes)
                             VALUES (?, ?, ?, '" . ($for === 'wo' ? 'work_orders' : 'active_tickets') . "', ?, ?, ?, ?)");
    $entry  = $actionId !== null && $actionId > 0 ? $actionId : null;
    /* the work window of this entry, and an earlier consumption of the same part by the same person whose work overlaps it */
    $window = null;
    if ($entry !== null) {
        $w = $pdo->prepare('SELECT action_start, action_end FROM ticket_actions WHERE action_id = ?');
        $w->execute([$entry]);
        $window = $w->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    /* a locking read: a plain one sees this transaction's snapshot and misses the twin another request just committed */
    $twin = $pdo->prepare("SELECT l.ledger_id FROM inventory_ledger l JOIN ticket_actions a ON a.action_id = l.action_id
                            WHERE l.reason = 'ticket_consume' AND l.reference_type = 'active_tickets' AND l.reference_id = ? AND l.part_id = ?
                              AND l.actor_user_id = ? AND l.action_id <> ? AND a.action_start < ? AND a.action_end > ?
                            ORDER BY l.ledger_id LIMIT 1 LOCK IN SHARE MODE");

    foreach ($lines as $partId => $qty) {
        $lookup->execute([$partId]);
        $part = $lookup->fetch(PDO::FETCH_ASSOC);
        if ($part === false) {          /* unknown part - no phantom consumption */
            $res['notices'][] = __('ticket.parts_note_unknown', ['id' => $partId]);
            continue;
        }
        $res['taken'][$partId] = 0;
        $name = trim((string)$part['part_name'] . ((string)$part['internal_code'] !== '' ? ' (' . (string)$part['internal_code'] . ')' : ''));

        if ($window !== null && $window['action_start'] !== null && $window['action_end'] !== null) {
            $twin->execute([$ticketId, $partId, $actorUserId, $entry, $window['action_end'], $window['action_start']]);
            $first = $twin->fetchColumn();
            $twin->closeCursor();
            if ($first !== false) {
                $ledger->execute([$partId, 0, 'ticket_consume_dup', $ticketId, $entry, $actorUserId,
                                  'Duplicate, not consumed: ' . $qty . ' claimed again for work that overlaps ledger #' . (int)$first . ' (same part, same person).']);
                $res['notices'][] = __('ticket.parts_note_dup', ['part' => $name]);
                continue;
            }
        }

        $actual = min($qty, (int)$part['stock_level']);   /* cannot take more than is there */
        if ($actual <= 0) {
            $ledger->execute([$partId, 0, $why . '_short', $ticketId, $entry, $actorUserId, 'Claimed ' . $qty . ', none on the books.']);
            $res['notices'][] = __('ticket.parts_note_none', ['part' => $name]);
            continue;
        }

        $decr->execute([$actual, $partId]);
        $ledger->execute([$partId, -$actual, $why, $ticketId, $entry, $actorUserId,
                          $actual < $qty ? 'Claimed ' . $qty . ', ' . $actual . ' on the books.' : null]);
        if ($actual < $qty) { $res['notices'][] = __('ticket.parts_note_short', ['part' => $name, 'moved' => $actual, 'claimed' => $qty]); }
        $res['taken'][$partId] = $actual;
        $res['reorder'][] = $partId;
        $res['moved']++;
    }
    return $res;
}

/**
 * What a completed work order keeps of its parts (work_orders.parts_list): the quantity ENTERED, and 'taken' beside it
 * where less left the shelf. A part that does not exist is left out, as it was never taken.
 * @param array<int,int> $lines from wcc_parts_lines()
 * @param array<int,int> $taken wcc_parts_take()'s 'taken'
 * @return list<array{part_id:int, qty:int, part_name:string, internal_code:string, taken?:int}>
 */
function wcc_parts_order_record(PDO $pdo, array $lines, array $taken): array
{
    $out = [];
    $st = $pdo->prepare('SELECT part_name, internal_code FROM inventory_parts WHERE part_id = ?');
    foreach ($lines as $id => $qty) {
        if (!array_key_exists($id, $taken)) { continue; }
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if ($p === false) { continue; }
        $out[] = ['part_id' => $id, 'qty' => $qty, 'part_name' => (string)$p['part_name'], 'internal_code' => (string)$p['internal_code']]
               + ($taken[$id] < $qty ? ['taken' => $taken[$id]] : []);
    }
    return $out;
}

/**
 * The same for the order's notes: "Name (CODE) x3 (1 from stock), Other (CODE) x1"; '' without parts.
 * @param list<array{part_id:int, qty:int, part_name:string, internal_code:string, taken?:int}> $record
 */
function wcc_parts_order_text(array $record): string
{
    return implode(', ', array_map(static fn(array $r): string => trim($r['part_name'] . ($r['internal_code'] !== '' ? ' (' . $r['internal_code'] . ')' : ''))
        . ' x' . $r['qty'] . (isset($r['taken']) ? ' (' . $r['taken'] . ' from stock)' : ''), $record));
}

/**
 * The reorder check for what moved. Never inside a transaction: inc/reorder.php opens its own, and when it fails it rolls
 * back whatever is open - the work entry with it.
 * @param list<int> $partIds
 */
function wcc_parts_reorder(PDO $pdo, array $partIds, int $actorUserId): void
{
    require_once __DIR__ . '/reorder.php';
    foreach ($partIds as $partId) { wcc_check_and_reorder($pdo, $partId, $actorUserId); }
}

/**
 * For a door that holds no transaction of its own (the one-pass form): take the lines in one, then check the reorders.
 * @param array<int,int> $lines from wcc_parts_lines()
 * @return array{moved:int, reorder:list<int>, notices:list<string>}
 */
function wcc_consume_parts_for_ticket(PDO $pdo, string $ticketId, array $lines, int $actorUserId, ?int $actionId = null): array
{
    if ($lines === []) { return ['moved' => 0, 'reorder' => [], 'notices' => []]; }
    $pdo->beginTransaction();
    try {
        $res = wcc_parts_take($pdo, $ticketId, $lines, $actorUserId, $actionId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    wcc_parts_reorder($pdo, $res['reorder'], $actorUserId);
    return $res;
}
