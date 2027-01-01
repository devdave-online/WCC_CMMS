<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('closeout_tickets');

if (!isset($_GET['id'])) { header("Location: ../index.php"); exit; }
$ticket_id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/client_actions.php';   /* X-09: comment marks (made / synced / after close-out) */
require_once __DIR__ . '/../inc/techident.php';   /* people by name, not badge (F006) */
require_once __DIR__ . '/../inc/ticket_timeline.php';   /* the repair entries, drawn as on Active Tickets (OP-107) */
require_once __DIR__ . '/../inc/version.php';     /* wcc_asset() for this page's stylesheet */
$pdo = get_wcc_db_connection();

try {
    /* the machine by its asset number and name: the page showed "Equip: 1", the internal id (2026-10-15) */
    $stmt = $pdo->prepare("SELECT t.*, e.asset_uuid, e.equip_name FROM active_tickets t LEFT JOIN equipment e ON t.equip_id = e.equip_id WHERE t.ticket_id = ?");
    $stmt->execute([$ticket_id]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if(!$ticket) { die(__('ticket.not_found_die')); }

    $stmtAction = $pdo->prepare("SELECT * FROM ticket_actions WHERE ticket_id = ? ORDER BY action_start ASC");
    $stmtAction->execute([$ticket_id]);
    $actions = $stmtAction->fetchAll(PDO::FETCH_ASSOC);

    $stmtCmt = $pdo->prepare("SELECT * FROM ticket_comments WHERE ticket_id = ? ORDER BY COALESCE(made_at, created_at) ASC, comment_id ASC");   /* X-09: where it was written */
    $stmtCmt->execute([$ticket_id]);
    $comments = $stmtCmt->fetchAll(PDO::FETCH_ASSOC);
    $photos = wcc_ticket_photos($pdo, [$ticket_id])[$ticket_id] ?? [];   /* X-09 Q8: what the sign-off judges includes the photos */
} catch (PDOException $e) { wcc_user_error(__('error.load.closeout'), $e->getMessage()); }

$eq_display = (string)$ticket['equip_id'];
if (!empty($ticket['asset_uuid'])) {
    $eq_display = $ticket['asset_uuid'] . ' - ' . $ticket['equip_name'];
} elseif (!empty($ticket['equip_name'])) {
    $eq_display = (string)$ticket['equip_name'];
}

/* A closed or voided ticket cannot be closed again; the page says so instead of offering the button
   (UX walkthrough, 2026-10-15). The endpoint answers such a post with already_closed and changes nothing. */
$ticket_status = strtoupper(trim((string)($ticket['status'] ?? '')));
$ticket_done = in_array($ticket_status, ['CLOSED', 'VOIDED'], true);
?>
<?php
$page_title = __('ticket.closeout_title');
$extra_css = [wcc_asset('/css/ticket-forms.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>

<div class="form-container">
    <?php /* Cancel goes back to the list the sign-off was opened from (2026-10-28, as the take-over form, P3-292); it went to the hub */ ?>
    <div class="page-header"><h1><?= __e('ticket.closeout_review') ?></h1><a href="/_maint/active_tickets.php" class="nav-btn">🔙 <?= __e('btn.cancel') ?></a></div>
    <div class="ticket-info">
        <strong><?= __e('ticket.id_label') ?></strong> <?= htmlspecialchars((string)$ticket['ticket_id']) ?> | <strong><?= __e('ticket.equip_short') ?></strong> <span id="closeoutEquip"><?= htmlspecialchars($eq_display, ENT_QUOTES, 'UTF-8') ?></span><br>
        <span data-cn="<?= WCC_CN ?>" data-css="color:var(--danger);"><?= __e('ticket.original_issue') ?> <?= htmlspecialchars((string)$ticket['fault_desc']) ?></span>
        <?php if (!$ticket_done): /* OP-99 H: the last moment a supervisor can correct what this ticket counts as */ $ev_class = (string)($ticket['event_class'] ?: 'failure'); ?>
        <div id="closeoutEventClass" data-cn="<?= WCC_CN ?>" data-css="margin-top: 8px; display: flex; align-items: center; flex-wrap: wrap; gap: 8px;">
            <strong><?= __e('ticket.event_type') ?></strong> <span><?= htmlspecialchars(__enum('ticket.event_class', $ev_class)) ?></span>
            <button type="button" class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-ticket="<?= htmlspecialchars((string)$ticket['ticket_id'], ENT_QUOTES, 'UTF-8') ?>" data-class="<?= htmlspecialchars($ev_class, ENT_QUOTES, 'UTF-8') ?>" data-on-click="openEventClassModal(this)"><?= __e('ticket.event_class_correct') ?></button>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($ticket_done):
        $is_void = ($ticket_status === 'VOIDED');
        $done_by = trim((string)($is_void ? ($ticket['voided_by'] ?? '') : ($ticket['closed_by'] ?? '')));
        $done_at = strtotime((string)($is_void ? ($ticket['voided_at'] ?? '') : ($ticket['closed_at'] ?? '')));
        $done_line = ($done_by !== '' && strcasecmp($done_by, 'Unknown') !== 0 && $done_at)
            ? __($is_void ? 'ticket.voided_by_line' : 'ticket.closed_by_line', ['name' => wcc_resolve_badge_to_name($done_by), 'when' => wcc_date('d M Y, H:i', $done_at)])
            : '';
    ?>
    <div class="wcc-gate-notice is-override" id="ticketDoneNotice" role="status" data-ticket-status="<?= htmlspecialchars($ticket_status, ENT_QUOTES, 'UTF-8') ?>">
        <strong><?= __e($is_void ? 'ticket.voided_notice_title' : 'ticket.closed_notice_title') ?></strong>
        <?php if ($done_line !== ''): ?><p><?= htmlspecialchars($done_line, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <p><?= __e('ticket.closed_notice_body') ?></p>
        <?php if (can('view_history')): ?>
        <p class="tf-done-actions"><a href="/_rpt/history.php" class="nav-btn"><?= __e('ticket.open_history') ?></a></p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
    <?php exit; endif; ?>

    <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top: 25px; margin-bottom: 15px; color: var(--text-accent); font-size: 1.1em;"><?= __e('ticket.intervention_timeline') ?></h2>
    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-direction: column; gap: 10px; margin-bottom: 25px;">
        <?php foreach ($actions as $act): ?>
            <?= wcc_ticket_timeline_entry($act, 'as_stored') ?>
        <?php endforeach; ?>
    </div>

    <?= wcc_ticket_photos_html($photos) ?>
    <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top: 5px; margin-bottom: 15px; color: var(--text-accent); font-size: 1.1em;">💬 <?= __e('ticket.comments_archive') ?></h2>
    <div data-cn="<?= WCC_CN ?>" data-css="max-height: 300px; overflow-y: auto; padding-right: 5px; display: flex; flex-direction: column; gap: 8px; margin-bottom: 25px;">
        <?php if (!empty($comments)): ?>
            <?php foreach($comments as $cmt): ?>
                <div data-cn="<?= WCC_CN ?>" data-css="background: var(--surface-1); padding: 8px 12px; border-radius: var(--radius-sm); border-left: 3px solid var(--accent);">
                    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: var(--fs-sm);">
                        <strong data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary);"><?= htmlspecialchars(wcc_resolve_badge_to_name((string)$cmt['user_name']), ENT_QUOTES, 'UTF-8') ?></strong>
                        <span data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary);"><?= htmlspecialchars(wcc_date('M d, H:i', strtotime((string)$cmt['created_at']))) ?><?= wcc_entry_marks_html($cmt['made_at'] ?? null, (string)$cmt['created_at'], $cmt['after_state'] ?? null) ?></span>
                    </div>
                    <div data-cn="<?= WCC_CN ?>" data-css="font-size: 0.95em; color: var(--text-primary);">
                        <?= nl2br(htmlspecialchars((string)$cmt['comment_text'])) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div data-cn="<?= WCC_CN ?>" data-css="font-size: var(--fs-sm); color: var(--text-muted); font-style: italic;"><?= __e('ticket.no_comments') ?></div>
        <?php endif; ?>
    </div>

    <input type="hidden" id="ticket_id" value="<?= htmlspecialchars((string)$ticket['ticket_id']) ?>">
    <label for="supervisor_name"><?= __e('ticket.supervisor') ?>:</label>
    <input type="text" id="supervisor_name" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly>

    <label for="repair_effectiveness" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;"><?= __e('maint.closeout.repair_effectiveness') ?></label>
    <select id="repair_effectiveness" data-cn="<?= WCC_CN ?>" data-css="width: 100%; padding: 10px; margin-bottom: 20px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--surface-1); color: var(--text-primary); font-size: 16px;">
        <option value="Fully Restored"><?= __e('maint.closeout.fully_restored') ?></option>
        <option value="Temporary Fix"><?= __e('maint.closeout.temporary_fix') ?></option>
        <option value="Needs Monitoring"><?= __e('maint.closeout.needs_monitoring') ?></option>
    </select>

    <button id="closeBtn" class="btn btn-primary btn-block" data-cn="<?= WCC_CN ?>" data-css="font-size:1.1em; padding:15px;" data-on-click="closeTicket()"><?= __e('ticket.confirm_archive') ?></button>
</div>
<?php include __DIR__ . '/../inc/event_class_modal.php';   /* OP-99 H; this page needs closeout_tickets */ ?>
<script nonce="<?= WCC_CN ?>">
    /* t() arrives in a deferred script and this one runs first, so every lookup goes through here; a missing
       dictionary shows the key rather than a hard-coded English sentence. */
    function coT(key, vars) { return (typeof t === 'function') ? t(key, vars) : key; }

    const CO_BTN_LABEL = document.getElementById('closeBtn').innerText.trim();

    /* js/modals.js hides its dialog 300 ms after a confirm's callback has started, and that late hide also took
       down any alert opened in the meantime. An alert that follows the confirm waits the hide out. */
    let coConfirmedAt = 0;
    function coAlert(title, msg, url) {
        const show = function () {
            if (typeof openWccAlert === 'function') { openWccAlert(title, msg, url || null); }
            else { window.alert(msg); if (url) { window.location.href = url; } }
        };
        const wait = 350 - (Date.now() - coConfirmedAt);
        if (wait > 0) { setTimeout(show, wait); } else { show(); }
    }

    /* Archiving cannot be undone from here, so it is confirmed first (2026-10-15: one click archived). */
    function closeTicket() {
        if (!document.getElementById('supervisor_name').value) { coAlert(coT('common.validation_error'), coT('ticket.sign_off')); return; }
        const msg = coT('ticket.closeout_confirm', { id: document.getElementById('ticket_id').value });
        const go = function () { coConfirmedAt = Date.now(); closeTicketNow(); };
        if (typeof openWccConfirm === 'function') {
            openWccConfirm(msg, go, coT('ticket.closeout_confirm_btn'));
        } else if (window.confirm(msg)) {
            closeTicketNow();
        }
    }

    async function closeTicketNow() {
        // Lock the button against a second submit
        const btn = document.getElementById('closeBtn');
        btn.disabled = true;
        btn.innerText = coT('ticket.archiving');

        const payload = {
            ticket_id: document.getElementById('ticket_id').value,
            supervisor: document.getElementById('supervisor_name').value,
            repair_effectiveness: document.getElementById('repair_effectiveness').value
        };
        try {
            const response = await fetch('/api/submit_closeout.php', { method: 'POST', headers: wccJsonHeaders(), body: JSON.stringify(wccWithCsrf(payload)) });
            const result = await response.json();
            if (result.status === 'success') {
                const msg = result.message || (result.already_closed ? coT('ticket.already_closed') : coT('ticket.closed_success'));
                if (typeof showToast === 'function') {
                    showToast(msg, result.already_closed ? 'warning' : 'success', result.already_closed ? 5000 : 4000);
                }
                coAlert(result.already_closed ? coT('ticket.closed_notice_title') : coT('common.success'), msg, '/_rpt/history.php');
            } else {
                const errMsg = result.message || coT('ticket.could_not_close');
                if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
                coAlert(coT('common.error'), errMsg);
                btn.disabled = false; btn.innerText = CO_BTN_LABEL;
            }
        } catch (error) {
            const errMsg = coT('common.error') + ': ' + error.message;
            if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
            coAlert(coT('common.error'), errMsg);
            btn.disabled = false; btn.innerText = CO_BTN_LABEL;
        }
    }
</script>
</body>
</html>
