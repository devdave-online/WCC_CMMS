<?php
/**
 * Monthly leave days (OP-110): WCC adds each person's monthly days itself, once a site switches it on.
 *
 *   - off by default; set on the time-off requests page (_pcm/pto_requests.php) by a manage_pto holder: on/off, the day of
 *     the month, an optional highest balance, what happens to the balance at new year;
 *   - it starts with the month chosen when it is switched on, never with an earlier one. From then on no month is left out:
 *     when nobody used WCC in a month, its days are added at the next use;
 *   - no scheduled task is needed: the first signed-in request after midnight looks (inc/session_gate.php). A site that
 *     prefers a task runs scripts/pto_monthly.php; both may run;
 *   - a balance belongs to a year (user_pto_balances.pto_year). At new year each person's monthly rate goes over to the new
 *     year, and of the balance everything, up to N days, or nothing. A balance below zero goes over too, except with
 *     "nothing". The old year's row stays as it was;
 *   - active people with a monthly rate above 0 get days; a rate set after the day counts from the next month;
 *   - every credit and every balance taken over is a pto_logs row. period makes it unique per person, so two requests at
 *     once, or switching off and on again, cannot credit a month twice.
 *
 *   wcc_pto_monthly_settings($pdo)               the settings and where it stands
 *   wcc_pto_monthly_due($s, $today)              what is due: '2026-12' (a month's days), '2027' (a new year), in order
 *   wcc_pto_monthly_run($pdo)                    do what is due
 *   wcc_pto_monthly_if_due($pdo)                 the same for a page: at most once a day per session, never throws
 *   wcc_pto_monthly_save($pdo, $in, $actor)      the settings form
 *   wcc_pto_log_text($log), wcc_pto_monthly_hint($pdo)   what a person reads beside their balance
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/module_settings.php';
require_once __DIR__ . '/pto_requests.php';

const WCC_PTO_NEW_YEAR = ['all', 'limit', 'zero'];
const WCC_PTO_MONTHLY_LAST_DAY = 28;      /* every month has it */
const WCC_PTO_MONTHLY_AHEAD = 12;         /* the first month may be up to this many months away */

/**
 * @return array{on:bool, day:int, max:?float, new_year:string, carry_max:float, from:string, next:string, year:int, last:?array{month:string, people:int, days:float}}
 *   from: the first month, chosen when it was switched on; next: the next month to credit; year: the last year opened
 */
function wcc_pto_monthly_settings(PDO $pdo): array
{
    $s = wcc_module_settings($pdo, 'pto');
    $month = static fn(string $k): string => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $s[$k] ?? '') === 1 ? $s[$k] : '';
    $last = json_decode($s['monthly_last'] ?? '', true);
    $next = $month('monthly_next');
    $year = (int)($s['year_opened'] ?? 0);
    return [
        'on' => ($s['monthly_on'] ?? '0') === '1' && $next !== '' && $year > 0,
        'day' => max(1, min(WCC_PTO_MONTHLY_LAST_DAY, (int)($s['monthly_day'] ?? 1))),
        'max' => is_numeric($s['monthly_max'] ?? '') ? round((float)$s['monthly_max'], 2) : null,
        'new_year' => in_array($s['new_year'] ?? '', WCC_PTO_NEW_YEAR, true) ? $s['new_year'] : 'all',
        'carry_max' => is_numeric($s['carry_max'] ?? '') ? round((float)$s['carry_max'], 2) : 0.0,
        'from' => $month('monthly_from'),
        'next' => $next,
        'year' => $year,
        'last' => is_array($last) && isset($last['month'], $last['people'], $last['days'])
            ? ['month' => (string)$last['month'], 'people' => (int)$last['people'], 'days' => (float)$last['days']] : null,
    ];
}

/** The month after (or $n months after) a 'YYYY-MM'. */
function wcc_pto_month_add(string $month, int $n = 1): string
{
    $i = (int)substr($month, 0, 4) * 12 + (int)substr($month, 5, 2) - 1 + $n;
    return sprintf('%04d-%02d', intdiv($i, 12), $i % 12 + 1);
}

/** 'YYYY-MM' as a person reads it. */
function wcc_pto_month_name(string $month): string
{
    return wcc_date('F Y', (int)strtotime($month . '-01'));
}

/**
 * What is due on $today, oldest first: a month ('2026-12') once its day has come, a new year ('2027') from its first day.
 * @param array{on:bool, day:int, next:string, year:int, ...} $s
 * @return list<string>
 */
function wcc_pto_monthly_due(array $s, string $today): array
{
    $due = [];
    if (!$s['on']) {
        return $due;
    }
    [$next, $year] = [$s['next'], $s['year']];
    while (count($due) < 1200) {
        $month = $today >= $next . sprintf('-%02d', $s['day']);
        if ($month && (int)substr($next, 0, 4) <= $year) {
            $due[] = $next;
            $next = wcc_pto_month_add($next);
        } elseif ($year < (int)substr($today, 0, 4)) {
            $due[] = (string)++$year;
        } else {
            break;
        }
    }
    return $due;
}

/** Add one month's days to everybody active who has a monthly rate; within the caller's transaction. @return array{people:int, days:float} */
function wcc_pto_credit_month(PDO $pdo, string $month, ?float $max): array
{
    $year = (int)substr($month, 0, 4);
    $rows = $pdo->prepare("SELECT b.user_id, b.balance, b.replenish_rate FROM user_pto_balances b JOIN users u ON u.user_id = b.user_id
                            WHERE b.pto_year = ? AND b.replenish_rate > 0 AND u.status = 'active' ORDER BY b.user_id FOR UPDATE");
    $rows->execute([$year]);
    $log = $pdo->prepare("INSERT IGNORE INTO pto_logs (user_id, pto_year, action_type, amount, period, full_amount, notes) VALUES (?, ?, 'replenish', ?, ?, ?, ?)");
    $add = $pdo->prepare('UPDATE user_pto_balances SET balance = balance + ? WHERE user_id = ? AND pto_year = ?');
    $out = ['people' => 0, 'days' => 0.0];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rate = round((float)$r['replenish_rate'], 2);
        $days = $max === null ? $rate : round(max(0.0, min($rate, $max - (float)$r['balance'])), 2);
        $log->execute([$r['user_id'], $year, $days, $month, $rate, 'Monthly days for ' . $month . ($days < $rate ? ', limited by the highest balance' : '')]);
        if ($log->rowCount() !== 1) {
            continue;   /* this month is in the person's log already */
        }
        $add->execute([$days, $r['user_id'], $year]);
        if ($days > 0) { $out['people']++; }
        $out['days'] = round($out['days'] + $days, 2);
    }
    return $out;
}

/**
 * Open a year: the monthly rate goes over, and of the balance what the setting says; within the caller's transaction. Days
 * already booked in the new year stay charged there. A rate a person set for the new year already is kept.
 * @param array{new_year:string, carry_max:float, ...} $s
 */
function wcc_pto_open_year(PDO $pdo, int $year, array $s): void
{
    $rows = $pdo->prepare('SELECT b.user_id, b.balance, b.replenish_rate,
                                  (SELECT COUNT(*) FROM pto_logs l WHERE l.user_id = b.user_id AND l.pto_year = ? AND l.action_type = \'manual_edit\') AS edited
                             FROM user_pto_balances b JOIN users u ON u.user_id = b.user_id
                            WHERE b.pto_year = ? ORDER BY b.user_id FOR UPDATE');
    $rows->execute([$year, $year - 1]);
    $log = $pdo->prepare("INSERT IGNORE INTO pto_logs (user_id, pto_year, action_type, amount, period, full_amount, notes) VALUES (?, ?, 'carry', ?, ?, ?, ?)");
    $row = $pdo->prepare('INSERT IGNORE INTO user_pto_balances (user_id, pto_year, balance, replenish_rate) VALUES (?, ?, 0, 0)');
    $add = $pdo->prepare('UPDATE user_pto_balances SET balance = balance + ? WHERE user_id = ? AND pto_year = ?');
    $rate = $pdo->prepare('UPDATE user_pto_balances SET replenish_rate = ? WHERE user_id = ? AND pto_year = ? AND replenish_rate = 0');
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $old = round((float)$r['balance'], 2);
        if ($old == 0.0 && (float)$r['replenish_rate'] <= 0) {
            continue;
        }
        $row->execute([$r['user_id'], $year]);
        if ((int)$r['edited'] === 0 && (float)$r['replenish_rate'] > 0) {
            $rate->execute([$r['replenish_rate'], $r['user_id'], $year]);
        }
        if ($old == 0.0) {
            continue;
        }
        $over = match ($s['new_year']) { 'zero' => 0.0, 'limit' => min($old, $s['carry_max']), default => $old };
        $log->execute([$r['user_id'], $year, $over, (string)$year, $old, 'Balance of ' . ($year - 1) . ' taken into ' . $year . ($over != $old ? ', limited by the new-year rule' : '')]);
        if ($log->rowCount() === 1 && $over != 0.0) {
            $add->execute([$over, $r['user_id'], $year]);
        }
    }
}

/** Run $do while no other request credits days or saves these settings; null when another one is at it for longer than $wait seconds. */
function wcc_pto_monthly_locked(PDO $pdo, int $wait, callable $do): mixed
{
    if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('wcc_pto_month_', DATABASE()), " . $wait . ')')->fetchColumn() !== 1) {
        return null;
    }
    try {
        return $do();
    } finally {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT('wcc_pto_month_', DATABASE()))");
    }
}

/**
 * Do everything that is due. Each month and each year is one transaction together with the note of how far it got, so a run
 * cut off in the middle leaves nothing half done.
 * @return array{on:bool, busy:bool, done:list<string>, people:int, days:float}   people, days: of the last month credited
 */
function wcc_pto_monthly_run(PDO $pdo, ?string $today = null, int $wait = 0): array
{
    $today ??= (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $s = wcc_pto_monthly_settings($pdo);
    $out = ['on' => $s['on'], 'busy' => false, 'done' => [], 'people' => 0, 'days' => 0.0];
    if (wcc_pto_monthly_due($s, $today) === []) {
        return $out;
    }
    $r = wcc_pto_monthly_locked($pdo, $wait, static function () use ($pdo, $today, $out): array {
        while (($due = wcc_pto_monthly_due($s = wcc_pto_monthly_settings($pdo), $today)) !== []) {   /* read again: another request may have done it */
            $what = $due[0];
            $pdo->beginTransaction();
            try {
                if (strlen($what) === 4) {
                    wcc_pto_open_year($pdo, (int)$what, $s);
                    wcc_module_setting_set($pdo, 'pto', 'year_opened', $what, 'Schedule');
                } else {
                    $c = wcc_pto_credit_month($pdo, $what, $s['max']);
                    [$out['people'], $out['days']] = [$c['people'], $c['days']];
                    wcc_module_settings_set($pdo, 'pto', ['monthly_next' => wcc_pto_month_add($what),
                        'monthly_last' => (string)json_encode(['month' => $what] + $c)], 'Schedule');
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            $out['done'][] = $what;
        }
        return $out;
    });
    return is_array($r) ? $r : ['busy' => true] + $out;
}

/**
 * For a page or endpoint: do what is due, at most once a day per session. A failure is logged and tried again ten minutes
 * later; the page goes on either way, and never waits long for a lock.
 */
function wcc_pto_monthly_if_due(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        return;
    }
    $_SESSION['wcc_pto_month_check'] = time() + 600;
    try {
        $s = wcc_pto_monthly_settings($pdo);
        if (wcc_pto_monthly_due($s, (string)$pdo->query('SELECT CURDATE()')->fetchColumn()) !== []) {
            $was = (int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 3');
            try {
                if (wcc_pto_monthly_run($pdo)['busy']) { return; }
            } finally {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . $was);
            }
        }
        $_SESSION['wcc_pto_month_check'] = (int)strtotime('tomorrow');
    } catch (Throwable $e) {
        error_log('[WCC pto] adding the monthly days failed: ' . $e->getMessage());
    }
}

/** A number of days typed into the form: 0 to 9999, or null. */
function wcc_pto_days_typed(mixed $v): ?float
{
    $v = str_replace(',', '.', trim(is_string($v) ? $v : ''));
    return preg_match('/^\d{1,4}(\.\d{1,2})?$/', $v) === 1 ? (float)$v : null;
}

/**
 * Save the settings form (the caller holds manage_pto), then add what is due with them. Switching on needs the first month:
 * this one or a later one. While that month is still ahead it can be changed; after that it stays. Audited.
 * @param array<string,mixed> $in  on, first, day, max, new_year, carry_max
 * @return array{ok:bool, error:string, on:bool, run:?array{on:bool, busy:bool, done:list<string>, people:int, days:float}}
 */
function wcc_pto_monthly_save(PDO $pdo, array $in, int $actor, ?string $today = null): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'on' => false, 'run' => null];
    $today ??= (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    $month = substr($today, 0, 7);
    $text = static fn(string $k): string => trim(is_string($in[$k] ?? null) ? $in[$k] : '');
    $on = $text('on') === '1';
    if (!ctype_digit($text('day')) || (int)$text('day') < 1 || (int)$text('day') > WCC_PTO_MONTHLY_LAST_DAY) { return $fail('monthly_day'); }
    $max = $text('max') === '' ? null : wcc_pto_days_typed($in['max']);
    if ($max === null && $text('max') !== '') { return $fail('monthly_max'); }
    $rule = $text('new_year');
    if (!in_array($rule, WCC_PTO_NEW_YEAR, true)) { return $fail('monthly_rule'); }
    $carry = wcc_pto_days_typed($in['carry_max'] ?? '');
    if ($rule === 'limit' && $carry === null) { return $fail('monthly_carry'); }

    $r = wcc_pto_monthly_locked($pdo, 10, static function () use ($pdo, $on, $text, $max, $rule, $carry, $month, $today, $actor, $fail): array {
        $was = wcc_pto_monthly_settings($pdo);
        $new = ['monthly_on' => $on ? '1' : '0', 'monthly_day' => (string)(int)$text('day'), 'monthly_max' => $max === null ? '' : wcc_pto_days_text($max),
                'new_year' => $rule, 'carry_max' => wcc_pto_days_text($carry ?? $was['carry_max'])];
        if ($on && (!$was['on'] || wcc_pto_monthly_first_open($was, $today))) {
            $first = $text('first');
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $first) !== 1 || $first < $month || $first > wcc_pto_month_add($month, WCC_PTO_MONTHLY_AHEAD)) { return $fail('monthly_first'); }
            $new += ['monthly_from' => $first, 'monthly_next' => $first];
            if (!$was['on']) { $new['year_opened'] = substr($today, 0, 4); }   /* the years before are not opened again */
        }
        $pdo->beginTransaction();
        try {
            wcc_module_settings_set($pdo, 'pto', $new, 'Schedule');
            $is = wcc_pto_monthly_settings($pdo);
            $keep = array_flip(['on', 'day', 'max', 'new_year', 'carry_max', 'from']);
            if (array_intersect_key($was, $keep) !== array_intersect_key($is, $keep)) {
                wcc_audit_log('pto.monthly_settings', 'app_settings', 'pto.monthly', array_intersect_key($was, $keep), array_intersect_key($is, $keep) + ['by' => $actor], 'Monthly leave days');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        return ['ok' => true, 'error' => '', 'on' => $on, 'run' => null];
    });
    if (!is_array($r)) { return $fail('monthly_busy'); }
    if ($r['ok'] && $on) { $r['run'] = wcc_pto_monthly_run($pdo, $today, 10); }
    return $r;
}

/** The first month can still be changed: nothing was credited since it was switched on, and it has not begun. @param array{on:bool, from:string, next:string, ...} $s */
function wcc_pto_monthly_first_open(array $s, string $today): bool
{
    return $s['on'] && $s['from'] !== '' && $s['next'] === $s['from'] && $s['from'] > substr($today, 0, 7);
}

/** How many active people have a monthly rate this year. */
function wcc_pto_monthly_people(PDO $pdo, int $year): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM user_pto_balances b JOIN users u ON u.user_id = b.user_id
                          WHERE b.pto_year = ? AND b.replenish_rate > 0 AND u.status = 'active'");
    $st->execute([$year]);
    return (int)$st->fetchColumn();
}

/** The words for a refusal of wcc_pto_monthly_save(). */
function wcc_pto_monthly_error_text(string $code): string
{
    return match ($code) {
        'monthly_day'   => __('pto.monthly.err_day', ['max' => WCC_PTO_MONTHLY_LAST_DAY]),
        'monthly_max'   => __('pto.monthly.err_max'),
        'monthly_rule'  => __('pto.monthly.err_rule'),
        'monthly_carry' => __('pto.monthly.err_carry'),
        'monthly_first' => __('pto.monthly.err_first'),
        default         => __('pto.monthly.err_busy'),
    };
}

/**
 * A ledger row in the reader's language: the monthly days and the new-year balance are told from the row's own values; every
 * other entry keeps the note it was stored with.
 * @param array<string,mixed> $log  a pto_logs row
 */
function wcc_pto_log_text(array $log): string
{
    $period = (string)($log['period'] ?? '');
    $n = round((float)$log['amount'], 2);
    $full = round((float)($log['full_amount'] ?? $n), 2);
    $v = ['n' => wcc_pto_days_text($n), 'full' => wcc_pto_days_text($full)];
    if ($log['action_type'] === 'replenish' && strlen($period) === 7) {
        $v['month'] = wcc_pto_month_name($period);
        return $n < $full ? __('pto.log.monthly_limited', $v) : __('pto.log.monthly', $v);
    }
    if ($log['action_type'] === 'carry' && strlen($period) === 4) {
        $v['year'] = (string)((int)$period - 1);
        return $n < $full ? ($n == 0.0 ? __('pto.log.carry_none', $v) : __('pto.log.carry_limited', $v)) : __('pto.log.carry', $v);
    }
    return (string)($log['notes'] ?? '');
}

/** The line under a person's monthly rate: when the next days come, or that none are added. Never throws. */
function wcc_pto_monthly_hint(PDO $pdo): string
{
    try {
        $s = wcc_pto_monthly_settings($pdo);
        return $s['on'] ? __('pto.monthly.hint_next', ['date' => wcc_date('j M Y', (int)strtotime($s['next'] . sprintf('-%02d', $s['day'])))]) : __('pto.monthly.hint_off');
    } catch (Throwable $e) {
        error_log('[WCC pto] ' . $e->getMessage());
        return '';
    }
}
