<?php
/**
 * The yearly maintenance plan (OP-105; migration 0100).
 *
 * ONE TRUTH. A schedule's next day is pm_schedules.next_run_date, with or without a plan. The plan adds the days after it:
 * pm_plan_jobs has one row per planned day. While a schedule has open planned days, next_run_date is the earliest of them;
 * every door that moves one moves the other (wcc_pm_plan_sync). A schedule without planned days follows its own interval, and
 * the pages show the days that gives (they are worked out, not stored).
 * Once a day has its order, the order is the truth: the job only knows wo_id, and late, missed, covered or done is read there.
 *
 *   state   open      no order yet            ordered   wo_id has the rest
 *           done      finished with a higher order, without one of its own (inc/pm_overlap.php)
 *           skipped   by a planner (reason), or by the system (reason_code): overtaken = a later day of the same schedule took its
 *                     place, gone = its order was deleted
 *
 * ORDERS ARE MADE AHEAD for planned days, as far as the setting says (the month before, unless changed), never further.
 * WHO WRITES WHEN: the PM run and "make the plan" hold the run's lock; every writer locks the schedule first, then the job.
 *
 *   wcc_pm_plan_settings() / _groups() / _calendar()    how the plan is made (written by inc/pm_plan_make.php)
 *   wcc_pm_plan_sync()      next_run_date after a planned day changed
 *   wcc_pm_plan_open()      the open days the run looks at; wcc_pm_plan_tidy() what it settles first
 *   wcc_pm_plan_act()       the planner's buttons: move, skip, set back
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/pm_overlap.php';

const WCC_PM_PLAN_LEADS = ['day', 'week', 'month', 'two_months'];
const WCC_PM_PLAN_SPREADS = ['even', 'line', 'same_day'];
const WCC_PM_PLAN_MINUTES_DEFAULT = 30;
const WCC_PM_PLAN_REASON_MAX = 255;

/* ================================================================================ settings */

/**
 * weekdays: [] = the days of the shift calendar. rest: how machines in no group are planned.
 * @return array{lead:string, effort:string, minutes:int, holidays:bool, weekdays:list<int>, rest:array{use_pattern:bool, pattern:array<int,list<int>>, spread:string, day_minutes:int}}
 */
function wcc_pm_plan_settings(PDO $pdo): array
{
    $v = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key LIKE 'pm.plan.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $lead = (string)($v['pm.plan.lead'] ?? '');
    $minutes = (string)($v['pm.plan.minutes'] ?? '');
    $days = json_decode((string)($v['pm.plan.weekdays'] ?? ''), true);
    $rest = json_decode((string)($v['pm.plan.rest'] ?? ''), true);
    return ['lead' => in_array($lead, WCC_PM_PLAN_LEADS, true) ? $lead : 'month',
            'effort' => ($v['pm.plan.effort'] ?? '') === 'category' ? 'category' : 'checklist',
            'minutes' => ctype_digit($minutes) && (int)$minutes > 0 ? (int)$minutes : WCC_PM_PLAN_MINUTES_DEFAULT,
            'holidays' => ($v['pm.plan.holidays'] ?? '1') !== '0',
            'weekdays' => is_array($days) ? array_values(array_filter(array_map('intval', $days), static fn(int $d): bool => $d >= 1 && $d <= 7)) : [],
            'rest' => wcc_pm_plan_way(is_array($rest) ? $rest : [])];
}

/** How a group is planned, from a stored row. @return array{use_pattern:bool, pattern:array<int,list<int>>, spread:string, day_minutes:int} */
function wcc_pm_plan_way(array $r): array
{
    $p = is_string($r['pattern'] ?? null) ? json_decode((string)$r['pattern'], true) : ($r['pattern'] ?? []);
    $pattern = [];
    foreach (is_array($p) ? $p : [] as $level => $months) {
        $months = array_values(array_unique(array_filter(array_map('intval', (array)$months), static fn(int $m): bool => $m >= 1 && $m <= 12)));
        sort($months);
        if ((int)$level > 0 && $months !== []) { $pattern[(int)$level] = $months; }
    }
    ksort($pattern);
    return ['use_pattern' => !empty($r['use_pattern']), 'pattern' => $pattern,
            'spread' => in_array($r['spread'] ?? '', WCC_PM_PLAN_SPREADS, true) ? (string)$r['spread'] : 'even', 'day_minutes' => max(0, (int)($r['day_minutes'] ?? 0))];
}

/** @return array<int, array<string,mixed>> by id, in their order: name, lines, workshops and the way they are planned */
function wcc_pm_plan_groups(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT * FROM pm_plan_groups ORDER BY sort_order, group_id') as $g) {
        $out[(int)$g['group_id']] = ['id' => (int)$g['group_id'], 'name' => (string)$g['name'], 'workshops' => [], 'lines' => []] + wcc_pm_plan_way($g);
    }
    foreach ($pdo->query('SELECT group_id, workshop_id, line_id FROM pm_plan_group_members') as $m) {
        $k = $m['line_id'] !== null ? 'lines' : 'workshops';
        $out[(int)$m['group_id']][$k][] = (int)($m['line_id'] ?? $m['workshop_id']);
    }
    return $out;
}

/** The group of a machine: its line's, else its workshop's, else 0. */
function wcc_pm_plan_group_of(array $groups, ?int $line, ?int $workshop): int
{
    $byShop = 0;
    foreach ($groups as $id => $g) {
        if ($line !== null && in_array($line, $g['lines'], true)) { return $id; }
        if ($workshop !== null && in_array($workshop, $g['workshops'], true)) { $byShop = $id; }
    }
    return $byShop;
}

/** The last day the run makes orders for. */
function wcc_pm_plan_horizon(string $lead, string $today): string
{
    $first = substr($today, 0, 8) . '01';
    return match ($lead) {
        'day' => $today,
        'week' => date('Y-m-d', (int)strtotime($today . ' +7 day')),
        'two_months' => date('Y-m-t', (int)strtotime($first . ' +2 month')),
        default => date('Y-m-t', (int)strtotime($first . ' +1 month')),
    };
}

/* ================================================================================ working days */

/** @return array{weekdays:list<int>, holidays:array<string,string>, closures:list<array{name:string, from:string, to:string, group:?int}>} */
function wcc_pm_plan_calendar(PDO $pdo, ?array $settings = null): array
{
    $settings ??= wcc_pm_plan_settings($pdo);
    $holidays = [];
    if ($settings['holidays']) {
        require_once __DIR__ . '/schedule_lib.php';
        $v = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('plant_holidays', 'plant_holiday_labels')")->fetchAll(PDO::FETCH_KEY_PAIR);
        $names = json_decode((string)($v['plant_holiday_labels'] ?? ''), true);
        foreach (wcc_schedule_parse_holiday_entries($v['plant_holidays'] ?? '[]') as $h) {
            $holidays[$h['date']] = $h['label'] !== '' ? $h['label'] : (string)(is_array($names) ? ($names[$h['date']] ?? '') : '');
        }
    }
    $weekdays = $settings['weekdays'];
    if ($weekdays === []) {
        require_once __DIR__ . '/kpi.php';
        $weekdays = wcc_kpi_plant_calendar($pdo)['working_days'];
    }
    $closures = [];
    foreach ($pdo->query('SELECT name, date_from, date_to, group_id FROM pm_plan_closures ORDER BY date_from, closure_id') as $c) {
        $closures[] = ['name' => (string)$c['name'], 'from' => (string)$c['date_from'], 'to' => (string)$c['date_to'], 'group' => $c['group_id'] !== null ? (int)$c['group_id'] : null];
    }
    return ['weekdays' => $weekdays, 'holidays' => $holidays, 'closures' => $closures];
}

/** Does nobody work on this day in this group? */
function wcc_pm_plan_is_free(array $cal, string $day, int $group): bool
{
    if (isset($cal['holidays'][$day]) || !in_array((int)date('N', (int)strtotime($day)), $cal['weekdays'], true)) { return true; }
    foreach ($cal['closures'] as $c) {
        if (($c['group'] === null || $c['group'] === $group) && $day >= $c['from'] && $day <= $c['to']) { return true; }
    }
    return false;
}

/** The working day nearest to $day between two days, or null when there is none. */
function wcc_pm_plan_near(array $cal, string $day, string $from, string $to, int $group): ?string
{
    for ($i = 0; $i <= 366; $i++) {
        $later = date('Y-m-d', (int)strtotime($day . ' +' . $i . ' day'));
        $earlier = date('Y-m-d', (int)strtotime($day . ' -' . $i . ' day'));
        if ($later > $to && $earlier < $from) { return null; }
        foreach ([$later, $earlier] as $d) {
            if ($d >= $from && $d <= $to && !wcc_pm_plan_is_free($cal, $d, $group)) { return $d; }
        }
    }
    return null;
}

/* ================================================================================ a schedule and its planned days */

/** The day after $after on which this level is due again: the group's next ticked month, else the schedule's own interval. */
function wcc_pm_plan_step(array $way, ?int $level, int $freqDays, string $after): ?string
{
    if ($way['use_pattern'] && $level !== null && isset($way['pattern'][$level])) {
        for ($i = 1; $i <= 12; $i++) {
            $t = (int)strtotime(substr($after, 0, 8) . '01 +' . $i . ' month');
            if (in_array((int)date('n', $t), $way['pattern'][$level], true)) { return date('Y-m-d', $t); }
        }
    }
    return $freqDays > 0 ? date('Y-m-d', (int)strtotime($after . ' +' . $freqDays . ' day')) : null;
}

/** Has this schedule open planned days? */
function wcc_pm_plan_has(PDO $pdo, int $scheduleId): bool
{
    $st = $pdo->prepare("SELECT 1 FROM pm_plan_jobs WHERE schedule_id = ? AND state = 'open' LIMIT 1");
    $st->execute([$scheduleId]);
    return (bool)$st->fetchColumn();
}

/** The open planned days of a schedule, nearest to $near first. @return list<string> */
function wcc_pm_plan_days(PDO $pdo, int $scheduleId, string $near): array
{
    $st = $pdo->prepare("SELECT due_date FROM pm_plan_jobs WHERE schedule_id = ? AND state = 'open' ORDER BY ABS(DATEDIFF(due_date, ?)), due_date");
    $st->execute([$scheduleId, $near]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** @return ?array<string,mixed> the earliest open job of a schedule */
function wcc_pm_plan_first(PDO $pdo, int $scheduleId): ?array
{
    $st = $pdo->prepare("SELECT * FROM pm_plan_jobs WHERE schedule_id = ? AND state = 'open' ORDER BY due_date LIMIT 1");
    $st->execute([$scheduleId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return ?array<string,mixed> the job of a schedule on a day */
function wcc_pm_plan_on(PDO $pdo, int $scheduleId, string $day): ?array
{
    $st = $pdo->prepare('SELECT * FROM pm_plan_jobs WHERE schedule_id = ? AND due_date = ?');
    $st->execute([$scheduleId, $day]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * next_run_date = the earliest open planned day; when all are used, the schedule goes on from the last one (or from $served, the
 * day its work was done, when that is later). Nothing happens for a schedule that never was in a plan. The caller holds the schedule's row.
 */
function wcc_pm_plan_sync(PDO $pdo, int $scheduleId, ?string $served = null): void
{
    $st = $pdo->prepare("SELECT MIN(IF(state = 'open', due_date, NULL)) AS first_open, MAX(due_date) AS last_day FROM pm_plan_jobs WHERE schedule_id = ?");
    $st->execute([$scheduleId]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j || $j['last_day'] === null) { return; }
    $next = $j['first_open'];
    if ($next === null) {
        $st = $pdo->prepare('SELECT s.frequency_days, COALESCE(s.level_id, c.level_id) AS eff_level, e.line_id, e.workshop_id FROM pm_schedules s
                               LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id LEFT JOIN equipment e ON e.equip_id = s.equipment_id WHERE s.schedule_id = ?');
        $st->execute([$scheduleId]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) { return; }
        $groups = wcc_pm_plan_groups($pdo);
        $g = wcc_pm_plan_group_of($groups, $s['line_id'] !== null ? (int)$s['line_id'] : null, $s['workshop_id'] !== null ? (int)$s['workshop_id'] : null);
        $next = wcc_pm_plan_step($groups[$g] ?? wcc_pm_plan_settings($pdo)['rest'], $s['eff_level'] !== null ? (int)$s['eff_level'] : null,
            (int)$s['frequency_days'], max((string)$j['last_day'], (string)$served));
    }
    if ($next !== null) { $pdo->prepare('UPDATE pm_schedules SET next_run_date = ? WHERE schedule_id = ?')->execute([$next, $scheduleId]); }
}

/**
 * Put a job on another day, with its order and the overlaps that name it. False when the schedule has a job on that day already.
 * The caller holds the schedule's row and calls wcc_pm_plan_sync().
 */
function wcc_pm_plan_put(PDO $pdo, array $job, string $to): bool
{
    $from = (string)$job['due_date'];
    if ($from === $to) { return true; }
    if (wcc_pm_plan_on($pdo, (int)$job['schedule_id'], $to) !== null) { return false; }
    $pdo->prepare('UPDATE pm_plan_jobs SET due_date = ?, version = version + 1 WHERE job_id = ?')->execute([$to, (int)$job['job_id']]);
    if ($job['wo_id'] !== null) { $pdo->prepare('UPDATE work_orders SET scheduled_date = ? WHERE wo_id = ?')->execute([$to, (int)$job['wo_id']]); }
    wcc_pm_overlap_moved($pdo, (int)$job['schedule_id'], $from, $to, $job['wo_id'] !== null ? (int)$job['wo_id'] : null);
    return true;
}

/** @param array<string,mixed> $was  @param array<string,mixed> $now */
function wcc_pm_plan_audit(string $what, array $job, array $was, array $now, ?int $actor, string $why = ''): void
{
    wcc_audit_log('pm_plan.' . $what, 'pm_plan_jobs', (string)$job['job_id'], $was, $now + ['schedule_id' => (int)$job['schedule_id'], 'wo_id' => $job['wo_id'] !== null ? (int)$job['wo_id'] : null]
        + ($actor !== null ? ['actor' => $actor] : []), $why !== '' ? $why : ($actor === null ? 'PM run' : 'Yearly plan'));
}

/* ================================================================================ the PM run */

/**
 * The open planned days up to the horizon, by schedule, earliest first; of the days that are over only the last. A day a higher order
 * holds is left out until it is due. @return array{planned:array<int,true>, jobs:array<int, list<array<string,mixed>>>}
 */
function wcc_pm_plan_open(PDO $pdo, string $today): array
{
    $planned = [];
    foreach ($pdo->query("SELECT DISTINCT schedule_id FROM pm_plan_jobs WHERE state = 'open'") as $r) { $planned[(int)$r['schedule_id']] = true; }
    $jobs = [];
    if ($planned === []) { return ['planned' => [], 'jobs' => []]; }
    $st = $pdo->prepare("SELECT j.* FROM pm_plan_jobs j WHERE j.state = 'open' AND j.due_date <= ?
                            AND NOT (j.due_date > ? AND EXISTS (SELECT 1 FROM pm_overlaps o WHERE o.schedule_id = j.schedule_id AND o.due_date = j.due_date AND o.state = 'covered'))
                          ORDER BY j.schedule_id, j.due_date");
    $st->execute([wcc_pm_plan_horizon(wcc_pm_plan_settings($pdo)['lead'], $today), $today]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $sid = (int)$j['schedule_id'];
        if ($j['due_date'] <= $today && isset($jobs[$sid])) { $jobs[$sid] = []; }
        $jobs[$sid][] = $j;
    }
    return ['planned' => $planned, 'jobs' => $jobs];
}

/**
 * Before the run looks: days without an order that a later day of the same schedule has overtaken, and jobs whose order was deleted.
 * @return array{overtaken:int, gone:int}
 */
function wcc_pm_plan_tidy(PDO $pdo, string $today): array
{
    $out = ['overtaken' => 0, 'gone' => 0];
    $find = ['gone' => "SELECT j.job_id FROM pm_plan_jobs j LEFT JOIN work_orders w ON w.wo_id = j.wo_id WHERE j.state = 'ordered' AND (w.wo_id IS NULL OR w.deleted_at IS NOT NULL)",
             'overtaken' => "SELECT j.job_id FROM pm_plan_jobs j JOIN pm_schedules s ON s.schedule_id = j.schedule_id AND s.active = 1
                              WHERE j.state = 'open' AND j.due_date < " . $pdo->quote($today) . "
                                AND EXISTS (SELECT 1 FROM pm_plan_jobs k WHERE k.schedule_id = j.schedule_id AND k.state <> 'skipped' AND k.due_date > j.due_date AND k.due_date <= " . $pdo->quote($today) . ")
                                AND NOT EXISTS (SELECT 1 FROM pm_overlaps o WHERE o.schedule_id = j.schedule_id AND o.due_date = j.due_date AND o.state = 'covered')"];
    foreach ($find as $why => $sql) {
        foreach (array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            $out[$why] += wcc_pm_tx($pdo, static function () use ($pdo, $id, $why): int {
                $j = wcc_pm_plan_lock($pdo, $id);
                if ($j === null || $j['state'] !== ($why === 'gone' ? 'ordered' : 'open')) { return 0; }
                $pdo->prepare("UPDATE pm_plan_jobs SET state = 'skipped', reason = '', reason_code = ?, version = version + 1, changed_by = NULL, changed_at = NOW() WHERE job_id = ?")->execute([$why, $id]);
                wcc_pm_plan_sync($pdo, (int)$j['schedule_id']);
                wcc_pm_plan_audit('skip', $j, ['state' => $j['state']], ['state' => 'skipped', 'reason' => $why, 'due_date' => $j['due_date']], null);
                return 1;
            });
        }
    }
    return $out;
}

/** The job with its schedule locked first, then itself. @return ?array<string,mixed> */
function wcc_pm_plan_lock(PDO $pdo, int $jobId): ?array
{
    $st = $pdo->prepare('SELECT schedule_id FROM pm_plan_jobs WHERE job_id = ?');
    $st->execute([$jobId]);
    $sid = $st->fetchColumn();
    if ($sid === false) { return null; }
    $pdo->prepare('SELECT schedule_id FROM pm_schedules WHERE schedule_id = ? FOR UPDATE')->execute([(int)$sid]);
    $st = $pdo->prepare('SELECT * FROM pm_plan_jobs WHERE job_id = ? FOR UPDATE');
    $st->execute([$jobId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * The cycle target is reached while the order of a later planned day is waiting: that order is due now.
 * Inside wcc_pm_fire()'s transaction. @return ?int the order
 */
function wcc_pm_plan_bring_forward(PDO $pdo, int $scheduleId, string $today): ?int
{
    $st = $pdo->prepare("SELECT j.* FROM pm_plan_jobs j JOIN work_orders w ON w.wo_id = j.wo_id AND w.status = 'Scheduled' AND w.started_at IS NULL AND w.deleted_at IS NULL
                          WHERE j.schedule_id = ? AND j.state = 'ordered' ORDER BY j.due_date LIMIT 1 FOR UPDATE");
    $st->execute([$scheduleId]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j || $j['due_date'] <= $today || !wcc_pm_plan_put($pdo, $j, $today)) { return null; }
    wcc_pm_plan_audit('move', $j, ['due_date' => $j['due_date']], ['due_date' => $today, 'reason' => 'cycles'], null);
    return (int)$j['wo_id'];
}

/* ================================================================================ the planner's buttons */

/**
 * Move, skip or set back one job or a selection. Each job is its own step: one that cannot be changed stops no other, and one that
 * somebody else changed since the page was loaded is left alone and named.
 *
 * @param list<array{0:int, 1:int}> $items job id and the version the planner saw
 * @param array<string,mixed> $in move: to (YYYY-MM-DD, or YYYY-MM = the same time of that month, on a working day); skip: reason
 * @return array{ok:bool, message:string, done:int, free:int, failed:list<array{job:int, text:string}>}
 */
function wcc_pm_plan_act(PDO $pdo, string $do, array $items, array $in, int $actor): array
{
    $no = static fn(string $m): array => ['ok' => false, 'message' => $m, 'done' => 0, 'free' => 0, 'failed' => []];
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $to = is_string($in['to'] ?? null) ? $in['to'] : '';
    $reason = is_string($in['reason'] ?? null) ? trim((string)$in['reason']) : '';
    if ($items === []) { return $no(__('pm_plan.err.none')); }
    if ($do === 'move') {
        $d = DateTime::createFromFormat('!Y-m-d', strlen($to) === 7 ? $to . '-01' : $to);
        if (!$d || !str_starts_with($d->format('Y-m-d'), $to) || $to < substr($today, 0, strlen($to)) || $d->format('Y') > (string)((int)substr($today, 0, 4) + 2)) { return $no(__('pm_plan.err.date')); }
    } elseif ($do === 'skip') {
        if ($reason === '') { return $no(__('pm_plan.err.reason')); }
        if (mb_strlen($reason, 'UTF-8') > WCC_PM_PLAN_REASON_MAX) { return $no(__('pm_plan.err.reason_long', ['max' => WCC_PM_PLAN_REASON_MAX])); }
    } elseif ($do !== 'back') {
        return $no(__('pm_plan.err.none'));
    }
    $cal = wcc_pm_plan_calendar($pdo);
    $groups = wcc_pm_plan_groups($pdo);
    $out = ['ok' => true, 'message' => '', 'done' => 0, 'free' => 0, 'failed' => []];
    foreach ($items as [$id, $version]) {
        $closed = null;
        $free = 0;
        try {
            $r = wcc_pm_tx($pdo, static function () use ($pdo, $do, $id, $version, $to, $reason, $actor, $today, $cal, $groups, &$free, &$closed): ?string {
                $j = wcc_pm_plan_lock($pdo, $id);
                if ($j === null) { return __('pm_plan.err.gone'); }
                if ((int)$j['version'] !== $version) { return __('pm_plan.err.changed'); }
                $wo = null;
                if ($j['wo_id'] !== null) {
                    $st = $pdo->prepare('SELECT wo_id, status, started_at, deleted_at, covered_by_wo_id FROM work_orders WHERE wo_id = ? FOR UPDATE');
                    $st->execute([(int)$j['wo_id']]);
                    $wo = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                $st = $pdo->prepare("SELECT covering_wo_id FROM pm_overlaps WHERE schedule_id = ? AND due_date = ? AND state = 'covered' LIMIT 1");
                $st->execute([(int)$j['schedule_id'], $j['due_date']]);
                if ($st->fetch() || ($wo !== null && $wo['covered_by_wo_id'] !== null)) { return __('pm_plan.err.covered'); }
                if ($do !== 'back') {
                    if ($j['state'] !== 'open' && !($j['state'] === 'ordered' && $wo !== null && $wo['status'] === 'Scheduled' && $wo['started_at'] === null && $wo['deleted_at'] === null)) { return __('pm_plan.err.over'); }
                } elseif ($j['state'] !== 'skipped') {
                    return __('pm_plan.err.not_skipped');
                }
                $st = $pdo->prepare('SELECT e.line_id, e.workshop_id FROM pm_schedules s JOIN equipment e ON e.equip_id = s.equipment_id WHERE s.schedule_id = ?');
                $st->execute([(int)$j['schedule_id']]);
                $m = $st->fetch(PDO::FETCH_ASSOC) ?: ['line_id' => null, 'workshop_id' => null];
                $group = wcc_pm_plan_group_of($groups, $m['line_id'] !== null ? (int)$m['line_id'] : null, $m['workshop_id'] !== null ? (int)$m['workshop_id'] : null);
                $by = $pdo->prepare('UPDATE pm_plan_jobs SET changed_by = ?, changed_at = NOW(), by_hand = 1 WHERE job_id = ?');

                $day = (string)$j['due_date'];
                if ($do === 'move') {
                    $day = $to;
                    if (strlen($to) === 7) {
                        $last = date('Y-m-t', (int)strtotime($to . '-01'));
                        $want = min($to . substr((string)$j['due_date'], 7), $last);
                        $day = wcc_pm_plan_near($cal, max($want, $today), max($to . '-01', $today), $last, $group) ?? max($want, $today);
                    }
                    if ($day === $j['due_date']) { return null; }
                    if (!wcc_pm_plan_put($pdo, $j, $day)) { return __('pm_plan.err.taken', ['date' => wcc_pm_plan_day($day)]); }
                    $by->execute([$actor, $id]);
                    $free = wcc_pm_plan_is_free($cal, $day, $group) ? 1 : 0;
                    wcc_pm_plan_audit('move', $j, ['due_date' => $j['due_date']], ['due_date' => $day], $actor);
                } elseif ($do === 'skip') {
                    if ($wo !== null) {
                        $pdo->prepare("UPDATE work_orders SET status = 'Cancelled' WHERE wo_id = ?")->execute([(int)$wo['wo_id']]);
                        wcc_audit_log('work_order.cancelled', 'work_orders', (string)$wo['wo_id'], ['status' => $wo['status']], ['status' => 'Cancelled', 'reason' => $reason, 'actor' => $actor], 'Skipped in the yearly plan');
                        $closed = (int)$wo['wo_id'];
                    }
                    $pdo->prepare("UPDATE pm_plan_jobs SET state = 'skipped', reason = ?, reason_code = '', version = version + 1 WHERE job_id = ?")->execute([$reason, $id]);
                    $by->execute([$actor, $id]);
                    wcc_pm_plan_audit('skip', $j, ['state' => $j['state']], ['state' => 'skipped', 'reason' => $reason, 'due_date' => $j['due_date']], $actor);
                } else {
                    /* a day that is over comes back today, or on the next working day */
                    $keep = $wo !== null && $wo['status'] === 'Cancelled' && $wo['deleted_at'] === null;
                    $pdo->prepare('UPDATE pm_plan_jobs SET state = ?, wo_id = ?, reason = \'\', reason_code = \'\', version = version + 1 WHERE job_id = ?')
                        ->execute([$keep ? 'ordered' : 'open', $keep ? (int)$wo['wo_id'] : null, $id]);
                    if ($keep) {
                        $pdo->prepare("UPDATE work_orders SET status = 'Scheduled' WHERE wo_id = ?")->execute([(int)$wo['wo_id']]);
                        wcc_audit_log('work_order.reopened', 'work_orders', (string)$wo['wo_id'], ['status' => 'Cancelled'], ['status' => 'Scheduled', 'actor' => $actor], 'Set back in the yearly plan');
                    }
                    if ($day < $today) {
                        $day = wcc_pm_plan_near($cal, $today, $today, date('Y-m-d', (int)strtotime($today . ' +60 day')), $group) ?? $today;
                        if (!wcc_pm_plan_put($pdo, ['wo_id' => $keep ? (int)$wo['wo_id'] : null] + $j, $day)) { throw new RuntimeException('taken:' . $day); }
                    }
                    $by->execute([$actor, $id]);
                    wcc_pm_plan_audit('back', $j, ['state' => 'skipped', 'reason' => $j['reason'] !== '' ? $j['reason'] : $j['reason_code'], 'due_date' => $j['due_date']], ['state' => $keep ? 'ordered' : 'open', 'due_date' => $day], $actor);
                    $j['wo_id'] = $keep ? (int)$wo['wo_id'] : null;
                    $j['due_date'] = $day;
                }
                wcc_pm_plan_sync($pdo, (int)$j['schedule_id']);
                /* an order on another day, or open again, may meet other levels there */
                if ($do !== 'skip' && $j['wo_id'] !== null) {
                    wcc_pm_overlap_order_made($pdo, (int)$j['wo_id']);
                    wcc_pm_overlap_lower_due($pdo, (int)$j['schedule_id'], $day, (int)$j['wo_id']);
                }
                return null;
            });
        } catch (RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'taken:')) {
                $r = __('pm_plan.err.taken', ['date' => wcc_pm_plan_day(substr($e->getMessage(), 6))]);
            } else {
                error_log('[WCC pm_plan] ' . $do . ' job ' . $id . ': ' . $e->getMessage());
                $r = __('pm_levels.err_failed');
            }
        }
        if ($r !== null) {
            $out['failed'][] = ['job' => $id, 'text' => $r];
            continue;
        }
        $out['done']++;
        $out['free'] += $free;
        if ($closed !== null) { wcc_pm_order_closed($pdo, $closed); }   /* the lower jobs it held come back */
    }
    return $out;
}

/** A stored day as people read it, with its weekday. */
function wcc_pm_plan_day(string $day): string
{
    $t = strtotime($day);
    return $day === '' || $t === false ? '—' : wcc_date('D d M Y', $t);
}
