<?php
/**
 * PM setup, step 5 (OP-86 phase D, David 2026-10-17): creating a PM schedule with its level, a day interval and an
 * optional cycle interval, and its first work order.
 *
 * This was the configurator hidden in System Settings (no control opened it), with a simpler copy in the Admin Panel.
 * Both inserted whatever was posted: a blank or 0 interval became 30, retired machines were offered, nothing was
 * audited, and the first work order went out without its checklist (the Admin Panel's also without its schedule, so
 * the engine could not see it and would add a second one). Here: every field is checked, schedule and first work order
 * are written together or not at all, the work order carries the checklist snapshot the engine takes
 * (inc/pm_engine.php wcc_pm_fire) and its schedule id, and the creation is audited.
 *
 *   wcc_pm_schedule_create($pdo, $in, $actorId)   -> ['ok' => bool, 'error' => code, 'schedule_id' => int, 'wo_id' => string]
 *   wcc_pm_setup_schedules($pdo)                  -> the schedules with their machine, level and checklist names
 *
 * Error codes (each has lang pm_setup.err.<code>): bad_title, no_equipment, bad_days, bad_cycles, bad_level,
 * bad_checklist, bad_parts, failed. No side effects on include.
 */

require_once __DIR__ . '/ticketid.php';
require_once __DIR__ . '/i18n.php';   /* the open-work warnings (DR-07) */
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/pm_overlap.php';   /* OP-106: what an order holds, and what it replaces */

/**
 * @param array<string,mixed> $in  pm_title, pm_desc, pm_equipment_id, pm_frequency (days), pm_cycles (optional),
 *                                 pm_level_id (optional), pm_checklist_id (optional), pm_parts (optional list of ids)
 * @return array{ok:bool,error:string,schedule_id:int,wo_id:string}
 */
function wcc_pm_schedule_create(PDO $pdo, array $in, int $actorId): array
{
    $res = ['ok' => false, 'error' => '', 'schedule_id' => 0, 'wo_id' => ''];
    $fail = static function (string $code) use (&$res): array { $res['error'] = $code; return $res; };
    $int = static function ($v): ?int {
        $s = is_scalar($v) ? trim((string)$v) : '';
        return ($s !== '' && ctype_digit($s)) ? (int)$s : null;
    };

    $title = is_string($in['pm_title'] ?? null) ? trim((string)$in['pm_title']) : '';
    if ($title === '' || mb_strlen($title, 'UTF-8') > 255) { return $fail('bad_title'); }
    $desc = is_string($in['pm_desc'] ?? null) ? trim((string)$in['pm_desc']) : '';

    $equipId = $int($in['pm_equipment_id'] ?? null);
    $eq = $pdo->prepare('SELECT cycle_count FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
    $eq->execute([(int)$equipId]);
    $cycleNow = $eq->fetchColumn();
    if ($equipId === null || $cycleNow === false) { return $fail('no_equipment'); }

    $days = $int($in['pm_frequency'] ?? null);
    if ($days === null || $days < 1 || $days > 36500) { return $fail('bad_days'); }

    $cyclesRaw = is_scalar($in['pm_cycles'] ?? null) ? trim((string)$in['pm_cycles']) : '';
    $cycles = null;
    if ($cyclesRaw !== '') {
        $cycles = $int($cyclesRaw);
        if ($cycles === null || $cycles < 1 || $cycles > 1000000000) { return $fail('bad_cycles'); }
    }

    $levelRaw = is_scalar($in['pm_level_id'] ?? null) ? trim((string)$in['pm_level_id']) : '';
    $levelId = null;
    if ($levelRaw !== '') {
        $levelId = $int($levelRaw);
        $lv = $pdo->prepare('SELECT 1 FROM maintenance_levels WHERE id = ?');
        $lv->execute([(int)$levelId]);
        if ($levelId === null || !$lv->fetchColumn()) { return $fail('bad_level'); }
    }

    $clRaw = is_scalar($in['pm_checklist_id'] ?? null) ? trim((string)$in['pm_checklist_id']) : '';
    $checklistId = null;
    $checklistLevel = null;
    if ($clRaw !== '') {
        $checklistId = $int($clRaw);
        $cl = $pdo->prepare('SELECT level_id FROM pm_checklists WHERE checklist_id = ?');
        $cl->execute([(int)$checklistId]);
        $row = $cl->fetch(PDO::FETCH_ASSOC);
        if ($checklistId === null || !$row) { return $fail('bad_checklist'); }
        $checklistLevel = $row['level_id'] !== null ? (int)$row['level_id'] : null;
    }

    $parts = [];
    $partsIn = $in['pm_parts'] ?? [];
    if (!is_array($partsIn)) { return $fail('bad_parts'); }
    if ($partsIn !== []) {
        foreach ($partsIn as $p) {
            $pid = $int($p);
            if ($pid === null) { return $fail('bad_parts'); }
            $parts[$pid] = $pid;
        }
        $ph = implode(',', array_fill(0, count($parts), '?'));
        $known = $pdo->prepare("SELECT COUNT(*) FROM inventory_parts WHERE part_id IN ($ph)");
        $known->execute(array_values($parts));
        if ((int)$known->fetchColumn() !== count($parts)) { return $fail('bad_parts'); }
    }
    $partsJson = json_encode(array_map('strval', array_values($parts)));

    $nextCycles = $cycles !== null ? (int)$cycleNow + $cycles : null;
    try {
        $pdo->beginTransaction();
        $made = wcc_pm_schedule_insert($pdo, ['title' => $title, 'desc' => $desc, 'equipment_id' => (int)$equipId, 'parts_json' => $partsJson,
            'checklist_id' => $checklistId, 'days' => $days, 'level_id' => $levelId, 'cycles' => $cycles, 'next_cycles' => $nextCycles,
            'wo_level' => $levelId ?? $checklistLevel]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC pm_setup] create failed: ' . $e->getMessage());
        return $fail('failed');
    }
    $scheduleId = $made['schedule_id'];
    $woId = $made['wo_id'];
    wcc_audit_log('pm_schedule.create', 'pm_schedules', (string)$scheduleId, null, [
        'title' => $title, 'equipment_id' => $equipId, 'frequency_days' => $days, 'frequency_cycles' => $cycles,
        'level_id' => $levelId, 'checklist_id' => $checklistId, 'parts' => array_values($parts), 'first_work_order' => $woId,
        'actor' => $actorId,
    ], 'PM setup, step 5');
    $res['ok'] = true;
    $res['schedule_id'] = $scheduleId;
    $res['wo_id'] = $woId;
    return $res;
}

/**
 * Insert one schedule and its first work order - the one way a PM schedule is created (DR-07 A3, David 2026-10-21:
 * "one save function"): PM setup step 5 and the equipment record through wcc_pm_schedule_create(), the vault's PM dialog
 * through wcc_pm_schedules_save(). The schedule falls due one interval from today and its first work order is scheduled
 * then, both on the DATABASE clock; the work order carries the checklist snapshot the engine takes (inc/pm_engine.php
 * wcc_pm_fire) and its schedule id, so the engine sees it and adds no second one. No transaction of its own - the
 * caller holds one - and no audit row: each caller writes its own, saying where it came from.
 * OP-106: an open higher order of this machine that also does this level takes the first order at once.
 * OP-105: with 'first' (Y-m-d) the schedule is due then and gets no order: the yearly plan makes them (wo_id is '').
 *
 * @param array{title:string, desc:string, equipment_id:int, parts_json:string, checklist_id:?int, days:int, level_id:?int,
 *              cycles:?int, next_cycles:?int, wo_level:?int, first?:string} $f
 * @return array{schedule_id:int, wo_id:string, next_run:string}
 */
function wcc_pm_schedule_insert(PDO $pdo, array $f): array
{
    $nextRun = $f['first'] ?? (string)$pdo->query('SELECT DATE_ADD(CURDATE(), INTERVAL ' . (int)$f['days'] . ' DAY)')->fetchColumn();
    $c = wcc_pm_compose($pdo, (int)$f['equipment_id'], $f['checklist_id'], $f['wo_level'], $f['parts_json']);
    $pdo->prepare('INSERT INTO pm_schedules (title, description, equipment_id, assigned_to, parts_list, checklist_id,
                                             frequency_days, next_run_date, level_id, frequency_cycles, next_run_cycles)
                   VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$f['title'], $f['desc'], $f['equipment_id'], $f['parts_json'], $f['checklist_id'], $f['days'], $nextRun,
                   $f['level_id'], $f['cycles'], $f['next_cycles']]);
    $scheduleId = (int)$pdo->lastInsertId();
    if (isset($f['first'])) { return ['schedule_id' => $scheduleId, 'wo_id' => '', 'next_run' => $nextRun]; }
    $woId = wcc_insert_wo($pdo, static function () use ($pdo, $f, $c, $nextRun, $scheduleId) {
        $pdo->prepare("INSERT INTO work_orders (title, description, equipment_id, assigned_to, parts_list, checklist_data, safety_note,
                                                scheduled_date, status, level_id, pm_schedule_id, trigger_reason)
                       VALUES (?, ?, ?, NULL, ?, ?, ?, ?, 'Scheduled', ?, ?, 'manual')")
            ->execute([mb_substr((string)$f['title'], 0, 100, 'UTF-8'), 'Auto-generated from PM Schedule: ' . $f['desc'], $f['equipment_id'], $c['parts_json'], $c['tasks_json'],
                       $c['safety_note'], $nextRun, $c['level_id'], $scheduleId]);
    });
    wcc_wo_levels_write($pdo, (int)$woId, $c);
    wcc_pm_overlap_order_made($pdo, (int)$woId);
    wcc_pm_overlap_lower_due($pdo, $scheduleId, $nextRun, (int)$woId);
    return ['schedule_id' => $scheduleId, 'wo_id' => (string)$woId, 'next_run' => $nextRun];
}

/**
 * The open work orders of PM schedules (DR-07, David 2026-10-22): Scheduled or In Progress and not deleted - the same
 * "open" the PM engine uses. 'Missed' is a final status and does not count. Keyed by schedule.
 *
 * @param list<int> $scheduleIds
 * @return array<int, list<array{wo_id:int, title:string, scheduled_date:?string, status:string}>>
 */
function wcc_pm_open_work(PDO $pdo, array $scheduleIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $scheduleIds), static fn($i) => $i > 0)));
    if ($ids === []) { return []; }
    $st = $pdo->prepare("SELECT wo_id, title, scheduled_date, status, pm_schedule_id FROM work_orders
                          WHERE pm_schedule_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                            AND status IN ('Scheduled', 'In Progress') AND deleted_at IS NULL
                          ORDER BY scheduled_date, wo_id");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['pm_schedule_id']][] = ['wo_id' => (int)$r['wo_id'], 'title' => (string)$r['title'],
                                             'scheduled_date' => $r['scheduled_date'], 'status' => (string)$r['status']];
    }
    return $out;
}

/**
 * By machine: the open work orders of its PM schedules - what retiring it leaves open (DR-07: "warn, don't refuse").
 * @param list<int> $equipIds
 * @return array<int, list<array{wo_id:int, title:string, scheduled_date:?string, status:string}>>
 */
function wcc_pm_open_work_for_machines(PDO $pdo, array $equipIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $equipIds), static fn($i) => $i > 0)));
    if ($ids === []) { return []; }
    $st = $pdo->prepare('SELECT schedule_id, equipment_id FROM pm_schedules WHERE equipment_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $byMachine = [];
    $owner = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $owner[(int)$r['schedule_id']] = (int)$r['equipment_id']; }
    foreach (wcc_pm_open_work($pdo, array_keys($owner)) as $sid => $wos) {
        foreach ($wos as $wo) { $byMachine[$owner[$sid]][] = $wo; }
    }
    return $byMachine;
}

/** The work orders named in a refusal or a warning: up to five as "WO-… (date)", then how many more. */
function wcc_pm_open_work_list(array $wos): string
{
    $names = array_map(static fn($w) => wcc_wo_label($w['wo_id']) . ($w['scheduled_date'] ? ' (' . $w['scheduled_date'] . ')' : ''), array_slice($wos, 0, 5));
    $more = count($wos) - count($names);
    return implode(', ', $names) . ($more > 0 ? ' ' . __('pm.open_work.more', ['n' => $more]) : '');
}

/**
 * Change one schedule's day interval, next due date and whether it is active (OP-67, David 2026-10-21: "let anyone with
 * the PM permission create or change a schedule" from the machine's own record). The machine page's only other writer
 * is wcc_pm_schedule_create(); both live here so the rules cannot drift (DR-07 A3). Error codes: no_schedule, bad_days,
 * bad_date (a date from today up to ten years ahead), need_ack, failed. Audited (pm_schedule.update) with what changed;
 * a change of nothing writes nothing. Pausing a schedule that still has open work orders (DR-07, "warn, don't refuse")
 * needs pm_ack ticked: the work orders stay open, and the warning is written with the audit row.
 * OP-105: while the schedule has planned days, a new next date moves the earliest of them; past the one after it, or onto a day
 * that is taken or held by another job, it is refused (planned): the yearly plan is the place for that.
 *
 * @param array<string,mixed> $in  pm_frequency (days), pm_next_date (Y-m-d), pm_active ('1' or absent), pm_ack ('1')
 * @return array{ok:bool,error:string,changed:bool,warning?:string}
 */
function wcc_pm_schedule_update(PDO $pdo, int $scheduleId, array $in, int $actorId): array
{
    $res = ['ok' => false, 'error' => '', 'changed' => false];
    $st = $pdo->prepare('SELECT schedule_id, equipment_id, frequency_days, next_run_date, active FROM pm_schedules WHERE schedule_id = ?');
    $st->execute([$scheduleId]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if (!$before) { $res['error'] = 'no_schedule'; return $res; }

    $daysRaw = is_scalar($in['pm_frequency'] ?? null) ? trim((string)$in['pm_frequency']) : '';
    if ($daysRaw === '' || !ctype_digit($daysRaw) || (int)$daysRaw < 1 || (int)$daysRaw > 36500) { $res['error'] = 'bad_days'; return $res; }
    $date = is_string($in['pm_next_date'] ?? null) ? trim((string)$in['pm_next_date']) : '';
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    $ok = $d !== false && $d->format('Y-m-d') === $date;
    if ($ok) {
        $win = $pdo->prepare('SELECT ? >= CURDATE() AND ? <= CURDATE() + INTERVAL 10 YEAR');
        $win->execute([$date, $date]);
        $ok = (int)$win->fetchColumn() === 1;
    }
    if (!$ok) { $res['error'] = 'bad_date'; return $res; }
    $after = ['frequency_days' => (int)$daysRaw, 'next_run_date' => $date, 'active' => !empty($in['pm_active']) ? 1 : 0];
    $was = ['frequency_days' => (int)$before['frequency_days'], 'next_run_date' => (string)$before['next_run_date'], 'active' => (int)$before['active']];
    $changedBefore = array_diff_assoc($was, $after);
    $changedAfter = array_intersect_key($after, $changedBefore);
    $warning = null;
    if ((int)$before['active'] === 1 && $after['active'] === 0) {
        $open = wcc_pm_open_work($pdo, [$scheduleId])[$scheduleId] ?? [];
        if ($open !== []) {
            $warning = __n('pm.open_work.pause', count($open), ['n' => count($open), 'list' => wcc_pm_open_work_list($open)]);
            if (empty($in['pm_ack'])) {
                return ['ok' => false, 'error' => 'need_ack', 'changed' => false, 'warning' => $warning];
            }
        }
    }
    $res['ok'] = true;
    if ($changedAfter === []) { return $res; }
    try {
        $done = wcc_pm_tx($pdo, static function () use ($pdo, $scheduleId, $after, $was, $actorId): bool {
            $pdo->prepare('SELECT schedule_id FROM pm_schedules WHERE schedule_id = ? FOR UPDATE')->execute([$scheduleId]);
            $job = $after['next_run_date'] !== $was['next_run_date'] ? wcc_pm_plan_first($pdo, $scheduleId) : null;
            if ($job !== null) {
                $st = $pdo->prepare("SELECT (SELECT COUNT(*) FROM pm_plan_jobs WHERE schedule_id = ? AND state = 'open' AND job_id <> ? AND due_date <= ?)
                                          + (SELECT COUNT(*) FROM pm_overlaps WHERE schedule_id = ? AND due_date = ? AND state = 'covered')");
                $st->execute([$scheduleId, $job['job_id'], $after['next_run_date'], $scheduleId, $job['due_date']]);
                if ((int)$st->fetchColumn() > 0 || !wcc_pm_plan_put($pdo, $job, $after['next_run_date'])) { return false; }
                $pdo->prepare('UPDATE pm_plan_jobs SET by_hand = 1, changed_by = ?, changed_at = NOW() WHERE job_id = ?')->execute([$actorId ?: null, $job['job_id']]);
                wcc_pm_plan_audit('move', $job, ['due_date' => $job['due_date']], ['due_date' => $after['next_run_date']], $actorId, 'Equipment record');
            }
            $pdo->prepare('UPDATE pm_schedules SET frequency_days = ?, next_run_date = ?, active = ? WHERE schedule_id = ?')
                ->execute([$after['frequency_days'], $after['next_run_date'], $after['active'], $scheduleId]);
            return true;
        });
        if (!$done) { return ['ok' => false, 'error' => 'planned', 'changed' => false]; }
    } catch (Throwable $e) {
        error_log('[WCC pm_setup] update of schedule ' . $scheduleId . ' failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'failed', 'changed' => false];
    }
    wcc_audit_log('pm_schedule.update', 'pm_schedules', (string)$scheduleId, $changedBefore, $changedAfter + ['actor' => $actorId],
        'Equipment record, machine #' . (int)$before['equipment_id'] . ($warning !== null ? ' - acknowledged: ' . $warning : ''));
    $res['changed'] = true;
    return $res;
}

/** @return list<array<string,mixed>> every schedule, newest first, with its machine, level and checklist names */
function wcc_pm_setup_schedules(PDO $pdo): array
{
    return $pdo->query('SELECT s.schedule_id, s.title, s.frequency_days, s.frequency_cycles, s.next_run_date, s.next_run_cycles,
                               s.last_run_date, s.active, e.equip_name, e.deleted_at AS equip_deleted,
                               ml.level_name, c.title AS checklist_title
                          FROM pm_schedules s
                          LEFT JOIN equipment e ON e.equip_id = s.equipment_id
                          LEFT JOIN maintenance_levels ml ON ml.id = s.level_id
                          LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id
                         ORDER BY s.schedule_id DESC')->fetchAll(PDO::FETCH_ASSOC);
}
