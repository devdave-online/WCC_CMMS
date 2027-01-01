<?php
/**
 * Production Performance (PPR) - production scheduling: what each line should produce on a business date and shift
 * (products in order, the expected quantity of each, its split over the shift's hours and the changeover points),
 * which lines run on a shift, the month calendar and a day's status. Rebuild of 2026-10-13 (lane "PPR scheduling").
 *
 * These ARE the rules api/ppr/schedule.php used to hold inline. That endpoint is now a thin wrapper with the same
 * requests and answers (its messages stay English - they are an API contract), inc/ppr_reports.php reads plan against
 * actual from here, and the planner page (_ppr/schedule.php) saves through ppr_schedule_save() - the very function the
 * endpoint calls - after its own checks. The rollup into ppr_shift_plans (the first product of a line is the hour
 * board's default) is ppr_schedule_rollup_line() in inc/ppr_core.php, unchanged.
 *
 * Pure functions: PDO and arguments in, arrays out - no output, no headers, no exit. An operation answers
 *   ['ok' => true, 'data' => [...]]  or  ['ok' => false, 'error' => message, 'code' => HTTP status, 'extra' => [...]].
 *
 * One deliberate change to the endpoint (2026-10-13): a line named in a save's lineIds without rows is CLEARED, and
 * nothing checked that it existed or was the planner's - a planner scoped to one project could empty another
 * project's plan. Such a line now gets the same 404 / 403 a row naming it always got.
 *
 * David 2026-10-14, "the API follows the page":
 *   OP-18 - the endpoint's save refuses what the planner page refuses: a quantity or an hour below zero, a quantity
 *           that is not a number or too large, an hour split longer than the shift (the shortest shift saved) or not
 *           adding up to the expected quantity, a changeover outside the shift or out of order, a quantity without a
 *           product, the same product twice on a line, a product the line does not take, more than 40 products on a
 *           line. It used to store below-zero values as 0 and keep the rest. A refused save answers 422 with the
 *           page's message in English and stores nothing. The rules are ONE copy (ppr_sch_rule_*() below), used by
 *           the page and the endpoint; what the endpoint refused before keeps its recorded answer (404 / 403 / 400).
 *   OP-19 - lines on / off for a shift: ppr_schedule_set_lines_enabled() is a thin caller of ppr_shift_lines_switch()
 *           in inc/ppr_logs.php, the function the shift-lines endpoint uses too.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppr_core.php';

/** Largest expected quantity the planner accepts for one product on one shift (ppr_schedule_rows is decimal(14,3)). */
const PPR_SCHEDULE_MAX_QTY = 1000000000;
/** Rows (products) one line may carry on one shift in the planner. */
const PPR_SCHEDULE_MAX_ROWS = 40;

/* ================================================================== results */

/**
 * @param array<string,mixed> $data
 * @return array{ok:true,data:array<string,mixed>}
 */
function ppr_sch_ok(array $data): array
{
    return ['ok' => true, 'data' => $data];
}

/**
 * @param array<string,mixed> $extra
 * @return array{ok:false,error:string,code:int,extra:array<string,mixed>}
 */
function ppr_sch_fail(string $error, int $code = 400, array $extra = []): array
{
    return ['ok' => false, 'error' => $error, 'code' => $code, 'extra' => $extra];
}

/** The endpoint's date rule (a shape check, as it always was). */
function ppr_sch_date_shape(string $s): bool
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1;
}

/** A real calendar date in Y-m-d (the page's rule). */
function ppr_sch_real_date(string $s): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return $d !== false && $d->format('Y-m-d') === $s;
}

/** May this module user edit the plan (the endpoint's canEdit): ppr.planning, or ppr.supervise. */
function ppr_schedule_can_edit(?array $viewer): bool
{
    return ppr_user_has_perm($viewer, 'ppr.planning') || ppr_actor_is_master($viewer);
}

/* ================================================================== plan against actual (?action=history) */

function ppr_sched_status(float $expected, float $good): string
{
    if ($expected <= 0) return 'empty';
    if ($good >= $expected) return 'hit';
    if ($good > 0) return 'partial';
    return 'miss';
}

/**
 * @param array<string,int> $counts
 * @return array<string,mixed>
 */
function ppr_sched_bucket_out(string $key, string $from, string $to, string $label, float $expected, float $good, array $counts): array
{
    $status = 'empty';
    if ($expected > 0) {
        if ($good >= $expected) $status = 'hit';
        elseif ($good > 0) $status = 'partial';
        else $status = 'miss';
    }
    $n = ($counts['hit'] ?? 0) + ($counts['partial'] ?? 0) + ($counts['miss'] ?? 0);
    return [
        'key' => $key,
        'from' => $from,
        'to' => $to,
        'label' => $label,
        'expected' => $expected,
        'good' => $good,
        'fill' => $expected > 0 ? min(1, $good / $expected) : 0,
        'status' => $status,
        'hit' => (int)($counts['hit'] ?? 0),
        'partial' => (int)($counts['partial'] ?? 0),
        'miss' => (int)($counts['miss'] ?? 0),
        'grains' => $n,
    ];
}

/**
 * Expected per date|shift|line|product from ppr_schedule_rows, good from CLOSED WorkBlocks.
 *
 * @return array{expected:array<string,float>,good:array<string,float>}
 */
function ppr_sched_window_actuals(PDO $pdo, string $from, string $to): array
{
    $out = ['expected' => [], 'good' => []];
    $st = $pdo->prepare('SELECT business_date, shift_id, line_id, product_id, expected_qty
        FROM ppr_schedule_rows WHERE business_date BETWEEN ? AND ?');
    $st->execute([$from, $to]);
    foreach ($st->fetchAll() as $r) {
        $k = $r['business_date'] . '|' . $r['shift_id'] . '|' . $r['line_id'] . '|' . $r['product_id'];
        $out['expected'][$k] = ($out['expected'][$k] ?? 0) + (float)$r['expected_qty'];
    }
    $lg = $pdo->prepare("SELECT * FROM ppr_production_logs
        WHERE voided=0 AND status='closed' AND business_date BETWEEN ? AND ?");
    $lg->execute([$from, $to]);
    foreach ($lg->fetchAll() as $r) {
        $by = ppr_log_good_by_product($r);
        $date = (string)$r['business_date'];
        $shift = (string)$r['shift_id'];
        $line = (string)$r['line_id'];
        foreach ($by as $pid => $g) {
            $k = $date . '|' . $shift . '|' . $line . '|' . $pid;
            $out['good'][$k] = ($out['good'][$k] ?? 0) + (float)$g;
        }
    }
    return $out;
}

/**
 * @param array{expected:array<string,float>,good:array<string,float>} $actuals
 * @return array{0:float,1:float,2:array<string,int>}
 */
function ppr_sched_summarize(array $actuals): array
{
    $expected = 0.0;
    $good = 0.0;
    $counts = ['hit' => 0, 'partial' => 0, 'miss' => 0];
    foreach ($actuals['expected'] as $k => $exp) {
        $g = (float)($actuals['good'][$k] ?? 0);
        $expected += (float)$exp;
        $good += $g;
        $st = ppr_sched_status((float)$exp, $g);
        if (isset($counts[$st])) $counts[$st]++;
    }
    return [$expected, $good, $counts];
}

/**
 * Four weeks ending today and six calendar months (the current one up to today), each a bucket with the endpoint's
 * English label ("This week · from–to", "Week −1 · ...", the month as wcc_date('M Y')).
 *
 * @return array{weeks:list<array<string,mixed>>,months:list<array<string,mixed>>}
 */
function ppr_schedule_history(PDO $pdo, ?int $now = null): array
{
    $today = date('Y-m-d', $now ?? time());
    $weeks = [];
    for ($i = 0; $i < 4; $i++) {
        $end = date('Y-m-d', strtotime($today . ' -' . ($i * 7) . ' days'));
        $start = date('Y-m-d', strtotime($end . ' -6 days'));
        $act = ppr_sched_window_actuals($pdo, $start, $end);
        [$exp, $good, $counts] = ppr_sched_summarize($act);
        $label = $i === 0 ? 'This week' : ('Week −' . $i);
        $weeks[] = ppr_sched_bucket_out('w' . $i, $start, $end, $label . ' · ' . $start . '–' . $end, $exp, $good, $counts);
    }
    $months = [];
    for ($i = 0; $i < 6; $i++) {
        $anchor = date('Y-m-01', strtotime($today . ' -' . $i . ' months'));
        $start = $anchor;
        $end = date('Y-m-t', strtotime($anchor));
        if ($i === 0) $end = $today;
        $act = ppr_sched_window_actuals($pdo, $start, $end);
        [$exp, $good, $counts] = ppr_sched_summarize($act);
        $label = wcc_date('M Y', (int)strtotime($anchor));
        $months[] = ppr_sched_bucket_out('m' . $i, $start, $end, $label, $exp, $good, $counts);
    }
    return ['weeks' => $weeks, 'months' => $months];
}

/**
 * The scheduled grains of one window: date, shift, line, product, expected, good, status - sorted by date and line.
 *
 * @return list<array{businessDate:string,shiftId:string,lineId:string,productId:string,expected:float,good:float,status:string}>
 */
function ppr_schedule_history_rows(PDO $pdo, string $from, string $to): array
{
    $act = ppr_sched_window_actuals($pdo, $from, $to);
    $rows = [];
    foreach ($act['expected'] as $k => $exp) {
        [$date, $shift, $line, $pid] = array_pad(explode('|', (string)$k, 4), 4, '');
        $g = (float)($act['good'][$k] ?? 0);
        $rows[] = [
            'businessDate' => $date,
            'shiftId' => $shift,
            'lineId' => $line,
            'productId' => $pid,
            'expected' => (float)$exp,
            'good' => $g,
            'status' => ppr_sched_status((float)$exp, $g),
        ];
    }
    usort($rows, fn($a, $b) => strcmp($a['businessDate'] . $a['lineId'], $b['businessDate'] . $b['lineId']));
    return $rows;
}

/**
 * GET ?action=history (&from=&to=).
 *
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_api_history(PDO $pdo, ?array $viewer, string $from, string $to): array
{
    if ($from !== '' && $to !== '') {
        if (!ppr_sch_date_shape($from) || !ppr_sch_date_shape($to)) {
            return ppr_sch_fail('Invalid from/to');
        }
        return ppr_sch_ok(['from' => $from, 'to' => $to, 'rows' => ppr_schedule_history_rows($pdo, $from, $to)]);
    }
    $h = ppr_schedule_history($pdo);
    return ppr_sch_ok(['weeks' => $h['weeks'], 'months' => $h['months'], 'canEdit' => ppr_schedule_can_edit($viewer)]);
}

/* ================================================================== calendar, day status, the day's rows */

/**
 * Active lines the viewer may see, narrowed by the workshop filter ('' every line, 'none' lines with no workshop,
 * else a workshop id), in board order.
 *
 * @return list<array<string,mixed>>
 */
function ppr_schedule_scope_lines(PDO $pdo, ?array $viewer, string $wsFilter): array
{
    $out = [];
    foreach ($pdo->query('SELECT * FROM ppr_lines WHERE active = 1 ORDER BY sort_order, code, name')->fetchAll() as $line) {
        if (!ppr_user_can_line($viewer, $line)) continue;
        $ws = $line['cmms_workshop_id'] ?? null;
        if ($wsFilter === 'none' && $ws !== null && $ws !== '') continue;
        if ($wsFilter !== '' && $wsFilter !== 'none' && (string)$ws !== $wsFilter) continue;
        $out[] = $line;
    }
    return $out;
}

/**
 * GET ?action=calendar: per day of a month, how many of the lines in scope have a plan (lineFilled of lineCount) and
 * the dominant status (ppr_sched_day_dominant). A line counts as "on" when it is switched on for that shift
 * (ppr_shift_line_state, missing row = off) or has a plan or closed output there (ppr_sched_window_plan_actuals).
 *
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_calendar(PDO $pdo, ?array $viewer, int $year, int $month, string $wsFilter): array
{
    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) return ppr_sch_fail('Invalid year/month');
    $from = sprintf('%04d-%02d-01', $year, $month);
    $to = date('Y-m-t', (int)strtotime($from));

    $lineIds = array_map(static fn($l) => (string)$l['id'], ppr_schedule_scope_lines($pdo, $viewer, $wsFilter));
    $shiftIds = [];
    foreach ($pdo->query('SELECT id FROM ppr_shifts WHERE active = 1')->fetchAll() as $s) {
        $shiftIds[] = $s['id'];
    }
    $lineCount = count($lineIds);
    $shiftCount = count($shiftIds);
    $total = $lineCount * $shiftCount;
    $win = ppr_sched_window_plan_actuals($pdo, $from, $to, $lineIds, $shiftIds);
    $days = [];
    $cursor = (int)strtotime($from);
    $endTs = (int)strtotime($to);
    while ($cursor <= $endTs) {
        $d = date('Y-m-d', $cursor);
        $lineSt = [];
        $scheduled = 0;
        $onLines = 0;
        $counts = [
            'upcoming' => 0, 'hit' => 0, 'part_hit' => 0, 'mismatch' => 0,
            'part_mismatch' => 0, 'empty' => 0, 'retro' => 0, 'unsked' => 0, 'mixed' => 0, 'draft' => 0,
        ];
        foreach ($lineIds as $lid) {
            $need = 0;
            $hasRow = false;
            $perShift = [];
            foreach ($shiftIds as $sid) {
                $sid = (string)$sid;
                $ev = ppr_sched_line_shift_eval($win, $d, $lid, $sid);
                if (!$ev['on']) continue;
                $need++;
                $perShift[] = $ev['status'];
                if (($win['exp'][$d][$lid][$sid] ?? []) || ($win['src'][$d][$lid][$sid] ?? '') === 'retro') $hasRow = true;
            }
            if ($need === 0) continue;
            $onLines++;
            if ($hasRow) $scheduled++;
            $st = ppr_sched_day_dominant($perShift);
            $lineSt[] = $st;
            if (isset($counts[$st])) $counts[$st]++;
        }
        $status = ppr_sched_day_dominant($lineSt);
        $days[] = [
            'date' => $d,
            'lineFilled' => $scheduled,
            'lineCount' => $onLines,
            'status' => $status,
            'counts' => $counts,
        ];
        $cursor = (int)strtotime('+1 day', $cursor);
    }
    return ppr_sch_ok([
        'year' => $year,
        'month' => $month,
        'from' => $from,
        'to' => $to,
        'lineCount' => $lineCount,
        'shiftCount' => $shiftCount,
        'total' => $total,
        'days' => $days,
    ]);
}

/**
 * GET ?action=dayStatus: per line in scope and per active shift, the status, source, expected and good.
 *
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_day_status(PDO $pdo, ?array $viewer, string $businessDate, string $wsFilter): array
{
    if (!ppr_sch_date_shape($businessDate)) return ppr_sch_fail('Invalid businessDate');
    $lineRows = ppr_schedule_scope_lines($pdo, $viewer, $wsFilter);
    $lineIds = array_map(static fn($l) => (string)$l['id'], $lineRows);
    $shifts = $pdo->query('SELECT id, name, code FROM ppr_shifts WHERE active = 1 ORDER BY start_time, name')->fetchAll();
    $shiftIds = array_map(static fn($s) => (string)$s['id'], $shifts);
    $win = ppr_sched_window_plan_actuals($pdo, $businessDate, $businessDate, $lineIds, $shiftIds);
    $outLines = [];
    foreach ($lineRows as $line) {
        $lid = (string)$line['id'];
        $sh = [];
        foreach ($shiftIds as $sid) {
            $sh[$sid] = ppr_sched_line_shift_eval($win, $businessDate, $lid, $sid);
        }
        $outLines[] = [
            'id' => $lid,
            'code' => (string)($line['code'] ?? ''),
            'name' => (string)($line['name'] ?? ''),
            'workshopName' => (string)($line['workshop_name'] ?? ''),
            'cmmsWorkshopId' => $line['cmms_workshop_id'] ?? null,
            'shifts' => $sh,
        ];
    }
    return ppr_sch_ok([
        'businessDate' => $businessDate,
        'shifts' => array_map(static fn($s) => [
            'id' => (string)$s['id'],
            'name' => (string)$s['name'],
            'code' => (string)($s['code'] ?? ''),
        ], $shifts),
        'lines' => $outLines,
    ]);
}

/**
 * GET (default action): the saved rows of a business date (one shift, or every shift when $shiftId is ''), with the
 * hour split and the changeovers out of hour_qty_json.
 *
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_day(PDO $pdo, ?array $viewer, string $businessDate, string $shiftId): array
{
    if (!ppr_sch_date_shape($businessDate)) return ppr_sch_fail('Invalid businessDate');
    $sql = 'SELECT s.*, pd.name AS product_name, pd.code AS product_code, ln.code AS line_code, ln.name AS line_name
        FROM ppr_schedule_rows s
        LEFT JOIN ppr_products pd ON pd.id = s.product_id
        LEFT JOIN ppr_lines ln ON ln.id = s.line_id
        WHERE s.business_date = ?';
    $params = [$businessDate];
    if ($shiftId !== '') {
        $sql .= ' AND s.shift_id = ?';
        $params[] = $shiftId;
    }
    $sql .= ' ORDER BY s.line_id, s.sort_order, s.product_id';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'lineId' => $r['line_id'],
            'lineCode' => $r['line_code'] ?? '',
            'lineName' => $r['line_name'] ?? '',
            'shiftId' => $r['shift_id'],
            'productId' => $r['product_id'],
            'productName' => $r['product_name'] ?? '',
            'productCode' => $r['product_code'] ?? '',
            'expectedQty' => (float)$r['expected_qty'],
            'sortOrder' => (int)$r['sort_order'],
            'source' => ((string)($r['source'] ?? 'planner') === 'retro') ? 'retro' : 'planner',
            'hourQty' => ppr_sch_hour_qty_from_json($r['hour_qty_json'] ?? ''),
            'mixCuts' => ppr_sch_cuts_from_json($r['hour_qty_json'] ?? ''),
            'notes' => $r['notes'],
            'updatedByName' => $r['updated_by_name'],
            'updatedAt' => $r['updated_at'],
        ];
    }
    return ppr_sch_ok([
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'rows' => $rows,
        'canEdit' => ppr_schedule_can_edit($viewer),
    ]);
}

/**
 * hour_qty_json -> the per-hour quantities: {"qty":[..],"cuts":[..]}, or a bare list (older rows).
 *
 * @return list<float>
 */
function ppr_sch_hour_qty_from_json(mixed $raw): array
{
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) return [];
    if (isset($j['qty']) && is_array($j['qty'])) return array_values(array_map('floatval', $j['qty']));
    if ($j === [] || array_keys($j) === range(0, count($j) - 1)) return array_values(array_map('floatval', $j));
    return [];
}

/** @return list<float> hour_qty_json -> the changeover points (hours into the shift) */
function ppr_sch_cuts_from_json(mixed $raw): array
{
    $j = json_decode((string)$raw, true);
    if (is_array($j) && isset($j['cuts']) && is_array($j['cuts'])) {
        return array_values(array_map('floatval', $j['cuts']));
    }
    return [];
}

/* ================================================================== save (POST) and retrofill */

/**
 * @param array<string,mixed> $line ppr_lines row
 * @return array{ok:false,error:string,code:int,extra:array<string,mixed>}
 */
function ppr_sch_line_refused(array $line): array
{
    /* ppr_require_line_access()'s answer, word for word */
    return ppr_sch_fail('You are not allowed to log this line', 403, [
        'lineId' => $line['id'] ?? null,
        'projectId' => $line['project_id'] ?? $line['projectId'] ?? null,
        'workshopId' => $line['cmms_workshop_id'] ?? null,
    ]);
}

/**
 * POST { businessDate, shiftId | shiftIds, rows: [{lineId, productId, expectedQty, sortOrder, notes, hourQty, mixCuts}],
 * lineIds }: replace the plan of every line in scope (lineIds, else the lines the rows name) on every shift named,
 * then roll each line up into ppr_shift_plans and audit schedule.save. ppr.planning is the caller's check.
 *
 * The endpoint's own rules, unchanged and checked first (their answers are recorded): each row's line must exist and
 * be the actor's, its product must exist, belong to a project the actor may use and to the line's allocated project
 * when the line has one. Then the planner page's rules (OP-18, see the file header), through the same ppr_sch_rule_*()
 * functions the page uses: a refusal is a 422 carrying the page's message in English, and nothing is written. The
 * hour split is the shortest saved shift's (one value per hour at most). Values are stored as sent - no autofill of
 * an empty split (that is the page form's convenience), no padding, no clamping.
 *
 * @param array<string,mixed> $actor ppr_current_user()
 * @param array<string,mixed> $in
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_save(PDO $pdo, array $actor, array $in): array
{
    $businessDate = trim((string)(is_scalar($in['businessDate'] ?? null) ? $in['businessDate'] : ''));
    $shiftId = trim((string)(is_scalar($in['shiftId'] ?? null) ? $in['shiftId'] : ''));
    $shiftSet = [];
    if (!empty($in['shiftIds']) && is_array($in['shiftIds'])) {
        foreach ($in['shiftIds'] as $sid) {
            $sid = is_scalar($sid) ? trim((string)$sid) : '';
            if ($sid !== '') $shiftSet[$sid] = true;
        }
    }
    if ($shiftId !== '') $shiftSet[$shiftId] = true;
    $shiftIds = array_map('strval', array_keys($shiftSet));
    if (!$shiftIds || $businessDate === '') return ppr_sch_fail('businessDate and shiftId required');
    if (!ppr_sch_date_shape($businessDate)) return ppr_sch_fail('Invalid businessDate');
    $sstmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
    $nH = 0;                                              /* hour slots of the shortest shift saved */
    foreach ($shiftIds as $sid) {
        $sstmt->execute([$sid]);
        $srow = $sstmt->fetch();
        if (!$srow) return ppr_sch_fail('Shift not found: ' . $sid, 404);
        $n = ppr_schedule_hour_count($srow);
        $nH = $nH === 0 ? $n : min($nH, $n);
    }

    $raw = is_array($in['rows'] ?? null) ? $in['rows'] : [];
    /* the page's limit counts every row it was sent for a line, blank ones included */
    $perLine = [];
    foreach ($raw as $row) {
        if (!is_array($row)) continue;
        $lid = trim((string)(is_scalar($row['lineId'] ?? null) ? $row['lineId'] : ''));
        if ($lid !== '') $perLine[$lid] = ($perLine[$lid] ?? 0) + 1;
    }
    $refuse = static fn(array $rule): array => ppr_sch_fail(ppr_sch_en($rule[0], $rule[1]), 422);
    $byLine = [];
    $seen = [];
    $keep = [];
    $findLine = $pdo->prepare('SELECT * FROM ppr_lines WHERE id = ?');
    $findProd = $pdo->prepare('SELECT * FROM ppr_products WHERE id = ?');
    $findPlanned = $pdo->prepare('SELECT DISTINCT product_id FROM ppr_schedule_rows WHERE business_date = ? AND line_id = ? AND shift_id IN ('
        . implode(',', array_fill(0, count($shiftIds), '?')) . ')');
    foreach ($raw as $row) {
        if (!is_array($row)) continue;
        $lineId = trim((string)(is_scalar($row['lineId'] ?? null) ? $row['lineId'] : ''));
        $productId = trim((string)(is_scalar($row['productId'] ?? null) ? $row['productId'] : ''));
        if ($lineId === '') continue;
        $q = $row['expectedQty'] ?? $row['planQuantity'] ?? 0;
        $hoursRaw = $row['hourQty'] ?? null;
        /* the blank row (no product, no quantity, no hours) is skipped as it always was; a product-less row that
           carries a quantity is no longer dropped silently - it is refused (OP-18) */
        if ($productId === '' && ppr_sch_row_blank($q, $hoursRaw)) continue;
        $findLine->execute([$lineId]);
        $line = $findLine->fetch();
        if (!$line) return ppr_sch_fail('Line not found: ' . $lineId, 404);
        if (!ppr_user_can_line($actor, $line)) return ppr_sch_line_refused($line);
        $ln = ppr_sch_line_label($line);
        if (($perLine[$lineId] ?? 0) > PPR_SCHEDULE_MAX_ROWS) {
            return $refuse(['ppr.schedule.err_rows', ['line' => $ln, 'n' => PPR_SCHEDULE_MAX_ROWS]]);
        }
        $qty = ppr_sch_number($q);
        if ($qty === null) return $refuse(['ppr.schedule.err_number', ['line' => $ln]]);
        [$bad, $hourQty] = ppr_sch_rule_split($hoursRaw, $nH, $ln);
        if ($bad !== null) return $refuse($bad);
        if ($productId === '') return $refuse(['ppr.schedule.err_no_product', ['line' => $ln]]);

        $findProd->execute([$productId]);
        $prod = $findProd->fetch();
        if (!$prod) return ppr_sch_fail('Product not found: ' . $productId, 404);
        $prodProject = trim((string)($prod['project_id'] ?? ''));
        if ($prodProject === '' || !ppr_user_can_project($actor, $prodProject)) {
            return ppr_sch_fail('You are not allowed to schedule this product’s project', 403, [
                'productId' => $productId,
                'projectId' => $prodProject,
            ]);
        }
        $lineLock = trim((string)($line['project_id'] ?? ''));
        if ($lineLock !== '' && $prodProject !== $lineLock) {
            return ppr_sch_fail('Product is not in this line’s allocated project', 400, [
                'lineId' => $lineId,
                'productId' => $productId,
            ]);
        }
        if (!isset($keep[$lineId])) {
            /* a product already planned on the line for a shift being saved stays plannable (it may have been retired since) */
            $findPlanned->execute(array_merge([$businessDate, $lineId], $shiftIds));
            $keep[$lineId] = array_map('strval', $findPlanned->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!ppr_sch_rule_line_takes($prod, $line, $actor, $keep[$lineId])) {
            return $refuse(['ppr.schedule.err_product', ['line' => $ln]]);
        }
        $label = ppr_schedule_product_label($prod);
        if (isset($seen[$lineId][$productId])) return $refuse(['ppr.schedule.err_duplicate', ['line' => $ln, 'product' => $label]]);
        $seen[$lineId][$productId] = true;
        $bad = ppr_sch_rule_qty($qty, $ln, $label);
        if ($bad !== null) return $refuse($bad);
        $cutsRaw = $row['mixCuts'] ?? null;
        [$bad, $mixCuts] = ppr_sch_rule_cuts(is_array($cutsRaw) ? array_values($cutsRaw) : [], $nH, $ln);
        if ($bad !== null) return $refuse($bad);
        $bad = ppr_sch_rule_sum($hourQty, $qty, $ln, $label);
        if ($bad !== null) return $refuse($bad);

        $sort = (int)(is_scalar($row['sortOrder'] ?? null) ? $row['sortOrder'] : 0);
        $notes = trim(is_scalar($row['notes'] ?? null) ? (string)$row['notes'] : '');
        $byLine[$lineId][] = [
            'productId' => $productId,
            'expectedQty' => $qty,
            'sortOrder' => $sort,
            'notes' => $notes,
            'hourQty' => $hourQty,
            'mixCuts' => $mixCuts,
        ];
    }

    $scopeLines = [];
    if (!empty($in['lineIds']) && is_array($in['lineIds'])) {
        foreach ($in['lineIds'] as $lid) {
            $lid = is_scalar($lid) ? trim((string)$lid) : '';
            if ($lid !== '') $scopeLines[$lid] = true;
        }
    }
    /* a scope line without rows is cleared: it must exist and be the actor's, like a row's line (see the file header) */
    foreach (array_keys($scopeLines) as $lid) {
        if (isset($byLine[$lid])) continue;
        $findLine->execute([(string)$lid]);
        $line = $findLine->fetch();
        if (!$line) return ppr_sch_fail('Line not found: ' . $lid, 404);
        if (!ppr_user_can_line($actor, $line)) return ppr_sch_line_refused($line);
    }
    if (!$scopeLines) {
        foreach (array_keys($byLine) as $lid) $scopeLines[$lid] = true;
    }
    if (!$scopeLines) return ppr_sch_fail('rows or lineIds required');

    $now = date('c');
    $ins = $pdo->prepare('INSERT INTO ppr_schedule_rows
        (business_date, shift_id, line_id, product_id, expected_qty, sort_order, notes, hour_qty_json, source, updated_by, updated_by_name, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $del = $pdo->prepare('DELETE FROM ppr_schedule_rows WHERE business_date=? AND shift_id=? AND line_id=?');
    $saved = 0;
    $pdo->beginTransaction();
    try {
        foreach ($shiftIds as $sid) {
            foreach (array_keys($scopeLines) as $lineId) {
                $lineId = (string)$lineId;
                $del->execute([$businessDate, $sid, $lineId]);
                $list = $byLine[$lineId] ?? [];
                usort($list, fn($a, $b) => ($a['sortOrder'] <=> $b['sortOrder']) ?: strcmp($a['productId'], $b['productId']));
                $ord = 0;
                foreach ($list as $p) {
                    $hourJson = null;
                    if (!empty($p['hourQty']) || !empty($p['mixCuts'])) {
                        $hourJson = json_encode([
                            'qty' => $p['hourQty'],      /* lists already (built with []=) */
                            'cuts' => $p['mixCuts'],
                        ], JSON_UNESCAPED_UNICODE);
                    }
                    $ins->execute([
                        $businessDate, $sid, $lineId, $p['productId'],
                        $p['expectedQty'], $ord, $p['notes'] !== '' ? $p['notes'] : null,
                        $hourJson, 'planner',
                        $actor['id'] ?? null,
                        $actor['displayName'] ?? $actor['username'] ?? '',
                        $now,
                    ]);
                    $ord++;
                    $saved++;
                }
                ppr_schedule_rollup_line($pdo, $businessDate, $sid, $lineId, $actor);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $shiftLabel = implode(', ', $shiftIds);
    ppr_audit_log($pdo, [
        'action' => 'schedule.save',
        'entityType' => 'schedule',
        'entityId' => $shiftIds[0],
        'entityLabel' => $businessDate . ' / ' . $shiftLabel,
        'summary' => ($actor['username'] ?? '') . " saved {$saved} schedule row(s) for {$businessDate} ({$shiftLabel})",
        'userId' => $actor['id'] ?? null,
        'username' => $actor['username'] ?? null,
        'displayName' => $actor['displayName'] ?? null,
    ]);
    return ppr_sch_ok(['message' => 'Saved', 'saved' => $saved]);
}

/**
 * POST { action: retrofill, businessDate, shiftId, dry }: after a shift, write source=retro rows for ON lines that
 * produced without a plan (ppr_schedule_retrofill_shift). The permission check is the caller's.
 *
 * @param array<string,mixed> $actor
 * @param array<string,mixed> $in
 * @return array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>}
 */
function ppr_schedule_retrofill(PDO $pdo, array $actor, array $in): array
{
    $businessDate = trim((string)(is_scalar($in['businessDate'] ?? null) ? $in['businessDate'] : ''));
    $shiftId = trim((string)(is_scalar($in['shiftId'] ?? null) ? $in['shiftId'] : ''));
    if (!ppr_sch_date_shape($businessDate) || $shiftId === '') {
        return ppr_sch_fail('businessDate and shiftId required');
    }
    $ret = ppr_schedule_retrofill_shift($pdo, $businessDate, $shiftId, $actor, !empty($in['dry']));
    return ppr_sch_ok(['message' => 'Retrofill', 'filled' => $ret['filled'], 'skipped' => $ret['skipped'], 'lines' => $ret['lines']]);
}

/* ================================================================== lines on / off for a shift */

/**
 * Turn lines on or off for a business date and shift, for the planner. The rules are NOT here (OP-19, 2026-10-14):
 * they are ppr_shift_lines_switch() in inc/ppr_logs.php - the one function the shift-lines endpoint, the REST v1
 * gateway and the Hour board switch lines through too (permission, lines in scope, a line with an open or closed
 * WorkBlock on that shift stays on, the audit rows, the "missing row = off" storage). This only names itself in the
 * audit meta (via = planner) and answers in the planner's shape.
 *
 * @param array<string,mixed> $actor
 * @param list<string> $lineIds
 * @return array{ok:bool,applied:list<string>,skipped:list<string>,error?:string}
 */
function ppr_schedule_set_lines_enabled(PDO $pdo, array $actor, string $date, string $shiftId, array $lineIds, bool $enabled): array
{
    require_once __DIR__ . '/ppr_logs.php';
    $r = ppr_shift_lines_switch($pdo, $actor, $date, $shiftId, array_map('strval', $lineIds), $enabled, 'planner');
    if (!$r['ok']) {
        return ['ok' => false, 'applied' => [], 'skipped' => [], 'error' => $r['error']];
    }
    /** @var list<string> $applied */
    $applied = $r['data']['applied'] ?? [];
    /** @var list<string> $skipped */
    $skipped = $r['data']['skipped'] ?? [];
    return ['ok' => true, 'applied' => $applied, 'skipped' => $skipped];
}

/* ================================================================== the shift's hours (the studio's planner math) */

/** @return list<array<string,mixed>> active shifts in clock order */
function ppr_schedule_shifts(PDO $pdo): array
{
    return $pdo->query('SELECT id, name, code, start_time, end_time, crosses_midnight FROM ppr_shifts WHERE active = 1 ORDER BY start_time, name')
               ->fetchAll() ?: [];
}

/** Length of a shift in hours (breaks included); 8 when the times make no sense. */
function ppr_schedule_shift_hours(array $shift): float
{
    $dur = ppr_time_to_sec((string)($shift['end_time'] ?? '')) - ppr_time_to_sec((string)($shift['start_time'] ?? ''));
    if (!empty($shift['crosses_midnight']) || $dur <= 0) $dur += 86400;
    $h = $dur / 3600;
    return ($h > 0 && $h <= 24) ? $h : 8.0;
}

/** Hour slots of the planner's split: the shift's length rounded, 1 to 16 (the studio's schHourCount). */
function ppr_schedule_hour_count(array $shift): int
{
    $n = (int)ppr_sch_jsround(ppr_schedule_shift_hours($shift));
    return max(1, min(16, $n !== 0 ? $n : 8));
}

/** JavaScript's Math.round: half up, also below zero - the page's JS and this file must split a quantity alike. */
function ppr_sch_jsround(float $x): float
{
    return floor($x + 0.5);
}

/** Clock time $hoursIn hours after the shift starts, HH:MM. */
function ppr_schedule_clock(array $shift, float $hoursIn): string
{
    $t = ppr_time_to_sec((string)($shift['start_time'] ?? '')) + (int)floor($hoursIn * 3600 + 1e-6);
    $sec = (($t % 86400) + 86400) % 86400;
    return sprintf('%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
}

/** @return list<string> one "HH:MM–HH:MM" per hour slot */
function ppr_schedule_hour_labels(array $shift): array
{
    $out = [];
    $n = ppr_schedule_hour_count($shift);
    for ($i = 0; $i < $n; $i++) {
        $out[] = ppr_schedule_clock($shift, $i) . '–' . ppr_schedule_clock($shift, $i + 1);
    }
    return $out;
}

/** @return list<float> changeovers splitting $nH hours evenly between $nPn products, to 0.05 h (schDefaultCuts) */
function ppr_schedule_default_cuts(int $nPn, int $nH): array
{
    $cuts = [];
    for ($i = 1; $i < $nPn; $i++) {
        $cuts[] = ppr_sch_jsround(($nH * $i) / $nPn * 20) / 20;
    }
    $n = count($cuts);
    for ($i = 0; $i < $n; $i++) {
        $min = $i === 0 ? 0 : $cuts[$i - 1];
        if ($cuts[$i] < $min) $cuts[$i] = $min;
        if ($cuts[$i] > $nH) $cuts[$i] = (float)$nH;
    }
    return $cuts;
}

/** @param list<float> $cuts @return list<float> how much of hour $h each product holds (schHourShare) */
function ppr_schedule_hour_share(array $cuts, int $nPn, int $h, int $nH): array
{
    $bounds = array_merge([0.0], array_map('floatval', $cuts), [(float)$nH]);
    $shares = $nPn > 0 ? array_fill(0, $nPn, 0.0) : [];
    for ($i = 0; $i < $nPn; $i++) {
        $a = (float)($bounds[$i] ?? 0);
        $b = (float)($bounds[$i + 1] ?? $nH);
        $lo = max((float)$h, $a);
        $hi = min((float)($h + 1), $b);
        if ($hi > $lo) $shares[$i] = $hi - $lo;
    }
    return $shares;
}

/**
 * Spread $total of product number $pi evenly over the hours its window (between its changeovers) covers, to 0.1,
 * the rounding remainder on the window's last hour - schAutofillHours. No quantity, no split (the page's JS may
 * offer one from the catalogue rate first; the server never invents a quantity).
 *
 * @param list<float> $cuts
 * @return list<float>
 */
function ppr_schedule_autofill(array $cuts, int $nPn, int $nH, int $pi, float $total): array
{
    $shares = [];
    $shareSum = 0.0;
    for ($h = 0; $h < $nH; $h++) {
        $s = ppr_schedule_hour_share($cuts, $nPn, $h, $nH)[$pi] ?? 0.0;
        $shares[] = $s;
        $shareSum += $s;
    }
    if (!($total > 0) || $shareSum <= 0) return array_fill(0, $nH, 0.0);
    $arr = array_map(static fn($s) => ppr_sch_jsround($total * $s / $shareSum * 10) / 10, $shares);
    $diff = ppr_sch_jsround(($total - array_sum($arr)) * 10) / 10;
    for ($h = $nH - 1; $h >= 0; $h--) {
        if ($shares[$h] > 0) {
            $arr[$h] = ppr_sch_jsround(($arr[$h] + $diff) * 10) / 10;
            break;
        }
    }
    return $arr;
}

/** The lower catalogue rate of a product (schUphLower): min, else target, else max; null without one. */
function ppr_schedule_low_uph(array $p): ?float
{
    foreach (['target_uph_min', 'target_uph', 'target_uph_max'] as $k) {
        $v = $p[$k] ?? null;
        if ($v !== null && $v !== '' && is_numeric($v) && (float)$v > 0) return (float)$v;
    }
    return null;
}

/* ================================================================== the planner page */

/**
 * Lines of the planner: active, the actor's, narrowed by workshop and a search (code, name, workshop, project; two or
 * more digits also match the digits of the code), with the workshop and project names, in board order.
 *
 * @return list<array<string,mixed>>
 */
function ppr_schedule_planner_lines(PDO $pdo, ?array $actor, string $ws, string $q): array
{
    $wsNames = [];
    try {
        $wsNames = $pdo->query('SELECT workshop_id, name FROM workshops')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    } catch (Throwable $e) {
        $wsNames = [];
    }
    $projNames = $pdo->query('SELECT id, name FROM ppr_projects')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    $needle = mb_strtolower(trim($q));
    $digits = (string)preg_replace('/\D+/', '', $needle);
    $out = [];
    foreach (ppr_schedule_scope_lines($pdo, $actor, $ws) as $l) {
        $wid = $l['cmms_workshop_id'] ?? null;
        $l['workshop_name'] = ($wid !== null && $wid !== '') ? (string)($wsNames[(int)$wid] ?? '') : '';
        $l['project_name'] = (string)($projNames[(string)($l['project_id'] ?? '')] ?? '');
        if ($needle !== '') {
            $blob = mb_strtolower(implode(' ', [(string)$l['code'], (string)$l['name'], $l['workshop_name'], $l['project_name']]));
            $hit = str_contains($blob, $needle)
                || (strlen($digits) >= 2 && str_contains((string)preg_replace('/\D+/', '', (string)$l['code']), $digits));
            if (!$hit) continue;
        }
        $out[] = $l;
    }
    usort($out, static fn($a, $b) => ((int)$a['sort_order'] <=> (int)$b['sort_order']) ?: strnatcasecmp((string)$a['code'], (string)$b['code']));
    return $out;
}

/**
 * The workshop filter's choices among the actor's lines: id => name ('none' => '' for lines without a workshop).
 *
 * @return array<string,string>
 */
function ppr_schedule_workshops(PDO $pdo, ?array $actor): array
{
    $out = [];
    foreach (ppr_schedule_planner_lines($pdo, $actor, '', '') as $l) {
        $wid = $l['cmms_workshop_id'] ?? null;
        if ($wid === null || $wid === '') {
            $out['none'] = '';
        } else {
            $out[(string)$wid] = (string)$l['workshop_name'];
        }
    }
    return $out;
}

/** @return list<array<string,mixed>> every product with its project's name, by project, code, name */
function ppr_schedule_products(PDO $pdo): array
{
    return $pdo->query('SELECT p.id, p.project_id, p.name, p.code, p.active, p.target_uph, p.target_uph_min, p.target_uph_max,
                               pr.name AS project_name
                          FROM ppr_products p LEFT JOIN ppr_projects pr ON pr.id = p.project_id
                         ORDER BY pr.name, p.code, p.name')->fetchAll() ?: [];
}

/**
 * Products the actor may plan on a line (the studio's productsForLine): active, of a project the actor may use and,
 * when the line maps to projects (its allocated project or its workshop's brands), of one of those. A product already
 * in the saved plan stays offered even if it was deactivated since.
 *
 * @param list<array<string,mixed>> $products ppr_schedule_products()
 * @param list<string> $keep product ids already planned on the line
 * @return list<array<string,mixed>>
 */
function ppr_schedule_products_for_line(array $products, array $line, ?array $actor, array $keep = []): array
{
    $mapped = ppr_line_mapped_project_ids($line);
    $keepSet = array_fill_keys(array_map('strval', $keep), true);
    $out = [];
    foreach ($products as $p) {
        $pid = (string)$p['id'];
        if (isset($keepSet[$pid])) { $out[] = $p; continue; }
        if ((int)$p['active'] !== 1) continue;
        $proj = (string)($p['project_id'] ?? '');
        if ($proj === '' || !ppr_user_can_project($actor, $proj)) continue;
        if ($mapped && !in_array($proj, $mapped, true)) continue;
        $out[] = $p;
    }
    return $out;
}

/** A product as the planner names it: "code · name", or whichever of the two there is. */
function ppr_schedule_product_label(array $p): string
{
    $code = trim((string)($p['code'] ?? ''));
    $name = trim((string)($p['name'] ?? ''));
    if ($code !== '' && $name !== '' && $code !== $name) return $code . ' · ' . $name;
    return $code !== '' ? $code : ($name !== '' ? $name : (string)($p['id'] ?? ''));
}

/**
 * The calendar's word for a day: past (before today), planned (every RUNNING line in scope has a plan - running:
 * switched on, or with a plan or closed output, OP-13), partly (some), none (no plan, or no line runs) - from the
 * ?action=calendar numbers (lineFilled of lineCount, which counts running lines only).
 */
function ppr_schedule_day_state(array $day, string $today): string
{
    if ((string)$day['date'] < $today) return 'past';
    $n = (int)($day['lineFilled'] ?? 0);
    $of = (int)($day['lineCount'] ?? 0);
    if ($of > 0 && $n >= $of) return 'planned';
    if ($n > 0) return 'partly';
    return 'none';
}

/**
 * Read a number the planner sent: '' and null are 0; anything else must be numeric and finite.
 */
function ppr_sch_number(mixed $v): ?float
{
    if ($v === null || $v === '') return 0.0;
    if (is_int($v) || is_float($v)) return is_finite((float)$v) ? (float)$v : null;
    if (!is_string($v)) return null;
    $s = trim($v);
    if ($s === '') return 0.0;
    if (!is_numeric($s)) return null;
    $f = (float)$s;
    return is_finite($f) ? $f : null;
}

/* ================================================================== the planner's rules: page and endpoint (OP-18) */

/*
 * One copy of the rules the planner page and the endpoint's save both apply (David 2026-10-14, "the API follows the
 * page"). A rule answers null when the value passes, else [message key, vars]: the page shows the key in the reader's
 * language (__()), the endpoint answers it in English with 422 (ppr_sch_en()). The order each caller checks them in
 * is the caller's; what a rule refuses is decided only here.
 */

/** A planner message in English - the endpoint's language (its clients read English; the page reads __()). */
function ppr_sch_en(string $key, array $vars = []): string
{
    if (($GLOBALS['WCC_I18N_FALLBACK'] ?? null) === null) {
        wcc_i18n_boot();
    }
    $pack = $GLOBALS['WCC_I18N_FALLBACK'] ?? [];
    $str = is_array($pack) && isset($pack[$key]) ? (string)$pack[$key] : $key;
    $map = [];
    foreach ($vars as $name => $value) {
        $map[':' . $name] = (string)$value;
    }
    return $map ? strtr($str, $map) : $str;
}

/** How the planner names a line in a message: its code, else its name. */
function ppr_sch_line_label(array $line): string
{
    return trim((string)($line['code'] ?? '')) !== '' ? (string)$line['code'] : (string)($line['name'] ?? '');
}

/** A row with no quantity and no hour values (every value 0 or empty) - the blank row the page leaves for typing. */
function ppr_sch_row_blank(mixed $qty, mixed $hours): bool
{
    if (ppr_sch_number($qty) !== 0.0) return false;
    if ($hours === null || $hours === '' || $hours === []) return true;
    if (!is_array($hours)) return false;
    foreach ($hours as $h) {
        if (ppr_sch_number($h) !== 0.0) return false;
    }
    return true;
}

/**
 * An hour split as sent: null, '' or [] is "no split"; otherwise a list with at most one value per hour of the shift
 * ($nH slots), each a number from 0 up. A value past the shift's last hour is refused, never dropped - even a zero.
 *
 * @return array{0:?array{0:string,1:array<string,mixed>},1:list<float>} [refusal or null, the hours as numbers]
 */
function ppr_sch_rule_split(mixed $raw, int $nH, string $ln): array
{
    if ($raw === null || $raw === '') $raw = [];
    if (!is_array($raw) || !array_is_list($raw)) return [['ppr.schedule.err_number', ['line' => $ln]], []];
    if (count($raw) > $nH) return [['ppr.schedule.err_hour_outside', ['line' => $ln, 'h' => count($raw), 'n' => $nH]], []];
    $hours = [];
    foreach ($raw as $hv) {
        $v = ppr_sch_number($hv);
        if ($v === null) return [['ppr.schedule.err_number', ['line' => $ln]], []];
        if ($v < 0) return [['ppr.schedule.err_hour_negative', ['line' => $ln]], []];
        $hours[] = $v;
    }
    return [null, $hours];
}

/**
 * An expected quantity (a number already): from 0 up to PPR_SCHEDULE_MAX_QTY.
 *
 * @return ?array{0:string,1:array<string,mixed>}
 */
function ppr_sch_rule_qty(float $qty, string $ln, string $label): ?array
{
    if ($qty < 0) return ['ppr.schedule.err_negative', ['line' => $ln, 'product' => $label]];
    if ($qty > PPR_SCHEDULE_MAX_QTY) return ['ppr.schedule.err_too_large', ['line' => $ln, 'product' => $label]];
    return null;
}

/**
 * Changeover points (hours into the shift): each a number inside the shift, 0 to $nH, and in order.
 *
 * @param list<mixed> $cuts
 * @return array{0:?array{0:string,1:array<string,mixed>},1:list<float>}
 */
function ppr_sch_rule_cuts(array $cuts, int $nH, string $ln): array
{
    $prev = 0.0;
    $out = [];
    foreach ($cuts as $c) {
        $v = ppr_sch_number($c);
        if ($v === null || $v < 0 || $v > $nH) return [['ppr.schedule.err_cut_outside', ['line' => $ln, 'n' => $nH]], []];
        if ($v < $prev) return [['ppr.schedule.err_cut_order', ['line' => $ln]], []];
        $out[] = $v;
        $prev = $v;
    }
    return [null, $out];
}

/**
 * A split that is given (its hours add up to more than 0) adds up to the expected quantity, to within 0.05.
 *
 * @param list<float> $hours
 * @return ?array{0:string,1:array<string,mixed>}
 */
function ppr_sch_rule_sum(array $hours, float $qty, string $ln, string $label): ?array
{
    $sum = (float)array_sum($hours);
    if ($sum == 0.0 || abs($sum - $qty) <= 0.051) return null;
    $fmt = static fn(float $x): string => rtrim(rtrim(number_format($x, 3, '.', ''), '0'), '.');
    return ['ppr.schedule.err_hour_sum', ['line' => $ln, 'product' => $label, 'sum' => $fmt($sum), 'qty' => $fmt($qty)]];
}

/**
 * Does the line take this product for this planner (ppr_schedule_products_for_line: active, a project the actor may
 * use, one of the line's mapped projects when it has any)? A product already in the saved plan ($keep) stays allowed.
 *
 * @param array<string,mixed> $product ppr_products row
 * @param list<string> $keep
 */
function ppr_sch_rule_line_takes(array $product, array $line, ?array $actor, array $keep): bool
{
    return ppr_schedule_products_for_line([$product], $line, $actor, $keep) !== [];
}

/**
 * The planner's save (JSON from js/ppr-schedule.js):
 *   { date, shift, also: [shift ids], scope: "all" | lineId,
 *     lines: { lineId: { on: bool, first: productId, cuts: [h..], rows: [ { product, qty, hours: [..] } ] } } }
 *
 * Checked here, then through the endpoint's own save: a real date; active shifts of the same length; every line
 * visible to the planner; products the line takes (no duplicates); quantities numbers from 0 up; the hour split one
 * value per hour of the shift (a value past the last hour is refused, not dropped), each from 0 up, and adding up to
 * the expected quantity - or left empty, and then spread evenly over the product's window; changeovers inside the
 * shift and in order; a blank row must be blank. The value rules are ppr_sch_rule_*(), which the endpoint applies too
 * (OP-18); the date, the active shifts of one length, the scope and the autofill are the page's own. Then each line in
 * scope is turned on or off for every shift saved through ppr_shift_lines_switch() (OP-19: lines with WorkBlocks on
 * that shift stay on). Nothing is written when anything is refused.
 *
 * @param array<string,mixed> $actor
 * @param array<string,mixed> $body
 * @return array{ok:bool,error?:string,notice?:string,saved?:int}
 */
function ppr_schedule_page_save(PDO $pdo, array $actor, array $body): array
{
    $err = static fn(string $key, array $vars = []): array => ['ok' => false, 'error' => __($key, $vars)];
    $errRule = static fn(array $rule): array => $err((string)$rule[0], (array)$rule[1]);   /* a ppr_sch_rule_*() refusal */
    $date = is_string($body['date'] ?? null) ? trim((string)$body['date']) : '';
    if (!ppr_sch_real_date($date)) return $err('ppr.schedule.err_date');

    $shifts = [];
    foreach (ppr_schedule_shifts($pdo) as $s) { $shifts[(string)$s['id']] = $s; }
    $shiftId = is_string($body['shift'] ?? null) ? trim((string)$body['shift']) : '';
    if (!isset($shifts[$shiftId])) return $err('ppr.schedule.err_shift');
    $nH = ppr_schedule_hour_count($shifts[$shiftId]);
    $targets = [$shiftId];
    foreach (is_array($body['also'] ?? null) ? $body['also'] : [] as $sid) {
        $sid = is_scalar($sid) ? trim((string)$sid) : '';
        if ($sid === '' || $sid === $shiftId || in_array($sid, $targets, true)) continue;
        if (!isset($shifts[$sid])) return $err('ppr.schedule.err_shift');
        if (ppr_schedule_hour_count($shifts[$sid]) !== $nH) {
            return $err('ppr.schedule.err_shift_length', ['shift' => (string)$shifts[$sid]['name'], 'n' => ppr_schedule_hour_count($shifts[$sid]),
                                                           'first' => (string)$shifts[$shiftId]['name'], 'm' => $nH]);
        }
        $targets[] = $sid;
    }

    $posted = is_array($body['lines'] ?? null) ? $body['lines'] : [];
    if ($posted === []) return $err('ppr.schedule.err_nothing');
    $visible = [];
    foreach (ppr_schedule_scope_lines($pdo, $actor, '') as $l) { $visible[(string)$l['id']] = $l; }
    foreach (array_keys($posted) as $lid) {
        if (!isset($visible[(string)$lid])) return $err('ppr.schedule.err_line');
    }
    $scope = is_string($body['scope'] ?? null) ? $body['scope'] : '';
    if ($scope === 'all') {
        $scopeIds = array_map('strval', array_keys($posted));
    } elseif ($scope !== '' && isset($posted[$scope])) {
        $scopeIds = [$scope];
    } else {
        return $err('ppr.schedule.err_scope');
    }

    $products = [];
    foreach (ppr_schedule_products($pdo) as $p) { $products[(string)$p['id']] = $p; }
    $planned = [];
    $st = $pdo->prepare('SELECT DISTINCT product_id FROM ppr_schedule_rows WHERE business_date = ? AND shift_id = ? AND line_id = ?');

    $rowsOut = [];
    $wantOn = [];
    foreach ($scopeIds as $lid) {
        $line = $visible[$lid];
        $ln = ppr_sch_line_label($line);
        $in = is_array($posted[$lid]) ? $posted[$lid] : [];
        $wantOn[$lid] = !empty($in['on']);
        $st->execute([$date, $shiftId, $lid]);
        $planned = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));

        /* the rules are ppr_sch_rule_*() - the endpoint's save applies the same ones (OP-18) */
        $rows = [];
        $seen = [];
        $rawRows = is_array($in['rows'] ?? null) ? array_values($in['rows']) : [];
        if (count($rawRows) > PPR_SCHEDULE_MAX_ROWS) return $err('ppr.schedule.err_rows', ['line' => $ln, 'n' => PPR_SCHEDULE_MAX_ROWS]);
        foreach ($rawRows as $r) {
            if (!is_array($r)) return $err('ppr.schedule.err_number', ['line' => $ln]);
            $pid = is_scalar($r['product'] ?? null) ? trim((string)$r['product']) : '';
            $qty = ppr_sch_number($r['qty'] ?? null);
            if ($qty === null) return $err('ppr.schedule.err_number', ['line' => $ln]);
            [$bad, $hours] = ppr_sch_rule_split($r['hours'] ?? [], $nH, $ln);
            if ($bad !== null) return $errRule($bad);
            $hours = array_pad($hours, $nH, 0.0);
            if ($pid === '') {
                if ($qty != 0.0 || array_sum($hours) != 0.0) return $err('ppr.schedule.err_no_product', ['line' => $ln]);
                continue;                                     /* the blank row */
            }
            if (!isset($products[$pid]) || !ppr_sch_rule_line_takes($products[$pid], $line, $actor, $planned)) {
                return $err('ppr.schedule.err_product', ['line' => $ln]);
            }
            if (isset($seen[$pid])) return $err('ppr.schedule.err_duplicate', ['line' => $ln, 'product' => ppr_schedule_product_label($products[$pid])]);
            $seen[$pid] = true;
            $label = ppr_schedule_product_label($products[$pid]);
            $bad = ppr_sch_rule_qty($qty, $ln, $label);
            if ($bad !== null) return $errRule($bad);
            $rows[] = ['productId' => $pid, 'qty' => $qty, 'hours' => $hours, 'label' => $label];
        }

        /* the logging default goes first; the others keep their order */
        $first = is_scalar($in['first'] ?? null) ? (string)$in['first'] : '';
        foreach ($rows as $i => $r) {
            if ($i > 0 && $r['productId'] === $first) {
                array_splice($rows, $i, 1);
                array_unshift($rows, $r);
                break;
            }
        }

        $nPn = count($rows);
        $cuts = ppr_schedule_default_cuts($nPn, $nH);
        $cutsIn = is_array($in['cuts'] ?? null) ? array_values($in['cuts']) : [];
        if ($nPn > 1 && count($cutsIn) === $nPn - 1) {
            [$bad, $cuts] = ppr_sch_rule_cuts($cutsIn, $nH, $ln);
            if ($bad !== null) return $errRule($bad);
        }
        foreach ($rows as $i => $r) {
            if (array_sum($r['hours']) == 0.0) {
                $rows[$i]['hours'] = ppr_schedule_autofill($cuts, $nPn, $nH, $i, $r['qty']);
                continue;
            }
            $bad = ppr_sch_rule_sum($r['hours'], $r['qty'], $ln, $r['label']);
            if ($bad !== null) return $errRule($bad);
        }
        foreach ($rows as $i => $r) {
            $rowsOut[] = [
                'lineId' => $lid,
                'productId' => $r['productId'],
                'expectedQty' => $r['qty'],
                'sortOrder' => $i,
                'hourQty' => $rows[$i]['hours'],
                'mixCuts' => $nPn > 1 ? $cuts : [],
            ];
        }
    }

    $r = ppr_schedule_save($pdo, $actor, [
        'businessDate' => $date,
        'shiftId' => $shiftId,
        'shiftIds' => $targets,
        'rows' => $rowsOut,
        'lineIds' => $scopeIds,
    ]);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => __('ppr.schedule.err_save', ['reason' => (string)$r['error']])];
    }
    $saved = (int)($r['data']['saved'] ?? 0);

    /* on / off for every shift saved: only what differs from what is stored */
    $turnedOn = 0;
    $turnedOff = 0;
    $keptOn = [];
    foreach ($targets as $sid) {
        $enabled = array_fill_keys(ppr_shift_enabled_line_ids($pdo, $date, $sid), true);
        $on = [];
        $off = [];
        foreach ($scopeIds as $lid) {
            $is = isset($enabled[$lid]);
            if ($wantOn[$lid] && !$is) $on[] = $lid;
            if (!$wantOn[$lid] && $is) $off[] = $lid;
        }
        if ($on) {
            $a = ppr_schedule_set_lines_enabled($pdo, $actor, $date, $sid, $on, true);
            $turnedOn += count($a['applied']);
        }
        if ($off) {
            $a = ppr_schedule_set_lines_enabled($pdo, $actor, $date, $sid, $off, false);
            $turnedOff += count($a['applied']);
            foreach ($a['skipped'] as $lid) {
                $keptOn[] = trim((string)$visible[$lid]['code']) !== '' ? (string)$visible[$lid]['code'] : (string)$visible[$lid]['name'];
            }
        }
    }
    $names = array_map(static fn($sid) => (string)$shifts[$sid]['name'], $targets);
    $notice = __n('ppr.schedule.saved', $saved, ['shifts' => implode(', ', $names), 'date' => $date]);
    if ($turnedOn > 0) $notice .= ' ' . __n('ppr.schedule.turned_on', $turnedOn);
    if ($turnedOff > 0) $notice .= ' ' . __n('ppr.schedule.turned_off', $turnedOff);
    if ($keptOn) $notice .= ' ' . __('ppr.schedule.kept_on', ['lines' => implode(', ', array_unique($keptOn))]);
    return ['ok' => true, 'notice' => $notice, 'saved' => $saved];
}

/* ================================================================== the landing's "today" strip */

/**
 * Lines that run on the running shift among the person's lines - "running" as the calendar counts it (OP-13, David
 * 2026-10-14): switched on, or with a saved plan or closed output on that shift (ppr_sched_window_plan_actuals). Until
 * then this counted the switch only, so a planned line switched off ran in the calendar and not here.
 *
 * @param list<array<string,mixed>> $lines the person's active lines
 * @return array{on:int,of:int}
 */
function ppr_schedule_today_lines_on(PDO $pdo, array $lines, string $businessDate, string $shiftId): array
{
    $ids = array_values(array_unique(array_map(static fn($l) => (string)$l['id'], $lines)));
    $win = ppr_sched_window_plan_actuals($pdo, $businessDate, $businessDate, $ids, [$shiftId]);
    $on = 0;
    foreach ($ids as $lid) {
        if (!empty($win['on'][$businessDate][$shiftId][$lid])) $on++;
    }
    return ['on' => $on, 'of' => count($ids)];
}

/**
 * Open (not voided) WorkBlocks of a business date on the person's lines.
 *
 * @param list<array<string,mixed>> $lines
 */
function ppr_schedule_today_open_blocks(PDO $pdo, array $lines, string $businessDate): int
{
    $ids = array_map(static fn($l) => (string)$l['id'], $lines);
    if (!$ids) return 0;
    $st = $pdo->prepare("SELECT COUNT(*) FROM ppr_production_logs WHERE voided = 0 AND status = 'open' AND business_date = ?
                          AND line_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute(array_merge([$businessDate], $ids));
    return (int)$st->fetchColumn();
}

/**
 * Plan attainment so far on a business date on the person's lines: good parts logged in its WorkBlocks (open and
 * closed, not voided - hours first, as the plan-against-actual rule counts them) against the quantity planned for
 * the whole date, every shift.
 *
 * @param list<array<string,mixed>> $lines
 * @return array{good:float,planned:float,pct:?float}
 */
function ppr_schedule_today_attainment(PDO $pdo, array $lines, string $businessDate): array
{
    $ids = array_map(static fn($l) => (string)$l['id'], $lines);
    if (!$ids) return ['good' => 0.0, 'planned' => 0.0, 'pct' => null];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT COALESCE(SUM(expected_qty), 0) FROM ppr_schedule_rows WHERE business_date = ? AND line_id IN ($in)");
    $st->execute(array_merge([$businessDate], $ids));
    $planned = (float)$st->fetchColumn();
    $lg = $pdo->prepare("SELECT * FROM ppr_production_logs WHERE voided = 0 AND business_date = ? AND line_id IN ($in)");
    $lg->execute(array_merge([$businessDate], $ids));
    $good = 0.0;
    foreach ($lg->fetchAll() as $r) {
        foreach (ppr_log_good_by_product($r) as $g) $good += (float)$g;
    }
    return ['good' => $good, 'planned' => $planned, 'pct' => $planned > 0 ? $good / $planned * 100 : null];
}
