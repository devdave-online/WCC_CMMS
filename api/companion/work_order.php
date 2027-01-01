<?php
/**
 * Companion App — work order start / tick / complete (JSON). The order's web page sends its ticks here too.
 *
 * Complementary to web `_maint/wo_takeover.php` form posts, which start and close an order on the PC.
 *
 * POST JSON:
 *   { "action": "start", "wo_id": 35 }
 *   { "action": "tick", "wo_id": 35, "task": 0, "completed": true }    one task ticked, or one's own tick taken back
 *   { "action": "complete", "wo_id": 35, "notes": "...",
 *     "parts_consumed": [ { "part_id": 10, "qty": 1 } ],
 *     "fast_reason": "...", "checklist_data": [ { "completed": true, "ticked_at": "..." }, ... ] }
 *     Stock never refuses it (OP-101 A): the order keeps the quantity entered, the ledger what left the shelf. Every success
 *     answer to it carries "parts_notice": what did not leave the shelf as entered, in the person's language, or null.
 *
 * GET ?wo_id=35  → full WO row + equip_name + timing (the clock, the target, each step's time)
 * The whole contract: docs/COMPANION_APP_CHANGES.md, section 15.
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';
require_once __DIR__ . '/../../inc/audit.php';
require_once __DIR__ . '/../../inc/i18n.php';   /* __() below - loaded here, not assumed */
$pdo = get_wcc_db_connection();

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        api_guard_perm('view_work_orders');
        $wo_id = (int)($_GET['wo_id'] ?? 0);
        if ($wo_id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'wo_id required']);
            exit;
        }
        $stmt = $pdo->prepare(
            "SELECT w.*, e.equip_name
             FROM work_orders w
             LEFT JOIN equipment e ON w.equipment_id = e.equip_id
             WHERE w.wo_id = ?"
        );
        $stmt->execute([$wo_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['status' => 'error', 'message' => 'Work order not found']);
            exit;
        }
        require_once __DIR__ . '/../../inc/wo_times.php';
        require_once __DIR__ . '/../../inc/pm_overlap.php';
        /* OP-106: the levels it holds, and the orders it replaced */
        $covers = $pdo->prepare('SELECT wo_id, title, scheduled_date FROM work_orders WHERE covered_by_wo_id = ? ORDER BY wo_id');
        $covers->execute([$wo_id]);
        echo json_encode(['status' => 'success', 'data' => $row + ['timing' => wcc_wo_timing($pdo, $row), 'levels' => wcc_wo_levels($pdo, $wo_id),
            'covers' => array_map(static fn(array $c): array => ['wo_id' => (int)$c['wo_id']] + $c, $covers->fetchAll(PDO::FETCH_ASSOC))]]);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
        exit;
    }

    /* OP-97 C: a supervisor closes orders without running them. A tick asks below, with its own answer for a queued one. */
    api_guard_login();
    $data = json_decode((string)file_get_contents('php://input'), true);
    $data = is_array($data) ? $data : [];
    if (($data['action'] ?? '') !== 'tick' && !can('supervise_work_orders')) {
        api_guard_perm('manage_work_orders');
    }
    require_once __DIR__ . '/../../inc/workorders.php';
    require_once __DIR__ . '/../../inc/wo_times.php';
    /* OP-83 (David, 2026-10-21): the JSON CSRF check every submit_* endpoint applies. A cookie session must send the
       token; the app, authenticated by its header (Basic, API key, paired-device token), is exempt as everywhere. */
    require_once __DIR__ . '/../../inc/csrf.php';
    wcc_csrf_require_json(is_string($data['csrf'] ?? null) ? $data['csrf'] : null);
    $action = $data['action'] ?? '';
    $wo_id = (int)($data['wo_id'] ?? 0);
    /* refusals are not 200s (X-09): a queued action's answer is kept with its id, and the app reads the code */
    if ($wo_id <= 0 || $action === '') {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'reason' => 'bad_request', 'message' => 'action and wo_id required']);
        exit;
    }
    if (!in_array($action, ['start', 'tick', 'complete'], true)) {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'reason' => 'unknown_action', 'message' => 'Unknown action']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM work_orders WHERE wo_id = ?");
    $stmt->execute([$wo_id]);
    $wo = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$wo) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'reason' => 'not_found', 'message' => 'Work order not found']);
        exit;
    }
    $user_id = (int)$_SESSION['user_id'];

    /* X-09 step 10 (David 2026-10-22, Q15 "the same design for work orders"): a start or a completion the phone queued
       is taken once - a resend gets the first answer back - and keeps when it was made. A completion made before the
       order was started is stored at the server's time, the phone's claim kept beside it and flagged. */
    require_once __DIR__ . '/../../inc/client_actions.php';
    $ca = wcc_client_action_start($pdo, 'wo.' . $action, $user_id,
        $action === 'complete' && !empty($wo['started_at']) ? (string)$wo['started_at'] : null, 'before_start');


    /* The status is read again under a row lock: a completion from the PC and one from the phone at the same moment
       complete the order once and take its parts once. */
    $pdo->beginTransaction();
    $lock = $pdo->prepare("SELECT * FROM work_orders WHERE wo_id = ? FOR UPDATE");
    $lock->execute([$wo_id]);
    $wo = $lock->fetch(PDO::FETCH_ASSOC) ?: $wo;
    $closedAs = wcc_client_action_after_state((string)$wo['status']);   /* completed / cancelled / missed, else null */
    $source = wcc_csrf_is_api_client_request() ? 'phone' : 'pc';

    /* Step times (2026-12-24): one tick, or one's own taken back. It rings nobody and never reaches the review list: Complete
       carries the times again. What refuses it live answers 200 with after_state when it was queued, like the other entries. */
    if ($action === 'tick') {
        $made = $ca !== null ? ['made_at' => $ca['made_at'], 'claimed' => $ca['made_claimed'], 'flag' => $ca['made_flag']]
                             : ['made_at' => (string)$pdo->query('SELECT NOW()')->fetchColumn(), 'claimed' => null, 'flag' => ''];
        $idx = is_int($data['task'] ?? null) || (is_string($data['task'] ?? null) && ctype_digit($data['task'])) ? (int)$data['task'] : -1;
        $on = !empty($data['completed']);
        $refusal = $closedAs !== null ? ['code' => 'closed', 'http' => 409, 'message' => __('wo.close.err.closed')]
            : wcc_wo_close_refusal($pdo, $wo, $user_id, can('manage_work_orders'), can('supervise_work_orders'));
        if ($refusal === null && !isset(wcc_wo_tasks($wo['checklist_data'])[$idx])) {
            $refusal = ['code' => 'bad_task', 'http' => 422, 'message' => __('wo.tick.err.bad_task')];
        }
        if ($refusal === null && empty($wo['started_at'])) {
            $refusal = ['code' => 'not_started', 'http' => 409, 'message' => __('wo.close.err.not_started')];
        }
        $already = false;
        if ($refusal === null) {
            $done = wcc_wo_step_tick($pdo, $wo, $idx, $on, $user_id, $source, $made);
            $already = $done['already'];
            if ($done['code'] !== '') {
                $refusal = ['code' => $done['code'], 'http' => 409, 'message' => __('wo.tick.err.' . $done['code'])];
            }
        }
        if ($refusal !== null) {
            if ($ca === null || $refusal['code'] === 'bad_task') {
                $pdo->rollBack();
                http_response_code($refusal['http']);
                echo json_encode(['status' => 'error', 'reason' => $refusal['code'], 'message' => $refusal['message']]);
                exit;
            }
            $after = $closedAs ?? 'refused';
            wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id, $after);
            $pdo->commit();
            echo json_encode(['status' => 'success', 'after_state' => $after, 'reason' => $refusal['code'], 'message' => $refusal['message'],
                              'data' => ['wo_id' => $wo_id, 'task' => $idx, 'completed' => $on, 'already' => false, 'timing' => wcc_wo_timing($pdo, $wo)]]);
            exit;
        }
        wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id);
        $pdo->commit();
        $lock = $pdo->prepare('SELECT * FROM work_orders WHERE wo_id = ?');
        $lock->execute([$wo_id]);
        echo json_encode(['status' => 'success', 'after_state' => null,
                          'data' => ['wo_id' => $wo_id, 'task' => $idx, 'completed' => $on, 'already' => $already,
                                     'timing' => wcc_wo_timing($pdo, $lock->fetch(PDO::FETCH_ASSOC) ?: $wo)]]);
        exit;
    }

    /* X-09 I (David 2026-11-04): a completion made before the order was marked Missed really happened, so it completes the order,
       if the sender may close it and it passes what every completion must. The history keeps both. */
    $beforeMissed = false;
    if ($closedAs === 'missed' && $action === 'complete' && $ca !== null) {
        $marked = $pdo->prepare("SELECT MAX(created_at) FROM audit_log WHERE action = 'work_order.missed' AND entity_type = 'work_orders' AND entity_id = ?");
        $marked->execute([(string)$wo_id]);
        $markedAt = (string)$marked->fetchColumn();
        $beforeMissed = $markedAt !== '' && strtotime((string)$ca['made_at']) < strtotime($markedAt);
    }

    if ($closedAs !== null && !$beforeMissed) {
        if ($ca === null) {
            /* the PC (or an app build without action ids): refused as before, now with a code */
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode(['status' => 'error', 'reason' => 'closed',
                              'message' => $action === 'start' ? 'Work order is locked' : 'Work order is already closed']);
            exit;
        }
        /* Q1/Q5: kept and marked - it reopens nothing, takes no parts and rings nobody. What the phone sent is kept
           whole with it, so a supervisor can still see it (the review list, step 12). */
        $pdo->prepare('INSERT INTO audit_log (actor_user_id, action, entity_type, entity_id, after_json, notes) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$user_id, $action === 'complete' ? 'work_order.complete_also' : 'work_order.start_late', 'work_orders', (string)$wo_id,
                       json_encode(['made_at' => $ca['made_at'], 'made_claimed' => $ca['made_claimed'], 'made_flag' => $ca['made_flag'],
                                    'status_then' => $wo['status'], 'client_action_id' => $ca['id'],
                                    'notes' => mb_substr(trim((string)($data['notes'] ?? '')), 0, 2000),
                                    'parts_claimed' => is_array($data['parts_consumed'] ?? null) ? $data['parts_consumed'] : [],
                                    'checklist_data' => $data['checklist_data'] ?? null], JSON_UNESCAPED_UNICODE),
                       $action === 'complete' ? 'Completed on the phone after the order was ' . strtolower((string)$wo['status']) . ' - kept, nothing taken from stock'
                                              : 'Started on the phone after the order was ' . strtolower((string)$wo['status']) . ' - kept, nothing changed']);
        wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id, $closedAs);
        $pdo->commit();
        /* a queued entry that arrived late is work recorded too, as on a ticket */
        require_once __DIR__ . '/../../inc/pcm_gate.php';
        pcm_gate_recorded($pdo, $user_id, ['wo_id' => $wo_id], $action === 'complete' ? 'wo.complete' : 'wo.start', (string)$wo_id);
        echo json_encode(['status' => 'success', 'after_state' => $closedAs,
                          'message' => 'Kept with the work order - it was already ' . strtolower((string)$wo['status']) . ', so nothing changed.',
                          'data' => ['wo_id' => $wo_id, 'status' => $wo['status']]] + ($action === 'complete' ? ['parts_notice' => null] : []));
        exit;
    }

    if ($action === 'start') {
        /* started when it was pressed on the phone. OP-97 A, B (David 2026-11-04): Start claims an order nobody holds, and never
           takes one from its holder; the audit says who pressed it. */
        $holder = wcc_wo_holder($pdo, $wo) ?? $user_id;
        $pdo->prepare(
            "UPDATE work_orders
             SET started_at = COALESCE(started_at, ?, NOW()),
                 status = 'In Progress',
                 assigned_to = ?
             WHERE wo_id = ?"
        )->execute([$ca['made_at'] ?? null, $holder, $wo_id]);
        wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id);
        $pdo->commit();

        /* OP-101 D (David 2026-11-04): a qualification check warns and records here as on a ticket; nobody is stopped */
        require_once __DIR__ . '/../../inc/pcm_gate.php';
        $gateNotice = pcm_gate_recorded($pdo, $user_id, ['wo_id' => $wo_id], 'wo.start', (string)$wo_id);

        wcc_audit_log(
            'work_order.start',
            'work_orders',
            (string)$wo_id,
            ['status' => $wo['status']],
            ['status' => 'In Progress', 'assigned_to' => $holder, 'started_by' => $user_id] + ($ca !== null ? ['made_at' => $ca['made_at'], 'client_action_id' => $ca['id']] : []),
            'Companion start work'
        );

        echo json_encode(['status' => 'success', 'message' => 'Work started', 'gate_notice' => $gateNotice, 'data' => ['wo_id' => $wo_id, 'status' => 'In Progress']]);
        exit;
    }

    /* complete */
    $notes = trim((string)($data['notes'] ?? ''));
    $parts = $data['parts_consumed'] ?? [];
    if (!is_array($parts)) $parts = [];

    /* OP-97 and OP-99 J: who may close it, and what every completion must show. A completion queued on the phone that fails is kept
       and marked and the order stays as it is (OP-97 E: the rule for late entries); a live call gets the refusal. */
    $woNow = $beforeMissed ? ['status' => 'In Progress'] + $wo : $wo;
    $serverNow = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $merged = wcc_wo_steps_merge($pdo, $wo, $data['checklist_data'] ?? null, $user_id, $serverNow);
    $tasks = $merged['tasks'];
    $fastReason = is_scalar($data['fast_reason'] ?? null) ? mb_substr(trim((string)$data['fast_reason']), 0, WCC_WO_FAST_REASON_MAX) : '';
    $checkedAt = (string)($ca['made_at'] ?? $serverNow);
    $elapsed = !empty($wo['started_at']) ? (int)strtotime($checkedAt) - (int)strtotime((string)$wo['started_at']) : null;
    $refusal = wcc_wo_close_refusal($pdo, $woNow, $user_id, can('manage_work_orders'), can('supervise_work_orders'))
        ?? wcc_wo_completion_refusal($woNow, $tasks, $elapsed, $notes, $fastReason);
    if ($refusal !== null) {
        if ($ca === null) {
            $pdo->rollBack();
            http_response_code($refusal['http']);
            echo json_encode(['status' => 'error', 'reason' => $refusal['code'], 'message' => $refusal['message']]
                             + array_intersect_key($refusal, ['actual_mins' => 1, 'expected_mins' => 1]));
            exit;
        }
        $pdo->prepare('INSERT INTO audit_log (actor_user_id, action, entity_type, entity_id, after_json, notes) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$user_id, 'work_order.complete_refused', 'work_orders', (string)$wo_id,
                       json_encode(['made_at' => $ca['made_at'], 'made_claimed' => $ca['made_claimed'], 'made_flag' => $ca['made_flag'], 'reason' => $refusal['code'],
                                    'status_then' => $wo['status'], 'client_action_id' => $ca['id'], 'notes' => mb_substr($notes, 0, 2000),
                                    'parts_claimed' => $parts, 'checklist_data' => $data['checklist_data'] ?? null], JSON_UNESCAPED_UNICODE),
                       'Completed on the phone, refused (' . $refusal['code'] . ') - kept, nothing taken from stock']);
        wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id, 'refused');
        $pdo->commit();
        require_once __DIR__ . '/../../inc/pcm_gate.php';
        pcm_gate_recorded($pdo, $user_id, ['wo_id' => $wo_id], 'wo.complete', (string)$wo_id);
        echo json_encode(['status' => 'success', 'after_state' => 'refused', 'reason' => $refusal['code'], 'message' => $refusal['message'],
                          'parts_notice' => null, 'data' => ['wo_id' => $wo_id, 'status' => $wo['status']]] + array_intersect_key($refusal, ['actual_mins' => 1, 'expected_mins' => 1]));
        exit;
    }
    $checklist_json = $tasks !== [] ? wcc_wo_tasks_json($tasks) : $wo['checklist_data'];
    $fast = wcc_wo_is_fast($tasks, $elapsed);
    $closingSecs = wcc_wo_steps_write($pdo, $wo_id, $merged, $user_id, $source, (string)$wo['started_at'], $checkedAt);

    /* OP-101 A: warn and keep the record. The rules are in inc/parts_consume.php, one set for every door; in this
       transaction, so an order never closes without its parts or the reverse. */
    require_once __DIR__ . '/../../inc/parts_consume.php';
    $partLines = wcc_parts_lines($parts);
    $taken = wcc_parts_take($pdo, (string)$wo_id, $partLines, $user_id, null, 'wo');
    $partsRecord = wcc_parts_order_record($pdo, $partLines, $taken['taken']);
    $partsNotice = $taken['notices'] !== [] ? implode(' ', $taken['notices']) : null;   /* a plain string: the phone reads a flat answer */
    if ($partsRecord !== []) {
        $notes .= ($notes !== '' ? "\n" : '') . 'Parts actually consumed: ' . wcc_parts_order_text($partsRecord);
    }

    $stmt = $pdo->prepare(
        "UPDATE work_orders
         SET status = 'Completed',
             description = CONCAT(IFNULL(description,''), '\n\nTechnician Notes: ', ?),
             parts_list = ?,
             checklist_data = ?,
             completed_date = ?,
             completed_by = ?,
             closing_secs = ?,
             fast_reason = ?
         WHERE wo_id = ?"
    );
    $stmt->execute([$notes, json_encode($partsRecord), $checklist_json, $checkedAt, $user_id, $closingSecs, $fast ? $fastReason : null, $wo_id]);   /* X-09: when it was made */
    wcc_client_action_link($pdo, $ca, 'work_order', (string)$wo_id);
    $pdo->commit();

    /* after the commit: a reorder opens its own transaction, and its failure path rolls back whatever is open */
    wcc_parts_reorder($pdo, $taken['reorder'], $user_id);

    wcc_audit_log(
        'work_order.completed',
        'work_orders',
        (string)$wo_id,
        ['status' => $wo['status']],
        ['status' => 'Completed', 'completed_by' => $user_id] + ($fast ? ['fast_reason' => $fastReason] : []) + ($ca !== null ? ['made_at' => $ca['made_at'], 'client_action_id' => $ca['id']] : []),
        $beforeMissed ? 'Companion complete work, made before the order was marked Missed' : 'Companion complete work'
    );

    /* OP-66: same event as the web page (one bell each, the site's choice, the reader's language) */
    require_once __DIR__ . '/../../inc/notify_events.php';
    $woTitle = $wo['title'] ?? ('WO #' . $wo_id);
    wcc_notify_event_send($pdo, 'wo.completed', ['assignee' => [(int)($wo['assigned_to'] ?? 0)], 'requester' => static fn(): array => wcc_wo_requester($pdo, (int)$wo_id)], (int)$user_id, $fast ? 'wo.completed_fast' : 'wo.completed',
        ['title' => $woTitle, 'id' => (string)$wo_id] + ($fast ? ['reason' => $fastReason] : []), '/_maint/work_orders.php', 'success');

    require_once __DIR__ . '/../../inc/pm_overlap.php';
    wcc_pm_order_closed($pdo, $wo_id);   /* OP-106: the lower jobs it held are done with it */
    /* the proficiency ladder of whoever completed it; logs, never throws */
    require_once __DIR__ . '/../../inc/pcm_experience.php';
    pcm_experience_after_work_order($pdo, (int)$wo_id);
    /* recorded after the fact: never refused, but what the qualification check finds is logged */
    require_once __DIR__ . '/../../inc/pcm_gate.php';
    $gateNotice = pcm_gate_recorded($pdo, $user_id, ['wo_id' => $wo_id], 'wo.complete', (string)$wo_id);

    $lock->execute([$wo_id]);
    echo json_encode([
        'status' => 'success',
        'message' => 'Work order completed', 'gate_notice' => $gateNotice,
        'parts_notice' => $partsNotice,   /* what did not leave the shelf as entered, or null */
        'data' => ['wo_id' => $wo_id, 'status' => 'Completed', 'faster_than_usual' => $fast, 'timing' => wcc_wo_timing($pdo, $lock->fetch(PDO::FETCH_ASSOC) ?: $wo)]
    ]);
    exit;
} catch (PDOException $e) {
    /* not a 200: a 200 stored a failure as the action's answer and the phone dropped the entry; 500 releases the id */
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('[WCC companion work_order] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'reason' => 'server', 'message' => 'Database error']);
}
