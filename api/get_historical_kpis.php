<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
header('Content-Type: application/json');
require_once __DIR__ . '/../inc/session.php';      // hardened session bootstrap
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_statistics');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/shift_calendar.php';
require_once __DIR__ . '/../inc/kpi.php';          // single KPI engine — same maths as the dashboard

// NOTE ON KEYS: the JSON keys real_mttd / weekly.mttd are kept for the chart JS,
// but they now carry the corrected MTTA (response) value. MTTR is the elapsed
// repair window and MTBF is uptime ÷ failures — identical to _rpt/statistics.php.

try {
    $pdo = get_wcc_db_connection();

    // 1. Targets + holidays
    $settings = $pdo->query("SELECT setting_key, setting_value FROM app_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $target_mttd = (float)($settings['target_mttd'] ?? 60);
    $target_mttr = (float)($settings['target_mttr'] ?? 120);
    $target_mtbf = (float)($settings['target_mtbf'] ?? 48);
    $target_calc_mode = $settings['target_calc_mode'] ?? 'static';

    /* Every month and week is the engine's own window summary (2026-10-29). This file used to compute them itself:
       every timed closed ticket counted as a failure whatever its event class, the downtime window ran from the report
       to the latest end of ANY entry (late holds and work after the close included), closed_at was never read so
       nothing was cut at the close, and the calendar was a copy of the plant's - so a month's trend MTBF was not the
       Plant MTBF Analytics shows for the same month, and the rolling targets inherited it. _audit/verify_kpi_trend.php
       holds the two equal. */
    $pc = wcc_kpi_plant_calendar($pdo);
    $failureClasses = wcc_kpi_failure_classes($pdo);
    $statusRows = wcc_kpi_status_rows($pdo);   /* the machines' history, once for all eighty windows */
    $summary = static fn(string $from, string $to): array =>
        wcc_kpi_window_summary($pdo, $from, $to, $pc['cal'], $pc['shift_hours'], $pc['working_days'], $failureClasses, null, $statusRows);
    /* minutes to hours; a window with no failure has no mean time BETWEEN failures - null, so Chart.js draws a gap */
    $hours = static fn(?int $mins): ?float => $mins === null ? null : round($mins / 60, 1);
    $weeksOf = $pdo->prepare("SELECT DISTINCT report_date FROM active_tickets WHERE status = 'CLOSED' AND report_date >= ? AND report_date <= ?");

    $raw_months = [];
    $months_data = [];
    $weekly_data = [];

    // 2. Fifteen months of raw data (three extra for the rolling target window).
    for ($i = 14; $i >= 0; $i--) {
        $first_day  = date('Y-m-01', strtotime("-$i months"));
        $last_day   = date('Y-m-t',  strtotime("-$i months"));
        $month_label = wcc_date('M Y', strtotime($first_day));

        $s = $summary($first_day, $last_day);

        /* the month's weeks that saw a closed ticket (ISO week/year, so December -> January is handled), each the
           engine's summary over that week's days inside this month */
        $weeks = [];
        $weeksOf->execute([$first_day, $last_day]);
        foreach ($weeksOf->fetchAll(PDO::FETCH_COLUMN) as $day) {
            $t = strtotime((string)$day);
            $weeks[date('o', $t) . '-' . date('W', $t)] = [(int)date('o', $t), (int)date('W', $t)];
        }
        ksort($weeks);
        $weekly_processed = [];
        foreach ($weeks as [$yr, $wk]) {
            $dto = new DateTime(); $dto->setISODate($yr, $wk);
            $ws = max($dto->format('Y-m-d'), $first_day); $dto->modify('+6 days'); $we = min($dto->format('Y-m-d'), $last_day);
            $w = $summary($ws, $we);
            $weekly_processed[] = [
                'week'     => 'Week ' . sprintf('%02d', $wk),
                'failures' => $w['failures'],
                'mttd'     => $w['mtta'],   // response (MTTA)
                'mttr'     => $w['mttr'],
                'mdt'      => $w['mdt'],
                'mtbf'     => $hours($w['mtbf']),
            ];
        }

        $raw_months[] = [
            'month'      => $month_label,
            'real_mttd'  => $s['mtta'],   // response (MTTA)
            'real_mttr'  => $s['mttr'],   // elapsed repair
            'real_mdt'   => $s['mdt'],
            'real_mtbf'  => $hours($s['mtbf']),
            'failures'   => $s['failures'],
            'total_mttd' => $s['mtta'] * $s['mtta_count'],   /* OP-71: MTTA leaves backfills out */
            'count_mttd' => $s['mtta_count'],
            'total_mttr' => $s['mttr'] * $s['count'],
            'count_mttr' => $s['count'],
            'uptime_hours' => $s['uptime'] / 60,
            'weekly_processed' => $weekly_processed,
        ];
    }

    // 3. Twelve display months, with static or 3-month rolling targets.
    for ($m = 3; $m <= 14; $m++) {
        $r = $raw_months[$m];

        $calc_target_mttd = $target_mttd;
        $calc_target_mttr = $target_mttr;
        $calc_target_mtbf = $target_mtbf;

        if ($target_calc_mode === 'dynamic') {
            $sum_c_mttd = $raw_months[$m-1]['count_mttd'] + $raw_months[$m-2]['count_mttd'] + $raw_months[$m-3]['count_mttd'];
            $sum_t_mttd = $raw_months[$m-1]['total_mttd'] + $raw_months[$m-2]['total_mttd'] + $raw_months[$m-3]['total_mttd'];
            $sum_c_mttr = $raw_months[$m-1]['count_mttr'] + $raw_months[$m-2]['count_mttr'] + $raw_months[$m-3]['count_mttr'];
            $sum_t_mttr = $raw_months[$m-1]['total_mttr'] + $raw_months[$m-2]['total_mttr'] + $raw_months[$m-3]['total_mttr'];
            $sum_fail   = $raw_months[$m-1]['failures'] + $raw_months[$m-2]['failures'] + $raw_months[$m-3]['failures'];
            $sum_uptime = $raw_months[$m-1]['uptime_hours'] + $raw_months[$m-2]['uptime_hours'] + $raw_months[$m-3]['uptime_hours'];

            $calc_target_mttd = $sum_c_mttd > 0 ? round($sum_t_mttd / $sum_c_mttd) : $target_mttd;
            $calc_target_mttr = $sum_c_mttr > 0 ? round($sum_t_mttr / $sum_c_mttr) : $target_mttr;
            // Uptime ÷ failures, matching the real MTBF definition. Falls back to the
            // static target on a quiet window rather than spiking.
            $calc_target_mtbf = $sum_fail > 0 ? round($sum_uptime / $sum_fail, 1) : $target_mtbf;
        }

        $months_data[] = [
            'month'       => $r['month'],
            'real_mttd'   => $r['real_mttd'],
            'real_mttr'   => $r['real_mttr'],
            'real_mdt'    => $r['real_mdt'],
            'real_mtbf'   => $r['real_mtbf'],
            'failures'    => $r['failures'],
            'target_mttd' => $calc_target_mttd,
            'target_mttr' => $calc_target_mttr,
            'target_mtbf' => $calc_target_mtbf,
        ];
        $weekly_data[$r['month']] = $r['weekly_processed'];
    }

    echo json_encode([
        'status' => 'success',
        'data' => [
            'monthly' => $months_data,
            'weekly'  => $weekly_data,
            'targets' => ['mttd' => $target_mttd, 'mttr' => $target_mttr, 'mtbf' => $target_mtbf],
        ],
    ]);

} catch (Exception $e) {
    error_log('[WCC get_historical_kpis] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.msg.could_not_load_kpi_history')]);
}
