<?php
/**
 * Overlaps of maintenance levels (OP-106; pm_overlaps, migration 0099).
 *
 * When an order for a machine also does level X and that machine's own level X job is due around the same time, the higher order
 * replaces it: no second order. The lower schedule is left as it is until the higher order is finished; then it counts as done
 * and its next date and cycle target start from that day. If the higher order is missed, cancelled or gone, nothing has to be
 * put back but the order that was taken: the schedule is still due.
 *
 *   state   covered   the higher one does it (covering_wo_id NULL: its order is not made yet)
 *           ask       the planner has to decide; until then both are made
 *           separate  both are done: the planner said so, or the lower order had been started
 *           done      finished with the higher order            returned   the lower job came back
 *
 * SAME TIME: so many days apart at most (a setting), and never more than half the lower job's own interval, or a weekly job
 * would be swallowed by everything around it. A covered job also comes back when the higher order is later than one whole
 * interval of the lower job.
 * TASKS: when the lower checklist has tasks the higher order does not hold, nothing is replaced by itself: the planner is asked.
 * An order taken is closed as Cancelled with covered_by_wo_id, so the figures can leave it out. One somebody started is left alone.
 *
 * A YEARLY PLAN (OP-105, inc/pm_plan.php) gives a schedule many known days. Then a row is about one of them, found by due_date, and
 * several may be open at once; the lower job's other days stay where the plan put them.
 *
 * Every door may call these, as often as it likes; the PM run settles whatever a door did not (wcc_pm_overlap_settle).
 *
 *   wcc_pm_overlap_order_made()   a higher order was made: which lower jobs does it take
 *   wcc_pm_overlap_lower_due()    a lower job is due or its order was made: is there a higher one that holds it
 *   wcc_pm_overlap_settle()       higher orders that are finished, missed, cancelled or gone
 *   wcc_pm_order_closed()         for the doors that close an order
 *   wcc_pm_overlap_decide()       the planner's own decision for one case
 *   wcc_pm_overlap_list()         for the calendar, foreseen ones included
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_levels.php';
require_once __DIR__ . '/pm_plan.php';
require_once __DIR__ . '/ticketid.php';

const WCC_PM_OVERLAP_DAYS_DEFAULT = 7;
const WCC_PM_OVERLAP_DAYS_MAX = 60;

/** @return array{mode:string, days:int} */
function wcc_pm_overlap_settings(PDO $pdo): array
{
    $v = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('pm.overlap.mode', 'pm.overlap.days')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $days = (string)($v['pm.overlap.days'] ?? '');
    return ['mode' => ($v['pm.overlap.mode'] ?? '') === 'ask' ? 'ask' : 'auto',
            'days' => ctype_digit($days) && (int)$days <= WCC_PM_OVERLAP_DAYS_MAX ? (int)$days : WCC_PM_OVERLAP_DAYS_DEFAULT];
}

/** @return ?string an error in words, or null */
function wcc_pm_overlap_settings_save(PDO $pdo, array $in): ?string
{
    $mode = is_string($in['mode'] ?? null) ? $in['mode'] : '';
    $days = is_scalar($in['days'] ?? null) ? trim((string)$in['days']) : '';
    if (!in_array($mode, ['auto', 'ask'], true)) { return __('pm_overlap.err_mode'); }
    if (!ctype_digit($days) || (int)$days > WCC_PM_OVERLAP_DAYS_MAX) { return __('pm_overlap.err_days', ['max' => WCC_PM_OVERLAP_DAYS_MAX]); }
    $was = wcc_pm_overlap_settings($pdo);
    $now = ['mode' => $mode, 'days' => (int)$days];
    if ($was === $now) { return null; }
    $st = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Maintenance', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $st->execute(['pm.overlap.mode', $mode]);
    $st->execute(['pm.overlap.days', (string)(int)$days]);
    wcc_audit_log('pm_overlap.settings', 'app_settings', 'pm.overlap', $was, $now, 'PM setup, step 1');
    return null;
}

function wcc_pm_days_apart(string $a, string $b): int
{
    return (int)round(abs(strtotime($a . ' 12:00:00') - strtotime($b . ' 12:00:00')) / 86400);
}

/** How many days apart still count as the same time, for a lower job with this interval. */
function wcc_pm_overlap_window(array $settings, ?int $freqDays): int
{
    return $freqDays !== null && $freqDays > 0 ? min($settings['days'], intdiv($freqDays, 2)) : $settings['days'];
}

/** How many of the lower checklist's tasks the higher order does not hold. */
function wcc_pm_overlap_extra(PDO $pdo, ?int $lowerChecklist, array $higherTasks): int
{
    if ($lowerChecklist === null) { return 0; }
    $have = [];
    foreach ($higherTasks as $t) { $have[wcc_pm_task_key($t)] = true; }
    $n = 0;
    foreach (wcc_checklist_tasks($pdo, $lowerChecklist) as $t) { $n += isset($have[wcc_pm_task_key($t)]) ? 0 : 1; }
    return $n;
}

/** A schedule with its level (its own, else its checklist's) and its machine's counter. */
function wcc_pm_schedule_row(PDO $pdo, int $scheduleId, bool $lock = false): ?array
{
    if ($lock) { $pdo->prepare('SELECT schedule_id FROM pm_schedules WHERE schedule_id = ? FOR UPDATE')->execute([$scheduleId]); }
    $st = $pdo->prepare('SELECT s.*, COALESCE(s.level_id, c.level_id) AS eff_level, e.cycle_count, e.equip_name, e.deleted_at AS equip_retired_at
                           FROM pm_schedules s LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id LEFT JOIN equipment e ON e.equip_id = s.equipment_id
                          WHERE s.schedule_id = ?');
    $st->execute([$scheduleId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** One line in the audit trail of each order (or schedule) the overlap names. */
function wcc_pm_overlap_audit(PDO $pdo, array $o, string $what, ?int $actor): void
{
    $row = ['overlap_id' => (int)$o['overlap_id'], 'state' => $o['state'], 'reason' => $o['reason'], 'lower_schedule' => $o['schedule_id'], 'due_date' => $o['due_date'],
            'covered_order' => $o['covered_wo_id'], 'higher_order' => $o['covering_wo_id'], 'higher_schedule' => $o['covering_schedule_id'], 'by' => $actor === null ? 'setting' : 'planner'];
    $on = [];
    if ($o['covering_wo_id'] !== null) { $on[] = ['work_orders', (string)$o['covering_wo_id']]; }
    if ($o['covered_wo_id'] !== null) { $on[] = ['work_orders', (string)$o['covered_wo_id']]; }
    elseif ($o['schedule_id'] !== null) { $on[] = ['pm_schedules', (string)$o['schedule_id']]; }
    foreach ($on as [$type, $id]) { wcc_audit_log('pm_overlap.' . $what, $type, $id, null, $row, $actor === null ? 'PM overlap, by the setting' : 'PM overlap, decided by the planner'); }
}

/** @return ?array<string,mixed> */
function wcc_pm_overlap_get(PDO $pdo, int $id, bool $lock = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM pm_overlaps WHERE overlap_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Close the lower order as covered. False when somebody has started or closed it. */
function wcc_pm_overlap_take(PDO $pdo, int $lowerWo, int $higherWo): bool
{
    $st = $pdo->prepare("UPDATE work_orders SET status = 'Cancelled', covered_by_wo_id = ? WHERE wo_id = ? AND status = 'Scheduled' AND started_at IS NULL AND deleted_at IS NULL");
    $st->execute([$higherWo, $lowerWo]);
    if ($st->rowCount() !== 1) { return false; }
    /* what it covered itself is free again; the higher order looks at those jobs next */
    wcc_pm_overlap_settle($pdo, $lowerWo);
    return true;
}

/** Open the lower order again. */
function wcc_pm_overlap_give_back(PDO $pdo, array $o): void
{
    if ($o['covered_wo_id'] === null) { return; }
    $pdo->prepare("UPDATE work_orders SET status = 'Scheduled', covered_by_wo_id = NULL WHERE wo_id = ? AND status = 'Cancelled' AND covered_by_wo_id <=> ?")
        ->execute([(int)$o['covered_wo_id'], $o['covering_wo_id']]);
}

/** @param array<string,mixed> $set columns to change */
function wcc_pm_overlap_set(PDO $pdo, array $o, array $set, string $what, ?int $actor): array
{
    $end = in_array($set['state'] ?? '', ['done', 'returned'], true);
    $cols = array_keys($set);
    $pdo->prepare('UPDATE pm_overlaps SET ' . implode(', ', array_map(static fn(string $c): string => "`$c` = ?", $cols))
        . ($end ? ', closed_at = NOW()' : ', closed_at = NULL') . ($actor !== null ? ', decided_by = ' . $actor . ', decided_at = NOW()' : '') . ' WHERE overlap_id = ?')
        ->execute([...array_values($set), (int)$o['overlap_id']]);
    $o = (array)wcc_pm_overlap_get($pdo, (int)$o['overlap_id']);
    wcc_pm_overlap_audit($pdo, $o, $what, $actor);
    return $o;
}

/**
 * Record that a lower job meets a higher one, and act on it. The caller holds the transaction and the lower schedule's row.
 * $h: the higher job: wo_id (null = not made yet), schedule_id, date, tasks. $lowerWo: the lower order, when there is one.
 */
function wcc_pm_overlap_new(PDO $pdo, array $settings, array $lower, string $due, ?int $lowerWo, bool $started, array $h): array
{
    $extra = wcc_pm_overlap_extra($pdo, $lower['checklist_id'] !== null ? (int)$lower['checklist_id'] : null, $h['tasks']);
    [$state, $reason] = match (true) {
        $started => ['separate', 'started'],
        $extra > 0 => ['ask', 'tasks'],
        $settings['mode'] === 'ask' => ['ask', ''],
        default => ['covered', ''],
    };
    if ($state === 'covered' && $lowerWo !== null && $h['wo_id'] !== null && !wcc_pm_overlap_take($pdo, $lowerWo, (int)$h['wo_id'])) {
        [$state, $reason] = ['separate', 'started'];
    }
    $pdo->prepare('INSERT INTO pm_overlaps (equipment_id, level_id, schedule_id, due_date, covered_wo_id, covering_schedule_id, covering_wo_id, covering_date, state, reason, extra_tasks)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$lower['equipment_id'], (int)$lower['eff_level'], (int)$lower['schedule_id'], $due, $lowerWo, $h['schedule_id'], $h['wo_id'], $h['date'], $state, $reason, $extra]);
    $o = (array)wcc_pm_overlap_get($pdo, (int)$pdo->lastInsertId());
    wcc_pm_overlap_audit($pdo, $o, $state === 'covered' ? 'covered' : ($state === 'ask' ? 'asked' : 'separate'), null);
    return $o;
}

/** The lower schedule's open orders, the ones nearest to a day first. @return list<array<string,mixed>> */
function wcc_pm_overlap_open_orders(PDO $pdo, int $scheduleId, string $near): array
{
    $st = $pdo->prepare("SELECT wo_id, scheduled_date, status, started_at FROM work_orders WHERE pm_schedule_id = ? AND status IN ('Scheduled', 'In Progress')
                          AND deleted_at IS NULL ORDER BY ABS(DATEDIFF(COALESCE(scheduled_date, CURDATE()), ?)), wo_id");
    $st->execute([$scheduleId, $near]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** The lower order an overlap is about: the planned day's own, else the open one nearest to the day. @return ?array<string,mixed> */
function wcc_pm_overlap_lower_order(PDO $pdo, int $scheduleId, string $due): ?array
{
    $job = wcc_pm_plan_on($pdo, $scheduleId, $due);
    foreach (wcc_pm_overlap_open_orders($pdo, $scheduleId, $due) as $w) {
        if ($job === null || (int)$job['wo_id'] === (int)$w['wo_id']) { return $w; }
    }
    return null;
}

/**
 * A planned day moved (OP-105): the rows that name it follow, and one that no longer is the same time comes back.
 * $wo: the day's order, when it has one.
 */
function wcc_pm_overlap_moved(PDO $pdo, int $scheduleId, string $from, string $to, ?int $wo): void
{
    $settings = wcc_pm_overlap_settings($pdo);
    $st = $pdo->prepare("SELECT o.*, s.frequency_days FROM pm_overlaps o LEFT JOIN pm_schedules s ON s.schedule_id = o.schedule_id
                          WHERE o.state IN ('covered', 'ask', 'separate') AND ((o.schedule_id = ? AND o.due_date = ?)
                             OR o.covering_wo_id = ? OR (o.covering_wo_id IS NULL AND o.covering_schedule_id = ? AND o.covering_date = ?)) ORDER BY o.overlap_id FOR UPDATE");
    $st->execute([$scheduleId, $from, $wo, $scheduleId, $from]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $col = (int)$o['schedule_id'] === $scheduleId && $o['due_date'] === $from ? 'due_date' : 'covering_date';
        $other = (string)$o[$col === 'due_date' ? 'covering_date' : 'due_date'];
        if (wcc_pm_days_apart($to, $other) <= wcc_pm_overlap_window($settings, $o['frequency_days'] !== null ? (int)$o['frequency_days'] : null)) {
            $pdo->prepare("UPDATE pm_overlaps SET `$col` = ? WHERE overlap_id = ?")->execute([$to, (int)$o['overlap_id']]);
            continue;
        }
        if ($o['state'] === 'covered') { wcc_pm_overlap_give_back($pdo, $o); }
        wcc_pm_overlap_set($pdo, $o, ['state' => 'returned', 'reason' => 'moved'], 'returned', null);
    }
}

/** Is the cycle target of this schedule reached? */
function wcc_pm_cycles_due(array $s): bool
{
    return !empty($s['frequency_cycles']) && $s['next_run_cycles'] !== null && (int)$s['cycle_count'] >= (int)$s['next_run_cycles'];
}

/**
 * An order was made. If it also does lower levels, take the machine's own jobs of those levels that are due around then.
 * $planDay: the planned day it was made for; what waited for that day knows its order now.
 * @return list<array<string,mixed>> the overlaps it met
 */
function wcc_pm_overlap_order_made(PDO $pdo, int $woId, ?string $today = null, ?string $planDay = null): array
{
    $st = $pdo->prepare('SELECT l.level_id FROM work_order_levels l LEFT JOIN maintenance_levels m ON m.id = l.level_id WHERE l.wo_id = ? AND l.is_own = 0 ORDER BY m.sort_order DESC');
    $st->execute([$woId]);
    $levels = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($levels === []) { return []; }
    return wcc_pm_tx($pdo, static function () use ($pdo, $woId, $levels, $today, $planDay): array {
        $st = $pdo->prepare('SELECT wo_id, equipment_id, pm_schedule_id, scheduled_date, checklist_data FROM work_orders WHERE wo_id = ?');
        $st->execute([$woId]);
        $wo = $st->fetch(PDO::FETCH_ASSOC);
        if (!$wo || $wo['equipment_id'] === null) { return []; }
        $settings = wcc_pm_overlap_settings($pdo);
        $today ??= (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        $h = ['wo_id' => $woId, 'schedule_id' => $wo['pm_schedule_id'] !== null ? (int)$wo['pm_schedule_id'] : null,
              'date' => (string)($wo['scheduled_date'] ?? $today), 'tasks' => wcc_wo_tasks($wo['checklist_data'])];
        $out = [];
        /* what waited for this order knows it now */
        if ($h['schedule_id'] !== null) {
            $st = $pdo->prepare("SELECT overlap_id, schedule_id, covering_date FROM pm_overlaps WHERE covering_schedule_id = ? AND covering_wo_id IS NULL AND state IN ('covered', 'ask', 'separate')");
            $st->execute([$h['schedule_id']]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                /* it waits for another planned day */
                if ($r['covering_date'] !== ($planDay ?? $h['date']) && wcc_pm_plan_on($pdo, $h['schedule_id'], (string)$r['covering_date']) !== null) { continue; }
                if ($r['schedule_id'] !== null) { wcc_pm_schedule_row($pdo, (int)$r['schedule_id'], true); }
                $o = wcc_pm_overlap_get($pdo, (int)$r['overlap_id'], true);
                if ($o === null || $o['covering_wo_id'] !== null || $o['state'] === 'returned') { continue; }
                $near = wcc_pm_days_apart((string)$o['due_date'], $h['date']) <= WCC_PM_OVERLAP_DAYS_MAX;
                $out[] = $near ? wcc_pm_overlap_set($pdo, $o, ['covering_wo_id' => $woId, 'covering_date' => $h['date']], 'order_made', null)
                               : wcc_pm_overlap_set($pdo, $o, ['state' => 'returned', 'reason' => 'moved'], 'returned', null);
            }
        }
        $ids = $pdo->prepare('SELECT s.schedule_id FROM pm_schedules s LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id
                               WHERE s.equipment_id = ? AND s.active = 1 AND COALESCE(s.level_id, c.level_id) = ? AND NOT (s.schedule_id <=> ?) ORDER BY s.schedule_id');
        $met = $pdo->prepare("SELECT COUNT(*) FROM pm_overlaps WHERE schedule_id = ? AND ((covering_wo_id = ? AND reason NOT IN ('covered', 'moved')) OR (state = 'covered' AND ? = 0))");
        $held = $pdo->prepare("SELECT COUNT(*) FROM pm_overlaps WHERE schedule_id = ? AND state = 'covered' AND due_date = ?");
        foreach ($levels as $lid) {
            $ids->execute([(int)$wo['equipment_id'], $lid, $h['schedule_id']]);
            foreach (array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN)) as $sid) {
                $s = wcc_pm_schedule_row($pdo, $sid, true);
                if ($s === null) { continue; }
                $days = wcc_pm_plan_days($pdo, $sid, $h['date']);
                $met->execute([$sid, $woId, $days !== [] ? 1 : 0]);
                if ((int)$met->fetchColumn() > 0) { continue; }
                $window = wcc_pm_overlap_window($settings, $s['frequency_days'] !== null ? (int)$s['frequency_days'] : null);
                $open = wcc_pm_overlap_open_orders($pdo, $sid, $h['date']);
                $near = $open !== [] ? wcc_pm_days_apart((string)($open[0]['scheduled_date'] ?? $today), $h['date']) : PHP_INT_MAX;
                if ($days !== [] && wcc_pm_days_apart($days[0], $h['date']) < $near) {   /* the nearest planned day has no order yet */
                    $held->execute([$sid, $days[0]]);
                    if (wcc_pm_days_apart($days[0], $h['date']) > $window || (int)$held->fetchColumn() > 0) { continue; }
                    $out[] = wcc_pm_overlap_new($pdo, $settings, $s, $days[0], null, false, $h);
                    continue;
                }
                if ($open !== []) {
                    $w = $open[0];
                    $due = (string)($w['scheduled_date'] ?? $today);
                    if (wcc_pm_days_apart($due, $h['date']) > $window) { continue; }
                    $out[] = wcc_pm_overlap_new($pdo, $settings, $s, $due, (int)$w['wo_id'], $w['status'] !== 'Scheduled' || $w['started_at'] !== null, $h);
                    continue;
                }
                $due = wcc_pm_cycles_due($s) ? $today : (string)$s['next_run_date'];
                if ($due === '' || wcc_pm_days_apart($due, $h['date']) > $window) { continue; }
                $out[] = wcc_pm_overlap_new($pdo, $settings, $s, $due, null, false, $h);
            }
        }
        return $out;
    });
}

/**
 * A lower job is due ($lowerWo null), or its order was just made: does a higher job hold it? $due: the day it is due.
 * @return ?array<string,mixed> the overlap while the higher job holds it; null = make (keep) the lower order
 */
function wcc_pm_overlap_lower_due(PDO $pdo, int $scheduleId, string $due, ?int $lowerWo = null, ?string $today = null, bool $dry = false): ?array
{
    return wcc_pm_tx($pdo, static function () use ($pdo, $scheduleId, $due, $lowerWo, $today, $dry): ?array {
        $s = wcc_pm_schedule_row($pdo, $scheduleId, !$dry);
        if ($s === null || $s['eff_level'] === null || $s['equipment_id'] === null) { return null; }
        $settings = wcc_pm_overlap_settings($pdo);
        $today ??= (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        $freq = $s['frequency_days'] !== null ? (int)$s['frequency_days'] : null;
        $window = wcc_pm_overlap_window($settings, $freq);
        $planned = wcc_pm_plan_on($pdo, $scheduleId, $due) !== null ? 1 : 0;

        /* 1. a higher job already holds it */
        $st = $pdo->prepare("SELECT * FROM pm_overlaps WHERE schedule_id = ? AND state = 'covered' AND (? = 0 OR due_date = ?) ORDER BY overlap_id LIMIT 1" . ($dry ? '' : ' FOR UPDATE'));
        $st->execute([$scheduleId, $planned, $due]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if ($o) {
            $from = max((string)$o['covering_date'], (string)$o['due_date']);
            if ($o['covering_wo_id'] !== null) {
                if ($freq === null || $freq < 1 || $today <= date('Y-m-d', (int)strtotime($from . ' +' . $freq . ' day'))) { return $o; }
                $why = 'late';
            } else {
                $h = wcc_pm_schedule_row($pdo, (int)$o['covering_schedule_id']);
                $next = $h !== null ? (wcc_pm_plan_days($pdo, (int)$h['schedule_id'], (string)$o['covering_date'])[0] ?? (string)$h['next_run_date']) : '';
                if ($h !== null && (int)$h['active'] === 1 && $h['equip_retired_at'] === null && $next >= $today
                    && wcc_pm_days_apart($next, (string)$o['due_date']) <= $window) { return $o; }
                $why = 'moved';
            }
            if (!$dry) {
                wcc_pm_overlap_give_back($pdo, $o);
                wcc_pm_overlap_set($pdo, $o, ['state' => 'returned', 'reason' => $why], 'returned', null);
            }
            if ($why === 'late') { return null; }
        }

        /* 2. an open order that also does this level */
        $st = $pdo->prepare("SELECT w.wo_id, w.pm_schedule_id, w.scheduled_date, w.started_at, w.status, w.checklist_data FROM work_orders w
                               JOIN work_order_levels l ON l.wo_id = w.wo_id AND l.level_id = ? AND l.is_own = 0
                              WHERE w.equipment_id = ? AND w.status IN ('Scheduled', 'In Progress') AND w.deleted_at IS NULL AND NOT (w.pm_schedule_id <=> ?)
                              ORDER BY ABS(DATEDIFF(COALESCE(w.scheduled_date, CURDATE()), ?)), w.wo_id");
        $st->execute([(int)$s['eff_level'], (int)$s['equipment_id'], $scheduleId, $due]);
        $known = $pdo->prepare("SELECT * FROM pm_overlaps WHERE schedule_id = ? AND covering_wo_id = ? AND reason NOT IN ('covered', 'moved') ORDER BY overlap_id DESC LIMIT 1");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $date = (string)($w['scheduled_date'] ?? $today);
            /* in progress: it is being done from its start on */
            $began = $w['status'] === 'In Progress' && $w['started_at'] !== null ? substr((string)$w['started_at'], 0, 10) : $date;
            if (min(wcc_pm_days_apart($due, $date), wcc_pm_days_apart($due, $began)) > $window) { continue; }
            $known->execute([$scheduleId, (int)$w['wo_id']]);
            if ($known->fetch(PDO::FETCH_ASSOC)) { continue; }   /* decided before: asked, both, or it came back */
            $h = ['wo_id' => (int)$w['wo_id'], 'schedule_id' => $w['pm_schedule_id'] !== null ? (int)$w['pm_schedule_id'] : null, 'date' => $date, 'tasks' => wcc_wo_tasks($w['checklist_data'])];
            return wcc_pm_overlap_met($pdo, $settings, $s, $due, $lowerWo, $h, $dry);
        }

        /* 3. a higher schedule falls due soon and will do this level */
        foreach (wcc_pm_overlap_higher($pdo, $s, $due, $window) as $hs) {
            $date = (string)$hs['next_run_date'];
            if ($date < $today || wcc_pm_days_apart($due, $date) > $window) { continue; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM pm_overlaps WHERE schedule_id = ? AND covering_schedule_id = ? AND covering_wo_id IS NULL AND state IN ('ask', 'separate')
                                    AND (? = 0 OR due_date = ?) AND (? = 0 OR covering_date = ?)");
            $st->execute([$scheduleId, (int)$hs['schedule_id'], $planned, $due, $hs['planned'], $date]);
            if ((int)$st->fetchColumn() > 0) { continue; }
            return wcc_pm_overlap_met($pdo, $settings, $s, $due, $lowerWo, ['wo_id' => null, 'schedule_id' => (int)$hs['schedule_id'], 'date' => $date, 'tasks' => $hs['tasks']], $dry);
        }
        return null;
    });
}

/** @return ?array<string,mixed> the overlap when the higher job holds the lower one */
function wcc_pm_overlap_met(PDO $pdo, array $settings, array $s, string $due, ?int $lowerWo, array $h, bool $dry): ?array
{
    if ($dry) {
        $extra = wcc_pm_overlap_extra($pdo, $s['checklist_id'] !== null ? (int)$s['checklist_id'] : null, $h['tasks']);
        return $extra === 0 && $settings['mode'] === 'auto' ? ['covering_wo_id' => $h['wo_id'], 'covering_schedule_id' => $h['schedule_id'], 'covering_date' => $h['date']] : null;
    }
    /* an order that exists waits for the higher order to exist too: it is closed only then */
    if ($lowerWo !== null && $h['wo_id'] === null) { return null; }
    $o = wcc_pm_overlap_new($pdo, $settings, $s, $due, $lowerWo, false, $h);
    return $o['state'] === 'covered' ? $o : null;
}

/**
 * The machine's active schedules whose next order will also do this schedule's level: their next day while they have no open order,
 * or their planned day nearest to $due.
 * @return list<array<string,mixed>> with 'tasks' and 'planned'
 */
function wcc_pm_overlap_higher(PDO $pdo, array $s, string $due, int $window): array
{
    $st = $pdo->prepare("SELECT s.schedule_id, s.checklist_id, s.level_id, s.parts_list, 1 AS planned, j.due_date AS next_run_date FROM pm_schedules s
                           JOIN pm_checklist_includes i ON i.checklist_id = s.checklist_id AND i.level_id = ?
                           JOIN pm_plan_jobs j ON j.schedule_id = s.schedule_id AND j.state = 'open' AND j.due_date BETWEEN DATE_SUB(?, INTERVAL ? DAY) AND DATE_ADD(?, INTERVAL ? DAY)
                          WHERE s.equipment_id = ? AND s.active = 1 AND s.schedule_id <> ?
                         UNION ALL
                         SELECT s.schedule_id, s.checklist_id, s.level_id, s.parts_list, 0, s.next_run_date FROM pm_schedules s
                           JOIN pm_checklist_includes i ON i.checklist_id = s.checklist_id AND i.level_id = ?
                          WHERE s.equipment_id = ? AND s.active = 1 AND s.schedule_id <> ? AND s.next_run_date IS NOT NULL
                            AND NOT EXISTS (SELECT 1 FROM work_orders w WHERE w.pm_schedule_id = s.schedule_id AND w.status IN ('Scheduled', 'In Progress') AND w.deleted_at IS NULL)
                            AND NOT EXISTS (SELECT 1 FROM pm_plan_jobs j WHERE j.schedule_id = s.schedule_id AND j.state = 'open')
                          ORDER BY next_run_date, schedule_id");
    $ids = [(int)$s['equipment_id'], (int)$s['schedule_id']];
    $st->execute([(int)$s['eff_level'], $due, $window, $due, $window, ...$ids, (int)$s['eff_level'], ...$ids]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = wcc_pm_compose($pdo, (int)$s['equipment_id'], (int)$r['checklist_id'], $r['level_id'] !== null ? (int)$r['level_id'] : null);
        foreach ($c['levels'] as $l) {
            if (!$l['own'] && $l['level_id'] === (int)$s['eff_level']) { $out[] = $r + ['tasks' => $c['tasks']]; break; }
        }
    }
    return $out;
}

/**
 * A schedule's work was done on this day: its next date and cycle target start from there. $due: the day it was due; when that is a
 * planned day it is done, and the next planned one stays where it is.
 */
function wcc_pm_schedule_served(PDO $pdo, int $scheduleId, string $day, ?string $due = null): void
{
    if ($due !== null) {
        $pdo->prepare("UPDATE pm_plan_jobs SET state = 'done', version = version + 1 WHERE schedule_id = ? AND due_date = ? AND state = 'open'")->execute([$scheduleId, $due]);
    }
    $pdo->prepare('UPDATE pm_schedules s LEFT JOIN equipment e ON e.equip_id = s.equipment_id
                      SET s.next_run_date = IF(COALESCE(s.frequency_days, 0) > 0, DATE_ADD(?, INTERVAL s.frequency_days DAY), s.next_run_date),
                          s.next_run_cycles = IF(COALESCE(s.frequency_cycles, 0) > 0, COALESCE(e.cycle_count, 0) + s.frequency_cycles, s.next_run_cycles),
                          s.last_run_date = ?, s.last_run_cycles = e.cycle_count
                    WHERE s.schedule_id = ?')->execute([$day, $day, $scheduleId]);
    wcc_pm_plan_sync($pdo, $scheduleId, $day);
}

/**
 * Higher orders that ended: finished = the lower job is done with it, else it comes back. All of them, or one order's.
 * @return array{done:int, returned:int}
 */
function wcc_pm_overlap_settle(PDO $pdo, ?int $woId = null): array
{
    $out = ['done' => 0, 'returned' => 0];
    $again = [];
    $st = $pdo->prepare("SELECT o.overlap_id FROM pm_overlaps o LEFT JOIN work_orders w ON w.wo_id = o.covering_wo_id
                          WHERE o.state IN ('covered', 'ask') AND o.covering_wo_id IS NOT NULL" . ($woId !== null ? ' AND o.covering_wo_id = ?' : '')
        . " AND (w.wo_id IS NULL OR w.deleted_at IS NOT NULL OR w.status IN ('Completed', 'Missed', 'Cancelled')) ORDER BY o.overlap_id");
    $st->execute($woId !== null ? [$woId] : []);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        $r = wcc_pm_tx($pdo, static function () use ($pdo, $id, &$again): string {
            $o = wcc_pm_overlap_get($pdo, $id);
            if ($o !== null && $o['schedule_id'] !== null) { wcc_pm_schedule_row($pdo, (int)$o['schedule_id'], true); }
            $o = wcc_pm_overlap_get($pdo, $id, true);
            if ($o === null || !in_array($o['state'], ['covered', 'ask'], true)) { return ''; }
            $st = $pdo->prepare('SELECT status, deleted_at, covered_by_wo_id, DATE(COALESCE(completed_date, NOW())) AS day FROM work_orders WHERE wo_id = ?');
            $st->execute([(int)$o['covering_wo_id']]);
            $w = $st->fetch(PDO::FETCH_ASSOC);
            $end = !$w || $w['deleted_at'] !== null ? 'deleted' : match ((string)$w['status']) {
                'Completed' => 'done', 'Missed' => 'missed', 'Cancelled' => $w['covered_by_wo_id'] !== null ? 'covered' : 'cancelled', default => '',
            };
            if ($end === '') { return ''; }
            if ($o['state'] === 'ask') {   /* nobody decided: the lower job stood on its own all along */
                wcc_pm_overlap_set($pdo, $o, ['state' => 'separate', 'reason' => 'undecided'], 'separate', null);
                return '';
            }
            if ($end === 'done') {
                if ($o['schedule_id'] !== null) { wcc_pm_schedule_served($pdo, (int)$o['schedule_id'], (string)$w['day'], (string)$o['due_date']); }
                wcc_pm_overlap_set($pdo, $o, ['state' => 'done', 'reason' => ''], 'done', null);
                return 'done';
            }
            wcc_pm_overlap_give_back($pdo, $o);
            if ($o['covered_wo_id'] !== null) { $again[] = (int)$o['covered_wo_id']; }
            wcc_pm_overlap_set($pdo, $o, ['state' => 'returned', 'reason' => $end], 'returned', null);
            return 'returned';
        });
        if ($r !== '') { $out[$r]++; }
    }
    /* an order that came back does its own lower levels again */
    foreach ($again as $wo) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM work_orders WHERE wo_id = ? AND status = 'Scheduled' AND deleted_at IS NULL");
        $st->execute([$wo]);
        if ((int)$st->fetchColumn() === 1) { wcc_pm_overlap_order_made($pdo, $wo); }
    }
    return $out;
}

/**
 * For the doors that close an order, after their own commit. A failure is logged: the next PM run settles it.
 */
function wcc_pm_order_closed(PDO $pdo, int $woId): void
{
    try {
        /* the phone may finish an order after somebody marked it missed: what came back then and was not begun is done after all */
        $st = $pdo->prepare("SELECT o.overlap_id FROM pm_overlaps o JOIN work_orders w ON w.wo_id = o.covering_wo_id AND w.status = 'Completed' WHERE o.covering_wo_id = ? AND o.state = 'returned' AND o.reason = 'missed'");
        $st->execute([$woId]);
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            wcc_pm_tx($pdo, static function () use ($pdo, $id, $woId): void {
                $o = wcc_pm_overlap_get($pdo, $id);
                if ($o === null || $o['schedule_id'] === null) { return; }
                wcc_pm_schedule_row($pdo, (int)$o['schedule_id'], true);
                $open = wcc_pm_overlap_lower_order($pdo, (int)$o['schedule_id'], (string)$o['due_date']);
                if ($open !== null && !wcc_pm_overlap_take($pdo, (int)$open['wo_id'], $woId)) { return; }
                wcc_pm_overlap_set($pdo, $o, ['state' => 'covered', 'reason' => ''] + ($open !== null ? ['covered_wo_id' => (int)$open['wo_id']] : []), 'covered', null);
            });
        }
        wcc_pm_overlap_settle($pdo, $woId);
        /* A schedule's first order is made with the schedule, for its first due day. Finished, it has served that day: without
           this the run would make a second order for it. */
        $st = $pdo->prepare("SELECT s.schedule_id, DATE(COALESCE(w.completed_date, NOW())) AS day FROM work_orders w JOIN pm_schedules s ON s.schedule_id = w.pm_schedule_id
                              WHERE w.wo_id = ? AND w.status = 'Completed' AND s.next_run_date <= w.scheduled_date
                                AND NOT EXISTS (SELECT 1 FROM pm_plan_jobs j WHERE j.wo_id = w.wo_id)");
        $st->execute([$woId]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if ($s) { wcc_pm_schedule_served($pdo, (int)$s['schedule_id'], (string)$s['day']); }
        /* a planned day's order was made ahead: the next cycle target counts from the day it was finished */
        $pdo->prepare("UPDATE pm_schedules s JOIN pm_plan_jobs j ON j.schedule_id = s.schedule_id JOIN work_orders w ON w.wo_id = j.wo_id AND w.status = 'Completed' JOIN equipment e ON e.equip_id = s.equipment_id
                          SET s.next_run_cycles = e.cycle_count + s.frequency_cycles, s.last_run_cycles = e.cycle_count WHERE w.wo_id = ? AND s.frequency_cycles > 0")->execute([$woId]);
    } catch (Throwable $e) {
        error_log('[WCC pm_overlap] closing order ' . $woId . ': ' . $e->getMessage());
    }
}

/* ================================================================================ the planner */

/**
 * The planner decides one case: 'replace' (the higher order does it) or 'separate' (both are done).
 * @return ?string an error in words, or null
 */
function wcc_pm_overlap_decide(PDO $pdo, int $id, string $decision, int $actor): ?string
{
    if (!in_array($decision, ['replace', 'separate'], true)) { return __('pm_overlap.err_decision'); }
    return wcc_pm_tx($pdo, static function () use ($pdo, $id, $decision, $actor): ?string {
        $o = wcc_pm_overlap_get($pdo, $id);
        if ($o === null || $o['schedule_id'] === null) { return __('pm_overlap.err_gone'); }
        $s = wcc_pm_schedule_row($pdo, (int)$o['schedule_id'], true);   /* the lock order of every writer: schedule, then overlap */
        $o = wcc_pm_overlap_get($pdo, $id, true);
        if ($s === null || $o === null) { return __('pm_overlap.err_gone'); }
        if (in_array($o['state'], ['done', 'returned'], true)) { return __('pm_overlap.err_over'); }
        if ($decision === 'separate') {
            if ($o['state'] === 'separate') { return null; }
            if ($o['state'] === 'covered') { wcc_pm_overlap_give_back($pdo, $o); }
            wcc_pm_overlap_set($pdo, $o, ['state' => 'separate', 'reason' => ''], 'separate', $actor);
            return null;
        }
        if ($o['state'] === 'covered') { return null; }
        $st = $pdo->prepare("SELECT COUNT(*) FROM pm_overlaps WHERE schedule_id = ? AND state = 'covered' AND (? = 0 OR due_date = ?)");
        $st->execute([(int)$o['schedule_id'], wcc_pm_plan_on($pdo, (int)$o['schedule_id'], (string)$o['due_date']) !== null ? 1 : 0, $o['due_date']]);
        if ((int)$st->fetchColumn() > 0) { return __('pm_overlap.err_other'); }
        $set = ['state' => 'covered', 'reason' => ''];
        if ($o['covering_wo_id'] !== null) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM work_orders WHERE wo_id = ? AND status IN ('Scheduled', 'In Progress') AND deleted_at IS NULL");
            $st->execute([(int)$o['covering_wo_id']]);
            if ((int)$st->fetchColumn() === 0) { return __('pm_overlap.err_over'); }
            /* the lower order may have been made since */
            $open = wcc_pm_overlap_lower_order($pdo, (int)$o['schedule_id'], (string)$o['due_date']);
            if ($open !== null) {
                if (!wcc_pm_overlap_take($pdo, (int)$open['wo_id'], (int)$o['covering_wo_id'])) { return __('pm_overlap.err_started', ['wo' => wcc_wo_label($open['wo_id'])]); }
                $set['covered_wo_id'] = (int)$open['wo_id'];
            }
        } elseif (wcc_pm_overlap_lower_order($pdo, (int)$o['schedule_id'], (string)$o['due_date']) !== null) {
            return __('pm_overlap.err_not_made');
        }
        wcc_pm_overlap_set($pdo, $o, $set, 'covered', $actor);
        return null;
    });
}

/**
 * Decide a foreseen overlap: it becomes a row, and the run follows it. The higher job is its order, or its schedule while there is none.
 * $due / $higherDate: which of its planned days (empty = the only one there is).
 * @return ?string an error in words, or null
 */
function wcc_pm_overlap_decide_ahead(PDO $pdo, int $lowerId, int $higherWo, int $higherSchedule, string $decision, int $actor, string $due = '', string $higherDate = ''): ?string
{
    if (!in_array($decision, ['replace', 'separate'], true)) { return __('pm_overlap.err_decision'); }
    return wcc_pm_tx($pdo, static function () use ($pdo, $lowerId, $higherWo, $higherSchedule, $decision, $actor, $due, $higherDate): ?string {
        $s = wcc_pm_schedule_row($pdo, $lowerId, true);
        if ($s === null || $s['eff_level'] === null) { return __('pm_overlap.err_gone'); }
        foreach (wcc_pm_overlap_foreseen($pdo, null, null, $lowerId) as $f) {
            if ((int)$f['covering_wo_id'] !== $higherWo || ($higherWo === 0 && (int)$f['covering_schedule_id'] !== $higherSchedule)) { continue; }
            if (($due !== '' && $f['due_date'] !== $due) || ($higherDate !== '' && $f['covering_date'] !== $higherDate)) { continue; }
            if ($decision === 'replace' && $f['covering_wo_id'] === null && $f['covered_wo_id'] !== null) { return __('pm_overlap.err_not_made'); }
            $pdo->prepare("INSERT INTO pm_overlaps (equipment_id, level_id, schedule_id, due_date, covered_wo_id, covering_schedule_id, covering_wo_id, covering_date, state, extra_tasks) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ask', ?)")
                ->execute([(int)$s['equipment_id'], (int)$s['eff_level'], $lowerId, $f['due_date'], $f['covered_wo_id'], $f['covering_schedule_id'], $f['covering_wo_id'], $f['covering_date'], $f['extra_tasks']]);
            return wcc_pm_overlap_decide($pdo, (int)$pdo->lastInsertId(), $decision, $actor);
        }
        return __('pm_overlap.err_gone');
    });
}

/**
 * Overlaps that will come and have no row yet: every higher job that is planned or has an open order, against the nearest day of
 * the machine's lower schedules. Between two days (of the higher job), and for one lower schedule or some machines, when given.
 * The highest level comes first, as in the run; a job that will be replaced itself replaces nothing.
 * @param list<int>|null $machines
 * @return list<array<string,mixed>>
 */
function wcc_pm_overlap_foreseen(PDO $pdo, ?string $from = null, ?string $to = null, ?int $lowerId = null, ?array $machines = null): array
{
    $settings = wcc_pm_overlap_settings($pdo);
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $from = $from !== null ? date('Y-m-d', (int)strtotime($from . ' -' . WCC_PM_OVERLAP_DAYS_MAX . ' day')) : '1000-01-01';
    $to = $to !== null ? date('Y-m-d', (int)strtotime($to . ' +' . WCC_PM_OVERLAP_DAYS_MAX . ' day')) : '9999-12-31';
    if ($lowerId !== null) {
        $st = $pdo->prepare('SELECT equipment_id FROM pm_schedules WHERE schedule_id = ?');
        $st->execute([$lowerId]);
        $machines = [(int)$st->fetchColumn()];
    }
    if ($machines === []) { return []; }
    $in = $machines !== null ? ' IN (' . implode(',', array_map('intval', $machines)) . ')' : ' IS NOT NULL';
    $order = array_map(static fn(array $l): int => $l['order'], wcc_pm_levels($pdo));

    /* the machines' schedules, and what each has open */
    $byMachine = [];
    $of = [];
    foreach ($pdo->query("SELECT s.schedule_id, s.equipment_id, s.checklist_id, s.level_id, s.frequency_days, s.next_run_date, COALESCE(s.level_id, c.level_id) AS eff_level,
                                 e.equip_id, e.equipment_type, k.category_id
                            FROM pm_schedules s JOIN equipment e ON e.equip_id = s.equipment_id AND e.deleted_at IS NULL LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id
                            LEFT JOIN equipment_categories k ON k.name_key = SHA2(e.category, 256) WHERE s.active = 1 AND s.equipment_id$in ORDER BY s.schedule_id")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $s += ['orders' => [], 'days' => []];
        $of[(int)$s['schedule_id']] = $s;
        $byMachine[(int)$s['equipment_id']][] = (int)$s['schedule_id'];
    }
    foreach ($pdo->query("SELECT pm_schedule_id, wo_id, scheduled_date, status, started_at FROM work_orders WHERE status IN ('Scheduled', 'In Progress') AND deleted_at IS NULL AND pm_schedule_id IS NOT NULL
                             AND equipment_id$in ORDER BY scheduled_date, wo_id") as $w) {
        if (isset($of[(int)$w['pm_schedule_id']])) { $of[(int)$w['pm_schedule_id']]['orders'][] = $w; }
    }
    foreach ($pdo->query("SELECT schedule_id, due_date FROM pm_plan_jobs WHERE state = 'open' ORDER BY due_date") as $j) {
        if (isset($of[(int)$j['schedule_id']])) { $of[(int)$j['schedule_id']]['days'][] = (string)$j['due_date']; }
    }

    /* the higher jobs */
    $higher = [];
    $cache = [];
    foreach ($of as $sid => $s) {
        $days = $s['days'] !== [] ? $s['days'] : ($s['orders'] === [] && $s['next_run_date'] !== null ? [(string)$s['next_run_date']] : []);
        $days = array_filter($days, static fn(string $d): bool => $d >= $today && $d >= $from && $d <= $to);
        if ($days === [] || $s['checklist_id'] === null) { continue; }
        $c = wcc_pm_holds($pdo, $cache, $s, (int)$s['checklist_id'], $s['level_id'] !== null ? (int)$s['level_id'] : null);
        if ($c['levels'] === []) { continue; }
        foreach ($days as $d) {
            $higher[] = ['wo_id' => null, 'schedule_id' => $sid, 'equipment_id' => (int)$s['equipment_id'], 'date' => $d, 'levels' => $c['levels'], 'tasks' => $c['tasks'],
                         'planned' => $s['days'] !== [], 'rank' => $order[(int)$s['eff_level']] ?? 0];
        }
    }
    $st = $pdo->prepare("SELECT w.wo_id, w.pm_schedule_id, w.equipment_id, w.scheduled_date, w.level_id, w.checklist_data, GROUP_CONCAT(l.level_id) AS levels FROM work_orders w
                           JOIN work_order_levels l ON l.wo_id = w.wo_id AND l.is_own = 0
                          WHERE w.status IN ('Scheduled', 'In Progress') AND w.deleted_at IS NULL AND w.equipment_id$in AND w.scheduled_date BETWEEN ? AND ? GROUP BY w.wo_id");
    $st->execute([$from, $to]);
    $open = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $open[] = (int)$r['wo_id'];
        $higher[] = ['wo_id' => (int)$r['wo_id'], 'schedule_id' => $r['pm_schedule_id'] !== null ? (int)$r['pm_schedule_id'] : null, 'equipment_id' => (int)$r['equipment_id'], 'date' => (string)$r['scheduled_date'],
                     'levels' => array_map('intval', explode(',', (string)$r['levels'])), 'tasks' => wcc_wo_tasks($r['checklist_data']), 'planned' => false, 'rank' => $order[(int)$r['level_id']] ?? 0];
    }
    if ($higher === []) { return []; }
    usort($higher, static fn(array $a, array $b): int => [$b['rank'], $a['date'], (int)$a['schedule_id']] <=> [$a['rank'], $b['date'], (int)$b['schedule_id']]);

    /* what has a row already */
    $held = [];
    $known = [];
    foreach ($pdo->query("SELECT schedule_id, due_date, state, reason, covering_wo_id, covering_schedule_id, covering_date FROM pm_overlaps
                           WHERE equipment_id$in AND (state IN ('covered', 'ask', 'separate')" . ($open !== [] ? ' OR covering_wo_id IN (' . implode(',', $open) . ')' : '') . ')') as $o) {
        $sid = (int)$o['schedule_id'];
        if ($o['state'] === 'covered') { $held[$sid][(string)$o['due_date']] = true; }
        if ($o['covering_wo_id'] !== null) {
            if ($o['reason'] !== 'covered' && $o['reason'] !== 'moved') { $known[$sid]['w' . $o['covering_wo_id']] = true; }
        } elseif ($o['state'] !== 'covered') {
            $known[$sid]['s' . $o['covering_schedule_id']][] = [(string)$o['due_date'], (string)$o['covering_date']];
        }
    }
    $need = [];
    $out = [];
    foreach ($higher as $h) {
        $have = null;
        if ($h['wo_id'] === null && isset($held[$h['schedule_id']][$h['date']])) { continue; }
        foreach ($byMachine[$h['equipment_id']] ?? [] as $sid) {
            $l = $of[$sid];
            if ($sid === $h['schedule_id'] || $l['eff_level'] === null || !in_array((int)$l['eff_level'], $h['levels'], true) || ($lowerId !== null && $sid !== $lowerId)) { continue; }
            $planned = $l['days'] !== [];
            if (!$planned && isset($held[$sid])) { continue; }
            /* its nearest day: an open order, a planned day, or the next date of a schedule that has neither */
            $best = null;
            foreach ($l['orders'] as $w) {
                $d = (string)($w['scheduled_date'] ?? $today);
                $apart = wcc_pm_days_apart($d, $h['date']);
                if ($best === null || $apart < $best[0]) { $best = [$apart, $d, $w]; }
            }
            foreach ($planned ? $l['days'] : ($l['orders'] === [] && $l['next_run_date'] !== null ? [max((string)$l['next_run_date'], $today)] : []) as $d) {
                $apart = wcc_pm_days_apart($d, $h['date']);
                if ($best === null || $apart < $best[0]) { $best = [$apart, $d, null]; }
            }
            if ($best === null || $best[0] > wcc_pm_overlap_window($settings, $l['frequency_days'] !== null ? (int)$l['frequency_days'] : null)) { continue; }
            [, $due, $w] = $best;
            if (isset($held[$sid][$due]) || ($w !== null && $w['status'] !== 'Scheduled')) { continue; }
            if ($h['wo_id'] !== null && isset($known[$sid]['w' . $h['wo_id']])) { continue; }
            if ($h['wo_id'] === null) {
                foreach ($known[$sid]['s' . $h['schedule_id']] ?? [] as [$kd, $kh]) {
                    if ((!$planned || $kd === $due) && (!$h['planned'] || $kh === $h['date'])) { continue 2; }
                }
            }
            $need[(int)$l['checklist_id']] ??= $l['checklist_id'] !== null ? array_map(wcc_pm_task_key(...), wcc_checklist_tasks($pdo, (int)$l['checklist_id'])) : [];
            $have ??= array_flip(array_map(wcc_pm_task_key(...), $h['tasks']));
            $extra = count(array_filter($need[(int)$l['checklist_id']], static fn(string $k): bool => !isset($have[$k])));
            $will = $settings['mode'] === 'auto' && $extra === 0 ? 'covered' : 'ask';
            if ($will === 'covered') { $held[$sid][$due] = true; }
            $out[] = ['overlap_id' => null, 'equipment_id' => $h['equipment_id'], 'level_id' => (int)$l['eff_level'], 'schedule_id' => $sid, 'due_date' => $due,
                      'covered_wo_id' => $w !== null ? (int)$w['wo_id'] : null, 'covering_schedule_id' => $h['schedule_id'], 'covering_wo_id' => $h['wo_id'],
                      'covering_date' => $h['date'], 'state' => 'foreseen', 'reason' => $extra > 0 ? 'tasks' : '', 'extra_tasks' => $extra,
                      'decided_by' => null, 'decided_at' => null, 'will' => $will];
        }
    }
    usort($out, static fn(array $a, array $b): int => [$a['due_date'], $a['schedule_id']] <=> [$b['due_date'], $b['schedule_id']]);
    return $out;
}

/**
 * Overlaps with their names: those whose lower or higher job lies between two days, or those of one order.
 * @return list<array<string,mixed>>
 */
function wcc_pm_overlap_list(PDO $pdo, ?string $from, ?string $to, ?int $woId = null): array
{
    $st = $pdo->prepare('SELECT * FROM pm_overlaps WHERE ' . ($woId !== null ? 'covering_wo_id = ? OR covered_wo_id = ?' : 'due_date BETWEEN ? AND ? OR covering_date BETWEEN ? AND ?') . ' ORDER BY due_date, overlap_id');
    $st->execute($woId !== null ? [$woId, $woId] : [$from, $to, $from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($woId === null) {
        foreach (wcc_pm_overlap_foreseen($pdo, $from, $to) as $f) {
            if (($f['due_date'] >= $from && $f['due_date'] <= $to) || ($f['covering_date'] >= $from && $f['covering_date'] <= $to)) { $rows[] = $f; }
        }
    }
    if ($rows === []) { return []; }
    $names = static function (string $sql, string $key) use ($pdo, $rows): array {
        $ids = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)$r[$key], $rows))));
        if ($ids === []) { return []; }
        $st = $pdo->prepare($sql . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    };
    $machine = $names('SELECT equip_id, equip_name FROM equipment WHERE equip_id', 'equipment_id');
    $level = $names('SELECT id, level_name FROM maintenance_levels WHERE id', 'level_id');
    $lower = $names('SELECT schedule_id, title FROM pm_schedules WHERE schedule_id', 'schedule_id');
    $higher = $names('SELECT schedule_id, title FROM pm_schedules WHERE schedule_id', 'covering_schedule_id');
    $order = $names('SELECT wo_id, title FROM work_orders WHERE wo_id', 'covering_wo_id');
    $by = $names("SELECT user_id, COALESCE(NULLIF(full_name, ''), username) FROM users WHERE user_id", 'decided_by');
    foreach ($rows as &$r) {
        $r['machine'] = (string)($machine[(int)$r['equipment_id']] ?? '');
        $r['level_name'] = (string)($level[(int)$r['level_id']] ?? '');
        $r['lower_title'] = (string)($lower[(int)$r['schedule_id']] ?? '');
        $r['higher_title'] = (string)($order[(int)$r['covering_wo_id']] ?? $higher[(int)$r['covering_schedule_id']] ?? '');
        $r['by_name'] = (string)($by[(int)$r['decided_by']] ?? '');
    }
    unset($r);
    return $rows;
}

/** One overlap's state in words. @param array<string,mixed> $o */
function wcc_pm_overlap_text(array $o): string
{
    $wo = $o['covering_wo_id'] !== null ? wcc_wo_label($o['covering_wo_id']) : '';
    $reason = (string)$o['reason'];
    return match (true) {
        $o['state'] === 'covered' && $wo !== '' => __('pm_overlap.state.covered', ['wo' => $wo]),
        $o['state'] === 'covered' => __('pm_overlap.state.waiting'),
        $o['state'] === 'done' => __('pm_overlap.state.done', ['wo' => $wo]),
        $o['state'] === 'ask' && $reason === 'tasks' => __n('pm_overlap.state.ask_tasks', (int)$o['extra_tasks'], ['n' => (int)$o['extra_tasks']]),
        $o['state'] === 'ask' => __('pm_overlap.state.ask'),
        $o['state'] === 'foreseen' && ($o['will'] ?? '') === 'covered' => __('pm_overlap.state.foreseen'),
        $o['state'] === 'foreseen' && $reason === 'tasks' => __n('pm_overlap.state.ask_tasks', (int)$o['extra_tasks'], ['n' => (int)$o['extra_tasks']]),
        $o['state'] === 'foreseen' => __('pm_overlap.state.ask'),
        $o['state'] === 'separate' && $reason === 'started' => __('pm_overlap.state.started'),
        $o['state'] === 'separate' && $reason === 'undecided' => __('pm_overlap.state.undecided'),
        $o['state'] === 'separate' => __('pm_overlap.state.separate'),
        $reason === 'missed' => __('pm_overlap.state.back_missed', ['wo' => $wo]),
        $reason === 'cancelled' => __('pm_overlap.state.back_cancelled', ['wo' => $wo]),
        $reason === 'deleted' => __('pm_overlap.state.back_deleted'),
        $reason === 'covered' => __('pm_overlap.state.back_covered', ['wo' => $wo]),
        $reason === 'late' => __('pm_overlap.state.back_late', ['wo' => $wo]),
        default => __('pm_overlap.state.back_moved'),
    };
}

/** Who decided: a person's name, or the setting. */
function wcc_pm_overlap_by(array $o): string
{
    return (string)($o['by_name'] ?? '') !== '' ? __('pm_overlap.by_person', ['name' => (string)$o['by_name']]) : __('pm_overlap.by_setting');
}
