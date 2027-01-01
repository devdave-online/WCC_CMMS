<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('takeover_tickets');
/* DR-10 (David 2026-12-06): no "Save and put on hold" here. A ticket is put on hold from the Active Tickets hub, which has
   its own dialog for the reason and the explanation. The endpoint still takes a hold from the phone's take-over. */

if (!isset($_GET['id'])) { header("Location: ../index.php"); exit; }
$ticket_id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/kpi.php';
require_once __DIR__ . '/../inc/ticket_workflow.php';
require_once __DIR__ . '/../inc/techident.php';            /* people by name, not badge */
require_once __DIR__ . '/../inc/parts_rules.php';          /* wcc_parts_pickable() */
require_once __DIR__ . '/../inc/ticket_report_floor.php';  /* work cannot start before the report */
require_once __DIR__ . '/../inc/version.php';              /* wcc_asset() for this page's stylesheet */
require_once __DIR__ . '/../inc/ticket_timeline.php';      /* what was done before (OP-107), WCC_FAULT_TYPES */
require_once __DIR__ . '/../inc/ticket_draft.php';         /* DR-12: what this person had typed */
$pdo = get_wcc_db_connection();

/* Where Finish leads depends on the site's workflow, so the button has to say which. The
   server decides this; the label merely reports it. */
$wf_signoff = wcc_ticket_requires_signoff($pdo);

try {
    $stmt = $pdo->prepare("SELECT t.*, e.asset_uuid, e.equip_name FROM active_tickets t LEFT JOIN equipment e ON t.equip_id = e.equip_id WHERE t.ticket_id = ?");
    $stmt->execute([$ticket_id]);
    $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
    if(!$ticket) { die(__('ticket.not_found_die')); }

    // Fetch parts for silent searchbox
    $all_parts = wcc_parts_pickable($pdo);

    /* The latest entry that recorded work (a hold marker records none). "Resume Job" and a takeover after an
       escalation used to open with every field empty, so whatever was found before had to be typed again
       (UX walkthrough, 2026-10-15). Its fault type, root cause and action are offered as a starting point.
       Parts are NOT carried over: a part picked from stock is consumed on submit, and carrying the pick over
       would consume it a second time. Escalation and times are this visit's own. */
    $prev_action = null;
    $stPrev = $pdo->prepare('SELECT * FROM ticket_actions WHERE ticket_id = ? ORDER BY action_id DESC');
    $stPrev->execute([$ticket_id]);
    $earlier = $stPrev->fetchAll(PDO::FETCH_ASSOC);   /* OP-107: all of them are shown above the form */
    foreach ($earlier as $a) {
        if (!wcc_kpi_is_hold_marker($a)) { $prev_action = $a; break; }
    }
} catch (PDOException $e) { wcc_user_error(__('error.load.takeover'), $e->getMessage()); }

/* A closed or voided ticket takes no more work - the endpoint refuses it - so the page says so instead of
   offering a form whose every submit would fail (UX walkthrough, 2026-10-15). */
$ticket_status = strtoupper(trim((string)($ticket['status'] ?? '')));
$ticket_done = in_array($ticket_status, ['CLOSED', 'VOIDED'], true);

/* Qualification checks (People & Competence), David 2026-10-30 (OP-96): the form stays open with the warning, as the
   server treats it - the work can be recorded, and it is logged and the supervisors told when it is. A supervisor's grant
   is shown above the form too. Opening the form stops nobody and records nothing yet, so a block counts as a warning here
   (no 'refused' row, no 'was stopped' bell). Not run for a closed ticket. */
require_once __DIR__ . '/../inc/pcm_gate.php';
$gateCheck = ['verdict' => 'ok'];
if (!$ticket_done) {
    $gateCheck = pcm_gate_check($pdo, (int)$_SESSION['user_id'], ['equip_id' => (int)$ticket['equip_id']]);
    if ($gateCheck['verdict'] !== 'ok') {
        pcm_gate_note($pdo, (int)$_SESSION['user_id'], ['verdict' => $gateCheck['verdict'] === 'block' ? 'warn' : $gateCheck['verdict']] + $gateCheck, 'ticket.takeover', (string)$ticket_id);
    }
}

/* The default start of the work window may not lie before the report (the endpoint refuses it). */
$report_ts = wcc_ticket_reported_ts($ticket['report_date'] ?? null, $ticket['report_time'] ?? null);
$takeover_cfg = [
    'signoff'        => $wf_signoff,
    'reported'       => $report_ts === null ? null : date('Y-m-d\TH:i', $report_ts),
    'reported_label' => wcc_ticket_reported_label($ticket['report_date'] ?? null, $ticket['report_time'] ?? null),
];

$prefill = ['fault_type' => '', 'root_cause' => '', 'action_taken' => ''];
$prefill_note = '';
if ($prev_action !== null && !$ticket_done) {
    foreach ($prefill as $k => $_) { $prefill[$k] = trim((string)($prev_action[$k] ?? '')); }
    $prevStart = strtotime((string)($prev_action['action_start'] ?? ''));
    $prefill_note = __('ticket.prefill_note', [
        'name' => wcc_resolve_badge_to_name((string)($prev_action['tech_name'] ?? '')),
        'when' => $prevStart ? wcc_date('d M Y, H:i', $prevStart) : __('common.unknown'),
    ]);
}
$fault_types = WCC_FAULT_TYPES;

/* DR-12: this person's draft. The form works without it, so a failure here is logged and no more. */
$draft = null;
if (!$ticket_done) {
    try {
        $draft = wcc_ticket_draft_load($pdo, (int)($_SESSION['user_id'] ?? 0), (string)$ticket['ticket_id']);
    } catch (PDOException $e) {
        error_log('[WCC takeover] draft of ' . $ticket['ticket_id'] . ': ' . $e->getMessage());
    }
}
?>

<?php
$page_title = __('ticket.takeover_title');
$extra_css = [wcc_asset('/css/ticket-forms.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>

<div class="form-container">
    <div class="page-header"><h1><?= __e('ticket.takeover_title') ?></h1><a href="/_maint/active_tickets.php" class="nav-btn">🔙 <?= __e('btn.cancel') ?></a></div>
    <div class="ticket-info">
        <div><span><?= __e('ticket.id_label') ?></span> <?= htmlspecialchars((string)$ticket['ticket_id']) ?></div>
        <?php
        $eq_display = (string)$ticket['equip_id'];
        if (!empty($ticket['asset_uuid'])) {
            $eq_display = $ticket['asset_uuid'] . ' - ' . $ticket['equip_name'];
        } elseif (!empty($ticket['equip_name'])) {
            $eq_display = (string)$ticket['equip_name'];
        }
        ?>
        <div><span><?= __e('ticket.equipment_label') ?></span> <?= htmlspecialchars($eq_display) ?></div>

        <?php
        $report_dt = __('common.unknown');
        if (!empty($ticket['report_date'])) {
            $report_dt = wcc_date('d M Y', strtotime((string)$ticket['report_date']));
            if (!empty($ticket['report_time'])) {
                $report_dt .= ', ' . $ticket['report_time'];
            }
        }
        ?>
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:5px; font-size: 0.95em; color: var(--text-secondary);">
            <span><?= __e('ticket.form_date_label') ?></span> <strong data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= htmlspecialchars((string)($report_dt), ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <?php
        $pri = strtolower($ticket['priority'] ?? 'low');

        // Priority map with emojis and colors. Labels unescaped here: they are escaped once, where printed.
        $pri_map = [
            'critical' => ['icon' => '🔴', 'color' => 'var(--danger)', 'label' => __('ticket.priority_critical')],
            'high'     => ['icon' => '🟠', 'color' => 'var(--warning)', 'label' => __('ticket.priority_high')],
            'normal'   => ['icon' => '🔵', 'color' => 'var(--info)',    'label' => __('ticket.priority_normal')],
            'low'      => ['icon' => '🟢', 'color' => 'var(--success)', 'label' => __('ticket.priority_low')]
        ];

        $pri_info = $pri_map[$pri] ?? $pri_map['low'];

        // Event class fully spelled out, in the reader's language
        $event_key = (string)($ticket['event_class'] ?? 'failure');
        $event_label = __('ticket.event_class.' . $event_key);
        if ($event_label === 'ticket.event_class.' . $event_key) {
            $event_label = WCC_EVENT_CLASSES[$event_key] ?? strtoupper($event_key);
        }
        ?>
        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:5px; display:flex; gap:10px; align-items:center;">
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:5px; font-size:0.9em; font-weight:600; text-transform:uppercase; color: <?= htmlspecialchars((string)($pri_info['color']), ENT_QUOTES, 'UTF-8') ?>;">
                <?= htmlspecialchars((string)($pri_info['icon']), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($pri_info['label']), ENT_QUOTES, 'UTF-8') ?>
            </div>
            <span data-cn="<?= WCC_CN ?>" data-css="padding:2px 8px; border-radius:12px; font-size:0.8em; font-weight:700; background:rgba(255,255,255,0.1); color:var(--text-secondary);">
                <?= htmlspecialchars($event_label) ?>
            </span>
        </div>

        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; color:var(--danger); font-weight:600; font-size: 1.1em;"><?= __e('ticket.issue_label') ?> <?= htmlspecialchars((string)$ticket['fault_desc']) ?></div>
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
    <input type="hidden" id="ticket_id" value="<?= htmlspecialchars((string)$ticket['ticket_id']) ?>">
    <?= pcm_gate_notice_html($gateCheck) ?>
    <?= wcc_ticket_earlier_html($earlier, $ticket_status) ?>

    <label for="tech_name"><?= __e('ticket.taken_over_by') ?></label>
    <input type="text" id="tech_name" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly>

    <div class="grid-2">
        <div><label for="action_start"><?= __e('ticket.start_time') ?></label><input type="datetime-local" id="action_start" required></div>
        <div><label for="action_end"><?= __e('ticket.end_time') ?></label><input type="datetime-local" id="action_end" required></div>
    </div>

    <?php /* OP-71: a start before the report is kept - with the report time corrected, or as a backfill - and a reason */ ?>
    <fieldset class="tf-backfill" id="backfillBox" hidden>
        <legend><?= __e('ticket.backfill.form_title', ['reported' => (string)($takeover_cfg['reported_label'] ?? '')]) ?></legend>
        <label class="tf-radio"><input type="radio" name="backfill_mode" value="correct_report"> <?= __e('ticket.backfill.opt_correct') ?></label>
        <label class="tf-radio"><input type="radio" name="backfill_mode" value="backfill"> <?= __e('ticket.backfill.opt_backfill') ?></label>
        <label for="backfill_reason"><?= __e('ticket.backfill.reason_label') ?></label>
        <input type="text" id="backfill_reason" maxlength="200" autocomplete="off">
    </fieldset>

    <?php if ($prefill_note !== ''): ?>
    <p class="tf-hint tf-hint-prefill" id="prefillNote"><?= htmlspecialchars($prefill_note, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>

    <div class="grid-2">
        <div>
            <label for="fault_type"><?= __e('ticket.fault_type') ?></label>
            <select id="fault_type" required>
                <option value="">-- <?= __e('common.select') ?> --</option>
                <?php foreach ($fault_types as $ftValue => $ftKey): ?>
                <option value="<?= htmlspecialchars($ftValue, ENT_QUOTES, 'UTF-8') ?>"<?= $prefill['fault_type'] === $ftValue ? ' selected' : '' ?>><?= __e($ftKey) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="escalated_to"><?= __e('ticket.escalate_to') ?></label>
            <select id="escalated_to" data-cn="<?= WCC_CN ?>" data-on-change="toggleTakeoverButtons()">
                <option value="None"><?= __e('common.loading') ?></option>
            </select>
        </div>
    </div>

    <label for="root_cause"><?= __e('ticket.root_cause') ?>:</label>
    <input type="text" id="root_cause" required placeholder="<?= __e('ticket.why_broke') ?>" value="<?= htmlspecialchars((string)$prefill['root_cause'], ENT_QUOTES, 'UTF-8') ?>">

    <label for="action_taken"><?= __e('ticket.action_taken') ?>:</label>
    <textarea id="action_taken" rows="2" required placeholder="<?= __e('ticket.what_done') ?>"><?= htmlspecialchars((string)$prefill['action_taken'], ENT_QUOTES, 'UTF-8') ?></textarea>

    <label for="parts_used"><?= __e('ticket.parts_used') ?> (<?= __e('common.optional') ?>):</label>
    <input type="text" id="parts_used" list="parts_list" autocomplete="off" placeholder="<?= __e('ticket.parts_search') ?>" aria-describedby="partsHint">
    <?php /* name and part number only; the stock id the consumption needs rides on the option, not in the text (2026-10-15) */ ?>
    <datalist id="parts_list">
        <?php foreach($all_parts as $p): ?>
            <option value="<?= htmlspecialchars((string)$p['part_name'] . ' (' . (string)$p['internal_code'] . ')', ENT_QUOTES, 'UTF-8') ?>" data-part-id="<?= (int)$p['part_id'] ?>" data-stock="<?= (int)$p['stock_level'] ?>"></option>
        <?php endforeach; ?>
    </datalist>
    <?php /* OP-96: each pick is a row with its quantity (js/wcc-part-rows.js) */ ?>
    <ul class="tf-part-rows" id="partRows"></ul>
    <p class="tf-hint" id="partsHint"><?= __e('ticket.parts_hint') ?></p>

    <div class="tf-draft" id="toDraft" data-ticket="<?= htmlspecialchars((string)$ticket['ticket_id'], ENT_QUOTES, 'UTF-8') ?>" data-saved-at="<?= htmlspecialchars((string)($draft['saved_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-draft="<?= $draft !== null ? htmlspecialchars((string)json_encode($draft['draft'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') : '' ?>">
        <span id="toDraftSaid" role="status"><?= __e('wo.takeover.draft_hint') ?></span>
        <button type="button" class="pill-btn" id="toDraftDiscard" hidden><?= __e('wo.takeover.draft_discard') ?></button>
    </div>

    <div class="btn-group" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">
        <button id="btnEscalate" class="btn-escalate" disabled title="<?= __e('ticket.escalate_hint_choose') ?>" aria-describedby="takeoverBtnHint" data-cn="<?= WCC_CN ?>" data-on-click="submitTakeover('escalate')"><?= __e('ticket.escalate') ?></button>
        <button id="btnFinish" class="btn-finish" aria-describedby="takeoverBtnHint" data-cn="<?= WCC_CN ?>" data-on-click="submitTakeover('finish')">
            <?= __e($wf_signoff ? 'ticket.finish_job' : 'ticket.finish_archive') ?>
        </button>
    </div>
    <p class="tf-hint" id="takeoverBtnHint" aria-live="polite"><?= __e('ticket.escalate_hint_choose') ?></p>
</div>


<script type="application/json" id="takeoverCfg" nonce="<?= WCC_CN ?>"><?= json_encode($takeover_cfg, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<script src="<?= htmlspecialchars(wcc_asset('/js/wcc-part-rows.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>"></script>
<script src="<?= htmlspecialchars(wcc_asset('/js/takeover-draft.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>"></script>
<script nonce="<?= WCC_CN ?>">
    /* What the server decided: whether a finished job still waits for a supervisor, and when the ticket was
       reported (the earliest start the endpoint accepts, minute precision, local wall time). */
    const TO_CFG = JSON.parse(document.getElementById('takeoverCfg').textContent || '{}');

    /* t() arrives in a deferred script and this one runs first, so every lookup goes through here; a missing
       dictionary shows the key rather than a hard-coded English sentence. */
    function toT(key, vars) { return (typeof t === 'function') ? t(key, vars) : key; }

    /* Captured before anything disables the buttons, so a failed submit restores the labels this
       workflow actually uses rather than the three-pass one. */
    const WCC_FINISH_LABEL = document.getElementById('btnFinish').innerText.trim();
    const TO_ESCALATE_LABEL = document.getElementById('btnEscalate').innerText.trim();


    /* A datetime-local value (YYYY-MM-DDTHH:MM) for a moment, in the browser's local time. */
    function toLocalIso(d) {
        const z = new Date(d.getTime() - d.getTimezoneOffset() * 60000);
        return z.toISOString().slice(0, 16);
    }

    /* The default work window: the last ten minutes, but never starting before the ticket was reported - a
       start of 09:10 on a ticket reported at 09:17 was stored as overtaken before it was reported (2026-10-15).
       Pure, so it can be checked with a fixed clock. */
    function takeoverDefaults(nowMs, reportedIso) {
        let start = toLocalIso(new Date(nowMs - 10 * 60000));
        let end = toLocalIso(new Date(nowMs));
        if (reportedIso && start < reportedIso) { start = reportedIso; }
        if (end < start) { end = start; }
        return { start: start, end: end };
    }

    const TO_DEFAULTS = takeoverDefaults(Date.now(), TO_CFG.reported || null);
    document.getElementById('action_start').value = TO_DEFAULTS.start;
    document.getElementById('action_end').value = TO_DEFAULTS.end;

    let timeChanged = false;
    /* OP-71: the choice appears only while the start lies before the report */
    function toBackfillNeeded() { return !!TO_CFG.reported && toFieldIso('action_start') < TO_CFG.reported; }
    function toBackfillSync() { document.getElementById('backfillBox').hidden = !toBackfillNeeded(); }
    function toBackfillMode() {
        const r = document.querySelector('input[name="backfill_mode"]:checked');
        return r ? r.value : '';
    }
    document.getElementById('action_start').addEventListener('change', () => { timeChanged = true; toBackfillSync(); });
    document.getElementById('action_end').addEventListener('change', () => { timeChanged = true; });

    /* The field's value as datetime-local text. The page-wide picker (js/wcc-ui.js) SHOWS m/d/Y H:i and keeps
       the ISO value in data-iso; without the picker the value already is ISO. */
    function toFieldIso(id) {
        const el = document.getElementById(id);
        return String((el.dataset && el.dataset.iso) || el.value || '').trim();
    }

    /* A field's name as the form shows it, without the trailing colon. */
    function toLabelOf(id) {
        const l = document.querySelector('label[for="' + id + '"]');
        return l ? String(l.textContent).replace(/[\s:\uFF1A]+$/, '').trim() : id;
    }

    /* Everything wrong with the form, required fields first and all of them by name, then the times.
       Null when it can be sent. Runs BEFORE the time warning: the warning used to come first, and the
       "missing fields" alert that followed it flashed for half a second and was gone (2026-10-15). */
    function takeoverProblems(actionType) {
        const need = ['fault_type', 'root_cause', 'action_taken'];
        if (actionType === 'escalate') { need.push('escalated_to'); }
        const missing = need.filter(function (id) {
            const v = String(document.getElementById(id).value || '').trim();
            return v === '' || (id === 'escalated_to' && v === 'None');
        });
        if (missing.length) {
            return { ids: missing, message: toT('ticket.missing_fields_named', { fields: missing.map(toLabelOf).join(', ') }) };
        }
        const s = toFieldIso('action_start');
        const e = toFieldIso('action_end');
        const iso = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/;
        if (!iso.test(s) || !iso.test(e)) { return { ids: ['action_start', 'action_end'], message: toT('ticket.times_unreadable') }; }
        if (e < s) { return { ids: ['action_start', 'action_end'], message: toT('ticket.times_backwards') }; }
        if (TO_CFG.reported && s < TO_CFG.reported) {
            if (toBackfillMode() === '') {
                return { ids: ['backfillBox'], message: toT('ticket.backfill.choose', { start: s.replace('T', ' '), reported: TO_CFG.reported_label || TO_CFG.reported }) };
            }
            if (String(document.getElementById('backfill_reason').value || '').trim() === '') {
                return { ids: ['backfill_reason'], message: toT('ticket.backfill.reason_required', { max: 200 }) };
            }
        }
        return null;
    }

    /* Mark exactly these fields; each mark goes as soon as that field is edited. */
    function toMark(ids) {
        document.querySelectorAll('.tf-invalid').forEach(function (el) { el.classList.remove('tf-invalid'); el.removeAttribute('aria-invalid'); });
        ids.forEach(function (id) {
            const el = document.getElementById(id);
            if (el) { el.classList.add('tf-invalid'); el.setAttribute('aria-invalid', 'true'); }
        });
    }
    ['fault_type', 'root_cause', 'action_taken', 'escalated_to', 'action_start', 'action_end'].forEach(function (id) {
        const el = document.getElementById(id);
        const clear = function () { el.classList.remove('tf-invalid'); el.removeAttribute('aria-invalid'); };
        el.addEventListener('input', clear);
        el.addEventListener('change', clear);
    });

    /* js/modals.js hides its dialog 300 ms after a confirm's callback has started, and that late hide also took
       down any alert opened in the meantime. An alert that follows a confirm waits the hide out, so it stays
       until the person presses OK. */
    let toConfirmedAt = 0;
    function toAlert(title, msg, url) {
        const show = function () {
            if (typeof openWccAlert === 'function') { openWccAlert(title, msg, url || null); }
            else { window.alert(msg); if (url) { window.location.href = url; } }
        };
        const wait = 350 - (Date.now() - toConfirmedAt);
        if (wait > 0) { setTimeout(show, wait); } else { show(); }
    }

    function submitTakeover(actionType) {
        const problem = takeoverProblems(actionType);
        if (problem) {
            toMark(problem.ids);
            toAlert(toT('common.validation_error'), problem.message);
            return;
        }
        toMark([]);
        toProceed(actionType);
    }

    function toProceed(actionType) {
        if (!timeChanged) {
            const mins = Math.round((new Date(toFieldIso('action_end')) - new Date(toFieldIso('action_start'))) / 60000);
            let msg = toT('ticket.time_unchanged_warning', { n: isNaN(mins) ? 0 : mins });
            if (actionType === 'finish' && !TO_CFG.signoff) {
                msg += '\n\n' + toT('ticket.finish_archives_now');
            }
            /* the warning counts as seen only when it is answered "Yes" - set before the dialog, a Cancel left the next
               press to submit unwarned (2026-10-28) */
            const go = function () { timeChanged = true; toConfirmedAt = Date.now(); sendTakeover(actionType); };
            if (typeof openWccConfirm === 'function') {
                openWccConfirm(msg, go, toT('ticket.yes_submit'));
            } else if (window.confirm(msg)) {
                timeChanged = true;
                sendTakeover(actionType);
            }
            return;
        }
        sendTakeover(actionType);
    }

    /* OP-96: the parts picked, with their quantities; the stock id rides on the list's option. Free text consumes nothing. */
    const toParts = WccPartRows.init({ input: 'parts_used', list: 'parts_list', rows: 'partRows' });

    /* DR-12: the draft. Put back once the page is ready, when the texts are there, and before the date picker takes over the two
       time fields (its listener comes later). The times are kept only if the person set them: untouched, they are the last
       ten minutes again. The person it is passed on to waits for the list of people (window.onload). */
    let toDraft = null;
    let toDraftPerson = '';
    const TO_DRAFT_FIELDS = ['backfill_reason', 'fault_type', 'root_cause', 'action_taken'];
    function toDraftCollect() {
        const d = { times: timeChanged, action_start: toFieldIso('action_start').slice(0, 16), action_end: toFieldIso('action_end').slice(0, 16),
                    backfill_mode: toBackfillMode(), escalated_to: toDraftPerson || document.getElementById('escalated_to').value,
                    parts: toParts.lines().map((l) => ({ id: l.part_id, qty: l.qty })), parts_note: toParts.note() };
        TO_DRAFT_FIELDS.forEach((id) => { d[id] = document.getElementById(id).value; });
        return d;
    }
    function toDraftApply(d) {
        TO_DRAFT_FIELDS.forEach((id) => { document.getElementById(id).value = d[id]; });
        if (d.times) {
            document.getElementById('action_start').value = d.action_start;
            document.getElementById('action_end').value = d.action_end;
            timeChanged = true;
        }
        document.querySelectorAll('input[name="backfill_mode"]').forEach((r) => { r.checked = r.value === d.backfill_mode; });
        toBackfillSync();
        d.parts.forEach((p) => toParts.put(p.id, p.qty));
        document.getElementById('parts_used').value = d.parts_note;
        toDraftPerson = d.escalated_to;
    }
    document.addEventListener('DOMContentLoaded', () => { toDraft = WccTakeoverDraft.init({ collect: toDraftCollect, apply: toDraftApply }); });

    async function sendTakeover(actionType) {
        const escalatedValue = String(document.getElementById('escalated_to').value || '').trim();
        toParts.flush();   /* a whole name left in the box is a pick */
        const partsNote = toParts.note();

        const payload = {
            ticket_id: document.getElementById('ticket_id').value,
            tech_name: document.getElementById('tech_name').value,
            action_start: toFieldIso('action_start').replace('T', ' ') + ':00',
            action_end: toFieldIso('action_end').replace('T', ' ') + ':00',
            fault_type: document.getElementById('fault_type').value,
            root_cause: document.getElementById('root_cause').value,
            action_taken: document.getElementById('action_taken').value,
            parts_used: partsNote || 'None',
            parts_note: partsNote,
            escalated_to: escalatedValue || 'None',
            action_type: actionType,
            parts_consumed_data: toParts.lines()
        };

        if (toBackfillNeeded()) {
            payload.backfill_mode = toBackfillMode();
            payload.backfill_reason = String(document.getElementById('backfill_reason').value || '').trim();
        }

        // Lock BOTH buttons to prevent double submission
        const btnEscalate = document.getElementById('btnEscalate');
        const btnFinish = document.getElementById('btnFinish');
        btnEscalate.disabled = true;
        btnFinish.disabled = true;
        if (actionType === 'escalate') { btnEscalate.innerText = toT('ticket.escalating'); }
        else { btnFinish.innerText = toT('ticket.saving'); }

        const restore = function () {
            btnEscalate.innerText = TO_ESCALATE_LABEL;
            btnFinish.innerText = WCC_FINISH_LABEL;

            toggleTakeoverButtons();
            toDraft?.resume();
        };

        try {
            await toDraft?.stop();   /* the draft may be missing (its script did not load): the form is sent all the same */
            const response = await fetch('/api/submit_takeover.php', { method: 'POST', headers: wccJsonHeaders(), body: JSON.stringify(wccWithCsrf(payload)) });
            const result = await response.json();
            if (result.status === 'success') {
                const msg = (result.message || toT('ticket.action_logged')) + (result.parts_notice ? '\n' + result.parts_notice : '');
                if (typeof showToast === 'function') { showToast(msg, 'success'); }
                toAlert(toT('common.success'), msg, 'active_tickets.php');
            } else {
                const errMsg = result.message || toT('ticket.could_not_takeover');
                if (Array.isArray(result.missing)) { toMark(result.missing); }
                if (result.code === 'before_previous_close') { toMark(['action_start']); }
                else if (result.code === 'backfill_mode_required') { toBackfillSync(); toMark(['backfillBox']); }
                else if (result.code === 'backfill_reason_required') { toBackfillSync(); toMark(['backfill_reason']); }
                if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
                toAlert(toT('common.error'), errMsg);
                restore();
            }
        } catch (error) {
            const errMsg = toT('common.error') + ': ' + error.message;
            if (typeof showToast === 'function') { showToast(errMsg, 'error'); }
            toAlert(toT('common.error'), errMsg);
            restore();
        }
    }

    window.onload = async function() {
        await loadTeamMembers('ticket.escalation', 'escalated_to');
        const person = document.getElementById('escalated_to');
        if (toDraftPerson && Array.from(person.options).some((o) => o.value === toDraftPerson)) { person.value = toDraftPerson; }
        toDraftPerson = '';
        toggleTakeoverButtons();
    };

    /* One of the two is always disabled, and the line under them says why (2026-10-15: Save & Escalate
       looked dead with no reason given). */
    function toggleTakeoverButtons() {
        const val = document.getElementById('escalated_to').value;
        const btnFinish = document.getElementById('btnFinish');
        const btnEscalate = document.getElementById('btnEscalate');
        const escalating = !!val && val !== 'None';
        btnFinish.disabled = escalating;
        btnEscalate.disabled = !escalating;

        const why = escalating ? toT('ticket.finish_hint_escalating') : toT('ticket.escalate_hint_choose');
        document.getElementById('takeoverBtnHint').textContent = why;
        (escalating ? btnFinish : btnEscalate).setAttribute('title', why);
        (escalating ? btnEscalate : btnFinish).removeAttribute('title');
    }

    async function loadTeamMembers(role, elementId) {
        try {
            const response = await fetch('/api/get_team.php?audience=' + encodeURIComponent(role));
            const result = await response.json();
            const dropdown = document.getElementById(elementId);
            while (dropdown.firstChild) { dropdown.removeChild(dropdown.firstChild); }
            const first = document.createElement('option');
            first.value = 'None';
            first.textContent = toT('ticket.no_escalation');
            dropdown.appendChild(first);
            (result.data || []).forEach(m => {
                let opt = document.createElement('option');
                opt.value = m.badge_number || m.full_name;
                opt.textContent = m.full_name;
                dropdown.appendChild(opt);
            });
        } catch (e) { console.error('Team load error', e); }
    }
</script>
</body>
</html>
