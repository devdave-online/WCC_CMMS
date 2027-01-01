<?php


require_once __DIR__ . '/inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include 'auth.php';
require_once 'rbac.php';
require_perm('create_tickets');

// Enterprise centralized DB connection (highest quality)
require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/ticket_workflow.php';
$pdo = get_wcc_db_connection();

/* A site on the one-pass workflow records the fault and the repair on one form, so every route
   that leads here - the hub tile, a bookmark, a link in an old email - lands there instead.
   This is a convenience: api/submit_ticket.php is still reachable on its own, and the workflow
   does not forbid registering a plain ticket, it only changes which form is the right one. */
if (wcc_ticket_stage1($pdo)) {
    header('Location: /register_s1.php');
    exit;
}

try {
    /* Only the columns the two filters read (js/wcc-equip-picker.js): the page source is no place for
       whole records (usability walkthrough 2026-10-15, with api/get_equipment.php). */
    $workshops = $pdo->query("SELECT workshop_id, name, display_order FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $lines = $pdo->query("SELECT line_id, workshop_id, name, sub_segment_id FROM production_lines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { wcc_user_error(__('error.load.equipment_registration'), $e->getMessage()); }

$page_title = __('ticket.new_ticket');
require_once __DIR__ . '/inc/version.php';   /* wcc_asset() for the stylesheet below */
$extra_css = [wcc_asset('/css/ticket-forms.css')];   /* OP-69: the person-in-charge search box */
require_once __DIR__ . '/inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .searchbox-container { position: relative; width: 100%; }
    .searchbox-dropdown {
        position: absolute; top: 100%; left: 0; right: 0;
        background: var(--modal-bg, var(--panel-bg)); border: 1px solid var(--panel-border);
        border-radius: var(--radius-sm); max-height: 250px; overflow-y: auto;
        z-index: 1000; display: none; box-shadow: var(--shadow-2);
    }
    .searchbox-item {
        padding: 10px; cursor: pointer; border-bottom: 1px solid var(--panel-border);
        display: flex; flex-direction: column; gap: 4px;
    }
    .searchbox-item:hover { background: var(--table-row-hover); }
    .item-name { font-weight: bold; color: var(--text-accent); }
    .item-uuid { font-family: monospace; font-size: var(--fs-xs); color: var(--text-secondary); }
    .searchbox-empty { padding: 10px; color: var(--text-muted); }
    .searchbox-group { padding: 6px 10px; font-size: var(--fs-xs); font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--text-secondary); border-bottom: 1px solid var(--panel-border); }
    .item-where { font-family: inherit; }
    #repeat_warning { display: none; color: var(--warning); font-weight: bold; margin-top: 8px; font-size: var(--fs-sm); }
    /* required fields: a visible star beside the label (aria-required on the control says it to a
       screen reader), and every empty one outlined at once when Submit is pressed */
    .req-star { color: var(--danger); font-weight: 800; margin-inline-start: 3px; }
    .reg-required-note { margin: 0 0 14px; font-size: var(--fs-sm); color: var(--text-secondary); }
    .form-container .is-invalid { border-color: var(--danger) !important; box-shadow: 0 0 0 2px var(--danger-bg); }
    .field-hint { display: block; margin-top: 4px; font-size: var(--fs-xs); color: var(--text-muted); font-weight: 400; }
</style>
<?php include 'nav.php'; ?>

<div class="form-container">
    <div class="page-header"><h1><?= __e('ticket.new_ticket') ?></h1><a href="/hub.php" class="nav-btn">🏠 <?= __e('common.hub') ?></a></div>
    <p class="reg-required-note"><span class="req-star" aria-hidden="true">*</span> <?= __e('ticket.register.required_note') ?></p>

    <div class="grid-2" data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 15px;">
        <div>
            <label for="filter_workshop_input"><?= __e('ticket.filter_workshop') ?></label>
            <div class="searchbox-container">
                <input type="text" id="filter_workshop_input" placeholder="<?= __e('ticket.all_workshops') ?>" autocomplete="off">
                <input type="hidden" id="filter_workshop" value="">
                <div id="workshop_dropdown" class="searchbox-dropdown"></div>
            </div>
        </div>
        <div>
            <label for="filter_line_input"><?= __e('ticket.filter_line') ?></label>
            <div class="searchbox-container">
                <input type="text" id="filter_line_input" placeholder="<?= __e('ticket.all_lines') ?>" autocomplete="off">
                <input type="hidden" id="filter_line" value="">
                <div id="line_dropdown" class="searchbox-dropdown"></div>
            </div>
        </div>
    </div>

    <label for="equip_search"><?= __e('ticket.search_equip_label') ?><span class="req-star" aria-hidden="true">*</span></label>
    <div class="searchbox-container">
        <input type="text" id="equip_search" placeholder="<?= __e('ticket.equip_search') ?>" autocomplete="off" aria-required="true">
        <input type="hidden" id="equip_id" required>
        <div id="searchbox_dropdown" class="searchbox-dropdown"></div>
    </div>

    <div id="repeat_warning" role="alert"></div>
    <?php include __DIR__ . '/inc/open_ticket_notice.php';   /* OP-104: the machine already has an open ticket */ ?>

    <div class="grid-2" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
        <div><label for="equip_name"><?= __e('ticket.equip_name_label') ?></label><input type="text" id="equip_name" readonly></div>
        <div><label for="equip_line"><?= __e('ticket.workshop_line_label') ?></label><input type="text" id="equip_line" readonly></div>
    </div>

    <div class="grid-2">
        <div><label for="report_date"><?= __e('ticket.report_date') ?>:<span class="req-star" aria-hidden="true">*</span></label><input type="date" id="report_date" required aria-required="true"></div>
        <div><label for="report_time"><?= __e('ticket.report_time') ?>:<span class="req-star" aria-hidden="true">*</span></label><input type="time" id="report_time" required aria-required="true"></div>
    </div>

    <div class="grid-2">
        <div>
            <label for="announced_by"><?= __e('ticket.announced_by') ?>:</label>
            <input type="text" id="announced_by" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly>
        </div>
        <div>
            <label for="pic_search"><?= __e('ticket.register.pic_label') ?>:<span class="req-star" aria-hidden="true">*</span></label>
            <div class="searchbox-container">
                <input type="text" id="pic_search" autocomplete="off" placeholder="<?= __e('ticket.register.pic_search') ?>" aria-required="true" aria-describedby="pic_hint"
                       role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="pic_dropdown">
                <input type="hidden" id="pic" required>
                <div id="pic_dropdown" class="searchbox-dropdown" role="listbox"></div>
            </div>
            <span class="field-hint" id="pic_hint"><?= __e('ticket.register.pic_hint') ?></span>
        </div>
    </div>

    <div class="grid-2">
        <div>
            <label for="priority"><?= __e('common.priority') ?>:</label>
            <select id="priority" required>
                <option value="critical">🔴 <?= __e('ticket.priority_critical') ?></option>
                <option value="high">🟠 <?= __e('ticket.priority_high') ?></option>
                <option value="normal" selected>🔵 <?= __e('ticket.priority_normal') ?></option>
                <option value="low">🟢 <?= __e('ticket.priority_low') ?></option>
            </select>
        </div>
        <div>
            <label for="event_class"><?= __e('ticket.event_type') ?></label>
            <?php require_once __DIR__ . '/inc/kpi.php'; ?>
            <select id="event_class" required title="<?= __e('ticket.event_type_hint') ?>">
                <?php foreach (WCC_EVENT_CLASSES as $ck => $clabel): ?>
                <option value="<?= htmlspecialchars($ck) ?>" <?= $ck === 'failure' ? 'selected' : '' ?>><?= __e('ticket.event_class.' . $ck) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>

    <label for="fault_desc"><?= __e('ticket.fault_desc') ?>:<span class="req-star" aria-hidden="true">*</span></label>
    <textarea id="fault_desc" rows="3" required aria-required="true"></textarea>

    <button id="submitBtn" data-cn="<?= WCC_CN ?>" data-on-click="submitTicket()" class="btn btn-primary btn-block" data-css="margin-top: 10px;"><?= __e('ticket.submit') ?></button>
</div>

<?php include __DIR__ . '/inc/open_ticket_modal.php';   /* OP-104 */ ?>
<!-- The picker lives in one file because two pages use it: this one and register_s1.php,
     the one-pass form. See js/wcc-equip-picker.js. -->
<script src="<?= htmlspecialchars(wcc_asset('/js/wcc-equip-picker.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script nonce="<?= WCC_CN ?>">
    window.onload = function () {
        WccEquipPicker.init({
            workshops: <?= json_encode($workshops, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            lines: <?= json_encode($lines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
        });
        /* an outlined field loses its outline as soon as it is filled in */
        REQUIRED_FIELDS.forEach(function (f) {
            const box = document.getElementById(f.id);
            const clear = function () { if (f.filled()) { box.classList.remove('is-invalid'); box.removeAttribute('aria-invalid'); } };
            box.addEventListener('input', clear);
            box.addEventListener('change', clear);
        });
        /* picking a suggestion fills the hidden id without an input event on the search box */
        document.getElementById('searchbox_dropdown').addEventListener('click', function () {
            setTimeout(function () { if (document.getElementById('equip_id').value) { const s = document.getElementById('equip_search'); s.classList.remove('is-invalid'); s.removeAttribute('aria-invalid'); } }, 0);
        });
    };

    /* Every field the form needs, in the order the form shows them. The equipment counts as filled only
       once a suggestion was picked (the hidden id), not when something was typed into the search box. */
    const REQUIRED_FIELDS = [
        { id: 'equip_search', key: 'ticket.register.field_equipment', fb: 'Equipment (pick it from the suggestions)', filled: function () { return document.getElementById('equip_id').value !== ''; } },
        { id: 'report_date', key: 'ticket.report_date', fb: 'Report date', filled: function () { return document.getElementById('report_date').value !== ''; } },
        { id: 'report_time', key: 'ticket.report_time', fb: 'Report time', filled: function () { return document.getElementById('report_time').value !== ''; } },
        { id: 'pic_search', key: 'ticket.register.pic_label', fb: 'Person in charge (PIC)', filled: function () { return document.getElementById('pic').value !== ''; } },
        { id: 'fault_desc', key: 'ticket.fault_desc', fb: 'Fault description', filled: function () { return document.getElementById('fault_desc').value.trim() !== ''; } }
    ];

    /* All the empty required fields at once - outlined, marked aria-invalid, and named in one message -
       instead of one complaint per Submit (usability walkthrough 2026-10-15). */
    function missingRequired() {
        const missing = [];
        REQUIRED_FIELDS.forEach(function (f) {
            const box = document.getElementById(f.id);
            if (f.filled()) { box.classList.remove('is-invalid'); box.removeAttribute('aria-invalid'); return; }
            box.classList.add('is-invalid');
            box.setAttribute('aria-invalid', 'true');
            missing.push(typeof t === 'function' ? t(f.key) : f.fb);
        });
        return missing;
    }

    /* choice: what the person answered in the dialog of inc/open_ticket_modal.php (OP-104); nothing on the first press */
    async function submitTicket(choice) {
        const payload = {
            equip_id: document.getElementById('equip_id').value,
            report_date: document.getElementById('report_date').value,
            report_time: document.getElementById('report_time').value,
            priority: document.getElementById('priority').value,
            event_class: document.getElementById('event_class').value,
            announced_by: document.getElementById('announced_by').value,
            pic: document.getElementById('pic').value,
            fault_desc: document.getElementById('fault_desc').value
        };

        const missing = missingRequired();
        if (missing.length > 0) {
            const head = (typeof tn === 'function') ? tn('ticket.register.missing', missing.length)
                : 'Please fill in ' + missing.length + ' required field(s):';
            openWccAlert(typeof t === 'function' ? t('common.validation_error') : 'Validation Error',
                head + '\n' + missing.map(function (m) { return '• ' + m; }).join('\n'));
            return;
        }

        const btn = document.getElementById('submitBtn');
        btn.disabled = true;
        btn.innerText = (typeof t === 'function' ? t('ticket.processing') : 'Processing… ⏳');

        try {
            const response = await fetch('/api/submit_ticket.php', { method: 'POST', headers: wccJsonHeaders(), body: JSON.stringify(wccWithCsrf(Object.assign(payload, choice || {}))) });
            const result = await response.json();
            if(result.status === 'success') {
                const msg = result.message || (typeof t === 'function' ? t('ticket.submit_success') : 'New Ticket Created!');
                if (typeof showToast === 'function') showToast(msg, 'success');
                openWccAlert(typeof t === 'function' ? t('common.success') : 'Success', msg, '_maint/active_tickets.php');
            } else if (result.status === 'open_ticket') {
                /* the button is ready again before the dialog opens: closing it leaves the form as it was */
                btn.disabled = false; btn.innerText = (typeof t === 'function' ? t('ticket.submit') : 'Create New Ticket');
                wccOpenTicketAsk(result, submitTicket);
            } else {
                const errMsg = result.message || (typeof t === 'function' ? t('ticket.could_not_create') : 'Could not create ticket. Please try again.');
                if (typeof showToast === 'function') showToast(errMsg, 'error');
                openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
                btn.disabled = false; btn.innerText = (typeof t === 'function' ? t('ticket.submit') : 'Create New Ticket');
            }
        } catch (e) {
            const errMsg = (typeof t === 'function' ? t('common.error') : 'Error') + ': ' + e.message;
            if (typeof showToast === 'function') showToast(errMsg, 'error');
            openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
            btn.disabled = false; btn.innerText = (typeof t === 'function' ? t('ticket.submit') : 'Create New Ticket');
        }
    }
</script>
</body>
</html>
