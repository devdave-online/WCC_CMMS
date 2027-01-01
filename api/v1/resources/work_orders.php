<?php
/**
 * Work Orders / PMs Resource Handler
 * Supports preventive and corrective maintenance
 *
 * The writes follow the web app's rules (audited 2026-10-12, route by route against the UI handler):
 *   POST       creates an ad-hoc work order as the Admin Panel form does (_mgmt/admin_panel.php add_ad_hoc_wo):
 *              the page's own gate (manage_settings), always 'Scheduled', the assignee from the same picker
 *              audience, the assignee told. It used to need only manage_work_orders, so a Technician or an
 *              Engineer could create orders the UI does not let them create - already 'Completed' or
 *              'Missed', fabricating the PM history the compliance figures read.
 *   PUT/PATCH  STARTS a scheduled work order (status 'In Progress'), as the Start button on
 *              _maint/wo_takeover.php does: the qualification check, started_at stamped once, an audit row.
 *              Nothing else. It used to reopen finished orders, mark them Completed with no completer or a
 *              client-chosen completed_date, and reassign or reschedule them - edits no screen offers - all
 *              unaudited. Completing, cancelling and marking missed stay on the work-order screen, which owns
 *              the parts, the checklist and the notes.
 *   DELETE     refused (405). Nothing in the app deletes a work order; this branch hard-deleted any of them,
 *              completed PM history included, and the PM engine then generated a fresh one.
 */

/** A positive integer id from JSON (int or digit string), else null. */
function work_orders_int_id($v): ?int
{
    if (is_int($v)) { return $v > 0 ? $v : null; }
    if (is_string($v) && ctype_digit(trim($v))) { $n = (int)trim($v); return $n > 0 ? $n : null; }
    return null;
}

function handle_work_orders($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('view_work_orders');
            if ($id) {
                $stmt = $pdo->prepare("SELECT wo.*, e.equip_name FROM work_orders wo LEFT JOIN equipment e ON wo.equipment_id = e.equip_id WHERE wo.wo_id = ?");
                $stmt->execute([$id]);
                $wo = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$wo) api_error('Work order not found', 404);
                api_response(true, $wo);
            } else {
                list($page, $per_page, $offset) = get_pagination();

                $status = $_GET['status'] ?? null;
                $equip_id = $_GET['equip_id'] ?? null;

                $sql = "SELECT wo.*, e.equip_name FROM work_orders wo LEFT JOIN equipment e ON wo.equipment_id = e.equip_id WHERE 1=1";
                $params = [];

                if ($status) {
                    $sql .= " AND wo.status = ?";
                    $params[] = $status;
                }
                if ($equip_id) {
                    $sql .= " AND wo.equipment_id = ?";
                    $params[] = $equip_id;
                }

                // History (Completed): most recently completed first. Otherwise schedule order.
                if ($status !== null && strcasecmp((string)$status, 'Completed') === 0) {
                    $sql .= " ORDER BY COALESCE(wo.completed_date, wo.started_at, wo.scheduled_date) DESC LIMIT ? OFFSET ?";
                } else {
                    $sql .= " ORDER BY wo.scheduled_date DESC LIMIT ? OFFSET ?";
                }
                $params[] = $per_page;
                $params[] = $offset;

                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // Basic meta
                $meta = [
                    'page' => $page,
                    'per_page' => $per_page,
                    'returned' => count($items)
                ];
                api_response(true, $items, '', 200, $meta);
            }
            break;

        case 'POST':
            /* 2026-10-12: the gate of the only screens that create one (_mgmt/admin_panel.php:7 and
               _mgmt/app_settings.php:7). manage_work_orders is what RUNS work orders (wo_takeover.php:8). */
            require_api_perm('manage_settings');
            $input = (array)$input;
            unset($input['csrf']);   /* a cookie session's token may ride in the body; it is not a field */
            /* a work order is born Scheduled; everything after that is recorded as it happens, by the screen
               that does it - a body that names a later state would be fabricating history */
            if (array_key_exists('status', $input) && !(is_string($input['status']) && strcasecmp($input['status'], 'Scheduled') === 0)) {
                api_error("A new work order is always 'Scheduled'. Starting, completing, cancelling and marking missed "
                    . 'happen on the work-order screen (/_maint/wo_takeover.php), which records who did it and when', 422);
            }
            $woFields = ['title', 'description', 'equip_id', 'assigned_to', 'scheduled_date', 'checklist_id', 'level_id', 'status'];
            $unknown = array_values(array_diff(array_keys($input), $woFields));
            if ($unknown) {
                api_error('Not accepted when creating a work order: ' . implode(', ', $unknown)
                    . '. Accepted (as on the Admin Panel ad-hoc form): ' . implode(', ', array_slice($woFields, 0, 7))
                    . '. completed_*, started_at and parts are set by the work-order screen as the work happens', 422);
            }
            foreach ($input as $k => $v) {
                if ($v !== null && !is_scalar($v)) api_error("'$k' must be a single value", 422);
            }

            /* DR-07 A6: the one create function, shared with the Admin Panel's dialog (inc/workorders.php) */
            require_once __DIR__ . '/../../../inc/workorders.php';
            if (empty($input['equip_id'])) api_error('equip_id is required');
            $made = wcc_wo_create_adhoc($pdo, ['title' => $input['title'] ?? '', 'description' => $input['description'] ?? '',
                'equipment_id' => $input['equip_id'], 'assigned_to' => $input['assigned_to'] ?? null, 'scheduled_date' => $input['scheduled_date'] ?? '',
                'level_id' => $input['level_id'] ?? null] + array_intersect_key($input, ['checklist_id' => 1]), (int)($_SESSION['user_id'] ?? 0), 'REST v1');
            if (!$made['ok']) api_error($made['message'], $made['error'] === 'failed' ? 500 : 422);
            $wo_id = $made['wo_id'];
            /* OP-106: the checklist that was taken, and the open lower orders this one replaced */
            api_response(true, ['wo_id' => $wo_id, 'checklist_id' => $made['checklist_id'] ?? null, 'covers' => $made['covers'] ?? []], 'Work order created', 201);
            break;

        case 'PUT':
        case 'PATCH':
            require_api_perm('manage_work_orders');
            $woId = (int)$id;
            if ($woId <= 0) api_error('Work Order ID required');
            $input = (array)$input;
            unset($input['csrf']);   /* a cookie session's token may ride in the body (verify_pcm_gate.php:248) */
            /* 2026-10-12: no screen edits a work order's title, description, schedule, assignee or completion
               fields - the only edits are Start (wo_takeover.php:64-74) and the close-out form, which owns
               parts, checklist and notes. So the only thing this route does is Start. */
            $other = array_values(array_diff(array_keys($input), ['status']));
            if ($other) {
                api_error('Not editable here: ' . implode(', ', $other) . ". The only change this API makes is status 'In Progress' "
                    . '(start the work); nothing in the app edits a work order\'s other fields once it exists', 422);
            }
            if (!array_key_exists('status', $input)) api_error("No fields to update (send status 'In Progress' to start the work)");

            $cur = $pdo->prepare('SELECT status, assigned_to, started_at FROM work_orders WHERE wo_id = ?');
            $cur->execute([$woId]);
            $curWo = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$curWo) api_error('Work order not found', 404);
            /* the lock of wo_takeover.php:76-78: a finished order is a record, not a draft */
            if (in_array((string)$curWo['status'], ['Completed', 'Cancelled', 'Missed'], true)) {
                api_error('This work order is ' . strtolower((string)$curWo['status']) . ' and locked: it cannot be changed or reopened', 409);
            }

            $want = is_string($input['status']) ? trim((string)$input['status']) : '';
            if (strcasecmp($want, 'In Progress') !== 0) {
                $screen = '/_maint/wo_takeover.php?wo_id=' . $woId;
                if (strcasecmp($want, 'Completed') === 0) {
                    api_error('Complete it on the work-order screen (' . $screen . ') or in the companion app: completing consumes the '
                        . 'parts used, holds the checklist to its expected time and records who completed it and when - none of '
                        . 'which this API can attest', 422);
                }
                if (strcasecmp($want, 'Cancelled') === 0 || strcasecmp($want, 'Missed') === 0) {
                    api_error('Cancel it or mark it missed on the work-order screen (' . $screen . '), which keeps the reason with the order', 422);
                }
                if (strcasecmp($want, 'Scheduled') === 0) {
                    api_error("'Scheduled' is where a work order begins; nothing in the app moves one back to it", 422);
                }
                api_error("status can only be 'In Progress' here (start the work)", 422);
            }
            if ((string)$curWo['status'] === 'In Progress') {
                api_response(true, null, 'Work order is already in progress');   /* data stays null: the shape this route always had */
            }

            /* OP-101 D (David 2026-11-04): a qualification check warns and records here as on a ticket; nobody is stopped. */
            require_once __DIR__ . '/../../../inc/pcm_gate.php';
            require_once __DIR__ . '/../../../inc/workorders.php';
            $caller = (int)($_SESSION['user_id'] ?? 0);
            pcm_gate_recorded($pdo, $caller, ['wo_id' => $woId], 'wo.start', (string)$woId);

            /* started_at is stamped once (the companion's COALESCE): a repeated start never moves the clock that
               elapsed-time KPIs and the checklist timer read. The status guard makes a race lose, not overwrite.
               OP-97 A, B (David 2026-11-04): Start claims an order nobody holds, and never takes one from its holder. */
            $holder = wcc_wo_holder($pdo, $curWo) ?? ($caller > 0 ? $caller : null);
            $upd = $pdo->prepare("UPDATE work_orders SET status = 'In Progress', started_at = COALESCE(started_at, NOW()), assigned_to = ? WHERE wo_id = ? AND status = 'Scheduled'");
            $upd->execute([$holder, $woId]);
            if ($upd->rowCount() === 0) api_error('The work order changed while this request ran; read it again', 409);
            $st = $pdo->prepare('SELECT started_at FROM work_orders WHERE wo_id = ?');
            $st->execute([$woId]);
            $startedAt = $st->fetchColumn();
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('work_order.start', 'work_orders', (string)$woId,
                ['status' => $curWo['status'], 'started_at' => $curWo['started_at']],
                ['status' => 'In Progress', 'started_at' => $startedAt], 'REST v1 start');
            api_response(true, null, 'Work started');
            break;

        case 'DELETE':
            /* 2026-10-12: no screen deletes a work order (grep 'DELETE FROM work_orders': only this route did). A
               deleted PM order took its completion record with it and the PM engine regenerated an open one. */
            api_error('Work orders are not deleted: the record is the maintenance history. To take one out of the plan, '
                . 'set it Cancelled on the work-order screen (/_maint/wo_takeover.php' . ((int)$id > 0 ? '?wo_id=' . (int)$id : '') . ')', 405);
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
