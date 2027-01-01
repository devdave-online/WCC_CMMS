<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/version.php';   /* wcc_asset() */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
/* OP-97 C (David 2026-11-04): a supervisor closes and reassigns orders; until now one could not open an order at all */
if (!can('supervise_work_orders')) {   /* the same rule as wcc_wo_can_open(), which every link here asks */
    require_perm('manage_work_orders');
}
$wo_manages = can('manage_work_orders');
$wo_supervises = can('supervise_work_orders');

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/partslist.php';
require_once __DIR__ . '/../inc/parts_rules.php';   /* wcc_parts_pickable() */
require_once __DIR__ . '/../inc/parts_consume.php'; /* what a completed order takes off the shelf */
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/workorders.php';
require_once __DIR__ . '/../inc/wo_times.php';      /* each step's time, the order's clock */
require_once __DIR__ . '/../inc/action_window.php';
require_once __DIR__ . '/../inc/private_dir.php';   /* the checklist photo folder: deny-all, read through /_maint/wo_photo.php */
$pdo = get_wcc_db_connection();

/* F022: the technician may state when the job really ran, instead of when the
   buttons were pressed. Such times are stored with work_orders.time_source = 'entered' and audit-logged. */
const WCC_WO_RETRO_MAX_AGE_DAYS = 30;   /* retro logging is for work recorded late, not for back-filling history:
                                           a month covers a forgotten shift or a weekend, and keeps an entered
                                           window out of periods whose figures have already been reported */
const WCC_WO_RETRO_LEAD_DAYS    = 7;    /* work may start a little before the order was due (a PM done early in
                                           its week), never weeks before it existed - that is a typed date wrong */

/**
 * The stated window, or why it is refused. Refused, never clamped - a clamp files a wrong time as a right one.
 *   - only when the order is being COMPLETED (an end time means nothing on a status change);
 *   - both readable, end not before start, neither in the future: wcc_action_window(), the rule every ticket
 *     door uses;
 *   - start not more than WCC_WO_RETRO_MAX_AGE_DAYS ago;
 *   - start not more than WCC_WO_RETRO_LEAD_DAYS before the order's anchor: the earliest of its scheduled day,
 *     the moment Start was pressed (started_at) and now. work_orders has no creation stamp, so these are the
 *     only evidence of when the order existed; a PM done early anchors on its own Start.
 * @param array<string, mixed> $wo
 * @return array{ok:true, start:string, end:string}|array{ok:false, error:string}
 */
function wcc_wo_retro_window(array $wo, string $newStatus, $start, $end): array
{
    if ($newStatus !== 'Completed') {
        return ['ok' => false, 'error' => __('wo.takeover.retro_only_complete')];
    }
    $w = wcc_action_window($start, $end);
    if (!$w['ok'] || $w['start'] === null || $w['end'] === null) {
        return ['ok' => false, 'error' => __(wcc_action_window_message_key((string)$w['error']))];
    }
    $s = (int)strtotime((string)$w['start']);
    if ($s < time() - WCC_WO_RETRO_MAX_AGE_DAYS * 86400) {
        return ['ok' => false, 'error' => __('wo.takeover.retro_too_old', ['days' => (string)WCC_WO_RETRO_MAX_AGE_DAYS])];
    }
    $anchor = time();
    foreach ([(string)($wo['scheduled_date'] ?? ''), (string)($wo['started_at'] ?? '')] as $evidence) {
        $t = $evidence !== '' && strncmp($evidence, '0000-00-00', 10) !== 0 ? strtotime($evidence) : false;
        if ($t !== false && $t > 0) { $anchor = min($anchor, $t); }
    }
    if ($s < $anchor - WCC_WO_RETRO_LEAD_DAYS * 86400) {
        return ['ok' => false, 'error' => __('wo.takeover.retro_before_order', ['days' => (string)WCC_WO_RETRO_LEAD_DAYS, 'date' => date('Y-m-d', $anchor)])];
    }
    return ['ok' => true, 'start' => $w['start'], 'end' => $w['end']];
}

$wo_id = isset($_GET['wo_id']) ? (int)$_GET['wo_id'] : 0;

try {
    
    // Fetch WO Data
    $stmt = $pdo->prepare("
        SELECT w.*, e.equip_name as equipment_name, COALESCE(NULLIF(u.full_name, ''), u.username) AS assigned_user 
        FROM work_orders w
        LEFT JOIN equipment e ON w.equipment_id = e.equip_id
        LEFT JOIN users u ON w.assigned_to = u.user_id
        WHERE w.wo_id = ?
    ");
    $stmt->execute([$wo_id]);
    $wo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$wo) {
        die(__('wo.not_found'));
    }

    // Decode Required Parts
    // Shape-tolerant: a work order that was already completed once stores objects
    // here, and intval() on those raises a notice this app turns into a fatal.
    $planned_qty = array_column(wcc_parts_list_decode($wo['parts_list'] ?? null), 'qty', 'part_id');   /* OP-106: a plan can ask for more than one */
    $required_parts_ids = array_keys($planned_qty);
    $required_parts = [];
    if (!empty($required_parts_ids)) {
        $in_clause = implode(',', array_map('intval', $required_parts_ids));
        $parts_stmt = $pdo->query("SELECT part_id, part_name, internal_code FROM inventory_parts WHERE part_id IN ($in_clause)");
        $required_parts = $parts_stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // All inventory parts for dynamic search (allow adding used parts at takeover time)
    // Note: slider min set to 1 (practical for real breakdowns), warning shown if going under min_threshold
    $all_parts = wcc_parts_pickable($pdo);

    // PM Checklists Logic
    $checklist_data = json_decode($wo['checklist_data'] ?? '[]', true);
    if (!is_array($checklist_data)) { $checklist_data = []; }
    $total_expected_mins = 0;
    foreach($checklist_data as $item) {
        $total_expected_mins += (int)($item['expected_time_mins'] ?? 0);
    }

    // Handle Form Submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();
        /* The lock is asked FIRST (2026-10-12): the start branch used to run before it, so a posted
           action=start_work moved a Completed, Cancelled or Missed order back to In Progress. */
        if (in_array($wo['status'], ['Completed', 'Cancelled', 'Missed'])) {
            die(__('wo.already_closed'));
        }
        $wo_actor = (int)($_SESSION['user_id'] ?? 0);

        /* OP-97 D (David 2026-11-04): the assignee is away, so a supervisor hands the order on */
        if (isset($_POST['action']) && $_POST['action'] === 'reassign') {
            if (!$wo_supervises) {
                require_perm('supervise_work_orders');
            }
            require_once __DIR__ . '/../inc/people.php';
            $to = (int)($_POST['assigned_to'] ?? 0);
            $pickable = array_map('intval', array_column(wcc_people_rows_for_audience($pdo, 'wo.assignee') ?? [], 'user_id'));
            if (!in_array($to, $pickable, true)) {
                $_SESSION['wcc_wo_close_refused'] = __('wo.create.err.bad_assignee');
            } elseif ($to !== (int)($wo['assigned_to'] ?? 0)) {
                $pdo->beginTransaction();
                if (wcc_wo_lock_live($pdo, (int)$wo_id) === null) {   /* closed since this page read it: a finished order keeps its holder */
                    $pdo->rollBack();
                    die(__('wo.already_closed'));
                }
                $pdo->prepare('UPDATE work_orders SET assigned_to = ? WHERE wo_id = ?')->execute([$to, $wo_id]);
                $pdo->commit();
                wcc_audit_log('work_order.reassign', 'work_orders', (string)$wo_id, ['assigned_to' => $wo['assigned_to']], ['assigned_to' => $to], 'Reassigned on the work-order screen');
                require_once __DIR__ . '/../inc/notify_events.php';
                wcc_notify_event_send($pdo, 'wo.assigned', ['assignee' => [$to]], $wo_actor, 'wo.assigned',
                    ['title' => (string)$wo['title'], 'date' => (string)$wo['scheduled_date']], '/_maint/work_orders.php', 'info');
            }
            header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
        }

        /* OP-97 H (David 2026-11-04): an order nobody started is closed here: a reason, and no start time stamped. Marking one Missed
           used to need Start first, which stamped a false start and which a qualification block could stop. */
        if (isset($_POST['action']) && $_POST['action'] === 'close_unstarted') {
            $to = (string)($_POST['status'] ?? '');
            $reason = trim((string)($_POST['reason'] ?? ''));
            $refusal = wcc_wo_close_refusal($pdo, $wo, $wo_actor, $wo_manages, $wo_supervises);
            if ($refusal === null && (!empty($wo['started_at']) || !in_array($to, ['Missed', 'Cancelled'], true))) {
                $refusal = ['message' => __('wo.close.err.bad_status')];
            }
            if ($refusal === null && $reason === '') {
                $refusal = ['message' => __('wo.close.err.notes_required')];
            }
            if ($refusal !== null) {
                $_SESSION['wcc_wo_close_refused'] = $refusal['message'];
                header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
            }
            $pdo->beginTransaction();
            $live = wcc_wo_lock_live($pdo, (int)$wo_id);
            if ($live === null || !empty($live['started_at'])) {   /* closed, or started on the phone, since this page read it */
                $pdo->rollBack();
                if ($live === null) { die(__('wo.already_closed')); }
                $_SESSION['wcc_wo_close_refused'] = __('wo.close.err.bad_status');
                header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
            }
            $pdo->prepare("UPDATE work_orders SET status = ?, description = CONCAT(IFNULL(description,''), '\n\nTechnician Notes: ', ?) WHERE wo_id = ?")
                ->execute([$to, $reason, $wo_id]);
            $pdo->commit();
            wcc_audit_log('work_order.' . strtolower($to), 'work_orders', (string)$wo_id, ['status' => $wo['status']], ['status' => $to, 'reason' => $reason], 'Closed on the work-order screen without being started');
            if ($to === 'Missed') {
                wcc_wo_notify_missed($pdo, $wo, $wo_actor);
            }
            try {
                $pdo->prepare('DELETE FROM user_drafts WHERE wo_id = ?')->execute([$wo_id]);
            } catch (Throwable $e) {
                error_log('[WCC wo_takeover] draft cleanup for wo ' . $wo_id . ' failed: ' . $e->getMessage());
            }
            require_once __DIR__ . '/../inc/pm_overlap.php';
            wcc_pm_order_closed($pdo, (int)$wo_id);   /* OP-106: the lower jobs it held come back */
            header('Location: /_maint/pm_calendar.php?msg=wo_saved&st=' . rawurlencode($to));
            exit;
        }

        // Handle Start Work Action
        if (isset($_POST['action']) && $_POST['action'] === 'start_work') {
            /* OP-101 D (David 2026-11-04): a qualification check warns and records here as on a ticket; nobody is stopped */
            require_once __DIR__ . '/../inc/pcm_gate.php';
            pcm_gate_recorded($pdo, $wo_actor, ['wo_id' => (int)$wo_id], 'wo.start', (string)$wo_id);
            /* started_at is the first start, kept (a second click used to move it); only a live order moves.
               OP-97 A, B (David 2026-11-04): Start claims an order nobody holds, and never takes one from its holder. */
            $holder = wcc_wo_holder($pdo, $wo) ?? $wo_actor;
            $st = $pdo->prepare("UPDATE work_orders SET started_at = COALESCE(started_at, NOW()), status = 'In Progress', assigned_to = ?
                                  WHERE wo_id = ? AND status IN ('Scheduled', 'In Progress')");
            $st->execute([$holder, $wo_id]);
            if ($st->rowCount() > 0 && $wo['status'] === 'Scheduled') {
                wcc_audit_log('work_order.start', 'work_orders', (string)$wo_id, ['status' => 'Scheduled', 'assigned_to' => $wo['assigned_to']], ['status' => 'In Progress', 'assigned_to' => $holder], 'Started on the work-order screen');
            }
            header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
        }

        if (in_array($wo['status'], ['Completed', 'Cancelled', 'Missed'])) {
            die(__('wo.already_closed'));
        }

        $new_status = is_string($_POST['status'] ?? null) ? $_POST['status'] : 'Completed';
        if (!in_array($new_status, ['In Progress', 'Completed', 'Missed', 'Cancelled'], true)) {
            $_SESSION['wcc_wo_close_refused'] = __('wo.close.err.bad_status');
            header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
        }
        /* OP-97: only the holder and supervisors may close it. Saving notes on a live order closes nothing. */
        if (in_array($new_status, WCC_WO_CLOSED_STATES, true)) {
            $refusal = wcc_wo_close_refusal($pdo, $wo, $wo_actor, $wo_manages, $wo_supervises);
            if ($refusal === null && trim((string)($_POST['action_taken'] ?? '')) === '') {
                $refusal = ['message' => __('wo.close.err.notes_required')];
            }
            if ($refusal !== null) {
                $_SESSION['wcc_wo_close_refused'] = $refusal['message'];
                header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
            }
        }

        /* F022: the real start and end, if the technician states them. A refusal goes back to the form with the
           reason - the form's draft (F021) still holds everything that was typed. */
        $retro = null;
        if (!empty($_POST['retro_times'])) {
            $retro = wcc_wo_retro_window($wo, $new_status, $_POST['retro_start'] ?? '', $_POST['retro_end'] ?? '');
            if ($retro['ok'] !== true) {
                $_SESSION['wcc_wo_retro_error'] = $retro['error'];
                header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
            }
        }

        /* OP-99 J (David 2026-11-04): "No skips anywhere, pc or phone, they need the same workflow". The ticks reach the server now; they
           were checked in the browser only. The refusal goes back to the form, whose draft still holds what was typed. */
        /* Step times (2026-12-24): every tick was sent when it was made; the form repeats them, with the time of one that did not arrive */
        $sentTicks = [];
        foreach (array_keys($checklist_data) as $i) {
            $sentTicks[$i] = ['completed' => !empty($_POST['task_done'][$i]), 'ticked_at' => is_string($_POST['task_at'][$i] ?? null) ? $_POST['task_at'][$i] : null];
        }
        $db_now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $merged = wcc_wo_steps_merge($pdo, $wo, $sentTicks, $wo_actor, $db_now);
        $checklist_data = $merged['tasks'];
        $fast_reason = is_string($_POST['fast_reason'] ?? null) ? mb_substr(trim((string)$_POST['fast_reason']), 0, WCC_WO_FAST_REASON_MAX) : '';
        $is_fast = false;
        if ($new_status === 'Completed') {
            if ($retro !== null) {
                /* stated times: the job's own window is its duration, not the time since Start was pressed */
                $elapsed_secs = (int)strtotime((string)$retro['end']) - (int)strtotime((string)$retro['start']);
            } elseif (!empty($wo['started_at'])) {
                $elapsed_secs = (int)strtotime($db_now) - (int)strtotime((string)$wo['started_at']);
            } else {
                $elapsed_secs = null;
            }
            $refusal = wcc_wo_completion_refusal($wo, $checklist_data, $elapsed_secs, (string)($_POST['action_taken'] ?? ''), $fast_reason);
            $is_fast = wcc_wo_is_fast($checklist_data, $elapsed_secs);
            if ($refusal !== null) {
                $_SESSION['wcc_wo_close_refused'] = $refusal['message'];
                $_SESSION['wcc_wo_fast_asked'] = $refusal['code'] === 'fast_reason_required' ? (int)$wo_id : 0;   /* opens the reason field */
                header("Location: /_maint/wo_takeover.php?wo_id=" . $wo_id); exit;
            }
        }
        $notes = $_POST['action_taken'] ?? '';
        $tech_id = $_SESSION['user_id'];
        
        // Handle checklist photos if any (up to 3 per task)
        /* 2026-10-28: uploads/checklists did not exist - every completion with a photo died on the move ("Something went
           wrong", nothing saved); photos were kept on Completed only; and the files were meant to be served straight from the
           web root to anyone with the address. Now: kept on every save, in a deny-all folder, read only through
           /_maint/wo_photo.php (view_work_orders); a file that is not an image, or cannot be stored, is skipped and logged. */
        $photoDir = __DIR__ . '/../uploads/checklists';
        $photos_stored = [];   /* taken back when the order is not saved: nothing would list them, and nobody could open them */
        if (isset($_FILES['checklist_photos']) && !wcc_private_dir_ready($photoDir, 'Work-order checklist photos: NOTHING here is served - /_maint/wo_photo.php reads them for whoever may see work orders.')) {
            error_log('[WCC wo_takeover] uploads/checklists could not be made safe: photos of WO ' . $wo_id . ' were not stored');
            unset($_FILES['checklist_photos']);
        }
        if (isset($_FILES['checklist_photos'])) {
            foreach ($_FILES['checklist_photos']['tmp_name'] as $idx => $tmp_names) {
                if (empty($tmp_names)) continue;
                if (!is_array($tmp_names)) $tmp_names = [$tmp_names];
                $name_array = (array)$_FILES['checklist_photos']['name'][$idx];
                
                $paths = [];
                foreach ($tmp_names as $i => $tmp_name) {
                    if (!empty($tmp_name) && is_uploaded_file($tmp_name)) {
                        $ext = strtolower(pathinfo($name_array[$i], PATHINFO_EXTENSION));
                        if (in_array($ext, ['jpg','jpeg','png','gif','webp']) && @getimagesize($tmp_name) !== false) {
                            $filename = 'wo_' . (int)$wo_id . '_task_' . (int)$idx . '_' . time() . '_' . (int)$i . '.' . $ext;
                            if (@move_uploaded_file($tmp_name, $photoDir . '/' . $filename)) {
                                $paths[] = '/_maint/wo_photo.php?f=' . rawurlencode($filename);
                                $photos_stored[] = $photoDir . '/' . $filename;
                            } else {
                                error_log('[WCC wo_takeover] a checklist photo of WO ' . $wo_id . ' could not be stored');
                            }
                        }
                    }
                    if (count($paths) >= 3) break;
                }
                
                if (!empty($paths) && isset($checklist_data[$idx])) {
                    if (!isset($checklist_data[$idx]['photo_paths'])) $checklist_data[$idx]['photo_paths'] = [];
                    $checklist_data[$idx]['photo_paths'] = array_merge($checklist_data[$idx]['photo_paths'], $paths);
                }
            }
        }
        $updated_checklist_json = wcc_wo_tasks_json($checklist_data);
        
        /* One list of what was used: a ticked planned part is its planned quantity, a searched one its own, and the same part in both adds up.
           The record, the text, the stock and the ledger all come from it. Only a completion takes parts (2026-10-28). */
        $part_lines = [];
        if ($new_status === 'Completed') {
            $entered = [];
            foreach ((array)($_POST['consume_parts'] ?? []) as $pid) {
                $pid = is_scalar($pid) ? (int)$pid : 0;
                $entered[] = ['part_id' => $pid, 'qty' => $planned_qty[$pid] ?? 1];
            }
            $searched = is_string($_POST['used_parts_json'] ?? null) ? json_decode((string)$_POST['used_parts_json'], true) : null;
            foreach (is_array($searched) ? $searched : [] as $item) {
                $entered[] = is_array($item) ? ['part_id' => $item['id'] ?? 0, 'qty' => $item['qty'] ?? 1]
                                             : ['part_id' => (int)$item, 'qty' => 1];
            }
            $part_lines = wcc_parts_lines($entered);
        }

        $step_source = 'pc';
        $took = ['reorder' => [], 'notices' => [], 'taken' => []];
        /* The order, its steps, its parts and their ledger rows are written together or not at all. The row is locked and its status
           read again first: a second submit, or the phone, may have closed the order since it was read above. */
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT status FROM work_orders WHERE wo_id = ? FOR UPDATE');
            $lock->execute([$wo_id]);
            $status_now = $lock->fetchColumn();
            if ($status_now === false || in_array($status_now, WCC_WO_CLOSED_STATES, true)) {
                $pdo->rollBack();
                array_map(static fn(string $f): bool => @unlink($f), $photos_stored);
                die(__($status_now === false ? 'wo.not_found' : 'wo.already_closed'));
            }
            $took = wcc_parts_take($pdo, (string)$wo_id, $part_lines, (int)$tech_id, null, 'wo');
            $parts_record = wcc_parts_order_record($pdo, $part_lines, $took['taken']);
            if ($parts_record !== []) {
                $notes .= "\nParts actually consumed: " . wcc_parts_order_text($parts_record);
            }
            if ($new_status === 'Completed' && $retro !== null) {
                /* stated times: the steps keep what was measured, and none of this order is counted for the learned times */
                wcc_wo_steps_write($pdo, $wo_id, $merged, $wo_actor, $step_source, (string)($wo['started_at'] ?? ''), null);
                /* F022: the stated window replaces the stamps, in the same statement, and says it was entered */
                $stmt = $pdo->prepare("UPDATE work_orders SET status = 'Completed', description = CONCAT(IFNULL(description,''), '\n\nTechnician Notes: ', ?), parts_list = ?, checklist_data = ?, started_at = ?, completed_date = ?, time_source = 'entered', completed_by = ?, fast_reason = ? WHERE wo_id = ?");
                $stmt->execute([$notes, json_encode($parts_record), $updated_checklist_json, $retro['start'], $retro['end'], $tech_id, $is_fast ? $fast_reason : null, $wo_id]);
            } elseif ($new_status === 'Completed') {
                $closing_secs = wcc_wo_steps_write($pdo, $wo_id, $merged, $wo_actor, $step_source, (string)$wo['started_at'], $db_now);
                $stmt = $pdo->prepare("UPDATE work_orders SET status = 'Completed', description = CONCAT(IFNULL(description,''), '\n\nTechnician Notes: ', ?), parts_list = ?, checklist_data = ?, completed_date = ?, completed_by = ?, closing_secs = ?, fast_reason = ? WHERE wo_id = ?");
                $stmt->execute([$notes, json_encode($parts_record), $updated_checklist_json, $db_now, $tech_id, $closing_secs, $is_fast ? $fast_reason : null, $wo_id]);
            } else {
                wcc_wo_steps_write($pdo, $wo_id, $merged, $wo_actor, $step_source, (string)($wo['started_at'] ?? ''), null);
                /* the planned parts stay: this save consumed nothing, and writing the searched list over them erased the
                   "Required Parts" of every order saved In Progress (2026-10-28) */
                $stmt = $pdo->prepare("UPDATE work_orders SET status = ?, description = CONCAT(IFNULL(description,''), '\n\nTechnician Notes: ', ?), checklist_data = ? WHERE wo_id = ?");
                $stmt->execute([$new_status, $notes, $updated_checklist_json, $wo_id]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            array_map(static fn(string $f): bool => @unlink($f), $photos_stored);
            throw $e;
        }
        if ($took['notices'] !== []) {
            $_SESSION['wcc_wo_parts_notice'] = implode(' ', $took['notices']);   /* shown once on the calendar this goes to */
        }
        /* only now: a reorder opens its own transaction and rolls back whatever is open when it fails; the audit log swallows its own
           failure, and a deadlock swallowed in there would have undone the order unseen */
        wcc_parts_reorder($pdo, $took['reorder'], (int)$tech_id);
        if ($retro !== null) {
            wcc_audit_log(
                'work_order.time_entered',
                'work_orders',
                (string)$wo_id,
                ['started_at' => $wo['started_at'], 'completed_date' => $db_now, 'time_source' => (string)($wo['time_source'] ?? 'measured')],
                ['started_at' => $retro['start'], 'completed_date' => $retro['end'], 'time_source' => 'entered'],
                'Real start and end entered by the technician at completion; before = what the server measured'
            );
        }
        foreach (array_filter($took['taken']) as $pid => $qty) {
            wcc_audit_log('inventory.deduct', 'inventory_parts', (string)$pid, null, ['qty' => $qty], 'WO ' . $wo_id . ' consumption');
        }
        // Phase 5 audit logging
        wcc_audit_log(
            'work_order.' . strtolower($new_status),
            'work_orders',
            (string)$wo_id,
            ['status' => $wo['status']],
            ['status' => $new_status, 'completed_by' => $tech_id] + ($is_fast ? ['fast_reason' => $fast_reason] : []),
            'WO takeover/close with notes'
        );

        /* F021: the form went in, so the submitter's draft is spent - and a closed order keeps nobody's.
           Its own try: the order is already updated, and a leftover draft must not turn that into an error page. */
        try {
            if (in_array($new_status, ['Completed', 'Cancelled', 'Missed'], true)) {
                $pdo->prepare('DELETE FROM user_drafts WHERE wo_id = ?')->execute([$wo_id]);
            } else {
                $pdo->prepare('DELETE FROM user_drafts WHERE wo_id = ? AND user_id = ?')->execute([$wo_id, (int)$tech_id]);
            }
        } catch (Throwable $e) {
            error_log('[WCC wo_takeover] draft cleanup for wo ' . $wo_id . ' failed: ' . $e->getMessage());
        }

        if ($new_status === 'Missed') {
            wcc_wo_notify_missed($pdo, $wo, $wo_actor);
        }

        // Notify on completion (the supervisors, and whoever raised the order)
        if ($new_status === 'Completed') {
            /* OP-99 D: the supervisors and whoever raised the order - one bell each, the site's choice on the Notifications
               page; text in the reader's language */
            require_once __DIR__ . '/../inc/notify_events.php';
            $woTitle = $wo['title'] ?? ('WO #' . $wo_id);
            $actor = (int)($_SESSION['user_id'] ?? 0);
            wcc_notify_event_send($pdo, 'wo.completed', ['assignee' => [(int)($wo['assigned_to'] ?? 0)], 'requester' => static fn(): array => wcc_wo_requester($pdo, (int)$wo_id)], $actor, $is_fast ? 'wo.completed_fast' : 'wo.completed',
                ['title' => $woTitle, 'id' => (string)$wo_id] + ($is_fast ? ['reason' => $fast_reason] : []), '/_maint/work_orders.php', 'success');

            /* the proficiency ladder of whoever completed it; logs, never throws */
            require_once __DIR__ . '/../inc/pcm_experience.php';
            pcm_experience_after_work_order($pdo, (int)$wo_id);
        }

        /* recorded after the fact: never refused, but what the qualification check finds is logged */
        if ($new_status === 'Completed') {
            require_once __DIR__ . '/../inc/pcm_gate.php';
            pcm_gate_recorded($pdo, (int)$_SESSION['user_id'], ['wo_id' => (int)$wo_id], 'wo.complete', (string)$wo_id);
        }
        if ($new_status !== 'In Progress') {
            require_once __DIR__ . '/../inc/pm_overlap.php';
            wcc_pm_order_closed($pdo, (int)$wo_id);   /* OP-106: the lower jobs it held are done with it, or come back */
        }
        /* what happened, not "Updated Successfully" whatever the status (an In Progress save closed nothing) */
        header('Location: /_maint/pm_calendar.php?msg=' . ($new_status === 'Completed' ? 'wo_completed' : 'wo_saved') . '&st=' . rawurlencode($new_status));
        exit;
    }

} catch (PDOException $e) { wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */ }
?>
<?php
/* what the qualification check says on a live order, started or not, as on a ticket (nothing is recorded by looking) */
require_once __DIR__ . '/../inc/pcm_gate.php';
$gateView = !in_array($wo['status'], WCC_WO_CLOSED_STATES, true) ? pcm_gate_check($pdo, (int)$_SESSION['user_id'], ['wo_id' => (int)$wo_id]) : ['verdict' => 'ok'];
/* why a close was refused, carried over the redirect once */
$closeRefused = isset($_SESSION['wcc_wo_close_refused']) ? (string)$_SESSION['wcc_wo_close_refused'] : null;
unset($_SESSION['wcc_wo_close_refused']);
$fastAsked = (int)($_SESSION['wcc_wo_fast_asked'] ?? 0) === $wo_id;
unset($_SESSION['wcc_wo_fast_asked']);
$timing = wcc_wo_timing($pdo, $wo);
$closeView = wcc_wo_close_refusal($pdo, $wo, (int)($_SESSION['user_id'] ?? 0), $wo_manages, $wo_supervises);
$reassignPeople = [];
if ($wo_supervises && !in_array($wo['status'], WCC_WO_CLOSED_STATES, true)) {
    require_once __DIR__ . '/../inc/people.php';
    $reassignPeople = wcc_people_rows_for_audience($pdo, 'wo.assignee') ?? [];
}
/* F022: why the stated times were refused, carried over the redirect once */
$retroRefused = isset($_SESSION['wcc_wo_retro_error']) ? (string)$_SESSION['wcc_wo_retro_error'] : null;
unset($_SESSION['wcc_wo_retro_error']);
/* F021: this person's draft of the completion form, when the form is open. It reaches the script below through
   an escaped data-* attribute and is rebuilt there with .value / textContent - never printed into the script. */
$formOpen = in_array($wo['status'], ['Scheduled', 'In Progress'], true) && !($wo['status'] === 'Scheduled' && empty($wo['started_at']));
$draftAttr = '';
$draftSavedAt = '';
if ($formOpen) {
    try {
        $dq = $pdo->prepare('SELECT draft_json, updated_at FROM user_drafts WHERE user_id = ? AND wo_id = ?');
        $dq->execute([(int)$_SESSION['user_id'], $wo_id]);
        $dr = $dq->fetch(PDO::FETCH_ASSOC);
        $dd = is_array($dr) ? json_decode((string)$dr['draft_json'], true) : null;
        if (is_array($dd) && is_array($dr)) {
            $draftAttr = (string)json_encode($dd, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
            $draftSavedAt = (string)$dr['updated_at'];
        }
    } catch (Throwable $e) {
        error_log('[WCC wo_takeover] draft load for wo ' . $wo_id . ' failed: ' . $e->getMessage());   /* the form still works without it */
    }
}
$page_title = __('wo.takeover_title') . ' #' . $wo_id;
$extra_css = [wcc_asset('/css/pm-levels.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>

<div class="form-container">
    <div class="page-header">
        <h1>🛠️ <?= __e('wo.takeover_title') ?>: #<?= htmlspecialchars((string)($wo_id), ENT_QUOTES, 'UTF-8') ?></h1>
        <a href="/_maint/pm_calendar.php" class="nav-btn">📅 <?= __e('wo.calendar') ?></a>
    </div>
    
    <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.2); padding: 15px; border-radius: 8px; border: 1px solid var(--panel-border); margin-bottom: 20px;">
        <h3 data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin-top: 0;"><?= htmlspecialchars((string)$wo['title']) ?></h3>
        <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin-bottom: 5px;"><strong><?= __e('th.scheduled_date') ?>:</strong> <?= htmlspecialchars((string)$wo['scheduled_date']) ?></p>
        <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin-bottom: 5px;"><strong><?= __e('common.equipment') ?>:</strong> <?= htmlspecialchars($wo['equipment_name'] ?? __('common.na')) ?></p>
        <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin-bottom: 5px;"><strong><?= __e('th.assigned_to_cap') ?>:</strong> <?= htmlspecialchars($wo['assigned_user'] ?? __('common.unassigned')) ?></p>
        <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-primary); margin-top: 15px;"><strong><?= __e('wo.instructions_label') ?></strong><br><?= nl2br(htmlspecialchars((string)$wo['description'])) ?></p>
    </div>

    <?php require_once __DIR__ . '/../inc/pm_order_view.php'; echo wcc_pm_order_box($pdo, $wo); ?>
    <?php if ($gateView['verdict'] !== 'ok'): ?><?= pcm_gate_notice_html($gateView) ?><?php endif; ?>
    <?php if ($closeRefused !== null): ?><div class="wcc-gate-notice is-block" role="alert" id="wo_close_refused"><strong><?= __e('wo.close.refused_title') ?></strong><p dir="auto"><?= htmlspecialchars($closeRefused, ENT_QUOTES, 'UTF-8') ?></p></div><?php endif; ?>
    <?php if ($closeView !== null && $closeView['code'] !== 'closed'): ?><div class="wcc-gate-notice is-warn" role="note" id="wo_close_note"><p dir="auto"><?= htmlspecialchars((string)$closeView['message'], ENT_QUOTES, 'UTF-8') ?></p></div><?php endif; ?>
    <?php $isLocked = in_array($wo['status'], ['Completed', 'Cancelled', 'Missed']); ?>
    <?php if ($wo['status'] === 'Missed'): ?><div class="wcc-gate-notice is-warn" role="note" id="wo_missed_flag" data-wo-flag="missed"><strong>⚑ <?= __e('wo.status.missed') ?></strong><p><?= __e('wo.takeover.missed_note') ?></p></div><?php endif; ?>
    <?php if ($retroRefused !== null): ?><div class="wcc-gate-notice is-block" role="alert" id="wo_retro_refused"><strong><?= __e('wo.takeover.retro_refused_title') ?></strong><p dir="auto"><?= htmlspecialchars($retroRefused, ENT_QUOTES, 'UTF-8') ?></p></div><?php endif; ?>
    <?php if ($isLocked && ($wo['time_source'] ?? 'measured') === 'entered'): ?><div class="wcc-gate-notice is-override" role="note" id="wo_times_entered"><strong><?= __e('wo.takeover.times_entered_title') ?></strong><p dir="auto"><?= __e('wo.takeover.times_entered_note', ['start' => (string)$wo['started_at'], 'end' => (string)$wo['completed_date']]) ?></p></div><?php endif; ?>
    <?php if ($reassignPeople !== []): ?>
    <form method="POST" id="wo_reassign" data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; margin-bottom: 15px;">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="reassign">
        <div data-cn="<?= WCC_CN ?>" data-css="flex: 1 1 220px;">
            <label for="wo_reassign_to"><?= __e('wo.reassign.label') ?></label>
            <select name="assigned_to" id="wo_reassign_to" required>
                <?php if ((int)($wo['assigned_to'] ?? 0) <= 0): ?><option value=""><?= __e('common.unassigned') ?></option><?php endif; ?>
                <?php foreach ($reassignPeople as $person): ?>
                    <option value="<?= (int)$person['user_id'] ?>"<?= (int)$person['user_id'] === (int)($wo['assigned_to'] ?? 0) ? ' selected' : '' ?>><?= htmlspecialchars((string)($person['full_name'] ?: $person['username']), ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn"><?= __e('wo.reassign.submit') ?></button>
    </form>
    <?php endif; ?>
    <?php if ($wo['status'] === 'Scheduled' && empty($wo['started_at']) && $closeView === null): ?>
    <details id="wo_close_short" data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 15px;">
        <summary data-cn="<?= WCC_CN ?>" data-css="cursor: pointer; color: var(--text-accent);"><?= __e('wo.close.short_title') ?></summary>
        <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin-top: 10px;">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="close_unstarted">
            <p class="text-muted" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; margin-top: 0;"><?= __e('wo.close.short_hint') ?></p>
            <label for="wo_short_status"><?= __e('wo.final_status') ?></label>
            <select name="status" id="wo_short_status" required>
                <option value="Missed">⚠️ <?= __e('wo.status_missed') ?></option>
                <option value="Cancelled">❌ <?= __e('wo.status_cancelled') ?></option>
            </select>
            <label for="wo_short_reason"><?= __e('wo.close.short_reason') ?></label>
            <textarea name="reason" id="wo_short_reason" rows="2" required></textarea>
            <button type="submit" class="btn" data-cn="<?= WCC_CN ?>" data-css="margin-top: 10px;"><?= __e('wo.close.short_submit') ?></button>
        </form>
    </details>
    <?php endif; ?>
    <form method="POST" id="takeoverForm" enctype="multipart/form-data" data-cn="<?= WCC_CN ?>" data-on-submit="return validateTakeoverForm(this)">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($wo['status'] === 'Scheduled' && empty($wo['started_at'])): ?>
            <input type="hidden" name="action" value="start_work">
            <div data-cn="<?= WCC_CN ?>" data-css="text-align: center; margin: 40px 0;">
                <button type="submit" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="padding: 20px 40px; font-size: 1.5em; font-weight: bold; border-radius: var(--radius-md); box-shadow: 0 10px 20px rgba(0,0,0,0.3);">
                    🚀 <?= __e('wo.start_work') ?>
                </button>
                <p data-cn="<?= WCC_CN ?>" data-css="color: var(--text-secondary); margin-top: 15px;"><?= __e('wo.start_work_hint') ?></p>
            </div>
        <?php else: ?>
        
        <?php if (!empty($checklist_data)): ?>
            <div data-cn="<?= WCC_CN ?>" data-css="background: var(--success-bg); border: 1px solid var(--success-border); padding: 15px; border-radius: var(--radius-sm); margin-bottom: 20px;">
                <h3 data-cn="<?= WCC_CN ?>" data-css="color: var(--success); margin-top: 0;">✅ <?= $total_expected_mins > 0 ? __e('wo.pm_checklist_expected', ['mins' => (string)$total_expected_mins]) : __e('wo.pm_checklist_measuring') ?></h3>
                <?php if (!empty($wo['started_at'])): ?>
                    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em; margin-bottom:15px;"><?= __e('wo.started_at') ?> <strong><?= htmlspecialchars((string)$wo['started_at']) ?></strong><?php if (!$isLocked): ?> · <?= __e('wo.clock') ?> <strong id="wo_clock" role="timer"></strong><?php endif; ?></p>
                <?php endif; ?>
                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; flex-direction: column; gap: 10px;">
                    <?php $level_shown = null; foreach($checklist_data as $idx => $item): ?>
                        <?php /* OP-106: a combined order's tasks are headed by the level they belong to */
                        if (isset($item['level_name']) && $item['level_name'] !== $level_shown): $level_shown = $item['level_name']; ?>
                        <h4 class="pm-level-head" dir="auto"><?= htmlspecialchars((string)$level_shown, ENT_QUOTES, 'UTF-8') ?></h4>
                        <?php endif; ?>
                        <div data-cn="<?= WCC_CN ?>" data-css="position: relative; background: rgba(0,0,0,0.25); padding: 14px 18px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.05); margin-bottom: 5px; display: flex; flex-direction: column; gap: 8px;">
                            <!-- Expected Time at Top Left -->
                            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; justify-content: flex-start;">
                                <span data-cn="<?= WCC_CN ?>" data-css="font-size: var(--fs-xs); color: var(--text-muted); background: rgba(0,0,0,0.4); padding: 3px 8px; border-radius: var(--radius-sm); border: 1px solid var(--panel-border);">⏱️ <?= (int)($item['expected_time_mins'] ?? 0) > 0 ? (int)$item['expected_time_mins'] . ' ' . __e('common.mins') : __e('wo.step.no_target') ?><span id="wo_took_<?= (int)$idx ?>"></span></span>
                            </div>
                            
                            <!-- Main content row -->
                            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; justify-content: space-between;">
                                <!-- Details to the Left (Hold-to-complete container) -->
                                <div id="task_label_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" class="task-hold-container <?= $wo['status'] === 'Completed' ? 'completed' : '' ?>" data-cn="<?= WCC_CN ?>"
                                     <?php if (!$isLocked): ?>
                                     data-on-mousedown="startHold(<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>)" data-on-mouseup="endHold(<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>)" data-on-mouseleave="endHold(<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>)" 
                                     data-on-touchstart="startHold(<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>, event)" data-on-touchend="endHold(<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>)" data-hold-idx="<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>"
                                     <?php endif; ?>
                                     data-css="flex: 1; cursor: <?= $isLocked ? 'default' : 'pointer' ?>; margin: 0; position: relative; user-select: none; -webkit-user-select: none; transition: all 0.3s; <?= $isLocked ? '' : 'opacity: 0.6; filter: grayscale(1);' ?>">
                                    
                                    <span data-cn="<?= WCC_CN ?>" data-css="font-size: 1.1em; font-weight: 500; line-height: 1.4; color: <?= $wo['status'] === 'Completed' ? 'var(--success)' : 'var(--text-primary)' ?>;" id="task_text_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars((string)$item['task_desc']) ?>
                                    </span>
                                    
                                    <?php if (!$isLocked): ?>
                                    <!-- Visual countdown overlay container -->
                                    <div id="hold_overlay_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="position: absolute; top: 50%; left: 0%; transform: translate(-20px, -50%); opacity: 0; pointer-events: none; transition: opacity 0.1s; background: rgba(0,0,0,0.8); border-radius: 50%; padding: 2px;">
                                        <svg width="30" height="30" viewBox="0 0 40 40">
                                            <circle cx="20" cy="20" r="16" fill="none" stroke="rgba(255,255,255,0.2)" stroke-width="4"></circle>
                                            <circle id="hold_progress_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" cx="20" cy="20" r="16" fill="none" stroke="#10b981" stroke-width="4" stroke-dasharray="100" stroke-dashoffset="100" data-cn="<?= WCC_CN ?>" data-css="transform: rotate(-90deg); transform-origin: 50% 50%;"></circle>
                                        </svg>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                
                                <!-- Controls to the Right -->
                                <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; justify-content: flex-end; gap: 20px; margin-left: 20px;">
                                    <input type="hidden" name="task_at[<?= (int)$idx ?>]" id="at_<?= (int)$idx ?>" value="" <?= $isLocked ? 'disabled' : '' ?>>
                                    <input type="checkbox" name="task_done[<?= (int)$idx ?>]" value="1" id="chk_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" <?= $wo['status'] === 'Completed' ? 'checked disabled' : ($isLocked ? 'disabled' : '') ?> data-ticked="<?= empty($item['completed']) ? '0' : '1' ?>" data-cn="<?= WCC_CN ?>" data-css="opacity: 0; position: absolute; pointer-events: none;">
                                    
                                    <?php if (!$isLocked): ?>
                                        <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px;">
                                            <div id="preview_container_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 5px; flex-wrap: wrap;"></div>
                                            <label data-cn="<?= WCC_CN ?>" data-css="cursor: pointer; font-size: 1.8em; line-height: 1; margin: 0; opacity: 0.7; transition: opacity 0.2s;" data-on-mouseover="this.style.opacity='1'" data-on-mouseout="this.style.opacity='0.7'" title="<?= __e('wo.upload_photo_title') ?>">
                                                📸
                                                <input type="file" name="checklist_photos[<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>][]" id="file_<?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>" accept="image/*" multiple data-cn="<?= WCC_CN ?>" data-css="visibility: hidden; position: absolute; width: 0; height: 0;" data-on-change="handlePhotoSelect(this, <?= htmlspecialchars((string)($idx), ENT_QUOTES, 'UTF-8') ?>)">
                                            </label>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <label for="wo_tech_name"><?= __e('wo.tech_taking_over') ?></label>
        <input type="text" id="wo_tech_name" value="<?= htmlspecialchars($_SESSION['full_name'] ?? ($_SESSION['username'] ?? __('common.unknown'))) ?>" readonly data-cn="<?= WCC_CN ?>" data-css="font-weight: bold;">

        <?php if (!empty($required_parts)): ?>
            <label><?= __e('wo.required_parts_consume') ?></label>
            <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.1); padding: 15px; border-radius: 8px; border: 1px solid var(--panel-border); margin-bottom: 15px;">
                <?php foreach($required_parts as $p): ?>
                    <label data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px; cursor: pointer; color: var(--text-primary); margin: 5px 0;">
                        <input type="checkbox" name="consume_parts[]" value="<?= htmlspecialchars((string)($p['part_id']), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="width: auto;" <?= $isLocked ? 'disabled' : '' ?>>
                        <?= htmlspecialchars($p['part_name'] . ' [' . $p['internal_code'] . ']') ?> <?= __e('wo.deduct_n', ['n' => (string)($planned_qty[(int)$p['part_id']] ?? 1)]) ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- Parts consumption: searchable dropdown of real parts → line items with a qty stepper -->
        <label for="part_search"><?= __e('wo.parts_consumed') ?> <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-weight:normal; font-size:0.85em;"><?= __e('wo.parts_consumed_hint') ?></span></label>
        <div class="searchbox-container" data-cn="<?= WCC_CN ?>" data-css="position:relative;">
            <input type="text" id="part_search" placeholder="<?= __e('wo.part_search') ?>" autocomplete="off" 
                   data-cn="<?= WCC_CN ?>" data-css="width:100%; padding:10px; border-radius:6px; border:1px solid var(--input-border); background:var(--input-bg); color:var(--input-text);">
            <div id="part_dropdown" data-cn="<?= WCC_CN ?>" data-css="position:absolute; top:100%; left:0; right:0; background:var(--modal-bg); border:1px solid var(--panel-border); border-radius:6px; max-height:220px; overflow-y:auto; z-index:1000; display:none; box-shadow:0 4px 12px rgba(0,0,0,0.3);"></div>
        </div>
        <div id="selected_used_parts" data-cn="<?= WCC_CN ?>" data-css="margin-top:8px; display:flex; flex-direction:column; gap:8px; min-height:20px;"></div>
        <input type="hidden" name="used_parts_json" id="used_parts_json" value="[]">

        <?php /* the order's clock and each step's time: drawn by woTimingApply(), the same numbers the phone gets */ ?>
        <div id="wo_timing" hidden data-timing="<?= htmlspecialchars((string)json_encode($timing), ENT_QUOTES, 'UTF-8') ?>" data-running="<?= !$isLocked && $timing['started_at'] !== null ? '1' : '0' ?>"></div>
        <?php if ($isLocked && ($wo['fast_reason'] ?? null) !== null): ?>
            <div class="wcc-gate-notice is-warn" role="note" id="wo_fast_note"><strong><?= __e('wo.fast.badge') ?></strong><p dir="auto"><?= htmlspecialchars((string)$wo['fast_reason'], ENT_QUOTES, 'UTF-8') ?></p></div>
        <?php endif; ?>
        <?php if (!$isLocked): ?>
            <div id="wo_fast_box" <?= $fastAsked ? '' : 'hidden' ?> data-cn="<?= WCC_CN ?>" data-css="margin-bottom: 15px; padding: 12px 15px; border: 1px solid var(--warning); border-radius: 8px;">
                <label for="wo_fast_reason"><?= __e('wo.fast.ask') ?></label>
                <p class="text-muted" id="wo_fast_text" role="status" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; margin: 0 0 6px;"></p>
                <input type="text" name="fast_reason" id="wo_fast_reason" maxlength="<?= WCC_WO_FAST_REASON_MAX ?>" autocomplete="off" placeholder="<?= __e('wo.fast.placeholder') ?>">
            </div>
        <?php endif; ?>
        <label for="wo_action_taken"><?= __e('wo.action_taken') ?></label>
        <textarea name="action_taken" id="wo_action_taken" rows="3" required placeholder="<?= __e('wo.action_notes') ?>" <?= $isLocked ? 'disabled' : '' ?>></textarea>

        <label for="wo_status"><?= __e('wo.final_status') ?></label>
        <select name="status" id="wo_status" <?= $isLocked ? 'disabled' : '' ?>>
            <?php /* option values are stored DB enums — do not translate values */ ?>
            <?php /* who may not close it can still save notes on it (the note above says why) */ ?>
            <?php if ($closeView === null || $isLocked): ?><option value="Completed" <?= $wo['status'] === 'Completed' ? 'selected' : '' ?>>✅ <?= __e('wo.status_completed') ?></option><?php endif; ?>
            <option value="In Progress" <?= $wo['status'] === 'In Progress' ? 'selected' : '' ?>>⏳ <?= __e('wo.status_in_progress') ?></option>
            <?php if ($closeView === null || $isLocked): ?><option value="Missed" <?= $wo['status'] === 'Missed' ? 'selected' : '' ?>>⚠️ <?= __e('wo.status_missed') ?></option>
            <option value="Cancelled" <?= $wo['status'] === 'Cancelled' ? 'selected' : '' ?>>❌ <?= __e('wo.status_cancelled') ?></option><?php endif; ?>
        </select>

        <?php if (!$isLocked): ?>
            <?php /* F022: the real start and end, stated by the technician - shown only while "Completed" is chosen */ ?>
            <div id="wo_retro_box" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px; padding: 12px 15px; border: 1px solid var(--panel-border); border-radius: 8px; background: rgba(0,0,0,0.1);">
                <label for="wo_retro_times" data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; gap: 10px; cursor: pointer; margin: 0; color: var(--text-primary);">
                    <input type="checkbox" name="retro_times" id="wo_retro_times" value="1" data-cn="<?= WCC_CN ?>" data-css="width: auto; margin: 0;">
                    <?= __e('wo.takeover.retro_toggle') ?>
                </label>
                <p class="text-muted" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em; margin: 6px 0 0;"><?= __e('wo.takeover.retro_hint') ?></p>
                <?php /* defaults: the measured start and the moment the page was drawn. js/wcc-ui.js turns every
                         datetime-local into its own picker (a read-only text input showing m/d/Y H:i, the ISO value
                         in data-iso) and starts it from this value, so the value must be ISO and present here. */ ?>
                <div id="wo_retro_fields" hidden>
                    <div data-cn="<?= WCC_CN ?>" data-css="display: flex; gap: 15px; flex-wrap: wrap; margin-top: 10px;">
                        <div data-cn="<?= WCC_CN ?>" data-css="flex: 1; min-width: 200px;">
                            <label for="wo_retro_start"><?= __e('wo.takeover.retro_start') ?></label>
                            <input type="datetime-local" id="wo_retro_start" name="retro_start" value="<?= htmlspecialchars(!empty($wo['started_at']) ? date('Y-m-d\TH:i', (int)strtotime((string)$wo['started_at'])) : date('Y-m-d\TH:i'), ENT_QUOTES, 'UTF-8') ?>" disabled>
                        </div>
                        <div data-cn="<?= WCC_CN ?>" data-css="flex: 1; min-width: 200px;">
                            <label for="wo_retro_end"><?= __e('wo.takeover.retro_end') ?></label>
                            <input type="datetime-local" id="wo_retro_end" name="retro_end" value="<?= htmlspecialchars(date('Y-m-d\TH:i'), ENT_QUOTES, 'UTF-8') ?>" disabled>
                        </div>
                    </div>
                </div>
            </div>
            <?php /* F021: where the draft stands; the draft itself rides in data-draft, escaped */ ?>
            <div id="wo_draft_state" hidden data-wo-id="<?= (int)$wo_id ?>" data-draft="<?= htmlspecialchars($draftAttr, ENT_QUOTES, 'UTF-8') ?>" data-saved-at="<?= htmlspecialchars($draftSavedAt, ENT_QUOTES, 'UTF-8') ?>"></div>
            <div data-cn="<?= WCC_CN ?>" data-css="display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 12px; font-size: 0.85em;">
                <span id="wo_draft_status" class="text-muted" aria-live="polite"><?= __e('wo.takeover.draft_hint') ?></span>
                <span id="wo_draft_discard_wrap" hidden><button type="button" class="btn btn-sm" id="wo_draft_discard"><?= __e('wo.takeover.draft_discard') ?></button></span>
            </div>
        <?php endif; ?>

        <?php if ($isLocked): ?>
            <button type="button" class="btn btn-block" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;" disabled><?= __e('wo.locked_status', ['status' => $wo['status']]) ?></button>
        <?php else: ?>
            <button type="submit" class="btn btn-success btn-block" data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;"><?= __e('wo.log_close') ?></button>
        <?php endif; ?>
        <?php endif; ?>
    </form>
</div>

<script nonce="<?= WCC_CN ?>">
// Revised thoroughly: Parts search with qty slider for usage list management
let selectedUsedParts = [];
const allPartsData = <?= json_encode($all_parts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

/* what was really used, also above the stock: the row warns, the server takes what is there and keeps the record (OP-101 A) */
function cleanQty(v) {
    return Math.max(1, parseInt(v, 10) || 1);
}

function syncUsedPartsJson() {
    document.getElementById('used_parts_json').value = JSON.stringify(
        selectedUsedParts.map(p => ({ id: p.part_id, qty: p.qty || 1 }))
    );
    scheduleDraftSave();
}

// Commit a quantity, warning (once) if it would take the part below its minimum.
function setUsedQty(idx, v) {
    const part = selectedUsedParts[idx];
    if (!part) return;
    v = cleanQty(v);
    const resulting = Math.max(0, (part.stock_level || 0) - v);
    const minT = part.minimum_threshold || 0;
    if (resulting < minT && v > (part.qty || 1)) {
        openWccConfirm(
            t('wo.leaves_below_min', {qty: v, part: part.part_name, left: resulting, min: minT}),
            () => { part.qty = v; renderSelectedUsedParts(); },
            t('common.proceed')
        );
        return;
    }
    part.qty = v;
    renderSelectedUsedParts();
}

function stepUsedQty(idx, delta) {
    const part = selectedUsedParts[idx];
    if (part) setUsedQty(idx, (part.qty || 1) + delta);
}

function removeUsedPart(index) {
    selectedUsedParts.splice(index, 1);
    renderSelectedUsedParts();
}

function renderSelectedUsedParts() {
    const container = document.getElementById('selected_used_parts');
    container.innerHTML = '';
    selectedUsedParts.forEach((part, idx) => {
        const q = cleanQty(part.qty);
        part.qty = q;
        const stock = part.stock_level || 0;
        const over = q > stock;
        const after = stock - q;
        const warn = over || after < (part.minimum_threshold || 0);

        const row = document.createElement('div');
        row.className = 'wcc-part-row';
        row.innerHTML =
            '<div class="wcc-part-info">' +
                '<span class="wcc-part-name">' + escapeHtml(part.part_name) + '</span>' +
                (part.internal_code ? '<span class="wcc-part-code">' + escapeHtml(part.internal_code) + '</span>' : '') +
                '<div class="wcc-part-stock ' + (warn ? 'warn' : '') + '">' + (over ? '⚠ ' + t('ticket.parts_over_stock', {stock: stock, qty: q}) : t('wo.in_stock_line', {stock: stock, after: after})) + (warn && !over ? ' &nbsp;⚠ ' + (typeof t === 'function' ? t('wo.below_minimum') : 'below minimum') : '') + '</div>' +
            '</div>' +
            '<div class="wcc-qty-stepper">' +
                '<button type="button" class="qty-btn" data-cn="<?= WCC_CN ?>" data-on-click="stepUsedQty(' + idx + ',-1)" aria-label="' + (typeof t === 'function' ? t('wo.decrease') : 'Decrease') + '">−</button>' +
                '<input type="number" class="qty-input" min="1" value="' + q + '" data-cn="<?= WCC_CN ?>" data-on-change="setUsedQty(' + idx + ', this.value)" aria-label="' + (typeof t === 'function' ? t('wo.qty_used') : 'Quantity used') + '">' +
                '<button type="button" class="qty-btn" data-cn="<?= WCC_CN ?>" data-on-click="stepUsedQty(' + idx + ',1)" aria-label="' + (typeof t === 'function' ? t('wo.increase') : 'Increase') + '">+</button>' +
            '</div>' +
            '<button type="button" class="wcc-part-remove" data-cn="<?= WCC_CN ?>" data-on-click="removeUsedPart(' + idx + ')" title="' + (typeof t === 'function' ? t('common.delete') : 'Remove') + '" aria-label="' + (typeof t === 'function' ? t('wo.remove_part') : 'Remove part') + '">✕</button>';
        container.appendChild(row);
    });
    syncUsedPartsJson();
}

// Hold to Complete mechanic
let holdTimers = {};
let holdIntervals = {};

function startHold(idx, event) {
    if (event && event.type.startsWith('touch')) { 
        // Allow default to let scroll happen, but prevent text selection if needed
    }
    
    let chk = document.getElementById('chk_' + idx);
    let container = document.getElementById('task_label_' + idx);
    let overlay = document.getElementById('hold_overlay_' + idx);
    let progress = document.getElementById('hold_progress_' + idx);
    let text = document.getElementById('task_text_' + idx);
    
    if (chk.checked) {
        // Uncheck instantly on click if already completed
        woSetTask(idx, false);
        woTickSend(idx, false);
        return;
    }
    
    overlay.style.opacity = '1';
    
    let startTime = Date.now();
    let duration = 1000; // 1 second hold
    
    holdIntervals[idx] = setInterval(() => {
        let elapsed = Date.now() - startTime;
        let pct = Math.min(elapsed / duration, 1);
        progress.style.strokeDashoffset = 100 - (pct * 100);
        
        if (elapsed >= duration) {
            clearInterval(holdIntervals[idx]);
            overlay.style.opacity = '0';
            progress.style.strokeDashoffset = '100';
            woSetTask(idx, true);
            woTickSend(idx, true);
        }
    }, 20);
}

function endHold(idx) {
    if (holdIntervals[idx]) {
        clearInterval(holdIntervals[idx]);
    }
    let chk = document.getElementById('chk_' + idx);
    let overlay = document.getElementById('hold_overlay_' + idx);
    let progress = document.getElementById('hold_progress_' + idx);
    
    if (!chk.checked) {
        overlay.style.opacity = '0';
        progress.style.strokeDashoffset = '100';
    }
}

function validateTakeoverForm(form) {
    let status = document.querySelector('select[name="status"]');
    if (status && status.value === 'Completed') {
        let chks = document.querySelectorAll('input[id^="chk_"]');
        for (let i = 0; i < chks.length; i++) {
            if (!chks[i].checked) {
                showToast(typeof t === 'function' ? t('wo.complete_checklist') : "Complete all checklist items by pressing and holding them before marking the work order as Completed.", "warning", 6000);
                return false;
            }
        }
        /* F022: an obviously backwards window is caught here; the server checks everything again */
        const retro = document.getElementById('wo_retro_times');
        const rs = woRetroIso('wo_retro_start'), re = woRetroIso('wo_retro_end');
        if (retro && retro.checked && rs && re && re < rs) {
            showToast(woT('ticket.times_backwards'), 'warning', 6000);
            return false;
        }
        /* faster than these tasks usually take: allowed, with a reason (the server asks the same) */
        const reason = document.getElementById('wo_fast_reason');
        const secs = retro && retro.checked && rs && re ? (Date.parse(re) - Date.parse(rs)) / 1000 : woElapsed();
        if (reason && secs !== null && secs < woTiming.expected_mins * 60 && reason.value.trim() === '') {
            const text = woT('wo.close.err.fast_reason_required', { actual: Math.floor(Math.max(0, secs) / 60), expected: woTiming.expected_mins });
            document.getElementById('wo_fast_box').hidden = false;
            document.getElementById('wo_fast_text').textContent = text;
            showToast(text, 'warning', 6000);
            reason.focus();
            return false;
        }
    }
    return true;
}

function filterUsedParts(query) {
    const dropdown = document.getElementById('part_dropdown');
    dropdown.innerHTML = '';
    if (!query || query.length < 1) {
        dropdown.style.display = 'none';
        return;
    }
    const q = query.toLowerCase();
    const matches = allPartsData.filter(p => 
        (p.part_name && p.part_name.toLowerCase().includes(q)) || 
        (p.internal_code && p.internal_code.toLowerCase().includes(q))
    ).slice(0, 7);

    if (matches.length === 0) {
        dropdown.style.display = 'block';
        const no = document.createElement('div');
        no.style.cssText = 'padding:8px 12px; color:#94a3b8;';
        no.textContent = <?= __js('wo.takeover.no_matching_parts') ?>;
        dropdown.appendChild(no);
        return;
    }

    matches.forEach(part => {
        if (selectedUsedParts.find(sp => sp.part_id == part.part_id)) return;
        
        // Rational min=1 for "how many used". Warning if current stock <= min_threshold or adding would go under.
        const minQ = 1;
        const isUnderMin = (part.stock_level || 0) <= (part.minimum_threshold || 0);
        
        const div = document.createElement('div');
        div.style.cssText = 'padding:6px 10px; cursor:pointer; border-bottom:1px solid rgba(255,255,255,0.08);';
        const esc = (typeof escapeHtml === 'function') ? escapeHtml : (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        div.innerHTML = `<strong>${esc(part.part_name)}</strong> <small>(${esc(part.internal_code)})</small> <span data-cn="<?= WCC_CN ?>" data-css="float:right; color:#94a3b8;">stock ${esc(part.stock_level)}</span>`;
        
        div.onclick = () => {
            const addPart = () => {
                const newPart = {...part, qty: minQ, min_qty: minQ};
                selectedUsedParts.push(newPart);
                renderSelectedUsedParts();
                dropdown.style.display = 'none';
                document.getElementById('part_search').value = '';
            };

            if (isUnderMin) {
                openWccConfirm(typeof t === 'function' ? t('wo.under_min') : "Item under minimum threshold! Place a PR/PO! Proceed anyway?", addPart, typeof t === 'function' ? t('common.proceed') : 'Proceed');
                dropdown.style.display = 'none';
                document.getElementById('part_search').value = '';
                return;
            }
            addPart();
        };
        dropdown.appendChild(div);
    });
    dropdown.style.display = 'block';
}

// Setup
document.addEventListener('DOMContentLoaded', function() {
    const search = document.getElementById('part_search');
    const dropdown = document.getElementById('part_dropdown');
    
    if (search) {
        search.addEventListener('input', () => filterUsedParts(search.value.trim()));
        search.addEventListener('focus', () => { if (search.value.trim()) filterUsedParts(search.value.trim()); });
    }
    
    document.addEventListener('click', function(e) {
        if (dropdown && !e.target.closest('.searchbox-container')) {
            dropdown.style.display = 'none';
        }
    });
});

function handlePhotoSelect(input, idx) {
    let container = document.getElementById('preview_container_' + idx);
    container.innerHTML = '';
    if (input.files && input.files.length > 0) {
        let count = Math.min(input.files.length, 3);
        for(let i = 0; i < count; i++) {
            let reader = new FileReader();
            reader.onload = function(e) {
                let div = document.createElement('div');
                div.style.position = 'relative';
                div.innerHTML = `<img src="${escapeHtml(e.target.result)}" data-cn="<?= WCC_CN ?>" data-css="max-height: 40px; border-radius: 4px; border: 1px solid rgba(255,255,255,0.2);">`;
                container.appendChild(div);
            }
            reader.readAsDataURL(input.files[i]);
        }
        let clearBtn = document.createElement('div');
        clearBtn.onclick = () => removePhoto(idx);
        clearBtn.innerHTML = '×';
        clearBtn.style.cssText = 'background: red; color: white; border-radius: 50%; width: 18px; height: 18px; display: flex; align-items: center; justify-content: center; font-size: 12px; cursor: pointer; font-weight: bold; line-height: 1; margin-top: -5px; margin-left: -5px; z-index: 2; box-shadow: 0 2px 4px rgba(0,0,0,0.5);';
        container.appendChild(clearBtn);
    }
}

function removePhoto(idx) {
    let input = document.getElementById('file_' + idx);
    let container = document.getElementById('preview_container_' + idx);
    input.value = ''; // clear the file
    container.innerHTML = '';
}

/* A translation, or the key itself if the pack has not loaded (never undefined on screen). */
function woT(key, vars) {
    return typeof t === 'function' ? t(key, vars || {}) : key;
}

/* ---- Step times (2026-12-24): one clock per order, each tick sent when it is made. The server works the steps out ---- */
let woTiming = { expected_mins: 0, steps: [], started_at: null, server_now: null };
let woClockSkew = 0;                      /* the server's clock minus this one; both read as plain wall time */
let woTickQueue = Promise.resolve();      /* one tick after the other, so "ticked, taken back" arrives in that order */
const woTickPending = {};                 /* tasks whose own tick is still on its way: an answer about another one leaves them alone */

function woWall(stamp) { return stamp ? Date.parse(String(stamp).replace(' ', 'T') + 'Z') : null; }
function woServerNow() { return Date.now() + woClockSkew; }
function woElapsed() { return woTiming.started_at ? (woServerNow() - woWall(woTiming.started_at)) / 1000 : null; }
function woClockText(secs) {
    const s = Math.max(0, Math.floor(secs)), p = function (n) { return String(n).padStart(2, '0'); };
    return s >= 3600 ? Math.floor(s / 3600) + ':' + p(Math.floor(s / 60) % 60) + ':' + p(s % 60) : Math.floor(s / 60) + ':' + p(s % 60);
}

function woTimingApply(timing) {
    woTiming = timing;
    woClockSkew = woWall(timing.server_now) - Date.now();
    timing.steps.forEach(function (s) {
        if (s.ticked_at && !woTickPending[s.task]) woSetTask(s.task, true);   /* also one ticked on a phone meanwhile */
        const el = document.getElementById('wo_took_' + s.task);
        if (el) el.textContent = s.mins === null ? '' : ' · ' + woT('wo.step.took', { mins: s.mins }) + (s.by ? ' · ' + s.by : '');
    });
}

function woClockTick() {
    const el = document.getElementById('wo_clock');
    if (el && woTiming.started_at) el.textContent = woClockText(woElapsed());
}

/* A tick the server cannot be told of now keeps its time in the form and goes with it. One it refuses is put back. */
function woTickSend(idx, on) {
    const at = document.getElementById('at_' + idx);
    const holder = woDraftHolder();
    if (!holder) return;
    if (at) at.value = on ? new Date(woServerNow()).toISOString().slice(0, 19) : '';
    scheduleDraftSave();
    woTickPending[idx] = (woTickPending[idx] || 0) + 1;
    woTickQueue = woTickQueue.then(function () {
        return fetch('/api/companion/work_order.php', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.WCC_CSRF || '' },
            body: JSON.stringify({ action: 'tick', wo_id: parseInt(holder.getAttribute('data-wo-id'), 10), task: idx, completed: on, csrf: window.WCC_CSRF || '' })
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (j) {
                woTickPending[idx]--;
                if (res.status === 200 && j.data && j.data.timing) {
                    if (at) at.value = '';
                    woTimingApply(j.data.timing);
                } else if (res.status >= 400 && res.status < 500) {
                    if (at) at.value = '';
                    woSetTask(idx, !on);
                    showToast(j.message || woT('wo.tick.err.not_saved'), 'warning', 6000);
                } else { throw new Error('HTTP ' + res.status); }
            });
        }).catch(function () {
            woTickPending[idx] = 0;
            if (!on) woSetTask(idx, true);   /* a tick only the server knows cannot be taken back without it */
            showToast(woT(on ? 'wo.tick.kept_here' : 'wo.tick.err.not_saved'), 'warning', 6000);
        });
    });
}

/* ---- F022: the real start and end, offered only while "Completed" is chosen ---- */
function woRetroSync() {
    const status = document.getElementById('wo_status');
    const box = document.getElementById('wo_retro_box');
    const chk = document.getElementById('wo_retro_times');
    const fields = document.getElementById('wo_retro_fields');
    if (!box || !chk || !fields) return;
    const completing = !status || status.value === 'Completed';
    box.hidden = !completing;
    if (!completing) chk.checked = false;
    fields.hidden = !chk.checked;
    ['wo_retro_start', 'wo_retro_end'].forEach(function (id) {
        const inp = document.getElementById(id);
        if (inp) inp.disabled = !chk.checked;
    });
}

/* The value as ISO (2026-10-12T09:15). The page-wide picker (js/wcc-ui.js) shows m/d/Y H:i and keeps the ISO
   value in data-iso; without it the input is a native datetime-local whose value already is ISO. */
function woRetroIso(id) {
    const el = document.getElementById(id);
    if (!el) return '';
    return (el.dataset && el.dataset.iso) || el.value || '';
}

/* ---- F021: the draft - saved while typing, restored on return, removed when the form is submitted ---- */
let woDraftTimer = null;
let woDraftStopped = false;   /* the form was submitted, or the order closed elsewhere */
let woDraftQuiet = false;     /* a draft is being applied: applying it must not save it straight back */

function woDraftHolder() { return document.getElementById('wo_draft_state'); }

function woDraftStatus(text) {
    const el = document.getElementById('wo_draft_status');
    if (el) el.textContent = text;
}

function woDraftShowDiscard(show) {
    const wrap = document.getElementById('wo_draft_discard_wrap');
    if (wrap) wrap.hidden = !show;
}

/* "2026-10-12 14:05:33" -> "14:05" (the server's clock; the date is today's while the form is open) */
function woDraftClock(stamp) {
    const m = /(\d{2}:\d{2})(:\d{2})?$/.exec(String(stamp || ''));
    return m ? m[1] : String(stamp || '');
}

function woDraftCollect() {
    const val = function (id) { const el = document.getElementById(id); return el ? el.value : ''; };
    const retro = document.getElementById('wo_retro_times');
    const ticks = [];
    document.querySelectorAll('input[id^="chk_"]').forEach(function (c) {
        if (c.checked && !c.disabled) ticks.push(parseInt(c.id.slice(4), 10));
    });
    const consume = [];
    document.querySelectorAll('input[name="consume_parts[]"]').forEach(function (c) {
        if (c.checked && !c.disabled) consume.push(parseInt(c.value, 10));
    });
    return {
        action_taken: val('wo_action_taken'),
        status: val('wo_status') || 'Completed',
        retro_on: !!(retro && retro.checked),
        retro_start: woRetroIso('wo_retro_start'),
        retro_end: woRetroIso('wo_retro_end'),
        used_parts: selectedUsedParts.map(function (p) { return { id: parseInt(p.part_id, 10), qty: parseInt(p.qty, 10) || 1 }; }),
        consume: consume,
        checklist: ticks,
        fast_reason: val('wo_fast_reason')
    };
}

function woDraftPost(action, extra) {
    const holder = woDraftHolder();
    const body = Object.assign({ action: action, wo_id: parseInt(holder ? holder.getAttribute('data-wo-id') : '0', 10), csrf: window.WCC_CSRF || '' }, extra || {});
    return fetch('/api/autosave.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.WCC_CSRF || '' },
        body: JSON.stringify(body)
    }).then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (j) { return { code: res.status, json: j || {} }; });
    });
}

function woDraftSaveNow() {
    if (woDraftStopped) return;
    woDraftStatus(woT('wo.takeover.draft_saving'));
    woDraftPost('save', { draft: woDraftCollect() }).then(function (r) {
        if (woDraftStopped) return;
        if (r.code === 200) {
            woDraftStatus(woT('wo.takeover.draft_saved', { time: woDraftClock(r.json.saved_at) }));
            woDraftShowDiscard(true);
        } else if (r.code === 401 || r.code === 403) {
            woDraftStatus(woT('wo.takeover.draft_session'));
        } else if (r.code === 409) {
            woDraftStopped = true;
            woDraftStatus(woT('wo.takeover.draft_closed'));
        } else if (r.code === 413) {
            woDraftStatus(woT('wo.takeover.draft_too_large'));
        } else {
            woDraftStatus(woT('wo.takeover.draft_failed'));
        }
    }).catch(function () { woDraftStatus(woT('wo.takeover.draft_failed')); });
}

function scheduleDraftSave() {
    if (woDraftStopped || woDraftQuiet || !woDraftHolder()) return;
    clearTimeout(woDraftTimer);
    woDraftTimer = setTimeout(woDraftSaveNow, 1500);
}

/* A checklist line ticked or unticked the way press-and-hold does it - text only, no markup. */
function woSetTask(idx, on) {
    const chk = document.getElementById('chk_' + idx);
    const container = document.getElementById('task_label_' + idx);
    const text = document.getElementById('task_text_' + idx);
    if (!chk || chk.disabled || !container || !text) return;
    chk.checked = on;
    container.style.opacity = on ? '1' : '0.6';
    container.style.filter = on ? 'none' : 'grayscale(1)';
    text.style.color = on ? '#10b981' : '#f8fafc';
    const marked = text.textContent.includes('✔️');
    if (on && !marked) text.textContent = '✔️ ' + text.textContent;
    if (!on && marked) text.textContent = text.textContent.replace('✔️ ', '');
}

/* Put a stored draft back into the form. Every field is checked for its type and rebuilt with .value /
   .checked / textContent; a part is taken from this page's own parts list by id, so its name and stock are the
   server's, not the draft's. */
function woDraftApply(d) {
    if (!d || typeof d !== 'object' || Array.isArray(d)) return false;
    woDraftQuiet = true;
    try {
        const text = document.getElementById('wo_action_taken');
        if (text && typeof d.action_taken === 'string') text.value = d.action_taken;
        const status = document.getElementById('wo_status');
        if (status && typeof d.status === 'string' && Array.prototype.some.call(status.options, function (o) { return o.value === d.status; })) {
            status.value = d.status;
        }
        const retro = document.getElementById('wo_retro_times');
        if (retro) retro.checked = d.retro_on === true;
        /* applied on DOMContentLoaded BEFORE js/wcc-ui.js turns these into its picker (its listener is added
           later), so the native ISO value set here is the one the picker starts from */
        ['retro_start', 'retro_end'].forEach(function (k) {
            const el = document.getElementById('wo_' + k);
            if (el && typeof d[k] === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(d[k])) el.value = d[k];
        });
        woRetroSync();
        if (Array.isArray(d.used_parts)) {
            selectedUsedParts = [];
            d.used_parts.forEach(function (p) {
                const id = parseInt(p && p.id, 10);
                const part = allPartsData.find(function (x) { return parseInt(x.part_id, 10) === id; });
                if (part && !selectedUsedParts.some(function (s) { return parseInt(s.part_id, 10) === id; })) {
                    selectedUsedParts.push(Object.assign({}, part, { qty: parseInt(p.qty, 10) || 1 }));
                }
            });
            renderSelectedUsedParts();
        }
        if (Array.isArray(d.consume)) {
            document.querySelectorAll('input[name="consume_parts[]"]').forEach(function (c) {
                if (!c.disabled) c.checked = d.consume.indexOf(parseInt(c.value, 10)) !== -1;
            });
        }
        /* d.checklist is not applied: the ticks are the server's since each is sent when it is made */
        const reason = document.getElementById('wo_fast_reason');
        if (reason && typeof d.fast_reason === 'string') reason.value = d.fast_reason;
    } finally {
        woDraftQuiet = false;
    }
    return true;
}

/* Discard: the server's copy goes first; the form is cleared only once it has */
function woDraftDiscard() {
    openWccConfirm(woT('wo.takeover.draft_discard_confirm'), function () {
        clearTimeout(woDraftTimer);
        woDraftPost('discard').then(function (r) {
            if (r.code !== 200) { woDraftStatus(woT('wo.takeover.draft_failed')); return; }
            woDraftQuiet = true;
            try {
                const text = document.getElementById('wo_action_taken');
                if (text) text.value = '';
                const status = document.getElementById('wo_status');
                if (status) {
                    const def = Array.prototype.find.call(status.options, function (o) { return o.defaultSelected; }) || status.options[0];
                    if (def) status.value = def.value;
                }
                const retro = document.getElementById('wo_retro_times');
                if (retro) retro.checked = false;   /* the picker keeps its own value; switched off, it is not sent */
                woRetroSync();
                selectedUsedParts = [];
                renderSelectedUsedParts();
                document.querySelectorAll('input[name="consume_parts[]"]').forEach(function (c) { if (!c.disabled) c.checked = false; });
                const reason = document.getElementById('wo_fast_reason');
                if (reason) reason.value = '';   /* the ticks stay: they are the order's, not the draft's */
            } finally {
                woDraftQuiet = false;
            }
            woDraftStatus(woT('wo.takeover.draft_discarded'));
            woDraftShowDiscard(false);
        }).catch(function () { woDraftStatus(woT('wo.takeover.draft_failed')); });
    }, woT('wo.takeover.draft_discard'));
}

document.addEventListener('DOMContentLoaded', function () {
    /* touchcancel ends a hold like touchend does (the runtime has no data-on-touchcancel) */
    document.querySelectorAll('.task-hold-container[data-hold-idx]').forEach(function (el) {
        el.addEventListener('touchcancel', function () { endHold(parseInt(el.getAttribute('data-hold-idx'), 10)); });
    });

    const status = document.getElementById('wo_status');
    if (status) status.addEventListener('change', woRetroSync);
    const retro = document.getElementById('wo_retro_times');
    if (retro) retro.addEventListener('change', woRetroSync);
    woRetroSync();

    const form = document.getElementById('takeoverForm');
    /* the picker shows m/d/Y H:i; what is sent is the ISO value it keeps (the server reads both) */
    if (form && retro) {
        form.addEventListener('submit', function (e) {
            if (e.defaultPrevented || !retro.checked) return;
            ['wo_retro_start', 'wo_retro_end'].forEach(function (id) {
                const el = document.getElementById(id);
                const iso = woRetroIso(id);
                if (el && iso) el.value = iso;
            });
        });
    }

    /* before the draft: the clock runs and the order's own ticks are on the page */
    const timing = document.getElementById('wo_timing');
    if (timing) {
        woTimingApply(JSON.parse(timing.getAttribute('data-timing')));
        document.querySelectorAll('input[data-ticked="1"]').forEach(function (c) { woSetTask(parseInt(c.id.slice(4), 10), true); });
        if (timing.getAttribute('data-running') === '1') { woClockTick(); setInterval(woClockTick, 1000); }
    }

    const holder = woDraftHolder();
    if (!holder || !form) return;

    const raw = holder.getAttribute('data-draft') || '';
    if (raw !== '') {
        let restored = false;
        try { restored = woDraftApply(JSON.parse(raw)); } catch (e) { restored = false; }
        if (restored) {
            const msg = woT('wo.takeover.draft_restored', { time: woDraftClock(holder.getAttribute('data-saved-at')) });
            woDraftStatus(msg);
            woDraftShowDiscard(true);
            if (typeof showToast === 'function') showToast(msg, 'info', 4000);
        }
    }

    form.addEventListener('input', scheduleDraftSave);
    form.addEventListener('change', scheduleDraftSave);
    /* the page's validator runs first (capture phase); only a submission that really goes stops the saving */
    form.addEventListener('submit', function (e) {
        if (!e.defaultPrevented) { woDraftStopped = true; clearTimeout(woDraftTimer); }
    });
    const discard = document.getElementById('wo_draft_discard');
    if (discard) discard.addEventListener('click', woDraftDiscard);
});
</script>
</body>
</html>

