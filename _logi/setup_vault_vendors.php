<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_vendors');

// Enterprise centralized DB connection (Phase 1 fix)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
$pdo = get_wcc_db_connection();

try {
    // Handle form submission (Add, Update, Delete)
    $error_message = '';
    $delete_error = '';   /* a refused delete, shown above the list */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();
        wcc_demo_guard_post([], [
            'delete_vendor_id' => 'Vendor delete',
            'vendor_name' => 'Vendor write',
        ]);
        if (isset($_POST['delete_vendor_id'])) {
            /* the delete REST v1 uses too: audited, and a vendor with purchase orders is refused with the reason
               (the foreign key used to turn that into an error page) - 2026-10-21 */
            require_once __DIR__ . '/../inc/vendor_rules.php';
            $del = wcc_vendor_delete($pdo, (int)$_POST['delete_vendor_id'], 'Vendors page');
            if ($del['ok']) {
                header("Location: /_logi/setup_vault_vendors.php");
                exit;
            }
            $delete_error = $del['message'];
        }

        $id = !empty($_POST['vendor_id']) ? $_POST['vendor_id'] : null;
        $name = $_POST['vendor_name'] ?? '';
        $primary_contact = $_POST['primary_contact_name'] ?? '';
        $email = $_POST['contact_email'] ?? '';
        $phone = $_POST['contact_phone'] ?? '';
        $emergency = $_POST['emergency_contact'] ?? '';
        $payment_terms = $_POST['payment_terms'] ?? '';
        $address = $_POST['vendor_address'] ?? '';
        $shipping = $_POST['shipping_time'] ?? '';
        $vendor_type = $_POST['vendor_type'] ?? '';
        $vendor_remarks = $_POST['vendor_remarks'] ?? '';
        $rating = !empty($_POST['rating']) ? $_POST['rating'] : 5.00;
        
        if ($name !== '') {
            try {
                if ($id) {
                // Update
                $sql = "UPDATE vendors_suppliers SET 
                        vendor_name=?, primary_contact_name=?, contact_email=?, contact_phone=?, 
                        emergency_contact=?, payment_terms=?, vendor_address=?, shipping_time=?,
                        vendor_type=?, vendor_remarks=?, rating=? WHERE vendor_id=?";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$name, $primary_contact, $email, $phone, $emergency, $payment_terms, $address, $shipping, $vendor_type, $vendor_remarks, $rating, $id]);
            } else {
                // Insert
                $sql = "INSERT INTO vendors_suppliers 
                        (vendor_name, primary_contact_name, contact_email, contact_phone, emergency_contact, payment_terms, vendor_address, shipping_time, vendor_type, vendor_remarks, rating) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$name, $primary_contact, $email, $phone, $emergency, $payment_terms, $address, $shipping, $vendor_type, $vendor_remarks, $rating]);
            }
            header("Location: /_logi/setup_vault_vendors.php");
            exit;
            } catch (PDOException $e) {
                if ($e->getCode() == 23000 || $e->getCode() == 1062) {
                    /* filled after the lookup: request data passed INTO __() taints every translation for the taint gate (see inc/i18n.php) */
                    $error_message = strtr(__('logi.setup_vault_vendors.err_duplicate'), [':name' => $name]);
                } else {
                    /* the reason goes to the log: the page used to print the database's own message */
                    error_log('[WCC setup_vault_vendors] ' . $e->getMessage());
                    $error_message = __('logi.setup_vault_vendors.err_save');
                }
            }
        }
    }

    require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… style handlers
require_once __DIR__ . '/../inc/pagination.php';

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
$page_title = __('admin.tile.vendors');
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
        .filter-token {
            background: var(--panel-bg);
            border: 1px solid var(--text-accent);
            border-radius: 16px;
            padding: 4px 12px;
            font-size: 0.85em;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            backdrop-filter: blur(10px);
            animation: fadeIn 0.2s ease-out;
        }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: #ef4444; font-weight: bold; transition: transform 0.2s; }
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
    

        function openModal(data = null) {
            if (data) {
                document.getElementById('modalTitle').innerText = <?= __js('vendors.configure_profile') ?>;
                document.getElementById('edit_vendor_id').value = data.vendor_id;
                document.getElementById('edit_vendor_name').value = data.vendor_name;
                document.getElementById('edit_primary_contact').value = data.primary_contact_name || '';
                document.getElementById('edit_email').value = data.contact_email || '';
                document.getElementById('edit_phone').value = data.contact_phone || '';
                document.getElementById('edit_emergency').value = data.emergency_contact || '';
                document.getElementById('edit_payment').value = data.payment_terms || '';
                document.getElementById('edit_address').value = data.vendor_address || '';
                document.getElementById('edit_shipping').value = data.shipping_time || '';
                document.getElementById('edit_vendor_type').value = data.vendor_type || '';
                document.getElementById('edit_remarks').value = data.vendor_remarks || '';
                document.getElementById('edit_rating').value = data.rating || '5.00';
            } else {
                document.getElementById('modalTitle').innerText = <?= __js('vendors.register') ?>;
                document.getElementById('edit_vendor_id').value = '';
                document.getElementById('edit_vendor_name').value = '';
                document.getElementById('edit_primary_contact').value = '';
                document.getElementById('edit_email').value = '';
                document.getElementById('edit_phone').value = '';
                document.getElementById('edit_emergency').value = '';
                document.getElementById('edit_payment').value = '';
                document.getElementById('edit_address').value = '';
                document.getElementById('edit_shipping').value = '';
                document.getElementById('edit_vendor_type').value = '';
                document.getElementById('edit_remarks').value = '';
                document.getElementById('edit_rating').value = '5.00';
            }
            document.getElementById('setupModal').style.display = 'block';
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
        <h1>🏢 <?= __e('admin.tile.vendors') ?></h1>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
            <?php if (wcc_admin_panel_opens()): ?>
            <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
            <?php endif; ?>
            <div id="searchWrapper">
                <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)" placeholder="<?= __e('search.placeholder_vendors') ?>" 
                        
                        data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                    
                </div>
            </div>
            <button class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="openModal()">+ <?= __e('logi.setup_vault_vendors.add_vendor') ?></button>
        </div>
    </div>
    
    <?php if ($delete_error !== ''): ?>
    <div role="alert" class="vendor-delete-refused" data-cn="<?= WCC_CN ?>" data-css="background: var(--danger-bg); border: 1px solid var(--danger-border); color: var(--text-primary); padding: 10px 14px; border-radius: 8px; margin-bottom: 15px;"><?= htmlspecialchars($delete_error) ?></div>
    <?php endif; ?>

    <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
    
    <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x: auto;">
        <?= wcc_pager_html($pg, $totalItems, 'vendors') ?>
        <table class="data-table" id="vendorsTable">
            <thead>
                <tr>
                    <th  class="col-min"><?= __e('logi.setup_vault_vendors.vendor_id') ?></th>
                    <th  class="col-main"><?= __e('logi.setup_vault_vendors.vendor_name') ?></th>
                    <th  class="col-min"><?= __e('logi.setup_vault_vendors.type') ?></th>
                    <th  class="col-min"><?= __e('logi.setup_vault_vendors.primary_contact') ?></th>
                    <th  class="col-min"><?= __e('logi.setup_vault_vendors.24_7_hotline') ?></th>
                    <th  class="col-min"><?= __e('logi.setup_vault_vendors.rating') ?></th>
                    <th class="col-min"><?= __e('logi.setup_vault_vendors.actions') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('logi.setup_vault_vendors.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th></th>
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
                    <td><div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:5px; flex-wrap:wrap;"><?php /* flex on the cell itself took it out of table layout; the buttons wrap so a narrow column grows a row instead of clipping Delete (it sat 31px past the table at 1440) */ ?>
                        <button type="button" class="pill-btn pill-warning pill-sm"
                            data-cn='<?= WCC_CN ?>' data-on-click='openModal(<?= htmlspecialchars(json_encode($i), ENT_QUOTES, "UTF-8") ?>)'><?= __e('logi.setup_vault_vendors.configure') ?></button>
                        <form id="vendorForm_<?= htmlspecialchars((string)$i['vendor_id']) ?>" method="POST" data-cn="<?= WCC_CN ?>" data-css="margin:0;">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="delete_vendor_id" value="<?= htmlspecialchars((string)$i['vendor_id']) ?>">
                            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit(this.form, <?= __jsa('logi.setup_vault_vendors.confirm_delete') ?>, <?= __jsa('logi.setup_vault_vendors.confirm_delete_title') ?>)" class="pill-btn pill-danger pill-sm"><?= __e('logi.setup_vault_vendors.delete') ?></button>
                        </form>
                    </div></td>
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

<!-- Configuration Modal -->
<div id="setupModal" class="modal">
  <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5);">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('setupModal').style.display='none'">&times;</span>
    <h2 id="modalTitle" data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= __e('vendors.register') ?></h2>
    <?php if(!empty($error_message)): ?>
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(239,68,68,0.2); border: 1px solid #ef4444; color: #ef4444; padding: 10px; border-radius: 8px; margin-bottom: 15px;">
            <?= htmlspecialchars($error_message) ?>
        </div>
        <script nonce="<?= WCC_CN ?>">
            window.onload = function() {
                openModal();
            }
        </script>
    <?php endif; ?>
    <form method="POST">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="vendor_id" id="edit_vendor_id">
        
        <div class="layer-box" data-cn="<?= WCC_CN ?>" data-css="padding: 20px; background: var(--card-bg); border-radius: 8px; border: 1px solid var(--panel-border); margin-bottom: 20px;">
            <h4 data-cn="<?= WCC_CN ?>" data-css="margin-top:0; border-bottom: 1px solid var(--panel-border); padding-bottom: 10px; color: var(--text-accent);"><?= __e('logi.vendors.master_profile') ?></h4>
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-top:10px;"><?= __e('logi.setup_vault_vendors.f_name') ?></label>
            <input type="text" name="vendor_name" id="edit_vendor_name" required data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_type') ?></label>
            <select name="vendor_type" id="edit_vendor_type" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
                <option value=""><?= __e('logi.setup_vault_vendors.select_category') ?></option>
                <option value="Equipment Vendor (OEM)"><?= __e('logi.setup_vault_vendors.equipment_vendor_oem') ?></option>
                <option value="Spare Parts Vendor"><?= __e('logi.setup_vault_vendors.spare_parts_vendor') ?></option>
                <option value="Auxiliary/Consumables Vendor"><?= __e('logi.setup_vault_vendors.auxiliary_consumables_vendor') ?></option>
                <option value="Service & Maintenance Contractor"><?= __e('logi.setup_vault_vendors.service_maintenance_contractor') ?></option>
                <option value="Software & IT Solutions"><?= __e('logi.setup_vault_vendors.software_it_solutions') ?></option>
                <option value="General Services & Logistics"><?= __e('logi.setup_vault_vendors.general_services_logistics') ?></option>
            </select>
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_contact_name') ?></label>
            <input type="text" name="primary_contact_name" id="edit_primary_contact" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_contact_email') ?></label>
            <input type="email" name="contact_email" id="edit_email" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_contact_phone') ?></label>
            <input type="text" name="contact_phone" id="edit_phone" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_emergency') ?></label>
            <input type="text" name="emergency_contact" id="edit_emergency" placeholder="<?= __e('logi.setup_vault_vendors.name_phone') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid #f87171; color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_payment') ?></label>
            <input type="text" name="payment_terms" id="edit_payment" placeholder="<?= __e('logi.setup_vault_vendors.e_g_net_30') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_address') ?></label>
            <textarea name="vendor_address" id="edit_address" placeholder="<?= __e('logi.setup_vault_vendors.f_address_ph') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary); resize:vertical;"></textarea>
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_shipping') ?></label>
            <input type="text" name="shipping_time" id="edit_shipping" placeholder="<?= __e('logi.setup_vault_vendors.e_g_3_5_business') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">

            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_remarks') ?></label>
            <textarea name="vendor_remarks" id="edit_remarks" placeholder="<?= __e('logi.setup_vault_vendors.f_remarks_ph') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 10px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary); resize:vertical;"></textarea>
            
            <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block;"><?= __e('logi.setup_vault_vendors.f_rating') ?></label>
            <input type="number" step="0.01" min="1.00" max="5.00" name="rating" id="edit_rating" placeholder="5.00" data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box; padding:8px; margin-bottom: 15px; border-radius:4px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--text-primary);">
        </div>
        
        <button type="submit" class="pill-btn pill-success pill-block">💾 <?= __e('logi.setup_vault_vendors.save_vendor_configuration') ?></button>
    </form>
  </div>
</div>
<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>

