<?php
/**
 * PPR shift breaks. Every method needs ppr.config.edit (there is no list here: GET answers 405 - the breaks come with
 * GET shifts.php). POST / PUT / PATCH / DELETE go through inc/ppr_setup.php - the shifts page's rules and audit
 * (since 2026-10-14): times are HH:MM, a break lies inside its shift and does not overlap another; every create,
 * edit and delete is audited (edits and deletes never were). DELETE of an id that is not there answers "Deleted",
 * as it always did.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $actor = ppr_require_perm('ppr.config.edit');

    if ($method === 'POST') {
        $in = ppr_json_input();
        $shiftId = trim((string)($in['shiftId'] ?? ''));
        $start = trim((string)($in['startTime'] ?? ''));
        $end = trim((string)($in['endTime'] ?? ''));
        if ($shiftId === '' || $start === '' || $end === '') ppr_err('shiftId, startTime, endTime required');
        $r = ppr_setup_api_save($pdo, 'break', null, $in, $actor);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        ppr_ok(['id' => (string)($r['id'] ?? '')], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? '');
        $row = ppr_setup_api_row($pdo, 'break', $id);
        if ($row === null) ppr_err('Not found', 404);
        if (ppr_setup_api_names_fields('break', $in)) {
            $r = ppr_setup_api_save($pdo, 'break', $row, $in, $actor);
            if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        }
        ppr_ok(['message' => 'Updated']);
    }

    if ($method === 'DELETE') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        if (ppr_setup_api_row($pdo, 'break', $id) !== null) {
            $r = ppr_setup_api_delete($pdo, 'break', $id, $actor);
            if (!$r['ok'] && $r['status'] !== 404) ppr_err((string)($r['error'] ?? ''), $r['status']);
        }
        ppr_ok(['message' => 'Deleted']);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
