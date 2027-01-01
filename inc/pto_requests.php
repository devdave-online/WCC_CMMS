<?php
/**
 * Time off is requested, and accepted by a manage_pto holder (DR-07 A14, David 2026-10-28: "people should be able to
 * manage their own pto, admin can modify, everything below needs to request, and if admin accepts, it gets deducted").
 *
 * The rules, as David chose them:
 *   - a person requests their own time off: a date range, full or half days, an optional note; they see their balance,
 *     their pending and past requests, and may withdraw a pending one;
 *   - a holder of manage_pto accepts or rejects it - never their own request; a rejection says why;
 *   - only the dates with a work shift on the master schedule count ("Only their scheduled shift days"): each costs one
 *     day, or half a day for a half-day request; days off, weekends and holidays cost nothing, an unplanned date is not
 *     charged; the count is made again when the request is accepted;
 *   - accepting takes the days off each date's year balance (over the balance is allowed - the approver sees it) and marks
 *     each counted cell PTO; a half day keeps the shift's times and says so in the note;
 *   - an accepted request withdrawn before its first day gives the days back and puts each cell back as it was - a cell a
 *     planner changed since keeps that change ("The shift they had before");
 *   - a manage_pto holder edits any balance directly, their own too ("Yes, own balance allowed");
 *   - a new request rings the approvers, a decision rings the person; everything is audited.
 *
 *   wcc_pto_count($pdo, $uid, $from, $to, $part)       which dates count, and the days they cost
 *   wcc_pto_request_submit($pdo, $uid, $in)            a person's request (their own)
 *   wcc_pto_request_withdraw($pdo, $uid, $id)          the person withdraws it (pending, or accepted and not started)
 *   wcc_pto_request_decide($pdo, $id, $actor, $ok, $why)   a manage_pto holder accepts or rejects it
 *   wcc_pto_balance_set($pdo, $uid, $year, $bal, $rate, $was, $actor, $how)   a direct balance edit (manage_pto)
 *   wcc_pto_requests_of($pdo, $uid)                    a person's requests, newest first
 *   wcc_pto_queue($pdo)                                the pending requests, with each year's balance after
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/schedule_lib.php';

const WCC_PTO_WORK_TYPES = ['work_day', 'work_night', 'work_central', 'work'];   /* a shift that PTO replaces */
const WCC_PTO_MAX_RANGE_DAYS = 366;
const WCC_PTO_NOTE_MAX = 255;

/** A date string Y-m-d that exists, or null. */
function wcc_pto_date(mixed $v): ?string
{
    $s = is_string($v) ? trim($v) : '';
    return $s !== '' && wcc_schedule_valid_date($s) ? $s : null;
}

/**
 * Which dates of a range count: those with a work shift on the person's schedule (WCC_PTO_WORK_TYPES), each costing one
 * day or half a day. Each date comes with its cell as it is now, so an approval can put it back.
 * @return array{days:float, dates:list<array{date:string, cost:float, type:string, start:?string, end:?string, notes:string}>}
 */
function wcc_pto_count(PDO $pdo, int $uid, string $from, string $to, string $part): array
{
    $cost = $part === 'half' ? 0.5 : 1.0;
    $st = $pdo->prepare('SELECT shift_date, shift_type, shift_start, shift_end, notes FROM user_schedules
                          WHERE user_id = ? AND shift_date BETWEEN ? AND ? ORDER BY shift_date');
    $st->execute([$uid, $from, $to]);
    $dates = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!in_array(wcc_schedule_normalize_type((string)$r['shift_type']), WCC_PTO_WORK_TYPES, true)) { continue; }
        $dates[] = ['date' => (string)$r['shift_date'], 'cost' => $cost, 'type' => (string)$r['shift_type'],
                    'start' => $r['shift_start'], 'end' => $r['shift_end'], 'notes' => (string)($r['notes'] ?? '')];
    }
    return ['days' => round(count($dates) * $cost, 2), 'dates' => $dates];
}

/**
 * A person asks for time off - their own only (the caller passes the signed-in person). Refused: a date that is not one,
 * an end before the start, a start in the past, a range over a year, an unknown day part, a note over 255 characters, or
 * dates that overlap one of their own pending or accepted requests. A range where no shift counts yet is accepted: the
 * schedule may be planned later, and the approver sees the count again.
 * @param array<string,mixed> $in  start_date, end_date, day_part (full|half), note
 * @return array{ok:bool, error:string, request_id:int, days:float}
 */
function wcc_pto_request_submit(PDO $pdo, int $uid, array $in): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'request_id' => 0, 'days' => 0.0];
    $from = wcc_pto_date($in['start_date'] ?? null);
    $to = wcc_pto_date($in['end_date'] ?? null);
    if ($from === null || $to === null) { return $fail('bad_date'); }
    if ($to < $from) { return $fail('end_before_start'); }
    $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    if ($from < $today) { return $fail('in_the_past'); }
    if ((new DateTime($from))->diff(new DateTime($to))->days >= WCC_PTO_MAX_RANGE_DAYS) { return $fail('too_long'); }
    $part = (string)($in['day_part'] ?? 'full');
    if (!in_array($part, ['full', 'half'], true)) { return $fail('bad_part'); }
    $note = trim(is_string($in['note'] ?? null) ? $in['note'] : '');
    if (mb_strlen($note) > WCC_PTO_NOTE_MAX) { return $fail('note_too_long'); }

    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$uid]);   /* one request at a time per person */
        $ov = $pdo->prepare("SELECT request_id FROM pto_requests WHERE user_id = ? AND status IN ('pending', 'approved')
                              AND start_date <= ? AND end_date >= ? LIMIT 1");
        $ov->execute([$uid, $to, $from]);
        if ($ov->fetchColumn()) {
            if ($own) { $pdo->rollBack(); }
            return $fail('overlap');
        }
        $count = wcc_pto_count($pdo, $uid, $from, $to, $part);
        $pdo->prepare('INSERT INTO pto_requests (user_id, start_date, end_date, day_part, days, note) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$uid, $from, $to, $part, $count['days'], $note === '' ? null : $note]);
        $id = (int)$pdo->lastInsertId();
        wcc_audit_log('pto.request', 'pto_requests', (string)$id, null,
            ['user_id' => $uid, 'start_date' => $from, 'end_date' => $to, 'day_part' => $part, 'days' => $count['days']], $note === '' ? null : $note);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    require_once __DIR__ . '/notify_events.php';
    $told = wcc_notify_event_send($pdo, 'pcm.pto_requested', ['subject' => [$uid]], $uid, 'pto.n_requested',
        ['person' => wcc_pto_person_name($pdo, $uid), 'days' => wcc_pto_days_text($count['days']), 'from' => $from, 'to' => $to],
        '/_pcm/pto_requests.php', 'info', [$uid]);
    /* 'told': how many approvers heard of it - 0 when the person is the only one who may decide, or a site switched the bell
       off; the page said "An approver has been told" either way (2026-10-28) */
    return ['ok' => true, 'error' => '', 'request_id' => $id, 'days' => $count['days'], 'told' => count($told)];
}

/** A person's name for a bell or a list. */
function wcc_pto_person_name(PDO $pdo, int $uid): string
{
    $st = $pdo->prepare("SELECT COALESCE(NULLIF(full_name, ''), username) FROM users WHERE user_id = ?");
    $st->execute([$uid]);
    return (string)($st->fetchColumn() ?: ('#' . $uid));
}

/** "2", "2.5": days without trailing zeros. */
function wcc_pto_days_text(float $d): string
{
    return rtrim(rtrim(number_format($d, 2, '.', ''), '0'), '.');
}

/** One request, locked for the rest of the transaction when $lock. @return array<string,mixed>|null */
function wcc_pto_request_get(PDO $pdo, int $id, bool $lock = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM pto_requests WHERE request_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Accept or reject a pending request. The decider holds manage_pto (the caller checks) and is not the person. Accepting
 * counts the dates again, takes each day off its year's balance and marks the cell PTO, remembering what it was; a
 * rejection needs its reason. One transaction; the bell after it.
 * @return array{ok:bool, error:string, days:float}
 */
function wcc_pto_request_decide(PDO $pdo, int $id, int $actor, bool $approve, string $reason = ''): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'days' => 0.0];
    $reason = trim($reason);
    if (!$approve && $reason === '') { return $fail('reason_needed'); }
    if (mb_strlen($reason) > WCC_PTO_NOTE_MAX) { return $fail('note_too_long'); }

    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $r = wcc_pto_request_get($pdo, $id, true);
        if ($r === null) { if ($own) { $pdo->rollBack(); } return $fail('gone'); }
        if ($r['status'] !== 'pending') { if ($own) { $pdo->rollBack(); } return $fail('not_pending'); }
        $uid = (int)$r['user_id'];
        if ($uid === $actor) { if ($own) { $pdo->rollBack(); } return $fail('own_request'); }
        $days = 0.0;
        $marks = [];
        if ($approve) {
            $count = wcc_pto_count($pdo, $uid, (string)$r['start_date'], (string)$r['end_date'], (string)$r['day_part']);
            foreach ($count['dates'] as $d) {
                $taken = wcc_schedule_apply_pto($pdo, $uid, $d['date'], 'pto', $d['cost'], $id, $actor);
                $half = $r['day_part'] === 'half';
                /* a half day keeps the shift's times; the note says what the cell is */
                wcc_schedule_write_cell($pdo, ['user_id' => $uid, 'shift_date' => $d['date'], 'shift_type' => 'pto',
                    'shift_start' => $half ? $d['start'] : null, 'shift_end' => $half ? $d['end'] : null,
                    'notes' => mb_substr(__($half ? 'pto.cell_note_half' : 'pto.cell_note', ['id' => $id]), 0, 255)]);
                $marks[] = ['date' => $d['date'], 'amount' => $taken,
                            'prev' => ['type' => $d['type'], 'start' => $d['start'], 'end' => $d['end'], 'notes' => $d['notes']]];
                $days += $taken;
            }
        }
        $upd = $pdo->prepare("UPDATE pto_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = ?, days = ?, marks_json = ?
                               WHERE request_id = ? AND status = 'pending'");
        $upd->execute([$approve ? 'approved' : 'rejected', $actor, $reason === '' ? null : $reason,
                       $approve ? round($days, 2) : $r['days'], $approve ? json_encode($marks) : null, $id]);
        if ($upd->rowCount() !== 1) { throw new RuntimeException('pending PTO request changed under the decision'); }
        wcc_audit_log($approve ? 'pto.approve' : 'pto.reject', 'pto_requests', (string)$id, ['status' => 'pending'],
            ['status' => $approve ? 'approved' : 'rejected', 'days' => round($days, 2), 'dates' => array_column($marks, 'date')],
            $reason === '' ? null : $reason);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    require_once __DIR__ . '/notify_events.php';
    $vars = ['days' => wcc_pto_days_text($days), 'from' => (string)$r['start_date'], 'to' => (string)$r['end_date']];
    $told = wcc_notify_event_send($pdo, $approve ? 'pcm.pto_approved' : 'pcm.pto_rejected', ['subject' => [$uid]], $actor,
        $approve ? 'pto.n_approved' : 'pto.n_rejected', $approve ? $vars : $vars + ['reason' => $reason], '/my_profile.php#time-off',
        $approve ? 'success' : 'warning');
    return ['ok' => true, 'error' => '', 'days' => round($days, 2), 'told' => count($told)];
}

/**
 * The person withdraws their own request: a pending one simply ends; an accepted one only before its first day - the days
 * come back and each cell goes back to the shift it had, unless a planner changed it since (then that change stays, and
 * only what is still charged comes back). Audited.
 * @return array{ok:bool, error:string, days_back:float}
 */
function wcc_pto_request_withdraw(PDO $pdo, int $uid, int $id): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'days_back' => 0.0];
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $r = wcc_pto_request_get($pdo, $id, true);
        if ($r === null || (int)$r['user_id'] !== $uid) { if ($own) { $pdo->rollBack(); } return $fail('gone'); }
        if (!in_array($r['status'], ['pending', 'approved'], true)) { if ($own) { $pdo->rollBack(); } return $fail('not_open'); }
        $back = 0.0;
        if ($r['status'] === 'approved') {
            $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
            if ((string)$r['start_date'] <= $today) { if ($own) { $pdo->rollBack(); } return $fail('started'); }
            $cell = $pdo->prepare('SELECT shift_type FROM user_schedules WHERE user_id = ? AND shift_date = ?');
            foreach ((array)json_decode((string)$r['marks_json'], true) as $m) {
                $date = (string)($m['date'] ?? '');
                if ($date === '') { continue; }
                $cell->execute([$uid, $date]);
                if (wcc_schedule_normalize_type((string)$cell->fetchColumn()) !== 'pto') { continue; }   /* a planner changed it since */
                $prev = (array)($m['prev'] ?? []);
                $back -= wcc_schedule_apply_pto($pdo, $uid, $date, (string)($prev['type'] ?? 'work'), 1.0, $id, $uid);
                wcc_schedule_write_cell($pdo, ['user_id' => $uid, 'shift_date' => $date, 'shift_type' => (string)($prev['type'] ?? 'work'),
                    'shift_start' => $prev['start'] ?? null, 'shift_end' => $prev['end'] ?? null, 'notes' => (string)($prev['notes'] ?? '')]);
            }
        }
        $pdo->prepare("UPDATE pto_requests SET status = 'withdrawn', withdrawn_at = NOW() WHERE request_id = ?")->execute([$id]);
        wcc_audit_log('pto.withdraw', 'pto_requests', (string)$id, ['status' => $r['status']], ['status' => 'withdrawn', 'days_back' => round($back, 2)], null);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'days_back' => round($back, 2)];
}

/**
 * A manage_pto holder sets a person's balance and monthly rate for a year - their own too (David: "Yes, own balance
 * allowed"). $was is the balance the editor saw: if it moved since (a request accepted meanwhile), nothing is written and
 * 'changed_since' comes back - an absolute value typed over a stale page used to undo the deduction silently. The
 * difference is written to the ledger as a manual edit; audited.
 * @return array{ok:bool, error:string, changed:bool}
 */
function wcc_pto_balance_set(PDO $pdo, int $uid, int $year, float $balance, float $rate, ?float $was, int $actor, string $how = ''): array
{
    if ($year < 2000 || $year > 2100) { return ['ok' => false, 'error' => 'bad_year', 'changed' => false]; }
    if (abs($balance) > 9999 || $rate < 0 || $rate > 99) { return ['ok' => false, 'error' => 'bad_value', 'changed' => false]; }
    $balance = round($balance, 2);
    $rate = round($rate, 2);
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        /* no row yet reads as 0 / 0, and none is made while nothing changes: the People page posts the balance with
           every save of a person, which must not leave an empty balance row behind */
        $st = $pdo->prepare('SELECT balance, replenish_rate FROM user_pto_balances WHERE user_id = ? AND pto_year = ? FOR UPDATE');
        $st->execute([$uid, $year]);
        $cur = $st->fetch(PDO::FETCH_ASSOC) ?: ['balance' => 0, 'replenish_rate' => 0];
        $curBal = round((float)$cur['balance'], 2);
        $curRate = round((float)$cur['replenish_rate'], 2);
        if ($was !== null && abs(round($was, 2) - $curBal) > 0.001) {
            if ($own) { $pdo->rollBack(); }
            return ['ok' => false, 'error' => 'changed_since', 'changed' => false];
        }
        if (abs($curBal - $balance) < 0.001 && abs($curRate - $rate) < 0.001) {
            if ($own) { $pdo->commit(); }
            return ['ok' => true, 'error' => '', 'changed' => false];
        }
        $pdo->prepare('INSERT INTO user_pto_balances (user_id, pto_year, balance, replenish_rate) VALUES (?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE balance = VALUES(balance), replenish_rate = VALUES(replenish_rate)')->execute([$uid, $year, $balance, $rate]);
        $pdo->prepare("INSERT INTO pto_logs (user_id, pto_year, action_type, amount, notes, actor_user_id) VALUES (?, ?, 'manual_edit', ?, ?, ?)")
            ->execute([$uid, $year, round($balance - $curBal, 2), 'Balance set to ' . wcc_pto_days_text($balance) . ', monthly rate ' . wcc_pto_days_text($rate) . $how, $actor]);
        wcc_audit_log('pto.balance', 'user_pto_balances', $uid . ':' . $year, ['balance' => $curBal, 'replenish_rate' => $curRate],
            ['balance' => $balance, 'replenish_rate' => $rate], trim('PTO balance' . $how));
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'changed' => true];
}

/** A person's requests, newest first. @return list<array<string,mixed>> */
function wcc_pto_requests_of(PDO $pdo, int $uid, int $limit = 50): array
{
    $st = $pdo->prepare('SELECT r.*, COALESCE(NULLIF(d.full_name, \'\'), d.username) AS decided_by_name
                           FROM pto_requests r LEFT JOIN users d ON d.user_id = r.decided_by
                          WHERE r.user_id = ? ORDER BY r.start_date DESC, r.request_id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The pending requests for an approver, oldest first, each with the dates that count now and, per year it touches, the
 * person's balance now and after accepting (negative is allowed - shown so the approver decides).
 * @return list<array<string,mixed>>
 */
function wcc_pto_queue(PDO $pdo): array
{
    $rows = $pdo->query("SELECT r.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS person, u.badge_number
                           FROM pto_requests r JOIN users u ON u.user_id = r.user_id
                          WHERE r.status = 'pending' ORDER BY r.start_date, r.request_id")->fetchAll(PDO::FETCH_ASSOC);
    $bal = $pdo->prepare('SELECT balance FROM user_pto_balances WHERE user_id = ? AND pto_year = ?');
    foreach ($rows as &$r) {
        $c = wcc_pto_count($pdo, (int)$r['user_id'], (string)$r['start_date'], (string)$r['end_date'], (string)$r['day_part']);
        $r['count_now'] = $c;
        $years = [];
        foreach ($c['dates'] as $d) {
            $y = (int)substr((string)$d['date'], 0, 4);
            $years[$y] = ($years[$y] ?? 0.0) + $d['cost'];
        }
        $r['years'] = [];
        foreach ($years as $y => $cost) {
            $bal->execute([(int)$r['user_id'], $y]);
            $now = round((float)($bal->fetchColumn() ?: 0), 2);
            $r['years'][] = ['year' => $y, 'cost' => round($cost, 2), 'now' => $now, 'after' => round($now - $cost, 2)];
        }
    }
    unset($r);
    return $rows;
}

/** The words for a refusal code of this file - each key written out, so the translation check sees every one. */
function wcc_pto_error_text(string $code): string
{
    return match ($code) {
        'bad_date'         => __('pto.err.bad_date'),
        'end_before_start' => __('pto.err.end_before_start'),
        'in_the_past'      => __('pto.err.in_the_past'),
        'too_long'         => __('pto.err.too_long'),
        'bad_part'         => __('pto.err.bad_part'),
        'note_too_long'    => __('pto.err.note_too_long'),
        'overlap'          => __('pto.err.overlap'),
        'reason_needed'    => __('pto.err.reason_needed'),
        'not_pending'      => __('pto.err.not_pending'),
        'own_request'      => __('pto.err.own_request'),
        'not_open'         => __('pto.err.not_open'),
        'started'          => __('pto.err.started'),
        'changed_since'    => __('pto.err.changed_since'),
        'bad_year'         => __('pto.err.bad_year'),
        'bad_value'        => __('pto.err.bad_value'),
        default            => __('pto.err.gone'),
    };
}
