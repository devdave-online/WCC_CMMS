<?php
/**
 * Monthly maintenance KPI report (Insights).
 *
 * Moved from dtms/generate_report.php on 2026-10-01, when DTMS became People & Competence: this was
 * never a training report, it only lived in that folder. Every figure now comes from the KPI engine
 * (inc/kpi.php) with the plant calendar every other KPI screen uses, so the month shown here reads
 * the same as Analytics for the same machines. What the old page did instead (P3-48):
 *   - "genuine failures" were descriptions NOT LIKE '%CHO%' / '%CHANGE%' / '%SETUP%' / '%SCHIMB%' -
 *     "Anchor bolt loose" and "Motor exchange needed" were dropped. Failures are now the event
 *     classes an admin marks as failures (Admin Panel -> KPI targets), per ticket;
 *   - a ticket with three actions counted as three failures (one row per action);
 *   - MTBF was 19,200 / failures - a fixed 20 x 16 h month; now fleet uptime / failures;
 *   - voided tickets counted; a repair over 200 minutes or a ticket open 3 days vanished as an
 *     "outlier" without a trace - now every closed ticket is listed and the untimed ones say so;
 *   - every load posted the month to a retired local AI agent with a two-minute timeout.
 *
 *   GET  ?month=&year=          view
 *   POST month, year, save=1    write the rendered report to reports/cmms_monthly_reports (CSRF)
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
include __DIR__ . '/../auth.php';
require_perm('view_statistics', false);
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/kpi.php';
require_once __DIR__ . '/../inc/client_actions.php';   /* X-09: a late entry's mark */

$pdo = get_wcc_db_connection();

/* Viewing is a GET, saving is a POST, so the period is read from whichever carried it. */
$req = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
$month = isset($req['month']) ? (int)$req['month'] : (int)date('n');
$year  = isset($req['year']) ? (int)$req['year'] : (int)date('Y');
if ($month < 1 || $month > 12) { $month = (int)date('n'); }
if ($year < 2000 || $year > 2100) { $year = (int)date('Y'); }

$periodTs    = (int)strtotime(sprintf('%04d-%02d-01', $year, $month));
$periodStart = date('Y-m-01', $periodTs);
$periodEnd   = date('Y-m-t', $periodTs);
$title       = __('rpt.monthly.title', ['period' => wcc_date('F Y', $periodTs)]);

/* ------------------------------------------------------------------ the numbers */
$pc             = wcc_kpi_plant_calendar($pdo);
$failureClasses = wcc_kpi_failure_classes($pdo);
$summary        = wcc_kpi_window_summary($pdo, $periodStart, $periodEnd, $pc['cal'], $pc['shift_hours'], $pc['working_days'], $failureClasses);

$byStatus = [];
$st = $pdo->prepare("SELECT status, COUNT(*) FROM active_tickets WHERE report_date >= ? AND report_date <= ? GROUP BY status");
$st->execute([$periodStart, $periodEnd]);
foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $s => $n) { $byStatus[(string)$s] = (int)$n; }
$voided  = $byStatus['VOIDED'] ?? 0;
$closed  = $byStatus['CLOSED'] ?? 0;
$logged  = array_sum($byStatus) - $voided;      /* voided tickets never happened, as on every KPI screen */
$stillOpen = $logged - $closed;

/* the closed tickets and their actions - the same population the KPI engine measures */
$tk = $pdo->prepare("SELECT t.ticket_id, t.equip_id, t.fault_desc, t.report_date, t.report_time, t.event_class, t.closed_at,
                            e.equip_name, e.asset_uuid, " . wcc_kpi_sql_machine_check('t.ticket_id') . "
                       FROM active_tickets t
                       LEFT JOIN equipment e ON e.equip_id = t.equip_id
                      WHERE t.status = 'CLOSED' AND t.report_date >= ? AND t.report_date <= ?
                      ORDER BY t.report_date ASC, t.report_time ASC");
$tk->execute([$periodStart, $periodEnd]);
$tickets = $tk->fetchAll(PDO::FETCH_ASSOC);

$ax = $pdo->prepare("SELECT a.ticket_id, a.tech_name, a.action_start, a.action_end, a.duration_source, a.fault_type,
                            a.root_cause, a.action_taken, a.parts_used, a.after_state, a.made_at, a.timestamp_logged
                       FROM ticket_actions a
                       JOIN active_tickets t ON t.ticket_id = a.ticket_id
                      WHERE t.status = 'CLOSED' AND t.report_date >= ? AND t.report_date <= ?
                      ORDER BY a.action_start ASC");
$ax->execute([$periodStart, $periodEnd]);
$actionsOf = [];
foreach ($ax->fetchAll(PDO::FETCH_ASSOC) as $a) { $actionsOf[$a['ticket_id']][] = $a; }

$rows = [];
$failureCount = 0;
$handsOn = 0;
$faultCounts = [];
foreach ($tickets as $t) {
    $acts   = $actionsOf[$t['ticket_id']] ?? [];
    $m      = wcc_kpi_ticket_metrics($t, $acts, $pc['cal']);
    $isFail = wcc_kpi_counts_as_failure($t['event_class'] ?? 'failure', $failureClasses);
    if ($isFail) {
        $failureCount++;
        $ft = '';
        foreach ($acts as $a) { if (!wcc_kpi_is_hold_marker($a) && trim((string)$a['fault_type']) !== '') { $ft = trim((string)$a['fault_type']); break; } }   /* OP-64: a hold marker's 'Other' is not the fault */
        $ft = $ft !== '' ? $ft : __('rpt.monthly.uncategorized');
        $faultCounts[$ft] = ($faultCounts[$ft] ?? 0) + 1;
    }
    if ($m['measurable']) { $handsOn += $m['active']; }
    $rows[] = ['t' => $t, 'actions' => $acts, 'm' => $m, 'fail' => $isFail];
}
arsort($faultCounts);
$otherEvents = $closed - $failureCount;

$classNames = array_map(static fn($k) => __enum('ticket.event_class', $k), $failureClasses);
$dayNames   = array_map(static fn($d) => wcc_date('D', (int)strtotime('2026-06-0' . $d)), $pc['working_days']);   /* 2026-06-01 is a Monday */
$calendarText = __('rpt.monthly.calendar', [
    'days'  => $dayNames ? $dayNames[0] . '–' . $dayNames[count($dayNames) - 1] : '',
    'start' => substr((string)$pc['shift_start'], 0, 5),
    'end'   => substr((string)$pc['shift_end'], 0, 5),
]);
$fmtMin = static fn(int $min): string => number_format($min) . ' ' . __('rpt.monthly.unit_min');
$fmtH   = static fn(int|float $min): string => number_format($min / 60, 1) . ' ' . __('rpt.monthly.unit_h');

ob_start();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?></title>
    <link href="/fonts/inter/inter.css" rel="stylesheet">
    <script src="/js/chart.js"></script>
    <style nonce="<?= WCC_CN ?>">
        :root { --bg: #0f172a; --ink: #f8fafc; --muted: #94a3b8; --card: rgba(30, 41, 59, 0.7); --line: rgba(148, 163, 184, 0.14);
                --fail: #f43f5e; --ok: #34d399; --info: #60a5fa; --warn: #f59e0b; }
        * { box-sizing: border-box; }
        body { font-family: 'Inter', system-ui, sans-serif; background: linear-gradient(135deg, #0f172a, #1e1b4b); background-attachment: fixed;
               color: var(--ink); margin: 0; padding: 40px 20px; line-height: 1.55; }
        .container { max-width: 1300px; margin: 0 auto; }
        .header { text-align: center; margin-bottom: 36px; }
        h1 { font-size: clamp(1.5rem, 7vw, 2.6rem); overflow-wrap: anywhere; font-weight: 800; margin: 0 0 8px; background: linear-gradient(to right, #60a5fa, #a78bfa);
             -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
        .sub { color: var(--muted); margin: 0; }
        .period { color: var(--muted); font-size: 0.9rem; margin-top: 10px; }
        .panel { background: var(--card); backdrop-filter: blur(12px); border: 1px solid var(--line); border-radius: 20px;
                 padding: 28px; box-shadow: 0 20px 40px rgba(0, 0, 0, 0.4); margin-bottom: 32px; }
        .panel h2 { margin: 0 0 18px; font-size: 1.2rem; font-weight: 600; }
        .toolbar { display: flex; justify-content: flex-end; gap: 10px; margin-bottom: 20px; }
        .toolbar button { padding: 10px 18px; border-radius: 8px; border: 1px solid rgba(255, 255, 255, 0.2); background: rgba(255, 255, 255, 0.08);
                          color: var(--ink); cursor: pointer; font: inherit; }
        .toolbar button:hover { background: rgba(255, 255, 255, 0.16); }
        .metrics { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 32px; }   /* 8 figures: two full rows */
        @media (max-width: 1100px) { .metrics { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 560px) { .metrics { grid-template-columns: 1fr; } }
        .metric { background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.06); border-radius: 16px; padding: 20px; text-align: center; }
        .metric h3 { margin: 0; color: var(--muted); font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.06em; }
        .metric .v { font-size: 2rem; font-weight: 800; margin: 8px 0; font-variant-numeric: tabular-nums; }
        .metric .v.fail { color: var(--fail); } .metric .v.ok { color: var(--ok); } .metric .v.info { color: var(--info); } .metric .v.warn { color: var(--warn); }
        .metric p { font-size: 0.82rem; color: var(--muted); margin: 10px 0 0; border-top: 1px solid rgba(255, 255, 255, 0.08); padding-top: 10px; }
        .twocol { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 32px; }
        .twocol .panel { margin-bottom: 0; }
        .chart-box { position: relative; height: 320px; }
        .empty { color: var(--muted); text-align: center; padding: 40px 0; }
        .note { color: var(--muted); font-size: 0.88rem; margin: 0 0 8px; }
        .entry-mark { color: var(--warn); font-size: 0.85em; margin-inline-start: 8px; }
        .search { width: 100%; max-width: 380px; padding: 10px 16px; border-radius: 24px; border: 1px solid rgba(255, 255, 255, 0.12);
                  background: rgba(0, 0, 0, 0.2); color: var(--ink); font: inherit; margin-bottom: 16px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 14px; text-align: start; border-bottom: 1px solid rgba(255, 255, 255, 0.05); vertical-align: top; }
        th { color: var(--muted); font-weight: 600; text-transform: uppercase; font-size: 0.78rem; letter-spacing: 0.05em; }
        td.num, th.num { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .mono { font-family: ui-monospace, Consolas, monospace; color: var(--info); }
        .dim { color: var(--muted); font-size: 0.85rem; }
        .main-row { cursor: pointer; }
        .main-row:hover, .main-row:focus-visible { background: rgba(255, 255, 255, 0.05); outline: none; }
        .details-row[hidden] { display: none; }
        .details-row td { background: rgba(0, 0, 0, 0.22); }
        .badge { display: inline-block; padding: 3px 10px; border-radius: 20px; font-size: 0.78rem; font-weight: 600; white-space: nowrap;
                 background: rgba(148, 163, 184, 0.15); color: #cbd5e1; border: 1px solid rgba(148, 163, 184, 0.3); }
        .badge.fail { background: rgba(225, 29, 72, 0.15); color: var(--fail); border-color: rgba(225, 29, 72, 0.35); }
        .action { border-inline-start: 3px solid var(--info); padding: 10px 14px; margin: 8px 0; background: rgba(255, 255, 255, 0.03); border-radius: 6px; }
        .action dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 14px; margin: 8px 0 0; font-size: 0.9rem; }
        .action dt { color: var(--muted); }
        .action dd { margin: 0; overflow-wrap: anywhere; }
        @media (max-width: 900px) { .twocol { grid-template-columns: 1fr; } }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff !important; color: #000 !important; padding: 0; }
            .panel, .metric { background: transparent !important; box-shadow: none !important; border: 1px solid #bbb !important; backdrop-filter: none; }
            h1, .metric .v, th, td, .dim, .note, .sub, .period { color: #000 !important; -webkit-text-fill-color: #000 !important; }
            .details-row[hidden] { display: table-row; }
        }
    </style>
</head>
<body>
<div class="container">
    <header class="header">
        <h1><?= htmlspecialchars($title) ?></h1>
        <p class="sub"><?= __e('rpt.monthly.subtitle') ?></p>
        <p class="period"><?= htmlspecialchars(__('rpt.monthly.period', [
            'from' => wcc_date('j M Y', (int)strtotime($periodStart)),
            'to'   => wcc_date('j M Y', (int)strtotime($periodEnd)),
        ])) ?> · <?= htmlspecialchars($calendarText) ?></p>
    </header>

    <div class="toolbar no-print">
        <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="window.print()">📄 <?= __e('rpt.monthly.print') ?></button>
        <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="exportToExcel()">📊 <?= __e('rpt.monthly.export_excel') ?></button>
    </div>

    <section class="metrics" aria-label="<?= __e('rpt.monthly.key_figures') ?>">
        <div class="metric">
            <h3><?= __e('rpt.monthly.logged') ?></h3>
            <div class="v"><?= number_format($logged) ?></div>
            <p><?= htmlspecialchars(__('rpt.monthly.logged_note', ['closed' => $closed, 'open' => $stillOpen, 'voided' => $voided])) ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.failures') ?></h3>
            <div class="v fail"><?= number_format($failureCount) ?></div>
            <p><?= htmlspecialchars(__('rpt.monthly.failures_note', ['classes' => implode(', ', $classNames)])) ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.other_events') ?></h3>
            <div class="v warn"><?= number_format($otherEvents) ?></div>
            <p><?= __e('rpt.monthly.other_events_note') ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.mtbf') ?></h3>
            <div class="v ok"><?= $summary['mtbf'] === null ? '—' : htmlspecialchars($fmtH((float)$summary['mtbf'])) ?></div>
            <p><?= htmlspecialchars($summary['mtbf'] === null ? __('rpt.monthly.mtbf_none') : __('rpt.monthly.mtbf_note')) ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.mtta') ?></h3>
            <div class="v info"><?= (int)$summary['count'] === 0 ? '—' : htmlspecialchars($fmtMin((int)$summary['mtta'])) ?></div>
            <p><?= __e('rpt.monthly.mtta_note') ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.mttr') ?></h3>
            <div class="v info"><?= (int)$summary['count'] === 0 ? '—' : htmlspecialchars($fmtMin((int)$summary['mttr'])) ?></div>
            <p><?= __e('rpt.monthly.mttr_note') ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.availability') ?></h3>
            <div class="v ok"><?= htmlspecialchars(number_format((float)$summary['availability_fleet'], 1)) ?> %</div>
            <p><?= __e('rpt.monthly.availability_note') ?></p>
        </div>
        <div class="metric">
            <h3><?= __e('rpt.monthly.hands_on') ?></h3>
            <div class="v"><?= htmlspecialchars($fmtH($handsOn)) ?></div>
            <p><?= __e('rpt.monthly.hands_on_note') ?></p>
        </div>
    </section>
<?php if ((int)$summary['estimated_count'] > 0): ?>
    <p class="note"><?= htmlspecialchars(__n('rpt.monthly.estimated_note', (int)$summary['estimated_count'])) ?></p>
<?php endif; ?>

    <div class="twocol">
        <section class="panel">
            <h2><?= __e('rpt.monthly.by_fault_type') ?></h2>
            <?php if ($faultCounts === []): ?>
                <div class="empty"><?= __e('rpt.monthly.no_failures') ?></div>
            <?php else: ?>
                <div class="chart-box"><canvas id="faultChart" aria-label="<?= __e('rpt.monthly.by_fault_type') ?>" role="img"></canvas></div>
            <?php endif; ?>
        </section>
        <section class="panel">
            <h2><?= __e('rpt.monthly.downtime') ?></h2>
            <div class="metric">
                <div class="v fail"><?= htmlspecialchars($fmtH((int)$summary['downtime'])) ?></div>
                <p><?= __e('rpt.monthly.downtime_note') ?></p>
            </div>
        </section>
    </div>

    <section class="panel">
        <h2><?= __e('rpt.monthly.ledger') ?></h2>
        <?php if ($rows === []): ?>
            <div class="empty"><?= __e('rpt.monthly.no_closed_tickets') ?></div>
        <?php else: ?>
        <input type="search" class="search no-print" id="searchInput" placeholder="<?= __e('rpt.monthly.search') ?>"
               aria-label="<?= __e('rpt.monthly.search') ?>" data-cn="<?= WCC_CN ?>" data-on-input="filterLedger()">
        <div class="table-wrap">
            <table>
                <thead><tr>
                    <th><?= __e('rpt.monthly.col_reported') ?></th>
                    <th><?= __e('rpt.monthly.col_ticket') ?></th>
                    <th><?= __e('rpt.monthly.col_equipment') ?></th>
                    <th><?= __e('rpt.monthly.col_class') ?></th>
                    <th class="num"><?= __e('rpt.monthly.col_mtta') ?></th>
                    <th class="num"><?= __e('rpt.monthly.col_mttr') ?></th>
                    <th class="num"><?= __e('rpt.monthly.col_downtime') ?></th>
                    <th class="num"><?= __e('rpt.monthly.col_hands_on') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $i => $r): $t = $r['t']; $m = $r['m']; ?>
                    <tr class="main-row" tabindex="0" aria-expanded="false" aria-controls="details-<?= $i ?>"
                        data-cn="<?= WCC_CN ?>" data-on-click="toggleRow(<?= $i ?>)" data-on-keydown="if (event.key === 'Enter') toggleRow(<?= $i ?>)">
                        <td><?= htmlspecialchars(wcc_date('j M', (int)strtotime((string)$t['report_date']))) ?><br><span class="dim"><?= htmlspecialchars(substr((string)$t['report_time'], 0, 5)) ?></span></td>
                        <td><span class="mono"><?= htmlspecialchars((string)$t['ticket_id']) ?></span></td>
                        <td><?= htmlspecialchars((string)($t['equip_name'] ?? $t['equip_id'])) ?><?php if (!empty($t['asset_uuid'])): ?><br><span class="dim"><?= htmlspecialchars((string)$t['asset_uuid']) ?></span><?php endif; ?></td>
                        <td><span class="badge<?= $r['fail'] ? ' fail' : '' ?>"><?= htmlspecialchars(__enum('ticket.event_class', (string)($t['event_class'] ?: 'failure'))) ?></span></td>
                        <?php if ($m['measurable']): ?>
                            <td class="num"><?= number_format((float)$m['mtta']) ?></td>
                            <td class="num"><?= number_format((float)$m['mttr']) ?></td>
                            <td class="num"><?= empty($m['no_downtime']) ? number_format((float)$m['mdt']) : '—' /* OP-98 F: a machine not found is no downtime */ ?></td>
                            <td class="num"><?= number_format((float)$m['active']) ?><?= $m['estimated'] ? ' <span class="dim">' . __e('rpt.monthly.estimated_short') . '</span>' : '' ?></td>
                        <?php else: ?>
                            <td class="num dim" colspan="4"><?= __e('rpt.monthly.not_timed') ?></td>
                        <?php endif; ?>
                    </tr>
                    <tr class="details-row" id="details-<?= $i ?>" hidden>
                        <td colspan="8">
                            <p><strong><?= __e('rpt.monthly.fault_reported') ?></strong> <?= htmlspecialchars((string)$t['fault_desc']) ?></p>
                            <?php if ($r['actions'] === []): ?>
                                <p class="dim"><?= __e('rpt.monthly.no_actions') ?></p>
                            <?php endif; ?>
                            <?php foreach ($r['actions'] as $a): ?>
                                <div class="action">
                                    <strong><?= htmlspecialchars((string)($a['tech_name'] ?: __('rpt.monthly.unknown_tech'))) ?></strong>
                                    <span class="dim"><?= htmlspecialchars(substr((string)$a['action_start'], 0, 16)) ?> → <?= htmlspecialchars(substr((string)$a['action_end'], 0, 16)) ?></span>
                                    <?= wcc_entry_marks_html($a['made_at'] ?? null, $a['timestamp_logged'] ?? null, $a['after_state'] ?? null) ?>
                                    <dl>
                                        <dt><?= __e('rpt.monthly.fault_type') ?></dt><dd><?= htmlspecialchars((string)($a['fault_type'] ?: '—')) ?></dd>
                                        <dt><?= __e('rpt.monthly.root_cause') ?></dt><dd><?= htmlspecialchars((string)($a['root_cause'] ?: '—')) ?></dd>
                                        <dt><?= __e('rpt.monthly.action_taken') ?></dt><dd><?= htmlspecialchars((string)($a['action_taken'] ?: '—')) ?></dd>
                                        <dt><?= __e('rpt.monthly.parts_used') ?></dt><dd><?= htmlspecialchars((string)($a['parts_used'] ?: '—')) ?></dd>
                                    </dl>
                                </div>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<script nonce="<?= WCC_CN ?>">
    const FAULTS = <?= json_encode($faultCounts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const EXPORT_NAME = <?= json_encode(sprintf('Maintenance_Report_%04d_%02d.xls', $year, $month), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const canvas = document.getElementById('faultChart');
    if (canvas && window.Chart) {
        new Chart(canvas.getContext('2d'), {
            type: 'doughnut',
            data: { labels: Object.keys(FAULTS), datasets: [{ data: Object.values(FAULTS),
                    backgroundColor: ['#f43f5e', '#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#06b6d4', '#ec4899', '#64748b'],
                    borderColor: '#1e293b', borderWidth: 2 }] },
            options: { responsive: true, maintainAspectRatio: false,
                       plugins: { legend: { position: 'right', labels: { color: '#f8fafc' } } } }
        });
    }

    function toggleRow(i) {
        const row = document.getElementById('details-' + i);
        const main = row.previousElementSibling;
        row.hidden = !row.hidden;
        main.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
    }

    function filterLedger() {
        const q = document.getElementById('searchInput').value.toUpperCase();
        document.querySelectorAll('.main-row').forEach(main => {
            const details = main.nextElementSibling;
            const hit = (main.textContent + ' ' + details.textContent).toUpperCase().includes(q);
            main.hidden = !hit;
            if (!hit) { details.hidden = true; main.setAttribute('aria-expanded', 'false'); }
        });
    }

    /* built by removing nodes from a clone, never by regex over the markup (G63) */
    function exportToExcel() {
        const doc = document.documentElement.cloneNode(true);
        doc.querySelectorAll('script, .no-print, canvas').forEach(n => n.remove());
        doc.querySelectorAll('.details-row').forEach(n => n.removeAttribute('hidden'));
        const html = "<html xmlns:o='urn:schemas-microsoft-com:office:office' xmlns:x='urn:schemas-microsoft-com:office:excel' xmlns='http://www.w3.org/TR/REC-html40'>"
                   + '<head><meta charset="UTF-8"></head><body>' + doc.querySelector('body').innerHTML + '</body></html>';
        const blob = new Blob([html], { type: 'application/vnd.ms-excel' });
        const a = document.createElement('a');
        a.download = EXPORT_NAME;
        a.href = URL.createObjectURL(blob);
        document.body.appendChild(a);
        a.click();
        a.remove();
    }
</script>
</body>
</html>
<?php
$html = (string)ob_get_clean();

/* Saving writes a file, so it is a POST with a CSRF token. The archive lives with the daily and
   weekly reports under reports/, which Apache denies outright; _rpt/reports.php serves it. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !empty($_POST['save'])) {
    wcc_csrf_require();
    $dir = __DIR__ . '/../reports/cmms_monthly_reports';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        http_response_code(500);
        error_log('monthly_report: cannot create ' . $dir);
        exit;
    }
    $filename = sprintf('Maintenance_Report_%04d_%02d.html', $year, $month);
    if (file_put_contents($dir . '/' . $filename, $html) === false) {
        http_response_code(500);
        error_log('monthly_report: cannot write ' . $filename);
        exit;
    }
    header('Location: /_rpt/reports.php?success=' . urlencode($filename));
    exit;
}
echo $html;
