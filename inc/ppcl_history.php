<?php
/**
 * PPCL - what happened with a value that was not OK (OP-112, David 2026-12-24): read outside its limits, sent to an
 * engineer, approved or rejected (by whom, with the reason), corrected to which value, and when.
 *
 * The server keeps it and nobody sends it:
 *   - the approval queue already stores every request and decision (ppcl_s_override_requests);
 *   - an approval given on the operator's device, and the readings that were typed over, were lost. The run's draft now
 *     keeps them under "trail", written only here, from what the server judged itself. A request body is never read for it;
 *   - registering puts both together into the record: parameterResults[].history (and the same in setResults).
 * A record from before that shows what it has: its approval and the rejections before it.
 *
 * trail:   draft['trail']["setId|paramId"] = ['r' => readings, 'a' => approvals on the device, 'more' => readings not kept]
 *          a reading: at, value, status, direction, min, max, unit, again, settled
 * history: a list in the order things happened, each
 *          event   reading | request | approve | reject | expire | withdraw
 *          at      ISO time of the server; value as it was read; unit
 *          reading: status PASS | FAIL | N/A, direction, min, max, again (true: measured again after its set was closed)
 *          others:  requestId (queue), byUserId, byName, reason (withdraw: a code, ppcl_ovq_why_text()), note, via (device | queue)
 *
 * Values are autosaved while they are typed, so a value counts once it stood PPCL_HIST_SETTLE seconds or was used (its set
 * completed, an engineer asked). "1" on the way to "12" is not a reading.
 *
 * Pure functions: no output, no headers.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_override.php';

const PPCL_HIST_SETTLE = 10;   /* seconds */
const PPCL_HIST_MAX    = 40;   /* readings kept per value; beyond it only their number */

/* ============================================================== in the run */

/**
 * Note what a set's stored readings are now. $settle: they are being used, so they count at once. $only: this parameter
 * alone. $again: it was measured again on purpose, which is noted even when the same number came out.
 * @param array<string,mixed> $draft
 * @param array<string,mixed> $proc
 * @param array<string,mixed> $set
 * @return array<string,mixed> the draft
 */
function ppcl_hist_observe(array $draft, array $proc, array $set, bool $settle = false, ?string $only = null, bool $again = false): array
{
    $sid = (string)$set['id'];
    $readings = $draft['sets'][$sid]['readings'] ?? [];
    $trail = is_array($draft['trail'] ?? null) ? $draft['trail'] : [];
    $now = time();
    foreach (ppcl_exe_effective($proc, (string)($draft['lineId'] ?? ''), $set) as $p) {
        $pid = (string)$p['id'];
        if ($only !== null && $only !== $pid) { continue; }
        $j = ppcl_exe_judge($p, is_array($readings[$pid] ?? null) ? $readings[$pid] : []);
        if ($j['errors'] !== [] && $j['status'] !== 'N/A') { continue; }   /* not a reading (yet) */
        $key = $sid . '|' . $pid;
        $t = is_array($trail[$key] ?? null) ? $trail[$key] : ['r' => [], 'a' => []];
        $list = array_values((array)($t['r'] ?? []));
        $same = static function (array $list) use ($j): bool {
            $l = $list === [] ? null : $list[count($list) - 1];
            return $l !== null && $l['value'] === $j['display'] && $l['status'] === $j['status'];
        };
        if (!$again && !$same($list) && $list !== []) {
            $i = count($list) - 1;
            if (empty($list[$i]['settled'])) {
                if ($now - (int)strtotime((string)$list[$i]['at']) >= PPCL_HIST_SETTLE) { $list[$i]['settled'] = true; }
                else { array_pop($list); }   /* it was only being typed */
            }
        }
        if (!$again && $same($list)) {
            if ($settle) { $list[count($list) - 1]['settled'] = true; }
        } elseif ($list !== [] || $j['status'] === 'FAIL') {   /* a value that was never out has no history */
            $row = ['at' => date('c', $now), 'value' => $j['display'], 'status' => $j['status'], 'direction' => $j['oos'], 'min' => $p['min'], 'max' => $p['max'],
                    'unit' => (string)$p['unit'], 'again' => $again, 'settled' => $settle];
            if (count($list) >= PPCL_HIST_MAX) {
                $list[count($list) - 1] = $row;
                $t['more'] = (int)($t['more'] ?? 0) + 1;
            } else {
                $list[] = $row;
            }
        }
        if ($list === [] && empty($t['a'])) { unset($trail[$key]); continue; }
        $t['r'] = $list;
        $trail[$key] = $t;
    }
    $draft['trail'] = $trail;
    return $draft;
}

/**
 * Note an engineer's approval given on the operator's device (the queue keeps its own).
 * @param array<string,mixed> $draft
 * @param array{id:string, username:string, displayName:string} $by
 * @return array<string,mixed> the draft
 */
function ppcl_hist_approved(array $draft, string $setId, string $paramId, string $display, string $unit, array $by, string $reason): array
{
    $trail = is_array($draft['trail'] ?? null) ? $draft['trail'] : [];
    $t = is_array($trail[$setId . '|' . $paramId] ?? null) ? $trail[$setId . '|' . $paramId] : ['r' => []];
    $t['a'] = array_values((array)($t['a'] ?? []));
    $t['a'][] = ['at' => date('c'), 'value' => $display, 'unit' => $unit, 'byUserId' => $by['id'],
                 'byName' => $by['displayName'] !== '' ? $by['displayName'] : $by['username'], 'reason' => $reason];
    $trail[$setId . '|' . $paramId] = $t;
    $draft['trail'] = $trail;
    return $draft;
}

/* ============================================================== put together */

/**
 * The queue's requests of a person's run, oldest first, by "setId|paramId". Counted back from the database's own clock, so
 * a request of the run before this one never counts as this one's. A run thrown away took its requests with it.
 * @return array<string,list<array<string,mixed>>>
 */
function ppcl_hist_requests(PDO $pdo, int $userId, string $processId, string $lineId, int $since): array
{
    if ($userId <= 0) { return []; }
    require_once __DIR__ . '/ppcl_override_queue.php';
    $out = [];
    foreach (ppcl_ovq_select($pdo, "r.requester_id = ? AND r.process_id = ? AND r.line_id = ? AND r.requested_at >= NOW() - INTERVAL ? SECOND
                                    AND NOT (r.status = 'withdrawn' AND COALESCE(r.withdraw_reason, '') = 'discarded')",
                 'r.request_id ASC', [$userId, $processId, $lineId, max(0, time() - $since) + 1]) as $r) {
        $out[$r['set_id'] . '|' . $r['param_id']][] = $r;
    }
    return $out;
}

/**
 * Since when a checklist registered in one call (the device API) may have asked engineers: the last day, or since the
 * start it names when that is earlier, but never before this person's previous record of the same configuration and line.
 * The start a device sends can therefore not hide a rejection.
 */
function ppcl_hist_since_api(PDO $pdo, int $userId, string $processId, string $lineId, int $startTs): int
{
    $since = min($startTs, time() - 86400);
    $st = $pdo->prepare("SELECT created_at FROM ppcl_s_records WHERE process_id = ? AND production_line_id = ? AND created_at >= ?
                            AND JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.registeredByUserId')) = ?
                          ORDER BY created_at DESC LIMIT 1");
    $st->execute([$processId, $lineId, date('c', $since), (string)$userId]);
    $last = strtotime((string)$st->fetchColumn());
    return $last !== false ? max($since, $last + 1) : $since;
}

/** "1.5;2" as an approval binds it -> "1.5; 2" as it is shown. */
function ppcl_hist_show(string $value): string
{
    return implode('; ', explode(';', $value));
}

/**
 * One value's history from everything the server has.
 * @param array<string,mixed> $trail     the run's trail of this value
 * @param list<array<string,mixed>> $requests its rows of the queue, oldest first
 * @param array<string,mixed>|null $ov   the approval the record carries (limitOverride)
 * @param array<string,mixed>|null $final the reading as registered: value, status, direction, min, max, unit
 * @return list<array<string,mixed>>
 */
function ppcl_hist_build(array $trail, array $requests, ?array $ov, ?array $final): array
{
    $ts = static fn(mixed $v): int => is_string($v) && $v !== '' ? (int)strtotime($v) : 0;
    $ev = [];
    $add = static function (int $at, int $a, int $b, array $e) use (&$ev): void {
        $ev[] = ['k' => [$at, $a, $b, count($ev)], 'e' => ['event' => $e['event'], 'at' => $at > 0 ? date('c', $at) : ''] + $e];
    };
    $reading = static function (int $at, array $r) use ($add): void {
        $add($at, 0, 0, ['event' => 'reading', 'value' => (string)$r['value'], 'unit' => (string)($r['unit'] ?? ''), 'status' => (string)$r['status'],
            'direction' => $r['direction'] ?? null, 'min' => $r['min'] ?? null, 'max' => $r['max'] ?? null, 'again' => !empty($r['again'])]);
    };
    $has = static function (string $value, int $until) use (&$ev): bool {   /* a minute: the database may run on another clock */
        foreach ($ev as $x) { if ($x['e']['event'] === 'reading' && $x['e']['value'] === $value && $x['k'][0] <= $until + 60) { return true; } }
        return false;
    };
    foreach ((array)($trail['r'] ?? []) as $r) {
        if (empty($r['settled']) && time() - $ts($r['at']) < PPCL_HIST_SETTLE) { continue; }
        $reading($ts($r['at']), $r);
    }
    foreach ($requests as $q) {
        $id = (int)$q['request_id'];
        $value = (string)$q['value_display'];
        $unit = (string)$q['unit'];
        $asked = $ts((string)$q['requested_at']);
        if (!$has($value, $asked)) {
            $n = static fn(mixed $v): int|float|null => is_numeric($v) ? $v + 0 : null;
            $reading($asked, ['value' => $value, 'unit' => $unit, 'status' => 'FAIL', 'direction' => (string)$q['direction'], 'min' => $n($q['limit_min']), 'max' => $n($q['limit_max'])]);
        }
        $base = ['value' => $value, 'unit' => $unit, 'requestId' => $id];
        $add($asked, $id, 1, ['event' => 'request', 'byUserId' => (string)$q['requester_id'], 'byName' => (string)($q['requester_name'] ?? ''), 'note' => (string)($q['note'] ?? '')] + $base);
        $decision = ['byUserId' => (string)($q['decided_by'] ?? ''), 'byName' => (string)($q['decider_name'] ?? ''), 'reason' => (string)($q['decision_reason'] ?? ''), 'via' => 'queue'];
        match ((string)$q['status']) {
            'approved'  => $add($ts($q['decided_at']), $id, 2, ['event' => 'approve'] + $decision + $base),
            'rejected'  => $add($ts($q['decided_at']), $id, 2, ['event' => 'reject'] + $decision + $base),
            'expired'   => $add($ts($q['expires_at']), $id, 2, ['event' => 'expire'] + $base),
            'withdrawn' => $add($ts($q['withdrawn_at']), $id, 2, ['event' => 'withdraw', 'byUserId' => (string)($q['withdrawn_by'] ?? ''), 'byName' => (string)($q['withdrawer_name'] ?? ''),
                                 'reason' => (string)($q['withdraw_reason'] ?? '')] + $base),
            default     => null,
        };
    }
    foreach ((array)($trail['a'] ?? []) as $a) {
        $add($ts($a['at']), PHP_INT_MAX, 0, ['event' => 'approve', 'value' => (string)$a['value'], 'unit' => (string)$a['unit'], 'byUserId' => (string)$a['byUserId'],
            'byName' => (string)$a['byName'], 'reason' => (string)$a['reason'], 'via' => 'device']);
    }
    if ($ov !== null) {   /* what only the approval itself tells: an old record, a device's submission, an approval from before the run */
        $str = static fn(mixed $v): string => is_scalar($v) ? (string)$v : '';
        $value = ppcl_hist_show($str($ov['value'] ?? null));
        $at = $ts($ov['approvedAt'] ?? null);
        $name = $str($ov['approvedByDisplayName'] ?? null) !== '' ? $str($ov['approvedByDisplayName'] ?? null) : $str($ov['approvedByUsername'] ?? null);
        $rejected = array_filter((array)($ov['earlierRejections'] ?? []), 'is_array');
        $first = array_filter(array_merge([$at], array_map(static fn(array $r): int => $ts($r['at'] ?? null), $rejected)));
        if ($value !== '' && !$has($value, $at)) {
            $reading($first === [] ? 0 : min($first), ['value' => $value, 'unit' => $str($ov['unit'] ?? null), 'status' => 'FAIL', 'direction' => $ov['direction'] ?? null,
                'min' => $ov['min'] ?? null, 'max' => $ov['max'] ?? null]);
        }
        $known = array_column(array_column($ev, 'e'), 'requestId');
        foreach ($rejected as $r) {
            if (in_array((int)($r['requestId'] ?? 0), $known, true)) { continue; }
            $add($ts($r['at'] ?? null), (int)($r['requestId'] ?? 0), 2, ['event' => 'reject', 'value' => $value, 'unit' => $str($ov['unit'] ?? null), 'byUserId' => $str($r['byUserId'] ?? null),
                'byName' => $str($r['byName'] ?? null) !== '' ? $str($r['byName'] ?? null) : $str($r['byUsername'] ?? null), 'reason' => $str($r['reason'] ?? null)]);
        }
        $there = array_filter($ev, static fn(array $x): bool => $x['e']['event'] === 'approve' && $x['e']['value'] === $value && (string)$x['e']['byUserId'] === $str($ov['approvedByUserId'] ?? null));
        if ($there === []) {
            $add($at, PHP_INT_MAX, 0, ['event' => 'approve', 'value' => $value, 'unit' => $str($ov['unit'] ?? null), 'byUserId' => $str($ov['approvedByUserId'] ?? null), 'byName' => $name,
                'reason' => $str($ov['reason'] ?? null)]);
        }
    }
    usort($ev, static fn(array $a, array $b): int => $a['k'] <=> $b['k']);
    if ($final !== null && ($ev !== [] || $final['status'] === 'FAIL')) {   /* the value the record carries closes the story */
        $last = null;
        foreach ($ev as $x) { if ($x['e']['event'] === 'reading') { $last = $x['e']; } }
        if ($last === null || $last['value'] !== (string)$final['value'] || $last['status'] !== $final['status']) { $reading(time(), $final); }
    }
    return array_column($ev, 'e');
}

/**
 * The histories of a run as it stands, by "setId|paramId".
 * @param array<string,mixed> $draft
 * @return array<string,list<array<string,mixed>>>
 */
function ppcl_hist_run(PDO $pdo, array $actor, array $draft): array
{
    $since = strtotime((string)($draft['startedAt'] ?? ''));
    $rows = $since === false ? [] : ppcl_hist_requests($pdo, (int)($actor['userId'] ?? 0), (string)($draft['processId'] ?? ''), (string)($draft['lineId'] ?? ''), $since);
    $trail = is_array($draft['trail'] ?? null) ? $draft['trail'] : [];
    $out = [];
    foreach (array_unique(array_merge(array_keys($trail), array_keys($rows))) as $key) {
        $h = ppcl_hist_build(is_array($trail[$key] ?? null) ? $trail[$key] : [], $rows[$key] ?? [], null, null);
        if ($h !== []) { $out[(string)$key] = $h; }
    }
    return $out;
}

/**
 * Every result of a run that is being registered, with the history of a value that was ever not OK.
 * @param array<string,mixed> $draft
 * @param list<array<string,mixed>> $sets ppcl_exe_evaluate_all()['sets']
 * @return list<array<string,mixed>> the same, results with "history" where there is one, and "historyMore" when readings were not kept
 */
function ppcl_hist_into_results(PDO $pdo, array $actor, string $processId, string $lineId, array $draft, array $sets, int $startTs): array
{
    $uid = (int)($actor['userId'] ?? 0);
    $since = strtotime((string)($draft['startedAt'] ?? ''));
    if ($since === false) { $since = ppcl_hist_since_api($pdo, $uid, $processId, $lineId, $startTs); }
    $rows = ppcl_hist_requests($pdo, $uid, $processId, $lineId, $since);
    foreach ($sets as $i => $s) {
        foreach ($s['eval']['results'] as $k => $r) {
            $key = $r['setId'] . '|' . $r['paramId'];
            $trail = is_array($draft['trail'][$key] ?? null) ? $draft['trail'][$key] : [];
            $dir = $r['type'] === 'number' && $r['status'] === 'FAIL' ? ($r['limitOverride']['direction'] ?? null) : null;
            $h = ppcl_hist_build($trail, $rows[$key] ?? [], $r['limitOverride'], ['value' => (string)$r['display'], 'status' => $r['status'],
                'direction' => $dir, 'min' => $r['min'], 'max' => $r['max'], 'unit' => (string)$r['unit']]);
            if ($h === []) { continue; }
            $sets[$i]['eval']['results'][$k]['history'] = $h;
            if ((int)($trail['more'] ?? 0) > 0) { $sets[$i]['eval']['results'][$k]['historyMore'] = (int)$trail['more']; }
        }
    }
    return $sets;
}

/* ============================================================== shown */

/**
 * The history a stored result carries, or for a record from before OP-112 what its approval tells.
 * @param array<string,mixed> $result a parameterResults entry
 * @param array<string,mixed>|null $ov its approval (ppcl_record_override())
 * @return list<array<string,mixed>>
 */
function ppcl_hist_of_result(array $result, ?array $ov): array
{
    if (is_array($result['history'] ?? null)) { return array_values(array_filter($result['history'], 'is_array')); }
    if ($ov === null) { return []; }
    $ov += ['unit' => $result['unit'] ?? ''];
    foreach (['min', 'max'] as $k) { $ov[$k] = is_numeric($ov[$k] ?? null) ? $ov[$k] : ($result[$k] ?? null); }
    if (!is_scalar($ov['value'] ?? null) || (string)$ov['value'] === '') { $ov['value'] = is_scalar($result['value'] ?? null) ? (string)$result['value'] : ''; }
    return ppcl_hist_build([], [], $ov, null);
}

/**
 * A history as lines to show, in the reader's language: plain text, not escaped.
 * @param list<array<string,mixed>> $history
 * @return list<array{event:string, kind:string, at:string, text:string, extra:string}> kind: is-err | is-ok | is-warn | ''
 */
function ppcl_hist_lines(array $history): array
{
    $s = static fn(array $e, string $k): string => is_scalar($e[$k] ?? null) ? trim((string)$e[$k]) : '';
    $out = [];
    $before = false;
    foreach ($history as $e) {
        $v = $s($e, 'value');
        $value = match ($v) { 'Yes' => __('ppcl.execute.yes'), 'No' => __('ppcl.execute.no'), default => trim($v . ' ' . $s($e, 'unit')) };
        $who = $s($e, 'byName') !== '' ? $s($e, 'byName') : '—';
        $extra = '';
        $kind = '';
        switch ($s($e, 'event')) {
            case 'reading':
                $st = $s($e, 'status');
                if ($v === '') { $text = __('ppcl.hist.cleared'); }
                elseif ($st === 'FAIL') {
                    $kind = 'is-err';
                    $text = __(!empty($e['again']) ? 'ppcl.hist.again_bad' : ($before ? 'ppcl.hist.changed_bad' : 'ppcl.hist.bad'), ['value' => $value]);
                    $min = is_numeric($e['min'] ?? null) ? ppcl_approval_value($e['min']) : null;
                    $max = is_numeric($e['max'] ?? null) ? ppcl_approval_value($e['max']) : null;
                    if ($min !== null && $max !== null) { $extra = __('ppcl.ovq.limits', ['min' => $min, 'max' => $max]); }
                    elseif ($min !== null) { $extra = __('ppcl.ovq.limit_min', ['min' => $min]); }
                    elseif ($max !== null) { $extra = __('ppcl.ovq.limit_max', ['max' => $max]); }
                } else {
                    $kind = 'is-ok';
                    $text = __(!empty($e['again']) ? 'ppcl.hist.again_ok' : 'ppcl.hist.corrected', ['value' => $value]);
                }
                $before = true;
                break;
            case 'request':
                $kind = 'is-warn';
                $text = __('ppcl.hist.sent', ['value' => $value]);
                if ($s($e, 'note') !== '') { $extra = __('ppcl.hist.note', ['note' => $s($e, 'note')]); }
                break;
            case 'approve':
            case 'reject':
                $ok = $s($e, 'event') === 'approve';
                $kind = $ok ? 'is-ok' : 'is-err';
                $text = __($ok ? 'ppcl.hist.approved' : 'ppcl.hist.rejected', ['value' => $value, 'name' => $who]);
                if ($s($e, 'reason') !== '') { $extra = __('ppcl.hist.reason', ['reason' => $s($e, 'reason')]); }
                break;
            case 'expire':
                $text = __('ppcl.hist.expired', ['value' => $value]);
                break;
            case 'withdraw':
                require_once __DIR__ . '/ppcl_override_queue.php';
                $text = __('ppcl.hist.withdrawn', ['value' => $value, 'why' => ppcl_ovq_why_text($s($e, 'reason'))]);
                break;
            default:
                continue 2;
        }
        $t = $s($e, 'at') !== '' ? strtotime($s($e, 'at')) : false;
        $out[] = ['event' => $s($e, 'event'), 'kind' => $kind, 'at' => $t !== false ? wcc_date('j M Y, H:i', $t) : '', 'text' => $text, 'extra' => $extra];
    }
    return $out;
}

/** The lines as a list, escaped. '' when there is nothing. @param list<array<string,mixed>> $history */
function ppcl_hist_html(array $history, int $more = 0): string
{
    $lines = ppcl_hist_lines($history);
    if ($lines === []) { return ''; }
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $o = '<ol class="ppcl-hist">';
    foreach ($lines as $l) {
        $o .= '<li class="' . $l['kind'] . '" data-event="' . $h($l['event']) . '"><span class="ppcl-hist-text">' . $h($l['text']) . '</span>'
            . ($l['extra'] !== '' ? ' <span class="ppcl-hist-extra">' . $h($l['extra']) . '</span>' : '')
            . ($l['at'] !== '' ? ' <span class="ppcl-hist-at">' . $h($l['at']) . '</span>' : '') . '</li>';
    }
    $o .= '</ol>';
    return $o . ($more > 0 ? '<p class="pcm-empty">' . $h(__n('ppcl.hist.more', $more)) . '</p>' : '');
}
