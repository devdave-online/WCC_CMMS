<?php 
require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/partial_only.php'; ?>
<?php
/**
 * Tracking Stepper Component
 * Usage: include this file, then call
 *   render_tracking_stepper($status, $can_approve, $po_id, $username, $can_fulfill)
 *
 * $status      = current PO status string
 * $can_approve = user holds approve_purchase_orders (cost sign-off: step 0 → Issued)
 * $po_id       = the PO ID (needed for forms)
 * $username    = who owns the PO (shown in the header)
 * $can_fulfill = user holds fulfill_purchase_orders (logistics: ship / transit / close)
 *
 * The cost-approval button and the fulfilment buttons are gated separately so an
 * approver signs off spend and a Storekeeper takes over shipping/receiving/closing.
 */

function get_step_index($status) {
    $map = [
        'Draft' => -1,
        'Pending Approval' => 0,
        'Issued' => 1,
        'Shipped' => 2,
        'In Transit' => 3,
        'Partially Received' => 4,
        'Fully Received' => 4,
        'Closed' => 5,
        'Cancelled' => -2,
    ];
    return $map[$status] ?? -1;
}

function render_tracking_stepper($status, $can_approve = false, $po_id = 0, $username = '', $can_fulfill = false) {
    $steps = [
        ['label' => __('trck.tracking_stepper.step_submitted'),        'icon' => '📋', 'desc' => __('trck.tracking_stepper.step_submitted_desc')],
        ['label' => __('trck.tracking_stepper.step_cost_approved'),    'icon' => '💰', 'desc' => __('trck.tracking_stepper.step_cost_approved_desc')],
        ['label' => __('trck.tracking_stepper.step_shipment_sent'),    'icon' => '🚚', 'desc' => __('trck.tracking_stepper.step_shipment_sent_desc')],
        ['label' => __('trck.tracking_stepper.step_in_transit'),       'icon' => '✈️', 'desc' => __('trck.tracking_stepper.step_in_transit_desc')],
        ['label' => __('trck.tracking_stepper.step_goods_received'),   'icon' => '✅', 'desc' => __('trck.tracking_stepper.step_goods_received_desc')],
        ['label' => __('trck.tracking_stepper.step_items_registered'), 'icon' => '📦', 'desc' => __('trck.tracking_stepper.step_items_registered_desc')],
    ];
    
    $current = get_step_index($status);
    $is_cancelled = ($status === 'Cancelled');
    $is_partial = ($status === 'Partially Received');
    
    // Next action mapping for interactive mode
    $next_actions = [
        0 => ['next_status' => 'Issued',    'btn_label' => '💰 ' . __('trck.tracking_stepper.btn_approve_cost'),     'btn_class' => ''],
        1 => ['next_status' => 'Shipped',   'btn_label' => '🚚 ' . __('trck.tracking_stepper.btn_mark_shipped'),     'btn_class' => ''],
        2 => ['next_status' => 'In Transit','btn_label' => '✈️ ' . __('trck.tracking_stepper.btn_mark_in_transit'), 'btn_class' => ''],
        // Step 3 (In Transit) → receiving is handled separately via the line items form
        4 => ['next_status' => 'Closed',    'btn_label' => '📦 ' . __('trck.tracking_stepper.btn_register_close'),   'btn_class' => 'receive'],
    ];
    
    ?>
    <div class="tracking-stepper <?= $is_cancelled ? 'cancelled' : '' ?>">
        <div class="stepper-header">
            <span class="stepper-title"><?= __e('trck.tracking_stepper.order_tracking') ?></span>
            <span class="stepper-meta"><?= __e('trck.tracking_stepper.by_user', ['user' => $username]) ?></span>
        </div>
        <div class="stepper-track">
            <?php foreach($steps as $idx => $step): 
                $state = 'pending';
                if ($is_cancelled) {
                    $state = 'cancelled';
                } elseif ($idx < $current) {
                    $state = 'complete';
                } elseif ($idx === $current) {
                    $state = ($is_partial && $idx === 4) ? 'partial' : 'active';
                }
            ?>
            <div class="stepper-step <?= htmlspecialchars((string)($state), ENT_QUOTES, 'UTF-8') ?>">
                <div class="step-connector <?= $idx === 0 ? 'first' : '' ?>"></div>
                <div class="step-node">
                    <span class="step-icon"><?= htmlspecialchars((string)($step['icon']), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if($state === 'complete'): ?>
                        <span class="step-check">✓</span>
                    <?php endif; ?>
                </div>
                <div class="step-label"><?= htmlspecialchars((string)($step['label']), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="step-desc"><?= htmlspecialchars((string)($step['desc']), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        
        <?php if($is_cancelled): ?>
            <div class="stepper-cancelled-badge">❌ <?= __e('trck.tracking_stepper.cancelled_badge') ?></div>
        <?php endif; ?>
        
        <?php
            // Which buttons this user may see, by permission.
            $show_approve = ($current === 0 && $can_approve);                       // cost sign-off
            $show_move    = ($current >= 1 && $current <= 2 && $can_fulfill && isset($next_actions[$current])); // ship / transit
            $show_close   = ($current === 4 && $status === 'Fully Received' && $can_fulfill);
            /* DR-07 A13: a partly received order closes short, the note being its reason */
            $show_close_short = ($status === 'Partially Received' && $can_fulfill);
            /* Cancel only where the transition map allows it: it was offered on Shipped, In Transit and Partially
               Received too, where the page refused it without a word */
            require_once __DIR__ . '/../inc/procurement.php';
            $show_cancel  = wcc_po_transition_allowed((string)$status, 'Cancelled', static fn(string $p): bool =>
                ($p === 'approve_purchase_orders' && $can_approve) || ($p === 'fulfill_purchase_orders' && $can_fulfill));
            $any_action   = ($show_approve || $show_move || $show_close || $show_close_short || $show_cancel);
            // Cues shown when this user is waiting on someone else.
            $await_approval = ($status === 'Pending Approval' && !$can_approve);
            $await_fulfill  = (in_array($status, ['Issued', 'Shipped', 'In Transit', 'Partially Received', 'Fully Received']) && !$can_fulfill);
        ?>
        <?php if(!$is_cancelled && $status !== 'Closed' && $any_action): ?>
        <form method="POST" class="stepper-action-form">
            <?php if (function_exists('wcc_csrf_token')): ?>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
            <input type="hidden" name="action_po_id" value="<?= htmlspecialchars((string)($po_id), ENT_QUOTES, 'UTF-8') ?>">
            <input type="text" name="step_note" class="stepper-note" placeholder="<?= __e('trck.tracking_stepper.optional_note_for_this_step') ?>" autocomplete="off">
            <div class="stepper-actions">
                <?php if($show_approve): ?>
                    <button type="submit" name="new_status" value="<?= htmlspecialchars((string)($next_actions[0]['next_status']), ENT_QUOTES, 'UTF-8') ?>" class="action-btn <?= htmlspecialchars((string)($next_actions[0]['btn_class']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($next_actions[0]['btn_label']), ENT_QUOTES, 'UTF-8') ?></button>
                <?php endif; ?>
                <?php if($show_move): ?>
                    <button type="submit" name="new_status" value="<?= htmlspecialchars((string)($next_actions[$current]['next_status']), ENT_QUOTES, 'UTF-8') ?>" class="action-btn <?= htmlspecialchars((string)($next_actions[$current]['btn_class']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)($next_actions[$current]['btn_label']), ENT_QUOTES, 'UTF-8') ?></button>
                <?php endif; ?>
                <?php if($show_close): ?>
                    <button type="submit" name="new_status" value="<?= htmlspecialchars((string)($next_actions[4]['next_status']), ENT_QUOTES, 'UTF-8') ?>" class="action-btn receive"><?= htmlspecialchars((string)($next_actions[4]['btn_label']), ENT_QUOTES, 'UTF-8') ?></button>
                <?php endif; ?>
                <?php if($show_close_short): ?>
                    <button type="submit" name="new_status" value="Closed" class="action-btn reject"><?= __e('po.short.close_btn') ?></button>
                <?php endif; ?>
                <?php if($show_cancel): ?>
                    <button type="submit" name="new_status" value="Cancelled" class="action-btn reject">❌ <?= __e('trck.tracking_stepper.cancel') ?></button>
                <?php endif; ?>
            </div>
            <?php if($show_close_short): ?>
                <div class="stepper-locked"><?= __e('po.short.hint') ?></div>
            <?php endif; ?>
        </form>
        <?php endif; ?>
        <?php if($await_approval): ?>
            <div class="stepper-locked">⏳ <?= __e('trck.tracking_stepper.awaiting_cost_approval_by_an') ?></div>
        <?php elseif($await_fulfill): ?>
            <div class="stepper-locked">🧑‍🏭 <?= __e('trck.tracking_stepper.cost_approved_awaiting_fulfilment_by') ?></div>
        <?php endif; ?>
        <?php if($status === 'Closed'):
            /* DR-07 A13: a short-closed order did not register all its items - say what happened instead */
            $closedShort = false;
            if ((int)$po_id > 0) {
                require_once __DIR__ . '/../inc/db.php';
                $cs = get_wcc_db_connection()->prepare('SELECT COUNT(*) FROM po_items WHERE po_id = ? AND not_received_qty > 0');
                $cs->execute([(int)$po_id]);
                $closedShort = (int)$cs->fetchColumn() > 0;
            } ?>
            <div class="stepper-locked">🔒 <?= $closedShort ? __e('po.short.closed_badge') : __e('trck.tracking_stepper.closed_all_items_registered_in') ?></div>
        <?php endif; ?>
    </div>
    <?php
}
