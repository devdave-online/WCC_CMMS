<?php
/**
 * The time window of a piece of work on a ticket - one rule for every door that records one:
 * api/submit_takeover.php (the takeover form), api/submit_stage1.php (one-pass workflow) and
 * REST v1 POST /ticket-actions.
 *
 * Both times must be readable, the end may not come before the start, and neither may lie in the
 * future (five minutes of grace for clock skew between a phone and the server). Refused, never
 * clamped: a clamp would file a wrong window as a correct one and the KPIs would count it
 * (see the labour rule in inc/kpi.php, which drops inverted rows rather than reporting them).
 *
 * Until 2026-10-12 only the one-pass endpoint checked this. The takeover form - the main door for
 * wrench time - stored whatever arrived: an end before the start, a NULL end, a time tomorrow.
 *
 * @return array{ok:bool, start:?string, end:?string, error:?string}
 *         error: 'unreadable' | 'backwards' | 'future'; start/end as 'Y-m-d H:i:s' when ok
 */
function wcc_action_window($start, $end): array
{
    $s = is_scalar($start) ? strtotime(trim((string)$start)) : false;
    $e = is_scalar($end) ? strtotime(trim((string)$end)) : false;
    if ($s === false || $e === false || trim((string)$start) === '' || trim((string)$end) === '') {
        return ['ok' => false, 'start' => null, 'end' => null, 'error' => 'unreadable'];
    }
    if ($e < $s) {
        return ['ok' => false, 'start' => null, 'end' => null, 'error' => 'backwards'];
    }
    if ($s > time() + 300 || $e > time() + 300) {
        return ['ok' => false, 'start' => null, 'end' => null, 'error' => 'future'];
    }
    return ['ok' => true, 'start' => date('Y-m-d H:i:s', $s), 'end' => date('Y-m-d H:i:s', $e), 'error' => null];
}

/** The i18n key that explains a refused window to the person who typed it. */
function wcc_action_window_message_key(string $error): string
{
    return ['unreadable' => 'ticket.times_unreadable', 'backwards' => 'ticket.times_backwards',
            'future' => 'ticket.times_future'][$error] ?? 'ticket.times_unreadable';
}
