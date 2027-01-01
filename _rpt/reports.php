<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_perm('view_statistics');
require_once __DIR__ . '/../inc/csrf.php';

/* OP-98 G (David, 2026-11-04): anyone with View Analytics could delete a saved report for good. Viewing stays with them;
   deleting needs the Admin Panel's permission. */
$wcc_can_delete_reports = can('manage_settings');

if (!empty($_GET['delete'])) {
    wcc_csrf_require();
    if (!$wcc_can_delete_reports) {
        require_perm('manage_settings');
    }
    $filename = basename((string)$_GET['delete']);
    if (strtolower((string)pathinfo($filename, PATHINFO_EXTENSION)) === 'html') {
        $path = __DIR__ . '/../reports/cmms_monthly_reports/' . $filename;
        if (file_exists($path)) {
            if (unlink($path)) {
                header("Location: /_rpt/reports.php?msg=" . urlencode(__('rpt.reports.deleted', ['name' => $filename])));
                exit;
            } else {
                $error_msg = __('rpt.reports.could_not_delete', ['name' => $filename]);
            }
        } else {
            $error_msg = __('rpt.reports.file_not_found');
        }
    }
}

$success_msg = '';
if (!empty($_GET['success'])) {
    $success_msg = htmlspecialchars((string)$_GET['success']);
}
if (!empty($_GET['msg'])) {
    $success_msg = htmlspecialchars((string)$_GET['msg']);
}

/**
 * Authenticated download proxy.
 *
 * Every link on this page used to point straight at /reports/... or /dtms/reports/...,
 * and every one of them answered HTTP 403: the root .htaccess denies .xls (and .csv,
 * .zip, …) globally, a hardening added during the audit. So report generation worked,
 * the file was written, the page listed it — and View/Download were dead. Found by
 * exercising the generation path on 2026-09-10.
 *
 * The fix is a proxy, not a hole in the denylist: the file is streamed only after
 * require_perm('view_statistics') at the top of this page has already run. Path handling
 * matches the delete branch above — basename() strips any directory component, the
 * extension is checked against a whitelist, and the resolved path must still sit inside
 * the intended directory, so ../ cannot walk out.
 */
if (!empty($_GET['file'])) {
    $filename = basename((string)$_GET['file']);
    $ext  = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    $base = __DIR__ . '/../reports/cmms_monthly_reports';   /* was dtms/reports, which Apache served to anyone */

    if ($ext !== 'html') {
        http_response_code(400);
        exit(__e('api.msg.unsupported_report_type'));
    }

    $real = realpath($base . DIRECTORY_SEPARATOR . $filename);
    $root = realpath($base);
    if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        http_response_code(404);
        exit(htmlspecialchars(__('rpt.reports.report_not_found'), ENT_QUOTES, 'UTF-8'));
    }

    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Length: ' . filesize($real));
    header('Content-Disposition: ' . (isset($_GET['inline']) ? 'inline' : 'attachment')
        . '; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($real);
    exit;
}

// Get list of existing reports
$report_dir = __DIR__ . '/../reports/cmms_monthly_reports';
if (!is_dir($report_dir)) {
    mkdir($report_dir, 0777, true);
}
$files = array_diff(scandir($report_dir), ['.', '..']);
/* X-09 step 16 (David 2026-11-04): a saved report that a late phone entry has changed since says so. Nothing is made again or sent. */
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/client_actions.php';
$pdo = get_wcc_db_connection();
$reports = [];
foreach ($files as $file) {
    if (pathinfo($file, PATHINFO_EXTENSION) === 'html') {
        $reports[] = [
            'name' => $file,
            'time' => filemtime($report_dir . '/' . $file),
            'size' => round(filesize($report_dir . '/' . $file) / 1024, 1) . ' KB',
            'late' => wcc_report_late_entries($pdo, $file, (int)filemtime($report_dir . '/' . $file)),
        ];
    }
}
usort($reports, fn($a, $b) => $b['time'] <=> $a['time']); // Sort newest first

$months = [];
foreach (range(1, 12) as $m) {
    $months[$m] = wcc_date('F', (int)mktime(0, 0, 0, $m, 1, 2000));
}
$current_year = (int)date('Y');
$years = range($current_year - 2, $current_year + 2);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
    <meta charset="UTF-8">
    <title><?= __e('rpt.reports.reports_hub_wcc') ?></title>
    <style nonce="<?= WCC_CN ?>">
        :root {
            --bg-dark: #0f172a;
            --panel-bg: rgba(30, 41, 59, 0.7);
            --panel-border: rgba(148, 163, 184, 0.15);
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --text-accent: #38bdf8;
            --input-bg: rgba(15, 23, 42, 0.6);
            --btn-bg: rgba(56, 189, 248, 0.1);
            --btn-border: #38bdf8;
            --danger: #ef4444;
            --success: #10b981;
        }
        body {
            background-color: var(--bg-dark);
            color: var(--text-primary);
            font-family: 'Inter', -apple-system, sans-serif;
            margin: 0;
            padding: 0 0 50px 0;
        }
        .dashboard-container {
            max-width: 1200px;
            margin: 40px auto;
            padding: 30px;
            background: var(--panel-bg);
            border: 1px solid var(--panel-border);
            border-radius: 16px;
            backdrop-filter: blur(16px);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
        }
        .header-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 20px;
        }
        .header-row h1 {
            margin: 0;
            font-size: 1.8em;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .btn-back {
            text-decoration: none;
            color: var(--text-secondary);
            font-size: 0.9em;
            font-weight: 600;
            transition: color 0.2s;
        }
        .btn-back:hover {
            color: var(--text-primary);
        }
        .grid-container {
            display: grid;
            grid-template-columns: 1fr 2fr;
            gap: 30px;
        }
        @media (max-width: 760px) {   /* a phone: one under the other */
            .grid-container { grid-template-columns: minmax(0, 1fr); gap: 16px; }
            .dashboard-container { padding: 16px; }
            .header-row { flex-wrap: wrap; gap: 10px; }
        }
        .panel {
            background: var(--input-bg);
            border: 1px solid var(--panel-border);
            border-radius: 12px;
            padding: 24px;
        }
        .panel h2 {
            margin-top: 0;
            font-size: 1.2em;
            color: var(--text-accent);
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .form-group {
            margin-bottom: 15px;
        }
        .form-group label {
            display: block;
            margin-bottom: 6px;
            color: var(--text-secondary);
            font-size: 0.9em;
        }
        .form-group select {
            width: 100%;
            padding: 10px 12px;
            background: var(--bg-dark);
            border: 1px solid var(--panel-border);
            color: var(--text-primary);
            border-radius: 8px;
            outline: none;
            font-family: inherit;
        }
        .form-group select:focus {
            border-color: var(--text-accent);
        }
        .btn-submit {
            width: 100%;
            padding: 12px;
            background: var(--btn-bg);
            border: 1px solid var(--btn-border);
            color: var(--text-accent);
            border-radius: 8px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            margin-top: 10px;
            font-family: inherit;
        }
        .btn-submit:hover {
            background: var(--text-accent);
            color: #0f172a;
        }
        .report-list {
            list-style: none;
            padding: 0;
            margin: 0;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .report-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: rgba(255,255,255,0.03);
            border: 1px solid var(--panel-border);
            padding: 15px 20px;
            border-radius: 10px;
            transition: background 0.2s, transform 0.2s;
        }
        .report-item:hover {
            background: rgba(255,255,255,0.07);
            transform: translateX(4px);
        }
        .report-info {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .report-name {
            font-weight: 600;
            font-size: 1.1em;
            color: var(--text-primary);
            text-decoration: none;
        }
        .report-name:hover {
            text-decoration: underline;
        }
        .report-meta {
            font-size: 0.8em;
            color: var(--text-secondary);
        }
        .report-changed {
            font-size: 0.8em;
            font-weight: 600;
            color: var(--warning, #f59e0b);
        }
        .btn-view {
            padding: 8px 16px;
            background: transparent;
            border: 1px solid var(--text-accent);
            color: var(--text-accent);
            border-radius: 6px;
            text-decoration: none;
            font-size: 0.85em;
            font-weight: 600;
            transition: all 0.2s;
        }
        .btn-view:hover {
            background: var(--text-accent);
            color: #0f172a;
        }
        .btn-delete {
            padding: 8px 16px;
            background: transparent;
            border: 1px solid var(--danger);
            color: var(--danger);
            border-radius: 6px;
            text-decoration: none;
            font-size: 0.85em;
            font-weight: 600;
            transition: all 0.2s;
            cursor: pointer;
        }
        .btn-delete:hover {
            background: var(--danger);
            color: #fff;
        }
        .action-group {
            display: flex;
            gap: 10px;
        }
        .alert-success {
            background: rgba(16, 185, 129, 0.1);
            border: 1px solid var(--success);
            color: var(--success);
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .empty-state {
            text-align: center;
            padding: 40px;
            color: var(--text-secondary);
            font-style: italic;
        }
    </style>
</head>
<body>

<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <div class="header-row">
        <h1>📑 <?= __e('rpt.reports.reports_hub') ?></h1>
        <a href="statistics.php" class="btn-back">← <?= __e('rpt.reports.back_to_dashboard') ?></a>
    </div>

    <?php if ($success_msg): ?>
        <div class="alert-success">
            ✅ <strong><?= htmlspecialchars((string)($success_msg), ENT_QUOTES, 'UTF-8') ?></strong>
        </div>
    <?php endif; ?>
    
    <?php if (!empty($error_msg)): ?>
        <div class="alert-success" data-cn="<?= WCC_CN ?>" data-css="background: rgba(239, 68, 68, 0.1); border-color: var(--danger); color: var(--danger);">
            ❌ <strong><?= htmlspecialchars($error_msg) ?></strong>
        </div>
    <?php endif; ?>

    <div class="grid-container">
        <!-- Panel 1: Generate -->
        <div class="panel">
            <h2>⚙️ <?= __e('rpt.reports.generate_new_report') ?></h2>
            <form action="/_rpt/monthly_report.php" method="GET">
                <input type="hidden" name="save" value="1">
                <div class="form-group">
                    <label for="rptMonth"><?= __e('rpt.reports.target_month') ?></label>
                    <select name="month" id="rptMonth" required>
                        <?php foreach ($months as $num => $name): ?>
                            <option value="<?= htmlspecialchars((string)($num), ENT_QUOTES, 'UTF-8') ?>" <?= $num == date('n') ? 'selected' : '' ?>><?= htmlspecialchars((string)($name), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="rptYear"><?= __e('rpt.reports.target_year') ?></label>
                    <select name="year" id="rptYear" required>
                        <?php foreach ($years as $y): ?>
                            <option value="<?= htmlspecialchars((string)($y), ENT_QUOTES, 'UTF-8') ?>" <?= $y == date('Y') ? 'selected' : '' ?>><?= htmlspecialchars((string)($y), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn-submit">🚀 <?= __e('rpt.reports.run_save_report') ?></button>
            </form>
            <p data-cn="<?= WCC_CN ?>" data-css="font-size: 0.8em; color: var(--text-secondary); margin-top: 20px; line-height: 1.5;">
                <?= __e('rpt.reports.generating_a_report_takes_a') ?>
            </p>
        </div>

        <!-- Panel 2: Archive -->
        <div class="panel">
            <h2>📂 <?= __e('rpt.reports.report_archive') ?></h2>
            <?php if (empty($reports)): ?>
                <div class="empty-state"><?= __e('rpt.reports.no_reports_generated_yet') ?></div>
            <?php else: ?>
                <ul class="report-list">
                    <?php foreach ($reports as $r): ?>
                        <li class="report-item">
                            <div class="report-info">
                                <a href="?type=monthly&inline=1&file=<?= urlencode((string)$r['name']) ?>" target="_blank" class="report-name">
                                    📄 <?= htmlspecialchars(str_replace('_', ' ', basename((string)$r['name'], '.html'))) ?>
                                </a>
                                <div class="report-meta">
                                    <?= __e('rpt.reports.generated_at', ['at' => wcc_date('M d, Y - H:i', $r['time'])]) ?> &nbsp;•&nbsp; <?= __e('rpt.reports.size', ['size' => (string)$r['size']]) ?>
                                </div>
                                <?php if ($r['late']['n'] > 0): ?>
                                <div class="report-changed" data-report-changed="<?= htmlspecialchars((string)$r['name'], ENT_QUOTES, 'UTF-8') ?>">⚠️ <?= htmlspecialchars(__n('rpt.reports.changed_after', $r['late']['n'], ['at' => wcc_date('M d, Y - H:i', (int)$r['late']['newest'])]), ENT_QUOTES, 'UTF-8') ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="action-group">
                                <a href="?type=monthly&inline=1&file=<?= urlencode((string)$r['name']) ?>" target="_blank" class="btn-view"><?= __e('common.view') ?></a>
                                <?php /* a report is deleted for good: ask first (it went on the first click) */ ?>
                                <?php if ($wcc_can_delete_reports): ?>
                                <a href="?delete=<?= urlencode((string)$r['name']) ?>&csrf=<?= urlencode(wcc_csrf_token()) ?>" class="btn-delete" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('rpt.reports.confirm_delete', ['name' => str_replace('_', ' ', basename((string)$r['name'], '.html'))]) ?>, this.href); return false;"><?= __e('rpt.reports.delete') ?></a>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    </main>

<!-- MONTHLY REPORT PROGRESS MODAL -->
<div id="monthlyReportModal" class="report-modal-overlay">
    <div class="report-modal-box">
        <div class="report-modal-spinner"></div>
        <h2 class="report-modal-title">📊 <?= __e('rpt.reports.generating_title') ?></h2>
        <p class="report-modal-stage" id="reportStageText"><?= __e('rpt.reports.initializing') ?></p>
        <div class="report-modal-bar-track">
            <div class="report-modal-bar-fill" id="reportBarFill"></div>
        </div>
        <p class="report-modal-sub" id="reportSubText"><?= __e('rpt.reports.generating_sub') ?></p>
    </div>
</div>

<style nonce="<?= WCC_CN ?>">
    .report-modal-overlay {
        display: none;
        position: fixed; inset: 0;
        background: rgba(0, 0, 0, 0.85);
        backdrop-filter: blur(12px);
        z-index: 99999;
        justify-content: center;
        align-items: center;
    }
    .report-modal-overlay.active { display: flex; }

    .report-modal-box {
        background: linear-gradient(145deg, rgba(30, 41, 59, 0.95), rgba(15, 23, 42, 0.98));
        border: 1px solid rgba(56, 189, 248, 0.3);
        border-radius: 20px;
        padding: 50px 60px;
        text-align: center;
        max-width: 520px;
        width: 90%;
        box-shadow: 0 0 80px rgba(56, 189, 248, 0.15), 0 30px 60px rgba(0,0,0,0.5);
        animation: modalPulseIn 0.5s ease-out;
    }

    @keyframes modalPulseIn {
        0% { opacity: 0; transform: scale(0.85); }
        100% { opacity: 1; transform: scale(1); }
    }

    .report-modal-spinner {
        width: 56px; height: 56px;
        margin: 0 auto 24px auto;
        border: 4px solid rgba(56, 189, 248, 0.15);
        border-top: 4px solid #38bdf8;
        border-radius: 50%;
        animation: spinReport 1s linear infinite;
    }
    @keyframes spinReport { to { transform: rotate(360deg); } }

    .report-modal-title {
        font-size: 1.6rem; font-weight: 800;
        background: linear-gradient(to right, #60a5fa, #a78bfa);
        -webkit-background-clip: text; -webkit-text-fill-color: transparent;
        margin: 0 0 20px 0;
    }

    .report-modal-stage {
        font-size: 1.15rem; font-weight: 600;
        color: #f8fafc;
        margin: 0 0 20px 0;
        min-height: 28px;
        animation: stageFade 0.4s ease-out;
    }
    @keyframes stageFade {
        0% { opacity: 0; transform: translateY(8px); }
        100% { opacity: 1; transform: translateY(0); }
    }

    .report-modal-bar-track {
        width: 100%; height: 6px;
        background: rgba(255,255,255,0.08);
        border-radius: 3px;
        overflow: hidden;
        margin-bottom: 18px;
    }
    .report-modal-bar-fill {
        height: 100%; width: 0%;
        background: linear-gradient(90deg, #38bdf8, #a78bfa);
        border-radius: 3px;
        transition: width 1.2s ease-in-out;
    }

    .report-modal-sub {
        font-size: 0.85rem;
        color: #64748b;
        margin: 0;
        min-height: 20px;
    }

    /* SUCCESS STATE */
    .report-modal-box.success .report-modal-spinner {
        border-color: #10b981;
        border-top-color: #10b981;
        animation: none;
    }
    .report-modal-box.success .report-modal-title {
        background: linear-gradient(to right, #10b981, #34d399);
        -webkit-background-clip: text; -webkit-text-fill-color: transparent;
    }

    /* ERROR STATE */
    .report-modal-box.error .report-modal-spinner {
        border-color: #ef4444;
        border-top-color: #ef4444;
        animation: none;
    }
    .report-modal-box.error .report-modal-title {
        background: linear-gradient(to right, #ef4444, #f87171);
        -webkit-background-clip: text; -webkit-text-fill-color: transparent;
    }
</style>

<script nonce="<?= WCC_CN ?>">
(function() {
    /* Saving is one POST: computed figures are written directly and redirect to the archive. */
    const T = {
        saved: <?= __js('rpt.reports.saved') ?>,
        opening: <?= __js('rpt.reports.opening_archive') ?>,
        failed: <?= __js('rpt.reports.save_failed') ?>,
        failedSub: <?= __js('rpt.reports.save_failed_sub') ?>
    };
    const form = document.querySelector('form[action="/_rpt/monthly_report.php"]');
    if (!form) return;

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        const modal   = document.getElementById('monthlyReportModal');
        const stageEl = document.getElementById('reportStageText');
        const subEl   = document.getElementById('reportSubText');
        const barEl   = document.getElementById('reportBarFill');
        const box     = modal.querySelector('.report-modal-box');

        box.classList.remove('success', 'error');
        barEl.style.width = '40%';
        modal.classList.add('active');

        const body = new URLSearchParams({
            month: form.querySelector('[name="month"]').value,
            year:  form.querySelector('[name="year"]').value,
            save:  '1',
            csrf:  <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
        });
        fetch('/_rpt/monthly_report.php', { method: 'POST', body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' } })
            .then(resp => {
                if (!resp.ok || !resp.redirected || !/\/_rpt\/reports\.php/.test(resp.url)) {
                    throw new Error('HTTP ' + resp.status);
                }
                barEl.style.width = '100%';
                box.classList.add('success');
                stageEl.textContent = '✅ ' + T.saved;
                subEl.textContent = T.opening;
                setTimeout(() => { window.location.href = resp.url; }, 1200);
            })
            .catch(() => {
                box.classList.add('error');
                stageEl.textContent = '❌ ' + T.failed;
                subEl.textContent = T.failedSub;
                barEl.style.width = '0%';
                setTimeout(() => { modal.classList.remove('active'); }, 5000);
            });
    });
})();
</script>

</body>
</html>
