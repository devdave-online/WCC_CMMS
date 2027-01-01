<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
// Approvers (cost sign-off) and Storekeepers (fulfilment) both work this ledger.
if (!can('approve_purchase_orders') && !can('fulfill_purchase_orders')) {
    require_perm('fulfill_purchase_orders'); // neither held → styled Access Denied + exit
}

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';

wcc_demo_guard_post([], [
    'action_po_id' => 'Purchase order changes',
    'process_receipt' => 'Receiving stock',
    'save_procurement' => 'Procurement settings',
    'set_currency_po_id' => 'Purchase order changes',
]);
require_once __DIR__ . '/../inc/currency.php';   /* OP-47: transaction / plant currency, fixing at approval */

try {
    // Procurement workflow policy (the approval toggle) lives HERE, with the people who run procurement —
    // gated by the cost-approval permission, NOT the generic manage_settings admin permission. The
    // auto-approve limit moved with the currencies (OP-47): its mode and limits are amounts in a currency,
    // set on /_logi/currencies.php by holders of manage_currencies. This form no longer writes it.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_procurement') {
        wcc_csrf_require();
        if (can('approve_purchase_orders')) {
            $enabled = isset($_POST['procurement_workflow_enabled']) ? '1' : '0';
            $pdo->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = 'procurement_workflow_enabled'")->execute([$enabled]);
        }
        header("Location: /_logi/purchase_orders.php" . (can('approve_purchase_orders') ? "?msg=workflow_saved" : ""));
        exit;
    }

    // OP-47: the transaction currency of an order that is not binding yet (Draft / Pending Approval) -
    // approvers only; the order is re-priced with today's rates and still needs its approval.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_currency_po_id'])) {
        wcc_csrf_require();
        if (can('approve_purchase_orders')) {
            $cur_po_id = (int)$_POST['set_currency_po_id'];
            $pdo->beginTransaction();
            try {
                $errs = wcc_po_change_currency($pdo, $cur_po_id, (string)($_POST['transaction_currency'] ?? ''));
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            $_SESSION['po_fx_notice'] = $errs ? ['err', implode(' ', $errs)] : ['ok', __('logi.fx.currency_changed')];
        }
        header("Location: /_logi/purchase_orders.php");
        exit;
    }

    // Load procurement workflow settings (self-heal defaults if missing)
    $proc_defaults = ['procurement_workflow_enabled' => '1', 'po_auto_approve_limit' => '0'];
    $proc_settings = [];
    foreach ($proc_defaults as $key => $default) {
        $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        if ($stmt->rowCount() == 0) {
            $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Procurement', ?, ?)")->execute([$key, $default]);
            $proc_settings[$key] = $default;
        } else {
            $proc_settings[$key] = $stmt->fetchColumn();
        }
    }

    // Add a free-text comment to the audit trail (comment on any step).
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_po_comment') {
        wcc_csrf_require();
        if (can('approve_purchase_orders') || can('fulfill_purchase_orders')) {
            $c_po_id = (int)($_POST['comment_po_id'] ?? 0);
            $c_note  = trim($_POST['comment_note'] ?? '');
            if ($c_po_id > 0 && $c_note !== '') {
                $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, note, changed_by) VALUES (?, 'Comment', ?, ?)")
                    ->execute([$c_po_id, $c_note, $_SESSION['user_id']]);
            }
        }
        header("Location: /_logi/purchase_orders.php");
        exit;
    }

    // Upload a supplier invoice document (available once the PO is in motion).
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_invoice') {
        wcc_csrf_require();
        if ((can('approve_purchase_orders') || can('fulfill_purchase_orders')) && isset($_FILES['invoice_file']) && $_FILES['invoice_file']['error'] === UPLOAD_ERR_OK) {
            $inv_po_id = (int)($_POST['invoice_po_id'] ?? 0);
            $tmp  = $_FILES['invoice_file']['tmp_name'];
            $orig = $_FILES['invoice_file']['name'];
            $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            $allowed = ['pdf','png','jpg','jpeg','webp'];
            /* 2026-10-29: uploads/invoices did not exist, so every upload died on the move ("Something went wrong"), and
               the file was meant to be served straight from the web root to anyone with its address. Now a deny-all
               folder read only through /_logi/po_invoice.php, the content checked as well as the name, and a
               refusal that says why. */
            require_once __DIR__ . '/../inc/private_dir.php';
            $mime = is_uploaded_file($tmp) ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp) : '';
            $invDir = __DIR__ . '/../uploads/invoices';
            if ($inv_po_id > 0 && (!in_array($ext, $allowed, true) || !in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'], true))) {
                $_SESSION['po_fx_notice'] = ['err', __('logi.purchase_orders.invoice_bad_type')];
            } elseif ($inv_po_id > 0 && !wcc_private_dir_ready($invDir, 'Supplier invoices: NOTHING here is served - /_logi/po_invoice.php reads them for whoever may see the order.')) {
                error_log('[WCC purchase_orders] uploads/invoices could not be made safe: the invoice of PO ' . $inv_po_id . ' was not stored');
                $_SESSION['po_fx_notice'] = ['err', __('logi.purchase_orders.invoice_not_stored')];
            } elseif ($inv_po_id > 0) {
                $fname = 'invoice_po' . $inv_po_id . '_' . time() . '.' . $ext;
                $dest  = $invDir . '/' . $fname;
                if (!move_uploaded_file($tmp, $dest)) {
                    $_SESSION['po_fx_notice'] = ['err', __('logi.purchase_orders.invoice_not_stored')];
                } else {
                    $_SESSION['po_fx_notice'] = ['ok', __('logi.purchase_orders.invoice_stored')];
                    // One invoice per PO: replace any existing.
                    $pdo->prepare("DELETE FROM po_documents WHERE po_id = ? AND doc_type = 'invoice'")->execute([$inv_po_id]);
                    $pdo->prepare("INSERT INTO po_documents (po_id, doc_type, file_path, original_name, uploaded_by) VALUES (?, 'invoice', ?, ?, ?)")
                        ->execute([$inv_po_id, '/uploads/invoices/' . $fname, $orig, $_SESSION['user_id']]);
                    $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, note, changed_by) VALUES (?, 'Invoice Attached', ?, ?)")
                        ->execute([$inv_po_id, htmlspecialchars($orig), $_SESSION['user_id']]);
                }
            }
        }
        header("Location: /_logi/purchase_orders.php");
        exit;
    }

    // Handle Status Updates — cost sign-off vs fulfilment are separately gated.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_po_id'])) {
        wcc_csrf_require();
        if (can('approve_purchase_orders') || can('fulfill_purchase_orders')) {
            $action_po_id = (int)$_POST['action_po_id'];
            $new_status = $_POST['new_status'] ?? '';
            $user_id = $_SESSION['user_id'];
            $step_note = trim($_POST['step_note'] ?? '');

            // Handle State Change — authorize the specific transition by permission.
            if ($new_status) {
                require_once __DIR__ . '/../inc/procurement.php';
                $old_st = $pdo->prepare("SELECT status FROM purchase_orders WHERE po_id = ?");
                $old_st->execute([$action_po_id]);
                $old_status = $old_st->fetchColumn();
                $transition_ok = $old_status && wcc_po_transition_allowed($old_status, $new_status, 'can');
                /* Partially/Fully Received are set by Process Receipt, which moves the stock and charges the
                   budget. As a plain status they marked an order received with neither (2026-10-12). */
                if (in_array($new_status, ['Partially Received', 'Fully Received'], true)) { $transition_ok = false; }
                /* DR-07 A13 (David 2026-10-22): closing a partly received order is a short close - the step note is its
                   reason, the missing quantities are recorded as not received and the budget is charged for what came
                   (wcc_po_close_short, as REST). It was a plain status: no reason, nothing recorded, no budget charge. */
                if ($transition_ok && $old_status === 'Partially Received' && $new_status === 'Closed') {
                    $transition_ok = false;
                    $short = wcc_po_close_short($pdo, $action_po_id, (int)$user_id, $step_note);
                    $_SESSION['po_fx_notice'] = $short['ok']
                        ? ['ok', __n('po.short.closed', $short['short_lines'], ['n' => $short['short_lines']])]
                        : ['err', wcc_po_close_short_error_text($short['error'])];
                } elseif (!$transition_ok) {
                    /* a step the order cannot take, or this person may not make, did nothing and said nothing */
                    $_SESSION['po_fx_notice'] = ['err', __('po.step_refused', ['from' => __enum('po.status', (string)$old_status), 'to' => __enum('po.status', (string)$new_status)])];
                }

                if ($transition_ok) {
                    /* OP-47: approval (-> Issued) makes the amounts binding - converted and fixed with today's
                       rates in the same transaction, or refused (nothing changes) while a rate is missing */
                    $pdo->beginTransaction();
                    try {
                        $fix = $new_status === 'Issued' ? wcc_po_fix_amounts($pdo, $action_po_id) : ['ok' => true, 'error' => null];
                        if ($fix['ok']) {
                            $pdo->prepare("UPDATE purchase_orders SET status = ? WHERE po_id = ?")->execute([$new_status, $action_po_id]);

                            // Log (with optional per-step comment)
                            $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by) VALUES (?, ?, ?, ?, ?, ?)")
                                ->execute([$action_po_id, 'Status Update', $old_status, $new_status, ($step_note !== '' ? $step_note : null), $user_id]);
                            $pdo->commit();
                            if ($new_status === 'Issued') {
                                /* OP-66 gap (David 2026-10-22): approving here tells the fulfilment people, as the REST approval does */
                                require_once __DIR__ . '/../inc/notify_events.php';
                                $pn = $pdo->prepare('SELECT po_number FROM purchase_orders WHERE po_id = ?');
                                $pn->execute([$action_po_id]);
                                wcc_notify_event_send($pdo, 'po.awaiting', [], (int)$user_id, 'notify.po.approved',
                                    ['po' => (string)($pn->fetchColumn() ?: ('#' . $action_po_id))], '/_logi/purchase_orders.php', 'info');
                            }
                        } else {
                            $pdo->rollBack();
                            $_SESSION['po_fx_notice'] = ['err', (string)$fix['error']];
                        }
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) { $pdo->rollBack(); }
                        throw $e;
                    }
                }
            }

            // Handle Receiving (fulfilment only)
            if (isset($_POST['process_receipt']) && can('fulfill_purchase_orders')) {
                require_once __DIR__ . '/../inc/procurement.php';
                /* One receipt of an order at a time (2026-10-28): two people receiving the same delivery both read the same
                   remaining quantity and both booked it - stock rose twice. The order row is locked for the whole receipt. */
                $pdo->beginTransaction();
                $recv_st = $pdo->prepare("SELECT status, po_number FROM purchase_orders WHERE po_id = ? FOR UPDATE");
                $recv_st->execute([$action_po_id]);
                $recv_row = $recv_st->fetch(PDO::FETCH_ASSOC) ?: ['status' => null, 'po_number' => ''];
                $recv_status = $recv_row['status'];
                if (!wcc_po_can_receive($recv_status)) {
                    $pdo->rollBack();
                    header('Location: /_logi/purchase_orders.php?err=receive_state');
                    exit;
                }
                $receive_qty = $_POST['receive_qty'] ?? [];
                $received_units = 0;   /* what this receipt took in, for the page's answer */
                
                foreach($receive_qty as $po_item_id => $qty_to_receive) {
                    $po_item_id = (int)$po_item_id;
                    $qty_to_receive = (int)$qty_to_receive;
                    
                    if ($qty_to_receive > 0) {
                        $itm_st = $pdo->prepare("SELECT pi.part_id, pi.ordered_qty, pi.received_qty, pi.status, COALESCE(pi.part_name, ip.part_name) AS part_name FROM po_items pi LEFT JOIN inventory_parts ip ON pi.part_id = ip.part_id WHERE pi.po_item_id = ? AND pi.po_id = ?");
                        $itm_st->execute([$po_item_id, $action_po_id]);
                        $itm = $itm_st->fetch();
                        
                        if ($itm) {
                            // Prevent over-receiving
                            $remaining = $itm['ordered_qty'] - $itm['received_qty'];
                            if ($qty_to_receive > $remaining) {
                                $qty_to_receive = $remaining;
                            }
                            if ($qty_to_receive <= 0) continue;
                            
                            $old_item_status = $itm['status'];
                            $new_rcvd = $itm['received_qty'] + $qty_to_receive;
                            $itm_status = ($new_rcvd >= $itm['ordered_qty']) ? 'Received' : 'Pending';
                            
                            $pdo->prepare("UPDATE po_items SET received_qty = ?, status = ? WHERE po_item_id = ?")
                                ->execute([$new_rcvd, $itm_status, $po_item_id]);
                            $received_units += $qty_to_receive;
                                
                            // Update Inventory + Phase 5 ledger + audit
                            $pdo->prepare("UPDATE inventory_parts SET stock_level = stock_level + ? WHERE part_id = ?")
                                ->execute([$qty_to_receive, $itm['part_id']]);
                            $pdo->prepare("INSERT INTO inventory_ledger (part_id, change_qty, reason, reference_type, reference_id, actor_user_id) VALUES (?, ?, 'po_receipt', 'purchase_orders', ?, ?)")
                                ->execute([$itm['part_id'], $qty_to_receive, $action_po_id, $user_id]);
                            wcc_audit_log('inventory.receipt', 'inventory_parts', $itm['part_id'], null, ['qty' => $qty_to_receive], 'PO ' . $action_po_id . ' receipt');
                                
                            // Log Line item receipt with part name
                            $part_label = $itm['part_name'] ?? ('Part #' . $itm['part_id']);
                            $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, changed_by) VALUES (?, ?, ?, ?, ?)")
                                ->execute([$action_po_id, "Received $qty_to_receive × $part_label ($new_rcvd/{$itm['ordered_qty']})", $old_item_status, $itm_status, $user_id]);
                        }
                    }
                }
                
                if ($received_units === 0) {   /* nothing taken in: no status step, no trail line ("Receipt Processed" for nothing) */
                    $pdo->rollBack();
                    $_SESSION['po_fx_notice'] = ['err', __('logi.purchase_orders.received_none')];
                    header("Location: /_logi/purchase_orders.php");
                    exit;
                }

                // Re-evaluate PO Status
                $chk = $pdo->prepare("SELECT SUM(ordered_qty) as t_ord, SUM(received_qty) as t_rcv FROM po_items WHERE po_id = ?");
                $chk->execute([$action_po_id]);
                $totals = $chk->fetch();
                
                $old_po_st = $pdo->prepare("SELECT status FROM purchase_orders WHERE po_id = ?");
                $old_po_st->execute([$action_po_id]);
                $old_po_status = $old_po_st->fetchColumn();
                
                $final_status = ($totals['t_rcv'] >= $totals['t_ord']) ? 'Fully Received' : 'Partially Received';
                $pdo->prepare("UPDATE purchase_orders SET status = ? WHERE po_id = ?")->execute([$final_status, $action_po_id]);
                
                if ($final_status === 'Fully Received' && $old_po_status !== 'Fully Received') {
                    /* OP-47: department budgets are plant-currency amounts, so receipt consumes the order's
                       PLANT amount, fixed at approval. An order stored before 0067 without one consumes its old
                       total as it always did, and the log line says it was never converted. */
                    $po_info_stmt = $pdo->prepare("SELECT dept_id, total_amount, total_plant, plant_currency, transaction_currency, fx_state, po_number FROM purchase_orders WHERE po_id = ?");
                    $po_info_stmt->execute([$action_po_id]);
                    $po_info = $po_info_stmt->fetch();
                    if ($po_info && $po_info['dept_id']) {
                        $consume = $po_info['total_plant'] !== null ? (float)$po_info['total_plant'] : (float)$po_info['total_amount'];
                        $consumeNote = "PO Received: " . $po_info['po_number']
                            . ($po_info['total_plant'] !== null
                                ? ' (' . wcc_fx_money((float)$po_info['total_plant'], (string)$po_info['plant_currency']) . ')'
                                : ' (legacy order, not converted to the plant currency)');
                        $pdo->prepare("UPDATE departments SET budget_consumed = budget_consumed + ? WHERE dept_id = ?")->execute([$consume, $po_info['dept_id']]);
                        $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Consume', ?, ?, ?)")->execute([$po_info['dept_id'], $consume, $consumeNote, $user_id]);
                    }
                }
                
                $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, changed_by) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$action_po_id, 'Receipt Processed', $old_po_status, $final_status, $user_id]);
                $pdo->commit();
                /* the page said nothing after a receipt (and a receipt of nothing changed nothing as silently - above) */
                $_SESSION['po_fx_notice'] = ['ok', __n('logi.purchase_orders.received_ok', $received_units,
                    ['po' => (string)$recv_row['po_number'], 'status' => __enum('po.status', (string)$final_status)])];
            }
            header("Location: /_logi/purchase_orders.php");
            exit;
        }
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
    
    $item_stmt = $pdo->query("
        SELECT i.*, COALESCE(i.part_name, p.part_name) AS part_name, p.internal_code   -- DR-01: the name the line was raised with
        FROM po_items i
        LEFT JOIN inventory_parts p ON i.part_id = p.part_id
    ");
    $all_items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $po_details = [];
    foreach($all_items as $itm) {
        $po_details[$itm['po_id']][] = $itm;
    }
    
    // Fetch Audit Logs
    $log_stmt = $pdo->query("
        SELECT l.*, u.username 
        FROM po_status_logs l
        LEFT JOIN users u ON l.changed_by = u.user_id
        ORDER BY l.created_at DESC
    ");
    $all_logs = $log_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $po_logs = [];
    foreach($all_logs as $lg) {
        $po_logs[$lg['po_id']][] = $lg;
    }

    // Fetch attached documents (invoices) keyed by po_id
    $po_docs = [];
    try {
        $doc_stmt = $pdo->query("SELECT po_id, doc_type, file_path, original_name FROM po_documents");
        foreach($doc_stmt->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $po_docs[$d['po_id']][$d['doc_type']] = $d;
        }
    } catch (Exception $e) { /* table may not exist pre-migration */ }

    /* OP-47: what the currency forms offer, and the auto-approve policy the workflow dialog describes */
    $fxPlant   = wcc_plant_currency($pdo);
    $fxChoices = wcc_fx_txn_choices($pdo);
    $fxMode    = wcc_fx_mode($pdo);
    $fxLimit   = wcc_fx_plant_limit($pdo);
    $fxLimits  = [];
    foreach (wcc_currencies($pdo) as $fxCode => $fxRow) {
        if ($fxRow['approve_limit'] !== null) { $fxLimits[] = wcc_fx_money((float)$fxRow['approve_limit'], (string)$fxCode); }
    }

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../_trck/tracking_stepper.php';
$fxNotice = $_SESSION['po_fx_notice'] ?? null;
unset($_SESSION['po_fx_notice']);
?>
<?php
$page_title = __('nav.purchase_orders');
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
        
        /* Table inside details for line items */
        .items-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .items-table th, .items-table td { padding: 8px; text-align: left; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9em; }
        .items-table th { color: var(--text-secondary); }
        
        .action-panel { background: rgba(0,0,0,0.1); padding: 10px 15px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.05); margin-top: 15px; display:flex; justify-content: space-between; align-items:center; }
        /* Solid fills so text stays legible in BOTH light and dark themes */
        .action-btn { background: linear-gradient(135deg, var(--sky-600), var(--sky-700)); color: #fff; border: 1px solid transparent; padding: 7px 14px; border-radius: 8px; cursor: pointer; font-size: 0.85em; font-weight: 600; transition: filter 0.2s, transform 0.2s, box-shadow 0.2s; box-shadow: 0 2px 6px rgba(0,0,0,0.25); }
        .action-btn:hover { filter: brightness(1.12); transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,0.3); }
        .action-btn.reject { background: linear-gradient(135deg, #ef4444, #dc2626); }
        .action-btn.receive { background: linear-gradient(135deg, #10b981, #059669); }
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
            <h1><?= __e('nav.purchase_orders') ?></h1>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center;">
                <?php if (wcc_admin_panel_opens()): ?>
                <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
                <?php endif; ?>
                <?php if (can('approve_purchase_orders')): ?>
                <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="openWccModal('workflowModal')" title="<?= __e('logi.purchase_orders.approval_workflow_settings') ?>" data-css="white-space:nowrap;">⚙️ <?= __e('logi.purchase_orders.workflow_btn') ?></button>
                <?php endif; ?>
                <?php if (can('manage_currencies')): ?>
                <a href="/_logi/currencies.php" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">💱 <?= __e('logi.fx.currencies_btn') ?></a>
                <?php endif; ?>
                <div id="searchWrapper">
                    <div id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                        <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_po') ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;">
                        
                    </div>
                </div>
            </div>
        </div>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
        <?php if (is_array($fxNotice)): ?>
        <div class="pcm-notice <?= $fxNotice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" id="poFxNotice"><?= htmlspecialchars((string)$fxNotice[1]) ?></div>
        <?php endif; ?>

        <div class="table-container" data-cn="<?= WCC_CN ?>" data-css="overflow-x:auto;">
            <?= wcc_pager_html($pg, $totalItems, 'orders') ?>
            <table class="data-table" id="poTable">
                <thead>
                    <tr>
                        <th  class="col-min"><?= __e('logi.purchase_orders.po') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_orders.vendor') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_orders.total_amount') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_orders.status') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_orders.approval_level') ?></th>
                        <th  class="col-min"><?= __e('logi.purchase_orders.date') ?></th>
                    </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="5" placeholder="<?= __e('logi.purchase_orders.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                </tr>
                </thead>
                <tbody>
            <?php
            $can_approve = can('approve_purchase_orders'); // cost sign-off
            $can_fulfill = can('fulfill_purchase_orders'); // ship / receive / close
            ?>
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
                /* OP-47: the total in the order's transaction currency, its plant-currency amount and whether
                   the amounts are binding yet; an order stored before 0067 with mixed lines says so */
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
                    <td colspan="12" data-cn="<?= WCC_CN ?>" data-css="padding:0;">
                        <div class="child-content">
                            <div class="grid-4" data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 20px;">
                                <div data-cn="<?= WCC_CN ?>" data-css="grid-column: span 4; margin-bottom: 5px;">
                                    <?php
                                    render_tracking_stepper($i['status'], $can_approve, $i['po_id'], $i['username'] ?? __('logi.purchase_orders.system_user'), $can_fulfill);
                                    ?>
                                </div>
                                <div class="detail-card" data-cn="<?= WCC_CN ?>" data-css="grid-column: span 3;">
                                    <h4><?= __e('logi.purchase_orders.line_items') ?></h4>
                                    <form method="POST">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action_po_id" value="<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>">
                                        <table class="items-table">
                                            <thead>
                                                <tr>
                                                    <th><?= __e('logi.purchase_orders.part_sku') ?></th>
                                                    <th><?= __e('logi.purchase_orders.description') ?></th>
                                                    <th><?= __e('logi.purchase_orders.qty_ordered') ?></th>
                                                    <th><?= __e('logi.purchase_orders.qty_rcvd') ?></th>
                                                    <th><?= __e('logi.purchase_orders.unit_price') ?></th>
                                                    <th><?= __e('logi.fx.line_total_txn', ['code' => $mv['txn'] ?? '']) ?></th>
                                                    <th><?= __e('logi.purchase_orders.status') ?></th>
                                                    <?php if(in_array($i['status'], ['In Transit', 'Partially Received']) && $can_fulfill): ?>
                                                        <th><?= __e('logi.purchase_orders.receive_qty') ?></th>
                                                    <?php endif; ?>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php if(isset($po_details[$i['po_id']])): ?>
                                                    <?php foreach($po_details[$i['po_id']] as $itm): ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars($itm['internal_code'] ?? __('common.na')) ?></td>
                                                        <td><?= htmlspecialchars($itm['part_name'] ?? __('logi.purchase_orders.unknown_part')) ?></td>
                                                        <td><?= htmlspecialchars((string)$itm['ordered_qty']) ?></td>
                                                        <td><?= htmlspecialchars((string)$itm['received_qty']) ?></td>
                                                        <td><?= number_format((float)$itm['unit_price'], 2) ?> <?= htmlspecialchars((string)($itm['currency'] ?? 'USD')) ?></td>
                                                        <td class="fx-line-total"><?= htmlspecialchars($itm['line_total_txn'] !== null ? wcc_fx_money((float)$itm['line_total_txn'], $mv['txn']) : ($mv['txn'] !== null ? __('logi.fx.rate_missing_short') : '—')) ?>
                                                            <?php if ($itm['fx_rate_to_txn'] !== null && (float)$itm['fx_rate_to_txn'] !== 1.0): ?><br><span data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('logi.fx.line_rate', ['from' => (string)$itm['currency'], 'rate' => wcc_fx_rate_label((float)$itm['fx_rate_to_txn']), 'to' => (string)$mv['txn']]) ?></span><?php endif; ?></td>
                                                        <td><?= htmlspecialchars(__enum('po.item_status', (string)$itm['status'])) ?><?php if ((int)($itm['not_received_qty'] ?? 0) > 0): ?><br><small><?= __e('po.short.line_not_received', ['n' => (int)$itm['not_received_qty']]) ?></small><?php endif; ?></td>
                                                        <?php if(in_array($i['status'], ['In Transit', 'Partially Received']) && $can_fulfill): ?>
                                                            <td>
                                                                <?php if($itm['status'] !== 'Received'): ?>
                                                                    <input type="number" name="receive_qty[<?= htmlspecialchars((string)($itm['po_item_id']), ENT_QUOTES, 'UTF-8') ?>]" min="0" max="<?= $itm['ordered_qty'] - $itm['received_qty'] ?>" value="0" data-cn="<?= WCC_CN ?>" data-css="width:60px; padding: 4px;">
                                                                <?php else: ?>
                                                                    -
                                                                <?php endif; ?>
                                                            </td>
                                                        <?php endif; ?>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <tr><td colspan="8"><?= __e('logi.purchase_orders.no_line_items_attached') ?></td></tr>
                                                <?php endif; ?>
                                            </tbody>
                                        </table>
                                        <?php if(in_array($i['status'], ['In Transit', 'Partially Received']) && $can_fulfill): ?>
                                            <button type="submit" name="process_receipt" value="1" class="action-btn receive" data-cn="<?= WCC_CN ?>" data-css="margin-top: 10px; float:right;">📦 <?= __e('logi.purchase_orders.process_receipt') ?></button>
                                            <div data-cn="<?= WCC_CN ?>" data-css="clear:both;"></div>
                                        <?php endif; ?>
                                    </form>
                                </div>
                                <?php /* OP-47: the order's currency - what it is priced in, what that is in the plant currency,
                                         with which rate of which day, and whether that is binding yet */ ?>
                                <div class="detail-card fx-card" data-po-id="<?= (int)$i['po_id'] ?>">
                                    <h4><?= __e('logi.fx.card_title') ?></h4>
                                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-direction:column; gap:6px; font-size:0.9em;">
                                        <div><span class="pcm-chip <?= $mv['chip_class'] ?>"><?= htmlspecialchars((string)$mv['chip']) ?></span></div>
                                        <div><strong><?= __e('logi.fx.txn_currency') ?>:</strong> <?= htmlspecialchars($mv['txn'] ?? __('logi.fx.none_legacy')) ?></div>
                                        <div><strong><?= __e('logi.fx.total') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= htmlspecialchars((string)$mv['total']) ?></span></div>
                                        <?php if ($i['total_plant'] !== null): ?>
                                        <div><strong><?= __e('logi.fx.total_plant') ?>:</strong> <span class="fx-total-plant" data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= htmlspecialchars(wcc_fx_money((float)$i['total_plant'], (string)$i['plant_currency'])) ?></span></div>
                                        <?php elseif ($mv['plant'] !== null): ?>
                                        <div><strong><?= __e('logi.fx.total_plant') ?>:</strong> <?= htmlspecialchars((string)$mv['plant']) ?></div>
                                        <?php endif; ?>
                                        <?php if ($i['fx_rate_to_plant'] !== null && (string)$i['transaction_currency'] !== (string)$i['plant_currency']): ?>
                                        <div><strong><?= __e('logi.fx.rate') ?>:</strong> <?= __e('logi.fx.line_rate', ['from' => (string)$i['transaction_currency'], 'rate' => wcc_fx_rate_label((float)$i['fx_rate_to_plant']), 'to' => (string)$i['plant_currency']]) ?></div>
                                        <?php endif; ?>
                                        <?php if ($mv['rates'] !== null): ?><div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);"><?= htmlspecialchars((string)$mv['rates']) ?></div><?php endif; ?>
                                        <?php if (!empty($i['fx_note'])): ?><div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em;"><?= htmlspecialchars((string)$i['fx_note']) ?></div><?php endif; ?>
                                        <?php if ($can_approve && in_array($i['status'], ['Draft', 'Pending Approval'], true) && $mv['state'] !== 'fixed'): ?>
                                        <form method="POST" class="fx-currency-form" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:6px; align-items:flex-end; margin-top:6px; flex-wrap:wrap;">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="set_currency_po_id" value="<?= (int)$i['po_id'] ?>">
                                            <label data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary);"><?= __e('logi.fx.change_currency') ?>
                                                <select name="transaction_currency" data-cn="<?= WCC_CN ?>" data-css="display:block; padding:4px;">
                                                    <?php foreach ($fxChoices as $fxCode): ?>
                                                    <option value="<?= htmlspecialchars($fxCode) ?>"<?= $fxCode === $mv['txn'] ? ' selected' : '' ?>><?= htmlspecialchars($fxCode) ?></option>
                                                    <?php endforeach; ?>
                                                </select></label>
                                            <button type="submit" class="pill-btn pill-info pill-sm"><?= __e('logi.fx.change_currency_btn') ?></button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            
                            <div data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 20px;">
                                <div class="detail-card">
                                    <h4><?= __e('logi.purchase_orders.lifecycle_audit_trail_iatf_compliant') ?></h4>
                                    <ul data-cn="<?= WCC_CN ?>" data-css="list-style: none; padding: 0; font-size: 0.9em; margin: 0 0 12px; max-height: 180px; overflow-y: auto;">
                                        <?php if(isset($po_logs[$i['po_id']])): ?>
                                            <?php foreach($po_logs[$i['po_id']] as $log): ?>
                                                <li data-cn="<?= WCC_CN ?>" data-css="border-bottom: 1px solid rgba(255,255,255,0.1); padding: 6px 0;">
                                                    <div>
                                                        <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);">[<?= htmlspecialchars((string)($log['created_at']), ENT_QUOTES, 'UTF-8') ?>]</span>
                                                        <strong><?= htmlspecialchars($log['username'] ?? __('logi.purchase_orders.system_user')) ?></strong>:
                                                        <?php if(($log['action_type'] ?? '') === 'Comment'): ?>
                                                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--warning);">💬 <?= __e('logi.purchase_orders.comment_label') ?></span>
                                                        <?php else: ?>
                                                            <?= htmlspecialchars(__enum('po.action', (string)$log['action_type'])) ?>
                                                        <?php endif; ?>
                                                        <?php if($log['status_to']): ?>
                                                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);">(&rarr; <?= htmlspecialchars(__enum('po.status', (string)$log['status_to'])) ?>)</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php if(!empty($log['note'])): ?>
                                                        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:3px; padding:6px 10px; background:rgba(255,255,255,0.04); border-left:3px solid var(--text-accent); border-radius:4px; color:var(--text-primary); font-size:0.95em; white-space:pre-wrap;"><?= htmlspecialchars((string)$log['note']) ?></div>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <li><?= __e('logi.purchase_orders.no_audit_logs_found') ?></li>
                                        <?php endif; ?>
                                    </ul>
                                    <?php if(!in_array($i['status'], ['Closed', 'Cancelled'])): ?>
                                    <form method="POST" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; align-items:flex-end;">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="add_po_comment">
                                        <input type="hidden" name="comment_po_id" value="<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>">
                                        <div data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                                            <label data-cn="<?= WCC_CN ?>" data-css="font-size:0.8em; color:var(--text-secondary);"><?= __e('logi.purchase_orders.add_note') ?></label>
                                            <input type="text" name="comment_note" required placeholder="<?= __e('logi.purchase_orders.e_g_vendor_confirmed_dispatch') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:8px; border-radius:6px; background:var(--input-bg); border:1px solid var(--input-border); color:var(--input-text); box-sizing:border-box;">
                                        </div>
                                        <button type="submit" class="pill-btn pill-info pill-sm" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">💬 <?= __e('logi.purchase_orders.post') ?></button>
                                    </form>
                                    <?php endif; ?>
                                </div>

                                <div class="detail-card">
                                    <h4><?= __e('logi.purchase_orders.documents') ?></h4>
                                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; flex-direction:column; gap:10px;">
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 10px; background:rgba(255,255,255,0.03); border-radius:8px;">
                                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);">📄 <?= __e('logi.purchase_orders.doc_requisition') ?></span>
                                            <button type="button" class="pill-btn pill-info pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openDoc('/_logi/pr_document.php?po_id=<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>&type=pr')"><?= __e('logi.purchase_orders.view_print') ?></button>
                                        </div>
                                        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between; gap:10px; padding:8px 10px; background:rgba(255,255,255,0.03); border-radius:8px;">
                                            <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);">🧾 <?= __e('logi.purchase_orders.doc_invoice') ?></span>
                                            <?php if(isset($po_docs[$i['po_id']]['invoice'])): ?>
                                                <button type="button" class="pill-btn pill-info pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openDoc('/_logi/po_invoice.php?po_id=<?= (int)$i['po_id'] ?>')" title="<?= htmlspecialchars($po_docs[$i['po_id']]['invoice']['original_name'] ?? '') ?>"><?= __e('logi.purchase_orders.view_invoice') ?></button>
                                            <?php else: ?>
                                                <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-size:0.85em;"><?= __e('logi.purchase_orders.not_attached') ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if(in_array($i['status'], ['Shipped','In Transit','Partially Received','Fully Received','Closed'])): ?>
                                        <form method="POST" enctype="multipart/form-data" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; align-items:center; margin-top:4px;">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="upload_invoice">
                                            <input type="hidden" name="invoice_po_id" value="<?= htmlspecialchars((string)($i['po_id']), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="file" name="invoice_file" accept=".pdf,.png,.jpg,.jpeg,.webp" required data-cn="<?= WCC_CN ?>" data-css="flex:1; font-size:0.82em; color:var(--text-secondary);">
                                            <button type="submit" class="pill-btn pill-success pill-sm">⬆ <?= __e('logi.purchase_orders.upload') ?></button>
                                        </form>
                                        <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-size:0.78em;"><?= __e('logi.purchase_orders.attach_hint') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </main>
    
    <?php if (can('approve_purchase_orders')): ?>
    <!-- Approval workflow settings — approvers only (matching server-side gate) -->
    <div class="wcc-modal" id="workflowModal" role="dialog" aria-modal="true" aria-labelledby="workflowModalTitle">
        <div class="wcc-modal-content wcc-modal-md">
            <div class="wcc-modal-header">
                <h3 id="workflowModalTitle">🛒 <?= __e('logi.purchase_orders.approval_workflow') ?></h3>
                <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('workflowModal')" aria-label="<?= __e('logi.purchase_orders.close') ?>">✕</button>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_procurement">

                <?php $proc_on = ($proc_settings['procurement_workflow_enabled'] ?? '1') === '1'; ?>
                <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:14px; cursor:pointer;">
                    <input type="checkbox" name="procurement_workflow_enabled" value="1" <?= $proc_on ? 'checked' : '' ?> data-cn="<?= WCC_CN ?>" data-css="width:20px; height:20px; accent-color: var(--text-accent); cursor:pointer; flex-shrink:0;">
                    <span>
                        <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('logi.purchase_orders.require_approval') ?></strong><br>
                        <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em;">
                            <?= __('logi.purchase_orders.workflow_on_off') ?>
                        </span>
                    </span>
                </label>

                <?php /* OP-47: the auto-approve limit is an amount in a currency, so it is set with the currencies
                         (/_logi/currencies.php, manage_currencies); this dialog says what is in force */ ?>
                <div class="fx-policy" data-cn="<?= WCC_CN ?>" data-css="margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--panel-border);">
                    <label data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); display:block; margin-bottom: 6px;"><?= __e('logi.purchase_orders.auto_limit') ?></label>
                    <p data-cn="<?= WCC_CN ?>" data-css="margin:0; font-family: monospace;">
                        <?php if ($fxMode === 'currency'): ?>
                            <?= __e('logi.fx.policy_currency', ['limits' => $fxLimits ? implode(', ', $fxLimits) : __('logi.fx.policy_none')]) ?>
                        <?php else: ?>
                            <?= __e('logi.fx.policy_plant', ['limit' => $fxLimit > 0 ? wcc_fx_money($fxLimit, $fxPlant) : __('logi.fx.policy_off')]) ?>
                        <?php endif; ?>
                    </p>
                    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size: 0.85em; margin-top: 6px;">
                        <?php if (can('manage_currencies')): ?>
                            <a href="/_logi/currencies.php"><?= __e('logi.fx.policy_edit_link') ?></a>
                        <?php else: ?>
                            <?= __e('logi.fx.policy_who') ?>
                        <?php endif; ?>
                    </p>
                </div>

                <div class="wcc-modal-footer">
                    <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('workflowModal')"><?= __e('common.cancel_action') ?></button>
                    <button type="submit" class="pill-btn pill-success">💾 <?= __e('logi.purchase_orders.save_workflow') ?></button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script nonce="<?= WCC_CN ?>">
    function openDoc(url) {
        window.open(url, 'WccDoc', 'width=920,height=840,menubar=no,toolbar=no');
    }
    function openPRDocument(poId) {
        openDoc('/_logi/pr_document.php?po_id=' + poId + '&type=pr');
    }
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'workflow_saved'): ?>
    document.addEventListener('DOMContentLoaded', () => { if (typeof showToast === 'function') showToast(<?= __js('logi.purchase_orders.workflow_saved') ?>, 'success'); });
    <?php endif; ?>
    <?php if (($_GET['err'] ?? '') === 'receive_state'): /* was raised by the receipt handler and shown nowhere */ ?>
    document.addEventListener('DOMContentLoaded', () => { if (typeof showToast === 'function') showToast(<?= __js('logi.purchase_orders.err_receive_state') ?>, 'error'); });
    <?php endif; ?>
    </script>
<?= wcc_pager_script($pg, $totalItems) ?>
</body>
</html>



