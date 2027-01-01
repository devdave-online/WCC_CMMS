<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/csrf.php';   /* the documents dialog posts with the token (DR-07 A16) */
/**
 * Tooling Registry — 1:1 layout clone of equipment.php
 * Same CSS, same markup skeleton, same column count, same accordion.
 * Only data/fields differ.
 */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_toolings');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/currency.php';   /* amounts are in the plant's currency */
$pdo = get_wcc_db_connection();
$plant_currency = wcc_plant_currency($pdo);

/* OB1.5.0 (P1): was fetch-everything. The bom_count subquery runs once per returned
   row, so limiting the page also bounds that work. */
$pg = wcc_page_params(50);
[$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
    't.tooling_code', 't.tooling_name', 't.category', 't.tooling_type',
    't.barcode', 't.asset_tag', 't.serial_number', 't.status', 't.location',
    'e.equip_name', 'w.name',
]);
$joins = ' FROM toolings t
           LEFT JOIN equipment e ON e.equip_id = t.linked_equip_id
           LEFT JOIN workshops w ON w.workshop_id = t.workshop_id
           WHERE t.deleted_at IS NULL' . ($searchSql ? ' AND ' . $searchSql : '');
$tail  = ' ORDER BY t.tooling_id ASC' . wcc_limit_clause($pg);
$totalItems = 0;
try {
    $c = $pdo->prepare('SELECT COUNT(*)' . $joins); $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT t.*, e.equip_name AS linked_equip_name, w.name AS workshop_name,
        (SELECT COUNT(*) FROM tooling_bom b WHERE b.tooling_id = t.tooling_id) AS bom_count' . $joins . $tail);
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    /* tooling_bom absent - same query without the count */
    try {
        $c = $pdo->prepare('SELECT COUNT(*)' . $joins); $c->execute($searchBind);
        $totalItems = (int)$c->fetchColumn();
        $stmt = $pdo->prepare('SELECT t.*, e.equip_name AS linked_equip_name, w.name AS workshop_name, 0 AS bom_count' . $joins . $tail);
        $stmt->execute($searchBind);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e2) {
        wcc_user_error(__('error.load.tooling'), $e2->getMessage());
    }
}

$statusClass = [
    'Available'       => 'badge-low',
    'In Use'          => 'badge-high',
    'Maintenance'     => 'badge-normal',
    'Calibration Due' => 'badge-critical',
    'Retired'         => 'badge-normal',
];

$page_title = __('nav.tooling');
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        /* EXACT copy of equipment.php page styles — do not add table width hacks */
        #ledgerSearch { width: min(360px, 100%); }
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
        .data-pair {
            margin-bottom: 8px;
            font-size: 0.9em;
        }
        .data-pair strong {
            color: var(--text-secondary);
            display: inline-block;
            width: 140px;
        }
        .data-pair span {
            color: var(--text-primary);
            font-family: monospace;
        }

        
        .search-input {
            padding: 10px 15px;
            border-radius: 20px;
            border: 1px solid var(--panel-border);
            background: var(--panel-bg);
            color: var(--text-primary);
            width: 300px;
            transition: border 0.3s;
        }
        .search-input:focus {
            outline: none;
            border-color: var(--text-accent);
        }
        
            to { opacity: 1; transform: translateY(0); }
        }
        .cal-overdue { color: var(--danger); font-weight: 700; }
        .cal-soon { color: #f59e0b; font-weight: 600; }
        /* Candy pills for calibration due (override active/inactive confusion) */
        .cal-pill { padding: 2px 8px; border-radius: 10px; font-size: 0.8em; display: inline-block; }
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
        <div class="page-header">
            <h1><?= __e('nav.tooling') ?></h1>
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;" aria-hidden="true">🔍</span>
                        <input type="text" id="ledgerSearch" aria-label="<?= __e('search.aria_tooling') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;" data-on-keyup="handleSearchInput(event)" placeholder="<?= __e('search.placeholder_tooling') ?>"
                        >
                    
                </div>
            </div>
        </div>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
        <?= wcc_pager_html($pg, $totalItems, 'toolings') ?>
        <table class="data-table" id="ledgerTable">
            <thead>
                <tr>
                    <!-- Same 6-column layout as equipment.php (Name | Code | Category | Status | Plant/Equip | Meta) -->
                    <th  class="col-main"><?= __e('eam.toolings.tooling_name') ?></th>
                    <th  class="col-min"><?= __e('eam.toolings.code') ?></th>
                    <th  class="col-min"><?= __e('eam.toolings.category') ?></th>
                    <th  class="col-min"><?= __e('eam.toolings.status') ?></th>
                    <th  class="col-min"><?= __e('eam.toolings.equipment_location') ?></th>
                    <th  class="col-min"><?= __e('eam.toolings.cal_due') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('eam.toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $i):
                    $cid = (int)$i['tooling_id'];
                    $st = $i['status'] ?? 'Available';
                    $badge = $statusClass[$st] ?? 'badge-normal';
                    $cal = $i['calibration_due'] ?? null;
                    $calClass = '';
                    $calPill = 'status-closed'; // green when on track
                    $calLabel = !empty($cal) ? $cal : __('common.na');
                    if ($cal) {
                        $ts = strtotime($cal . ' 23:59:59');
                        if ($ts !== false && $ts < time()) {
                            $calClass = 'cal-overdue';
                            $calPill = 'status-open'; // red candy when overdue
                            $calLabel = $cal . ' ⚠';
                        } elseif ($ts !== false && $ts < strtotime('+60 days')) {
                            $calClass = 'cal-soon';
                            $calPill = 'status-pending'; // amber when due soon
                        }
                    }
                    $equipLoc = trim(
                        (!empty($i['linked_equip_name']) ? $i['linked_equip_name'] : __('eam.setup_vault_toolings.unallocated_value'))
                        . ' / '
                        . (!empty($i['location']) ? $i['location'] : __('common.na'))
                    );
                ?>
                <tr class="parent-row" data-id="<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>">
                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent);">
                        <span class="row-arrow">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                        </span>
                        <?= htmlspecialchars($i['tooling_name'] ?? '') ?>
                        <span data-cn="<?= WCC_CN ?>" data-css="display:none;"><?= htmlspecialchars($i['barcode'] ?? '') ?> <?= htmlspecialchars($i['asset_tag'] ?? '') ?></span>
                    </td>
                    <td data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 0.8em; color: var(--text-secondary);"><?= htmlspecialchars(!empty($i['tooling_code']) ? $i['tooling_code'] : __('common.na')) ?></td>
                    <td><?= !empty($i['category']) ? htmlspecialchars(__enum('tooling.category', $i['category'])) : __e('common.na') ?></td>
                    <td data-search="|<?= htmlspecialchars(strtoupper($st)) ?>|<?= htmlspecialchars(str_replace(' ', '', strtoupper($st))) ?>|<?= htmlspecialchars(mb_strtoupper(__enum('tooling.status', $st))) ?>|">
                        <span class="<?= htmlspecialchars((string)($badge), ENT_QUOTES, 'UTF-8') ?> prio-badge"><?= htmlspecialchars(__enum('tooling.status', $st)) ?></span>
                    </td>
                    <td><?= htmlspecialchars($equipLoc) ?></td>
                    <td data-search="|<?= htmlspecialchars(strtoupper(preg_replace('/\s*⚠\s*/u', '', $calLabel))) ?>|<?= $calClass === 'cal-overdue' ? 'OVERDUE|WARN|WARNING|' : ($calClass === 'cal-soon' ? 'SOON|DUE SOON|' : '') ?><?= htmlspecialchars(strtoupper($calLabel)) ?>|">
                        <span class="cal-pill <?= htmlspecialchars((string)($calPill), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($calClass), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($calLabel) ?></span>
                    </td>
                </tr>
                <tr id="acc-<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>" class="child-row">
                    <td colspan="12">
                        <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">

                            <div class="layer-panel">
                                <h4><?= __e('eam.toolings.identity_oem_context') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.toolings.code_label') ?>:</strong> <span><?= htmlspecialchars(!empty($i['tooling_code']) ? $i['tooling_code'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.type_label') ?>:</strong> <span><?= htmlspecialchars(!empty($i['tooling_type']) ? $i['tooling_type'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.barcode') ?>:</strong> <span><?= htmlspecialchars(!empty($i['barcode']) ? $i['barcode'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.asset_tag') ?>:</strong> <span><?= htmlspecialchars(!empty($i['asset_tag']) ? $i['asset_tag'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.oem_brand') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_brand']) ? $i['oem_brand'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.oem_model') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_model']) ? $i['oem_model'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.toolings.serial_no') ?>:</strong> <span><?= htmlspecialchars(!empty($i['serial_number']) ? $i['serial_number'] : __('common.na')) ?></span></div>
                            </div>

                            <div class="layer-panel">
                                <h4><?= __e('eam.toolings.allocation') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.toolings.equipment_label') ?>:</strong> <span><?= htmlspecialchars(!empty($i['linked_equip_name']) ? $i['linked_equip_name'] : __('eam.setup_vault_toolings.unallocated_value')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('common.location') ?>:</strong> <span><?= htmlspecialchars(!empty($i['location']) ? $i['location'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('filter.workshop') ?>:</strong> <span><?= htmlspecialchars(!empty($i['workshop_name']) ? $i['workshop_name'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.owner_dept') ?>:</strong> <span><?= htmlspecialchars(!empty($i['owner_dept']) ? $i['owner_dept'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.condition') ?>:</strong> <span><?= !empty($i['condition_rating']) ? htmlspecialchars(__enum('tooling.condition', $i['condition_rating'])) : __e('common.na') ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.equipment.bom_spares') ?>:</strong> <span><a href="#" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);" data-on-click="openBOMModal(<?= $cid ?>, '<?= htmlspecialchars(addslashes($i['tooling_name'] ?? '')) ?>'); return false;"><?= __e('eam.equipment.view_linked_parts') ?></a><?php if ((int)($i['bom_count'] ?? 0) > 0): ?> <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">(<?= (int)$i['bom_count'] ?>)</span><?php endif; ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.documents') ?>:</strong> <span><a href="#" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent);" data-on-click="openToolingDocsModal(<?= (int)$cid ?>, <?= wcc_jsa((string)($i['tooling_name'] ?? '')) ?>); return false;"><?= __e('eam.toolings.view_docs') ?></a></span></div>
                            </div>

                            <div class="layer-panel">
                                <h4><?= __e('eam.toolings.metrology_notes') ?></h4>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.last_cal') ?>:</strong> <span><?= htmlspecialchars(!empty($i['last_calibration']) ? $i['last_calibration'] : __('common.na')) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.cal_due') ?>:</strong> <span class="cal-pill <?= htmlspecialchars((string)($calPill), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($calClass), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($calLabel) ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.purchase') ?>:</strong> <span><?= htmlspecialchars(!empty($i['purchase_date']) ? $i['purchase_date'] : __('common.na')) ?><?= isset($i['cost']) && $i['cost'] !== null && $i['cost'] !== '' ? htmlspecialchars(' · ' . wcc_fx_money((float)$i['cost'], $plant_currency)) : '' ?></span></div>
                                <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.notes') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="font-family:inherit;"><?= htmlspecialchars(!empty($i['notes']) ? $i['notes'] : __('common.na')) ?></span></div>
                            </div>

                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </main>

<!-- BOM Modal — same pattern as equipment.php -->
<div id="wccBomModal" class="wcc-modal" data-cn="<?= WCC_CN ?>" data-css="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center;">
    <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 30px; width: 90%; max-width: 600px; box-shadow: 0 15px 40px rgba(0,0,0,0.4);">
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 id="bomModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-accent);"><?= __e('eam.equipment.linked_bom_spares') ?></h3>
            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('wccBomModal').style.display='none'" data-css="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5em; line-height: 1;">&times;</button>
        </div>
        <input type="text" id="bomSearch" aria-label="<?= __e('eam.toolings.search_linked_parts') ?>" placeholder="<?= __e('search.placeholder_linked_parts') ?>" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; border-radius: 6px; border: 1px solid var(--panel-border); background: var(--input-bg); color: var(--text-primary); margin-bottom: 15px; box-sizing: border-box;" data-on-keyup="filterBOM()">
        <div data-cn="<?= WCC_CN ?>" data-css="max-height: 400px; overflow-y: auto;">
            <table class="wcc-table" data-cn="<?= WCC_CN ?>" data-css="width: 100%; text-align: left;">
                <thead><tr><th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);"><?= __e('eam.vault_equipment.part_name') ?></th><th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);">SKU</th><th data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border);"><?= __e('eam.equipment.qty') ?></th></tr></thead>
                <tbody id="bomTableBody">
                    <tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px;"><?= __e('common.loading') ?></td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Documents Modal: the list; manage_toolings uploads and deletes here (DR-07 A16) -->
<div id="wccDocsModal" class="wcc-modal" data-cn="<?= WCC_CN ?>" data-css="display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.6); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); z-index: 9999; align-items: center; justify-content: center;">
    <div class="wcc-modal-content" data-cn="<?= WCC_CN ?>" data-css="background: var(--panel-bg); border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 30px; width: 90%; max-width: 600px; box-shadow: 0 15px 40px rgba(0,0,0,0.4);">
        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 id="docsModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin: 0; color: var(--text-accent);"><?= __e('eam.toolings.tooling_documents') ?></h3>
            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('wccDocsModal').style.display='none'" data-css="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5em; line-height: 1;">&times;</button>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="max-height: 400px; overflow-y: auto; display: flex; flex-direction: column; gap: 10px;" id="docsListContainer">
            <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px; color: var(--text-secondary);"><?= __e('common.loading') ?></div>
        </div>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
    // Same modal pattern as equipment.php — fetch live BOM via API
    async function openBOMModal(toolingId, toolingName) {
        document.getElementById('bomModalTitle').innerText = t('eam.equipment.linked_bom_for', { name: toolingName });
        document.getElementById('wccBomModal').style.display = 'flex';
        document.getElementById('bomTableBody').innerHTML = '<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px;">' + escapeHtml(t('common.loading')) + '</td></tr>';
        document.getElementById('bomSearch').value = '';

        try {
            const resp = await fetch('/api/get_tooling_bom.php?tooling_id=' + toolingId);
            const result = await resp.json();
            if (result.status === 'success') {
                if (!result.data || result.data.length === 0) {
                    document.getElementById('bomTableBody').innerHTML = '<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; padding: 20px; color: var(--text-secondary);">' + escapeHtml(t('eam.equipment.no_linked_parts')) + '</td></tr>';
                    return;
                }
                let html = '';
                const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                result.data.forEach(p => {
                    html += `<tr>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: var(--text-primary);">${esc(p.part_name)}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: var(--text-secondary);">${esc(p.sku)}</td>
                        <td data-cn="<?= WCC_CN ?>" data-css="padding: 10px; border-bottom: 1px solid var(--panel-border); color: var(--text-secondary);">${esc(p.quantity)}</td>
                    </tr>`;
                });
                document.getElementById('bomTableBody').innerHTML = html;
            } else {
                const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                document.getElementById('bomTableBody').innerHTML = `<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; color: #ef4444;">${esc(result.message)}</td></tr>`;
            }
        } catch (e) {
            document.getElementById('bomTableBody').innerHTML = `<tr><td colspan="3" data-cn="<?= WCC_CN ?>" data-css="text-align: center; color: #ef4444;">${escapeHtml(t('eam.equipment.error_loading_bom'))}</td></tr>`;
        }
    }

    function filterBOM() {
        const q = document.getElementById('bomSearch').value.toLowerCase();
        const rows = document.getElementById('bomTableBody').getElementsByTagName('tr');
        for (let r of rows) {
            if (r.cells.length < 3) continue;
            const text = r.innerText.toLowerCase();
            r.style.display = text.includes(q) ? '' : 'none';
        }
    }

    /* DR-07 A16: the list, and for manage_toolings upload and delete (js/wcc-docs.js) */
    function openToolingDocsModal(toolingId, toolingName) {
        return wccDocsOpen({ entity: 'tooling', id: toolingId, name: toolingName, canEdit: <?= can('manage_toolings') ? 'true' : 'false' ?>,
                             csrf: <?= json_encode(wcc_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> });
    }
</script>
<?= wcc_pager_script($pg, $totalItems) ?>
<script src="<?= wcc_asset('/js/wcc-docs.js') ?>"></script>
</body>
</html>
