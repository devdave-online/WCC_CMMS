<?php
/**
 * Which production lines run on a day, for whoever plans maintenance (OP-57): the PM calendar's days and the window of a planned job.
 * Reads Production Performance (PPR) and changes nothing.
 *
 * A line RUNS on a day when it runs on one of the active shifts, by the rule of the production schedule
 * (ppr_sched_window_plan_actuals): it is switched on, has a plan, or has closed output there. _audit/verify_pm_line_days.php
 * compares the two. It has NO PRODUCTION when that is known and it does not run. Known is
 *   - every day of a week (Monday to Sunday) somebody planned production for, and
 *   - today and a past day on which at least one line ran.
 * Any other day is not known and nothing is said about it: a missing plan must never look like free time.
 *
 * Only names and shifts are shown, no quantities, so whoever sees the calendar sees this too.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pm_plan.php';

/** How many days ahead the window of a job looks. */
const WCC_LINE_DAYS_AHEAD = 56;

/**
 * @return array{lines:array<string, array{name:string, plant:int}>, run:array<string, array<string, list<string>>>, known:array<string, true>}
 *         lines by their PPR id (plant: the linked CMMS line, 0 without one); run: day => line => the shifts' names
 */
function wcc_line_days(PDO $pdo, string $from, string $to): array
{
    $out = ['lines' => [], 'run' => [], 'known' => []];
    foreach ($pdo->query('SELECT id, name, cmms_line_id FROM ppr_lines WHERE active = 1 ORDER BY sort_order, name') as $l) {
        $out['lines'][(string)$l['id']] = ['name' => (string)$l['name'], 'plant' => ctype_digit((string)$l['cmms_line_id']) ? (int)$l['cmms_line_id'] : 0];
    }
    if ($out['lines'] === []) { return $out; }
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $monday = date('Y-m-d', (int)strtotime($from . ' -' . ((int)date('N', (int)strtotime($from)) - 1) . ' day'));
    $sunday = date('Y-m-d', (int)strtotime($to . ' +' . (7 - (int)date('N', (int)strtotime($to))) . ' day'));

    $st = $pdo->prepare("SELECT x.business_date, x.line_id, s.name, MAX(x.planned) AS planned
                           FROM (SELECT business_date, shift_id, line_id, COALESCE(source, 'planner') <> 'retro' AS planned FROM ppr_schedule_rows WHERE business_date BETWEEN ? AND ?
                                 UNION ALL SELECT business_date, shift_id, line_id, 0 FROM ppr_shift_line_state WHERE enabled = 1 AND business_date BETWEEN ? AND ?
                                 UNION ALL SELECT business_date, shift_id, line_id, 0 FROM ppr_production_logs WHERE voided = 0 AND status = 'closed' AND business_date BETWEEN ? AND ?) x
                           JOIN ppr_shifts s ON s.id = x.shift_id AND s.active = 1
                          GROUP BY x.business_date, x.line_id, x.shift_id, s.name, s.start_time ORDER BY x.business_date, s.start_time, s.name");
    $st->execute([$monday, $sunday, $monday, $sunday, $monday, $sunday]);
    $weeks = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $day = (string)$r['business_date'];
        $line = (string)$r['line_id'];
        if (!isset($out['lines'][$line])) { continue; }
        if ((int)$r['planned'] === 1) { $weeks[date('o-W', (int)strtotime($day))] = true; }
        if ($day >= $from && $day <= $to) { $out['run'][$day][$line][] = (string)$r['name']; }
    }
    for ($d = $from; $d <= $to; $d = date('Y-m-d', (int)strtotime($d . ' +1 day'))) {
        if (isset($weeks[date('o-W', (int)strtotime($d))]) || ($d <= $today && isset($out['run'][$d]))) { $out['known'][$d] = true; }
    }
    return $out;
}

/** The days of a month for the calendar's script: line names once, then their places in that list. */
function wcc_line_days_json(array $ld): string
{
    $at = array_flip(array_keys($ld['lines']));
    $days = [];
    foreach (array_keys($ld['known']) as $d) {
        $run = $ld['run'][$d] ?? [];
        $days[$d] = ['run' => array_map(static fn(string $l): array => [$at[$l], implode(', ', $run[$l])], array_values(array_filter(array_map('strval', array_keys($ld['lines'])), static fn(string $l): bool => isset($run[$l])))),
                     'free' => array_values(array_map(static fn(string $l): int => $at[$l], array_filter(array_map('strval', array_keys($ld['lines'])), static fn(string $l): bool => !isset($run[$l]))))];
    }
    return (string)json_encode(['names' => array_column($ld['lines'], 'name'), 'days' => $days ?: new stdClass()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);
}

/** What a day says in the month: about one line, or how many run and how many do not. '' when it is not known. */
function wcc_line_day_badge(array $ld, string $day, string $line): string
{
    if (!isset($ld['known'][$day])) { return ''; }
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $run = $ld['run'][$day] ?? [];
    if ($line !== '') {
        return isset($run[$line])
            ? '<div class="pml-day is-run" title="' . $e(implode(', ', $run[$line])) . '"><span aria-hidden="true">▶</span> ' . __e('pm_lines.runs') . '</div>'
            : '<div class="pml-day is-free"><span aria-hidden="true">○</span> ' . __e('pm_lines.no_production') . '</div>';
    }
    $n = count($run);
    $free = count($ld['lines']) - $n;
    return '<div class="pml-day"><span class="pml-n"><span aria-hidden="true">▶ ' . $n . '</span><span class="visually-hidden">' . $e(__n('pm_lines.run_n', $n)) . '</span></span>'
        . ($free > 0 ? ' <span class="pml-n is-free"><span aria-hidden="true">○ ' . $free . '</span><span class="visually-hidden">' . $e(__n('pm_lines.free_n', $free)) . '</span></span>' : '') . '</div>';
}

/**
 * For the window of a job: from today on, one letter a day for every linked line (r runs, f no production, - not known) and
 * whether nobody works that day (1), by the plan's own working days; and the line of each machine.
 */
function wcc_line_days_ahead_json(PDO $pdo, string $today): string
{
    $to = date('Y-m-d', (int)strtotime($today . ' +' . WCC_LINE_DAYS_AHEAD . ' day'));
    $ld = wcc_line_days($pdo, $today, $to);
    $linked = array_filter($ld['lines'], static fn(array $l): bool => $l['plant'] > 0);
    if ($linked === [] || $ld['known'] === []) { return ''; }
    $cal = wcc_pm_plan_calendar($pdo);
    $groups = wcc_pm_plan_groups($pdo);
    $shops = $pdo->query('SELECT line_id, workshop_id FROM production_lines')->fetchAll(PDO::FETCH_KEY_PAIR);
    $lines = [];
    $place = [];
    foreach ($linked as $id => $l) {
        $group = wcc_pm_plan_group_of($groups, $l['plant'], isset($shops[$l['plant']]) ? (int)$shops[$l['plant']] : null);
        $days = '';
        $off = '';
        for ($i = 0; $i <= WCC_LINE_DAYS_AHEAD; $i++) {
            $d = date('Y-m-d', (int)strtotime($today . ' +' . $i . ' day'));
            $days .= isset($ld['run'][$d][$id]) ? 'r' : (isset($ld['known'][$d]) ? 'f' : '-');
            $off .= wcc_pm_plan_is_free($cal, $d, $group) ? '1' : '0';
        }
        $place[$l['plant']] = count($lines);
        $lines[] = ['name' => $l['name'], 'days' => $days, 'off' => $off];
    }
    $machines = [];
    foreach ($pdo->query('SELECT equip_id, line_id FROM equipment WHERE line_id IS NOT NULL AND deleted_at IS NULL') as $m) {
        if (isset($place[(int)$m['line_id']])) { $machines[(int)$m['equip_id']] = $place[(int)$m['line_id']]; }
    }
    $names = [];
    for ($i = 0; $i <= WCC_LINE_DAYS_AHEAD; $i++) { $names[] = [date('Y-m-d', (int)strtotime($today . ' +' . $i . ' day')), wcc_date('D d M', (int)strtotime($today . ' 12:00 +' . $i . ' day'))]; }
    return (string)json_encode(['dates' => $names, 'lines' => $lines, 'machines' => $machines ?: new stdClass()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);
}
