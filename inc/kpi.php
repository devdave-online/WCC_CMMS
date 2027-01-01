<?php
/**
 * inc/kpi.php — WCC CMMS reliability KPI engine (THE single source of truth).
 *
 * Every reliability figure in the product comes from here. `_rpt/statistics.php`
 * is the reference caller; the ops-page Factory Health chips, the trend API and
 * the diagnostics page all call these same functions, so a machine reads the
 * same number on every screen. There is no second engine — if a KPI looks wrong,
 * it is wrong here and nowhere else.
 *
 * These are PURE functions: give them ticket/action rows plus a ShiftCalendar and
 * they return numbers. No database access, no output — which is exactly what lets
 * the accuracy test harness drive 200+ constructed datasets through them.
 *
 * ── The model (all times are shift-adjusted working minutes) ──────────────────
 *
 *   Per repaired ticket, from its report stamp and its action rows:
 *     MTTA  = report            -> first real action start (response; a hold marker is not a response - OP-64)
 *     MTTR  = first real action start -> last action end   (elapsed repair window)
 *     MDT   = report            -> last action end        (total down time)   = MTTA + MTTR
 *     Active= union of action intervals                   (hands-on, parallel-safe)
 *     Ghost = MTTR - Active                               (idle within the repair)  MTTR = Active + Ghost
 *     Hold  = gaps that follow an explicit "Put on Hold"  (a named slice of Ghost)
 *     Hold before work = the same gaps before the first real action (a named slice of MTTA - OP-64)
 *     Labour= sum of every action's own duration          (effort; parallel work counts fully)
 *
 *   Reliability (two distinct, deliberately different statistics):
 *     Per-asset MTBF = asset uptime / asset failures
 *     Plant  MTBF    = total fleet uptime / total failures   (includes never-failed assets)
 *   where uptime = scheduled operating minutes - shift-adjusted downtime.
 *
 *   Availability = (scheduled - downtime) / scheduled, fleet-wide by default.
 *
 * MTTR was previously "sum of active labour" (which double-counts parallel techs and
 * can exceed the actual repair window). That number is kept, correctly, as Labour —
 * a workload metric — while MTTR is now the standard elapsed repair time.
 */

require_once __DIR__ . '/shift_calendar.php';

/**
 * Reliability event classes. Every ticket has one (schema default 'failure').
 * Only the classes an admin marks as "counts as a failure" feed the MTBF failure
 * count — downtime, availability and the time metrics still include every closed
 * corrective ticket, because the machine really was down regardless of cause - save a ticket from a machine check
 * (OP-98 F, wcc_kpi_sql_machine_check).
 */
const WCC_EVENT_CLASSES = [
    'failure'    => 'Failure / Breakdown',
    'induced'    => 'Induced / Secondary damage',
    'inspection' => 'Inspection / PM check',
    'no_fault'   => 'No Fault Found',
    'setup'      => 'Setup / Changeover',
    'request'    => 'Request / Facilities',
];
const WCC_EVENT_CLASS_DEFAULT_FAILURES = ['failure', 'induced'];

/** Which event-class keys currently count as a failure (from app_settings, cached). */
function wcc_kpi_failure_classes(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = WCC_EVENT_CLASS_DEFAULT_FAILURES;
    try {
        $v = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'kpi_failure_classes'")->fetchColumn();
        if ($v !== false && $v !== null) {
            $arr = json_decode($v, true);
            if (is_array($arr)) {
                // Keep only known keys, drop anything stale.
                $cache = array_values(array_intersect($arr, array_keys(WCC_EVENT_CLASSES)));
            }
        }
    } catch (Throwable $e) { /* keep default */ }
    return $cache;
}

/** Does a ticket's class count as a failure? Unknown/blank class is treated as 'failure'. */
function wcc_kpi_counts_as_failure(?string $class, array $failureClasses): bool
{
    $class = ($class === null || $class === '') ? 'failure' : $class;
    return in_array($class, $failureClasses, true);
}

/**
 * Is this action the synthetic zero-minute marker written by api/submit_hold.php
 * when a ticket is placed on hold? Such markers carry no hands-on time; the gap
 * that follows one is genuine waiting (typically for parts).
 */
function wcc_kpi_is_hold_marker(array $action): bool
{
    if (isset($action['root_cause']) && strcasecmp(trim((string)$action['root_cause']), 'On Hold') === 0) {
        return true;
    }
    if (isset($action['action_taken']) && stripos((string)$action['action_taken'], 'PLACED ON HOLD') !== false) {
        return true;
    }
    return false;
}

/**
 * X-09 (David 2026-10-22): an entry the phone sent after the ticket was closed or voided, or after a newer entry (Q3), is
 * kept and marked in after_state. Q2: such a HOLD never counts - it would invent waiting, or stretch a window, after the
 * fact. (Late WORK is cut at the close like any other: see wcc_kpi_ticket_metrics().)
 */
function wcc_kpi_entry_is_late(array $a): bool
{
    return in_array((string)($a['after_state'] ?? ''), ['closed', 'voided', 'superseded'], true);
}

/** The ticket's close as a timestamp, or null when it is not closed (or the stamp is unreadable). */
function wcc_kpi_closed_ts(array $ticket): ?int
{
    $c = !empty($ticket['closed_at']) ? strtotime((string)$ticket['closed_at']) : false;
    return ($c === false || $c <= 0) ? null : $c;
}

/**
 * An action's interval as timestamps, or null when it cannot be used: empty, a MySQL zero-date, not
 * parseable, pre-epoch, or REVERSED (end before start). strtotime('0000-00-00 …') returns an ancient
 * timestamp rather than false, so zero-dates are screened by text first. One definition for every
 * consumer - the KPI time metrics below and the proficiency ladder (inc/pcm_experience.php) - so the two
 * can never count a different minute.
 * @return array{start:int,end:int}|null
 */
function wcc_kpi_action_interval(array $a): ?array
{
    $sr = trim((string)($a['action_start'] ?? ''));
    $er = trim((string)($a['action_end'] ?? ''));
    if ($sr === '' || $er === '') return null;
    if (strncmp($sr, '0000-00-00', 10) === 0 || strncmp($er, '0000-00-00', 10) === 0) return null;
    $s = strtotime($sr);
    $e = strtotime($er);
    if ($s === false || $e === false || $s <= 0 || $e <= 0 || $e < $s) return null;
    return ['start' => $s, 'end' => $e];
}

/**
 * One event's downtime window, as raw stamps (the shift calendar adjusts and merges them per asset): the span
 * wcc_kpi_ticket_metrics() measures MDT over - from the EARLIER of the report and the first usable action to the last
 * usable action's end; with no usable action, from the report to the close. Null when there is neither.
 *
 * The one rule for machine downtime. wcc_kpi_window_summary() started at the raw report stamp and took any action's
 * end, so an event whose first action was logged before its report read MDT 12 min and downtime 5 min (UX walkthrough,
 * 2026-10-15); the statistics page had its own copy of the same rule.
 *
 * @return array{start:int,end:int}|null
 */
function wcc_kpi_downtime_window(array $ticket, array $actions): ?array
{
    $report = strtotime(($ticket['report_date'] ?? '') . ' ' . ($ticket['report_time'] ?? '00:00:00'));
    if ($report === false || !empty($ticket['machine_check'])) return null;   /* OP-98 F: missing is not down */
    $closedAt = wcc_kpi_closed_ts($ticket);
    $first = null; $last = null;
    foreach ($actions as $a) {
        $iv = wcc_kpi_action_interval($a);
        if ($iv === null) continue;
        /* X-09 Q2: the machine was down until the close - work after it, and a late hold, do not stretch the window */
        if (wcc_kpi_is_hold_marker($a) && wcc_kpi_entry_is_late($a)) continue;
        if ($closedAt !== null) {
            if ($iv['start'] > $closedAt) continue;
            $iv['end'] = min($iv['end'], $closedAt);
        }
        $first = $first === null ? $iv['start'] : min($first, $iv['start']);
        $last  = $last === null ? $iv['end'] : max($last, $iv['end']);
    }
    if ($first !== null && $last !== null) return ['start' => min($report, $first), 'end' => $last];
    if (empty($ticket['closed_at'])) return null;
    $closed = strtotime((string)$ticket['closed_at']);
    return $closed === false ? null : ['start' => $report, 'end' => $closed];
}

/**
 * One action's labour: its own interval in shift-adjusted working minutes, or null when the interval is
 * unusable. The plant Labour figure (wcc_kpi_ticket_metrics), the per-technician workload on the
 * statistics page and the proficiency ladder all sum exactly this, so a technician's hours on the ladder
 * and their workload card are the same number, and the workloads add up to the plant figure.
 */
function wcc_kpi_action_labour(array $a, ShiftCalendar $cal): ?int
{
    $iv = wcc_kpi_action_interval($a);
    return $iv === null ? null : $cal->getWorkingMinutes($iv['start'], $iv['end']);
}

/** Is the action's interval parseable but reversed? Reported, never clamped (a clamp hides the bad row). */
function wcc_kpi_action_is_reversed(array $a): bool
{
    $s = strtotime(trim((string)($a['action_start'] ?? '')));
    $e = strtotime(trim((string)($a['action_end'] ?? '')));
    return $s !== false && $e !== false && $s > 0 && $e > 0 && $e < $s;
}
/**
 * Time metrics for a single ticket, all shift-adjusted working minutes.
 *
 * @param array        $ticket  needs report_date and report_time
 * @param array        $actions that ticket's rows from ticket_actions (each with action_start/action_end)
 * @param ShiftCalendar $cal
 * @return array{mtta:int,mttr:int,mdt:int,active:int,ghost:int,hold:int,hold_pre:int,labour:int,measurable:bool,estimated:bool,backfill:bool,no_work:bool,no_downtime:bool}
 *         measurable=false when the ticket has no usable action (excluded from the time averages).
 *         backfill=true when the first action starts in an earlier minute than the report (OP-71): its MTTA is not a
 *         response time and wcc_kpi_aggregate() leaves it out of MTTA only.
 *         OP-64 (David 2026-10-22, 'MTTA waits for real work'): a hold marker is not a response. MTTA ends and MTTR
 *         begins at the first REAL action; hold_pre is the waiting named by markers before it (a slice of MTTA,
 *         shown apart), hold the waiting named by markers after it (a slice of Ghost). no_work=true when the ticket
 *         has markers only - nobody ever answered it with work, so wcc_kpi_aggregate() leaves it out of MTTA.
 *         estimated=true when EVERY timed action was a stated duration rather than a measured one
 *         (Quick Resolve); one measured action makes the window real. See wcc_kpi_measured_only().
 *         no_downtime=true for a machine-check ticket (OP-98 F): wcc_kpi_aggregate() leaves it out of MDT only.
 */
function wcc_kpi_ticket_metrics(array $ticket, array $actions, ShiftCalendar $cal): array
{
    $blank = ['mtta' => 0, 'mttr' => 0, 'mdt' => 0, 'active' => 0, 'ghost' => 0, 'hold' => 0, 'hold_pre' => 0, 'labour' => 0, 'measurable' => false, 'estimated' => false, 'backfill' => false, 'no_work' => false, 'no_downtime' => !empty($ticket['machine_check'])];

    $report = strtotime(($ticket['report_date'] ?? '') . ' ' . ($ticket['report_time'] ?? '00:00:00'));
    if ($report === false) return $blank;

    // Keep only actions with a sane, non-inverted start/end. Bad rows (MySQL
    // zero-dates, un-parseable stamps, pre-epoch garbage) are dropped, not trusted —
    // strtotime('0000-00-00 …') returns an ancient timestamp, not false, so it must
    // be screened explicitly or a single bad row detonates the whole average.
    /* X-09 Q2 (David 2026-10-22, 'hybrid KPIs'): the time metrics measure the repair as it stood at the close - every
       entry is cut at closed_at, and one made entirely after it is left out of them; LABOUR counts every entry whole,
       after the close too (the ladder sums the same per-action labour). A hold marker that arrived late (after
       close-out, void or a newer entry) never counts at all. */
    $closedAt = wcc_kpi_closed_ts($ticket);
    $valid = [];
    $labour = 0;
    foreach ($actions as $a) {
        $iv = wcc_kpi_action_interval($a);
        if ($iv === null) continue;
        $isHold = wcc_kpi_is_hold_marker($a);
        if ($isHold && wcc_kpi_entry_is_late($a)) continue;
        $labour += $cal->getWorkingMinutes($iv['start'], $iv['end']);
        if ($closedAt !== null) {
            if ($iv['start'] > $closedAt) continue;
            $iv['end'] = min($iv['end'], $closedAt);
        }
        $valid[] = ['start' => $iv['start'], 'end' => $iv['end'], 'hold' => $isHold,
                    'estimated' => (($a['duration_source'] ?? 'measured') === 'estimated')];
    }
    if (empty($valid)) {
        if (!empty($ticket['closed_at'])) {
            $e = strtotime((string)$ticket['closed_at']);
            if ($e && $e > $report) {
                $mdt = $cal->getWorkingMinutes($report, $e);
                return [
                    'mtta' => 0,
                    'mttr' => $mdt,
                    'mdt'  => $mdt,
                    'active' => 0,
                    'ghost' => $mdt,
                    'hold' => 0,
                    'hold_pre' => 0,
                    'labour' => $labour,   /* work done only after the close is still labour (Q2) */
                    'measurable' => true,
                    'estimated' => false,
                    'backfill' => false,
                    'no_work' => false,
                    'no_downtime' => !empty($ticket['machine_check'])
                ];
            }
        }
        return $blank;
    }

    usort($valid, fn($x, $y) => $x['start'] <=> $y['start']);
    /* OP-64: the response is the first REAL action; a hold marker before it is waiting, not an answer */
    $firstWork = null;
    foreach ($valid as $v) { if (!$v['hold']) { $firstWork = $v['start']; break; } }
    $noWork     = $firstWork === null;
    $firstStart = $firstWork ?? $valid[0]['start'];   /* markers only: split at the first one, left out of MTTA */
    $lastEnd    = max(array_column($valid, 'end'));
    /* OP-71: a first start before the report is a backfill - reported, not hidden by the clamp below */
    $backfill   = intdiv($firstStart, 60) < intdiv($report, 60);
    $report     = min($report, $firstStart, $valid[0]['start']); // Prevent negative MTTA and ensure MDT spans the whole repair

    $mtta = $cal->getWorkingMinutes($report, $firstStart);       // response
    $mdt  = $cal->getWorkingMinutes($report, $lastEnd);          // total down time
    $mttr = $cal->getWorkingMinutes($firstStart, $lastEnd);      // elapsed repair window

    // Hands-on = shift-adjusted union of the action intervals, so two technicians
    // working the same hour count as one hour, not two.
    $merged = $cal->mergeIntervals(array_map(fn($v) => ['start' => $v['start'], 'end' => $v['end']], $valid));
    $active = 0;
    foreach ($merged as $m) $active += $cal->getWorkingMinutes($m['start'], $m['end']);

    $ghost = max(0, $mttr - $active);                            // idle within the repair

    // Repair labour (effort): every action's own duration, summed - whole, after the close too (summed above, X-09 Q2).
    // Parallel work is fully counted here on purpose — this is the workload metric, not a clock.

    // Explicit on-hold: the gap from each hold marker to the next action that starts
    // after it. It is a subset of Ghost by construction (a marker adds no hands-on time).
    // OP-64: the gaps are merged, so a second marker on a held ticket (a new reason) never counts the same
    // minutes twice and the hold keeps counting from its first marker; gaps before the first real action are
    // the waiting inside MTTA (hold_pre), the rest the waiting inside the repair (hold).
    $gapsPre = [];
    $gaps = [];
    $count = count($valid);
    for ($i = 0; $i < $count; $i++) {
        if (!$valid[$i]['hold']) continue;
        $next = null;
        for ($j = 0; $j < $count; $j++) {
            if ($valid[$j]['start'] > $valid[$i]['start']) { $next = $valid[$j]['start']; break; }
        }
        if ($next === null) continue;
        if (!$noWork && $valid[$i]['start'] < $firstStart) {
            $gapsPre[] = ['start' => $valid[$i]['start'], 'end' => min($next, $firstStart)];
        } else {
            $gaps[] = ['start' => $valid[$i]['start'], 'end' => $next];
        }
    }
    $hold = 0;
    foreach ($cal->mergeIntervals($gaps) as $g) $hold += $cal->getWorkingMinutes($g['start'], $g['end']);
    $hold = min($hold, $ghost);
    $holdPre = 0;
    foreach ($cal->mergeIntervals($gapsPre) as $g) $holdPre += $cal->getWorkingMinutes($g['start'], $g['end']);

    // A ticket counts as estimated only when EVERY timed action was estimated. One
    // measured action - a takeover, a hold-and-resume - makes the window real.
    $estimated = true;
    foreach ($valid as $v) { if (empty($v['estimated'])) { $estimated = false; break; } }

    return ['mtta' => $mtta, 'mttr' => $mttr, 'mdt' => $mdt, 'active' => $active, 'ghost' => $ghost, 'hold' => $hold, 'hold_pre' => $holdPre, 'labour' => $labour, 'measurable' => true, 'estimated' => $estimated, 'backfill' => $backfill, 'no_work' => $noWork, 'no_downtime' => !empty($ticket['machine_check'])];
}

/**
 * Average a set of per-ticket metric rows (only measurable ones should be passed in).
 * Means are taken over the same population, so MDT = MTTA + MTTR and MTTR = Active + Ghost
 * survive aggregation (to the minute, modulo rounding) - except MTTA, which leaves out backfilled tickets
 * (OP-71, David 2026-10-21: 'out of MTTA only'): their first start precedes the report, so they have no response
 * time. mtta_count is the population MTTA was taken over; with a backfill in the set MDT = MTTA + MTTR no longer holds.
 * OP-64: a ticket with hold markers only (no_work) is left out of MTTA too - nobody answered it with work - and
 * hold_pre (the waiting before the first real action, a slice of MTTA) is averaged over the same population as MTTA.
 *
 * @param array $rows results of wcc_kpi_ticket_metrics()
 * @return array{count:int,mtta:int,mtta_count:int,mttr:int,mdt:int,active:int,ghost:int,hold:int,hold_pre:int,labour:int}
 */
function wcc_kpi_aggregate(array $rows): array
{
    $n = count($rows);
    if ($n === 0) {
        return ['count' => 0, 'mtta' => 0, 'mtta_count' => 0, 'mttr' => 0, 'mdt' => 0, 'active' => 0, 'ghost' => 0, 'hold' => 0, 'hold_pre' => 0, 'labour' => 0];
    }
    $mean = fn(string $k) => (int)round(array_sum(array_column($rows, $k)) / $n);
    $responding = array_values(array_filter($rows, static fn($r): bool => empty($r['backfill']) && empty($r['no_work'])));
    $nResp = count($responding);
    /* OP-98 F: a machine-check ticket stays in every other mean, but it is no down time */
    $downRows = array_values(array_filter($rows, static fn($r): bool => empty($r['no_downtime'])));
    $nDown = count($downRows);
    return [
        'count'  => $n,
        'mtta'   => $nResp === 0 ? 0 : (int)round(array_sum(array_column($responding, 'mtta')) / $nResp),
        'mtta_count' => $nResp,
        'mttr'   => $mean('mttr'),
        'mdt'    => $nDown === 0 ? 0 : (int)round(array_sum(array_column($downRows, 'mdt')) / $nDown),
        'active' => $mean('active'),
        'ghost'  => $mean('ghost'),
        'hold'   => $mean('hold'),
        'hold_pre' => $nResp === 0 ? 0 : (int)round(array_sum(array_map(static fn($r): int => (int)($r['hold_pre'] ?? 0), $responding)) / $nResp),
        'labour' => $mean('labour'),
    ];
}

/**
 * Drop the tickets whose repair window was estimated rather than timed.
 *
 * Quick Resolve does not time anything: the technician states how long the fix took and
 * the window is fabricated backwards from now. Those minutes are a reasonable record of
 * the event, but they are not a measurement, and averaging them with timed repairs pulls
 * MTTR toward whatever the default preset happens to be. Statistics offers both views.
 *
 * @param array $rows results of wcc_kpi_ticket_metrics()
 * @return array the subset whose durations were measured
 */
function wcc_kpi_measured_only(array $rows): array
{
    return array_values(array_filter($rows, static fn($r) => empty($r['estimated'])));
}

/**
 * Reliability for one asset over the window.
 *
 * @param array         $downtimeWindows raw [{start,end}] down periods (report -> last action end) per event
 * @param int           $scheduledMinutes the asset's scheduled operating minutes in the window
 * @param int           $failures         number of failure-classified events on this asset
 * @param ShiftCalendar $cal
 * @return array{downtime:int,uptime:int,availability:float,mtbf:?int,failures:int}
 *         mtbf is null when there were no failures — there is no interval between failures to average.
 */
function wcc_kpi_asset_reliability(array $downtimeWindows, int $scheduledMinutes, int $failures, ShiftCalendar $cal): array
{
    $merged = $cal->mergeIntervals($downtimeWindows);           // overlapping faults are not double-counted
    $downtime = 0;
    foreach ($merged as $m) $downtime += $cal->getWorkingMinutes($m['start'], $m['end']);
    $downtime = min($downtime, max(0, $scheduledMinutes));
    $uptime   = max(0, $scheduledMinutes - $downtime);
    $avail    = $scheduledMinutes > 0 ? round(($uptime / $scheduledMinutes) * 100, 1) : 100.0;
    $mtbf     = $failures > 0 ? (int)round($uptime / $failures) : null;

    return ['downtime' => $downtime, 'uptime' => $uptime, 'availability' => $avail, 'mtbf' => $mtbf, 'failures' => $failures];
}

/**
 * Roll individual asset reliability rows up to the plant.
 *
 * @param array $assets rows from wcc_kpi_asset_reliability() for EVERY asset (incl. never-failed ones)
 * @return array{uptime:int,downtime:int,scheduled:int,failures:int,mtbf:?int,
 *               availability_fleet:float,availability_failed:float,failed_assets:int}
 */
function wcc_kpi_plant_rollup(array $assets): array
{
    $uptime = 0; $downtime = 0; $scheduled = 0; $failures = 0;
    $failedUptime = 0; $failedScheduled = 0; $failedCount = 0;

    foreach ($assets as $a) {
        $sched = $a['uptime'] + $a['downtime'];
        $uptime    += $a['uptime'];
        $downtime  += $a['downtime'];
        $scheduled += $sched;
        $failures  += $a['failures'];
        if ($a['failures'] > 0) {
            $failedUptime    += $a['uptime'];
            $failedScheduled += $sched;
            $failedCount++;
        }
    }

    return [
        'uptime'    => $uptime,
        'downtime'  => $downtime,
        'scheduled' => $scheduled,
        'failures'  => $failures,
        'mtbf'      => $failures > 0 ? (int)round($uptime / $failures) : null,
        // Fleet-wide (standard) vs the focused "assets that actually failed" view.
        'availability_fleet'  => $scheduled > 0 ? round(($uptime / $scheduled) * 100, 1) : 100.0,
        'availability_failed' => $failedScheduled > 0 ? round(($failedUptime / $failedScheduled) * 100, 1) : 100.0,
        'failed_assets' => $failedCount,
    ];
}

/**
 * The plant calendar every KPI surface schedules against: shift window, working weekdays, hours
 * per working day, and the plant holidays from app_settings. It was written out as literals at
 * each caller - here twice, in _rpt/statistics.php, api/get_historical_kpis.php and the monthly
 * report - so the day one of them changed, two screens would disagree about the same machine.
 * Callers that still carry their own literals use exactly these values.
 *
 * @return array{cal:ShiftCalendar,shift_start:string,shift_end:string,shift_hours:int,working_days:list<int>}
 */
function wcc_kpi_plant_calendar(PDO $pdo): array
{
    $shiftStart  = "06:00:00";
    $shiftEnd    = "22:00:00";
    $shiftHours  = 16;               // 2 x 8
    $workingDays = [1, 2, 3, 4, 5];  // ISO: 1 = Monday
    $holidays = [];
    try {
        $holJson  = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'plant_holidays'")->fetchColumn();
        $decoded  = json_decode((string)($holJson ?: "[]"), true);
        $holidays = is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) { /* no holidays table yet: schedule without them */ }
    return [
        "cal"          => new ShiftCalendar($shiftStart, $shiftEnd, $workingDays, $holidays),
        "shift_start"  => $shiftStart,
        "shift_end"    => $shiftEnd,
        "shift_hours"  => $shiftHours,
        "working_days" => $workingDays,
    ];
}
/**
 * The fleet the plant figures (Plant MTBF, availability) are measured over: the machines in service. A retired
 * (soft-deleted) machine is left out - it added a full period of trouble-free running time to every plant figure,
 * forever - while its events in the period still count, through its tickets. A line slot's placeholder is no
 * machine at all and is left out too: each one added a period of running time nothing ran (2026-10-29).
 * OP-98 A: this is today's list, by name, for the statistics page's Machine Explorer. Which machines a period's figures
 * are over comes from their status history: wcc_kpi_in_service().
 *
 * @return array<string,string> equip_id => equip_name, by name
 */
function wcc_kpi_fleet(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT equip_id, equip_name FROM equipment WHERE deleted_at IS NULL AND is_placeholder = 0 ORDER BY equip_name')->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(string)$id] = (string)$name;
    }
    return $out;
}

/**
 * The "glance" chips shown on the operations pages (Factory Health on
 * _maint/active_tickets.php, the header strip on _maint/pm_calendar.php).
 *
 * The CURRENT CALENDAR MONTH, as users asked; $days is not used. Early in a month there may be no closed
 * failure yet: MTBF is then null and the chips say so ("no failure this month") rather than show a number.
 *
 * Shift parameters mirror _rpt/statistics.php so the chips and the dashboard agree.
 *
 * @return array{mtbf:?float,labour:int,from:string,to:string,failures:int,machines:int}
 *         mtbf in HOURS (null only when the window genuinely had no failures),
 *         labour in minutes (mean hands-on repair effort per ticket).
 */
function wcc_kpi_glance(PDO $pdo, int $days = 30): array
{
    // The user requested that the active tickets and PM calendar show metrics
    // for the *current calendar month* rather than a rolling window.
    $from = date('Y-m-01');
    $to   = date('Y-m-t');

    $pc       = wcc_kpi_plant_calendar($pdo);
    $op       = wcc_kpi_window_summary($pdo, $from, $to, $pc['cal'], $pc['shift_hours'], $pc['working_days']);

    return [
        'mtbf'     => $op['mtbf'] === null ? null : round($op['mtbf'] / 60, 1), // hours
        'labour'   => $op['labour'],                                            // minutes, mean per ticket
        'failures' => $op['failures'],
        'machines' => $op['machines'],                                          // the fleet MTBF is over
        'from'     => $from,
        'to'       => $to,
    ];
}

/**
 * DB-backed convenience: the whole KPI picture for a date range, computed with the
 * same pure functions the dashboard uses. This is what the lighter consumers call
 * — the ops-page Factory Health chips, the trend API and the diagnostics page — so
 * every screen agrees. `_rpt/statistics.php` runs its own richer fetch (it also needs
 * per-asset tables, technician workload, parts) but through these same functions,
 * so a like-for-like window matches this to the minute.
 *
 * Scheduling (OP-98 A + B, David 2026-11-04): each machine's working minutes in the range while it was in service - no
 * plant holiday, no day still to come, no time it was OFFLINE or retired (wcc_kpi_in_service). $shiftHours and $workingDays
 * are no longer read: the calendar holds both. $now is for tests; it defaults to the clock. A caller with many windows reads
 * wcc_kpi_status_rows() once and passes it as $statusRows.
 *
 * @return array time metrics (mtta,mttr,mdt,active,ghost,hold,labour), failures,
 *               plant mtbf (minutes|null), availability_fleet/failed, scheduled_per_asset.
 */
function wcc_kpi_window_summary(PDO $pdo, string $startDate, string $endDate, ShiftCalendar $cal, int $shiftHours, array $workingDays, ?array $failureClasses = null, ?int $now = null, ?array $statusRows = null): array
{
    $failureClasses = $failureClasses ?? wcc_kpi_failure_classes($pdo);

    $workingDayCount = $cal->countWorkingDays($startDate, $endDate, $now);
    [$winStart, $winEnd] = wcc_kpi_window_stamps($startDate, $endDate, $now);
    $scheduledPerAsset = $cal->getWorkingMinutes($winStart, $winEnd);   /* a machine in service the whole time */
    $service = wcc_kpi_in_service($statusRows ?? wcc_kpi_status_rows($pdo), $startDate, $endDate, $cal, $now);

    $tk = $pdo->prepare("SELECT ticket_id, equip_id, report_date, report_time, event_class, closed_at, " . wcc_kpi_sql_machine_check('active_tickets.ticket_id') . "
                           FROM active_tickets
                          WHERE status = 'CLOSED' AND report_date >= ? AND report_date <= ?");
    $tk->execute([$startDate, $endDate]);
    $tickets = $tk->fetchAll(PDO::FETCH_ASSOC);

    $ax = $pdo->prepare("SELECT a.ticket_id, a.action_start, a.action_end, a.root_cause, a.action_taken, a.duration_source, a.after_state
                           FROM ticket_actions a
                           JOIN active_tickets t ON a.ticket_id = t.ticket_id
                          WHERE t.status = 'CLOSED' AND t.report_date >= ? AND t.report_date <= ?
                          ORDER BY a.action_start ASC");
    $ax->execute([$startDate, $endDate]);
    $byTicket = [];
    foreach ($ax->fetchAll(PDO::FETCH_ASSOC) as $a) $byTicket[$a['ticket_id']][] = $a;

    $rows = []; $assetData = [];
    foreach ($tickets as $t) {
        $eid = $t['equip_id'];
        if (!isset($assetData[$eid])) $assetData[$eid] = ['windows' => [], 'failures' => 0];

        $m = wcc_kpi_ticket_metrics($t, $byTicket[$t['ticket_id']] ?? [], $cal);
        $is_fail = wcc_kpi_counts_as_failure($t['event_class'] ?? 'failure', $failureClasses);

        if ($is_fail) $assetData[$eid]['failures']++;

        $win = wcc_kpi_downtime_window($t, $byTicket[$t['ticket_id']] ?? []);
        if ($win !== null) $assetData[$eid]['windows'][] = $win;

        if (!$m['measurable']) continue;   // no usable action: not a data point for the time metrics

        $m['is_failure'] = $is_fail;
        $rows[] = $m;
    }

    // Roll up over every machine, so plant MTBF and availability are fleet-wide - the fleet being the
    // machines in service in this range (wcc_kpi_in_service, OP-98 A).
    $allRows = [];
    foreach ($assetData as $eid => $dta) {
        $allRows[$eid] = wcc_kpi_machine_reliability($dta['windows'], $service[$eid] ?? null, $dta['failures'], $cal);
    }
    foreach ($service as $eid => $sv) {
        if (!isset($allRows[$eid])) $allRows[$eid] = wcc_kpi_machine_reliability([], $sv, 0, $cal);
    }

    $plant    = wcc_kpi_plant_rollup($allRows);
    $agg      = wcc_kpi_aggregate($rows);
    $measured = wcc_kpi_measured_only($rows);
    $aggMeas  = wcc_kpi_aggregate($measured);

    return [
        'count'               => $agg['count'],                 // measurable tickets (time-metric population)
        'mtta_count'          => $agg['mtta_count'],            // the MTTA population (backfills left out), for weighted means
        'failures'            => $plant['failures'],
        'mtta'                => $agg['mtta'],
        'mttr'                => $agg['mttr'],
        'mdt'                 => $agg['mdt'],
        'active'              => $agg['active'],
        'ghost'               => $agg['ghost'],
        'hold'                => $agg['hold'],
        'labour'              => $agg['labour'],
        'mtbf'                => $plant['mtbf'],                 // minutes, or null
        'uptime'              => $plant['uptime'],              // fleet uptime minutes (for rolling targets)
        'downtime'            => $plant['downtime'],
        'availability_fleet'  => $plant['availability_fleet'],
        'availability_failed' => $plant['availability_failed'],
        'scheduled_per_asset' => $scheduledPerAsset,
        'machines'            => count($service),                // the fleet the plant figures are over
        'working_days'        => $workingDayCount,
        'estimated_count'     => count($rows) - count($measured),   // quick resolves in the population
        'agg_measured'        => $aggMeas,                          // the same metrics, timed repairs only
    ];
}

/**
 * OP-98 F (David 2026-11-04: "leave it out of downtime; it stays a ticket"): a SELECT column saying a ticket was raised by
 * a machine check that did not find its machine (inc/inventory_checks.php invc_mark_missing). The check item's ticket_id
 * is the mark, whatever became of the item: a machine that turned up keeps its ticket, as the record it was looked for.
 * event_class is no mark - 'inspection' is also what a person picks on the report form. $ticketIdCol is code, never input.
 */
function wcc_kpi_sql_machine_check(string $ticketIdCol): string
{
    return "EXISTS (SELECT 1 FROM inventory_check_items ici WHERE ici.ticket_id = $ticketIdCol) AS machine_check";
}

/**
 * OP-95 (David 2026-11-04: "work start time is a separate parameter"): when the first real work on a ticket started, as
 * MTTA reads it - a hold marker is not work (OP-64) and an unusable entry counts nowhere - or null while nobody saved work.
 */
function wcc_kpi_first_work_start(array $actions): ?int
{
    $first = null;
    foreach ($actions as $a) {
        $iv = wcc_kpi_action_interval($a);
        if ($iv === null || wcc_kpi_is_hold_marker($a)) continue;
        $first = $first === null ? $iv['start'] : min($first, $iv['start']);
    }
    return $first;
}

/**
 * OP-98 A (David 2026-11-04: "keep a status history, so each period uses the state the machine had then"). Every machine's
 * rows of equipment_status_history, oldest first: one query for the whole plant, never one per machine. A placeholder is no
 * machine and has none. A machine with no row was written straight to the table, past the app (test fixtures, an old tool):
 * it reads as migration 0092's baseline reads it - in service since always when its flag says so, or until it was retired.
 *
 * @return array<int,list<array{ts:int,on:bool}>>
 */
function wcc_kpi_status_rows(PDO $pdo): array
{
    $out = [];
    $rows = $pdo->query('SELECT e.equip_id, e.is_active, UNIX_TIMESTAMP(e.deleted_at) AS retired_ts, UNIX_TIMESTAMP(h.changed_at) AS ts, h.in_service
                           FROM equipment e
                           LEFT JOIN equipment_status_history h ON h.equip_id = e.equip_id
                          WHERE e.is_placeholder = 0
                          ORDER BY e.equip_id, h.changed_at, h.history_id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $id = (int)$r['equip_id'];
        if ($r['ts'] === null) {
            $retired = $r['retired_ts'] !== null ? (int)$r['retired_ts'] : null;
            $out[$id] = [['ts' => 0, 'on' => $retired !== null || (int)$r['is_active'] === 1]];
            if ($retired !== null) { $out[$id][] = ['ts' => $retired, 'on' => false]; }
            continue;
        }
        $out[$id][] = ['ts' => (int)$r['ts'], 'on' => (int)$r['in_service'] === 1];
    }
    return $out;
}

/**
 * A machine's in-service spans: a row with in_service = 1 opens one, the next row with 0 closes it. Still open = open-ended.
 *
 * @param list<array{ts:int,on:bool}> $rows oldest first
 * @return list<array{start:int,end:int}>
 */
function wcc_kpi_service_spans(array $rows): array
{
    $spans = [];
    $from = null;
    foreach ($rows as $r) {
        if ($r['on']) { $from ??= $r['ts']; continue; }
        if ($from !== null) { $spans[] = ['start' => $from, 'end' => $r['ts']]; $from = null; }
    }
    if ($from !== null) { $spans[] = ['start' => $from, 'end' => PHP_INT_MAX]; }
    return $spans;
}

/**
 * OP-98 B (David 2026-11-04): a date range as stamps, cut at $now: the days still to come have run nothing, today counts up
 * to now.
 *
 * @return array{0:int,1:int}
 */
function wcc_kpi_window_stamps(string $startDate, string $endDate, ?int $now = null): array
{
    return [(int)strtotime($startDate . ' 00:00:00'), min((int)strtotime($endDate . ' 23:59:59'), $now ?? time())];
}

/**
 * The machines in service in a date range and what each was scheduled: the working minutes (no weekend, no plant holiday, no
 * day still to come) of its spans inside the range. Only machines in service at some moment of it. 'spans' is the machine's
 * whole history: a stop that runs past the range still counts (manual: "also the part after Till"), but not while it was OFFLINE.
 * Pure. Equal spans are computed once, so a plant of machines in service all along costs one calendar walk.
 *
 * @param array<int,list<array{ts:int,on:bool}>> $statusRows wcc_kpi_status_rows()
 * @return array<int,array{minutes:int,spans:list<array{start:int,end:int}>}>
 */
function wcc_kpi_in_service(array $statusRows, string $startDate, string $endDate, ShiftCalendar $cal, ?int $now = null): array
{
    [$from, $to] = wcc_kpi_window_stamps($startDate, $endDate, $now);
    $out = [];
    $memo = [];
    foreach ($statusRows as $id => $rows) {
        $spans = wcc_kpi_service_spans($rows);
        $minutes = 0;
        $member = false;
        foreach ($spans as $s) {
            $a = max($s['start'], $from);
            $b = min($s['end'], $to);
            if ($b <= $a) continue;
            $member = true;
            $minutes += $memo[$a . '|' . $b] ??= $cal->getWorkingMinutes($a, $b);
        }
        if ($member) { $out[$id] = ['minutes' => $minutes, 'spans' => $spans]; }
    }
    return $out;
}

/**
 * One machine's reliability over a range, from its downtime windows and its wcc_kpi_in_service() row (null: not in service in
 * the range - no running time, and a stop then is no downtime; its failures still count). A window counts only for the part
 * inside a service span.
 *
 * @param array{minutes:int,spans:list<array{start:int,end:int}>}|null $service
 * @return array{downtime:int,uptime:int,availability:float,mtbf:?int,failures:int}
 */
function wcc_kpi_machine_reliability(array $windows, ?array $service, int $failures, ShiftCalendar $cal): array
{
    $clipped = [];
    foreach ($windows as $w) {
        foreach (($service['spans'] ?? []) as $s) {
            $a = max($w['start'], $s['start']);
            $b = min($w['end'], $s['end']);
            if ($b > $a) { $clipped[] = ['start' => $a, 'end' => $b]; }
        }
    }
    return wcc_kpi_asset_reliability($clipped, (int)($service['minutes'] ?? 0), $failures, $cal);
}

/**
 * FACTORY HEALTH, AVAILABLE NOW, for Active Tickets and the phone (api/companion/factory_health.php): of the machines in
 * service right now - ONLINE, not retired, no placeholder - how many have a live ticket. A machine-check ticket is no stop
 * (OP-98 F); a ticket on an OFFLINE machine takes nothing from a figure the machine is not in.
 *
 * @return array{total:int,down:int,pct:float}
 */
function wcc_kpi_available_now(PDO $pdo): array
{
    $total = (int)$pdo->query('SELECT COUNT(*) FROM equipment WHERE deleted_at IS NULL AND is_placeholder = 0 AND is_active = 1')->fetchColumn();
    $down = (int)$pdo->query("SELECT COUNT(DISTINCT t.equip_id)
                                FROM active_tickets t
                                JOIN equipment e ON e.equip_id = t.equip_id AND e.deleted_at IS NULL AND e.is_placeholder = 0 AND e.is_active = 1
                               WHERE t.status IN ('OPEN', 'ESCALATED', 'PENDING', 'HOLD')
                                 AND NOT EXISTS (SELECT 1 FROM inventory_check_items ici WHERE ici.ticket_id = t.ticket_id)")->fetchColumn();
    return ['total' => $total, 'down' => $down, 'pct' => $total > 0 ? round((($total - $down) / $total) * 100, 1) : 100.0];
}

/**
 * Roll the last 30 days of reliability metrics into analytics_logs (upsert per metric).
 *
 * Moved here from api/cron_analytics.php when the scheduled jobs were deleted (G7,
 * 2026-09-15). The analytics diagnostics page runs it on demand; recreating a scheduled job
 * later is a one-line call to this function.
 *
 * @return array<string,float|int> the metrics written
 */
function wcc_analytics_rollup(PDO $pdo): array
{
    $pc = wcc_kpi_plant_calendar($pdo);

    $start = date('Y-m-d', strtotime('-30 days'));
    $end   = date('Y-m-d');
    $s = wcc_kpi_window_summary($pdo, $start, $end, $pc['cal'], $pc['shift_hours'], $pc['working_days']);
    $total_orders = (float)$pdo->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();

    $metrics = [
        'Total Breakdowns'     => $s['failures'],
        'Total Downtime (Hrs)' => round($s['downtime'] / 60, 2),
        'MTTR (Hrs)'           => round($s['mttr'] / 60, 2),
        'MTTA (Hrs)'           => round($s['mtta'] / 60, 2),
        'MTBF (Hrs)'           => $s['mtbf'] === null ? 0 : round($s['mtbf'] / 60, 2),
        'Availability (%)'     => $s['availability_fleet'],
        'Total PO Orders'      => $total_orders,
    ];
    $upsert = $pdo->prepare("INSERT INTO analytics_logs (metric_name, metric_value) VALUES (?, ?)
                             ON DUPLICATE KEY UPDATE metric_value = VALUES(metric_value)");
    foreach ($metrics as $name => $val) {
        $upsert->execute([$name, $val]);
    }
    // metrics retired by the KPI model correction
    $pdo->prepare("DELETE FROM analytics_logs WHERE metric_name IN ('OEE (%)', 'MTTD (Hrs)')")->execute();
    return $metrics;
}
