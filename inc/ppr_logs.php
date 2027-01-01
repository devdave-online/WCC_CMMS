<?php
/**
 * Production Performance (PPR) - the hour board: WorkBlocks (open, log hours, overtime, close, void, archive as
 * exception, purge an exception snapshot) and which lines are on for a shift. Rebuild of 2026-10-13.
 *
 * These ARE the rules api/ppr/logs.php and api/ppr/shift_lines.php held inline. Both endpoints are thin wrappers now
 * with exactly the request and response they always had (the REST v1 gateway proxies to them; the probe in the
 * lane's scratchpad and _audit/verify_ppr_logging.php compare the answers), and the Hour board page
 * (_ppr/logging.php) calls the same functions - so a number on the page is the number the API answers.
 *
 * Results come back as ['ok' => bool, 'status' => int, 'error' => string, 'extra' => array, 'data' => array];
 * nothing here echoes, sends a header or exits. The side effects are the rows, their audit_log entries (module 'ppr',
 * DB clock) and the outbound webhooks: workblock.opened, workblock.updated (since 2026-10-14), workblock.closed,
 * workblock.voided.
 *
 * David 2026-10-14, "the API follows the page": one open WorkBlock per line and shift also for the caller's own
 * block (409), a write carrying values for an hour that has not begun is a 422 without ppr.supervise (it was kept
 * silently), and a refused start changes nothing (the line was switched on before the checks). The page is still
 * stricter for its own requests: downtime needs a reason code and every number is validated instead of clamped.
 *
 * The second half holds what only the page needs (the board of one shift, the hour matrix's view model, the page's
 * stricter save, "submit shift performance").
 */
require_once __DIR__ . '/ppr_core.php';
require_once __DIR__ . '/ppr_page_message.php';   /* the page's words for what this file answers */

/** @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} */
function ppr_logs_ok(array $data, int $status = 200): array
{
    return ['ok' => true, 'status' => $status, 'error' => '', 'extra' => [], 'data' => $data];
}

/** @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} */
function ppr_logs_fail(string $error, int $status = 400, array $extra = []): array
{
    return ['ok' => false, 'status' => $status, 'error' => $error, 'extra' => $extra, 'data' => []];
}

/* ------------------------------------------------------------------ the core's ppr_require_* without the exit */

/** ppr_require_project_access() as a result: null when allowed. */
function ppr_logs_deny_project(array $user, string $projectId): ?array
{
    if (ppr_user_can_project($user, $projectId)) {
        return null;
    }
    return ppr_logs_fail('You are not allowed to modify this project', 403, [
        'projectId' => $projectId,
        'allowedProjectIds' => $user['projectIds'] ?? null,
    ]);
}

/** ppr_require_line_access() as a result: null when allowed. */
function ppr_logs_deny_line(array $user, array $line): ?array
{
    if (ppr_user_can_line($user, $line, true)) {
        return null;
    }
    return ppr_logs_fail('You are not allowed to log this line', 403, [
        'lineId' => $line['id'] ?? null,
        'projectId' => $line['project_id'] ?? $line['projectId'] ?? null,
        'workshopId' => $line['cmms_workshop_id'] ?? null,
    ]);
}

/** ppr_require_mutate_workblock() as a result: null when allowed. */
function ppr_logs_deny_mutate(array $actor, array $row): ?array
{
    if (ppr_actor_can_mutate_workblock($actor, $row)) {
        return null;
    }
    /* the project is theirs but the block is not (2026-10-14: continuing another person's block needs ppr.blocks.others) */
    $pid = trim((string)($row['project_id'] ?? ''));
    $msg = ($pid !== '' && ppr_user_can_project($actor, $pid))
        ? 'You cannot change a WorkBlock someone else opened (needs ppr.blocks.others)'
        : 'You cannot change a WorkBlock that is not in your project';
    return ppr_logs_fail($msg, 403, [
        'logId' => $row['id'] ?? null,
        'projectId' => $row['project_id'] ?? null,
        'openedBy' => $row['opened_by'] ?? null,
    ]);
}

/* ------------------------------------------------------------------ the rules the API shares with the page (2026-10-14) */

/**
 * The open WorkBlock on a line for a date + shift, or null. One per line: the Hour board always refused a second
 * one, and since 2026-10-14 the API does too - also when the open block is the caller's own (it used to open another).
 *
 * @return array{id:string,opened_by:?string,opened_by_name:?string,project_id:?string}|null
 */
function ppr_logs_line_busy(PDO $pdo, string $lineId, string $businessDate, string $shiftId): ?array
{
    $st = $pdo->prepare("SELECT id, opened_by, opened_by_name, project_id FROM ppr_production_logs
        WHERE voided = 0 AND status = 'open' AND line_id = ? AND business_date = ? AND shift_id = ? LIMIT 1");
    $st->execute([$lineId, $businessDate, $shiftId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** The 409 of a busy line - the answer the API always gave when the open block was another person's. */
function ppr_logs_busy_fail(array $taken): array
{
    return ppr_logs_fail('This line already has an open WorkBlock — use another line', 409, [
        'logId' => $taken['id'] ?? null,
        'openedByName' => $taken['opened_by_name'] ?? null,
        'projectId' => $taken['project_id'] ?? null,
    ]);
}

/**
 * What a person entered into one hour, in one canonical form: the hour's note and its segments (run: product, good,
 * scrap with its finds, rework; changeover; downtime: reason, duration, note). Computed numbers (run time, rate,
 * band) and bookkeeping (flag, backfilled, filledAt) are not part of it, so the same entries give the same
 * fingerprint however they were written (a flat legacy hour, segments, durationMin or durationSec, a stored hour or
 * the API's enriched copy of it sent back).
 */
function ppr_logs_hour_fingerprint(array $h, string $blockProductId): string
{
    $pid0 = trim((string)($h['productId'] ?? ''));
    if ($pid0 === '') $pid0 = $blockProductId;
    $n = static fn($v): ?float => ($v === null || $v === '') ? null : round((float)$v, 6);
    $segs = [];
    foreach (ppr_hour_segments_from_raw($h, $pid0) as $s) {
        $t = (string)($s['type'] ?? 'run');
        if ($t === 'changeover') {
            $segs[] = ['co', (int)($s['durationSec'] ?? 0)];
            continue;
        }
        if ($t === 'downtime') {
            $segs[] = ['dt', (string)($s['codeId'] ?? ''), (int)($s['durationSec'] ?? 0), (string)($s['note'] ?? '')];
            continue;
        }
        $items = [];
        foreach ((array)($s['scrapItems'] ?? []) as $it) {
            if (is_array($it)) $items[] = [$n($it['qty'] ?? null), (string)($it['codeId'] ?? ''), (string)($it['note'] ?? ''), (string)($it['at'] ?? '')];
        }
        $pid = trim((string)($s['productId'] ?? ''));
        $segs[] = ['run', $pid !== '' ? $pid : $pid0, $n($s['quantity'] ?? null), $n($s['scrapQty'] ?? null), $n($s['reworkQty'] ?? null), $items];
    }
    return (string)json_encode([trim((string)($h['note'] ?? $h['hourNote'] ?? '')), $segs]);
}

/**
 * The entries of a block's hours: slot => fingerprint, for the hours that hold an entry (an empty hour - a new
 * overtime slot - is not one).
 *
 * @param list<array<string,mixed>> $hours
 * @return array<string,string>
 */
function ppr_logs_hours_values(array $hours, string $blockProductId): array
{
    $out = [];
    foreach ($hours as $h) {
        if (!is_array($h) || empty($h['hourStart']) || !ppr_hour_has_entry($h)) continue;
        $out[ppr_hour_slot_key((string)$h['hourStart'])] = ppr_logs_hour_fingerprint($h, $blockProductId);
    }
    ksort($out);
    return $out;
}

/**
 * The first hour of a write that has not begun for this account and carries values other than the stored ones, or
 * null. ppr.supervise may fill hours ahead (ppr_hour_is_editable_for_user); for everybody else the API answers 422,
 * as the Hour board does (2026-10-14 - it used to keep the stored hour and answer 200). An hour sent back exactly as
 * stored (a client posting the whole matrix, as the old studio does) or sent empty is not a write to it: the stored
 * hour stays, as ppr_apply_hour_edit_locks() keeps it.
 *
 * @param list<array<string,mixed>> $hoursIn ppr_normalize_hours_input() rows
 * @param list<array<string,mixed>> $stored the block's stored hours
 * @return array{hourStart:string,hourEnd:string}|null
 */
function ppr_logs_hour_ahead(?array $actor, array $hoursIn, array $stored, string $blockProductId): ?array
{
    $now = time();
    $was = [];
    foreach ($stored as $h) {
        if (is_array($h) && !empty($h['hourStart'])) $was[ppr_hour_slot_key((string)$h['hourStart'])] = $h;
    }
    foreach ($hoursIn as $h) {
        $hs = (string)($h['hourStart'] ?? '');
        if (ppr_hour_is_editable_for_user($actor, $hs, $now)) continue;
        if (!ppr_hour_has_entry($h)) continue;
        $prev = $was[ppr_hour_slot_key($hs)] ?? null;
        if ($prev !== null && ppr_logs_hour_fingerprint($prev, $blockProductId) === ppr_logs_hour_fingerprint($h, $blockProductId)) continue;
        return ['hourStart' => $hs, 'hourEnd' => (string)($h['hourEnd'] ?? '')];
    }
    return null;
}

/**
 * The first hour whose changeover and stops add up to more than its working time (the hour from the block's start on, breaks
 * taken out), or null. P3-283 (David 2026-12-24): such an entry is refused; the figures used to cut the downtime without a
 * word. An hour that stands as stored is left alone, so an old block can still be saved, unless its window moved.
 *
 * @param list<array<string,mixed>> $hours the block's hours as they are about to be computed
 * @param list<array<string,mixed>> $stored
 * @param list<array<string,mixed>> $breaks
 * @return array{hour:string,working:int,entered:int}|null
 */
function ppr_logs_hour_over(array $hours, array $stored, string $blockProductId, string $startAt, string $businessDate, array $breaks, bool $cross, bool $windowMoved): ?array
{
    $was = [];
    foreach ($stored as $h) {
        if (is_array($h) && !empty($h['hourStart'])) $was[ppr_hour_slot_key((string)$h['hourStart'])] = $h;
    }
    $blockStart = new DateTimeImmutable($startAt);
    foreach ($hours as $h) {
        if (!is_array($h) || empty($h['hourStart']) || empty($h['hourEnd'])) continue;
        $lost = 0;
        foreach (ppr_hour_segments_from_raw($h, $blockProductId) as $s) {
            if (in_array($s['type'] ?? 'run', ['changeover', 'downtime'], true)) $lost += (int)($s['durationSec'] ?? 0);
        }
        if ($lost <= 0) continue;
        $prev = $was[ppr_hour_slot_key((string)$h['hourStart'])] ?? null;
        if (!$windowMoved && $prev !== null
            && ppr_logs_hour_fingerprint($prev, $blockProductId) === ppr_logs_hour_fingerprint($h, $blockProductId)) continue;
        $from = new DateTimeImmutable((string)$h['hourStart']);
        $to = new DateTimeImmutable((string)$h['hourEnd']);
        $working = ppr_hour_working_seconds($from, $to, $blockStart, null, $businessDate, $breaks, $cross)[2];
        if ($lost > $working) {
            return ['hour' => $from->format('H:i') . '–' . $to->format('H:i'), 'working' => intdiv($working, 60), 'entered' => (int)ceil($lost / 60)];
        }
    }
    return null;
}

/** How long before a shift starts its first block may be opened, for a crew that comes in early. */
const PPR_LOGS_OPEN_EARLY_MIN = 30;

/**
 * May a work block be opened for this date and shift? P3-284 (David 2026-12-24): no future shift, and back at most to the
 * previous one. "Previous" is any shift that ended no earlier than the running shift began; between two shifts, the one
 * that ended last. Null means yes. $now is when it was done: a block the phone opened offline is judged by that moment.
 *
 * @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>}|null
 */
function ppr_logs_shift_refusal(PDO $pdo, string $businessDate, string $shiftId, ?int $now = null): ?array
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $businessDate);
    if ($d === false || $d->format('Y-m-d') !== $businessDate) {
        return ppr_logs_fail('Invalid businessDate', 422);
    }
    $span = ppr_shift_span($pdo, $shiftId, $businessDate);
    if ($span === null) {
        return null;   /* no such shift: the caller answers 404 */
    }
    $now ??= time();
    if ((int)strtotime((string)$span[0]) > $now + PPR_LOGS_OPEN_EARLY_MIN * 60) {
        return ppr_logs_fail(ppr_logs_t('ppr.logging.err_shift_future'), 422);
    }
    $end = (int)strtotime((string)$span[1]);
    if ($end > $now) {
        return null;
    }
    $limit = null;
    $lastEnd = null;
    foreach ($pdo->query('SELECT id FROM ppr_shifts WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        for ($back = 0; $back <= 2; $back++) {
            $s = ppr_shift_span($pdo, (string)$sid, date('Y-m-d', (int)strtotime("-$back day", $now)));
            if ($s === null) continue;
            $from = (int)strtotime((string)$s[0]);
            $to = (int)strtotime((string)$s[1]);
            if ($from <= $now && $to > $now) {
                $limit = min($limit ?? $from, $from);
            } elseif ($to <= $now) {
                $lastEnd = max($lastEnd ?? $to, $to);
            }
        }
    }
    if ($lastEnd !== null) {
        $limit = min($limit ?? $lastEnd, $lastEnd);
    }
    return $limit === null || $end >= $limit ? null : ppr_logs_fail(ppr_logs_t('ppr.logging.err_shift_past'), 422);
}

/**
 * What an update changed of what a person enters on a WorkBlock (workblock.updated names it): the stored row against
 * the values about to be written. The hours count by their entries (ppr_logs_hours_values), so recomputed numbers
 * and an added empty overtime slot are not "hours"; the overtime count is its own field.
 *
 * @param array<string,mixed> $row the stored ppr_production_logs row
 * @param array{lineId:string,projectId:string,productId:string,shiftId:string,businessDate:string,startAt:string,endAt:?string,hours:list<array<string,mixed>>,overtimeHours:int,planQuantity:?float,remarks:string} $new
 * @return list<string>
 */
function ppr_logs_changed_fields(array $row, array $new): array
{
    $str = static fn($v): string => trim((string)$v);
    $ts = static fn($v): ?int => ($v === null || trim((string)$v) === '') ? null : (strtotime((string)$v) ?: null);
    $num = static fn($v): ?float => ($v === null || $v === '') ? null : round((float)$v, 6);
    $pid = (string)($row['product_id'] ?? '');
    $out = [];
    foreach (['lineId' => 'line_id', 'projectId' => 'project_id', 'productId' => 'product_id', 'shiftId' => 'shift_id', 'businessDate' => 'business_date'] as $k => $col) {
        if ($str($new[$k]) !== $str($row[$col] ?? '')) $out[] = $k;
    }
    if ($ts($new['startAt']) !== $ts($row['start_at'] ?? null)) $out[] = 'startAt';
    if ($ts($new['endAt']) !== $ts($row['end_at'] ?? null)) $out[] = 'endAt';
    if (ppr_logs_hours_values($new['hours'], $pid) !== ppr_logs_hours_values(ppr_jdec($row['hours_json'] ?? null, []), $pid)) $out[] = 'hours';
    if ((int)$new['overtimeHours'] !== (int)($row['overtime_hours'] ?? 0)) $out[] = 'overtimeHours';
    if ($num($new['planQuantity']) !== $num($row['plan_quantity'] ?? null)) $out[] = 'planQuantity';
    if ($str($new['remarks']) !== $str($row['remarks'] ?? '')) $out[] = 'remarks';
    return $out;
}

/** The project filter logs.php applies to a restricted viewer's lists: [sql, params]. */
function ppr_logs_scope_sql(?array $viewer): array
{
    if ($viewer && empty($viewer['allProjects']) && is_array($viewer['projectIds'] ?? null) && $viewer['projectIds']) {
        $ph = implode(',', array_fill(0, count($viewer['projectIds']), '?'));
        return [" AND l.project_id IN ($ph)", array_values($viewer['projectIds'])];
    }
    return ['', []];
}

/* ================================================================== GET (ppr.view) */

/**
 * logs.php GET: ?exceptions= (list, one, for=report), ?shiftCountdown=, ?suggestStart=, ?open=, else the list.
 *
 * @param array<string,mixed> $q the query string
 */
function ppr_logs_get(PDO $pdo, array $viewer, array $q): array
{
    if (!empty($q['exceptions'])) {
        $forReport = !empty($q['for']) && strtolower((string)$q['for']) === 'report';
        if (!$forReport && !ppr_can_manage_exceptions($viewer)) {
            return ppr_logs_fail('Forbidden', 403);
        }
        if ($forReport && !ppr_user_has_perm($viewer, 'ppr.reports') && !ppr_can_manage_exceptions($viewer)) {
            return ppr_logs_fail('Forbidden', 403);
        }
        $excSql = "SELECT e.*, ln.code AS line_code, ln.name AS line_name, pr.name AS project_name
            FROM ppr_workblock_exceptions e
            LEFT JOIN ppr_lines ln ON ln.id = e.line_id
            LEFT JOIN ppr_projects pr ON pr.id = e.project_id";
        $oneId = trim((string)($q['id'] ?? ''));
        if ($oneId !== '') {
            $st = $pdo->prepare($excSql . ' WHERE e.id = ?');
            $st->execute([$oneId]);
            $r = $st->fetch();
            if (!$r) return ppr_logs_fail('Exception not found', 404);
            $ex = ppr_exception_public_row($r, true);
            $log = [];
            if (!empty($ex['snapshot']) && is_array($ex['snapshot'])) {
                $log = ppr_log_row_enriched($pdo, $ex['snapshot']);
            }
            return ppr_logs_ok(['exception' => $ex, 'log' => $log]);
        }
        $limit = min(300, max(1, (int)($q['limit'] ?? 100)));
        $where = [];
        $params = [];
        $bd = trim((string)($q['businessDate'] ?? ''));
        $sid = trim((string)($q['shiftId'] ?? ''));
        $lineF = trim((string)($q['lineId'] ?? ''));
        if ($bd !== '') { $where[] = 'e.business_date = ?'; $params[] = $bd; }
        if ($sid !== '') { $where[] = 'e.shift_id = ?'; $params[] = $sid; }
        if ($lineF !== '') { $where[] = 'e.line_id = ?'; $params[] = $lineF; }
        $sql = $excSql;
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY e.archived_at DESC LIMIT ' . (int)$limit;
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $withSnap = $forReport || !empty($q['withSnapshot']);
        $out = [];
        $logs = [];
        foreach ($st->fetchAll() as $r) {
            $out[] = ppr_exception_public_row($r, $withSnap);
            if ($forReport) {
                $lg = ppr_exception_to_public_log($pdo, $r);
                if ($lg) $logs[] = $lg;
            }
        }
        return ppr_logs_ok($forReport ? ['exceptions' => $out, 'logs' => $logs] : ['exceptions' => $out]);
    }

    if (!empty($q['shiftCountdown'])) {
        $shiftId = trim((string)($q['shiftId'] ?? ''));
        $businessDate = trim((string)($q['businessDate'] ?? date('Y-m-d')));
        return ppr_logs_ok(ppr_shift_countdown($pdo, $shiftId, $businessDate));
    }

    if (!empty($q['suggestStart'])) {
        $lineId = trim((string)($q['lineId'] ?? ''));
        $shiftId = trim((string)($q['shiftId'] ?? ''));
        $businessDate = trim((string)($q['businessDate'] ?? date('Y-m-d')));
        if ($lineId === '' || $shiftId === '') return ppr_logs_fail('lineId and shiftId required');
        $start = ppr_suggest_start($pdo, $lineId, $shiftId, $businessDate);
        $cd = ppr_shift_countdown($pdo, $shiftId, $businessDate);
        return ppr_logs_ok(array_merge(['suggestedStartAt' => $start], $cd));
    }

    [$scopeSql, $scopeParams] = ppr_logs_scope_sql($viewer);

    if (!empty($q['open'])) {
        $lineId = trim((string)($q['lineId'] ?? ''));
        $shiftId = trim((string)($q['shiftId'] ?? ''));
        $businessDate = trim((string)($q['businessDate'] ?? ''));
        $sql = "SELECT l.*,
                pr.name AS project_name, pd.name AS product_name, ln.name AS line_name
            FROM ppr_production_logs l
            LEFT JOIN ppr_projects pr ON pr.id = l.project_id
            LEFT JOIN ppr_products pd ON pd.id = l.product_id
            LEFT JOIN ppr_lines ln ON ln.id = l.line_id
            WHERE l.status='open' AND l.voided=0";
        $params = [];
        if ($lineId !== '') { $sql .= ' AND l.line_id = ?'; $params[] = $lineId; }
        if ($shiftId !== '') { $sql .= ' AND l.shift_id = ?'; $params[] = $shiftId; }
        if ($businessDate !== '') { $sql .= ' AND l.business_date = ?'; $params[] = $businessDate; }
        // Restricted users: only their projects
        $sql .= $scopeSql;
        foreach ($scopeParams as $pid) $params[] = $pid;
        $sql .= ' ORDER BY l.start_at DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $logs = array_map(static fn($r) => ppr_log_row_enriched($pdo, $r), $stmt->fetchAll());
        $cd = ppr_shift_countdown($pdo, $shiftId, $businessDate !== '' ? $businessDate : date('Y-m-d'));
        $meta = ppr_get_meta($pdo);
        return ppr_logs_ok(array_merge(['logs' => $logs, 'targetBandPct' => $meta['targetBandPct']], $cd));
    }

    $lineId = trim((string)($q['lineId'] ?? ''));
    $shiftId = trim((string)($q['shiftId'] ?? ''));
    $businessDate = trim((string)($q['businessDate'] ?? ''));
    $status = trim((string)($q['status'] ?? ''));
    $limit = min(500, max(1, (int)($q['limit'] ?? 100)));
    $sql = "SELECT l.*,
            pr.name AS project_name, pd.name AS product_name, ln.name AS line_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        LEFT JOIN ppr_products pd ON pd.id = l.product_id
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        WHERE l.voided = 0";
    $params = [];
    if ($lineId !== '') { $sql .= ' AND l.line_id = ?'; $params[] = $lineId; }
    if ($shiftId !== '') { $sql .= ' AND l.shift_id = ?'; $params[] = $shiftId; }
    if ($businessDate !== '') { $sql .= ' AND l.business_date = ?'; $params[] = $businessDate; }
    if ($status !== '') { $sql .= ' AND l.status = ?'; $params[] = $status; }
    $sql .= $scopeSql;
    foreach ($scopeParams as $pid) $params[] = $pid;
    $sql .= ' ORDER BY l.start_at DESC LIMIT ' . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $cd = ppr_shift_countdown($pdo, $shiftId, $businessDate !== '' ? $businessDate : date('Y-m-d'));
    $meta = ppr_get_meta($pdo);
    return ppr_logs_ok(array_merge([
        'logs' => array_map(static fn($r) => ppr_log_row_enriched($pdo, $r), $stmt->fetchAll()),
        'targetBandPct' => $meta['targetBandPct'],
    ], $cd));
}

/* ================================================================== POST: open a WorkBlock (ppr.execute) */

/**
 * Open a WorkBlock on a line for a date + shift and seed its hour matrix from the shift (max log hours + overtime).
 * The line is switched on for the shift if it was off - with the block, after every check passed. A line that
 * already has an open block for the shift answers 409, whoever opened it (2026-10-14; the caller's own used to get
 * a second one). Dispatches workblock.opened.
 *
 * @param array<string,mixed> $in lineId, projectId, productId, shiftId, businessDate, startAt?, endAt?, remarks?,
 *                                quantity?, items?, overtimeHours?, planQuantity?
 */
function ppr_logs_create(PDO $pdo, array $actor, array $in, ?int $madeAt = null): array
{
    if (!ppr_user_has_perm($actor, 'ppr.execute')) {
        return ppr_logs_fail('Permission denied: ppr.execute', 403);
    }
    $lineId = trim((string)($in['lineId'] ?? ''));
    $projectId = trim((string)($in['projectId'] ?? ''));
    $productId = trim((string)($in['productId'] ?? ''));
    $shiftId = trim((string)($in['shiftId'] ?? ''));
    $businessDate = trim((string)($in['businessDate'] ?? date('Y-m-d')));
    $remarks = trim((string)($in['remarks'] ?? ''));
    $quantity = isset($in['quantity']) ? (float)$in['quantity'] : 0;
    $items = ppr_normalize_items($in['items'] ?? []);
    if ($lineId === '' || $projectId === '' || $productId === '' || $shiftId === '') {
        return ppr_logs_fail('lineId, projectId, productId, shiftId required');
    }
    if ($deny = ppr_logs_deny_project($actor, $projectId)) return $deny;
    $lst = $pdo->prepare('SELECT * FROM ppr_lines WHERE id = ?');
    $lst->execute([$lineId]);
    $lineRow = $lst->fetch();
    if (!$lineRow) return ppr_logs_fail('Line not found', 404);
    if ($deny = ppr_logs_deny_line($actor, $lineRow)) return $deny;
    if (!ppr_line_accepts_project($lineRow, $projectId)) {
        $mapped = ppr_line_mapped_project_ids($lineRow);
        if ($mapped || empty($actor['allProjects'])) {
            return ppr_logs_fail('This line is locked to another project', 403, [
                'lineProjectId' => $lineRow['project_id'] ?? null,
                'mappedProjectIds' => $mapped,
            ]);
        }
    }
    $pst = $pdo->prepare('SELECT id, project_id FROM ppr_products WHERE id = ?');
    $pst->execute([$productId]);
    $prodRow = $pst->fetch();
    if (!$prodRow) return ppr_logs_fail('Product not found', 404);
    if (trim((string)$prodRow['project_id']) !== $projectId) {
        return ppr_logs_fail('Product is not in this project', 403);
    }
    if ($deny = ppr_logs_shift_refusal($pdo, $businessDate, $shiftId, $madeAt)) return $deny;
    /* one open WorkBlock per line and shift, the caller's own included (2026-10-14, the API follows the Hour board).
       The line is no longer switched on here, before this check: a refused start used to turn it on. */
    if ($taken = ppr_logs_line_busy($pdo, $lineId, $businessDate, $shiftId)) {
        return ppr_logs_busy_fail($taken);
    }

    $startAt = trim((string)($in['startAt'] ?? ''));
    if ($startAt === '') {
        $startAt = ppr_suggest_start($pdo, $lineId, $shiftId, $businessDate);
    }
    /* a start that does not read was stored as 1970-01-01; one outside the shift made the block span days (2026-10-28) */
    $startTs = strtotime($startAt);
    if ($startTs === false) {
        return ppr_logs_fail('Start from is not a date and time', 422);
    }
    $span = ppr_shift_span($pdo, $shiftId, $businessDate);
    if ($span !== null && ($startTs < (int)strtotime((string)$span[0]) || $startTs >= (int)strtotime((string)$span[1]))) {
        return ppr_logs_fail('Start from must lie within the shift (' . substr((string)$span[0], 11, 5) . '-' . substr((string)$span[1], 11, 5) . ')', 422,
            ['shiftFrom' => substr((string)$span[0], 11, 5), 'shiftTo' => substr((string)$span[1], 11, 5)]);
    }
    $startAt = date('Y-m-d H:i:s', $startTs);

    $endAt = trim((string)($in['endAt'] ?? ''));
    $endAtSql = null;
    if ($endAt !== '') {
        $endAtSql = date('Y-m-d H:i:s', strtotime($endAt));
        if (strtotime($endAtSql) <= strtotime($startAt)) {
            return ppr_logs_fail('Finished at must be after Start from');
        }
    }

    $sstmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
    $sstmt->execute([$shiftId]);
    $shift = $sstmt->fetch();
    if (!$shift) return ppr_logs_fail('Shift not found', 404);

    $bstmt = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ?');
    $bstmt->execute([$shiftId]);
    $breaks = $bstmt->fetchAll();

    // Min–Max UPH from product (not editable on Logging)
    $prodRanges = ppr_product_target_map($pdo, [$productId]);
    $range = $prodRanges[$productId] ?? ['min' => null, 'max' => null];
    $minUph = $range['min'];
    $maxUph = $range['max'];
    $midUph = ($minUph !== null && $maxUph !== null) ? (($minUph + $maxUph) / 2.0)
        : ($minUph ?? $maxUph);

    $meta = ppr_get_meta($pdo);
    $maxLogHours = (int)($meta['maxLogHours'] ?? 8);
    $overtimeHours = max(0, min(16, (int)($in['overtimeHours'] ?? 0)));
    $planQty = null;
    if (array_key_exists('planQuantity', $in) && $in['planQuantity'] !== '' && $in['planQuantity'] !== null) {
        $planQty = max(0, (float)$in['planQuantity']);
    }

    // Hour grid follows shift schedule (from shift start), capped at maxLogHours + OT
    $hours = ppr_seed_hours(
        $businessDate,
        $shift,
        $startAt,
        $productId,
        $minUph,
        $maxUph,
        $breaks,
        $endAtSql,
        null,
        $prodRanges,
        $maxLogHours,
        $overtimeHours
    );

    $id = ppr_uid('log');
    $now = date('c');
    /* Every check has passed: the line goes on for the shift with the block, in one transaction. The line row is
       locked and the busy check repeated under the lock, so two starts on one line cannot both get through. */
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM ppr_lines WHERE id = ? FOR UPDATE');
        $lock->execute([$lineId]);
        $lock->fetchAll();
        if ($taken = ppr_logs_line_busy($pdo, $lineId, $businessDate, $shiftId)) {
            $pdo->rollBack();
            return ppr_logs_busy_fail($taken);
        }
        if (!ppr_line_enabled_for_shift($pdo, $businessDate, $shiftId, $lineId)) {
            ppr_set_shift_line_enabled($pdo, $businessDate, $shiftId, $lineId, true, $actor);
        }
        $pdo->prepare('INSERT INTO ppr_production_logs
            (id, line_id, project_id, product_id, shift_id, business_date, start_at, end_at, quantity, remarks,
             status, opened_by, opened_by_name, items_json, target_uph, target_uph_min, target_uph_max, hours_json,
             overtime_hours, plan_quantity, created_at, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $lineId, $projectId, $productId, $shiftId, $businessDate, $startAt, $endAtSql, $quantity, $remarks,
            'open', $actor['id'], $actor['displayName'] ?: $actor['username'],
            $items ? ppr_jenc($items) : null,
            $midUph,
            $minUph,
            $maxUph,
            ppr_jenc($hours),
            $overtimeHours,
            $planQty,
            $now, $now,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $rngLabel = ($minUph !== null || $maxUph !== null)
        ? (($minUph ?? '—') . '–' . ($maxUph ?? '—'))
        : 'n/a';
    ppr_audit_log($pdo, [
        'action' => 'log.open',
        'entityType' => 'log',
        'entityId' => $id,
        'entityLabel' => $id,
        'summary' => "{$actor['username']} logged WorkBlock on line {$lineId} from {$startAt} UPH range={$rngLabel}",
        'userId' => $actor['id'],
        'username' => $actor['username'],
        'displayName' => $actor['displayName'],
    ]);
    /* subscribable since the catalog listed it, dispatched since 2026-10-14 - page and API alike */
    ppr_dispatch_webhooks($pdo, 'workblock.opened', [
        'id' => $id,
        'lineId' => $lineId,
        'projectId' => $projectId,
        'productId' => $productId,
        'shiftId' => $shiftId,
        'businessDate' => $businessDate,
        'startAt' => $startAt,
        'planQuantity' => $planQty,
    ]);
    return ppr_logs_ok(['log' => ppr_fetch_log($pdo, $id)], 201);
}

/* ================================================================== PATCH / PUT (ppr.execute) */

/**
 * Every change to a WorkBlock: action = update (default for the API: close) | addOvertime | close | void |
 * archiveException | delete (= archiveException) | archiveExceptionMany | purgeException.
 * Exceptions need ppr.supervise; another person's WorkBlock needs ppr_actor_can_mutate_workblock(). Without
 * ppr.supervise, a write carrying values for an hour that has not begun answers 422 (ppr_logs_hour_ahead; since
 * 2026-10-14 - it used to keep the stored hour and answer 200); a future hour sent back unchanged or empty keeps its
 * stored data (ppr_apply_hour_edit_locks). An update that changes what a person entered dispatches
 * workblock.updated; close and void dispatch their own events.
 *
 * @param array<string,mixed> $in
 */
function ppr_logs_change(PDO $pdo, array $actor, array $in): array
{
    if (!ppr_user_has_perm($actor, 'ppr.execute')) {
        return ppr_logs_fail('Permission denied: ppr.execute', 403);
    }
    $id = (string)($in['id'] ?? '');
    /* 2026-10-22 (companion review): a missing action used to mean "close", so an update sent without one closed the
       WorkBlock for good. Every caller here names its action; one that does not is refused, never guessed. */
    $action = is_string($in['action'] ?? null) ? trim((string)$in['action']) : '';
    if ($action === '') {
        return ppr_logs_fail('action is required: update, addOvertime, close, void, archiveException, delete, archiveExceptionMany or purgeException', 400);
    }

    if ($action === 'purgeException') {
        if (!ppr_can_manage_exceptions($actor)) {
            return ppr_logs_fail('Forbidden', 403);
        }
        /* the row and its attachments, rows and files (OP-17) - the one purge, shared with the Reports page */
        require_once __DIR__ . '/ppr_data.php';
        $r = ppr_exception_purge($pdo, $actor, (string)($in['exceptionId'] ?? $id));
        if (!$r['ok']) return ppr_logs_fail($r['error'], $r['status']);
        return ppr_logs_ok(['message' => 'Exception deleted', 'attachmentsRemoved' => $r['attachments']]);
    }

    if ($action === 'archiveExceptionMany') {
        if (!ppr_can_manage_exceptions($actor)) {
            return ppr_logs_fail('Only admins can archive WorkBlocks as exceptions', 403);
        }
        $ids = [];
        if (!empty($in['logIds']) && is_array($in['logIds'])) {
            foreach ($in['logIds'] as $lid) {
                $lid = trim((string)$lid);
                if ($lid !== '') $ids[] = $lid;
            }
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) return ppr_logs_fail('logIds required');
        $reason = trim((string)($in['reason'] ?? $in['voidReason'] ?? ''));
        if ($reason === '') $reason = 'batch archived as exception';
        $archived = [];
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT * FROM ppr_production_logs WHERE id = ? FOR UPDATE');
            foreach ($ids as $lid) {
                $st->execute([$lid]);
                $row = $st->fetch();
                if (!$row) {
                    $pdo->rollBack();
                    return ppr_logs_fail('Log not found: ' . $lid, 404);
                }
                $deny = ppr_logs_deny_mutate($actor, $row) ?? ppr_logs_deny_project($actor, (string)$row['project_id']);
                if ($deny) {
                    $pdo->rollBack();
                    return $deny;
                }
                $arch = ppr_archive_workblock_exception($pdo, $row, $actor, $reason);
                if (empty($arch['ok'])) {
                    $pdo->rollBack();
                    return ppr_logs_fail($arch['error'] ?? 'Archive failed', 500);
                }
                $archived[] = ['logId' => $lid, 'exceptionId' => $arch['id']];
                ppr_audit_log($pdo, [
                    'action' => 'log.exception',
                    'entityType' => 'exception',
                    'entityId' => $arch['id'],
                    'entityLabel' => $lid,
                    'summary' => "{$actor['username']} batch-archived WorkBlock {$lid} as exception: {$reason}",
                    'userId' => $actor['id'],
                    'username' => $actor['username'],
                    'displayName' => $actor['displayName'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ppr_logs_ok(['message' => 'Archived as exceptions', 'archivedCount' => count($archived), 'archived' => $archived]);
    }

    if ($id === '') return ppr_logs_fail('id required');

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM ppr_production_logs WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            $pdo->rollBack();
            return ppr_logs_fail('Log not found', 404);
        }
        if ($deny = ppr_logs_deny_mutate($actor, $row)) {
            $pdo->rollBack();
            return $deny;
        }

        if ($action === 'void' || $action === 'archiveException' || $action === 'delete') {
            if ($deny = ppr_logs_deny_project($actor, (string)$row['project_id'])) {
                $pdo->rollBack();
                return $deny;
            }
            $reason = trim((string)($in['voidReason'] ?? $in['reason'] ?? ''));
            if ($action === 'void') {
                /* Voiding a CLOSED block takes counted production out of every report, so it needs ppr.supervise - the
                   permission that already guards archiving the same block as an exception, the reviewable way out.
                   Until 2026-10-14 any ppr.execute account in the project could void anyone's closed block through the
                   API, and void a voided one again. An open block (wrong line, wrong product) stays voidable by the team. */
                if ((int)$row['voided'] === 1 || $row['status'] === 'voided') {
                    $pdo->rollBack();
                    return ppr_logs_fail('WorkBlock is already voided', 409);
                }
                if ($row['status'] === 'closed' && !ppr_can_manage_exceptions($actor)) {
                    $pdo->rollBack();
                    return ppr_logs_fail('Only a supervisor can void a closed WorkBlock', 403);
                }
                if ($reason === '') $reason = 'voided';
                $pdo->prepare("UPDATE ppr_production_logs SET voided=1, status='voided', void_reason=?, updated_at=? WHERE id=?")
                    ->execute([$reason, date('c'), $id]);
                $pdo->commit();
                ppr_audit_log($pdo, [
                    'action' => 'log.void',
                    'entityType' => 'log',
                    'entityId' => $id,
                    'entityLabel' => $id,
                    'summary' => "{$actor['username']} voided WorkBlock {$id}: {$reason}",
                    'userId' => $actor['id'],
                    'username' => $actor['username'],
                    'displayName' => $actor['displayName'],
                ]);
                ppr_dispatch_webhooks($pdo, 'workblock.voided', [
                    'id' => $id,
                    'reason' => $reason,
                    'projectId' => $row['project_id'] ?? null,
                    'lineId' => $row['line_id'] ?? null,
                ]);
                return ppr_logs_ok(['message' => 'Voided']);
            }
            if (!ppr_can_manage_exceptions($actor)) {
                $pdo->rollBack();
                return ppr_logs_fail('Only admins can archive WorkBlocks as exceptions', 403);
            }
            if ($reason === '') $reason = 'archived as exception';
            $arch = ppr_archive_workblock_exception($pdo, $row, $actor, $reason);
            if (empty($arch['ok'])) {
                $pdo->rollBack();
                return ppr_logs_fail($arch['error'] ?? 'Archive failed', 500);
            }
            $pdo->commit();
            ppr_audit_log($pdo, [
                'action' => 'log.exception',
                'entityType' => 'exception',
                'entityId' => $arch['id'],
                'entityLabel' => $id,
                'summary' => "{$actor['username']} archived WorkBlock {$id} as exception: {$reason}",
                'userId' => $actor['id'],
                'username' => $actor['username'],
                'displayName' => $actor['displayName'],
            ]);
            ppr_dispatch_webhooks($pdo, 'workblock.voided', [
                'id' => $id,
                'reason' => $reason,
                'projectId' => $row['project_id'] ?? null,
                'lineId' => $row['line_id'] ?? null,
                'exceptionId' => $arch['id'],
            ]);
            return ppr_logs_ok(['message' => 'Archived as exception and removed from live logs', 'exceptionId' => $arch['id']]);
        }

        if ((int)$row['voided'] || $row['status'] === 'voided') {
            $pdo->rollBack();
            return ppr_logs_fail('Cannot modify voided WorkBlock');
        }
        if ($row['status'] === 'closed' && $action !== 'void') {
            $pdo->rollBack();
            return ppr_logs_fail('Closed WorkBlocks cannot be edited');
        }

        $projectId = array_key_exists('projectId', $in) ? trim((string)$in['projectId']) : $row['project_id'];
        $productId = array_key_exists('productId', $in) ? trim((string)$in['productId']) : $row['product_id'];
        $lineId = array_key_exists('lineId', $in) ? trim((string)$in['lineId']) : $row['line_id'];
        $shiftId = array_key_exists('shiftId', $in) ? trim((string)$in['shiftId']) : $row['shift_id'];
        $businessDate = array_key_exists('businessDate', $in) ? trim((string)$in['businessDate']) : $row['business_date'];
        $remarks = array_key_exists('remarks', $in) ? trim((string)$in['remarks']) : (string)$row['remarks'];
        /* P3-284: a block is not moved to a shift it could not have been opened for */
        $shiftMoved = $businessDate !== (string)$row['business_date'] || $shiftId !== (string)$row['shift_id'];
        if ($shiftMoved && ($deny = ppr_logs_shift_refusal($pdo, $businessDate, $shiftId))) {
            $pdo->rollBack();
            return $deny;
        }
        // Existing block + new project must both be in scope
        $deny = ppr_logs_deny_project($actor, (string)$row['project_id']) ?? ppr_logs_deny_project($actor, $projectId);
        if ($deny) {
            $pdo->rollBack();
            return $deny;
        }
        $lst = $pdo->prepare('SELECT * FROM ppr_lines WHERE id = ?');
        $lst->execute([$lineId]);
        $lineRow = $lst->fetch();
        if (!$lineRow) {
            $pdo->rollBack();
            return ppr_logs_fail('Line not found', 404);
        }
        if ($deny = ppr_logs_deny_line($actor, $lineRow)) {
            $pdo->rollBack();
            return $deny;
        }
        if (!ppr_line_accepts_project($lineRow, $projectId)) {
            $mapped = ppr_line_mapped_project_ids($lineRow);
            if ($mapped || empty($actor['allProjects'])) {
                $pdo->rollBack();
                return ppr_logs_fail('This line is locked to another project', 403, [
                    'lineProjectId' => $lineRow['project_id'] ?? null,
                    'mappedProjectIds' => $mapped,
                ]);
            }
        }
        $pst = $pdo->prepare('SELECT id, project_id FROM ppr_products WHERE id = ?');
        $pst->execute([$productId]);
        $prodRow = $pst->fetch();
        if (!$prodRow) {
            $pdo->rollBack();
            return ppr_logs_fail('Product not found', 404);
        }
        if (trim((string)$prodRow['project_id']) !== $projectId) {
            $pdo->rollBack();
            return ppr_logs_fail('Product is not in this project', 403);
        }
        $items = array_key_exists('items', $in)
            ? ppr_normalize_items($in['items'])
            : ppr_normalize_items(ppr_jdec($row['items_json'] ?? null, []));
        $itemsJson = $items ? ppr_jenc($items) : null;

        $startAt = array_key_exists('startAt', $in) && trim((string)$in['startAt']) !== ''
            ? date('Y-m-d H:i:s', strtotime((string)$in['startAt']))
            : $row['start_at'];

        $endAt = null;
        if (array_key_exists('endAt', $in)) {
            $rawEnd = trim((string)$in['endAt']);
            $endAt = $rawEnd === '' ? null : date('Y-m-d H:i:s', strtotime($rawEnd));
        } else {
            $endAt = $row['end_at'];
        }

        // Refresh Min–Max from products used on hours (product-defined range)
        $sstmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
        $sstmt->execute([$shiftId]);
        $shift = $sstmt->fetch();
        if (!$shift) {
            $pdo->rollBack();
            return ppr_logs_fail('Shift not found', 404);
        }
        $bstmt = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ?');
        $bstmt->execute([$shiftId]);
        $breaks = $bstmt->fetchAll();
        $cross = (bool)$shift['crosses_midnight'];

        $existingHours = ppr_jdec($row['hours_json'] ?? null, []);
        if (!is_array($existingHours)) $existingHours = [];

        /* 2026-10-22 (companion review): an hour without hourStart or hourEnd used to be dropped by the normalizer
           and the answer was still 200 - the sender believed it saved. Refused whole, naming the entry. */
        if (array_key_exists('hours', $in)) {
            if (!is_array($in['hours'])) {
                $pdo->rollBack();
                return ppr_logs_fail('hours must be a list of hours', 422);
            }
            foreach (array_values($in['hours']) as $hi => $hr) {
                $hs = is_array($hr) ? trim((string)($hr['hourStart'] ?? $hr['hour_start'] ?? '')) : '';
                $he = is_array($hr) ? trim((string)($hr['hourEnd'] ?? $hr['hour_end'] ?? '')) : '';
                if ($hs === '' || $he === '') {
                    $pdo->rollBack();
                    return ppr_logs_fail('hours[' . $hi . '] needs hourStart and hourEnd', 422);
                }
            }
            /* the Hour board's value rules (David 2026-10-22: "API = page"), on the raw input */
            if (($rule = ppr_logs_api_hours_rule($pdo, $row, array_values($in['hours']))) !== null) {
                $pdo->rollBack();
                return ppr_logs_fail($rule, 422);
            }
        }
        $hoursIn = array_key_exists('hours', $in)
            ? ppr_normalize_hours_input($in['hours'])
            : null;
        /* an hour that has not begun: the API follows the Hour board (2026-10-14) - refused whole, nothing written */
        if ($hoursIn && ($ahead = ppr_logs_hour_ahead($actor, $hoursIn, $existingHours, (string)$row['product_id']))) {
            $pdo->rollBack();
            return ppr_logs_fail('You cannot fill in an hour that has not started yet (needs ppr.supervise)', 422, $ahead);
        }

        /* Product changes inside an hour (2026-10-21): the block's own product is checked above, the ones an hour or its
           segments name were not - a deleted product, or another project's, went into hours_json, and the post-shift
           retro-fill later failed its foreign key after deleting the line's earlier rows. Only ids this edit INTRODUCES
           are checked, so a block that already carries a since-deleted product can still be saved. */
        if ($hoursIn) {
            $pidsOf = static function (array $hours, string $default): array {
                $out = [];
                foreach ($hours as $h) {
                    if (!is_array($h)) { continue; }
                    if (!empty($h['productId'])) { $out[(string)$h['productId']] = true; }
                    foreach (ppr_hour_segments_from_raw($h, $default) as $seg) {
                        if (!empty($seg['productId'])) { $out[(string)$seg['productId']] = true; }
                    }
                }
                return $out;
            };
            $introduced = array_values(array_diff(array_keys($pidsOf($hoursIn, $productId)),
                array_keys($pidsOf($existingHours, (string)$row['product_id'])), [$productId]));
            if ($introduced !== []) {
                $pp = $pdo->prepare('SELECT id, project_id FROM ppr_products WHERE id IN (' . implode(',', array_fill(0, count($introduced), '?')) . ')');
                $pp->execute($introduced);
                $found = [];
                foreach ($pp->fetchAll(PDO::FETCH_ASSOC) as $p) { $found[(string)$p['id']] = trim((string)$p['project_id']); }
                foreach ($introduced as $pid) {
                    if (!isset($found[$pid])) {
                        $pdo->rollBack();
                        return ppr_logs_fail('Product not found', 404, ['productId' => $pid]);
                    }
                    if ($found[$pid] !== $projectId) {
                        $pdo->rollBack();
                        return ppr_logs_fail('Product is not in this project', 403, ['productId' => $pid]);
                    }
                }
            }
        }

        $meta = ppr_get_meta($pdo);
        $maxLogHours = (int)($meta['maxLogHours'] ?? 8);
        $overtimeHours = isset($row['overtime_hours']) ? (int)$row['overtime_hours'] : 0;
        if (array_key_exists('overtimeHours', $in)) {
            $overtimeHours = max(0, min(16, (int)$in['overtimeHours']));
        }
        // Explicit +1 overtime action
        if ($action === 'addOvertime' || !empty($in['addOvertime'])) {
            $overtimeHours = min(16, $overtimeHours + 1);
        }
        // Preserve extra slots already on legacy blocks
        $existCount = count($existingHours);
        if ($existCount > $maxLogHours + $overtimeHours) {
            $overtimeHours = min(16, $existCount - $maxLogHours);
        }

        // Seed from shift schedule + OT; merge client/existing under edit locks
        $hours = ppr_seed_hours(
            $businessDate,
            $shift,
            $startAt,
            $productId,
            null,
            null,
            $breaks,
            $action === 'close' ? ($endAt ?: date('Y-m-d H:i:s')) : $endAt,
            $existingHours,
            [],
            $maxLogHours,
            $overtimeHours
        );
        $hours = ppr_apply_hour_edit_locks($hours, $existingHours, $hoursIn, $actor);
        $hours = ppr_stamp_hour_backfill($hours, $existingHours, 1200);
        /* a Finished-at that is not after the start is refused further down, in its own words */
        $endsAfterStart = $endAt === null || $endAt === '' || strtotime($endAt) > strtotime($startAt);
        if ($endsAfterStart && ($over = ppr_logs_hour_over($hours, $existingHours, (string)$row['product_id'], (string)$startAt, $businessDate, $breaks, $cross,
            $shiftMoved || strtotime((string)$startAt) !== strtotime((string)$row['start_at'])))) {
            $pdo->rollBack();
            return ppr_logs_fail(ppr_logs_t('ppr.logging.err_over_hour', $over), 422, $over);
        }

        $pids = [$productId];
        foreach ($hours as $h) {
            if (!empty($h['productId'])) $pids[] = $h['productId'];
            foreach (ppr_hour_segments_from_raw($h, $productId) as $seg) {
                if (($seg['type'] ?? '') === 'run' && !empty($seg['productId'])) {
                    $pids[] = $seg['productId'];
                }
            }
        }
        $prodRanges = ppr_product_target_map($pdo, $pids);
        $range = $prodRanges[$productId] ?? ['min' => null, 'max' => null];
        // Prefer opening product range; if product change, hours use per-product ranges from map
        $minUph = $range['min'];
        $maxUph = $range['max'];
        // Keep snapshot if products have no range but log already had one
        /* isset() is false for a NULL column, which is all the inline endpoint's extra "!== null" tested */
        if ($minUph === null && isset($row['target_uph_min'])) {
            $minUph = (float)$row['target_uph_min'];
        }
        if ($maxUph === null && isset($row['target_uph_max'])) {
            $maxUph = (float)$row['target_uph_max'];
        }
        $midUph = ($minUph !== null && $maxUph !== null) ? (($minUph + $maxUph) / 2.0)
            : ($minUph ?? $maxUph);

        $endForCompute = $endAt;
        if ($action === 'close' && ($endForCompute === null || $endForCompute === '')) {
            $endForCompute = date('Y-m-d H:i:s');
        }
        $hours = ppr_recompute_hours(
            $hours,
            $startAt,
            $endForCompute,
            $businessDate,
            $breaks,
            $cross,
            $minUph,
            $maxUph,
            $prodRanges,
            false // open/edit: full-hour UPH per column (not clipped to now)
        );
        if ($action === 'close') {
            $missScrap = ppr_hours_unexplained_scrap($hours);
            if ($missScrap) {
                $pdo->rollBack();
                return ppr_logs_fail('Each scrap unit needs its own category and issue — not one code for the whole qty', 400, [
                    'unexplainedScrap' => $missScrap,
                ]);
            }
        }
        $hoursJson = ppr_jenc($hours);
        $hoursQty = ppr_hours_total_qty($hours);
        // Quantity field = sum of hourly good qtys when any hour filled; else keep legacy field
        $hasHourQty = false;
        foreach ($hours as $h) {
            if ($h['quantity'] !== null && $h['quantity'] !== '') {
                $hasHourQty = true;
                break;
            }
        }
        $quantity = $hasHourQty
            ? $hoursQty
            : (array_key_exists('quantity', $in) ? (float)$in['quantity'] : (float)$row['quantity']);
        if ($quantity < 0) {
            $pdo->rollBack();
            return ppr_logs_fail('quantity cannot be negative');
        }
        $planQty = array_key_exists('planQuantity', $in)
            ? (($in['planQuantity'] === '' || $in['planQuantity'] === null) ? null : max(0, (float)$in['planQuantity']))
            : (isset($row['plan_quantity']) ? (float)$row['plan_quantity'] : null);
        $qo = ppr_block_quality_and_oee($hours, $midUph !== null ? (float)$midUph : null, null);
        /* one moment for a running block's OEE and its pace: now, or its Finished-at when that is earlier */
        $cut = ppr_running_block_cut($endAt);
        if ($action !== 'close') {
            /* OP-49: a running block's OEE counts its logged hours only, the hour in progress up to now (or up to its
               Finished-at when that is earlier) - what closing at that moment would store (inc/ppr_core.php) */
            $qo = array_merge($qo, ppr_running_block_oee($hours, $midUph !== null ? (float)$midUph : null, $startAt,
                $cut, $businessDate, $breaks, $cross));
        }
        $behindN = 0;
        foreach ($hours as $h) {
            if (($h['band'] ?? '') === 'behind') $behindN++;
        }

        if ($action === 'update' || $action === 'addOvertime') {
            if ($endAt !== null && strtotime($endAt) <= strtotime($startAt)) {
                $pdo->rollBack();
                return ppr_logs_fail('Finished at must be after Start from');
            }
            /* Live metrics of the open block. OP-62 (David 2026-10-15): its pace follows the OP-49 rule - exactly the
               hours its OEE counts (begun and filled in, the hour in progress up to the cut): their parts, their stops
               and their run time (ppr_running_block_pace). Until then it counted every hour's parts and stops, the ones
               filled in ahead too, over the time to now - or to a Finished-at still ahead. The stored changeover /
               downtime stay the sums of every hour. */
            $coSec = ppr_hours_changeover_seconds($hours);
            $metrics = ppr_running_block_pace($hours, $startAt, $cut, $businessDate, $breaks, $cross);
            $pdo->prepare('UPDATE ppr_production_logs SET
                line_id=?, project_id=?, product_id=?, shift_id=?, business_date=?,
                start_at=?, end_at=?, quantity=?, remarks=?, items_json=?,
                target_uph=?, target_uph_min=?, target_uph_max=?, hours_json=?,
                overtime_hours=?, plan_quantity=?,
                good_quantity=?, scrap_quantity=?, rework_quantity=?, downtime_seconds=?,
                oee_availability=?, oee_performance=?, oee_quality=?, oee=?,
                gross_seconds=?, break_seconds=?, changeover_seconds=?, net_seconds=?, uph=?, cycle_seconds=?,
                anomaly=?, anomaly_note=?,
                updated_at=?
                WHERE id=?')->execute([
                $lineId, $projectId, $productId, $shiftId, $businessDate,
                $startAt, $endAt, $quantity, $remarks, $itemsJson,
                $midUph, $minUph, $maxUph, $hoursJson,
                $overtimeHours, $planQty,
                $qo['goodQuantity'], $qo['scrapQuantity'], $qo['reworkQuantity'], $qo['downtimeSeconds'],
                $qo['oeeAvailability'], $qo['oeePerformance'], $qo['oeeQuality'], $qo['oee'],
                $metrics['gross_seconds'], $metrics['break_seconds'], $coSec, $metrics['net_seconds'],
                $metrics['uph'], $metrics['cycle_seconds'],
                ($metrics['anomaly'] || $behindN > 0) ? 1 : 0,
                $behindN > 0 ? ("{$behindN} hour(s) behind min UPH") : $metrics['anomaly_note'],
                date('c'), $id,
            ]);
            $pdo->commit();
            $changed = ppr_logs_changed_fields($row, [
                'lineId' => $lineId, 'projectId' => $projectId, 'productId' => $productId, 'shiftId' => $shiftId,
                'businessDate' => $businessDate, 'startAt' => $startAt, 'endAt' => $endAt, 'hours' => $hours,
                'overtimeHours' => $overtimeHours, 'planQuantity' => $planQty, 'remarks' => $remarks,
            ]);
            $otNote = $overtimeHours > 0 ? " OT=+{$overtimeHours}h" : '';
            ppr_audit_log($pdo, [
                'action' => ($action === 'addOvertime' || !empty($in['addOvertime'])) ? 'log.overtime' : 'log.update',
                'entityType' => 'log',
                'entityId' => $id,
                'entityLabel' => $id,
                'summary' => "{$actor['username']} updated WorkBlock {$id} qty={$quantity} UPH=" . ($metrics['uph'] ?? 'n/a')
                    . ' CHG=' . ppr_hours_changeover_count($hours) . ' COsec=' . $coSec . $otNote
                    . ' hours=' . count($hours) . ($behindN ? " behind={$behindN}" : ''),
                'userId' => $actor['id'],
                'username' => $actor['username'],
                'displayName' => $actor['displayName'],
            ]);
            /* 2026-10-14: an open block whose entries changed - shaped like workblock.closed, plus what changed. A save
               that changes nothing (the matrix sent back as it is) dispatches nothing. */
            if ($changed !== []) {
                ppr_dispatch_webhooks($pdo, 'workblock.updated', [
                    'id' => $id,
                    'totalQty' => $quantity,
                    'uph' => $metrics['uph'] ?? null,
                    'netSeconds' => $metrics['net_seconds'] ?? null,
                    'changed' => $changed,
                ]);
            }
            return ppr_logs_ok(['log' => ppr_fetch_log($pdo, $id), 'behindHours' => $behindN]);
        }

        if ($action !== 'close') {
            $pdo->rollBack();
            return ppr_logs_fail('Unknown action');
        }

        if ($endAt === null || $endAt === '') {
            $endAt = date('Y-m-d H:i:s');
        }
        $start = new DateTimeImmutable($startAt);
        $end = new DateTimeImmutable($endAt);
        if ($end <= $start) {
            $pdo->rollBack();
            return ppr_logs_fail('Finished at must be after Start from');
        }

        // Recompute hours with final Finished-at (partial last hour allowed)
        $hours = ppr_recompute_hours(
            $hours,
            $startAt,
            $endAt,
            $businessDate,
            $breaks,
            $cross,
            $minUph,
            $maxUph,
            $prodRanges,
            true // closed: clip by real end
        );
        $hoursJson = ppr_jenc($hours);
        $hoursQty = ppr_hours_total_qty($hours);
        $hasHourQty = false;
        foreach ($hours as $h) {
            if ($h['quantity'] !== null && $h['quantity'] !== '') {
                $hasHourQty = true;
                break;
            }
        }
        $totalQty = $hasHourQty ? $hoursQty : ppr_total_quantity($quantity, $items);
        if ($hasHourQty) $quantity = $hoursQty;

        $coSec = ppr_hours_changeover_seconds($hours);
        $qoClose = ppr_block_quality_and_oee($hours, $midUph !== null ? (float)$midUph : null, null);
        $dtSec = (int)($qoClose['downtimeSeconds'] ?? 0);
        $metrics = ppr_compute_metrics($start, $end, $totalQty, $businessDate, $breaks, $cross, $coSec + $dtSec);
        $behindClose = 0;
        foreach ($hours as $h) {
            if (($h['band'] ?? '') === 'behind') $behindClose++;
        }

        $pdo->prepare('UPDATE ppr_production_logs SET
            line_id=?, project_id=?, product_id=?, shift_id=?, business_date=?,
            start_at=?, end_at=?, quantity=?, remarks=?, items_json=?,
            target_uph=?, target_uph_min=?, target_uph_max=?, hours_json=?,
            overtime_hours=?, plan_quantity=?,
            good_quantity=?, scrap_quantity=?, rework_quantity=?, downtime_seconds=?,
            oee_availability=?, oee_performance=?, oee_quality=?, oee=?,
            status=?, signed_by=?, signed_by_name=?, signed_at=?,
            gross_seconds=?, break_seconds=?, changeover_seconds=?, net_seconds=?, uph=?, cycle_seconds=?, anomaly=?, anomaly_note=?,
            updated_at=?
            WHERE id=?')->execute([
            $lineId, $projectId, $productId, $shiftId, $businessDate,
            $startAt, $endAt, $quantity, $remarks, $itemsJson,
            $midUph, $minUph, $maxUph, $hoursJson,
            $overtimeHours, $planQty,
            $qoClose['goodQuantity'], $qoClose['scrapQuantity'], $qoClose['reworkQuantity'], $qoClose['downtimeSeconds'],
            $qoClose['oeeAvailability'], $qoClose['oeePerformance'], $qoClose['oeeQuality'], $qoClose['oee'],
            'closed',
            $actor['id'],
            $actor['displayName'] ?: $actor['username'],
            date('c'),
            $metrics['gross_seconds'],
            $metrics['break_seconds'],
            $coSec,
            $metrics['net_seconds'],
            $metrics['uph'],
            $metrics['cycle_seconds'],
            ($metrics['anomaly'] || $behindClose > 0) ? 1 : 0,
            $behindClose > 0 ? ("{$behindClose} hour(s) behind min UPH") : $metrics['anomaly_note'],
            date('c'),
            $id,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $rngLabel = ($minUph !== null || $maxUph !== null)
        ? (($minUph ?? '—') . '–' . ($maxUph ?? '—'))
        : 'n/a';
    ppr_audit_log($pdo, [
        'action' => 'log.close',
        'entityType' => 'log',
        'entityId' => $id,
        'entityLabel' => $id,
        'summary' => "{$actor['username']} closed WorkBlock {$id} qty={$totalQty} net={$metrics['net_seconds']}s UPH="
            . ($metrics['uph'] ?? 'n/a') . " range={$rngLabel}"
            . ((string)($row['opened_by'] ?? '') !== '' && (string)$row['opened_by'] !== (string)$actor['id']
                ? (' on behalf of ' . ($row['opened_by_name'] ?? $row['opened_by']))
                : ''),
        'userId' => $actor['id'],
        'username' => $actor['username'],
        'displayName' => $actor['displayName'],
        'meta' => $metrics,
    ]);
    ppr_dispatch_webhooks($pdo, 'workblock.closed', [
        'id' => $id,
        'totalQty' => $totalQty,
        'uph' => $metrics['uph'] ?? null,
        'netSeconds' => $metrics['net_seconds'] ?? null,
    ]);

    return ppr_logs_ok(['log' => ppr_fetch_log($pdo, $id)]);
}

/* ================================================================== lines on / off for a shift */

/**
 * shift_lines.php GET: which lines are on for a business date + shift (a missing row = off).
 *
 * @param array<string,mixed> $q businessDate (default today), shiftId
 */
function ppr_shift_lines_get(PDO $pdo, array $q): array
{
    $businessDate = trim((string)($q['businessDate'] ?? date('Y-m-d')));
    $shiftId = trim((string)($q['shiftId'] ?? ''));
    if ($shiftId === '') return ppr_logs_fail('shiftId required');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) return ppr_logs_fail('Invalid businessDate');
    return ppr_logs_ok([
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'enabledLineIds' => ppr_shift_enabled_line_ids($pdo, $businessDate, $shiftId),
        'disabledLineIds' => ppr_shift_disabled_line_ids($pdo, $businessDate, $shiftId),
    ]);
}

/** May this account switch lines on or off for a shift? ppr.execute, ppr.planning or ppr.supervise. */
function ppr_shift_lines_may_set(?array $actor): bool
{
    return ppr_user_has_perm($actor, 'ppr.execute')
        || ppr_user_has_perm($actor, 'ppr.planning')
        || ppr_actor_is_master($actor);
}

/**
 * THE rules for switching lines on or off for a business date and shift - the one copy (OP-19, 2026-10-14). Every
 * switch goes through here: the shift-lines endpoint (ppr_shift_lines_set below - api/ppr/shift_lines.php, the REST v1
 * gateway's /shift-lines and the Hour board's line form) and the planner (ppr_schedule_set_lines_enabled() in
 * inc/ppr_schedule.php). The callers only read their own request and word their own answer.
 *   - ppr.execute, ppr.planning or ppr.supervise (ppr_shift_lines_may_set);
 *   - a business date Y-m-d and a shift that exists; at least one line;
 *   - every line exists and is one the actor may use (ppr_user_can_line);
 *   - switching OFF leaves a line on while it has a WorkBlock on that date and shift, open OR closed. The two copies
 *     disagreed here: the endpoint looked at open blocks only, the planner at both ("this shift already has
 *     production"); the stricter rule won for both;
 *   - stored through ppr_set_shift_line_enabled() in inc/ppr_core.php (a missing row = off), in one transaction;
 *   - one audit row per call, shift_line.on / shift_line.off, meta lineIds, applyIds, enabled, skipped (and via, when
 *     the caller names itself - the planner does).
 * The answer's data: applied and skipped, both in the order the lines were asked for.
 *
 * @param list<string> $lineIds
 * @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>}
 */
function ppr_shift_lines_switch(PDO $pdo, array $actor, string $businessDate, string $shiftId, array $lineIds, bool $enabled, ?string $via = null): array
{
    if (!ppr_shift_lines_may_set($actor)) {
        return ppr_logs_fail('Permission denied: ppr.execute', 403);
    }
    $businessDate = trim($businessDate);
    $shiftId = trim($shiftId);
    if ($shiftId === '' || $businessDate === '') return ppr_logs_fail('businessDate and shiftId required');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) return ppr_logs_fail('Invalid businessDate');

    $sstmt = $pdo->prepare('SELECT id FROM ppr_shifts WHERE id = ?');
    $sstmt->execute([$shiftId]);
    if (!$sstmt->fetch()) return ppr_logs_fail('Shift not found', 404);

    $ids = [];
    foreach ($lineIds as $lid) {
        $lid = trim((string)$lid);
        if ($lid !== '') $ids[] = $lid;
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) return ppr_logs_fail('lineId or lineIds required');

    $find = $pdo->prepare('SELECT * FROM ppr_lines WHERE id = ?');
    foreach ($ids as $lid) {
        $find->execute([$lid]);
        $line = $find->fetch();
        if (!$line) return ppr_logs_fail('Line not found: ' . $lid, 404);
        if (!ppr_user_can_line($actor, $line)) {
            return ppr_logs_fail('You are not allowed to log this line', 403, [
                'lineId' => $line['id'] ?? null,
                'projectId' => $line['project_id'] ?? $line['projectId'] ?? null,
                'workshopId' => $line['cmms_workshop_id'] ?? null,
            ]);
        }
    }
    $skipped = [];
    $applyIds = $ids;
    if (!$enabled) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $busy = $pdo->prepare("SELECT DISTINCT line_id FROM ppr_production_logs
            WHERE voided = 0 AND status IN ('open', 'closed') AND business_date = ? AND shift_id = ? AND line_id IN ($ph)");
        $busy->execute(array_merge([$businessDate, $shiftId], $ids));
        $busyLines = array_fill_keys(array_map('strval', $busy->fetchAll(PDO::FETCH_COLUMN)), true);
        if ($busyLines) {
            $skipped = array_values(array_filter($ids, static fn($l) => isset($busyLines[$l])));
            $applyIds = array_values(array_filter($ids, static fn($l) => !isset($busyLines[$l])));
        }
    }
    $pdo->beginTransaction();
    try {
        foreach ($applyIds as $lid) {
            ppr_set_shift_line_enabled($pdo, $businessDate, $shiftId, $lid, $enabled, $actor);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $meta = ['lineIds' => $ids, 'applyIds' => $applyIds, 'enabled' => $enabled, 'skipped' => $skipped];
    if ($via !== null) $meta['via'] = $via;
    ppr_audit_log($pdo, [
        'action' => $enabled ? 'shift_line.on' : 'shift_line.off',
        'entityType' => 'shift_line',
        'entityId' => $shiftId,
        'entityLabel' => $businessDate . ' / ' . $shiftId,
        'summary' => ($actor['username'] ?? '') . ' turned ' . ($enabled ? 'on' : 'off') . ' ' . count($applyIds) . ' line(s) for ' . $businessDate
            . ($skipped ? (' · left ' . count($skipped) . ' on (WorkBlock)') : ''),
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
        'meta' => $meta,
    ]);
    return ppr_logs_ok(['applied' => $applyIds, 'skipped' => $skipped]);
}

/**
 * shift_lines.php POST: action set (lineId) | setMany (lineIds), enabled (default true). The rules are
 * ppr_shift_lines_switch()'s; this reads the endpoint's request and answers in the endpoint's recorded shape. A line
 * that still has a WorkBlock on the shift (open or closed, since 2026-10-14) is not switched off - it is left on and
 * reported in skippedLineIds.
 *
 * @param array<string,mixed> $in
 */
function ppr_shift_lines_set(PDO $pdo, array $actor, array $in): array
{
    /* first, as it always was: a caller without the permission is refused before its request is read */
    if (!ppr_shift_lines_may_set($actor)) {
        return ppr_logs_fail('Permission denied: ppr.execute', 403);
    }
    $businessDate = trim((string)($in['businessDate'] ?? ''));
    $shiftId = trim((string)($in['shiftId'] ?? ''));
    $action = strtolower(trim((string)($in['action'] ?? 'set')));
    $ids = [];
    if ($action === 'setmany') {
        if (!empty($in['lineIds']) && is_array($in['lineIds'])) {
            foreach ($in['lineIds'] as $lid) {
                $ids[] = trim((string)$lid);
            }
        }
    } else {
        $ids[] = trim((string)($in['lineId'] ?? ''));
    }
    $enabled = array_key_exists('enabled', $in) ? !empty($in['enabled']) : true;

    $r = ppr_shift_lines_switch($pdo, $actor, $businessDate, $shiftId, $ids, $enabled);
    if (!$r['ok']) return $r;
    return ppr_logs_ok([
        'message' => 'Updated',
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'enabledLineIds' => ppr_shift_enabled_line_ids($pdo, $businessDate, $shiftId),
        'disabledLineIds' => ppr_shift_disabled_line_ids($pdo, $businessDate, $shiftId),
        'archivedCount' => 0,
        'archived' => [],
        'skippedLineIds' => $r['data']['skipped'],
    ]);
}

/* ================================================================== the Hour board page (_ppr/logging.php) */

/** A page message: the translation when the page loaded inc/i18n.php (it always does), else the key. */
function ppr_logs_t(string $key, array $vars = []): string
{
    return function_exists('__') ? __($key, $vars) : $key;
}

/**
 * The page's words for an answer of the shared functions: the API speaks English to its clients; a person on the
 * floor reads their own language. Unknown messages pass through unchanged.
 *
 * @param array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} $r
 */
function ppr_logs_page_message(array $r): string
{
    $msg = (string)$r['error'];
    if (str_starts_with($msg, PPR_PAGE_MESSAGE_SHIFT_WINDOW)) {
        return ppr_logs_t('ppr.logging.err_start_shift', ['from' => (string)($r['extra']['shiftFrom'] ?? ''), 'to' => (string)($r['extra']['shiftTo'] ?? '')]);
    }
    return ppr_page_message($msg);
}

/** One ppr_shifts row, or null. */
function ppr_logs_shift(PDO $pdo, string $id): ?array
{
    if ($id === '') return null;
    $st = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** @return list<array<string,mixed>> the shift's breaks */
function ppr_logs_breaks(PDO $pdo, string $shiftId): array
{
    $st = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ? ORDER BY start_time');
    $st->execute([$shiftId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * The lines this account may log: active lines that ppr_user_can_line() grants (the rule every write applies),
 * each with the projects it accepts (its lock and its workshop's brands).
 *
 * @return array<string, array<string,mixed>> keyed by line id, in sort order
 */
function ppr_logs_lines(PDO $pdo, array $actor): array
{
    $rows = $pdo->query('SELECT id, code, name, project_id, cmms_workshop_id, sort_order FROM ppr_lines WHERE active = 1 ORDER BY sort_order, code, name')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $l) {
        if (!ppr_user_can_line($actor, $l, true)) continue;
        $l['mapped'] = ppr_line_mapped_project_ids($l);
        $out[(string)$l['id']] = $l;
    }
    return $out;
}

/** @return array<string,string> project id => name (every project; inactive ones still name old blocks) */
function ppr_logs_projects(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SELECT id, name FROM ppr_projects ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR) ?: []);
}

/** @return list<array{id:string,code:string,name:string}> active reason codes of one kind */
function ppr_logs_reason_codes(PDO $pdo, string $kind): array
{
    $st = $pdo->prepare('SELECT id, code, name FROM ppr_reason_codes WHERE kind = ? AND active = 1 ORDER BY sort_order, name');
    $st->execute([$kind]);
    return array_map(static fn($r) => ['id' => (string)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name']],
                     $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

/**
 * Active products of some projects (the opening product of a block, the product of an hour), labelled the way the
 * rest of PPR labels them (part number first).
 *
 * @param list<string> $projectIds
 * @return list<array{id:string,projectId:string,label:string,min:?float,max:?float}>
 */
function ppr_logs_products(PDO $pdo, array $projectIds, int $limit = 3000): array
{
    $projectIds = array_values(array_unique(array_filter(array_map('strval', $projectIds))));
    if (!$projectIds) return [];
    $ph = implode(',', array_fill(0, count($projectIds), '?'));
    $st = $pdo->prepare("SELECT * FROM ppr_products WHERE active = 1 AND project_id IN ($ph) ORDER BY name, code LIMIT " . max(1, $limit));
    $st->execute($projectIds);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $p = ppr_product_row($r);
        $out[] = ['id' => (string)$p['id'], 'projectId' => (string)$p['projectId'], 'label' => (string)($p['label'] !== '' ? $p['label'] : $p['name']),
                  'min' => $p['targetUphMin'], 'max' => $p['targetUphMax']];
    }
    return $out;
}

/**
 * What the schedule planned for each line on this date + shift (the planner's rows, first product first), with the
 * product labels - the start form pre-fills the plan quantity from it. Read only; the schedule is the Scheduling
 * page's.
 *
 * @return array<string, list<array{productId:string,expectedQty:float,label:string}>>
 */
function ppr_logs_schedule(PDO $pdo, string $date, string $shiftId): array
{
    $st = $pdo->prepare('SELECT s.line_id, s.product_id, s.expected_qty, p.id AS pid, p.name, p.code, p.family_name, p.target_uph, p.target_uph_min, p.target_uph_max
        FROM ppr_schedule_rows s LEFT JOIN ppr_products p ON p.id = s.product_id
        WHERE s.business_date = ? AND s.shift_id = ? ORDER BY s.line_id, s.sort_order, s.product_id');
    $st->execute([$date, $shiftId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $label = (string)$r['product_id'];
        if ($r['pid'] !== null) {
            $p = ppr_product_row(['id' => $r['pid'], 'name' => $r['name'], 'code' => $r['code'], 'family_name' => $r['family_name'],
                                  'target_uph' => $r['target_uph'], 'target_uph_min' => $r['target_uph_min'], 'target_uph_max' => $r['target_uph_max']]);
            $label = (string)($p['label'] !== '' ? $p['label'] : $label);
        }
        $out[(string)$r['line_id']][] = ['productId' => (string)$r['product_id'], 'expectedQty' => (float)$r['expected_qty'], 'label' => $label];
    }
    return $out;
}

/**
 * The WorkBlocks of one date + shift that this account may see on the board: the list api/ppr/logs.php answers
 * (ppr_logs_get), then ppr_user_can_project() on each. The API's list treats an EMPTY project list as "no filter"
 * (its contract, kept); the page does not - an account cut off from every project sees no block, and one with
 * a project list sees those projects only, as the lines it may pick.
 *
 * @return list<array<string,mixed>> ppr_log_row_enriched() rows
 */
function ppr_logs_shift_logs(PDO $pdo, array $actor, string $date, string $shiftId): array
{
    $res = ppr_logs_get($pdo, $actor, ['businessDate' => $date, 'shiftId' => $shiftId, 'limit' => 500]);
    $logs = $res['ok'] ? $res['data']['logs'] : [];
    return array_values(array_filter($logs, static fn($l) => ppr_user_can_project($actor, (string)($l['projectId'] ?? ''))));
}

/** The core's ppr_actor_can_mutate_workblock() for an enriched log (camelCase keys). */
function ppr_logs_can_mutate(array $actor, array $log): bool
{
    return ppr_actor_can_mutate_workblock($actor, [
        'id' => $log['id'] ?? null,
        'project_id' => $log['projectId'] ?? '',
        'opened_by' => $log['openedBy'] ?? '',
    ]);
}

/**
 * Where an hour of a WorkBlock stands against the clock: past / current / future, whether something was logged,
 * and whether it is missing (ended more than the 20-minute grace ago with nothing in it - the backfill rule).
 *
 * @param array<string,mixed> $h
 * @return array{state:string,filled:bool,due:bool,missing:bool}
 */
function ppr_logs_hour_state(array $h, int $now): array
{
    $s = strtotime((string)($h['hourStart'] ?? '')) ?: 0;
    $e = strtotime((string)($h['hourEnd'] ?? '')) ?: 0;
    $state = $now < $s ? 'future' : ($now < $e ? 'current' : 'past');
    $filled = ppr_hour_has_entry($h);
    /* a slot that is all scheduled break (a 20:00-20:05 tail inside a break) has no time to make anything in: it is
       not due and never missing - it showed as "6 / 7 hours logged" on a finished block (OP-39). A stored hour from
       before availableSeconds existed counts as due, as it always did. */
    $due = !array_key_exists('availableSeconds', $h) || (int)$h['availableSeconds'] > 0;
    return ['state' => $state, 'filled' => $filled, 'due' => $due, 'missing' => !$filled && $due && $state === 'past' && $now > $e + 1200];
}

/**
 * One shift on the floor: the lines this account may log (filtered), whether each is on, its WorkBlocks and how far
 * their hours are logged, and the shift's numbers.
 *
 * The WorkBlocks come from ppr_logs_get() - the list api/ppr/logs.php answers, with its project scope - so the board
 * shows exactly what the API shows this account. Everybody sees every block of their projects (who opened it is
 * shown); whether they may change it is ppr_actor_can_mutate_workblock(), as on every write.
 *
 * @param array{proj?:string,q?:string,show?:string} $f
 * @return array<string,mixed>
 */
function ppr_logs_board(PDO $pdo, array $actor, string $date, array $shift, array $f = []): array
{
    $shiftId = (string)$shift['id'];
    $lines = ppr_logs_lines($pdo, $actor);
    $logs = ppr_logs_shift_logs($pdo, $actor, $date, $shiftId);
    $enabled = array_fill_keys(ppr_shift_enabled_line_ids($pdo, $date, $shiftId), true);
    $sched = ppr_logs_schedule($pdo, $date, $shiftId);
    $now = time();

    $byLine = [];
    foreach ($logs as $log) {
        $byLine[(string)$log['lineId']][] = $log;
    }
    $proj = (string)($f['proj'] ?? '');
    $q = mb_strtolower(trim((string)($f['q'] ?? '')));
    $show = (string)($f['show'] ?? '');
    $rows = [];
    $projectsSeen = [];
    $summarise = static function (array $blocks) use ($now): array {
        $open = null;
        foreach ($blocks as $b) { if (($b['status'] ?? '') === 'open') { $open = $b; break; } }
        $main = $open ?? ($blocks[0] ?? null);
        $past = 0; $filled = 0; $missing = 0;
        foreach (($main['hours'] ?? []) as $h) {
            $hs = ppr_logs_hour_state($h, $now);
            if ($hs['state'] !== 'future' && ($hs['due'] || $hs['filled'])) { $past++; if ($hs['filled']) $filled++; }
            if ($hs['missing']) $missing++;
        }
        return ['open' => $open, 'main' => $main, 'hoursPast' => $past, 'hoursFilled' => $filled, 'missing' => $missing];
    };
    foreach ($lines as $lid => $l) {
        foreach ($l['mapped'] as $pid) { $projectsSeen[$pid] = true; }
        if ($proj !== '' && !in_array($proj, $l['mapped'], true)) continue;
        if ($q !== '' && !str_contains(mb_strtolower($l['code'] . ' ' . $l['name']), $q)) {
            $digits = (string)preg_replace('/\D+/', '', $q);
            if (strlen($digits) < 2 || !str_contains((string)preg_replace('/\D+/', '', (string)$l['code']), $digits)) continue;
        }
        $blocks = $byLine[$lid] ?? [];
        $on = isset($enabled[$lid]);
        $row = ['line' => $l, 'on' => $on, 'blocks' => $blocks, 'schedule' => $sched[$lid] ?? [], 'orphan' => false] + $summarise($blocks);
        if ($show === 'on' && !$on) continue;
        if ($show === 'off' && $on) continue;
        if ($show === 'missing' && $row['missing'] === 0) continue;
        $rows[$lid] = $row;
    }
    /* blocks on a line this account cannot pick any more (deactivated mid-shift) still belong on the board */
    if ($proj === '' && $q === '' && $show === '') {
        foreach ($byLine as $lid => $blocks) {
            if (isset($lines[$lid])) continue;
            $rows[$lid] = ['line' => ['id' => $lid, 'code' => '', 'name' => (string)($blocks[0]['lineName'] ?? $lid), 'project_id' => null, 'mapped' => []],
                           'on' => isset($enabled[$lid]), 'blocks' => $blocks, 'schedule' => $sched[$lid] ?? [], 'orphan' => true] + $summarise($blocks);
        }
    }
    return [
        'rows' => $rows,
        'lineCount' => count($lines),
        'onCount' => count(array_filter(array_keys($lines), static fn($id) => isset($enabled[$id]))),
        'logs' => $logs,
        'projectIds' => array_keys($projectsSeen),
        'kpis' => ppr_logs_shift_kpis($pdo, $date, $shiftId, $logs),
    ];
}

/**
 * The shift's numbers over every WorkBlock of the shift in scope (open and closed): the summary
 * ppr_analytics_dashboard() builds, passed through ppr_analytics_dashboard_kpis() - so output against plan uses the
 * schedule's expected quantity per line when one is saved, else the blocks' own plan, exactly like the Live board
 * and the shift report.
 *
 * @param list<array<string,mixed>> $logs ppr_log_row_enriched() rows
 * @return array<string,int|float|null>
 */
function ppr_logs_shift_kpis(PDO $pdo, string $date, string $shiftId, array $logs): array
{
    require_once __DIR__ . '/ppr_analytics.php';
    $summary = ['openCount' => 0, 'behindHours' => 0, 'totalQty' => 0, 'avgUph' => null];
    $uphSum = 0.0;
    $uphN = 0;
    $closed = 0;
    $rework = 0.0;
    foreach ($logs as $log) {
        if (($log['status'] ?? '') === 'open') { $summary['openCount']++; } else { $closed++; }
        $summary['totalQty'] += (float)($log['totalQuantity'] ?? $log['quantity'] ?? 0);
        if ($log['uph'] !== null) { $uphSum += (float)$log['uph']; $uphN++; }
        foreach ($log['hours'] ?? [] as $h) {
            if (($h['band'] ?? '') === 'behind') $summary['behindHours']++;
        }
        $rework += (float)($log['reworkQuantity'] ?? 0);
    }
    if ($uphN > 0) $summary['avgUph'] = $uphSum / $uphN;
    $k = ppr_analytics_dashboard_kpis($pdo, ['summary' => $summary, 'logs' => $logs, 'businessDate' => $date, 'shiftId' => $shiftId]);
    $made = (float)$k['goodQty'] + (float)$k['scrapQty'];
    $k['closedCount'] = $closed;
    $k['blockCount'] = count($logs);
    $k['reworkQty'] = $rework;
    $k['scrapPct'] = $made > 0 ? (float)$k['scrapQty'] / $made : null;
    return $k;
}

/**
 * The hour matrix of one WorkBlock as the page and its script use it. Every number in it was computed by the
 * server (ppr_log_row_enriched() -> ppr_recompute_hours / ppr_block_quality_and_oee / ppr_running_block_oee - the OEE
 * of a running block counts its logged hours only, OP-49 / ppr_compute_metrics); the script recomputes the same way
 * while somebody types and replaces its numbers with these after each save.
 *
 * @param array<string,mixed> $log ppr_log_row_enriched() / ppr_fetch_log() result
 * @param list<array<string,mixed>> $breaks
 * @return array<string,mixed>
 */
function ppr_logs_block_model(array $actor, array $log, array $shift, array $breaks): array
{
    $now = time();
    $open = ($log['status'] ?? '') === 'open' && empty($log['voided']);
    $canEdit = $open && ppr_user_has_perm($actor, 'ppr.execute') && ppr_logs_can_mutate($actor, $log);
    $prodMap = is_array($log['productMap'] ?? null) ? $log['productMap'] : [];
    $label = static function (string $pid) use ($prodMap): string {
        $p = $prodMap[$pid] ?? null;
        return is_array($p) ? (string)(($p['label'] ?? '') !== '' ? $p['label'] : ($p['name'] ?? $pid)) : $pid;
    };
    $ranges = [];
    foreach ($prodMap as $pid => $p) {
        $ranges[(string)$pid] = ['min' => $p['targetUphMin'] ?? null, 'max' => $p['targetUphMax'] ?? null];
    }
    $hours = [];
    $behind = 0;
    foreach (array_values($log['hours'] ?? []) as $i => $h) {
        $st = ppr_logs_hour_state($h, $now);
        $segs = ppr_hour_segments_from_raw($h, (string)($log['productId'] ?? ''));
        $run = null; $co = null; $dt = null;
        $extraRuns = []; $extraCo = 0; $extraDt = 0;
        foreach ($segs as $s) {
            $t = $s['type'] ?? 'run';
            if ($t === 'run') {
                if ($run === null) { $run = $s; continue; }
                $extraRuns[] = ['productId' => (string)($s['productId'] ?? ''), 'label' => $label((string)($s['productId'] ?? '')),
                                'good' => $s['quantity'] ?? null, 'scrap' => $s['scrapQty'] ?? null, 'rework' => $s['reworkQty'] ?? null];
            } elseif ($t === 'changeover') {
                if ($co === null) { $co = $s; continue; }
                $extraCo += (int)($s['durationSec'] ?? 0);
            } elseif ($t === 'downtime') {
                if ($dt === null) { $dt = $s; continue; }
                $extraDt += (int)($s['durationSec'] ?? 0);
            }
        }
        $run ??= ['productId' => (string)($h['productId'] ?? $log['productId'] ?? ''), 'quantity' => null, 'scrapQty' => null, 'reworkQty' => null];
        $finds = [];
        $scrap = $run['scrapQty'] ?? null;
        if ($scrap !== null && (float)$scrap > 0) {
            foreach (ppr_scrap_items_from_seg($run, (string)$h['hourStart'], true) as $it) {
                $finds[] = ['codeId' => (string)$it['codeId'], 'note' => (string)$it['note'], 'at' => (string)$it['at']];
            }
        }
        if (($h['band'] ?? '') === 'behind') $behind++;
        $pid = (string)($run['productId'] ?? '');
        $hours[] = [
            'i' => $i,
            'hourStart' => (string)$h['hourStart'],
            'hourEnd' => (string)$h['hourEnd'],
            'state' => $st['state'],
            'filled' => $st['filled'],
            'missing' => $st['missing'],
            'backfilled' => !empty($h['backfilled']),
            'editable' => $canEdit && ppr_hour_is_editable_for_user($actor, (string)$h['hourStart'], $now),
            'productId' => $pid,
            'productLabel' => $label($pid),
            'good' => $run['quantity'] ?? null,
            'scrap' => $scrap,
            'rework' => $run['reworkQty'] ?? null,
            'finds' => $finds,
            'coMin' => $co !== null ? round(((int)($co['durationSec'] ?? 0)) / 60, 2) : 0,
            'dtMin' => $dt !== null ? round(((int)($dt['durationSec'] ?? 0)) / 60, 2) : 0,
            'dtCode' => $dt !== null ? (string)($dt['codeId'] ?? '') : '',
            'dtNote' => $dt !== null ? (string)($dt['note'] ?? '') : '',
            'extraRuns' => $extraRuns,
            'extraCoSec' => $extraCo,
            'extraDtSec' => $extraDt,
            'note' => (string)($h['note'] ?? ''),
            'availableSeconds' => (int)($h['availableSeconds'] ?? 0),
            'netSeconds' => (int)($h['netSeconds'] ?? 0),
            'goodQuantity' => $h['goodQuantity'] ?? $h['quantity'] ?? null,
            'scrapQuantity' => $h['scrapQuantity'] ?? null,
            'reworkQuantity' => $h['reworkQuantity'] ?? null,
            'changeoverSeconds' => (int)($h['changeoverSeconds'] ?? 0),
            'downtimeSeconds' => (int)($h['downtimeSeconds'] ?? 0),
            'uph' => $h['uph'] ?? null,
            'band' => (string)($h['band'] ?? 'none'),
            'targetUphMin' => $h['targetUphMin'] ?? null,
            'targetUphMax' => $h['targetUphMax'] ?? null,
        ];
    }
    $good = $log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'] ?? null;
    $scrap = (float)($log['scrapQuantity'] ?? 0);
    $plan = $log['planQuantity'] ?? null;
    $made = (float)$good + $scrap;
    return [
        'id' => (string)$log['id'],
        'status' => (string)$log['status'],
        'lineId' => (string)$log['lineId'],
        'lineName' => (string)($log['lineName'] ?? $log['lineId']),
        'projectId' => (string)$log['projectId'],
        'projectName' => (string)($log['projectName'] ?? $log['projectId']),
        'productId' => (string)$log['productId'],
        'productLabel' => $label((string)$log['productId']),
        'openedBy' => (string)($log['openedBy'] ?? ''),
        'openedByName' => (string)($log['openedByName'] ?? ''),
        'signedByName' => (string)($log['signedByName'] ?? ''),
        'mine' => (string)($log['openedBy'] ?? '') === (string)($actor['id'] ?? ''),
        'canEdit' => $canEdit,
        /* why a block is read-only: another project, or a colleague's block without the shift-handover permission */
        'inProject' => trim((string)$log['projectId']) !== '' && ppr_user_can_project($actor, trim((string)$log['projectId'])),
        'supervise' => ppr_user_is_master($actor),
        'startAt' => (string)$log['startAt'],
        'endAt' => (string)($log['endAt'] ?? ''),
        'businessDate' => (string)$log['businessDate'],
        'cross' => !empty($shift['crosses_midnight']),
        'breaks' => array_map(static fn($b) => ['start' => substr((string)$b['start_time'], 0, 8), 'end' => substr((string)$b['end_time'], 0, 8)], $breaks),
        'planQuantity' => $plan,
        'remarks' => (string)($log['remarks'] ?? ''),
        'overtimeHours' => (int)($log['overtimeHours'] ?? 0),
        'targetUphMin' => $log['targetUphMin'] ?? null,
        'targetUphMax' => $log['targetUphMax'] ?? null,
        'ranges' => $ranges,
        'hours' => $hours,
        'serverNow' => date('Y-m-d H:i:s', $now),
        'kpis' => [
            'good' => $good,
            'plan' => $plan,
            'attainment' => ($plan !== null && (float)$plan > 0 && $good !== null) ? (float)$good / (float)$plan : null,
            'uph' => $log['uph'] ?? null,
            'band' => (string)($log['band'] ?? 'none'),
            'behindHours' => $behind,
            'scrap' => $scrap,
            'scrapPct' => $made > 0 ? $scrap / $made : null,
            'rework' => (float)($log['reworkQuantity'] ?? 0),
            'downtimeSeconds' => (int)($log['downtimeSeconds'] ?? 0),
            'changeoverSeconds' => (int)($log['changeoverSeconds'] ?? 0),
            'netSeconds' => $log['netSeconds'] ?? null,
            'cycleSeconds' => $log['cycleSeconds'] ?? null,
            'oee' => $log['oee'] ?? null,
            'oeeAvailability' => $log['oeeAvailability'] ?? null,
            'oeePerformance' => $log['oeePerformance'] ?? null,
            'oeeQuality' => $log['oeeQuality'] ?? null,
        ],
    ];
}

/** A number the page accepts: '' / null -> null; a finite number in [$min, $max] -> float; anything else -> false. */
function ppr_logs_num(mixed $v, float $min, float $max): float|null|false
{
    if ($v === null || $v === '') return null;
    if (is_bool($v) || is_array($v) || !is_numeric($v)) return false;
    $f = (float)$v;
    if (!is_finite($f) || $f < $min || $f > $max) return false;
    return $f;
}

/**
 * A local date and time from a form: the datetime-local value (Y-m-dTH:i[:s]) or what the page-wide picker of
 * js/wcc-ui.js shows and may post (m/d/Y H:i) - the pattern of ppcl_exe_local_ts(). 'Y-m-d H:i:s', or null when
 * it is neither or not a real date.
 */
function ppr_logs_local_dt(string $s): ?string
{
    require_once __DIR__ . '/local_datetime.php';   /* the one shared reader, since 2026-10-14 */
    $d = wcc_local_datetime($s);
    return $d === null ? null : $d->format('Y-m-d H:i:s');
}

/** A scalar request field as a trimmed string ('' for anything else). */
function ppr_logs_str(mixed $v): string
{
    return is_scalar($v) ? trim((string)$v) : '';
}

/**
 * The Hour board's value rules for hours sent to the API (David 2026-10-22: "API = page"; the companion session's
 * review found the API storing what the page refuses). Checked on the RAW input, before ppr_normalize_hours_input(),
 * which turns a negative quantity into 0 - that hid the error. Per hour: quantities numbers from 0 (good and rework at
 * most 100000, scrap at most 10000 and whole parts), a stop or changeover 0-60 minutes, a stop of any length needs a
 * reason that exists, scrap reason codes exist, notes at most 500 (hour) and 200 (stop, scrap find) characters.
 * Products are not checked here: the API already refuses an unknown one (404) or another project's (403). Returns the page's message for the first breach, or null.
 *
 * @param array<string,mixed> $row the WorkBlock row (project_id)
 * @param list<mixed> $hoursRaw the request's hours, each already known to carry hourStart and hourEnd
 */
function ppr_logs_api_hours_rule(PDO $pdo, array $row, array $hoursRaw): ?string
{
    $dt = [];
    foreach (ppr_logs_reason_codes($pdo, 'downtime') as $c) { $dt[(string)$c['id']] = true; }
    $sc = [];
    foreach (ppr_logs_reason_codes($pdo, 'scrap') as $c) { $sc[(string)$c['id']] = true; }
    $long = static fn($v, int $n): bool => is_string($v) && mb_strlen(trim($v)) > $n;
    foreach ($hoursRaw as $h) {
        if (!is_array($h)) { return ppr_logs_t('ppr.logging.err_hour'); }
        $hs = (string)($h['hourStart'] ?? $h['hour_start'] ?? '');
        $he = (string)($h['hourEnd'] ?? $h['hour_end'] ?? '');
        $label = ['hour' => date('H:i', (int)strtotime($hs)) . '–' . date('H:i', (int)strtotime($he))];
        if ($long($h['note'] ?? $h['hourNote'] ?? null, 500)) { return ppr_logs_t('ppr.logging.err_text', ['n' => 500]); }
        $segs = is_array($h['segments'] ?? null) && $h['segments'] !== []
            ? $h['segments']
            : [['type' => 'run', 'productId' => $h['productId'] ?? $h['product_id'] ?? '', 'quantity' => $h['quantity'] ?? null]];
        foreach ($segs as $s) {
            if (!is_array($s)) { return ppr_logs_t('ppr.logging.err_qty', $label); }
            $type = strtolower(trim((string)($s['type'] ?? 'run')));
            $isDt = $type === 'downtime' || $type === 'down';
            if ($isDt || $type === 'changeover' || !empty($s['changeover'])) {
                $secs = null;
                if (($s['durationSec'] ?? null) !== null && $s['durationSec'] !== '') {
                    $secs = ppr_logs_num($s['durationSec'], 0, 3600);
                } elseif (($s['durationMin'] ?? null) !== null && $s['durationMin'] !== '') {
                    $m = ppr_logs_num($s['durationMin'], 0, 60);
                    $secs = $m === false ? false : $m * 60;
                }
                if ($secs === false) { return ppr_logs_t('ppr.logging.err_minutes', $label); }
                if ($isDt) {
                    $code = trim((string)($s['codeId'] ?? $s['code_id'] ?? ''));
                    if ($code !== '' && !isset($dt[$code])) { return ppr_logs_t('ppr.logging.err_dt_code', $label); }
                    if ((float)$secs > 0 && $code === '') { return ppr_logs_t('ppr.logging.err_dt_reason', $label); }
                    if ($long($s['note'] ?? null, 200)) { return ppr_logs_t('ppr.logging.err_text', ['n' => 200]); }
                }
                continue;
            }
            /* products: the API already answers 404 (no such product) / 403 (another project's) further on */
            foreach (['quantity' => 100000, 'goodQty' => 100000, 'reworkQty' => 100000] as $k => $max) {
                if (array_key_exists($k, $s) && ppr_logs_num($s[$k], 0, $max) === false) { return ppr_logs_t('ppr.logging.err_qty', $label); }
            }
            if (array_key_exists('scrapQty', $s)) {
                $q = ppr_logs_num($s['scrapQty'], 0, 10000);
                if ($q === false) { return ppr_logs_t('ppr.logging.err_qty', $label); }
                if ($q !== null && floor($q) !== $q) { return ppr_logs_t('ppr.logging.err_scrap_whole', $label); }
            }
            foreach (is_array($s['scrapItems'] ?? null) ? $s['scrapItems'] : [] as $it) {
                $code = is_array($it) ? trim((string)($it['codeId'] ?? '')) : '';
                if (!is_array($it) || ($code !== '' && !isset($sc[$code]))) { return ppr_logs_t('ppr.logging.err_scrap_code', $label); }
                if ($long($it['note'] ?? null, 200)) { return ppr_logs_t('ppr.logging.err_text', ['n' => 200]); }
            }
        }
    }
    return null;
}

/**
 * The page's save of a WorkBlock's hours (one hour or every changed hour), plan quantity and remarks. Since
 * 2026-10-22 the API applies the same value rules (ppr_logs_api_hours_rule(), David: "API = page"); what stays the
 * page's own: a future hour is refused even when sent unchanged (the API, since 2026-10-14, refuses it
 * when it carries new values), a downtime needs a
 * reason, reason codes and products must exist, every number is checked instead of clamped, and scrap is whole
 * parts with one find per part. What the browser sends is only what a person typed - totals, rates and every
 * derived number are recomputed by ppr_logs_change(), the API's own update.
 *
 * Each hour: {hourStart, productId, good, scrap, rework, coMin, dtMin, dtCode, dtNote, note, finds: [{codeId, note, at}]}.
 * Segments the page does not edit (a second product or a second stop in one hour, written through the API) are kept.
 *
 * @param array<string,mixed> $body
 */
function ppr_logs_page_save(PDO $pdo, array $actor, array $body): array
{
    $fail = static fn(string $key, array $vars = []): array => ppr_logs_fail(ppr_logs_t($key, $vars), 422);
    $id = ppr_logs_str($body['id'] ?? null);
    if ($id === '' || strlen($id) > 64) return $fail('ppr.logging.err_block');
    $st = $pdo->prepare('SELECT * FROM ppr_production_logs WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['voided'] === 1) return $fail('ppr.logging.err_block');
    if (!ppr_user_has_perm($actor, 'ppr.execute')) return $fail('ppr.logging.err_perm');
    if (!ppr_actor_can_mutate_workblock($actor, $row)) {
        $pid = trim((string)($row['project_id'] ?? ''));
        return $fail($pid !== '' && ppr_user_can_project($actor, $pid) ? 'ppr.logging.err_not_own' : 'ppr.logging.err_not_yours');
    }
    if ($row['status'] !== 'open') return $fail('ppr.logging.err_closed');

    $in = ['id' => $id, 'action' => 'update'];
    if (array_key_exists('planQuantity', $body)) {
        $plan = ppr_logs_num($body['planQuantity'], 0, 10000000);
        if ($plan === false) return $fail('ppr.logging.err_plan');
        $in['planQuantity'] = $plan;
    }
    if (array_key_exists('remarks', $body)) {
        if (!is_string($body['remarks']) || mb_strlen((string)$body['remarks']) > 500) return $fail('ppr.logging.err_text', ['n' => 500]);
        $in['remarks'] = trim((string)$body['remarks']);
    }

    $hoursIn = $body['hours'] ?? [];
    if (!is_array($hoursIn) || count($hoursIn) > 40) return $fail('ppr.logging.err_hour');
    if ($hoursIn !== []) {
        $stored = [];
        foreach (ppr_jdec($row['hours_json'] ?? null, []) as $h) {
            if (is_array($h) && !empty($h['hourStart'])) $stored[ppr_hour_slot_key((string)$h['hourStart'])] = $h;
        }
        $dtCodes = [];
        foreach (ppr_logs_reason_codes($pdo, 'downtime') as $c) { $dtCodes[$c['id']] = $c; }
        $scrapCodes = [];
        foreach (ppr_logs_reason_codes($pdo, 'scrap') as $c) { $scrapCodes[$c['id']] = true; }
        $products = [];
        foreach (ppr_logs_products($pdo, [(string)$row['project_id']]) as $p) { $products[$p['id']] = true; }
        $now = time();
        $out = [];
        $seen = [];
        foreach ($hoursIn as $h) {
            if (!is_array($h)) return $fail('ppr.logging.err_hour');
            $key = ppr_hour_slot_key(ppr_logs_str($h['hourStart'] ?? null));
            if (!isset($stored[$key]) || isset($seen[$key])) return $fail('ppr.logging.err_hour');
            $seen[$key] = true;
            $slot = $stored[$key];
            $hsTs = (int)strtotime((string)$slot['hourStart']);
            $heTs = (int)strtotime((string)$slot['hourEnd']);
            $label = date('H:i', $hsTs) . '–' . date('H:i', $heTs);
            if (!ppr_hour_is_editable_for_user($actor, (string)$slot['hourStart'], $now)) {
                return $fail('ppr.logging.err_future', ['hour' => $label]);
            }
            $good = ppr_logs_num($h['good'] ?? null, 0, 100000);
            $scrap = ppr_logs_num($h['scrap'] ?? null, 0, 10000);
            $rework = ppr_logs_num($h['rework'] ?? null, 0, 100000);
            $coMin = ppr_logs_num($h['coMin'] ?? null, 0, 60);
            $dtMin = ppr_logs_num($h['dtMin'] ?? null, 0, 60);
            if ($good === false || $scrap === false || $rework === false) return $fail('ppr.logging.err_qty', ['hour' => $label]);
            if ($coMin === false || $dtMin === false) return $fail('ppr.logging.err_minutes', ['hour' => $label]);
            if ($scrap !== null && floor($scrap) !== $scrap) return $fail('ppr.logging.err_scrap_whole', ['hour' => $label]);
            $coSec = (int)round((float)$coMin * 60);
            $dtSec = (int)round((float)$dtMin * 60);
            $dtCode = ppr_logs_str($h['dtCode'] ?? null);
            if ($dtCode !== '' && !isset($dtCodes[$dtCode])) return $fail('ppr.logging.err_dt_code', ['hour' => $label]);
            if ($dtSec > 0 && $dtCode === '') return $fail('ppr.logging.err_dt_reason', ['hour' => $label]);
            $dtNote = is_string($h['dtNote'] ?? null) ? trim((string)$h['dtNote']) : '';
            $note = is_string($h['note'] ?? null) ? trim((string)$h['note']) : '';
            if (mb_strlen($dtNote) > 200) return $fail('ppr.logging.err_text', ['n' => 200]);
            if (mb_strlen($note) > 500) return $fail('ppr.logging.err_text', ['n' => 500]);

            $segs = ppr_hour_segments_from_raw($slot, (string)$row['product_id']);
            $runOld = null;
            foreach ($segs as $s) { if (($s['type'] ?? 'run') === 'run') { $runOld = $s; break; } }
            $oldPid = (string)($runOld['productId'] ?? '');
            $pid = ppr_logs_str($h['productId'] ?? null);
            if ($pid === '') $pid = $oldPid !== '' ? $oldPid : (string)$row['product_id'];
            if ($pid !== $oldPid && $pid !== (string)$row['product_id'] && !isset($products[$pid])) {
                return $fail('ppr.logging.err_product_project');
            }

            /* one find per scrapped part - exactly as many as the scrap count, so the count stays what was typed
               (ppr_normalize_segments makes the scrap count the number of finds) */
            $nScrap = $scrap === null ? 0 : (int)$scrap;
            $findsIn = is_array($h['finds'] ?? null) ? array_values($h['finds']) : [];
            $items = [];
            for ($n = 0; $n < $nScrap; $n++) {
                $f = is_array($findsIn[$n] ?? null) ? $findsIn[$n] : [];
                $code = ppr_logs_str($f['codeId'] ?? null);
                if ($code !== '' && !isset($scrapCodes[$code])) return $fail('ppr.logging.err_scrap_code', ['hour' => $label]);
                $fnote = is_string($f['note'] ?? null) ? trim((string)$f['note']) : '';
                if (mb_strlen($fnote) > 200) return $fail('ppr.logging.err_text', ['n' => 200]);
                $at = ppr_logs_str($f['at'] ?? null);
                $atTs = min($hsTs + $n * 60, $heTs);
                if ($at !== '') {
                    $atTs = preg_match('/^(\d{2}):(\d{2})$/', $at, $m)
                        ? (int)strtotime(date('Y-m-d', $hsTs) . ' ' . $m[1] . ':' . $m[2] . ':00')
                        : (int)strtotime($at);
                    if ($atTs < $hsTs || $atTs > $heTs) return $fail('ppr.logging.err_found_at', ['hour' => $label]);
                }
                $items[] = ['qty' => 1, 'codeId' => $code, 'note' => $fnote, 'at' => date('Y-m-d H:i:s', $atTs)];
            }
            $run0 = ['type' => 'run', 'productId' => $pid, 'quantity' => $good, 'scrapQty' => $scrap, 'reworkQty' => $rework, 'scrapItems' => $items];
            $co0 = ['type' => 'changeover', 'durationSec' => $coSec];
            $dt0 = ['type' => 'downtime', 'codeId' => $dtCode, 'code' => (string)($dtCodes[$dtCode]['code'] ?? ''),
                    'name' => (string)($dtCodes[$dtCode]['name'] ?? ''), 'durationSec' => $dtSec, 'note' => $dtNote];
            $new = [];
            $put = ['run' => false, 'changeover' => false, 'downtime' => false];
            foreach ($segs as $s) {
                $t = (string)($s['type'] ?? 'run');
                if (isset($put[$t]) && !$put[$t]) {
                    $put[$t] = true;
                    if ($t === 'run') { $new[] = $run0; }
                    elseif ($t === 'changeover' && $coSec > 0) { $new[] = $co0; }
                    elseif ($t === 'downtime' && $dtSec > 0) { $new[] = $dt0; }
                    continue;
                }
                $new[] = $s;
            }
            if (!$put['run']) array_unshift($new, $run0);
            if (!$put['changeover'] && $coSec > 0) $new[] = $co0;
            if (!$put['downtime'] && $dtSec > 0) $new[] = $dt0;
            $out[] = ['hourStart' => (string)$slot['hourStart'], 'hourEnd' => (string)$slot['hourEnd'], 'productId' => $pid,
                      'segments' => $new, 'note' => $note, 'flag' => (string)($slot['flag'] ?? 'none')];
        }
        $in['hours'] = $out;
    }
    return ppr_logs_change($pdo, $actor, $in);
}

/**
 * "Submit shift performance": close every open WorkBlock of the shift this account answers for - all of them in
 * its projects with ppr.supervise, its own otherwise (the studio's rule) - each through the API's close, then
 * generate the handover report (inc/ppr_reports.php, which also retro-fills the schedule) over the closed blocks of
 * the shift it answers for. Needs ppr.reports as the report endpoint does, and ppr.execute to close.
 *
 * Nothing is closed while a block still has a scrap find without a category and an issue; a block that fails to
 * close stops the run (blocks closed before it stay closed, and the answer says how many).
 */
function ppr_logs_submit_shift(PDO $pdo, array $actor, string $date, string $shiftId): array
{
    $fail = static fn(string $key, array $vars = [], int $status = 422): array => ppr_logs_fail(ppr_logs_t($key, $vars), $status);
    if (!ppr_user_has_perm($actor, 'ppr.reports')) return $fail('ppr.logging.err_submit_perm', [], 403);
    if (!ppr_user_has_perm($actor, 'ppr.execute')) return $fail('ppr.logging.err_perm', [], 403);
    if (ppr_logs_shift($pdo, $shiftId) === null) return $fail('ppr.logging.err_shift');
    $sup = ppr_user_is_master($actor);
    $logs = ppr_logs_shift_logs($pdo, $actor, $date, $shiftId);
    $answersFor = static fn(array $l): bool => $sup || (string)($l['openedBy'] ?? '') === (string)($actor['id'] ?? '');
    $open = array_values(array_filter($logs, static fn($l) => ($l['status'] ?? '') === 'open' && $answersFor($l) && ppr_logs_can_mutate($actor, $l)));
    $closedBefore = array_values(array_filter($logs, static fn($l) => ($l['status'] ?? '') === 'closed' && $answersFor($l)));
    if (!$open && !$closedBefore) return $fail('ppr.logging.err_submit_nothing');

    $unexplained = [];
    foreach ($open as $l) {
        if (ppr_hours_unexplained_scrap($l['hours'] ?? [])) $unexplained[] = (string)($l['lineName'] ?? $l['lineId']);
    }
    if ($unexplained) return $fail('ppr.logging.err_submit_scrap', ['lines' => implode(', ', array_unique($unexplained))]);

    $closed = [];
    foreach ($open as $l) {
        $r = ppr_logs_change($pdo, $actor, ['id' => (string)$l['id'], 'action' => 'close']);
        if (!$r['ok']) {
            return ppr_logs_fail(ppr_logs_t('ppr.logging.err_submit_close', ['line' => (string)($l['lineName'] ?? $l['lineId']),
                                 'n' => count($closed), 'why' => ppr_logs_page_message($r)]), $r['status'] >= 500 ? 500 : 422);
        }
        $closed[] = (string)$l['id'];
    }
    $ids = array_merge($closed, array_map(static fn($l) => (string)$l['id'], $closedBefore));

    require_once __DIR__ . '/ppr_reports.php';
    $rep = ppr_reports_generate($pdo, $actor, ['businessDate' => $date, 'shiftId' => $shiftId, 'lineId' => '', 'reportKind' => 'handover', 'logIds' => $ids]);
    if (!$rep['ok']) {
        return ppr_logs_fail(ppr_logs_t('ppr.logging.err_submit_report', ['n' => count($closed), 'why' => (string)$rep['error']]), $rep['status'] >= 500 ? 500 : 422);
    }
    return ppr_logs_ok([
        'closed' => $closed,
        'reported' => $ids,
        'fileName' => (string)$rep['data']['fileName'],
        'url' => '/ppr-exports/' . rawurlencode((string)$rep['data']['fileName']),
        'summary' => $rep['data']['summary'],
    ]);
}
