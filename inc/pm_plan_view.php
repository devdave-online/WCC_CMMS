<?php
/**
 * What the yearly plan shows (OP-105): the page in both views, the Excel file, the print view and the calendar's month all read
 * the same list (wcc_pm_plan_items), put together from the work orders, the planned days without one, and the days a schedule
 * without a plan will have from its own interval. Reads only.
 *
 * An item: kind (order | job | next), state, date, machine, schedule, level, title, minutes, wo, job, version, note, may (the
 * planner's buttons it can have), from (where the plan first put it), reason.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_plan.php';
require_once __DIR__ . '/pm_plan_make.php';
require_once __DIR__ . '/pm_line_days.php';
require_once __DIR__ . '/workorders.php';   /* wcc_wo_can_open() */

/** The states in the order they are listed, each with its sign: it must read without colour. */
const WCC_PM_PLAN_STATES = ['planned' => '○', 'ordered' => '◐', 'late' => '!', 'done' => '✓', 'missed' => '⚑', 'covered' => '↗', 'skipped' => '–'];

function wcc_pm_plan_state_name(string $state): string
{
    return match ($state) {
        'planned' => __('pm_plan.state.planned'), 'ordered' => __('pm_plan.state.ordered'), 'late' => __('pm_plan.state.late'), 'done' => __('pm_plan.state.done'),
        'missed' => __('pm_plan.state.missed'), 'covered' => __('pm_plan.state.covered'), default => __('pm_plan.state.skipped'),
    };
}

/** A level's short name for a small box: its first word. */
function wcc_pm_plan_tag(string $level): string
{
    return mb_substr((string)strtok(trim($level), " \t"), 0, 6, 'UTF-8');
}

/**
 * Every maintenance job between two days, for all machines.
 * @return list<array<string,mixed>>
 */
function wcc_pm_plan_items(PDO $pdo, string $from, string $to): array
{
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $settings = wcc_pm_plan_settings($pdo);
    $groups = wcc_pm_plan_groups($pdo);
    $schedules = wcc_pm_plan_schedules($pdo);
    $cache = wcc_pm_holds_cache($pdo);
    $minutes = [];
    foreach ($schedules as $sid => $s) {
        $minutes[$sid] = wcc_pm_plan_minutes($settings, $s, $settings['effort'] === 'checklist'
            ? wcc_pm_holds($pdo, $cache, $s, $s['checklist_id'] !== null ? (int)$s['checklist_id'] : null, $s['level_id'] !== null ? (int)$s['level_id'] : null)['minutes'] : 0);
    }

    /* jobs that meet a higher one: rows, and what will come */
    $meet = [];
    $st = $pdo->prepare("SELECT * FROM pm_overlaps WHERE state IN ('covered', 'ask', 'done') AND due_date BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) { $meet[(int)$o['schedule_id']][(string)$o['due_date']] = $o; }
    if ($to >= $today) {
        foreach (wcc_pm_overlap_foreseen($pdo, max($from, $today), $to) as $o) { $meet[(int)$o['schedule_id']][(string)$o['due_date']] ??= $o; }
    }

    $jobs = [];
    $byOrder = [];
    $last = [];
    $planned = [];
    foreach ($pdo->query('SELECT schedule_id, MAX(due_date) AS d, SUM(state = \'open\') AS n FROM pm_plan_jobs GROUP BY schedule_id') as $r) {
        $last[(int)$r['schedule_id']] = (string)$r['d'];
        if ((int)$r['n'] > 0) { $planned[(int)$r['schedule_id']] = true; }
    }
    $st = $pdo->prepare('SELECT j.*, s.title, s.equipment_id, COALESCE(s.level_id, c.level_id) AS eff_level FROM pm_plan_jobs j JOIN pm_schedules s ON s.schedule_id = j.schedule_id
                           LEFT JOIN pm_checklists c ON c.checklist_id = s.checklist_id WHERE j.due_date BETWEEN ? AND ? ORDER BY j.due_date');
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        if ($j['wo_id'] !== null) { $byOrder[(int)$j['wo_id']] = $j; }
        $jobs[] = $j;
    }

    $items = [];
    $shown = [];
    $st = $pdo->prepare("SELECT w.wo_id, w.title, w.status, w.scheduled_date, w.started_at, w.equipment_id, w.pm_schedule_id, w.level_id, w.covered_by_wo_id,
                                IF(w.pm_schedule_id IS NULL, w.checklist_data, NULL) AS tasks
                           FROM work_orders w WHERE w.scheduled_date BETWEEN ? AND ? AND w.deleted_at IS NULL ORDER BY w.scheduled_date, w.wo_id");
    $st->execute([$from, $to]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $date = substr((string)$w['scheduled_date'], 0, 10);
        $j = $byOrder[(int)$w['wo_id']] ?? null;
        $sid = (int)$w['pm_schedule_id'];
        $state = match (true) {
            $w['covered_by_wo_id'] !== null => 'covered', $w['status'] === 'Completed' => 'done', $w['status'] === 'Missed' => 'missed', $w['status'] === 'Cancelled' => 'skipped',
            default => $date < $today ? 'late' : 'ordered',
        };
        $idle = $w['status'] === 'Scheduled' && $w['started_at'] === null;
        $items[] = ['kind' => 'order', 'state' => $state, 'date' => $date, 'machine' => (int)$w['equipment_id'], 'schedule' => $sid, 'level' => (int)$w['level_id'], 'title' => (string)$w['title'],
                    'minutes' => $minutes[$sid] ?? wcc_pm_plan_minutes($settings, [], wcc_wo_expected_mins(wcc_wo_tasks($w['tasks']))), 'wo' => (int)$w['wo_id'], 'job' => (int)($j['job_id'] ?? 0), 'version' => (int)($j['version'] ?? 0),
                    'meets' => $meet[$sid][$date] ?? null, 'from' => (string)($j['plan_date'] ?? $date), 'reason' => (string)($j['reason'] ?? ''), 'code' => $state === 'skipped' && $j === null ? 'cancelled' : '',
                    'may' => $j === null ? '' : ($idle ? 'edit' : ($j['state'] === 'skipped' ? 'back' : ''))];
        $shown[$sid][$date] = true;
    }
    foreach ($jobs as $j) {
        $sid = (int)$j['schedule_id'];
        $date = (string)$j['due_date'];
        if ($j['state'] === 'ordered' || ($j['wo_id'] !== null && isset($shown[$sid][$date])) || ($j['state'] === 'open' && !isset($schedules[$sid]))) { continue; }
        $o = $meet[$sid][$date] ?? null;
        $held = $o !== null && ($o['state'] === 'covered' || ($o['will'] ?? '') === 'covered');
        $state = match ((string)$j['state']) { 'done' => 'covered', 'skipped' => 'skipped', default => $held ? 'covered' : ($date < $today ? 'late' : 'planned') };
        $items[] = ['kind' => 'job', 'state' => $state, 'date' => $date, 'machine' => (int)$j['equipment_id'], 'schedule' => $sid, 'level' => (int)$j['eff_level'], 'title' => (string)$j['title'], 'minutes' => $minutes[$sid] ?? 0,
                    'wo' => 0, 'job' => (int)$j['job_id'], 'version' => (int)$j['version'], 'meets' => $o, 'from' => (string)$j['plan_date'], 'reason' => (string)$j['reason'], 'code' => (string)$j['reason_code'],
                    'may' => $j['state'] === 'skipped' ? 'back' : ($j['state'] === 'open' && ($o === null || $o['state'] !== 'covered') ? 'edit' : '')];
    }
    /* without planned days: from the next one on, by its interval; after the plan's last year: from its last day on */
    $open = $pdo->query("SELECT pm_schedule_id, MAX(scheduled_date) FROM work_orders WHERE pm_schedule_id IS NOT NULL AND status IN ('Scheduled', 'In Progress') AND deleted_at IS NULL GROUP BY pm_schedule_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $byInterval = ['use_pattern' => false, 'pattern' => []];
    foreach ($schedules as $sid => $s) {
        $freq = (int)$s['frequency_days'];
        $level = $s['eff_level'] !== null ? (int)$s['eff_level'] : null;
        $way = $byInterval;
        if (isset($last[$sid])) { $way = $groups[wcc_pm_plan_group_of($groups, $s['line_id'] !== null ? (int)$s['line_id'] : null, $s['workshop_id'] !== null ? (int)$s['workshop_id'] : null)] ?? $settings['rest']; }
        if (isset($planned[$sid])) {
            $d = substr((string)$last[$sid], 0, 4) < substr($to, 0, 4) ? wcc_pm_plan_step($way, $level, $freq, $last[$sid]) : null;
        } elseif ($s['next_run_date'] === null) {
            continue;
        } else {   /* its first order is made with it, for its next day */
            $d = (string)$s['next_run_date'];
            if (isset($open[$sid]) && (string)$open[$sid] >= $d) { $d = wcc_pm_plan_step($way, $level, $freq, $d); }
            $d = $d !== null ? max($d, $today) : null;
        }
        for ($i = 0; $d !== null && $d <= $to && $i < 1000; $i++) {
            if ($d >= $from && !isset($shown[$sid][$d])) {
                $o = $meet[$sid][$d] ?? null;
                $items[] = ['kind' => 'next', 'state' => $o !== null && ($o['state'] === 'covered' || ($o['will'] ?? '') === 'covered') ? 'covered' : 'planned', 'date' => $d, 'machine' => (int)$s['equipment_id'], 'schedule' => $sid,
                            'level' => (int)$s['eff_level'], 'title' => (string)$s['title'], 'minutes' => $minutes[$sid], 'wo' => 0, 'job' => 0, 'version' => 0, 'meets' => $o, 'from' => $d, 'reason' => '', 'code' => '', 'may' => ''];
            }
            $d = wcc_pm_plan_step($way, $level, $freq, $d);
        }
    }
    usort($items, static fn(array $a, array $b): int => [$a['date'], $a['machine'], $a['wo'], $a['job']] <=> [$b['date'], $b['machine'], $b['wo'], $b['job']]);
    return $items;
}

/** What else there is to say about an item, as sentences. @return list<string> */
function wcc_pm_plan_notes(array $i): array
{
    $n = [];
    if ($i['kind'] === 'next') { $n[] = __('pm_plan.note.interval'); }
    if ($i['from'] !== $i['date']) { $n[] = __('pm_plan.note.moved', ['date' => wcc_pm_plan_day($i['from'])]); }
    if ($i['meets'] !== null) { $n[] = wcc_pm_overlap_text($i['meets']); }
    if ($i['reason'] !== '') { $n[] = __('pm_plan.note.reason', ['reason' => $i['reason']]); }
    $n[] = match ($i['code']) { 'overtaken' => __('pm_plan.note.overtaken'), 'gone' => __('pm_plan.note.gone'), 'cancelled' => __('pm_plan.note.cancelled'), default => '' };
    return array_values(array_filter($n, static fn(string $s): bool => $s !== ''));
}

/** @return array{group:string, shop:int, line:int, category:string, level:int, state:string, q:string} from the address */
function wcc_pm_plan_filter(array $get): array
{
    $s = static fn(string $k): string => is_string($get[$k] ?? null) ? trim(mb_substr((string)$get[$k], 0, 100, 'UTF-8')) : '';
    $n = static fn(string $k): int => ctype_digit($s($k)) && strlen($s($k)) < 10 ? (int)$s($k) : 0;
    $state = $s('state');
    return ['group' => $s('group') !== '' && ctype_digit($s('group')) ? (string)(int)$s('group') : '', 'shop' => $n('shop'), 'line' => $n('line'), 'category' => $s('category'), 'level' => $n('level'),
            'state' => isset(WCC_PM_PLAN_STATES[$state]) || $state === 'none' ? $state : '', 'q' => $s('q')];
}

/**
 * The machines of the plan in their order (group, workshop, line, name), each with its jobs by month, and the totals of all of them.
 * A machine without a job is left out, unless that is what is asked for (state = none).
 * Covered and skipped jobs are shown but not counted: nobody has to work on them.
 *
 * @return array{rows:list<array<string,mixed>>, months:array<int, array{n:int, minutes:int}>, weeks:array<string, array{n:int, minutes:int, from:string}>, states:array<string,int>, groups:array<int,string>}
 */
function wcc_pm_plan_year(PDO $pdo, int $year, array $f): array
{
    $groups = wcc_pm_plan_groups($pdo);
    $names = array_map(static fn(array $g): string => $g['name'], $groups) + [0 => $groups === [] ? __('pm_plan.all_machines') : __('pm_plan.other_machines')];
    $place = array_flip(array_keys($groups));
    $by = [];
    foreach (wcc_pm_plan_items($pdo, "$year-01-01", "$year-12-31") as $i) { $by[$i['machine']][] = $i; }
    $machines = $pdo->query('SELECT e.equip_id, e.equip_name, e.asset_uuid, e.category, e.line_id, e.workshop_id, e.deleted_at, e.is_placeholder, w.name AS shop, l.name AS line, COALESCE(w.display_order, 0) AS shop_order
                               FROM equipment e LEFT JOIN workshops w ON w.workshop_id = e.workshop_id LEFT JOIN production_lines l ON l.line_id = e.line_id')->fetchAll(PDO::FETCH_ASSOC);
    if (isset($by[0])) { $machines[] = ['equip_id' => 0, 'equip_name' => __('pm_plan.no_machine'), 'asset_uuid' => '', 'category' => '', 'line_id' => null, 'workshop_id' => null, 'deleted_at' => null, 'is_placeholder' => 0, 'shop' => null, 'line' => null, 'shop_order' => 0]; }
    $out = ['rows' => [], 'months' => array_fill(1, 12, ['n' => 0, 'minutes' => 0]), 'weeks' => [], 'states' => array_fill_keys(array_keys(WCC_PM_PLAN_STATES), 0), 'groups' => $names];
    for ($d = (int)strtotime("$year-01-01 12:00"); (int)date('Y', $d) === $year; $d = (int)strtotime('+1 day', $d)) {
        $out['weeks'][date('o-W', $d)] ??= ['n' => 0, 'minutes' => 0, 'from' => date('Y-m-d', $d)];
    }
    $q = mb_strtolower((string)$f['q'], 'UTF-8');
    foreach ($machines as $m) {
        $id = (int)$m['equip_id'];
        $g = wcc_pm_plan_group_of($groups, $m['line_id'] !== null ? (int)$m['line_id'] : null, $m['workshop_id'] !== null ? (int)$m['workshop_id'] : null);
        if (($f['group'] !== '' && $g !== (int)$f['group']) || ($f['shop'] > 0 && (int)$m['workshop_id'] !== $f['shop']) || ($f['line'] > 0 && (int)$m['line_id'] !== $f['line'])
            || ($f['category'] !== '' && (string)$m['category'] !== $f['category'])) { continue; }
        $items = $by[$id] ?? [];
        if ($f['level'] > 0) { $items = array_filter($items, static fn(array $i): bool => $i['level'] === $f['level']); }
        if ($f['state'] === 'none') {
            if ($items !== [] || $m['deleted_at'] !== null || (int)$m['is_placeholder'] === 1) { continue; }
        } elseif ($f['state'] !== '') {
            $items = array_filter($items, static fn(array $i): bool => $i['state'] === $f['state']);
        }
        if ($q !== '' && !str_contains(mb_strtolower($m['equip_name'] . ' ' . $m['asset_uuid'], 'UTF-8'), $q)) {
            $items = array_filter($items, static fn(array $i): bool => str_contains(mb_strtolower((string)$i['title'], 'UTF-8'), $q));
            if ($items === []) { continue; }
        }
        if ($items === [] && $f['state'] !== 'none') { continue; }
        $months = [];
        foreach ($items as $i) {
            $mo = (int)substr((string)$i['date'], 5, 2);
            $months[$mo][] = $i;
            $out['states'][$i['state']]++;
            if ($i['state'] === 'covered' || $i['state'] === 'skipped') { continue; }
            $out['months'][$mo]['n']++;
            $out['months'][$mo]['minutes'] += $i['minutes'];
            $w = date('o-W', (int)strtotime($i['date'] . ' 12:00'));
            $out['weeks'][$w]['n']++;
            $out['weeks'][$w]['minutes'] += $i['minutes'];
        }
        $out['rows'][] = ['id' => $id, 'name' => (string)$m['equip_name'], 'category' => (string)$m['category'], 'group' => $g, 'shop' => (string)$m['shop'], 'line' => (string)$m['line'], 'months' => $months,
                          'sort' => [$g === 0 ? PHP_INT_MAX : $place[$g], (int)$m['shop_order'], (string)$m['shop'], (string)$m['line'], (string)$m['equip_name'], $id]];
    }
    usort($out['rows'], static fn(array $a, array $b): int => $a['sort'] <=> $b['sort']);
    return $out;
}

/** Minutes as hours with one decimal, for people. */
function wcc_pm_plan_hours(int $minutes): string
{
    return number_format($minutes / 60, $minutes >= 6000 ? 0 : 1, '.', "\u{202F}");
}

/**
 * The plan as a table for Excel: one row per machine and job, a column per month, with the filters of the page; totals below.
 * @return list<list<string|int|float|null>>
 */
function wcc_pm_plan_sheet(array $y, array $levels): array
{
    $months = array_map(static fn(int $m): string => wcc_date('M', mktime(12, 0, 0, $m, 1, 2026)), range(1, 12));
    $rows = [[__('pm_plan.group'), __('pm_plan.workshop'), __('pm_plan.line'), __('pm_plan.machine'), __('pm_plan.category'), __('pm_plan.level'), __('pm_plan.job'), ...$months, __('pm_plan.jobs'), __('pm_plan.hours')]];
    foreach ($y['rows'] as $r) {
        $jobs = [];
        foreach ($r['months'] as $m => $items) {
            foreach ($items as $i) {
                $k = $i['schedule'] > 0 ? 's' . $i['schedule'] : 'w' . $i['wo'];
                $jobs[$k] ??= ['level' => $levels[$i['level']]['name'] ?? '', 'title' => $i['title'], 'cells' => [], 'n' => 0, 'minutes' => 0];
                $jobs[$k]['cells'][$m][] = (int)substr((string)$i['date'], 8, 2) . ' ' . wcc_pm_plan_state_name($i['state']);
                if ($i['state'] !== 'covered' && $i['state'] !== 'skipped') { $jobs[$k]['n']++; $jobs[$k]['minutes'] += $i['minutes']; }
            }
        }
        $head = [$y['groups'][$r['group']], $r['shop'], $r['line'], $r['name'], $r['category']];
        if ($jobs === []) { $rows[] = $head; }
        foreach ($jobs as $j) {
            $rows[] = [...$head, $j['level'], $j['title'], ...array_map(static fn(int $m): string => implode(', ', $j['cells'][$m] ?? []), range(1, 12)), $j['n'], round($j['minutes'] / 60, 2)];
        }
    }
    $pad = array_fill(0, 6, '');
    $rows[] = [];
    $rows[] = [...$pad, __('pm_plan.jobs'), ...array_column($y['months'], 'n'), array_sum(array_column($y['months'], 'n'))];
    $rows[] = [...$pad, __('pm_plan.hours'), ...array_map(static fn(array $m): float => round($m['minutes'] / 60, 2), array_values($y['months'])), '', round(array_sum(array_column($y['months'], 'minutes')) / 60, 2)];
    return $rows;
}

/** What the details window says about a job. @param array<int, array<string,mixed>> $levels @return array<string,mixed> */
function wcc_pm_plan_chip_data(array $i, array $levels, string $machine): array
{
    return ['machine' => $machine, 'm' => $i['machine'], 'title' => $i['title'], 'level' => (string)($levels[$i['level']]['name'] ?? ''), 'day' => wcc_pm_plan_day($i['date']), 'date' => $i['date'], 'state' => wcc_pm_plan_state_name($i['state']),
            'sign' => WCC_PM_PLAN_STATES[$i['state']], 'time' => __('pm_plan.n_minutes', ['n' => $i['minutes']]), 'wo' => wcc_wo_can_open() ? $i['wo'] : 0, 'job' => $i['job'], 'v' => $i['version'], 'may' => $i['may'], 'notes' => wcc_pm_plan_notes($i)];
}

/** One job as a button that opens the details window. @param array<int, array<string,mixed>> $levels */
function wcc_pm_plan_chip(array $i, array $levels, string $machine, bool $dayFirst = false): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $level = (string)($levels[$i['level']]['name'] ?? '');
    $state = wcc_pm_plan_state_name($i['state']);
    $day = wcc_pm_plan_day($i['date']);
    $data = wcc_pm_plan_chip_data($i, $levels, $machine);
    $ask = $i['meets'] !== null && ($i['meets']['state'] === 'ask' || ($i['meets']['will'] ?? '') === 'ask');
    return '<button type="button" class="pmp-chip is-' . $e($i['state']) . ($ask ? ' is-ask' : '') . '" data-j="' . $e((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '" title="' . $e($i['title'] . ', ' . $day . ', ' . $state) . '">'
        . '<span aria-hidden="true">' . WCC_PM_PLAN_STATES[$i['state']] . '</span> <span class="pmp-tag" dir="auto">' . $e($dayFirst ? $machine : ($level !== '' ? wcc_pm_plan_tag($level) : '')) . '</span>'
        . ($dayFirst ? '' : ' <span>' . (int)substr((string)$i['date'], 8, 2) . '</span>') . '<span class="visually-hidden">, ' . $e($day . ', ' . $state) . '</span></button>';
}

/** The window with one job, or a selection: what it is, and for a planner the buttons. js/pm-plan.js fills it. $lines: wcc_line_days_ahead_json(), for the days its line has no production (OP-57). */
function wcc_pm_plan_dialog(bool $edit, string $today, string $lines = ''): string
{
    $year = (int)substr($today, 0, 4);
    $months = '';
    for ($k = 0; $k < 24; $k++) {
        $t = (int)mktime(12, 0, 0, (int)substr($today, 5, 2) + $k, 1, $year);
        $months .= '<option value="' . date('Y-m', $t) . '">' . htmlspecialchars(wcc_date('F Y', $t), ENT_QUOTES, 'UTF-8') . '</option>';
    }
    $h = '<div class="wcc-modal" id="pmPlanJob" role="dialog" aria-modal="true" aria-labelledby="pmPlanJobTitle"><div class="wcc-modal-content wcc-modal-sm">'
        . '<div class="wcc-modal-header"><h3 id="pmPlanJobTitle" dir="auto"></h3><button type="button" class="wcc-close-btn" data-close aria-label="' . __e('common.close') . '">✕</button></div>'
        . '<div id="pmPlanJobInfo" class="pmp-info"></div>' . ($lines !== '' ? '<script type="application/json" id="pmPlanLines" nonce="' . WCC_CN . '">' . $lines . '</script>' : '');
    if ($edit) {
        $h .= '<p id="pmPlanErr" class="pmp-err" role="alert" hidden></p><div id="pmPlanEdit" class="pmp-edit" hidden><div id="pmPlanFree" class="pml-next" hidden></div>'
            . '<div class="pmp-line"><label>' . __e('pm_plan.new_date') . '<input type="date" id="pmPlanDate" min="' . $today . '"></label><button type="button" class="pill-btn pill-success" data-do="move" data-from="pmPlanDate">' . __e('pm_plan.move') . '</button></div>'
            . '<div class="pmp-line"><label>' . __e('pm_plan.new_month') . '<select id="pmPlanMonth">' . $months . '</select></label><button type="button" class="pill-btn pill-success" data-do="move" data-from="pmPlanMonth">' . __e('pm_plan.move') . '</button></div>'
            . '<div class="pmp-line"><label>' . __e('pm_plan.skip_reason') . '<input type="text" id="pmPlanReason" maxlength="' . WCC_PM_PLAN_REASON_MAX . '"></label><button type="button" class="pill-btn" data-do="skip">' . __e('pm_plan.skip') . '</button></div></div>'
            . '<div id="pmPlanBack" class="pmp-edit" hidden><button type="button" class="pill-btn pill-success" data-do="back">' . __e('pm_plan.back') . '</button></div>';
    }
    return $h . '<div class="wcc-modal-footer"><a class="pill-btn" id="pmPlanOrder" hidden>' . __e('pm_plan.open_order') . '</a><button type="button" class="pill-btn" data-close>' . __e('common.close') . '</button></div></div></div>';
}
