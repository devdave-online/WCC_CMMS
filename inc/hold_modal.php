<?php
/**
 * The hold dialog (OP-64, David 2026-10-22) - one markup for Active Tickets' quick hold and the take-over form's
 * "Save and put on hold". The page sets $wcc_hold_confirm (the call its Confirm button makes) before including it.
 * The reasons and the explanation's limit come from inc/ticket_hold.php, so the dialog never offers what the server
 * refuses. Needs inc/i18n.php and inc/csp.php (WCC_CN), which every page that includes it already loads.
 */
require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/ticket_hold.php';
$wcc_hold_confirm = isset($wcc_hold_confirm) && is_string($wcc_hold_confirm) ? $wcc_hold_confirm : 'submitHold()';
?>
<div id="holdModal" class="wcc-modal" role="dialog" aria-modal="true" aria-labelledby="holdModalTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="holdModalTitle"><?= __e('ticket.hold_modal_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('holdModal')" aria-label="<?= __e('btn.close') ?>">&times;</button>
        </div>
        <input type="hidden" id="hold_ticket_id">
        <div class="field">
            <label for="hold_reason"><?= __e('ticket.hold_reason') ?>:</label>
            <select id="hold_reason">
                <?php foreach (WCC_HOLD_REASONS as $wccHoldStored => $wccHoldKey): ?>
                    <option value="<?= htmlspecialchars($wccHoldStored, ENT_QUOTES, 'UTF-8') ?>"><?= __e($wccHoldKey) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="hold_explanation"><?= __e('ticket.hold_explanation') ?></label>
            <textarea id="hold_explanation" rows="3" required maxlength="<?= (int)WCC_HOLD_EXPLANATION_MAX ?>" aria-describedby="holdCharsLeft" placeholder="<?= __e('ticket.hold_details') ?>"></textarea>
            <p class="tf-hint" id="holdCharsLeft" aria-live="polite" data-max="<?= (int)WCC_HOLD_EXPLANATION_MAX ?>"><?= __e('ticket.hold_chars_left', ['n' => WCC_HOLD_EXPLANATION_MAX]) ?></p>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('holdModal')"><?= __e('btn.cancel') ?></button>
            <button type="button" class="btn btn-primary" id="holdConfirmBtn" data-cn="<?= WCC_CN ?>" data-on-click="<?= htmlspecialchars($wcc_hold_confirm, ENT_QUOTES, 'UTF-8') ?>"><?= __e('ticket.hold_confirm') ?></button>
        </div>
    </div>
</div>
<script nonce="<?= WCC_CN ?>">
    /* the characters left, as the person types (the server refuses more than data-max) */
    (function () {
        var box = document.getElementById('hold_explanation');
        var left = document.getElementById('holdCharsLeft');
        if (!box || !left) { return; }
        var max = parseInt(left.getAttribute('data-max'), 10) || 0;
        box.addEventListener('input', function () {
            var n = Math.max(0, max - box.value.length);
            left.textContent = (typeof t === 'function') ? t('ticket.hold_chars_left', { n: n }) : String(n);
        });
    })();
    /* what the dialog holds: the reason and the trimmed explanation, or null with the reason why */
    function wccHoldValues() {
        var reason = String(document.getElementById('hold_reason').value || '');
        var explanation = String(document.getElementById('hold_explanation').value || '').trim();
        if (explanation === '') {
            return { ok: false, message: (typeof t === 'function') ? t('ticket.hold_explain') : 'Please provide an explanation.' };
        }
        return { ok: true, reason: reason, explanation: explanation };
    }
</script>
