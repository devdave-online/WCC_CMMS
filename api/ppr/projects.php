<?php
/**
 * PPR projects. GET: list (ppr.view). POST / PUT / PATCH / DELETE: ppr.config.edit, through inc/ppr_setup.php - the
 * catalog page's rules and audit (since 2026-10-14): a project is deleted with its unused products, in one transaction,
 * and refused with 409 while a record, a line lock or one of its products still uses it; a write the page would refuse
 * answers 422 with the page's message.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $rows = $pdo->query('SELECT * FROM ppr_projects ORDER BY name')->fetchAll();
        $list = array_map(function ($r) {
            return [
                'id' => $r['id'], 'name' => $r['name'], 'description' => $r['description'],
                'active' => (bool)$r['active'],
                'source' => $r['source'] ?? 'manual',
                'ppclProjectId' => $r['ppcl_project_id'] ?? null,
                'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'],
            ];
        }, $rows);
        ppr_ok(['projects' => $list]);
    }

    $actor = ppr_require_perm('ppr.config.edit');

    if ($method === 'POST') {
        $in = ppr_json_input();
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') ppr_err('Name required');
        $r = ppr_setup_api_save($pdo, 'project', null, $in, $actor);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        $id = (string)($r['id'] ?? '');
        if (isset($in['active']) && empty($in['active'])) ppr_setup_api_set_active($pdo, 'project', $id, false, $actor);
        ppr_ok(['id' => $id], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? '');
        $row = ppr_setup_api_row($pdo, 'project', $id);
        if ($row === null) ppr_err('Not found', 404);
        if (ppr_setup_api_names_fields('project', $in)) {
            $r = ppr_setup_api_save($pdo, 'project', $row, $in, $actor);
            if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        }
        if (array_key_exists('active', $in)) ppr_setup_api_set_active($pdo, 'project', $id, !empty($in['active']), $actor);
        ppr_ok(['message' => 'Updated']);
    }

    if ($method === 'DELETE') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        $r = ppr_setup_api_delete($pdo, 'project', $id, $actor);
        if ($r['status'] === 404) ppr_err('Not found', 404);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), $r['status']);
        ppr_ok(['message' => 'Deleted']);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
