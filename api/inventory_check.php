<?php
/**
 * Inventory checks - JSON API, contract v2 (OB1.5.0, OP-44). Every rule is in inc/inventory_checks.php; the page
 * _mgmt/inventory_checks.php uses this endpoint for the in-place actions (js/inventory-checks.js) and posts the
 * same actions as forms when there is no script.
 *
 *   GET  ?action=status                       the open checks the caller can see: a manager every open check, anyone
 *                                             else the ones they can work on (tick: machines, count/approve: parts)
 *   GET  ?action=check&check_id=N             one check with its items. A part not counted yet carries NO stock
 *                                             figure - the count is blind
 *   POST {action:"start",   kind, scope, ends_at, note}       manage_inventory_checks; scope 'plant' | 'workshop:N' | 'line:N'
 *   POST {action:"found",   check_id, equip_id}               tick_equipment_checks
 *   POST {action:"undo",    check_id, equip_id}               tick_equipment_checks (only a "found")
 *   POST {action:"missing", check_id, equip_id, comment}      tick_equipment_checks; raises a follow-up ticket -> ticket_id
 *   POST {action:"count",   check_id, part_id, counted}       count_stock_checks; replies with the reveal (expected,
 *                                                             difference, tolerance, within)
 *   POST {action:"approve"|"recount", check_id, part_id}      approve_stock_counts, never the counter
 *   POST {action:"close",   check_id}                         manage_inventory_checks; refused while anything is left
 *   POST {action:"extend",  check_id, ends_at}                manage_inventory_checks; only later
 *   POST {action:"abort",   check_id, password}               manage_inventory_checks + the password again (throttled)
 *   POST {action:"tolerance", part_id, tolerance_pct}         manage_inventory
 *
 * Every POST carries the CSRF token (body "csrf" or X-CSRF-Token). Replies keep the v1 envelope: {status:
 * "success"|"error", success, message} plus the result; an error carries `code`, a slug (not_open_expired,
 * items_left, approver_is_counter, ...).
 *
 * WHAT CHANGED FROM v1 (migration 0054's single global check), deliberately:
 *   - the permissions: view_equipment / manage_equipment are replaced by the four check permissions (0063).
 *   - a check is named by check_id. v1's {action:"tick", equip_id, checked} still works: a machine is in at most
 *     one open machine check, so it is found from the machine. v1's status fields `open` and `can_manage` are kept.
 *   - start needs kind, scope and ends_at (a check has a time window); v1's bare {action:"start"} is a 422.
 *   - close / abort need check_id (several checks can be open, on different scopes).
 *   - "restart" is gone (410): abort, then start a new check - the aborted one stays in the history.
 *   - once a window is over every action is refused (409 not_open_expired) and the check reads 'expired'.
 */

require_once __DIR__ . '/../inc/session.php';
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../inc/api_guard.php';
api_guard_login();
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/inventory_checks.php';

/** @param array<string, mixed> $body */
function invchk_reply(int $code, array $body): never
{
    http_response_code($code);
    $ok = ($body['status'] ?? 'error') === 'success';
    echo json_encode(['status' => $ok ? 'success' : 'error', 'success' => $ok] + $body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** @param array<string, mixed> $r a failure from inc/inventory_checks.php */
function invchk_fail(array $r): never
{
    invchk_reply((int)($r['code'] ?? 500), array_diff_key($r, ['ok' => 1, 'code' => 1, 'reason' => 1, 'error' => 1])
        + ['code' => (string)($r['reason'] ?? 'failed'), 'message' => (string)($r['error'] ?? __('invc.err.failed'))]);
}

if (!invc_has_any_perm()) {
    invchk_reply(403, ['code' => 'forbidden', 'message' => __('invc.err.forbidden')]);
}

$pdo    = get_wcc_db_connection();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uid    = (int)($_SESSION['user_id'] ?? 0);

if ($method === 'GET') {
    $action = (string)($_GET['action'] ?? 'status');
    session_write_close();   /* read-only from here on; do not hold the session lock */
    try {
        invc_expire_due($pdo);
        if ($action === 'status') {
            $checks = array_map(static fn(array $c): array => invc_check_public($pdo, $c), invc_visible_open_checks($pdo));
            invchk_reply(200, [
                'status'       => 'success',
                'open'         => $checks !== [],
                'checks'       => $checks,
                'can_manage'   => can(INVC_PERM_MANAGE),
                'access_until' => invc_access_until($pdo),
            ]);
        }
        if ($action === 'check') {
            $id = filter_var($_GET['check_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $c = $id === false ? null : invc_get($pdo, (int)$id);
            if ($c === null) {
                invchk_reply(404, ['code' => 'no_check', 'message' => __('invc.err.no_check')]);
            }
            if (!invc_can_view($c)) {
                invchk_reply(403, ['code' => 'forbidden', 'message' => __('invc.err.forbidden')]);
            }
            $items = array_map(static fn(array $i): array => invc_item_public($i, $uid), invc_items($pdo, (int)$c['check_id'])['rows']);
            invchk_reply(200, ['status' => 'success', 'check' => invc_check_public($pdo, $c), 'items' => $items]);
        }
        invchk_reply(400, ['code' => 'bad_action', 'message' => __('invc.err.bad_action')]);
    } catch (Throwable $e) {
        error_log('[WCC inventory_check] ' . $action . ': ' . $e->getMessage());
        invchk_reply(500, ['code' => 'failed', 'message' => __('invc.err.failed')]);
    }
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    invchk_reply(405, ['code' => 'bad_method', 'message' => __('invc.err.bad_method')]);
}

$data = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($data)) { $data = []; }
wcc_csrf_require_json(is_string($data['csrf'] ?? null) ? $data['csrf'] : null);
if ($uid <= 0) {   /* a session with only a username cannot be audited or re-checked */
    invchk_reply(401, ['code' => 'no_actor', 'message' => __('ticket.unauthorized_expired')]);
}
$action = is_string($data['action'] ?? null) ? $data['action'] : '';
session_write_close();   /* the guards and the token are read; the bcrypt re-check of an abort must not hold the lock */

try {
    $r = invc_dispatch($pdo, $uid, $action, $data);
} catch (Throwable $e) {
    error_log('[WCC inventory_check] ' . $action . ': ' . get_class($e) . ': ' . $e->getMessage());
    invchk_reply(500, ['code' => 'failed', 'message' => __('invc.err.failed')]);
}
if (empty($r['ok'])) {
    invchk_fail($r);
}
$out = ['status' => 'success', 'message' => invc_done_message($action, $r)];
foreach ($r as $k => $v) {
    if ($k === 'ok') { continue; }
    $out[$k] = $k === 'item' && is_array($v) ? invc_item_public($v, $uid) : $v;
}
if ($action === 'tick' && isset($out['item']['state'])) {   /* the v1 reply named the machine and its flag */
    $out['equip_id'] = $out['item']['equip_id'];
    $out['checked'] = $out['item']['state'] === 'found';
}
invchk_reply(200, $out);
