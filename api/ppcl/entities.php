<?php

require_once __DIR__ . '/../../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * PPCL entity-level CRUD (buildings, projects, families, products, processes, lines)
 * without replacing the full store document. Also reached through the REST v1 gateway (api/ppcl/v1/index.php:
 * /entities, /buildings, /projects, /families, /products, /processes, /lines).
 *
 * GET  ?type=buildings|projects|families|products|processes|lines [&id=]
 * POST { type, [id], ...fields }
 * PUT/PATCH { type, id, ...fields }
 * DELETE { type, id }
 *
 * Since 2026-10-14 every write goes through inc/ppcl_structure.php - the functions the rebuilt pages
 * (_ppcl/structure.php, _ppcl/lines.php) use - so the API obeys the same rules: a name is 1..120 characters and
 * differs from its siblings' names ignoring case; a parent exists and is of the type one level up; a move into
 * another building is refused while a configuration in the moved subtree runs on a line of the building it leaves;
 * nothing a register record (or a People & Competence entry) names is deleted; a line in use is not deleted;
 * every change is audited and announced to the webhooks. Before, POST/PUT checked neither names nor parent types,
 * a DELETE orphaned the records of a configuration, and a node with children answered HTTP 500 with the SQL text.
 *
 * The contract is kept: routes, methods, field names, the success keys (POST 201 {<item>}, PUT/PATCH 200 {<item>},
 * DELETE 200 {message, type, id}) and an `id` the client chooses on POST. Refusals are JSON {status:error, message}:
 *   400 a field is missing or malformed        404 no such item
 *   409 it conflicts with what is stored (a taken id or sibling name, items under it, records or lines that
 *       refer to it, a move the line rule forbids)
 *   422 a parent (or template) that does not exist or is of another type
 *   500 a fault on the server - logged, never echoed.
 * The API deletes one item at a time: an item with items under it is refused (409); the page's delete removes a
 * whole subtree after showing what goes with it.
 * Permissions as on the pages: ppcl.view to read, ppcl.config.edit to add, change and move, ppcl.config.delete
 * to delete.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppcl_structure.php';

function ppcl_entity_map(): array {
    return [
        'buildings' => [
            'table' => 'ppcl_s_buildings',
            'fields' => ['name' => 'name', 'description' => 'description'],
            'required' => ['name'],
            'listKey' => 'buildings',
            'itemKey' => 'building',
        ],
        'projects' => [
            'table' => 'ppcl_s_projects',
            'fields' => ['buildingId' => 'building_id', 'name' => 'name', 'description' => 'description'],
            'required' => ['name', 'buildingId'],
            'listKey' => 'projects',
            'itemKey' => 'project',
        ],
        'families' => [
            'table' => 'ppcl_s_product_families',
            'fields' => ['projectId' => 'project_id', 'name' => 'name', 'description' => 'description'],
            'required' => ['name', 'projectId'],
            'listKey' => 'families',
            'itemKey' => 'family',
        ],
        'products' => [
            'table' => 'ppcl_s_products',
            'fields' => ['familyId' => 'product_family_id', 'name' => 'name', 'description' => 'description'],
            'required' => ['name', 'familyId'],
            'listKey' => 'products',
            'itemKey' => 'product',
        ],
        'processes' => [
            'table' => 'ppcl_s_processes',
            'fields' => [
                'productId' => 'product_id',
                'name' => 'name',
                'description' => 'description',
                'templateId' => 'source_template_id',
            ],
            'required' => ['name', 'productId'],
            'listKey' => 'processes',
            'itemKey' => 'process',
        ],
        'lines' => [
            'table' => 'ppcl_s_production_lines',
            'fields' => ['name' => 'name', 'code' => 'code', 'buildingId' => 'building_id', 'active' => 'active'],
            'required' => ['name'],
            'listKey' => 'productionLines',
            'itemKey' => 'productionLine',
        ],
    ];
}

function ppcl_entity_row_to_api(string $type, array $r): array {
    $base = [
        'id' => $r['id'],
        'name' => $r['name'] ?? '',
        'createdAt' => $r['created_at'] ?? null,
        'updatedAt' => $r['updated_at'] ?? null,
    ];
    if (array_key_exists('description', $r)) $base['description'] = $r['description'] ?? '';
    if ($type === 'projects') $base['buildingId'] = $r['building_id'] ?? null;
    if ($type === 'families') $base['projectId'] = $r['project_id'] ?? null;
    if ($type === 'products') $base['familyId'] = $r['product_family_id'] ?? null;
    if ($type === 'processes') {
        $base['productId'] = $r['product_id'] ?? null;
        $base['templateId'] = $r['source_template_id'] ?? null;
        $base['useCount'] = isset($r['use_count']) ? (int)$r['use_count'] : null;
        $base['lastUsedAt'] = $r['last_used_at'] ?? null;
        $base['description'] = $r['description'] ?? '';
    }
    if ($type === 'lines') {
        $base['code'] = $r['code'] ?? '';
        $base['buildingId'] = $r['building_id'] ?? null;
        $base['active'] = !empty($r['active']);
    }
    return $base;
}

/* ------------------------------------------------------------------------------------------ request helpers */

/** The hierarchy level inc/ppcl_structure.php knows an API type by; null for lines. */
function ppcl_ent_struct_type(string $type): ?string {
    return ['buildings' => 'building', 'projects' => 'project', 'families' => 'family',
            'products' => 'product', 'processes' => 'configuration'][$type] ?? null;
}

/** The request field that names the parent of an API type; null for buildings and lines. */
function ppcl_ent_parent_field(string $type): ?string {
    return ['projects' => 'buildingId', 'families' => 'projectId', 'products' => 'familyId', 'processes' => 'productId'][$type] ?? null;
}

/** A request value as trimmed text: null -> '', a number -> its digits, anything else that is not a string -> null. */
function ppcl_ent_text(mixed $v): ?string {
    if ($v === null) return '';
    if (is_string($v)) return trim($v);
    if (is_int($v) || is_float($v)) return trim((string)$v);
    return null;
}

/** A text field of the request; refuses (400) a value that is not text. Absent -> ''. */
function ppcl_ent_field(array $in, string $field): string {
    $v = ppcl_ent_text($in[$field] ?? null);
    if ($v === null) ppcl_err($field . ' must be text');
    return $v;
}

/** A name, description or code as inc/ppcl_structure.php cleans it: numbers count as text, other types are refused there. */
function ppcl_ent_raw(mixed $v): mixed {
    return (is_int($v) || is_float($v)) ? (string)$v : $v;
}

/** An id an API client may choose: the form ppcl_uid() makes and the register's filters accept. */
function ppcl_ent_id_ok(string $id): bool {
    return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
}

/** true / false from a JSON boolean, 0/1, or the usual words; null when it is none of those. */
function ppcl_ent_bool(mixed $v): ?bool {
    if (is_bool($v)) return $v;
    if ($v === 0 || $v === 1) return $v === 1;
    if (is_string($v)) {
        $s = strtolower(trim($v));
        if (in_array($s, ['1', 'true', 'yes', 'on'], true)) return true;
        if (in_array($s, ['0', 'false', 'no', 'off'], true)) return false;
    }
    return null;
}

/** @return array<string, mixed>|null the stored row */
function ppcl_ent_row(PDO $pdo, string $table, string $id): ?array {
    if ($id === '') return null;
    $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** The HTTP status for a refusal that came back from inc/ppcl_structure.php after this file's own checks passed. */
function ppcl_ent_fail_code(array $res): int {
    $e = (string)($res['error'] ?? '');
    if ($e === __('ppcl.structure.err_save')) return 500;
    if ($e === __('ppcl.structure.err_missing') || $e === __('ppcl.lines.err_missing')) return 404;
    if ($e === __('ppcl.lines.err_building')) return 422;
    return 409;   /* a rule about what is stored: a sibling name, a record or line that keeps it, a change meanwhile */
}

/** Refuse (422) a parent id that is not a row of the type one level up. */
function ppcl_ent_require_parent(PDO $pdo, string $parentType, string $field, string $parentId): void {
    if (ppcl_struct_row($pdo, $parentType, $parentId) === null) {
        ppcl_err($field . ': ' . __('ppcl.structure.err_parent_missing', ['type' => ppcl_struct_type_label($parentType)]), 422);
    }
}

/**
 * templateId of a processes request: absent -> leave as it is; null or '' -> unlink; otherwise an existing
 * template (422 when there is none), linked at its current revision.
 *
 * @return array{set:bool, id:?string, rev:?int}
 */
function ppcl_ent_template(PDO $pdo, string $type, array $in): array {
    if ($type !== 'processes' || !array_key_exists('templateId', $in)) return ['set' => false, 'id' => null, 'rev' => null];
    $tid = ppcl_ent_field($in, 'templateId');
    if ($tid === '') return ['set' => true, 'id' => null, 'rev' => null];
    $st = $pdo->prepare('SELECT revision FROM ppcl_s_config_templates WHERE id = ?');
    $st->execute([$tid]);
    $rev = $st->fetchColumn();
    if ($rev === false) ppcl_err('templateId must name an existing template', 422);
    return ['set' => true, 'id' => $tid, 'rev' => (int)$rev];
}

/**
 * Link a configuration to a template (or unlink it), audited. Only the link: the parameters stay as they are -
 * applying a template is the Templates page's job.
 *
 * @param array{id:string, username:string, displayName:string} $who
 * @param array{set:bool, id:?string, rev:?int} $tmpl
 */
function ppcl_ent_link_template(PDO $pdo, array $who, string $id, string $name, ?string $oldTid, array $tmpl): void {
    if (!$tmpl['set'] || $tmpl['id'] === $oldTid) return;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE ppcl_s_processes SET source_template_id = ?, source_template_revision = ?, updated_at = ? WHERE id = ?')
            ->execute([$tmpl['id'], $tmpl['rev'], date('c'), $id]);
        ppcl_struct_audit($pdo, $who, 'entity.update', 'configuration', $id, $name,
            $who['username'] . ' ' . ($tmpl['id'] !== null ? 'linked configuration "' . $name . '" to template ' . $tmpl['id'] : 'unlinked configuration "' . $name . '" from its template'),
            ['fieldName' => 'source_template_id', 'oldValue' => $oldTid ?? '', 'newValue' => $tmpl['id'] ?? '']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    ppcl_dispatch_webhooks($pdo, 'entity.updated', ['type' => 'processes', 'id' => $id, 'templateId' => $tmpl['id']]);
}

/** The item as the API shows it, read back after a write. */
function ppcl_ent_reply(PDO $pdo, string $type, array $meta, string $id, int $code): never {
    $row = ppcl_ent_row($pdo, $meta['table'], $id);
    if ($row === null) ppcl_err('Not found', 404);
    ppcl_ok([$meta['itemKey'] => ppcl_entity_row_to_api($type, $row)], $code);
}

/* ------------------------------------------------------------------------------------------ the request */

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    // Login first. The "types" hint below returned before the ppcl_require_perm()
    // call further down, so an anonymous GET with no ?type still got a response
    // from an otherwise authenticated API. Audit 2026-09-06.
    ppcl_require_login();
    $method = $_SERVER['REQUEST_METHOD'];
    $map = ppcl_entity_map();
    $in = ppcl_json_input();
    $type = trim((string)(is_scalar($in['type'] ?? null) ? $in['type'] : (is_string($_GET['type'] ?? null) ? $_GET['type'] : '')));
    if ($type === '' || !isset($map[$type])) {
        if ($method === 'GET' && $type === '') {
            ppcl_ok(['types' => array_keys($map), 'hint' => 'Pass type=buildings|projects|families|products|processes|lines']);
        }
        ppcl_err('Invalid or missing type. Use: ' . implode(', ', array_keys($map)));
    }
    $meta = $map[$type];
    $table = $meta['table'];

    if ($method === 'GET') {
        ppcl_require_perm('ppcl.view');
        $id = trim((string)(is_string($_GET['id'] ?? null) ? $_GET['id'] : ''));
        if ($id !== '') {
            $row = ppcl_ent_row($pdo, $table, $id);
            if (!$row) ppcl_err('Not found', 404);
            ppcl_ok([$meta['itemKey'] => ppcl_entity_row_to_api($type, $row)]);
        }
        $rows = $pdo->query("SELECT * FROM {$table} ORDER BY name")->fetchAll();
        $list = array_map(fn($r) => ppcl_entity_row_to_api($type, $r), $rows);
        ppcl_ok([$meta['listKey'] => $list, 'count' => count($list), 'type' => $type]);
    }

    $actor = ppcl_require_perm($method === 'DELETE' ? 'ppcl.config.delete' : 'ppcl.config.edit');
    $who = ppcl_struct_actor($actor, 0, '');
    $stype = ppcl_ent_struct_type($type);
    $smeta = $stype !== null ? ppcl_struct_meta()[$stype] : null;
    $pf = ppcl_ent_parent_field($type);

    if ($method === 'POST') {
        foreach ($meta['required'] as $req) {
            if (ppcl_ent_field($in, $req) === '') ppcl_err($req . ' required');
        }
        $id = ppcl_ent_field($in, 'id');
        if ($id !== '') {
            if (!ppcl_ent_id_ok($id)) ppcl_err('id must be 1-64 characters: letters, digits, _ or -');
            if (ppcl_ent_row($pdo, $table, $id) !== null) ppcl_err('ID already exists', 409);
        }
        [$name, $err] = ppcl_struct_clean_name(ppcl_ent_raw($in['name'] ?? null));
        if ($err !== null) ppcl_err($err);

        if ($type === 'lines') {
            [$code, $err] = ppcl_struct_clean_code(ppcl_ent_raw($in['code'] ?? null));
            if ($err !== null) ppcl_err($err);
            $building = ppcl_ent_field($in, 'buildingId');
            if ($building !== '') ppcl_ent_require_parent($pdo, 'building', 'buildingId', $building);
            $active = true;
            if (array_key_exists('active', $in)) {
                $active = ppcl_ent_bool($in['active']);
                if ($active === null) ppcl_err('active must be true or false');
            }
            $res = ppcl_struct_line_save($pdo, $who, '', ['name' => $name, 'code' => $code, 'building_id' => $building, 'active' => $active ? '1' : ''], $id);
            if (!$res['ok']) ppcl_err($res['error'], ppcl_ent_fail_code($res));
            ppcl_ent_reply($pdo, $type, $meta, (string)$res['id'], 201);
        }

        [$desc, $err] = ppcl_struct_clean_text(ppcl_ent_raw($in['description'] ?? null));
        if ($err !== null) ppcl_err($err);
        $parentId = '';
        if ($pf !== null) {
            $parentId = ppcl_ent_field($in, $pf);
            ppcl_ent_require_parent($pdo, (string)$smeta['parent'], $pf, $parentId);
        }
        if (ppcl_struct_sibling_taken($pdo, (string)$stype, $pf !== null ? $parentId : null, $name)) {
            ppcl_err(__('ppcl.structure.err_duplicate', ['name' => $name]), 409);
        }
        $tmpl = ppcl_ent_template($pdo, $type, $in);
        $res = ppcl_struct_create($pdo, $who, (string)$stype, $parentId, $name, $desc, $id);
        if (!$res['ok']) ppcl_err($res['error'], ppcl_ent_fail_code($res));
        ppcl_ent_link_template($pdo, $who, (string)$res['id'], $name, null, $tmpl);
        ppcl_ent_reply($pdo, $type, $meta, (string)$res['id'], 201);
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $id = ppcl_ent_text($in['id'] ?? (is_string($_GET['id'] ?? null) ? $_GET['id'] : ''));
        if ($id === null || $id === '') ppcl_err('id required');
        $row = ppcl_ent_row($pdo, $table, $id);
        if (!$row) ppcl_err('Not found', 404);
        $given = array_values(array_filter(array_keys($meta['fields']), static fn(string $f): bool => array_key_exists($f, $in)));
        if (!$given) ppcl_err('No fields to update');

        if ($type === 'lines') {
            $name = (string)$row['name'];
            if (array_key_exists('name', $in)) {
                [$name, $err] = ppcl_struct_clean_name(ppcl_ent_raw($in['name']));
                if ($err !== null) ppcl_err($err);
            }
            $code = (string)($row['code'] ?? '');
            if (array_key_exists('code', $in)) {
                [$code, $err] = ppcl_struct_clean_code(ppcl_ent_raw($in['code']));
                if ($err !== null) ppcl_err($err);
            }
            $building = (string)($row['building_id'] ?? '');
            if (array_key_exists('buildingId', $in)) {
                $building = ppcl_ent_field($in, 'buildingId');
                if ($building !== '') ppcl_ent_require_parent($pdo, 'building', 'buildingId', $building);
            }
            $active = (int)$row['active'] === 1;
            if (array_key_exists('active', $in)) {
                $active = ppcl_ent_bool($in['active']);
                if ($active === null) ppcl_err('active must be true or false');
            }
            $res = $given === ['active']
                ? ppcl_struct_line_set_active($pdo, $who, $id, $active)
                : ppcl_struct_line_save($pdo, $who, $id, ['name' => $name, 'code' => $code, 'building_id' => $building, 'active' => $active ? '1' : '']);
            if (!$res['ok']) ppcl_err($res['error'], ppcl_ent_fail_code($res));
            ppcl_ent_reply($pdo, $type, $meta, $id, 200);
        }

        $curName = (string)$row['name'];
        $curDesc = (string)($row['description'] ?? '');
        $name = $curName;
        $desc = $curDesc;
        if (array_key_exists('name', $in)) {
            [$name, $err] = ppcl_struct_clean_name(ppcl_ent_raw($in['name']));
            if ($err !== null) ppcl_err($err);
        }
        if (array_key_exists('description', $in)) {
            [$desc, $err] = ppcl_struct_clean_text(ppcl_ent_raw($in['description']));
            if ($err !== null) ppcl_err($err);
        }
        $curParent = $smeta['parent_col'] !== null ? (string)$row[$smeta['parent_col']] : null;
        $parent = $curParent;
        if ($pf !== null && array_key_exists($pf, $in)) {
            $parent = ppcl_ent_field($in, $pf);
            if ($parent === '') ppcl_err($pf . ' required');
            if ($parent !== $curParent) ppcl_ent_require_parent($pdo, (string)$smeta['parent'], $pf, $parent);
        }
        $tmpl = ppcl_ent_template($pdo, $type, $in);
        $rename = $name !== $curName || $desc !== $curDesc;
        $move = $parent !== $curParent;

        /* every rule checked before the first write, so a refusal changes nothing */
        if (($rename || $move) && ppcl_struct_sibling_taken($pdo, (string)$stype, $parent, $name, $id)) {
            ppcl_err(__('ppcl.structure.err_duplicate', ['name' => $name]), 409);
        }
        $renameFirst = false;
        if ($move) {
            $newBuilding = ppcl_struct_building_of($pdo, (string)$smeta['parent'], (string)$parent);
            if ($newBuilding !== null && $newBuilding !== ppcl_struct_building_of($pdo, (string)$stype, $id)) {
                $foreign = ppcl_struct_foreign_line_configs($pdo, (string)$stype, $id, $newBuilding);
                if ($foreign > 0) ppcl_err(__n('ppcl.structure.err_move_lines', $foreign), 409);
            }
            /* a rename and a move in one request are two steps; the order that keeps the names apart at each step */
            if ($rename && ppcl_struct_sibling_taken($pdo, (string)$stype, $parent, $curName, $id)) {
                if (ppcl_struct_sibling_taken($pdo, (string)$stype, $curParent, $name, $id)) {
                    ppcl_err('Rename and move in two requests: "' . $curName . '" is taken under the new ' . $pf . ' and "' . $name . '" under the current one.', 409);
                }
                $renameFirst = true;
            }
        }
        foreach ($renameFirst ? ['rename', 'move'] : ['move', 'rename'] as $step) {
            $res = null;
            if ($step === 'move' && $move) $res = ppcl_struct_move($pdo, $who, (string)$stype, $id, (string)$parent);
            if ($step === 'rename' && $rename) $res = ppcl_struct_update($pdo, $who, (string)$stype, $id, $name, $desc);
            if ($res !== null && !$res['ok']) ppcl_err($res['error'], ppcl_ent_fail_code($res));
        }
        ppcl_ent_link_template($pdo, $who, $id, $name, isset($row['source_template_id']) ? (string)$row['source_template_id'] : null, $tmpl);
        ppcl_ent_reply($pdo, $type, $meta, $id, 200);
    }

    if ($method === 'DELETE') {
        $id = ppcl_ent_text($in['id'] ?? (is_string($_GET['id'] ?? null) ? $_GET['id'] : ''));
        if ($id === null || $id === '') ppcl_err('id required');
        $row = ppcl_ent_row($pdo, $table, $id);
        if (!$row) ppcl_err('Not found', 404);
        if ($type === 'lines') {
            $res = ppcl_struct_line_delete($pdo, $who, $id);
        } else {
            if ($smeta['child'] !== null) {
                $cm = ppcl_struct_meta()[$smeta['child']];
                $st = $pdo->prepare('SELECT COUNT(*) FROM ' . $cm['table'] . ' WHERE ' . $cm['parent_col'] . ' = ?');
                $st->execute([$id]);
                $below = (int)$st->fetchColumn();
                if ($below > 0) {
                    ppcl_err(ppcl_struct_type_label((string)$stype) . ' "' . $row['name'] . '" has ' . $below . ' '
                        . ($below === 1 ? 'item' : 'items') . ' under it. Delete those first: the API deletes one item at a time.', 409);
                }
            }
            $res = ppcl_struct_delete($pdo, $who, (string)$stype, $id);
        }
        if (!$res['ok']) ppcl_err($res['error'], ppcl_ent_fail_code($res));
        ppcl_ok(['message' => 'Deleted', 'type' => $type, 'id' => $id]);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    /* the cause goes to the server's log; the caller learns only that it was not its fault */
    error_log('api/ppcl/entities.php: ' . get_class($e) . ': ' . $e->getMessage());
    ppcl_err('Server error', 500);
}
