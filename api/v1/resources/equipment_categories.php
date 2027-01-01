<?php
/**
 * Equipment categories (OP-109): the names a machine's category may be, for a client that writes /equipment. Read only: the
 * list is managed on its page (_eam/equipment_categories.php, manage_equipment_categories).
 */

function handle_equipment_categories($method, $id, $input) {
    global $pdo;
    if ($method !== 'GET') { api_error('Method not allowed', 405); }
    require_api_perm('view_equipment');
    require_once __DIR__ . '/../../../inc/equipment_categories.php';
    $out = [];
    foreach (wcc_eqcat_all($pdo) as $c) {
        if ($id !== null && (string)$c['id'] !== (string)$id) { continue; }
        $out[] = ['category_id' => $c['id'], 'name' => $c['name'], 'is_active' => $c['active'] ? 1 : 0, 'machines' => $c['live']];
    }
    if ($id !== null) {
        if ($out === []) { api_error('Equipment category not found', 404); }
        api_response(true, $out[0]);
    }
    api_response(true, $out, '', 200, ['returned' => count($out)]);
}
