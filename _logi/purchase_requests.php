<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_purchase_requests');
require_once __DIR__ . '/../_trck/tracking_stepper.php';

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';


try {
    // Handle PR Creation
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['po_vendor_id'])) {
        require_perm('create_purchase_requests');
        wcc_csrf_require();
        require_once __DIR__ . '/../inc/demo_mode.php';
        wcc_demo_guard_post([], ['po_vendor_id' => 'Purchase requests']);
        require_once __DIR__ . '/../inc/procurement.php';
        require_once __DIR__ . '/../inc/currency.php';
        require_once __DIR__ . '/../inc/notifications.php';
        $vendor_id = (int)$_POST['po_vendor_id'];
        /* the vendor must be one on the list. The form used to preselect the first vendor, so nobody chose; a request
           posted without one reached the INSERT and the foreign key refused it on a dead-end "could not load" page
           (HTTP 422). Refused here instead, with the reason, and nothing stored (UX round 2, 2026-10-15). */
        $vchk = $pdo->prepare('SELECT COUNT(*) FROM vendors_suppliers WHERE vendor_id = ?');
        $vchk->execute([$vendor_id]);
        if ($vendor_id <= 0 || (int)$vchk->fetchColumn() !== 1) {
            $_SESSION['pr_notice'] = ['err' => __('logi.purchase_requests.err_choose_vendor')];
            header('Location: /_logi/purchase_requests.php');
            exit;
        }
        /* OP-73 (David 2026-10-15, "as industry standard dictates"): a purchase request is charged to a department, the
           budget it consumes, so one is required and it must exist. The form marked it required but the server stored a
           request without one (no budget charged), and an unknown id reached the foreign key and an error page. */
        $dept_id = (int)($_POST['dept_id'] ?? 0);
        $dchk = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE dept_id = ?');
        $dchk->execute([$dept_id]);
        if ($dept_id <= 0 || (int)$dchk->fetchColumn() !== 1) {
            $_SESSION['pr_notice'] = ['err' => __('logi.purchase_requests.err_choose_department')];
            header('Location: /_logi/purchase_requests.php');
            exit;
        }
        $created_by = (int)$_SESSION['user_id'];

        $part_ids = is_array($_POST['po_part_id'] ?? null) ? $_POST['po_part_id'] : [];
        $qtys = is_array($_POST['po_qty'] ?? null) ? $_POST['po_qty'] : [];
        $wanted = [];
        foreach ($part_ids as $idx => $pid) {
            $wanted[] = ['part_id' => (int)$pid, 'qty' => (int)($qtys[$idx] ?? 0)];
        }
        /* only Active parts: the SELECT read lifecycle_status and never checked it, so a posted id
           ordered an Obsolete part (2026-10-12). Each line keeps its part's own price AND currency - the
           currency was never written to po_items, so every line read "USD" whatever the part was priced in. */
        $priced = wcc_po_price_lines($pdo, $wanted);
        $final_items = array_values(array_filter($priced, static fn(array $l): bool => $l['lifecycle_status'] === 'Active'));
        /* the lines left out because their part is no longer Active - the requester is told which; they used to be dropped
           without a word (lane UXL, 2026-10-15) */
        $dropped = array_values(array_unique(array_map(static fn(array $l): string => (string)$l['part_name'],
            array_filter($priced, static fn(array $l): bool => $l['lifecycle_status'] !== 'Active'))));
        $droppedTxt = $dropped === [] ? '' : ' ' . __('logi.purchase_requests.lines_dropped', ['parts' => implode(', ', $dropped)]);

        /* OP-47: the request's transaction currency - the plant currency unless another active one is chosen */
        $txn = strtoupper(trim((string)($_POST['transaction_currency'] ?? '')));
        if ($txn === '') { $txn = wcc_plant_currency($pdo); }
        if (!in_array($txn, wcc_fx_txn_choices($pdo), true)) {
            $_SESSION['pr_notice'] = ['err' => __('logi.fx.err_txn_currency', ['code' => $txn])];
            header('Location: /_logi/purchase_requests.php');
            exit;
        }

        if (count($final_items) > 0) {
            /* priced in the transaction currency with today's rates; routed on that quote (shared helper -
               same logic as auto-reorder and REST). A missing rate is never auto-approved. */
            $quote          = wcc_fx_quote($pdo, $final_items, $txn);
            $route          = wcc_procurement_route($pdo, (float)$quote['total_plant'], $quote);
            $status         = $route['status'];
            $auto_approved  = $route['auto_approved'];

            $pdo->beginTransaction();
            try {
                $new = wcc_po_store_new($pdo, ['vendor_id' => $vendor_id, 'dept_id' => $dept_id, 'created_by' => $created_by],
                    $final_items, $quote, $route, 'PR');
                $po_id = $new['po_id'];
                $po_number = $new['po_number'];

                // Log creation in audit trail
                $stmt_log = $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt_log->execute([$po_id, 'PR Submitted', 'Draft', ($auto_approved ? 'Pending Approval' : $status), $route['hold_reason'], $created_by]);
                if ($auto_approved) {
                    $stmt_log->execute([$po_id, 'Auto-Approved', 'Pending Approval', 'Issued', $route['reason'], $created_by]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }

            // Notify the right people about the next step.
            $amount = wcc_fx_money($quote['total_txn'], $txn);
            require_once __DIR__ . '/../inc/notify_events.php';   /* OP-66: the site's choice; the reader's language */
            if ($auto_approved) {
                wcc_notify_event_send($pdo, 'po.awaiting', ['requester' => [(int)$created_by]], (int)$created_by, 'notify.po.awaiting',
                    ['po' => $po_number, 'amount' => $amount], '/_logi/purchase_orders.php', 'info');
            } else {
                wcc_notify_event_send($pdo, 'pr.pending', ['requester' => [(int)$created_by]], (int)$created_by,
                    $quote['ok'] ? 'notify.pr.pending' : 'notify.pr.pending_norate', ['po' => $po_number, 'amount' => $amount],
                    '/_logi/purchase_orders.php', 'warning');
            }

            /* the outcome travels in the session, not the URL: ?msg=&po=&outcome= let any link show
               "Purchase Request <anything> was auto-approved" in the app's own dialog */
            $_SESSION['pr_notice'] = ['po' => (string)$po_number, 'auto' => (bool)$auto_approved, 'fx' => $quote['ok'] ? null : (string)$quote['message'],
                                     'dropped' => $droppedTxt];
            header('Location: /_logi/purchase_requests.php');
            exit;
        }
        /* no line left (no part chosen, quantity below 1, or only parts that are not Active): nothing is stored, as
           before - but the requester is now told so, instead of getting the page back without a word */
        $_SESSION['pr_notice'] = ['err' => __('logi.purchase_requests.err_no_lines') . $droppedTxt];
        header('Location: /_logi/purchase_requests.php');
        exit;
    }

    /* OB1.5.0 (P1) */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        'p.po_number',
        'p.status',
        'v.vendor_name',
        'u.username',
    ]);
    $base = ' FROM purchase_orders p
               LEFT JOIN vendors_suppliers v ON p.vendor_id = v.vendor_id
               LEFT JOIN users u ON p.created_by = u.user_id
               WHERE 1=1' . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT p.*, v.vendor_name, u.username' . $base . ' ORDER BY p.po_id DESC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $po_details = [];
    try {
        $item_stmt = $pdo->query("
            SELECT i.*, COALESCE(i.part_name, p.part_name) AS part_name, p.internal_code   -- DR-01: the name the line was raised with
            FROM po_items i
            LEFT JOIN inventory_parts p ON i.part_id = p.part_id
        ");
        $all_items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach($all_items as $itm) {
            $po_details[$itm['po_id']][] = $itm;
        }
    } catch (Exception $e) {
        // non critical, details will be empty
    }

    // Fetch attached documents (invoice) keyed by po_id, for verification links
    $po_docs = [];
    try {
        $doc_stmt = $pdo->query("SELECT po_id, doc_type, file_path, original_name FROM po_documents");
        foreach($doc_stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $po_docs[$d['po_id']][$d['doc_type']] = $d;
        }
    } catch (Exception $e) { /* table may not exist pre-migration */ }

    /* OP-47: the currencies a request can be raised in, and today's rates for the form's estimate (the server
       prices the request again on submit - this is only what the requester sees while choosing) */
    require_once __DIR__ . '/../inc/currency.php';
    $fxPlant   = wcc_plant_currency($pdo);
    $fxChoices = wcc_fx_txn_choices($pdo);
    $fxMaster  = wcc_currencies($pdo);
    $fxToday   = wcc_fx_today($pdo);
    /* The approval rule in force, from the settings wcc_procurement_route() reads (inc/procurement.php). The form said
       "All Purchase Requests require explicit admin approval" whatever the limit was (lane UXL, 2026-10-15). */
    $prApprovalKey  = 'logi.purchase_requests.approval_rule_person';
    $prApprovalVars = [];
    try {
        $prWf = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'procurement_workflow_enabled'")->fetchColumn();
        if ($prWf !== false && (string)$prWf !== '1') {
            $prApprovalKey = 'logi.purchase_requests.approval_rule_off';
        } elseif (wcc_fx_mode($pdo) === 'currency') {
            $prApprovalKey = 'logi.purchase_requests.approval_rule_per_currency';
        } elseif (wcc_fx_plant_limit($pdo) > 0) {
            $prApprovalKey  = 'logi.purchase_requests.approval_rule_limit';
            $prApprovalVars = ['limit' => number_format(wcc_fx_plant_limit($pdo), 2), 'currency' => $fxPlant];
        }
    } catch (Throwable $e) { /* the cautious sentence: every request waits for a person */ }
    $fxRates   = [];
    foreach (array_keys($fxMaster) as $fxCode) {
        if ($fxCode === $fxPlant) { continue; }
        $fxRow = wcc_fx_rate_in_force($pdo, (string)$fxCode, $fxPlant, $fxToday);
        if ($fxRow) { $fxRates[(string)$fxCode] = (float)$fxRow['rate']; }
    }

    /* ?part=<id> - "Request this part" on the inventory page: open the form with that part chosen. Only an Active
       part (the only kind the form lists and the POST accepts); anything else is ignored and said so. */
    $canCreate = can('create_purchase_requests');
    $prePart = 0;
    $preVendor = 0;   /* the part's own vendor (2026-10-28: the storekeeper had to find it again in the list) */
    $prePartRefused = false;
    if ($canCreate && isset($_GET['part'])) {
        $rawPart = (string)$_GET['part'];
        if (ctype_digit($rawPart) && strlen($rawPart) <= 10) {
            $pp = $pdo->prepare("SELECT p.part_id, v.vendor_id FROM inventory_parts p
                                 LEFT JOIN vendors_suppliers v ON v.vendor_id = p.primary_vendor_id
                                 WHERE p.part_id = ? AND p.lifecycle_status = 'Active'");
            $pp->execute([(int)$rawPart]);
            $ppRow = $pp->fetch(PDO::FETCH_ASSOC) ?: [];
            $prePart = (int)($ppRow['part_id'] ?? 0);
            $preVendor = (int)($ppRow['vendor_id'] ?? 0);   /* a vendor since deleted joins to nothing: the empty choice stays */
        }
        $prePartRefused = ($prePart === 0);
    }

} catch (PDOException $e) { wcc_user_error(__('error.load.purchase_requests'), $e->getMessage()); }

/* the box is sized to hold the hint inc/pagination.php writes into it (see _logi/inventory.php) */
$searchHintCols = mb_strwidth(__('pager.search_hint', ['count' => number_format($totalItems)]));
?>
<?php
$page_title = __('nav.purchase_requests');
require_once __DIR__ . '/../inc/version.php';
$extra_css = [wcc_asset('/css/pcm.css')];   /* pcm-chip / pcm-notice for the currency states */
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        .filter-token { background: var(--panel-bg); border: 1px solid var(--text-accent); border-radius: 16px; padding: 4px 12px; font-size: 0.85em; color: var(--text-primary); display: flex; align-items: center; gap: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); backdrop-filter: blur(10px); animation: fadeIn 0.2s ease-out; }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: var(--danger); font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
        
        .parent-row { cursor: pointer; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); border-bottom: 1px solid rgba(255,255,255,0.05); }
        .parent-row:hover { background: rgba(255, 255, 255, 0.08); box-shadow: 0 4px 12px rgba(0,0,0,0.2); z-index: 10; position: relative; }
        .child-row { display: none; background: rgba(0,0,0,0.4); backdrop-filter: blur(10px); border-bottom: 1px solid rgba(255,255,255,0.05); transition: all 0.3s; }
        .child-row.open { display: table-row; animation: slideDown 0.3s ease-out; }
        .child-content { padding: 25px; border-left: 4px solid var(--text-accent); background: linear-gradient(90deg, rgba(56, 189, 248, 0.05), transparent); }
        .grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px; }
        .detail-card { background: rgba(255,255,255,0.03); padding: 20px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.08); box-shadow: inset 0 0 20px rgba(255,255,255,0.01); backdrop-filter: blur(5px); }
        .detail-card h4 { margin: 0 0 10px 0; color: var(--text-accent); font-size: 0.9em; text-transform: uppercase; letter-spacing: 1px; }
        .status-badge { padding: 6px 14px; border-radius: 20px; font-size: 0.85em; font-weight: 600; text-shadow: 0 1px 2px rgba(0,0,0,0.5); border: 1px solid rgba(255,255,255,0.2); box-shadow: 0 2px 8px rgba(0,0,0,0.3); display: inline-block; }
        @keyframes slideDown { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        .row-arrow svg { transition: transform 0.3s; width: 18px; height: 18px; vertical-align: middle; margin-right: 8px; color: var(--text-secondary); }
        .parent-row.open .row-arrow svg { transform: rotate(90deg); color: var(--text-accent); }
        
        .items-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .items-table th, .items-table td { padding: 8px; text-align: left; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9em; }
        .items-table th { color: var(--text-secondary); }

        /* Modal CSS */
        .enterprise-modal { width: 900px !important; max-width: 95% !important; }
        .form-section { margin-top: 20px; padding-top: 10px; border-top: 1px solid var(--panel-border); }
        .form-section h3 { color: var(--text-accent); margin-bottom: 15px; font-size: 1.1em; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        .pr-form-hint { margin: 6px 0 0; color: var(--text-secondary); font-size: 0.85em; }
        .wcc-empty p.pr-empty-hint { margin-top: 6px; font-weight: 400; }
    </style>
    <script nonce="<?= WCC_CN ?>">
        // --- Accordion Logic ---
        function toggleAccordion(poId, rowElement) {
            const detailsRow = document.getElementById('details-' + poId);
            if (!detailsRow) return;
            const isOpen = detailsRow.classList.contains('open');
            // Close all
            document.querySelectorAll('.child-row').forEach(row => row.classList.remove('open'));
            document.querySelectorAll('.parent-row').forEach(row => row.classList.remove('open'));
            if (!isOpen) {
                detailsRow.classList.add('open');
                rowElement.classList.add('open');
            }
        }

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
            <h1><?= __e('nav.purchase_requests') ?></h1>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
                <div id="searchWrapper" data-cn="<?= WCC_CN ?>" data-css="flex:0 1 auto; min-width:0; max-width:100%;">
                    <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                        <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" aria-label="<?= __e('logi.purchase_requests.search_requests') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_pr') ?>" data-hint-cols="<?= $searchHintCols ?>" data-css="width:calc(<?= $searchHintCols ?>ch + 74px); max-width:100%; padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">

                    </div>
                </div>
                <?php if (can('manage_currencies')): ?>
                <a href="/_logi/currencies.php" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">💱 <?= __e('logi.fx.currencies_btn') ?></a>
                <?php endif; ?>
                <?php if ($canCreate): /* it opens an empty request form - it sends nothing (it used to read "Submit PR") */ ?>
                <button type="button" id="prNewBtn" class="btn" aria-haspopup="dialog" aria-controls="poModal" data-cn="<?= WCC_CN ?>" data-on-click="openPrModal()">+ <?= __e('logi.purchase_requests.new_request') ?></button>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($prePartRefused): ?>
        <div class="pcm-notice is-err" role="status" id="prPartRefused"><?= __e('logi.purchase_requests.part_not_requestable') ?></div>
        <?php endif; ?>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>

        <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
            <?= wcc_pager_html($pg, $totalItems, 'requests') ?>
            <table class="data-table" id="poTable">
                <thead>
                    <tr>
                        <th  class="col-min"><?= __e('logi.purchase_requests.pr_po') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_requests.vendor') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_requests.total_amount') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_requests.status') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_requests.approval_level') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_requests.date') ?></th>
                    </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('logi.purchase_requests.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
                </thead>
                <tbody>
            <?php foreach($items as $i): 
                $badgeColors = [
                    'Draft' => 'background: linear-gradient(135deg, #475569, #334155); color: #cbd5e1;',
                    'Pending Approval' => 'background: linear-gradient(135deg, #ca8a04, #a16207); color: #fef08a;',
                    'Approved' => 'background: linear-gradient(135deg, #16a34a, #15803d); color: #bbf7d0;',
                    'Issued' => 'background: linear-gradient(135deg, #2563eb, #1d4ed8); color: #bfdbfe;',
                    'In Transit' => 'background: linear-gradient(135deg, #9333ea, #7e22ce); color: #e9d5ff;',
                    'Partially Received' => 'background: linear-gradient(135deg, #0d9488, #0f766e); color: #ccfbf1;',
                    'Fully Received' => 'background: linear-gradient(135deg, #16a34a, #15803d); color: #bbf7d0;',
                    'Closed' => 'background: linear-gradient(135deg, #3f3f46, #27272a); color: #a1a1aa;',
                    'Cancelled' => 'background: linear-gradient(135deg, #dc2626, #b91c1c); color: #fecaca;'
                ];
                $badgeStyle = $badgeColors[$i['status']] ?? 'background: rgba(255,255,255,0.1); color: #fff;';
                /* OP-47: the total in the request's transaction currency, its plant-currency amount and whether
                   the amounts are binding yet; a request stored before 0067 with mixed lines says so */
                $mv = wcc_po_money_view($i, $po_details[$i['po_id']] ?? []);
            ?>
                <tr class="parent-row" data-cn="<?= WCC_CN ?>" data-on-click="toggleAccordion(<?= $i['po_id'] ?>, this)">
                    <td><span class="row-arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg></span><strong><?= htmlspecialchars((string)$i['po_number']) ?></strong></td>
                    <td><?= htmlspecialchars($i['vendor_name'] ?? __('common.unknown')) ?></td>
                    <td class="fx-total-cell" data-fx-state="<?= htmlspecialchars((string)$mv['state']) ?>" data-fx-txn="<?= htmlspecialchars((string)$mv['txn']) ?>"><span class="fx-total" data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 1.1em; color: var(--text-accent);"><?= htmlspecialchars((string)$mv['total']) ?></span>
                        <?php if ($mv['plant'] !== null): ?><br><span class="fx-plant" data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 0.85em; color: var(--text-secondary);"><?= htmlspecialchars((string)$mv['plant']) ?></span><?php endif; ?>
                        <?php if ($mv['state'] !== 'fixed'): ?><br><span class="pcm-chip <?= $mv['chip_class'] ?>"><?= htmlspecialchars((string)$mv['chip']) ?></span><?php endif; ?></td>
                    <td><span class="status-badge" data-cn="<?= WCC_CN ?>" data-css="<?= htmlspecialchars((string)($badgeStyle), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(__enum('po.status', $i['status'])) ?></span></td>
                    <td><span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14" data-cn="<?= WCC_CN ?>" data-css="vertical-align:middle; margin-right:4px;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg><?= htmlspecialchars(__enum('po.approval', $i['approval_level'])) ?></span></td>
                    <td data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);"><?= wcc_date('M j, Y', strtotime((string)$i['created_at'])) ?></td>
                </tr>
                <tr class="child-row" id="details-<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>">
                    <td colspan="6" data-cn="<?= WCC_CN ?>" data-css="padding:0;">
                        <div class="child-content">
                            <div class="grid-4">
                                <div data-cn="<?= WCC_CN ?>" data-css="grid-column: span 4;">
                                    <?php render_tracking_stepper($i['status'], false, $i['po_id'], $i['username'] ?? __('logi.purchase_requests.system_user')); ?>
                                </div>
                                <div class="detail-card" data-cn="<?= WCC_CN ?>" data-css="grid-column: span 3;">
                                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                                        <h4 data-cn="<?= WCC_CN ?>" data-css="margin:0;"><?= __e('logi.purchase_requests.line_items') ?></h4>
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px;">
                                            <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openDoc('/_logi/pr_document.php?po_id=<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>&type=pr')">📄 <?= __e('logi.purchase_requests.view_pr_document') ?></button>
                                            <?php if(isset($po_docs[$i['po_id']]['invoice'])): ?>
                                                <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-on-click="openDoc('/_logi/po_invoice.php?po_id=<?= (int)$i['po_id'] ?>')">🧾 <?= __e('logi.purchase_requests.view_invoice') ?></button>
                                            <?php else: ?>
                                                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-size:0.8em; align-self:center;"><?= __e('logi.purchase_requests.no_invoice') ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <table class="items-table" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px;">
                                        <thead>
                                            <tr>
                                                <th><?= __e('logi.purchase_requests.part_sku') ?></th>
                                                <th><?= __e('logi.purchase_requests.description') ?></th>
                                                <th><?= __e('logi.purchase_requests.qty_ordered') ?></th>
                                                <th><?= __e('logi.purchase_requests.qty_rcvd') ?></th>
                                                <th><?= __e('logi.purchase_requests.unit_price') ?></th>
                                                <th><?= __e('logi.fx.line_total_txn', ['code' => $mv['txn'] ?? '']) ?></th>
                                                <th><?= __e('logi.purchase_requests.status') ?></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if(isset($po_details[$i['po_id']])): ?>
                                                <?php foreach($po_details[$i['po_id']] as $itm): ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($itm['internal_code'] ?? __('common.na')) ?></td>
                                                    <td><?= htmlspecialchars($itm['part_name'] ?? __('logi.purchase_requests.unknown_part')) ?></td>
                                                    <td><?= htmlspecialchars((string)$itm['ordered_qty']) ?></td>
                                                    <td><?= htmlspecialchars((string)$itm['received_qty']) ?></td>
                                                    <td><?= number_format((float)$itm['unit_price'], 2) ?> <?= htmlspecialchars((string)($itm['currency'] ?? 'USD')) ?></td>
                                                    <td class="fx-line-total"><?= htmlspecialchars($itm['line_total_txn'] !== null ? wcc_fx_money((float)$itm['line_total_txn'], $mv['txn']) : ($mv['txn'] !== null ? __('logi.fx.rate_missing_short') : '—')) ?>
                                                        <?php if ($itm['fx_rate_to_txn'] !== null && (float)$itm['fx_rate_to_txn'] !== 1.0): ?><br><span data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('logi.fx.line_rate', ['from' => (string)$itm['currency'], 'rate' => wcc_fx_rate_label((float)$itm['fx_rate_to_txn']), 'to' => (string)$mv['txn']]) ?></span><?php endif; ?></td>
                                                    <td><?= htmlspecialchars(__enum('po.item_status', $itm['status']) ?: __('common.na')) ?><?php if ((int)($itm['not_received_qty'] ?? 0) > 0): ?><br><small><?= __e('po.short.line_not_received', ['n' => (int)$itm['not_received_qty']]) ?></small><?php endif; ?></td>
                                                </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr><td colspan="7"><?= __e('logi.purchase_requests.no_line_items_attached') ?></td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$items): /* an empty list says so - it used to show only the headings */ ?>
                <tr class="pr-empty-row"><td colspan="6"><div class="wcc-empty" id="prEmpty">
                    <?php if ($pg['q'] !== ''): ?>
                    <p><?= __e('logi.purchase_requests.empty_search', ['q' => $pg['q']]) ?></p>
                    <?php else: ?>
                    <p><?= __e('logi.purchase_requests.empty') ?></p>
                    <?php if ($canCreate): ?><p class="pr-empty-hint"><?= __e('logi.purchase_requests.empty_create_hint') ?></p><?php endif; ?>
                    <?php endif; ?>
                </div></td></tr>
            <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
    
<?php if ($canCreate): /* the form only for those who may send it (the POST requires create_purchase_requests) */ ?>
<!-- PO Modal -->
<div id="poModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="poModalTitle" data-open-on-load="<?= $prePart > 0 ? '1' : '0' ?>">
  <div class="modal-content enterprise-modal">
    <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closePrModal()">&times;</span>
    <h2 id="poModalTitle"><?= __e('logi.purchase_requests.create_purchase_request_pr') ?></h2>
    <form method="POST">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none; margin-top:0; padding-top:0;">
            <h3><?= __e('logi.purchase_requests.vendor_allocation') ?></h3>
            <div class="grid-2">
                <div>
                    <label for="prVendor"><?= __e('logi.purchase_requests.select_vendor') ?></label>
                    <?php /* an empty first choice: the first vendor used to be preselected, so a request could go to
                             a vendor nobody chose. "required" makes the browser ask; the POST refuses it too. */ ?>
                    <select name="po_vendor_id" id="prVendor" required>
                        <option value=""<?= $preVendor > 0 ? '' : ' selected' ?>><?= __e('logi.purchase_requests.choose_vendor') ?></option>
                        <?php
                        try {
                            $v_stmt = $pdo->query("SELECT vendor_id, vendor_name FROM vendors_suppliers ORDER BY vendor_name ASC");
                            while($v = $v_stmt->fetch()) {
                                /* "Request this part" chooses the part's own vendor - never the first in the list */
                                echo "<option value='" . (int)$v['vendor_id'] . "'" . ((int)$v['vendor_id'] === $preVendor ? ' selected' : '') . ">" . htmlspecialchars((string)$v['vendor_name']) . "</option>";
                            }
                        } catch (Exception $e) {
                            echo "<option value=''>" . __e('logi.purchase_requests.err_vendors') . "</option>";
                        }
                        ?>
                    </select>
                </div>
                <div>
                    <label><?= __e('logi.purchase_requests.budget_allocation_department') ?></label>
                    <select name="dept_id" required>
                        <option value=""><?= __e('logi.purchase_requests.select_department') ?></option>
                        <?php
                        try {
                            $d_stmt = $pdo->query("SELECT dept_id, dept_name, budget_allocated, budget_consumed FROM departments");
                            while($d = $d_stmt->fetch()) {
                                $rem = $d['budget_allocated'] - $d['budget_consumed'];
                                /* budgets carry no currency of their own, so none is claimed ("$" was hardcoded) */
                                echo "<option value='" . (int)$d['dept_id'] . "'>" . __e('logi.purchase_requests.dept_remaining', ['dept' => $d['dept_name'], 'amount' => number_format((float)$rem, 2)]) . "</option>";
                            }
                        } catch (Exception $e) {
                            echo "<option value=''>" . __e('logi.purchase_requests.err_departments') . "</option>";
                        }
                        ?>
                    </select>
                </div>
                <div>
                    <label for="prTxnCurrency"><?= __e('logi.fx.txn_currency') ?></label>
                    <select name="transaction_currency" id="prTxnCurrency" data-cn="<?= WCC_CN ?>" data-on-change="updatePrTotal()">
                        <?php foreach ($fxChoices as $fxCode): ?>
                        <option value="<?= htmlspecialchars($fxCode) ?>"<?= $fxCode === $fxPlant ? ' selected' : '' ?>><?= htmlspecialchars($fxCode . (!empty($fxMaster[$fxCode]['label']) ? ' - ' . $fxMaster[$fxCode]['label'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span data-cn="<?= WCC_CN ?>" data-css="display:block; color:var(--text-secondary); font-size:0.8em; margin-top:4px;"><?= __e('logi.fx.txn_currency_hint', ['plant' => $fxPlant]) ?></span>
                </div>
            </div>
        </div>

        <div class="form-section">
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                <h3 data-cn="<?= WCC_CN ?>" data-css="margin-bottom:0;"><?= __e('logi.purchase_requests.parts_to_order') ?></h3>
                <button type="button" class="btn btn-sm" data-cn="<?= WCC_CN ?>" data-css="width:auto; margin-top:0;" data-on-click="addPrLineRow()">➕ <?= __e('logi.purchase_requests.add_item') ?></button>
            </div>
            <p class="pr-form-hint"><?= __e('logi.purchase_requests.parts_price_hint') ?></p>
            <?php
            // Build the part <option> list once; each row reuses it. It starts with an empty choice (the first of 72
            // parts used to be preselected); a part named by ?part= (inventory "Request this part") starts chosen.
            $pr_part_options = '<option value="">' . __e('logi.purchase_requests.choose_part') . '</option>';
            /* each part in its own currency (inventory_parts.currency), as the inventory page shows it -
               the list used to print "$" before every price */
            $p_stmt = $pdo->query("SELECT part_id, part_name, internal_code, cost_per_unit, currency FROM inventory_parts WHERE lifecycle_status = 'Active' ORDER BY part_name ASC");
            while($p = $p_stmt->fetch()) {
                $cur = wcc_fx_norm($p['currency'] ?? null);   /* as po_items will store it */
                $pr_part_options .= "<option value='" . (int)$p['part_id'] . "' data-price='" . (float)$p['cost_per_unit'] . "' data-currency='" . htmlspecialchars($cur, ENT_QUOTES) . "'"
                    . ((int)$p['part_id'] === $prePart ? ' selected' : '') . ">"
                    . htmlspecialchars((string)$p['part_name']) . " (" . htmlspecialchars((string)$p['internal_code']) . ") - " . number_format((float)$p['cost_per_unit'], 2) . ' ' . htmlspecialchars($cur) . "</option>";
            }
            ?>
            <div id="prLineItems" data-cn="<?= WCC_CN ?>" data-css="margin-top:12px; display:flex; flex-direction:column; gap:10px;">
                <div class="pr-line-row" data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns: 1fr 110px 36px; gap:10px; align-items:end;">
                    <div>
                        <label><?= __e('logi.purchase_requests.select_part') ?></label>
                        <?php /* OP-73 (David: yes): type to narrow the part list by name or code; the select itself still posts */ ?>
                        <input type="search" class="pr-part-filter" autocomplete="off" placeholder="<?= __e('logi.purchase_requests.filter_parts') ?>" aria-label="<?= __e('logi.purchase_requests.filter_parts') ?>" data-cn="<?= WCC_CN ?>" data-on-input="filterPrParts(this)" data-css="margin-bottom:6px;">
                        <select name="po_part_id[]" class="pr-part" data-cn="<?= WCC_CN ?>" data-on-change="updatePrTotal()" required><?= $pr_part_options ?></select>
                    </div>
                    <div>
                        <label><?= __e('logi.purchase_requests.quantity') ?></label>
                        <input type="number" name="po_qty[]" class="pr-qty" value="1" min="1" data-cn="<?= WCC_CN ?>" data-on-input="updatePrTotal()" required>
                    </div>
                    <button type="button" class="pr-remove" title="<?= __e('logi.purchase_requests.remove_line') ?>" data-cn="<?= WCC_CN ?>" data-on-click="removePrLineRow(this)" data-css="height:44px; border:1px solid var(--danger-border); background:var(--danger-bg); color:var(--danger); border-radius:var(--radius-sm); cursor:pointer; font-size:1.1em;">✖</button>
                </div>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-top:12px; font-weight:600; color:var(--text-accent);">
                <?= __e('logi.purchase_requests.estimated_total') ?>&nbsp;<span id="prEstTotal" data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;">0.00</span>
            </div>
            <div id="prEstPlant" data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-top:4px; font-family:monospace; font-size:0.9em; color:var(--text-secondary);"></div>
            <div id="prEstWarn" role="status" data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-top:4px; font-size:0.85em; color:var(--warning);"></div>
            <script type="application/json" id="prFxData" nonce="<?= WCC_CN ?>"><?= json_encode(['plant' => $fxPlant, 'date' => $fxToday, 'rates' => $fxRates], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        </div>

        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; margin-top:20px;">
            <em><?= __e($prApprovalKey, $prApprovalVars) ?></em>
        </p>
        <button type="submit" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px;"><?= __e('logi.purchase_requests.submit_request') ?></button>
    </form>
  </div>
</div>
<?php endif; ?>

<script nonce="<?= WCC_CN ?>">
    // --- The new-request form (a .modal shown by display, as before) ---
    function openPrModal() {
        const m = document.getElementById('poModal');
        if (!m) { return; }
        m.style.display = 'block';
        updatePrTotal();
        /* opened for one part (?part=): the next thing to set is its quantity, otherwise the vendor */
        const first = m.dataset.openOnLoad === '1' ? m.querySelector('.pr-qty') : document.getElementById('prVendor');
        if (first) { first.focus(); }
    }
    function closePrModal() {
        const m = document.getElementById('poModal');
        if (m) { m.style.display = 'none'; }
    }
    document.addEventListener('DOMContentLoaded', function () {
        const m = document.getElementById('poModal');
        if (m && m.dataset.openOnLoad === '1') { openPrModal(); }
    });

    // --- Multi-line PR item rows ---
    /* OP-73: every part option as the server built it, kept once so each row's filter can rebuild its list from it */
    let PR_PART_ALL = null;
    function prPartAll() {
        if (PR_PART_ALL === null) {
            const s = document.querySelector('#prLineItems .pr-part');
            PR_PART_ALL = s ? Array.from(s.options).map(o => o.cloneNode(true)) : [];
        }
        return PR_PART_ALL;
    }
    const PR_NO_PART_MATCH = <?= __js('logi.purchase_requests.no_part_match') ?>;
    /* the row's list keeps the empty choice, the part already chosen, and every part whose name or code holds the text */
    function filterPrParts(input) {
        const row = input.closest('.pr-line-row');
        const sel = row ? row.querySelector('.pr-part') : null;
        if (!sel) { return; }
        const all = prPartAll();
        const q = input.value.trim().toLowerCase();
        const chosen = sel.value;
        const keep = all.filter(o => o.value === '' || o.value === chosen || q === '' || o.textContent.toLowerCase().includes(q))
                        .map(o => o.cloneNode(true));
        const matches = keep.filter(o => o.value !== '' && o.value !== chosen).length;
        if (q !== '' && matches === 0 && keep[0] && keep[0].value === '') { keep[0].textContent = PR_NO_PART_MATCH; }
        sel.replaceChildren(...keep);
        sel.value = chosen;
        updatePrTotal();
    }
    function addPrLineRow() {
        const container = document.getElementById('prLineItems');
        const first = container.querySelector('.pr-line-row');
        const all = prPartAll();
        const clone = first.cloneNode(true);
        /* a new row starts with the whole list, whatever the first row is filtered to */
        clone.querySelector('.pr-part-filter').value = '';
        clone.querySelector('.pr-part').replaceChildren(...all.map(o => o.cloneNode(true)));
        clone.querySelector('.pr-part').selectedIndex = 0;
        clone.querySelector('.pr-qty').value = 1;
        container.appendChild(clone);
        updatePrTotal();
    }
    function removePrLineRow(btn) {
        const container = document.getElementById('prLineItems');
        if (container.querySelectorAll('.pr-line-row').length <= 1) return; // keep at least one
        btn.closest('.pr-line-row').remove();
        updatePrTotal();
    }
    /* OP-47: the estimate converts every line into the chosen transaction currency with today's rates, the way
       the server will (inc/currency.php wcc_fx_quote): cents per line, factor through the plant currency rounded
       to 10 places. A currency with no rate is named - never counted at 1. */
    const PR_FX = (function () {
        const el = document.getElementById('prFxData');
        try { return el ? JSON.parse(el.textContent || '{}') : {}; } catch (e) { return {}; }
    })();
    const PR_FX_MISSING = <?= __js('logi.fx.js_rate_missing') ?>;
    function prRate(code) {
        if (code === PR_FX.plant) { return 1; }
        const r = PR_FX.rates ? PR_FX.rates[code] : undefined;
        return (typeof r === 'number' && r > 0) ? r : null;
    }
    function prMoney(n) {
        return n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }
    function updatePrTotal() {
        const sel = document.getElementById('prTxnCurrency');
        const txn = sel ? sel.value : (PR_FX.plant || '');
        let total = 0;
        const missing = new Set();
        document.querySelectorAll('#prLineItems .pr-line-row').forEach(row => {
            const opt = row.querySelector('.pr-part').selectedOptions[0];
            const price = opt ? parseFloat(opt.dataset.price || '0') : 0;
            const qty = parseInt(row.querySelector('.pr-qty').value || '0', 10);
            if (!(price > 0 && qty > 0)) { return; }
            const cur = (opt.dataset.currency || 'USD').trim().toUpperCase();
            const src = Math.round(price * qty * 100) / 100;
            if (cur === txn) { total += src; return; }
            const a = prRate(cur), b = prRate(txn);
            if (a === null) { missing.add(cur); }
            if (b === null) { missing.add(txn); }
            if (a !== null && b !== null) { total += Math.round(src * (Math.round(a / b * 1e10) / 1e10) * 100) / 100; }
        });
        const el = document.getElementById('prEstTotal');
        const plantEl = document.getElementById('prEstPlant');
        const warnEl = document.getElementById('prEstWarn');
        if (el) { el.textContent = (missing.size ? '— ' : prMoney(total) + ' ') + txn; }
        if (plantEl) {
            const r = prRate(txn);
            plantEl.textContent = (!missing.size && txn !== PR_FX.plant && r !== null) ? '≈ ' + prMoney(Math.round(total * r * 100) / 100) + ' ' + PR_FX.plant : '';
        }
        if (warnEl) { warnEl.textContent = missing.size ? PR_FX_MISSING.replace(':codes', [...missing].join(', ')).replace(':plant', PR_FX.plant || '') : ''; }
    }
    document.addEventListener('DOMContentLoaded', updatePrTotal);

    function openDoc(url) {
        window.open(url, 'WccDoc', 'width=920,height=840,menubar=no,toolbar=no');
    }
    function openPRDocument(poId) {
        openDoc('/_logi/pr_document.php?po_id=' + poId + '&type=pr');
    }

    <?php $prNotice = $_SESSION['pr_notice'] ?? null; unset($_SESSION['pr_notice']); if (is_array($prNotice)):
        /* a success message, plus the sentence naming parts left out (already translated); one JS literal */
        $prMsg = static fn(string $text): string => (string)json_encode($text . (string)($prNotice['dropped'] ?? ''),
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
    window.addEventListener('DOMContentLoaded', () => {
        if (typeof openWccAlert === 'function') {
            <?php if (isset($prNotice['err'])): ?>
            openWccAlert(<?= __js('logi.fx.pr_refused_title') ?>, <?= __js('logi.fx.pr_refused_body', ['why' => (string)$prNotice['err']]) ?>);
            <?php elseif (!empty($prNotice['fx'])): ?>
            openWccAlert(<?= __js('logi.purchase_requests.submitted_title') ?>, <?= $prMsg(__('logi.fx.pr_held_body', ['po' => (string)$prNotice['po'], 'why' => (string)$prNotice['fx']])) ?>);
            <?php elseif (!empty($prNotice['auto'])): ?>
            openWccAlert(<?= __js('logi.purchase_requests.auto_approved_title') ?>, <?= $prMsg(__('logi.purchase_requests.auto_approved_body', ['po' => (string)$prNotice['po']])) ?>);
            <?php else: ?>
            openWccAlert(<?= __js('logi.purchase_requests.submitted_title') ?>, <?= $prMsg(__('logi.purchase_requests.submitted_body', ['po' => (string)$prNotice['po']])) ?>);
            <?php endif; ?>
        }
    });
    <?php endif; ?>
</script>
<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>


