<?php
/**
 * Work orders: measured step times and learned targets (David 2026-12-19; migration 0096).
 *
 * MEASURED. One clock per order, from Start. A task's time runs from the tick before it (or Start) to its own tick, in
 * seconds. The server works it out from the tick times of the whole order, sorted, so a tick that arrives late or out of
 * order still gives the right steps; nobody's own arithmetic is stored. From the last tick to Complete is closing time.
 * Every step of every order is logged, always.
 *
 * COUNTED for the learned times: the steps of a completed, measured order. Not counted: times typed in afterwards
 * (time_source 'entered'), and flagged steps until a person says so:
 *   long   over the limit (8 h, a setting)
 *   clock  the device's time could not be right, or the tick lies outside the order's own start and end
 *   gap    another task of this order has no usable time, so this step may hold that task's minutes too; never counted
 *
 * LEARNED. Periods of 1 to 12 months follow each other. When one ends, the median of its counted steps, rounded up to
 * minutes, is proposed per action code and per checklist. A person applies it, types another number, or leaves it; what is
 * applied is written to the minutes the PM setup has always used (pm_action_codes, pm_checklist_items), so an order made
 * from then on carries it. An order keeps the targets it was made with. 0 minutes = no target yet: no time check.
 *
 *   wcc_checklist_snapshot()                          the tasks an order is made with, for all three doors that make one
 *   wcc_wo_step_tick()                                one tick, or a tick taken back
 *   wcc_wo_steps_merge() / wcc_wo_steps_write()       the ticks and times sent with a save or a completion
 *   wcc_wo_steps_recount()                            seconds and flags of one order
 *   wcc_wo_timing()                                   data.timing of the API (docs/COMPANION_APP_CHANGES.md, section 15)
 *   wcc_wo_time_run()                                 ends a period that is over, proposes, rings
 *   wcc_wo_time_decide() / wcc_wo_time_verdict()      what a person decides on a proposal / on a flagged step
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/client_actions.php';   /* wcc_client_action_made(): the one reading of a device's time */

const WCC_WO_TIME_MONTHS_DEFAULT = 3;
const WCC_WO_TIME_LIMIT_DEFAULT = 8;      /* hours; David 2026-12-24 */
const WCC_WO_TIME_LIMIT_MAX = 72;
const WCC_WO_TIME_MINS_MAX = 10080;       /* a week: more is a slip of the finger, not a target */
const WCC_WO_FAST_REASON_MAX = 500;
/** What the learned times are computed from; w = work_orders, s = wo_step_times. */
const WCC_WO_STEP_COUNTED_SQL = "(s.secs IS NOT NULL AND (s.verdict = 'count' OR (s.verdict IS NULL AND s.flag = '')))";
const WCC_WO_STEP_MEASURED_SQL = "(w.status = 'Completed' AND w.time_source = 'measured' AND w.deleted_at IS NULL AND s.action_id IS NOT NULL)";
/** A step a person can still decide on: a gap has nothing to decide, and without seconds there is nothing to count. */
const WCC_WO_STEP_TO_DECIDE_SQL = "(s.flag IN ('long', 'clock') AND s.secs IS NOT NULL AND s.verdict IS NULL)";

/* ================================================================================ the tasks an order is made with */

/**
 * A checklist's tasks as the JSON an order keeps: what was asked and which target was in force then, not what the checklist
 * says months later. Null when it has none. The setup page stores 'Auto linked action' as every task's text; the order then
 * says the action code's title, or its tasks could not be told apart.
 */
function wcc_checklist_snapshot(PDO $pdo, int $checklistId): ?string
{
    $tasks = wcc_checklist_tasks($pdo, $checklistId);
    return $tasks === [] ? null : (string)json_encode($tasks, JSON_UNESCAPED_UNICODE);
}

/**
 * The same as a list. inc/pm_levels.php puts the tasks of several checklists into one order: each keeps its own checklist_id,
 * so its measured time is learned for the checklist it came from.
 * @return list<array<string,mixed>>
 */
function wcc_checklist_tasks(PDO $pdo, int $checklistId): array
{
    $st = $pdo->prepare('SELECT i.task_desc, i.expected_time_mins, i.action_id, i.item_id, i.checklist_id, a.action_code, a.title
                           FROM pm_checklist_items i LEFT JOIN pm_action_codes a ON a.action_id = i.action_id
                          WHERE i.checklist_id = ? ORDER BY i.item_id');
    $st->execute([$checklistId]);
    $tasks = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((string)$r['task_desc'] === 'Auto linked action' && trim((string)$r['title']) !== '') {
            $r['task_desc'] = (string)$r['title'];
        }
        $tasks[] = $r + ['completed' => false];
    }
    return $tasks;
}

/**
 * An order's tasks.
 * @param mixed $stored work_orders.checklist_data
 * @return list<array<string,mixed>>
 */
function wcc_wo_tasks($stored): array
{
    $tasks = is_string($stored) ? json_decode($stored, true) : $stored;
    return is_array($tasks) ? array_values(array_filter($tasks, 'is_array')) : [];
}

/** The minutes the tasks usually take together; a task without a target adds nothing, and 0 = no time check. */
function wcc_wo_expected_mins(array $tasks): int
{
    $sum = 0;
    foreach ($tasks as $t) {
        $sum += max(0, (int)($t['expected_time_mins'] ?? 0));
    }
    return $sum;
}

/** @param list<array<string,mixed>> $tasks */
function wcc_wo_tasks_json(array $tasks): string
{
    return (string)json_encode($tasks, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/* ================================================================================ settings */

/** @return array{months:int, limit_hours:int} */
function wcc_wo_time_settings(PDO $pdo): array
{
    $st = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('wo_time.period_months', 'wo_time.max_step_hours')");
    $v = $st !== false ? $st->fetchAll(PDO::FETCH_KEY_PAIR) : [];
    $months = (int)($v['wo_time.period_months'] ?? WCC_WO_TIME_MONTHS_DEFAULT);
    $limit = (int)($v['wo_time.max_step_hours'] ?? WCC_WO_TIME_LIMIT_DEFAULT);
    return ['months' => $months >= 1 && $months <= 12 ? $months : WCC_WO_TIME_MONTHS_DEFAULT,
            'limit_hours' => $limit >= 1 && $limit <= WCC_WO_TIME_LIMIT_MAX ? $limit : WCC_WO_TIME_LIMIT_DEFAULT];
}

/**
 * Save them. The running period's end moves with its length; its start can be set only while it is the first (the next one
 * starts the day after the last). A changed limit is applied to what nobody has decided yet.
 * @param array<string,mixed> $in months, limit_hours, starts_on (first period only)
 * @return array{ok:bool, error:string}  error: months, limit, start
 */
function wcc_wo_time_settings_save(PDO $pdo, array $in): array
{
    $int = static fn($v): int => is_scalar($v) && ctype_digit(trim((string)$v)) ? (int)trim((string)$v) : 0;
    $months = $int($in['months'] ?? '');
    $limit = $int($in['limit_hours'] ?? '');
    if ($months < 1 || $months > 12) { return ['ok' => false, 'error' => 'months']; }
    if ($limit < 1 || $limit > WCC_WO_TIME_LIMIT_MAX) { return ['ok' => false, 'error' => 'limit']; }
    $period = wcc_wo_time_period($pdo);
    $starts = (string)$period['starts_on'];
    $asked = is_scalar($in['starts_on'] ?? null) ? trim((string)$in['starts_on']) : '';
    if ($asked !== '' && $asked !== $starts) {
        $d = DateTime::createFromFormat('!Y-m-d', $asked);
        $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        $first = (int)$pdo->query('SELECT COUNT(*) FROM wo_time_periods')->fetchColumn() === 1;
        if (!$d || $d->format('Y-m-d') !== $asked || !$first || $asked > $today || $asked < date('Y-m-d', (int)strtotime($today . ' -12 months'))) {
            return ['ok' => false, 'error' => 'start'];
        }
        $starts = $asked;
    }
    $before = wcc_wo_time_settings($pdo) + ['starts_on' => $period['starts_on'], 'ends_on' => $period['ends_on']];
    $pdo->beginTransaction();
    $set = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Maintenance', ?, ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $set->execute(['wo_time.period_months', (string)$months]);
    $set->execute(['wo_time.max_step_hours', (string)$limit]);
    $pdo->prepare('UPDATE wo_time_periods SET starts_on = ?, ends_on = DATE_SUB(DATE_ADD(?, INTERVAL ? MONTH), INTERVAL 1 DAY) WHERE period_id = ?')
        ->execute([$starts, $starts, $months, $period['period_id']]);
    $pdo->prepare("UPDATE wo_step_times SET flag = 'long' WHERE flag = '' AND verdict IS NULL AND secs > ?")->execute([$limit * 3600]);
    $pdo->prepare("UPDATE wo_step_times SET flag = '' WHERE flag = 'long' AND verdict IS NULL AND secs <= ?")->execute([$limit * 3600]);
    $pdo->commit();
    $after = wcc_wo_time_settings($pdo);
    $now = wcc_wo_time_period($pdo);
    $after += ['starts_on' => $now['starts_on'], 'ends_on' => $now['ends_on']];
    if ($after !== $before) {
        wcc_audit_log('wo_time.settings', 'app_settings', 'wo_time', $before, $after, 'PM setup, step 6');
    }
    return ['ok' => true, 'error' => ''];
}

/* ================================================================================ ticks */

/**
 * One order's logged steps, by task index, with who ticked.
 * @return array<int,array<string,mixed>>
 */
function wcc_wo_steps(PDO $pdo, int $woId): array
{
    $st = $pdo->prepare("SELECT s.*, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS by_name
                           FROM wo_step_times s LEFT JOIN users u ON u.user_id = s.user_id WHERE s.wo_id = ? ORDER BY s.task_idx");
    $st->execute([$woId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['task_idx']] = $r;
    }
    return $out;
}

/**
 * Store one tick, replacing what this task had. Private to this file: the callers decide whose tick may be replaced.
 * @param array<string,mixed> $task
 * @param array{made_at:string, claimed:?string, flag:string} $made
 */
function wcc_wo_step_store(PDO $pdo, int $woId, int $idx, array $task, array $made, int $uid, string $source): void
{
    $ref = static fn($v): ?int => (int)$v > 0 ? (int)$v : null;
    $pdo->prepare('INSERT INTO wo_step_times (wo_id, task_idx, action_id, checklist_id, target_mins, ticked_at, user_id, source, made_claimed, made_flag)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE ticked_at = VALUES(ticked_at), user_id = VALUES(user_id), source = VALUES(source),
                                           made_claimed = VALUES(made_claimed), made_flag = VALUES(made_flag), logged_at = NOW()')
        ->execute([$woId, $idx, $ref($task['action_id'] ?? 0), $ref($task['checklist_id'] ?? 0), max(0, (int)($task['expected_time_mins'] ?? 0)),
                   $made['made_at'], $uid > 0 ? $uid : null, $source, $made['claimed'], $made['flag']]);
}

/**
 * One tick, or one taken back. Call inside a transaction with the order's row locked; the caller has asked who may.
 * The first tick stands: ticking a ticked task changes nothing. Only one's own tick can be taken back.
 * @param array<string,mixed> $wo the locked row
 * @param array{made_at:string, claimed:?string, flag:string} $made
 * @return array{code:string, already:bool}  code '' = done; bad_task, not_your_tick
 */
function wcc_wo_step_tick(PDO $pdo, array $wo, int $idx, bool $on, int $uid, string $source, array $made): array
{
    $tasks = wcc_wo_tasks($wo['checklist_data'] ?? null);
    if (!isset($tasks[$idx])) {
        return ['code' => 'bad_task', 'already' => false];
    }
    $woId = (int)$wo['wo_id'];
    $row = wcc_wo_steps($pdo, $woId)[$idx] ?? null;
    $ticked = $row !== null || !empty($tasks[$idx]['completed']);
    if ($ticked === $on) {
        return ['code' => '', 'already' => true];
    }
    if ($on) {
        wcc_wo_step_store($pdo, $woId, $idx, $tasks[$idx], $made, $uid, $source);
    } else {
        if ($row !== null && $row['user_id'] !== null && (int)$row['user_id'] !== $uid) {
            return ['code' => 'not_your_tick', 'already' => false];
        }
        $pdo->prepare('DELETE FROM wo_step_times WHERE wo_id = ? AND task_idx = ?')->execute([$woId, $idx]);
    }
    $tasks[$idx]['completed'] = $on;
    $pdo->prepare('UPDATE work_orders SET checklist_data = ? WHERE wo_id = ?')->execute([wcc_wo_tasks_json($tasks), $woId]);
    wcc_wo_steps_recount($pdo, $woId, $tasks, (string)($wo['started_at'] ?? ''), null);
    return ['code' => '', 'already' => false];
}

/**
 * The order's tasks with the ticks sent along with a save or a completion, and the tick times to store with them. Writes nothing,
 * so a refused completion leaves no trace. A tick the server has stands, whatever the sender's list says of it. A time sent fills
 * what the server lacks and replaces the sender's own, never another person's.
 * @param array<string,mixed> $wo
 * @param mixed $sent a list, its JSON, or nothing; each entry {completed, ticked_at}
 * @return array{tasks:list<array<string,mixed>>, write:array<int,array{made_at:string, claimed:?string, flag:string}>}
 */
function wcc_wo_steps_merge(PDO $pdo, array $wo, $sent, int $uid, string $now): array
{
    require_once __DIR__ . '/workorders.php';
    $list = is_string($sent) ? json_decode($sent, true) : $sent;
    $tasks = wcc_wo_tasks_with_ticks(wcc_wo_tasks($wo['checklist_data'] ?? null), $sent);
    $rows = wcc_wo_steps($pdo, (int)$wo['wo_id']);
    $write = [];
    foreach ($tasks as $i => $task) {
        $row = $rows[$i] ?? null;
        $entry = is_array($list) ? ($list[$i] ?? null) : null;
        $claim = is_array($entry) && is_scalar($entry['ticked_at'] ?? null) ? trim((string)$entry['ticked_at']) : '';
        if (!empty($task['completed']) && $claim !== '' && ($row === null || $row['user_id'] === null || (int)$row['user_id'] === $uid)) {
            $made = wcc_client_action_made($claim, $now);
            /* the same time again is the same tick: nothing to replace */
            if ($row === null || (string)$row['ticked_at'] !== $made['made_at']) {
                $write[$i] = $made;
            }
        }
        $tasks[$i]['completed'] = !empty($task['completed']) || $row !== null;
    }
    return ['tasks' => $tasks, 'write' => $write];
}

/**
 * Store what wcc_wo_steps_merge() found and work the order's steps out again.
 * @param array{tasks:list<array<string,mixed>>, write:array<int,array{made_at:string, claimed:?string, flag:string}>} $merged
 * @return ?int closing seconds, once there is an end
 */
function wcc_wo_steps_write(PDO $pdo, int $woId, array $merged, int $uid, string $source, string $startedAt, ?string $endedAt): ?int
{
    foreach ($merged['write'] as $i => $made) {
        wcc_wo_step_store($pdo, $woId, $i, $merged['tasks'][$i], $made, $uid, $source);
    }
    return wcc_wo_steps_recount($pdo, $woId, $merged['tasks'], $startedAt, $endedAt);
}

/**
 * The seconds and the flags of one order's steps, from all its tick times. Pure of who and what sent them.
 * @param list<array<string,mixed>> $tasks
 * @return ?int from the last tick to $endedAt; null without an end or without a tick in range
 */
function wcc_wo_steps_recount(PDO $pdo, int $woId, array $tasks, string $startedAt, ?string $endedAt): ?int
{
    $rows = wcc_wo_steps($pdo, $woId);
    $start = $startedAt !== '' ? strtotime($startedAt) : false;
    if ($start === false) {
        return null;
    }
    $end = $endedAt !== null ? strtotime($endedAt) : false;
    $limit = wcc_wo_time_settings($pdo)['limit_hours'] * 3600;
    $at = [];
    $unsure = false;   /* a finished task without a usable time: any other step may hold its minutes */
    foreach ($rows as $i => $r) {
        $t = (int)strtotime((string)$r['ticked_at']);
        if ($t < $start || ($end !== false && $t > $end)) {
            $unsure = true;
            continue;
        }
        if ((string)$r['made_flag'] !== '') { $unsure = true; }
        $at[$i] = $t;
    }
    foreach ($tasks as $i => $task) {
        if (!empty($task['completed']) && !isset($rows[$i])) { $unsure = true; }
    }
    $order = array_keys($at);
    usort($order, static fn(int $a, int $b): int => [$at[$a], $a] <=> [$at[$b], $b]);
    $secs = [];
    $last = $start;
    foreach ($order as $i) {
        $secs[$i] = $at[$i] - $last;
        $last = $at[$i];
    }
    $upd = $pdo->prepare('UPDATE wo_step_times SET secs = ?, flag = ? WHERE step_id = ?');
    foreach ($rows as $i => $r) {
        $s = $secs[$i] ?? null;
        $flag = $s === null || (string)$r['made_flag'] !== '' ? 'clock' : ($unsure ? 'gap' : ($s > $limit ? 'long' : ''));
        $upd->execute([$s, $flag, $r['step_id']]);
    }
    return $end !== false && $order !== [] ? $end - $last : null;
}

/**
 * data.timing: what the phone and the order's page show.
 * @param array<string,mixed> $wo a full work_orders row
 * @return array{server_now:string, started_at:?string, expected_mins:int, steps:list<array{task:int, ticked_at:?string, secs:?int, mins:?int, by:?string, flagged:bool}>, closing_secs:?int, fast_reason:?string}
 */
function wcc_wo_timing(PDO $pdo, array $wo): array
{
    $tasks = wcc_wo_tasks($wo['checklist_data'] ?? null);
    $rows = $tasks === [] ? [] : wcc_wo_steps($pdo, (int)$wo['wo_id']);
    $steps = [];
    foreach (array_keys($tasks) as $i) {
        $r = $rows[$i] ?? null;
        $secs = $r !== null && $r['secs'] !== null ? (int)$r['secs'] : null;
        $steps[] = ['task' => $i, 'ticked_at' => $r['ticked_at'] ?? null, 'secs' => $secs, 'mins' => $secs === null ? null : wcc_wo_mins_up($secs),
                    'by' => $r['by_name'] ?? null, 'flagged' => $r !== null && $r['flag'] !== '' && $r['verdict'] !== 'count'];
    }
    return ['server_now' => (string)$pdo->query('SELECT NOW()')->fetchColumn(),
            'started_at' => ($wo['started_at'] ?? null) !== null ? (string)$wo['started_at'] : null,
            'expected_mins' => wcc_wo_expected_mins($tasks), 'steps' => $steps,
            'closing_secs' => isset($wo['closing_secs']) ? (int)$wo['closing_secs'] : null,
            'fast_reason' => isset($wo['fast_reason']) ? (string)$wo['fast_reason'] : null];
}

/** Seconds as the minutes shown and used: rounded up. */
function wcc_wo_mins_up(int $secs): int
{
    return (int)ceil(max(0, $secs) / 60);
}

/* ================================================================================ periods and proposals */

/** The running period; the first one starts the day this is first asked. @return array<string,mixed> */
function wcc_wo_time_period(PDO $pdo): array
{
    $get = static fn() => $pdo->query('SELECT * FROM wo_time_periods WHERE closed_at IS NULL ORDER BY starts_on DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $p = $get();
    if (!$p) {
        $last = $pdo->query('SELECT DATE_ADD(MAX(ends_on), INTERVAL 1 DAY) FROM wo_time_periods')->fetchColumn();
        $start = is_string($last) ? $last : (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        $pdo->prepare('INSERT IGNORE INTO wo_time_periods (starts_on, ends_on) VALUES (?, DATE_SUB(DATE_ADD(?, INTERVAL ? MONTH), INTERVAL 1 DAY))')
            ->execute([$start, $start, wcc_wo_time_settings($pdo)['months']]);
        $p = $get();
    }
    if (!is_array($p)) {
        throw new RuntimeException('no running period of step times');
    }
    return $p;
}

/**
 * End the periods that are over, propose from each, and ring once for what there is to decide. The daily PM run calls this
 * (scripts/pm_run.php, and the run button). Orders that arrived late are taken into the last ended period while its proposals wait.
 * @return array{closed:int, proposals:int}
 */
function wcc_wo_time_run(PDO $pdo, ?int $actor = null): array
{
    $out = ['closed' => 0, 'proposals' => 0];
    if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('wcc_wo_time_', DATABASE()), 5)")->fetchColumn() !== 1) {
        return $out;
    }
    try {
        $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
        for ($guard = 0; $guard < 240; $guard++) {
            $p = wcc_wo_time_period($pdo);
            if ((string)$p['ends_on'] >= $today) {
                break;
            }
            $pdo->prepare('UPDATE wo_time_periods SET closed_at = NOW() WHERE period_id = ?')->execute([$p['period_id']]);
            $n = wcc_wo_time_propose($pdo, (int)$p['period_id']);
            wcc_audit_log('wo_time.period_end', 'wo_time_periods', (string)$p['period_id'], null,
                ['starts_on' => $p['starts_on'], 'ends_on' => $p['ends_on'], 'proposals' => $n], 'A measuring period ended');
            $out['closed']++;
            $out['proposals'] += $n;
        }
        if ($out['closed'] === 0) {
            $last = $pdo->query('SELECT period_id FROM wo_time_periods WHERE closed_at IS NOT NULL ORDER BY starts_on DESC LIMIT 1')->fetchColumn();
            if ($last !== false) { wcc_wo_time_propose($pdo, (int)$last); }
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT('wcc_wo_time_', DATABASE()))");
    }
    if ($out['proposals'] > 0) {
        require_once __DIR__ . '/notify_events.php';
        wcc_notify_event_send($pdo, 'wo.times_ready', [], $actor ?? 0, 'wo.times_ready', ['n' => (string)$out['proposals']],
            '/_eam/setup_vault_pm_actions.php?step=6', 'info');
    }
    return $out;
}

/**
 * The middle value; of an even number, the mean of the two in the middle.
 * @param non-empty-list<int> $v
 */
function wcc_wo_time_median(array $v): int
{
    sort($v);
    $n = count($v);
    $mid = intdiv($n, 2);
    return $n % 2 === 1 ? $v[$mid] : (int)round(($v[$mid - 1] + $v[$mid]) / 2);
}

/**
 * What was measured between two days, per code (checklist 0) and per code in a checklist.
 * @return array<string,array{action_id:int, checklist_id:int, secs:list<int>, left_out:int}>
 */
function wcc_wo_time_measured(PDO $pdo, string $from, string $to): array
{
    $st = $pdo->prepare('SELECT s.action_id, COALESCE(s.checklist_id, 0) AS checklist_id, s.secs, ' . WCC_WO_STEP_COUNTED_SQL . ' AS counted
                           FROM wo_step_times s JOIN work_orders w ON w.wo_id = s.wo_id
                          WHERE ' . WCC_WO_STEP_MEASURED_SQL . ' AND w.completed_date >= ? AND w.completed_date < DATE_ADD(?, INTERVAL 1 DAY)');
    $st->execute([$from, $to]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $keys = [0];
        if ((int)$r['checklist_id'] > 0) { $keys[] = (int)$r['checklist_id']; }
        foreach ($keys as $cl) {
            $k = $r['action_id'] . ':' . $cl;
            $out[$k] ??= ['action_id' => (int)$r['action_id'], 'checklist_id' => $cl, 'secs' => [], 'left_out' => 0];
            if ((int)$r['counted'] === 1) { $out[$k]['secs'][] = (int)$r['secs']; } else { $out[$k]['left_out']++; }
        }
    }
    return $out;
}

/**
 * The target in force and the names: null when the code is gone, or no longer in the checklist (nothing left to set).
 * @return array{mins:int, code:string, checklist:string}|null
 */
function wcc_wo_time_target(PDO $pdo, int $actionId, int $checklistId): ?array
{
    if ($checklistId === 0) {
        $st = $pdo->prepare("SELECT expected_time_mins AS mins, CONCAT(action_code, ' - ', title) AS code, '' AS checklist FROM pm_action_codes WHERE action_id = ?");
        $st->execute([$actionId]);
    } else {
        $st = $pdo->prepare("SELECT MAX(i.expected_time_mins) AS mins, CONCAT(a.action_code, ' - ', a.title) AS code, c.title AS checklist
                               FROM pm_checklist_items i JOIN pm_action_codes a ON a.action_id = i.action_id JOIN pm_checklists c ON c.checklist_id = i.checklist_id
                              WHERE i.action_id = ? AND i.checklist_id = ? GROUP BY a.action_id, c.checklist_id");
        $st->execute([$actionId, $checklistId]);
    }
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['mins' => (int)$r['mins'], 'code' => (string)$r['code'], 'checklist' => (string)$r['checklist']] : null;
}

/**
 * Write an ended period's proposals. Safe to call again: a waiting proposal follows what is counted now, a decided one stays, and
 * the target it is compared with stays the one of the first time. An older proposal nobody decided gives way to the newer one.
 * @return int how many are new
 */
function wcc_wo_time_propose(PDO $pdo, int $periodId): int
{
    $st = $pdo->prepare('SELECT * FROM wo_time_periods WHERE period_id = ? AND closed_at IS NOT NULL');
    $st->execute([$periodId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) {
        return 0;
    }
    $new = 0;
    $ins = $pdo->prepare("INSERT INTO wo_time_proposals (period_id, action_id, checklist_id, code_label, checklist_label, steps_counted, steps_left_out,
                                                         median_secs, min_secs, max_secs, proposed_mins, target_mins)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE
                              steps_counted  = IF(state = 'pending', VALUES(steps_counted), steps_counted),
                              steps_left_out = IF(state = 'pending', VALUES(steps_left_out), steps_left_out),
                              median_secs    = IF(state = 'pending', VALUES(median_secs), median_secs),
                              min_secs       = IF(state = 'pending', VALUES(min_secs), min_secs),
                              max_secs       = IF(state = 'pending', VALUES(max_secs), max_secs),
                              proposed_mins  = IF(state = 'pending', VALUES(proposed_mins), proposed_mins)");
    $old = $pdo->prepare("UPDATE wo_time_proposals q JOIN wo_time_periods x ON x.period_id = q.period_id
                             SET q.state = 'superseded', q.decided_at = NOW()
                           WHERE q.state = 'pending' AND q.action_id = ? AND q.checklist_id = ? AND x.starts_on < ?");
    foreach (wcc_wo_time_measured($pdo, (string)$p['starts_on'], (string)$p['ends_on']) as $m) {
        $target = wcc_wo_time_target($pdo, $m['action_id'], $m['checklist_id']);
        if ($target === null) {
            continue;
        }
        if ($m['secs'] === []) {
            $pdo->prepare("DELETE FROM wo_time_proposals WHERE period_id = ? AND action_id = ? AND checklist_id = ? AND state = 'pending'")
                ->execute([$periodId, $m['action_id'], $m['checklist_id']]);
            continue;
        }
        $median = wcc_wo_time_median($m['secs']);
        $ins->execute([$periodId, $m['action_id'], $m['checklist_id'], mb_substr((string)$target['code'], 0, 400), mb_substr((string)$target['checklist'], 0, 255),
                       count($m['secs']), $m['left_out'], $median, min($m['secs']), max($m['secs']), max(1, wcc_wo_mins_up($median)), $target['mins']]);
        if ($ins->rowCount() === 1) { $new++; }
        $old->execute([$m['action_id'], $m['checklist_id'], $p['starts_on']]);
    }
    return $new;
}

/**
 * Apply a proposal (as proposed, or with the minutes typed instead) or leave it. A code's new time goes to the code and to the
 * checklists that carry the code's own time; one with its own number, typed or learned there, keeps it.
 * @return array{ok:bool, error:string, mins:int}  error: gone, decided, mins
 */
function wcc_wo_time_decide(PDO $pdo, int $proposalId, bool $apply, ?string $typed, int $actor): array
{
    $no = static fn(string $e): array => ['ok' => false, 'error' => $e, 'mins' => 0];
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM wo_time_proposals WHERE proposal_id = ? FOR UPDATE');
        $st->execute([$proposalId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { $pdo->rollBack(); return $no('gone'); }
        if ($p['state'] !== 'pending') { $pdo->rollBack(); return $no('decided'); }
        $typed = $typed !== null ? trim($typed) : '';
        $mins = $typed === '' ? (int)$p['proposed_mins'] : (ctype_digit($typed) ? (int)$typed : 0);
        if ($apply && ($mins < 1 || $mins > WCC_WO_TIME_MINS_MAX)) { $pdo->rollBack(); return $no('mins'); }
        $action = (int)$p['action_id'];
        $checklist = (int)$p['checklist_id'];
        $before = wcc_wo_time_target($pdo, $action, $checklist);
        if ($apply && $before === null) { $pdo->rollBack(); return $no('gone'); }
        $followed = 0;
        if ($apply && $checklist === 0) {
            $pdo->prepare('UPDATE pm_action_codes SET expected_time_mins = ? WHERE action_id = ?')->execute([$mins, $action]);
            $f = $pdo->prepare("UPDATE pm_checklist_items i SET i.expected_time_mins = ?
                                 WHERE i.action_id = ? AND i.expected_time_mins = ?
                                   AND NOT EXISTS (SELECT 1 FROM wo_time_proposals q WHERE q.action_id = i.action_id AND q.checklist_id = i.checklist_id AND q.state = 'applied')");
            $f->execute([$mins, $action, $before['mins'] ?? 0]);
            $followed = $f->rowCount();
        } elseif ($apply) {
            $pdo->prepare('UPDATE pm_checklist_items SET expected_time_mins = ? WHERE action_id = ? AND checklist_id = ?')->execute([$mins, $action, $checklist]);
        }
        $pdo->prepare('UPDATE wo_time_proposals SET state = ?, applied_mins = ?, decided_by = ?, decided_at = NOW() WHERE proposal_id = ?')
            ->execute([$apply ? 'applied' : 'rejected', $apply ? $mins : null, $actor > 0 ? $actor : null, $proposalId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    wcc_audit_log($apply ? 'wo_time.apply' : 'wo_time.leave', 'wo_time_proposals', (string)$proposalId,
        ['target_mins' => $before['mins'] ?? null],
        ['code' => $p['code_label'], 'checklist' => $p['checklist_label'], 'proposed_mins' => (int)$p['proposed_mins'], 'target_mins' => $apply ? $mins : ($before['mins'] ?? null),
         'steps' => (int)$p['steps_counted'], 'checklist_items_followed' => $followed], 'PM setup, step 6');
    return ['ok' => true, 'error' => '', 'mins' => $apply ? $mins : 0];
}

/**
 * Decide on a flagged step: count it, or leave it out. An ended period that is still waiting is proposed again.
 * @return bool false when there was nothing to decide
 */
function wcc_wo_time_verdict(PDO $pdo, int $stepId, bool $count, int $actor): bool
{
    $st = $pdo->prepare('SELECT s.step_id, s.wo_id, s.task_idx, s.secs, s.flag, DATE(w.completed_date) AS day FROM wo_step_times s JOIN work_orders w ON w.wo_id = s.wo_id
                          WHERE s.step_id = ? AND ' . WCC_WO_STEP_MEASURED_SQL . ' AND ' . WCC_WO_STEP_TO_DECIDE_SQL);
    $st->execute([$stepId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) {
        return false;
    }
    $u = $pdo->prepare('UPDATE wo_step_times SET verdict = ?, verdict_by = ?, verdict_at = NOW() WHERE step_id = ? AND verdict IS NULL');
    $u->execute([$count ? 'count' : 'leave', $actor > 0 ? $actor : null, $stepId]);
    if ($u->rowCount() !== 1) {
        return false;
    }
    wcc_audit_log($count ? 'wo_time.step_count' : 'wo_time.step_leave', 'work_orders', (string)$s['wo_id'], ['flag' => $s['flag']],
        ['task' => (int)$s['task_idx'], 'secs' => (int)$s['secs'], 'counted' => $count], 'PM setup, step 6');
    $p = $pdo->prepare('SELECT period_id FROM wo_time_periods WHERE closed_at IS NOT NULL AND ? BETWEEN starts_on AND ends_on');
    $p->execute([$s['day']]);
    $periodId = $p->fetchColumn();
    if ($periodId !== false) {
        wcc_wo_time_propose($pdo, (int)$periodId);
    }
    return true;
}

/**
 * What PM setup, step 6 shows. Reads only.
 * @return array{settings:array{months:int, limit_hours:int}, period:array<string,mixed>, first:bool, today:string, pending:list<array<string,mixed>>, steps:list<array<string,mixed>>, running:list<array<string,mixed>>, history:list<array<string,mixed>>}
 */
function wcc_wo_time_page(PDO $pdo): array
{
    $period = wcc_wo_time_period($pdo);
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $all = static function (string $sql) use ($pdo): array {
        $st = $pdo->query($sql);
        return $st !== false ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    };
    $running = [];
    foreach (wcc_wo_time_measured($pdo, (string)$period['starts_on'], $today) as $m) {
        $t = wcc_wo_time_target($pdo, $m['action_id'], $m['checklist_id']);
        if ($t === null) { continue; }
        $running[] = ['code' => $t['code'], 'checklist' => $t['checklist'], 'target' => $t['mins'], 'steps' => count($m['secs']), 'left_out' => $m['left_out'],
                      'median' => $m['secs'] === [] ? null : wcc_wo_time_median($m['secs'])];
    }
    usort($running, static fn(array $a, array $b): int => [$a['code'], $a['checklist']] <=> [$b['code'], $b['checklist']]);
    $proposals = "SELECT q.*, x.starts_on, x.ends_on, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS by_name
                    FROM wo_time_proposals q JOIN wo_time_periods x ON x.period_id = q.period_id LEFT JOIN users u ON u.user_id = q.decided_by";
    return [
        'settings' => wcc_wo_time_settings($pdo), 'period' => $period, 'today' => $today,
        'first' => (int)$pdo->query('SELECT COUNT(*) FROM wo_time_periods')->fetchColumn() === 1,
        'pending' => $all($proposals . " WHERE q.state = 'pending' ORDER BY q.code_label, q.checklist_label"),
        'steps' => $all("SELECT s.step_id, s.wo_id, s.task_idx, s.secs, s.flag, s.ticked_at, w.title, w.checklist_data, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS by_name
                           FROM wo_step_times s JOIN work_orders w ON w.wo_id = s.wo_id LEFT JOIN users u ON u.user_id = s.user_id
                          WHERE " . WCC_WO_STEP_MEASURED_SQL . ' AND ' . WCC_WO_STEP_TO_DECIDE_SQL . ' ORDER BY s.ticked_at DESC LIMIT 200'),
        'running' => $running,
        'history' => $all($proposals . " WHERE q.state <> 'pending' ORDER BY q.code_label, q.checklist_label, x.starts_on DESC LIMIT 500"),
    ];
}

/** Seconds as people read them: 3:20, or 1:05:00 from an hour on. */
function wcc_wo_time_text(int $secs): string
{
    return $secs >= 3600 ? sprintf('%d:%02d:%02d', intdiv($secs, 3600), intdiv($secs, 60) % 60, $secs % 60) : sprintf('%d:%02d', intdiv($secs, 60), $secs % 60);
}
