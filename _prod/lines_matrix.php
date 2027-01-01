<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_production_lines');
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

// Fetch workshops for columns
$workshops = $pdo->query("SELECT * FROM workshops ORDER BY display_order ASC")->fetchAll(PDO::FETCH_ASSOC);

// Fetch all lines
$lines = $pdo->query("SELECT l.*, w.display_order FROM production_lines l LEFT JOIN workshops w ON l.workshop_id = w.workshop_id ORDER BY CAST(l.sub_segment_id AS UNSIGNED) ASC, l.line_id ASC")->fetchAll(PDO::FETCH_ASSOC);
$uniq = [];
foreach ($lines as $row) {
    $uniq[(int)$row['line_id']] = $row;
}
$lines = array_values($uniq);



?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
    <meta charset="UTF-8">
    <title><?= __e('prod.lines_matrix.line_name_matrix_wcc') ?></title>
    <link href="/fonts/inter/inter.css" rel="stylesheet">
    <style nonce="<?= WCC_CN ?>">
        body {
            background-color: #0f172a;
            color: #f8fafc;
            font-family: 'Inter', sans-serif;
        }
        .dashboard-container {
            padding: 40px;
            max-width: 1800px;
            margin: 0 auto;
        }
        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-bottom: 30px;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            padding-bottom: 20px;
        }
        .page-header h2 {
            font-size: 2em;
            background: linear-gradient(90deg, #38bdf8, #818cf8);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            margin: 0 0 10px 0;
        }
        
        /* Premium Matrix Container */
        .matrix-wrapper {
            background: rgba(30, 41, 59, 0.7);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 20px 40px rgba(0,0,0,0.4), inset 0 1px 0 rgba(255,255,255,0.1);
        }
        
        .matrix-scroll-area {
            overflow-x: auto;
            max-height: 75vh;
            overflow-y: auto;
        }
        
        .matrix-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 0.85em;
        }
        
        .matrix-table th, .matrix-table td {
            padding: 6px 8px;
            text-align: center;
            vertical-align: middle;
            border-bottom: 1px solid rgba(255,255,255,0.05);
            border-right: 1px solid rgba(255,255,255,0.05);
        }
        
        .matrix-table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: rgba(15, 23, 42, 0.95);
            backdrop-filter: blur(8px);
            font-weight: 600;
            color: #cbd5e1;
            box-shadow: inset 0 -1px 0 rgba(255,255,255,0.1);
        }
        .matrix-table thead tr:nth-child(2) th {
            top: 45px; /* offset for second header row */
            font-size: 0.8em;
            color: #94a3b8;
            background: rgba(15, 23, 42, 0.98);
        }
        
        .matrix-table tbody tr {
            transition: background 0.2s ease;
        }
        .matrix-table tbody tr:hover {
            background: rgba(255, 255, 255, 0.03);
        }
        
        /* Workshop Colors */
        .ws-col-1 { background: rgba(99, 102, 241, 0.08); }
        .ws-col-2 { background: rgba(59, 130, 246, 0.08); }
        .ws-col-3 { background: rgba(239, 68, 68, 0.08); }
        .ws-col-4 { background: rgba(245, 158, 11, 0.08); }
        .ws-col-5 { background: rgba(16, 185, 129, 0.08); }
        
        /* Sticky first column */
        .old-code-col {
            position: sticky;
            left: 0;
            z-index: 5;
            text-align: left !important;
            font-weight: 600;
            background: rgba(30, 41, 59, 0.95) !important;
            backdrop-filter: blur(8px);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 260px;
            font-size: 0.78em;
            color: #fbbf24;
            border-right: 2px solid rgba(255,255,255,0.1) !important;
        }
        .old-code-col .line-code {
            display: inline-block;
            min-width: 2.8em;
            margin-right: 8px;
            font-family: ui-monospace, Consolas, monospace;
            color: #94a3b8;
            font-weight: 600;
        }
        .matrix-table thead th:first-child {
            z-index: 15;
            color: #fbbf24;
            background: rgba(15, 23, 42, 1);
            border-right: 2px solid rgba(255,255,255,0.1) !important;
        }
        
        .matrix-input {
            width: 80px;
            background: rgba(0,0,0,0.3);
            border: 1px solid rgba(255,255,255,0.15);
            color: #f8fafc;
            padding: 6px 8px;
            border-radius: 6px;
            text-align: center;
            font-family: monospace;
            font-size: 1.1em;
            transition: all 0.2s;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.2);
        }
        .matrix-input:focus {
            border-color: #38bdf8;
            outline: none;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.2), inset 0 2px 4px rgba(0,0,0,0.2);
            background: rgba(0,0,0,0.5);
        }
        
        .empty-cell {
            color: rgba(255,255,255,0.1);
        }
        
        .save-indicator {
            position: fixed;
            bottom: 30px;
            right: 30px;
            background: linear-gradient(135deg, #10b981, #059669);
            color: white;
            padding: 12px 24px;
            border-radius: 30px;
            font-weight: 600;
            box-shadow: 0 10px 25px rgba(16, 185, 129, 0.4);
            opacity: 0;
            transform: translateY(20px);
            transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
            pointer-events: none;
            z-index: 100;
        }
        .save-indicator.show {
            opacity: 1;
            transform: translateY(0);
        }
    </style>
</head>
<body>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <div class="page-header">
        <div>
            <h2><?= __e('prod.lines_matrix.production_line_matrix') ?></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color:#94a3b8; font-size: 1.1em;"><?= __e('prod.lines_matrix.global_overview_of_line_code') ?></p>
        </div>
        <div>
            <a href="/_prod/setup_vault_lines.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; font-weight:600;">← <?= __e('prod.lines_matrix.lines_directory') ?></a>
        </div>
    </div>

    <div class="matrix-wrapper">
        <div class="matrix-scroll-area" tabindex="0" role="region" aria-label="<?= __e('a11y.region.matrix') ?>">
            <table class="matrix-table">
                <thead>
                    <tr>
                        <th rowspan="2"><?= __e('prod.lines_matrix.line_name') ?></th>
                        <?php foreach($workshops as $idx => $w): ?>
                            <?php 
                                $wid = $w['workshop_id']; 
                                $w_order = $w['display_order'];
                            ?>
                            <th colspan="2" class="ws-col-<?= ($idx % 5) + 1 ?>">
                                <?= htmlspecialchars($w_order . ' - ' . $w['name']) ?><br>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; opacity:0.7; font-weight:normal;"><?= htmlspecialchars((string)($w_order), ENT_QUOTES, 'UTF-8') ?>xxx</span>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <?php foreach($workshops as $idx => $w): ?>
                            <?php $wid = $w['workshop_id']; ?>
                            <th class="ws-col-<?= ($idx % 5) + 1 ?>">
                                PU-C-ID<br>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; opacity:0.6; font-weight:normal;"><?= __e('prod.lines_matrix.one_digit') ?></span>
                            </th>
                            <th class="ws-col-<?= ($idx % 5) + 1 ?>">
                                <?= __e('prod.lines_matrix.line_num') ?><br>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; opacity:0.6; font-weight:normal;"><?= __e('prod.lines_matrix.two_digits') ?></span>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($lines as $l): ?>
                        <?php 
                        $display_name = $l['name'] ?: $l['old_code'];
                        $sub = $l['sub_segment_id'];
                        $c_pu = strlen($sub) >= 2 ? $sub[1] : '';
                        $c_ln = strlen($sub) >= 4 ? substr($sub, 2, 2) : '';
                        ?>
                        <tr>
                            <td class="old-code-col" title="<?= htmlspecialchars($display_name) ?>"><span class="line-code"><?= htmlspecialchars($sub !== '' ? $sub : '—') ?></span><?= htmlspecialchars($display_name) ?></td>
                            
                            <?php foreach($workshops as $idx => $w): ?>
                                <?php 
                                    $is_assigned = ($l['workshop_id'] == $w['workshop_id']);
                                    $bg_class = $is_assigned ? "ws-col-" . (($idx % 5) + 1) : "";
                                ?>
                                <td class="<?= htmlspecialchars((string)($bg_class), ENT_QUOTES, 'UTF-8') ?>">
                                    <?php if ($is_assigned): ?>
                                        <div class="matrix-input"><?= htmlspecialchars($c_pu ?: '-') ?></div>
                                    <?php else: ?>
                                        <span class="empty-cell">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="<?= htmlspecialchars((string)($bg_class), ENT_QUOTES, 'UTF-8') ?>">
                                    <?php if ($is_assigned): ?>
                                        <div class="matrix-input"><?= htmlspecialchars($c_ln ?: '-') ?></div>
                                    <?php else: ?>
                                        <span class="empty-cell">-</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

</body>
</html>
