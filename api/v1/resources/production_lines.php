<?php
/**
 * Production Lines Resource Handler
 *
 * Audited 2026-10-12 against the line editor, _mgmt/setup_workshops_lines.php (add_line / edit_line :271-293,
 * delete_line :303-307). The routes now use that page's permissions - view_production_lines to read,
 * manage_production_lines to write - instead of the equipment ones (the two are equal for every role today
 * only because rbac.php's backfill copies one into the other). Lines are named the editor's way: the
 * sub-segment code (workshop code + PU-C-ID + line number) in front of the base name, the base name kept in
 * old_code. status is not accepted: nothing in the app sets it (every line is created with the column's
 * 'Active'), and this route used to store any text there.
 */

/**
 * The editor's columns for a line, from the request laid over the line's current values (null when creating),
 * the way the edit form is pre-filled (setup_workshops_lines.php:572-580). Refuses with 422 rather than
 * cutting a value short. One difference from the page: with no codes the name is the base name alone, where
 * the page writes ' - ' in front of it (see the notes).
 */
function production_lines_columns(PDO $pdo, array $input, ?array $current): array
{
    foreach ($input as $k => $v) {
        if ($v !== null && !is_scalar($v)) api_error("'$k' must be a single value", 422);
    }
    $sub = (string)($current['sub_segment_id'] ?? '');
    $col = [
        'workshop_id'    => (int)($current['workshop_id'] ?? 0),
        'base'           => (string)(($current['old_code'] ?? '') !== '' ? $current['old_code'] : ($current['name'] ?? '')),
        'products_built' => (string)($current['products_built'] ?? ''),
        'ws_code'        => substr($sub, 0, 1),
        'pu_c_id'        => substr($sub, 1, 1),
        'line_num'       => substr($sub, 2, 2),
    ];
    if (array_key_exists('workshop_id', $input)) {
        $w = $input['workshop_id'];
        $col['workshop_id'] = (is_int($w) || (is_string($w) && ctype_digit(trim($w)))) ? (int)trim((string)$w) : 0;
    }
    if (array_key_exists('name', $input))           { $col['base'] = trim((string)$input['name']); }
    if (array_key_exists('products_built', $input)) { $col['products_built'] = trim((string)$input['products_built']); }
    foreach (['ws_code' => 1, 'pu_c_id' => 1, 'line_num' => 2] as $k => $max) {   /* the form's maxlength */
        if (!array_key_exists($k, $input)) { continue; }
        $col[$k] = trim((string)$input[$k]);
        if (mb_strlen((string)$col[$k]) > $max) api_error("$k is at most $max character" . ($max > 1 ? 's' : ''), 422);
    }
    if ($col['base'] === '') api_error('name is required (the line\'s base name; the sub-segment code is put in front of it)', 422);
    $ws = $pdo->prepare('SELECT 1 FROM workshops WHERE workshop_id = ?');
    $ws->execute([$col['workshop_id']]);
    if ($col['workshop_id'] <= 0 || !$ws->fetchColumn()) api_error('workshop_id does not name a workshop', 422);

    $col['sub_segment_id'] = $col['ws_code'] . $col['pu_c_id'] . $col['line_num'];
    $col['name'] = $col['sub_segment_id'] === '' ? $col['base'] : $col['sub_segment_id'] . ' - ' . $col['base'];
    if (mb_strlen((string)$col['name']) > 255) api_error('name is too long (255 characters including the sub-segment code)', 422);
    return $col;
}

/** Fields the line editor offers; the others are refused by name. */
function production_lines_refuse_fields(array $input): void
{
    if (array_key_exists('status', $input)) {
        api_error('A line\'s status is not set anywhere in the app: every line is created Active and the line editor '
            . '(/_mgmt/setup_workshops_lines.php) has no status field', 422);
    }
    foreach (['sub_segment_id', 'old_code'] as $derived) {
        if (array_key_exists($derived, $input)) {
            api_error("$derived is derived: send ws_code, pu_c_id, line_num and name (the base name), as the line editor does", 422);
        }
    }
    $unknown = array_values(array_diff(array_keys($input), ['name', 'workshop_id', 'products_built', 'ws_code', 'pu_c_id', 'line_num']));
    if ($unknown) api_error('Not accepted: ' . implode(', ', $unknown) . '. Accepted: name, workshop_id, products_built, ws_code, pu_c_id, line_num', 422);
}

function handle_production_lines($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            require_api_perm('view_production_lines');   /* the directory's own gate (_prod/setup_vault_lines.php:8) */
            if ($id) {
                $stmt = $pdo->prepare("SELECT l.*, w.name as workshop_name FROM production_lines l LEFT JOIN workshops w ON l.workshop_id = w.workshop_id WHERE l.line_id = ?");
                $stmt->execute([$id]);
                $line = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$line) api_error('Production line not found', 404);
                api_response(true, $line);
            } else {
                $workshop_id = $_GET['workshop_id'] ?? null;
                $sql = "SELECT l.*, w.name as workshop_name FROM production_lines l LEFT JOIN workshops w ON l.workshop_id = w.workshop_id";
                $params = [];
                if ($workshop_id) {
                    $sql .= " WHERE l.workshop_id = ?";
                    $params[] = $workshop_id;
                }
                $sql .= " ORDER BY w.name, l.name";
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
                api_response(true, $items);
            }
            break;

        case 'POST':
            require_api_perm('manage_production_lines');
            $input = (array)$input;
            unset($input['csrf']);   /* a cookie session's token may ride in the body; it is not a field */
            production_lines_refuse_fields($input);
            if (empty($input['name']) || empty($input['workshop_id'])) {
                api_error('name and workshop_id are required');
            }
            $c = production_lines_columns($pdo, $input, null);
            /* the columns add_line writes (setup_workshops_lines.php:287); status keeps its default */
            $stmt = $pdo->prepare("INSERT INTO production_lines (workshop_id, name, products_built, pu_c_id, sub_segment_id, old_code) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$c['workshop_id'], $c['name'], $c['products_built'], $c['pu_c_id'], $c['sub_segment_id'], $c['base']]);
            $lineId = (int)$pdo->lastInsertId();
            /* the page writes no audit row; a headless change gets one, so it is attributable */
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('production_line.create', 'production_lines', (string)$lineId, null,
                ['workshop_id' => $c['workshop_id'], 'name' => $c['name'], 'sub_segment_id' => $c['sub_segment_id'], 'products_built' => $c['products_built']], 'REST v1');
            api_response(true, ['line_id' => $lineId], 'Production line created', 201);
            break;

        case 'PUT':
        case 'PATCH':
            require_api_perm('manage_production_lines');
            if (!$id) api_error('Line ID required');
            $input = (array)$input;
            unset($input['csrf']);
            production_lines_refuse_fields($input);
            if (!$input) api_error('No fields to update');
            $cur = $pdo->prepare('SELECT * FROM production_lines WHERE line_id = ?');
            $cur->execute([(int)$id]);
            $before = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$before) api_error('Production line not found', 404);
            /* edit_line rewrites every column it owns from the pre-filled form; so does this */
            $c = production_lines_columns($pdo, $input, $before);
            $stmt = $pdo->prepare("UPDATE production_lines SET workshop_id = ?, name = ?, products_built = ?, pu_c_id = ?, sub_segment_id = ?, old_code = ? WHERE line_id = ?");
            $stmt->execute([$c['workshop_id'], $c['name'], $c['products_built'], $c['pu_c_id'], $c['sub_segment_id'], $c['base'], (int)$id]);
            /* the line's machines carry its workshop and name - the page's editor brings them along, and so does this */
            require_once __DIR__ . '/../../../inc/batch_rules.php';
            wcc_line_sync_machines($pdo, (int)$id);
            $after = ['workshop_id' => $c['workshop_id'], 'name' => $c['name'], 'products_built' => $c['products_built'],
                      'pu_c_id' => $c['pu_c_id'], 'sub_segment_id' => $c['sub_segment_id'], 'old_code' => $c['base']];
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('production_line.update', 'production_lines', (string)(int)$id, array_intersect_key($before, $after), $after, 'REST v1');
            api_response(true, null, 'Production line updated');
            break;

        case 'DELETE':
            require_api_perm('manage_production_lines');
            if (!$id) api_error('Line ID required');
            $cur = $pdo->prepare('SELECT * FROM production_lines WHERE line_id = ?');
            $cur->execute([(int)$id]);
            $before = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$before) api_error('Production line not found', 404);
            /* OP-90: not while live machines or toolings are on it - the page's own guard, the same count */
            require_once __DIR__ . '/../../../inc/batch_rules.php';
            $use = wcc_place_in_use($pdo, 'line', (int)$id);
            if ($use === null) {
                api_error('What uses this line could not be checked, so nothing was deleted. Try again; the server log says why.', 503);
            }
            if ($use['machines'] + $use['toolings'] > 0) {
                api_error('This line is still in use (machines: ' . $use['machines'] . ', toolings: ' . $use['toolings']
                    . '); move them to another line first.', 409);
            }
            /* a hard delete, as the page's delete_line is; its machine slots go with it (fk_les_line CASCADE) */
            $stmt = $pdo->prepare("DELETE FROM production_lines WHERE line_id = ?");
            $stmt->execute([(int)$id]);
            require_once __DIR__ . '/../../../inc/audit.php';
            wcc_audit_log('production_line.delete', 'production_lines', (string)(int)$id, $before, null, 'REST v1');
            api_response(true, null, 'Production line deleted');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
