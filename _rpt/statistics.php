<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
// ============================================================
// statistics.php — WCC CMMS KPI & Performance Dashboard
// ============================================================
// Industry-standard analytics engine with:
//   - Shift-calendar-aware downtime (2×8hr, Mon–Fri, 06:00–22:00)
//   - Per-asset MTBF with overlapping interval merging
//   - MTTA / MTTR / MDT / Ghost Time calculations (via the single engine, inc/kpi.php)
//   - Technician workload utilization
//   - Raw data ledgers with CSV export
// ============================================================
include __DIR__ . '/../auth.php';
require_perm('view_statistics');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

// ── DATE RANGE FILTER ──────────────────────────────────────────
$start_date = isset($_GET['start_date']) ? $_GET['start_date'] : date('Y-m-d', strtotime('-30 days'));
$end_date   = isset($_GET['end_date'])   ? $_GET['end_date']   : date('Y-m-d');

// ── HARDCODED SHIFT CALENDAR ──────────────────────────────────
// 2 shifts × 8 hours = 16 production hours/day
// Shift window: 06:00 – 22:00, Monday – Friday
$SHIFT_START   = '06:00:00';
$SHIFT_END     = '22:00:00';
$SHIFT_HOURS   = 16; // total per day (2 × 8)
$WORKING_DAYS  = [1, 2, 3, 4, 5]; // ISO: 1=Mon, 5=Fri

$interval_days = max(1, round((strtotime($end_date) - strtotime($start_date)) / 86400) + 1);



// ============================================================
// SHIFT-CALENDAR ENGINE + KPI ENGINE (single source of truth)
// ============================================================
require_once __DIR__ . '/../inc/shift_calendar.php';
require_once __DIR__ . '/../inc/kpi.php';
require_once __DIR__ . '/../inc/techident.php';   /* wcc_resolve_badge_to_name() for the workload cards */

// ============================================================
// DATA FETCH & KPI CALCULATION
// ============================================================
try {
    // Use centralized connection (fixed undefined vars)
    $pdo = get_wcc_db_connection();
    
    // Fetch plant holidays
    $holidays_stmt = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'plant_holidays'");
    $holidays_json = $holidays_stmt->fetchColumn() ?: '[]';
    $plant_holidays = json_decode($holidays_json, true) ?? [];

    $calendar = new ShiftCalendar($SHIFT_START, $SHIFT_END, $WORKING_DAYS, $plant_holidays);

    // The working days that count (OP-98 B): no plant holiday, no day still to come. Capacity follows the same days.
    $working_day_count = $calendar->countWorkingDays($start_date, $end_date);
    $capacity_minutes_per_tech = $working_day_count * 8 * 60; // Single 8hr shift per tech

    // ── 1. CLOSED TICKETS with aggregated action data ──────────
    $stmt = $pdo->prepare("
        SELECT t.ticket_id, t.equip_id, t.report_date, t.report_time,
               t.fault_desc, t.priority, t.announced_by, t.pic, t.closed_by, t.event_class, t.closed_at, " . wcc_kpi_sql_machine_check('t.ticket_id') . ",
               e.equip_name, w.name AS workshop_name,
               MIN(a.action_start) AS first_action,
               MAX(a.action_end)   AS last_action,
               SUM(TIMESTAMPDIFF(MINUTE, a.action_start, a.action_end)) AS active_labor_minutes
        FROM active_tickets t
        LEFT JOIN equipment e ON t.equip_id = e.equip_id
        LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
        LEFT JOIN ticket_actions a ON t.ticket_id = a.ticket_id
        WHERE t.status = 'CLOSED'
          AND t.report_date >= ? AND t.report_date <= ?
        GROUP BY t.ticket_id
        ORDER BY t.report_date DESC, t.report_time DESC
    ");
    $stmt->execute([$start_date, $end_date]);
    $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── 2. ALL ACTIONS for workload + parts ────────────────────
    $stmtActions = $pdo->prepare("
        SELECT a.*, t.equip_id, t.report_date
        FROM ticket_actions a
        JOIN active_tickets t ON a.ticket_id = t.ticket_id
        WHERE t.status = 'CLOSED'
          AND t.report_date >= ? AND t.report_date <= ?
        ORDER BY a.action_start ASC
    ");
    $stmtActions->execute([$start_date, $end_date]);
    $all_actions = $stmtActions->fetchAll(PDO::FETCH_ASSOC);

    // Build lookup: actions by ticket
    $actions_by_ticket = [];
    foreach ($all_actions as $action) {
        $actions_by_ticket[$action['ticket_id']][] = $action;
    }

    // ── ACCUMULATORS ───────────────────────────────────────────
    $total_closed = count($tickets);

    // Which event classes count as a failure (admin-configurable, default failure+induced).
    $failureClasses = wcc_kpi_failure_classes($pdo);

    // Plant-level per-ticket time metrics (only measurable tickets contribute).
    $ticketRows = [];   // one wcc_kpi_ticket_metrics() row per measurable ticket

    // Per-asset reliability inputs.
    $assetData = [];    // equip_id => ['windows'=>[], 'failures'=>int, 'name'=>str, 'rows'=>[]]

    // Workshop & equipment event counts
    $workshop_counts = [];
    $equip_counts    = [];
    $equip_names     = [];

    // Technician workload
    $tech_stats = [];

    // Parts consumption
    $parts_consumed = [];

    // Fault type distribution
    $fault_type_counts = [];

    // ── 3. PROCESS EACH TICKET ─────────────────────────────────
    // All KPI maths live in inc/kpi.php so every page agrees; this loop only
    // feeds tickets through it and buckets the results per asset.
    foreach ($tickets as $t) {
        $equip_id  = $t['equip_id'];
        $equipName = $t['equip_name'] ?? "EQ-{$equip_id}";
        $workshop  = $t['workshop_name'] ?? __('rpt.statistics.unassigned_workshop');

        // Event counts
        $workshop_counts[$workshop] = ($workshop_counts[$workshop] ?? 0) + 1;
        $equip_counts[$equip_id]    = ($equip_counts[$equip_id] ?? 0) + 1;
        $equip_names[$equip_id]     = $equipName;

        /* Fault type: ONE per closed event - the type its last repair action recorded. It was counted
           per action, so one event with two repair actions and a hold read as three faults, the hold
           as "Other"; a hold marker is a pause, not a fault, and is skipped. */
        $eventFault = null;
        foreach (($actions_by_ticket[$t['ticket_id']] ?? []) as $a) {
            if (wcc_kpi_is_hold_marker($a)) continue;
            $ftA = trim((string)($a['fault_type'] ?? ''));
            if ($ftA !== '') $eventFault = $ftA;      /* actions arrive ordered by start: the last one wins */
        }
        $ftKey = $eventFault ?? '';
        $fault_type_counts[$ftKey] = ($fault_type_counts[$ftKey] ?? 0) + 1;

        if (!isset($assetData[$equip_id])) {
            $assetData[$equip_id] = ['windows' => [], 'failures' => 0, 'name' => $equipName, 'rows' => []];
        }

        $metrics = wcc_kpi_ticket_metrics($t, $actions_by_ticket[$t['ticket_id']] ?? [], $calendar);
        $is_fail = wcc_kpi_counts_as_failure($t['event_class'] ?? 'failure', $failureClasses);

        if ($is_fail) {
            $assetData[$equip_id]['failures']++;
        }

        /* Downtime window for this event: the engine's one rule (wcc_kpi_downtime_window) - the span MDT is measured
           over. This page started at the raw report stamp and took any action end, so an event whose first action was
           logged before the report read 0h 12m as MDT and 0h 5m as the same machine's downtime (UX walkthrough
           2026-10-15). Raw stamps; the shift calendar adjusts and merges them per asset below. */
        $win = wcc_kpi_downtime_window($t, $actions_by_ticket[$t['ticket_id']] ?? []);
        if ($win !== null) $assetData[$equip_id]['windows'][] = $win;

        if (!$metrics['measurable']) {
            continue;   // no usable action → not a data point for time metrics
        }

        $metrics['is_failure'] = $is_fail;
        $ticketRows[] = $metrics;
        $assetData[$equip_id]['rows'][] = $metrics;

    }

    // ── 4. TECHNICIAN WORKLOAD & PARTS ─────────────────────────
    /* Workload is the KPI engine's labour, per action: shift-adjusted working minutes on the KPI interval
       rule (wcc_kpi_action_labour). It was wall-clock end - start, so an action left open overnight
       or across a weekend added those hours to the card while the plant Labour above, on the same page,
       did not - the cards never added up to it. A person is their account (tech_user_id) when the row
       carries one, so a renamed or re-badged technician stays one card; older rows fall back to the
       stamped name, resolved from a badge to a name. */
    $tech_people = [];
    try {
        foreach ($pdo->query("SELECT user_id, COALESCE(NULLIF(TRIM(full_name), ''), username) FROM users")->fetchAll(PDO::FETCH_NUM) as [$uid, $un]) {
            $tech_people[(int)$uid] = (string)$un;
        }
    } catch (Throwable $e) { /* names only; the stamped name is shown instead */ }
    foreach ($all_actions as $act) {
        $tech_uid  = (int)($act['tech_user_id'] ?? 0);
        $tech_name = trim($act['tech_name'] ?? '');
        if ($tech_uid <= 0 && $tech_name === '') continue;

        // The KPI engine's interval rule: garbage rows (MySQL zero-dates, unparseable, inverted,
        // pre-epoch) are dropped, so a single bad action can't report 740,000 days of labour.
        $iv = wcc_kpi_action_interval($act);
        if ($iv === null) continue;
        $act_end   = $iv['end'];
        $labor_min = $calendar->getWorkingMinutes($iv['start'], $iv['end']);

        $tech_key = $tech_uid > 0 ? 'u' . $tech_uid : 'n' . mb_strtolower($tech_name);
        if (!isset($tech_stats[$tech_key])) {
            $tech_label = $tech_uid > 0 && isset($tech_people[$tech_uid]) ? $tech_people[$tech_uid] : wcc_resolve_badge_to_name($tech_name);
            $tech_stats[$tech_key] = ['name' => $tech_label, 'labor_minutes' => 0, 'interventions' => 0];
        }
        $tech_stats[$tech_key]['labor_minutes']  += $labor_min;
        /* a hold marker is a zero-minute pause, not an intervention (the fault-type count, the KPI
           engine and the proficiency ladder all skip it the same way) */
        if (!wcc_kpi_is_hold_marker($act)) $tech_stats[$tech_key]['interventions'] += 1;

        // Parts consumption
        $pu = trim($act['parts_used'] ?? '');
        if (!empty($pu) && !in_array(strtolower($pu), ['none', 'n/a', '-', ''])) {
            $parts_consumed[] = [
                'ticket_id' => $act['ticket_id'],
                'equip_id'  => $act['equip_id'],
                'tech_name' => $tech_name,
                'parts_used'=> $pu,
                'date'      => date('Y-m-d', $act_end)
            ];
        }
    }

    // ── 5. PER-ASSET RELIABILITY (via the KPI engine) ──────────
    // Each asset is expected to run the plant shift calendar while it was in service (OP-98 A + B, the engine's rule).
    $service = wcc_kpi_in_service(wcc_kpi_status_rows($pdo), $start_date, $end_date, $calendar);

    $assetMTBF    = []; // equip_id => display row, only assets that had events
    $allAssetRows = []; // equip_id => reliability row for EVERY asset (for the fleet rollup)

    foreach ($assetData as $equip_id => $data) {
        $rel = wcc_kpi_machine_reliability($data['windows'], $service[$equip_id] ?? null, $data['failures'], $calendar);
        $assetAgg = wcc_kpi_aggregate($data['rows']); // per-asset time metrics
        $allAssetRows[$equip_id] = $rel;

        if ($data['failures'] > 0) {
            $assetMTBF[$equip_id] = [
                'name'         => $data['name'],
                'failures'     => $rel['failures'],
                'downtime'     => $rel['downtime'],
                'uptime'       => $rel['uptime'],
                'mtbf'         => $rel['mtbf'],
                'mttr'         => $assetAgg['mttr'],
                'availability' => $rel['availability'],
            ];
        }
    }

    // Fold in every machine that had NO event this period so that Plant MTBF and
    // fleet Availability are measured against the whole plant, not only the
    // troubled machines. A never-failed asset contributes full uptime, zero downtime.
    // The fleet is the engine's (wcc_kpi_in_service): the machines in service in these dates - a machine OFFLINE or
    // retired all through them is left out, its events in the period still count through its tickets.
    $allEquip = wcc_kpi_fleet($pdo);
    foreach ($service as $fleetId => $sv) {
        if (!isset($allAssetRows[$fleetId])) {
            $allAssetRows[$fleetId] = wcc_kpi_machine_reliability([], $sv, 0, $calendar);
        }
    }

    // ── 6. FINAL KPI AGGREGATION ───────────────────────────────
    // Two populations for the time metrics (Q3 toggle): every repaired ticket, and
    // only the failure-classified ones. In the demo everything defaults to 'failure',
    // so the two are identical until tickets are reclassified.
    $agg     = wcc_kpi_aggregate($ticketRows);
    $aggFail = wcc_kpi_aggregate(array_values(array_filter($ticketRows, fn($r) => !empty($r['is_failure']))));

    // A third view of the same rows: only the repairs that were TIMED. Quick Resolve does
    // not time anything - the technician states a duration and the window is counted back
    // from now - so those minutes are an estimate. Averaging them with timed repairs drags
    // MTTR toward whatever the default preset happens to be, which is a reporting artefact
    // rather than a fact about the plant. Both views are offered; neither is hidden.
    $measuredRows    = wcc_kpi_measured_only($ticketRows);
    $aggMeas         = wcc_kpi_aggregate($measuredRows);
    $aggFailMeas     = wcc_kpi_aggregate(array_values(array_filter($measuredRows, fn($r) => !empty($r['is_failure']))));
    $estimated_count = count($ticketRows) - count($measuredRows);

    $kpi_mtta   = $agg['mtta'];   // response time (was mislabelled "MTTD")
    $kpi_mttr   = $agg['mttr'];   // elapsed repair window
    $kpi_mdt    = $agg['mdt'];
    $kpi_active = $agg['active']; // hands-on (union of actions)
    $kpi_ghost  = $agg['ghost'];  // idle within the repair
    $kpi_hold   = $agg['hold'];   // the on-hold slice of ghost
    $kpi_hold_pre = $agg['hold_pre'];   // OP-64: the on-hold slice of MTTA (held before any work)
    $kpi_labour = $agg['labour']; // repair effort (workload)

    $plant = wcc_kpi_plant_rollup($allAssetRows);
    $kpi_mtbf            = $plant['mtbf'];                // minutes, or null when there were no failures
    $availability_fleet  = $plant['availability_fleet'];
    $availability_failed = $plant['availability_failed'];
    $availability_pct    = $availability_fleet;          // headline = whole-fleet (standard)

    // Machine Explorer: every machine, searchable — failed ones show their reliability, the rest their downtime and
    // availability with no MTBF (no failure, nothing between failures to measure).
    $explorerMachines = [];
    foreach ($assetMTBF as $eid => $row) {   /* a retired machine with events in the period: still listed */
        if (!isset($allEquip[$eid])) $explorerMachines[] = $row;
    }
    foreach ($allEquip as $eid => $eqName) {
        if (!isset($allAssetRows[$eid])) continue;   /* OP-98 A: not in service in these dates, so no figures to show */
        if (isset($assetMTBF[$eid])) {
            $explorerMachines[] = $assetMTBF[$eid];
        } else {
            /* no failure in the dates: no time BETWEEN failures to measure (the engine's MTBF is null), but a stop that
               was no failure - a setup, an inspection - is still downtime and still lowers availability. This row used
               to say 0 downtime, 100 % and the whole uptime as MTBF whatever the machine went through (2026-10-29). */
            $r = $allAssetRows[$eid];
            $explorerMachines[] = [
                'name'         => $eqName,
                'failures'     => 0,
                'downtime'     => $r['downtime'],
                'uptime'       => $r['uptime'],
                'mtbf'         => null,
                'mttr'         => 0,
                'availability' => $r['availability'],
            ];
        }
    }
    $assetMetricsJson = json_encode($explorerMachines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);   /* a machine name may carry </script> */

    // Top offenders (by failure count)
    arsort($equip_counts);
    $top_offenders = array_slice($equip_counts, 0, 5, true);

    // Sort fault types desc
    arsort($fault_type_counts);

    // ── HELPER ─────────────────────────────────────────────────
    /* Every figure on this page is shift-adjusted WORKING minutes, so it is shown in hours and minutes.
       It used to fold 1,440 of them into a "d": one machine's 368 operating hours read "15d 7h 55m" and the
       fleet's MTBF "4937d 7h 55m", which reads as 13.5 calendar years. Thousands are grouped with a narrow
       no-break space, which no language reads as a decimal mark. */
    function formatTime(int $mins): string {
        if ($mins <= 0) return '0h 0m';
        $h = intdiv($mins, 60);
        $m = $mins % 60;
        return number_format($h, 0, '.', "\u{202F}") . "h {$m}m";
    }

    /* A stored fault type (English, from the takeover form's list) in the reader's language; a value
       outside the list shows as stored, an event with none as "not recorded". */
    function stats_fault_label(string $ft): string {
        static $keys = ['mechanical' => 'ticket.fault.mechanical', 'electrical' => 'ticket.fault.electrical',
            'pneumatic/hydraulic' => 'ticket.fault.pneumatic', 'software/controls' => 'ticket.fault.software',
            'tooling/fixture' => 'ticket.fault.tooling', 'operator error' => 'ticket.fault.operator', 'other' => 'ticket.fault.other'];
        if ($ft === '') return __('rpt.statistics.fault_not_recorded');
        $k = $keys[strtolower($ft)] ?? null;
        return $k === null ? $ft : __($k);
    }

} catch (PDOException $e) {
    wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */
}
?>
<?php
$page_title = __('nav.analytics');
require_once __DIR__ . '/../inc/head.php';
?>
    <!-- Chart.js (Local for offline support) -->
    <script src="/js/chart.js"></script>
    <style nonce="<?= WCC_CN ?>">
        /* ── STATISTICS PAGE STYLES ────────────────────────── */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            border-radius: 16px;
            padding: 24px;
            text-align: center;
            transition: transform 0.2s, box-shadow 0.2s;
            position: relative;
            overflow: hidden;
        }
        .stat-card::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 3px;
            background: var(--text-accent);
            border-radius: 16px 16px 0 0;
        }
        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.3);
        }
        .stat-card .stat-icon {
            font-size: 1.8em;
            margin-bottom: 8px;
            display: block;
        }
        .stat-card .stat-label {
            font-size: 0.78em;
            text-transform: uppercase;
            letter-spacing: 1.2px;
            color: var(--text-secondary);
            margin-bottom: 8px;
            font-weight: 600;
        }
        .stat-card .stat-value {
            font-size: 2em;
            font-weight: 800;
            color: var(--text-accent);
            font-variant-numeric: tabular-nums;
            line-height: 1.1;
        }
        .stat-card .stat-formula {
            font-size: 0.72em;
            color: var(--text-secondary);
            font-style: italic;
            margin-top: 8px;
            opacity: 0.7;
        }

        /* Accent stripe overrides */
        .stat-card.accent-blue::before    { background: #3b82f6; }
        .stat-card.accent-cyan::before    { background: #06b6d4; }
        .stat-card.accent-green::before   { background: #10b981; }
        .stat-card.accent-red::before     { background: #ef4444; }
        .stat-card.accent-amber::before   { background: #f59e0b; }
        .stat-card.accent-purple::before  { background: #8b5cf6; }

        /* MDT Frame (spans 2 cols) */
        .mdt-frame {
            grid-column: span 2;
            background: var(--input-bg);
            border: 2px solid #3b82f6;
            border-radius: 16px;
            padding: 24px;
            text-align: center;
            position: relative;
        }
        .mdt-frame::before { display: none; }
        .mdt-frame .mdt-title {
            font-size: 0.85em;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            color: #3b82f6;
            font-weight: 700;
            margin-bottom: 4px;
        }
        .mdt-frame .mdt-value {
            font-size: 2.4em;
            font-weight: 800;
            color: #60a5fa;
            font-variant-numeric: tabular-nums;
        }
        .mdt-frame .mdt-formula {
            font-size: 0.72em;
            color: var(--text-secondary);
            font-style: italic;
            margin-top: 4px;
            opacity: 0.7;
        }
        .mdt-inner-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 15px;
            margin-top: 18px;
        }
        .mdt-sub-card {
            background: rgba(0, 0, 0, 0.2);
            border: 1px solid var(--panel-border);
            border-radius: 12px;
            padding: 18px;
            text-align: center;
        }
        .mdt-sub-card .stat-label { font-size: 0.75em; text-transform: uppercase; letter-spacing: 1px; color: var(--text-secondary); margin-bottom: 6px; font-weight: 600; }
        .mdt-sub-card .stat-value { font-size: 1.6em; font-weight: 800; color: var(--text-accent); }
        .mdt-sub-card .stat-formula { font-size: 0.7em; color: var(--text-secondary); font-style: italic; margin-top: 6px; opacity: 0.7; }

        /* Events card (tall, spans rows) */
        .events-card {
            grid-row: span 2;
            display: flex;
            flex-direction: column;
        }

        .stat-list {
            text-align: left;
            background: rgba(0, 0, 0, 0.15);
            padding: 12px;
            border-radius: 10px;
            margin-top: 12px;
            flex: 1;
        }
        .stat-list h4 {
            margin: 0 0 10px 0;
            font-size: 0.8em;
            color: var(--text-accent);
            text-transform: uppercase;
            letter-spacing: 1px;
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 5px;
        }
        .stat-list-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.85em;
            color: var(--text-primary);
            padding: 4px 0;
        }
        .stat-list-item + .stat-list-item {
            border-top: 1px solid rgba(255,255,255,0.05);
        }

        /* Ghost card */
        .ghost-card {
            background: rgba(239, 68, 68, 0.08) !important;
            border: 1px solid rgba(239, 68, 68, 0.3) !important;
        }
        .ghost-card::before { background: #ef4444 !important; }
        .ghost-card .stat-value { color: #f87171 !important; }
        .ghost-desc {
            font-size: 0.78em;
            color: var(--text-secondary);
            margin-top: 10px;
            line-height: 1.5;
            text-align: left;
        }

        /* ── FILTER BAR ────────────────────────────────────── */
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 25px;
            padding: 15px 20px;
            background: var(--input-bg);
            border-radius: 14px;
            border: 1px solid var(--panel-border);
            align-items: center;
        }
        .filter-form {
            display: flex;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
            color: var(--text-secondary);
            font-size: 0.9em;
        }
        .filter-form label { font-weight: 600; }
        .filter-form input[type="date"] {
            padding: 7px 12px;
            border-radius: 8px;
            background: rgba(0,0,0,0.2);
            border: 1px solid var(--panel-border);
            color: var(--text-primary);
            font-size: 0.9em;
        }
        .btn-filter {
            background: linear-gradient(135deg, #0284c7, #0369a1);
            color: white;
            border: none;
            padding: 8px 18px;
            border-radius: 8px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 0.9em;
        }
        .btn-filter:hover {
            background: linear-gradient(135deg, #0369a1, #075985);
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.3);
        }
        .export-group {
            display: flex;
            gap: 8px;
        }
        .export-btn {
            padding: 7px 14px;
            border-radius: 8px;
            border: 1px solid var(--panel-border);
            background: var(--input-bg);
            color: var(--text-primary);
            cursor: pointer;
            font-size: 0.85em;
            font-weight: 600;
            transition: all 0.2s;
        }
        .export-btn:hover {
            background: var(--btn-hover-bg);
            border-color: var(--text-accent);
        }

        /* ── SECTION TITLES ────────────────────────────────── */
        .section-title {
            font-size: 1.3em;
            color: var(--text-accent);
            margin: 35px 0 20px 0;
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 10px;
            font-weight: 700;
            letter-spacing: 0.5px;
        }

        /* ── WORKLOAD CARDS ────────────────────────────────── */
        .workload-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 18px;
            margin-bottom: 25px;
        }
        .workload-card {
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            padding: 20px;
            border-radius: 14px;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .workload-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.25);
        }
        /* A card that opens the technician's tickets (keyed on their account, so only cards that have one). */
        .workload-card.clickable { cursor: pointer; }
        .workload-card.clickable:focus-visible { outline: 2px solid var(--text-accent); outline-offset: 2px; }
        .workload-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }
        .workload-header .tech-name {
            font-weight: 700;
            color: var(--text-primary);
            font-size: 1.05em;
        }
        .workload-header .util-pct {
            font-weight: 800;
            font-size: 1.1em;
        }
        .workload-stats {
            font-size: 0.85em;
            color: var(--text-secondary);
            margin-bottom: 12px;
        }
        .workload-stats strong { color: var(--text-primary); }
        .progress-track {
            background: rgba(0, 0, 0, 0.25);
            height: 8px;
            border-radius: 4px;
            overflow: hidden;
            border: 1px solid rgba(255,255,255,0.05);
        }
        .progress-fill {
            height: 100%;
            border-radius: 4px;
            transition: width 0.6s cubic-bezier(0.25, 0.46, 0.45, 0.94);
        }

        /* ── ASSET MTBF TABLE ──────────────────────────────── */
        .asset-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.88em;
        }
        .asset-table th {
            background: rgba(0,0,0,0.3);
            color: var(--text-secondary);
            font-size: 0.8em;
            text-transform: uppercase;
            letter-spacing: 1px;
            padding: 12px 15px;
            text-align: left;
            border-bottom: 2px solid var(--panel-border);
        }
        .asset-table td {
            padding: 10px 15px;
            border-bottom: 1px solid rgba(255,255,255,0.05);
            color: var(--text-primary);
        }
        .asset-table tbody tr:hover {
            background: rgba(255,255,255,0.03);
        }

        /* ── LEDGER DETAILS ────────────────────────────────── */
        .ledger-details {
            margin-top: 25px;
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            padding: 20px;
            border-radius: 14px;
        }
        .ledger-details summary {
            font-weight: 700;
            color: var(--text-accent);
            font-size: 1.05em;
            cursor: pointer;
            padding: 5px 0;
        }
        .ledger-details[open] summary {
            margin-bottom: 15px;
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 10px;
        }
        .ledger-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.85em;
            margin-top: 10px;
        }
        .ledger-table th {
            background: rgba(0,0,0,0.2);
            color: var(--text-secondary);
            font-size: 0.78em;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            padding: 10px 12px;
            text-align: left;
            border-bottom: 1px solid var(--panel-border);
        }
        .ledger-table td {
            padding: 8px 12px;
            border-bottom: 1px solid rgba(255,255,255,0.04);
            color: var(--text-primary);
        }
        .ledger-table tbody tr:hover { background: rgba(255,255,255,0.03); }

        /* ── REPORT PERIOD BADGE ───────────────────────────── */
        .period-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            padding: 8px 16px;
            border-radius: 10px;
            font-size: 0.88em;
            color: var(--text-secondary);
            margin-bottom: 20px;
        }
        .period-badge strong { color: var(--text-primary); }

        /* ── FAULT TYPE DISTRIBUTION ───────────────────────── */
        .fault-bar-row {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 6px;
            font-size: 0.85em;
        }
        .fault-bar-label {
            min-width: 140px;
            color: var(--text-secondary);
            text-align: right;
            font-weight: 600;
        }
        .fault-bar-track {
            flex: 1;
            height: 10px;
            background: rgba(0,0,0,0.2);
            border-radius: 5px;
            overflow: hidden;
        }
        .fault-bar-fill {
            height: 100%;
            border-radius: 5px;
            background: linear-gradient(90deg, #3b82f6, #06b6d4);
            transition: width 0.5s ease;
        }
        .fault-bar-count {
            min-width: 30px;
            color: var(--text-primary);
            font-weight: 700;
        }

        /* ── SLIDE-OUT OVERLAY PANEL ────────────────────────── */
        .overlay-backdrop {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0, 0, 0, 0.5);
            backdrop-filter: blur(4px);
            z-index: 9998;
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.3s, visibility 0.3s;
        }
        .overlay-backdrop.active {
            opacity: 1;
            visibility: visible;
        }
        .ticket-overlay {
            position: fixed;
            top: 0; right: -520px;
            width: 500px;
            max-width: 90vw;
            height: 100vh;
            background: var(--modal-bg, #1e293b);
            border-left: 2px solid var(--text-accent);
            box-shadow: -10px 0 40px rgba(0, 0, 0, 0.5);
            z-index: 9999;
            transition: right 0.35s cubic-bezier(0.25, 0.46, 0.45, 0.94);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .ticket-overlay.active {
            right: 0;
        }
        .overlay-header {
            padding: 20px 24px;
            border-bottom: 1px solid var(--panel-border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-shrink: 0;
        }
        .overlay-header h3 {
            margin: 0;
            color: var(--text-accent);
            font-size: 1.15em;
            font-weight: 700;
        }
        .overlay-header .overlay-count {
            background: var(--text-accent);
            color: #0f172a;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 0.8em;
            font-weight: 800;
        }
        .overlay-close {
            background: none;
            border: none;
            color: var(--text-secondary);
            font-size: 1.5em;
            cursor: pointer;
            padding: 4px 8px;
            border-radius: 6px;
            transition: all 0.2s;
            line-height: 1;
        }
        .overlay-close:hover {
            color: #ef4444;
            background: rgba(239, 68, 68, 0.1);
        }
        .overlay-body {
            flex: 1;
            overflow-y: auto;
            padding: 16px 24px;
        }
        .overlay-ticket {
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 12px;
            transition: border-color 0.2s;
            border-left: 4px solid transparent;
        }
        .overlay-ticket:hover {
            border-left-color: var(--text-accent);
        }
        .overlay-ticket .ot-id {
            font-family: monospace;
            font-size: 0.82em;
            color: var(--text-secondary);
            margin-bottom: 6px;
        }
        .overlay-ticket .ot-id a { color: inherit; text-decoration: underline; }
        .overlay-ticket .ot-equip {
            font-weight: 700;
            color: var(--text-primary);
            font-size: 1em;
            margin-bottom: 4px;
        }
        .overlay-ticket .ot-desc {
            font-size: 0.88em;
            color: var(--text-secondary);
            line-height: 1.4;
            margin-bottom: 8px;
        }
        .overlay-ticket .ot-meta {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 0.78em;
            color: var(--text-secondary);
        }
        .overlay-ticket .ot-meta span {
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .overlay-empty {
            text-align: center;
            color: var(--text-secondary);
            padding: 40px 20px;
            font-size: 0.95em;
        }

        /* Make list items clickable */
        .stat-list-item.clickable {
            cursor: pointer;
            padding: 6px 8px;
            margin: 0 -8px;
            border-radius: 8px;
            transition: background 0.15s;
        }
        .stat-list-item.clickable:hover {
            background: rgba(56, 189, 248, 0.1);
        }
        .stat-list-item.clickable span {
            border-bottom: 1px dashed rgba(255,255,255,0.2);
        }

        .stat-hint { margin: -6px 0 8px; font-size: 0.78em; color: var(--text-secondary); line-height: 1.4; font-weight: 400; }
        .section-hint { margin: -12px 0 16px; font-size: 0.85em; color: var(--text-secondary); line-height: 1.4; }

        /* ── RESPONSIVE ────────────────────────────────────── */
        @media (max-width: 800px) {
            .mdt-frame { grid-column: span 1; }
            .mdt-inner-grid { grid-template-columns: 1fr; }
            .events-card { grid-row: span 1; }
            .ticket-overlay { width: 100%; max-width: 100vw; }
        }
        @media print {
            .no-print { display: none !important; }
            .dashboard-container { box-shadow: none; border: none; }
            .overlay-backdrop, .ticket-overlay { display: none !important; }
        }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <!-- Header -->
    <div class="page-header">
        <h1>📊 <?= __e('nav.analytics') ?></h1>

    </div>

    <!-- Filter Bar -->
    <div class="filter-bar no-print">
        <form method="GET" action="/_rpt/statistics.php" class="filter-form">
            <label for="stats_start_date"><?= __e('stats.from') ?></label>
            <input type="date" id="stats_start_date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" required>
            <label for="stats_end_date"><?= __e('stats.till') ?></label>
            <input type="date" id="stats_end_date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" required>
            <button type="submit" class="btn-filter"><?= __e('stats.apply_filter') ?></button>
        </form>
        <a href="reports.php" class="export-btn" data-cn="<?= WCC_CN ?>" data-css="text-decoration: none; background: rgba(59, 130, 246, 0.1); border-color: #3b82f6; color: #60a5fa; margin-right: 15px;">📑 <?= __e('rpt.statistics.reports_hub') ?></a>
        <div class="export-group">
            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="exportToCSV('partsTable', 'Parts_Report.csv')" class="export-btn">⚙️ <?= __e('stats.parts_csv') ?></button>
            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="window.print()" class="export-btn">🖨️ <?= __e('stats.print_pdf') ?></button>
        </div>
    </div>
    <!-- Period Badge -->
    <div class="period-badge">
        📅 <strong><?= wcc_date('M d, Y', strtotime($start_date)) ?></strong> → <strong><?= wcc_date('M d, Y', strtotime($end_date)) ?></strong>
        &nbsp;•&nbsp; <?= __e('rpt.statistics.period_days', ['calendar' => (int)$interval_days, 'working' => (int)$working_day_count]) ?> &nbsp;•&nbsp; <?= __e('rpt.statistics.period_shift', ['start' => substr($SHIFT_START, 0, 5), 'end' => substr($SHIFT_END, 0, 5)]) ?>
    </div>

    <!-- Population toggle (Q3): which tickets the time metrics average over -->
    <div class="no-print" data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px; margin:-6px 0 20px; font-size:0.85em; color:var(--text-secondary); flex-wrap:wrap;">
        <span data-cn="<?= WCC_CN ?>" data-css="font-weight:600;"><?= __e('rpt.statistics.population_label') ?></span>
        <div data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; border:1px solid var(--panel-border); border-radius:20px; overflow:hidden;">
            <button type="button" id="popAll"  data-cn="<?= WCC_CN ?>" data-on-click="setPopulation('all')"  data-css="border:none; cursor:pointer; padding:5px 14px; font-size:0.9em; font-weight:700; background:var(--text-accent); color:#0f172a;"><?= __e('rpt.statistics.population_all') ?></button>
            <button type="button" id="popFail" data-cn="<?= WCC_CN ?>" data-on-click="setPopulation('fail')" data-css="border:none; cursor:pointer; padding:5px 14px; font-size:0.9em; font-weight:700; background:transparent; color:var(--text-secondary);"><?= __e('rpt.statistics.population_failures') ?></button>
        </div>
        <span data-cn="<?= WCC_CN ?>" data-css="opacity:0.7;" title="<?= __e('rpt.statistics.population_help_title') ?>"><?= __e('rpt.statistics.population_help') ?></span>
<?php if ($estimated_count > 0): ?>
        <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:7px; cursor:pointer; font-weight:600;"
               title="<?= __e('rpt.statistics.quick_resolve_durations_are_stated') ?>">
            <input type="checkbox" id="excludeEstimated" data-cn="<?= WCC_CN ?>" data-on-change="setEstimatedFilter(this.checked)"
                   data-css="width:16px; height:16px; accent-color: var(--text-accent); cursor:pointer;">
            <?= __e('rpt.statistics.timed_repairs_only') ?>
        </label>
        <span data-cn="<?= WCC_CN ?>" data-css="opacity:0.7;">
            <?= htmlspecialchars(__n('rpt.statistics.estimated_count', count($ticketRows), ['count' => (int)$estimated_count]), ENT_QUOTES, 'UTF-8') ?>
        </span>
<?php endif; ?>
    </div>

    <!-- ════════════════════════════════════════════════════
         SECTION 1: HERO KPI GRID
         ════════════════════════════════════════════════════ -->
    <div class="stats-grid">

        <!-- TOTAL EVENTS (tall card) -->
        <div class="stat-card accent-blue events-card">
            <span class="stat-icon">🔧</span>
            <div class="stat-label"><?= __e('rpt.statistics.total_closed_events') ?></div>
            <div class="stat-value"><?= htmlspecialchars((string)($total_closed), ENT_QUOTES, 'UTF-8') ?></div>

            <div class="stat-list">
                <h2 data-cn="<?= WCC_CN ?>" data-css="font-size:1em;"><?= __e('rpt.statistics.events_by_workshop') ?></h2>
                <p class="stat-hint"><?= __e('rpt.statistics.events_by_workshop_help') ?></p>
                <?php if (empty($workshop_counts)): ?>
                    <div class="stat-list-item" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary);"><?= __e('rpt.statistics.no_data') ?></div>
                <?php else: ?>
                    <?php foreach ($workshop_counts as $w => $c): ?>
                        <div class="stat-list-item clickable" data-cn="<?= WCC_CN ?>" data-on-click="openOverlay('workshop', '<?= htmlspecialchars(addslashes($w), ENT_QUOTES) ?>')">
                            <span><?= htmlspecialchars($w) ?></span>
                            <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);"><?= htmlspecialchars((string)($c), ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="stat-list">
                <h2 data-cn="<?= WCC_CN ?>" data-css="font-size:1em;"><?= __e('rpt.statistics.top_repeat_offenders') ?></h2>
                <p class="stat-hint"><?= __e('rpt.statistics.top_repeat_offenders_help') ?></p>
                <?php if (empty($top_offenders)): ?>
                    <div class="stat-list-item" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary);"><?= __e('rpt.statistics.no_data') ?></div>
                <?php else: ?>
                    <?php $rank = 1; foreach ($top_offenders as $eid => $cnt): ?>
                        <div class="stat-list-item clickable" data-cn="<?= WCC_CN ?>" data-on-click="openOverlay('equip', '<?= htmlspecialchars((string)($eid), ENT_QUOTES, 'UTF-8') ?>')">
                            <span><?= $rank++ ?>. <?= htmlspecialchars($equip_names[$eid] ?? "EQ-{$eid}") ?></span>
                            <strong data-cn="<?= WCC_CN ?>" data-css="color:#f87171;"><?= htmlspecialchars(__n('rpt.statistics.n_events', (int)$cnt), ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- MDT FRAME (spans 2 cols) -->
        <div class="mdt-frame">
            <div class="mdt-title"><?= __e('rpt.statistics.mean_down_time_mdt') ?></div>
            <div class="mdt-value" id="mdtVal" data-all="<?= formatTime($agg['mdt']) ?>" data-fail="<?= formatTime($aggFail['mdt']) ?>" data-all-measured="<?= formatTime($aggMeas['mdt']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['mdt']) ?>"><?= formatTime($kpi_mdt) ?></div>
            <div class="mdt-formula"><?= __('rpt.statistics.mdt_mtta_mttr_shift_adjusted') ?></div>

            <div class="mdt-inner-grid">
                <div class="mdt-sub-card">
                    <div class="stat-label">⏱ <?= __e('rpt.statistics.mtta_response_time') ?></div>
                    <div class="stat-value" id="mttaVal" data-all="<?= formatTime($agg['mtta']) ?>" data-fail="<?= formatTime($aggFail['mtta']) ?>" data-all-measured="<?= formatTime($aggMeas['mtta']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['mtta']) ?>"><?= formatTime($kpi_mtta) ?></div>
                    <div class="stat-formula"><?= __e('rpt.statistics.report_first_technician_response') ?><span id="holdPreLine"<?= $kpi_hold_pre > 0 ? '' : ' data-cn="' . WCC_CN . '" data-css="display:none;"' ?>><br><?= __e('rpt.statistics.of_which_on_hold_before_work') ?> <span id="holdPreVal" data-all="<?= formatTime($agg['hold_pre']) ?>" data-fail="<?= formatTime($aggFail['hold_pre']) ?>" data-all-measured="<?= formatTime($aggMeas['hold_pre']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['hold_pre']) ?>"><?= formatTime($kpi_hold_pre) ?></span></span></div>
                </div>
                <div class="mdt-sub-card">
                    <div class="stat-label">🔧 <?= __e('rpt.statistics.mttr_repair_time') ?></div>
                    <div class="stat-value" id="mttrVal" data-all="<?= formatTime($agg['mttr']) ?>" data-fail="<?= formatTime($aggFail['mttr']) ?>" data-all-measured="<?= formatTime($aggMeas['mttr']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['mttr']) ?>"><?= formatTime($kpi_mttr) ?></div>
                    <div class="stat-formula"><?= __e('rpt.statistics.mttr_formula') ?><br>
                        <?= __e('rpt.statistics.repair_labour_effort') ?> <strong id="labourVal" data-all="<?= formatTime($agg['labour']) ?>" data-fail="<?= formatTime($aggFail['labour']) ?>" data-all-measured="<?= formatTime($aggMeas['labour']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['labour']) ?>"><?= formatTime($kpi_labour) ?></strong></div>
                </div>
            </div>
        </div>

        <!-- PLANT MTBF -->
        <div class="stat-card accent-green">
            <span class="stat-icon">🛡️</span>
            <div class="stat-label"><?= __e('rpt.statistics.plant_mtbf_reliability') ?></div>
            <div class="stat-value" id="plantMtbfVal" data-cn="<?= WCC_CN ?>" data-css="color: #10b981;"><?= $kpi_mtbf === null ? '—' : formatTime($kpi_mtbf) ?></div>
            <?php /* What the number is (UX walkthrough 2026-10-15): the KPI model's PLANT MTBF divides the operating
                     hours of EVERY machine - including the ones that never failed - by the failures, so one failure in a
                     322-machine plant reads tens of thousands of hours. Right by the model; the label now says so. */ ?>
            <div class="stat-formula" id="plantMtbfExplain"><?php if ($kpi_mtbf === null): ?><?= __e('rpt.statistics.plant_mtbf_none') ?><?php else: ?><?= htmlspecialchars(__n('rpt.statistics.plant_mtbf_explain', (int)$plant['failures'], ['machines' => count($service)]), ENT_QUOTES, 'UTF-8') ?><?php endif; ?><br><?= __e('rpt.statistics.plant_mtbf_per_machine') ?></div>
        </div>

        <!-- AVAILABILITY (fleet-wide, with a failed-assets-only toggle) -->
        <div class="stat-card accent-cyan" id="availCard"
             data-fleet="<?= htmlspecialchars((string)($availability_fleet), ENT_QUOTES, 'UTF-8') ?>" data-failed="<?= htmlspecialchars((string)($availability_failed), ENT_QUOTES, 'UTF-8') ?>">
            <span class="stat-icon">📈</span>
            <div class="stat-label"><?= __e('rpt.statistics.availability') ?> <span id="availScopeTag" data-cn="<?= WCC_CN ?>" data-css="font-weight:600; opacity:0.65;"><?= __e('rpt.statistics.avail_scope_fleet') ?></span></div>
            <div class="stat-value" id="availValue" data-cn="<?= WCC_CN ?>" data-css="color: <?= $availability_fleet >= 90 ? '#10b981' : ($availability_fleet >= 75 ? '#f59e0b' : '#ef4444') ?>;"><?= htmlspecialchars((string)($availability_fleet), ENT_QUOTES, 'UTF-8') ?>%</div>
            <div class="stat-formula"><?= __e('rpt.statistics.availability_formula') ?><br>
                <a href="#" id="availToggle" data-cn="<?= WCC_CN ?>" data-on-click="toggleAvailScope(event)" data-css="color: var(--text-accent); text-decoration: none; border-bottom: 1px dashed;"><?= __e('rpt.statistics.avail_show_failed') ?></a>
            </div>
        </div>

        <!-- GHOST TIME -->
        <div class="stat-card ghost-card">
            <span class="stat-icon">👻</span>
            <div class="stat-label"><?= __e('rpt.statistics.ghost_time_waste') ?></div>
            <div class="stat-value" id="ghostVal" data-all="<?= formatTime($agg['ghost']) ?>" data-fail="<?= formatTime($aggFail['ghost']) ?>" data-all-measured="<?= formatTime($aggMeas['ghost']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['ghost']) ?>"><?= formatTime($kpi_ghost) ?></div>
            <div class="stat-formula"><?= __e('rpt.statistics.ghost_formula') ?><span id="holdLine"<?= $kpi_hold > 0 ? '' : ' data-cn="' . WCC_CN . '" data-css="display:none;"' ?>><br><?= __e('rpt.statistics.of_which_on_hold') ?> <span id="holdVal" data-all="<?= formatTime($agg['hold']) ?>" data-fail="<?= formatTime($aggFail['hold']) ?>" data-all-measured="<?= formatTime($aggMeas['hold']) ?>" data-fail-measured="<?= formatTime($aggFailMeas['hold']) ?>"><?= formatTime($kpi_hold) ?></span></span></div>
            <p class="ghost-desc">
                <?= __('rpt.statistics.idle_time_inside_the_repair') ?>
            </p>
        </div>

        <!-- MACHINE EXPLORER (inline, no popup, in the exact area) -->
        <div id="machineExplorer" data-cn="<?= WCC_CN ?>" data-css="background: var(--input-bg); border: 1px solid var(--panel-border); border-radius: 12px; padding: 12px; display: flex; flex-direction: column; min-height: 260px; grid-column: 3 / -1; align-self: start; font-size: 0.95em; overflow: hidden;">
            <div data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: var(--text-accent); font-size: 1.05em; margin-bottom: 8px; display:flex; align-items:center; gap:6px;">
                🔍 <?= __e('rpt.statistics.machine_explorer') ?>
            </div>

            <!-- Wide searchbar - strictly contained inside parent for beautiful layout -->
            <div data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; margin-bottom:8px;">
                <input type="text" id="machineSearch" placeholder="<?= __e('rpt.statistics.type_to_search_machines') ?>" aria-label="<?= __e('rpt.statistics.type_to_search_machines') ?>"
                       data-cn="<?= WCC_CN ?>" data-on-keyup="filterExplorerMachines()" 
                       data-css="width:100%; box-sizing:border-box; padding:10px 12px; border-radius:8px; border:1px solid var(--panel-border); background:var(--panel-bg); color:var(--text-primary); font-size:1em; margin:0;">
            </div>

            <div id="explorerContent" tabindex="0" role="region" aria-label="<?= __e('rpt.statistics.explorer_details') ?>" data-cn="<?= WCC_CN ?>" data-css="flex:1; overflow-y:auto; font-size:0.95em; line-height:1.3; max-height:224px;">
                <!-- List view (idling or searching): exactly 7 entries visible, rest scrollable.
                     After select: full big KPIs view. -->
            </div>
        </div>
    </div>

    <!-- ════════════════════════════════════════════════════
         SECTION: HISTORICAL TREND ANALYSIS
         ════════════════════════════════════════════════════ -->
    <div class="section-title">📊 <?= __e('rpt.statistics.historical_trend_analysis') ?></div>
    <div data-cn="<?= WCC_CN ?>" data-css="background: var(--input-bg); border: 1px solid var(--panel-border); border-radius: 14px; padding: 20px; margin-bottom: 30px; display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
        <!-- MDT Chart -->
        <div data-cn="<?= WCC_CN ?>" data-css="position: relative; height: 350px;">
            <canvas id="mdtChart"></canvas>
        </div>
        <!-- MTBF Chart -->
        <div data-cn="<?= WCC_CN ?>" data-css="position: relative; height: 350px;">
            <canvas id="mtbfChart"></canvas>
        </div>
    </div>


    <!-- ════════════════════════════════════════════════════
         SECTION 2: PER-ASSET MTBF BREAKDOWN
         ════════════════════════════════════════════════════ -->
    <?php if (!empty($assetMTBF)): ?>
    <div class="section-title">🏭 <?= __e('rpt.statistics.per_asset_reliability_breakdown') ?></div>
    <div data-cn="<?= WCC_CN ?>" data-css="background: var(--input-bg); border: 1px solid var(--panel-border); border-radius: 14px; padding: 20px; margin-bottom: 30px; overflow-x: auto;">
        <table class="asset-table">
            <thead>
                <tr>
                    <th><?= __e('rpt.statistics.asset') ?></th>
                    <th><?= __e('rpt.statistics.failures') ?></th>
                    <th><?= __e('rpt.statistics.downtime_shift_adj') ?></th>
                    <th><?= __e('rpt.statistics.uptime') ?></th>
                    <th><?= __e('rpt.statistics.mtbf_col') ?></th>
                    <th><?= __e('rpt.statistics.availability') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($assetMTBF as $eid => $a):
                    $a_avail = $a['availability'];   /* the engine's, over this machine's own scheduled time (OP-98 A) */
                    $avail_color = $a_avail >= 90 ? '#10b981' : ($a_avail >= 75 ? '#f59e0b' : '#ef4444');
                ?>
                <tr data-equip-id="<?= (int)$eid ?>">
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight: 700;"><?= htmlspecialchars((string)$a['name']) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="text-align:center; color:#f87171; font-weight:700;"><?= htmlspecialchars((string)($a['failures']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="asset-downtime"><?= formatTime($a['downtime']) ?></td>
                    <td><?= formatTime($a['uptime']) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:700; color:#10b981;"><?= formatTime($a['mtbf']) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:700; color:<?= htmlspecialchars((string)($avail_color), ENT_QUOTES, 'UTF-8') ?>;"><?= htmlspecialchars((string)($a_avail), ENT_QUOTES, 'UTF-8') ?>%</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- ════════════════════════════════════════════════════
         SECTION 3: FAULT TYPE DISTRIBUTION
         ════════════════════════════════════════════════════ -->
    <?php if (!empty($fault_type_counts)): ?>
    <div class="section-title">⚡ <?= __e('rpt.statistics.fault_type_distribution') ?></div>
    <p class="section-hint"><?= __e('rpt.statistics.fault_type_help') ?></p>
    <div data-cn="<?= WCC_CN ?>" data-css="background: var(--input-bg); border: 1px solid var(--panel-border); border-radius: 14px; padding: 20px; margin-bottom: 30px;">
        <?php
            $max_ft = max($fault_type_counts);
            foreach ($fault_type_counts as $ft => $cnt):
                $pct = $max_ft > 0 ? round(($cnt / $max_ft) * 100) : 0;
        ?>
        <div class="fault-bar-row">
            <div class="fault-bar-label"><?= htmlspecialchars(stats_fault_label((string)$ft), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="fault-bar-track">
                <div class="fault-bar-fill" data-cn="<?= WCC_CN ?>" data-css="width: <?= htmlspecialchars((string)($pct), ENT_QUOTES, 'UTF-8') ?>%;"></div>
            </div>
            <div class="fault-bar-count"><?= htmlspecialchars((string)($cnt), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ════════════════════════════════════════════════════
         SECTION 4: TECHNICIAN WORKLOAD
         ════════════════════════════════════════════════════ -->
    <div class="section-title">👷 <?= __e('rpt.statistics.technician_workload_utilization') ?></div>
    <div class="workload-grid">
        <?php if (empty($tech_stats)): ?>
            <div data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); padding: 10px;"><?= __e('rpt.statistics.no_labour') ?></div>
        <?php else: ?>
            <?php foreach ($tech_stats as $tname => $stats):
                $utilization  = $capacity_minutes_per_tech > 0 ? round(($stats['labor_minutes'] / $capacity_minutes_per_tech) * 100, 1) : 0;
                $visual_width = min(100, $utilization);
                if ($utilization > 85)      { $bar_color = '#ef4444'; $text_color = '#ef4444'; }
                elseif ($utilization < 40)   { $bar_color = '#10b981'; $text_color = '#10b981'; }
                else                         { $bar_color = '#3b82f6'; $text_color = '#3b82f6'; }
                /* Drill-down (fork F016): a card keyed on an account ('u' + tech_user_id) opens that person's
                   tickets in the period. The id travels in a data attribute and the handler reads it from
                   `this`, so no value is ever spliced into handler code. Cards for older rows that carry only
                   a stamped name stay plain: matching tickets by a spelling of a name is what F016 replaced. */
                $tech_uid_card = str_starts_with((string)$tname, 'u') ? (int)substr((string)$tname, 1) : 0;
            ?>
            <?php if ($tech_uid_card > 0): ?>
            <div class="workload-card clickable" role="button" tabindex="0"
                 data-tech-uid="<?= htmlspecialchars((string)$tech_uid_card, ENT_QUOTES, 'UTF-8') ?>"
                 data-tech-name="<?= htmlspecialchars((string)$stats['name'], ENT_QUOTES, 'UTF-8') ?>"
                 aria-label="<?= __e('rpt.statistics.tech_tickets_aria', ['name' => (string)$stats['name']]) ?>"
                 data-cn="<?= WCC_CN ?>" data-on-click="openTechOverlay(this)" data-on-keydown="if (event.key === 'Enter') openTechOverlay(this)">
            <?php else: ?>
            <div class="workload-card"><?php endif; ?>
                <div class="workload-header">
                    <span class="tech-name"><?= htmlspecialchars((string)$stats['name']) ?></span>
                    <span class="util-pct" data-cn="<?= WCC_CN ?>" data-css="color: <?= htmlspecialchars((string)($text_color), ENT_QUOTES, 'UTF-8') ?>;"><?= htmlspecialchars((string)($utilization), ENT_QUOTES, 'UTF-8') ?>%</span>
                </div>
                <div class="workload-stats">
                    <?= __e('rpt.statistics.labor_label') ?> <strong><?= formatTime($stats['labor_minutes']) ?></strong> &nbsp;|&nbsp;
                    <?= __e('rpt.statistics.interventions_label') ?> <strong><?= htmlspecialchars((string)($stats['interventions']), ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <div class="progress-track">
                    <div class="progress-fill" data-cn="<?= WCC_CN ?>" data-css="width: <?= htmlspecialchars((string)($visual_width), ENT_QUOTES, 'UTF-8') ?>%; background: <?= htmlspecialchars((string)($bar_color), ENT_QUOTES, 'UTF-8') ?>;"></div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.82em; color: var(--text-secondary); margin-top: -10px; margin-bottom: 30px;">
        <?= __e('rpt.statistics.capacity_note', ['days' => (int)$working_day_count]) ?>
    </div>

    <!-- ════════════════════════════════════════════════════
         SECTION 5: RAW DATA LEDGERS
         ════════════════════════════════════════════════════ -->
    <details class="ledger-details">
        <summary>📂 <?= __e('rpt.statistics.view_raw_data_ledgers_tickets') ?></summary>

        <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px; color: var(--text-accent); font-size:1em;"><?= __e('rpt.statistics.closed_tickets_ledger') ?></h2>
        <table class="ledger-table" id="exportTable">
            <thead>
                <tr>
                    <th><?= __e('rpt.statistics.ticket_id') ?></th>
                    <th><?= __e('rpt.statistics.equipment') ?></th>
                    <th><?= __e('rpt.statistics.workshop') ?></th>
                    <th><?= __e('rpt.statistics.reported') ?></th>
                    <th><?= __e('rpt.statistics.priority') ?></th>
                    <th><?= __e('rpt.statistics.description') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tickets as $tick): ?>
                <tr>
                    <td data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); font-family: monospace; font-size: 0.9em;"><?= htmlspecialchars((string)$tick['ticket_id']) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight: 600;"><?= htmlspecialchars($tick['equip_name'] ?? $tick['equip_id']) ?></td>
                    <td><?= htmlspecialchars($tick['workshop_name'] ?? __('common.na')) ?></td>
                    <td><?= htmlspecialchars((string)$tick['report_date']) ?></td>
                    <td>
                        <?php
                            $p = strtolower($tick['priority'] ?? 'normal');
                            $badge_class = "badge-{$p}";
                        ?>
                        <span class="prio-badge <?= htmlspecialchars((string)($badge_class), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($p)) ?></span>
                    </td>
                    <td data-cn="<?= WCC_CN ?>" data-css="max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?= htmlspecialchars($tick['fault_desc'] ?? '') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top: 30px; color: var(--text-accent); font-size:1em;"><?= __e('rpt.statistics.parts_consumption') ?></h2>
        <table class="ledger-table" id="partsTable">
            <thead>
                <tr>
                    <th><?= __e('rpt.statistics.ticket_id') ?></th>
                    <th><?= __e('rpt.statistics.equipment') ?></th>
                    <th><?= __e('rpt.statistics.technician') ?></th>
                    <th><?= __e('rpt.statistics.parts_replaced') ?></th>
                    <th><?= __e('rpt.statistics.date_used') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($parts_consumed)): ?>
                    <tr><td colspan="5" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); text-align: center;"><?= __e('rpt.statistics.no_parts') ?></td></tr>
                <?php else: ?>
                    <?php foreach ($parts_consumed as $part): ?>
                    <tr>
                        <td data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); font-family: monospace; font-size: 0.9em;"><?= htmlspecialchars((string)$part['ticket_id']) ?></td>
                        <td><?= htmlspecialchars($equip_names[$part['equip_id']] ?? $part['equip_id']) ?></td>
                        <td><?= htmlspecialchars((string)$part['tech_name']) ?></td>
                        <td data-cn="<?= WCC_CN ?>" data-css="font-weight: 700; color: #10b981;"><?= htmlspecialchars((string)$part['parts_used']) ?></td>
                        <td><?= htmlspecialchars((string)$part['date']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </details>

</main>

<!-- ════════════════════════════════════════════════════
     SLIDE-OUT OVERLAY PANEL
     ════════════════════════════════════════════════════ -->
<div class="overlay-backdrop" id="overlayBackdrop" data-cn="<?= WCC_CN ?>" data-on-click="closeOverlay()"></div>
<div class="ticket-overlay" id="ticketOverlay">
    <div class="overlay-header">
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:10px;">
            <h3 id="overlayTitle"><?= __e('rpt.statistics.tickets') ?></h3>
            <span class="overlay-count" id="overlayCount">0</span>
        </div>
        <button type="button" class="overlay-close" aria-label="<?= __e('common.close') ?>" data-cn="<?= WCC_CN ?>" data-on-click="closeOverlay()">&times;</button>
    </div>
    <div class="overlay-body" id="overlayBody"></div>
</div>

<!-- ════════════════════════════════════════════════════
     JAVASCRIPT: CSV Export + Overlay Logic
     ════════════════════════════════════════════════════ -->
<script nonce="<?= WCC_CN ?>">
    // Ticket data injected from PHP
    const ticketData = <?php
        // Build a JSON-safe array of ticket info for JS
        $jsTickets = [];
        foreach ($tickets as $t) {
            /* Who worked the ticket, as account ids (ticket_actions.tech_user_id) - the key the workload
               cards' drill-down filters on. Rows written before tech_user_id existed contribute nothing. */
            $ticket_techs = [];
            foreach (($actions_by_ticket[$t['ticket_id']] ?? []) as $a) {
                $a_uid = (int)($a['tech_user_id'] ?? 0);
                if ($a_uid > 0) { $ticket_techs[$a_uid] = $a_uid; }
            }
            $jsTickets[] = [
                'id'       => $t['ticket_id'],
                'equip_id' => (int)$t['equip_id'],
                'equip'    => $t['equip_name'] ?? 'EQ-'.$t['equip_id'],
                'workshop' => $t['workshop_name'] ?? __('rpt.statistics.unassigned_workshop'),   /* the same label the workshop list shows, so its filter matches */
                'date'     => $t['report_date'],
                'time'     => $t['report_time'] ?? '',
                'priority' => $t['priority'] ?? 'normal',
                'desc'     => $t['fault_desc'] ?? '',
                /* the person in charge by name, not badge (F006, display only; no match shows as stored) */
                'pic'      => trim((string)($t['pic'] ?? '')) === '' ? '' : wcc_resolve_badge_to_name(trim((string)$t['pic'])),
                'closed_by'=> $t['closed_by'] ?? '',
                'techs'    => array_values($ticket_techs),
            ];
        }
        echo json_encode($jsTickets, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    ?>;
    /* The ticket id links to its report only for someone who may open it (api/report.php demands view_history). */
    const canOpenReport = <?= can('view_history') ? 'true' : 'false' ?>;

    /* A technician's workload card: the account id and the label travel in the card's own data attributes. */
    function openTechOverlay(el) {
        if (!el) return;
        openOverlay('tech', Number(el.getAttribute('data-tech-uid')), el.getAttribute('data-tech-name') || '');
    }

    function openOverlay(type, key, label) {
        let filtered = [];
        let title = '';

        if (type === 'workshop') {
            filtered = ticketData.filter(tk => tk.workshop === key);
            title = '🏭 ' + key;
        } else if (type === 'equip') {
            const eid = parseInt(key);
            filtered = ticketData.filter(tk => tk.equip_id === eid);
            const name = filtered.length > 0 ? filtered[0].equip : t('rpt.statistics.equipment_n', { id: key });
            title = '⚙️ ' + name;
        } else if (type === 'tech') {
            const uid = Number(key);
            filtered = uid > 0 ? ticketData.filter(tk => Array.isArray(tk.techs) && tk.techs.includes(uid)) : [];
            title = '👷 ' + String(label || '');
        }

        document.getElementById('overlayTitle').textContent = title;
        document.getElementById('overlayCount').textContent = filtered.length;

        const body = document.getElementById('overlayBody');
        if (filtered.length === 0) {
            body.innerHTML = '<div class="overlay-empty">' + escHtml(t('rpt.statistics.no_tickets_found')) + '</div>';
        } else {
            /* Every interpolation is escHtml()'d - the id inside the report link is URL-encoded first - and the
               priority class keeps [a-z0-9_-] only (P3-89) before it is escaped as well. */
            body.innerHTML = filtered.map(tk => {
                const prioClass = 'badge-' + String(tk.priority || 'normal').toLowerCase().replace(/[^a-z0-9_-]/g, '');
                return `
                    <div class="overlay-ticket">
                        <div class="ot-id">${canOpenReport ? '<a href="/api/report.php?ticket=' + escHtml(encodeURIComponent(tk.id)) + '" target="_blank" rel="noopener" title="' + escHtml(t('rpt.statistics.open_report')) + '">📄 ' + escHtml(tk.id) + '</a>' : escHtml(tk.id)}</div>
                        <div class="ot-equip">${escHtml(tk.equip)}</div>
                        <div class="ot-desc">${escHtml(tk.desc) || '<em data-cn="<?= WCC_CN ?>" data-css="opacity:0.5;">' + escHtml(t('rpt.statistics.no_description')) + '</em>'}</div>
                        <div class="ot-meta">
                            <span>📅 ${escHtml(tk.date)}</span>
                            <span>🕐 ${escHtml(tk.time)}</span>
                            <span class="prio-badge ${escHtml(prioClass)}">${escHtml(ucfirst(tk.priority))}</span>
                            ${tk.pic ? '<span>👤 ' + escHtml(tk.pic) + '</span>' : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        document.getElementById('overlayBackdrop').classList.add('active');
        document.getElementById('ticketOverlay').classList.add('active');
        body.scrollTop = 0;
    }

    function closeOverlay() {
        document.getElementById('overlayBackdrop').classList.remove('active');
        document.getElementById('ticketOverlay').classList.remove('active');
    }

    // Close on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeOverlay();
    });

    // Helpers
    /* Text and attribute safe: quotes are escaped too, so a value may sit inside an attribute. 0 is "0", not "". */
    function escHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);
    }
    function ucfirst(str) {
        if (!str) return '';
        return str.charAt(0).toUpperCase() + str.slice(1);
    }

    // Population toggle: swap the response/repair time metrics between every repaired
    // ticket and only the failure-classified ones. Reliability (MTBF/Availability) is
    // unaffected — it is already about failures and downtime.
    let kpiPopulation = 'all';        // 'all' | 'fail'
    let kpiTimedOnly   = false;       // exclude stated (Quick Resolve) durations

    // Exclude estimated durations from the time metrics. Reliability is untouched: a machine
    // that stopped did stop, however the repair minutes were recorded.
    function setEstimatedFilter(on) {
        kpiTimedOnly = !!on;
        setPopulation(kpiPopulation);
    }

    function setPopulation(which) {
        kpiPopulation = (which === 'fail') ? 'fail' : 'all';
        const on  = which === 'fail' ? 'popFail' : 'popAll';
        const off = which === 'fail' ? 'popAll'  : 'popFail';
        const bOn = document.getElementById(on), bOff = document.getElementById(off);
        bOn.style.background = 'var(--text-accent)';  bOn.style.color = '#0f172a';
        bOff.style.background = 'transparent';         bOff.style.color = 'var(--text-secondary)';
        // dataset keys: all | fail | allMeasured | failMeasured
        const key = kpiPopulation + (kpiTimedOnly ? 'Measured' : '');
        ['mdtVal','mttaVal','mttrVal','labourVal','ghostVal','holdVal','holdPreVal'].forEach(id => {
            const el = document.getElementById(id);
            if (el && el.dataset[key] !== undefined) el.textContent = el.dataset[key];
        });
        const holdVal = document.getElementById('holdVal');
        const holdLine = document.getElementById('holdLine');
        if (holdVal && holdLine) holdLine.style.display = /^0h 0m$/.test(holdVal.textContent.trim()) ? 'none' : '';
        const holdPreVal = document.getElementById('holdPreVal');
        const holdPreLine = document.getElementById('holdPreLine');
        if (holdPreVal && holdPreLine) holdPreLine.style.display = /^0h 0m$/.test(holdPreVal.textContent.trim()) ? 'none' : '';
    }

    // Availability headline: swap between whole-fleet (standard) and failed-assets-only.
    let availShowFailed = false;
    function toggleAvailScope(ev) {
        ev.preventDefault();
        const card = document.getElementById('availCard');
        availShowFailed = !availShowFailed;
        const pct = parseFloat(availShowFailed ? card.dataset.failed : card.dataset.fleet);
        const val = document.getElementById('availValue');
        val.textContent = pct + '%';
        val.style.color = pct >= 90 ? '#10b981' : (pct >= 75 ? '#f59e0b' : '#ef4444');
        document.getElementById('availScopeTag').textContent = t(availShowFailed ? 'rpt.statistics.avail_scope_failed' : 'rpt.statistics.avail_scope_fleet');
        document.getElementById('availToggle').textContent = t(availShowFailed ? 'rpt.statistics.avail_show_fleet' : 'rpt.statistics.avail_show_failed');
    }

    // CSV Export
    function exportToCSV(tableId, filename) {
        let table = document.getElementById(tableId);
        if (!table) return;
        let rows = table.querySelectorAll("tr");
        let csv = [];
        for (let i = 0; i < rows.length; i++) {
            let row = [], cols = rows[i].querySelectorAll("td, th");
            for (let j = 0; j < cols.length; j++) {
                let data = cols[j].innerText.replace(/"/g, '""');
                row.push('"' + data + '"');
            }
            csv.push(row.join(","));
        }
        let csvFile = new Blob([csv.join("\n")], { type: "text/csv" });
        let link = document.createElement("a");
        link.download = filename;
        link.href = window.URL.createObjectURL(csvFile);
        link.style.display = "none";
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }

    </script>

<style nonce="<?= WCC_CN ?>">
    @keyframes dailyToastIn {
        from { opacity: 0; transform: translateX(40px); }
        to   { opacity: 1; transform: translateX(0); }
    }
</style>

<script nonce="<?= WCC_CN ?>">
// Inline Machine Explorer (no popup) - matches user drawings
const assetData = <?= $assetMetricsJson ? $assetMetricsJson : '[]' ?>;
let explorerSelected = null;

function formatTimeJS(minutes) {
    if (!minutes || minutes < 1) return '0m';
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
}

function filterExplorerMachines() {
    const searchInput = document.getElementById('machineSearch');
    if (!searchInput) return;
    const q = (searchInput.value || '').toLowerCase().trim();
    const container = document.getElementById('explorerContent');
    if (!container) return;
    const filtered = q ? assetData.filter(m => (m.name || '').toLowerCase().includes(q)) : assetData;
    renderExplorerList(filtered, container);
}

function renderExplorerList(machines, container) {
    container.innerHTML = '';
    container.style.maxHeight = '224px';  // show only 7 entries, rest scrollable
    container.style.overflowY = 'auto';
    if (!machines.length) {
        container.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); padding:4px 6px; font-size:0.95em;">' + escHtml(t('rpt.statistics.no_matches')) + '</div>';
        return;
    }
    machines.forEach(m => {
        const div = document.createElement('div');
        div.style.cssText = 'padding:6px 8px; margin:2px 0; cursor:pointer; display:flex; justify-content:space-between; align-items:center; font-size:0.95em; border-radius:4px; min-height:28px;';
        div.onmouseenter = () => div.style.background = 'rgba(255,255,255,0.06)';
        div.onmouseleave = () => div.style.background = 'transparent';
        const mtbfStr = m.mtbf === null || m.mtbf === undefined ? '—' : formatTimeJS(m.mtbf);   /* the failure count beside it already says why */
        const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        div.innerHTML = `
            <span data-cn="<?= WCC_CN ?>" data-css="font-weight:600;">${esc(m.name || t('rpt.statistics.unknown_machine'))}</span>
            <span data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; font-size:0.9em;">
                <span data-cn="<?= WCC_CN ?>" data-css="color:#f87171;">${esc(tn('rpt.statistics.n_failures', m.failures || 0))}</span>
                <span data-cn="<?= WCC_CN ?>" data-css="color:#10b981; font-weight:700;">${esc(mtbfStr)}</span>
            </span>
        `;
        div.onclick = () => selectExplorerMachine(m);
        container.appendChild(div);
    });
}

function selectExplorerMachine(machine) {
    explorerSelected = machine;
    const container = document.getElementById('explorerContent');
    const mtbfStr = machine.mtbf === null || machine.mtbf === undefined ? t('rpt.statistics.no_failures') : formatTimeJS(machine.mtbf);
    const mttrStr = formatTimeJS(machine.mttr || 0);
    const failStr = machine.failures || 0;
    const downStr = formatTimeJS(machine.downtime || 0);

    // Remove list height limit for the selected big view
    container.style.maxHeight = 'none';
    container.style.overflowY = 'visible';

    /* every interpolation goes through escHtml(), labels included: they come from the language pack */
    container.innerHTML = `
        <!-- Locked header -->
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(16,185,129,0.08); border: 1px solid rgba(16,185,129,0.25); border-radius: 8px; padding: 8px 10px; margin-bottom: 10px; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.7em; color: var(--text-secondary); font-weight: 600;">${escHtml(t('rpt.statistics.locked_machine'))}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 1.15em; font-weight: 800; color: var(--text-accent);">${escHtml(machine.name || t('rpt.statistics.unknown_machine'))}</div>
            </div>
            <button data-cn="<?= WCC_CN ?>" data-on-click="unlockExplorerMachine(); event.stopImmediatePropagation();" 
                    data-css="background: none; border: 1px solid #ef4444; color: #ef4444; padding: 4px 8px; border-radius: 6px; font-size: 0.8em; cursor: pointer; display: flex; align-items: center; gap: 4px; white-space: nowrap;">
                🔓 ${escHtml(t('rpt.statistics.unlock'))}
            </button>
        </div>

        <!-- Big Individual KPIs (first attempt style - large & prominent) -->
        <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.75em; color: var(--text-secondary); margin-bottom: 6px; font-weight: 600;">${escHtml(t('rpt.statistics.machine_metrics'))}</div>
        
        <div data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
            <!-- Big MTBF -->
            <div data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(16,185,129,0.3); border-radius: 8px; padding: 10px; text-align: center;">
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.65em; color: #10b981; font-weight: 700; letter-spacing: 0.5px;">${escHtml(t('rpt.statistics.mtbf_col'))}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 1.9em; font-weight: 900; color: #10b981; line-height: 1.1; margin: 4px 0;">${escHtml(mtbfStr)}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.6em; color: var(--text-secondary);">${escHtml(t('rpt.statistics.mtbf_long'))}</div>
            </div>

            <!-- Big MTTR -->
            <div data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(234,179,8,0.3); border-radius: 8px; padding: 10px; text-align: center;">
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.65em; color: #eab308; font-weight: 700; letter-spacing: 0.5px;">${escHtml(t('rpt.statistics.mttr_col'))}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 1.9em; font-weight: 900; color: #eab308; line-height: 1.1; margin: 4px 0;">${escHtml(mttrStr)}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.6em; color: var(--text-secondary);">${escHtml(t('rpt.statistics.mttr_long'))}</div>
            </div>
        </div>

        <div data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 8px;">
            <div data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: 8px; padding: 8px; text-align: center;">
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.6em; color: var(--text-secondary); font-weight: 600;">${escHtml(t('rpt.statistics.failures'))}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 1.4em; font-weight: 800; color: var(--text-primary);">${escHtml(failStr)}</div>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: 8px; padding: 8px; text-align: center;">
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.6em; color: var(--text-secondary); font-weight: 600;">${escHtml(t('rpt.statistics.downtime_shift_adj'))}</div>
                <div data-cn="<?= WCC_CN ?>" data-css="font-size: 1.4em; font-weight: 800; color: var(--text-primary);">${escHtml(downStr)}</div>
            </div>
        </div>
    `;
}

function unlockExplorerMachine() {
    explorerSelected = null;
    const container = document.getElementById('explorerContent');
    const searchInput = document.getElementById('machineSearch');
    if (searchInput) searchInput.value = '';
    renderExplorerList(assetData, container);
}

// init the list (populates with all machines on load). After DOMContentLoaded: this block runs while the page is
// still parsing, and t() / tn() come from the deferred i18n scripts - rendering here threw "tn is not defined" (e2e
// console sweep, 2026-10-15), the same trap as R23 on the schedule editor.
document.addEventListener('DOMContentLoaded', function initExplorer() {
    const container = document.getElementById('explorerContent');
    if (container && typeof assetData !== 'undefined' && assetData.length) {
        renderExplorerList(assetData, container);
    }
});

// ── FETCH & RENDER CHARTS ────────────────────────────────────
(async function initCharts() {
    /* t() comes from the deferred i18n scripts: when they load slower than the figures, the charts stayed empty (e2e, 2026-12-30) */
    const translated = new Promise(function (done) { document.addEventListener('DOMContentLoaded', done, { once: true }); });
    try {
        const response = await fetch('/api/get_historical_kpis.php');
        const json = await response.json();
        await translated;
        
        if (json.status !== 'success') {
            console.error('Failed to load chart data:', json.message);
            return;
        }

        const data = json.data;
        const labels = data.monthly.map(m => m.month);

        // Styling Variables
        const neonBlue = '#38bdf8';
        const neonPurple = '#c084fc';
        const neonGreen = '#34d399';
        const neonOrange = '#fb923c';

        Chart.defaults.color = '#94a3b8';
        Chart.defaults.font.family = "'Inter', sans-serif";
        
        // Custom Click Handler for Weekly Breakdown
        const handleChartClick = (evt, elements, chart, type) => {
            if (!elements.length) return;
            const index = elements[0].index;
            const monthLabel = labels[index];
            const weekly = data.weekly[monthLabel];
            
            if (!weekly || !weekly.length) {
                showToast(t('stats.no_data_month', { month: monthLabel }), 'info');
                return;
            }

            document.getElementById('weeklyModalTitle').textContent = t('rpt.statistics.breakdown_title', { month: monthLabel, kpi: type });
            
            let html = '';
            if (type === 'MTBF') {
                html = `<table class="ledger-table" data-cn="<?= WCC_CN ?>" data-css="width:100%; border-collapse:collapse; font-size:0.9em; text-align:left;">
                    <thead><tr><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.week'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.failures'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.mtbf_hours'))}</th></tr></thead>
                    <tbody>`;
                
                weekly.forEach(w => {
                    html += `<tr>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0;">${w.week}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="color:var(--danger); font-weight:bold; padding:4px 0;">${w.failures}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0; color:var(--success); font-weight:bold;">${w.mtbf === null || w.mtbf === undefined ? '<span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-weight:normal;">' + escHtml(t('rpt.statistics.no_failures')) + '</span>' : w.mtbf + 'h'}</td>
                    </tr>`;
                });
            } else {
                html = `<table class="ledger-table" data-cn="<?= WCC_CN ?>" data-css="width:100%; border-collapse:collapse; font-size:0.9em; text-align:left;">
                    <thead><tr><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.week'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.failures'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.mtta_col'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.mttr_col'))}</th><th data-cn="<?= WCC_CN ?>" data-css="padding-bottom:8px; border-bottom:1px solid var(--panel-border); color:var(--text-secondary);">${escHtml(t('rpt.statistics.mdt_col'))}</th></tr></thead>
                    <tbody>`;
                
                weekly.forEach(w => {
                    html += `<tr>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0;">${w.week}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="color:var(--danger); font-weight:bold; padding:4px 0;">${w.failures}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0;">${w.mttd}m</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0;">${w.mttr}m</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding:4px 0;">${w.mdt}m</td>
                    </tr>`;
                });
            }
            html += `</tbody></table>`;
            
            document.getElementById('weeklyModalBody').innerHTML = html;
            
            const modal = document.getElementById('weeklyModal');
            modal.style.display = 'block';

            const nativeEvent = evt.native || evt;
            let posX = nativeEvent.clientX + 15;
            let posY = nativeEvent.clientY + 15;
            
            // Adjust if it goes off screen right
            if (posX + modal.offsetWidth > window.innerWidth) {
                posX = nativeEvent.clientX - modal.offsetWidth - 15;
            }
            // Adjust if it goes off screen bottom
            if (posY + modal.offsetHeight > window.innerHeight) {
                posY = window.innerHeight - modal.offsetHeight - 15;
            }
            
            modal.style.left = posX + 'px';
            modal.style.top = posY + 'px';
        };

        // MDT CHART (MTTD & MTTR)
        const ctxMdt = document.getElementById('mdtChart').getContext('2d');
        new Chart(ctxMdt, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: t('rpt.statistics.chart_real_mtta'),
                        data: data.monthly.map(m => m.real_mttd),
                        borderColor: neonBlue,
                        backgroundColor: neonBlue,
                        borderWidth: 2,
                        pointBackgroundColor: '#1e293b',
                        pointBorderColor: neonBlue,
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 7,
                        tension: 0.3
                    },
                    {
                        label: t('rpt.statistics.chart_target_mtta'),
                        data: data.monthly.map(m => m.target_mttd),
                        borderColor: 'rgba(56, 189, 248, 0.3)',
                        borderWidth: 1,
                        borderDash: [5, 5],
                        pointRadius: 0
                    },
                    {
                        label: t('rpt.statistics.chart_real_mttr'),
                        data: data.monthly.map(m => m.real_mttr),
                        borderColor: neonOrange,
                        backgroundColor: neonOrange,
                        borderWidth: 2,
                        pointBackgroundColor: '#1e293b',
                        pointBorderColor: neonOrange,
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 7,
                        tension: 0.3
                    },
                    {
                        label: t('rpt.statistics.chart_target_mttr'),
                        data: data.monthly.map(m => m.target_mttr),
                        borderColor: 'rgba(251, 146, 60, 0.3)',
                        borderWidth: 1,
                        borderDash: [5, 5],
                        pointRadius: 0
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top' },
                    title: { display: true, text: t('rpt.statistics.chart_mdt_title'), color: '#fff', font: { size: 14 } }
                },
                scales: {
                    y: { beginAtZero: true, grid: { color: 'rgba(255,255,255,0.05)' } },
                    x: { grid: { display: false } }
                },
                interaction: { mode: 'index', intersect: false },
                onClick: (evt, elements, chart) => handleChartClick(evt, elements, chart, 'MDT')
            }
        });

        // MTBF CHART
        const ctxMtbf = document.getElementById('mtbfChart').getContext('2d');
        new Chart(ctxMtbf, {
            type: 'line',
            data: {
                labels: labels,
                datasets: [
                    {
                        label: t('rpt.statistics.chart_real_mtbf'),
                        data: data.monthly.map(m => m.real_mtbf),
                        borderColor: neonGreen,
                        backgroundColor: neonGreen,
                        borderWidth: 2,
                        pointBackgroundColor: '#1e293b',
                        pointBorderColor: neonGreen,
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 7,
                        tension: 0.3
                    },
                    {
                        label: t('rpt.statistics.chart_target_mtbf'),
                        data: data.monthly.map(m => m.target_mtbf),
                        borderColor: 'rgba(52, 211, 153, 0.3)',
                        borderWidth: 1,
                        borderDash: [5, 5],
                        pointRadius: 0
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'top' },
                    title: { display: true, text: t('rpt.statistics.chart_mtbf_title'), color: '#fff', font: { size: 14 } }
                },
                scales: {
                    y: { beginAtZero: true, grid: { color: 'rgba(255,255,255,0.05)' } },
                    x: { grid: { display: false } }
                },
                interaction: { mode: 'index', intersect: false },
                onClick: (evt, elements, chart) => handleChartClick(evt, elements, chart, 'MTBF')
            }
        });

    } catch (err) {
        console.error('Chart init error:', err);
    }
})();

// Close localized modal when clicking outside
window.addEventListener('click', function(e) {
    const modal = document.getElementById('weeklyModal');
    if (modal && modal.style.display === 'block') {
        if (!modal.contains(e.target) && !e.target.closest('canvas')) {
            modal.style.display = 'none';
        }
    }
});
</script>
<!-- Weekly Breakdown Modal (Localized Mini Pop-up) -->
<!-- Themed via tokens: this panel hardcoded a dark navy background and pale text,
     so in light mode it rendered as a dark slab over a light page. -->
<div id="weeklyModal" data-cn="<?= WCC_CN ?>" data-css="display:none; z-index: 100000; position: fixed; background: var(--modal-bg); color: var(--text-primary); padding: 14px 16px; border-radius: var(--radius-md, 8px); font-size: 0.82em; width: 340px; height: auto; box-shadow: var(--shadow-2, 0 15px 40px rgba(0,0,0,0.35)); border: 1px solid var(--panel-border); text-align: left;">
    <button type="button" aria-label="<?= __e('common.close') ?>" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('weeklyModal').style.display='none'" data-css="position: absolute; inset-inline-end: 10px; top: 10px; font-size: 18px; cursor: pointer; color: var(--text-secondary); background: none; border: none; padding: 0; line-height: 1;">&times;</button>
    <h3 id="weeklyModalTitle" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin-top: 0; margin-bottom: 12px; font-size: 1.1em;"><?= __e('rpt.statistics.weekly_breakdown') ?></h3>
    <div id="weeklyModalBody" data-cn="<?= WCC_CN ?>" data-css="margin-top: 5px; font-size: 1em; max-height: 400px; overflow-y: auto;">
        <!-- Populated via JS -->
    </div>
</div>

</body>
</html>