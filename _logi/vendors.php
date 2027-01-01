<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_vendors');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';


try {
    /* OB1.5.0 (P1) */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'vendor_name',
        'primary_contact_name',
        'contact_email',
        'contact_phone',
        'vendor_type',
    ]);
    $base = ' FROM vendors_suppliers WHERE 1=1' . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT *' . $base . ' ORDER BY vendor_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
$page_title = __('vendors.title');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .layer-panel {
            background: transparent !important;
            border: 1px solid var(--panel-border) !important;
            padding: 15px;
            border-radius: 8px;
            box-shadow: none !important;
        }
        .data-pair {
            margin-bottom: 8px;
            display: flex;
            font-size: 0.9em;
        }
        .data-pair strong {
            color: var(--text-secondary);
            display: inline-block;
            width: 200px;
        }
        .data-pair span {
            color: var(--text-primary);
            font-family: monospace;
        }
        
        .filter-token { background: var(--panel-bg); border: 1px solid var(--text-accent); border-radius: 16px; padding: 4px 12px; font-size: 0.85em; color: var(--text-primary); display: flex; align-items: center; gap: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); backdrop-filter: blur(10px); animation: fadeIn 0.2s ease-out; }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: var(--danger); font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
    </style>
    <script nonce="<?= WCC_CN ?>">
        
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
        <h1>🏢 <?= __e('vendors.title') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)" placeholder="<?= __e('search.placeholder_vendors') ?>" 
                        
                        data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>
            </div>
        </div>
    </div>
    
    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
    
    <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x: auto;">
        <?= wcc_pager_html($pg, $totalItems, 'vendors') ?>
        <table class="data-table" id="vendorsTable">
            <thead>
                <tr>
                    <th  class="col-min"><?= __e('logi.vendors.vendor_id') ?></th>
                    <th  class="col-main"><?= __e('logi.vendors.vendor_name') ?></th>
                    <th  class="col-min"><?= __e('logi.vendors.type') ?></th>
                    <th  class="col-min"><?= __e('logi.vendors.primary_contact') ?></th>
                    <th  class="col-min"><?= __e('logi.vendors.24_7_hotline') ?></th>
                    <th  class="col-min"><?= __e('logi.vendors.rating') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('logi.vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach($items as $i): ?>
                <tr class="parent-row" data-id="<?= htmlspecialchars((string)($i['vendor_id']), ENT_QUOTES, 'UTF-8') ?>">
                    <td data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; color: var(--text-secondary);">
                        <span class="row-arrow">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                        </span>
                        <?= htmlspecialchars((string)$i['vendor_id']) ?>
                    </td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-accent);"><?= htmlspecialchars((string)$i['vendor_name']) ?></td>
                    <td><span class="prio-badge badge-normal" data-cn="<?= WCC_CN ?>" data-css="background:var(--child-bg); color:var(--text-secondary); border: 1px solid var(--panel-border);"><?= htmlspecialchars(__enum('vendor.type', $i['vendor_type']) ?: __('logi.vendors.uncategorized')) ?></span></td>
                    <td><?= htmlspecialchars($i['primary_contact_name'] ?? __('common.na')) ?></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="color:#ef4444; font-weight:bold;"><?= htmlspecialchars($i['emergency_contact'] ?? __('common.na')) ?></td>
                    <td><?= __e('logi.vendors.rating_of', ['rating' => $i['rating']]) ?></td>
                </tr>
                <tr class="child-row" id="acc-<?= htmlspecialchars((string)($i['vendor_id']), ENT_QUOTES, 'UTF-8') ?>">
                    <td colspan="12">
                        <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr; gap: 20px;">
                            <div class="layer-panel">
                                <h4 data-cn="<?= WCC_CN ?>" data-css="margin-top:0; border-bottom:1px solid var(--panel-border); padding-bottom:5px; color:var(--text-accent);"><?= __e('logi.vendors.master_profile') ?></h4>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_vendor_name') ?></strong> <span><?= htmlspecialchars((string)$i['vendor_name']) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_vendor_type') ?></strong> <span><?= htmlspecialchars(__enum('vendor.type', $i['vendor_type']) ?: __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_primary_contact') ?></strong> <span><?= htmlspecialchars($i['primary_contact_name'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_email') ?></strong> <span><?= htmlspecialchars($i['contact_email'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_direct_phone') ?></strong> <span><?= htmlspecialchars($i['contact_phone'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_emergency') ?></strong> <span data-cn="<?= WCC_CN ?>" data-css="color:#f87171; font-weight:bold;"><?= htmlspecialchars($i['emergency_contact'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_payment_terms') ?></strong> <span><?= htmlspecialchars($i['payment_terms'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_address') ?></strong> <span><?= htmlspecialchars($i['vendor_address'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_shipping_time') ?></strong> <span><?= htmlspecialchars($i['shipping_time'] ?? __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_remarks') ?></strong> <span><?= nl2br(htmlspecialchars($i['vendor_remarks'] ?? __('common.na'))) ?></span></div>
                                <div class="data-pair"><strong><?= __e('logi.vendors.l_added_on') ?></strong> <span><?= htmlspecialchars((string)$i['created_at']) ?></span></div>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</main>

<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>

