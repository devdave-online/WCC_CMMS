<?php
/**
 * Production output -> equipment.cycle_count, so cycle-based PM can actually fire.
 *
 * David's decision, 2026-09-18 (finding G8): a closed PPR WorkBlock adds its quantity to every
 * equipment allocated to a slot on that line, the unit is configurable (good units by default,
 * or good + scrap), and the equipment vault keeps a manual correction field for meter readings
 * and mistakes.
 *
 * Three properties this code is built around, each guarded in _audit/verify_pm_cycles.php:
 *
 *   1. REPEATABLE. Each WorkBlock is counted at most once (ppr_production_logs.cycles_applied_at,
 *      migration 0040) and the accrual is safe to run as often as anything likes. A double-count
 *      here would inflate a counter that fires work orders.
 *   2. HONEST ABOUT WHAT IT DOES NOT KNOW. A line with no equipment allocated, or a PPR line with
 *      no cmms_line_id, contributes nothing and is REPORTED as skipped - not silently dropped.
 *      The finding this closes existed because a counter nothing wrote to looked fine.
 *   3. NO CLOCK GUESSING. The marker is written with the DATABASE's clock, like every other
 *      timestamp since E10, because PHP and MariaDB are an hour apart on this box.
 */

/** Which quantity counts as one cycle: 'good' (default) or 'total' (good + scrap). */
function wcc_pm_cycle_unit(PDO $pdo): string
{
    try {
        $v = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'pm_cycle_unit'")->fetchColumn();
    } catch (Throwable $e) {
        $v = false;
    }
    $v = is_string($v) ? strtolower(trim($v)) : '';
    return $v === 'total' ? 'total' : 'good';
}

/** Store the unit. Returns the value actually stored. */
function wcc_pm_cycle_unit_set(PDO $pdo, string $unit): string
{
    $unit = strtolower(trim($unit)) === 'total' ? 'total' : 'good';
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'Maintenance\', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['pm_cycle_unit', $unit]);
    return $unit;
}

/**
 * Count every closed WorkBlock that has not been counted yet into the cycle counters of the
 * equipment on its line.
 *
 * @param bool $dryRun report what would happen and write nothing
 * @return array{unit:string,blocks:int,cycles:float,equipment:int,skipped:array<int,string>,details:array<int,string>}
 */
function wcc_pm_accrue_cycles(PDO $pdo, bool $dryRun = false): array
{
    $unit = wcc_pm_cycle_unit($pdo);
    $qtyExpr = $unit === 'total'
        ? 'COALESCE(l.good_quantity, l.quantity, 0) + COALESCE(l.scrap_quantity, 0)'
        : 'COALESCE(l.good_quantity, l.quantity, 0)';

    $out = ['unit' => $unit, 'blocks' => 0, 'cycles' => 0.0, 'equipment' => 0, 'skipped' => [], 'details' => []];

    /* Closed, not voided, not yet counted. An OPEN block is still being produced into: counting
       it would count it again when it closes with a different quantity. */
    $rows = $pdo->query(
        'SELECT l.id, l.line_id, l.business_date, ' . $qtyExpr . ' AS cycles,
                pl.cmms_line_id, pl.name AS ppr_line_name
           FROM ppr_production_logs l
           LEFT JOIN ppr_lines pl ON pl.id = l.line_id
          WHERE l.status = \'closed\' AND l.voided = 0 AND l.cycles_applied_at IS NULL
          ORDER BY l.business_date, l.id'
    )->fetchAll(PDO::FETCH_ASSOC);

    if (!$rows) {
        $out['details'][] = 'no closed WorkBlocks are waiting to be counted';
        return $out;
    }

    /* DR-06: a retired machine earns nothing - retiring frees its slot (A17), and one still sitting in a slot from before
       that rule is skipped; a placeholder earns for its slot and passes the count on when a real machine fills it (d10) */
    $slotStmt = $pdo->prepare('SELECT DISTINCT s.allocated_equip_id FROM line_equipment_slots s
                                 JOIN equipment e ON e.equip_id = s.allocated_equip_id
                                WHERE s.line_id = ? AND e.deleted_at IS NULL');
    $bump = $pdo->prepare('UPDATE equipment SET cycle_count = cycle_count + ? WHERE equip_id = ?');
    $mark = $pdo->prepare('UPDATE ppr_production_logs SET cycles_applied_at = CURRENT_TIMESTAMP, cycles_applied_qty = ?
                            WHERE id = ? AND cycles_applied_at IS NULL');

    $touched = [];
    foreach ($rows as $r) {
        $cycles = (float)$r['cycles'];
        $cmmsLine = trim((string)($r['cmms_line_id'] ?? ''));
        $label = (string)($r['ppr_line_name'] ?? $r['line_id']) . ' ' . (string)$r['business_date'];

        if ($cmmsLine === '' || !ctype_digit($cmmsLine)) {
            $out['skipped'][] = "{$label}: the PPR line is not linked to a CMMS production line";
            continue;
        }
        if ($cycles <= 0) {
            /* A closed block with no output is counted (marked) so it stops being scanned. */
            if (!$dryRun) { $mark->execute([0, $r['id']]); }
            $out['blocks']++;
            continue;
        }

        $slotStmt->execute([(int)$cmmsLine]);
        $equipIds = array_map('intval', $slotStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$equipIds) {
            $out['skipped'][] = "{$label}: no equipment is allocated to a slot on CMMS line {$cmmsLine}";
            continue;
        }

        if (!$dryRun) {
            foreach ($equipIds as $eid) {
                $bump->execute([(int)round($cycles), $eid]);
                $touched[$eid] = true;
            }
            $mark->execute([$cycles, $r['id']]);
        } else {
            foreach ($equipIds as $eid) { $touched[$eid] = true; }
        }
        $out['blocks']++;
        $out['cycles'] += $cycles;
        $out['details'][] = sprintf('%s: +%s cycles to %d equipment', $label, rtrim(rtrim(number_format($cycles, 3, '.', ''), '0'), '.'), count($equipIds));
    }

    $out['equipment'] = count($touched);
    if ($out['skipped'] !== []) {
        $out['details'][] = count($out['skipped']) . ' block(s) contributed nothing - see skipped';
    }
    return $out;
}

/**
 * Manual correction from the equipment vault: set the counter to a reading, or add to it.
 * Returns the new value. Writes an audit row, because a counter that fires work orders must not
 * change without a name against it.
 */
function wcc_pm_cycle_manual(PDO $pdo, int $equipId, int $value, string $mode, array $actor, string $note = ''): int
{
    $mode = $mode === 'add' ? 'add' : 'set';
    if ($value < 0) { throw new InvalidArgumentException('a cycle count cannot be negative'); }

    $st = $pdo->prepare('SELECT equip_name, cycle_count FROM equipment WHERE equip_id = ?');
    $st->execute([$equipId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new RuntimeException('no such equipment'); }

    $before = (int)$row['cycle_count'];
    $after  = $mode === 'add' ? $before + $value : $value;
    $pdo->prepare('UPDATE equipment SET cycle_count = ? WHERE equip_id = ?')->execute([$after, $equipId]);

    $summary = sprintf('%s %s cycle counter of "%s": %d -> %d%s',
        (string)($actor['username'] ?? 'someone'),
        $mode === 'add' ? 'added to the' : 'set the',
        (string)$row['equip_name'], $before, $after,
        $note !== '' ? ' (' . $note . ')' : '');

    try {
        $pdo->prepare("INSERT INTO audit_log (module, event_id, actor_ref, username, display_name,
                            action, entity_type, entity_id, entity_label, summary)
                       VALUES ('cmms', ?, ?, ?, ?, 'modify', 'equipment', ?, ?, ?)")
            ->execute([
                'cyc_' . bin2hex(random_bytes(6)),
                (string)($actor['user_id'] ?? $actor['id'] ?? ''),
                (string)($actor['username'] ?? ''),
                (string)($actor['full_name'] ?? $actor['displayName'] ?? ''),
                (string)$equipId,
                (string)$row['equip_name'],
                $summary,
            ]);
    } catch (Throwable $e) {
        /* the counter change is the operation; a failed trail entry must not hide it, but it
           must not pass silently either */
        error_log('pm_cycles: audit row failed for equipment ' . $equipId . ': ' . $e->getMessage());
    }

    return $after;
}
