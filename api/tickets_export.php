<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Tickets module spreadsheet export (CSV + Excel SpreadsheetML).
 * GET/POST ?format=csv|xlsx&scope=all|active|closed|history
 */
require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_history');
header('Cache-Control: no-store');

/* Was its own PDO: host localhost, database workshop_db, user root, empty password, all
   hardcoded - so WCC_DB_* configuration never reached it. Every connection goes through
   inc/db.php (2026-09-16), which also carries ATTR_EMULATE_PREPARES=false. */
require_once __DIR__ . '/../inc/db.php';
try {
    $pdo = get_wcc_db_connection();
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json');
    /* the driver message can carry host and user names; it goes to the log, not the caller */
    error_log('tickets_export DB: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_unavailable')]);
    exit;
}

$in = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $raw = file_get_contents('php://input');
    $j = json_decode($raw ?: '', true);
    if (is_array($j)) $in = $j;
}
$format = strtolower(trim((string)($in['format'] ?? $_GET['format'] ?? 'csv')));
if (!in_array($format, ['csv', 'xlsx', 'xls', 'excel'], true)) $format = 'csv';
$scope = strtolower(trim((string)($in['scope'] ?? $_GET['scope'] ?? 'all')));
if (!in_array($scope, ['all', 'active', 'closed', 'history'], true)) $scope = 'all';

$sql = "SELECT a.*, e.equip_name
    FROM active_tickets a
    LEFT JOIN equipment e ON e.equip_id = a.equip_id
    WHERE 1=1";
if ($scope === 'active') {
    /* everything still open: the list of names left out the tickets on hold (2027-01-01) */
    $sql .= " AND a.status NOT IN ('CLOSED','VOIDED')";
} elseif ($scope === 'closed') {
    $sql .= " AND a.status = 'CLOSED'";
} elseif ($scope === 'history') {
    /* 'history' means what _rpt/history.php shows, which since 2026-09-22 is closed events AND
       voided ones - a voided ticket is part of a machine's record even though it is not a repair.
       'closed' still means strictly closed, so the two scopes stay different questions rather
       than two names for one answer. Every row carries its status, so nothing here is presented
       as a completed repair that was not one. */
    $sql .= " AND a.status IN ('CLOSED','VOIDED')";
}
$sql .= ' ORDER BY a.created_at DESC';
$rowsDb = $pdo->query($sql)->fetchAll();

// Prefer useful columns
$prefer = [
    'ticket_id', 'equip_id', 'equip_name', 'status', 'priority', 'fault_desc',
    'announced_by', 'pic', 'report_time', 'report_date', 'created_at',
    'closed_by', 'closed_at', 'resolution', 'close_notes',
];
$exportRows = [];
foreach ($rowsDb as $r) {
    $line = [];
    foreach ($prefer as $c) {
        if (array_key_exists($c, $r)) $line[$c] = $r[$c];
    }
    // include any extra columns not listed
    foreach ($r as $k => $v) {
        if (!array_key_exists($k, $line)) $line[$k] = $v;
    }
    $exportRows[] = $line;
}

if (!$exportRows) {
    $exportRows[] = array_fill_keys($prefer, '');
    // still export header-only meaningful file with one empty row note
    $exportRows = [[
        'ticket_id' => '',
        'equip_id' => '',
        'equip_name' => '',
        'status' => '',
        'priority' => '',
        'fault_desc' => '(no tickets in scope)',
        'announced_by' => '',
        'pic' => '',
        'report_time' => '',
        'created_at' => '',
    ]];
}

$base = 'Tickets_' . $scope . '_' . date('Ymd_His');
$cols = array_keys($exportRows[0]);

/* People type these texts. One that starts = + - @, a tab or a carriage return would run as a formula in a spreadsheet: it gets a leading
   apostrophe, except a plain number. Same rule as the other exports (ppcl_csv_cell, ppr_reports_csv_cell). The Excel file types its cells. */
$cell = static fn(string $v): string => $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^[-+]?\d+(\.\d+)?([eE][-+]?\d+)?$/', $v) ? "'" . $v : $v;

if ($format === 'csv') {
    $fileName = $base . '.csv';
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $cols, ',', '"', '');
    foreach ($exportRows as $r) {
        $line = [];
        foreach ($cols as $c) $line[] = $cell((string)($r[$c] ?? ''));
        fputcsv($out, $line, ',', '"', '');
    }
    fclose($out);
    exit;
}

// Excel SpreadsheetML
$fileName = $base . '.xls';
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $fileName . '"');
$esc = static function ($s): string {
    return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
};
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";
echo '<Styles><Style ss:ID="hdr"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#1E3A8A" ss:Pattern="Solid"/></Style></Styles>' . "\n";
echo '<Worksheet ss:Name="Tickets"><Table>' . "\n";
echo '<Row>';
foreach ($cols as $c) {
    echo '<Cell ss:StyleID="hdr"><Data ss:Type="String">' . $esc($c) . '</Data></Cell>';
}
echo '</Row>' . "\n";
foreach ($exportRows as $r) {
    echo '<Row>';
    foreach ($cols as $c) {
        $v = $r[$c] ?? '';
        $type = is_numeric($v) && $v !== '' && !preg_match('/^0\d/', (string)$v) ? 'Number' : 'String';
        if ($type === 'Number') {
            echo '<Cell><Data ss:Type="Number">' . $esc($v) . '</Data></Cell>';
        } else {
            echo '<Cell><Data ss:Type="String">' . $esc($v) . '</Data></Cell>';
        }
    }
    echo '</Row>' . "\n";
}
echo '</Table></Worksheet></Workbook>';
exit;
