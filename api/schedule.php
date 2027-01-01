<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/schedule_lib.php';
$pdo = get_wcc_db_connection();
wcc_schedule_ensure_schema($pdo);

header('Content-Type: application/json');

$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');
$end_month = isset($_GET['end_month']) ? (int)$_GET['end_month'] : $month;
$end_year = isset($_GET['end_year']) ? (int)$_GET['end_year'] : $year;
$user_id = isset($_GET['user_id']) ? $_GET['user_id'] : 'all';

if ($year < 2000 || $year > 2100) $year = (int)date('Y');
if ($month < 1 || $month > 12) $month = (int)date('n');
if ($end_year < 2000 || $end_year > 2100) $end_year = $year;
if ($end_month < 1 || $end_month > 12) $end_month = $month;

$startDate = sprintf('%04d-%02d-01', $year, $month);
$endDate = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $end_year, $end_month)));

try {
    if ($user_id === 'all') {
        $stmt = $pdo->prepare("SELECT user_id, shift_date, shift_start, shift_end, shift_type, notes FROM user_schedules WHERE shift_date BETWEEN ? AND ?");
        $stmt->execute([$startDate, $endDate]);
    } else {
        $stmt = $pdo->prepare("SELECT user_id, shift_date, shift_start, shift_end, shift_type, notes FROM user_schedules WHERE user_id = ? AND shift_date BETWEEN ? AND ?");
        $stmt->execute([(int)$user_id, $startDate, $endDate]);
    }

    $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $canSeeAll = can('manage_settings');
    $me = (int)($_SESSION['user_id'] ?? 0);
    foreach ($shifts as &$s) {
        $has = isset($s['notes']) && trim((string)$s['notes']) !== '';
        $s['has_note'] = $has;
        if (!$canSeeAll && (int)$s['user_id'] !== $me) {
            $s['notes'] = null;
        }
    }
    unset($s);

    $settings = [];
    foreach ($pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('plant_holidays', 'plant_holiday_labels', 'schedule_show_weekends', 'schedule_colors')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }

    echo json_encode([
        'status' => 'success',
        'data' => $shifts,
        'settings' => $settings
    ]);
} catch (PDOException $e) {
    error_log('[WCC schedule] GET: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_error')]);
}
