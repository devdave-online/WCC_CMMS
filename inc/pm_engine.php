<?php
/**
 * WCC CMMS - preventive maintenance recurrence.
 *
 * A PM schedule is created by a human (Admin Panel -> PM setup, or the equipment vault's PM dialog). From then on it
 * fires on its own - once a day through scripts/pm_run.php, or from the PM calendar's "Generate due PM work orders"
 * button, both via wcc_pm_run_recorded() (OP-89) - on whichever comes first:
 *
 *     TIME    next_run_date has arrived
 *     CYCLES  the equipment's cycle_count has reached next_run_cycles
 *
 * and each firing generates a work order carrying the schedule's maintenance level, then
 * advances the schedule to its next due point.
 *
 * Until 2026-09-11 none of that existed: there was no PM cron, next_run_date was written
 * once at creation and never moved, and the level never reached the work order. A schedule
 * whose date had passed produced nothing, for ever. See migration 0029.
 *
 * Three properties this engine is built to hold, because they are what make an automatic
 * generator safe to leave running unattended:
 *
 *   IDEMPOTENT   running twice in a day does not produce two work orders. A schedule with
 *                open work outstanding is skipped, so a plant that is behind does not
 *                accumulate a queue of identical jobs.
 *   ATTRIBUTABLE every generated work order records which schedule made it and why
 *                (days or cycles), so an operator can tell automatic work from manual.
 *   HONEST       a schedule that cannot fire says so rather than being skipped silently -
 *                a missing equipment link, an inactive schedule, no frequency at all.
 *
 * OP-106: levels add up. The due list runs from the highest level down, so a higher order exists before the lower job of
 * the same machine is looked at; a lower job a higher one holds gets no order (inc/pm_overlap.php) and the run says so.
 *
 * OP-105: a schedule with planned days (inc/pm_plan.php) gets one order per planned day, ahead of it as far as the setting says,
 * each on its own day. The planned day knows its order, so a second run makes none; an older open order stops no later day.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ticketid.php';
require_once __DIR__ . '/pm_overlap.php';

/**
 * Which schedules are due right now, and why.
 *
 * @return array<int,array{schedule:array,reason:string}>  reason is 'days' or 'cycles'; schedule['plan_job'] is the planned day, if any
 */
function wcc_pm_due(PDO $pdo, ?string $today = null): array
{
    $today = $today ?: date('Y-m-d');
    $rows = $pdo->prepare(
        'SELECT s.*, e.equip_name, e.cycle_count, e.deleted_at AS equip_retired_at, c.level_id AS checklist_level_id
           FROM pm_schedules s
           LEFT JOIN equipment e      ON e.equip_id      = s.equipment_id
           LEFT JOIN pm_checklists c  ON c.checklist_id  = s.checklist_id
           LEFT JOIN maintenance_levels l ON l.id = COALESCE(s.level_id, c.level_id)
          WHERE s.active = 1
          ORDER BY COALESCE(l.sort_order, 0) DESC, s.schedule_id'
    );
    $rows->execute();

    $due = [];
    $plan = wcc_pm_plan_open($pdo, $today);
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $planned = isset($plan['planned'][(int)$s['schedule_id']]);
        /* time-based: the date has arrived */
        $byDays = !$planned && !empty($s['next_run_date']) && $s['next_run_date'] <= $today;

        /* cycle-based: the counter has reached the target. Both halves must be present -
           a schedule with frequency_cycles but no target has never been primed, and one
           with a target but no counter has nothing to measure. */
        $byCycles = false;
        if (!empty($s['frequency_cycles']) && $s['next_run_cycles'] !== null && $s['equipment_id'] !== null) {
            $byCycles = ((int)$s['cycle_count'] >= (int)$s['next_run_cycles']);
        }

        if ($planned) {
            $jobs = $plan['jobs'][(int)$s['schedule_id']] ?? [];
            if ($byCycles) {   /* usage was faster than the plan: its next day is now */
                $first = wcc_pm_plan_first($pdo, (int)$s['schedule_id']);
                $due[] = ['schedule' => $s + ['plan_job' => $first], 'reason' => 'cycles'];
                $jobs = array_filter($jobs, static fn(array $j): bool => $first === null || $j['job_id'] !== $first['job_id']);
            }
            foreach ($jobs as $j) {
                $due[] = ['schedule' => ['next_run_date' => $j['due_date']] + $s + ['plan_job' => $j], 'reason' => 'days'];
            }
            continue;
        }
        if ($byDays || $byCycles) {
            /* if both fire at once, say cycles: usage is the more specific reason */
            $due[] = ['schedule' => $s, 'reason' => $byCycles ? 'cycles' : 'days'];
        }
    }
    return $due;
}

/** Is there already open work for this schedule? Open means Scheduled or In Progress. */
function wcc_pm_has_open_work(PDO $pdo, int $scheduleId): bool
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM work_orders
                          WHERE pm_schedule_id = ? AND status IN ('Scheduled', 'In Progress')
                            AND deleted_at IS NULL");
    $st->execute([$scheduleId]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * Generate the work order for one due schedule and advance it.
 * Returns the new work order id, or null if it was skipped (with $skipReason set).
 * Order, levels, overlaps and the schedule's next date are written together or not at all.
 */
function wcc_pm_fire(PDO $pdo, array $schedule, string $reason, ?string &$skipReason = null, ?string $today = null): ?string
{
    $skipReason = null;
    return wcc_pm_tx($pdo, static function () use ($pdo, $schedule, $reason, &$skipReason, $today): ?string {
        $today ??= (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        $scheduleId = (int)$schedule['schedule_id'];

        $job = null;
        if (!empty($schedule['plan_job'])) {
            $job = wcc_pm_plan_lock($pdo, (int)$schedule['plan_job']['job_id']);
            if ($job === null || $job['state'] !== 'open' || $job['due_date'] !== $schedule['plan_job']['due_date']) {
                $skipReason = 'the plan was changed meanwhile';
                return null;
            }
        }
        if (($job === null || $reason === 'cycles') && wcc_pm_has_open_work($pdo, $scheduleId)) {
            $skipReason = 'open work already outstanding';
            $wo = $reason === 'cycles' ? wcc_pm_plan_bring_forward($pdo, $scheduleId, $today) : null;
            if ($wo !== null) {
                $pdo->prepare('UPDATE pm_schedules SET next_run_cycles = ?, last_run_cycles = ? WHERE schedule_id = ?')
                    ->execute([(int)$schedule['cycle_count'] + (int)$schedule['frequency_cycles'], (int)$schedule['cycle_count'], $scheduleId]);
                $skipReason = wcc_wo_label($wo) . ' brought forward to today: the cycles are reached';
            }
            return null;
        }
        if ($job !== null && $reason === 'cycles' && wcc_pm_plan_put($pdo, $job, $today)) {   /* the planned day is today now */
            wcc_pm_plan_audit('move', $job, ['due_date' => $job['due_date']], ['due_date' => $today, 'reason' => 'cycles'], null);
            $job['due_date'] = $today;
        }
        /* a planned day keeps its date; one that is over is done from today */
        $day = $job !== null && $reason !== 'cycles' ? max((string)$job['due_date'], $today) : $today;
        $held = wcc_pm_overlap_lower_due($pdo, $scheduleId, $reason === 'cycles' ? $today : (string)$schedule['next_run_date'], null, $today);
        if ($held !== null) {
            $skipReason = wcc_pm_held_text($held);
            return null;
        }

        /* what the order holds, kept as it is now and not as the checklist says months later: the schedule's checklist, the lower
           levels it also does, their parts and safety notes. The level is the schedule's own, else its checklist's. */
        $c = wcc_pm_compose($pdo, (int)$schedule['equipment_id'], !empty($schedule['checklist_id']) ? (int)$schedule['checklist_id'] : null,
            $schedule['level_id'] !== null ? (int)$schedule['level_id'] : null, $schedule['parts_list']);

        $title = mb_substr((string)$schedule['title'], 0, 100, 'UTF-8');   /* work_orders.title is shorter than a schedule's */
        $desc  = 'Auto-generated from PM Schedule (' . $reason . '): ' . (string)($schedule['description'] ?? '');

        $woId = wcc_insert_wo($pdo, static function () use ($pdo, $title, $desc, $schedule, $c, $scheduleId, $reason, $day) {
            $pdo->prepare(
                'INSERT INTO work_orders
                    (title, description, equipment_id, assigned_to, parts_list, checklist_data, safety_note,
                     scheduled_date, status, level_id, pm_schedule_id, trigger_reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'Scheduled\', ?, ?, ?)'
            )->execute([
                $title, $desc, $schedule['equipment_id'], $schedule['assigned_to'],
                $c['parts_json'], $c['tasks_json'], $c['safety_note'], $day, $c['level_id'], $scheduleId, $reason,
            ]);
        });
        wcc_wo_levels_write($pdo, (int)$woId, $c);

        /* Advance the schedule. Dates move from TODAY, not from the old due date: a plant that
           was shut for a fortnight should resume its cycle from now, not immediately fire
           again for every interval it missed. */
        $freqDays   = $job === null ? (int)($schedule['frequency_days'] ?? 0) : 0;   /* a planned one goes on with its next planned day */
        $freqCycles = $job === null || $reason === 'cycles' ? (int)($schedule['frequency_cycles'] ?? 0) : 0;   /* else when the order is finished (wcc_pm_order_closed) */
        $nextDate   = $freqDays > 0 ? date('Y-m-d', (int)strtotime($today . ' +' . $freqDays . ' day')) : null;
        $nextCycles = null;
        if ($freqCycles > 0) {
            $nextCycles = (int)($schedule['cycle_count'] ?? 0) + $freqCycles;
        }

        $pdo->prepare(
            'UPDATE pm_schedules
                SET next_run_date   = COALESCE(?, next_run_date),
                    next_run_cycles = COALESCE(?, next_run_cycles),
                    last_run_date   = ?,
                    last_run_cycles = ?
              WHERE schedule_id = ?'
        )->execute([$nextDate, $nextCycles, $today, $schedule['cycle_count'] ?? null, $scheduleId]);

        $planDay = null;
        if ($job !== null) {
            $pdo->prepare("UPDATE pm_plan_jobs SET state = 'ordered', wo_id = ?, version = version + 1 WHERE job_id = ?")->execute([(int)$woId, (int)$job['job_id']]);
            $planDay = wcc_pm_plan_put($pdo, ['wo_id' => (int)$woId] + $job, $day) ? $day : (string)$job['due_date'];
            wcc_pm_plan_sync($pdo, $scheduleId);
        } else {
            wcc_pm_plan_sync($pdo, $scheduleId, $today);   /* a schedule whose plan is used up goes on as its group plans */
        }

        /* keep the equipment's own "last serviced" marker in step, so the column that has been
           written-but-never-read since the schema was drawn finally means something */
        if (!empty($schedule['equipment_id']) && $day <= $today) {
            $pdo->prepare('UPDATE equipment SET last_pm_date = ? WHERE equip_id = ?')
                ->execute([$today, (int)$schedule['equipment_id']]);
        }

        /* the lower jobs of this machine it also does */
        wcc_pm_overlap_order_made($pdo, (int)$woId, $today, $planDay);
        return $woId;
    });
}

/** Why a due job gets no order, for the run's report. @param array<string,mixed> $o */
function wcc_pm_held_text(array $o): string
{
    return $o['covering_wo_id'] !== null ? 'covered by ' . wcc_wo_label($o['covering_wo_id'])
        : 'waits for the order of schedule #' . (int)$o['covering_schedule_id'] . ' due ' . $o['covering_date'];
}

/**
 * Fire everything that is due.
 *
 * @param bool $dryRun evaluate and report, changing nothing
 * @return array{due:int,created:int,skipped:int,details:array<int,string>,cycles?:array<string,mixed>}
 */
function wcc_pm_run(PDO $pdo, bool $dryRun = false, ?string $today = null): array
{
    $out = ['due' => 0, 'created' => 0, 'skipped' => 0, 'details' => []];

    /* Production output first, then the scan: a cycle-based schedule is only as current as the
       counter it reads, and until 2026-09-18 nothing advanced that counter at all (G8). The
       accrual is idempotent, so running it on every pass costs a query and cannot double-count.
       Its own report is folded into details, including what it could NOT resolve. */
    require_once __DIR__ . '/pm_cycles.php';
    $acc = wcc_pm_accrue_cycles($pdo, $dryRun);
    $out['cycles'] = $acc;
    $out['details'][] = sprintf('cycle accrual (%s units): %d block(s), %s cycles, %d equipment%s',
        $acc['unit'], $acc['blocks'],
        rtrim(rtrim(number_format((float)$acc['cycles'], 3, '.', ''), '0'), '.'),
        $acc['equipment'],
        $acc['skipped'] !== [] ? ', ' . count($acc['skipped']) . ' skipped' : '');
    foreach ($acc['skipped'] as $s) {
        $out['details'][] = '  cycle accrual skipped: ' . $s;
    }

    /* higher orders some door closed without settling their overlaps: their lower jobs are done, or due again, before the scan */
    if (!$dryRun) {
        $over = wcc_pm_overlap_settle($pdo);
        if (array_sum($over) > 0) {
            $out['details'][] = sprintf('overlaps settled: %d done with the higher order, %d came back', $over['done'], $over['returned']);
        }
        $tidy = wcc_pm_plan_tidy($pdo, $today ?? date('Y-m-d'));
        if (array_sum($tidy) > 0) {
            $out['details'][] = sprintf('yearly plan: %d day(s) overtaken by a later one, %d without their order (deleted)', $tidy['overtaken'], $tidy['gone']);
        }
    }

    $ahead = [];   /* orders made for a later day: one bell for all of them, not one each */
    foreach (wcc_pm_due($pdo, $today) as $item) {
        $s      = $item['schedule'];
        $reason = $item['reason'];
        $out['due']++;
        $job = $s['plan_job'] ?? null;
        $label = '#' . $s['schedule_id'] . ' ' . $s['title'] . ' (' . $reason . ($job !== null && $reason === 'days' ? ', planned ' . $job['due_date'] : '') . ')';

        if (empty($s['equipment_id'])) {
            $out['skipped']++;
            $out['details'][] = $label . ' - SKIPPED: no equipment linked';
            continue;
        }
        /* OP-89: a retired machine gets no more PM work. Reported, not hidden - the schedule is still active and
           somebody should end it (schedule creation already refuses a retired machine, inc/pm_setup.php). */
        if (!empty($s['equip_retired_at'])) {
            $out['skipped']++;
            $out['details'][] = $label . ' - SKIPPED: the machine is retired';
            continue;
        }
        if ($dryRun) {
            $open = ($job === null || $reason === 'cycles') && wcc_pm_has_open_work($pdo, (int)$s['schedule_id']);
            $held = $open ? null : wcc_pm_overlap_lower_due($pdo, (int)$s['schedule_id'], $reason === 'cycles' ? ($today ?? date('Y-m-d')) : (string)$s['next_run_date'], null, $today, true);
            $out[$open || $held !== null ? 'skipped' : 'created']++;
            $out['details'][] = $label . ($open ? ' - would skip: open work outstanding' : ($held !== null ? ' - would skip: ' . wcc_pm_held_text($held) : ' - would generate'));
            continue;
        }

        $skip = null;
        try {
            $woId = wcc_pm_fire($pdo, $s, $reason, $skip, $today);
        } catch (Throwable $e) {
            /* one schedule that cannot fire must not stop the others: counted, reported, logged */
            error_log('[WCC pm_engine] schedule #' . $s['schedule_id'] . ' failed: ' . $e->getMessage());
            $out['skipped']++;
            $out['details'][] = $label . ' - FAILED: ' . $e->getMessage();
            continue;
        }
        if ($woId === null) {
            $out['skipped']++;
            $out['details'][] = $label . ' - skipped: ' . (string)$skip;
        } else {
            $out['created']++;
            $out['details'][] = $label . ' -> work order ' . $woId;
            if ($job !== null && $reason === 'days' && $job['due_date'] > ($today ?? date('Y-m-d'))) {
                $ahead[] = ['day' => (string)$job['due_date'], 'assignee' => (int)($s['assigned_to'] ?? 0)];
                continue;
            }

            /* OP-66: the schedule's assignee too (David 2026-10-22), and whoever may manage work orders - the site's choice */
            require_once __DIR__ . '/notify_events.php';
            wcc_notify_event_send($pdo, 'pm.generated', ['assignee' => [(int)($s['assigned_to'] ?? 0)]], 0, 'notify.pm.generated',
                ['title' => (string)$s['title'], 'equip' => (string)($s['equip_name'] ?? ('equipment #' . $s['equipment_id'])),
                 'wo' => wcc_wo_label($woId), 'reason' => ['t' => 'notify.pm.reason.' . ($reason === 'cycles' ? 'cycles' : 'days')]],
                '/_maint/work_orders.php', 'info');
        }
    }
    if ($ahead !== []) {
        require_once __DIR__ . '/notify_events.php';
        $days = array_column($ahead, 'day');
        wcc_notify_event_send($pdo, 'pm.generated', ['assignee' => array_values(array_unique(array_column($ahead, 'assignee')))], 0, 'notify.pm.planned.' . (count($ahead) === 1 ? 'one' : 'other'),
            ['n' => count($ahead), 'from' => ['date' => min($days), 'f' => 'd M Y'], 'to' => ['date' => max($days), 'f' => 'd M Y']], '/_maint/pm_plan.php', 'info');
    }
    return $out;
}

/* ===================================================================================== the run, for real (OP-89) */

const WCC_PM_RUN_LOCK     = 'wcc_pm_run';   /* and the database's name: a lock is the whole server's, two sites may share it */
const WCC_PM_LAST_RUN_KEY = 'pm.engine.last_run';

/**
 * The one way the engine runs for real (OP-89, David 2026-10-21: a daily scheduled task, with a button as the manual
 * fallback). scripts/pm_run.php (the task) and the PM calendar's "Generate due PM work orders" button both come here.
 *
 *  - One run at a time: a named database lock. Without it a task and a click at the same moment both saw a schedule due
 *    and both raised its work order - the "open work" check and the insert are not one step. A run that finds the lock
 *    taken does nothing and answers busy.
 *  - Every real run is recorded - when (database clock), from where, by whom, what it did, or that it failed - as the
 *    app_settings row pm.engine.last_run, which the PM calendar shows; and audited (pm.run). A dry run records nothing.
 *  - It never throws: a failure is logged, recorded and answered.
 *
 * @param 'task'|'button' $source
 * @return array{ok:bool, busy?:bool, error?:string, due:int, created:int, skipped:int, details:list<string>}
 */
function wcc_pm_run_recorded(PDO $pdo, string $source, ?int $actor = null, bool $dryRun = false): array
{
    $out = ['ok' => false, 'due' => 0, 'created' => 0, 'skipped' => 0, 'details' => []];
    try {
        $got = (int)$pdo->query("SELECT GET_LOCK(CONCAT('" . WCC_PM_RUN_LOCK . "_', DATABASE()), 0)")->fetchColumn() === 1;
    } catch (Throwable $e) {
        error_log('[WCC pm_run] lock: ' . $e->getMessage());
        return $out + ['error' => $e->getMessage()];
    }
    if (!$got) {
        return ['busy' => true] + $out;
    }
    $error = null;
    try {
        $r = wcc_pm_run($pdo, $dryRun);
        $out = ['ok' => true, 'due' => $r['due'], 'created' => $r['created'], 'skipped' => $r['skipped'], 'details' => array_values($r['details'])];
    } catch (Throwable $e) {
        $error = $e->getMessage();
        error_log('[WCC pm_run] ' . $source . ' run failed: ' . $error);
        $out['error'] = $error;
    } finally {
        try { $pdo->query("SELECT RELEASE_LOCK(CONCAT('" . WCC_PM_RUN_LOCK . "_', DATABASE()))"); } catch (Throwable $e) { error_log('[WCC pm_run] unlock: ' . $e->getMessage()); }
    }
    if ($dryRun) {
        return $out;
    }
    /* the same daily run ends a measuring period of work-order step times that is over (2026-12-24); it never stops the PM run */
    try {
        require_once __DIR__ . '/wo_times.php';
        wcc_wo_time_run($pdo, $actor);
    } catch (Throwable $e) {
        error_log('[WCC pm_run] step times: ' . $e->getMessage());
    }
    try {
        $rec = ['at' => (string)$pdo->query('SELECT NOW()')->fetchColumn(), 'source' => $source, 'actor' => $actor,
                'ok' => $error === null, 'due' => $out['due'], 'created' => $out['created'], 'skipped' => $out['skipped']];
        $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Maintenance', ?, ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
            ->execute([WCC_PM_LAST_RUN_KEY, json_encode($rec)]);
        require_once __DIR__ . '/audit.php';
        wcc_audit_log('pm.run', 'pm_schedules', '', null, $rec + ['error' => $error],
            'PM run (' . $source . '): ' . ($error === null ? $out['created'] . ' work order(s) generated, ' . $out['skipped'] . ' skipped' : 'FAILED'));
    } catch (Throwable $e) {
        error_log('[WCC pm_run] could not record the run: ' . $e->getMessage());
    }
    return $out;
}

/**
 * The last real run, as recorded, or null when the engine has never run here.
 * @return array{at:string, source:string, actor:?int, ok:bool, due:int, created:int, skipped:int}|null
 */
function wcc_pm_last_run(PDO $pdo): ?array
{
    try {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([WCC_PM_LAST_RUN_KEY]);
        $v = $st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[WCC pm_run] last run unreadable: ' . $e->getMessage());
        return null;
    }
    $r = is_string($v) ? json_decode($v, true) : null;
    if (!is_array($r) || !isset($r['at'], $r['source'])) {
        return null;
    }
    return ['at' => (string)$r['at'], 'source' => (string)$r['source'], 'actor' => isset($r['actor']) ? (int)$r['actor'] : null,
            'ok' => !empty($r['ok']), 'due' => (int)($r['due'] ?? 0), 'created' => (int)($r['created'] ?? 0), 'skipped' => (int)($r['skipped'] ?? 0)];
}
