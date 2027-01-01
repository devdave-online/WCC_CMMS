<?php
/**
 * PPCL server-side analytics for integrations + studio summary cards.
 * GET ?view=dashboard|oos|trends|by-line|by-process
 * Optional: from, to, lineId, limit
 */
require_once __DIR__ . '/db.php';
try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    ppcl_require_perm('ppcl.records.view');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        ppcl_err('Method not allowed', 405);
    }

    $view = strtolower(trim((string)($_GET['view'] ?? 'dashboard')));
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $lineId = trim((string)($_GET['lineId'] ?? ''));
    $limit = min(500, max(1, (int)($_GET['limit'] ?? 100)));

    $sql = 'SELECT id, record_number, payload_json, overall_status, production_line_id, production_line_name,
                   batch_or_lot, filled_by, started_at, completed_at, created_at, voided
            FROM ppcl_s_records WHERE 1=1';
    $params = [];
    if ($from !== '') {
        $sql .= ' AND COALESCE(completed_at, created_at) >= ?';
        $params[] = $from . (strlen($from) <= 10 ? 'T00:00:00' : '');
    }
    if ($to !== '') {
        $sql .= ' AND COALESCE(completed_at, created_at) <= ?';
        $params[] = $to . (strlen($to) <= 10 ? 'T23:59:59' : '');
    }
    if ($lineId !== '') {
        $sql .= ' AND production_line_id = ?';
        $params[] = $lineId;
    }
    $sql .= ' ORDER BY COALESCE(completed_at, created_at) DESC LIMIT ' . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $total = 0;
    $voided = 0;
    $pass = 0;
    $fail = 0;
    $oos = 0;
    $byDay = [];
    $byLine = [];
    $byProcess = [];
    $recentOos = [];

    foreach ($rows as $r) {
        $total++;
        $isVoid = !empty($r['voided']);
        if ($isVoid) $voided++;
        $status = strtoupper((string)($r['overall_status'] ?? ''));
        if (!$isVoid) {
            if ($status === 'PASS') $pass++;
            elseif ($status === 'FAIL') $fail++;
        }
        $payload = ppcl_jdec($r['payload_json'], []);
        $procId = $payload['hierarchy']['processId'] ?? $payload['processId'] ?? 'unknown';
        $procName = $payload['hierarchy']['processName'] ?? $payload['processName'] ?? $procId;
        $lineKey = $r['production_line_id'] ?: ($r['production_line_name'] ?: 'unassigned');
        $lineName = $r['production_line_name'] ?: $lineKey;
        $day = substr((string)($r['completed_at'] ?: $r['created_at'] ?: date('Y-m-d')), 0, 10);

        if (!isset($byDay[$day])) $byDay[$day] = ['date' => $day, 'total' => 0, 'pass' => 0, 'fail' => 0, 'voided' => 0, 'oos' => 0];
        $byDay[$day]['total']++;
        if ($isVoid) $byDay[$day]['voided']++;
        elseif ($status === 'PASS') $byDay[$day]['pass']++;
        elseif ($status === 'FAIL') $byDay[$day]['fail']++;

        if (!isset($byLine[$lineKey])) {
            $byLine[$lineKey] = ['lineId' => $r['production_line_id'], 'lineName' => $lineName, 'total' => 0, 'pass' => 0, 'fail' => 0, 'voided' => 0, 'oos' => 0];
        }
        $byLine[$lineKey]['total']++;
        if ($isVoid) $byLine[$lineKey]['voided']++;
        elseif ($status === 'PASS') $byLine[$lineKey]['pass']++;
        elseif ($status === 'FAIL') $byLine[$lineKey]['fail']++;

        if (!isset($byProcess[$procId])) {
            $byProcess[$procId] = ['processId' => $procId, 'processName' => $procName, 'total' => 0, 'pass' => 0, 'fail' => 0, 'oos' => 0];
        }
        $byProcess[$procId]['total']++;
        if (!$isVoid && $status === 'PASS') $byProcess[$procId]['pass']++;
        if (!$isVoid && $status === 'FAIL') $byProcess[$procId]['fail']++;

        // Count OOS parameters from payload measurements if present
        $meas = $payload['measurements'] ?? $payload['parameters'] ?? $payload['values'] ?? [];
        $recOos = 0;
        if (is_array($meas)) {
            foreach ($meas as $m) {
                if (!is_array($m)) continue;
                $st = strtoupper((string)($m['status'] ?? $m['result'] ?? ''));
                $flag = !empty($m['oos']) || !empty($m['outOfSpec']) || $st === 'OOS' || $st === 'FAIL' || $st === 'OUT';
                if ($flag) $recOos++;
            }
        }
        if ($status === 'FAIL' && $recOos === 0) $recOos = 1;
        if ($recOos > 0 && !$isVoid) {
            $oos += $recOos;
            $byDay[$day]['oos'] += $recOos;
            $byLine[$lineKey]['oos'] += $recOos;
            $byProcess[$procId]['oos'] += $recOos;
            if (count($recentOos) < 25) {
                $recentOos[] = [
                    'recordId' => $r['id'],
                    'recordNumber' => $r['record_number'],
                    'lineName' => $lineName,
                    'processName' => $procName,
                    'overallStatus' => $status,
                    'oosCount' => $recOos,
                    'completedAt' => $r['completed_at'] ?: $r['created_at'],
                    'batchOrLot' => $r['batch_or_lot'],
                ];
            }
        }
    }

    ksort($byDay);
    $passRate = ($pass + $fail) > 0 ? round(100 * $pass / ($pass + $fail), 1) : null;

    $counts = [
        'recordsScanned' => $total,
        'pass' => $pass,
        'fail' => $fail,
        'voided' => $voided,
        'oosFlags' => $oos,
        'passRatePct' => $passRate,
    ];

    if ($view === 'dashboard' || $view === '') {
        ppcl_ok([
            'view' => 'dashboard',
            'summary' => $counts,
            'byDay' => array_values($byDay),
            'byLine' => array_values($byLine),
            'topProcesses' => array_slice(array_values($byProcess), 0, 15),
            'recentOos' => $recentOos,
            'filters' => compact('from', 'to', 'lineId', 'limit'),
            'serverTime' => date('c'),
        ]);
    }
    if ($view === 'oos') {
        ppcl_ok([
            'view' => 'oos',
            'summary' => $counts,
            'recentOos' => $recentOos,
            'byProcess' => array_values($byProcess),
            'filters' => compact('from', 'to', 'lineId', 'limit'),
        ]);
    }
    if ($view === 'trends') {
        ppcl_ok([
            'view' => 'trends',
            'summary' => $counts,
            'byDay' => array_values($byDay),
            'filters' => compact('from', 'to', 'lineId', 'limit'),
        ]);
    }
    if ($view === 'by-line' || $view === 'line') {
        ppcl_ok([
            'view' => 'by-line',
            'summary' => $counts,
            'byLine' => array_values($byLine),
            'filters' => compact('from', 'to', 'lineId', 'limit'),
        ]);
    }
    if ($view === 'by-process' || $view === 'process') {
        usort($byProcess, fn($a, $b) => ($b['oos'] ?? 0) <=> ($a['oos'] ?? 0));
        ppcl_ok([
            'view' => 'by-process',
            'summary' => $counts,
            'byProcess' => array_values($byProcess),
            'filters' => compact('from', 'to', 'lineId', 'limit'),
        ]);
    }

    ppcl_err('Unknown view. Use dashboard|oos|trends|by-line|by-process');
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
