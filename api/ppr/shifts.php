<?php
/**
 * PPR shifts. GET: list with each shift's breaks (ppr.view). POST / PUT / PATCH / DELETE: ppr.config.edit, through
 * inc/ppr_setup.php - the shifts page's rules and audit (since 2026-10-14): times are HH:MM, a shift cannot start
 * and end at the same time, crosses midnight exactly when it ends at or before its start, and cannot move away from
 * its breaks; a shift a record, a schedule row, a plan or a line state uses answers 409 naming that use and keeps
 * its breaks; an unused shift is deleted with its breaks in one transaction.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $rows = $pdo->query('SELECT * FROM ppr_shifts ORDER BY start_time, name')->fetchAll();
        $list = [];
        foreach ($rows as $r) {
            $bstmt = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ? ORDER BY start_time');
            $bstmt->execute([$r['id']]);
            $breaks = array_map(function ($b) {
                return [
                    'id' => $b['id'], 'shiftId' => $b['shift_id'], 'name' => $b['name'],
                    'startTime' => substr((string)$b['start_time'], 0, 8),
                    'endTime' => substr((string)$b['end_time'], 0, 8),
                ];
            }, $bstmt->fetchAll());
            $list[] = [
                'id' => $r['id'], 'name' => $r['name'], 'code' => $r['code'],
                'startTime' => substr((string)$r['start_time'], 0, 8),
                'endTime' => substr((string)$r['end_time'], 0, 8),
                'crossesMidnight' => (bool)$r['crosses_midnight'],
                'active' => (bool)$r['active'],
                'breaks' => $breaks,
                'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'],
            ];
        }
        ppr_ok(['shifts' => $list]);
    }

    $actor = ppr_require_perm('ppr.config.edit');

    /* crossesMidnight in a request is not stored as sent any more: it follows from the times, as on the page */
    if ($method === 'POST') {
        $in = ppr_json_input();
        $name = trim((string)($in['name'] ?? ''));
        $start = trim((string)($in['startTime'] ?? ''));
        $end = trim((string)($in['endTime'] ?? ''));
        if ($name === '' || $start === '' || $end === '') ppr_err('name, startTime, endTime required');
        $r = ppr_setup_api_save($pdo, 'shift', null, $in, $actor);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        $id = (string)($r['id'] ?? '');
        if (isset($in['active']) && empty($in['active'])) ppr_setup_api_set_active($pdo, 'shift', $id, false, $actor);
        ppr_ok(['id' => $id], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? '');
        $row = ppr_setup_api_row($pdo, 'shift', $id);
        if ($row === null) ppr_err('Not found', 404);
        if (ppr_setup_api_names_fields('shift', $in)) {
            $r = ppr_setup_api_save($pdo, 'shift', $row, $in, $actor);
            if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        }
        if (array_key_exists('active', $in)) ppr_setup_api_set_active($pdo, 'shift', $id, !empty($in['active']), $actor);
        ppr_ok(['message' => 'Updated']);
    }

    if ($method === 'DELETE') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        $r = ppr_setup_api_delete($pdo, 'shift', $id, $actor);
        if ($r['status'] === 404) ppr_err('Not found', 404);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), $r['status']);
        ppr_ok(['message' => 'Deleted']);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
