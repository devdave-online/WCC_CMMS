<?php
/**
 * Which production lines are on for a business date + shift.
 * Missing row = off. A logger turns a line on. A line with a WorkBlock on that shift - open, or closed since
 * 2026-10-14 - is not turned off (left on, listed in skippedLineIds).
 *
 * GET  ?businessDate=&shiftId=  → { enabledLineIds: [], disabledLineIds: [] }
 * POST { action: "set", businessDate, shiftId, lineId, enabled }
 * POST { action: "setMany", businessDate, shiftId, lineIds: [], enabled }
 *
 * The rules live in inc/ppr_logs.php since the rebuild of 2026-10-13 (the Hour board page uses them too); this file
 * keeps the request and response it always had - the REST v1 gateway proxies here. Since 2026-10-14 (OP-19) the
 * switching itself is ppr_shift_lines_switch(), the one function the planner (_ppr/schedule.php) switches lines
 * through as well.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_logs.php';

/** @param array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} $r */
function ppr_shift_lines_answer(array $r): never
{
    if (!$r['ok']) {
        ppr_err($r['error'], $r['status'], $r['extra']);
    }
    ppr_ok($r['data'], $r['status']);
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        ppr_shift_lines_answer(ppr_shift_lines_get($pdo, $_GET));
    }
    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $actor = ppr_require_login();
        ppr_shift_lines_answer(ppr_shift_lines_set($pdo, $actor, ppr_json_input()));
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
