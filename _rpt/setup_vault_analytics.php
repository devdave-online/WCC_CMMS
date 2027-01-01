<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_statistics');

// Enterprise centralized DB connection (Phase 1 fix)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
$pdo = get_wcc_db_connection();

// If manually triggering cron
if (isset($_GET['run_cron'])) {
    wcc_csrf_require();
    require_once __DIR__ . '/../inc/kpi.php';
    try {
        wcc_analytics_rollup($pdo);   // was an include of api/cron_analytics.php (G7)
    } catch (PDOException $e) {
        error_log('[WCC analytics rollup] ' . $e->getMessage());
        header("Location: /_rpt/setup_vault_analytics.php?error=1");
        exit;
    }
    header("Location: /_rpt/setup_vault_analytics.php?success=1");
    exit;
}

// Fetch logs
$stmt = $pdo->query("SELECT * FROM analytics_logs");
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$metrics = [];
$last_updated = __('rpt.setup_vault_analytics.never');
foreach($logs as $l) {
    $metrics[$l['metric_name']] = $l['metric_value'];
    $last_updated = $l['last_updated']; // assuming they all update together
}

$availability = $metrics['Availability (%)'] ?? 0;
$mttr = $metrics['MTTR (Hrs)'] ?? 0;
$mtta = $metrics['MTTA (Hrs)'] ?? 0;
$mtbf = $metrics['MTBF (Hrs)'] ?? 0;
$downtime = $metrics['Total Downtime (Hrs)'] ?? 0;
$breakdowns = $metrics['Total Breakdowns'] ?? 0;
$orders = $metrics['Total PO Orders'] ?? 0;

?>
<?php
$page_title = __('analytics.diag_title');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; margin-top: 20px; }
        .kpi-card { background: rgba(0,0,0,0.2); padding: 20px; border-radius: 12px; border: 1px solid var(--panel-border); text-align: center; }
        .kpi-title { font-size: 0.9em; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 1px; margin-bottom: 10px; }
        .kpi-value { font-size: 2em; color: var(--text-accent); font-weight: bold; font-family: monospace; }
        
        .hero-kpi { grid-column: span 4; background: linear-gradient(135deg, rgba(56, 189, 248, 0.1), rgba(30, 58, 138, 0.2)); border-color: var(--text-accent); display:flex; justify-content:space-around; align-items:center; }
        .hero-title { font-size: 1.2em; color: var(--text-secondary); }
        .hero-value { font-size: 4em; color: var(--text-primary); font-weight: 900; text-shadow: 0 0 20px rgba(56, 189, 248, 0.5); }
    </style>
<?php include __DIR__ . '/../nav.php'; ?>
    <?php require_once __DIR__ . '/../rbac.php'; ?>
    <main class="dashboard-container">
        <div class="page-header">
            <h2>📈 <?= __e('analytics.diag_heading') ?></h2>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:15px; align-items:center;">
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em;"><?= __e('rpt.setup_vault_analytics.last_calculated', ['at' => (string)$last_updated]) ?></span>
                <a href="?run_cron=1&csrf=<?= wcc_csrf_token() ?>" class="btn">🔄 <?= __e('rpt.setup_vault_analytics.run_analytics_engine_now') ?></a>
                <a href="<?= can('manage_settings') ? '/_mgmt/app_settings.php' : '/_rpt/statistics.php' ?>" class="nav-btn">⬅️ <?= __e('rpt.setup_vault_analytics.back') ?></a>
            </div>
        </div>
        
        <?php if(isset($_GET['success'])): ?>
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(34, 197, 94, 0.2); border: 1px solid #22c55e; color: #22c55e; padding: 10px; border-radius: 8px; margin-top: 15px; text-align:center;">
                <?= __e('rpt.setup_vault_analytics.analytics_engine_executed_successfully_kpis') ?>
            </div>
        <?php endif; ?>

        <div class="kpi-grid">
            <div class="kpi-card hero-kpi">
                <div>
                    <div class="hero-title"><?= __e('rpt.setup_vault_analytics.availability_fleet_last_30_days') ?></div>
                    <div class="hero-value"><?= number_format($availability, 1) ?>%</div>
                </div>
            </div>

            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.mttr_mean_time_to_repair') ?></div>
                <div class="kpi-value"><?= number_format($mttr, 2) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.4em;"><?= __e('rpt.setup_vault_analytics.hrs') ?></span></div>
            </div>
            
            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.mtta_mean_time_to_acknowledge') ?></div>
                <div class="kpi-value"><?= number_format($mtta, 2) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.4em;"><?= __e('rpt.setup_vault_analytics.hrs') ?></span></div>
            </div>
            
            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.mtbf_mean_time_between_failures') ?></div>
                <div class="kpi-value"><?= number_format($mtbf, 0) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.4em;"><?= __e('rpt.setup_vault_analytics.hrs') ?></span></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.total_downtime') ?></div>
                <div class="kpi-value" data-cn="<?= WCC_CN ?>" data-css="color:#ef4444;"><?= number_format($downtime, 2) ?> <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.4em;"><?= __e('rpt.setup_vault_analytics.hrs') ?></span></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.total_breakdowns') ?></div>
                <div class="kpi-value"><?= number_format($breakdowns) ?></div>
            </div>

            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.total_po_orders') ?></div>
                <div class="kpi-value"><?= number_format($orders) ?></div>
            </div>
            
            <div class="kpi-card">
                <div class="kpi-title"><?= __e('rpt.setup_vault_analytics.live_engine_status') ?></div>
                <div class="kpi-value" data-cn="<?= WCC_CN ?>" data-css="color:#22c55e; font-size:1.5em; margin-top:10px;">🟢 <?= __e('rpt.setup_vault_analytics.online') ?></div>
            </div>
        </div>
    </main>
</body>
</html>


