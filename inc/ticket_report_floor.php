<?php
/**
 * The earliest moment work on a ticket can have started: the moment it was reported (report_date + report_time).
 *
 * The take-over form used to default its start to "ten minutes ago" and the server stored whatever came back, so a
 * ticket reported at 09:17 and taken over at once was recorded as overtaken at 09:10: before it was reported, with
 * "Overtake took 0 mins" and twelve minutes of repair on a ticket eight minutes old (UX walkthrough, 2026-10-15).
 * A start before the report is refused, never clamped: a clamp would file the wrong window as a correct one.
 *
 * Minute precision on both sides. The form sends whole minutes (a datetime-local value); a ticket created through
 * REST v1 is stamped with CURTIME() and carries seconds, so a start of 09:17 on a ticket reported at 09:17:34 is
 * the same minute and is accepted.
 *
 * Used by api/submit_takeover.php (refusal) and _maint/takeover.php (the default start). Other doors that record a
 * ticket action - REST v1 POST /ticket-actions - can call wcc_action_starts_before_report() the same way.
 * No side effects on include.
 */

/**
 * The report moment a person typed (register.php, the one-pass form), checked before it is stored. OP-69 (David,
 * 2026-10-15): the report time is selectable, with no fixed window - a breakdown reported late keeps its real time,
 * so there is no lower bound - but never in the future. The handlers used to store whatever came: a malformed value
 * became a zero date (MariaDB here runs without strict mode), and a future one would make every later step refuse
 * the ticket, since work may not start before the report. Five minutes of grace for clock skew, as
 * inc/action_window.php allows for a repair window.
 *
 * @return array{ok:bool, date:?string, time:?string, error:?string}  error: 'unreadable' | 'future';
 *         date 'Y-m-d' and time 'H:i:s' when ok
 */
function wcc_report_moment_check($date, $time): array
{
    $no = static fn(string $e): array => ['ok' => false, 'date' => null, 'time' => null, 'error' => $e];
    $d = is_string($date) ? trim($date) : '';
    $t = is_string($time) ? trim($time) : '';
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $dm) !== 1 || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])
        || (int)$dm[1] < 1970) {
        return $no('unreadable');
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $tm) !== 1
        || (int)$tm[1] > 23 || (int)$tm[2] > 59 || (int)($tm[3] ?? 0) > 59) {
        return $no('unreadable');
    }
    $time = sprintf('%02d:%02d:%02d', (int)$tm[1], (int)$tm[2], (int)($tm[3] ?? 0));
    $ts = strtotime($d . ' ' . $time);
    if ($ts === false) {
        return $no('unreadable');
    }
    if ($ts > time() + 300) {
        return $no('future');
    }
    return ['ok' => true, 'date' => $d, 'time' => $time, 'error' => null];
}

/** The i18n key of a wcc_report_moment_check() refusal. */
function wcc_report_moment_message_key(string $error): string
{
    return $error === 'future' ? 'ticket.report_time_future' : 'ticket.report_time_unreadable';
}

/** The report moment as a Unix timestamp, or null when the ticket carries no readable report date. */
function wcc_ticket_reported_ts(?string $reportDate, ?string $reportTime): ?int
{
    $d = trim((string)$reportDate);
    if ($d === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || str_starts_with($d, '0000')) {
        return null;
    }
    $t = trim((string)$reportTime);
    if ($t === '' || preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $t) !== 1) {
        $t = '00:00:00';
    }
    $ts = strtotime($d . ' ' . $t);
    return $ts === false ? null : $ts;
}

/** The report moment truncated to the minute, as 'Y-m-d H:i' (what a refusal quotes), or null. */
function wcc_ticket_reported_label(?string $reportDate, ?string $reportTime): ?string
{
    $ts = wcc_ticket_reported_ts($reportDate, $reportTime);
    return $ts === null ? null : date('Y-m-d H:i', $ts);
}

/**
 * True when $start (any strtotime-readable value) lies in an earlier minute than the report.
 * False when the ticket has no readable report moment: there is nothing to compare with, and the window rule
 * (inc/action_window.php) still applies.
 */
function wcc_action_starts_before_report(string $start, ?string $reportDate, ?string $reportTime): bool
{
    $rep = wcc_ticket_reported_ts($reportDate, $reportTime);
    $s = strtotime(trim($start));
    if ($rep === null || $s === false) {
        return false;
    }
    return intdiv($s, 60) < intdiv($rep, 60);
}

/**
 * OP-69 (David 2026-10-22, "Yes, refuse empty"): what was reported - the fault description - as it is stored, trimmed,
 * or null when there is none: missing, blank, only spaces, or not text at all. Every door that creates a ticket refuses
 * a null with 422 (register.php's handler, REST v1 POST, Quick Resolve, the one-pass form); before, the first three
 * stored an empty report.
 */
function wcc_ticket_fault_desc(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $v = trim($value);
    return $v === '' ? null : $v;
}
