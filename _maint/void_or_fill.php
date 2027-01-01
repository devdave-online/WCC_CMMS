<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * A ticket with nowhere to go: fill it in, or void it.
 *
 * Changing the ticket workflow can strand a ticket. The one-pass workflow has no takeover step,
 * so a ticket left at OPEN by an earlier workflow has nobody to pick it up - it would sit in the
 * hub for ever, counted as open work that nothing is ever going to do.
 *
 * David's rule: the Takeover button becomes VOID / FILL, and the person gets the choice. This
 * page is that choice, and it is deliberately blunt about which is which:
 *
 *   FILL  takes them to the ordinary takeover form. The ticket rejoins the normal path and ends
 *         up in history as a real repair, because that is what it will be.
 *   VOID  records that it is not going to happen, with who, when and why, and keeps it out of
 *         every KPI. It needs the void_tickets permission; filling does not.
 *
 * Both halves are checked by their endpoints. This page decides what to show, never what is
 * allowed - /api/submit_void.php refuses on its own account, as does the takeover endpoint.
 */

include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('view_tickets');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ticket_workflow.php';
$pdo = get_wcc_db_connection();

$ticket_id = (string)($_GET['id'] ?? '');
if ($ticket_id === '') {
    header('Location: /_maint/active_tickets.php');
    exit;
}

try {
    $stmt = $pdo->prepare('SELECT t.*, e.asset_uuid, e.equip_name
                           FROM active_tickets t
                           LEFT JOIN equipment e ON t.equip_id = e.equip_id
                           WHERE t.ticket_id = ?');
    $stmt->execute([$ticket_id]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ticket) { die(__('ticket.not_found_die')); }
} catch (PDOException $e) {
    wcc_user_error(__('error.load.ticket'), $e->getMessage());
}

$mode     = wcc_ticket_mode($pdo);
$stranded = wcc_ticket_stranded($ticket, $mode);
$canVoid  = can('void_tickets');
$canFill  = can('takeover_tickets');

/* Not stranded any more - somebody dealt with it, or the workflow changed back. Send them to
   whichever page CAN move it, rather than offering a choice that no longer applies. */
if ($stranded === null) {
    $status = strtoupper(trim((string)$ticket['status']));

    /* Redirect with the id AS STORED, not as received. The row was loaded by the time we get
       here, so its own ticket_id is the canonical value - and it cannot carry anything the
       request put there. urlencode() already made CR/LF unable to reach the header, so this is
       not the fix for a live header injection; it removes the request string from the header
       path entirely, which is one less thing to reason about. (Psalm's taint analysis flagged
       both lines for exactly this shape, and it does not model urlencode as a header
       sanitiser.) */
    $canonical = urlencode((string)$ticket['ticket_id']);

    if ($status === 'CLOSED' || $status === 'VOIDED') {
        header('Location: /_rpt/history.php');
    } elseif ($status === 'PENDING' || $status === 'IN_PROGRESS') {
        header('Location: /_maint/closeout.php?id=' . $canonical);
    } else {
        header('Location: /_maint/takeover.php?id=' . $canonical);
    }
    exit;
}

$page_title = __('ticket.void_or_fill_title');
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<style nonce="<?= WCC_CN ?>">
    .vf-why {
        background: var(--warning-bg);
        border: 1px solid var(--warning-border);
        color: var(--warning);
        border-radius: var(--radius-md);
        padding: 14px 16px;
        margin-bottom: 20px;
        line-height: 1.5;
    }
    .vf-choice {
        border: 1px solid var(--panel-border);
        border-radius: var(--radius-md);
        padding: 18px;
        margin-bottom: 16px;
        background: var(--panel-bg), var(--modal-bg);
    }
    .vf-choice h2 { margin: 0 0 4px; font-size: 1.05em; color: var(--text-accent); }
    .vf-choice p  { margin: 0 0 14px; color: var(--text-secondary); font-size: var(--fs-sm); }
    .vf-choice.is-void { border-color: var(--danger-border); }
    .vf-choice.is-void h2 { color: var(--danger); }
    .vf-denied {
        color: var(--text-muted);
        font-size: var(--fs-sm);
        font-style: italic;
    }
    #void_reason {
        width: 100%;
        padding: 11px 13px;
        border-radius: var(--radius-sm);
        border: 1px solid var(--input-border);
        background: var(--input-bg);
        color: var(--input-text);
        font: inherit;
        box-sizing: border-box;
    }
</style>

<div class="form-container">
    <div class="page-header">
        <h1><?= __e('ticket.void_or_fill_title') ?></h1>
        <a href="/_maint/active_tickets.php" class="nav-btn">🔙 <?= __e('btn.cancel') ?></a>
    </div>

    <div class="ticket-info">
        <div><span><?= __e('ticket.id_label') ?></span> <?= htmlspecialchars((string)$ticket['ticket_id']) ?></div>
        <div><span><?= __e('ticket.equipment_label') ?></span>
            <?= htmlspecialchars(!empty($ticket['asset_uuid'])
                ? $ticket['asset_uuid'] . ' - ' . (string)$ticket['equip_name']
                : (string)$ticket['equip_id']) ?></div>
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; color:var(--danger); font-weight:600;">
            <?= __e('ticket.issue_label') ?> <?= htmlspecialchars((string)$ticket['fault_desc']) ?>
        </div>
    </div>

    <p class="vf-why"><strong><?= __e('ticket.stranded_badge') ?>.</strong> <?= htmlspecialchars($stranded) ?></p>

    <div class="vf-choice">
        <h2><?= __e('ticket.fill_instead') ?></h2>
        <p><?= __e('ticket.fill_instead_hint') ?></p>
        <?php if ($canFill): ?>
            <a class="btn btn-primary" href="/_maint/takeover.php?id=<?= urlencode((string)$ticket['ticket_id']) ?>">
                <?= __e('ticket.takeover_btn') ?>
            </a>
        <?php else: ?>
            <p class="vf-denied"><?= __e('ticket.fill_needs_perm') ?></p>
        <?php endif; ?>
    </div>

    <div class="vf-choice is-void">
        <h2><?= __e('ticket.void_confirm') ?></h2>
        <p><?= __e('ticket.void_hint') ?></p>
        <?php if ($canVoid): ?>
            <label for="void_reason"><?= __e('ticket.void_reason_label') ?></label>
            <textarea id="void_reason" rows="3" required
                      placeholder="<?= __e('ticket.void_reason_placeholder') ?>"></textarea>
            <div class="row" data-cn="<?= WCC_CN ?>" data-css="margin-top:14px;">
                <button id="btnVoid" class="btn" data-cn="<?= WCC_CN ?>" data-css="background:var(--danger); color:#fff;"
                        data-on-click="voidTicket()"><?= __e('ticket.void_confirm') ?></button>
            </div>
        <?php else: ?>
            <p class="vf-denied"><?= __e('ticket.void_needs_perm') ?></p>
        <?php endif; ?>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
    const WCC_VOID_TICKET = <?= json_encode($ticket['ticket_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    async function voidTicket() {
        const box = document.getElementById('void_reason');
        const reason = (box.value || '').trim();
        const vErr = (typeof t === 'function' ? t('common.validation_error') : 'Validation Error');

        /* Checked here so the person is told at once; checked again on the server, which is
           the one that decides. */
        if (reason.length < <?= (int)WCC_VOID_REASON_MIN ?>) {
            openWccAlert(vErr, typeof t === 'function' ? t('ticket.void_need_reason') : 'Say why this ticket is being voided.');
            box.focus();
            return;
        }

        const btn = document.getElementById('btnVoid');
        const label = btn.innerText;
        btn.disabled = true;
        btn.innerText = (typeof t === 'function' ? t('ticket.processing') : 'Processing… ⏳');

        try {
            const response = await fetch('/api/submit_void.php', {
                method: 'POST',
                headers: wccJsonHeaders(),
                body: JSON.stringify(wccWithCsrf({ ticket_id: WCC_VOID_TICKET, reason: reason }))
            });
            const result = await response.json();
            if (result.status === 'success') {
                if (typeof showToast === 'function') { showToast(result.message, 'success'); }
                openWccAlert(typeof t === 'function' ? t('common.success') : 'Success',
                             result.message, '/_rpt/history.php');
            } else {
                if (typeof showToast === 'function') { showToast(result.message, 'error'); }
                openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', result.message);
                btn.disabled = false; btn.innerText = label;
            }
        } catch (e) {
            const msg = (typeof t === 'function' ? t('common.error') : 'Error') + ': ' + e.message;
            if (typeof showToast === 'function') { showToast(msg, 'error'); }
            openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', msg);
            btn.disabled = false; btn.innerText = label;
        }
    }
</script>
</body>
</html>
