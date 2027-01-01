<?php
/**
 * Purchase Requests Resource Handler
 *
 * IMPORTANT: There is no separate purchase_requests table.
 * A PR is a row in purchase_orders (typically po_number like PR-YYYYMMDD-####),
 * matching the web UI in _logi/purchase_requests.php.
 *
 * Writes, audited 2026-10-12 against the web UI:
 *   POST    as _logi/purchase_requests.php:20-95, plus what its FORM enforces and its handler does
 *           not: only Active parts can be ordered (the form lists Active parts only, :464), and an
 *           unknown vendor or department is a 422 instead of an FK 500.
 *   PUT     Issued / Cancelled through api_v1_po_set_status() (purchase_orders.php) - the UI's gate
 *           and the shared transition map. The hand-rolled check here accepted 'Cancelled' from ANY
 *           status, so a Shipped, In Transit, received or Closed order could be cancelled with its
 *           goods and budget still booked against it.
 *   DELETE  405 - the UI cancels, it never deletes; the old branch deleted the audit trail with the row.
 *
 * Currencies (OP-47, migration 0067): POST takes an optional transaction_currency (alias currency; default the
 * plant currency, 422 when not an active currency) and prices every line in it with today's rates; the response
 * adds transaction_currency, plant_currency, total_plant, fx_rate_to_plant, fx_rate_date, fx_state, fx_note and
 * fx_missing. total_amount is the total IN the transaction currency, null while a needed rate is missing (the
 * request then always waits for a person). PUT/PATCH {transaction_currency} alone re-prices a request that awaits
 * approval; approving (status Issued) fixes the amounts and is a 409 while a needed rate is missing.
 */

require_once __DIR__ . '/../../../inc/procurement.php';
require_once __DIR__ . '/../../../inc/currency.php';   /* OP-47: transaction / plant currency */
require_once __DIR__ . '/../../../inc/notifications.php';
// api_v1_po_set_status(): one status-change path for both REST doors onto purchase_orders (2026-10-12).
require_once __DIR__ . '/purchase_orders.php';

function handle_purchase_requests($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('view_purchase_requests');
            if ($id) {
                $stmt = $pdo->prepare(
                    "SELECT po.*, v.vendor_name, u.username AS created_by_name
                     FROM purchase_orders po
                     LEFT JOIN vendors_suppliers v ON po.vendor_id = v.vendor_id
                     LEFT JOIN users u ON po.created_by = u.user_id
                     WHERE po.po_id = ?"
                );
                $stmt->execute([$id]);
                $pr = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$pr) {
                    api_error('Purchase request not found', 404);
                }
                $itemsStmt = $pdo->prepare(
                    "SELECT pi.*, COALESCE(pi.part_name, p.part_name) AS part_name, p.internal_code   /* DR-01: the name the line was raised with */
                     FROM po_items pi
                     LEFT JOIN inventory_parts p ON pi.part_id = p.part_id
                     WHERE pi.po_id = ?"
                );
                $itemsStmt->execute([$id]);
                $pr['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
                api_response(true, $pr);
            }

            list($page, $per_page, $offset) = get_pagination();
            $status = $_GET['status'] ?? null;
            $sql = "SELECT po.*, v.vendor_name, u.username AS created_by_name
                    FROM purchase_orders po
                    LEFT JOIN vendors_suppliers v ON po.vendor_id = v.vendor_id
                    LEFT JOIN users u ON po.created_by = u.user_id
                    WHERE 1=1";
            $params = [];
            if ($status) {
                $sql .= " AND po.status = ?";
                $params[] = $status;
            }
            $sql .= " ORDER BY po.po_id DESC LIMIT ? OFFSET ?";
            $params[] = $per_page;
            $params[] = $offset;
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $meta = build_meta($page, $per_page, count($items));
            api_response(true, $items, '', 200, $meta);
            break;

        case 'POST':
            // Create PR the same way as the web UI: vendor + line items + procurement route.
            require_api_perm('create_purchase_requests');
            if (!is_array($input)) {
                api_error('A JSON object body is required', 400);
            }
            // Same guard as the page (wcc_demo_guard_post 'po_vendor_id' => 'Purchase requests'), 2026-10-12.
            require_once __DIR__ . '/../../../inc/demo_mode.php';
            if (wcc_demo_mode()) {
                api_error('Purchase requests are disabled in the public demo.', 403);
            }
            $vendor_id = (int)($input['vendor_id'] ?? 0);
            $dept_id = !empty($input['dept_id']) ? (int)$input['dept_id'] : null;
            $lines = $input['items'] ?? $input['lines'] ?? [];
            if ($vendor_id <= 0) {
                api_error('vendor_id is required');
            }
            /* OP-73 (2026-10-17): a request is charged to a department's budget, so one is required - the same rule as
               the web form. An unknown one stays a 422 below. */
            if ($dept_id === null || $dept_id <= 0) {
                api_error('dept_id is required: a purchase request is charged to a department');
            }
            if (!is_array($lines) || count($lines) === 0) {
                api_error('items[] with part_id and qty is required');
            }
            // The web form only offers vendors and departments that exist; a bad id was an FK 500 here.
            $chk = $pdo->prepare('SELECT 1 FROM vendors_suppliers WHERE vendor_id = ?');
            $chk->execute([$vendor_id]);
            if (!$chk->fetchColumn()) {
                api_error('vendor_id does not name a vendor', 422);
            }
            if ($dept_id !== null) {
                $chk = $pdo->prepare('SELECT 1 FROM departments WHERE dept_id = ?');
                $chk->execute([$dept_id]);
                if (!$chk->fetchColumn()) {
                    api_error('dept_id does not name a department', 422);
                }
            }

            /* OP-47 (2026-10-14): the request's transaction currency - optional, the plant currency when
               absent; anything but an active currency of the master is a 422 before anything is written. */
            $txnIn = $input['transaction_currency'] ?? $input['currency'] ?? null;
            if ($txnIn !== null && !is_string($txnIn)) {
                api_error('transaction_currency must be an ISO 4217 code string', 422);
            }
            $txn = strtoupper(trim((string)$txnIn));
            if ($txn === '') {
                $txn = wcc_plant_currency($pdo);
            }
            if (!in_array($txn, wcc_fx_txn_choices($pdo), true)) {
                api_error("transaction_currency '" . $txn . "' is not an active currency here. Use one of: "
                    . implode(', ', wcc_fx_txn_choices($pdo)) . ' (the plant currency is ' . wcc_plant_currency($pdo) . ')', 422);
            }

            $final_items = [];
            foreach ($lines as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $pid = (int)($line['part_id'] ?? 0);
                $qty = (int)($line['qty'] ?? $line['quantity'] ?? 0);
                if ($pid <= 0 || $qty <= 0) {
                    continue;
                }
                $priced = wcc_po_price_lines($pdo, [['part_id' => $pid, 'qty' => $qty]]);
                if ($priced === []) {
                    continue;
                }
                $part = $priced[0];
                // 2026-10-12: the PR form lists Active parts only (_logi/purchase_requests.php:464) and
                // auto-reorder never orders a non-Active part (inc/reorder.php:31). A retired part
                // (DELETE /inventory now retires instead of deleting) must not be orderable here either.
                if ($part['lifecycle_status'] !== 'Active') {
                    api_error('Part ' . (int)$part['part_id'] . ' is ' . $part['lifecycle_status']
                        . ': only Active parts can be requisitioned (order its replacement instead)', 422);
                }
                // Each line keeps its part's price AND currency (OP-47: the currency was never stored before).
                $final_items[] = $part;
            }
            if (count($final_items) === 0) {
                api_error('No valid line items');
            }

            $quote = wcc_fx_quote($pdo, $final_items, $txn);
            $route = wcc_procurement_route($pdo, (float)$quote['total_plant'], $quote);
            $status = $route['status'];
            $approval_level = $route['approval_level'];
            $auto_approved = $route['auto_approved'];
            $created_by = $_SESSION['user_id'] ?? null;

            $pdo->beginTransaction();
            try {
                $new = wcc_po_store_new($pdo, ['vendor_id' => $vendor_id, 'dept_id' => $dept_id, 'created_by' => $created_by],
                    $final_items, $quote, $route, 'PR');
                $po_id = $new['po_id'];
                $po_number = $new['po_number'];
                $stmt_log = $pdo->prepare(
                    "INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                $stmt_log->execute([
                    $po_id, 'PR Submitted', 'Draft', ($auto_approved ? 'Pending Approval' : $status), $route['hold_reason'], $created_by,
                ]);
                if ($auto_approved) {
                    $stmt_log->execute([
                        $po_id, 'Auto-Approved', 'Pending Approval', 'Issued', $route['reason'], $created_by,
                    ]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $amount = wcc_fx_money($quote['total_txn'], $txn);
            require_once __DIR__ . '/../../../inc/notify_events.php';   /* OP-66: the site's choice; the reader's language */
            $by = $created_by !== null ? (int)$created_by : 0;
            if ($auto_approved) {
                wcc_notify_event_send($pdo, 'po.awaiting', ['requester' => [$by]], $by, 'notify.po.awaiting',
                    ['po' => $po_number, 'amount' => $amount], '/_logi/purchase_orders.php', 'info');
            } else {
                wcc_notify_event_send($pdo, 'pr.pending', ['requester' => [$by]], $by,
                    $quote['ok'] ? 'notify.pr.pending' : 'notify.pr.pending_norate', ['po' => $po_number, 'amount' => $amount],
                    '/_logi/purchase_orders.php', 'warning');
            }

            api_response(true, [
                'po_id' => $po_id,
                'po_number' => $po_number,
                'status' => $status,
                'approval_level' => $approval_level,
                'total_amount' => $quote['total_txn'],
                'auto_approved' => $auto_approved,
                /* OP-47 */
                'transaction_currency' => $txn,
                'plant_currency' => $quote['plant_currency'],
                'total_plant' => $quote['total_plant'],
                'fx_rate_to_plant' => $quote['fx_rate_to_plant'],
                'fx_rate_date' => $quote['date'],
                'fx_state' => $new['fx_state'],
                'fx_note' => $quote['note'],
                'fx_missing' => array_values(array_merge($quote['missing'], $quote['invalid'])),
            ], 'Purchase request created', 201);
            break;

        case 'PUT':
        case 'PATCH':
            // Cost approval / cancel only — not logistics fulfilment.
            // 2026-10-12: who may do which hop is decided by api_v1_po_set_status() - the UI's page gate
            // (approve OR fulfil) and then wcc_po_transition_allowed() per edge: Issued needs approve,
            // Cancelled needs approve or fulfil and only from Draft / Pending Approval / Issued. The blanket
            // require_api_perm('approve_purchase_orders') that stood here is gone because the web UI also
            // lets a fulfiller cancel; the per-edge check still refuses a fulfiller's 'Issued'.
            api_v1_po_require_gate();
            if (!$id || !ctype_digit((string)$id)) {
                api_error('PR / PO ID required');
            }
            if (!is_array($input)) {
                api_error('A JSON object body is required', 400);
            }
            foreach (array_keys($input) as $field) {
                if ($field !== 'status' && $field !== 'note' && $field !== 'transaction_currency') {
                    api_error("'$field' cannot be changed through the API. Editable: status (Issued or Cancelled, with an optional note), "
                        . 'or transaction_currency alone while the request awaits approval.', 422);
                }
            }
            // OP-47: the transaction currency of a request that is not approved yet - on its own, never with a status.
            if (array_key_exists('transaction_currency', $input)) {
                if (array_key_exists('status', $input) || array_key_exists('note', $input)) {
                    api_error('Send transaction_currency on its own: a currency change and a status change are two steps '
                        . '(change the currency, then approve with the new amounts).', 422);
                }
                api_v1_po_set_currency($pdo, (int)$id, $input['transaction_currency'], 'Purchase request');
                api_response(true, null, 'Purchase request currency changed');
            }

            $new_status = $input['status'] ?? null;
            if ($new_status === null) {
                api_error('status is required for update (Issued or Cancelled)', 422);
            }
            $allowed = ['Issued', 'Cancelled'];
            if (!in_array($new_status, $allowed, true)) {
                api_error('Invalid status for PR approval path. Use Issued or Cancelled (fulfilment uses /purchase-orders).', 422);
            }

            api_v1_po_set_status($pdo, (int)$id, $new_status, $input['note'] ?? null, 'Purchase request');
            if ($new_status === 'Issued') {
                require_once __DIR__ . '/../../../inc/notify_events.php';
                wcc_notify_event_send($pdo, 'po.awaiting', [], (int)($_SESSION['user_id'] ?? 0), 'notify.po.approved_id',
                    ['id' => (string)$id], '/_logi/purchase_orders.php', 'info');
            }
            api_response(true, null, 'Purchase request updated');
            break;

        case 'DELETE':
            // 2026-10-12: the web UI cancels a request, it never deletes one. This branch deleted the
            // request's po_status_logs - its whole audit trail - together with the row, and logged nothing.
            header('Allow: GET, POST, PUT, PATCH');
            api_error('Purchase requests are not deleted. Cancel instead: PUT /purchase-requests/{id} {"status":"Cancelled"} '
                . '(allowed from Draft, Pending Approval or Issued). The request and its audit trail are kept.', 405);
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
