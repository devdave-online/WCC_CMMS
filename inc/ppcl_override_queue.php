<?php
/**
 * PPCL out-of-limit approvals that wait for an engineer (X-10, David's grill answers 2026-10-22 and 2026-10-28).
 *
 * An operator whose reading is outside its limits asks for an approval instead of handing their device to an engineer.
 * The run goes on; only registering the record waits until every request is decided (Q1). The engineer decides from
 * their own phone (api/companion/ppcl_approvals.php) or the queue page (_ppcl/approvals.php). The password window on
 * the operator's device stays as a fallback, under the same rules (Q3, Q11).
 *
 *   ppcl_ovq_shift_end($pdo, $ts)                  when a request / approval given at $ts stops being valid
 *   ppcl_ovq_raise($pdo, $actor, $proc, $line, $set, $need, $note)   ask
 *   ppcl_ovq_decide($pdo, $requestId, $deciderId, $approve, $reason, $signature)   approve or reject
 *   ppcl_ovq_withdraw($pdo, $requestId, $byId, $reason, $auto)       take it back
 *   ppcl_ovq_expire_due($pdo)                      pending past their end -> expired
 *   ppcl_ovq_merge_draft($pdo, $actor, $proc, $lineId, $draft)       approved requests into a run, as approvals
 *   ppcl_ovq_rejecters($pdo, ...)                  who already rejected this value (the fallback may not be them)
 *
 * The rules, each from David's answers:
 *   - only a person asks - never a module API key (Q6); one waiting request per value of a run;
 *   - valid until the end of the shift it was raised in, 12 hours when no shift can be told (Q2, Q10);
 *   - Engineers and Admins approve (ppcl.override.approve, migration 0081) - never their own request (also a CHECK);
 *   - a rejection needs its reason; the same value may be asked once more, of a different engineer, who sees the first
 *     rejection (Q4); after that it is re-measured or discarded (Q12);
 *   - a set that must be signed needs the engineer's drawing on approval (Q7);
 *   - the operator or a supervisor (ppcl.audit.view) withdraws; a request withdraws itself on re-measure, discard or a
 *     changed configuration (Q14, Q15, Q16).
 * An approval is the same signed token the password window gives (inc/ppcl_override.php), with the shift end in it:
 * registration checks it exactly as before. It is kept in this table, never written into the operator's autosaved run.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_override.php';

const PPCL_OVQ_FALLBACK_TTL = 43200;   /* 12 h when the shift cannot be told (Q10) */
const PPCL_OVQ_ESCALATE_AFTER = 1800;  /* nobody answered in 30 minutes: every approver is rung (Q5) */
const PPCL_OVQ_REASON_MAX = 200;       /* a decision's reason: an approval's goes into the record, as on the device (200) */

/** When something raised at $at stops being valid: the end of its PPR shift, or 12 hours later. A timestamp. */
function ppcl_ovq_shift_end(PDO $pdo, int $at): int
{
    try {
        require_once __DIR__ . '/ppr_core.php';
        require_once __DIR__ . '/ppr_analytics.php';
        $shifts = ppr_analytics_shifts($pdo);
        if ($shifts !== []) {
            $cur = ppr_analytics_current_shift($shifts, $at);
            if ($cur['running']) {
                $end = ppr_shift_countdown($pdo, $cur['shiftId'], $cur['businessDate'])['shiftEndAt'];
                if ($end !== null && strtotime($end) > $at) {
                    return (int)strtotime($end);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[WCC ppcl queue] shift end: ' . $e->getMessage());
    }
    return $at + PPCL_OVQ_FALLBACK_TTL;
}

/** A CMMS account's permissions, by key. @return array<string,bool> */
function ppcl_ovq_perms(PDO $pdo, int $uid): array
{
    $st = $pdo->prepare("SELECT role_level, permissions_json, status FROM users WHERE user_id = ?");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || strtolower((string)$u['status']) !== 'active') {
        return [];
    }
    require_once __DIR__ . '/../rbac.php';
    return wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
}

/** One request, locked for the rest of the transaction when $lock. @return array<string,mixed>|null */
function ppcl_ovq_get(PDO $pdo, int $id, bool $lock = false): ?array
{
    $st = $pdo->prepare('SELECT * FROM ppcl_s_override_requests WHERE request_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Q13 (David 2026-10-28): the earlier rejections of a value an engineer then approved - who, when, why - so the record,
 * its page and the export show them beside the approval. Oldest first.
 * @return list<array{byUserId:string, byUsername:string, byName:string, at:string, reason:string, requestId:int}>
 */
function ppcl_ovq_rejections(PDO $pdo, int $requesterId, string $processId, string $lineId, string $setId, string $paramId, string $value): array
{
    if ($requesterId <= 0) { return []; }
    $st = $pdo->prepare("SELECT r.request_id, r.decided_by, r.decided_at, r.decision_reason, u.username, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) AS name
                           FROM ppcl_s_override_requests r LEFT JOIN users u ON u.user_id = r.decided_by
                          WHERE r.requester_id = ? AND r.process_id = ? AND r.line_id = ? AND r.set_id = ? AND r.param_id = ? AND r.value = ? AND r.status = 'rejected'
                          ORDER BY r.decided_at, r.request_id");
    $st->execute([$requesterId, $processId, $lineId, $setId, $paramId, ppcl_approval_value($value)]);
    return array_map(static fn(array $r): array => [
        'byUserId' => (string)$r['decided_by'], 'byUsername' => (string)($r['username'] ?? ''), 'byName' => (string)($r['name'] ?? ''),
        'at' => $r['decided_at'] !== null ? date('c', (int)strtotime((string)$r['decided_at'])) : '', 'reason' => (string)($r['decision_reason'] ?? ''),
        'requestId' => (int)$r['request_id'],
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** The engineers who rejected this value of this run (Q4, Q11: the next ask, on either path, is someone else). @return list<int> */
function ppcl_ovq_rejecters(PDO $pdo, int $requesterId, string $processId, string $lineId, string $setId, string $paramId, string $value): array
{
    $st = $pdo->prepare("SELECT decided_by FROM ppcl_s_override_requests WHERE requester_id = ? AND process_id = ? AND line_id = ? AND set_id = ?
                           AND param_id = ? AND value = ? AND status = 'rejected' AND decided_by IS NOT NULL");
    $st->execute([$requesterId, $processId, $lineId, $setId, $paramId, $value]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Ask an engineer to approve one out-of-limit value of the caller's run. $need is the value as the run's evaluation
 * reports it (ppcl_exe_evaluate_set()['needApproval'] entry, with approvalValue). Refused: a module API key, a value
 * that already waits, a value asked twice and rejected twice.
 * @param array<string,mixed> $actor  the PPCL actor (id, userId, authType, ...)
 * @return array{ok:bool, error:string, code:int, request:?array<string,mixed>}
 */
function ppcl_ovq_raise(PDO $pdo, array $actor, array $proc, array $line, array $set, array $need, string $note = ''): array
{
    $fail = static fn(string $e, int $code): array => ['ok' => false, 'error' => $e, 'code' => $code, 'request' => null];
    $uid = (int)($actor['userId'] ?? 0);
    if ($uid <= 0 || ($actor['authType'] ?? '') === 'api_key') {
        return $fail('not_a_person', 403);
    }
    $value = ppcl_approval_value((string)($need['approvalValue'] ?? ''));   /* as the approval token binds it */
    if ($value === '' || (string)($need['paramId'] ?? '') === '') {
        return $fail('not_out_of_limit', 422);
    }
    $note = trim($note);
    if (mb_strlen($note) > 500) {
        return $fail('note_too_long', 422);
    }
    $key = [$uid, (string)$proc['id'], (string)$line['id'], (string)$set['id'], (string)$need['paramId']];
    ppcl_ovq_expire_due($pdo);   /* before the transaction: a refused ask must not roll the expiry back */
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE')->execute([$uid]);   /* one ask at a time per person */
        $st =$pdo->prepare("SELECT * FROM ppcl_s_override_requests WHERE requester_id = ? AND process_id = ? AND line_id = ? AND set_id = ? AND param_id = ?
                              ORDER BY request_id DESC");
        $st->execute($key);
        $prior = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($prior as $p) {
            if ($p['status'] === 'pending') {
                if ($p['value'] === $value) {
                    if ($own) { $pdo->rollBack(); }
                    return $fail('already_waiting', 409);
                }
                /* a new value: the old one is no longer the reading (Q16: withdraws itself on re-measure) */
                ppcl_ovq_withdraw($pdo, (int)$p['request_id'], $uid, 'remeasured', true);
            }
        }
        $rejected = array_values(array_filter($prior, static fn(array $p): bool => $p['status'] === 'rejected' && $p['value'] === $value));
        if (count($rejected) >= 2) {
            if ($own) { $pdo->rollBack(); }
            return $fail('asked_twice', 409);
        }
        $attempt = $rejected === [] ? 1 : 2;
        $previous = $rejected === [] ? null : (int)$rejected[0]['request_id'];
        $expires = date('Y-m-d H:i:s', ppcl_ovq_shift_end($pdo, time()));
        $pdo->prepare('INSERT INTO ppcl_s_override_requests (requester_id, process_id, line_id, set_id, param_id, set_name, param_label, value, value_display,
                         limit_min, limit_max, unit, direction, must_sign, note, attempt, previous_request_id, expires_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([...$key, mb_substr((string)$set['name'], 0, 255), mb_substr((string)($need['label'] ?? ''), 0, 255), $value,
                       mb_substr((string)($need['value'] ?? $value), 0, 255),
                       isset($need['min']) ? (string)$need['min'] : null, isset($need['max']) ? (string)$need['max'] : null,
                       (string)($need['unit'] ?? ''), (string)($need['direction'] ?? ''), !empty($set['requireSignature']) ? 1 : 0,
                       $note !== '' ? $note : null, $attempt, $previous, $expires]);
        $id = (int)$pdo->lastInsertId();
        ppcl_ovq_audit($pdo, 'override.request', $id, $uid, ['attempt' => $attempt, 'note' => $note !== '' ? $note : null]);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    ppcl_ovq_ring($pdo, 'ppcl.override_requested', $id, $uid);
    return ['ok' => true, 'error' => '', 'code' => 201, 'request' => ppcl_ovq_get($pdo, $id)];
}

/**
 * An engineer decides a waiting request. Refused: no ppcl.override.approve, the operator's own request, one no longer
 * waiting (or past its end), a re-ask decided by the engineer who rejected it the first time, a decision without its
 * reason (an approval's goes into the record, as the device's does; a rejection's back to the operator), an approval
 * of a must-sign set without the engineer's drawing (a PNG data URL, as on the operator's device).
 * @return array{ok:bool, error:string, code:int, request:?array<string,mixed>}
 */
function ppcl_ovq_decide(PDO $pdo, int $requestId, int $deciderId, bool $approve, string $reason = '', mixed $signature = null): array
{
    $fail = static fn(string $e, int $code): array => ['ok' => false, 'error' => $e, 'code' => $code, 'request' => null];
    $perms = ppcl_ovq_perms($pdo, $deciderId);
    if (empty($perms['ppcl.override.approve'])) {
        return $fail('not_an_approver', 403);
    }
    $reason = trim($reason);
    if (mb_strlen($reason) > PPCL_OVQ_REASON_MAX) {
        return $fail('reason_too_long', 422);
    }
    require_once __DIR__ . '/ppcl_execute.php';   /* the drawing's rule and the approver's PPCL identity */
    ppcl_ovq_expire_due($pdo);   /* before the transaction: refusing the expired request must not roll its expiry back */
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $r = ppcl_ovq_get($pdo, $requestId, true);
        $refuse = match (true) {
            $r === null                                   => ['gone', 404],
            (int)$r['requester_id'] === $deciderId        => ['own_request', 403],
            $r['status'] !== 'pending'                    => [$r['status'] === 'expired' ? 'expired' : 'not_pending', 409],
            $r['previous_request_id'] !== null && in_array($deciderId, ppcl_ovq_rejecters($pdo, (int)$r['requester_id'], (string)$r['process_id'],
                (string)$r['line_id'], (string)$r['set_id'], (string)$r['param_id'], (string)$r['value']), true) => ['same_engineer', 409],
            $reason === ''                                => ['reason_needed', 422],
            default                                       => null,
        };
        $png = null;
        if ($refuse === null && $approve && (int)$r['must_sign'] === 1) {
            $sig = ppcl_exe_signature($signature);
            if (!$sig['ok']) { $refuse = ['bad_signature', 422]; }
            elseif ($sig['value'] === null) { $refuse = ['signature_needed', 422]; }
            else { $png = $sig['value']; }
        }
        if ($refuse !== null) {
            if ($own) { $pdo->rollBack(); }
            return $fail($refuse[0], $refuse[1]);
        }
        $token = null;
        if ($approve) {
            $who = ppcl_exe_actor($pdo, $deciderId);
            if ($who === null) {
                if ($own) { $pdo->rollBack(); }
                return $fail('not_an_approver', 403);
            }
            $token = ppcl_approval_issue($who, (string)(int)$r['requester_id'], (string)$r['process_id'], (string)$r['param_id'], (string)$r['value'],
                (int)strtotime((string)$r['expires_at']));
        }
        $pdo->prepare("UPDATE ppcl_s_override_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_reason = ?, signature = ?, token = ?
                        WHERE request_id = ? AND status = 'pending'")
            ->execute([$approve ? 'approved' : 'rejected', $deciderId, $reason !== '' ? $reason : null, $png, $token, $requestId]);
        ppcl_ovq_audit($pdo, $approve ? 'override.approve' : 'override.reject', $requestId, $deciderId, ['reason' => $reason, 'signed' => $png !== null]);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    $who = ppcl_ovq_select($pdo, 'r.request_id = ?', 'r.request_id', [$requestId])[0] ?? [];
    ppcl_ovq_ring($pdo, 'ppcl.override_decided', $requestId, $deciderId,
        ['engineer' => (string)($who['decider_name'] ?? ''), 'reason' => $reason]);
    return ['ok' => true, 'error' => '', 'code' => 200, 'request' => ppcl_ovq_get($pdo, $requestId)];
}

/**
 * Take a waiting request back: by the operator who asked or a supervisor (ppcl.audit.view) - or, $auto, by the system
 * when the value was re-measured, the run discarded or its configuration changed. $reason is a code the pages translate
 * (ppcl_ovq_why_text): operator, supervisor, remeasured, device, discarded, config, line_off.
 * @return array{ok:bool, error:string, code:int}
 */
function ppcl_ovq_withdraw(PDO $pdo, int $requestId, int $byId, string $reason = '', bool $auto = false, string $note = ''): array
{
    $note = mb_substr(trim($note), 0, 500);   /* the person's own words (the phone's "reason"), kept in the audit trail */
    $r = ppcl_ovq_get($pdo, $requestId, $pdo->inTransaction());
    if ($r === null) {
        return ['ok' => false, 'error' => 'gone', 'code' => 404];
    }
    if (!$auto && (int)$r['requester_id'] !== $byId && empty(ppcl_ovq_perms($pdo, $byId)['ppcl.audit.view'])) {
        return ['ok' => false, 'error' => 'not_yours', 'code' => 403];
    }
    if ($r['status'] !== 'pending') {
        return ['ok' => false, 'error' => 'not_pending', 'code' => 409];
    }
    $pdo->prepare("UPDATE ppcl_s_override_requests SET status = 'withdrawn', withdrawn_by = ?, withdrawn_at = NOW(), withdraw_reason = ?
                    WHERE request_id = ? AND status = 'pending'")
        ->execute([$byId > 0 ? $byId : null, mb_substr($reason !== '' ? $reason : ($auto ? 'auto' : 'withdrawn'), 0, 255), $requestId]);
    ppcl_ovq_audit($pdo, 'override.withdraw', $requestId, $byId, ['why' => $reason, 'auto' => $auto, 'note' => $note !== '' ? $note : null]);
    /* the operator is told when someone else - a supervisor, the system - took it back (Q14); never about their own act */
    if ($byId !== (int)$r['requester_id']) {
        $whyKey = ppcl_ovq_why_key($reason);
        ppcl_ovq_ring($pdo, 'ppcl.override_withdrawn', $requestId, $byId, ['why' => $whyKey !== null ? ['t' => $whyKey] : $reason]);
    }
    return ['ok' => true, 'error' => '', 'code' => 200];
}

/**
 * Q14 (David 2026-10-28): every waiting request of a configuration that changed ($scope 'process', reason 'config') or
 * of a line switched off or deleted ($scope 'line', reason 'line_off') is withdrawn - the value it asks about may no
 * longer be out of limits, or no longer be checked there; the operator is told why. $byUid: who changed it. Returns
 * how many were withdrawn. Never throws: the change itself is already stored.
 */
function ppcl_ovq_withdraw_scope(PDO $pdo, string $scope, string $id, int $byUid): int
{
    try {
        $col = $scope === 'line' ? 'line_id' : 'process_id';
        $st = $pdo->prepare("SELECT request_id FROM ppcl_s_override_requests WHERE $col = ? AND status = 'pending'");
        $st->execute([$id]);
        $n = 0;
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $rid) {
            $n += ppcl_ovq_withdraw($pdo, $rid, $byUid, $scope === 'line' ? 'line_off' : 'config', true)['ok'] ? 1 : 0;
        }
        return $n;
    } catch (Throwable $e) {
        error_log('[WCC ppcl queue] withdraw on ' . $scope . ' ' . $id . ': ' . $e->getMessage());
        return 0;
    }
}

/** Waiting requests past their end become 'expired' - audited, the operator told, each exactly once. Returns the ids that expired now. @return list<int> */
function ppcl_ovq_expire_due(PDO $pdo): array
{
    $ids = array_map('intval', $pdo->query("SELECT request_id FROM ppcl_s_override_requests WHERE status = 'pending' AND expires_at <= NOW()")->fetchAll(PDO::FETCH_COLUMN));
    $done = [];
    $up = $pdo->prepare("UPDATE ppcl_s_override_requests SET status = 'expired' WHERE request_id = ? AND status = 'pending' AND expires_at <= NOW()");
    foreach ($ids as $id) {
        $up->execute([$id]);
        if ($up->rowCount() !== 1) { continue; }   /* another request expired it meanwhile: told once, by that one */
        $done[] = $id;
        ppcl_ovq_audit($pdo, 'override.expire', $id, 0);
        ppcl_ovq_ring($pdo, 'ppcl.override_expired', $id, 0);
    }
    return $done;
}

/**
 * A run with its approved requests in it, as the approvals the run's evaluation reads: for every out-of-limit value
 * the run holds no valid approval for, the approved request for exactly that value (still within its shift) supplies
 * its token, and - when the engineer drew one - their drawing as that set's approver signature. Nothing else changes.
 * @param array<string,mixed> $actor  the PPCL actor whose run it is
 * @param array<string,mixed> $draft
 * @return array<string,mixed>
 */
function ppcl_ovq_merge_draft(PDO $pdo, array $actor, array $proc, string $lineId, array $draft): array
{
    $uid = (int)($actor['userId'] ?? 0);
    if ($uid <= 0) {
        return $draft;
    }
    $st = $pdo->prepare("SELECT r.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS decider_name, u.username AS decider_username
                           FROM ppcl_s_override_requests r LEFT JOIN users u ON u.user_id = r.decided_by
                          WHERE r.requester_id = ? AND r.process_id = ? AND r.line_id = ? AND r.status = 'approved' AND r.expires_at > NOW()
                          ORDER BY r.decided_at DESC");
    $st->execute([$uid, (string)$proc['id'], $lineId]);
    $approved = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($approved === []) {
        return $draft;
    }
    require_once __DIR__ . '/ppcl_execute.php';
    foreach ($proc['sets'] as $set) {
        $sid = (string)$set['id'];
        $sd = ppcl_exe_set_draft($draft, $sid);
        $readings = is_array($sd['readings'] ?? null) ? $sd['readings'] : [];
        $approvals = is_array($sd['approvals'] ?? null) ? $sd['approvals'] : [];
        $sigs = is_array($sd['approverSignatures'] ?? null) ? $sd['approverSignatures'] : [];
        $changed = false;
        foreach (ppcl_exe_effective($proc, $lineId, $set) as $p) {
            $j = ppcl_exe_judge($p, is_array($readings[$p['id']] ?? null) ? $readings[$p['id']] : []);
            if ($j['oos'] === null || $j['errors'] !== []) { continue; }
            $tok = (string)($approvals[$p['id']]['token'] ?? '');
            if ($tok !== '' && ppcl_exe_approval_valid($pdo, $tok, (string)$actor['id'], (string)$proc['id'], (string)$p['id'], (string)$j['approvalValue']) !== null) {
                continue;
            }
            foreach ($approved as $a) {
                if ($a['set_id'] !== $sid || $a['param_id'] !== (string)$p['id'] || $a['value'] !== ppcl_approval_value($j['approvalValue'])) { continue; }
                $approvals[$p['id']] = ['token' => (string)$a['token'], 'reason' => (string)($a['decision_reason'] ?? ''), 'value' => $a['value'],
                                        'by' => (string)$a['decided_by'], 'byName' => (string)$a['decider_name'], 'at' => date('c', (int)strtotime((string)$a['decided_at'])),
                                        'queueRequest' => (int)$a['request_id']];
                if (is_string($a['signature']) && $a['signature'] !== '' && ppcl_exe_sig_read($sigs[(string)$a['decided_by']] ?? null) === null) {
                    $sigs[(string)$a['decided_by']] = ['png' => $a['signature'], 'at' => date('c', (int)strtotime((string)$a['decided_at'])),
                        'userId' => (string)$a['decided_by'], 'username' => (string)$a['decider_username'], 'displayName' => (string)$a['decider_name']];
                }
                $changed = true;
                break;
            }
        }
        if ($changed) {
            $sd['approvals'] = $approvals;
            $sd['approverSignatures'] = $sigs;
            $sets = is_array($draft['sets'] ?? null) ? $draft['sets'] : [];
            $sets[$sid] = $sd;
            $draft['sets'] = $sets;
        }
    }
    return $draft;
}

/**
 * The latest request of every value of a person's run, whatever became of it, keyed "setId|paramId" - what the run page
 * shows beside each reading (waiting, rejected and why, ran out, withdrawn, approved). Only this run's: asked since it
 * started ($since, the draft's startedAt; null = all). @return array<string, array<string,mixed>>
 */
function ppcl_ovq_run_state(PDO $pdo, int $requesterId, string $processId, string $lineId, ?string $since = null): array
{
    ppcl_ovq_tick($pdo);
    $out = [];
    $ts = $since !== null && $since !== '' ? strtotime($since) : false;
    $where = 'r.requester_id = ? AND r.process_id = ? AND r.line_id = ?' . ($ts !== false ? ' AND r.requested_at >= ?' : '');
    $args = [$requesterId, $processId, $lineId];
    if ($ts !== false) { $args[] = date('Y-m-d H:i:s', $ts - 60); }
    foreach (ppcl_ovq_select($pdo, $where, 'r.request_id ASC', $args) as $r) {
        $out[$r['set_id'] . '|' . $r['param_id']] = $r;   /* ascending: the latest wins */
    }
    return $out;
}

/** The pending requests of a run's values, keyed "setId|paramId" (what may wait while the run goes on). @return array<string, array<string,mixed>> */
function ppcl_ovq_pending_for_run(PDO $pdo, int $requesterId, string $processId, string $lineId): array
{
    ppcl_ovq_tick($pdo);
    $st = $pdo->prepare("SELECT * FROM ppcl_s_override_requests WHERE requester_id = ? AND process_id = ? AND line_id = ? AND status = 'pending'");
    $st->execute([$requesterId, $processId, $lineId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['set_id'] . '|' . $r['param_id']] = $r;
    }
    return $out;
}

/**
 * Withdraw the waiting requests of a run whose value is no longer the reading - retyped to another number, or back
 * within its limits (Q16: "withdraws itself on re-measure"). Found 2026-10-28: retyping left the request with the
 * engineers, who could decide a value nobody had, and the operator was rung about it later; registering left it too.
 * An empty or unreadable field is not a measurement: the request stays (an autosave mid-typing must not withdraw it).
 * Called wherever a run's readings are stored (save, complete a set) and before registering. Returns how many.
 */
function ppcl_ovq_withdraw_stale(PDO $pdo, array $actor, array $proc, string $lineId, array $draft): int
{
    $uid = (int)($actor['userId'] ?? 0);
    if ($uid <= 0) {
        return 0;
    }
    $pending = ppcl_ovq_pending_for_run($pdo, $uid, (string)$proc['id'], $lineId);
    if ($pending === []) {
        return 0;
    }
    require_once __DIR__ . '/ppcl_execute.php';
    $n = 0;
    foreach ($proc['sets'] as $set) {
        $sd = ppcl_exe_set_draft($draft, (string)$set['id']);
        $readings = is_array($sd['readings'] ?? null) ? $sd['readings'] : [];
        foreach (ppcl_exe_effective($proc, $lineId, $set) as $p) {
            $r = $pending[(string)$set['id'] . '|' . (string)$p['id']] ?? null;
            if ($r === null) {
                continue;
            }
            $j = ppcl_exe_judge($p, is_array($readings[$p['id']] ?? null) ? $readings[$p['id']] : []);
            if ($j['status'] === 'N/A' || $j['errors'] !== []) {
                continue;   /* not a measurement */
            }
            if ($j['approvalValue'] !== null && (string)$j['approvalValue'] === (string)$r['value']) {
                continue;   /* still the reading that was asked about */
            }
            $n += ppcl_ovq_withdraw($pdo, (int)$r['request_id'], $uid, 'remeasured', true)['ok'] ? 1 : 0;
        }
    }
    return $n;
}

/**
 * The queue as _ppcl/approvals.php shows it: 'waiting' oldest first, 'decided' (approved, rejected, expired, withdrawn)
 * newest first - with the names, the configuration and line, and the earlier rejection of a second ask (Q4).
 * @param array{per:int, offset:int, all:bool} $pg
 * @return array{rows:list<array<string,mixed>>, total:int}
 */
function ppcl_ovq_list(PDO $pdo, string $view, array $pg): array
{
    ppcl_ovq_tick($pdo);
    $decided = $view === 'decided';
    $where = $decided ? "r.status <> 'pending'" : "r.status = 'pending'";
    $order = $decided ? 'COALESCE(r.decided_at, r.withdrawn_at, r.expires_at) DESC, r.request_id DESC' : 'r.requested_at ASC, r.request_id ASC';
    $total = (int)$pdo->query("SELECT COUNT(*) FROM ppcl_s_override_requests r WHERE $where")->fetchColumn();
    $limit = $pg['all'] ? '' : sprintf(' LIMIT %d OFFSET %d', max(1, (int)$pg['per']), max(0, (int)$pg['offset']));
    return ['rows' => ppcl_ovq_select($pdo, $where, $order . $limit), 'total' => $total];
}

/**
 * Requests with everything a page or the phone shows: the names, the configuration and line, the earlier rejection of
 * a second ask, how long it has waited. $where / $orderLimit are SQL written by this file's callers, never input.
 * @param list<mixed> $args
 * @return list<array<string,mixed>>
 */
function ppcl_ovq_select(PDO $pdo, string $where, string $orderLimit, array $args = []): array
{
    $name = static fn(string $a): string => "COALESCE(NULLIF(TRIM($a.full_name), ''), $a.username)";
    $st = $pdo->prepare("SELECT r.*, {$name('rq')} AS requester_name, {$name('dc')} AS decider_name, {$name('wd')} AS withdrawer_name,
                                p.name AS process_name, l.name AS line_name, l.code AS line_code,
                                pr.decided_by AS prev_decided_by, {$name('pd')} AS prev_decider_name, pr.decision_reason AS prev_reason, pr.decided_at AS prev_decided_at,
                                TIMESTAMPDIFF(MINUTE, r.requested_at, NOW()) AS waited_min
                           FROM ppcl_s_override_requests r
                           LEFT JOIN users rq ON rq.user_id = r.requester_id
                           LEFT JOIN users dc ON dc.user_id = r.decided_by
                           LEFT JOIN users wd ON wd.user_id = r.withdrawn_by
                           LEFT JOIN ppcl_s_processes p ON p.id = r.process_id
                           LEFT JOIN ppcl_s_production_lines l ON l.id = r.line_id
                           LEFT JOIN ppcl_s_override_requests pr ON pr.request_id = r.previous_request_id
                           LEFT JOIN users pd ON pd.user_id = pr.decided_by
                          WHERE $where ORDER BY $orderLimit");
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** A person's own requests: every waiting one and the last 50 others, newest first (the phone's "mine"). @return list<array<string,mixed>> */
function ppcl_ovq_mine(PDO $pdo, int $uid): array
{
    ppcl_ovq_tick($pdo);
    $pending = ppcl_ovq_select($pdo, "r.requester_id = ? AND r.status = 'pending'", 'r.request_id DESC', [$uid]);
    $done = ppcl_ovq_select($pdo, "r.requester_id = ? AND r.status <> 'pending'", 'r.request_id DESC LIMIT 50', [$uid]);
    return array_merge($pending, $done);
}

/**
 * One request as the phone reads it (the contract on the team board, X-10). $viewer decides can_decide: an approver,
 * a waiting request, not their own, not the one whose first ask they rejected.
 * @param array<string,mixed> $r  a row of ppcl_ovq_select()
 * @return array<string,mixed>
 */
function ppcl_ovq_api(array $r, int $viewer, bool $mayDecide): array
{
    $iso = static fn(?string $t): ?string => $t !== null && $t !== '' ? date('c', (int)strtotime($t)) : null;
    $num = static fn(mixed $v): int|float|null => is_numeric($v) ? $v + 0 : null;
    $pending = $r['status'] === 'pending';
    return [
        'request_id' => (int)$r['request_id'], 'status' => (string)$r['status'], 'attempt' => (int)$r['attempt'],
        'requested_at' => $iso((string)$r['requested_at']), 'expires_at' => $iso((string)$r['expires_at']),
        'escalated' => $pending && ($r['escalated_at'] !== null || (int)$r['waited_min'] * 60 >= PPCL_OVQ_ESCALATE_AFTER),
        'requester' => ['id' => (int)$r['requester_id'], 'name' => (string)($r['requester_name'] ?? '')],
        'process' => ['id' => (string)$r['process_id'], 'name' => (string)($r['process_name'] ?? '')],
        'line' => ['id' => (string)$r['line_id'], 'name' => (string)($r['line_name'] ?? '')],
        'set' => ['id' => (string)$r['set_id'], 'name' => (string)$r['set_name']],
        'param' => ['id' => (string)$r['param_id'], 'label' => (string)$r['param_label']],
        'value' => (string)$r['value'], 'value_display' => (string)$r['value_display'],
        'min' => $num($r['limit_min']), 'max' => $num($r['limit_max']), 'unit' => (string)$r['unit'], 'direction' => (string)$r['direction'],
        'must_sign' => (int)$r['must_sign'] === 1, 'note' => $r['note'],
        'first_rejection' => $r['previous_request_id'] === null ? null
            : ['by_name' => (string)($r['prev_decider_name'] ?? ''), 'at' => $iso($r['prev_decided_at'] ?? null), 'reason' => (string)($r['prev_reason'] ?? '')],
        'can_decide' => $mayDecide && $pending && (int)$r['requester_id'] !== $viewer && (int)($r['prev_decided_by'] ?? 0) !== $viewer,
        'decided_by_name' => $r['decided_by'] !== null ? (string)($r['decider_name'] ?? '') : null,
        'decided_at' => $iso($r['decided_at']), 'decision_reason' => $r['decision_reason'], 'withdraw_reason' => $r['withdraw_reason'],
    ];
}

/**
 * Ask for a value the server does not hold in a run - a record the phone enters in one go (the contract's no-run path):
 * the value (or the samples) is judged against the configuration on that line exactly as a run's would be, and an
 * out-of-limit one is asked for. Registering that record later takes the approval by itself (the device API merges
 * approved requests, inc/ppcl_execute.php).
 * @param array<string,mixed> $actor
 * @return array{ok:bool, error:string, code:int, request:?array<string,mixed>, message?:string}
 */
function ppcl_ovq_raise_value(PDO $pdo, array $actor, string $processId, string $lineId, string $setId, string $paramId, mixed $value, mixed $samples, string $note): array
{
    require_once __DIR__ . '/ppcl_execute.php';
    $fail = static fn(string $e, int $code, string $msg = ''): array => ['ok' => false, 'error' => $e, 'code' => $code, 'request' => null, 'message' => $msg];
    $ctx = ppcl_exe_context($pdo, $processId, $lineId);
    if (!$ctx['ok']) {
        return $fail('unknown_run', 404);
    }
    foreach ($ctx['proc']['sets'] as $set) {
        if ((string)$set['id'] !== $setId) { continue; }
        foreach (ppcl_exe_effective($ctx['proc'], $lineId, $set) as $p) {
            if ((string)$p['id'] !== $paramId) { continue; }
            $j = ppcl_exe_judge($p, ['value' => is_scalar($value) ? $value : '', 'samples' => is_array($samples) ? array_values($samples) : null]);
            if ($j['errors'] !== []) {
                return $fail('bad_value', 422, (string)$j['errors'][0]);
            }
            if ($j['oos'] === null) {
                return $fail('not_out_of_limit', 422);
            }
            return ppcl_ovq_raise($pdo, $actor, $ctx['proc'], $ctx['line'], $set, [
                'paramId' => $p['id'], 'label' => $p['label'], 'value' => $j['display'], 'min' => $p['min'], 'max' => $p['max'], 'unit' => $p['unit'],
                'direction' => $j['oos'], 'setId' => $set['id'], 'setName' => $set['name'], 'approvalValue' => (string)$j['approvalValue'],
            ], $note);
        }
    }
    return $fail('unknown_run', 404);
}

/**
 * One step of a request into PPCL's own trail (module ppcl - the Event history supervisors read, ppcl.audit.view): who,
 * which request, what it was about, and $extra (the reason, the note, ...). $actorUid 0 = the system (an expiry).
 * @param array<string,mixed> $extra
 */
function ppcl_ovq_audit(PDO $pdo, string $action, int $requestId, int $actorUid, array $extra = []): void
{
    require_once __DIR__ . '/ppcl_core.php';
    $r = ppcl_ovq_get($pdo, $requestId) ?? [];
    $who = ['username' => 'system', 'display_name' => 'System'];
    if ($actorUid > 0) {
        $st = $pdo->prepare("SELECT username, COALESCE(NULLIF(TRIM(full_name), ''), username) AS display_name FROM users WHERE user_id = ?");
        $st->execute([$actorUid]);
        $who = $st->fetch(PDO::FETCH_ASSOC) ?: $who;
    }
    $what = '"' . (string)($r['param_label'] ?? '') . '" = ' . trim((string)($r['value_display'] ?? '') . ' ' . (string)($r['unit'] ?? ''));
    $verb = match ($action) {
        'override.request'  => 'asked an engineer to approve',
        'override.approve'  => 'approved',
        'override.reject'   => 'rejected',
        'override.withdraw' => 'withdrew the approval request for',
        default             => 'saw the approval request expire at the end of its shift for',
    };
    ppcl_audit_log($pdo, [
        'userId' => $actorUid > 0 ? (string)$actorUid : null, 'username' => (string)$who['username'], 'displayName' => (string)$who['display_name'],
        'action' => $action, 'entityType' => 'override_request', 'entityId' => (string)$requestId, 'entityLabel' => (string)($r['param_label'] ?? ''),
        'newValue' => (string)($r['value'] ?? ''),
        'summary' => ($actorUid > 0 ? (string)$who['username'] : 'The system') . ' ' . $verb . ' ' . $what . ' (request #' . $requestId . ')',
        'meta' => ['request_id' => $requestId, 'process_id' => $r['process_id'] ?? null, 'line_id' => $r['line_id'] ?? null, 'set_id' => $r['set_id'] ?? null,
                   'param_id' => $r['param_id'] ?? null, 'requester_id' => isset($r['requester_id']) ? (int)$r['requester_id'] : null] + $extra,
    ]);
}

/** The text key for why a request was withdrawn, from its stored code - each written out, so the translation check sees every one. */
function ppcl_ovq_why_key(string $code): ?string
{
    return match ($code) {
        'remeasured' => 'ppcl.ovq.why.remeasured',
        'device'     => 'ppcl.ovq.why.device',
        'discarded'  => 'ppcl.ovq.why.discarded',
        'operator'   => 'ppcl.ovq.why.operator',
        'supervisor' => 'ppcl.ovq.why.supervisor',
        'config'     => 'ppcl.ovq.why.config',
        'line_off'   => 'ppcl.ovq.why.line_off',
        default      => null,
    };
}

/** Why a request was withdrawn, in the current language. */
function ppcl_ovq_why_text(string $code): string
{
    $k = ppcl_ovq_why_key($code);
    return $k !== null ? __($k) : $code;
}

/**
 * The approvers a new request rings (Q9): the Responsible and Accountable people on the PPCL process in People &
 * Competence, backups too, valid today, who may approve - and not the operator who asked. Every approver when that
 * leaves nobody, so a request is never heard by no one. @return list<int>
 */
function ppcl_ovq_responsible(PDO $pdo, string $processId, int $requesterId): array
{
    require_once __DIR__ . '/notifications.php';
    $approvers = array_values(array_diff(array_map('intval', wcc_notif_holders(['ppcl.override.approve'])), [$requesterId]));
    $st = $pdo->prepare("SELECT DISTINCT user_id FROM pcm_responsibilities WHERE scope_type = 'process' AND scope_ref = ? AND raci IN ('R', 'A')
                           AND (valid_from IS NULL OR valid_from <= CURDATE()) AND (valid_to IS NULL OR valid_to >= CURDATE())");
    $st->execute([$processId]);
    $named = array_values(array_intersect(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $approvers));
    return $named !== [] ? $named : $approvers;
}

/**
 * Ring one of the X-10 bells about a request (inc/notify_events.php: ppcl.override_*). $actor is never told (0 for a
 * scheduled run). Values that need translating are sent typed, so each reader sees them in their own language. Never
 * throws - telling people is not the business operation.
 * @param array<string,mixed> $extra
 */
function ppcl_ovq_ring(PDO $pdo, string $event, int $requestId, int $actor, array $extra = []): void
{
    try {
        $r = ppcl_ovq_select($pdo, 'r.request_id = ?', 'r.request_id', [$requestId])[0] ?? null;
        if ($r === null) { return; }
        require_once __DIR__ . '/notify_events.php';
        $requester = (int)$r['requester_id'];
        $vars = ['person' => (string)($r['requester_name'] ?? ''), 'param' => (string)$r['param_label'],
                 'value' => trim((string)$r['value_display'] . ' ' . (string)$r['unit']), 'line' => (string)($r['line_name'] ?? $r['line_id']),
                 'process' => (string)($r['process_name'] ?? $r['process_id']), 'until' => ['date' => (string)$r['expires_at'], 'f' => 'j M, H:i']] + $extra;
        $from = ['ppcl_responsible' => static fn(): array => ppcl_ovq_responsible($pdo, (string)$r['process_id'], $requester), 'requester' => [$requester]];
        $toQueue = '/_ppcl/approvals.php';
        $toRun = '/_ppcl/execute.php?' . http_build_query(['line' => (string)$r['line_id'], 'process' => (string)$r['process_id'], 'resume' => 1]);
        [$key, $link, $sev, $skip] = match ($event) {
            'ppcl.override_requested' => ['ppcl.ovq.n_requested', $toQueue, 'warning', [$requester]],
            'ppcl.override_escalated' => ['ppcl.ovq.n_escalated', $toQueue, 'warning', [$requester]],
            'ppcl.override_decided'   => [$r['status'] === 'approved' ? 'ppcl.ovq.n_approved' : 'ppcl.ovq.n_rejected', $toRun,
                                          $r['status'] === 'approved' ? 'success' : 'warning', []],
            'ppcl.override_expired'   => ['ppcl.ovq.n_expired', $toRun, 'warning', []],
            default                   => ['ppcl.ovq.n_withdrawn', $toRun, 'info', []],
        };
        wcc_notify_event_send($pdo, $event, $from, $actor, $key, $vars, $link, $sev, $skip);
    } catch (Throwable $e) {
        error_log('[WCC ppcl queue] bell ' . $event . ' #' . $requestId . ': ' . $e->getMessage());
    }
}

/**
 * What every read of the queue does first, and scripts/ppcl_override_queue_tick.php on a schedule: requests past the
 * end of their shift expire (the operator is told), requests nobody answered for 30 minutes are escalated to every
 * approver (Q5). Each happens to a request exactly once. @return array{expired:list<int>, escalated:list<int>}
 */
function ppcl_ovq_tick(PDO $pdo): array
{
    $expired = ppcl_ovq_expire_due($pdo);
    $escalated = [];
    $due = $pdo->query('SELECT request_id FROM ppcl_s_override_requests WHERE status = \'pending\' AND escalated_at IS NULL
                         AND requested_at <= NOW() - INTERVAL ' . (int)(PPCL_OVQ_ESCALATE_AFTER / 60) . ' MINUTE')->fetchAll(PDO::FETCH_COLUMN);
    $mark = $pdo->prepare("UPDATE ppcl_s_override_requests SET escalated_at = NOW() WHERE request_id = ? AND status = 'pending' AND escalated_at IS NULL");
    foreach (array_map('intval', $due) as $id) {
        $mark->execute([$id]);
        if ($mark->rowCount() === 1) {
            $escalated[] = $id;
            ppcl_ovq_ring($pdo, 'ppcl.override_escalated', $id, 0);
        }
    }
    return ['expired' => $expired, 'escalated' => $escalated];
}

/** The words for a refusal of this file - each key written out, so the translation check sees every one. */
function ppcl_ovq_error_text(string $code): string
{
    return match ($code) {
        'not_a_person'     => __('ppcl.ovq.err.not_a_person'),
        'not_out_of_limit' => __('ppcl.ovq.err.not_out_of_limit'),
        'note_too_long'    => __('ppcl.ovq.err.note_too_long'),
        'already_waiting'  => __('ppcl.ovq.err.already_waiting'),
        'asked_twice'      => __('ppcl.ovq.err.asked_twice'),
        'not_an_approver'  => __('ppcl.ovq.err.not_an_approver'),
        'reason_too_long'  => __('ppcl.ovq.err.reason_too_long'),
        'own_request'      => __('ppcl.ovq.err.own_request'),
        'expired'          => __('ppcl.ovq.err.expired'),
        'not_pending'      => __('ppcl.ovq.err.not_pending'),
        'same_engineer'    => __('ppcl.ovq.err.same_engineer'),
        'reason_needed'    => __('ppcl.ovq.err.reason_needed'),
        'bad_signature'    => __('ppcl.ovq.err.bad_signature'),
        'signature_needed' => __('ppcl.ovq.err.signature_needed'),
        'not_yours'        => __('ppcl.ovq.err.not_yours'),
        'no_permission'    => __('ppcl.ovq.err.no_permission'),
        'unknown_run'      => __('ppcl.ovq.err.unknown_run'),
        'bad_value'        => __('ppcl.ovq.err.bad_value'),
        'bad_request'      => __('ppcl.ovq.err.bad_request'),
        'run_refused'      => __('ppcl.ovq.err.run_refused'),
        default            => __('ppcl.ovq.err.gone'),
    };
}
