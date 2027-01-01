<?php
/**
 * PPR lines. GET: list (ppr.view; restricted viewers and ?for=logging see the lines their project scope reaches).
 * POST / PUT / PATCH / DELETE: ppr.config.edit, through inc/ppr_setup.php - the catalog page's rules and audit (since
 * 2026-10-14): a line a record, a schedule row, a plan or a shift's line state uses answers 409 naming that use, and
 * a write the page would refuse answers 422 with the page's message. An edit keeps the line's CMMS link.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $rows = $pdo->query('SELECT * FROM ppr_lines ORDER BY sort_order, name')->fetchAll();
        $projMap = [];
        foreach ($pdo->query('SELECT id, name FROM ppr_projects')->fetchAll() as $pr) {
            $projMap[$pr['id']] = $pr['name'];
        }
        $wsMap = [];
        try {
            foreach ($pdo->query('SELECT workshop_id, name FROM workshops')->fetchAll() as $w) {
                $wsMap[(int)$w['workshop_id']] = $w['name'];
            }
        } catch (Throwable $e) { /* CMMS workshops table may be absent */ }
        $viewer = ppr_current_user();
        $forLogging = !empty($_GET['for']) && strtolower((string)$_GET['for']) === 'logging';
        $filterAccess = $forLogging || !ppr_user_has_perm($viewer, 'ppr.config.edit');
        $brandMap = ppr_workshop_project_map($pdo);
        $list = [];
        foreach ($rows as $r) {
            if ($filterAccess && $viewer && !ppr_user_can_line($viewer, $r, $forLogging)) continue;
            if ($forLogging && !(int)$r['active']) continue;
            $pid = $r['project_id'] ?? null;
            $mapped = ppr_line_mapped_project_ids($r, $brandMap);
            $list[] = [
                'id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'],
                'active' => (bool)$r['active'], 'sortOrder' => (int)$r['sort_order'],
                'projectId' => $pid ?: null,
                'projectName' => $pid ? ($projMap[$pid] ?? '') : '',
                'mappedProjectIds' => $mapped,
                'cmmsLineId' => $r['cmms_line_id'] ?? null,
                'cmmsWorkshopId' => isset($r['cmms_workshop_id']) && $r['cmms_workshop_id'] !== null
                    ? (int)$r['cmms_workshop_id'] : null,
                'workshopName' => (isset($r['cmms_workshop_id']) && $r['cmms_workshop_id'] !== null)
                    ? ($wsMap[(int)$r['cmms_workshop_id']] ?? '') : '',
                'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'],
            ];
        }
        ppr_ok(['lines' => $list]);
    }

    $actor = ppr_require_perm('ppr.config.edit');

    if ($method === 'POST') {
        $in = ppr_json_input();
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') ppr_err('Name required');
        $r = ppr_setup_api_save($pdo, 'line', null, $in, $actor);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        $id = (string)($r['id'] ?? '');
        if (isset($in['active']) && empty($in['active'])) ppr_setup_api_set_active($pdo, 'line', $id, false, $actor);
        ppr_ok(['id' => $id], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? '');
        $row = ppr_setup_api_row($pdo, 'line', $id);
        if ($row === null) ppr_err('Not found', 404);
        if (ppr_setup_api_names_fields('line', $in)) {
            $r = ppr_setup_api_save($pdo, 'line', $row, $in, $actor);
            if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        }
        if (array_key_exists('active', $in)) ppr_setup_api_set_active($pdo, 'line', $id, !empty($in['active']), $actor);
        ppr_ok(['message' => 'Updated']);
    }

    if ($method === 'DELETE') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        $r = ppr_setup_api_delete($pdo, 'line', $id, $actor);
        if ($r['status'] === 404) ppr_err('Not found', 404);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), $r['status']);
        ppr_ok(['message' => 'Deleted']);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
