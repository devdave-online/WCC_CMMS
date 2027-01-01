<?php
/**
 * Production Performance (PPR) - the floor analytics: the live board, the 14-day trend, this day against the same
 * day last week, and the shift handoff. Rebuild of 2026-10-13.
 *
 * These ARE the rules api/ppr/analytics.php used to hold inline; that endpoint is now a thin wrapper around
 * ppr_analytics_view() with the same request and response, and the pages under _ppr/ call the same functions, so a
 * number on the Live board or the Reports page is the number the API (and the REST v1 gateway behind it) answers.
 *
 * Pure functions: PDO and arguments in, arrays out - no output, no headers, no exit.
 *
 * Project scope: a module user whose ppr_project_ids is a list sees only WorkBlocks of those projects; an EMPTY list
 * means no project at all (ppr_parse_project_ids: "[] = no projects"). The endpoint used to treat an empty list as
 * "no filter", so an account cut off from every project still read every project's trends, comparisons and handoff
 * (ppr_analytics_scope_sql() closes that). The API's dashboard view stays unscoped - the floor board was written to
 * show every open WorkBlock - while the Live board page applies the viewer's scope unless they hold ppr.supervise.
 */
require_once __DIR__ . '/ppr_core.php';

/**
 * The project filter for a viewer: [sql, params] to append to a WHERE on production logs aliased $alias.
 * null viewer, or one with every project: no filter. An empty project list: nothing matches.
 *
 * @return array{0:string,1:list<string>}
 */
function ppr_analytics_scope_sql(?array $viewer, string $alias = 'l'): array
{
    if ($viewer === null || !empty($viewer['allProjects'])) {
        return ['', []];
    }
    $ids = $viewer['projectIds'] ?? null;
    if ($ids === null) {
        return ['', []];
    }
    if (!empty($viewer['noProjects']) || !is_array($ids) || $ids === []) {
        return [' AND 1 = 0', []];
    }
    $ids = array_values(array_map('strval', $ids));
    return [" AND {$alias}.project_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
}

/** The scope a PAGE applies: ppr.supervise sees every project, anybody else their own (null = no filter). */
function ppr_analytics_page_scope(?array $actor): ?array
{
    if ($actor === null) {
        return ['allProjects' => false, 'projectIds' => [], 'noProjects' => true];
    }
    return ppr_user_has_perm($actor, 'ppr.supervise') ? null : $actor;
}

/**
 * Live board: every open WorkBlock for a business date (+ shift, + line), with the four-number summary.
 * $scope null = unscoped (the API's floor board).
 *
 * @return array{view:string,businessDate:string,shiftId:string,logs:list<array<string,mixed>>,summary:array{openCount:int,behindHours:int,totalQty:float|int,avgUph:float|null},serverNow:string}
 */
function ppr_analytics_dashboard(PDO $pdo, string $businessDate, string $shiftId, string $lineId, ?array $scope = null): array
{
    $sql = "SELECT l.*, ln.name AS line_name, pr.name AS project_name, pd.name AS product_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        LEFT JOIN ppr_products pd ON pd.id = l.product_id
        WHERE l.voided = 0 AND l.status = 'open'";
    $params = [];
    if ($businessDate !== '') {
        $sql .= ' AND l.business_date = ?';
        $params[] = $businessDate;
    }
    if ($shiftId !== '') {
        $sql .= ' AND l.shift_id = ?';
        $params[] = $shiftId;
    }
    if ($lineId !== '') {
        $sql .= ' AND l.line_id = ?';
        $params[] = $lineId;
    }
    [$scopeSql, $scopeParams] = ppr_analytics_scope_sql($scope);
    $sql .= $scopeSql;
    foreach ($scopeParams as $p) $params[] = $p;
    $sql .= ' ORDER BY l.line_id, l.start_at';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = array_map(fn($r) => ppr_log_row_enriched($pdo, $r), $stmt->fetchAll());
    $summary = [
        'openCount' => count($logs),
        'behindHours' => 0,
        'totalQty' => 0,
        'avgUph' => null,
    ];
    $uphSum = 0;
    $uphN = 0;
    foreach ($logs as $log) {
        $summary['totalQty'] += (float)($log['totalQuantity'] ?? $log['quantity'] ?? 0);
        if ($log['uph'] !== null) {
            $uphSum += (float)$log['uph'];
            $uphN++;
        }
        foreach ($log['hours'] ?? [] as $h) {
            if (($h['band'] ?? '') === 'behind') $summary['behindHours']++;
        }
    }
    if ($uphN > 0) $summary['avgUph'] = $uphSum / $uphN;
    return [
        'view' => 'dashboard',
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'logs' => $logs,
        'summary' => $summary,
        'serverNow' => date('c'),
    ];
}

/**
 * The Live board's wider KPI row, from the SAME logs ppr_analytics_dashboard() returned: output against plan (the
 * schedule's expected quantity per line when one is saved, else the WorkBlocks' own plan - the shift report's rule),
 * scrap, downtime and changeover. The four API numbers are passed through untouched.
 *
 * @param array<string,mixed> $board ppr_analytics_dashboard() result
 * @return array<string,int|float|null>
 */
function ppr_analytics_dashboard_kpis(PDO $pdo, array $board): array
{
    $s = $board['summary'];
    $good = 0.0;
    $scrap = 0.0;
    $dt = 0;
    $co = 0;
    $planByLine = [];
    foreach ($board['logs'] as $log) {
        $good += (float)($log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'] ?? 0);
        $scrap += (float)($log['scrapQuantity'] ?? 0);
        $dt += (int)($log['downtimeSeconds'] ?? 0);
        $co += (int)($log['changeoverSeconds'] ?? 0);
        $lid = (string)$log['lineId'];
        $planByLine[$lid] = ($planByLine[$lid] ?? 0.0) + (float)($log['planQuantity'] ?? 0);
    }
    $expected = 0.0;
    if ($planByLine !== [] && $board['businessDate'] !== '' && $board['shiftId'] !== '') {
        $ids = array_keys($planByLine);
        $st = $pdo->prepare('SELECT line_id, SUM(expected_qty) FROM ppr_schedule_rows WHERE business_date = ? AND shift_id = ? AND line_id IN ('
                            . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY line_id');
        $st->execute(array_merge([$board['businessDate'], $board['shiftId']], array_map('strval', $ids)));
        $sched = array_map('floatval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
        foreach ($planByLine as $lid => $plan) {
            $exp = (float)($sched[(string)$lid] ?? 0);
            $expected += $exp > 0 ? $exp : $plan;
        }
    } else {
        $expected = array_sum($planByLine);
    }
    return [
        'openCount' => (int)$s['openCount'],
        'totalQty' => (float)$s['totalQty'],
        'behindHours' => (int)$s['behindHours'],
        'avgUph' => $s['avgUph'] !== null ? (float)$s['avgUph'] : null,
        'goodQty' => $good,
        'expectedQty' => $expected,
        'attainment' => $expected > 0 ? (float)$s['totalQty'] / $expected : null,
        'scrapQty' => $scrap,
        'downtimeSeconds' => $dt,
        'changeoverSeconds' => $co,
    ];
}

/**
 * Closed WorkBlocks over the last $days days up to $businessDate: per-day series, hour bands, downtime Pareto.
 *
 * @return array<string,mixed>
 */
function ppr_analytics_trends(PDO $pdo, string $businessDate, string $shiftId, string $lineId, int $days, ?array $scope): array
{
    $from = date('Y-m-d', strtotime($businessDate . " -{$days} days"));
    $sql = "SELECT l.business_date, l.line_id, l.project_id, l.quantity, l.uph, l.net_seconds,
            l.good_quantity, l.scrap_quantity, l.downtime_seconds, l.oee, l.changeover_seconds,
            l.hours_json, ln.name AS line_name, pr.name AS project_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        WHERE l.voided = 0 AND l.status = 'closed'
          AND l.business_date >= ? AND l.business_date <= ?";
    $params = [$from, $businessDate];
    if ($shiftId !== '') {
        $sql .= ' AND l.shift_id = ?';
        $params[] = $shiftId;
    }
    if ($lineId !== '') {
        $sql .= ' AND l.line_id = ?';
        $params[] = $lineId;
    }
    [$scopeSql, $scopeParams] = ppr_analytics_scope_sql($scope);
    $sql .= $scopeSql;
    foreach ($scopeParams as $p) $params[] = $p;
    $sql .= ' ORDER BY l.business_date';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $byDate = [];
    $dtPareto = [];
    $behindHours = 0;
    $hourBands = ['behind' => 0, 'on' => 0, 'above' => 0, 'none' => 0];
    foreach ($rows as $r) {
        $d = $r['business_date'];
        if (!isset($byDate[$d])) {
            $byDate[$d] = [
                'date' => $d,
                'blocks' => 0,
                'qty' => 0.0,
                'scrap' => 0.0,
                'uphSum' => 0.0,
                'uphN' => 0,
                'oeeSum' => 0.0,
                'oeeN' => 0,
                'downtimeSec' => 0,
                'coSec' => 0,
            ];
        }
        $byDate[$d]['blocks']++;
        $good = $r['good_quantity'] !== null ? (float)$r['good_quantity'] : (float)$r['quantity'];
        $byDate[$d]['qty'] += $good;
        $byDate[$d]['scrap'] += (float)($r['scrap_quantity'] ?? 0);
        if ($r['uph'] !== null) {
            $byDate[$d]['uphSum'] += (float)$r['uph'];
            $byDate[$d]['uphN']++;
        }
        if ($r['oee'] !== null) {
            $byDate[$d]['oeeSum'] += (float)$r['oee'];
            $byDate[$d]['oeeN']++;
        }
        $byDate[$d]['downtimeSec'] += (int)($r['downtime_seconds'] ?? 0);
        $byDate[$d]['coSec'] += (int)($r['changeover_seconds'] ?? 0);

        $hours = ppr_jdec($r['hours_json'] ?? null, []);
        if (is_array($hours)) {
            foreach ($hours as $h) {
                $b = $h['band'] ?? 'none';
                if (!isset($hourBands[$b])) $hourBands[$b] = 0;
                $hourBands[$b]++;
                if ($b === 'behind') $behindHours++;
            }
            foreach (ppr_hours_downtime_pareto($hours) as $pitem) {
                $k = $pitem['codeId'] ?: $pitem['code'] ?: $pitem['name'];
                if (!isset($dtPareto[$k])) {
                    $dtPareto[$k] = $pitem;
                } else {
                    $dtPareto[$k]['seconds'] += $pitem['seconds'];
                    $dtPareto[$k]['count'] += $pitem['count'];
                }
            }
        }
    }
    $series = [];
    foreach ($byDate as $d => $v) {
        $series[] = [
            'date' => $d,
            'blocks' => $v['blocks'],
            'qty' => $v['qty'],
            'scrap' => $v['scrap'],
            'avgUph' => $v['uphN'] ? $v['uphSum'] / $v['uphN'] : null,
            'avgOee' => $v['oeeN'] ? $v['oeeSum'] / $v['oeeN'] : null,
            'downtimeMin' => round($v['downtimeSec'] / 60, 1),
            'changeoverMin' => round($v['coSec'] / 60, 1),
        ];
    }
    $pareto = array_values($dtPareto);
    usort($pareto, fn($a, $b) => $b['seconds'] <=> $a['seconds']);
    return [
        'view' => 'trends',
        'from' => $from,
        'to' => $businessDate,
        'days' => $days,
        'series' => $series,
        'hourBands' => $hourBands,
        'behindHours' => $behindHours,
        'downtimePareto' => array_slice($pareto, 0, 12),
        'blockCount' => count($rows),
    ];
}

/**
 * Closed WorkBlocks of one business date against the same weekday a week earlier.
 *
 * @return array<string,mixed>
 */
function ppr_analytics_compare(PDO $pdo, string $businessDate, string $shiftId, string $lineId, ?array $scope): array
{
    $sql = "SELECT l.*, ln.name AS line_name, pr.name AS project_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        WHERE l.voided = 0 AND l.status = 'closed' AND l.business_date = ?";
    $params = [$businessDate];
    if ($shiftId !== '') {
        $sql .= ' AND l.shift_id = ?';
        $params[] = $shiftId;
    }
    if ($lineId !== '') {
        $sql .= ' AND l.line_id = ?';
        $params[] = $lineId;
    }
    [$scopeSql, $scopeParams] = ppr_analytics_scope_sql($scope);
    $sql .= $scopeSql;
    foreach ($scopeParams as $p) $params[] = $p;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $today = $stmt->fetchAll();

    $prevDate = date('Y-m-d', strtotime($businessDate . ' -7 days'));
    $params[0] = $prevDate;
    $stmt->execute($params);
    $prev = $stmt->fetchAll();

    return [
        'view' => 'compare',
        'current' => ['date' => $businessDate, 'stats' => ppr_analytics_compare_agg($today)],
        'previous' => ['date' => $prevDate, 'stats' => ppr_analytics_compare_agg($prev)],
    ];
}

/** @return array<string,mixed> one side of the comparison */
function ppr_analytics_compare_agg(array $rows): array
{
    $qty = 0.0;
    $scrap = 0.0;
    $uphS = 0.0;
    $uphN = 0;
    $oeeS = 0.0;
    $oeeN = 0;
    $dt = 0;
    $co = 0;
    $byLine = [];
    $byProject = [];
    foreach ($rows as $r) {
        $g = $r['good_quantity'] !== null ? (float)$r['good_quantity'] : (float)$r['quantity'];
        $qty += $g;
        $scrap += (float)($r['scrap_quantity'] ?? 0);
        if ($r['uph'] !== null) {
            $uphS += (float)$r['uph'];
            $uphN++;
        }
        if ($r['oee'] !== null) {
            $oeeS += (float)$r['oee'];
            $oeeN++;
        }
        $dt += (int)($r['downtime_seconds'] ?? 0);
        $co += (int)($r['changeover_seconds'] ?? 0);
        $lid = $r['line_id'];
        if (!isset($byLine[$lid])) {
            $byLine[$lid] = ['lineId' => $lid, 'lineName' => $r['line_name'] ?: $lid, 'qty' => 0, 'uphSum' => 0, 'uphN' => 0];
        }
        $byLine[$lid]['qty'] += $g;
        if ($r['uph'] !== null) {
            $byLine[$lid]['uphSum'] += (float)$r['uph'];
            $byLine[$lid]['uphN']++;
        }
        $pid = $r['project_id'];
        if (!isset($byProject[$pid])) {
            $byProject[$pid] = ['projectId' => $pid, 'projectName' => $r['project_name'] ?: $pid, 'qty' => 0];
        }
        $byProject[$pid]['qty'] += $g;
    }
    foreach ($byLine as &$L) {
        $L['avgUph'] = $L['uphN'] ? $L['uphSum'] / $L['uphN'] : null;
        unset($L['uphSum'], $L['uphN']);
    }
    unset($L);
    return [
        'blocks' => count($rows),
        'qty' => $qty,
        'scrap' => $scrap,
        'avgUph' => $uphN ? $uphS / $uphN : null,
        'avgOee' => $oeeN ? $oeeS / $oeeN : null,
        'downtimeMin' => round($dt / 60, 1),
        'changeoverMin' => round($co / 60, 1),
        'byLine' => array_values($byLine),
        'byProject' => array_values($byProject),
    ];
}

/**
 * One shift's handoff: open and closed WorkBlocks, totals, downtime Pareto and the hours worth a word.
 * The caller makes sure $shiftId is not empty (the endpoint answers 400 "shiftId required for handoff").
 *
 * @return array<string,mixed>
 */
function ppr_analytics_handoff(PDO $pdo, string $businessDate, string $shiftId, string $lineId, ?array $scope): array
{
    $sql = "SELECT l.*, ln.name AS line_name, pr.name AS project_name, pd.name AS product_name
        FROM ppr_production_logs l
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        LEFT JOIN ppr_products pd ON pd.id = l.product_id
        WHERE l.voided = 0 AND l.business_date = ? AND l.shift_id = ?";
    $params = [$businessDate, $shiftId];
    if ($lineId !== '') {
        $sql .= ' AND l.line_id = ?';
        $params[] = $lineId;
    }
    [$scopeSql, $scopeParams] = ppr_analytics_scope_sql($scope);
    $sql .= $scopeSql;
    foreach ($scopeParams as $p) $params[] = $p;
    $sql .= ' ORDER BY l.status DESC, l.line_id, l.start_at';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = array_map(fn($r) => ppr_log_row_enriched($pdo, $r), $stmt->fetchAll());

    $open = [];
    $closed = [];
    $pareto = [];
    $issues = [];
    $good = 0;
    $scrap = 0;
    $co = 0;
    $dt = 0;
    foreach ($logs as $log) {
        if ($log['status'] === 'open') $open[] = $log;
        else $closed[] = $log;
        $good += (float)($log['goodQuantity'] ?? $log['totalQuantity'] ?? $log['quantity'] ?? 0);
        $scrap += (float)($log['scrapQuantity'] ?? 0);
        $co += (int)($log['changeoverSeconds'] ?? 0);
        $dt += (int)($log['downtimeSeconds'] ?? 0);
        foreach ($log['downtimePareto'] ?? [] as $pitem) {
            $k = $pitem['codeId'] ?: $pitem['name'];
            if (!isset($pareto[$k])) $pareto[$k] = $pitem;
            else {
                $pareto[$k]['seconds'] += $pitem['seconds'];
                $pareto[$k]['count'] += $pitem['count'];
            }
        }
        foreach ($log['hours'] ?? [] as $h) {
            if (($h['band'] ?? '') === 'behind' || in_array($h['flag'] ?? '', ['warn', 'critical'], true) || !empty($h['note'])) {
                $issues[] = [
                    'logId' => $log['id'],
                    'lineName' => $log['lineName'],
                    'interval' => ($h['hourStart'] ?? '') . ' → ' . ($h['hourEnd'] ?? ''),
                    'band' => $h['band'] ?? 'none',
                    'flag' => $h['flag'] ?? 'none',
                    'note' => $h['note'] ?? '',
                    'uph' => $h['uph'] ?? null,
                ];
            }
        }
    }
    $plist = array_values($pareto);
    usort($plist, fn($a, $b) => $b['seconds'] <=> $a['seconds']);
    $shift = null;
    if ($shiftId) {
        $s = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
        $s->execute([$shiftId]);
        $shift = $s->fetch() ?: null;
    }
    return [
        'view' => 'handoff',
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'shiftName' => $shift['name'] ?? '',
        'summary' => [
            'openBlocks' => count($open),
            'closedBlocks' => count($closed),
            'goodQuantity' => $good,
            'scrapQuantity' => $scrap,
            'changeoverMin' => round($co / 60, 1),
            'downtimeMin' => round($dt / 60, 1),
            'quality' => ($good + $scrap) > 0 ? $good / ($good + $scrap) : null,
        ],
        'downtimePareto' => array_slice($plist, 0, 8),
        'issues' => array_slice($issues, 0, 40),
        'open' => $open,
        'closed' => $closed,
    ];
}

/**
 * The endpoint's dispatcher: GET parameters in, the same answer api/ppr/analytics.php always gave.
 * $viewer is the authenticated module user; only the dashboard view ignores its project scope.
 *
 * @param array<string,mixed> $q
 * @return array{ok:bool,status:int,error:string,data:array<string,mixed>}
 */
function ppr_analytics_view(PDO $pdo, array $q, ?array $viewer): array
{
    $view = strtolower(trim((string)($q['view'] ?? 'dashboard')));
    $businessDate = trim((string)($q['businessDate'] ?? date('Y-m-d')));
    $shiftId = trim((string)($q['shiftId'] ?? ''));
    $lineId = trim((string)($q['lineId'] ?? ''));
    $days = min(90, max(1, (int)($q['days'] ?? 14)));
    $ok = static fn(array $data): array => ['ok' => true, 'status' => 200, 'error' => '', 'data' => $data];

    if ($view === 'dashboard') {
        /* The floor board. OP-61: the site's choice (PPR Settings) governs the page and this API alike - 'projects'
           scopes it to the viewer's projects (ppr.supervise sees all); 'floor', or not chosen yet, is every open block. */
        require_once __DIR__ . '/ppr_data.php';
        $scope = ppr_live_scope($pdo) === 'projects' ? ppr_analytics_page_scope($viewer) : null;
        return $ok(ppr_analytics_dashboard($pdo, $businessDate, $shiftId, $lineId, $scope));
    }
    if ($view === 'trends') {
        return $ok(ppr_analytics_trends($pdo, $businessDate, $shiftId, $lineId, $days, $viewer));
    }
    if ($view === 'compare') {
        return $ok(ppr_analytics_compare($pdo, $businessDate, $shiftId, $lineId, $viewer));
    }
    if ($view === 'handoff') {
        if ($shiftId === '') {
            return ['ok' => false, 'status' => 400, 'error' => 'shiftId required for handoff', 'data' => []];
        }
        return $ok(ppr_analytics_handoff($pdo, $businessDate, $shiftId, $lineId, $viewer));
    }
    return ['ok' => false, 'status' => 400, 'error' => 'Unknown view. Use dashboard, trends, compare, or handoff', 'data' => []];
}

/* ------------------------------------------------------------------ page helpers (no API counterpart) */

/**
 * The shift running at $now and the business date it belongs to. A shift that crosses midnight belongs to the
 * day it STARTED (ppr_shift_countdown ends it on the next day), so at 02:00 the night shift is yesterday's.
 * Nothing running: the first active shift, today.
 *
 * @param list<array<string,mixed>> $shifts active ppr_shifts rows
 * @return array{shiftId:string,businessDate:string,running:bool}
 */
function ppr_analytics_current_shift(array $shifts, ?int $now = null): array
{
    $now ??= time();
    $t = (int)date('G', $now) * 3600 + (int)date('i', $now) * 60 + (int)date('s', $now);
    foreach ($shifts as $s) {
        $a = ppr_time_to_sec((string)$s['start_time']);
        $b = ppr_time_to_sec((string)$s['end_time']);
        $cross = !empty($s['crosses_midnight']) || $b <= $a;
        if ($cross) {
            if ($t >= $a) return ['shiftId' => (string)$s['id'], 'businessDate' => date('Y-m-d', $now), 'running' => true];
            if ($t < $b) return ['shiftId' => (string)$s['id'], 'businessDate' => date('Y-m-d', strtotime('-1 day', $now)), 'running' => true];
        } elseif ($t >= $a && $t < $b) {
            return ['shiftId' => (string)$s['id'], 'businessDate' => date('Y-m-d', $now), 'running' => true];
        }
    }
    return ['shiftId' => (string)($shifts[0]['id'] ?? ''), 'businessDate' => date('Y-m-d', $now), 'running' => false];
}

/** @return list<array<string,mixed>> active shifts in clock order */
function ppr_analytics_shifts(PDO $pdo): array
{
    return $pdo->query('SELECT id, name, code, start_time, end_time, crosses_midnight FROM ppr_shifts WHERE active = 1 ORDER BY start_time, name')
               ->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Active lines the viewer may pick in a filter: every line for ppr.supervise or an all-projects account, else the
 * lines ppr_user_can_line() grants.
 *
 * @return list<array<string,mixed>>
 */
function ppr_analytics_lines(PDO $pdo, ?array $actor): array
{
    $rows = $pdo->query('SELECT id, code, name, project_id, cmms_workshop_id FROM ppr_lines WHERE active = 1 ORDER BY sort_order, name')
                ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (ppr_analytics_page_scope($actor) === null) {
        return $rows;
    }
    return array_values(array_filter($rows, static fn(array $l): bool => ppr_user_can_line($actor, $l)));
}

/** A Y-m-d string, or $fallback when the input is anything else (a page never passes garbage on to SQL). */
function ppr_analytics_valid_date(string $s, string $fallback): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d !== false && $d->format('Y-m-d') === $s) ? $s : $fallback;
}

/**
 * The products a WorkBlock ran, from its enriched hours (segments first), with the good quantity of each.
 *
 * @param array<string,mixed> $log ppr_log_row_enriched() result
 * @return list<array{label:string,qty:float}>
 */
function ppr_analytics_log_products(array $log): array
{
    $map = is_array($log['productMap'] ?? null) ? $log['productMap'] : [];
    $label = static function (string $pid) use ($map, $log): string {
        $p = $map[$pid] ?? null;
        if (is_array($p)) {
            return (string)(($p['label'] ?? '') !== '' ? $p['label'] : (($p['name'] ?? '') !== '' ? $p['name'] : $pid));
        }
        return $pid === (string)($log['productId'] ?? '') && ($log['productName'] ?? '') !== '' ? (string)$log['productName'] : $pid;
    };
    $by = [];
    foreach ($log['hours'] ?? [] as $h) {
        if (!is_array($h)) continue;
        foreach (ppr_hour_segments_from_raw($h, (string)($h['productId'] ?? $log['productId'] ?? '')) as $seg) {
            if (($seg['type'] ?? 'run') !== 'run') continue;
            $pid = trim((string)($seg['productId'] ?? ''));
            if ($pid === '') continue;
            $by[$pid] = ($by[$pid] ?? 0.0) + (float)($seg['quantity'] ?? 0);
        }
    }
    if ($by === [] && (string)($log['productId'] ?? '') !== '') {
        $by[(string)$log['productId']] = (float)($log['totalQuantity'] ?? $log['quantity'] ?? 0);
    }
    $out = [];
    foreach ($by as $pid => $q) {
        $out[] = ['label' => $label((string)$pid), 'qty' => (float)$q];
    }
    return $out;
}

/** A number for a page: grouped, $dec decimals, an em dash for "no value". */
function ppr_analytics_num(int|float|string|null $v, int $dec = 0): string
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return '—';
    }
    return number_format((float)$v, $dec);
}
