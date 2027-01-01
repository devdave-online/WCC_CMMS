<?php
/**
 * Companion app - PPCL out-of-limit approvals from the engineer's own phone (X-10; the app's CA-22). The contract is
 * fixed on the team board (X-10, web_note); every rule is inc/ppcl_override_queue.php's, the same the queue page
 * (_ppcl/approvals.php) and the run page apply.
 *
 *   GET  ?view=queue   the waiting requests: an approver (ppcl.override.approve) decides those with can_decide,
 *                      a supervisor (ppcl.audit.view) reads them (read_only)        {status, data:{read_only, requests:[R]}}
 *   GET  ?view=mine    the caller's own: every waiting one and the last 50 others   {status, data:{requests:[R]}}
 *   POST {action:'request', process_id, line_id, set_id, param_id, note?, value? | samples?}   201 {status, data:{request:R}}
 *        without value/samples: the value of the caller's run on the server; with them: judged against the
 *        configuration on that line (a record the phone enters in one go)
 *   POST {action:'decide', request_id, decision:'approve'|'reject', reason, signature?}    200 {status, data:{request:R}}
 *   POST {action:'withdraw', request_id, reason?}                                          200 {status, data:{request:R}}
 * Refusals: {status:'error', reason:CODE, message} - the app decides on reason, never on the text. A queued phone
 * action (X-Client-Action-Id) is taken once; a resend gets the first answer back (inc/client_actions.php).
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';
api_guard_login();   /* 401 itself; takes a paired phone's token */
require_once __DIR__ . '/../../inc/i18n.php';
require_once __DIR__ . '/../../inc/ppcl_override_queue.php';
require_once __DIR__ . '/../../inc/ppcl_execute.php';

$pdo = get_wcc_db_connection();
$uid = (int)($_SESSION['user_id'] ?? 0);
$send = static function (int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$refuse = static fn(int $code, string $reason, string $message = ''): never =>
    $send($code, ['status' => 'error', 'reason' => $reason, 'message' => $message !== '' ? $message : ppcl_ovq_error_text($reason)]);
$one = static fn(int $id): array => ppcl_ovq_select($pdo, 'r.request_id = ?', 'r.request_id', [$id])[0] ?? [];

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $view = (string)($_GET['view'] ?? '');
        $mayDecide = can('ppcl.override.approve');
        if ($view === 'queue') {
            if (!$mayDecide && !can('ppcl.audit.view')) { $refuse(403, 'not_an_approver'); }
            $rows = ppcl_ovq_list($pdo, 'waiting', ['per' => 0, 'offset' => 0, 'all' => true])['rows'];
            $send(200, ['status' => 'success', 'data' => ['read_only' => !$mayDecide,
                'requests' => array_map(static fn(array $r): array => ppcl_ovq_api($r, $uid, $mayDecide), $rows)]]);
        }
        if ($view === 'mine') {
            $send(200, ['status' => 'success', 'data' => ['requests' => array_map(static fn(array $r): array => ppcl_ovq_api($r, $uid, false), ppcl_ovq_mine($pdo, $uid))]]);
        }
        $refuse(400, 'bad_request');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: GET, POST');
        $refuse(405, 'bad_request');
    }

    $body = json_decode((string)file_get_contents('php://input', false, null, 0, 400000), true);
    $body = is_array($body) ? $body : [];
    /* the JSON CSRF check of the web's own calls; a request authenticated by the phone's header is exempt */
    require_once __DIR__ . '/../../inc/csrf.php';
    wcc_csrf_require_json(is_string($body['csrf'] ?? null) ? $body['csrf'] : null);
    $str = static fn(string $k): string => is_scalar($body[$k] ?? null) ? trim((string)$body[$k]) : '';
    $action = $str('action');
    require_once __DIR__ . '/../../inc/client_actions.php';

    if ($action === 'request') {
        if (!can('ppcl.execute')) { $refuse(403, 'no_permission'); }
        $actor = ppcl_exe_actor($pdo, $uid);
        if ($actor === null) { $refuse(403, 'no_permission'); }
        $ca = wcc_client_action_start($pdo, 'ppcl.request', $uid);
        if (array_key_exists('value', $body) || array_key_exists('samples', $body)) {
            $r = ppcl_ovq_raise_value($pdo, $actor, $str('process_id'), $str('line_id'), $str('set_id'), $str('param_id'),
                $body['value'] ?? '', $body['samples'] ?? null, $str('note'));
            if (!$r['ok']) { $refuse($r['code'], $r['error'], (string)($r['message'] ?? '')); }
            $id = (int)$r['request']['request_id'];
        } else {
            $r = ppcl_exe_action_request($pdo, $actor, ['process' => $str('process_id'), 'line' => $str('line_id'), 'paramId' => $str('param_id'), 'note' => $str('note')]);
            if (empty($r['ok'])) {
                $refuse((int)($r['status'] ?? 422), (string)($r['reason'] ?? 'run_refused'), isset($r['reason']) ? '' : (string)($r['error'] ?? ''));
            }
            $id = (int)$r['request']['id'];
        }
        wcc_client_action_link($pdo, $ca, 'ppcl_override_request', (string)$id);
        $send(201, ['status' => 'success', 'data' => ['request' => ppcl_ovq_api($one($id), $uid, false)]]);
    }

    if ($action === 'decide') {
        $decision = $str('decision');
        if ($decision !== 'approve' && $decision !== 'reject') { $refuse(422, 'bad_request'); }
        $id = (int)($body['request_id'] ?? 0);
        $ca = wcc_client_action_start($pdo, 'ppcl.decide', $uid);
        $r = ppcl_ovq_decide($pdo, $id, $uid, $decision === 'approve', $str('reason'), $body['signature'] ?? null);
        if (!$r['ok']) { $refuse($r['code'], $r['error']); }
        wcc_client_action_link($pdo, $ca, 'ppcl_override_request', (string)$id);
        $send(200, ['status' => 'success', 'data' => ['request' => ppcl_ovq_api($one($id), $uid, true)]]);
    }

    if ($action === 'withdraw') {
        $id = (int)($body['request_id'] ?? 0);
        $ca = wcc_client_action_start($pdo, 'ppcl.withdraw', $uid);
        $row = ppcl_ovq_get($pdo, $id);
        $w = ppcl_ovq_withdraw($pdo, $id, $uid, $row !== null && (int)$row['requester_id'] === $uid ? 'operator' : 'supervisor', false, $str('reason'));
        if (!$w['ok']) { $refuse($w['code'], $w['error']); }
        wcc_client_action_link($pdo, $ca, 'ppcl_override_request', (string)$id);
        $send(200, ['status' => 'success', 'data' => ['request' => ppcl_ovq_api($one($id), $uid, false)]]);
    }

    $refuse(422, 'bad_request');
} catch (Throwable $e) {
    error_log('[WCC companion ppcl_approvals] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    $send(500, ['status' => 'error', 'reason' => 'server', 'message' => __('ppcl.execute.err_server')]);
}
