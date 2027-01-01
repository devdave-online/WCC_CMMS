<?php
/**
 * WCC CMMS — Procurement routing helper.
 *
 * Single source of truth for how a purchase request is routed on submit,
 * honouring the app_settings toggle + auto-approve limit. Used by both the
 * manual PR flow (_logi/purchase_requests.php) and the auto-reorder engine
 * (inc/reorder.php) so they behave identically.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';   /* the refusal texts of wcc_po_close_short() */

/**
 * Decide the routing for a PR of a given total.
 * Returns ['status', 'approval_level', 'auto_approved' (bool), 'reason' (string|null)].
 *   - workflow off OR total within a positive limit → Issued / Auto-Approved
 *   - otherwise → Pending Approval / Requires Admin
 */
/**
 * Legal PO/PR status hops. Returns true if $from → $to is allowed for this actor.
 */
/**
 * Purchase-order numbers, from the order's own id: insert with wcc_po_placeholder_number(), then
 * wcc_po_finalise_number() sets "<prefix>-<date>-<5-digit id>". The numbers used to be
 * "<prefix>-<date>-" . rand(1000, 9999) on a UNIQUE column in three places (the requisition page, REST
 * v1 and the automatic reorder): a clash failed the INSERT - on 2026-10-12 it silently cost an automatic
 * reorder in the functional run.
 */
function wcc_po_placeholder_number(): string
{
    return 'PENDING-' . bin2hex(random_bytes(12));
}

function wcc_po_finalise_number(PDO $pdo, int $poId, string $prefix): string
{
    $number = $prefix . '-' . date('Ymd') . '-' . str_pad((string)$poId, 5, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE purchase_orders SET po_number = ? WHERE po_id = ?')->execute([$number, $poId]);
    return $number;
}

function wcc_po_transition_allowed(?string $from, string $to, callable $canFn): bool
{
    $from = (string)$from;
    $approve = $canFn('approve_purchase_orders');
    $fulfill = $canFn('fulfill_purchase_orders');
    $map = [
        'Draft' => [
            'Pending Approval' => $approve || $canFn('create_purchase_requests'),
            'Issued' => $approve,
            'Cancelled' => $approve || $fulfill,
        ],
        'Pending Approval' => [
            'Issued' => $approve,
            'Cancelled' => $approve || $fulfill,
        ],
        'Issued' => [
            'Shipped' => $fulfill,
            'Cancelled' => $approve || $fulfill,
        ],
        'Shipped' => [
            'In Transit' => $fulfill,
        ],
        'In Transit' => [
            'Partially Received' => $fulfill,
            'Fully Received' => $fulfill,
        ],
        'Partially Received' => [
            'Fully Received' => $fulfill,
            'Closed' => $fulfill,
        ],
        'Fully Received' => [
            'Closed' => $fulfill,
        ],
    ];
    return !empty($map[$from][$to]);
}

function wcc_po_can_receive(?string $status): bool
{
    return in_array((string)$status, ['In Transit', 'Partially Received'], true);
}
/**
 * Close a partly received order short (DR-07 A13, David 2026-10-22). The page and REST both come here; the caller checks
 * fulfill_purchase_orders. Refused: no reason, a reason over 500 characters, an order that is not Partially Received.
 * Every line still owed records what never came (not_received_qty, status 'Not Received', a log row each); the
 * department budget is charged for what WAS received - the received share of the order's plant amount fixed at approval
 * (an order stored before 0067 without one: its received lines at their price, said so in the log). The reason goes to
 * the order's log and the audit. One transaction, the order row locked.
 * @return array{ok:bool, error:string, charged:float, short_lines:int}
 */
function wcc_po_close_short(PDO $pdo, int $po_id, int $actor, string $reason): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'error' => $e, 'charged' => 0.0, 'short_lines' => 0];
    $reason = trim($reason);
    if ($reason === '') { return $fail('reason_needed'); }
    if (mb_strlen($reason) > 500) { return $fail('reason_too_long'); }
    require_once __DIR__ . '/currency.php';
    require_once __DIR__ . '/audit.php';
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $st = $pdo->prepare('SELECT po_id, po_number, status, dept_id, total_plant, plant_currency FROM purchase_orders WHERE po_id = ? FOR UPDATE');
        $st->execute([$po_id]);
        $po = $st->fetch(PDO::FETCH_ASSOC);
        if (!$po || $po['status'] !== 'Partially Received') {
            if ($own) { $pdo->rollBack(); }
            return $fail($po ? 'not_partial' : 'not_found');
        }
        $it = $pdo->prepare('SELECT pi.po_item_id, pi.part_id, COALESCE(pi.part_name, ip.part_name) AS part_name, pi.ordered_qty, pi.received_qty,
                                    pi.unit_price, pi.line_total_txn, pi.status
                               FROM po_items pi LEFT JOIN inventory_parts ip ON ip.part_id = pi.part_id
                              WHERE pi.po_id = ? ORDER BY pi.po_item_id FOR UPDATE');
        $it->execute([$po_id]);
        $items = $it->fetchAll(PDO::FETCH_ASSOC);

        $orderedValue = 0.0;    /* in the order's transaction currency, as fixed at approval */
        $receivedValue = 0.0;
        $receivedAtPrice = 0.0; /* the old way: received quantity x unit price, unconverted */
        $short = [];
        $mark = $pdo->prepare("UPDATE po_items SET not_received_qty = ?, status = 'Not Received' WHERE po_item_id = ?");
        $log = $pdo->prepare('INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, changed_by) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $i) {
            $ord = (int)$i['ordered_qty'];
            $rcv = (int)$i['received_qty'];
            $line = $i['line_total_txn'] !== null ? (float)$i['line_total_txn'] : (float)$i['unit_price'] * $ord;
            $orderedValue += $line;
            $receivedValue += $ord > 0 ? $line * $rcv / $ord : 0.0;
            $receivedAtPrice += (float)$i['unit_price'] * $rcv;
            $owed = $ord - $rcv;
            if ($owed <= 0) { continue; }
            $mark->execute([$owed, (int)$i['po_item_id']]);
            $label = (string)($i['part_name'] ?? ('Part #' . $i['part_id']));
            $log->execute([$po_id, "Not received $owed × $label ($rcv/$ord)", (string)$i['status'], 'Not Received', $actor]);
            $short[] = ['po_item_id' => (int)$i['po_item_id'], 'part_id' => (int)$i['part_id'], 'ordered' => $ord, 'received' => $rcv, 'not_received' => $owed];
        }

        $charge = 0.0;
        if ($po['total_plant'] !== null) {
            $charge = $orderedValue > 0 ? round((float)$po['total_plant'] * $receivedValue / $orderedValue, 2) : 0.0;
            $chargeNote = 'PO closed short: ' . $po['po_number'] . ' - received part (' . wcc_fx_money($charge, (string)$po['plant_currency']) . ')';
        } else {
            $charge = round($receivedAtPrice, 2);
            $chargeNote = 'PO closed short: ' . $po['po_number'] . ' - received part (legacy order, not converted to the plant currency)';
        }
        if ($po['dept_id'] && $charge > 0) {
            $pdo->prepare('UPDATE departments SET budget_consumed = budget_consumed + ? WHERE dept_id = ?')->execute([$charge, $po['dept_id']]);
            $pdo->prepare("INSERT INTO department_budget_logs (dept_id, action_type, amount, notes, changed_by) VALUES (?, 'Consume', ?, ?, ?)")
                ->execute([$po['dept_id'], $charge, $chargeNote, $actor]);
        }

        $pdo->prepare("UPDATE purchase_orders SET status = 'Closed' WHERE po_id = ? AND status = 'Partially Received'")->execute([$po_id]);
        $pdo->prepare("INSERT INTO po_status_logs (po_id, action_type, status_from, status_to, note, changed_by) VALUES (?, 'Closed Short', 'Partially Received', 'Closed', ?, ?)")
            ->execute([$po_id, $reason, $actor]);
        wcc_audit_log('po.close_short', 'purchase_orders', (string)$po_id, ['status' => 'Partially Received'],
            ['status' => 'Closed', 'not_received' => $short, 'budget_charged' => $charge], $reason);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'charged' => $charge, 'short_lines' => count($short)];
}

/** The words for a refusal of wcc_po_close_short() - each key written out, so the translation check sees every one. */
function wcc_po_close_short_error_text(string $code): string
{
    return match ($code) {
        'reason_needed'   => __('po.short.err.reason_needed'),
        'reason_too_long' => __('po.short.err.reason_too_long'),
        'not_partial'     => __('po.short.err.not_partial'),
        default           => __('po.short.err.not_found'),
    };
}


/**
 * OP-47 (migration 0067): the request's money arrives as a currency quote (inc/currency.php wcc_fx_quote()) and the
 * auto-approve limit is the owner's choice of two modes:
 *   'plant'    - ONE limit (po_auto_approve_limit) in the plant currency, compared with the total converted into it;
 *   'currency' - a limit PER transaction currency (currencies.approve_limit), compared with the total in that
 *                currency; a currency without a limit always goes to a person.
 * A quote with a missing rate is never auto-approved - not under a limit and not with the workflow switched off -
 * because approval fixes the amounts and they cannot be stated. 'hold_reason' says why a request went to a person
 * when the reason is the currency (English: it is stored in the order's status log, like 'reason').
 *
 * Called without a quote (the original signature), $total is an amount in the plant currency.
 */
function wcc_procurement_route(PDO $pdo, float $total, ?array $quote = null): array
{
    require_once __DIR__ . '/currency.php';
    $wf_on = true;
    try {
        $s = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'procurement_workflow_enabled'")->fetchColumn();
        $wf_on = ($s === false || (string)$s === '1');
    } catch (Throwable $e) { /* settings missing → default: workflow on */ }
    $plant = wcc_plant_currency($pdo);
    $quote = $quote ?? ['ok' => true, 'transaction_currency' => $plant, 'plant_currency' => $plant,
                        'total_txn' => $total, 'total_plant' => $total, 'message' => null];
    $txn = (string)$quote['transaction_currency'];
    $hold = static fn(?string $why): array => [
        'status'         => 'Pending Approval',
        'approval_level' => 'Requires Admin',
        'auto_approved'  => false,
        'reason'         => null,
        'hold_reason'    => $why,
    ];

    if (empty($quote['ok'])) {
        return $hold('Needs a person: ' . (string)($quote['note'] ?? 'an exchange rate is missing') . ' A missing rate is never auto-approved.');
    }
    if (!$wf_on) {
        return ['status' => 'Issued', 'approval_level' => 'Auto-Approved', 'auto_approved' => true,
                'reason' => 'Auto-approved — approval workflow is disabled.', 'hold_reason' => null];
    }
    if (wcc_fx_mode($pdo) === 'currency') {
        $st = $pdo->prepare('SELECT approve_limit FROM currencies WHERE currency_code = ?');
        $st->execute([$txn]);
        $lim = $st->fetchColumn();
        $lim = ($lim === false || $lim === null) ? 0.0 : (float)$lim;
        $amount = (float)$quote['total_txn'];
        if ($lim <= 0) {
            return $hold('Needs a person: no auto-approve limit is set for ' . $txn . ' (per-currency limits).');
        }
        if ($amount <= $lim) {
            return ['status' => 'Issued', 'approval_level' => 'Auto-Approved', 'auto_approved' => true,
                    'reason' => 'Auto-approved — total ' . wcc_fx_money($amount, $txn) . ' is within the '
                        . wcc_fx_money($lim, $txn) . ' limit for ' . $txn . '.', 'hold_reason' => null];
        }
        return $hold(null);
    }
    $lim = wcc_fx_plant_limit($pdo);
    $amount = (float)$quote['total_plant'];
    if ($lim > 0 && $amount <= $lim) {
        return ['status' => 'Issued', 'approval_level' => 'Auto-Approved', 'auto_approved' => true,
                'reason' => 'Auto-approved — total ' . wcc_fx_money($amount, $plant)
                    . ($txn !== $plant ? ' (' . wcc_fx_money((float)$quote['total_txn'], $txn) . ')' : '')
                    . ' is within the ' . wcc_fx_money($lim, $plant) . ' limit.', 'hold_reason' => null];
    }
    return $hold(null);
}

/**
 * Price requested parts from the parts master, as every way of raising a request does: at their cost and in their own
 * currency. Unknown parts and quantities below 1 are left out; every known part comes back with its lifecycle_status,
 * and the callers refuse one that is not Active (the API answers 422).
 * @param list<array{part_id: int, qty: int}> $wanted
 * @return list<array{part_id: int, qty: int, unit_price: float, currency: string, part_name: string, lifecycle_status: string}>
 */
function wcc_po_price_lines(PDO $pdo, array $wanted): array
{
    require_once __DIR__ . '/currency.php';
    $st = $pdo->prepare('SELECT part_id, part_name, cost_per_unit, currency, lifecycle_status FROM inventory_parts WHERE part_id = ?');
    $out = [];
    foreach ($wanted as $w) {
        $qty = (int)$w['qty'];
        if ($qty <= 0) { continue; }
        $st->execute([(int)$w['part_id']]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { continue; }
        $out[] = ['part_id' => (int)$p['part_id'], 'qty' => $qty, 'unit_price' => (float)$p['cost_per_unit'],
                  'currency' => wcc_fx_norm($p['currency'] ?? null), 'part_name' => (string)$p['part_name'],
                  'lifecycle_status' => (string)($p['lifecycle_status'] ?? 'Active')];
    }
    return $out;
}
