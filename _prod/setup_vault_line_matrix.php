<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_production_lines');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
$pdo = get_wcc_db_connection();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (isset($input['action']) && $input['action'] === 'update_line_codes') {
        if (!wcc_csrf_valid($input['csrf'] ?? null)) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => __('api.msg.security_check_failed')]);
            exit;
        }
        $line_id = (int)$input['line_id'];
        $workshop_id = (int)$input['workshop_id'];
        $pu_c_id = substr(trim((string)($input['pu_c_id'] ?? '')), 0, 1);
        $line_num = substr(trim((string)($input['line_num'] ?? '')), 0, 2);
        
        $chk = $pdo->prepare("SELECT line_id FROM production_lines WHERE line_id = ? AND workshop_id = ?");
        $chk->execute([$line_id, $workshop_id]);
        if (!$chk->fetchColumn()) {
            echo json_encode(['status' => 'error', 'message' => __('api.msg.line_not_found_in_that_workshop')]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT display_order FROM workshops WHERE workshop_id = ?");
        $stmt->execute([$workshop_id]);
        $ws_code = $stmt->fetchColumn() ?: '0';
        
        $new_sub_segment = $ws_code . $pu_c_id . $line_num;
        
        // Codes only — never rebuild name. The matrix is a view of the line.
        $upd = $pdo->prepare("UPDATE production_lines SET pu_c_id = ?, sub_segment_id = ? WHERE line_id = ?");
        $upd->execute([$pu_c_id, $new_sub_segment, $line_id]);
        
        echo json_encode(['status' => 'success']);
        exit;
    }
}

// Fetch workshops for columns
$workshops = $pdo->query("SELECT * FROM workshops ORDER BY display_order ASC")->fetchAll(PDO::FETCH_ASSOC);

// Fetch all lines
$lines = $pdo->query("SELECT l.*, w.display_order FROM production_lines l LEFT JOIN workshops w ON l.workshop_id = w.workshop_id ORDER BY CAST(l.sub_segment_id AS UNSIGNED) ASC, l.line_id ASC")->fetchAll(PDO::FETCH_ASSOC);
// One row per line_id — a JOIN must never inflate the matrix or the export count.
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
    <title><?= __e('prod.setup_vault_line_matrix.line_name_matrix_wcc') ?></title>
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
            <h2><?= __e('prod.setup_vault_line_matrix.production_line_matrix') ?></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color:#94a3b8; font-size: 1.1em;"><?= __e('prod.setup_vault_line_matrix.built_from_line_names_and') ?></p>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <button type="button" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="padding:10px 20px; border:none; border-radius:8px; cursor:pointer;" data-on-click="exportMatrixDots()">⤓ <?= __e('prod.setup_vault_line_matrix.export_dots') ?></button>
            <a href="/_mgmt/setup_workshops_lines.php" class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-css="background: rgba(255,255,255,0.1); border:none; padding:10px 20px; border-radius:8px; color:white; text-decoration:none;">← <?= __e('prod.setup_vault_line_matrix.lines_directory') ?></a>
        </div>
    </div>

    <div class="matrix-wrapper">
        <div class="matrix-scroll-area">
            <table class="matrix-table">
                <thead>
                    <tr>
                        <th rowspan="2"><?= __e('prod.setup_vault_line_matrix.line_name') ?></th>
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
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; opacity:0.6; font-weight:normal;"><?= __e('prod.setup_vault_line_matrix.one_digit') ?></span>
                            </th>
                            <th class="ws-col-<?= ($idx % 5) + 1 ?>">
                                <?= __e('prod.setup_vault_line_matrix.line_num') ?><br>
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size:0.75em; opacity:0.6; font-weight:normal;"><?= __e('prod.setup_vault_line_matrix.two_digits') ?></span>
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
                        $ws_order = (int)($l['display_order'] ?? 0);
                        $sub_key = preg_replace('/\D+/', '', (string)$sub);
                        ?>
                        <tr class="matrix-line-row" data-ws-order="<?= htmlspecialchars((string)($ws_order), ENT_QUOTES, 'UTF-8') ?>" data-line-num="<?= htmlspecialchars($c_ln) ?>" data-line-id="<?= (int)$l['line_id'] ?>" data-line-name="<?= htmlspecialchars($display_name, ENT_QUOTES) ?>" data-ws-id="<?= (int)$l['workshop_id'] ?>" data-sub="<?= htmlspecialchars($sub_key) ?>">
                            <td class="old-code-col" title="<?= htmlspecialchars($display_name) ?>"><span class="line-code"><?= htmlspecialchars($sub !== '' ? $sub : '—') ?></span><?= htmlspecialchars($display_name) ?></td>
                            
                            <?php foreach($workshops as $idx => $w): ?>
                                <?php 
                                    $is_assigned = ($l['workshop_id'] == $w['workshop_id']);
                                    $bg_class = $is_assigned ? "ws-col-" . (($idx % 5) + 1) : "";
                                ?>
                                <td class="<?= htmlspecialchars((string)($bg_class), ENT_QUOTES, 'UTF-8') ?>">
                                    <?php if ($is_assigned): ?>
                                        <input type="text" class="matrix-input" 
                                               placeholder="1" maxlength="1"
                                               value="<?= htmlspecialchars($c_pu) ?>"
                                               data-cn="<?= WCC_CN ?>" data-on-change="saveMatrix(<?= htmlspecialchars((string)($l['line_id']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>, this, this.parentElement.nextElementSibling.querySelector('input'))"
                                        >
                                    <?php else: ?>
                                        <span class="empty-cell">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="<?= htmlspecialchars((string)($bg_class), ENT_QUOTES, 'UTF-8') ?>">
                                    <?php if ($is_assigned): ?>
                                        <input type="text" class="matrix-input matrix-ln"
                                               placeholder="01" maxlength="2"
                                               value="<?= htmlspecialchars($c_ln) ?>"
                                               data-cn="<?= WCC_CN ?>" data-on-change="saveMatrix(<?= htmlspecialchars((string)($l['line_id']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>, this.parentElement.previousElementSibling.querySelector('input'), this)"
                                        >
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

<div class="save-indicator" id="saveIndicator">✓ <?= __e('prod.setup_vault_line_matrix.saved_successfully') ?></div>

<script nonce="<?= WCC_CN ?>">
    const MATRIX_WS = <?= json_encode(array_map(static function ($w, $idx) {
        $palette = ['#6366f1', '#3b82f6', '#ef4444', '#f59e0b', '#10b981'];
        return [
            'id' => (int)$w['workshop_id'],
            'order' => (int)$w['display_order'],
            'name' => $w['name'],
            'color' => $palette[$idx % 5],
        ];
    }, $workshops, array_keys($workshops)), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    let saveTimeout;
    function reorderMatrixFromLines() {
        const tbody = document.querySelector('.matrix-table tbody');
        if (!tbody) return;
        const rows = [...tbody.querySelectorAll('tr.matrix-line-row')];
        rows.sort((a, b) => {
            const sa = parseInt(a.dataset.sub || '0', 10);
            const sb = parseInt(b.dataset.sub || '0', 10);
            if (sa !== sb) return sa - sb;
            return (parseInt(a.dataset.lineId || '0', 10)) - (parseInt(b.dataset.lineId || '0', 10));
        });
        rows.forEach((r) => tbody.appendChild(r));
    }
    async function saveMatrix(lineId, workshopId, puInput, subInput) {
        const puVal = puInput.value;
        const subVal = subInput.value;
        
        puInput.style.opacity = '0.5';
        subInput.style.opacity = '0.5';
        
        try {
            const resp = await fetch('/_prod/setup_vault_line_matrix.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'update_line_codes',
                    line_id: lineId,
                    workshop_id: workshopId,
                    pu_c_id: puVal,
                    line_num: subVal,
                    csrf: <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
                })
            });
            const res = await resp.json();
            if (res.status === 'success') {
                const row = subInput.closest('tr');
                if (row) {
                    row.dataset.lineNum = subVal;
                    const ws = String(row.dataset.wsOrder || '');
                    const pu = String(puVal || '');
                    const ln = String(subVal || '').padStart(2, '0');
                    row.dataset.sub = ws + pu + ln;
                }
                reorderMatrixFromLines();
                const ind = document.getElementById('saveIndicator');
                ind.classList.add('show');
                clearTimeout(saveTimeout);
                saveTimeout = setTimeout(() => { ind.classList.remove('show'); }, 2500);
            }
        } catch(err) {
            console.error(err);
            alert(<?= __js('prod.setup_vault_line_matrix.failed_to_save_check_connection') ?>);
        }
        
        puInput.style.opacity = '1';
        subInput.style.opacity = '1';
    }
    function uniqueMatrixRows() {
        const seen = new Set();
        const rows = [];
        document.querySelectorAll('tr.matrix-line-row').forEach((r) => {
            const id = String(r.dataset.lineId || '');
            if (!id || seen.has(id)) return;
            seen.add(id);
            rows.push(r);
        });
        rows.sort((a, b) => {
            const sa = parseInt(a.dataset.sub || '0', 10);
            const sb = parseInt(b.dataset.sub || '0', 10);
            if (sa !== sb) return sa - sb;
            return (parseInt(a.dataset.lineId || '0', 10)) - (parseInt(b.dataset.lineId || '0', 10));
        });
        return rows;
    }
    function exportMatrixDots() {
        // Count unique line_id only. Old sort used the last 2 digits of the
        // code (01/02/…) so 2101, 2201 and 2401 sat together and looked like
        // the same line counted three times. One production_line = one dot.
        const rows = uniqueMatrixRows();
        const byWs = {};
        MATRIX_WS.forEach((w) => { byWs[w.id] = { meta: w, lines: [] }; });
        rows.forEach((r) => {
            const id = parseInt(r.dataset.wsId || '0', 10);
            if (!byWs[id]) return;
            byWs[id].lines.push({
                name: r.dataset.lineName || '',
                num: r.dataset.lineNum || '',
                id: r.dataset.lineId || '',
                sub: r.dataset.sub || ''
            });
        });
        const groups = MATRIX_WS.map((w) => byWs[w.id]).filter(Boolean);
        const counted = groups.reduce((n, g) => n + g.lines.length, 0);
        let summary = '';
        groups.forEach((g) => {
            const dots = g.lines.map(() => '<span class="dot ' + dotClass(g) + '"></span>').join('');
            summary += '<tr><td><span class="dot ' + dotClass(g) + '"></span> ' +
                escapeHtml(g.meta.order + ' — ' + g.meta.name) + '</td><td>' + g.lines.length +
                '</td><td class="dots">' + (dots || '—') + '</td></tr>';
        });
        summary += '<tr><th>' + escapeHtml(<?= __js('common.total') ?>) + '</th><th>' + counted + '</th><td></td></tr>';
        let where = '<tr><th>' + escapeHtml(<?= __js('th.code') ?>) + '</th><th>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.line') ?>) + '</th>';
        groups.forEach((g) => { where += '<th>' + escapeHtml(g.meta.name) + '</th>'; });
        where += '</tr>';
        rows.forEach((r) => {
            const wid = parseInt(r.dataset.wsId || '0', 10);
            where += '<tr><td class="code">' + escapeHtml(r.dataset.sub || '') + '</td><td class="nm">' +
                escapeHtml(r.dataset.lineName || '') + '</td>';
            groups.forEach((g) => {
                const here = g.meta.id === wid;
                where += '<td class="c">' + (here ? '<span class="dot ' + dotClass(g) + '"></span>' : '') + '</td>';
            });
            where += '</tr>';
        });
        /* The popup inherits this page's strict policy and loads no runtime, so it carries no inline
           style or handler: each workshop colour is a class rule in the nonced block (validated as a hex
           colour - it comes from the database), and the print button is wired from here. */
        const colourRules = groups.map((g) => '.' + dotClass(g) + '{background:' + safeColour(g.meta.color) + '}').join('');
        const html = '<!DOCTYPE html><html lang="' + document.documentElement.lang + '" dir="' + document.documentElement.dir + '"><head><meta charset="UTF-8"><title>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.dots_title') ?>) + '</title><style nonce="' + WCC.cn + '">' +
            'body{font-family:Segoe UI,Arial,sans-serif;padding:24px;color:#0f172a}' +
            'h1{font-size:1.4em;margin:0 0 6px} .sub{color:#64748b;margin:0 0 20px}' +
            'table{border-collapse:collapse;width:100%;margin:0 0 28px;font-size:13px}' +
            'th,td{border:1px solid #e2e8f0;padding:6px 8px;text-align:start;white-space:nowrap}' +
            'th{background:#f1f5f9} .c{text-align:center}' +
            'td.nm{max-width:280px;overflow:hidden;text-overflow:ellipsis}' +
            'td.code{font-family:Consolas,monospace;color:#475569;width:4.5em}' +
            '.dot{display:inline-block;width:12px;height:12px;border-radius:50%;margin:1px;vertical-align:middle}' +
            '.dots{letter-spacing:1px} .print-btn{margin-bottom:16px;padding:8px 16px} @media print { button{display:none} }' + colourRules +
            '</style></head><body>' +
            '<button id="wccDotsPrint" class="print-btn">' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.print_save_pdf') ?>) + '</button>' +
            '<h1>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.production_lines') ?>) + '</h1><p class="sub">' + escapeHtml(tn('prod.setup_vault_line_matrix.unique_lines', counted)) + '</p>' +
            '<h2>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.how_many') ?>) + '</h2><table><tr><th>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.workshop') ?>) + '</th><th>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.count') ?>) + '</th><th>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.dots') ?>) + '</th></tr>' + summary + '</table>' +
            '<h2>' + escapeHtml(<?= __js('prod.setup_vault_line_matrix.where') ?>) + '</h2><table>' + where + '</table></body></html>';
        const w = window.open('', 'WccMatrixDots', 'width=1100,height=800');
        if (!w) { alert(<?= __js('prod.setup_vault_line_matrix.popup_blocked') ?>); return; }
        w.document.write(html);
        w.document.close();
        const pb = w.document.getElementById('wccDotsPrint');
        if (pb) { pb.addEventListener('click', () => w.print()); }
    }
    function dotClass(g) { return 'ws' + (parseInt(g.meta.id, 10) || 0); }
    function safeColour(c) { return /^#[0-9a-fA-F]{3,8}$/.test(String(c)) ? c : '#94a3b8'; }
    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }
</script>
</body>
</html>
