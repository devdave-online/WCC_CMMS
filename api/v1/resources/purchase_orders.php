<?php
/**
 * Purchase Orders Resource Handler
 * Covers purchase_orders + po_items. Status transitions respect
 * approve_purchase_orders vs fulfill_purchase_orders (same as web UI).
 *
 * The writes follow the web app's rules (audited 2026-10-12, route by route against
 * _logi/purchase_orders.php, _logi/purchase_requests.php and _trck/tracking_stepper.php):
 *   POST    405. The web UI never creates an order directly: an order is a purchase request
 *           (_logi/purchase_requests.php:20-95) routed through wcc_procurement_route(). This branch
 *           inserted into a 'notes' column that does not exist, so it was an unconditional 500 -
 *           and had it worked it would have made a Draft with a client-chosen total and no lines.
 *   PUT     changes the STATUS only, through api_v1_po_set_status() below - the UI's own gate,
 *           the shared transition map and the same po_status_logs row. It used to also write
 *           total_amount and dept_id, checking approve_purchase_orders only when no status was
 *           sent: a fulfil-only account (Storekeeper) sent {status:'Shipped', total_amount, dept_id}
 *           and the edits rode along. Receipt consumes the department budget from exactly those two
 *           columns (_logi/purchase_orders.php:187-194), and no UI path edits either after the
 *           request is raised, so they are refused here at any status and for any permission.
 *   DELETE  405. The UI never deletes an order; it cancels one, and the order and its audit trail
 *           stay. This branch deleted po_status_logs (the trail) with the order, left po_documents
 *           behind on any schema without the cascade, and wrote no audit row.
 *
 * Currencies (OP-47, migration 0067): GET returns the new columns with every order - transaction_currency,
 * plant_currency, total_plant, fx_rate_to_plant, fx_rate_date, fx_state, fx_fixed_at, fx_note - and every line's
 * currency, fx_rate_to_txn and line_total_txn. total_amount is the total in transaction_currency (null while a
 * needed rate is missing; a legacy_mixed order keeps its old plain sum and has no transaction_currency). Approval
 * (status Issued) fixes the amounts with today's rates, 409 while a rate is missing. PUT/PATCH
 * {transaction_currency} alone re-prices an order that awaits approval (approvers only).
 */

/**
 * The page gate of _logi/purchase_orders.php:9-11 and :101: approvers (cost sign-off) and fulfillers
 * (logistics) work the order ledger; anyone else is refused before any input is looked at.
 */
function api_v1_po_require_gate(): void
{
    if (!can('approve_purchase_orders') && !can('fulfill_purchase_orders')) {
        api_error('Forbidden: insufficient permissions', 403);
    }
}

/**
 * Move a purchase order / request to $new_status exactly as the web UI does
 * (_logi/purchase_orders.php:98-121), for PUT /purchase-orders and PUT /purchase-requests.
 * Exits through api_error() on any refusal; returns the status it moved FROM.
 *
 * 2026-10-12: one function for both routes, so the two REST doors onto the same row cannot drift
 * apart again (PUT /purchase-requests had its own hand-rolled check that let 'Cancelled' through
 * from Shipped, In Transit, Received and Closed).
 */
function api_v1_po_set_status(PDO $pdo, int $po_id, $new_status, $note, string $noun = 'Purchase order'): string
{
    api_v1_po_require_gate();   // again here, so no caller of this function can skip it
    require_once __DIR__ . '/../../../inc/procurement.php';   // wcc_po_transition_allowed(), the shared map
    // Same guard as the page (wcc_demo_guard_post 'action_po_id' => 'Purchase order changes').
    require_once __DIR__ . '/../../../inc/demo_mode.php';
    if (wcc_demo_mode()) {
        api_error('Purchase order changes are disabled in the public demo.', 403);
    }

    if (!is_string($new_status) || trim($new_status) === '') {
        api_error('status must be a non-empty string', 422);
    }
    if ($note !== null && !is_string($note)) {
        api_error('note must be a string', 422);
    }
    // The UI's step_note: trimmed, and an empty one is stored as NULL (_logi/purchase_orders.php:105, :120).
    $note = ($note === null || trim($note) === '') ? null : trim($note);

    // The shared map lets a fulfiller set these two as a plain status, but the web UI only ever reaches
    // them through Process Receipt (_logi/purchase_orders.php:125-199), which is what books the stock,
    // the inventory_ledger rows, the audit rows and - on Fully Received - the department budget. As a
    // bare status they produce a "received" order with none of that. v1 has no receipt route.
    if (in_array($new_status, ['Partially Received', 'Fully Received'], true)) {
        api_error("'$new_status' is set by receiving goods, not by a status change: use Process Receipt on the "
            . 'Purchase Orders page of the web app, which books the stock, the ledger and the department budget', 422);
    }

    $st = $pdo->prepare('SELECT status FROM purchase_orders WHERE po_id = ?');
    $st->execute([$po_id]);
    $current = $st->fetchColumn();
    if ($current === false) {
        api_error($noun . ' not found', 404);
    }
    $current = (string)$current;

    // DR-07 A13 (David 2026-10-22): a partly received order closes short with a reason - the page's rule,
    // wcc_po_close_short(): the note is the reason (422 without one), the missing quantities are recorded as not
    // received (not_received_qty, line status 'Not Received') and the department budget is charged for what was
    // received. Fulfilment only, as on the page. It was refused here until decided.
    if ($current === 'Partially Received' && $new_status === 'Closed') {
        if (!can('fulfill_purchase_orders')) {
            api_error("Forbidden: moving a purchase order from '$current' to '$new_status' needs a permission you do not hold", 403);
        }
        $short = wcc_po_close_short($pdo, $po_id, (int)($_SESSION['user_id'] ?? 0), (string)($note ?? ''));
        if (!$short['ok']) {
            api_error(wcc_po_close_short_error_text($short['error']), $short['error'] === 'not_partial' ? 409 : 422);
        }
        return $current;
    }

    if (!wcc_po_transition_allowed($current, $new_status, 'can')) {
        // Ask the same map whether ANY permission could make this hop, so the caller learns whether to
        // find someone else (403) or that the order is simply past that point (409).
        if (wcc_po_transition_allowed($current, $new_status, static fn(string $perm): bool => true)) {
            api_error("Forbidden: moving a purchase order from '$current' to '$new_status' needs a permission you do not hold", 403);
        }
        api_error("A purchase order in '$current' cannot move to '$new_status'", 409);
    }

    $pdo->beginTransaction();
    try {
        // OP-47: approval makes the amounts binding - converted with today's rates and fixed in this same
        // transaction, as the web UI does. A missing rate refuses the approval (409) and changes nothing.
        if ($new_status === 'Issued') {
            require_once __DIR__ . '/../../../inc/currency.php';
            $fix = wcc_po_fix_amounts($pdo, $po_id);
            if (!$fix['ok']) {
                $pdo->rollBack();
                api_error((string)$fix['error'], 409);
            }
        }
        // Compare-and-set on the status just read, so a concurrent change between the read and this
        // write cannot apply a transition that was only legal from the old state.
        $upd = $pdo->prepare('UPDATE purchase_orders SET status = ? WHERE po_id = ? AND status = ?');
        $upd->execute([$new_status, $po_id, $current]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            api_error($noun . ' changed while this request was being processed - read it again and retry', 409);
        }
        $pdo->prepare(
            "INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by)
             VALUES (?, 'Status Update', ?, ?, ?, ?)"
        )->execute([
            $po_id, $current, $new_status, $note, $_SESSION['user_id'] ?? null,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $current;
}

/**
 * OP-47: set the transaction currency of an order / request that is not binding yet (Draft or Pending Approval),
 * re-pricing it with today's rates - the web UI's "Change" on the order's currency card, for both REST doors.
 * Approvers only. 422 for a code that is not an active currency, 404 for no order, 409 once the order is approved
 * (its amounts are fixed). Exits through api_error() on any refusal.
 */
function api_v1_po_set_currency(PDO $pdo, int $po_id, $code, string $noun = 'Purchase order'): void
{
    require_once __DIR__ . '/../../../inc/currency.php';
    if (!can('approve_purchase_orders')) {
        api_error('Forbidden: changing the transaction currency needs approve_purchase_orders', 403);
    }
    require_once __DIR__ . '/../../../inc/demo_mode.php';
    if (wcc_demo_mode()) {
        api_error('Purchase order changes are disabled in the public demo.', 403);
    }
    if (!is_string($code) || !in_array(strtoupper(trim($code)), wcc_fx_txn_choices($pdo), true)) {
        api_error('transaction_currency must be an active currency here: ' . implode(', ', wcc_fx_txn_choices($pdo)), 422);
    }
    $st = $pdo->prepare('SELECT status, fx_state FROM purchase_orders WHERE po_id = ?');
    $st->execute([$po_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        api_error($noun . ' not found', 404);
    }
    if (!in_array((string)$row['status'], ['Draft', 'Pending Approval'], true) || (string)$row['fx_state'] === 'fixed') {
        api_error("The transaction currency is fixed once the order is approved ('" . $row['status'] . "')", 409);
    }
    $pdo->beginTransaction();
    try {
        $errs = wcc_po_change_currency($pdo, $po_id, strtoupper(trim($code)));
        if ($errs) {
            $pdo->rollBack();
            api_error(implode(' ', $errs), 409);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function handle_purchase_orders($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            if (!can('view_purchase_requests') && !can('approve_purchase_orders') && !can('fulfill_purchase_orders')) {
                require_api_perm('view_purchase_requests');
            }
            if ($id) {
                $stmt = $pdo->prepare(
                    "SELECT po.*, v.vendor_name FROM purchase_orders po
                     LEFT JOIN vendors_suppliers v ON po.vendor_id = v.vendor_id
                     WHERE po.po_id = ?"
                );
                $stmt->execute([$id]);
                $po = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$po) {
                    api_error('Purchase order not found', 404);
                }

                $itemsStmt = $pdo->prepare("SELECT * FROM po_items WHERE po_id = ?");
                $itemsStmt->execute([$id]);
                $po['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

                api_response(true, $po);
            }

            $status = $_GET['status'] ?? null;
            $vendor_id = $_GET['vendor_id'] ?? null;

            $sql = "SELECT po.*, v.vendor_name FROM purchase_orders po
                    LEFT JOIN vendors_suppliers v ON po.vendor_id = v.vendor_id WHERE 1=1";
            $params = [];

            if ($status) {
                $sql .= " AND po.status = ?";
                $params[] = $status;
            }
            if ($vendor_id) {
                $sql .= " AND po.vendor_id = ?";
                $params[] = $vendor_id;
            }

            $sql .= " ORDER BY po.po_id DESC LIMIT 50";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
            api_response(true, $items);
            break;

        case 'POST':
            // 2026-10-12: the web UI creates an order only as a purchase request (line items priced from
            // the parts master, routed for approval, logged, belled). That route already exists here.
            header('Allow: GET, PUT, PATCH');
            api_error('Purchase orders are not created directly. Raise a purchase request with POST /purchase-requests '
                . '(vendor_id + items[] of part_id/qty): it is priced from the parts master, routed for approval and '
                . 'becomes the order, as in the web app.', 405);
            break;

        case 'PUT':
        case 'PATCH':
            api_v1_po_require_gate();
            if (!$id || !ctype_digit((string)$id)) {
                api_error('PO ID required');
            }
            if (!is_array($input)) {
                api_error('A JSON object body is required', 400);
            }
            // 2026-10-12: refused field by field and BEFORE anything is written, so a request that mixes a
            // legal status change with a refused edit changes nothing at all.
            $refused = [
                'total_amount' => 'total_amount cannot be set: an order\'s total is the sum of its line items, '
                    . 'priced when the request is raised, and receipt consumes the department budget from it. '
                    . 'Cancel the order and raise a new request (POST /purchase-requests) instead.',
                'dept_id'      => 'dept_id cannot be changed after the request is raised: the web app sets the department '
                    . 'only on the purchase request form, and receipt consumes that department\'s budget. Cancel the '
                    . 'order and raise a new request (POST /purchase-requests) for the other department.',
                'notes'        => 'Purchase orders have no notes field. Send \'note\' together with \'status\' to record '
                    . 'a step comment in the order\'s audit trail, as the web app\'s step note does.',
                'total_plant'  => 'total_plant cannot be set: it is the order total converted into the plant currency with the '
                    . 'rate in force when the order is approved (OP-47). Change transaction_currency before approval instead.',
            ];
            foreach (array_keys($input) as $field) {
                if (isset($refused[$field])) {
                    api_error($refused[$field], 422);
                }
                if ($field !== 'status' && $field !== 'note' && $field !== 'transaction_currency') {
                    api_error("'$field' cannot be changed through the API. Editable: status (with an optional note), "
                        . 'or transaction_currency alone while the order awaits approval.', 422);
                }
            }
            // OP-47: the transaction currency of an order that is not approved yet - on its own, never with a status.
            if (array_key_exists('transaction_currency', $input)) {
                if (array_key_exists('status', $input) || array_key_exists('note', $input)) {
                    api_error('Send transaction_currency on its own: a currency change and a status change are two steps '
                        . '(change the currency, then approve with the new amounts).', 422);
                }
                api_v1_po_set_currency($pdo, (int)$id, $input['transaction_currency']);
                api_response(true, null, 'Purchase order currency changed');
            }
            if (!array_key_exists('status', $input)) {
                api_error("Nothing to change: send 'status' (and optionally 'note')", 422);
            }

            api_v1_po_set_status($pdo, (int)$id, $input['status'], $input['note'] ?? null);
            api_response(true, null, 'Purchase order updated');
            break;

        case 'DELETE':
            // 2026-10-12: the web UI cancels, it never deletes - the order, its lines and its audit trail
            // (po_status_logs, the IATF-labelled lifecycle log) are kept.
            header('Allow: GET, PUT, PATCH');
            api_error('Purchase orders are not deleted. Cancel instead: PUT /purchase-orders/{id} {"status":"Cancelled"} '
                . '(allowed from Draft, Pending Approval or Issued). The order and its audit trail are kept.', 405);
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
