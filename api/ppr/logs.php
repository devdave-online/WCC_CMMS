<?php
/**
 * Production WorkBlock logs
 * GET  list / open / suggestStart / shiftCountdown / exceptions
 * POST create open WorkBlock + seed hour matrix (one open block per line and shift: a second answers 409, 2026-10-14)
 * PATCH update | addOvertime | close | void | archiveException | delete | archiveExceptionMany | purgeException
 *
 * The rules live in inc/ppr_logs.php since the rebuild of 2026-10-13 (the Hour board page _ppr/logging.php calls the
 * same functions); this file keeps the request and response it always had - the REST v1 gateway proxies here.
 * Before the move it held all of them inline (821 lines; snapshot logs.php.before_rebuild_logging).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_logs.php';
require_once dirname(__DIR__, 2) . '/inc/client_actions.php';   /* X-09: the phone's queued opens and changes, taken once */

/** @param array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} $r */
function ppr_logs_answer(array $r): never
{
    if (!$r['ok']) {
        ppr_err($r['error'], $r['status'], $r['extra']);
    }
    ppr_ok($r['data'], $r['status']);
}

/** The person a queued action belongs to (X-09), or 0: an API key has no person, and nothing is taken for it. */
function ppr_logs_person(array $actor): int
{
    return ($actor['authType'] ?? '') !== 'api_key' && ctype_digit((string)($actor['id'] ?? '')) ? (int)$actor['id'] : 0;
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_logs_answer(ppr_logs_get($pdo, ppr_require_perm('ppr.view'), $_GET));
    }
    /* X-09 step 11 (David 2026-10-22, Q15): a work block the phone opened or changed while offline is sent with
       X-Client-Action-Id. It is taken once: a resend - the answer was lost on the way back - gets the first answer
       again, where it used to meet "a work block is already open" (409) and keep the open as refused, or apply a
       change a second time. Who wins when two people fill the same hour is David's open question F: as before. */
    if ($method === 'POST') {
        $actor = ppr_require_perm('ppr.execute');
        $in = ppr_json_input();
        $ca = ppr_logs_person($actor) > 0 ? wcc_client_action_start($pdo, 'ppr.open', ppr_logs_person($actor)) : null;
        $r = ppr_logs_create($pdo, $actor, $in, $ca !== null ? ((int)strtotime((string)$ca['made_at']) ?: null) : null);
        if ($r['ok']) { wcc_client_action_link($pdo, $ca, 'ppr_log', (string)($r['data']['id'] ?? $r['data']['log']['id'] ?? '')); }
        ppr_logs_answer($r);
    }
    if ($method === 'PUT' || $method === 'PATCH') {
        $actor = ppr_require_perm('ppr.execute');
        $in = ppr_json_input();
        $ca = ppr_logs_person($actor) > 0
            ? wcc_client_action_start($pdo, 'ppr.' . mb_substr(is_string($in['action'] ?? null) ? $in['action'] : 'update', 0, 30), ppr_logs_person($actor)) : null;
        $r = ppr_logs_change($pdo, $actor, $in);
        if ($r['ok']) { wcc_client_action_link($pdo, $ca, 'ppr_log', mb_substr((string)(is_scalar($in['id'] ?? null) ? $in['id'] : ''), 0, 64)); }
        ppr_logs_answer($r);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
