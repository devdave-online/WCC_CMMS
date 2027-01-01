<?php
/**
 * Equipment Resource Handler
 *
 * OP-59 (2026-10-15): POST and PUT take workshop_id and line_id, and the stored workshop_name / line_name are
 * filled from the workshop and line tables by id on every create and update (inc/vault_saves.php), exactly
 * like the equipment vault form. A line without a workshop takes its own; a line from another workshop is a 400.
 *
 * DR-06 (David 2026-10-22): equipment_type is accepted (d3); the machine's line slot follows its line on every POST and
 * PUT, as in the vault - a PUT that moves a slotted machine is done, not refused (d5 "Do it + report + log"): the answer
 * names slot_freed / slot_taken and the freed slot's audit row keeps the warning the vault would have shown. DELETE
 * retires through the vault's own rule, which frees the slot (A17).
 *
 * OP-109: category is one of the equipment category list (GET /equipment-categories). An unknown or a retired one is a 422
 * that names it; a PUT that sends the value the machine already has changes nothing, whatever that value is.
 */

require_once __DIR__ . '/../../../inc/vault_saves.php';
require_once __DIR__ . '/../../../inc/line_slots.php';
require_once __DIR__ . '/../../../inc/equipment_status.php';
require_once __DIR__ . '/../../../inc/equipment_categories.php';

/**
 * The slot change for the answer: null, or the slot freed / taken.
 * @param array<string,mixed>|null $s
 * @return array<string,mixed>|null
 */
function equipment_api_slot(?array $s): ?array
{
    return $s === null ? null : ['slot_id' => (int)$s['slot_id'], 'line_id' => (int)$s['line_id'], 'slot_name' => (string)$s['slot_name']];
}

/**
 * The plain columns a POST / PUT may set, validated. A key that is absent or null is left out (unchanged).
 *
 * @param array<string,mixed> $input
 * @return array<string,mixed>
 */
function equipment_api_plain_fields(array $input): array
{
    $out = [];
    if (isset($input['equip_name'])) {
        if (!is_string($input['equip_name']) || trim((string)$input['equip_name']) === '' || mb_strlen((string)$input['equip_name'], 'UTF-8') > 100) {
            api_error('equip_name must be text of 1 to 100 characters', 422);
        }
        $out['equip_name'] = $input['equip_name'];
    }
    foreach (['plant_name' => 100, 'equipment_type' => 100] as $f => $max) {
        if (isset($input[$f])) {
            if (!is_string($input[$f]) || mb_strlen((string)$input[$f], 'UTF-8') > $max) {
                api_error($f . ' must be text of at most ' . $max . ' characters', 422);
            }
            $out[$f] = $input[$f];
        }
    }
    if (isset($input['criticality'])) {
        if (!in_array($input['criticality'], ['A', 'B', 'C'], true)) api_error('criticality must be A, B or C', 422);
        $out['criticality'] = $input['criticality'];
    }
    if (isset($input['is_active'])) {
        if (!in_array($input['is_active'], [0, 1, '0', '1', true, false], true)) api_error('is_active must be 0 or 1', 422);
        $out['is_active'] = (int)(bool)$input['is_active'];
    }
    return $out;
}

/**
 * The category to store (OP-109): ['write' => bool, 'value' => ?string], or the 422 that says what is wrong with it.
 *
 * @param array<string,mixed> $input
 * @param array<string,mixed>|null $stored
 * @return array{write:bool, value:?string}
 */
function equipment_api_category(PDO $pdo, array $input, ?array $stored): array
{
    $was = isset($stored['category']) ? (string)$stored['category'] : null;
    $c = wcc_eqcat_input($pdo, $input['category'] ?? null, $was, $stored !== null);
    if (!$c['ok']) {
        if ($c['error'] === 'not_text') { api_error('category must be text', 422); }
        $name = mb_substr((string)$input['category'], 0, 100, 'UTF-8');
        if ($c['error'] === 'retired') { api_error('category "' . $name . '" is retired and cannot be given to a machine; GET /equipment-categories lists the categories in use', 422); }
        $like = wcc_eqcat_lookalikes($name, wcc_eqcat_offered($pdo));
        api_error('category "' . $name . '" is not in the equipment category list' . ($like !== [] ? ' - did you mean "' . $like[0] . '"?' : '')
            . '; GET /equipment-categories lists the names, and they are added on the Equipment categories page', 422);
    }
    return ['write' => $c['write'], 'value' => $c['value']];
}

/**
 * The location to store: workshop_id / line_id from the body when sent (null clears), else as stored; the names
 * always from the tables. Answers 400 on an id that is not a positive integer, does not exist, or a line that
 * belongs to another workshop.
 *
 * @param array<string,mixed> $input
 * @param array<string,mixed>|null $stored
 * @return array{ok:bool, error:string, workshop_id:?int, line_id:?int, workshop_name:?string, line_name:?string}
 */
function equipment_api_location(PDO $pdo, array $input, ?array $stored): array
{
    $ids = [];
    foreach (['workshop_id', 'line_id'] as $f) {
        if (array_key_exists($f, $input)) {
            $v = wcc_vault_id($input[$f]);
            if ($v === false) api_error($f . ' must be a positive integer or null', 422);
            $ids[$f] = $v;
        } else {
            $ids[$f] = ($stored[$f] ?? null) !== null ? (int)$stored[$f] : null;
        }
    }
    /* line_id sent without workshop_id: the line decides the workshop (a line belongs to exactly one) */
    if (array_key_exists('line_id', $input) && !array_key_exists('workshop_id', $input) && $ids['line_id'] !== null) {
        $ids['workshop_id'] = null;
    }
    $loc = wcc_equipment_location($pdo, $ids['workshop_id'], $ids['line_id'], $stored);
    if (!$loc['ok']) {
        $msg = [
            'workshop_not_found'     => 'workshop_id does not exist',
            'line_not_found'         => 'line_id does not exist',
            'line_in_other_workshop' => 'line_id belongs to another workshop than workshop_id (send both, or line_id alone)',
        ];
        api_error($msg[$loc['error']] ?? 'Invalid location', 400);
    }
    return $loc;
}

function handle_equipment($method, $id, $input) {
    global $pdo;

    switch ($method) {
        case 'GET':
            if ($id) {
                require_api_perm('view_equipment');
                $stmt = $pdo->prepare("SELECT * FROM equipment WHERE equip_id = ? AND deleted_at IS NULL");
                $stmt->execute([$id]);
                $item = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$item) api_error('Equipment not found', 404);
                /* OP-71 / CA-30: the repair start limit and the last close, so the app can apply the rule offline */
                require_once __DIR__ . '/../../../inc/ticket_backfill.php';
                api_response(true, wcc_start_limit_decorate($pdo, [$item])[0]);
            } else {
                require_api_perm('view_equipment');
                list($page, $per_page, $offset) = get_pagination();
                $category = $_GET['category'] ?? null;
                $active = $_GET['is_active'] ?? null;
                $asset_uuid = $_GET['asset_uuid'] ?? null;
                $search = $_GET['search'] ?? '';
                $sql = "SELECT * FROM equipment WHERE deleted_at IS NULL";
                $params = [];
                if ($category) {
                    $sql .= " AND category = ?";
                    $params[] = $category;
                }
                if ($active !== null) {
                    $sql .= " AND is_active = ?";
                    $params[] = (int)$active;
                }
                // Exact asset tag lookup (QR/barcode scan from the companion app).
                if ($asset_uuid) {
                    $sql .= " AND asset_uuid = ?";
                    $params[] = $asset_uuid;
                }
                // Free-text search across name / asset tag / model.
                if ($search) {
                    $sql .= " AND (equip_name LIKE ? OR asset_uuid LIKE ? OR oem_model LIKE ?)";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                    $params[] = "%$search%";
                }
                $sql .= " ORDER BY equip_id DESC LIMIT ? OFFSET ?";
                $params[] = $per_page;
                $params[] = $offset;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
                require_once __DIR__ . '/../../../inc/ticket_backfill.php';
                $items = wcc_start_limit_decorate($pdo, $items);   /* OP-71 / CA-30 */
                $meta = ['page' => $page, 'per_page' => $per_page, 'returned' => count($items), 'start_limit_site' => wcc_start_limit_site($pdo)];
                api_response(true, $items, '', 200, $meta);
            }
            break;

        case 'POST':
            require_api_perm('manage_equipment');
            if (empty($input['equip_name']) || !is_string($input['equip_name'])) api_error('equip_name is required', 422);
            $plain = equipment_api_plain_fields($input);
            $cat = equipment_api_category($pdo, $input, null);
            $loc = equipment_api_location($pdo, $input, null);
            $row = [
                'equip_name'    => $plain['equip_name'],
                'category'      => $cat['value'],
                'equipment_type' => isset($plain['equipment_type']) && trim((string)$plain['equipment_type']) !== '' ? trim((string)$plain['equipment_type']) : null,
                'criticality'   => $plain['criticality'] ?? 'B',
                'is_active'     => $plain['is_active'] ?? 1,
                'plant_name'    => $plain['plant_name'] ?? null,
                'workshop_id'   => $loc['workshop_id'],
                'line_id'       => $loc['line_id'],
                'workshop_name' => $loc['workshop_name'],
                'line_name'     => $loc['line_name'],
            ];
            $pdo->beginTransaction();
            try {
                if (!wcc_eqcat_hold($pdo, $cat['value'])) { api_error('category was renamed or retired meanwhile; GET /equipment-categories and send it again', 409); }
                $stmt = $pdo->prepare("INSERT INTO equipment (equip_name, category, equipment_type, criticality, is_active, plant_name,
                                              workshop_id, line_id, workshop_name, line_name)
                                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute(array_values($row));
                $newId = (int)$pdo->lastInsertId();
                wcc_equipment_status_note($pdo, $newId, 'rest');   /* OP-98 A */
                wcc_audit_log('equipment.create', 'equipment', (string)$newId, null, $row, 'REST v1');
                $slot = wcc_slot_sync_machine($pdo, $newId, ' (REST v1)');   /* DR-06: a slot on its line, as the vault's create */
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            /* DR-05: a new machine joins an open machine check that covers it, unchecked - as the vault's save does */
            require_once __DIR__ . '/../../../inc/inventory_checks.php';
            invc_join_new_machine($pdo, $newId);
            api_response(true, [
                'equip_id'      => $newId,
                'workshop_id'   => $loc['workshop_id'],
                'line_id'       => $loc['line_id'],
                'workshop_name' => $loc['workshop_name'],
                'line_name'     => $loc['line_name'],
                'slot_taken'    => equipment_api_slot($slot['taken']),
            ], 'Equipment created', 201);
            break;

        case 'PUT':
            require_api_perm('manage_equipment');
            if (!$id) api_error('Equipment ID required');
            $cur = $pdo->prepare('SELECT * FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
            $cur->execute([(int)$id]);
            $stored = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$stored) api_error('Equipment not found', 404);
            $accepted = ['equip_name', 'category', 'equipment_type', 'criticality', 'is_active', 'plant_name', 'workshop_id', 'line_id'];
            if (array_intersect($accepted, array_keys($input)) === []) api_error('No fields to update');

            $set = equipment_api_plain_fields($input);
            $cat = equipment_api_category($pdo, $input, $stored);
            if ($cat['write']) { $set['category'] = $cat['value']; }
            if (isset($set['equipment_type'])) {
                $set['equipment_type'] = trim((string)$set['equipment_type']) !== '' ? trim((string)$set['equipment_type']) : null;
            }
            /* OP-59: the location and its two name copies are written on EVERY update - the names refilled from
               the workshop and line tables by id, so they can never be left blank or stale by a save */
            $loc = equipment_api_location($pdo, $input, $stored);
            $set['workshop_id']   = $loc['workshop_id'];
            $set['line_id']       = $loc['line_id'];
            $set['workshop_name'] = $loc['workshop_name'];
            $set['line_name']     = $loc['line_name'];

            $fields = [];
            $params = [];
            foreach ($set as $f => $v) {
                $fields[] = "$f = ?";
                $params[] = $v;
            }
            $params[] = (int)$id;
            /* d5: the move is done and logged - the warning the vault would have shown is kept on the freed slot */
            $warn = wcc_slot_warning($pdo, [(int)$id], $loc['line_id'] !== null ? (int)$loc['line_id'] : null);
            $pdo->beginTransaction();
            try {
                if ($cat['write'] && !wcc_eqcat_hold($pdo, $cat['value'])) { api_error('category was renamed or retired meanwhile; GET /equipment-categories and send it again', 409); }
                $stmt = $pdo->prepare("UPDATE equipment SET " . implode(', ', $fields) . " WHERE equip_id = ?");
                $stmt->execute($params);
                wcc_equipment_status_note($pdo, (int)$id, 'rest');   /* OP-98 A */
                [$before, $after] = wcc_vault_diff($stored, $set);
                if ($after) {
                    wcc_audit_log('equipment.update', 'equipment', (string)(int)$id, $before, $after, 'REST v1');
                }
                $slot = wcc_slot_sync_machine($pdo, (int)$id, ' (REST v1)', $warn);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
            api_response(true, [
                'equip_id'      => (int)$id,
                'workshop_id'   => $loc['workshop_id'],
                'line_id'       => $loc['line_id'],
                'workshop_name' => $loc['workshop_name'],
                'line_name'     => $loc['line_name'],
                'slot_freed'    => equipment_api_slot($slot['freed']),
                'slot_taken'    => equipment_api_slot($slot['taken']),
            ], 'Equipment updated');
            break;

        case 'DELETE':
            require_api_perm('manage_equipment');
            if (!$id) api_error('Equipment ID required');
            /* OP-84: an unknown or already retired machine is a 404, not 'Equipment retired'. DR-06 / A17: the vault's own
               retire - audited, and its line slot freed with the warning kept - instead of a copy that left the slot held */
            require_once __DIR__ . '/../../../inc/equipment_rules.php';
            $live = $pdo->prepare('SELECT 1 FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
            $live->execute([(int)$id]);
            if (!$live->fetchColumn()) api_error('Equipment not found', 404);
            $freed = wcc_slot_of($pdo, (int)$id);
            if (wcc_equipment_retire($pdo, (int)$id, ' (REST v1)', wcc_equipment_retire_warning($pdo, [(int)$id])) !== null) api_error('Equipment not retired', 500);
            api_response(true, ['equip_id' => (int)$id, 'slot_freed' => equipment_api_slot($freed)], 'Equipment retired');
            break;

        default:
            api_error('Method not allowed', 405);
    }
}
