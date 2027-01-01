<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_inventory');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… style handlers
require_once __DIR__ . '/../inc/icons.php';
require_once __DIR__ . '/../inc/stock_status.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';


try {
    /* OB1.5.0 (P1): was every part on every request. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'part_name',
        'internal_code',
        'vendor_sku',
        'oem_name',
        'oem_part_number',
        'standardized_desc',
    ]);
    $base = ' FROM inventory_parts WHERE 1=1' . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT *' . $base . ' ORDER BY part_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    /* who supplies each part, for its details (2026-10-28: they never named the vendor) - one query for the page */
    $vendorName = [];
    $vids = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)($r['primary_vendor_id'] ?? 0), $items))));
    if ($vids !== []) {
        $vs = $pdo->prepare('SELECT vendor_id, vendor_name FROM vendors_suppliers WHERE vendor_id IN (' . implode(',', array_fill(0, count($vids), '?')) . ')');
        $vs->execute($vids);
        $vendorName = array_column($vs->fetchAll(PDO::FETCH_ASSOC), 'vendor_name', 'vendor_id');
    }

    // Two lookup SETS, each computed once so the row loop stays O(1) per part
    // instead of firing a query per row.

    // Critical spare = fitted to the BOM of any Class-A (line-stopping) machine.
    $criticalSpare = [];
    foreach ($pdo->query("SELECT DISTINCT eb.part_id
                            FROM equipment_bom eb
                            JOIN equipment e ON e.equip_id = eb.equip_id
                           WHERE e.criticality = 'A'")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $criticalSpare[(int)$pid] = true;
    }

    // On order = covered by a purchase order in any in-flight state. This is the
    // exact set inc/reorder.php dedupes against, so the badge and auto-reorder can
    // never disagree about whether a part is already handled.
    $onOrder = [];
    foreach ($pdo->query("SELECT DISTINCT pi.part_id
                            FROM po_items pi
                            JOIN purchase_orders po ON po.po_id = pi.po_id
                           WHERE po.status IN ('Draft','Pending Approval','Issued','Shipped','In Transit','Partially Received')")
                  ->fetchAll(PDO::FETCH_COLUMN) as $pid) {
        $onOrder[(int)$pid] = true;
    }

    $stockCfg = wcc_stock_status_config();

    /* What "Run reorder check" does RIGHT NOW, counted on the server with the sweep's own guards (inc/reorder.php):
       wcc_reorder_sweep() takes every part at or below its minimum with auto_reorder on and lifecycle Active;
       wcc_check_and_reorder() then skips one an open order covers ($onOrder above is that same status list) and,
       for one without a vendor, only sends a low-stock notice. The page states $belowMin; the confirmation in
       front of the button states all three numbers (UX round 2, 2026-10-15: one click used to raise orders). */
    $belowMin = (int)$pdo->query('SELECT COUNT(*) FROM inventory_parts WHERE stock_level <= minimum_threshold')->fetchColumn();
    $sweepNow = ['order' => 0, 'notice' => 0];
    foreach ($pdo->query("SELECT part_id, primary_vendor_id FROM inventory_parts
                           WHERE stock_level <= minimum_threshold AND auto_reorder = 1 AND lifecycle_status = 'Active'")
                  ->fetchAll(PDO::FETCH_ASSOC) as $sp) {
        if (isset($onOrder[(int)$sp['part_id']])) { continue; }
        $sweepNow[empty($sp['primary_vendor_id']) ? 'notice' : 'order']++;
    }
} catch (PDOException $e) { wcc_user_error(__('error.load.inventory'), $e->getMessage()); }

$canRunReorder = can('manage_inventory') || can('approve_purchase_orders');   /* = api/run_reorder_check.php */
$canRequest    = can('create_purchase_requests') && can('view_purchase_requests');   /* = _logi/purchase_requests.php */

/* the short status words the key above the table uses, so a row reads the way the key does; the full sentence
   (stock.state.*) stays the cell's tooltip. no_vendor shares the reorder icon but gets its own words here. */
$statusShort = [
    'healthy'     => __('logi.inventory.legend_healthy'),
    'approaching' => __('logi.inventory.legend_approaching'),
    'reorder'     => __('logi.inventory.legend_reorder'),
    'no_vendor'   => __('logi.inventory.status_no_vendor'),
    'out'         => __('logi.inventory.legend_out'),
    'on_order'    => __('logi.inventory.legend_on_order'),
    'obsolete'    => __('logi.inventory.legend_obsolete'),
];

/* inc/pagination.php writes this hint into the search box as its placeholder; the box is sized to hold it:
   one ch per display column (mb_strwidth counts a full-width character twice) plus the icon padding. */
$searchHintCols = mb_strwidth(__('pager.search_hint', ['count' => number_format($totalItems)]));
?>
<?php
$page_title = __('nav.inventory');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .layer-panel {
            background: transparent !important;
            border: 1px solid var(--panel-border) !important;
            border-radius: 8px;
            padding: 15px;
            box-shadow: none !important;
        }
        .layer-panel h4 {
            margin-top: 0;
            color: var(--text-accent);
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 5px;
            margin-bottom: 15px;
        }
        /* label and value side by side; a long (translated) label wraps inside its own column */
        .details-item { display: grid; grid-template-columns: minmax(7em, 45%) 1fr; gap: 4px 10px; margin-bottom: 8px; font-size: 0.9em; }
        .details-item strong { color: var(--text-secondary); }
        .details-item strong[title] { cursor: help; text-decoration: underline dotted; text-underline-offset: 3px; }
        .details-item span { color: var(--text-primary); font-family: monospace; overflow-wrap: anywhere; }
        .inv-details-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; }
        .inv-detail-actions { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .inv-detail-actions .inv-request-na { color: var(--text-muted); font-size: 0.9em; }

        /* the status column: icon + the key's words (+ the critical-spare star), its full sentence as tooltip */
        .inv-status-cell { white-space: nowrap; }
        .inv-status-cell > span { display: inline-flex; align-items: center; vertical-align: middle; }
        .inv-status-label { margin-inline-start: 6px; font-size: 0.85em; font-weight: 600; color: var(--text-primary); }
        .inv-critical { margin-inline-start: 6px; }
        /* every column filter keeps room for its placeholder, so none collapses to "Fi" */
        .inv-col-filter { width: 100%; min-width: 5.5em; box-sizing: border-box; padding: 4px; border-radius: 4px; border: 1px solid var(--panel-border); background: rgba(0,0,0,0.1); color: var(--text-primary); }
        .inv-reorder-note { margin: 0 0 12px; color: var(--text-secondary); font-size: 0.9em; }
        .inv-reorder-note strong { color: var(--text-primary); }

        /* Stock-status key — teaches the status icons, the way the
           PM calendar explains its dot colours. Theme-aware via design tokens.
           (A stray "to { ... } }" left from a removed @keyframes sat just above this rule until 2026-10-15: the
           extra "}" became part of the next selector, so this whole rule was dropped and the key rendered as a
           bare vertical list.) */
        .stock-legend { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 20px; padding: 12px 20px; margin-bottom: 15px; background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: 10px; box-shadow: 0 1px 3px rgba(0,0,0,0.06); }
        .stock-legend-title { font-size: 0.72em; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-secondary); margin-right: 2px; }
        .stock-legend-sep { width: 1px; align-self: stretch; background: var(--panel-border); margin: 2px 4px; }
        .stock-legend-item { display: flex; align-items: center; gap: 7px; font-size: 0.85em; font-weight: 600; color: var(--text-primary); white-space: nowrap; }
        .stock-legend-item[title] { cursor: help; }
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
            <h1><?= __e('nav.inventory') ?></h1>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
                <?php if ($canRunReorder): ?>
                <?php /* it raises purchase requests at once, so it asks first and says how many (counted above) */ ?>
                <button type="button" id="invReorderBtn" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;"
                        data-below-min="<?= $belowMin ?>" data-would-order="<?= $sweepNow['order'] ?>" data-notice-only="<?= $sweepNow['notice'] ?>"
                        data-on-click="wccConfirmThen(<?= __jsa('logi.inventory.reorder_confirm', ['below' => $belowMin, 'order' => $sweepNow['order'], 'notice' => $sweepNow['notice']]) ?>, <?= __jsa('logi.inventory.run_reorder_check') ?>, wccRunReorderCheck, this)">🔄 <?= __e('logi.inventory.run_reorder_check') ?></button>
                <?php endif; ?>
                <?php /* the stock history - every movement and why - had no way in but an Admin Panel tile, which a Storekeeper
                         does not have (2026-10-28); it asks for the same permission as this page */ ?>
                <a href="/_logi/inventory_audit.php" class="pill-btn" id="invHistoryLink" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">📋 <?= __e('logi.inventory.stock_history') ?></a>
                <div id="searchWrapper" data-cn="<?= WCC_CN ?>" data-css="flex:0 1 auto; min-width:0; max-width:100%;">
                    <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                        <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" aria-label="<?= __e('logi.inventory.search_inventory') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_inventory') ?>" data-hint-cols="<?= $searchHintCols ?>" data-css="width:calc(<?= $searchHintCols ?>ch + 74px); max-width:100%; padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">

                    </div>
                </div>
            </div>
        </div>
        <p class="inv-reorder-note" id="invBelowMin" data-below-min="<?= $belowMin ?>"><?= htmlspecialchars(__n('logi.inventory.below_min_now', $belowMin)) ?>
            <?php if ($canRunReorder): ?> <strong><?= htmlspecialchars(__n('logi.inventory.reorder_would_raise', $sweepNow['order'])) ?></strong><?php endif; ?></p>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>

        <?php
        // Status key for the status column's icons. Icon + colour are read from
        // WCC_STOCK_STATES, so the legend can never drift from what the rows draw.
        // reorder/no_vendor share the red octagon, so one entry stands for both
        // (its tooltip names the nuance); the six visuals below are the full set.
        $legendItems = [
            ['state' => 'healthy',     'label' => __('logi.inventory.legend_healthy')],
            ['state' => 'approaching', 'label' => __('logi.inventory.legend_approaching')],
            ['state' => 'reorder',     'label' => __('logi.inventory.legend_reorder'), 'note' => __('logi.inventory.legend_reorder_note')],
            ['state' => 'out',         'label' => __('logi.inventory.legend_out')],
            ['state' => 'on_order',    'label' => __('logi.inventory.legend_on_order')],
            ['state' => 'obsolete',    'label' => __('logi.inventory.legend_obsolete')],
        ];
        ?>
        <div class="stock-legend" aria-label="<?= __e('logi.inventory.stock_status_key') ?>">
            <span class="stock-legend-title"><?= __e('logi.inventory.status_key') ?></span>
            <?php foreach ($legendItems as $li):
                [$icon, $color, ] = WCC_STOCK_STATES[$li['state']]; ?>
            <div class="stock-legend-item"<?= isset($li['note']) ? ' title="' . htmlspecialchars((string)$li['note']) . '"' : '' ?>>
                <span data-cn="<?= WCC_CN ?>" data-css="color: <?= htmlspecialchars((string)($color), ENT_QUOTES, 'UTF-8') ?>; display:inline-flex;"><?= wcc_icon($icon, ['size' => 18]) ?></span>
                <span><?= htmlspecialchars((string)$li['label']) ?></span>
            </div>
            <?php endforeach; ?>
            <span class="stock-legend-sep"></span>
            <div class="stock-legend-item" title="<?= __e('logi.inventory.critical_spare_fitted_to_a') ?>">
                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--warning); display:inline-flex;"><?= wcc_icon('star-filled', ['size' => 16]) ?></span>
                <span><?= __e('logi.inventory.critical_spare') ?></span>
            </div>
        </div>

        <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
            <?= wcc_pager_html($pg, $totalItems, 'parts') ?>
            <table class="data-table" id="inventoryTable">
                <thead>
                    <?php
                    /* one heading per column and one filter under each: the status icon and the critical-spare star
                       used to be two headless columns, so two filters sat under no heading, one of them 2 letters
                       wide. They are one "Stock status" column now; data-col is the cell index filterTable() reads. */
                    $invCols = [
                        ['label' => __('logi.inventory.name'),          'class' => 'col-main'],
                        ['label' => __('logi.inventory.stock_status'),  'class' => 'col-min'],
                        ['label' => __('logi.inventory.internal_code'), 'class' => 'col-min'],
                        ['label' => __('logi.inventory.stock_level'),   'class' => 'col-min'],
                        ['label' => __('logi.inventory.min_threshold'), 'class' => 'col-min'],
                    ];
                    ?>
                    <tr>
                        <?php foreach ($invCols as $col): ?>
                        <th class="<?= $col['class'] ?>" scope="col"><?= htmlspecialchars((string)$col['label']) ?></th>
                        <?php endforeach; ?>
                    </tr>
                <tr class="filter-row">
                    <?php foreach ($invCols as $ci => $col): ?>
                    <th><input type="text" class="col-filter inv-col-filter" data-col="<?= $ci ?>" placeholder="<?= __e('logi.inventory.filter') ?>" aria-label="<?= __e('logi.filter_by_column', ['column' => $col['label']]) ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()"></th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
            <?php
            foreach($items as $i):
                $pid = (int)$i['part_id'];
                $isCritical = isset($criticalSpare[$pid]);
                $ss = wcc_stock_status($i, isset($onOrder[$pid]), $stockCfg);
            ?>
            <tr class="parent-row" data-id="<?= htmlspecialchars((string)$i['part_id']) ?>">
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent);">
                    <span class="row-arrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </span>
                    <?= htmlspecialchars((string)$i['part_name']) ?>
                </td>
                <?php /* the words are the cell's text (and its accessible name); the icon beside them is decoration */ ?>
                <td class="inv-status-cell" data-state="<?= htmlspecialchars((string)$ss['state']) ?>" title="<?= htmlspecialchars((string)$ss['label']) ?>">
                    <span class="inv-status-icon" data-cn="<?= WCC_CN ?>" data-css="color: <?= htmlspecialchars((string)($ss['color']), ENT_QUOTES, 'UTF-8') ?>;"><?= wcc_icon($ss['icon'], ['size' => 20]) ?></span><span class="inv-status-label"><?= htmlspecialchars($statusShort[$ss['state']] ?? $ss['label']) ?></span>
                    <?php if ($isCritical): ?>
                        <span class="inv-critical" data-cn="<?= WCC_CN ?>" data-css="color:var(--warning);"><?= wcc_icon('star-filled', ['title' => __('logi.inventory.critical_spare_fitted_to_a'), 'size' => 16]) ?></span>
                    <?php endif; ?>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; color: var(--text-secondary);"><?= htmlspecialchars((string)$i['internal_code']) ?></td>
                <td data-cn="<?= WCC_CN ?>" data-css="<?= $i['stock_level'] <= $i['minimum_threshold'] ? 'color: var(--danger); font-weight: bold;' : '' ?>">
                    <?= htmlspecialchars((string)$i['stock_level']) ?>
                </td>
                <td><?= htmlspecialchars((string)$i['minimum_threshold']) ?></td>
            </tr>
            <tr class="child-row" id="details-<?= htmlspecialchars((string)$i['part_id']) ?>">
                <td colspan="5">
                    <div class="child-content inv-details-grid">
                        <?php /* plain words for the trade abbreviations; the abbreviation itself is in the hover help */ ?>
                        <?php if ($canRequest): ?>
                        <div class="inv-detail-actions">
                            <?php if (($i['lifecycle_status'] ?? 'Active') === 'Active'): ?>
                            <a class="pill-btn pill-info pill-sm inv-request-link" href="/_logi/purchase_requests.php?part=<?= $pid ?>" title="<?= __e('logi.inventory.request_part_title') ?>">🛒 <?= __e('logi.inventory.request_part') ?></a>
                            <?php else: ?>
                            <span class="inv-request-na"><?= __e('logi.inventory.request_part_inactive') ?></span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <div class="layer-panel">
                            <h4><?= __e('logi.inventory.sec_identification') ?></h4>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_supplier_part_no') ?>"><?= __e('logi.inventory.l_supplier_part_no') ?></strong> <span><?= htmlspecialchars($i['vendor_sku'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_description') ?></strong> <span><?= htmlspecialchars($i['standardized_desc'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_oem') ?>"><?= __e('logi.inventory.l_manufacturer') ?></strong> <span><?= htmlspecialchars($i['oem_name'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_oem') ?>"><?= __e('logi.inventory.l_manufacturer_part_no') ?></strong> <span><?= htmlspecialchars($i['oem_part_number'] ?? __('common.na')) ?></span></div>
                        </div>
                        <div class="layer-panel">
                            <h4><?= __e('logi.inventory.logistics') ?></h4>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_vendor') ?></strong> <span><?= htmlspecialchars((string)($vendorName[(int)($i['primary_vendor_id'] ?? 0)] ?? __('common.na'))) ?></span></div>
                            <?php /* a value that was never set reads N/A: "0" and "0 days" read as a real maximum and an instant delivery (2026-10-28) */ ?>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_maximum_stock') ?></strong> <span><?= htmlspecialchars(isset($i['maximum_stock']) ? (string)$i['maximum_stock'] : __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_unit_price') ?></strong> <span><?= htmlspecialchars($i['cost_per_unit'] ?? '0.00') ?> <?= htmlspecialchars($i['currency'] ?? 'USD') ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_lead_normal') ?>"><?= __e('logi.inventory.l_lead_normal') ?></strong> <span><?= htmlspecialchars(isset($i['standard_lead_time']) ? __n('logi.inventory.lead_days', (int)$i['standard_lead_time']) : __('common.na')) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_lead_rush') ?>"><?= __e('logi.inventory.l_lead_rush') ?></strong> <span><?= htmlspecialchars(isset($i['expedited_lead_time']) ? __n('logi.inventory.lead_days', (int)$i['expedited_lead_time']) : __('common.na')) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_moq') ?>"><?= __e('logi.inventory.l_min_order_qty') ?></strong> <span><?= htmlspecialchars($i['moq'] ?? '1') ?> <?= htmlspecialchars($i['uom'] ?? __('logi.inventory.uom_each')) ?></span></div>
                        </div>
                        <div class="layer-panel">
                            <h4><?= __e('logi.inventory.storage_tracking') ?></h4>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_warehouse') ?></strong> <span><?= htmlspecialchars($i['warehouse_id'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_location') ?></strong> <span><?= __e('logi.inventory.location_value', ['aisle' => $i['aisle'] ?? '-', 'rack' => $i['rack'] ?? '-', 'shelf' => $i['shelf'] ?? '-', 'bin' => $i['bin_code'] ?? '-']) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_auto_reorder') ?>"><?= __e('logi.inventory.l_auto_reorder') ?></strong> <span><?= __e(!empty($i['auto_reorder']) ? 'common.yes' : 'common.no') ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_serial_number') ?></strong> <span><?= htmlspecialchars($i['serial_number'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_batch') ?></strong> <span><?= htmlspecialchars($i['batch_lot'] ?? __('common.na')) ?></span></div>
                        </div>
                        <div class="layer-panel">
                            <h4><?= __e('logi.inventory.compliance_status') ?></h4>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_condition') ?></strong> <span><?= htmlspecialchars(__enum('inv.condition', $i['part_condition']) ?: __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_lifecycle') ?></strong> <span><?= htmlspecialchars(__enum('inv.lifecycle', $i['lifecycle_status']) ?: __('common.na')) ?></span></div>
                            <div class="details-item"><strong title="<?= __e('logi.inventory.help_eol') ?>"><?= __e('logi.inventory.l_discontinued') ?></strong> <span><?= htmlspecialchars($i['eol_date'] ?? __('common.na')) ?></span></div>
                            <div class="details-item"><strong><?= __e('logi.inventory.l_material_spec_full') ?></strong> <span><?= htmlspecialchars($i['material_spec'] ?? __('common.na')) ?></span></div>
                        </div>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </main>
    <script nonce="<?= WCC_CN ?>">
        const INV_MSG = { checking: <?= __js('logi.inventory.checking') ?>, failed: <?= __js('logi.inventory.reorder_failed') ?>, unreachable: <?= __js('logi.inventory.reorder_unreachable') ?> };
        const INV_TOAST_KEY = 'wcc_inv_reorder_toast';
        /* called only from the confirmation on #invReorderBtn (wccConfirmThen) - the dialog states the counts */
        async function wccRunReorderCheck(btn) {
            const original = btn.textContent;
            btn.disabled = true; btn.textContent = '⏳ ' + INV_MSG.checking;
            try {
                const body = new URLSearchParams({ csrf: '<?= wcc_csrf_token() ?>' });
                const r = await fetch('/api/run_reorder_check.php', { method: 'POST', body, credentials: 'same-origin' });
                const res = await r.json();
                if (res.status === 'success') {
                    if (res.created && res.created.length) {
                        /* requests were raised: reload so the counts on the page (and in the next confirmation)
                           are today's again, and say what happened once the page is back */
                        try { sessionStorage.setItem(INV_TOAST_KEY, String(res.message || '')); } catch (e) { /* storage blocked */ }
                        window.location.reload();
                        return;
                    }
                    showToast(res.message, 'info');
                } else {
                    showToast(res.message || INV_MSG.failed, 'error');
                }
            } catch (e) {
                showToast(INV_MSG.unreachable, 'error');
            } finally {
                btn.disabled = false; btn.textContent = original;
            }
        }
        document.addEventListener('DOMContentLoaded', function () {
            let msg = null;
            try { msg = sessionStorage.getItem(INV_TOAST_KEY); sessionStorage.removeItem(INV_TOAST_KEY); } catch (e) { msg = null; }
            if (msg && typeof showToast === 'function') { showToast(msg, 'success'); }
        });
    </script>
<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>

