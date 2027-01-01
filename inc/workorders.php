<?php
/**
 * WCC CMMS — what "overdue" means for a work order.
 *
 * The dashboard and the Work Orders list each carried their own copy of this rule
 * (`status IN ('Scheduled','In Progress') AND scheduled_date < CURDATE()`), which
 * was wrong in both directions:
 *
 *   - it counted IN PROGRESS work as overdue. A job someone started yesterday and
 *     is still working on today is in flight, not late.
 *
 * A work order is overdue when its scheduled date has passed and nobody has picked
 * it up. Once work starts it stops being overdue; once it is Completed, Missed or
 * Cancelled it is closed (David 2026-10-30, OP-97: "missed is closed, and flagged" -
 * a locked order that counted as overdue for good kept the hub's alert on for ever).
 * Missed has its own flag instead: its badge, the list's filter, the calendar's count.
 */

/** SQL predicate over an aliased work_orders table. */
function wcc_wo_overdue_sql(string $alias = 'w'): string
{
    return "({$alias}.status = 'Scheduled' AND {$alias}.scheduled_date < CURDATE())";
}

/** Same rule, applied to an already-fetched row. $today is the DB's CURDATE(). */
function wcc_wo_is_overdue(array $wo, ?string $today = null): bool
{
    $status = $wo['status'] ?? '';
    if ($status !== 'Scheduled') return false;          // In Progress / Completed / Missed / Cancelled

    $sched = $wo['scheduled_date'] ?? '';
    if ($sched === '' || $sched === null) return false;

    $today = $today ?: date('Y-m-d');
    return strtotime($sched) < strtotime($today);
}

/** Count of overdue work orders, for dashboard badges. */
function wcc_wo_overdue_count(PDO $pdo): int
{
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM work_orders w WHERE " . wcc_wo_overdue_sql('w'))->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ================================================================================ creating an ad-hoc work order */

/**
 * Create one ad-hoc work order (DR-07 A6, David 2026-10-21: "one create function with REST's rules"). The Admin Panel's
 * dialog and REST v1 POST /work-orders both come here; the Admin Panel's own copy used to check only that a title and a
 * date were present, so an unknown machine, a non-date or an assignee nobody may be given work were stored, unaudited.
 *
 * $in: title, description, equipment_id, assigned_to, scheduled_date (YYYY-MM-DD; past dates allowed - an overdue
 * order is legitimate), checklist_id, level_id (OP-106: without checklist_id the closest checklist of that level is taken;
 * checklist_id sent empty means none). Error codes (lang wo.create.err.<code>): title_required, title_too_long,
 * no_equipment, bad_date, bad_assignee, bad_checklist, bad_level, failed. Audited (work_order.create); the assignee is notified.
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool, error:string, message:string, wo_id:string, checklist_id?:?int, covers?:list<int>}
 */
function wcc_wo_create_adhoc(PDO $pdo, array $in, int $actor, string $how): array
{
    require_once __DIR__ . '/i18n.php';
    $fail = static fn(string $code): array => ['ok' => false, 'error' => $code, 'message' => __('wo.create.err.' . $code), 'wo_id' => ''];
    $id = static function ($v): ?int {
        if (is_int($v)) { return $v > 0 ? $v : null; }
        if (is_string($v) && ctype_digit(trim($v))) { $n = (int)trim($v); return $n > 0 ? $n : null; }
        return null;
    };
    $title = is_scalar($in['title'] ?? null) ? trim((string)$in['title']) : '';
    if ($title === '') { return $fail('title_required'); }
    if (mb_strlen($title) > 100) { return $fail('title_too_long'); }   /* refused, never cut short */
    $desc = is_scalar($in['description'] ?? null) ? (string)$in['description'] : '';

    $equipId = $id($in['equipment_id'] ?? null);
    $eq = $pdo->prepare('SELECT 1 FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
    $eq->execute([(int)$equipId]);
    if ($equipId === null || !$eq->fetchColumn()) { return $fail('no_equipment'); }

    $date = is_scalar($in['scheduled_date'] ?? null) ? trim((string)$in['scheduled_date']) : '';
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if ($date === '' || !$d || $d->format('Y-m-d') !== $date) { return $fail('bad_date'); }

    /* the assignee must be someone the picker offers (People Pickers audience 'wo.assignee'): work_orders.assigned_to
       has no foreign key, so an unchecked id would be stored as nobody */
    $assignee = null;
    if (!empty($in['assigned_to'])) {
        $assignee = $id($in['assigned_to']);
        require_once __DIR__ . '/people.php';
        $pickable = array_map('intval', array_column(wcc_people_rows_for_audience($pdo, 'wo.assignee') ?? [], 'user_id'));
        if ($assignee === null || !in_array($assignee, $pickable, true)) { return $fail('bad_assignee'); }
    }

    require_once __DIR__ . '/pm_overlap.php';
    $levelId = null;
    if (!empty($in['level_id'])) {
        $levelId = $id($in['level_id']);
        if ($levelId === null || !isset(wcc_pm_levels($pdo)[$levelId])) { return $fail('bad_level'); }
    }

    /* an attached checklist is snapshotted into the order, with the lower levels it also does */
    $checklistId = null;
    if (!empty($in['checklist_id'])) {
        $checklistId = $id($in['checklist_id']);
        $cl = $pdo->prepare('SELECT 1 FROM pm_checklists WHERE checklist_id = ?');
        $cl->execute([(int)$checklistId]);
        if ($checklistId === null || !$cl->fetchColumn()) { return $fail('bad_checklist'); }
    } elseif ($levelId !== null && !array_key_exists('checklist_id', $in)) {
        $checklistId = wcc_pm_standard($pdo, $equipId, $levelId)['checklist_id'] ?? null;
    }

    try {
        require_once __DIR__ . '/ticketid.php';
        [$woId, $levelId, $covers] = wcc_pm_tx($pdo, static function () use ($pdo, $title, $desc, $equipId, $assignee, $checklistId, $levelId, $date): array {
            $c = wcc_pm_compose($pdo, $equipId, $checklistId, $levelId);
            $woId = wcc_insert_wo($pdo, static function () use ($pdo, $title, $desc, $equipId, $assignee, $c, $date) {
                $pdo->prepare("INSERT INTO work_orders (title, description, equipment_id, assigned_to, parts_list, checklist_data, safety_note, level_id, scheduled_date, status)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Scheduled')")
                    ->execute([$title, $desc, $equipId, $assignee, $c['parts_json'], $c['tasks_json'], $c['safety_note'], $c['level_id'], $date]);
            });
            wcc_wo_levels_write($pdo, (int)$woId, $c);
            $covers = array_filter(wcc_pm_overlap_order_made($pdo, (int)$woId), static fn(array $o): bool => $o['state'] === 'covered' && $o['covered_wo_id'] !== null);
            return [$woId, $c['level_id'], array_values(array_map(static fn(array $o): int => (int)$o['covered_wo_id'], $covers))];
        });
    } catch (Throwable $e) {
        error_log('[WCC workorders] ad-hoc create failed: ' . $e->getMessage());
        return $fail('failed');
    }
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('work_order.create', 'work_orders', (string)$woId, null,
        ['title' => $title, 'equipment_id' => $equipId, 'assigned_to' => $assignee, 'scheduled_date' => $date,
         'checklist_id' => $checklistId, 'level_id' => $levelId, 'status' => 'Scheduled', 'actor' => $actor], $how);
    if ($assignee !== null) {
        require_once __DIR__ . '/notify_events.php';   /* OP-66: who hears it is the site's choice (Notifications page) */
        wcc_notify_event_send($pdo, 'wo.assigned', ['assignee' => [$assignee]], $actor, 'wo.assigned',
            ['title' => $title, 'date' => $date], '/_maint/work_orders.php', 'info');
    }
    return ['ok' => true, 'error' => '', 'message' => '', 'wo_id' => (string)$woId, 'checklist_id' => $checklistId, 'covers' => $covers];
}

/**
 * Who asked for this order (OP-99 D): whoever raised it, read from its create row in the audit trail - work_orders has no such
 * column, and wcc_wo_create_adhoc() is the only door that raises one by hand. Nobody for an order a PM schedule raised.
 * @return list<int>
 */
function wcc_wo_requester(PDO $pdo, int $woId): array
{
    $st = $pdo->prepare("SELECT actor_user_id FROM audit_log WHERE entity_type = 'work_orders' AND entity_id = ? AND action = 'work_order.create' AND actor_user_id IS NOT NULL ORDER BY log_id LIMIT 1");
    $st->execute([(string)$woId]);
    $id = (int)$st->fetchColumn();
    return $id > 0 ? [$id] : [];
}

/* ================================================================================ who may close a work order */

/** The three states that end a work order. */
const WCC_WO_CLOSED_STATES = ['Completed', 'Missed', 'Cancelled'];

/** May this person open the work-order screen (_maint/wo_takeover.php)? Every link to it asks this; the page refuses on its own. */
function wcc_wo_can_open(): bool
{
    return can('manage_work_orders') || can('supervise_work_orders');
}

/**
 * The order as it is now, its row locked until the transaction ends; null when it is gone or closed. A page read it before the click was
 * handled: meanwhile the phone or a second window may have closed or started it.
 * @return array{status:string, started_at:?string, assigned_to:?int}|null
 */
function wcc_wo_lock_live(PDO $pdo, int $woId): ?array
{
    $st = $pdo->prepare('SELECT status, started_at, assigned_to FROM work_orders WHERE wo_id = ? FOR UPDATE');
    $st->execute([$woId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r === false || in_array($r['status'], WCC_WO_CLOSED_STATES, true)) { return null; }
    return ['status' => (string)$r['status'], 'started_at' => $r['started_at'], 'assigned_to' => $r['assigned_to'] === null ? null : (int)$r['assigned_to']];
}

/**
 * Who holds the order: its assignee, if that account still exists (work_orders.assigned_to has no foreign key).
 * @param array<string,mixed> $wo
 */
function wcc_wo_holder(PDO $pdo, array $wo): ?int
{
    $id = (int)($wo['assigned_to'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT 1 FROM users WHERE user_id = ?');
    $st->execute([$id]);
    return $st->fetchColumn() ? $id : null;
}

/**
 * May this person close this order? David, OP-97 (2026-11-04): "only the assignee (and supervisors) may close it". Start makes
 * an order yours; one nobody has started, only a supervisor may close. One In Progress with nobody holding it was started before
 * Start claimed an order, or its holder's account is gone: anyone who runs work orders may close it, or it could never close.
 * Every door asks this: the order's page, the phone. Null means yes.
 * @param array<string,mixed> $wo
 * @return null|array{code:string, http:int, message:string}
 */
function wcc_wo_close_refusal(PDO $pdo, array $wo, int $actor, bool $manages, bool $supervises): ?array
{
    require_once __DIR__ . '/i18n.php';
    $no = static fn(string $code, int $http): array => ['code' => $code, 'http' => $http, 'message' => __('wo.close.err.' . $code)];
    if ($actor <= 0) {
        return $no('no_account', 401);
    }
    if (in_array((string)($wo['status'] ?? ''), WCC_WO_CLOSED_STATES, true)) {
        return $no('closed', 409);
    }
    if (!$manages && !$supervises) {
        return $no('no_permission', 403);
    }
    if ($supervises) {
        return null;
    }
    $holder = wcc_wo_holder($pdo, $wo);
    if ($holder === null) {
        return (string)($wo['status'] ?? '') === 'In Progress' ? null : $no('unassigned', 403);
    }
    return $holder === $actor ? null : $no('not_assignee', 403);
}

/**
 * What completing takes, on every door (OP-99 J, David 2026-11-04: "No skips anywhere, pc or phone, they need the same workflow"):
 * started, every task ticked, a reason when it went faster than the tasks usually take, and a note. Faster was refused until
 * David's step-times decision (2026-12-19: "Warn and ask reason"); tasks without a target yet are not checked. Null means yes.
 * @param array<string,mixed> $wo
 * @param list<array<string,mixed>> $tasks the order's tasks, each with its tick in 'completed'
 * @param int|null $elapsedSecs how long the work took; null when it was never started and no times were stated
 * @param string $fastReason why it went faster; needed only when it did
 * @return null|array{code:string, http:int, message:string, actual_mins?:int, expected_mins?:int}
 */
function wcc_wo_completion_refusal(array $wo, array $tasks, ?int $elapsedSecs, string $notes, string $fastReason = ''): ?array
{
    require_once __DIR__ . '/i18n.php';
    if ($elapsedSecs === null) {
        return ['code' => 'not_started', 'http' => 409, 'message' => __('wo.close.err.not_started')];
    }
    foreach ($tasks as $task) {
        if (empty($task['completed'])) {
            return ['code' => 'tasks_open', 'http' => 422, 'message' => __('wo.complete_checklist')];
        }
    }
    if (wcc_wo_is_fast($tasks, $elapsedSecs) && trim($fastReason) === '') {
        $actualMins = intdiv(max(0, $elapsedSecs), 60);   /* rounded down, as the phone does: 'finished in 30 of 30 minutes' explains nothing */
        $expectedMins = wcc_wo_expected_mins($tasks);
        return ['code' => 'fast_reason_required', 'http' => 422, 'actual_mins' => $actualMins, 'expected_mins' => $expectedMins,
                'message' => __('wo.close.err.fast_reason_required', ['actual' => (string)$actualMins, 'expected' => (string)$expectedMins])];
    }
    if (trim($notes) === '') {
        return ['code' => 'notes_required', 'http' => 422, 'message' => __('wo.close.err.notes_required')];
    }
    return null;
}

/**
 * Did the work take less than its tasks usually take together? Never without a target.
 * @param list<array<string,mixed>> $tasks
 */
function wcc_wo_is_fast(array $tasks, ?int $elapsedSecs): bool
{
    require_once __DIR__ . '/wo_times.php';
    return $elapsedSecs !== null && $elapsedSecs < wcc_wo_expected_mins($tasks) * 60;
}

/**
 * The order's own tasks, with the ticks that were sent. Only the tick is taken from what was sent: a task's words and its
 * expected time stay the order's. $sent is a list, or its JSON from an older client, or nothing (nothing ticked).
 * @param mixed $stored the order's checklist_data
 * @param mixed $sent
 * @return list<array<string,mixed>>
 */
function wcc_wo_tasks_with_ticks($stored, $sent): array
{
    $tasks = is_string($stored) ? json_decode($stored, true) : $stored;
    if (!is_array($tasks)) {
        return [];
    }
    $ticks = is_string($sent) ? json_decode($sent, true) : $sent;
    $out = [];
    foreach (array_values($tasks) as $i => $task) {
        if (!is_array($task)) {
            continue;
        }
        $tick = is_array($ticks) ? ($ticks[$i] ?? null) : null;
        $task['completed'] = is_array($tick) ? !empty($tick['completed']) : !empty($tick);
        $out[] = $task;
    }
    return $out;
}

/**
 * Tell people an order was marked Missed (OP-97 G): its assignee and the machine's Accountable, the site's choice on Notifications.
 * @param array<string,mixed> $wo
 */
function wcc_wo_notify_missed(PDO $pdo, array $wo, int $actor): void
{
    require_once __DIR__ . '/notify_events.php';
    require_once __DIR__ . '/ticket_notify.php';
    $equip = (int)($wo['equipment_id'] ?? 0);
    wcc_notify_event_send($pdo, 'wo.missed', ['assignee' => [(int)($wo['assigned_to'] ?? 0)],
        'accountable' => static fn(): array => wcc_ticket_supervisors($pdo, $equip)], $actor, 'wo.missed',
        ['title' => (string)($wo['title'] ?? ''), 'id' => (string)($wo['wo_id'] ?? '')], '/_maint/work_orders.php?status=Missed', 'warning');
}
