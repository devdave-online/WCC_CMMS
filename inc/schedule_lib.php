<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Shared master-schedule catalog: types, colors, holidays, and who works on a day (wcc_schedule_shifts_on, wcc_schedule_is_work).
 */

function wcc_schedule_default_colors(): array
{
    return [
        'day'     => ['bg' => '#1e3a5f', 'text' => '#93c5fd'],
        'night'   => ['bg' => '#3b0764', 'text' => '#d8b4fe'],
        'central' => ['bg' => '#134e4a', 'text' => '#5eead4'],
        'weekend' => ['bg' => '#4a0519', 'text' => '#fda4af'],
        'pto'     => ['bg' => '#14532d', 'text' => '#86efac'],
        'sick'    => ['bg' => '#713f12', 'text' => '#fcd34d'],
        'custom'  => ['bg' => '#1f2937', 'text' => '#cbd5e1'],
        'holiday' => ['bg' => '#7c2d12', 'text' => '#fdba74'],
        'off'     => ['bg' => '#111827', 'text' => '#9ca3af'],
    ];
}

/**
 * The legend in the reader's language: each shift type's code and name. A code that IS its name (PTO, Sick, Off)
 * is shown once - the legend read "PTO - PTO", "Sick - Sick", "Off - Off" (UX walkthrough, 2026-10-15). The master
 * schedule and the Admin Panel's schedule editor both use it.
 *
 * @param array<string, array{label:string,short:string,chip:string}> $catalog wcc_schedule_type_catalog()
 * @return list<array{chip:string,short:string,label:string}> label '' when it would repeat the code
 */
function wcc_schedule_legend_rows(array $catalog): array
{
    $legend = [];
    foreach ($catalog as $slug => $row) {
        $short = __('schedule.short.' . $slug);
        $label = __('schedule.type.' . $slug);
        if ($short === 'schedule.short.' . $slug) { $short = (string)$row['short']; }
        if ($label === 'schedule.type.' . $slug) { $label = (string)$row['label']; }
        $legend[] = ['chip' => (string)$row['chip'], 'short' => $short,
                     'label' => mb_strtolower(trim($short)) === mb_strtolower(trim($label)) ? '' : $label];
    }
    return $legend;
}

/** @return array<string, array{slug:string,label:string,short:string,chip:string,times:?array{0:string,1:string}}> */
function wcc_schedule_type_catalog(): array
{
    return [
        'work_day'     => ['slug' => 'work_day',     'label' => 'Shift 1',        'short' => 'S1',   'chip' => 'day',     'times' => ['06:00', '14:00']],
        'work_night'   => ['slug' => 'work_night',   'label' => 'Shift 2',        'short' => 'S2',   'chip' => 'night',   'times' => ['14:00', '22:00']],
        'work_central' => ['slug' => 'work_central', 'label' => 'Central',        'short' => 'CEN',  'chip' => 'central', 'times' => ['08:00', '16:30']],
        'work'         => ['slug' => 'work',         'label' => 'Custom hours',   'short' => 'Work', 'chip' => 'day',     'times' => null],
        'pto'          => ['slug' => 'pto',          'label' => 'PTO',            'short' => 'PTO',  'chip' => 'pto',     'times' => null],
        'sick'         => ['slug' => 'sick',         'label' => 'Sick',           'short' => 'Sick', 'chip' => 'sick',    'times' => null],
        'custom'       => ['slug' => 'custom',       'label' => 'Custom leave',   'short' => 'CUS',  'chip' => 'custom',  'times' => null],
        'holiday'      => ['slug' => 'holiday',      'label' => 'Holiday',        'short' => 'Hol',  'chip' => 'holiday', 'times' => null],
        'off'          => ['slug' => 'off',          'label' => 'Off',            'short' => 'Off',  'chip' => 'off',     'times' => null],
    ];
}

function wcc_schedule_known_types(): array
{
    return array_keys(wcc_schedule_type_catalog());
}

function wcc_schedule_normalize_type(string $type): string
{
    $type = strtolower(trim($type));
    $known = wcc_schedule_known_types();
    return in_array($type, $known, true) ? $type : 'work';
}

/** The types that mean somebody works that day: Shift 1, Shift 2, Central and custom hours. The rest is time away or a free day. */
const WCC_SCHEDULE_WORK_TYPES = ['work_day', 'work_night', 'work_central', 'work'];

function wcc_schedule_is_work(string $type): bool
{
    return in_array(wcc_schedule_normalize_type($type), WCC_SCHEDULE_WORK_TYPES, true);
}

/**
 * Who works on a day, by shift. A shift is told apart by its hours, so its name here is its window: "06:00–14:00".
 * @return array<string, list<int>> window => user ids, earliest first
 */
function wcc_schedule_shifts_on(PDO $pdo, string $day): array
{
    $shifts = [];
    $st = $pdo->prepare('SELECT shift_start, shift_end, shift_type, user_id FROM user_schedules WHERE shift_date = ? ORDER BY user_id');
    $st->execute([$day]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!wcc_schedule_is_work((string)$r['shift_type'])) { continue; }
        $usual = wcc_schedule_default_times((string)$r['shift_type']) ?? ['', ''];   /* an old row may hold no hours */
        $shifts[substr((string)($r['shift_start'] ?? $usual[0]), 0, 5) . '–' . substr((string)($r['shift_end'] ?? $usual[1]), 0, 5)][] = (int)$r['user_id'];
    }
    ksort($shifts);
    return $shifts;
}

function wcc_schedule_allows_custom_times(string $type): bool
{
    return in_array($type, ['work', 'custom'], true);
}

/** Default start/end HH:MM for a canonical type, or null. */
function wcc_schedule_default_times(string $type): ?array
{
    $cat = wcc_schedule_type_catalog();
    $row = $cat[$type] ?? null;
    return $row['times'] ?? null;
}

function wcc_schedule_merge_colors($json): array
{
    $out = wcc_schedule_default_colors();
    $raw = is_array($json) ? $json : (is_string($json) ? json_decode($json, true) : null);
    if (!is_array($raw)) {
        return $out;
    }
    foreach ($out as $k => $v) {
        if (isset($raw[$k]) && is_array($raw[$k])) {
            if (!empty($raw[$k]['bg']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$raw[$k]['bg'])) {
                $out[$k]['bg'] = (string)$raw[$k]['bg'];
            }
            if (!empty($raw[$k]['text']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)$raw[$k]['text'])) {
                $out[$k]['text'] = (string)$raw[$k]['text'];
            }
        }
    }
    return $out;
}

function wcc_schedule_css_vars(array $colors): string
{
    $map = [
        'day' => 'day', 'night' => 'night', 'central' => 'cen',
        'weekend' => 'week', 'pto' => 'pto', 'sick' => 'sick',
        'custom' => 'custom', 'holiday' => 'holiday', 'off' => 'off',
    ];
    $bits = [];
    foreach ($map as $src => $css) {
        $bg = $colors[$src]['bg'] ?? '#111827';
        $tx = $colors[$src]['text'] ?? '#e5e7eb';
        $bits[] = '--c-' . $css . '-bg:' . $bg;
        $bits[] = '--c-' . $css . '-txt:' . $tx;
    }
    return ':root{' . implode(';', $bits) . ';}';
}

/** @return string[] YYYY-MM-DD */
function wcc_schedule_parse_holidays($raw): array
{
    $entries = wcc_schedule_parse_holiday_entries($raw);
    $dates = [];
    foreach ($entries as $e) {
        $dates[] = $e['date'];
    }
    return $dates;
}

/**
 * Accepts ["YYYY-MM-DD", ...] or [{date, label}, ...].
 * @return array<int, array{date:string,label:string}>
 */
function wcc_schedule_parse_holiday_entries($raw): array
{
    if (is_array($raw)) {
        $arr = $raw;
    } else {
        $arr = json_decode((string)$raw, true);
    }
    if (!is_array($arr)) {
        return [];
    }
    $out = [];
    foreach ($arr as $item) {
        $date = '';
        $label = '';
        if (is_string($item)) {
            $date = trim($item);
        } elseif (is_array($item)) {
            $date = trim((string)($item['date'] ?? $item[0] ?? ''));
            $label = trim((string)($item['label'] ?? $item['name'] ?? $item['title'] ?? ''));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            continue;
        }
        if (!isset($out[$date]) || ($label !== '' && $out[$date] === '')) {
            $out[$date] = $label;
        }
    }
    ksort($out);
    $rows = [];
    foreach ($out as $date => $label) {
        $rows[] = ['date' => $date, 'label' => $label];
    }
    return $rows;
}

/** @return array<string,string> YYYY-MM-DD => label */
function wcc_schedule_parse_holiday_labels($raw): array
{
    if (is_array($raw)) {
        $arr = $raw;
    } else {
        $arr = json_decode((string)$raw, true);
    }
    if (!is_array($arr)) {
        return [];
    }
    $out = [];
    foreach ($arr as $k => $v) {
        if (is_string($k) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $k)) {
            $out[$k] = trim((string)$v);
            continue;
        }
        if (is_array($v)) {
            $date = trim((string)($v['date'] ?? ''));
            $label = trim((string)($v['label'] ?? $v['name'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $label !== '') {
                $out[$date] = $label;
            }
        }
    }
    return $out;
}

function wcc_schedule_hhmm(?string $t): ?string
{
    if ($t === null || $t === '') {
        return null;
    }
    if (preg_match('/^(\d{2}:\d{2})/', $t, $m)) {
        return $m[1];
    }
    return null;
}

function wcc_schedule_sql_time(?string $t): ?string
{
    $hhmm = wcc_schedule_hhmm($t);
    return $hhmm === null ? null : $hhmm . ':00';
}

function wcc_schedule_valid_date(string $d): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** @return array{0:?string,1:?string} HH:MM or nulls */
function wcc_schedule_resolve_times(string $type, $start, $end): array
{
    $type = wcc_schedule_normalize_type($type);
    if (wcc_schedule_allows_custom_times($type)) {
        return [wcc_schedule_hhmm(is_string($start) ? $start : null), wcc_schedule_hhmm(is_string($end) ? $end : null)];
    }
    $defaults = wcc_schedule_default_times($type);
    if ($defaults) {
        return [$defaults[0], $defaults[1]];
    }
    return [null, null];
}

/**
 * Normalize a write payload. Returns null if user/date are invalid.
 * @param array<string,mixed> $s
 * @return array{user_id:int,shift_date:string,shift_type:string,shift_start:?string,shift_end:?string,notes:string}|null
 */
function wcc_schedule_prepare_write(array $s): ?array
{
    $user_id = (int)($s['user_id'] ?? 0);
    $date = trim((string)($s['shift_date'] ?? ''));
    if ($user_id <= 0 || !wcc_schedule_valid_date($date)) {
        return null;
    }
    $type = wcc_schedule_normalize_type((string)($s['shift_type'] ?? 'work'));
    [$start, $end] = wcc_schedule_resolve_times($type, $s['shift_start'] ?? null, $s['shift_end'] ?? null);
    $notes = trim((string)($s['notes'] ?? ''));
    if (function_exists('mb_substr')) {
        $notes = mb_substr($notes, 0, 255);
    } elseif (strlen($notes) > 255) {
        $notes = substr($notes, 0, 255);
    }
    return [
        'user_id'     => $user_id,
        'shift_date'  => $date,
        'shift_type'  => $type,
        'shift_start' => wcc_schedule_sql_time($start),
        'shift_end'   => wcc_schedule_sql_time($end),
        'notes'       => $notes,
    ];
}

/**
 * Write one schedule cell (insert, or replace the person's cell for that date). The one writer for Employee Schedules and
 * PTO requests (DR-07 A14). The row is written as given - the caller prepared it (wcc_schedule_prepare_write) or, for a
 * PTO request, set it on purpose (a half day keeps its shift's times; withdrawing puts the old cell back exactly). The
 * PTO ledger is the caller's: wcc_schedule_apply_pto() before this, in the same transaction.
 * @param array{user_id:int, shift_date:string, shift_type:string, shift_start:?string, shift_end:?string, notes:string} $row
 */
function wcc_schedule_write_cell(PDO $pdo, array $row): void
{
    $pdo->prepare('INSERT INTO user_schedules (user_id, shift_date, shift_start, shift_end, shift_type, notes)
                   VALUES (?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE shift_start = VALUES(shift_start), shift_end = VALUES(shift_end),
                                           shift_type = VALUES(shift_type), notes = VALUES(notes)')
        ->execute([(int)$row['user_id'], (string)$row['shift_date'], $row['shift_start'] ?? null, $row['shift_end'] ?? null,
                   (string)$row['shift_type'], mb_substr((string)($row['notes'] ?? ''), 0, 255)]);
}

/** Widen leftover ENUM so canonical types (work_day / work_night / work_central) persist. */
function wcc_schedule_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM user_schedules LIKE 'shift_type'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            return;
        }
        $type = strtolower((string)($col['Type'] ?? ''));
        if (str_starts_with($type, 'enum(') || (str_starts_with($type, 'varchar') && (int)filter_var($type, FILTER_SANITIZE_NUMBER_INT) < 32)) {
            $pdo->exec("ALTER TABLE user_schedules MODIFY COLUMN shift_type VARCHAR(32) NOT NULL DEFAULT 'work'");
        }
        wcc_pto_reconcile_once($pdo);
    } catch (Throwable $e) {
        error_log('[WCC schedule] ensure_schema: ' . $e->getMessage());
    }
}

function wcc_pto_reconcile_once(PDO $pdo): void
{
    try {
        $flag = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'pto_ledger_reconciled'")->fetchColumn();
        if ($flag === '1') {
            return;
        }
        wcc_pto_reconcile_missing_consumes($pdo);
        $stmt = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Schedule', 'pto_ledger_reconciled', '1') ON DUPLICATE KEY UPDATE setting_value = '1'");
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('[WCC schedule] pto reconcile: ' . $e->getMessage());
    }
}

function wcc_pto_note_consume(string $shift_date): string
{
    return 'Consumed PTO for ' . $shift_date;
}

function wcc_pto_note_refund(string $shift_date): string
{
    return 'Refunded PTO for ' . $shift_date;
}

/**
 * Days still charged for a calendar date: what its consumes took minus what its refunds gave back, by AMOUNT (a consume
 * is stored negative, a refund positive). It counted rows until DR-07 A14 (2026-10-28): a half day costs 0.5.
 */
function wcc_pto_charge_net(PDO $pdo, int $user_id, string $shift_date): float
{
    $st = $pdo->prepare("SELECT COALESCE(-SUM(amount), 0) FROM pto_logs
                          WHERE user_id = ? AND ((action_type = 'consume' AND notes = ?) OR (action_type = 'refund' AND notes = ?))");
    $st->execute([$user_id, wcc_pto_note_consume($shift_date), wcc_pto_note_refund($shift_date)]);
    return round((float)$st->fetchColumn(), 2);
}

/**
 * Adjust PTO ledger when a cell changes to/from pto.
 * Always runs (calendar is the usage source). Balance may go negative —
 * people can book days before the monthly mint lands.
 * Refunds only if that date was actually charged - exactly what was charged (a half day gives back 0.5).
 * Caller should be inside a transaction so FOR UPDATE is meaningful.
 * $days: what a new PTO day costs (1, or 0.5 for a half-day request - DR-07 A14); $requestId / $actorId: the request it
 * comes from and who did it, kept on the ledger row. Returns the change in days charged (+ taken, - given back, 0).
 */
function wcc_schedule_apply_pto(PDO $pdo, int $user_id, string $shift_date, string $new_type, float $days = 1.0,
                                ?int $requestId = null, ?int $actorId = null): float
{
    $new_type = wcc_schedule_normalize_type($new_type);
    $stmt = $pdo->prepare("SELECT shift_type FROM user_schedules WHERE user_id = ? AND shift_date = ?");
    $stmt->execute([$user_id, $shift_date]);
    $old = $stmt->fetchColumn();
    $old_type = $old ? wcc_schedule_normalize_type((string)$old) : 'work';
    if ($old_type === $new_type) {
        return 0.0;
    }
    $old_pto = ($old_type === 'pto');
    $new_pto = ($new_type === 'pto');
    if ($old_pto === $new_pto) {
        return 0.0;
    }

    $year = (int)substr($shift_date, 0, 4);
    $pdo->prepare("INSERT IGNORE INTO user_pto_balances (user_id, pto_year, balance, replenish_rate) VALUES (?, ?, 0, 0)")
        ->execute([$user_id, $year]);
    $pdo->prepare("SELECT balance FROM user_pto_balances WHERE user_id = ? AND pto_year = ? FOR UPDATE")
        ->execute([$user_id, $year]);

    $net = wcc_pto_charge_net($pdo, $user_id, $shift_date);

    if ($old_pto && !$new_pto) {
        if ($net <= 0) {
            return 0.0;
        }
        $pdo->prepare("UPDATE user_pto_balances SET balance = balance + ? WHERE user_id = ? AND pto_year = ?")
            ->execute([$net, $user_id, $year]);
        $pdo->prepare("INSERT INTO pto_logs (user_id, pto_year, action_type, amount, notes, request_id, actor_user_id) VALUES (?, ?, 'refund', ?, ?, ?, ?)")
            ->execute([$user_id, $year, $net, wcc_pto_note_refund($shift_date), $requestId, $actorId]);
        return -$net;
    }

    if ($net > 0) {
        return 0.0;
    }
    $days = round(max(0.0, $days), 2);
    if ($days <= 0) {
        return 0.0;
    }
    $pdo->prepare("UPDATE user_pto_balances SET balance = balance - ? WHERE user_id = ? AND pto_year = ?")
        ->execute([$days, $user_id, $year]);
    $pdo->prepare("INSERT INTO pto_logs (user_id, pto_year, action_type, amount, notes, request_id, actor_user_id) VALUES (?, ?, 'consume', ?, ?, ?, ?)")
        ->execute([$user_id, $year, -$days, wcc_pto_note_consume($shift_date), $requestId, $actorId]);
    return $days;
}

/**
 * Charge any scheduled PTO days that never hit the ledger (pre-ledger cells).
 * Balance may go negative. Safe to call more than once.
 */
function wcc_pto_reconcile_missing_consumes(PDO $pdo): int
{
    /* Only cells of people who still exist (2026-10-21): user_schedules has no foreign key, so a deleted person's PTO
       cells stay behind, while pto_logs has one - their log INSERT failed, the whole reconcile stopped there, and
       everyone after them in user_id order was never charged (it then failed again on every schedule request). */
    $rows = $pdo->query("
        SELECT us.user_id, us.shift_date
        FROM user_schedules us
        JOIN users u ON u.user_id = us.user_id
        WHERE us.shift_type = 'pto'
        ORDER BY us.user_id, us.shift_date
    ")->fetchAll(PDO::FETCH_ASSOC);
    $n = 0;
    foreach ($rows as $row) {
        $uid = (int)$row['user_id'];
        $date = (string)$row['shift_date'];
        if (wcc_pto_charge_net($pdo, $uid, $date) > 0) {
            continue;
        }
        $year = (int)substr($date, 0, 4);
        /* the ledger row first: when it is refused, the balance has not been touched yet */
        $pdo->prepare("INSERT INTO pto_logs (user_id, pto_year, action_type, amount, notes) VALUES (?, ?, 'consume', -1, ?)")
            ->execute([$uid, $year, wcc_pto_note_consume($date)]);
        $pdo->prepare("INSERT IGNORE INTO user_pto_balances (user_id, pto_year, balance, replenish_rate) VALUES (?, ?, 0, 0)")
            ->execute([$uid, $year]);
        $pdo->prepare("UPDATE user_pto_balances SET balance = balance - 1 WHERE user_id = ? AND pto_year = ?")
            ->execute([$uid, $year]);
        $n++;
    }
    return $n;
}

/** @return array{balance:float,replenish_rate:float,booked:float,logs:array<int,array<string,mixed>>} */
function wcc_pto_snapshot(PDO $pdo, int $user_id, int $year): array
{
    $stmt = $pdo->prepare("SELECT balance, replenish_rate FROM user_pto_balances WHERE user_id = ? AND pto_year = ?");
    $stmt->execute([$user_id, $year]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['balance' => 0, 'replenish_rate' => 0];
    /* days taken that year by the ledger (a half day is 0.5) - it counted PTO cells until DR-07 A14 */
    $booked = $pdo->prepare("SELECT COALESCE(-SUM(amount), 0) FROM pto_logs WHERE user_id = ? AND pto_year = ? AND action_type IN ('consume', 'refund')");
    $booked->execute([$user_id, $year]);
    $logs = $pdo->prepare("SELECT action_type, amount, period, full_amount, notes, created_at FROM pto_logs WHERE user_id = ? AND pto_year = ? ORDER BY created_at DESC, id DESC");
    $logs->execute([$user_id, $year]);
    return [
        'balance' => (float)$row['balance'],
        'replenish_rate' => (float)$row['replenish_rate'],
        'booked' => round((float)$booked->fetchColumn(), 2),
        'logs' => $logs->fetchAll(PDO::FETCH_ASSOC),
    ];
}
