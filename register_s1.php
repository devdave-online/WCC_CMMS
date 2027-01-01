<?php


require_once __DIR__ . '/inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * The one-pass ticket form: report the fault and the repair in one go.
 *
 * Used only by sites on workflow mode 1 (inc/ticket_workflow.php). There is no technician pass
 * afterwards, so this form asks for everything a finished record needs - what register.php asks,
 * plus the start and end time and the repair fields that _maint/takeover.php would otherwise
 * collect later. Pressing Finish writes a CLOSED record straight to Event History.
 *
 * Escalating instead creates a real ticket in the active hub, carrying the work already done,
 * for someone else to finish under the two-pass rules.
 *
 * The equipment picker - workshop and line filters, slot mode, the repeat-fault warning - is
 * js/wcc-equip-picker.js, the same one register.php uses. The markup ids below are that file's
 * contract, so keep them if you move things around.
 *
 * The redirect below is a convenience, not a control: api/submit_stage1.php checks the workflow
 * on its own account, because this URL is reachable whatever this page decides to render.
 */

include 'auth.php';
require_once 'rbac.php';
require_perm('create_tickets');

require_once __DIR__ . '/inc/db.php';
require_once __DIR__ . '/inc/ticket_workflow.php';
require_once __DIR__ . '/inc/parts_rules.php';   /* wcc_parts_pickable() */
$pdo = get_wcc_db_connection();

if (!wcc_ticket_stage1($pdo)) {
    /* This site uses a workflow with a separate takeover step - the normal form is the one. */
    header('Location: /register.php');
    exit;
}

try {
    $workshops = $pdo->query('SELECT * FROM workshops ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $lines     = $pdo->query('SELECT * FROM production_lines ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $all_parts = wcc_parts_pickable($pdo);
} catch (PDOException $e) {
    wcc_user_error(__('error.load.equipment_registration'), $e->getMessage());
}

$page_title = __('ticket.new_ticket');
require_once __DIR__ . '/inc/version.php';   /* wcc_asset() */
$extra_css = [wcc_asset('/css/ticket-forms.css')];   /* OP-71: the start-before-report choice */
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
    #repeat_warning { display: none; color: var(--warning); font-weight: bold; margin-top: 8px; font-size: var(--fs-sm); }

    /* The repair half of the form, set apart so it is obvious this one asks for both. */
    .s1-section {
        margin-top: 24px; padding-top: 18px;
        border-top: 1px solid var(--panel-border);
    }
    .s1-section h2 {
        font-size: 1.05em; margin: 0 0 4px; color: var(--text-accent);
    }
    .s1-section .s1-hint {
        color: var(--text-secondary); font-size: var(--fs-sm); margin: 0 0 14px;
    }
</style>
<?php include 'nav.php'; ?>

<div class="form-container">
    <div class="page-header">
        <h1><?= __e('ticket.new_ticket') ?></h1>
        <a href="/hub.php" class="nav-btn">🏠 <?= __e('common.hub') ?></a>
    </div>

    <p class="s1-hint" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary);margin:-6px 0 18px;">
        <?= __e('ticket.stage1_lede') ?>
    </p>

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

    <label for="equip_search"><?= __e('ticket.search_equip_label') ?></label>
    <div class="searchbox-container">
        <input type="text" id="equip_search" placeholder="<?= __e('ticket.equip_search') ?>" autocomplete="off">
        <input type="hidden" id="equip_id" required>
        <div id="searchbox_dropdown" class="searchbox-dropdown"></div>
    </div>

    <div id="repeat_warning" role="alert"></div>
    <?php $wcc_open_notice_hint = 'ticket.guard.notice_hint_s1'; include __DIR__ . '/inc/open_ticket_notice.php';   /* OP-104 */ ?>

    <div class="grid-2" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
        <div><label for="equip_name"><?= __e('ticket.equip_name_label') ?></label><input type="text" id="equip_name" readonly></div>
        <div><label for="equip_line"><?= __e('ticket.workshop_line_label') ?></label><input type="text" id="equip_line" readonly></div>
    </div>

    <div class="grid-2">
        <div><label for="report_date"><?= __e('ticket.report_date') ?>:</label><input type="date" id="report_date" required></div>
        <div><label for="report_time"><?= __e('ticket.report_time') ?>:</label><input type="time" id="report_time" required></div>
    </div>

    <!-- The addition that makes this form a whole record: when the work actually happened. -->
    <div class="grid-2">
        <div><label for="action_start"><?= __e('ticket.start_time') ?></label><input type="datetime-local" id="action_start" required></div>
        <div><label for="action_end"><?= __e('ticket.end_time') ?></label><input type="datetime-local" id="action_end" required></div>
    </div>

    <?php /* OP-71: a start before the report - correct the report time to it, or keep it as a backfill - with a reason */ ?>
    <fieldset class="tf-backfill" id="backfillBox" hidden>
        <legend><?= __e('ticket.backfill.form_title_s1') ?></legend>
        <label class="tf-radio"><input type="radio" name="backfill_mode" value="correct_report"> <?= __e('ticket.backfill.opt_correct') ?></label>
        <label class="tf-radio"><input type="radio" name="backfill_mode" value="backfill"> <?= __e('ticket.backfill.opt_backfill') ?></label>
        <label for="backfill_reason"><?= __e('ticket.backfill.reason_label') ?></label>
        <input type="text" id="backfill_reason" maxlength="200" autocomplete="off">
    </fieldset>

    <div class="grid-2">
        <div>
            <label for="announced_by"><?= __e('ticket.announced_by') ?>:</label>
            <input type="text" id="announced_by" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly>
        </div>
        <div>
            <label for="pic_search"><?= __e('ticket.pic') ?>:</label>
            <div class="searchbox-container">
                <input type="text" id="pic_search" autocomplete="off" placeholder="<?= __e('ticket.register.pic_search') ?>" aria-required="true"
                       role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="pic_dropdown">
                <input type="hidden" id="pic" required>
                <div id="pic_dropdown" class="searchbox-dropdown" role="listbox"></div>
            </div>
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

    <label for="fault_desc"><?= __e('ticket.fault_desc') ?>:</label>
    <textarea id="fault_desc" rows="3" required></textarea>

    <div class="s1-section">
        <h2><?= __e('ticket.stage1_repair_title') ?></h2>
        <p class="s1-hint"><?= __e('ticket.stage1_repair_hint') ?></p>

        <div class="grid-2">
            <div>
                <label for="fault_type"><?= __e('ticket.fault_type') ?></label>
                <select id="fault_type" required>
                    <option value="">-- <?= __e('common.select') ?> --</option>
                    <option value="Mechanical"><?= __e('ticket.fault.mechanical') ?></option>
                    <option value="Electrical"><?= __e('ticket.fault.electrical') ?></option>
                    <option value="Pneumatic/Hydraulic"><?= __e('ticket.fault.pneumatic') ?></option>
                    <option value="Software/Controls"><?= __e('ticket.fault.software') ?></option>
                    <option value="Tooling/Fixture"><?= __e('ticket.fault.tooling') ?></option>
                    <option value="Operator Error"><?= __e('ticket.fault.operator') ?></option>
                    <option value="Other"><?= __e('ticket.fault.other') ?></option>
                </select>
            </div>
            <div>
                <label for="escalated_to"><?= __e('ticket.escalate_to') ?></label>
                <select id="escalated_to" data-cn="<?= WCC_CN ?>" data-on-change="toggleStage1Buttons()">
                    <option value="None"><?= __e('common.loading') ?></option>
                </select>
            </div>
        </div>

        <label for="root_cause"><?= __e('ticket.root_cause') ?>:</label>
        <input type="text" id="root_cause" required placeholder="<?= __e('ticket.why_broke') ?>">

        <label for="action_taken"><?= __e('ticket.action_taken') ?>:</label>
        <textarea id="action_taken" rows="2" required placeholder="<?= __e('ticket.what_done') ?>"></textarea>

        <label for="parts_used"><?= __e('ticket.parts_used') ?> (<?= __e('common.optional') ?>):</label>
        <input type="text" id="parts_used" list="parts_list" autocomplete="off" placeholder="<?= __e('ticket.parts_search') ?>" aria-describedby="partsHint">
        <datalist id="parts_list">
            <?php foreach ($all_parts as $p): ?>
                <?php /* name and part number, as on the take-over form; the stock id rides on the option (2026-10-15) */ ?>
                <option value="<?= htmlspecialchars((string)$p['part_name'] . ' (' . (string)$p['internal_code'] . ')', ENT_QUOTES, 'UTF-8') ?>" data-part-id="<?= (int)$p['part_id'] ?>" data-stock="<?= (int)$p['stock_level'] ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <?php /* OP-96: each pick is a row with its quantity (js/wcc-part-rows.js) */ ?>
        <ul class="tf-part-rows" id="partRows"></ul>
        <p class="tf-hint" id="partsHint"><?= __e('ticket.parts_hint') ?></p>
    </div>

    <div class="btn-group" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">
        <button id="btnEscalate" class="btn-escalate" data-cn="<?= WCC_CN ?>" data-on-click="submitStage1('escalate')"><?= __e('ticket.escalate') ?></button>
        <button id="btnFinish" class="btn-finish" data-cn="<?= WCC_CN ?>" data-on-click="submitStage1('finish')"><?= __e('ticket.stage1_finish') ?></button>
    </div>
</div>

<script src="<?= htmlspecialchars(wcc_asset('/js/wcc-equip-picker.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<script src="<?= htmlspecialchars(wcc_asset('/js/wcc-part-rows.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script nonce="<?= WCC_CN ?>">
    /* The same default window takeover.php offers: the last ten minutes, in local time.
       Both are required, so a reporter who did not look at the clock is at least stating
       something they have to actively confirm. Set while the page is parsed, as takeover.php
       does: the page-wide picker (js/wcc-ui.js) takes the fields over at DOMContentLoaded and
       reads their value once - set later (in onload), the field showed the raw ISO text and the
       picker opened on the moment the page loaded instead of this window. */
    (function () {
        const nowEnd = new Date();
        const nowStart = new Date(nowEnd.getTime() - 10 * 60000);
        nowEnd.setMinutes(nowEnd.getMinutes() - nowEnd.getTimezoneOffset());
        nowStart.setMinutes(nowStart.getMinutes() - nowStart.getTimezoneOffset());
        document.getElementById('action_start').value = nowStart.toISOString().slice(0, 16);
        document.getElementById('action_end').value = nowEnd.toISOString().slice(0, 16);
        window.S1_DEFAULT_START = nowStart.toISOString().slice(0, 16);
    })();

    /* OP-71: the start as datetime-local text, and the typed report moment the same way */
    function s1StartIso() { const el = document.getElementById('action_start'); return String(el.dataset.iso || el.value || '').trim(); }
    function s1ReportIso() {
        const d = String(document.getElementById('report_date').value || '').trim();
        const tm = String(document.getElementById('report_time').value || '').trim().slice(0, 5);
        return d && tm ? d + 'T' + tm : '';
    }
    function s1BackfillNeeded() { const r = s1ReportIso(); return r !== '' && s1StartIso() !== '' && s1StartIso() < r; }
    function s1BackfillSync() { document.getElementById('backfillBox').hidden = !s1BackfillNeeded(); }
    function s1BackfillMode() { const r = document.querySelector('input[name="backfill_mode"]:checked'); return r ? r.value : ''; }

    window.onload = async function () {
        const lists = WccEquipPicker.init({
            workshops: <?= json_encode($workshops, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            lines: <?= json_encode($lines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
        });
        /* OP-71: the report defaults to when the work started - the picker set it to now, which is after the
           default start and would make every untouched form a start before the report. Not after the lists:
           on a slow line a person can press Finish while they still load */
        if (window.S1_DEFAULT_START) {
            document.getElementById('report_date').value = window.S1_DEFAULT_START.slice(0, 10);
            document.getElementById('report_time').value = window.S1_DEFAULT_START.slice(11, 16);
        }
        ['action_start', 'report_date', 'report_time'].forEach(function (id) {
            document.getElementById(id).addEventListener('change', s1BackfillSync);
        });
        s1BackfillSync();
        await lists;
        await WccEquipPicker.loadTeamMembers('ticket.escalation', 'escalated_to', 'none');

        toggleStage1Buttons();
    };

    /* Naming somebody to escalate to and finishing the job yourself are different intentions,
       so only one button is live at a time - the same rule takeover.php uses. */
    function toggleStage1Buttons() {
        const val = document.getElementById('escalated_to').value;
        const escalating = (val && val !== 'None');
        document.getElementById('btnFinish').disabled = escalating;
        document.getElementById('btnEscalate').disabled = !escalating;
    }

    /* OP-96: the parts picked, with their quantities; the stock id rides on the list's option. Typed text consumes nothing. */
    const s1Parts = WccPartRows.init({ input: 'parts_used', list: 'parts_list', rows: 'partRows' });

    async function submitStage1(actionType) {
        s1Parts.flush();   /* a whole name left in the box is a pick */
        const partsNote = s1Parts.note();

        const payload = {
            equip_id:      document.getElementById('equip_id').value,
            report_date:   document.getElementById('report_date').value,
            report_time:   document.getElementById('report_time').value,
            priority:      document.getElementById('priority').value,
            event_class:   document.getElementById('event_class').value,
            announced_by:  document.getElementById('announced_by').value,
            pic:           document.getElementById('pic').value,
            fault_desc:    document.getElementById('fault_desc').value,
            /* the picker shows m/d/Y H:i and keeps the ISO value in data-iso (as takeover.php sends it) */
            action_start:  (document.getElementById('action_start').dataset.iso || document.getElementById('action_start').value).replace('T', ' ') + ':00',
            action_end:    (document.getElementById('action_end').dataset.iso || document.getElementById('action_end').value).replace('T', ' ') + ':00',
            fault_type:    document.getElementById('fault_type').value,
            root_cause:    document.getElementById('root_cause').value,
            action_taken:  document.getElementById('action_taken').value,
            parts_used:    partsNote || 'None',
            parts_note:    partsNote,
            escalated_to:  document.getElementById('escalated_to').value || 'None',
            action_type:   actionType,
            parts_consumed_data: s1Parts.lines()
        };
        if (s1BackfillNeeded()) {
            payload.backfill_mode = s1BackfillMode();
            payload.backfill_reason = String(document.getElementById('backfill_reason').value || '').trim();
        }

        const vErr = (typeof t === 'function' ? t('common.validation_error') : 'Validation Error');
        if (!payload.equip_id) {
            openWccAlert(vErr, typeof t === 'function' ? t('ticket.select_equipment') : 'Please search and select an Equipment!');
            return;
        }
        if (!payload.fault_desc || !payload.pic || !payload.fault_type || !payload.root_cause || !payload.action_taken) {
            openWccAlert(vErr, typeof t === 'function' ? t('ticket.missing_fields') : 'Fill all required fields!');
            return;
        }
        /* Checked here so the reporter is told immediately; checked again on the server,
           which is the one that decides. */
        if (new Date(payload.action_end) < new Date(payload.action_start)) {
            openWccAlert(vErr, typeof t === 'function' ? t('ticket.times_backwards') : 'The job cannot end before it started.');
            return;
        }
        if (s1BackfillNeeded()) {
            s1BackfillSync();
            if (!payload.backfill_mode) {
                openWccAlert(vErr, t('ticket.backfill.choose', { start: s1StartIso().replace('T', ' '), reported: s1ReportIso().replace('T', ' ') }));
                return;
            }
            if (!payload.backfill_reason) {
                openWccAlert(vErr, t('ticket.backfill.reason_required', { max: 200 }));
                return;
            }
        }

        const btnFinish = document.getElementById('btnFinish');
        const btnEscalate = document.getElementById('btnEscalate');
        const finishLabel = btnFinish.innerText, escalateLabel = btnEscalate.innerText;
        btnFinish.disabled = true; btnEscalate.disabled = true;
        const busy = (typeof t === 'function' ? t('ticket.processing') : 'Processing… ⏳');
        if (actionType === 'escalate') { btnEscalate.innerText = busy; } else { btnFinish.innerText = busy; }

        try {
            const response = await fetch('/api/submit_stage1.php', {
                method: 'POST', headers: wccJsonHeaders(), body: JSON.stringify(wccWithCsrf(payload))
            });
            const result = await response.json();
            if (result.status === 'success') {
                const msg = result.message + ' (' + result.ticket_id + ')';
                if (typeof showToast === 'function') { showToast(msg, 'success'); }
                openWccAlert(typeof t === 'function' ? t('common.success') : 'Success', msg,
                             actionType === 'escalate' ? '/_maint/active_tickets.php' : '/_rpt/history.php');
            } else {
                const errMsg = result.message || (typeof t === 'function' ? t('ticket.could_not_create') : 'Could not create ticket. Please try again.');
                if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
                openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
                btnFinish.innerText = finishLabel; btnEscalate.innerText = escalateLabel;
                toggleStage1Buttons();
            }
        } catch (e) {
            const errMsg = (typeof t === 'function' ? t('common.error') : 'Error') + ': ' + e.message;
            if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
            openWccAlert(typeof t === 'function' ? t('common.error') : 'Error', errMsg);
            btnFinish.innerText = finishLabel; btnEscalate.innerText = escalateLabel;
            toggleStage1Buttons();
        }
    }
</script>
</body>
</html>
