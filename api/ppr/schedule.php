<?php

require_once __DIR__ . '/../../inc/i18n.php';   /* wcc_date() for the month labels - loaded here, not assumed */
/**
 * Scheduling: expected qty per date × line × shift × PN.
 * GET  ?action=day&businessDate=&shiftId=
 * GET  ?action=history
 * GET  ?action=history&from=&to=   (grain rows for a window)
 * GET  ?action=calendar&year=&month=&workshopId=  (per-day status rollup)
 * GET  ?action=dayStatus&businessDate=&workshopId=  (per line × shift status for tooltip)
 * POST { businessDate, shiftId | shiftIds, rows: [...], lineIds }
 * POST { action: retrofill, businessDate, shiftId, dry }
 *
 * A thin wrapper since the rebuild of 2026-10-13: the rules live in inc/ppr_schedule.php, which the planner page
 * (_ppr/schedule.php) and the reports (inc/ppr_reports.php) use too. Requests, permissions, status codes, keys and
 * messages are what they were (_audit/verify_ppr_schedule.php compares them with the answers recorded before the move),
 * except one decision: since 2026-10-14 the save follows the planner page (OP-18, "the API follows the page") - what
 * the page refuses (a value below zero, a split longer than the shift or not adding up, a changeover outside the shift
 * or out of order, a quantity without a product, a product twice, a product the line does not take ...) answers 422
 * with the page's message in English and stores nothing, instead of being stored as 0 or as sent
 * (_audit/verify_ppr_plan_rules.php). The REST v1 gateway routes no schedule writes (/api/ppr/v1/schedule is a 404).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_schedule.php';

/** @param array{ok:bool,data?:array<string,mixed>,error?:string,code?:int,extra?:array<string,mixed>} $r */
function ppr_schedule_answer(array $r): never
{
    if ($r['ok']) {
        ppr_ok($r['data'] ?? []);
    }
    ppr_err((string)($r['error'] ?? 'Error'), (int)($r['code'] ?? 400), $r['extra'] ?? []);
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $viewer = ppr_require_perm('ppr.view');
        $action = strtolower(trim((string)($_GET['action'] ?? 'day')));
        if ($action === 'history') {
            ppr_schedule_answer(ppr_schedule_api_history($pdo, $viewer, trim((string)($_GET['from'] ?? '')), trim((string)($_GET['to'] ?? ''))));
        }
        if ($action === 'calendar') {
            ppr_schedule_answer(ppr_schedule_calendar($pdo, $viewer, (int)($_GET['year'] ?? date('Y')), (int)($_GET['month'] ?? date('n')),
                trim((string)($_GET['workshopId'] ?? ''))));
        }
        if ($action === 'daystatus') {
            ppr_schedule_answer(ppr_schedule_day_status($pdo, $viewer, trim((string)($_GET['businessDate'] ?? date('Y-m-d'))),
                trim((string)($_GET['workshopId'] ?? ''))));
        }
        ppr_schedule_answer(ppr_schedule_day($pdo, $viewer, trim((string)($_GET['businessDate'] ?? date('Y-m-d'))), trim((string)($_GET['shiftId'] ?? ''))));
    }

    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $postAction = strtolower(trim((string)($in['action'] ?? 'save')));
        if ($postAction === 'retrofill') {
            $actor = ppr_require_login();
            if (
                !ppr_user_has_perm($actor, 'ppr.planning')
                && !ppr_user_has_perm($actor, 'ppr.execute')
                && !ppr_actor_is_master($actor)
            ) {
                ppr_err('Permission denied', 403);
            }
            ppr_schedule_answer(ppr_schedule_retrofill($pdo, $actor, $in));
        }
        $actor = ppr_require_perm('ppr.planning');
        ppr_schedule_answer(ppr_schedule_save($pdo, $actor, $in));
    }

    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
