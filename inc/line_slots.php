<?php
/**
 * Line slots follow the vault (DR-06, David 2026-10-22). A machine's line is set in the vault (equipment.line_id); its
 * slot on that line follows, from every door: the vault (save, copy, batch, retire, restore, undo), REST, the Line
 * Config page and the audit page's sync. PM cycles are credited through the slots (inc/pm_cycles.php), so a machine
 * stamped to a line but in none of its slots earned nothing.
 *
 * Which slot a machine takes on its line (Q1/Q2, d1, d2):
 *   1. a placeholder of its own type - the slot keeps its name, the placeholder is retired and everything it carried
 *      moves to the machine (d4, d10);
 *   2. an empty slot of its own type;
 *   3. any empty slot (a placeholder of another type waits for its own machine);
 *   4. a new slot named after the machine.
 * A type matches ignoring case and spaces; a machine without a type skips 1 and 2. A machine sits in one slot at most
 * (uq_les_allocated, migration 0076). A placeholder (equipment.is_placeholder, A18) and a retired machine take none.
 *
 *   wcc_slot_type_key($type)                         the type as matched; '' = no type
 *   wcc_is_placeholder($row)                         A18: the flag, nothing else
 *   wcc_placeholder_create($pdo, $line, $slot, $type, $how)   a slot's placeholder "<slot>_ph", flagged, audited
 *   wcc_slot_of($pdo, $equipId)                      the slot a machine holds, or null
 *   wcc_slot_warning($pdo, $ids, $toLine)            the text to acknowledge when machines leave a slot, or null
 *   wcc_slot_warning_texts($pdo, $ids)               per machine: its slot and both texts, for the vault's form
 *   wcc_slot_pick($pdo, $machine, $lineId)           read-only: the slot the machine would take
 *   wcc_slot_free($pdo, $equipId, $why, $how, $ack)  empty the machine's slot, audited
 *   wcc_slot_sync_machine($pdo, $equipId, $how, $ack, $preferSlot)   the slot made to match equipment.line_id
 *   wcc_slot_place($pdo, $slotId, $equipId, $how)    Line Config: put a machine in a slot (or empty it); stamps the line
 *   wcc_slot_sync_preview($pdo, $sample, $lines)     what the audit page's sync would do (all lines, or only $lines)
 *   wcc_slot_sync_apply($pdo, $how, $lines)          do it, one transaction, one summary audit row
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';

/** The type as matched (d2): lower case, every space removed. 'CNC Lathe' = 'cnc lathe ' = 'CNCLathe'. '' = no type. */
function wcc_slot_type_key(?string $type): string
{
    return mb_strtolower((string)preg_replace('/\s+/u', '', (string)$type));
}

/** A18 (David: "Explicit flag"): a placeholder is what carries the flag - never a guess from its name or a missing UUID. */
function wcc_is_placeholder(array $machine): bool
{
    return (int)($machine['is_placeholder'] ?? 0) === 1;
}

/**
 * Run $fn inside the caller's transaction, or in one of its own.
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function wcc_slot_tx(PDO $pdo, callable $fn)
{
    $own = !$pdo->inTransaction();
    if (!$own) { return $fn(); }
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/**
 * A slot's placeholder: "<slot name>_ph", flagged, on the slot's line with its workshop and names. Audited.
 * @return int the placeholder's equip_id
 */
function wcc_placeholder_create(PDO $pdo, int $lineId, string $slotName, ?string $type, string $how = ''): int
{
    $l = $pdo->prepare('SELECT l.line_id, l.name, l.workshop_id, w.name AS ws FROM production_lines l
                          LEFT JOIN workshops w ON w.workshop_id = l.workshop_id WHERE l.line_id = ?');
    $l->execute([$lineId]);
    $line = $l->fetch(PDO::FETCH_ASSOC) ?: ['name' => null, 'workshop_id' => null, 'ws' => null];
    $name = mb_substr(trim($slotName), 0, 97) . '_ph';
    $type = trim((string)$type);
    $pdo->prepare('INSERT INTO equipment (equip_name, is_placeholder, equipment_type, line_id, workshop_id, line_name, workshop_name)
                   VALUES (?, 1, ?, ?, ?, ?, ?)')
        ->execute([$name, $type !== '' ? $type : null, $lineId, $line['workshop_id'] !== null ? (int)$line['workshop_id'] : null,
                   $line['name'] !== null ? mb_substr((string)$line['name'], 0, 100) : null,
                   $line['ws'] !== null ? mb_substr((string)$line['ws'], 0, 100) : null]);
    $id = (int)$pdo->lastInsertId();
    wcc_audit_log('equipment.create', 'equipment', (string)$id, null,
        ['equip_name' => $name, 'is_placeholder' => 1, 'equipment_type' => $type, 'line_id' => $lineId], 'Placeholder for a line slot' . $how);
    return $id;
}

/** The slot a machine holds, with its line's name, or null. @return array<string,mixed>|null */
function wcc_slot_of(PDO $pdo, int $equipId): ?array
{
    $st = $pdo->prepare('SELECT s.*, l.name AS line_name FROM line_equipment_slots s
                           LEFT JOIN production_lines l ON l.line_id = s.line_id WHERE s.allocated_equip_id = ?');
    $st->execute([$equipId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * The text a person acknowledges before machines leave their slots (DR-01, A17, d7): moved to $toLine (a slot on
 * that same line is kept), or retired / line cleared ($toLine null: every slot is left). Null when none leaves one.
 * @param list<int> $ids
 */
function wcc_slot_warning(PDO $pdo, array $ids, ?int $toLine): ?string
{
    $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
    if ($ids === []) { return null; }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT e.equip_name, l.name AS line_name, s.slot_name
                           FROM line_equipment_slots s
                           JOIN equipment e ON e.equip_id = s.allocated_equip_id
                           LEFT JOIN production_lines l ON l.line_id = s.line_id
                          WHERE s.allocated_equip_id IN ($in)" . ($toLine !== null ? ' AND s.line_id <> ?' : '') . '
                          ORDER BY e.equip_name');
    $st->execute($toLine !== null ? [...$ids, $toLine] : $ids);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) { return null; }
    $names = array_map(static fn($r) => $r['equip_name'] . ' (' . ($r['line_name'] ?? '?') . ' · ' . $r['slot_name'] . ')', array_slice($rows, 0, 10));
    $list = implode(', ', $names) . (count($rows) > 10 ? ' …' : '');
    $vars = ['n' => count($rows), 'list' => $list];
    return $toLine !== null ? __n('batch.eq.slot_warning', count($rows), $vars) : __n('slots.warn.free', count($rows), $vars);
}

/**
 * Per machine, the slot it holds and both warning texts the vault's form shows before a save moves it ('move') or
 * clears its line or retires it ('free') - one query for a page of machines. Machines in no slot are absent.
 * @param list<int> $ids
 * @return array<int, array{line_id:int, slot_name:string, move:string, free:string}>
 */
function wcc_slot_warning_texts(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
    if ($ids === []) { return []; }
    $st = $pdo->prepare('SELECT s.allocated_equip_id, s.line_id, s.slot_name, e.equip_name, l.name AS line_name
                           FROM line_equipment_slots s
                           JOIN equipment e ON e.equip_id = s.allocated_equip_id
                           LEFT JOIN production_lines l ON l.line_id = s.line_id
                          WHERE s.allocated_equip_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $vars = ['n' => 1, 'list' => $r['equip_name'] . ' (' . ($r['line_name'] ?? '?') . ' · ' . $r['slot_name'] . ')'];
        $out[(int)$r['allocated_equip_id']] = ['line_id' => (int)$r['line_id'], 'slot_name' => (string)$r['slot_name'],
            'move' => __n('batch.eq.slot_warning', 1, $vars), 'free' => __n('slots.warn.free', 1, $vars)];
    }
    return $out;
}

/**
 * Read-only: the slot a machine would take on $lineId (the order in the header). Slots are tried in the Line Config
 * order (display_order, then slot_id). A slot held by a retired machine counts as empty - retiring frees it (A17).
 * $skip: slots already spoken for (the sync's preview, which picks for many machines before any is placed).
 * @param array<string,mixed> $machine at least equip_id, equip_name, equipment_type
 * @param array<int,true> $skip
 * @return array{kind:'placeholder'|'type'|'empty'|'new', slot_id:?int, slot_name:string, placeholder_id:?int, occupant:?int}
 */
function wcc_slot_pick(PDO $pdo, array $machine, int $lineId, bool $lock = false, array $skip = []): array
{
    $st = $pdo->prepare('SELECT s.slot_id, s.slot_name, s.equipment_type, s.allocated_equip_id,
                                e.is_placeholder, e.deleted_at
                           FROM line_equipment_slots s
                           LEFT JOIN equipment e ON e.equip_id = s.allocated_equip_id
                          WHERE s.line_id = ?
                          ORDER BY s.display_order, s.slot_id' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$lineId]);
    $slots = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn($s) => !isset($skip[(int)$s['slot_id']])));
    $key = wcc_slot_type_key(isset($machine['equipment_type']) ? (string)$machine['equipment_type'] : null);
    $isEmpty = static fn(array $s): bool => $s['allocated_equip_id'] === null || $s['deleted_at'] !== null;
    $out = static fn(string $kind, ?array $s): array => [
        'kind' => $kind, 'slot_id' => $s ? (int)$s['slot_id'] : null,
        'slot_name' => $s ? (string)$s['slot_name'] : mb_substr((string)($machine['equip_name'] ?? ''), 0, 100),
        'placeholder_id' => $s && $kind === 'placeholder' ? (int)$s['allocated_equip_id'] : null,
        'occupant' => $s && $kind !== 'placeholder' && $s['allocated_equip_id'] !== null ? (int)$s['allocated_equip_id'] : null,
    ];
    if ($key !== '') {
        foreach ($slots as $s) {
            if (!$isEmpty($s) && (int)$s['is_placeholder'] === 1 && wcc_slot_type_key($s['equipment_type']) === $key) { return $out('placeholder', $s); }
        }
        foreach ($slots as $s) {
            if ($isEmpty($s) && wcc_slot_type_key($s['equipment_type']) === $key) { return $out('type', $s); }
        }
    }
    foreach ($slots as $s) {
        if ($isEmpty($s)) { return $out('empty', $s); }
    }
    return $out('new', null);
}

/**
 * Empty the slot a machine holds. Audited ('line_slot.free'): which slot, why, and the warning text the person
 * acknowledged, when there was one. Null when it held none.
 * @param 'moved'|'retired'|'no_line'|'unmapped'|'replaced' $why
 * @return array<string,mixed>|null the freed slot
 */
function wcc_slot_free(PDO $pdo, int $equipId, string $why, string $how = '', ?string $ack = null): ?array
{
    return wcc_slot_tx($pdo, static function () use ($pdo, $equipId, $why, $how, $ack): ?array {
        $slot = wcc_slot_of($pdo, $equipId);
        if ($slot === null) { return null; }
        $pdo->prepare('UPDATE line_equipment_slots SET allocated_equip_id = NULL WHERE slot_id = ? AND allocated_equip_id = ?')
            ->execute([(int)$slot['slot_id'], $equipId]);
        wcc_audit_log('line_slot.free', 'line_equipment_slots', (string)$slot['slot_id'],
            ['allocated_equip_id' => $equipId, 'line_id' => (int)$slot['line_id'], 'slot_name' => $slot['slot_name']],
            ['allocated_equip_id' => null, 'why' => $why], trim(($ack ?? '') . ' ' . $how) ?: null);
        return ['slot_id' => (int)$slot['slot_id'], 'line_id' => (int)$slot['line_id'], 'slot_name' => (string)$slot['slot_name'],
                'line_name' => $slot['line_name']];
    });
}

/**
 * A real machine fills a placeholder's slot (d4, d10): the placeholder is retired - never deleted, it has history - and
 * what it carried moves to the machine: tickets, documents, PM schedules, open work orders, its parts list (a part the
 * machine already lists stays as the machine has it), toolings, the PCM scopes naming it, and its cycle count. The PM
 * schedules due by cycles keep their distance to the next run: their counters shift by the count the machine had.
 * Closed work orders and inventory-check lines stay with the placeholder as history. Audited.
 * @return array<string,int> what moved
 */
function wcc_placeholder_fill(PDO $pdo, int $placeholderId, int $equipId, string $how = ''): array
{
    $cnt = $pdo->prepare('SELECT cycle_count FROM equipment WHERE equip_id = ?');
    $cnt->execute([$placeholderId]);
    $phCycles = (int)$cnt->fetchColumn();
    $cnt->execute([$equipId]);
    $ownCycles = (int)$cnt->fetchColumn();
    $run = static function (string $sql, array $args) use ($pdo): int {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    };
    $moved = [
        'tickets'      => $run('UPDATE active_tickets SET equip_id = ? WHERE equip_id = ?', [$equipId, $placeholderId]),
        'documents'    => $run('UPDATE equipment_documents SET equip_id = ? WHERE equip_id = ?', [$equipId, $placeholderId]),
        'pm_schedules' => $run('UPDATE pm_schedules SET equipment_id = ?,
                                       next_run_cycles = IF(next_run_cycles IS NULL, NULL, next_run_cycles + ?),
                                       last_run_cycles = IF(last_run_cycles IS NULL, NULL, last_run_cycles + ?)
                                 WHERE equipment_id = ?', [$equipId, $ownCycles, $ownCycles, $placeholderId]),
        'work_orders'  => $run("UPDATE work_orders SET equipment_id = ? WHERE equipment_id = ? AND status IN ('Scheduled', 'In Progress')", [$equipId, $placeholderId]),
        'bom'          => $run('UPDATE equipment_bom b SET b.equip_id = ? WHERE b.equip_id = ?
                                   AND NOT EXISTS (SELECT 1 FROM (SELECT part_id FROM equipment_bom WHERE equip_id = ?) own WHERE own.part_id = b.part_id)',
                               [$equipId, $placeholderId, $equipId]),
        /* OP-106: overlaps still open go with the orders; the placeholder's own standard checklists too, unless the machine has one for that level */
        'pm_overlaps'  => $run("UPDATE pm_overlaps SET equipment_id = ? WHERE equipment_id = ? AND state IN ('ask', 'covered', 'separate')", [$equipId, $placeholderId]),
        'pm_standards' => $run("UPDATE IGNORE pm_checklist_standards SET equipment_id = ?, target_key = ? WHERE scope = 'machine' AND equipment_id = ?", [$equipId, (string)$equipId, $placeholderId]),
        'toolings'     => $run('UPDATE toolings SET linked_equip_id = ? WHERE linked_equip_id = ?', [$equipId, $placeholderId]),
        'pcm_scopes'   => $run("UPDATE pcm_responsibilities SET scope_ref = ? WHERE scope_type = 'equipment' AND scope_ref = ?", [(string)$equipId, (string)$placeholderId])
                        + $run("UPDATE pcm_skills SET context_ref = ? WHERE context_type = 'equipment' AND context_ref = ?", [(string)$equipId, (string)$placeholderId])
                        + $run("UPDATE pcm_gate_overrides SET scope_ref = ? WHERE scope_type = 'equipment' AND scope_ref = ?", [(string)$equipId, (string)$placeholderId]),
        'cycles'       => $phCycles,
    ];
    if ($phCycles !== 0) {
        $pdo->prepare('UPDATE equipment SET cycle_count = cycle_count + ?, cycle_count_updated = CURRENT_TIMESTAMP WHERE equip_id = ?')->execute([$phCycles, $equipId]);
    }
    $pdo->prepare('UPDATE equipment SET deleted_at = NOW(), is_active = 0, cycle_count = 0 WHERE equip_id = ? AND deleted_at IS NULL')->execute([$placeholderId]);
    wcc_audit_log('equipment.placeholder_filled', 'equipment', (string)$placeholderId, ['cycle_count' => $phCycles],
        ['filled_by' => $equipId, 'retired' => true, 'moved' => $moved, 'machine_cycles_before' => $ownCycles], 'Placeholder replaced by a real machine' . $how);
    return $moved;
}

/**
 * Put a real, live machine in a slot on $lineId by the rule (or in $preferSlot when that slot is on the line and empty:
 * a batch undo goes back to the exact old slot, d8). The caller has freed any slot on another line. Audited.
 * @return array<string,mixed> the slot taken: slot_id, line_id, slot_name, kind, placeholder_id, moved
 */
function wcc_slot_assign(PDO $pdo, array $machine, int $lineId, string $how = '', ?int $preferSlot = null): array
{
    return wcc_slot_tx($pdo, static function () use ($pdo, $machine, $lineId, $how, $preferSlot): array {
        $equipId = (int)$machine['equip_id'];
        $pick = null;
        if ($preferSlot !== null) {
            $p = $pdo->prepare('SELECT s.slot_id, s.slot_name, s.allocated_equip_id FROM line_equipment_slots s
                                  LEFT JOIN equipment e ON e.equip_id = s.allocated_equip_id
                                 WHERE s.slot_id = ? AND s.line_id = ? AND (s.allocated_equip_id IS NULL OR e.deleted_at IS NOT NULL) FOR UPDATE');
            $p->execute([$preferSlot, $lineId]);
            $s = $p->fetch(PDO::FETCH_ASSOC);
            if ($s) {
                $pick = ['kind' => 'exact', 'slot_id' => (int)$s['slot_id'], 'slot_name' => (string)$s['slot_name'], 'placeholder_id' => null,
                         'occupant' => $s['allocated_equip_id'] !== null ? (int)$s['allocated_equip_id'] : null];
            }
        }
        $pick ??= wcc_slot_pick($pdo, $machine, $lineId, true);
        $moved = null;
        if ($pick['occupant'] !== null) {
            wcc_slot_free($pdo, (int)$pick['occupant'], 'retired', $how);   /* a retired machine still sat there (before A17) */
        }
        if ($pick['kind'] === 'new') {
            $o = $pdo->prepare('SELECT COALESCE(MAX(display_order), 0) + 1 FROM line_equipment_slots WHERE line_id = ?');
            $o->execute([$lineId]);
            $type = trim((string)($machine['equipment_type'] ?? ''));
            $pdo->prepare('INSERT INTO line_equipment_slots (line_id, slot_name, equipment_type, display_order, allocated_equip_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([$lineId, $pick['slot_name'], $type !== '' ? mb_substr($type, 0, 100) : null, (int)$o->fetchColumn(), $equipId]);
            $pick['slot_id'] = (int)$pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE line_equipment_slots SET allocated_equip_id = ? WHERE slot_id = ?')->execute([$equipId, $pick['slot_id']]);
            if ($pick['kind'] === 'placeholder') {
                $moved = wcc_placeholder_fill($pdo, (int)$pick['placeholder_id'], $equipId, $how);
            }
        }
        wcc_audit_log('line_slot.assign', 'line_equipment_slots', (string)$pick['slot_id'], null,
            ['allocated_equip_id' => $equipId, 'line_id' => $lineId, 'slot_name' => $pick['slot_name'], 'kind' => $pick['kind'],
             'placeholder_id' => $pick['placeholder_id']], 'Line slot' . $how);
        return ['slot_id' => (int)$pick['slot_id'], 'line_id' => $lineId, 'slot_name' => $pick['slot_name'], 'kind' => $pick['kind'],
                'placeholder_id' => $pick['placeholder_id'], 'moved' => $moved];
    });
}

/**
 * Make a machine's slot match its line (equipment.line_id) - after any save that sets or changes the line, a retire or a
 * restore. A live real machine on a line holds a slot on that line; a retired machine, one on no line, holds none; a
 * live placeholder is left alone (its slot made it). $ack is the warning text the person acknowledged, logged on the freed
 * slot. $preferSlot: the exact slot to go back to when it is free (batch undo, d8).
 * @return array{freed:?array, taken:?array}
 */
function wcc_slot_sync_machine(PDO $pdo, int $equipId, string $how = '', ?string $ack = null, ?int $preferSlot = null): array
{
    return wcc_slot_tx($pdo, static function () use ($pdo, $equipId, $how, $ack, $preferSlot): array {
        $st = $pdo->prepare('SELECT equip_id, equip_name, equipment_type, line_id, is_placeholder, deleted_at FROM equipment WHERE equip_id = ? FOR UPDATE');
        $st->execute([$equipId]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        $res = ['freed' => null, 'taken' => null];
        if (!$m) { return $res; }
        $line = $m['line_id'] !== null ? (int)$m['line_id'] : null;
        $slot = wcc_slot_of($pdo, $equipId);
        if ($m['deleted_at'] !== null || $line === null) {
            if ($slot !== null) { $res['freed'] = wcc_slot_free($pdo, $equipId, $m['deleted_at'] !== null ? 'retired' : 'no_line', $how, $ack); }
            return $res;
        }
        if (wcc_is_placeholder($m)) { return $res; }   /* a live placeholder stays in the slot that made it */
        if ($slot !== null && (int)$slot['line_id'] === $line) { return $res; }
        if ($slot !== null) { $res['freed'] = wcc_slot_free($pdo, $equipId, 'moved', $how, $ack); }
        $res['taken'] = wcc_slot_assign($pdo, $m, $line, $how, $preferSlot);
        return $res;
    });
}

/**
 * The Line Config page puts a machine in a slot, or empties it ($equipId null). Q4 "sync both ways": the machine's line
 * becomes the slot's line in the vault (workshop and names follow); a slot it held elsewhere is freed. A real machine
 * that is displaced goes back through the rule on its own line (a new slot if need be); a displaced placeholder means a
 * real machine filled it (d4). Retired machines and placeholders are not placed by hand. $ack: the warning the person
 * acknowledged when the machine leaves a slot on another line, logged on that slot. Audited.
 * @return array{ok:bool, error:?string, freed:?array, displaced:?int}
 */
function wcc_slot_place(PDO $pdo, int $slotId, ?int $equipId, string $how = '', ?string $ack = null): array
{
    return wcc_slot_tx($pdo, static function () use ($pdo, $slotId, $equipId, $how, $ack): array {
        $st = $pdo->prepare('SELECT s.*, e.is_placeholder AS occ_ph, e.deleted_at AS occ_retired FROM line_equipment_slots s
                               LEFT JOIN equipment e ON e.equip_id = s.allocated_equip_id WHERE s.slot_id = ? FOR UPDATE');
        $st->execute([$slotId]);
        $slot = $st->fetch(PDO::FETCH_ASSOC);
        if (!$slot) { return ['ok' => false, 'error' => 'slot_gone', 'freed' => null, 'displaced' => null]; }
        $lineId = (int)$slot['line_id'];
        $occupant = $slot['allocated_equip_id'] !== null ? (int)$slot['allocated_equip_id'] : null;
        if ($equipId === null) {
            if ($occupant !== null) {
                if ((int)$slot['occ_ph'] === 1) { return ['ok' => false, 'error' => 'placeholder', 'freed' => null, 'displaced' => null]; }
                $freed = wcc_slot_free($pdo, $occupant, 'unmapped', $how);
                return ['ok' => true, 'error' => null, 'freed' => $freed, 'displaced' => $occupant];
            }
            return ['ok' => true, 'error' => null, 'freed' => null, 'displaced' => null];
        }
        if ($occupant === $equipId) { return ['ok' => true, 'error' => null, 'freed' => null, 'displaced' => null]; }
        $m = $pdo->prepare('SELECT * FROM equipment WHERE equip_id = ? FOR UPDATE');
        $m->execute([$equipId]);
        $machine = $m->fetch(PDO::FETCH_ASSOC);
        if (!$machine || $machine['deleted_at'] !== null) { return ['ok' => false, 'error' => 'gone', 'freed' => null, 'displaced' => null]; }
        if (wcc_is_placeholder($machine)) { return ['ok' => false, 'error' => 'placeholder', 'freed' => null, 'displaced' => null]; }

        $freed = wcc_slot_free($pdo, $equipId, 'moved', $how, $ack);
        $displaced = null;
        $filled = null;
        if ($occupant !== null) {
            if ((int)$slot['occ_ph'] === 1 && $slot['occ_retired'] === null) {
                $pdo->prepare('UPDATE line_equipment_slots SET allocated_equip_id = NULL WHERE slot_id = ?')->execute([$slotId]);
                wcc_placeholder_fill($pdo, $occupant, $equipId, $how);
                $filled = $occupant;
            } else {
                wcc_slot_free($pdo, $occupant, 'replaced', $how);
                $displaced = $slot['occ_retired'] === null ? $occupant : null;
            }
        }
        $pdo->prepare('UPDATE line_equipment_slots SET allocated_equip_id = ? WHERE slot_id = ?')->execute([$equipId, $slotId]);
        wcc_audit_log('line_slot.assign', 'line_equipment_slots', (string)$slotId, null,
            ['allocated_equip_id' => $equipId, 'line_id' => $lineId, 'slot_name' => $slot['slot_name'], 'kind' => 'by_hand',
             'placeholder_id' => $filled], 'Line Config' . $how);
        if ((int)($machine['line_id'] ?? 0) !== $lineId) {
            require_once __DIR__ . '/batch_rules.php';
            $pdo->prepare('UPDATE equipment SET line_id = ? WHERE equip_id = ?')->execute([$lineId, $equipId]);
            wcc_line_sync_machines($pdo, $lineId);
            wcc_audit_log('equipment.update', 'equipment', (string)$equipId, ['line_id' => $machine['line_id']], ['line_id' => $lineId],
                'Line Config: slotted on this line' . $how);
        }
        if ($displaced !== null) {
            wcc_slot_sync_machine($pdo, $displaced, $how);   /* back through the rule on its own line */
        }
        return ['ok' => true, 'error' => null, 'freed' => $freed, 'displaced' => $displaced];
    });
}

/**
 * What the sync would do (Q5/Q6), read-only: live real machines on a line with no slot there (by the slot each would
 * take), machines in a slot on another line than their own, and slots still held by retired machines (A17). $lines
 * limits it to those lines (a verifier's own; the page syncs them all).
 * @param list<int>|null $lines
 * @return array{total:int, by_kind:array<string,int>, moved:int, retired:int, sample:list<array<string,mixed>>}
 */
function wcc_slot_sync_preview(PDO $pdo, int $sample = 50, ?array $lines = null): array
{
    [$onSlot, $onLine] = wcc_slot_sync_scope($lines);
    $out = ['total' => 0, 'by_kind' => ['placeholder' => 0, 'type' => 0, 'empty' => 0, 'new' => 0], 'moved' => 0, 'retired' => 0, 'sample' => []];
    $retired = $pdo->query('SELECT e.equip_id, e.equip_name, s.slot_name, l.name AS line_name
                              FROM line_equipment_slots s JOIN equipment e ON e.equip_id = s.allocated_equip_id
                              LEFT JOIN production_lines l ON l.line_id = s.line_id
                             WHERE e.deleted_at IS NOT NULL' . $onSlot . ' ORDER BY e.equip_name')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($retired as $r) {
        $out['retired']++;
        if (count($out['sample']) < $sample) { $out['sample'][] = ['equip_id' => (int)$r['equip_id'], 'equip_name' => $r['equip_name'], 'do' => 'free', 'line_name' => $r['line_name'], 'slot_name' => $r['slot_name']]; }
    }
    $todo = $pdo->query('SELECT e.equip_id, e.equip_name, e.equipment_type, e.line_id, l.name AS line_name, s.slot_id AS cur_slot
                           FROM equipment e
                           JOIN production_lines l ON l.line_id = e.line_id
                           LEFT JOIN line_equipment_slots s ON s.allocated_equip_id = e.equip_id
                          WHERE e.deleted_at IS NULL AND e.is_placeholder = 0 AND (s.slot_id IS NULL OR s.line_id <> e.line_id)' . $onLine . '
                          ORDER BY l.name, e.equip_name')->fetchAll(PDO::FETCH_ASSOC);
    /* the picks are simulated per line in order, so two machines of one type do not both claim the same free slot */
    $taken = [];
    foreach ($todo as $m) {
        $line = (int)$m['line_id'];
        $pick = wcc_slot_pick($pdo, $m, $line, false, $taken);
        if ($pick['slot_id'] !== null) { $taken[$pick['slot_id']] = true; }
        $out['total']++;
        $out['by_kind'][$pick['kind']]++;
        if ($m['cur_slot'] !== null) { $out['moved']++; }
        if (count($out['sample']) < $sample) {
            $out['sample'][] = ['equip_id' => (int)$m['equip_id'], 'equip_name' => $m['equip_name'], 'do' => $pick['kind'],
                                'line_name' => $m['line_name'], 'slot_name' => $pick['slot_name'], 'moved' => $m['cur_slot'] !== null];
        }
    }
    return $out;
}

/**
 * The sync's line filter as SQL: on the slot's line (retired machines) and on the machine's line (the rest). Ids only.
 * @param list<int>|null $lines
 * @return array{0:string,1:string}
 */
function wcc_slot_sync_scope(?array $lines): array
{
    if ($lines === null) { return ['', '']; }
    $in = implode(',', array_map('intval', $lines ?: [0]));
    return [" AND s.line_id IN ($in)", " AND e.line_id IN ($in)"];
}

/**
 * Do the sync, in one transaction under a lock (two people pressing "Sync now" at once run one after the other).
 * One summary audit row; each slot change writes its own.
 * @param list<int>|null $lines
 * @return array{ok:bool, error:?string, assigned:int, freed:int, by_kind:array<string,int>}
 */
function wcc_slot_sync_apply(PDO $pdo, string $how = '', ?array $lines = null): array
{
    [$onSlot, $onLine] = wcc_slot_sync_scope($lines);
    $res = ['ok' => false, 'error' => null, 'assigned' => 0, 'freed' => 0, 'by_kind' => ['placeholder' => 0, 'type' => 0, 'empty' => 0, 'new' => 0, 'exact' => 0]];
    if ((int)$pdo->query("SELECT GET_LOCK('wcc_slot_sync', 10)")->fetchColumn() !== 1) {
        $res['error'] = 'busy';
        return $res;
    }
    try {
        $pdo->beginTransaction();
        $ids = $pdo->query('SELECT e.equip_id FROM equipment e
                              JOIN line_equipment_slots s ON s.allocated_equip_id = e.equip_id
                             WHERE e.deleted_at IS NOT NULL' . $onSlot . '
                            UNION
                            SELECT e.equip_id FROM equipment e
                              JOIN production_lines l ON l.line_id = e.line_id
                              LEFT JOIN line_equipment_slots s ON s.allocated_equip_id = e.equip_id
                             WHERE e.deleted_at IS NULL AND e.is_placeholder = 0 AND (s.slot_id IS NULL OR s.line_id <> e.line_id)' . $onLine)->fetchAll(PDO::FETCH_COLUMN);
        sort($ids);
        foreach ($ids as $id) {
            $r = wcc_slot_sync_machine($pdo, (int)$id, ' (sync)' . $how);
            if ($r['freed'] !== null) { $res['freed']++; }
            if ($r['taken'] !== null) { $res['assigned']++; $res['by_kind'][$r['taken']['kind']]++; }
        }
        wcc_audit_log('line_slot.sync', 'line_equipment_slots', 'all', null,
            ['assigned' => $res['assigned'], 'freed' => $res['freed'], 'by_kind' => $res['by_kind']], 'Line slots synced with the vault' . $how);
        $pdo->commit();
        $res['ok'] = true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC line slots] sync failed: ' . $e->getMessage());
        $res['error'] = 'failed';
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('wcc_slot_sync')");
    }
    return $res;
}
