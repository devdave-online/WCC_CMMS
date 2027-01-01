<?php
/**
 * WCC CMMS — Event-driven auto-reorder.
 *
 * Called right after a part's stock is decremented. If the part is flagged
 * auto_reorder, is active, and has dropped to/below its minimum threshold —
 * and no open order already covers it — a reorder PR is created through the
 * normal procurement workflow (wcc_procurement_route) and the right people
 * are notified. Never throws into the caller (try/catch, logs only).
 *
 * Returns the new PO number if an order was placed, else null.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/procurement.php';
require_once __DIR__ . '/currency.php';      /* OP-47: transaction / plant currency */
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/notify_events.php';   /* OP-66: stock and order bells through the event registry */

function wcc_check_and_reorder(PDO $pdo, int $part_id, ?int $actor_uid = null): ?string
{
    try {
        $st = $pdo->prepare("SELECT part_id, part_name, internal_code, stock_level, minimum_threshold,
                                    maximum_stock, moq, primary_vendor_id, cost_per_unit, currency,
                                    auto_reorder, lifecycle_status
                               FROM inventory_parts WHERE part_id = ?");
        $st->execute([$part_id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return null;

        // Guards: flag on, active, and at/below threshold.
        if ((int)$p['auto_reorder'] !== 1) return null;
        if (($p['lifecycle_status'] ?? 'Active') !== 'Active') return null;
        if ((int)$p['stock_level'] > (int)$p['minimum_threshold']) return null;

        // Dedupe: an open order already covers this part (incl. in-transit).
        $dup = $pdo->prepare("SELECT COUNT(*) FROM po_items i JOIN purchase_orders p ON i.po_id = p.po_id
                               WHERE i.part_id = ? AND p.status IN
                               ('Draft','Pending Approval','Issued','Shipped','In Transit','Partially Received')");
        $dup->execute([$part_id]);
        if ((int)$dup->fetchColumn() > 0) return null;

        $part_label = $p['part_name'] . ' (' . ($p['internal_code'] ?: ('#' . $part_id)) . ')';

        // No vendor → can't auto-order; tell inventory so a human can act.
        if (empty($p['primary_vendor_id'])) {
            wcc_notify_event_send($pdo, 'stock.low', [], 0, 'notify.stock.no_vendor',
                ['part' => $part_label, 'stock' => (int)$p['stock_level'], 'min' => (int)$p['minimum_threshold']], '/_logi/inventory.php', 'warning');
            return null;
        }
        /* A vendor id whose vendor was deleted (primary_vendor_id has no foreign key, and the vendors page and REST
           delete outright): the order's INSERT failed its key, the catch below only logged it, and nobody was told -
           auto-reorder for every part of that vendor stopped in silence (found 2026-10-21). Same as no vendor now. */
        $ven = $pdo->prepare('SELECT 1 FROM vendors_suppliers WHERE vendor_id = ?');
        $ven->execute([(int)$p['primary_vendor_id']]);
        if (!$ven->fetchColumn()) {
            error_log('[WCC REORDER] part ' . $part_id . ': its primary vendor #' . (int)$p['primary_vendor_id'] . ' no longer exists');
            wcc_notify_event_send($pdo, 'stock.low', [], 0, 'notify.stock.vendor_gone',
                ['part' => $part_label, 'stock' => (int)$p['stock_level'], 'min' => (int)$p['minimum_threshold']], '/_logi/inventory.php', 'warning');
            return null;
        }

        // Reorder-to-max, MOQ floor.
        $qty = ((int)$p['maximum_stock'] > (int)$p['stock_level'])
             ? (int)$p['maximum_stock'] - (int)$p['stock_level']
             : max(1, (int)$p['moq']);
        $unit_price = (float)$p['cost_per_unit'];

        /* OP-47: an automatic reorder is raised in the part's own currency when that is an active currency
           here (one line, nothing to convert), otherwise in the plant currency - priced with today's rates and
           routed on that quote like any request; a missing rate sends it to a person. */
        $lineCur = wcc_fx_norm($p['currency'] ?? null);
        $txn = in_array($lineCur, wcc_fx_txn_choices($pdo), true) ? $lineCur : wcc_plant_currency($pdo);
        $lines = [['part_id' => $part_id, 'qty' => $qty, 'unit_price' => $unit_price, 'currency' => $lineCur]];
        $quote = wcc_fx_quote($pdo, $lines, $txn);
        $amount = wcc_fx_money($quote['total_txn'], $txn);

        // Department for budget tracking: explicit app_setting override if set,
        // otherwise fall back to the single/first department (the Budget) so the
        // spend consumes a budget on receipt. NULL only if no departments exist.
        $dept_id = null;
        try {
            $d = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'default_reorder_dept_id'")->fetchColumn();
            if ($d !== false && $d !== '' && (int)$d > 0) {
                $dept_id = (int)$d;
            } else {
                $first = $pdo->query("SELECT dept_id FROM departments ORDER BY dept_id ASC LIMIT 1")->fetchColumn();
                if ($first !== false) $dept_id = (int)$first;
            }
        } catch (Throwable $e) {}

        /* created_by is NOT NULL: a call without an actor (the engine called directly, a sweep with nobody
           named) used to fail the INSERT, log a line and raise nothing - a part could run dry with every
           check reporting "nothing to order". Resolve the actor the way the sweep does, or say so. */
        $actor_uid = $actor_uid ?: wcc_reorder_acting_user($pdo);
        if ($actor_uid === null) {
            wcc_notify_event_send($pdo, 'stock.low', [], 0, 'notify.stock.no_account',
                ['part' => $part_label, 'stock' => (int)$p['stock_level'], 'min' => (int)$p['minimum_threshold']], '/_logi/inventory.php', 'warning');
            return null;
        }

        $route = wcc_procurement_route($pdo, (float)$quote['total_plant'], $quote);

        /* The number comes from the order's own id. It was "PR-AUTO-<date>-" . rand(1000, 9999) on a UNIQUE
           column: a clash (seen 2026-10-12 in the functional run) failed the INSERT, the catch below logged
           it, and the reorder simply did not happen. A placeholder that cannot clash goes in first
           (wcc_po_store_new() does exactly that, with the currency columns). */
        $pdo->beginTransaction();
        $new = wcc_po_store_new($pdo, ['vendor_id' => (int)$p['primary_vendor_id'], 'dept_id' => $dept_id, 'created_by' => $actor_uid],
            $lines, $quote, $route, 'PR-AUTO');
        $po_id = $new['po_id'];
        $po_number = $new['po_number'];

        $log = $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by) VALUES (?, ?, ?, ?, ?, ?)");
        $log->execute([$po_id, 'Auto-Reorder Generated', 'Draft', ($route['auto_approved'] ? 'Pending Approval' : $route['status']),
                       'Stock ' . (int)$p['stock_level'] . ' ≤ minimum ' . (int)$p['minimum_threshold'] . ' — auto-reorder ' . $qty . ' × ' . $part_label
                       . ($route['hold_reason'] ? ' ' . $route['hold_reason'] : ''), $actor_uid]);
        if ($route['auto_approved']) {
            $log->execute([$po_id, 'Auto-Approved', 'Pending Approval', 'Issued', $route['reason'], $actor_uid]);
        }
        $pdo->commit();

        // Notify inventory + the correct next-step role.
        wcc_notify_event_send($pdo, 'stock.low', [], 0, 'notify.reorder.placed',
            ['po' => $po_number, 'qty' => $qty, 'part' => $part_label, 'stock' => (int)$p['stock_level'], 'min' => (int)$p['minimum_threshold']],
            '/_logi/purchase_orders.php', 'warning');
        if ($route['auto_approved']) {
            wcc_notify_event_send($pdo, 'po.awaiting', [], 0, 'notify.reorder.awaiting', ['po' => $po_number], '/_logi/purchase_orders.php', 'info');
        } else {
            wcc_notify_event_send($pdo, 'pr.pending', [], 0, $quote['ok'] ? 'notify.reorder.pending' : 'notify.reorder.pending_norate',
                ['po' => $po_number, 'amount' => $amount], '/_logi/purchase_orders.php', 'warning');
        }

        return $po_number;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[WCC REORDER] part ' . $part_id . ': ' . $e->getMessage());
        return null;
    }
}

/**
 * The acting user for an unattended reorder sweep: the first active user who actually HOLDS
 * create_purchase_requests. Never "the highest role_level" - custom roles sit above Admin,
 * and role_level is an identifier, not a rank.
 */
function wcc_reorder_acting_user(PDO $pdo): ?int
{
    require_once __DIR__ . '/../rbac.php';
    foreach ($pdo->query("SELECT user_id, role_level, permissions_json FROM users WHERE status = 'active' ORDER BY user_id ASC") as $cand) {
        $perms = wcc_get_permissions((int)$cand['role_level'], $cand['permissions_json'] ?? null);
        if (!empty($perms['create_purchase_requests'])) {
            return (int)$cand['user_id'];
        }
    }
    return null;
}

/**
 * Sweep every active auto-reorder part at or below its minimum and raise what is missing.
 *
 * Moved here from cron_requisition.php when the scheduled jobs were deleted (G7, 2026-09-15):
 * the Inventory page's manual "run reorder check" button used the cron file as its endpoint,
 * so the logic had to survive the wrapper. wcc_check_and_reorder() re-applies every guard and
 * the dedupe, so running this repeatedly is safe.
 *
 * @return array{created:string[],checked:int,actor:?int}
 */
function wcc_reorder_sweep(PDO $pdo, ?int $actor = null): array
{
    $actor = $actor ?? wcc_reorder_acting_user($pdo);
    if ($actor === null) {
        throw new RuntimeException('No active user holds create_purchase_requests, so no requisition can be raised.');
    }
    $parts = $pdo->query("SELECT part_id FROM inventory_parts
                           WHERE stock_level <= minimum_threshold AND auto_reorder = 1 AND lifecycle_status = 'Active'")
                 ->fetchAll(PDO::FETCH_COLUMN);
    $created = [];
    foreach ($parts as $pid) {
        $po = wcc_check_and_reorder($pdo, (int)$pid, $actor);
        if ($po) { $created[] = (string)$po; }
    }
    return ['created' => $created, 'checked' => count($parts), 'actor' => $actor];
}
