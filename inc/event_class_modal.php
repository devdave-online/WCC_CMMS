<?php
/**
 * The dialog that corrects a ticket's event type (OP-99 H) - one markup for Active Tickets and the sign-off page. Include it
 * once, only for holders of closeout_tickets; a button opens it with data-ticket, data-class and
 * data-on-click="openEventClassModal(this)". Needs inc/i18n.php and inc/csp.php (WCC_CN), which both pages load.
 */
require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/kpi.php';    /* WCC_EVENT_CLASSES */
?>
<div id="eventClassModal" class="wcc-modal" role="dialog" aria-modal="true" aria-labelledby="eventClassModalTitle">
    <div class="wcc-modal-content wcc-modal-sm">
        <div class="wcc-modal-header">
            <h3 id="eventClassModalTitle"><?= __e('ticket.event_class_correct') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('eventClassModal')" aria-label="<?= __e('btn.close') ?>">&times;</button>
        </div>
        <input type="hidden" id="evclass_ticket_id">
        <p data-cn="<?= WCC_CN ?>" data-css="margin: 0 0 12px; color: var(--text-secondary); font-size: var(--fs-sm);"><?= __e('ticket.event_class_hint') ?></p>
        <div class="field">
            <label for="evclass_value"><?= __e('ticket.event_type') ?></label>
            <select id="evclass_value">
                <?php foreach (array_keys(WCC_EVENT_CLASSES) as $wccEvKey): ?>
                    <option value="<?= htmlspecialchars($wccEvKey, ENT_QUOTES, 'UTF-8') ?>"><?= __e('ticket.event_class.' . $wccEvKey) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('eventClassModal')"><?= __e('btn.cancel') ?></button>
            <button type="button" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="submitEventClass()"><?= __e('ticket.event_class_save') ?></button>
        </div>
    </div>
</div>
<script nonce="<?= WCC_CN ?>">
    function openEventClassModal(btn) {
        document.getElementById('evclass_ticket_id').value = btn.getAttribute('data-ticket');
        document.getElementById('evclass_value').value = btn.getAttribute('data-class');
        openWccModal('eventClassModal');
    }
    async function submitEventClass() {
        const fail = (typeof t === 'function') ? t('common.action_failed') : 'Action failed.';
        try {
            const res = await fetch('/api/submit_event_class.php', {
                method: 'POST',
                headers: wccJsonHeaders(),
                body: JSON.stringify(wccWithCsrf({
                    ticket_id: document.getElementById('evclass_ticket_id').value,
                    event_class: document.getElementById('evclass_value').value
                }))
            });
            const data = await res.json();
            if (data.status === 'success') {
                showToast(data.message, 'success');
                setTimeout(function () { window.location.reload(); }, 600);
            } else {
                showToast(data.message || fail, 'error');
            }
        } catch (e) {
            showToast(typeof t === 'function' ? t('common.network_error') : 'Network error.', 'error');
        }
    }
</script>
