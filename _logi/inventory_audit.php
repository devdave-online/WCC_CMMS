<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
// Same gate as inventory list / nav: only RBAC holders of view_inventory may
// audit stock movements (direct URL must not bypass the sidebar).
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_inventory');

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';


try {
    // Fetch transaction history
    /* OB1.5.0 (P1): was a hard LIMIT 500, which silently hid everything older than
       the 500th entry with no indication any rows were missing. Paged instead. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'p.part_name',
        'p.internal_code',
        'u.username',
        'l.reason',
        'l.notes',
        'l.reference_type',
    ]);
    $base = ' FROM inventory_ledger l
               LEFT JOIN inventory_parts p ON l.part_id = p.part_id
               LEFT JOIN users u ON l.actor_user_id = u.user_id
               WHERE 1=1' . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT l.*, p.part_name, p.internal_code, u.username' . $base . ' ORDER BY l.created_at DESC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    wcc_user_error(__('error.load.page'), '[WCC inventory_audit] ' . $e->getMessage());
}
?>
<?php
$page_title = __('admin.tile.inventory_audit');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .filter-token { background: var(--panel-bg); border: 1px solid var(--text-accent); border-radius: 16px; padding: 4px 12px; font-size: 0.85em; color: var(--text-primary); display: flex; align-items: center; gap: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); backdrop-filter: blur(10px); animation: fadeIn 0.2s ease-out; }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: var(--danger); font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
        
        .items-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .items-table th, .items-table td { padding: 12px 10px; text-align: left; border-bottom: 1px solid rgba(255,255,255,0.05); font-size: 0.9em; }
        .items-table th { color: var(--text-secondary); text-transform: uppercase; font-size: 0.8em; letter-spacing: 0.5px; border-bottom: 1px solid rgba(255,255,255,0.2); }
        .items-table tbody tr { transition: background 0.2s; }
        .items-table tbody tr:hover { background: rgba(255,255,255,0.05); }

        .qty-badge { padding: 4px 10px; border-radius: 12px; font-weight: bold; font-size: 0.9em; display: inline-block; min-width: 40px; text-align: center; }
        .qty-positive { background: rgba(16, 185, 129, 0.2); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.4); }
        .qty-negative { background: rgba(239, 68, 68, 0.2); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.4); }
        .qty-zero { background: rgba(148, 163, 184, 0.2); color: #94a3b8; border: 1px solid rgba(148, 163, 184, 0.4); }
        
        /* Accordion CSS */
        .parent-row { cursor: pointer; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); }
        .parent-row:hover { background: rgba(255, 255, 255, 0.08); box-shadow: 0 4px 12px rgba(0,0,0,0.2); z-index: 10; position: relative; }
        .child-row { display: none; background: rgba(0,0,0,0.4); backdrop-filter: blur(10px); border-bottom: 1px solid rgba(255,255,255,0.05); transition: all 0.3s; }
        .child-row.open { display: table-row; animation: slideDown 0.3s ease-out; }
        .child-content { padding: 25px; border-left: 4px solid var(--text-accent); background: linear-gradient(90deg, rgba(56, 189, 248, 0.05), transparent); }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        .row-arrow svg { transition: transform 0.3s; width: 18px; height: 18px; vertical-align: middle; margin-right: 8px; color: var(--text-secondary); }
        .parent-row.open .row-arrow svg { transform: rotate(90deg); color: var(--text-accent); }
        .audit-load-failed { color: #ef4444; }
    </style>
    <script nonce="<?= WCC_CN ?>">
        // --- Restore Search Logic ---
        
        function handleSearchInput(ev) {
            filterTable();
        }

        function filterTable() {
            var globalInput = document.getElementById("ledgerSearch");
            var globalFilter = globalInput ? globalInput.value.toUpperCase() : "";
            var table = document.querySelector(".data-table"); // Find the table
            if(!table) return;
            var tr = table.getElementsByClassName("parent-row");
            var colFilters = document.querySelectorAll(".col-filter");

            for (let i = 0; i < tr.length; i++) {
                let matchFound = true;
                let tds = tr[i].getElementsByTagName("td");

                const cellMatch = (typeof wccTableCellMatches === 'function')
                    ? wccTableCellMatches
                    : function (cell, q) {
                        const txt = (cell.textContent || cell.innerText || '').toUpperCase();
                        return txt.indexOf(String(q || '').toUpperCase()) !== -1;
                    };

                // Column filters
                for (let input of colFilters) {
                    let colIdx = parseInt(input.getAttribute("data-col"));
                    let q = input.value.toUpperCase();
                    if (q !== "") {
                        let cell = tds[colIdx];
                        if (cell && !cellMatch(cell, q)) { matchFound = false; break; }
                    }
                }

                // Dropdown Candy Filters
                if (typeof activeCandyFilters !== 'undefined') {
                    if (matchFound && activeCandyFilters.Workshop && activeCandyFilters.Workshop.length > 0) {
                        let rPlant = tr[i].getAttribute('data-plant') || '';
                        if (!activeCandyFilters.Workshop.includes(rPlant)) matchFound = false;
                    }
                    if (matchFound && activeCandyFilters.Line && activeCandyFilters.Line.length > 0) {
                        let rLine = tr[i].getAttribute('data-line') || '';
                        if (!activeCandyFilters.Line.includes(rLine)) matchFound = false;
                    }
                    if (matchFound && activeCandyFilters.Category && activeCandyFilters.Category.length > 0) {
                        let rCat = tr[i].getAttribute('data-cat') || '';
                        if (!activeCandyFilters.Category.includes(rCat)) matchFound = false;
                    }
                }

                // Global filter
                if (matchFound && globalFilter !== "") {
                    let globalMatch = false;
                    for (let j = 0; j < tds.length; j++) {
                        if (tds[j] && cellMatch(tds[j], globalFilter)) { globalMatch = true; break; }
                    }
                    if (!globalMatch) matchFound = false;
                }

                if (matchFound) {
                    tr[i].style.display = "";
                } else {
                    tr[i].style.display = "none";
                    tr[i].classList.remove('is-expanded');
                    let nextRow = tr[i].nextElementSibling;
                    if (nextRow && nextRow.classList.contains('child-row')) {
                        nextRow.style.display = "none";
                    }
                }
            }
        
            if (typeof wccRefreshSearchMatchCount === 'function') {
                let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
                wccRefreshSearchMatchCount(tr, globalFilter !== '' || anyColFilter);
            }
        }
    

        /* A referenced row loads its work-order / purchase-order details the first time it is
           expanded (the accordion itself is the global one in wcc-ui.js). The row used to carry an
           onclick built as a PHP string and then HTML-escaped - it reached the page as text and never
           ran - and "not loaded yet" was a comparison with the English placeholder, which the
           translated placeholder never equals. Loaded state is now a flag. */
        const AUDIT_LOAD_FAILED = <?= __js('logi.inventory_audit.load_failed') ?>;
        document.addEventListener('click', function (e) {
            const row = e.target.closest('tr.parent-row[data-ledger]');
            if (!row) return;
            const detailsRow = document.getElementById('audit-details-' + row.dataset.ledger);
            const contentDiv = detailsRow ? detailsRow.querySelector('.child-content') : null;
            if (!contentDiv || contentDiv.dataset.loaded === '1') return;
            contentDiv.dataset.loaded = '1';
            fetch('ajax_get_audit_details.php?type=' + encodeURIComponent(row.dataset.refType) + '&id=' + encodeURIComponent(row.dataset.refId))
                .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.text(); })
                .then(function (html) { contentDiv.innerHTML = html; /* this app's own server-escaped fragment */ })
                .catch(function () {
                    contentDiv.dataset.loaded = '0';
                    contentDiv.textContent = AUDIT_LOAD_FAILED;
                    contentDiv.classList.add('audit-load-failed');
                });
        });
        // search match count init — show total on load
        (function () {
            function wccInitSearchMatchCount() {
                if (typeof filterTable === 'function') filterTable();
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', wccInitSearchMatchCount);
            } else {
                wccInitSearchMatchCount();
            }
        })();
    </script>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
        <h1><?= __e('admin.tile.inventory_audit') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                    <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_audit') ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>
            </div>
            <?php if (wcc_admin_panel_opens()): ?>
            <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
            <?php endif; ?>
        </div>
    </div>
    
    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
    
    <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
        <?= wcc_pager_html($pg, $totalItems, 'transactions') ?>
        <table class="items-table" id="auditTable">
            <thead>
                <tr>
                    <th  class="col-min"><?= __e('logi.inventory_audit.date_time') ?></th>
                    <th  class="col-main"><?= __e('logi.inventory_audit.part_name') ?></th>
                    <th  class="col-min"><?= __e('logi.inventory_audit.sku_internal_code') ?></th>
                    <th  class="col-min"><?= __e('logi.inventory_audit.change') ?></th>
                    <th  class="col-main"><?= __e('logi.inventory_audit.reason') ?></th>
                    <th  class="col-min"><?= __e('logi.inventory_audit.reference') ?></th>
                    <th  class="col-min"><?= __e('logi.inventory_audit.actor') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="6" placeholder="<?= __e('logi.inventory_audit.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($transactions as $t): 
                    $qty = (int)$t['change_qty'];
                    if ($qty > 0) {
                        $qtyClass = 'qty-positive';
                        $qtyStr = '+' . $qty;
                    } elseif ($qty < 0) {
                        $qtyClass = 'qty-negative';
                        $qtyStr = $qty;
                    } else {
                        $qtyClass = 'qty-zero';
                        $qtyStr = '0';
                    }
                    
                    $hasRef = (!empty($t['reference_type']) && !empty($t['reference_id']));
                    $isClickable = $hasRef && in_array($t['reference_type'], ['work_orders', 'purchase_orders']);
                    $rowClass = $isClickable ? 'parent-row' : '';
                    /* the details loader reads these (see the script above); each value escaped once */
                    $rowAttrs = $isClickable
                        ? ' data-ledger="' . (int)$t['ledger_id'] . '" data-ref-type="' . htmlspecialchars((string)$t['reference_type'], ENT_QUOTES, 'UTF-8')
                          . '" data-ref-id="' . htmlspecialchars((string)$t['reference_id'], ENT_QUOTES, 'UTF-8') . '"'
                        : '';
                    
                    /* was an English map whose fallback was escaped here AND again at output */
                    $reasonLabel = __enum('inv.reason', (string)$t['reason']);
                ?>
                <tr class="<?= htmlspecialchars((string)($rowClass), ENT_QUOTES, 'UTF-8') ?>"<?= $rowAttrs ?>>
                    <td data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; color:var(--text-secondary);">
                        <?php if($isClickable): ?>
                        <span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span>
                        <?php endif; ?>
                        <?= wcc_date('M j, Y H:i', strtotime((string)$t['created_at'])) ?>
                    </td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-primary);"><?= htmlspecialchars($t['part_name'] ?? __('logi.inventory_audit.unknown_part')) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);"><?= htmlspecialchars($t['internal_code'] ?? '—') ?></td>
                    <td><span class="qty-badge <?= htmlspecialchars((string)($qtyClass), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($qtyStr), ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td>
                        <span data-cn="<?= WCC_CN ?>" data-css="background:rgba(255,255,255,0.05); padding:4px 8px; border-radius:8px; font-size:0.85em; border:1px solid rgba(255,255,255,0.1);">
                            <?= htmlspecialchars((string)($reasonLabel), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php if (!empty($t['notes'])): /* OP-96: why this row differs from what was entered; it was searchable and never shown */ ?>
                        <div dir="auto" data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary); margin-top:4px;"><?= htmlspecialchars((string)$t['notes'], ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($t['reference_type']) && !empty($t['reference_id'])): ?>
                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; text-transform:uppercase;"><?= htmlspecialchars(__enum('inv.ref', (string)$t['reference_type'])) ?>:</span> 
                            <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars((string)$t['reference_id']) ?></strong>
                        <?php else: ?>
                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; background:rgba(0,0,0,0.2); padding:2px 8px; border-radius:12px; font-size:0.85em; border:1px solid rgba(255,255,255,0.05);">
                            👤 <?= htmlspecialchars($t['username'] ?? __('logi.inventory_audit.system_user')) ?>
                        </span>
                    </td>
                </tr>
                <?php if ($isClickable): ?>
                <tr class="child-row" id="audit-details-<?= htmlspecialchars((string)($t['ledger_id']), ENT_QUOTES, 'UTF-8') ?>">
                    <td colspan="7" data-cn="<?= WCC_CN ?>" data-css="padding:0;">
                        <div class="child-content"><?= __e('logi.inventory_audit.loading_details') ?></div>
                    </td>
                </tr>
                <?php endif; ?>
                <?php endforeach; ?>
                <?php if (empty($transactions)): ?>
                <tr>
                    <td colspan="7" data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:30px; color:var(--text-secondary);"><?= __e('logi.inventory_audit.no_transactions') ?></td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</main>

<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>
