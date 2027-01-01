<?php
/**
 * PPR products. GET: list / search (ppr.view). POST / PUT / PATCH / DELETE: ppr.config.edit, through
 * inc/ppr_setup.php - the catalog page's rules and audit (since 2026-10-14): a product a record names (also inside
 * a record's items or hours) answers 409 naming that use, and a write the page would refuse (a project that does not
 * exist, a UPH that is not a number of 0 or more) answers 422 with the page's message.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_setup.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.view');
        $projectId = trim((string)($_GET['projectId'] ?? ''));
        $q = trim((string)($_GET['q'] ?? ''));
        $limit = min(500, max(1, (int)($_GET['limit'] ?? 200)));
        $activeOnly = !isset($_GET['all']);

        $sql = 'SELECT * FROM ppr_products WHERE 1=1';
        $params = [];
        if ($activeOnly) {
            $sql .= ' AND active = 1';
        }
        if ($projectId !== '') {
            $sql .= ' AND project_id = ?';
            $params[] = $projectId;
        }
        if ($q !== '') {
            $sql .= ' AND (name LIKE ? OR code LIKE ? OR family_name LIKE ? OR search_blob LIKE ? OR id LIKE ?)';
            $like = '%' . $q . '%';
            $params = array_merge($params, [$like, $like, $like, $like, $like]);
        }
        $sql .= ' ORDER BY name ASC LIMIT ' . (int)$limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $list = array_map('ppr_product_row', $stmt->fetchAll());

        // Attach project names for search UI
        $projMap = [];
        foreach ($pdo->query('SELECT id, name FROM ppr_projects')->fetchAll() as $pr) {
            $projMap[$pr['id']] = $pr['name'];
        }
        foreach ($list as &$item) {
            $item['projectName'] = $projMap[$item['projectId']] ?? '';
            // Rebuild label with project (ppr_product_row already PN-first)
            if ($item['projectName'] && $item['label'] !== '') {
                $item['label'] = $item['label'] . ' · ' . $item['projectName'];
            } elseif ($item['projectName'] && $item['label'] === '') {
                $item['label'] = trim(
                    ($item['name'] ?: '') . ' · ' . $item['projectName']
                );
            }
        }
        unset($item);

        ppr_ok(['products' => $list, 'count' => count($list), 'q' => $q]);
    }

    $actor = ppr_require_perm('ppr.config.edit');
    /* the endpoint's own check, answered as it always was (400) before the page's rules see the values */
    $uph = static function (array $in, string $key, $stored): ?float {
        if (!array_key_exists($key, $in)) return $stored === null ? null : (float)$stored;
        return ($in[$key] === '' || $in[$key] === null) ? null : (float)$in[$key];
    };

    if ($method === 'POST') {
        $in = ppr_json_input();
        $name = trim((string)($in['name'] ?? ''));
        $projectId = trim((string)($in['projectId'] ?? ''));
        if ($name === '' || $projectId === '') ppr_err('name and projectId required');
        $minU = $uph($in, 'targetUphMin', null);
        $maxU = $uph($in, 'targetUphMax', null);
        if ($minU !== null && $maxU !== null && $minU > $maxU) {
            ppr_err('Target UPH min cannot be greater than max');
        }
        $r = ppr_setup_api_save($pdo, 'product', null, $in, $actor);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        $id = (string)($r['id'] ?? '');
        if (isset($in['active']) && empty($in['active'])) ppr_setup_api_set_active($pdo, 'product', $id, false, $actor);
        ppr_ok(['id' => $id], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? '');
        $row = ppr_setup_api_row($pdo, 'product', $id);
        if ($row === null) ppr_err('Not found', 404);
        $minU = $uph($in, 'targetUphMin', $row['target_uph_min'] ?? null);
        $maxU = $uph($in, 'targetUphMax', $row['target_uph_max'] ?? null);
        if ($minU !== null && $maxU !== null && $minU > $maxU) {
            ppr_err('Target UPH min cannot be greater than max');
        }
        if (ppr_setup_api_names_fields('product', $in)) {
            $r = ppr_setup_api_save($pdo, 'product', $row, $in, $actor);
            if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), 422);
        }
        if (array_key_exists('active', $in)) ppr_setup_api_set_active($pdo, 'product', $id, !empty($in['active']), $actor);
        ppr_ok(['message' => 'Updated']);
    }

    if ($method === 'DELETE') {
        $in = ppr_json_input();
        $id = (string)($in['id'] ?? $_GET['id'] ?? '');
        $r = ppr_setup_api_delete($pdo, 'product', $id, $actor);
        if ($r['status'] === 404) ppr_err('Not found', 404);
        if (!$r['ok']) ppr_err((string)($r['error'] ?? ''), $r['status']);
        ppr_ok(['message' => 'Deleted']);
    }
    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
