<?php
/**
 * Production Performance (PPR) - shift reports: the archived HTML report (ppr-exports/*.html), its CSV and Excel
 * exports, the archive's list and delete, plan against actual, and the WorkBlock exception snapshots.
 * Rebuild of 2026-10-13.
 *
 * These are the rules api/ppr/reports.php held inline; that endpoint is a thin wrapper now with the same request and
 * response (the REST v1 gateway proxies to it), and the _ppr/ pages (Reports, Archive) - and the hour board's
 * "submit shift performance" - call the same functions. ppr_render_report_html() moved here unchanged: archived
 * reports and js/ppr-report.js depend on its markup (data-row / data-line / data-band / data-hit / data-scrap /
 * data-project, #f-q, #f-line, #btn-theme). The report document itself stays English - it is a file that is
 * forwarded, opened on any device and kept; the pages around it are translated.
 *
 * Results come back as ['ok' => bool, 'status' => int, 'error' => string, 'extra' => array, 'data' => array]; nothing
 * here echoes, sends a header or exits. The only side effects are the ones the endpoint always had: the report file,
 * its audit rows, the retro-fill after a handover report, and deleting archived files / exception snapshots.
 *
 * Two changes against the inline endpoint, both deliberate:
 *   - CSV cells that a spreadsheet would run as a formula (text starting = + - @ tab CR) get a leading apostrophe
 *     (ppr_reports_csv_cell). A project called "=HYPERLINK(...)" used to reach Excel as a live formula.
 *   - deleting archived reports needs ppr.data (0058) - already true in the endpoint, now one rule for both callers.
 */
require_once __DIR__ . '/ppr_core.php';
require_once __DIR__ . '/ppr_schedule.php';   /* plan against actual: one copy of the rules (2026-10-13) */

/** @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} */
function ppr_reports_ok(array $data): array
{
    return ['ok' => true, 'status' => 200, 'error' => '', 'extra' => [], 'data' => $data];
}

/** @return array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} */
function ppr_reports_fail(string $error, int $status = 400, array $extra = []): array
{
    return ['ok' => false, 'status' => $status, 'error' => $error, 'extra' => $extra, 'data' => []];
}

/* ================================================================== the archive (ppr-exports/) */

function ppr_export_dir(): string
{
    $exportDir = realpath(dirname(__DIR__) . '/ppr-exports');
    if ($exportDir === false) {
        $exportDir = dirname(__DIR__) . '/ppr-exports';
        if (!is_dir($exportDir)) @mkdir($exportDir, 0775, true);
        $exportDir = realpath($exportDir) ?: $exportDir;
    }
    return $exportDir;
}

function ppr_export_safe_html_name(string $file): ?string
{
    $base = basename($file);
    if ($base === '' || $base === 'index.html') return null;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.html$/', $base)) return null;
    return $base;
}

function ppr_export_public_url(string $fileName): string
{
    return ppr_public_base_url() . '/ppr-exports/' . rawurlencode($fileName);
}

/** @return list<array{file:string,bytes:int,mtime:string,mtimeLabel:string,url:string}> newest first */
function ppr_list_archived_reports(): array
{
    $dir = ppr_export_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.html') ?: [];
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    $out = [];
    foreach ($files as $f) {
        $name = ppr_export_safe_html_name(basename($f));
        if ($name === null) continue;
        $out[] = [
            'file' => $name,
            'bytes' => (int)filesize($f),
            'mtime' => date('c', filemtime($f) ?: time()),
            'mtimeLabel' => date('Y-m-d H:i', filemtime($f) ?: time()),
            'url' => '/ppr-exports/' . rawurlencode($name),
        ];
    }
    return $out;
}

/**
 * Delete archived reports: { file } or { files: [...] }. Needs ppr.data - archived reports are records, and
 * removing them is data administration (0058), not "can view reports".
 */
function ppr_reports_delete(PDO $pdo, array $actor, array $in): array
{
    if (!ppr_user_has_perm($actor, 'ppr.data')) {
        return ppr_reports_fail('Deleting archived reports needs the ppr.data permission', 403);
    }
    $names = [];
    if (!empty($in['files']) && is_array($in['files'])) {
        foreach ($in['files'] as $f) {
            $n = ppr_export_safe_html_name((string)$f);
            if ($n) $names[] = $n;
        }
    } else {
        $n = ppr_export_safe_html_name((string)($in['file'] ?? ''));
        if ($n) $names[] = $n;
    }
    $names = array_values(array_unique($names));
    if (!$names) return ppr_reports_fail('Invalid report file');
    $deleted = [];
    $missing = [];
    $failed = [];
    $dir = ppr_export_dir();
    foreach ($names as $name) {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            $missing[] = $name;
            continue;
        }
        if (!@unlink($path)) {
            $failed[] = $name;
            continue;
        }
        $deleted[] = $name;
    }
    if ($deleted) {
        ppr_audit_log($pdo, [
            'action' => 'report.delete',
            'entityType' => 'report',
            'entityId' => $deleted[0],
            'entityLabel' => implode(', ', $deleted),
            'summary' => ($actor['username'] ?? '') . ' deleted ' . count($deleted) . ' archived report(s)',
            'userId' => $actor['id'] ?? null,
            'username' => $actor['username'] ?? '',
            'displayName' => $actor['displayName'] ?? '',
            'meta' => ['files' => $deleted],
        ]);
    }
    if (!$deleted && $failed) return ppr_reports_fail('Could not delete report', 500);
    if (!$deleted && $missing && !$failed) return ppr_reports_fail('Report not found', 404);
    return ppr_reports_ok([
        'message' => 'Deleted ' . count($deleted),
        'deleted' => $deleted,
        'missing' => $missing,
        'failed' => $failed,
        'files' => ppr_list_archived_reports(),
    ]);
}

/* ================================================================== generate / export */

/**
 * The request both the export and the report share: date, shift, optional line, the WorkBlock and exception
 * selection. data: businessDate, shiftId, lineId, logIds, exceptionIds, includeExceptions, shift (the row).
 */
function ppr_reports_parse(PDO $pdo, array $in): array
{
    $businessDate = trim((string)($in['businessDate'] ?? date('Y-m-d')));
    $shiftId = trim((string)($in['shiftId'] ?? ''));
    $lineId = trim((string)($in['lineId'] ?? ''));
    /* Keys this function does not read are ignored, so an older client that still sends an extra flag
       does not get a 400. */
    $logIds = [];
    if (!empty($in['logIds']) && is_array($in['logIds'])) {
        foreach ($in['logIds'] as $lid) {
            $lid = trim((string)$lid);
            if ($lid !== '' && !str_starts_with($lid, 'exc:')) $logIds[] = $lid;
        }
        $logIds = array_values(array_unique($logIds));
    }
    $exceptionIds = [];
    if (!empty($in['exceptionIds']) && is_array($in['exceptionIds'])) {
        foreach ($in['exceptionIds'] as $eid) {
            $eid = trim((string)$eid);
            if (str_starts_with($eid, 'exc:')) $eid = substr($eid, 4);
            if ($eid !== '') $exceptionIds[] = $eid;
        }
        $exceptionIds = array_values(array_unique($exceptionIds));
    }
    $includeExceptions = !empty($in['includeExceptions']);

    if ($shiftId === '') return ppr_reports_fail('shiftId required');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) return ppr_reports_fail('Invalid businessDate');

    $sstmt = $pdo->prepare('SELECT * FROM ppr_shifts WHERE id = ?');
    $sstmt->execute([$shiftId]);
    $shift = $sstmt->fetch();
    if (!$shift) return ppr_reports_fail('Shift not found', 404);
    return ppr_reports_ok([
        'businessDate' => $businessDate,
        'shiftId' => $shiftId,
        'lineId' => $lineId,
        'logIds' => $logIds,
        'exceptionIds' => $exceptionIds,
        'includeExceptions' => $includeExceptions,
        'shift' => $shift,
    ]);
}

/**
 * Spreadsheet export (CSV / Excel) - open + closed non-voided WorkBlocks of the selection, block rows and segment
 * rows. data: fileName, contentType, body (the bytes to send), format ('csv' | 'xlsx'), rows (count).
 * 'xlsx' and 'xls' answer the SpreadsheetML .xls the endpoint always sent; $ooxml (the Reports page) answers a
 * real .xlsx through inc/xlsx.php instead - the endpoint never passes it, so its contract is unchanged.
 */
function ppr_reports_export(PDO $pdo, array $actor, array $in, bool $ooxml = false): array
{
    $p = ppr_reports_parse($pdo, $in);
    if (!$p['ok']) return $p;
    ['businessDate' => $businessDate, 'shiftId' => $shiftId, 'lineId' => $lineId, 'logIds' => $logIds,
     'exceptionIds' => $exceptionIds, 'includeExceptions' => $includeExceptions, 'shift' => $shift] = $p['data'];

    $format = strtolower(trim((string)($in['format'] ?? 'csv')));
    if (!in_array($format, ['csv', 'xlsx', 'xls'], true)) {
        return ppr_reports_fail('format must be csv or xlsx');
    }
    [$rows, $baseName] = ppr_reports_export_rows($pdo, $businessDate, $shiftId, $lineId, $logIds, $exceptionIds, $includeExceptions, $shift);

    ppr_audit_log($pdo, [
        'action' => 'report.export',
        'entityType' => 'report',
        'entityId' => $baseName . '.' . ($format === 'csv' ? 'csv' : ($ooxml ? 'xlsx' : 'xls')),
        'entityLabel' => $baseName,
        'summary' => "{$actor['username']} exported {$format} report {$businessDate} / {$shift['name']} rows=" . count($rows),
        'userId' => $actor['id'],
        'username' => $actor['username'],
        'displayName' => $actor['displayName'],
    ]);

    if ($format === 'csv') {
        return ppr_reports_ok(['format' => 'csv', 'fileName' => $baseName . '.csv', 'contentType' => 'text/csv; charset=UTF-8',
                               'body' => ppr_reports_csv_string($rows), 'rows' => count($rows)]);
    }
    if ($ooxml) {
        return ppr_reports_ok(['format' => 'xlsx', 'fileName' => $baseName . '.xlsx',
                               'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                               'body' => ppr_reports_xlsx_string($rows), 'rows' => count($rows)]);
    }
    return ppr_reports_ok(['format' => 'xlsx', 'fileName' => $baseName . '.xls', 'contentType' => 'application/vnd.ms-excel; charset=UTF-8',
                           'body' => ppr_reports_spreadsheetml_string($rows), 'rows' => count($rows)]);
}

/**
 * The flat export rows and the file's base name (PPR_<shift>_<date>_<His>).
 *
 * @param list<string> $logIds
 * @param list<string> $exceptionIds
 * @return array{0:list<array<string,scalar|null>>,1:string}
 */
function ppr_reports_export_rows(PDO $pdo, string $businessDate, string $shiftId, string $lineId, array $logIds, array $exceptionIds, bool $includeExceptions, array $shift): array
{
    $sql = "SELECT l.*, ln.name AS line_name, ln.code AS line_code,
            pr.name AS project_name, pd.name AS product_name, pd.code AS product_code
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
    if ($logIds) {
        $ph = implode(',', array_fill(0, count($logIds), '?'));
        $sql .= " AND l.id IN ($ph)";
        foreach ($logIds as $lid) $params[] = $lid;
    }
    $sql .= ' ORDER BY l.line_id, l.start_at';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $logs = $stmt->fetchAll();
    if ($exceptionIds || ($includeExceptions && !$logIds)) {
        $logs = array_merge($logs, ppr_load_exception_production_rows($pdo, $businessDate, $shiftId, $lineId, $exceptionIds));
    }
    /* OP-62: an open row (still running, or set aside while it ran) exports the pace of its counted hours */
    $logs = ppr_reports_attach_running_pace($pdo, $logs);
    $prodMap = ppr_product_map_for_logs($pdo, $logs);
    // Expand product map for hour products
    $extraIds = [];
    foreach ($logs as $r) {
        foreach (ppr_jdec($r['hours_json'] ?? null, []) ?: [] as $h) {
            if (!is_array($h)) continue;
            $pid = trim((string)($h['productId'] ?? ''));
            if ($pid !== '' && !isset($prodMap[$pid])) $extraIds[$pid] = true;
        }
    }
    if ($extraIds) {
        $ph = implode(',', array_fill(0, count($extraIds), '?'));
        $st = $pdo->prepare("SELECT * FROM ppr_products WHERE id IN ($ph)");
        $st->execute(array_keys($extraIds));
        while ($pr = $st->fetch()) {
            $prodMap[$pr['id']] = ppr_product_row($pr);
        }
    }

    $rows = ppr_export_build_rows($logs, $prodMap, $shift, $businessDate);
    $shiftCode = $shift['code'] ?: preg_replace('/\s+/', '', (string)$shift['name']);
    $baseName = sprintf(
        'PPR_%s_%s_%s',
        preg_replace('/[^A-Za-z0-9_-]/', '', $shiftCode),
        str_replace('-', '', $businessDate),
        date('His')
    );
    return [$rows, $baseName];
}

/**
 * OP-62 (David 2026-10-15): every OPEN row of a report or an export - a block set aside as an exception while it ran,
 * or (in an export) one still running - carries _paceRunning: the pace basis of exactly the hours its OEE counts,
 * ppr_running_row_pace() at ppr_running_block_cut(end_at, _archived_at) - their parts, scrap, run, gross and break
 * seconds, rate and cycle. Every PACE and OEE figure of the report and the export reads it for such a row (a closed row
 * keeps its stored figures); every OUTPUT figure (quantities) keeps every hour. Without it a set-aside block mixed the
 * parts of every hour - those filled in ahead too - with its stored run time.
 *
 * @param list<array<string,mixed>> $logs
 * @return list<array<string,mixed>>
 */
function ppr_reports_attach_running_pace(PDO $pdo, array $logs): array
{
    foreach ($logs as $i => $r) {
        if (($r['status'] ?? '') !== 'open') continue;
        $hoursP = ppr_jdec($r['hours_json'] ?? null, []);
        $logs[$i]['_paceRunning'] = ppr_running_row_pace($pdo, $r, is_array($hoursP) ? $hoursP : []);
    }
    return $logs;
}

/**
 * The HTML shift report: closed WorkBlocks (all of the filter, or the selected logIds) plus selected or included
 * exception snapshots, written to ppr-exports/ and audited. A handover report also retro-fills the schedule.
 * data: the endpoint's answer (fileName, filePath, url, businessDate, shiftName, summary, byLine, retrofill).
 */
function ppr_reports_generate(PDO $pdo, array $actor, array $in): array
{
    $p = ppr_reports_parse($pdo, $in);
    if (!$p['ok']) return $p;
    ['businessDate' => $businessDate, 'shiftId' => $shiftId, 'lineId' => $lineId, 'logIds' => $logIds,
     'exceptionIds' => $exceptionIds, 'includeExceptions' => $includeExceptions, 'shift' => $shift] = $p['data'];

    // HTML report: only closed blocks. Optional logIds = user selection from Reports UI.
    if ($logIds) {
        // Selected set must all be closed non-voided in scope
        $ph = implode(',', array_fill(0, count($logIds), '?'));
        $chk = $pdo->prepare("SELECT id, status, voided, business_date, shift_id, line_id FROM ppr_production_logs WHERE id IN ($ph)");
        $chk->execute($logIds);
        $found = $chk->fetchAll();
        $byId = [];
        foreach ($found as $r) $byId[$r['id']] = $r;
        $bad = [];
        foreach ($logIds as $lid) {
            if (!isset($byId[$lid])) {
                $bad[] = $lid . ' (missing)';
                continue;
            }
            $r = $byId[$lid];
            if ((int)$r['voided']) $bad[] = $lid . ' (voided)';
            elseif ($r['status'] !== 'closed') $bad[] = $lid . ' (still open)';
            elseif ($r['business_date'] !== $businessDate || $r['shift_id'] !== $shiftId) $bad[] = $lid . ' (wrong date/shift)';
            elseif ($lineId !== '' && $r['line_id'] !== $lineId) $bad[] = $lid . ' (wrong line)';
        }
        if ($bad) {
            return ppr_reports_fail('Selected WorkBlocks cannot be included in HTML report: ' . implode(', ', array_slice($bad, 0, 8)), 409, [
                'invalidIds' => $bad,
            ]);
        }
    } elseif (!$exceptionIds) {
        // Legacy: entire filter scope — all open must be closed first
        $openSql = "SELECT id, line_id FROM ppr_production_logs WHERE status='open' AND voided=0 AND business_date=? AND shift_id=?";
        $openParams = [$businessDate, $shiftId];
        if ($lineId !== '') {
            $openSql .= ' AND line_id = ?';
            $openParams[] = $lineId;
        }
        $ost = $pdo->prepare($openSql);
        $ost->execute($openParams);
        $opens = $ost->fetchAll();
        if ($opens) {
            return ppr_reports_fail('Close/sign-off all open blocks before generating a full-shift report, or select closed WorkBlocks only', 409, [
                'openCount' => count($opens),
                'openIds' => array_column($opens, 'id'),
            ]);
        }
    }

    $logs = [];
    if ($logIds || !$exceptionIds) {
        $sql = "SELECT l.*, ln.name AS line_name, ln.code AS line_code,
                pr.name AS project_name, pd.name AS product_name, pd.code AS product_code
            FROM ppr_production_logs l
            LEFT JOIN ppr_lines ln ON ln.id = l.line_id
            LEFT JOIN ppr_projects pr ON pr.id = l.project_id
            LEFT JOIN ppr_products pd ON pd.id = l.product_id
            WHERE l.voided = 0 AND l.status = 'closed' AND l.business_date = ? AND l.shift_id = ?";
        $params = [$businessDate, $shiftId];
        if ($lineId !== '') {
            $sql .= ' AND l.line_id = ?';
            $params[] = $lineId;
        }
        if ($logIds) {
            $ph = implode(',', array_fill(0, count($logIds), '?'));
            $sql .= " AND l.id IN ($ph)";
            foreach ($logIds as $lid) $params[] = $lid;
        }
        $sql .= ' ORDER BY l.line_id, l.start_at';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $logs = $stmt->fetchAll();
    }
    if ($exceptionIds || ($includeExceptions && !$logIds)) {
        $logs = array_merge($logs, ppr_load_exception_production_rows($pdo, $businessDate, $shiftId, $lineId, $exceptionIds));
    }
    if (!$logs) {
        return ppr_reports_fail('No closed WorkBlocks match the selection. Tick closed blocks in Reports, then generate.');
    }
    /* OP-49: a block set aside as an exception while it ran is still an OPEN block - its OEE counts its logged hours
       only, cut when it was set aside (ppr_running_row_oee). Closed blocks keep the OEE of every hour, as closing
       stored it. Both OEE figures below (per project, per block) read _oeeRunning when it is there. */
    foreach ($logs as $i => $r) {
        if (($r['status'] ?? '') !== 'open') continue;
        $hoursR = ppr_jdec($r['hours_json'] ?? null, []);
        $rngR = ppr_range_from_fields(isset($r['target_uph_min']) ? (float)$r['target_uph_min'] : null,
            isset($r['target_uph_max']) ? (float)$r['target_uph_max'] : null, isset($r['target_uph']) ? (float)$r['target_uph'] : null);
        $midR = ($rngR['min'] !== null && $rngR['max'] !== null) ? ($rngR['min'] + $rngR['max']) / 2.0 : ($rngR['min'] ?? $rngR['max']);
        $logs[$i]['_oeeRunning'] = ppr_running_row_oee($pdo, $r, is_array($hoursR) ? $hoursR : [], $midR);
    }
    /* OP-62: and its pace basis - the same hours, the same cut (ppr_reports_attach_running_pace) */
    $logs = ppr_reports_attach_running_pace($pdo, $logs);
    $prodMap = ppr_product_map_for_logs($pdo, $logs);
    $scrapMap = ppr_scrap_code_map($pdo);

    // Aggregate by line
    $byLine = [];
    $totalQty = 0;
    $totalScrap = 0;
    $totalNet = 0;
    $totalGross = 0;
    $totalBreak = 0;
    $anomalies = [];
    $cycleSum = 0;
    $cycleN = 0;
    $allScrap = [];
    $idealNetSum = 0.0;
    $idealNetW = 0.0;
    /* OP-62: the pace / OEE basis - a closed block's stored figures, a set-aside running block's counted hours. The
       quantities shown as output ($totalQty, a line's quantity, scrap finds) keep every hour. */
    $paceQtyByLine = [];
    $basisGood = 0;
    $basisScrap = 0;

    foreach ($logs as $r) {
        $lid = $r['line_id'];
        if (!isset($byLine[$lid])) {
            $byLine[$lid] = [
                'lineId' => $lid,
                'lineName' => $r['line_name'] ?: $lid,
                'lineCode' => $r['line_code'] ?: '',
                'quantity' => 0,
                'scrapQuantity' => 0,
                'planQuantity' => 0,
                'netSeconds' => 0,
                'grossSeconds' => 0,
                'breakSeconds' => 0,
                'blocks' => 0,
                'uph' => null,
                'avgCycleSeconds' => null,
                'backfilledHours' => 0,
                'backfilledLabels' => [],
                'projectIds' => [],
                'products' => [],
                'changeoverSeconds' => 0,
                'downtimeSeconds' => 0,
                'expected' => 0,
                'planHit' => 'noplan',
                'scrapEvents' => [],
                'coEvents' => [],
                'dtEvents' => [],
            ];
        }
        $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
        $qty = ppr_total_quantity((float)$r['quantity'], $items);
        $net = (int)($r['net_seconds'] ?? 0);
        $grossB = (int)($r['gross_seconds'] ?? 0);
        $breakB = (int)($r['break_seconds'] ?? 0);
        $paceQty = $qty;
        $scrapB = (float)($r['scrap_quantity'] ?? 0);
        $cycleB = $r['cycle_seconds'];
        if (isset($r['_paceRunning'])) {
            /* set aside while it ran: its counted hours only, cut where it was set aside (OP-62) */
            $net = (int)$r['_paceRunning']['net_seconds'];
            $grossB = (int)$r['_paceRunning']['gross_seconds'];
            $breakB = (int)$r['_paceRunning']['break_seconds'];
            $paceQty = (float)$r['_paceRunning']['good_quantity'];
            $scrapB = (float)$r['_paceRunning']['scrap_quantity'];
            $cycleB = $r['_paceRunning']['cycle_seconds'];
        }
        $paceQtyByLine[$lid] = ($paceQtyByLine[$lid] ?? 0) + $paceQty;
        $basisGood += $paceQty;
        $basisScrap += $scrapB;
        $byLine[$lid]['quantity'] += $qty;
        $byLine[$lid]['scrapQuantity'] += (float)($r['scrap_quantity'] ?? 0);
        $byLine[$lid]['planQuantity'] += (float)($r['plan_quantity'] ?? 0);
        $byLine[$lid]['netSeconds'] += $net;
        $byLine[$lid]['grossSeconds'] += $grossB;
        $byLine[$lid]['breakSeconds'] += $breakB;
        $byLine[$lid]['blocks']++;
        $hoursAgg = ppr_jdec($r['hours_json'] ?? null, []);
        if (!is_array($hoursAgg)) $hoursAgg = [];
        $ev = ppr_report_event_details($hoursAgg, $scrapMap);
        foreach (ppr_log_product_lines($r, $prodMap) as $pl) {
            $pp = trim((string)($pl['productId'] ?? ''));
            if ($pp === '') continue;
            $byLine[$lid]['products'][$pp] = (string)($pl['label'] ?? $pp);
        }
        $projNameBlk = trim((string)($r['project_name'] ?? ''));
        $projIdBlk = trim((string)($r['project_id'] ?? ''));
        foreach ($ev['scrap'] as $e) {
            $spid = trim((string)($e['productId'] ?? $r['product_id'] ?? ''));
            $e['lineId'] = $lid;
            $e['lineCode'] = $byLine[$lid]['lineCode'];
            $e['lineName'] = $byLine[$lid]['lineName'];
            $e['projectId'] = $projIdBlk;
            $e['projectName'] = $projNameBlk !== '' ? $projNameBlk : $projIdBlk;
            $e['productId'] = $spid;
            $e['productLabel'] = ppr_product_line_label($prodMap, $spid, $r['product_name'] ?? null, null);
            $byLine[$lid]['scrapEvents'][] = $e;
            $allScrap[] = $e;
        }
        foreach ($ev['co'] as $e) $byLine[$lid]['coEvents'][] = $e;
        foreach ($ev['dt'] as $e) $byLine[$lid]['dtEvents'][] = $e;
        $coAdd = (int)($r['changeover_seconds'] ?? 0);
        if ($coAdd <= 0) $coAdd = ppr_hours_changeover_seconds($hoursAgg);
        $dtAdd = (int)($r['downtime_seconds'] ?? 0);
        if ($dtAdd <= 0) $dtAdd = ppr_hours_downtime_seconds($hoursAgg);
        $byLine[$lid]['changeoverSeconds'] += $coAdd;
        $byLine[$lid]['downtimeSeconds'] += $dtAdd;
        $bf = ppr_hours_backfill_summary($hoursAgg);
        $byLine[$lid]['backfilledHours'] += $bf['count'];
        foreach ($bf['labels'] as $lab) {
            $byLine[$lid]['backfilledLabels'][] = $lab;
        }
        $byLine[$lid]['backfilledLabels'] = array_values(array_unique($byLine[$lid]['backfilledLabels']));
        $pid = trim((string)($r['project_id'] ?? ''));
        if ($pid !== '') {
            $byLine[$lid]['projectIds'][$pid] = (string)($r['project_name'] ?? $pid);
        }
        $totalQty += $qty;
        $totalScrap += (float)($r['scrap_quantity'] ?? 0);
        $totalNet += $net;
        $totalGross += $grossB;
        $totalBreak += $breakB;
        if (!empty($r['anomaly'])) {
            $anomalies[] = ($r['line_name'] ?: $lid) . ': ' . ($r['anomaly_note'] ?: 'anomaly') . " (block {$r['id']})";
        }
        if ($cycleB !== null && (float)$cycleB > 0) {
            $cycleSum += (float)$cycleB;
            $cycleN++;
        }
        $minULog = isset($r['target_uph_min']) ? (float)$r['target_uph_min'] : null;
        $maxULog = isset($r['target_uph_max']) ? (float)$r['target_uph_max'] : null;
        $legacyTLog = isset($r['target_uph']) ? (float)$r['target_uph'] : null;
        $rngLog = ppr_range_from_fields($minULog, $maxULog, $legacyTLog);
        $midLog = null;
        if ($rngLog['min'] !== null && $rngLog['max'] !== null) $midLog = ($rngLog['min'] + $rngLog['max']) / 2.0;
        elseif ($rngLog['min'] !== null) $midLog = $rngLog['min'];
        elseif ($rngLog['max'] !== null) $midLog = $rngLog['max'];
        if ($midLog !== null && $midLog > 0 && $net > 0) {
            $idealNetSum += $midLog * $net;
            $idealNetW += $net;
        }
    }

    $schedExp = [];
    try {
        $stExp = $pdo->prepare('SELECT line_id, SUM(expected_qty) AS exp FROM ppr_schedule_rows WHERE business_date=? AND shift_id=? GROUP BY line_id');
        $stExp->execute([$businessDate, $shiftId]);
        foreach ($stExp->fetchAll() as $er) {
            $schedExp[(string)$er['line_id']] = (float)$er['exp'];
        }
    } catch (Throwable $e) {
        $schedExp = [];
    }
    $totalExpected = 0.0;
    $hitLines = 0;
    $missLines = 0;
    foreach ($byLine as &$L) {
        $paceQtyL = $paceQtyByLine[$L['lineId']] ?? 0;
        if ($paceQtyL > 0 && $L['netSeconds'] > 0) {
            $L['uph'] = $paceQtyL / ($L['netSeconds'] / 3600.0);
            $L['avgCycleSeconds'] = $L['netSeconds'] / $paceQtyL;
        }
        $plan = (float)$L['planQuantity'];
        $sched = (float)($schedExp[(string)$L['lineId']] ?? 0);
        $exp = $sched > 0 ? $sched : $plan;
        $L['expected'] = $exp;
        $good = (float)$L['quantity'];
        if ($exp <= 0) {
            $L['planHit'] = 'noplan';
        } elseif ($good + 0.0001 >= $exp) {
            $L['planHit'] = 'hit';
            $hitLines++;
        } else {
            $L['planHit'] = 'miss';
            $missLines++;
        }
        $totalExpected += $exp;
    }
    unset($L);

    $overallUph = ($basisGood > 0 && $totalNet > 0) ? $basisGood / ($totalNet / 3600.0) : null;
    $avgCycle = $cycleN > 0 ? $cycleSum / $cycleN : (($basisGood > 0 && $totalNet > 0) ? $totalNet / $basisGood : null);
    $totalCo = 0;
    $totalDt = 0;
    $totalBf = 0;
    foreach ($byLine as $Lsum) {
        $totalCo += (int)$Lsum['changeoverSeconds'];
        $totalDt += (int)$Lsum['downtimeSeconds'];
        $totalBf += (int)$Lsum['backfilledHours'];
    }
    $totalAvail = max(0, $totalGross - $totalBreak);
    $totalPieces = $basisGood + $basisScrap;
    $overallA = ($totalAvail > 0) ? max(0.0, min(1.0, $totalNet / $totalAvail)) : null;
    $overallQ = ($totalPieces > 0) ? max(0.0, min(1.0, $basisGood / $totalPieces)) : null;
    $overallP = null;
    if ($totalNet > 0 && $totalPieces > 0 && $idealNetW > 0) {
        $ideal = $idealNetSum / $idealNetW;
        if ($ideal > 0) {
            $overallP = min(1.0, ($totalPieces / ($totalNet / 3600.0)) / $ideal);
        }
    } elseif ($totalNet > 0 && $totalPieces > 0) {
        $overallP = 1.0;
    }
    $overallOee = ($overallA !== null && $overallP !== null && $overallQ !== null)
        ? min(1.0, $overallA * $overallP * $overallQ) : null;

    $projectGroups = [];
    foreach ($logs as $r) {
        $pk = trim((string)($r['project_id'] ?? ''));
        $key = $pk !== '' ? $pk : '_none';
        if (!isset($projectGroups[$key])) {
            $projectGroups[$key] = [
                'id' => $pk,
                'name' => ($r['project_name'] ?? '') !== '' ? (string)$r['project_name'] : ($pk !== '' ? $pk : '(no project)'),
                'quantity' => 0.0,
                'scrapQuantity' => 0.0,
                'planQuantity' => 0.0,
                'changeoverSeconds' => 0,
                'downtimeSeconds' => 0,
                'netSeconds' => 0,
                'logCount' => 0,
                'oeeW' => 0.0,
                'oeeN' => 0.0,
            ];
        }
        $hoursG = ppr_jdec($r['hours_json'] ?? null, []);
        if (!is_array($hoursG)) $hoursG = [];
        $itemsG = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
        $qtyG = ppr_hours_total_qty($hoursG);
        if ($qtyG <= 0) $qtyG = ppr_total_quantity((float)($r['quantity'] ?? 0), $itemsG);
        $netG = isset($r['_paceRunning']) ? (int)$r['_paceRunning']['net_seconds'] : (int)($r['net_seconds'] ?? 0);   /* OP-62: the OEE's own run time */
        $coG = (int)($r['changeover_seconds'] ?? 0);
        if ($coG <= 0) $coG = ppr_hours_changeover_seconds($hoursG);
        $dtG = (int)($r['downtime_seconds'] ?? 0);
        if ($dtG <= 0) $dtG = ppr_hours_downtime_seconds($hoursG);
        $minG = isset($r['target_uph_min']) ? (float)$r['target_uph_min'] : null;
        $maxG = isset($r['target_uph_max']) ? (float)$r['target_uph_max'] : null;
        $legG = isset($r['target_uph']) ? (float)$r['target_uph'] : null;
        $rngG = ppr_range_from_fields($minG, $maxG, $legG);
        $midG = null;
        if ($rngG['min'] !== null && $rngG['max'] !== null) $midG = ($rngG['min'] + $rngG['max']) / 2.0;
        elseif ($rngG['min'] !== null) $midG = $rngG['min'];
        elseif ($rngG['max'] !== null) $midG = $rngG['max'];
        $qoG = ppr_block_quality_and_oee($hoursG, $midG);
        if (isset($r['_oeeRunning'])) $qoG = array_merge($qoG, $r['_oeeRunning']);   /* OP-49: set aside while it ran */
        $projectGroups[$key]['quantity'] += $qtyG;
        $projectGroups[$key]['scrapQuantity'] += (float)($r['scrap_quantity'] ?? $qoG['scrapQuantity'] ?? 0);
        $projectGroups[$key]['planQuantity'] += (float)($r['plan_quantity'] ?? 0);
        $projectGroups[$key]['changeoverSeconds'] += $coG;
        $projectGroups[$key]['downtimeSeconds'] += $dtG;
        $projectGroups[$key]['netSeconds'] += $netG;
        $projectGroups[$key]['logCount']++;
        if ($qoG['oee'] !== null && $netG > 0) {
            $projectGroups[$key]['oeeW'] += ((float)$qoG['oee']) * $netG;
            $projectGroups[$key]['oeeN'] += $netG;
        }
    }
    foreach ($projectGroups as &$gRow) {
        $gRow['oee'] = ($gRow['oeeN'] > 0) ? ($gRow['oeeW'] / $gRow['oeeN']) : null;
        unset($gRow['oeeW'], $gRow['oeeN']);
    }
    unset($gRow);
    $projectGroups = array_values($projectGroups);

    $reportKind = strtolower(trim((string)($in['reportKind'] ?? '')));
    if (!in_array($reportKind, ['handover', 'custom'], true)) {
        $reportKind = ($lineId !== '') ? 'custom' : 'handover';
    }
    $breakdown = strtolower(trim((string)($in['breakdown'] ?? 'line')));
    if ($reportKind !== 'custom' || $breakdown !== 'project') {
        $breakdown = 'line';
    }

    $shiftName = $shift['name'];
    $shiftCode = $shift['code'] ?: preg_replace('/\s+/', '', $shiftName);
    $lineTag = $lineId !== '' ? preg_replace('/[^A-Za-z0-9_-]/', '', $lineId) : ($reportKind === 'custom' ? 'CUSTOM' : 'ALL');
    $fileBase = sprintf('%s_%s_%s_%s', $lineTag, preg_replace('/[^A-Za-z0-9_-]/', '', $shiftCode), str_replace('-', '', $businessDate), date('His'));
    $fileName = $fileBase . '.html';
    $exportDir = ppr_export_dir();
    $filePath = $exportDir . DIRECTORY_SEPARATOR . $fileName;

    $meta = ppr_get_meta($pdo);
    $publicUrl = ppr_public_base_url($meta) . '/ppr-exports/' . rawurlencode($fileName);

    $loggedProjects = [];
    foreach ($projectGroups as $g) {
        $loggedProjects[] = [
            'id' => (string)($g['id'] ?? ''),
            'name' => (string)($g['name'] ?? '—'),
            'blocks' => (int)($g['logCount'] ?? 0),
            'shown' => true,
        ];
    }
    usort($loggedProjects, static function ($a, $b) {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });

    $html = ppr_render_report_html([
        'businessDate' => $businessDate,
        'shiftName' => $shiftName,
        'shiftCode' => $shiftCode,
        'generatedAt' => date('c'),
        'generatedBy' => $actor['displayName'] ?: $actor['username'],
        'lineFilter' => $lineId,
        'byLine' => array_values($byLine),
        'logs' => $logs,
        'prodMap' => $prodMap,
        'totalQty' => $totalQty,
        'totalScrap' => $totalScrap,
        'totalNet' => $totalNet,
        'totalGross' => $totalGross,
        'totalBreak' => $totalBreak,
        'overallUph' => $overallUph,
        'avgCycle' => $avgCycle,
        'anomalies' => $anomalies,
        'publicUrl' => $publicUrl,
        'reportKind' => $reportKind,
        'loggedProjects' => $loggedProjects,
        'scrapMap' => $scrapMap,
        'totalExpected' => $totalExpected,
        'hitLines' => $hitLines,
        'missLines' => $missLines,
        'allScrap' => $allScrap,
        'totalCo' => $totalCo,
        'totalDt' => $totalDt,
        'totalBf' => $totalBf,
        'oee' => $overallOee,
        'oeeAvailability' => $overallA,
        'oeePerformance' => $overallP,
        'oeeQuality' => $overallQ,
        'breakdown' => $breakdown,
        'projectGroups' => $projectGroups,
    ]);
    if (file_put_contents($filePath, $html) === false) {
        return ppr_reports_fail('Failed to write export file', 500);
    }


    ppr_audit_log($pdo, [
        'action' => 'report.generate',
        'entityType' => 'report',
        'entityId' => $fileName,
        'entityLabel' => $fileName,
        'summary' => "{$actor['username']} generated shift report {$businessDate} / {$shiftName} qty={$totalQty} file={$fileName}",
        'userId' => $actor['id'],
        'username' => $actor['username'],
        'displayName' => $actor['displayName'],
        'meta' => [
            'url' => $publicUrl,
            'totals' => ['qty' => $totalQty, 'uph' => $overallUph, 'cycle' => $avgCycle],
        ],
    ]);

    $retro = ['filled' => 0, 'skipped' => 0];
    if ($reportKind === 'handover') {
        try {
            $retro = ppr_schedule_retrofill_shift($pdo, $businessDate, $shiftId, $actor, false);
        } catch (Throwable $e) {
            error_log('[PPR retrofill] ' . $e->getMessage());
        }
    }

    return ppr_reports_ok([
        'fileName' => $fileName,
        'filePath' => $filePath,
        'url' => $publicUrl,
        'businessDate' => $businessDate,
        'shiftName' => $shiftName,
        'summary' => [
            'totalQuantity' => $totalQty,
            'totalNetSeconds' => $totalNet,
            'totalGrossSeconds' => $totalGross,
            'totalBreakSeconds' => $totalBreak,
            'overallUph' => $overallUph,
            'avgCycleSeconds' => $avgCycle,
            'lineCount' => count($byLine),
            'blockCount' => count($logs),
            'anomalies' => $anomalies,
            'totalExpected' => $totalExpected,
            'hitLines' => $hitLines,
            'missLines' => $missLines,
        ],
        'byLine' => array_values($byLine),
        'retrofill' => $retro,
    ]);
}

/* ================================================================== the report document (unchanged markup) */

function ppr_report_hit_badge(string $hit): string
{
    if ($hit === 'hit') return '<span class="badge badge-hit">Hit expected</span>';
    if ($hit === 'miss') return '<span class="badge badge-miss">Short of expected</span>';
    return '<span class="badge badge-closed">No expected</span>';
}

function ppr_fmt_hours(?int $sec): string {
    if ($sec === null) return '—';
    return number_format($sec / 3600.0, 3) . ' h';
}

function ppr_report_candy(string $kind, string $text, ?string $label = null): string
{
    if ($text === '' || $text === '—') return '—';
    $kind = preg_replace('/[^a-z]/', '', strtolower($kind)) ?: 'net';
    $labels = [
        'good' => 'Good',
        'scrap' => 'Scrap',
        'uph' => 'UPH',
        'cycle' => 'Cycle s/u',
        'co' => 'CHO',
        'dt' => 'DT',
        'net' => 'Net',
        'plan' => 'Plan',
        'bf' => 'Backfill',
        'rng' => 'Range',
        'oee' => 'OEE',
        'qual' => 'Quality',
        'hit' => 'Hit expected',
        'miss' => 'Short',
        'exp' => 'Expected',
    ];
    $lab = ($label !== null && $label !== '') ? $label : ($labels[$kind] ?? strtoupper($kind));
    return '<span class="candy-wrap"><span class="candy candy-' . $kind . '">' . $text
        . '</span><span class="candy-lab">' . $lab . '</span></span>';
}

function ppr_report_scrap_type(array $e): string
{
    $code = trim((string)($e['code'] ?? ''));
    $name = trim((string)($e['name'] ?? ''));
    if ($code !== '' && $name !== '') return $code . ' · ' . $name;
    if ($code !== '') return $code;
    if ($name !== '') return $name;
    return 'Uncategorised';
}

/** Chronological events inside one hour (run / CHO / DT), stacked so nothing clips. */
function ppr_report_hour_flow(array $segs, array $prodMap, callable $esc, callable $fmt, array $scrapMap = []): string
{
    $items = '';
    $ordN = 0;
    foreach ($segs as $seg) {
        if (!is_array($seg)) continue;
        $stype = $seg['type'] ?? 'run';
        $ordN++;
        $ord = '<span class="hf-ord">' . $ordN . '</span>';
        if ($stype === 'changeover') {
            $mins = ((int)($seg['durationSec'] ?? 0)) / 60.0;
            $items .= '<li class="hf-item hf-co">' . $ord
                . '<div class="hf-main"><strong>Changeover</strong><span class="muted">in this hour</span></div>'
                . '<div class="candies flat">' . ppr_report_candy('co', number_format($mins, 1) . ' m') . '</div></li>';
            continue;
        }
        if ($stype === 'downtime') {
            $mins = ((int)($seg['durationSec'] ?? 0)) / 60.0;
            $dn = trim((string)($seg['name'] ?? $seg['code'] ?? 'Downtime'));
            $note = trim((string)($seg['note'] ?? ''));
            $items .= '<li class="hf-item hf-dt">' . $ord
                . '<div class="hf-main"><strong>' . $esc($dn) . '</strong>'
                . ($note !== '' ? '<span class="muted">' . $esc($note) . '</span>' : '<span class="muted">Downtime</span>')
                . '</div><div class="candies flat">' . ppr_report_candy('dt', number_format($mins, 1) . ' m', $esc($dn)) . '</div></li>';
            continue;
        }
        $plab = ppr_product_line_label($prodMap, (string)($seg['productId'] ?? ''), null, null);
        $sq = $seg['quantity'] ?? null;
        $bits = '';
        if ($sq !== null && $sq !== '') $bits .= ppr_report_candy('good', $esc($fmt($sq, 0)));
        $items .= '<li class="hf-item hf-run">' . $ord
            . '<div class="hf-main"><strong>' . $esc($plab) . '</strong><span class="muted">Product / PN</span></div>'
            . '<div class="candies flat">' . ($bits !== '' ? $bits : '<span class="muted">—</span>') . '</div></li>';
        foreach (ppr_report_expand_unit_scrap(ppr_scrap_items_from_seg($seg, '', true)) as $it) {
            $ordN++;
            $ord = '<span class="hf-ord">' . $ordN . '</span>';
            $cid = trim((string)($it['codeId'] ?? ''));
            $cm = $cid !== '' && isset($scrapMap[$cid]) ? $scrapMap[$cid] : null;
            $who = trim(($cm['code'] ?? '') . (($cm['name'] ?? '') !== '' ? ' · ' . $cm['name'] : ''));
            $sNote = trim((string)($it['note'] ?? ''));
            $at = trim((string)($it['at'] ?? ''));
            $when = $at !== '' && strtotime($at) ? date('H:i', strtotime($at)) : '';
            $typeLab = $who !== '' ? $who : 'Uncategorised';
            $items .= '<li class="hf-item hf-scrap">' . $ord
                . '<div class="hf-main"><strong>' . $esc($typeLab) . '</strong><span class="muted">Hour found '
                . $esc($when !== '' ? $when : 'this hour') . ' [logged]'
                . ($sNote !== '' ? ' · ' . $esc($sNote) : '')
                . '</span></div>'
                . '<div class="candies flat">' . ppr_report_candy('scrap', $esc(($cm['code'] ?? '') !== '' ? $cm['code'] : '—'), $esc(($cm['name'] ?? '') !== '' ? $cm['name'] : 'Type')) . '</div></li>';
        }
    }
    if ($items === '') {
        $items = '<li class="hf-item"><span class="hf-ord">–</span><div class="hf-main"><span class="muted">No entries this hour</span></div></li>';
    }
    return '<ol class="hour-flow">' . $items . '</ol>';
}


function ppr_report_proj_fold(array $G, string $inner, callable $esc, callable $fmt): string
{
    if (trim($inner) === '') return '';
    $pid = (string)($G['id'] ?? '');
    $name = (string)($G['name'] ?? 'Project');
    $search = strtolower($name);
    $strip = ppr_report_candy('good', $esc($fmt($G['quantity'] ?? 0, 0)))
        . (((float)($G['scrapQuantity'] ?? 0) > 0) ? ppr_report_candy('scrap', $esc($fmt($G['scrapQuantity'], 0)), 'Scrap finds') : '')
        . (((int)($G['changeoverSeconds'] ?? 0) > 0) ? ppr_report_candy('co', $esc(number_format(($G['changeoverSeconds'] ?? 0) / 60.0, 1) . ' m')) : '')
        . (((int)($G['downtimeSeconds'] ?? 0) > 0) ? ppr_report_candy('dt', $esc(number_format(($G['downtimeSeconds'] ?? 0) / 60.0, 1) . ' m')) : '')
        . (($G['oee'] ?? null) !== null ? ppr_report_candy('oee', $esc(number_format((float)$G['oee'] * 100, 0) . '%')) : '');
    return '<details class="proj-acc" open data-project="' . $esc($pid) . '" data-search="' . $esc($search)
        . '" data-scrap="' . (((float)($G['scrapQuantity'] ?? 0) > 0) ? '1' : '0') . '">'
        . '<summary><span class="proj-chip">' . $esc($name) . '</span>'
        . '<strong>' . $esc($name) . '</strong>'
        . '<span class="muted">' . $esc((string)(int)($G['logCount'] ?? 0)) . ' block(s)</span>'
        . '<span class="candies">' . $strip . '</span></summary>'
        . '<div class="proj-acc-body">' . $inner . '</div></details>';
}

function ppr_report_bar(float $plan, float $good, float $scrap): string
{
    $denom = max($plan, $good + $scrap, 1);
    $gw = min(100, ($good / $denom) * 100);
    $sw = min(100 - $gw, ($scrap / $denom) * 100);
    $ew = max(0, 100 - $gw - $sw);
    return '<div class="ov-bar" title="plan ' . $plan . ' · good ' . $good . ' · scrap ' . $scrap . '">'
        . '<span class="good" style="width:' . $gw . '%"></span>'
        . '<span class="scrap" style="width:' . $sw . '%"></span>'
        . '<span class="empty" style="width:' . $ew . '%"></span>'
        . '</div>';
}

function ppr_render_report_html(array $d): string {
    $esc = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $fmt = function ($n, $dec = 2) {
        if ($n === null || $n === '') return '—';
        return number_format((float)$n, $dec);
    };
    $lineCardItems = [];
    $lineTableItems = [];
    foreach ($d['byLine'] as $L) {
        $bfN = (int)($L['backfilledHours'] ?? 0);
        $bfLabs = $L['backfilledLabels'] ?? [];
        $good = (float)($L['quantity'] ?? 0);
        $scrap = (float)($L['scrapQuantity'] ?? 0);
        $plan = (float)($L['planQuantity'] ?? 0);
        $ontime = $bfN > 0
            ? ('<span class="bf-note"><span class="bf-dot"></span>backfilled ' . $bfN . 'h'
                . ($bfLabs ? ' · ' . $esc(implode(', ', $bfLabs)) : '') . '</span>')
            : '<span class="badge badge-closed">On time</span>';
        $lidAttr = $esc($L['lineId'] ?? '');
        $projNames = array_values($L['projectIds'] ?? []);
        $pnLabels = array_values($L['products'] ?? []);
        $searchBlob = $esc(strtolower(($L['lineCode'] ?? '') . ' ' . ($L['lineName'] ?? '') . ' ' . implode(' ', $projNames) . ' ' . implode(' ', $pnLabels)));
        $bfAttr = $bfN > 0 ? '1' : '0';
        $projAttr = $esc(implode(' ', array_keys($L['projectIds'] ?? [])));
        $coMin = ((int)($L['changeoverSeconds'] ?? 0)) / 60.0;
        $dtMin = ((int)($L['downtimeSeconds'] ?? 0)) / 60.0;
        $jumpId = 'ln-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($L['lineId'] ?? ''));
        $expected = (float)($L['expected'] ?? $plan);
        $planHit = (string)($L['planHit'] ?? 'noplan');
        $hitCandy = $planHit === 'hit'
            ? ppr_report_candy('hit', 'Yes')
            : ($planHit === 'miss' ? ppr_report_candy('miss', 'No') : '');
        $drop = '<div class="ov-line-drop">';
        $drop .= '<p class="ov-hit"><strong>Expected</strong> ' . $esc($fmt($expected, 0))
            . ' · <strong>Good</strong> ' . $esc($fmt($good, 0)) . ' · ' . ppr_report_hit_badge($planHit) . '</p>';
        $coEv = $L['coEvents'] ?? [];
        if ($coEv) {
            $drop .= '<p class="drop-h">Changeover</p><ul class="drop-list">';
            foreach ($coEv as $e) {
                $drop .= '<li>' . $esc($e['hour'] ?? '') . ' · ' . $esc(number_format((float)($e['min'] ?? 0), 1)) . ' min</li>';
            }
            $drop .= '</ul>';
        } else {
            $drop .= '<p class="muted">No changeover this shift.</p>';
        }
        $scEv = $L['scrapEvents'] ?? [];
        if ($scEv) {
            $drop .= '<p class="drop-h">Scrap finds · ' . count($scEv) . ' (one row each)</p><ul class="drop-list">';
            foreach ($scEv as $e) {
                $who = ppr_report_scrap_type($e);
                $when = trim((string)($e['at'] ?? ''));
                $hour = trim((string)($e['hour'] ?? ''));
                $pn = trim((string)($e['productLabel'] ?? ''));
                $drop .= '<li><strong>' . $esc($when !== '' ? $when : '—') . '</strong> [logged]'
                    . ($hour !== '' ? ' · hour ' . $esc($hour) : '')
                    . ($pn !== '' ? ' · PN ' . $esc($pn) : '')
                    . ' · ' . $esc($who)
                    . (!empty($e['note']) ? ' — ' . $esc($e['note']) : '')
                    . '</li>';
            }
            $drop .= '</ul>';
        } else {
            $drop .= '<p class="muted">No scrap this shift.</p>';
        }
        $dtEv = $L['dtEvents'] ?? [];
        if ($dtEv) {
            $drop .= '<p class="drop-h">Downtime</p><ul class="drop-list">';
            foreach ($dtEv as $e) {
                $drop .= '<li>' . $esc($e['hour'] ?? '') . ' · ' . $esc($e['name'] ?? 'DT')
                    . ' · ' . $esc(number_format((float)($e['min'] ?? 0), 1)) . ' min'
                    . (!empty($e['note']) ? ' — ' . $esc($e['note']) : '')
                    . '</li>';
            }
            $drop .= '</ul>';
        }
        $drop .= '<p><a class="jump-line" href="#' . $esc($jumpId) . '">Hour table</a></p></div>';
        $metaLine = '';
        if ($projNames) {
            $metaLine .= '<div class="ov-meta"><span class="ov-k">Project</span> ' . $esc(implode(' · ', $projNames)) . '</div>';
        }
        if ($pnLabels) {
            $metaLine .= '<div class="ov-meta"><span class="ov-k">PN</span> ' . $esc(implode(' · ', $pnLabels)) . '</div>';
        }
        $lineCardItems[] = ['projects' => array_keys($L['projectIds'] ?? []), 'html' => '<details class="ov-line-acc ov-line-row" data-row data-line="' . $lidAttr . '" data-project="' . $projAttr
            . '" data-search="' . $searchBlob . '" data-bf="' . $bfAttr . '" data-hit="' . $esc($planHit)
            . '" data-scrap="' . ($scrap > 0 ? '1' : '0') . '">'
            . '<summary><div class="ov-line-head"><div class="ov-line-id"><strong>' . $esc($L['lineCode'] ?: '') . ' · ' . $esc($L['lineName']) . '</strong>'
            . $metaLine . '</div>'
            . '<div>' . ppr_report_hit_badge($planHit) . ' ' . $ontime . '</div></div>'
            . ppr_report_bar(max($plan, $expected), $good, $scrap)
            . '<div class="candies">'
            . ppr_report_candy('good', $esc($fmt($good, 0)))
            . ($expected > 0 ? ppr_report_candy('exp', $esc($fmt($expected, 0))) : '')
            . $hitCandy
            . ($scrap > 0 ? ppr_report_candy('scrap', $esc($fmt($scrap, 0)), 'Scrap finds') : '')
            . ($plan > 0 ? ppr_report_candy('plan', $esc($fmt($plan, 0))) : '')
            . ($L['uph'] !== null ? ppr_report_candy('uph', $esc($fmt($L['uph']))) : '')
            . ($L['avgCycleSeconds'] !== null ? ppr_report_candy('cycle', $esc($fmt($L['avgCycleSeconds']))) : '')
            . ($coMin > 0 ? ppr_report_candy('co', $esc(number_format($coMin, 1)) . ' m') : '')
            . ($dtMin > 0 ? ppr_report_candy('dt', $esc(number_format($dtMin, 1)) . ' m') : '')
            . ppr_report_candy('net', $esc(ppr_fmt_hours((int)$L['netSeconds'])))
            . '</div></summary>' . $drop . '</details>'];
        $lineTableItems[] = ['projects' => array_keys($L['projectIds'] ?? []), 'html' => '<tr class="js-jump-line" data-jump="' . $esc($jumpId) . '" data-row data-line="' . $lidAttr . '" data-project="' . $projAttr . '" data-search="' . $searchBlob . '" data-bf="' . $bfAttr . '" data-hit="' . $esc($planHit) . '">'
            . '<td><a class="jump-line" href="#' . $esc($jumpId) . '">' . $esc($L['lineCode'] ?: '') . '</a></td><td>' . $esc($L['lineName'])
            . ($projNames ? '<div class="muted">Project: ' . $esc(implode(' · ', $projNames)) . '</div>' : '')
            . ($pnLabels ? '<div class="muted">PN: ' . $esc(implode(' · ', $pnLabels)) . '</div>' : '')
            . '</td>'
            . '<td class="mtd">' . ppr_report_candy('good', $esc($fmt($good, 0))) . '</td>'
            . '<td class="mtd">' . ($expected > 0 ? ppr_report_candy('exp', $esc($fmt($expected, 0))) : '—') . '</td>'
            . '<td class="mtd">' . ($planHit === 'hit' ? ppr_report_candy('hit', 'Yes') : ($planHit === 'miss' ? ppr_report_candy('miss', 'No') : '—')) . '</td>'
            . '<td class="mtd">' . ($scrap > 0 ? ppr_report_candy('scrap', $esc($fmt($scrap, 0)), 'Scrap finds') : '—') . '</td>'
            . '<td class="mtd">' . ppr_report_candy('net', $esc(ppr_fmt_hours((int)$L['netSeconds']))) . '</td>'
            . '<td class="mtd">' . ($L['uph'] !== null ? ppr_report_candy('uph', $esc($fmt($L['uph']))) : '—') . '</td>'
            . '<td class="mtd">' . ($L['avgCycleSeconds'] !== null ? ppr_report_candy('cycle', $esc($fmt($L['avgCycleSeconds']))) : '—') . '</td>'
            . '<td class="num">' . (int)$L['blocks'] . '</td>'
            . '<td>' . $ontime . '</td></tr>'];
    }
    $prodMap = $d['prodMap'] ?? [];
    $detailItems = [];
    $hourItems = [];
    $lineJumpSet = [];
    foreach ($d['logs'] as $r) {
        $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
        $hours = ppr_jdec($r['hours_json'] ?? null, []);
        if (!is_array($hours)) $hours = [];
        $hoursQty = ppr_hours_total_qty($hours);
        $qty = $hoursQty > 0 ? $hoursQty : ppr_total_quantity((float)($r['quantity'] ?? 0), $items);
        $net = (int)($r['net_seconds'] ?? 0);
        $blockCycle = null;
        if (isset($r['_paceRunning'])) {
            /* OP-62: set aside while it ran - the pace of its counted hours, cut where it was set aside; none counted,
               no pace (never every hour's parts over a stored run time) */
            $net = (int)$r['_paceRunning']['net_seconds'];
            $blockCycle = $r['_paceRunning']['cycle_seconds'] !== null ? (float)$r['_paceRunning']['cycle_seconds'] : null;
            $uph = $r['_paceRunning']['uph'] !== null ? (float)$r['_paceRunning']['uph'] : null;
        } else {
            if (isset($r['cycle_seconds']) && (float)$r['cycle_seconds'] > 0) {
                $blockCycle = (float)$r['cycle_seconds'];
            } elseif ($qty > 0 && $net > 0) {
                $blockCycle = $net / $qty;
            }
            $uph = $r['uph'] !== null ? (float)$r['uph'] : (($qty > 0 && $net > 0) ? $qty / ($net / 3600.0) : null);
        }
        $minU = isset($r['target_uph_min']) ? (float)$r['target_uph_min'] : null;
        $maxU = isset($r['target_uph_max']) ? (float)$r['target_uph_max'] : null;
        $legacyT = isset($r['target_uph']) ? (float)$r['target_uph'] : null;
        $rng = ppr_range_from_fields($minU, $maxU, $legacyT);
        $minU = $rng['min'];
        $maxU = $rng['max'];
        $rangeLabel = null;
        if ($minU !== null || $maxU !== null) {
            $rangeLabel = ($minU !== null ? number_format($minU, 1) : '—')
                . ' – '
                . ($maxU !== null ? number_format($maxU, 1) : '—');
        }

        // Products from hours changeovers + primary
        $prodParts = [];
        $pnPlain = [];
        $seen = [];
        foreach ($hours as $h) {
            if (!is_array($h) || empty($h['productId'])) continue;
            $pid = $h['productId'];
            if (isset($seen[$pid])) continue;
            $seen[$pid] = true;
            $lab = ppr_product_line_label($prodMap, $pid, null, null);
            $chg = !empty($h['productChanged']) ? ' ★' : '';
            $prodParts[] = $esc($lab) . $chg;
            $pnPlain[] = $lab;
        }
        if (!$prodParts) {
            $prodLines = ppr_log_product_lines($r, $prodMap);
            foreach ($prodLines as $pl) {
                $prodParts[] = $esc($pl['label']);
                $pnPlain[] = (string)($pl['label'] ?? '');
            }
        }
        $prodHtml = $prodParts ? implode('<br>', $prodParts) : $esc($r['product_name'] ?? '—');
        if (!$pnPlain && ($r['product_name'] ?? '') !== '') $pnPlain[] = (string)$r['product_name'];
        $chgCount = ppr_hours_changeover_count($hours);
        $scrapBlk = (float)($r['scrap_quantity'] ?? 0);
        $bandBlk = strtolower((string)($r['band'] ?? ''));
        if ($bandBlk === '') {
            $bandBlk = ppr_band_status($uph, $minU, $maxU);
        }
        $wbSearch = strtolower(($r['line_code'] ?? '') . ' ' . ($r['line_name'] ?? '') . ' ' . ($r['project_name'] ?? '') . ' ' . strip_tags($prodHtml));
        $wbBf = ppr_hours_backfill_summary($hours);
        $projIdAttr = $esc((string)($r['project_id'] ?? ''));
        $lidRaw = (string)($r['line_id'] ?? '');
        $lineAnchor = 'ln-' . preg_replace('/[^A-Za-z0-9_-]/', '', $lidRaw);
        $elId = empty($lineJumpSet[$lidRaw]) ? $lineAnchor : ('wb-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($r['id'] ?? '')));
        $lineJumpSet[$lidRaw] = true;
        $coSec = (int)($r['changeover_seconds'] ?? 0);
        if ($coSec <= 0) $coSec = ppr_hours_changeover_seconds($hours);
        $dtSec = (int)($r['downtime_seconds'] ?? 0);
        if ($dtSec <= 0) $dtSec = ppr_hours_downtime_seconds($hours);
        $coMinBlk = $coSec / 60.0;
        $dtMinBlk = $dtSec / 60.0;
        $planBlk = isset($r['plan_quantity']) && $r['plan_quantity'] !== ''
            ? (float)$r['plan_quantity'] : null;
        $midIdealBlk = null;
        if ($minU !== null && $maxU !== null) $midIdealBlk = ($minU + $maxU) / 2.0;
        elseif ($minU !== null) $midIdealBlk = $minU;
        elseif ($maxU !== null) $midIdealBlk = $maxU;
        $qoBlk = ppr_block_quality_and_oee($hours, $midIdealBlk);
        if (isset($r['_oeeRunning'])) $qoBlk = array_merge($qoBlk, $r['_oeeRunning']);   /* OP-49: set aside while it ran */
        $oeeBlk = $qoBlk['oee'] ?? null;
        $qualBlk = $qoBlk['oeeQuality'] ?? null;
        $planHitBlk = 'noplan';
        if ($planBlk !== null && $planBlk > 0) $planHitBlk = ($qty + 0.0001 >= $planBlk) ? 'hit' : 'miss';
        $headCandies = ppr_report_candy('good', $esc($fmt($qty, 0)))
            . ($planBlk !== null && $planBlk > 0 ? ppr_report_candy('exp', $esc($fmt($planBlk, 0))) : '')
            . ($planHitBlk === 'hit' ? ppr_report_candy('hit', 'Yes') : ($planHitBlk === 'miss' ? ppr_report_candy('miss', 'No') : ''))
            . ($scrapBlk > 0 ? ppr_report_candy('scrap', $esc($fmt($scrapBlk, 0)), 'Scrap finds') : '')
            . ($uph !== null ? ppr_report_candy('uph', $esc($fmt($uph)), 'Online UPH') : '')
            . ($rangeLabel !== null ? ppr_report_candy('rng', $esc($rangeLabel), 'Range') : '')
            . ($blockCycle !== null ? ppr_report_candy('cycle', $esc($fmt($blockCycle))) : '')
            . ppr_report_candy('net', $esc(ppr_fmt_hours($net)))
            . ($planBlk !== null && $planBlk > 0 ? ppr_report_candy('plan', $esc($fmt($planBlk, 0))) : '')
            . ($oeeBlk !== null ? ppr_report_candy('oee', $esc(number_format($oeeBlk * 100, 0) . '%')) : '')
            . ($qualBlk !== null ? ppr_report_candy('qual', $esc(number_format($qualBlk * 100, 0) . '%')) : '')
            . ($coMinBlk > 0 ? ppr_report_candy('co', $esc(number_format($coMinBlk, 1)) . ' m') : ($chgCount ? ppr_report_candy('co', (string)(int)$chgCount) : ''))
            . ($dtMinBlk > 0 ? ppr_report_candy('dt', $esc(number_format($dtMinBlk, 1)) . ' m') : '')
            . (($wbBf['count'] ?? 0) > 0 ? ppr_report_candy('bf', (int)$wbBf['count'] . ' h') : '');
        $detailItems[] = ['project' => (string)($r['project_id'] ?? ''), 'html' => '<tr class="js-jump-line" data-jump="' . $esc($lineAnchor) . '" data-row data-line="' . $esc($r['line_id'] ?? '') . '" data-project="' . $projIdAttr . '" data-search="' . $esc($wbSearch) . '" data-bf="' . (($wbBf['count'] ?? 0) > 0 ? '1' : '0') . '" data-band="' . $esc($bandBlk ?: '') . '" data-hit="' . $esc($planHitBlk) . '" data-scrap="' . ($scrapBlk > 0 ? '1' : '0') . '">'
            . '<td><a class="jump-line" href="#' . $esc($lineAnchor) . '"><span class="proj-chip">' . $esc($r['project_name'] ?? '—') . '</span> '
            . $esc($r['line_code'] ?? '') . '</a><div class="muted">' . $esc($r['line_name'] ?? '') . '</div></td>'
            . '<td class="prod-cell">' . $prodHtml
            . ($chgCount ? '<div class="muted">★ ' . (int)$chgCount . ' changeover(s)</div>' : '') . '</td>'
            . '<td>' . $esc($r['start_at']) . '</td><td>' . $esc($r['end_at']) . '</td>'
            . '<td class="mtd">' . ppr_report_candy('good', $esc($fmt($qty, 0))) . '</td>'
            . '<td class="mtd">' . ($planBlk !== null && $planBlk > 0 ? ppr_report_candy('exp', $esc($fmt($planBlk, 0))) : '—') . '</td>'
            . '<td class="mtd">' . ($planHitBlk === 'hit' ? ppr_report_candy('hit', 'Yes') : ($planHitBlk === 'miss' ? ppr_report_candy('miss', 'No') : '—')) . '</td>'
            . '<td class="mtd">' . ($scrapBlk > 0 ? ppr_report_candy('scrap', $esc($fmt($scrapBlk, 0)), 'Scrap finds') : '—') . '</td>'
            . '<td class="mtd">' . ppr_report_candy('net', $esc(ppr_fmt_hours($net))) . '</td>'
            . '<td class="mtd">' . ($uph !== null ? ppr_report_candy('uph', $esc($fmt($uph))) : '—') . '</td>'
            . '<td class="num">' . ($rangeLabel !== null ? $esc($rangeLabel) : '—') . '</td>'
            . '<td class="mtd">' . ($blockCycle !== null ? ppr_report_candy('cycle', $esc($fmt($blockCycle))) : '—') . '</td>'
            . '<td>' . $esc($r['remarks'] ?? '') . '</td>'
            . '<td>' . $esc($r['signed_by_name'] ?? '') . '</td></tr>'];

        $hourHead = '<summary>'
            . '<span class="wb-head-id">' . $esc($r['line_code'] ?? '') . ' · ' . $esc($r['line_name'] ?? '')
            . ' <span class="band-pill ' . $esc($bandBlk ?: 'none') . '">' . $esc($bandBlk ?: 'no target') . '</span></span>'
            . '<div class="ov-meta"><span class="ov-k">Project</span> ' . $esc(($r['project_name'] ?? '') !== '' ? $r['project_name'] : '—') . '</div>'
            . '<div class="ov-meta"><span class="ov-k">PN</span> ' . $esc($pnPlain ? implode(' · ', $pnPlain) : '—') . '</div>'
            . '<span class="candies">' . $headCandies . '</span>'
            . '</summary>';
        $hourHtml = '';
        if ($hours) {
            $hourHtml .= '<details class="acc card hour-card" id="' . $esc($elId) . '" data-row data-line="' . $esc($r['line_id'] ?? '') . '" data-project="' . $projIdAttr . '" data-search="' . $esc($wbSearch) . '" data-bf="' . (($wbBf['count'] ?? 0) > 0 ? '1' : '0') . '" data-band="' . $esc($bandBlk ?: '') . '" data-hit="' . $esc($planHitBlk) . '" data-scrap="' . ($scrapBlk > 0 ? '1' : '0') . '">'
                . $hourHead
                . '<p class="lead">Each hour lists events in the order they were logged (product, CHO, DT). Candies in the hour are flattened so two PNs never clip. Hour totals stay on the right. Online avg UPH '
                . ($uph !== null ? $esc($fmt($uph)) : '—')
                . ($rangeLabel !== null ? ' · range ' . $esc($rangeLabel) : '')
                . '</p><div class="table-wrap"><table class="data hour-matrix"><thead><tr>'
                . '<th class="hour-when-col">Hour</th><th>In this hour · chronological</th><th class="hour-tot-col">Hour totals</th></tr></thead><tbody>';
            foreach ($hours as $hi => $h) {
                if (!is_array($h)) continue;
                $hs = $h['hourStart'] ?? '';
                $labelH = $hs ? date('H:i', strtotime($hs)) : '—';
                $he = $h['hourEnd'] ?? '';
                if ($he) $labelH .= '–' . date('H:i', strtotime($he));
                $segs = (isset($h['segments']) && is_array($h['segments']) && $h['segments'])
                    ? $h['segments']
                    : ppr_hour_segments_from_raw($h, (string)($h['productId'] ?? ''));
                $flow = ppr_report_hour_flow($segs, $prodMap, $esc, $fmt, $d['scrapMap'] ?? []);
                $hq = $h['quantity'];
                $huph = $h['uph'] ?? null;
                $hcyc = $h['cycleSeconds'] ?? null;
                $hCo = (int)($h['changeoverSeconds'] ?? 0);
                $hMin = $h['targetUphMin'] ?? null;
                $hMax = $h['targetUphMax'] ?? null;
                $hRange = ($hMin !== null || $hMax !== null)
                    ? (($hMin !== null ? number_format((float)$hMin, 1) : '—') . '–' . ($hMax !== null ? number_format((float)$hMax, 1) : '—'))
                    : '—';
                $hBand = strtolower((string)($h['band'] ?? 'none'));
                if (!in_array($hBand, ['behind', 'on', 'above', 'none'], true)) $hBand = 'none';
                $hScrap = $h['scrapQuantity'] ?? null;
                $tots = '';
                if ($hq !== null && $hq !== '') $tots .= ppr_report_candy('good', $esc($fmt($hq, 0)));
                if ($hScrap !== null && (float)$hScrap > 0) $tots .= ppr_report_candy('scrap', $esc($fmt($hScrap, 0)), 'Scrap finds');
                $tots .= ppr_report_candy('net', $esc(ppr_fmt_hours((int)($h['netSeconds'] ?? 0))));
                if ($hCo > 0) $tots .= ppr_report_candy('co', $esc(number_format($hCo / 60.0, 1) . ' m'));
                if ($huph !== null) $tots .= ppr_report_candy('uph', $esc($fmt($huph)));
                if ($hcyc !== null) $tots .= ppr_report_candy('cycle', $esc($fmt($hcyc)));
                $hourNote = trim((string)($h['note'] ?? $h['hourNote'] ?? ''));
                $hourFlag = strtolower(trim((string)($h['flag'] ?? 'none')));
                if (!in_array($hourFlag, ['info', 'warn', 'critical'], true)) $hourFlag = 'none';
                $hnId = 'hn-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($r['id'] ?? 'log')) . '-' . (int)$hi;
                $noteBody = $hourNote !== ''
                    ? $esc($hourNote)
                    : 'No note this hour.';
                $hDt = (int)($h['downtimeSeconds'] ?? 0);
                if ($hDt > 0) $tots .= ppr_report_candy('dt', $esc(number_format($hDt / 60.0, 1) . ' m'));
                $hourHtml .= '<tr class="hour-slot' . (!empty($h['backfilled']) ? ' is-bf' : '') . '"'
                    . ' data-hn="' . $esc($hnId) . '"'
                    . ' data-label="' . $esc($labelH) . '"'
                    . ' data-note="' . $esc($hourNote) . '"'
                    . ' data-flag="' . $esc($hourFlag) . '">'
                    . '<td class="hour-when"><a class="hour-jump" href="#' . $esc($hnId) . '"><strong>' . $esc($labelH) . '</strong></a>'
                    . '<span class="band-pill ' . $esc($hBand) . '">' . $esc($hBand === 'none' ? '—' : $hBand) . '</span>'
                    . (!empty($h['productChanged']) ? '<span class="muted">★ PN change</span>' : '')
                    . (!empty($h['backfilled']) ? '<span class="bf-note"><span class="bf-dot"></span>backfilled</span>' : '')
                    . '<span class="muted">' . $esc($hRange) . '</span></td>'
                    . '<td class="hour-flow-cell">' . $flow . '</td>'
                    . '<td class="hour-tot"><div class="candies flat">' . $tots . '</div></td></tr>';
            }
            $hourHtml .= '</tbody></table></div>'
                . '<footer class="hour-section-foot" id="hsf-' . $esc(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($r['id'] ?? $elId))) . '">'
                . '<div class="hsf-metrics"><span class="muted">Tap an hour to pin its metrics here.</span></div>'
                . '<div class="hour-note-foot is-empty"><span class="hn-lab">Hour note</span><p>Tap an hour in this WorkBlock.</p></div>'
                . '</footer></details>';
        } else {
            $hourHtml .= '<details class="acc card hour-card" id="' . $esc($elId) . '" data-row data-line="' . $esc($r['line_id'] ?? '') . '" data-project="' . $projIdAttr . '" data-search="' . $esc($wbSearch) . '" data-bf="' . (($wbBf['count'] ?? 0) > 0 ? '1' : '0') . '" data-band="' . $esc($bandBlk ?: '') . '" data-hit="' . $esc($planHitBlk) . '" data-scrap="' . ($scrapBlk > 0 ? '1' : '0') . '">'
                . $hourHead
                . '<p class="muted">No hourly matrix on this WorkBlock.</p></details>';
        }
        $hourItems[] = ['project' => (string)($r['project_id'] ?? ''), 'html' => $hourHtml];
    }
    $joinHtml = static function (array $items, ?string $pid, bool $multi): string {
        $out = '';
        foreach ($items as $it) {
            if ($pid === null) {
                $out .= $it['html'] ?? '';
                continue;
            }
            if ($multi) {
                $ps = $it['projects'] ?? [];
                if ($pid === '') {
                    if (!$ps) $out .= $it['html'] ?? '';
                } elseif (in_array($pid, $ps, true)) {
                    $out .= $it['html'] ?? '';
                }
            } elseif ((string)($it['project'] ?? '') === $pid) {
                $out .= $it['html'] ?? '';
            }
        }
        return $out;
    };
    $lineThead = '<thead><tr><th>Code</th><th>Line · project · PN</th><th>Good</th><th>Expected</th><th>Hit</th><th>Scrap finds</th><th>Net</th><th>UPH</th><th>Cycle s/u</th><th>Blocks</th><th>On-time</th></tr></thead>';
    $wbThead = '<thead><tr><th>Line · project</th><th>Product(s) · PN</th><th>Start</th><th>End</th><th>Good</th><th>Expected</th><th>Hit</th><th>Scrap finds</th><th>Net</th><th>UPH</th><th>Min–Max</th><th>Cycle</th><th>Remarks</th><th>Signed</th></tr></thead>';
    $breakdown = (($d['reportKind'] ?? '') === 'custom') && (($d['breakdown'] ?? '') === 'project');
    if (!$breakdown) {
        $lineCards = $joinHtml($lineCardItems, null, false);
        $lineTable = $joinHtml($lineTableItems, null, false);
        $detail = $joinHtml($detailItems, null, false);
        $hourSections = $joinHtml($hourItems, null, false);
    } else {
        $lineCards = '';
        $lineTable = '';
        $detail = '';
        $hourSections = '';
        foreach ($d['projectGroups'] ?? [] as $G) {
            $pid = (string)($G['id'] ?? '');
            $cards = $joinHtml($lineCardItems, $pid, true);
            $rows = $joinHtml($lineTableItems, $pid, true);
            $dets = $joinHtml($detailItems, $pid, false);
            $hrs = $joinHtml($hourItems, $pid, false);
            $lineInner = $cards
                . ($rows !== '' ? '<div class="table-wrap"><table class="data">' . $lineThead . '<tbody>' . $rows . '</tbody></table></div>' : '');
            $lineCards .= ppr_report_proj_fold($G, $lineInner, $esc, $fmt);
            $wbInner = $dets !== ''
                ? '<div class="table-wrap"><table class="data">' . $wbThead . '<tbody>' . $dets . '</tbody></table></div>'
                : '';
            $detail .= ppr_report_proj_fold($G, $wbInner, $esc, $fmt);
            $hourSections .= ppr_report_proj_fold($G, $hrs, $esc, $fmt);
        }
    }
    $wbBody = $breakdown
        ? ($detail ?: '<p class="muted">No data</p>')
        : ('<div class="table-wrap"><table class="data">' . $wbThead
            . '<tbody>' . ($detail ?: '<tr><td colspan="14">No data</td></tr>') . '</tbody></table></div>');
    $lineExtraTable = $breakdown ? '' : ('<div class="table-wrap"><table class="data">' . $lineThead
        . '<tbody>' . ($lineTable ?: '<tr><td colspan="11">No closed blocks</td></tr>') . '</tbody></table></div>');
    $anom = $d['anomalies']
        ? '<ul class="anom">' . implode('', array_map(function ($a) use ($esc) { return '<li>' . $esc($a) . '</li>'; }, $d['anomalies'])) . '</ul>'
        : '<p class="muted">None</p>';
    $genLabel = $d['generatedAt'] ?? '';
    if ($genLabel && ($ts = strtotime($genLabel))) $genLabel = date('Y-m-d H:i', $ts);
    $kind = (($d['reportKind'] ?? '') === 'custom') ? 'custom' : 'handover';
    $kindLabel = $kind === 'custom'
        ? ('Custom report · selected WorkBlocks' . ($breakdown ? ' · by project' : ''))
        : 'Shift handover · all lines on this shift';
    $sec = $kind === 'custom' ? 1 : 0;
    $hPerf = ($sec + 1) . '. Shift performance';
    $hLine = ($sec + 2) . '. Line results';
    $hWb = ($sec + 3) . '. WorkBlocks';
    $hHour = ($sec + 4) . '. Hour detail';
    $hAnom = ($sec + 5) . '. Anomalies';
    $lineOpts = '<option value="">All lines</option>';
    foreach ($d['byLine'] as $Lo) {
        $lineOpts .= '<option value="' . $esc($Lo['lineId'] ?? '') . '">'
            . $esc(($Lo['lineCode'] ?? '') . ' · ' . ($Lo['lineName'] ?? '')) . '</option>';
    }
    $projCard = '';
    if ($kind === 'custom') {
        $chips = '<button type="button" class="p-chip is-in is-on" data-p="">All in this report</button>';
        $logged = $d['loggedProjects'] ?? [];
        if (!$logged) {
            $chips .= '<span class="muted">No projects in this selection.</span>';
        }
        foreach ($logged as $p) {
            $n = (int)($p['blocks'] ?? 0);
            $label = ($p['name'] ?? '—') . ($n ? (' · ' . $n) : '');
            $chips .= '<button type="button" class="p-chip is-in" data-p="' . $esc($p['id'] ?? '') . '">'
                . $esc($label) . '</button>';
        }
        $projCard = '<div class="card proj-filter">'
            . '<h2>1. Projects</h2>'
            . '<p class="lead">Only projects in this report. Tap a chip to filter. Unused projects are hidden.</p>'
            . '<div class="proj-chips">' . $chips . '</div>'
            . '<p class="muted" style="margin:10px 0 0">' . $esc((string)count($logged)) . ' project' . (count($logged) === 1 ? '' : 's') . '</p>'
            . '</div>';
    }

    return '<!DOCTYPE html><html lang="en" class="theme-light"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>PPR · ' . $esc($d['shiftName']) . ' · ' . $esc($d['businessDate']) . '</title>
<style>
*,*::before,*::after{box-sizing:border-box}
body{margin:0;font-family:Inter,"Segoe UI",system-ui,sans-serif;color:#0f172a;background:#f1f5f9;min-height:100vh}
.top{position:sticky;top:0;z-index:20;background:rgba(15,23,42,.94);backdrop-filter:blur(16px);color:#f8fafc;
  border-bottom:1px solid rgba(255,255,255,.08);box-shadow:0 8px 24px rgba(0,0,0,.25)}
.top-inner{max-width:1180px;margin:0 auto;padding:12px 16px;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between}
.top h1{margin:0;font-size:1.05rem;font-weight:800}
.top .sub{margin:2px 0 0;font-size:.68rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;opacity:.85}
.btn-theme{min-height:36px;padding:0 12px;border-radius:10px;border:1px solid rgba(255,255,255,.35);background:rgba(255,255,255,.12);color:#fff;font-weight:800;cursor:pointer}
main{max-width:1180px;margin:0 auto;padding:18px 16px 48px}
.card{background:#fff;border:1px solid #e2e8f0;border-radius:24px;padding:16px;margin-bottom:14px;box-shadow:0 10px 28px -18px rgba(15,23,42,.35)}
.card h2,.card h3,details.acc>summary{margin:0 0 6px;font-size:1.2rem;color:#0f766e;font-weight:800}
.card p.lead,.muted{margin:0 0 12px;color:#64748b;font-size:1rem}
details.acc>summary{cursor:pointer;list-style:none;display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:2px 0 8px}
details.acc>summary::-webkit-details-marker{display:none}
details.acc>summary:before{content:"▸ ";color:#0d9488}
details.acc[open]>summary:before{content:"▾ "}
details.acc.card>summary{margin-bottom:8px;justify-content:space-between;width:100%}
.kind{display:inline-flex;align-items:center;min-height:28px;padding:4px 12px;border-radius:999px;font-size:.72rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.kind-handover{background:#ccfbf1;color:#0f766e}
.kind-custom{background:#ffedd5;color:#c2410c}
.filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0 0}
.filters input,.filters select{min-height:40px;border-radius:12px;border:1px solid #cbd5e1;padding:0 12px;font-weight:700;background:#fff;color:#0f172a}
.f-chip{min-height:36px;padding:0 12px;border-radius:999px;border:2px solid #cbd5e1;background:#fff;font-weight:800;font-size:.75rem;cursor:pointer;text-transform:uppercase;letter-spacing:.04em;color:#475569}
.f-chip.is-on{border-color:#0d9488;background:#ccfbf1;color:#0f766e}
.kpi{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:12px 0 0}
.kpi>div{min-width:0;border-radius:16px;padding:14px 14px 12px;border:0;color:#fff;
  display:flex;flex-direction:column;gap:4px;min-height:88px;justify-content:center}
.kpi strong{display:block;font-size:1.85rem;color:#fff;font-weight:800;line-height:1.1}
.kpi span{font-size:.7rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:rgba(255,255,255,.88)}
.kpi .k-good{background:linear-gradient(135deg,#14b8a6,#0f766e)}
.kpi .k-uph{background:linear-gradient(135deg,#38bdf8,#0369a1)}
.kpi .k-cycle{background:linear-gradient(135deg,#c4b5fd,#7c3aed)}
.kpi .k-net{background:linear-gradient(135deg,#94a3b8,#475569)}
.kpi .k-lines{background:linear-gradient(135deg,#5eead4,#0d9488)}
.kpi .k-scrap{background:linear-gradient(135deg,#fb7185,#e11d48)}
.kpi .k-plan{background:linear-gradient(135deg,#5eead4,#0f766e)}
.kpi .k-hit{background:linear-gradient(135deg,#34d399,#047857)}
.kpi .k-oee{background:linear-gradient(135deg,#34d399,#065f46)}
.kpi .k-qual{background:linear-gradient(135deg,#a78bfa,#6d28d9)}
.kpi .k-co{background:linear-gradient(135deg,#fb923c,#c2410c)}
.kpi .k-dt{background:linear-gradient(135deg,#fbbf24,#b45309)}
.kpi .k-bf{background:linear-gradient(135deg,#fb7185,#9f1239)}
.kpi .k-avail{background:linear-gradient(135deg,#2dd4bf,#0f766e)}
.kpi .k-perf{background:linear-gradient(135deg,#38bdf8,#075985)}
.candies{display:flex;flex-wrap:wrap;gap:8px 10px;align-items:flex-start;margin-top:8px}
.candy-wrap{display:inline-flex;flex-direction:column;align-items:center;gap:3px;min-width:4.2rem}
.candy-lab{font-size:.62rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#475569;line-height:1.15;text-align:center}
.candy{display:inline-flex;align-items:center;justify-content:center;min-height:40px;min-width:4.2rem;
  padding:5px 12px;border-radius:999px;border:2px solid #94a3b8;background:#fff;color:#334155;
  font-weight:800;font-size:1.05rem;font-variant-numeric:tabular-nums;letter-spacing:.01em;
  line-height:1;white-space:nowrap;box-sizing:border-box}
.candy-good{background:#fff;color:#0f766e;border-color:#0d9488}
.candy-scrap{background:#fff;color:#be123c;border-color:#e11d48}
.candy-uph{background:#fff;color:#0369a1;border-color:#0ea5e9}
.candy-cycle{background:#fff;color:#6d28d9;border-color:#8b5cf6}
.candy-co{background:#fff;color:#c2410c;border-color:#ea580c}
.candy-dt{background:#fff;color:#a16207;border-color:#d97706}
.candy-net{background:#fff;color:#475569;border-color:#94a3b8}
.candy-plan,.candy-exp{background:#fff;color:#0f766e;border-color:#14b8a6}
.candy-hit{background:#fff;color:#047857;border-color:#10b981}
.candy-miss{background:#fff;color:#9f1239;border-color:#e11d48}
.badge-hit{background:#d1fae5;color:#065f46}
.badge-miss{background:#ffe4e6;color:#9f1239}
details.ov-line-acc{cursor:pointer}
details.ov-line-acc>summary{list-style:none;cursor:pointer}
details.ov-line-acc>summary::-webkit-details-marker{display:none}
details.ov-line-acc>summary:before{content:"▸ ";color:#0d9488;font-weight:900}
details.ov-line-acc[open]>summary:before{content:"▾ "}
.ov-line-drop{margin-top:10px;padding-top:10px;border-top:1px dashed #cbd5e1}
.drop-h{margin:10px 0 4px;font-size:.72rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#0f766e}
.drop-list{margin:0;padding:0 0 0 18px}
.drop-list li{margin:3px 0;font-size:.88rem;font-weight:650}
.ov-hit{margin:0 0 8px;font-size:.92rem}
.hf-item.hf-scrap{background:#fff1f2;border-color:#fda4af}
.candy-bf{background:#fff;color:#be123c;border-color:#fb7185}
.candy-rng{background:#fff;color:#0369a1;border-color:#38bdf8}
.candy-oee{background:#fff;color:#047857;border-color:#34d399}
.candy-qual{background:#fff;color:#6d28d9;border-color:#a78bfa}
table.data td.mtd{text-align:center;vertical-align:middle}
table.data td.mtd .candy,details.acc .candy{min-height:36px;min-width:3.5rem;font-size:.98rem;padding:5px 10px}
.hour-card>summary{display:flex;flex-direction:column;align-items:stretch;gap:8px}
.hour-card>summary .wb-head-id{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.hour-card>summary .candies{margin:0;width:100%;justify-content:flex-start}
.proj-chips{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.p-chip{min-height:48px;padding:0 16px;border-radius:14px;border:0;font-weight:800;font-size:.9rem;cursor:pointer;letter-spacing:.01em}
.p-chip.is-in{background:linear-gradient(135deg,#14b8a6,#0f766e);color:#fff}
.p-chip.is-out{background:#f1f5f9;color:#94a3b8;border:2px dashed #cbd5e1;cursor:not-allowed}
.p-chip.is-on{box-shadow:0 0 0 3px rgba(13,148,136,.4)}
.ov-line-row{display:block;padding:12px 14px;border:1px solid #e2e8f0;border-radius:14px;background:#f8fafc;margin-bottom:8px;color:inherit;text-decoration:none;cursor:pointer}
a.ov-line-row:hover,tr.js-jump-line{cursor:pointer}
a.ov-line-row:hover{border-color:#99f6e4;box-shadow:0 6px 16px rgba(15,23,42,.08)}
a.jump-line{color:#0f766e;font-weight:800;text-decoration:none;border-bottom:1px dashed rgba(13,148,136,.45)}
a.jump-line:hover{border-bottom-color:#0f766e}
.hour-card{scroll-margin-top:84px}
.hour-card:target,.hour-card.is-jump{box-shadow:0 0 0 3px rgba(13,148,136,.55)}
html{scroll-behavior:smooth}
.ov-line-head{display:flex;justify-content:space-between;gap:8px;align-items:flex-start;margin-bottom:6px;flex-wrap:wrap}
.ov-line-id{min-width:0;flex:1}
.ov-meta{margin:4px 0 0;font-size:.82rem;font-weight:650;color:#334155;line-height:1.35}
.ov-k{display:inline-block;min-width:4.4rem;font-size:.62rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#0f766e}
.scrap-card{border-color:#fda4af;box-shadow:0 10px 28px -18px rgba(225,29,72,.35)}
.scrap-card h2{color:#be123c}
table.data.scrap-log td strong{font-variant-numeric:tabular-nums}
.hour-wrap-h{margin:18px 0 8px}
.hour-wrap-h h2{margin:0 0 6px;font-size:1.2rem;color:#0f766e;font-weight:800}
.hour-wrap-h .lead{margin:0 0 12px;color:#64748b;font-size:1rem}
.ov-bar{display:flex;height:12px;border-radius:999px;overflow:hidden;background:#e2e8f0}
.ov-bar .good{background:#0d9488}.ov-bar .scrap{background:#e11d48}.ov-bar .empty{background:#cbd5e1}
.rail-sub{margin-top:6px;font-size:.75rem;font-weight:700;color:#64748b}
.bf-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#e11d48;margin-right:4px;vertical-align:middle}
.bf-note{font-size:.68rem;font-weight:800;color:#9f1239;text-transform:uppercase;letter-spacing:.04em}
.badge{display:inline-flex;align-items:center;min-height:22px;padding:2px 10px;border-radius:999px;font-size:.65rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.badge-closed{background:#d1fae5;color:#065f46}
.proj-chip{display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;font-size:.68rem;font-weight:800;background:#0d9488;color:#fff;margin-right:6px}
.band-pill{display:inline-flex;align-items:center;min-height:22px;padding:2px 10px;border-radius:999px;font-size:.65rem;font-weight:800;text-transform:uppercase;margin-left:8px}
.band-pill.behind{background:#fff1f2;color:#9f1239}
.band-pill.on{background:#e0f2fe;color:#0369a1}
.band-pill.above{background:#d1fae5;color:#065f46}
.band-pill.none{background:#f1f5f9;color:#64748b}
.table-wrap{overflow:auto;margin-top:8px}
table.data{width:100%;border-collapse:collapse;font-size:1.02rem;background:#fff;border-radius:12px;overflow:hidden}
table.data th,table.data td{padding:12px 10px;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:middle}
table.data th{background:rgba(15,118,110,.12);font-size:.78rem;text-transform:uppercase;letter-spacing:.04em;color:#0f766e}
table.data td.num{text-align:right;font-variant-numeric:tabular-nums;font-weight:700}
table.data tr.is-bf td{background:#fff1f2}
.prod-cell{line-height:1.45;min-width:160px;font-size:1rem}
table.data.hour-matrix{table-layout:fixed;overflow:visible}
.hour-when-col{width:7.6rem}
.hour-tot-col{width:15.5rem}
.hour-when{vertical-align:top;white-space:normal}
.hour-when strong{display:block;font-size:1rem;margin-bottom:6px}
.hour-when .band-pill{margin:0 0 6px;display:inline-flex}
.hour-when .muted,.hour-when .bf-note{display:block;margin-top:4px}
.hour-flow-cell,.hour-tot{vertical-align:top;overflow:visible}
.hour-flow{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}
.hf-item{display:grid;grid-template-columns:1.5rem minmax(0,1fr) auto;gap:8px;align-items:center;
  padding:7px 8px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0;min-width:0}
.hf-item.hf-co{background:#fff7ed;border-color:#fdba74}
.hf-item.hf-dt{background:#fffbeb;border-color:#fcd34d}
.hf-ord{font-weight:800;font-size:.75rem;color:#0f766e;text-align:center}
.hf-main{min-width:0}
.hf-main strong{display:block;font-size:.88rem;line-height:1.3;overflow-wrap:anywhere;font-weight:800}
.hf-main .muted{display:block;margin:2px 0 0;font-size:.68rem}
.hf-item .candies,.hour-tot .candies{margin:0}
.candies.flat{gap:6px 8px}
.candies.flat .candy{min-height:28px;min-width:3rem;padding:3px 9px;border-radius:10px;font-size:.86rem}
.candies.flat .candy-lab{font-size:.55rem}
.candies.flat .candy-wrap{min-width:3rem;gap:2px}
.hour-tot .candies{justify-content:flex-start}
.hour-jump{color:inherit;font-weight:800;text-decoration:none;border-bottom:1px dashed rgba(13,148,136,.45)}
.hour-jump:hover{border-bottom-color:#0f766e}
.hour-note-foot{display:block;padding:10px 12px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0;margin:0 0 10px;scroll-margin-top:84px}
.hour-note-foot p{margin:4px 0 0;font-size:.92rem;font-weight:650;line-height:1.4;color:#0f172a}
.hn-lab{font-size:.62rem;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:#64748b}
.hour-note-foot.is-empty p{color:#94a3b8;font-weight:600}
.hour-note-foot.flag-info{background:#ecfeff;border-color:#67e8f9}
.hour-note-foot.flag-warn{background:#fffbeb;border-color:#fcd34d}
.hour-note-foot.flag-critical{background:#fff1f2;border-color:#fda4af}
.hour-note-foot:target,.hour-note-foot.is-jump{box-shadow:0 0 0 3px rgba(13,148,136,.45);background:#ecfdf5}
.hour-section-foot{margin-top:10px;padding-top:10px;border-top:1px solid #e2e8f0;scroll-margin-top:84px}
.hour-section-foot .hsf-metrics{margin-bottom:8px}
.hour-section-foot .hour-note-foot{margin:0}
tr.hour-slot.is-on td{background:rgba(13,148,136,.08)}
tr.hour-slot{cursor:pointer}
.hour-card summary{font-size:1.15rem}
.anom{color:#9f1239}
footer{margin-top:8px;font-size:.72rem;color:#64748b}
a{color:#0f766e}
[hidden]{display:none !important}
html.theme-dark body{color:#f8fafc;background:#030712}
html.theme-dark .card{background:linear-gradient(160deg,rgba(30,41,59,.88),rgba(15,118,110,.16));border-color:rgba(71,85,105,.65);box-shadow:0 10px 40px -10px rgba(0,0,0,.6)}
html.theme-dark .card h2,html.theme-dark .card h3{color:#5eead4}
html.theme-dark .muted,html.theme-dark .lead,html.theme-dark .rail-sub,html.theme-dark footer{color:#94a3b8}
html.theme-dark .kpi>div{border:0}
html.theme-dark .kpi strong{color:#fff}
html.theme-dark .p-chip.is-out{background:#1e293b;border-color:#475569;color:#64748b}
html.theme-dark .ov-line-row{background:rgba(15,23,42,.65);border-color:#334155}
html.theme-dark .ov-meta{color:#cbd5e1}
html.theme-dark .ov-k{color:#5eead4}
html.theme-dark .scrap-card{border-color:#fb7185}
html.theme-dark .scrap-card h2,html.theme-dark .hour-wrap-h h2{color:#5eead4}
html.theme-dark .ov-bar{background:#1e293b}
html.theme-dark .ov-bar .empty{background:#334155}
html.theme-dark .badge-closed{background:#134e4a;color:#5eead4}
html.theme-dark .badge-hit{background:#064e3b;color:#6ee7b7}
html.theme-dark .badge-miss{background:#4c0519;color:#fda4af}
html.theme-dark .ov-line-drop{border-top-color:#334155}
html.theme-dark .drop-h{color:#5eead4}
html.theme-dark .hf-item.hf-scrap{background:rgba(127,29,29,.35);border-color:#fb7185}
html.theme-dark .kind-handover{background:#134e4a;color:#5eead4}
html.theme-dark .kind-custom{background:#7c2d12;color:#fdba74}
html.theme-dark .filters input,html.theme-dark .filters select{background:#0f172a;border-color:#475569;color:#e2e8f0}
html.theme-dark .f-chip{background:#1e293b;border-color:#475569;color:#cbd5e1}
html.theme-dark .f-chip.is-on{background:#134e4a;border-color:#14b8a6;color:#5eead4}
html.theme-dark table.data{background:rgba(15,23,42,.5)}
html.theme-dark table.data th{background:rgba(13,148,136,.2);color:#5eead4}
html.theme-dark table.data th,html.theme-dark table.data td{border-bottom-color:#334155;color:#e2e8f0}
html.theme-dark table.data tr.is-bf td{background:rgba(127,29,29,.35)}
html.theme-dark a,html.theme-dark a.jump-line{color:#5eead4}
html.theme-dark a.ov-line-row{color:inherit}
html.theme-dark details.acc>summary{color:#5eead4}
html.theme-dark .candy{background:#0f172a}
html.theme-dark .candy-good{color:#5eead4;border-color:#14b8a6}
html.theme-dark .candy-scrap{color:#fda4af;border-color:#fb7185}
html.theme-dark .candy-uph{color:#7dd3fc;border-color:#38bdf8}
html.theme-dark .candy-cycle{color:#c4b5fd;border-color:#a78bfa}
html.theme-dark .candy-co{color:#fdba74;border-color:#fb923c}
html.theme-dark .candy-dt{color:#fcd34d;border-color:#fbbf24}
html.theme-dark .candy-net{color:#cbd5e1;border-color:#64748b}
html.theme-dark .candy-plan,html.theme-dark .candy-exp{color:#5eead4;border-color:#2dd4bf}
html.theme-dark .candy-hit,html.theme-dark .candy-oee{color:#6ee7b7;border-color:#34d399}
html.theme-dark .candy-miss,html.theme-dark .candy-bf{color:#fda4af;border-color:#fb7185}
html.theme-dark .candy-rng{color:#7dd3fc;border-color:#38bdf8}
html.theme-dark .candy-qual{color:#c4b5fd;border-color:#a78bfa}
html.theme-dark .candy-lab{color:#94a3b8}
html.theme-dark .hf-item{background:rgba(15,23,42,.55);border-color:#334155}
html.theme-dark .hf-item.hf-co{background:rgba(154,52,18,.28);border-color:#c2410c}
html.theme-dark .hf-item.hf-dt{background:rgba(120,53,15,.28);border-color:#b45309}
html.theme-dark .hf-ord{color:#5eead4}
html.theme-dark .hour-note-foot{background:rgba(15,23,42,.55);border-color:#334155}
html.theme-dark .hour-note-foot p{color:#e2e8f0}
html.theme-dark .hour-note-foot.is-empty p{color:#64748b}
html.theme-dark .hour-note-foot.flag-info{background:rgba(14,116,144,.28)}
html.theme-dark .hour-note-foot.flag-warn{background:rgba(120,53,15,.28)}
html.theme-dark .hour-note-foot.flag-critical{background:rgba(127,29,29,.35)}
html.theme-dark .hour-jump{color:#5eead4}
html.theme-dark .hour-section-foot{border-top-color:#334155}
html.theme-dark tr.hour-slot.is-on td{background:rgba(13,148,136,.18)}
.proj-acc{border:1px solid #e2e8f0;border-radius:16px;background:#f8fafc;margin:0 0 10px;padding:0}
.proj-acc>summary{list-style:none;cursor:pointer;display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;padding:12px 14px}
.proj-acc>summary::-webkit-details-marker{display:none}
.proj-acc>summary:before{content:"▾ ";color:#0d9488;font-weight:900}
.proj-acc:not([open])>summary:before{content:"▸ "}
.proj-acc-body{padding:0 10px 12px}
html.theme-dark .proj-acc{background:rgba(15,23,42,.55);border-color:#334155}
.btn-top{position:fixed;right:18px;bottom:18px;z-index:40;min-height:48px;padding:0 16px 0 14px;border-radius:999px;
  border:0;background:#0f766e;color:#fff;font-weight:800;font-size:.85rem;letter-spacing:.04em;text-transform:uppercase;
  box-shadow:0 10px 24px rgba(15,118,110,.4);cursor:pointer;display:none;align-items:center;gap:8px}
.btn-top.is-on{display:inline-flex}
.btn-top:hover{background:#0d9488}
html.theme-dark .btn-top{background:#14b8a6;color:#042f2e}
@media print{
  .filters,.btn-theme,.btn-top{display:none}
  body{background:#fff;color:#0f172a}
  .top{position:static;background:#0f766e}
  .card{box-shadow:none}
}
</style></head><body>
<header class="top" id="top"><div class="top-inner">
  <div><h1>PPR Studio</h1><p class="sub">Production Performance · ' . $esc($kind === 'custom' ? 'Custom report' : 'Shift handover') . '</p></div>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <span class="kind kind-' . $esc($kind) . '">' . $esc($kindLabel) . '</span>
    <span style="opacity:.85;font-size:.8rem;font-weight:700">' . $esc($d['businessDate']) . ' · ' . $esc($d['shiftName']) . '</span>
    <button type="button" class="btn-theme" id="btn-theme">☾ Dark</button>
  </div>
</div></header>
<main>
' . $projCard . '
<div class="card">
  <h2>' . $esc($hPerf) . '</h2>
  <p class="lead">Generated ' . $esc($genLabel) . ' by ' . $esc($d['generatedBy'])
        . ' · ★ changeover · hour UPH is per hour · overall UPH is the online average</p>
  <div class="filters">
    <input type="search" id="f-q" placeholder="Filter line / PN…" autocomplete="off" />
    <select id="f-line">' . $lineOpts . '</select>
    <button type="button" class="f-chip is-on" data-f="all">All</button>
    <button type="button" class="f-chip" data-f="bf">Backfilled</button>
    <button type="button" class="f-chip" data-f="behind">Behind</button>
    <button type="button" class="f-chip" data-f="miss">Short of expected</button>
    <button type="button" class="f-chip" data-f="scrap">Has scrap</button>
  </div>
  <div class="kpi">
    <div class="k-good"><span>Good</span><strong>' . $esc($fmt($d['totalQty'], 0)) . '</strong></div>
    <div class="k-plan"><span>Expected</span><strong>' . $esc($fmt($d['totalExpected'] ?? 0, 0)) . '</strong></div>
    <div class="k-hit"><span>Hit expected</span><strong>' . $esc((string)(int)($d['hitLines'] ?? 0)) . '/' . $esc((string)count($d['byLine'])) . '</strong></div>
    <div class="k-scrap"><span>Scrap finds</span><strong>' . $esc($fmt($d['totalScrap'] ?? 0, 0)) . '</strong></div>
    <div class="k-uph"><span>Overall UPH</span><strong>' . ($d['overallUph'] !== null ? $esc($fmt($d['overallUph'])) : '—') . '</strong></div>
    <div class="k-cycle"><span>Cycle s/u</span><strong>' . ($d['avgCycle'] !== null ? $esc($fmt($d['avgCycle'])) : '—') . '</strong></div>
    <div class="k-net"><span>Net time</span><strong>' . $esc(ppr_fmt_hours((int)$d['totalNet'])) . '</strong></div>
    <div class="k-oee"><span>OEE</span><strong>' . ($d['oee'] !== null ? $esc(number_format((float)$d['oee'] * 100, 0) . '%') : '—') . '</strong></div>
    <div class="k-avail"><span>Availability</span><strong>' . ($d['oeeAvailability'] !== null ? $esc(number_format((float)$d['oeeAvailability'] * 100, 0) . '%') : '—') . '</strong></div>
    <div class="k-perf"><span>Performance</span><strong>' . ($d['oeePerformance'] !== null ? $esc(number_format((float)$d['oeePerformance'] * 100, 0) . '%') : '—') . '</strong></div>
    <div class="k-qual"><span>Quality</span><strong>' . ($d['oeeQuality'] !== null ? $esc(number_format((float)$d['oeeQuality'] * 100, 0) . '%') : '—') . '</strong></div>
    <div class="k-co"><span>CHO</span><strong>' . (((int)($d['totalCo'] ?? 0) > 0) ? $esc(number_format(($d['totalCo'] ?? 0) / 60.0, 1) . ' m') : '—') . '</strong></div>
    <div class="k-dt"><span>DT</span><strong>' . (((int)($d['totalDt'] ?? 0) > 0) ? $esc(number_format(($d['totalDt'] ?? 0) / 60.0, 1) . ' m') : '—') . '</strong></div>
    ' . (((int)($d['totalBf'] ?? 0) > 0) ? '<div class="k-bf"><span>Backfill</span><strong>' . $esc((string)(int)$d['totalBf']) . ' h</strong></div>' : '') . '
    <div class="k-lines"><span>Lines</span><strong>' . $esc((string)count($d['byLine'])) . '</strong></div>
  </div>
</div>
<div class="card">
  <h2>' . $esc($hLine) . '</h2>
  <p class="lead">Each line lists the project and the PNs that ran there. Tap a line for changeover, downtime, and each scrap find (hour found + type).'
        . ($breakdown ? ' Grouped by project — collapse a header to hide that project.' : '') . '</p>
  ' . ($lineCards ?: '<p class="muted">No closed lines</p>') . '
  ' . $lineExtraTable . '
</div>
<details class="acc card" open>
  <summary>' . $esc($hWb) . ' <span class="muted">· ' . $esc((string)count($d['logs'])) . '</span>
    <span class="candies">'
        . ppr_report_candy('good', $esc($fmt($d['totalQty'], 0)))
        . (((float)($d['totalScrap'] ?? 0) > 0) ? ppr_report_candy('scrap', $esc($fmt($d['totalScrap'], 0)), 'Scrap finds') : '')
        . '</span></summary>
  <p class="lead">Signed-off blocks. Line, project, and PNs are on each row. Tap a line code to jump to hour detail.</p>
  ' . $wbBody . '
</details>
<div class="hour-wrap-h">
  <h2>' . $esc($hHour) . '</h2>
  <p class="lead">Open a WorkBlock. Same metrics as Shift performance, per hour. Each scrap find is listed with hour found [logged] and type.</p>
</div>
' . ($hourSections ?: '') . '
<details class="acc card" title="Hours behind min UPH, coded stops, or flagged blocks">'
        . '<summary>' . $esc($hAnom) . ($d['anomalies'] ? ' · ' . count($d['anomalies']) : ' · none') . '</summary>'
        . $anom
        . '<footer>Net time excludes breaks and changeover · <a href="' . $esc($d['publicUrl']) . '">Open this report</a></footer>
</details>
</main>
<button type="button" class="btn-top" id="btn-top" aria-label="Back to top">↑ Top</button>
<script src="/js/ppr-report.js" defer></script>
</body></html>';
}

/* ================================================================== export rows */

/**
 * Flat rows for CSV/Excel: block + production/CO segments.
 * @return list<array<string,scalar|null>>
 */
function ppr_export_build_rows(array $logs, array $prodMap, array $shift, string $businessDate): array {
    $out = [];
    foreach ($logs as $r) {
        $hours = ppr_jdec($r['hours_json'] ?? null, []);
        if (!is_array($hours)) $hours = [];
        $hoursQty = ppr_hours_total_qty($hours);
        $items = ppr_normalize_items(ppr_jdec($r['items_json'] ?? null, []));
        $qty = $hoursQty > 0 ? $hoursQty : ppr_total_quantity((float)($r['quantity'] ?? 0), $items);
        $minU = isset($r['target_uph_min']) ? (float)$r['target_uph_min'] : null;
        $maxU = isset($r['target_uph_max']) ? (float)$r['target_uph_max'] : null;
        $legacy = isset($r['target_uph']) ? (float)$r['target_uph'] : null;
        $rng = ppr_range_from_fields($minU, $maxU, $legacy);
        $uph = $r['uph'] !== null ? (float)$r['uph'] : null;
        $netOut = $r['net_seconds'] ?? '';
        $cycleOut = $r['cycle_seconds'] ?? '';
        if (isset($r['_paceRunning'])) {
            /* OP-62: open - the pace, run time and cycle of its counted hours (none counted: no pace) */
            $uph = $r['_paceRunning']['uph'] !== null ? (float)$r['_paceRunning']['uph'] : null;
            $netOut = (int)$r['_paceRunning']['net_seconds'];
            $cycleOut = $r['_paceRunning']['cycle_seconds'] ?? '';
        }
        $band = ppr_band_status($uph, $rng['min'], $rng['max']);
        $coBlock = isset($r['changeover_seconds']) ? (int)$r['changeover_seconds'] : ppr_hours_changeover_seconds($hours);
        $prodLabel = ppr_product_line_label($prodMap, (string)($r['product_id'] ?? ''), $r['product_name'] ?? null, null);

        $out[] = [
            'row_type' => 'block',
            'business_date' => $businessDate,
            'shift' => $shift['name'] ?? '',
            'line' => $r['line_name'] ?? '',
            'line_code' => $r['line_code'] ?? '',
            'project' => $r['project_name'] ?? '',
            'status' => $r['status'] ?? '',
            'block_id' => $r['id'] ?? '',
            'start_at' => $r['start_at'] ?? '',
            'end_at' => $r['end_at'] ?? '',
            'seg_type' => '',
            'product_pn' => $prodLabel,
            'product_changed' => '',
            'hour_start' => '',
            'hour_end' => '',
            'qty' => $qty,
            'net_seconds' => $netOut,
            'changeover_seconds' => $coBlock,
            'uph' => $uph,
            'cycle_seconds' => $cycleOut,
            'target_min' => $rng['min'],
            'target_max' => $rng['max'],
            'band' => $band,
            'remarks' => $r['remarks'] ?? '',
            'opened_by' => $r['opened_by_name'] ?? '',
            'signed_by' => $r['signed_by_name'] ?? '',
        ];

        foreach ($hours as $h) {
            if (!is_array($h)) continue;
            $segs = ppr_hour_segments_from_raw($h, (string)($h['productId'] ?? ''));
            $nSeg = count($segs);
            $si = 0;
            foreach ($segs as $seg) {
                $si++;
                $isLast = ($si === $nSeg);
                if (($seg['type'] ?? '') === 'changeover') {
                    $out[] = [
                        'row_type' => 'segment',
                        'business_date' => $businessDate,
                        'shift' => $shift['name'] ?? '',
                        'line' => $r['line_name'] ?? '',
                        'line_code' => $r['line_code'] ?? '',
                        'project' => $r['project_name'] ?? '',
                        'status' => $r['status'] ?? '',
                        'block_id' => $r['id'] ?? '',
                        'start_at' => $r['start_at'] ?? '',
                        'end_at' => $r['end_at'] ?? '',
                        'seg_type' => 'changeover',
                        'product_pn' => '★ Changeover',
                        'product_changed' => 'Y',
                        'hour_start' => $h['hourStart'] ?? '',
                        'hour_end' => $h['hourEnd'] ?? '',
                        'qty' => '',
                        'net_seconds' => '',
                        'changeover_seconds' => (int)($seg['durationSec'] ?? 0),
                        'uph' => '',
                        'cycle_seconds' => '',
                        'target_min' => '',
                        'target_max' => '',
                        'band' => '',
                        'remarks' => '',
                        'opened_by' => '',
                        'signed_by' => '',
                    ];
                    continue;
                }
                $pid = (string)($seg['productId'] ?? '');
                $plab = ppr_product_line_label($prodMap, $pid, null, null);
                $out[] = [
                    'row_type' => 'segment',
                    'business_date' => $businessDate,
                    'shift' => $shift['name'] ?? '',
                    'line' => $r['line_name'] ?? '',
                    'line_code' => $r['line_code'] ?? '',
                    'project' => $r['project_name'] ?? '',
                    'status' => $r['status'] ?? '',
                    'block_id' => $r['id'] ?? '',
                    'start_at' => $r['start_at'] ?? '',
                    'end_at' => $r['end_at'] ?? '',
                    'seg_type' => 'run',
                    'product_pn' => $plab,
                    'product_changed' => '',
                    'hour_start' => $h['hourStart'] ?? '',
                    'hour_end' => $h['hourEnd'] ?? '',
                    'qty' => $seg['quantity'] ?? '',
                    'net_seconds' => $isLast ? ($h['netSeconds'] ?? '') : '',
                    'changeover_seconds' => $isLast ? ($h['changeoverSeconds'] ?? '') : '',
                    'uph' => $isLast ? ($h['uph'] ?? '') : '',
                    'cycle_seconds' => $isLast ? ($h['cycleSeconds'] ?? '') : '',
                    'target_min' => $h['targetUphMin'] ?? '',
                    'target_max' => $h['targetUphMax'] ?? '',
                    'band' => $h['band'] ?? '',
                    'remarks' => '',
                    'opened_by' => '',
                    'signed_by' => '',
                ];
            }
        }
    }
    return $out;
}

/**
 * A CSV cell as text a spreadsheet will not run: text beginning with = + - @ or a tab / carriage return gets a
 * leading apostrophe (OWASP "CSV injection"). Numbers - and numeric strings such as "-3.5" - pass untouched,
 * because a number cannot be a formula and the column must stay numeric.
 */
function ppr_reports_csv_cell(mixed $v): int|float|string
{
    if (is_int($v) || is_float($v)) {
        return $v;
    }
    $s = $v === null ? '' : (string)$v;
    if ($s !== '' && !is_numeric($s) && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $s;
    }
    return $s;
}

/** The CSV bytes the endpoint sends: UTF-8 BOM (for Excel), a header row of column keys, one row per entry. */
function ppr_reports_csv_string(array $rows): string
{
    $out = fopen('php://temp', 'w+');
    if ($out === false) {
        return '';
    }
    // UTF-8 BOM for Excel
    fwrite($out, "\xEF\xBB\xBF");
    $cols = $rows
        ? array_keys($rows[0])
        : ['row_type', 'business_date', 'shift', 'line', 'status', 'block_id', 'qty', 'uph', 'band'];
    fputcsv($out, $cols, ',', '"', '');
    foreach ($rows as $r) {
        $line = [];
        foreach ($cols as $c) {
            $line[] = ppr_reports_csv_cell($r[$c] ?? '');
        }
        fputcsv($out, $line, ',', '"', '');
    }
    rewind($out);
    $body = (string)stream_get_contents($out);
    fclose($out);
    return $body;
}

/** Excel-compatible SpreadsheetML (.xls) — opens in Excel / LibreOffice without PHPExcel. Strings are typed
    ss:Type="String", which Excel never evaluates, so this format needs no formula guard. */
function ppr_reports_spreadsheetml_string(array $rows): string
{
    $esc = static function ($s): string {
        return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $cols = $rows
        ? array_keys($rows[0])
        : ['row_type', 'business_date', 'shift', 'line', 'status', 'block_id', 'qty', 'uph', 'band'];

    $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $o .= '<?mso-application progid="Excel.Sheet"?>' . "\n";
    $o .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"'
        . ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";
    $o .= '<Styles>'
        . '<Style ss:ID="hdr"><Font ss:Bold="1"/><Interior ss:Color="#0F766E" ss:Pattern="Solid"/><Font ss:Color="#FFFFFF" ss:Bold="1"/></Style>'
        . '<Style ss:ID="behind"><Interior ss:Color="#FFF1F2" ss:Pattern="Solid"/></Style>'
        . '<Style ss:ID="on"><Interior ss:Color="#F1F5F9" ss:Pattern="Solid"/></Style>'
        . '<Style ss:ID="above"><Interior ss:Color="#ECFDF5" ss:Pattern="Solid"/></Style>'
        . '</Styles>' . "\n";
    $o .= '<Worksheet ss:Name="PPR Export"><Table>' . "\n";

    $o .= '<Row>';
    foreach ($cols as $c) {
        $o .= '<Cell ss:StyleID="hdr"><Data ss:Type="String">' . $esc($c) . '</Data></Cell>';
    }
    $o .= '</Row>' . "\n";

    foreach ($rows as $r) {
        $band = (string)($r['band'] ?? '');
        $style = '';
        if ($band === 'behind') $style = ' ss:StyleID="behind"';
        elseif ($band === 'on') $style = ' ss:StyleID="on"';
        elseif ($band === 'above') $style = ' ss:StyleID="above"';
        $o .= '<Row>';
        foreach ($cols as $c) {
            $v = $r[$c] ?? '';
            if ($v === '') {
                $o .= '<Cell' . $style . '><Data ss:Type="String"></Data></Cell>';
            } elseif (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v) && $c !== 'block_id' && $c !== 'business_date')) {
                $o .= '<Cell' . $style . '><Data ss:Type="Number">' . $esc($v) . '</Data></Cell>';
            } else {
                $o .= '<Cell' . $style . '><Data ss:Type="String">' . $esc($v) . '</Data></Cell>';
            }
        }
        $o .= '</Row>' . "\n";
    }

    $o .= '</Table></Worksheet></Workbook>';
    return $o;
}

/** A real Excel workbook (.xlsx, inc/xlsx.php) of the same rows: numbers as numbers (ids and dates stay text, as
    in the SpreadsheetML export), strings as inline strings, which Excel never evaluates. */
function ppr_reports_xlsx_string(array $rows): string
{
    require_once __DIR__ . '/xlsx.php';
    $cols = $rows
        ? array_keys($rows[0])
        : ['row_type', 'business_date', 'shift', 'line', 'status', 'block_id', 'qty', 'uph', 'band'];
    $sheet = [$cols];
    foreach ($rows as $r) {
        $line = [];
        foreach ($cols as $c) {
            $v = $r[$c] ?? null;
            if (is_string($v) && is_numeric($v) && $c !== 'block_id' && $c !== 'business_date') {
                $v = str_contains($v, '.') || stripos($v, 'e') !== false ? (float)$v : (int)$v;
            }
            $line[] = is_bool($v) ? (int)$v : $v;
        }
        $sheet[] = $line;
    }
    return wcc_xlsx_write($sheet, 'PPR Export');
}

/* ================================================================== page helpers (Reports, Archive, WorkBlock) */

/**
 * The WorkBlocks of one date + shift (+ line) a report can be built from: live blocks that are not voided, in the
 * viewer's project scope ($scope null = every project), and - when asked - the exception snapshots of that shift.
 * Closed first, then open, then exceptions; each in start order. Same shapes as logs.php (list and for=report).
 *
 * @return list<array<string,mixed>>
 */
function ppr_reports_workblocks(PDO $pdo, string $businessDate, string $shiftId, string $lineId, ?array $scope, bool $withExceptions): array
{
    require_once __DIR__ . '/ppr_analytics.php';
    $sql = "SELECT l.*, pr.name AS project_name, pd.name AS product_name, ln.name AS line_name, ln.code AS line_code
        FROM ppr_production_logs l
        LEFT JOIN ppr_projects pr ON pr.id = l.project_id
        LEFT JOIN ppr_products pd ON pd.id = l.product_id
        LEFT JOIN ppr_lines ln ON ln.id = l.line_id
        WHERE l.voided = 0 AND l.business_date = ? AND l.shift_id = ?";
    $params = [$businessDate, $shiftId];
    if ($lineId !== '') {
        $sql .= ' AND l.line_id = ?';
        $params[] = $lineId;
    }
    [$scopeSql, $scopeParams] = ppr_analytics_scope_sql($scope);
    $sql .= $scopeSql . ' ORDER BY l.start_at LIMIT 500';
    $st = $pdo->prepare($sql);
    $st->execute(array_merge($params, $scopeParams));
    $logs = [];
    foreach ($st->fetchAll() as $r) {
        $log = ppr_log_row_enriched($pdo, $r);
        $log['lineCode'] = (string)($r['line_code'] ?? '');
        $log['isException'] = false;
        $logs[] = $log;
    }
    if ($withExceptions) {
        $esql = "SELECT e.*, ln.code AS line_code, ln.name AS line_name, pr.name AS project_name
            FROM ppr_workblock_exceptions e
            LEFT JOIN ppr_lines ln ON ln.id = e.line_id
            LEFT JOIN ppr_projects pr ON pr.id = e.project_id
            WHERE e.business_date = ? AND e.shift_id = ?";
        $eparams = [$businessDate, $shiftId];
        if ($lineId !== '') {
            $esql .= ' AND e.line_id = ?';
            $eparams[] = $lineId;
        }
        [$escopeSql, $escopeParams] = ppr_analytics_scope_sql($scope, 'e');
        $est = $pdo->prepare($esql . $escopeSql . ' ORDER BY e.archived_at LIMIT 300');
        $est->execute(array_merge($eparams, $escopeParams));
        foreach ($est->fetchAll() as $r) {
            $lg = ppr_exception_to_public_log($pdo, $r);
            if ($lg) {
                $lg['lineCode'] = (string)($r['line_code'] ?? '');
                $logs[] = $lg;
            }
        }
    }
    usort($logs, static function (array $a, array $b): int {
        $ra = !empty($a['isException']) ? 2 : ($a['status'] === 'closed' ? 0 : 1);
        $rb = !empty($b['isException']) ? 2 : ($b['status'] === 'closed' ? 0 : 1);
        return $ra <=> $rb ?: strcmp((string)$a['startAt'], (string)$b['startAt']);
    });
    return $logs;
}

/**
 * Plan against actual, as api/ppr/schedule.php ?action=history answers it: four weeks ending today, six calendar
 * months (the current one up to today), each bucket with key, from, to, expected, good, fill, status and the
 * hit / partial / miss / grains counts. The rules live in inc/ppr_schedule.php (one copy since 2026-10-13); the
 * endpoint's English label is dropped here - the page translates its own.
 *
 * @return array{weeks:list<array<string,mixed>>,months:list<array<string,mixed>>}
 */
function ppr_reports_plan_history(PDO $pdo, ?int $now = null): array
{
    $h = ppr_schedule_history($pdo, $now);
    $strip = static function (array $b): array { unset($b['label']); return $b; };
    return ['weeks' => array_map($strip, $h['weeks']), 'months' => array_map($strip, $h['months'])];
}

/**
 * The scheduled grains of one window: date, shift, line, product, expected, good, status (schedule.php
 * ?action=history&from=&to= rows) - ppr_schedule_history_rows().
 *
 * @return list<array<string,mixed>>
 */
function ppr_reports_plan_rows(PDO $pdo, string $from, string $to): array
{
    return ppr_schedule_history_rows($pdo, $from, $to);
}

/**
 * Exception snapshots, newest first (logs.php ?exceptions=1), a page at a time.
 *
 * @return array{0:list<array<string,mixed>>,1:int} rows (ppr_exception_public_row shape) and the total
 */
function ppr_reports_exceptions(PDO $pdo, int $limit, int $offset): array
{
    $total = (int)$pdo->query('SELECT COUNT(*) FROM ppr_workblock_exceptions')->fetchColumn();
    $st = $pdo->prepare("SELECT e.*, ln.code AS line_code, ln.name AS line_name, pr.name AS project_name
        FROM ppr_workblock_exceptions e
        LEFT JOIN ppr_lines ln ON ln.id = e.line_id
        LEFT JOIN ppr_projects pr ON pr.id = e.project_id
        ORDER BY e.archived_at DESC, e.id LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset));
    $st->execute();
    return [array_map(static fn(array $r): array => ppr_exception_public_row($r), $st->fetchAll()), $total];
}

/**
 * One exception snapshot and the WorkBlock it holds (logs.php ?exceptions=1&id=).
 *
 * @return array{exception:array<string,mixed>,log:array<string,mixed>}|null
 */
function ppr_reports_exception(PDO $pdo, string $id): ?array
{
    $st = $pdo->prepare("SELECT e.*, ln.code AS line_code, ln.name AS line_name, pr.name AS project_name
        FROM ppr_workblock_exceptions e
        LEFT JOIN ppr_lines ln ON ln.id = e.line_id
        LEFT JOIN ppr_projects pr ON pr.id = e.project_id
        WHERE e.id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) return null;
    $ex = ppr_exception_public_row($r, true);
    $log = [];
    if (!empty($ex['snapshot']) && is_array($ex['snapshot'])) {
        $raw = ppr_exception_as_production_row($pdo, $r);
        if ($raw) $log = ppr_log_row_enriched($pdo, $raw);
    }
    return ['exception' => $ex, 'log' => $log];
}

/** Delete one exception snapshot for good - the rule and the audit row of logs.php purgeException (ppr.supervise). */
function ppr_reports_exception_purge(PDO $pdo, array $actor, string $excId): array
{
    if (!ppr_can_manage_exceptions($actor)) {
        return ppr_reports_fail('Forbidden', 403);
    }
    /* the row and its attachments, rows and files (OP-17) - the one purge, shared with logs.php purgeException */
    require_once __DIR__ . '/ppr_data.php';
    $r = ppr_exception_purge($pdo, $actor, $excId);
    if (!$r['ok']) return ppr_reports_fail($r['error'], $r['status']);
    return ppr_reports_ok(['message' => 'Exception deleted', 'attachmentsRemoved' => $r['attachments']]);
}
