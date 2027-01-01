<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_work_orders');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

/* OP-89 (David, 2026-10-21): PM work orders are generated once a day by scripts/pm_run.php (a scheduled task), and
   on demand here - "Generate due PM work orders", for manage_work_orders, the permission that works the orders it
   makes. Both go through wcc_pm_run_recorded(): one run at a time, recorded, audited. Every reader of this page sees
   when it last ran, so a task that stopped running shows. */
require_once __DIR__ . '/../inc/pm_engine.php';
require_once __DIR__ . '/../inc/pm_order_view.php';   /* OP-106: overlaps */
require_once __DIR__ . '/../inc/pm_plan_view.php';   /* OP-105: planned jobs without an order yet */
$pm_can_run = can('manage_work_orders');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_once __DIR__ . '/../inc/csrf.php';
    wcc_csrf_require();
    if (($_POST['action'] ?? '') === 'overlap') {   /* the planner decides one case */
        require_perm('manage_pm');
        try {
            $_SESSION['pm_overlap_result'] = wcc_pm_overlap_post($pdo, $_POST, (int)($_SESSION['user_id'] ?? 0));
        } catch (PDOException $e) {
            error_log('[WCC pm_calendar] overlap: ' . $e->getMessage());
            $_SESSION['pm_overlap_result'] = ['err', __('pm_levels.err_failed')];
        }
    } else {
        require_perm('manage_work_orders');
    }
    if (($_POST['action'] ?? '') === 'pm_run') {
        $r = wcc_pm_run_recorded($pdo, 'button', (int)($_SESSION['user_id'] ?? 0));
        $_SESSION['pm_run_result'] = !empty($r['busy']) ? ['kind' => 'busy']
            : ($r['ok'] ? ['kind' => 'done', 'created' => $r['created'], 'skipped' => $r['skipped']] : ['kind' => 'error']);
    }
    $back = [];
    foreach (['month', 'year'] as $k) {
        if (is_string($_POST[$k] ?? null) && ctype_digit($_POST[$k])) { $back[$k] = $_POST[$k]; }
    }
    header('Location: /_maint/pm_calendar.php' . ($back !== [] ? '?' . http_build_query($back) : '') . (($_POST['action'] ?? '') === 'overlap' ? '#pmOverlaps' : ''), true, 303);
    exit;
}
$pm_overlap_result = is_array($_SESSION['pm_overlap_result'] ?? null) ? $_SESSION['pm_overlap_result'] : null;
unset($_SESSION['pm_overlap_result']);
$pm_run_result = is_array($_SESSION['pm_run_result'] ?? null) ? $_SESSION['pm_run_result'] : null;
unset($_SESSION['pm_run_result']);
/* which parts did not leave the shelf as entered when a work order was completed, carried over the redirect once */
$wo_parts_notice = isset($_SESSION['wcc_wo_parts_notice']) ? (string)$_SESSION['wcc_wo_parts_notice'] : null;
unset($_SESSION['wcc_wo_parts_notice']);
$pm_last = wcc_pm_last_run($pdo);
$pm_last_by = '';
if ($pm_last !== null && $pm_last['actor'] !== null) {
    $stBy = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users WHERE user_id = ?");
    $stBy->execute([$pm_last['actor']]);
    $pm_last_by = (string)($stBy->fetchColumn() ?: '');
}
$pm_due_now = 0;
try {
    $pm_due_now = count(wcc_pm_due($pdo));
} catch (Throwable $e) {
    error_log('[WCC pm_calendar] due count: ' . $e->getMessage());
}
/* the daily task has not been heard from for over a day and a half: say so, it has probably stopped */
$pm_last_stale = $pm_last !== null && (int)$pdo->query("SELECT TIMESTAMPDIFF(HOUR, " . $pdo->quote($pm_last['at']) . ", NOW())")->fetchColumn() >= 36;

try {
    // Setup Calendar Grid (Current Month)
    /* A real month and year, else the current ones: a non-numeric ?month= used to reach mktime() and
       throw, and a cast alone turned it into month 0 - December of the year before, with a "previous"
       link to month -1. */
    $int_in = static function (string $key, int $lo, int $hi, int $fallback): int {
        $v = $_GET[$key] ?? null;
        if (!is_string($v) || preg_match('/^\s*\d{1,4}\s*$/', $v) !== 1) { return $fallback; }
        $n = (int)$v;                          /* decimal: "07" is July, "010" is not octal 8 */
        return ($n >= $lo && $n <= $hi) ? $n : $fallback;
    };
    $month = $int_in('month', 1, 12, (int)date('n'));
    $year = $int_in('year', 1970, 2999, (int)date('Y'));

    $first_day = mktime(0,0,0,$month,1,$year);
    $days_in_month = date('t', $first_day);
    $day_of_week = date('w', $first_day); // 0=Sun, 6=Sat

    $prev_month = $month - 1;
    $prev_year = $year;
    if($prev_month == 0) { $prev_month = 12; $prev_year--; }

    $next_month = $month + 1;
    $next_year = $year;
    if($next_month == 13) { $next_month = 1; $next_year++; }

    // The year's orders: the month is drawn, the year is counted
    $stmt = $pdo->prepare('SELECT wo_id, title, status, scheduled_date, covered_by_wo_id FROM work_orders WHERE scheduled_date BETWEEN ? AND ? AND deleted_at IS NULL ORDER BY scheduled_date ASC');
    $stmt->execute([$year . '-01-01', $year . '-12-31']);
    $wos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $overlaps = wcc_pm_overlap_list($pdo, sprintf('%04d-%02d-01', $year, $month), sprintf('%04d-%02d-%02d', $year, $month, (int)$days_in_month));

    /* OP-105: the same list as the year view; an order brings its plan entry along, so that a planner can move it here too */
    $plan_levels = wcc_pm_levels($pdo);
    $plan_names = $pdo->query('SELECT equip_id, equip_name FROM equipment')->fetchAll(PDO::FETCH_KEY_PAIR);
    $plan_by_date = [];
    $plan_of_order = [];
    foreach (wcc_pm_plan_items($pdo, sprintf('%04d-%02d-01', $year, $month), sprintf('%04d-%02d-%02d', $year, $month, (int)$days_in_month)) as $i) {
        $data = wcc_pm_plan_chip_data($i, $plan_levels, (string)($plan_names[$i['machine']] ?? __('pm_plan.no_machine')));
        if ($i['wo'] > 0) { $plan_of_order[$i['wo']] = $data; } else { $plan_by_date[$i['date']][] = ['item' => $i, 'data' => $data]; }
    }

    /* OP-57: which production lines run on the days of this month, and which one line, when the reader asks for it */
    $line_days = wcc_line_days($pdo, sprintf('%04d-%02d-01', $year, $month), sprintf('%04d-%02d-%02d', $year, $month, (int)$days_in_month));
    $line_pick = is_string($_GET['line'] ?? null) && isset($line_days['lines'][$_GET['line']]) ? $_GET['line'] : '';
    $line_link = $line_pick !== '' ? '&amp;line=' . rawurlencode($line_pick) : '';

    $events_by_date = [];
    $annual_scheduled = 0;
    $annual_completed = 0;
    $month_scheduled = 0;
    $month_completed = 0;
    $annual_missed = 0;   /* OP-97: Missed is closed and flagged: it counts against the rate, and shows beside it */
    $month_missed = 0;

    $today = new DateTime('today');

    foreach ($wos as $wo) {
        if (!$wo['scheduled_date']) continue;
        
        $date = date('Y-m-d', strtotime((string)$wo['scheduled_date']));
        $wo_month = date('m', strtotime((string)$wo['scheduled_date']));
        $wo_year = date('Y', strtotime((string)$wo['scheduled_date']));
        $is_current_month = ($wo_month == $month && $wo_year == $year);
        $is_current_year  = ((int)$wo_year === $year);

        if (!isset($events_by_date[$date])) {
            $events_by_date[$date] = [];
        }
        
        // Calculate State
        $state = 'empty';
        $status = $wo['status'];
        
        if ($wo['covered_by_wo_id'] !== null) {
            $state = 'covered';   /* OP-106: its work is counted with the higher order, so neither as missed nor twice */
        } elseif ($status === 'Completed') {
            $state = 'completed';
            if ($is_current_year) {
                $annual_completed++;
                $annual_scheduled++;
            }
            if ($is_current_month) {
                $month_completed++;
                $month_scheduled++;
            }
        } elseif ($status === 'Cancelled' || $status === 'Missed') {
            $state = $status === 'Missed' ? 'missed' : 'cancelled';
            if ($is_current_year) {
                $annual_scheduled++;
                if ($status === 'Missed') { $annual_missed++; }
            }
            if ($is_current_month) {
                $month_scheduled++;
                if ($status === 'Missed') { $month_missed++; }
            }
        } else {
            if ($is_current_year) {
                $annual_scheduled++;
            }
            if ($is_current_month) {
                $month_scheduled++;
            }
            
            $scheduled_dt = new DateTime($date);
            $diff_days = (int)$today->diff($scheduled_dt)->format('%R%a'); // + is future, - is past
            
            if ($diff_days > 2 && $diff_days <= 7) {
                $state = 'upcoming_7';
            } elseif ($diff_days > 0 && $diff_days <= 2) {
                $state = 'upcoming_2';
            } elseif ($diff_days === 0) {
                $state = 'today';
            } elseif ($diff_days === -1 || $diff_days === -2) {
                $state = 'overdue_1';
            } elseif ($diff_days <= -3) {
                $state = 'overdue_3';
            } else {
                $state = 'upcoming_far';
            }
        }
        
        $wo['glow_state'] = $state;
        $wo['plan'] = $plan_of_order[(int)$wo['wo_id']] ?? null;
        $events_by_date[$date][] = $wo;
    }
    
    /* A rate over nothing is not a rate. With no work order scheduled both bars read "100%" (UX walkthrough
       2026-10-15) - an empty plan looked fully done. null renders as "No PMs scheduled". */
    $annual_pct = $annual_scheduled > 0 ? (int)round(($annual_completed / $annual_scheduled) * 100) : null;
    $month_pct = $month_scheduled > 0 ? (int)round(($month_completed / $month_scheduled) * 100) : null;

    /* the empty states below say where PM work comes from: are there schedules at all, and may this reader
       open the Admin Panel, where PM setup is a tile */
    $pm_schedule_count = (int)$pdo->query("SELECT COUNT(*) FROM pm_schedules WHERE active = 1")->fetchColumn();
    $month_wo_count = 0;
    foreach ($events_by_date as $d => $evs) {
        if (strncmp((string)$d, sprintf('%04d-%02d-', $year, $month), 8) === 0) { $month_wo_count += count($evs); }
    }
    $can_admin_panel = wcc_admin_panel_opens();

    // Trailing-30-day operations snapshot from the single KPI engine (matches the dashboard).
    require_once __DIR__ . '/../inc/kpi.php';
    $op_kpis = wcc_kpi_glance($pdo);
    $op_machines = (int)($op_kpis['machines'] ?? 0);   /* the fleet the engine measured, not a count of its own */

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
$page_title = __('pm.title');
$extra_css = [wcc_asset('/css/pm-levels.css'), wcc_asset('/css/pm-plan.css')];
$extra_head = '<script src="' . htmlspecialchars(wcc_asset('/js/pm-plan.js'), ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .calendar-container {
            background: var(--panel-bg);
            border: 1px solid var(--panel-border);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.3);
            margin-bottom: 20px;
        }
        .cal-header {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 20px;
        }
        .cal-header h2 { margin: 0; color: var(--text-accent); }
        .cal-grid {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 10px;
        }
        .cal-day-header {
            text-align: center; font-weight: bold; color: var(--text-secondary);
            padding: 10px 0;
        }
        .cal-box {
            background: rgba(0,0,0,0.2);
            border: 1px solid rgba(255,255,255,0.05);
            border-radius: 8px;
            height: 120px;
            padding: 10px;
            position: relative;
            transition: transform 0.2s, box-shadow 0.2s;
            cursor: pointer;
            display: flex;
            flex-direction: column;
        }
        .cal-box:hover {
            transform: scale(1.02);
            z-index: 10;
        }
        .cal-date {
            position: absolute; top: 8px; right: 8px;
            font-size: 0.85em; color: var(--text-secondary); font-weight: bold;
            z-index: 2;
        }
        
        .cal-events {
            margin-top: 15px;
            flex-grow: 1;
            overflow-y: auto;
            padding-right: 4px;
        }
        
        .cal-events::-webkit-scrollbar { width: 4px; }
        .cal-events::-webkit-scrollbar-track { background: rgba(0,0,0,0.1); border-radius: 2px; }
        .cal-events::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.2); border-radius: 2px; }
        .cal-events::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.4); }
        
        .wo-event {
            margin-bottom: 6px;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 0.75em;
            font-weight: bold;
            color: white;
            text-shadow: 0 1px 3px rgba(0,0,0,0.8);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }

        /* --- LED GLOW STATES --- */
        .cal-box.empty-day {
            box-shadow: inset 0 0 10px rgba(56, 189, 248, 0.1);
            border: 1px solid rgba(56, 189, 248, 0.2);
        }

        .cal-box.muted-day {
            background: rgba(0,0,0,0.1);
            border: 1px dashed rgba(255,255,255,0.05);
            cursor: default;
        }
        .cal-box.muted-day:hover { transform: none; z-index: 1; }
        .cal-box.muted-day .cal-date { color: rgba(255,255,255,0.15); }
        
        .state-upcoming_far { background: var(--indigo-800); box-shadow: 0 0 10px rgba(30, 58, 138, 0.5); }
        .state-upcoming_7 { background: var(--blue-500); box-shadow: 0 0 12px rgba(59, 130, 246, 0.8); border: 1px solid #60a5fa; } /* Blue Glow */
        .state-upcoming_2 { background: var(--emerald-500); box-shadow: 0 0 15px rgba(16, 185, 129, 0.9); border: 1px solid #34d399; } /* Green Glow */
        .state-today      { background: var(--amber-500); box-shadow: 0 0 20px rgba(234, 179, 8, 1); border: 1px solid #fde047; color: #000; text-shadow:none; } /* Yellow Glow */
        .state-today::before { content: '⏰ '; }
        .state-overdue_1  { background: #f97316; box-shadow: 0 0 18px rgba(249, 115, 22, 0.9); border: 1px solid #fdba74; } /* Orange Glow */
        .state-overdue_1::before, .state-overdue_3::before { content: '⚠️ '; }
        
        @keyframes pulseRed {
            0% { box-shadow: 0 0 15px rgba(220, 38, 38, 0.8); border-color: #f87171; }
            50% { box-shadow: 0 0 30px rgba(220, 38, 38, 1); border-color: #fca5a5; }
            100% { box-shadow: 0 0 15px rgba(220, 38, 38, 0.8); border-color: #f87171; }
        }
        .state-overdue_3  { background: var(--red-700); animation: pulseRed 1.5s infinite; } /* Deep Red Pulsing */

        .state-completed  { background: transparent; border: 1px solid var(--success-border); color: var(--success); box-shadow: inset 0 0 10px rgba(16,185,129,0.2); }
        .state-completed::before { content: '✅ '; }

        .state-cancelled  { background: transparent; border: 1px solid var(--danger-border); color: var(--danger); box-shadow: inset 0 0 10px rgba(239,68,68,0.2); text-decoration: line-through; }
        .state-cancelled::before { content: '❌ '; }

        .state-missed  { background: transparent; border: 1px solid var(--warning); color: var(--warning); }
        .state-missed::before { content: '⚑ '; }
        .pm-missed-count { display: inline-block; margin-top: 6px; font-size: 0.85em; font-weight: 600; color: var(--warning); }

        /* Handheld: calendar grid becomes a vertical agenda — only days with work show */
        @media (max-width: 768px) {
            .cal-grid { grid-template-columns: minmax(0, 1fr); gap: 8px; }
            .cal-day-header { display: none; }
            .cal-box.muted-day { display: none; }
            .cal-box.empty-day { display: none; }
            .cal-box { height: auto; min-height: 64px; }
            .cal-events { max-height: 260px; }
            .cal-header > div { flex-wrap: wrap; gap: 10px; justify-content: center !important; }
        }


        /* Progress Bar */
        .progress-wrapper {
            background: rgba(0,0,0,0.3);
            border-radius: 20px;
            height: 24px;
            width: 100%;
            margin-top: 20px;
            border: 1px solid var(--panel-border);
            overflow: hidden;
            position: relative;
        }
        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #3b82f6, #10b981);
            transition: width 1s cubic-bezier(0.4, 0, 0.2, 1);
            display: flex; align-items: center; justify-content: flex-end;
            padding-right: 10px;
            color: white; font-weight: bold; font-size: 0.8em; text-shadow: 0 1px 2px rgba(0,0,0,0.5);
            box-shadow: 0 0 15px rgba(16,185,129,0.5);
        }

        /* Nothing scheduled: say so instead of a full bar, and say where PM work comes from */
        .progress-none {
            height: 100%; display: flex; align-items: center; padding-inline: 12px;
            color: var(--text-secondary); font-size: 0.8em; font-weight: 600;
        }
        .pm-empty {
            display: flex; flex-wrap: wrap; gap: 6px 12px; align-items: baseline;
            margin: 0 0 16px; padding: 12px 16px; border-radius: 10px;
            background: var(--info-bg, rgba(56, 189, 248, 0.08)); border: 1px solid var(--info-border, rgba(56, 189, 248, 0.3));
            color: var(--text-primary); font-size: 0.92em; line-height: 1.45;
        }
        .pm-empty strong { color: var(--text-accent); }
        .pm-empty a { color: var(--text-accent); font-weight: 600; }
        .pm-chip-caption { margin: 6px 0 0; font-size: 0.78em; color: var(--text-secondary); }
        /* OP-89: when the PM engine last ran, and the manual run */
        .pm-run {
            display: flex; flex-wrap: wrap; gap: 10px 20px; align-items: center; justify-content: space-between;
            background: var(--panel-bg); border: 1px solid var(--border-color, rgba(148,163,184,0.25)); border-radius: 8px;
            padding: 12px 16px; margin-bottom: 16px;
        }
        .pm-run-text { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
        .pm-run-warn { color: var(--warning); font-size: 0.9em; }
        .pm-run-due { color: var(--text-secondary); font-size: 0.85em; }
        .pm-run-form { margin: 0; }
        .pm-run-result { flex-basis: 100%; margin: 0; font-weight: 600; }
        .pm-run-result.is-ok { color: var(--success); }
        .pm-run-result.is-err { color: var(--danger); }

        /* Day Details Modal */
        #dayDataArea {
            margin-top: 20px;
            padding: 20px;
            background: rgba(0,0,0,0.2);
            border-radius: 12px;
            border: 1px solid var(--panel-border);
            display: none;
        }
        .wo-card {
            background: var(--panel-bg);
            border-left: 4px solid var(--text-accent);
            padding: 15px; margin-bottom: 10px; border-radius: 8px;
            display: flex; justify-content: space-between; align-items: center;
        }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
    <main class="dashboard-container">
        <div class="page-header">
            <h1>🗓️ <?= __e('pm.title') ?></h1>
            <nav class="pmp-switch" aria-label="<?= __e('pm_plan.view') ?>">
                <a class="pill-btn pill-success" aria-current="page" href="/_maint/pm_calendar.php?month=<?= (int)$month ?>&amp;year=<?= (int)$year ?>"><?= __e('pm_plan.month_view') ?></a>
                <a class="pill-btn" id="pmYearView" href="/_maint/pm_plan.php?year=<?= (int)$year ?>"><?= __e('pm_plan.year_view') ?></a>
            </nav>
            <a class="btn" href="/_maint/work_orders.php"><?= __e('pm.list_view') ?></a>
            <?php if (can('manage_pm')): /* OP-67: the PM setup steps, for whoever holds the PM permission */ ?>
            <a class="btn" href="/_eam/setup_vault_pm_actions.php" data-pm-setup-link="1"><?= __e('pm.setup_link') ?></a>
            <?php endif; ?>
        </div>

        <?php if ($wo_parts_notice !== null): ?><div class="wcc-gate-notice is-warn" role="alert" id="wo_parts_notice"><strong><?= __e('wo.parts_notice_title') ?></strong><p dir="auto"><?= htmlspecialchars($wo_parts_notice, ENT_QUOTES, 'UTF-8') ?></p></div><?php endif; ?>

        <section class="pm-run" id="pmRunPanel" aria-label="<?= __e('pm.run.title') ?>">
            <div class="pm-run-text">
                <strong><?= __e('pm.run.title') ?></strong>
                <span id="pmRunLast" data-pm-last="<?= $pm_last === null ? 'never' : ($pm_last['ok'] ? 'ok' : 'failed') ?>"><?php
                    if ($pm_last === null) {
                        echo __e('pm.run.never');
                    } else {
                        $when = wcc_date('d M Y, H:i', (int)strtotime((string)$pm_last['at']));
                        if (!$pm_last['ok']) {
                            echo __e('pm.run.last_failed', ['when' => $when]);
                        } elseif ($pm_last['source'] === 'button') {
                            echo htmlspecialchars(__n('pm.run.last_button', $pm_last['created'], ['when' => $when, 'name' => $pm_last_by !== '' ? $pm_last_by : '—', 'skipped' => $pm_last['skipped']]), ENT_QUOTES, 'UTF-8');
                        } else {
                            echo htmlspecialchars(__n('pm.run.last_task', $pm_last['created'], ['when' => $when, 'skipped' => $pm_last['skipped']]), ENT_QUOTES, 'UTF-8');
                        }
                    }
                ?></span>
                <?php if ($pm_last === null || $pm_last_stale): ?>
                    <span class="pm-run-warn" role="status"><?= $pm_last === null ? __e('pm.run.never_hint') : __e('pm.run.stale') ?></span>
                <?php endif; ?>
                <span class="pm-run-due" id="pmRunDue"><?= htmlspecialchars(__n('pm.run.due_now', $pm_due_now), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <?php if ($pm_can_run): ?>
            <form method="post" action="/_maint/pm_calendar.php" class="pm-run-form" id="pmRunForm">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="pm_run">
                <input type="hidden" name="month" value="<?= (int)$month ?>">
                <input type="hidden" name="year" value="<?= (int)$year ?>">
                <button type="submit" class="btn btn-primary" id="pmRunBtn"><?= __e('pm.run.button') ?></button>
            </form>
            <?php endif; ?>
            <?php if ($pm_run_result !== null): ?>
            <p class="pm-run-result is-<?= $pm_run_result['kind'] === 'done' ? 'ok' : 'err' ?>" id="pmRunResult" role="status"><?php
                if ($pm_run_result['kind'] === 'done' && (int)$pm_run_result['created'] === 0 && (int)$pm_run_result['skipped'] === 0) {
                    echo __e('pm.run.nothing_due');
                } elseif ($pm_run_result['kind'] === 'done') {
                    echo htmlspecialchars((int)$pm_run_result['created'] === 0
                        ? __n('pm.run.done_none', (int)$pm_run_result['skipped'])
                        : __n('pm.run.done', (int)$pm_run_result['created'], ['skipped' => (int)$pm_run_result['skipped']]), ENT_QUOTES, 'UTF-8');
                } else {
                    echo $pm_run_result['kind'] === 'busy' ? __e('pm.run.busy') : __e('pm.run.error');
                }
            ?></p>
            <?php endif; ?>
        </section>

        <div class="calendar-container">
            <div class="cal-header" data-cn="<?= WCC_CN ?>" data-css="flex-direction: column; align-items: stretch; margin-bottom: 20px;">
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center;">
                    <a href="?month=<?= htmlspecialchars((string)($prev_month), ENT_QUOTES, 'UTF-8') ?>&year=<?= htmlspecialchars((string)($prev_year), ENT_QUOTES, 'UTF-8') ?><?= $line_link ?>" class="nav-btn">◀ <?= __e('common.prev') ?></a>
                    <div data-cn="<?= WCC_CN ?>" data-css="text-align: center;">
                        <h2 data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 8px;"><?= wcc_date('F Y', mktime(0,0,0,$month,1,$year)) ?></h2>
                        <span data-cn="<?= WCC_CN ?>" data-css="display: inline-flex; gap: 15px; justify-content: center; flex-wrap: wrap;">
                            <span data-cn="<?= WCC_CN ?>" data-css="background: var(--success-bg); border: 1px solid var(--success-border); padding: 4px 10px; border-radius: var(--radius-sm); color: var(--success); font-size: var(--fs-sm); font-weight: bold;"
                                  title="<?= $op_kpis['mtbf'] === null ? htmlspecialchars(__n('health.mtbf_title', 0, ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to']]), ENT_QUOTES, 'UTF-8') : __e('pm.mtbf_chip_title', ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to'], 'machines' => $op_machines, 'failures' => (int)$op_kpis['failures']]) ?>">
                                🛡️ <?= __e('pm.plant_mtbf') ?> <strong id="pmMtbfChip"><?= $op_kpis['mtbf'] === null ? '—' : htmlspecialchars(number_format((float)$op_kpis['mtbf'], 1, '.', "\u{202F}"), ENT_QUOTES, 'UTF-8') . ' h' ?></strong>
                            </span>
                            <span data-cn="<?= WCC_CN ?>" data-css="background: var(--warning-bg); border: 1px solid var(--warning-border); padding: 4px 10px; border-radius: var(--radius-sm); color: var(--warning); font-size: var(--fs-sm); font-weight: bold;"
                                  title="<?= __e('pm.labour_chip_title', ['from' => (string)$op_kpis['from'], 'to' => (string)$op_kpis['to']]) ?>">
                                🔧 <?= __e('pm.repair_labour') ?> <strong><?= htmlspecialchars((string)($op_kpis['labour']), ENT_QUOTES, 'UTF-8') ?>m</strong>
                            </span>
                        </span>
                        <p class="pm-chip-caption" id="pmChipCaption"><?= htmlspecialchars(__n('pm.chips_caption', (int)$op_kpis['failures'], ['month' => wcc_date('F Y', (int)strtotime((string)$op_kpis['from'])), 'machines' => $op_machines]), ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <a href="?month=<?= htmlspecialchars((string)($next_month), ENT_QUOTES, 'UTF-8') ?>&year=<?= htmlspecialchars((string)($next_year), ENT_QUOTES, 'UTF-8') ?><?= $line_link ?>" class="nav-btn"><?= __e('common.next') ?> ▶</a>
                </div>
            </div>

            <?php if ($month_wo_count === 0 && $plan_by_date === []): ?>
            <div class="pm-empty" id="pmEmptyState" role="status">
                <strong><?= __e('pm.empty_month', ['month' => wcc_date('F Y', mktime(0, 0, 0, $month, 1, $year))]) ?></strong>
                <?php if ($pm_schedule_count === 0): ?>
                    <span><?= __e('pm.empty_no_schedules') ?> <?= __e('pm.how_schedules_are_created') ?></span>
                <?php else: ?>
                    <span><?= htmlspecialchars(__n('pm.empty_has_schedules', $pm_schedule_count), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                <?php if ($can_admin_panel): ?>
                    <a href="/_mgmt/admin_panel.php"><?= __e('pm.empty_open_admin') ?></a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($line_days['lines'] !== []): ?>
            <form method="get" action="/_maint/pm_calendar.php" class="pml-pick" id="pmLinePick">
                <input type="hidden" name="month" value="<?= (int)$month ?>"><input type="hidden" name="year" value="<?= (int)$year ?>">
                <label><?= __e('pm_lines.pick') ?><select name="line"><option value=""><?= __e('pm_lines.all') ?></option><?php foreach ($line_days['lines'] as $lid => $l): ?><option value="<?= htmlspecialchars((string)$lid, ENT_QUOTES, 'UTF-8') ?>"<?= (string)$lid === $line_pick ? ' selected' : '' ?>><?= htmlspecialchars((string)$l['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
                <button type="submit" class="pill-btn"><?= __e('pm_plan.show') ?></button>
                <p><?= __e($line_days['known'] === [] ? 'pm_lines.none_known' : 'pm_lines.note') ?></p>
            </form>
            <?php endif; ?>
            <div class="cal-grid">
                <div class="cal-day-header"><?= __e('cal.sun') ?></div><div class="cal-day-header"><?= __e('cal.mon') ?></div><div class="cal-day-header"><?= __e('cal.tue') ?></div>
                <div class="cal-day-header"><?= __e('cal.wed') ?></div><div class="cal-day-header"><?= __e('cal.thu') ?></div><div class="cal-day-header"><?= __e('cal.fri') ?></div><div class="cal-day-header"><?= __e('cal.sat') ?></div>
                
                <?php
                // Pad empty cells before the 1st
                $days_in_prev_month = date('t', mktime(0,0,0,$month-1, 1, $year));
                for ($i = 0; $i < $day_of_week; $i++) { 
                    $prev_day = $days_in_prev_month - ($day_of_week - 1 - $i);
                    echo "<div class='cal-box muted-day'><div class='cal-date'>$prev_day</div></div>"; 
                }

                for ($day = 1; $day <= $days_in_month; $day++) {
                    $current_date = sprintf("%04d-%02d-%02d", $year, $month, $day);
                    $events = $events_by_date[$current_date] ?? [];
                    $planned = $plan_by_date[$current_date] ?? [];
                    $is_empty = empty($events) && $planned === [];
                    
                    $production = wcc_line_day_badge($line_days, $current_date, $line_pick);
                    /* a phone lists only days with something on them: with one line picked, its production is something */
                    $box_class = $is_empty && ($line_pick === '' || $production === '') ? 'cal-box empty-day' : 'cal-box';
                    if ($current_date === date('Y-m-d')) $box_class .= ' current-day'; // could style today's box specifically
                    
                    echo "<div class='$box_class' data-cn='{$GLOBALS['WCC_CN']}' data-on-click='showDayData(\"$current_date\", event)'>";
                    echo "<div class='cal-date'>$day</div>", $production;
                    
                    echo "<div class='cal-events'>";
                    foreach ($events as $ev) {
                        $st = $ev['glow_state'];
                        $evTitle = (string)$ev['title'] . ($st === 'covered' ? ' - ' . __('pm_overlap.covered_title', ['wo' => wcc_wo_label($ev['covered_by_wo_id'])]) : '');
                        echo "<div class='wo-event state-" . htmlspecialchars((string)$st, ENT_QUOTES, 'UTF-8') . "' title='" . htmlspecialchars($evTitle, ENT_QUOTES, 'UTF-8') . "'>"
                           . __e('pm.wo_number', ['id' => (int)$ev['wo_id']]) . "</div>";
                    }
                    foreach ($planned as $p) { echo wcc_pm_plan_chip($p['item'], $plan_levels, $p['data']['machine'], true); }
                    echo "</div>";
                    
                    echo "</div>";
                }

                // Pad empty cells at the end to finish the grid
                $total_cells = $day_of_week + $days_in_month;
                $remaining_cells = (7 - ($total_cells % 7)) % 7;
                // If it ends exactly on Saturday, we might want to ensure at least 5 rows (35 days) or 6 rows (42 days) so height is consistent?
                // Actually, standard is to fill up to 35 or 42 based on total. Let's just fill the last row.
                for ($i = 1; $i <= $remaining_cells; $i++) {
                    echo "<div class='cal-box muted-day'><div class='cal-date'>$i</div></div>";
                }
                ?>
            </div>

            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 20px; margin-top: 20px;">
                <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                    <div data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); font-weight: bold; font-size: 0.85em; margin-bottom: 5px; text-transform: uppercase;"><?= __e('pm.annual_rate') ?></div>
                    <div class="progress-wrapper" data-cn="<?= WCC_CN ?>" data-css="margin-top: 0;" title="<?= __e('pm.annual_rate_title') ?>">
                        <?php if ($annual_pct === null): ?>
                        <div class="progress-none" id="pmAnnualRate"><?= __e('pm.no_pms_scheduled') ?></div>
                        <?php else: ?>
                        <div class="progress-fill" id="pmAnnualRate" data-cn="<?= WCC_CN ?>" data-css="width: <?= htmlspecialchars((string)($annual_pct), ENT_QUOTES, 'UTF-8') ?>%;"><?= htmlspecialchars((string)($annual_pct), ENT_QUOTES, 'UTF-8') ?>%</div>
                        <?php endif; ?>
                    </div>
                    <?php if ($annual_missed > 0): ?><a class="pm-missed-count" id="pmAnnualMissed" href="/_maint/work_orders.php?status=Missed" data-wo-flag="missed">⚑ <?= __e('pm.missed_count', ['n' => $annual_missed]) ?></a><?php endif; ?>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="flex: 1;">
                    <div data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); font-weight: bold; font-size: 0.85em; margin-bottom: 5px; text-transform: uppercase;"><?= __e('pm.month_rate', ['month' => wcc_date('F', mktime(0, 0, 0, $month, 1, $year))]) ?></div>
                    <div class="progress-wrapper" data-cn="<?= WCC_CN ?>" data-css="margin-top: 0;" title="<?= __e('pm.month_rate_title') ?>">
                        <?php if ($month_pct === null): ?>
                        <div class="progress-none" id="pmMonthRate"><?= __e('pm.no_pms_scheduled') ?></div>
                        <?php else: ?>
                        <div class="progress-fill" id="pmMonthRate" data-cn="<?= WCC_CN ?>" data-css="width: <?= htmlspecialchars((string)($month_pct), ENT_QUOTES, 'UTF-8') ?>%;"><?= htmlspecialchars((string)($month_pct), ENT_QUOTES, 'UTF-8') ?>%</div>
                        <?php endif; ?>
                    </div>
                    <?php if ($month_missed > 0): ?><a class="pm-missed-count" id="pmMonthMissed" href="/_maint/work_orders.php?status=Missed" data-wo-flag="missed">⚑ <?= __e('pm.missed_count', ['n' => $month_missed]) ?></a><?php endif; ?>
                </div>
            </div>

            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-wrap: wrap; gap: 20px; margin-top: 25px; padding: 15px 25px; background: rgba(0,0,0,0.2); border-radius: 12px; border: 1px solid rgba(255,255,255,0.05); justify-content: center; box-shadow: inset 0 2px 10px rgba(0,0,0,0.2);">
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: var(--indigo-800); box-shadow: 0 0 10px rgba(30, 58, 138, 0.5);"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.upcoming_far') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: #3b82f6; box-shadow: 0 0 12px rgba(59, 130, 246, 0.8);"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.upcoming_gt7') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: #10b981; box-shadow: 0 0 15px rgba(16, 185, 129, 0.9);"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.upcoming_lt7') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: #eab308; box-shadow: 0 0 20px rgba(234, 179, 8, 1);"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.scheduled_today') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: #f97316; box-shadow: 0 0 18px rgba(249, 115, 22, 0.9);"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.overdue_1_2') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="width: 16px; height: 16px; border-radius: 50%; background: #b91c1c; animation: pulseRed 1.5s infinite;"></div>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm.overdue_3plus') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 8px;">
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 1.2em; line-height: 16px; color: #10b981; text-shadow: 0 0 10px rgba(16,185,129,0.5);">✅</span>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('common.completed') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 8px;">
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 1.2em; line-height: 16px; color: #ef4444; text-shadow: 0 0 10px rgba(239,68,68,0.5);">❌</span>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('common.cancelled') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 8px;">
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 1.2em; line-height: 16px; color: var(--warning);">⚑</span>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('common.missed') ?></span>
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 8px;">
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 1.2em; line-height: 16px; color: var(--text-secondary);">↗</span>
                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 0.9em; font-weight: 600; color: var(--text-primary);"><?= __e('pm_overlap.legend') ?></span>
                </div>
            </div>
            <p class="pmp-legend"><?php foreach (['planned', 'covered', 'skipped', 'late'] as $s): ?><span class="pmp-key is-<?= $s ?>"><span aria-hidden="true"><?= WCC_PM_PLAN_STATES[$s] ?></span> <?= htmlspecialchars(wcc_pm_plan_state_name($s), ENT_QUOTES, 'UTF-8') ?></span> <?php endforeach; ?><span><?= __e('pm_plan.no_order_yet') ?></span></p>
            <?php if ($overlaps !== [] || $pm_overlap_result !== null): ?>
            <section class="pm-ovs" id="pmOverlaps" aria-labelledby="pmOverlapsTitle">
                <h2 id="pmOverlapsTitle"><?= __e('pm_overlap.title') ?></h2>
                <p><?= __e(can('manage_pm') ? 'pm_overlap.intro_planner' : 'pm_overlap.intro') ?></p>
                <?php if ($pm_overlap_result !== null): ?><p class="pm-run-result is-<?= $pm_overlap_result[0] === 'ok' ? 'ok' : 'err' ?>" id="pmOverlapResult" role="status"><?= htmlspecialchars((string)$pm_overlap_result[1], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
                <?= wcc_pm_overlap_table($overlaps, can('manage_pm'), '/_maint/pm_calendar.php', ['month' => $month, 'year' => $year]) ?>
            </section>
            <?php endif; ?>
        </div>

        <div id="dayDataArea">
            <h3 id="dayTitle" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin-top: 0;"></h3>
            <div id="dayContent"></div>
        </div>
        <?= wcc_pm_plan_dialog(can('manage_pm'), $today->format('Y-m-d'), wcc_line_days_ahead_json($pdo, $today->format('Y-m-d'))) ?>
    </main>

    <!-- WO JSON DATA FOR JS -->
    <script nonce="<?= WCC_CN ?>">
        const eventsData = <?= json_encode($events_by_date, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const plannedData = <?= json_encode(array_map(static fn(array $d): array => array_column($d, 'data'), $plan_by_date) ?: new stdClass(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        const lineDays = <?= wcc_line_days_json($line_days) ?>;

        /* OP-57: which lines run on the day, and which have no production */
        function showProduction(content, dateStr) {
            const day = lineDays.days[dateStr];
            if (!day) { return; }
            const box = document.createElement('div');
            box.className = 'pml-lists'; box.id = 'dayProduction';
            const list = (key, cls, items) => {
                if (items.length === 0) { return; }
                const h = document.createElement('h4'); h.textContent = t(key); box.appendChild(h);
                const ul = document.createElement('ul'); ul.className = cls; box.appendChild(ul);
                items.forEach((i) => {
                    const li = document.createElement('li'); li.dir = 'auto'; li.textContent = lineDays.names[Array.isArray(i) ? i[0] : i];
                    if (Array.isArray(i)) { const s = document.createElement('small'); s.textContent = ' ' + i[1]; li.appendChild(s); }
                    ul.appendChild(li);
                });
            };
            list('pm_lines.free', 'is-free', day.free);
            list('pm_lines.run', 'is-run', day.run);
            content.appendChild(box);
        }

        /* OP-105: the button that opens the plan's window for one job (js/pm-plan.js) */
        function planButton(j, label) {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'nav-btn'; b.dataset.j = JSON.stringify(j); b.textContent = label;
            return b;
        }

        function showDayData(dateStr, e) {
            if (e && e.target.closest('.pmp-chip')) { return; }
            const area = document.getElementById('dayDataArea');
            const title = document.getElementById('dayTitle');
            const content = document.getElementById('dayContent');
            
            area.style.display = 'block';
            title.innerText = (typeof t === 'function' ? t('pm.day_title', {date: dateStr}) : ('Scheduled Maintenance for ' + dateStr));
            content.innerHTML = '';

            const dayEvents = eventsData[dateStr] || [];
            const dayPlanned = plannedData[dateStr] || [];
            if (dayEvents.length === 0 && dayPlanned.length === 0) {
                content.innerHTML = '<p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">' + (typeof t === 'function' ? t('pm.no_wo_day') : 'No Work Orders scheduled for this day.') + '</p>';
                showProduction(content, dateStr);
                area.scrollIntoView({behavior: "smooth", block: "start"});
                return;
            }

            dayEvents.forEach(ev => {
                let statusColor = ev.status === 'Completed' ? 'var(--success)' : (ev.status === 'Cancelled' ? 'var(--danger)' : 'var(--warning)');
                let card = document.createElement('div');
                card.className = 'wo-card';
                const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                const woId = parseInt(ev.wo_id, 10) || 0;
                const statusLbl = (typeof t === 'function' ? t('common.status') : 'Status');
                const openLbl = (typeof t === 'function' ? t('pm.open_takeover') : 'Open / Takeover');
                const coveredBy = parseInt(ev.covered_by_wo_id, 10) || 0;
                const statusText = coveredBy ? t('pm_overlap.covered_title', { wo: 'WO-' + coveredBy }) : ev.status;
                if (coveredBy) statusColor = 'var(--text-secondary)';
                card.innerHTML = `
                    <div>
                        <h4 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 5px 0; color:var(--text-primary);">WO #${woId} - ${esc(ev.title)}</h4>
                        <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary);">${esc(statusLbl)}: <strong data-cn="<?= WCC_CN ?>" data-css="color:${statusColor}">${esc(statusText)}</strong></span>
                    </div>
                    <div>
                        <?php if (wcc_wo_can_open()): ?><button class="nav-btn primary" data-cn="<?= WCC_CN ?>" data-on-click="window.location.href='/_maint/wo_takeover.php?wo_id=${woId}'">${esc(openLbl)}</button><?php endif; ?>

                    </div>
                `;
                if (ev.plan && ev.plan.may) { card.lastElementChild.appendChild(planButton(ev.plan, t('pm_plan.change'))); }
                content.appendChild(card);
            });
            dayPlanned.forEach(j => {
                const card = document.createElement('div');
                const text = document.createElement('div');
                const head = document.createElement('h4');
                const state = document.createElement('span');
                card.className = 'wo-card';
                head.dir = 'auto'; head.className = 'pmp-day-head'; head.textContent = j.machine + ' - ' + j.title;
                state.textContent = j.sign + ' ' + j.state;
                text.append(head, state);
                card.append(text, planButton(j, t('pm_plan.details')));
                content.appendChild(card);
            });
            
            showProduction(content, dateStr);
            // Scroll to the data area smoothly
            area.scrollIntoView({behavior: "smooth", block: "start"});
        }

        <?php $woMsg = (string)($_GET['msg'] ?? '');
        if (in_array($woMsg, ['wo_updated', 'wo_completed', 'wo_saved'], true)):
            $woSt = in_array($_GET['st'] ?? '', ['In Progress', 'Missed', 'Cancelled'], true) ? (string)$_GET['st'] : '';
            $woText = $woMsg === 'wo_saved' && $woSt !== '' ? __('wo.saved_as', ['status' => __('wo.status.' . strtolower(str_replace(' ', '_', $woSt)))]) : __($woMsg === 'wo_completed' ? 'wo.completed_ok' : 'wo.updated_ok'); ?>
        window.addEventListener('DOMContentLoaded', () => {
            if (typeof openWccAlert === 'function') {
                openWccAlert(<?= __js('common.success') ?>, <?= json_encode($woText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            }
        });
        <?php endif; ?>
    </script>
</body>
</html>


