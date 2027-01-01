<?php
/**
 * Making the yearly plan (OP-105): which days every PM schedule gets in a year. The preview and the plan itself are the same
 * calculation (wcc_pm_plan_build); nothing is written until the numbers were seen, and only when they are still true.
 *
 * WHICH JOBS   a level with ticked months in its group's pattern: once in each of them. Every other: the schedule's own interval, from
 *              its next day on. For next year, the days that are left of this year are planned too, as the interval gives them.
 * WHAT STAYS   days with an order, done or skipped days, days a planner moved, days an overlap was decided on. Only open days from
 *              today on are planned anew.
 * WHERE        on working days of the group (weekdays, plant holidays, shut-downs), near the day the interval gives (a sixth of it
 *              to each side, 30 days at most) or anywhere in the ticked month:
 *                even       the day with the least work so far
 *                line       the machines line after line through the month
 *                same_day   everything of a line on one day of the month
 *              Jobs closer than four weeks apart always keep near their own day.
 * LEVELS       the highest first. A lower job goes on the day of a higher one that does it too, and then costs no time of its own.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_plan.php';
require_once __DIR__ . '/pm_engine.php';   /* the run's lock */

const WCC_PM_PLAN_JOBS_MAX = 150000;

/** The years a plan can be made for. @return list<int> */
function wcc_pm_plan_years(string $today): array
{
    $y = (int)substr($today, 0, 4);
    return [$y, $y + 1];
}

function wcc_pm_plan_add(string $day, int $n): string
{
    return date('Y-m-d', (int)strtotime($day . ($n < 0 ? ' ' : ' +') . $n . ' day'));
}

/** Every active schedule on a live machine, with what planning needs. @return array<int, array<string,mixed>> by schedule id */
function wcc_pm_plan_schedules(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT s.schedule_id, s.title, s.equipment_id, s.checklist_id, s.level_id, s.frequency_days, s.next_run_date, COALESCE(s.level_id, c.level_id) AS eff_level,
                                 e.equip_id, e.equip_name, e.equipment_type, e.line_id, e.workshop_id, k.category_id, k.pm_minutes,
                                 COALESCE(w.display_order, 0) AS shop_order, COALESCE(w.name, \'\') AS shop, COALESCE(l.name, \'\') AS line
                            FROM pm_schedules s JOIN equipment e ON e.equip_id = s.equipment_id AND e.deleted_at IS NULL
                            LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id LEFT JOIN equipment_categories k ON k.name_key = SHA2(e.category, 256)
                            LEFT JOIN workshops w ON w.workshop_id = e.workshop_id LEFT JOIN production_lines l ON l.line_id = e.line_id
                           WHERE s.active = 1 ORDER BY s.schedule_id')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $out[(int)$s['schedule_id']] = $s;
    }
    return $out;
}

/** The effort of one job, in minutes. @param array<string,mixed> $m with pm_minutes (its category's) */
function wcc_pm_plan_minutes(array $settings, array $m, int $checklistMinutes): int
{
    $n = $settings['effort'] === 'category' ? (int)($m['pm_minutes'] ?? 0) : $checklistMinutes;
    return $n > 0 ? $n : $settings['minutes'];
}

/**
 * What a plan would be. $opt: missing = only schedules without a day in that year; create = also make the schedules that machines
 * lack for a level they have a standard checklist for; group = one group's id, 0 = the machines in no group, null = all.
 *
 * @param array{missing?:bool, create?:bool, group?:?int} $opt
 * @return array{year:int, from:string, days:array<int|string, list<string>>, before:array<int, list<string>>, adopt:list<array{0:int, 1:string, 2:int}>, hold:list<array{0:int, 1:string}>,
 *               remove:list<int>, create:array<string, array<string,mixed>>, months:array<int, array{new:int, kept:int, removed:int, minutes:int}>, touched:list<int>,
 *               over:int, free:int, no_interval:int, no_schedule:int, early:int, hash:string, too_many?:bool}
 */
function wcc_pm_plan_build(PDO $pdo, int $year, array $opt, string $today): array
{
    $settings = wcc_pm_plan_settings($pdo);
    $groups = wcc_pm_plan_groups($pdo);
    $cal = wcc_pm_plan_calendar($pdo, $settings);
    $levels = wcc_pm_levels($pdo);
    $missing = !empty($opt['missing']);
    $create = !empty($opt['create']);
    $only = $opt['group'] ?? null;
    $from = max($today, $year . '-01-01');
    $to = $year . '-12-31';
    $out = ['year' => $year, 'from' => $from, 'days' => [], 'before' => [], 'adopt' => [], 'hold' => [], 'remove' => [], 'create' => [],
            'months' => array_fill(1, 12, ['new' => 0, 'kept' => 0, 'removed' => 0, 'minutes' => 0]), 'touched' => [],
            'over' => 0, 'free' => 0, 'no_interval' => 0, 'no_schedule' => 0, 'early' => 0, 'hash' => ''];
    $way = static fn(int $g): array => $groups[$g] ?? $settings['rest'];
    $cache = wcc_pm_holds_cache($pdo);

    /* ---- the schedules, their group and effort */
    $all = [];
    $hasLevel = [];
    foreach (wcc_pm_plan_schedules($pdo) as $sid => $s) {
        $hasLevel[(int)$s['equipment_id']][(int)$s['eff_level']] = true;
        $all[$sid] = $s;
    }
    if ($create) {
        $st = $pdo->query("SELECT e.equip_id, e.equip_id AS equipment_id, e.equip_name, e.equipment_type, e.line_id, e.workshop_id, k.category_id, k.pm_minutes, COALESCE(w.display_order, 0) AS shop_order,
                                  COALESCE(w.name, '') AS shop, COALESCE(l.name, '') AS line
                             FROM equipment e LEFT JOIN equipment_categories k ON k.name_key = SHA2(e.category, 256) LEFT JOIN workshops w ON w.workshop_id = e.workshop_id LEFT JOIN production_lines l ON l.line_id = e.line_id
                            WHERE e.deleted_at IS NULL AND e.is_placeholder = 0 ORDER BY shop_order, shop, line, e.equip_name, e.equip_id");
        $titles = $pdo->query('SELECT checklist_id, title FROM pm_checklists')->fetchAll(PDO::FETCH_KEY_PAIR);
        $n = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            foreach ($levels as $lid => $l) {
                $cl = isset($hasLevel[(int)$m['equip_id']][$lid]) ? 0 : wcc_pm_standard_of($cache, $m, $lid);
                if ($cl === 0) { continue; }
                $n[$lid] = ($n[$lid] ?? 0) + 1;
                $out['create']['n' . $m['equip_id'] . '-' . $lid] = ['schedule_id' => 0, 'title' => (string)$titles[$cl], 'checklist_id' => $cl, 'level_id' => null, 'eff_level' => $lid,
                    'frequency_days' => $l['days'], 'nth' => $n[$lid], 'next_run_date' => null] + $m;
            }
        }
        foreach ($out['create'] as &$c) {   /* the first days are staggered over one interval, or a whole plant would fall due at once */
            $span = min((int)$c['frequency_days'], (int)round((strtotime($to) - strtotime($from)) / 86400) + 1);
            $c['next_run_date'] = wcc_pm_plan_add($from, intdiv(($c['nth'] * 2 - 1) * $span, 2 * $n[(int)$c['eff_level']]));
        }
        unset($c);
    }
    foreach ($all + $out['create'] as $key => $s) {
        $g = wcc_pm_plan_group_of($groups, $s['line_id'] !== null ? (int)$s['line_id'] : null, $s['workshop_id'] !== null ? (int)$s['workshop_id'] : null);
        $h = wcc_pm_holds($pdo, $cache, $s, $s['checklist_id'] !== null ? (int)$s['checklist_id'] : null, $s['level_id'] !== null ? (int)$s['level_id'] : null);
        $s = ['group' => $g, 'holds' => $h, 'minutes' => wcc_pm_plan_minutes($settings, $s, $h['minutes']), 'rank' => $levels[(int)$s['eff_level']]['order'] ?? 0, 'fixed' => [], 'open' => [], 'in_year' => 0] + $s;
        if ($only !== null && $g !== $only && (int)$s['schedule_id'] === 0) { unset($out['create'][$key]); continue; }
        $all[$key] = $s;
    }

    /* ---- what is there already */
    $named = [];   /* days an overlap is about, on either side */
    foreach ($pdo->query("SELECT schedule_id, due_date, covering_schedule_id, covering_date, covering_wo_id, covered_wo_id, state FROM pm_overlaps WHERE state IN ('covered', 'ask', 'separate')") as $o) {
        if ($o['covering_wo_id'] === null) { $named[(int)$o['covering_schedule_id']][(string)$o['covering_date']] = 0; }
        if ($o['covering_wo_id'] === null || $o['state'] === 'covered') { $named[(int)$o['schedule_id']][(string)$o['due_date']] = $o['state'] === 'covered' ? (int)$o['covered_wo_id'] : 0; }
    }
    $withJobs = [];
    $orderJob = [];
    foreach ($pdo->query('SELECT job_id, schedule_id, due_date, state, wo_id, by_hand, reason_code FROM pm_plan_jobs ORDER BY schedule_id, due_date') as $j) {
        $sid = (int)$j['schedule_id'];
        if ($j['wo_id'] !== null) { $orderJob[(int)$j['wo_id']] = true; }
        if (!isset($all[$sid])) { continue; }
        $d = (string)$j['due_date'];
        $withJobs[$sid][$d] = true;
        if (substr($d, 0, 4) === (string)$year) { $all[$sid]['in_year']++; }
        if ($j['state'] === 'open' && (int)$j['by_hand'] === 0 && $d >= $from && $d <= $to && !isset($named[$sid][$d])) { $all[$sid]['open'][(int)$j['job_id']] = $d; }
        else { $all[$sid]['fixed'][$d] = $j['state']; }
    }
    $st = $pdo->query("SELECT wo_id, pm_schedule_id, scheduled_date FROM work_orders WHERE pm_schedule_id IS NOT NULL AND status IN ('Scheduled', 'In Progress') AND deleted_at IS NULL AND scheduled_date IS NOT NULL ORDER BY scheduled_date, wo_id");
    $orders = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) { if (!isset($orderJob[(int)$w['wo_id']])) { $orders[(int)$w['pm_schedule_id']][(string)$w['scheduled_date']] ??= (int)$w['wo_id']; } }

    /* ---- the days each schedule should have */
    $wants = [];
    $load = [];
    $used = [];
    foreach ($all as $key => $s) {
        $inScope = ($only === null || $s['group'] === $only) && (!$missing || $s['in_year'] === 0);
        $freq = (int)$s['frequency_days'];
        $w = $way($s['group']);
        $pattern = $w['use_pattern'] && $s['eff_level'] !== null ? ($w['pattern'][(int)$s['eff_level']] ?? []) : [];
        if ($inScope && $freq < 1 && $pattern === []) { $out['no_interval']++; $inScope = false; }
        if ($inScope && (int)$s['schedule_id'] !== 0) {
            $out['touched'][] = $key;
            foreach ($orders[$key] ?? [] as $d => $wo) {
                if (!isset($withJobs[$key][$d])) { $out['adopt'][] = [$key, $d, $wo]; $s['fixed'][$d] = 'ordered'; }
            }
            foreach ($named[$key] ?? [] as $d => $wo) {
                if (isset($withJobs[$key][$d]) || isset($s['fixed'][$d])) { continue; }
                if ($wo > 0 && !isset($orderJob[$wo])) { $out['adopt'][] = [$key, $d, $wo]; } else { $out['hold'][] = [$key, $d]; }
                $s['fixed'][$d] = 'open';
            }
            foreach ($s['open'] as $id => $d) {
                $out['remove'][] = $id;
                $out['months'][(int)substr($d, 5, 2)]['removed']++;
            }
        } elseif (!$inScope) {
            $s['fixed'] += array_fill_keys($s['open'], 'open');
        }
        ksort($s['fixed']);
        $all[$key]['fixed'] = $s['fixed'];
        foreach ($s['fixed'] as $d => $state) {
            $used[$key][$d] = true;
            if ($state === 'skipped' || $d < $from || $d > $to) { continue; }
            $load[$s['group']][$d] = ($load[$s['group']][$d] ?? 0) + $s['minutes'];
            if ($inScope || $s['in_year'] > 0) { $out['months'][(int)substr($d, 5, 2)]['kept']++; $out['months'][(int)substr($d, 5, 2)]['minutes'] += $s['minutes']; }
        }
        if (!$inScope) { continue; }

        /* from its own interval: after the last day before the plan's start, else its next day */
        $anchor = (string)$s['next_run_date'];
        $before = array_filter(array_keys($s['fixed']), static fn(string $d): bool => $d < $from);
        $openBefore = false;
        foreach ($s['fixed'] as $st1) { $openBefore = $openBefore || $st1 === 'open'; }
        if ($before !== [] && $freq > 0) {
            $a = wcc_pm_plan_add((string)max($before), $freq);
            $anchor = $openBefore || $s['open'] !== [] || $anchor === '' ? $a : max($a, $anchor);
        }
        if ($anchor === '') { $anchor = $from; }
        $fixed = array_keys($s['fixed']);
        $near = static function (string $t) use ($fixed, $freq): ?string {
            foreach ($fixed as $f) { if (wcc_pm_days_apart($f, $t) <= intdiv($freq, 2)) { return $f; } }
            return null;
        };
        $t = max($anchor, $today);
        if ($freq > 0) {
            while ($t < $from) {   /* the rest of this year, or those days would be lost */
                $f = $near($t);
                if ($f === null) { $out['before'][$key][] = $t; $out['early']++; $used[$key][$t] = true; }
                $t = wcc_pm_plan_add(max($f ?? $t, $t), $freq);
            }
        }
        $want = static fn(string $ideal, string $lo, string $hi, bool $month): array => ['key' => $key, 'ideal' => $ideal, 'lo' => max($lo, $from), 'hi' => min($hi, $to), 'month' => $month];
        if ($pattern !== []) {
            foreach ($pattern as $m) {
                $first = sprintf('%04d-%02d-01', $year, $m);
                $last = date('Y-m-t', (int)strtotime($first));
                if ($last < $from || array_filter($fixed, static fn(string $d): bool => substr($d, 0, 7) === substr($first, 0, 7)) !== []) { continue; }
                $wants[$s['rank']][] = $want(max($first, $from), $first, $last, true);
            }
            continue;
        }
        $slack = min(30, intdiv($freq, 6));
        for ($t = max($t, $from); $t <= $to; ) {
            $f = $near($t);
            if ($f === null) { $wants[$s['rank']][] = $want($t, wcc_pm_plan_add($t, -$slack), wcc_pm_plan_add($t, $slack), $freq >= 28); }
            $t = wcc_pm_plan_add(max($f ?? $t, $t), $freq);
        }
        if (array_sum(array_map(count(...), $wants)) > WCC_PM_PLAN_JOBS_MAX) { return ['too_many' => true] + $out; }
    }
    sort($out['touched']);

    /* ---- the days a higher job already does a level, per machine */
    $does = [];
    $mark = static function (array $s, string $d) use (&$does): void {
        foreach ($s['holds']['levels'] as $lid) { $does[(int)$s['equipment_id']][$lid][$d] = array_flip(array_map(wcc_pm_task_key(...), $s['holds']['tasks'])); }
    };
    foreach ($all as $s) {
        if ($s['holds']['levels'] === []) { continue; }
        foreach ($s['fixed'] as $d => $state) { if ($d >= $from && ($state === 'open' || $state === 'ordered')) { $mark($s, $d); } }
    }

    /* ---- the working days of each group */
    $work = [];
    $days = static function (int $g) use (&$work, $cal, $from, $to): array {
        if (!isset($work[$g])) {
            $work[$g] = [];
            for ($d = $from; $d <= $to; $d = wcc_pm_plan_add($d, 1)) { if (!wcc_pm_plan_is_free($cal, $d, $g)) { $work[$g][] = $d; } }
        }
        return $work[$g];
    };
    $put = static function (array $w, string $d, int $minutes) use (&$out, &$load, &$used, &$all, $mark): void {
        $s = $all[$w['key']];
        $out['days'][$w['key']][] = $d;
        $used[$w['key']][$d] = true;
        $load[$s['group']][$d] = ($load[$s['group']][$d] ?? 0) + $minutes;
        $m = (int)substr($d, 5, 2);
        $out['months'][$m]['new']++;
        $out['months'][$m]['minutes'] += $minutes;
        if ($s['holds']['levels'] !== []) { $mark($s, $d); }
    };
    /* the least loaded working day between lo and hi, else the nearest working day of the plan */
    $even = static function (array $w) use (&$load, &$used, &$out, $all, $days, $way, $put): void {
        $s = $all[$w['key']];
        $g = $s['group'];
        $cap = $way($g)['day_minutes'];
        $best = null;
        foreach ($days($g) as $d) {
            if (isset($used[$w['key']][$d]) || $d < $w['lo']) { continue; }
            if ($d > $w['hi']) { break; }
            $n = $load[$g][$d] ?? 0;
            $cost = [$cap > 0 && $n + $s['minutes'] > $cap ? 1 : 0, $n, wcc_pm_days_apart($d, $w['ideal']), $d];
            if ($best === null || $cost < $best) { $best = $cost; }
        }
        if ($best === null) {
            if ((int)$s['frequency_days'] > 0 && (int)$s['frequency_days'] < 7) { return; }   /* more often than weekly: nothing on a free day */
            foreach ($days($g) as $d) {
                if (isset($used[$w['key']][$d])) { continue; }
                $cost = [0, 0, wcc_pm_days_apart($d, $w['ideal']), $d];
                if ($best === null || $cost < $best) { $best = $cost; }
            }
        }
        if ($best === null) {
            if (isset($used[$w['key']][$w['ideal']])) { return; }
            $out['free']++;
            $best = [0, 0, 0, $w['ideal']];
        }
        $put($w, $best[3], $s['minutes']);
    };

    krsort($wants);
    foreach ($wants as $rank => $list) {
        /* on the day of a higher job that does this level too */
        $rest = [];
        foreach ($list as $w) {
            $s = $all[$w['key']];
            $at = null;
            foreach ($does[(int)$s['equipment_id']][(int)$s['eff_level']] ?? [] as $d => $tasks) {
                $far = wcc_pm_days_apart($d, $w['ideal']);
                if (isset($used[$w['key']][$d]) || $d < $from || $d > $to || !(($d >= $w['lo'] && $d <= $w['hi']) || $far <= intdiv((int)$s['frequency_days'], 2))) { continue; }
                if ($at === null || $far < $at[0]) { $at = [$far, $d, $tasks]; }
            }
            if ($at === null) { $rest[] = $w; continue; }
            $extra = array_filter($s['holds']['tasks'], static fn(array $t): bool => !isset($at[2][wcc_pm_task_key($t)]));
            $put($w, $at[1], $extra === [] ? 0 : $s['minutes']);
        }
        /* by line, month by month; or each near its own day */
        $months = [];
        foreach ($rest as $w) {
            $s = $all[$w['key']];
            $spread = $way($s['group'])['spread'];
            if ($spread === 'even' || !$w['month']) { $months['even'][] = $w; } else { $months[$s['group'] . '|' . substr((string)$w['ideal'], 0, 7) . '|' . $spread][] = $w; }
        }
        $byLine = static function (array $a, array $b) use ($all): int {
            $k = static fn(array $w): array => [(int)$all[$w['key']]['shop_order'], $all[$w['key']]['shop'], $all[$w['key']]['line'], $all[$w['key']]['equip_name'], $w['ideal'], (string)$w['key']];
            return $k($a) <=> $k($b);
        };
        foreach ($months as $k => $ws) {
            if ($k === 'even') { continue; }
            [$g, $month, $spread] = explode('|', $k);
            $g = (int)$g;
            $d = array_values(array_filter($days($g), static fn(string $x): bool => str_starts_with($x, $month)));
            if ($d === []) { array_push($months['even'], ...$ws); continue; }
            usort($ws, $byLine);
            $cap = $way($g)['day_minutes'];
            /* fill the days one after the other: to the limit, or each with its share */
            $fill = static function (array $ws, int $at, int $share) use ($all, $d, $g, $put, $even, &$load, &$used): void {
                foreach ($ws as $w) {
                    $min = $all[$w['key']]['minutes'];
                    while ($at < count($d) - 1 && ($load[$g][$d[$at]] ?? 0) + $min > $share && ($load[$g][$d[$at]] ?? 0) > 0) { $at++; }
                    if (isset($used[$w['key']][$d[$at]])) { $even($w); } else { $put($w, $d[$at], $min); }
                }
            };
            $total = array_sum(array_map(static fn(array $w): int => $all[$w['key']]['minutes'], $ws));
            if ($spread === 'line') {
                if ($cap > 0) { $fill($ws, 0, $cap); continue; }
                $share = max(1, $total / count($d));
                $sum = 0;
                foreach ($ws as $w) {
                    $min = $all[$w['key']]['minutes'];
                    $at = min(count($d) - 1, (int)floor(($sum + $min / 2) / $share));
                    $sum += $min;
                    if (isset($used[$w['key']][$d[$at]])) { $even($w); } else { $put($w, $d[$at], $min); }
                }
                continue;
            }
            $lines = [];
            foreach ($ws as $w) { $lines[(int)$all[$w['key']]['workshop_id'] . '|' . (int)$all[$w['key']]['line_id']][] = $w; }
            $size = array_map(static fn(array $l): int => array_sum(array_map(static fn(array $w): int => $all[$w['key']]['minutes'], $l)), $lines);
            uksort($lines, static fn(string $a, string $b): int => [$size[$b], $a] <=> [$size[$a], $b]);
            foreach ($lines as $l => $lw) {
                $best = null;
                foreach ($d as $i => $x) {
                    $n = $load[$g][$x] ?? 0;
                    $cost = [$cap > 0 && $n + $size[$l] > $cap ? 1 : 0, $n, $i];
                    if ($best === null || $cost < $best) { $best = $cost; }
                }
                $fill($lw, $best[2], $cap > 0 ? $cap : PHP_INT_MAX);
            }
        }
        $even2 = $months['even'] ?? [];
        /* the ones with the least choice first */
        usort($even2, static fn(array $a, array $b): int => [strtotime((string)$a['hi']) - strtotime((string)$a['lo']), $a['ideal'], -$all[$a['key']]['minutes'], (string)$a['key']] <=> [strtotime((string)$b['hi']) - strtotime((string)$b['lo']), $b['ideal'], -$all[$b['key']]['minutes'], (string)$b['key']]);
        foreach ($even2 as $w) { $even($w); }
    }
    foreach ($load as $g => $l) {
        $cap = $way($g)['day_minutes'];
        if ($cap > 0) { $out['over'] += count(array_filter($l, static fn(int $n): bool => $n > $cap)); }
    }
    foreach ($out['create'] as $key => $c) { if (empty($out['days'][$key])) { unset($out['create'][$key]); } }
    $st = $pdo->query('SELECT COUNT(*) FROM equipment e WHERE e.deleted_at IS NULL AND e.is_placeholder = 0 AND NOT EXISTS (SELECT 1 FROM pm_schedules s WHERE s.equipment_id = e.equip_id AND s.active = 1)');
    $out['no_schedule'] = (int)$st->fetchColumn();
    foreach ($out['days'] as &$d) { sort($d); }
    unset($d);
    ksort($out['days'], SORT_STRING);
    ksort($out['before']);
    $out['hash'] = hash('sha256', (string)json_encode([$year, $out['days'], $out['before'], $out['adopt'], $out['hold'], $out['remove'], array_keys($out['create'])]));
    return $out;
}

/**
 * Make the plan that was previewed. Refused when something changed since ($hash), or while the PM run is busy.
 * @param array{missing?:bool, create?:bool, group?:?int} $opt
 * @return array{ok:bool, message:string, new:int, removed:int, created:int}
 */
function wcc_pm_plan_make(PDO $pdo, int $year, array $opt, string $hash, int $actor): array
{
    require_once __DIR__ . '/pm_setup.php';
    $no = static fn(string $m): array => ['ok' => false, 'message' => $m, 'new' => 0, 'removed' => 0, 'created' => 0];
    if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('" . WCC_PM_RUN_LOCK . "_', DATABASE()), 10)")->fetchColumn() !== 1) { return $no(__('pm_plan.err.busy')); }
    try {
        return wcc_pm_tx($pdo, static function () use ($pdo, $year, $opt, $hash, $actor, $no): array {
            $pdo->query('SELECT schedule_id FROM pm_schedules WHERE active = 1 ORDER BY schedule_id FOR UPDATE')->fetchAll();
            $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
            $b = wcc_pm_plan_build($pdo, $year, $opt, $today);
            if ($b['hash'] === '' || !hash_equals($b['hash'], $hash)) { return $no(__('pm_plan.err.preview_old')); }
            foreach (array_chunk($b['remove'], 500) as $ids) { $pdo->exec('DELETE FROM pm_plan_jobs WHERE job_id IN (' . implode(',', $ids) . ')'); }
            $id = [];
            foreach ($b['create'] as $key => $c) {
                $id[$key] = wcc_pm_schedule_insert($pdo, ['title' => mb_substr((string)$c['title'], 0, 255, 'UTF-8'), 'desc' => '', 'equipment_id' => (int)$c['equip_id'], 'parts_json' => '[]', 'checklist_id' => (int)$c['checklist_id'],
                    'days' => (int)$c['frequency_days'], 'level_id' => null, 'cycles' => null, 'next_cycles' => null, 'wo_level' => (int)$c['eff_level'], 'first' => $b['days'][$key][0]])['schedule_id'];
                wcc_audit_log('pm_schedule.create', 'pm_schedules', (string)$id[$key], null, ['title' => $c['title'], 'equipment_id' => (int)$c['equip_id'], 'frequency_days' => (int)$c['frequency_days'],
                    'checklist_id' => (int)$c['checklist_id'], 'actor' => $actor], 'Yearly plan');
            }
            $rows = [];
            foreach ([$b['before'], $b['days']] as $set) {
                foreach ($set as $key => $days) { foreach ($days as $d) { $rows[] = [$id[$key] ?? (int)$key, $d, 'open', null]; } }
            }
            $new = count($rows);
            foreach ($b['hold'] as [$sid, $d]) { $rows[] = [$sid, $d, 'open', null]; }
            foreach ($b['adopt'] as [$sid, $d, $wo]) { $rows[] = [$sid, $d, 'ordered', $wo]; }
            foreach (array_chunk($rows, 500) as $part) {
                $pdo->prepare('INSERT INTO pm_plan_jobs (schedule_id, due_date, plan_date, state, wo_id, changed_by, changed_at) VALUES ' . implode(', ', array_fill(0, count($part), '(?, ?, ?, ?, ?, ?, NOW())')))
                    ->execute(array_merge(...array_map(static fn(array $r): array => [$r[0], $r[1], $r[1], $r[2], $r[3], $actor], $part)));
            }
            /* the engine's day: the earliest open one */
            $pdo->exec("UPDATE pm_schedules s JOIN (SELECT schedule_id, MIN(due_date) AS d FROM pm_plan_jobs WHERE state = 'open' GROUP BY schedule_id) j ON j.schedule_id = s.schedule_id
                           SET s.next_run_date = j.d WHERE NOT (s.next_run_date <=> j.d)");
            foreach ($b['touched'] as $sid) {
                if (empty($b['days'][$sid]) && empty($b['before'][$sid])) { wcc_pm_plan_sync($pdo, $sid); }
            }
            $r = ['new' => $new, 'removed' => count($b['remove']), 'created' => count($b['create'])];
            wcc_audit_log('pm_plan.make', 'pm_plan', (string)$year, null, $r + ['options' => $opt, 'schedules' => count($b['touched']), 'actor' => $actor], 'Yearly plan');
            return ['ok' => true, 'message' => ''] + $r;
        });
    } finally {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT('" . WCC_PM_RUN_LOCK . "_', DATABASE()))");
    }
}
