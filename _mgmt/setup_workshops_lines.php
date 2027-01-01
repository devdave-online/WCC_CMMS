<?php

require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_production_lines');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../_eam/label_lib.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/batch_rules.php';   /* the rules the single and the batch actions share (OP-60) */
require_once __DIR__ . '/../inc/line_slots.php';    /* DR-06: a machine's slot follows its line, from every door */

/* Public demo (OP-60): the batch bar's writes are blocked, and so are the single actions they repeat, so the
   two answer alike - move (batch_move_lines / edit_line), delete (batch_delete_lines / ?delete_line=, and
   ?delete_workshop=, through the destructive-GET net) and the workshop order (batch_reorder_workshops /
   reorder_workshop). The batch bar posts JSON; the guard reads JSON bodies since OP-60. */
wcc_demo_guard_post([
    'batch_move_lines'        => 'Moving production lines',
    'edit_line'               => 'Editing production lines',
    'batch_delete_lines'      => 'Deleting production lines',
    'batch_reorder_workshops' => 'Reordering workshops',
    'reorder_workshop'        => 'Reordering workshops',
    /* DR-06: the slot configurator's writes were not guarded */
    'save_slot'               => 'Editing line slots',
    'delete_slot'             => 'Deleting line slots',
    'map_equip'               => 'Mapping machines to line slots',
    'clone_config'            => 'Copying a line layout',
]);
wcc_demo_guard_destructive_get();

$pdo = get_wcc_db_connection();
$label_cfg = wcc_line_label_settings($pdo);

// Handle Workshop Creation/Editing/Reordering
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $contentType = isset($_SERVER["CONTENT_TYPE"]) ? trim((string)$_SERVER["CONTENT_TYPE"]) : '';
    if (strpos($contentType, 'application/json') !== false) {
        $input = json_decode(file_get_contents('php://input'), true);
        if (isset($input['action']) && $input['action'] === 'batch_reorder_workshops') {
            require_once __DIR__ . '/../inc/csrf.php';
            // Verify CSRF manually for JSON payload
            if (!isset($input['csrf']) || $input['csrf'] !== $_SESSION['csrf_token']) {
                http_response_code(403); exit;
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE workshops SET display_order = ? WHERE workshop_id = ?");
            foreach ($input['orders'] as $index => $w_id) {
                $stmt->execute([$index + 1, (int)$w_id]);
            }
            $pdo->commit();
            echo json_encode(['status' => 'success']);
            exit;
        }
        /* Batch move (OP-60): each line is moved exactly as the line editor moves one - the form pre-filled from
           the line, the workshop changed and the workshop code set to the new workshop's (wcc_line_move). It used
           to swap the code's first character and leave the name alone, so a moved line kept its old workshop's
           code in its name; it wrote no audit row and left the line's machines in the old workshop. */
        if (isset($input['action']) && $input['action'] === 'batch_move_lines') {
            if (!wcc_csrf_valid(is_string($input['csrf'] ?? null) ? $input['csrf'] : null)) {
                http_response_code(403); exit;
            }
            header('Content-Type: application/json');
            $target_ws = (int)($input['workshop_id'] ?? 0);
            $line_ids = wcc_batch_ids($input['line_ids'] ?? null);
            if ($line_ids === []) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => __('mgmt.setup_workshops_lines.batch_none')]);
                exit;
            }
            if (wcc_workshop_line_code($pdo, $target_ws) === null) {
                http_response_code(422);
                echo json_encode(['status' => 'error', 'message' => __('mgmt.setup_workshops_lines.batch_no_workshop')]);
                exit;
            }
            $moved = 0;
            $skipped = [];
            $pdo->beginTransaction();
            foreach ($line_ids as $lid) {
                $r = wcc_line_move($pdo, $lid, $target_ws, ' (batch)');
                if ($r['ok']) { $moved++; continue; }
                $skipped[] = ['id' => $lid, 'name' => $r['name'], 'reason' => (string)$r['reason']];
            }
            $pdo->commit();
            echo json_encode(['status' => 'success', 'moved' => $moved, 'skipped' => $skipped,
                              'notice' => wcc_batch_skipped_notice('mgmt.setup_workshops_lines.batch_not_done', $skipped)]);
            exit;
        }
        /* Batch delete (OP-60): one audit row per line, as the single delete now writes (wcc_line_delete). */
        if (isset($input['action']) && $input['action'] === 'batch_delete_lines') {
            if (!wcc_csrf_valid(is_string($input['csrf'] ?? null) ? $input['csrf'] : null)) {
                http_response_code(403); exit;
            }
            header('Content-Type: application/json');
            $line_ids = wcc_batch_ids($input['line_ids'] ?? null);
            if ($line_ids === []) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => __('mgmt.setup_workshops_lines.batch_none')]);
                exit;
            }
            $deleted = 0;
            $skipped = [];
            $pdo->beginTransaction();
            foreach ($line_ids as $lid) {
                $why = wcc_place_delete_refusal($pdo, 'line', $lid);   /* OP-90: still in use */
                if ($why !== null) { $skipped[] = ['id' => $lid, 'name' => '', 'reason' => $why]; continue; }
                if (wcc_line_delete($pdo, $lid, ' (batch)') !== null) { $deleted++; continue; }
                $skipped[] = ['id' => $lid, 'name' => '', 'reason' => __('mgmt.setup_workshops_lines.err_line_not_found')];
            }
            $pdo->commit();
            echo json_encode(['status' => 'success', 'deleted' => $deleted, 'skipped' => $skipped,
                              'notice' => wcc_batch_skipped_notice('mgmt.setup_workshops_lines.batch_not_done', $skipped)]);
            exit;
        }
        
        // Line Configurator Endpoints
        if (isset($input['action'])) {
            require_once __DIR__ . '/../inc/csrf.php';
            if (!isset($input['csrf']) || $input['csrf'] !== $_SESSION['csrf_token']) {
                http_response_code(403); exit;
            }
            
            if ($input['action'] === 'get_slots') {
                $stmt = $pdo->prepare("
                    SELECT s.*, e.equip_name, e.oem_brand, e.oem_model, e.asset_uuid, COALESCE(e.is_placeholder, 0) AS is_placeholder
                    FROM line_equipment_slots s 
                    LEFT JOIN equipment e ON s.allocated_equip_id = e.equip_id 
                    WHERE s.line_id = ? 
                    ORDER BY s.display_order ASC, s.slot_id ASC
                ");
                $stmt->execute([(int)$input['line_id']]);
                echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
                exit;
            }
            
            if ($input['action'] === 'save_slot') {
                if (empty($input['slot_id'])) {
                    $pdo->beginTransaction();
                    $line_id = (int)$input['line_id'];
                    $stmt = $pdo->prepare("INSERT INTO line_equipment_slots (line_id, slot_name, equipment_type) VALUES (?, ?, ?)");
                    $stmt->execute([$line_id, trim((string)$input['slot_name']), trim((string)$input['equipment_type'])]);
                    $slot_id = (int)$pdo->lastInsertId();
                    /* the new slot's placeholder: flagged (A18), named with its line and workshop, audited (inc/line_slots.php) */
                    $phantom_id = wcc_placeholder_create($pdo, $line_id, trim((string)$input['slot_name']), trim((string)$input['equipment_type']), ' (Line Config)');
                    $pdo->prepare("UPDATE line_equipment_slots SET allocated_equip_id = ? WHERE slot_id = ?")->execute([$phantom_id, $slot_id]);
                    $pdo->commit();
                } else {
                    $stmt = $pdo->prepare("UPDATE line_equipment_slots SET slot_name = ?, equipment_type = ? WHERE slot_id = ?");
                    $stmt->execute([trim((string)$input['slot_name']), trim((string)$input['equipment_type']), (int)$input['slot_id']]);
                }
                echo json_encode(['status' => 'success']);
                exit;
            }
            
            /* DR-06: a slot holding a real machine is not deleted - the machine's slot follows its line, so it would only
               take another one (map another machine into the slot, or move this one in the vault, first). A slot's own
               placeholder is retired with it - never deleted, it may carry tickets and documents. Audited. */
            if ($input['action'] === 'delete_slot') {
                $st = $pdo->prepare('SELECT s.*, e.equip_name, e.is_placeholder, e.deleted_at FROM line_equipment_slots s
                                       LEFT JOIN equipment e ON e.equip_id = s.allocated_equip_id WHERE s.slot_id = ?');
                $st->execute([(int)$input['slot_id']]);
                $slot = $st->fetch(PDO::FETCH_ASSOC);
                if (!$slot) {
                    http_response_code(404);
                    echo json_encode(['status' => 'error', 'message' => __('mgmt.setup_workshops_lines.slot_gone')]);
                    exit;
                }
                $occupant = $slot['allocated_equip_id'] !== null && $slot['deleted_at'] === null ? (int)$slot['allocated_equip_id'] : null;
                if ($occupant !== null && (int)$slot['is_placeholder'] !== 1) {
                    http_response_code(409);
                    echo json_encode(['status' => 'error', 'message' => __('mgmt.setup_workshops_lines.slot_has_machine', ['name' => (string)$slot['equip_name']])]);
                    exit;
                }
                $pdo->beginTransaction();
                if ($occupant !== null) {
                    $pdo->prepare('UPDATE equipment SET deleted_at = NOW(), is_active = 0 WHERE equip_id = ? AND deleted_at IS NULL')->execute([$occupant]);
                    wcc_audit_log('equipment.retire', 'equipment', (string)$occupant, ['equip_name' => $slot['equip_name']], ['retired' => true], 'Placeholder of a deleted line slot (Line Config)');
                }
                $pdo->prepare("DELETE FROM line_equipment_slots WHERE slot_id = ?")->execute([(int)$slot['slot_id']]);
                wcc_audit_log('line_slot.delete', 'line_equipment_slots', (string)$slot['slot_id'],
                    array_intersect_key($slot, array_flip(['line_id', 'slot_name', 'equipment_type', 'allocated_equip_id'])), null, 'Line Config');
                $pdo->commit();
                echo json_encode(['status' => 'success']);
                exit;
            }

            if ($input['action'] === 'search_equip') {
                $q = '%' . trim((string)$input['query']) . '%';
                /* DR-06: only live real machines are mapped by hand - not a retired one (A17), not a placeholder (A18) */
                $stmt = $pdo->prepare("SELECT equip_id, equip_name, oem_brand, oem_model, asset_uuid FROM equipment
                                        WHERE deleted_at IS NULL AND is_placeholder = 0 AND (equip_name LIKE ? OR oem_brand LIKE ? OR asset_uuid LIKE ?) LIMIT 10");
                $stmt->execute([$q, $q, $q]);
                echo json_encode(['status' => 'success', 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
                exit;
            }
            
            /* DR-06 (Q4 "sync both ways"): mapping a machine stamps the slot's line on it in the vault (workshop and names
               follow); a slot it held on another line is freed once the person confirms the warning (logged); a placeholder
               it replaces is retired with everything it carried moved to the machine (d4) - it used to be hard-deleted,
               leaving its PM schedules, work orders and cycle count behind; a real machine it displaces takes another
               slot on its own line. Unmap frees the slot. All in inc/line_slots.php wcc_slot_place, audited. */
            if ($input['action'] === 'map_equip') {
                $equip_id = empty($input['equip_id']) ? null : (int)$input['equip_id'];
                $slot_id = (int)$input['slot_id'];
                $ack = null;
                if ($equip_id !== null) {
                    $sl = $pdo->prepare('SELECT line_id FROM line_equipment_slots WHERE slot_id = ?');
                    $sl->execute([$slot_id]);
                    $slotLine = $sl->fetchColumn();
                    $ack = $slotLine !== false ? wcc_slot_warning($pdo, [$equip_id], (int)$slotLine) : null;
                    if ($ack !== null && ($input['ack'] ?? false) !== true) {
                        http_response_code(409);
                        echo json_encode(['status' => 'need_ack', 'warning' => $ack]);
                        exit;
                    }
                }
                $r = wcc_slot_place($pdo, $slot_id, $equip_id, ' (Line Config)', $ack);
                if (!$r['ok']) {
                    $why = ['slot_gone'   => __('mgmt.setup_workshops_lines.slot_gone'),
                            'gone'        => __('mgmt.setup_workshops_lines.map_machine_gone'),
                            'placeholder' => __('mgmt.setup_workshops_lines.map_placeholder')];
                    http_response_code($r['error'] === 'slot_gone' ? 404 : 422);
                    echo json_encode(['status' => 'error', 'message' => $why[$r['error']] ?? __('mgmt.setup_workshops_lines.slot_failed')]);
                    exit;
                }
                echo json_encode(['status' => 'success']);
                exit;
            }
            
            if ($input['action'] === 'clone_config') {
                $source = (int)$input['source_line_id'];
                $target = (int)$input['target_line_id'];
                
                $slots = $pdo->prepare("SELECT slot_name, equipment_type, display_order FROM line_equipment_slots WHERE line_id = ?");
                $slots->execute([$source]);
                $source_slots = $slots->fetchAll(PDO::FETCH_ASSOC);
                

                /* DR-06: the target's old layout goes - its placeholders are retired (never deleted: they may carry tickets
                   and documents) and its real machines take a slot in the new layout by the rule (a placeholder of their
                   type first). Before, the old placeholders were left live with no slot and the machines left unslotted. */
                $held = $pdo->prepare('SELECT e.equip_id, e.equip_name, e.is_placeholder FROM line_equipment_slots s
                                         JOIN equipment e ON e.equip_id = s.allocated_equip_id
                                        WHERE s.line_id = ? AND e.deleted_at IS NULL');
                $held->execute([$target]);
                $held = $held->fetchAll(PDO::FETCH_ASSOC);
                $pdo->beginTransaction();
                foreach ($held as $h) {
                    if ((int)$h['is_placeholder'] !== 1) { continue; }
                    $pdo->prepare('UPDATE equipment SET deleted_at = NOW(), is_active = 0 WHERE equip_id = ?')->execute([(int)$h['equip_id']]);
                    wcc_audit_log('equipment.retire', 'equipment', (string)$h['equip_id'], ['equip_name' => $h['equip_name']], ['retired' => true],
                        'Placeholder of a replaced line layout (Line Config)');
                }
                $pdo->prepare("DELETE FROM line_equipment_slots WHERE line_id = ?")->execute([$target]);

                $ins = $pdo->prepare("INSERT INTO line_equipment_slots (line_id, slot_name, equipment_type, display_order) VALUES (?, ?, ?, ?)");
                $bind = $pdo->prepare("UPDATE line_equipment_slots SET allocated_equip_id = ? WHERE slot_id = ?");
                foreach ($source_slots as $s) {
                    $ins->execute([$target, $s['slot_name'], $s['equipment_type'], $s['display_order']]);
                    $newSlot = (int)$pdo->lastInsertId();
                    $bind->execute([wcc_placeholder_create($pdo, $target, (string)$s['slot_name'], $s['equipment_type'], ' (Line Config: layout copied)'), $newSlot]);
                }
                foreach ($held as $h) {
                    if ((int)$h['is_placeholder'] === 1) { continue; }
                    wcc_slot_sync_machine($pdo, (int)$h['equip_id'], ' (Line Config: layout copied)');
                }
                wcc_audit_log('line_slot.clone', 'production_lines', (string)$target, ['slots' => count($held)],
                    ['from_line' => $source, 'slots' => count($source_slots)], 'Line Config: layout copied');
                $pdo->commit();
                echo json_encode(['status' => 'success']);
                exit;
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'reorder_workshop') {
        wcc_csrf_require();
        $w_id = (int)($_POST['workshop_id'] ?? 0);
        $direction = $_POST['direction'] ?? '';
        
        $current = $pdo->prepare("SELECT display_order FROM workshops WHERE workshop_id = ?");
        $current->execute([$w_id]);
        $current_order = $current->fetchColumn();
        
        if ($current_order !== false) {
            if ($direction === 'up') {
                $swap = $pdo->prepare("SELECT workshop_id, display_order FROM workshops WHERE display_order < ? ORDER BY display_order DESC LIMIT 1");
            } else {
                $swap = $pdo->prepare("SELECT workshop_id, display_order FROM workshops WHERE display_order > ? ORDER BY display_order ASC LIMIT 1");
            }
            $swap->execute([$current_order]);
            $swap_target = $swap->fetch(PDO::FETCH_ASSOC);
            
            if ($swap_target) {
                // Swap them
                $pdo->prepare("UPDATE workshops SET display_order = ? WHERE workshop_id = ?")->execute([$swap_target['display_order'], $w_id]);
                $pdo->prepare("UPDATE workshops SET display_order = ? WHERE workshop_id = ?")->execute([$current_order, $swap_target['workshop_id']]);
            }
        }
        header("Location: /_mgmt/setup_workshops_lines.php"); exit;
    }

    if ($_POST['action'] === 'add_workshop' || $_POST['action'] === 'edit_workshop') {
        wcc_csrf_require();
        $w_id   = (int)($_POST['workshop_id'] ?? 0);
        $w_name = trim($_POST['workshop_name'] ?? '');
        $w_loc  = trim($_POST['workshop_location'] ?? '');
        
        if ($w_name) {
            if ($_POST['action'] === 'add_workshop') {
                // Get max order
                $max_order = $pdo->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM workshops")->fetchColumn();
                $pdo->prepare("INSERT INTO workshops (name, location, display_order) VALUES (?, ?, ?)")->execute([$w_name, $w_loc, $max_order]);
            } else if ($_POST['action'] === 'edit_workshop' && $w_id > 0) {
                $pdo->prepare("UPDATE workshops SET name = ?, location = ? WHERE workshop_id = ?")->execute([$w_name, $w_loc, $w_id]);
                wcc_workshop_sync_machines($pdo, $w_id);   /* its machines carried the old name (2026-10-15) */
            }
            header("Location: /_mgmt/setup_workshops_lines.php"); exit;
        }
    }
    
    // Handle Line Creation/Editing
    if ($_POST['action'] === 'add_line' || $_POST['action'] === 'edit_line') {
        wcc_csrf_require();
        $l_id   = (int)($_POST['line_id'] ?? 0);
        $base_name = trim($_POST['line_name'] ?? '');
        $w_id   = (int)($_POST['workshop_id'] ?? 0);
        $l_prods= trim($_POST['products_built'] ?? '');
        
        $ws_code= substr(trim($_POST['ws_code'] ?? ''), 0, 1);
        $pu_c_id= substr(trim($_POST['pu_c_id'] ?? ''), 0, 1);
        $line_num= substr(trim($_POST['line_num'] ?? ''), 0, 2);

        /* the naming rule, shared with the batch move (inc/batch_rules.php wcc_line_compose, OP-60) */
        $c = wcc_line_compose($ws_code, $pu_c_id, $line_num, $base_name);

        if ($base_name && $w_id) {
            if ($_POST['action'] === 'add_line') {
                $pdo->prepare("INSERT INTO production_lines (workshop_id, name, products_built, pu_c_id, sub_segment_id, old_code) VALUES (?, ?, ?, ?, ?, ?)")->execute([$w_id, $c['name'], $l_prods, $c['pu_c_id'], $c['sub_segment_id'], $c['old_code']]);
                $newId = (int)$pdo->lastInsertId();
                wcc_audit_log('production_line.create', 'production_lines', (string)$newId, null,
                    ['workshop_id' => $w_id, 'name' => $c['name'], 'sub_segment_id' => $c['sub_segment_id'], 'products_built' => $l_prods], 'Line editor');
            } else if ($_POST['action'] === 'edit_line' && $l_id > 0) {
                /* the same writer as the batch move: the line, its machines' copies of its names, one audit row */
                $before = wcc_line_row($pdo, $l_id);
                if ($before !== null) {
                    wcc_line_write($pdo, $before, $w_id, $c, $l_prods, 'Line editor');
                }
            }
            header("Location: /_mgmt/setup_workshops_lines.php"); exit;
        }
    }
}

// Handle Deletions
/* OP-90: a line or workshop that machines, toolings or people still use is not deleted - the refusal is shown once */
if (isset($_GET['delete_workshop'])) {
    wcc_csrf_require();
    $delWs = wcc_batch_ids([$_GET['delete_workshop']]);
    $why = $delWs !== [] ? wcc_place_delete_refusal($pdo, 'workshop', $delWs[0]) : null;
    if ($why !== null) {
        $_SESSION['places_delete_refused'] = $why;
    } elseif ($delWs !== []) {
        $pdo->prepare("DELETE FROM workshops WHERE workshop_id = ?")->execute([$delWs[0]]);
    }
    header("Location: /_mgmt/setup_workshops_lines.php"); exit;
}

if (isset($_GET['delete_line'])) {
    wcc_csrf_require();
    $delLine = wcc_batch_ids([$_GET['delete_line']]);   /* a whole number or nothing - never (int) of an array */
    $why = $delLine !== [] ? wcc_place_delete_refusal($pdo, 'line', $delLine[0]) : null;
    if ($why !== null) {
        $_SESSION['places_delete_refused'] = $why;
    } elseif ($delLine !== []) {
        wcc_line_delete($pdo, $delLine[0]);   /* the delete and its audit row, as the batch delete */
    }
    header("Location: /_mgmt/setup_workshops_lines.php"); exit;
}
$deleteRefused = (string)($_SESSION['places_delete_refused'] ?? '');
unset($_SESSION['places_delete_refused']);

// Fetch Data
$workshops = $pdo->query("SELECT * FROM workshops ORDER BY display_order ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
$lines = $pdo->query("SELECT * FROM production_lines ORDER BY CAST(sub_segment_id AS UNSIGNED) ASC, line_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// Group lines by workshop for nested display
$linesByWorkshop = [];
foreach ($lines as $line) {
    $linesByWorkshop[$line['workshop_id']][] = $line;
}
$total_lines = count($lines);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
    <meta charset="UTF-8">
    <title><?= __e('admin.tile.workshops_lines') ?> — WCC</title>
    <link href="/fonts/inter/inter.css" rel="stylesheet">
    <style nonce="<?= WCC_CN ?>">
        .enterprise-page {
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
        }
        .header-area {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        .toolbar {
            display: flex;
            gap: 15px;
            margin-bottom: 20px;
            align-items: center;
        }
        .search-box {
            flex: 1;
            padding: 10px 15px;
            border-radius: 8px;
            border: 1px solid var(--panel-border);
            background: rgba(0,0,0,0.2);
            color: var(--text-primary);
            font-size: 1em;
        }
        .workshop-card {
            background: var(--bg-panel);
            border: 1px solid var(--panel-border);
            border-radius: 8px;
            margin-bottom: 20px;
            overflow: hidden;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }
        .workshop-header {
            background: rgba(255,255,255,0.03);
            padding: 15px 20px;
            border-bottom: 1px solid var(--panel-border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            cursor: pointer;
            transition: background 0.2s;
        }
        .workshop-header:hover {
            background: rgba(255,255,255,0.05);
        }
        .toggle-icon {
            display: inline-block;
            transition: transform 0.3s ease;
            font-size: 0.8em;
            color: var(--text-muted);
        }
        .workshop-card.collapsed .toggle-icon {
            transform: rotate(-90deg);
        }
        [dir="rtl"] .workshop-card.collapsed .toggle-icon {
            transform: rotate(90deg);
        }
        .workshop-title-text {   /* "0 - Hall A" keeps its order inside Arabic and Urdu */
            unicode-bidi: plaintext;
        }
        @media (max-width: 640px) {   /* a phone: every button stays on the page */
            .header-area, .toolbar, .workshop-header { flex-wrap: wrap; gap: 10px; }
            .search-box { flex-basis: 100%; }
        }
        .workshop-card.collapsed .workshop-body {
            display: none;
        }
        .workshop-title {
            font-size: 1.2em;
            font-weight: 600;
            color: var(--text-primary);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .workshop-location {
            font-size: 0.85em;
            color: var(--text-muted);
            font-weight: 400;
        }
        .line-count-badge {
            font-size: 0.68rem;
            font-weight: 500;
            line-height: 1.2;
            color: #94a3b8;
            background: rgba(148, 163, 184, 0.12);
            border: 1px solid rgba(148, 163, 184, 0.28);
            padding: 2px 8px;
            border-radius: 999px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .line-table td.line-name-cell {
            max-width: 280px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .workshop-body {
            padding: 15px 20px;
        }
        .line-table {
            width: 100%;
            border-collapse: collapse;
        }
        .line-table th, .line-table td {
            text-align: left;
            padding: 10px;
            border-bottom: 1px solid rgba(255,255,255,0.05);
        }
        .line-table th {
            color: var(--text-muted);
            font-size: 0.85em;
            text-transform: uppercase;
        }
        .line-table tr:last-child td {
            border-bottom: none;
        }
        .action-btns {
            display: flex;
            gap: 5px;
        }
        .form-group {
            margin-bottom: 15px;
        }
        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-size: 0.9em;
            color: var(--text-muted);
        }
        .form-group input, .form-group select {
            width: 100%;
            padding: 10px;
            border-radius: 6px;
            border: 1px solid var(--panel-border);
            background: rgba(0,0,0,0.2);
            color: var(--text-primary);
            box-sizing: border-box;
        }
        
        /* Batch Action Bar */
        .batch-action-bar {
            position: fixed;
            bottom: -100px;
            left: 50%;
            transform: translateX(-50%);
            background: var(--card-bg, #1e293b);
            border: 1px solid var(--panel-border);
            padding: 15px 25px;
            border-radius: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            display: flex;
            align-items: center;
            gap: 20px;
            z-index: 1000;
            transition: bottom 0.3s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }
        .batch-action-bar.show {
            bottom: 30px;
        }
        .batch-count {
            font-weight: 600;
            color: var(--text-accent);
        }
    </style>
</head>
<body>
<?php include __DIR__ . '/../nav.php'; ?>
<div class="dashboard-container enterprise-page">
    <div class="header-area">
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap:15px;">
            <a href="/_mgmt/admin_panel.php" class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-css="padding: 6px 12px; background: rgba(255,255,255,0.1); text-decoration: none; border-radius: 6px;">← <?= __e('common.back') ?></a>
            <h2 data-cn="<?= WCC_CN ?>" data-css="margin:0;">🏭 <?= __e('admin.tile.workshops_lines') ?></h2>
        </div>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <span class="line-count-badge"><?= (int)$total_lines === 1 ? __e('lines.count_one', ['n' => '1']) : __e('lines.count_many', ['n' => (string)(int)$total_lines]) ?></span>
            <button type="button" class="pill-btn" title="<?= __e('mgmt.setup_workshops_lines.label_printer_setup') ?>" aria-label="<?= __e('mgmt.setup_workshops_lines.label_and_printer_setup') ?>" data-cn="<?= WCC_CN ?>" data-on-click="openLabelSetup()">🖨️ <?= __e('mgmt.setup_workshops_lines.labels') ?></button>
            <a href="/_prod/setup_vault_line_matrix.php" class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="padding: 8px 16px;">📊 <?= __e('mgmt.setup_workshops_lines.matrix_configurator') ?></a>
        </div>
    </div>
    <?php if ($deleteRefused !== ''): ?>
    <div role="alert" class="places-delete-refused" data-cn="<?= WCC_CN ?>" data-css="background: var(--danger-bg); border: 1px solid var(--danger-border); color: var(--text-primary); padding: 10px 14px; border-radius: 8px; margin-bottom: 15px;"><?= htmlspecialchars($deleteRefused, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- Toolbar: Search & Add Buttons -->
    <div class="toolbar">
        <input type="text" id="searchBox" class="search-box" placeholder="<?= __e('mgmt.setup_workshops_lines.search_workshops_lines_or_codes') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterHierarchy()">
        <button class="btn btn-success" data-cn="<?= WCC_CN ?>" data-on-click="openWorkshopModal()">+ <?= __e('mgmt.setup_workshops_lines.add_workshop') ?></button>
        <button class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="openLineModal()">+ <?= __e('mgmt.setup_workshops_lines.add_line') ?></button>
    </div>

    <!-- Hierarchy View -->
    <div id="hierarchyContainer">
        <?php foreach ($workshops as $w): ?>
        <div class="workshop-card collapsed" data-name="<?= htmlspecialchars($w['name'] . ' ' . $w['location']) ?>" data-id="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>" draggable="true">
            <div class="workshop-header" data-cn="<?= WCC_CN ?>" data-on-click="toggleWorkshop(this.parentElement)">
                <h3 class="workshop-title">
                    <span data-cn="<?= WCC_CN ?>" data-css="cursor: grab; margin-inline-end: 10px; color: var(--text-muted);" class="drag-handle">☰</span>
                    <span class="toggle-icon">▼</span>
                    <span class="workshop-title-text"><?= htmlspecialchars($w['display_order'] . ' - ' . $w['name']) ?></span>
                    <?php if ($w['location']): ?>
                        <span class="workshop-location">(<?= htmlspecialchars((string)$w['location']) ?>)</span>
                    <?php endif; ?>
                </h3>
                <?php $ws_line_n = count($linesByWorkshop[$w['workshop_id']] ?? []); ?>
                <span class="line-count-badge" data-cn="<?= WCC_CN ?>" data-css="margin-inline-start:auto; margin-inline-end:10px;"><?= $ws_line_n === 1 ? __e('lines.count_one', ['n' => '1']) : __e('lines.count_many', ['n' => (string)$ws_line_n]) ?></span>
                <div class="action-btns" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation();">
                    <button class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWorkshopModal(<?= htmlspecialchars(json_encode([
                        'id' => $w['workshop_id'],
                        'name' => $w['name'],
                        'location' => $w['location']
                    ])) ?>)">✏️ <?= __e('common.edit') ?></button>
                    <button class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('mgmt.setup_workshops_lines.confirm_delete_workshop') ?>, '?delete_workshop=<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('mgmt.setup_workshops_lines.delete_workshop') ?>)">🗑</button>
                </div>
            </div>
            
            <div class="workshop-body">
                <?php if (!empty($linesByWorkshop[$w['workshop_id']])): ?>
                    <table class="line-table">
                        <thead>
                            <tr>
                                <th data-cn="<?= WCC_CN ?>" data-css="width: 40px; text-align: center;">
                                    <input type="checkbox" class="ws-select-all" data-ws="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-on-change="toggleWsSelection(this)">
                                </th>
                                <th><?= __e('mgmt.setup_workshops_lines.line_name') ?></th>
                                <th><?= __e('mgmt.setup_workshops_lines.ws_code') ?></th>
                                <th>PU-C-ID</th>
                                <th><?= __e('mgmt.setup_workshops_lines.line_num') ?></th>
                                <th><?= __e('mgmt.setup_workshops_lines.products_built') ?></th>
                                <th data-cn="<?= WCC_CN ?>" data-css="text-align:right;"><?= __e('th.actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($linesByWorkshop[$w['workshop_id']] as $l): ?>
                            <?php 
                                $sub = $l['sub_segment_id'];
                                $c_ws = strlen($sub) >= 1 ? $sub[0] : '-';
                                $c_pu = strlen($sub) >= 2 ? $sub[1] : '-';
                                $c_ln = strlen($sub) >= 4 ? substr($sub, 2, 2) : '-';
                            ?>
                            <tr class="line-row">
                                <td data-cn="<?= WCC_CN ?>" data-css="text-align: center;">
                                    <input type="checkbox" class="line-checkbox ws-cb-<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string)($l['line_id']), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateBatchBar()">
                                </td>
                                <td class="line-name-cell" title="<?= htmlspecialchars((string)$l['name']) ?>"><strong><?= htmlspecialchars((string)$l['name']) ?></strong></td>
                                <td><?= htmlspecialchars($c_ws) ?></td>
                                <td><?= htmlspecialchars($c_pu) ?></td>
                                <td><?= htmlspecialchars($c_ln) ?></td>
                                <td><span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-size:0.9em;"><?= htmlspecialchars($l['products_built'] ?: __('common.na')) ?></span></td>
                                <td data-cn="<?= WCC_CN ?>" data-css="text-align:right;">
                                    <div class="action-btns" data-cn="<?= WCC_CN ?>" data-css="justify-content:flex-end;">
                                        <button class="pill-btn pill-info pill-sm" title="<?= __e('mgmt.setup_workshops_lines.print_this_line_label') ?>" data-cn="<?= WCC_CN ?>" data-on-click="printLineLabels([<?= (int)$l['line_id'] ?>])">🏷️</button>
                                        <button class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openConfigModal(<?= (int)$l['line_id'] ?>, <?= wcc_jsa($l['name']) ?>)">🔧 <?= __e('mgmt.setup_workshops_lines.config') ?></button>
                                        <button class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openLineModal(<?= htmlspecialchars(json_encode([
                                            'id' => $l['line_id'],
                                            'workshop_id' => $l['workshop_id'],
                                            'name' => $l['old_code'] ?: $l['name'], // Pass old_code (base name) to the editor
                                            'pu_c_id' => $c_pu,
                                            'ws_code' => $c_ws,
                                            'line_num' => $c_ln,
                                            'products_built' => $l['products_built']
                                        ])) ?>)">✏️ <?= __e('common.edit') ?></button>
                                        <button class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('mgmt.setup_workshops_lines.confirm_delete_line') ?>, '?delete_line=<?= htmlspecialchars((string)($l['line_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('mgmt.setup_workshops_lines.delete_line') ?>)">🗑</button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted); font-style:italic; padding: 10px;"><?= __e('mgmt.setup_workshops_lines.no_lines_in_workshop') ?></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        
        <?php if (empty($workshops)): ?>
            <div data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding: 40px; color: var(--text-muted);">
                <span data-cn="<?= WCC_CN ?>" data-css="font-size:2em;">🏢</span><br><br>
                <?= __e('mgmt.setup_workshops_lines.no_workshops_yet') ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Floating Batch Action Bar -->
<div class="batch-action-bar" id="batchActionBar">
    <div class="batch-count"><span id="batchCountNum">0</span> <?= __e('mgmt.setup_workshops_lines.lines_selected') ?></div>
    <select id="batchTargetWorkshop" aria-label="<?= __e('mgmt.setup_workshops_lines.move_to_workshop') ?>" data-cn="<?= WCC_CN ?>" data-css="padding: 8px 12px; border-radius: 6px; background: var(--bg-main, #0f172a); border: 1px solid var(--panel-border); color: var(--text-primary);">
        <option value=""><?= __e('mgmt.setup_workshops_lines.move_to_workshop') ?></option>
        <?php foreach ($workshops as $w): ?>
            <option value="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($w['display_order'] . ' - ' . $w['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="executeBatchMove()"><?= __e('mgmt.setup_workshops_lines.move_selected') ?></button>
    <button class="pill-btn pill-info" data-cn="<?= WCC_CN ?>" data-on-click="printSelectedLineLabels()">🏷️ <?= __e('mgmt.setup_workshops_lines.print_labels') ?></button>
    <button class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="executeBatchDelete()">🗑 <?= __e('mgmt.setup_workshops_lines.delete_selected') ?></button>
    <button class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="clearBatchSelection()"><?= __e('btn.cancel') ?></button>
</div>

<!-- Line Label & Printer Setup -->
<div id="labelSetupModal" class="modal">
    <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="max-width: 760px; padding: 30px;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('labelSetupModal')">&times;</span>
        <h2 data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">🖨️ <?= __e('mgmt.setup_workshops_lines.line_label_printer_setup') ?></h2>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom:18px;"><?= __e('mgmt.setup_workshops_lines.label_setup_intro') ?></p>

        <div class="form-group">
            <label><?= __e('mgmt.setup_workshops_lines.print_method_device') ?></label>
            <select id="ls_method" data-cn="<?= WCC_CN ?>" data-on-change="labelSetupSections()">
                <option value="browser_sheet"><?= __e('mgmt.setup_workshops_lines.any_printer_sheet_of_labels') ?></option>
                <option value="browser_single"><?= __e('mgmt.setup_workshops_lines.any_printer_one_label_per') ?></option>
                <option value="network_zpl"><?= __e('mgmt.setup_workshops_lines.zebra_network_printer_direct_zpl') ?></option>
            </select>
        </div>

        <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:15px;">
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.label_width_mm') ?></label>
                <input type="number" id="ls_label_w" step="0.1" min="10" max="300" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
            </div>
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.label_height_mm') ?></label>
                <input type="number" id="ls_label_h" step="0.1" min="10" max="300" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
            </div>
        </div>

        <div class="form-group">
            <label><?= __e('mgmt.setup_workshops_lines.code_type') ?></label>
            <select id="ls_symbology">
                <option value="qrcode"><?= __e('mgmt.setup_workshops_lines.qr_code') ?></option>
                <option value="datamatrix"><?= __e('mgmt.setup_workshops_lines.datamatrix') ?></option>
            </select>
        </div>

        <div id="ls_sheet_section" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px;">
            <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('mgmt.setup_workshops_lines.page_setup_sheet_mode') ?></h4>
            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(3, 1fr); gap:15px;">
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.page_size') ?></label>
                    <select id="ls_preset" data-cn="<?= WCC_CN ?>" data-on-change="labelPresetChanged()">
                        <option value="a4">A4 (210 × 297)</option>
                        <option value="letter"><?= __e('mgmt.setup_workshops_lines.letter_215_9_279_4') ?></option>
                        <option value="custom"><?= __e('mgmt.setup_workshops_lines.custom') ?></option>
                    </select>
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.page_width_mm') ?></label>
                    <input type="number" id="ls_page_w" step="0.1" min="50" max="500" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.page_height_mm') ?></label>
                    <input type="number" id="ls_page_h" step="0.1" min="50" max="500" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.page_margin_mm') ?></label>
                    <input type="number" id="ls_margin" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.column_gap_mm') ?></label>
                    <input type="number" id="ls_gap_x" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.row_gap_mm') ?></label>
                    <input type="number" id="ls_gap_y" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-on-input="labelSetupReadout()">
                </div>
            </div>
            <div id="ls_readout" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; padding:8px 12px; background:rgba(13,148,136,0.12); border:1px solid #0d9488; border-radius:8px; color:var(--text-primary); font-size:0.9em;"></div>
        </div>

        <div id="ls_zebra_section" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px; display:none;">
            <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('mgmt.setup_workshops_lines.zebra_device') ?></h4>
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; margin:0 0 10px;"><?= __('mgmt.setup_workshops_lines.zebra_device_hint') ?></p>
            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(3, 1fr); gap:15px;">
                <div class="form-group" data-cn="<?= WCC_CN ?>" data-css="grid-column: span 2;">
                    <label><?= __e('mgmt.setup_workshops_lines.printer_ip_hostname') ?></label>
                    <input type="text" id="ls_ip" placeholder="<?= __e('mgmt.setup_workshops_lines.127_0_0_1_for') ?>">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.port') ?></label>
                    <input type="number" id="ls_port" min="1" max="65535">
                </div>
                <div class="form-group">
                    <label>DPI</label>
                    <select id="ls_dpi">
                        <option value="203"><?= __e('mgmt.setup_workshops_lines.203_dpi') ?></option>
                        <option value="300"><?= __e('mgmt.setup_workshops_lines.300_dpi') ?></option>
                    </select>
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.darkness_0_30') ?></label>
                    <input type="number" id="ls_darkness" min="0" max="30">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.speed_ips') ?></label>
                    <input type="number" id="ls_speed" min="1" max="14">
                </div>
            </div>
        </div>

        <div id="ls_legacy_fields" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px;">
            <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('mgmt.setup_workshops_lines.fields_printed_on_label') ?> <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-weight:normal; font-size:0.85em;"><?= __e('mgmt.setup_workshops_lines.line_name_always_shown') ?></span></h4>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:18px; flex-wrap:wrap;">
                <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_old_code" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('mgmt.setup_workshops_lines.old_code') ?></label>
                <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_sub_segment" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('mgmt.setup_workshops_lines.sub_segment') ?></label>
                <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_codes" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('mgmt.setup_workshops_lines.ws_pu_c_line_num') ?></label>
                <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_workshop" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('mgmt.setup_workshops_lines.workshop_location') ?></label>
                <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_products" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('mgmt.setup_workshops_lines.products_built') ?></label>
            </div>
        </div>

        <script nonce="<?= WCC_CN ?>">
/* escapeHtml is defined by js/wcc-ui.js, which this page does not load (2026-09-16) */
window.escapeHtml = window.escapeHtml || function (v) {
    return v == null ? '' : String(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
};
</script>
<script nonce="<?= WCC_CN ?>">
            window.WCC_ZPL_DEFAULT_FIELDS = [];
            window.WCC_ZPL_SOURCES = [
                {val: 'name', label: <?= __js('mgmt.setup_workshops_lines.line_name') ?>},
                {val: 'old_code', label: <?= __js('mgmt.setup_workshops_lines.old_code') ?>},
                {val: 'sub_segment_id', label: <?= __js('mgmt.setup_workshops_lines.sub_segment') ?>},
                {val: 'ws_code', label: <?= __js('mgmt.setup_workshops_lines.src_workshop_code') ?>},
                {val: 'pu_c', label: 'PU-C-ID'},
                {val: 'line_num', label: <?= __js('mgmt.setup_workshops_lines.src_line_number') ?>},
                {val: 'workshop_name', label: <?= __js('mgmt.setup_workshops_lines.src_workshop_name') ?>},
                {val: 'location', label: <?= __js('mgmt.setup_workshops_lines.workshop_location') ?>},
                {val: 'products_built', label: <?= __js('mgmt.setup_workshops_lines.products_built') ?>}
            ];
        </script>
        <?php
        $zpl_sample_code = '';
        foreach ($pdo->query('SELECT line_id, name, sub_segment_id, old_code FROM production_lines') as $zpl_line) {
            $zpl_payload = wcc_line_label_payload($zpl_line);
            if (strlen($zpl_payload) > strlen($zpl_sample_code)) { $zpl_sample_code = $zpl_payload; }
        }
        include __DIR__ . '/../_eam/inc_zpl_designer.php'; ?>

        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; margin-top:20px; justify-content:flex-end;">
            <button type="button" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-on-click="labelTestPrint()">🧪 <?= __e('mgmt.setup_workshops_lines.test_print') ?></button>
            <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-on-click="saveLabelSettings()">💾 <?= __e('mgmt.setup_workshops_lines.save_settings') ?></button>
        </div>
    </div>
</div>

<!-- Add/Edit Workshop Modal -->
<div id="workshopModal" class="modal">
    <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width: 450px; max-width: 90%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('workshopModal')">&times;</span>
        <h3 id="workshopModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;"><?= __e('mgmt.setup_workshops_lines.add_workshop') ?></h3>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
            <input type="hidden" name="action" id="workshopAction" value="add_workshop">
            <input type="hidden" name="workshop_id" id="modalWorkshopId" value="">
            
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.workshop_name') ?></label>
                <input type="text" name="workshop_name" id="modalWorkshopName" placeholder="<?= __e('mgmt.setup_workshops_lines.e_g_assembly_plant_alpha') ?>" required>
            </div>
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.location_details') ?></label>
                <input type="text" name="workshop_location" id="modalWorkshopLocation" placeholder="<?= __e('mgmt.setup_workshops_lines.e_g_building_2_floor') ?>">
            </div>
            
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('workshopModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn btn-success"><?= __e('mgmt.setup_workshops_lines.save_workshop') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Add/Edit Line Modal -->
<div id="lineModal" class="modal">
    <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width: 450px; max-width: 90%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('lineModal')">&times;</span>
        <h3 id="lineModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin-top:0;"><?= __e('mgmt.setup_workshops_lines.add_production_line') ?></h3>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
            <input type="hidden" name="action" id="lineAction" value="add_line">
            <input type="hidden" name="line_id" id="modalLineId" value="">
            
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.parent_workshop') ?></label>
                <select name="workshop_id" id="modalLineWorkshopId" required>
                    <option value=""><?= __e('mgmt.setup_workshops_lines.choose_workshop') ?></option>
                    <?php foreach($workshops as $w): ?>
                        <option value="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($w['display_order'] . ' - ' . $w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.line_name_2') ?></label>
                <input type="text" name="line_name" id="modalLineName" placeholder="<?= __e('mgmt.setup_workshops_lines.e_g_line_alpha_1') ?>" required>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px;">
                <div class="form-group" data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                    <label><?= __e('mgmt.setup_workshops_lines.ws_code_1') ?></label>
                    <input type="text" name="ws_code" id="modalLineWSCode" placeholder="<?= __e('common.example', ['value' => '2']) ?>" maxlength="1">
                </div>
                <div class="form-group" data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                    <label><?= __e('mgmt.setup_workshops_lines.pu_c_id_1') ?></label>
                    <input type="text" name="pu_c_id" id="modalLinePUCID" placeholder="<?= __e('common.example', ['value' => '1']) ?>" maxlength="1">
                </div>
                <div class="form-group" data-cn="<?= WCC_CN ?>" data-css="flex:1;">
                    <label><?= __e('mgmt.setup_workshops_lines.line_num_2') ?></label>
                    <input type="text" name="line_num" id="modalLineNum" placeholder="<?= __e('common.example', ['value' => '01']) ?>" maxlength="2">
                </div>
            </div>
            <div class="form-group">
                <label><?= __e('mgmt.setup_workshops_lines.products_built_optional') ?></label>
                <input type="text" name="products_built" id="modalLineProducts" placeholder="<?= __e('mgmt.setup_workshops_lines.e_g_control_arms_brackets') ?>">
            </div>
            
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap:10px; margin-top:20px;">
                <button type="button" class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('lineModal')"><?= __e('btn.cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= __e('mgmt.setup_workshops_lines.save_line') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Configurator Modal -->
<div id="configModal" class="modal">
    <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width: 800px; max-width: 95%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('configModal')">&times;</span>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap: 10px; margin-bottom: 20px;">
            <h3 data-cn="<?= WCC_CN ?>" data-css="margin:0;">🔧 <?= __e('mgmt.setup_workshops_lines.line_configuration') ?> <span id="configLineTitle"></span></h3>
            <button class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-css="padding: 0; width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center; font-weight: bold; border-radius: 50%; flex-shrink: 0;" data-on-click="document.getElementById('configHelpModal').style.display='block'" title="<?= __e('mgmt.setup_workshops_lines.how_this_works') ?>">?</button>
        </div>
        <input type="hidden" id="configLineId" value="">
        
        <!-- Clone Toolbar -->
        <div data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.1); padding: 15px; border-radius: 8px; margin-bottom: 20px; display:flex; gap:10px; align-items:center;">
            <strong><?= __e('mgmt.setup_workshops_lines.clone_layout_from') ?></strong>
            <select id="cloneSourceLine" data-cn="<?= WCC_CN ?>" data-css="padding:8px; border-radius:6px; flex:1; background:var(--bg-main, #0f172a); border:1px solid var(--panel-border); color:var(--text-primary);">
                <option value=""><?= __e('mgmt.setup_workshops_lines.select_source_line') ?></option>
                <?php foreach ($lines as $ln): ?>
                    <option value="<?= htmlspecialchars((string)($ln['line_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$ln['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-on-click="cloneConfig()"><?= __e('mgmt.setup_workshops_lines.clone_config') ?></button>
        </div>

        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap: 20px;">
            <!-- Slots List -->
            <div data-cn="<?= WCC_CN ?>" data-css="flex:2;">
                <h4><?= __e('mgmt.setup_workshops_lines.required_equipment_slots') ?></h4>
                <div id="slotsContainer">
                    <!-- Loaded via AJAX -->
                </div>
            </div>
            
            <!-- Add Slot Form -->
            <div data-cn="<?= WCC_CN ?>" data-css="flex:1; background: var(--bg-panel); padding: 15px; border-radius: 8px; border: 1px solid var(--panel-border); height: fit-content;">
                <h4><?= __e('mgmt.setup_workshops_lines.add_slot') ?></h4>
                <input type="hidden" id="editSlotId" value="">
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.slot_name_e_g_main') ?></label>
                    <input type="text" id="slotNameInput">
                </div>
                <div class="form-group">
                    <label><?= __e('mgmt.setup_workshops_lines.expected_type_optional') ?></label>
                    <input type="text" id="slotTypeInput">
                </div>
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px;">
                    <button class="btn btn-secondary" data-cn="<?= WCC_CN ?>" data-css="flex:1;" data-on-click="clearSlotForm()"><?= __e('common.clear') ?></button>
                    <button class="btn btn-primary" data-cn="<?= WCC_CN ?>" data-css="flex:1;" data-on-click="saveSlot()"><?= __e('mgmt.setup_workshops_lines.save_slot') ?></button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Map Equipment Modal (Search DB) -->
<div id="mapEquipModal" class="modal">
    <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width: 500px; max-width: 90%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('mapEquipModal')">&times;</span>
        <h3 data-cn="<?= WCC_CN ?>" data-css="margin-top:0;"><?= __e('mgmt.setup_workshops_lines.map_physical_equipment') ?></h3>
        <input type="hidden" id="mappingSlotId" value="">
        <div class="form-group">
            <label><?= __e('mgmt.setup_workshops_lines.search_db_name_brand_uuid') ?></label>
            <input type="text" id="equipSearchInput" data-cn="<?= WCC_CN ?>" data-on-keyup="searchEquipment()" placeholder="<?= __e('mgmt.setup_workshops_lines.type_to_search') ?>">
        </div>
        <div id="equipSearchResults" data-cn="<?= WCC_CN ?>" data-css="max-height:300px; overflow-y:auto; margin-top:15px;">
            <!-- AJAX Results -->
        </div>
    </div>
</div>

<!-- Configurator Help Legend Modal -->
<div id="configHelpModal" class="modal" data-cn="<?= WCC_CN ?>" data-css="z-index: 10001;">
    <div class="modal-content" data-cn="<?= WCC_CN ?>" data-css="width: 550px; max-width: 90%;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="closeModal('configHelpModal')">&times;</span>
        <h3 data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">ℹ️ <?= __e('mgmt.setup_workshops_lines.line_configuration_guide') ?></h3>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-primary);"><?= __e('mgmt.setup_workshops_lines.guide_intro') ?></p>
        <ul data-cn="<?= WCC_CN ?>" data-css="line-height: 1.6; color: var(--text-secondary); margin-top:15px; padding-left: 20px;">
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong><?= __e('mgmt.setup_workshops_lines.guide_where_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_where') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong><?= __e('mgmt.setup_workshops_lines.guide_add_slot_term') ?></strong> <?= __('mgmt.setup_workshops_lines.guide_add_slot') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong><?= __e('mgmt.setup_workshops_lines.guide_clone_config_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_clone_config') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong>✏️ <?= __e('mgmt.setup_workshops_lines.guide_edit_slot_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_edit_slot') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong>🔗 <?= __e('mgmt.setup_workshops_lines.guide_map_equip_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_map_equip') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong>❌ <?= __e('mgmt.setup_workshops_lines.guide_unmap_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_unmap') ?></li>
            <li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;"><strong>🗑 <?= __e('mgmt.setup_workshops_lines.guide_delete_slot_term') ?></strong> <?= __e('mgmt.setup_workshops_lines.guide_delete_slot') ?></li>
        </ul>
    </div>
</div>

<script nonce="<?= WCC_CN ?>">
// Drag and Drop Logic
let draggedItem = null;

document.querySelectorAll('.workshop-card').forEach(card => {
    card.addEventListener('dragstart', function(e) {
        draggedItem = this;
        setTimeout(() => this.style.opacity = '0.5', 0);
    });

    card.addEventListener('dragend', function() {
        setTimeout(() => {
            this.style.opacity = '1';
            draggedItem = null;
            saveNewOrder();
        }, 0);
    });
});

const container = document.getElementById('hierarchyContainer');
container.addEventListener('dragover', function(e) {
    e.preventDefault();
    const afterElement = getDragAfterElement(container, e.clientY);
    if (draggedItem) {
        if (afterElement == null) {
            container.appendChild(draggedItem);
        } else {
            container.insertBefore(draggedItem, afterElement);
        }
    }
});

function getDragAfterElement(container, y) {
    const draggableElements = [...container.querySelectorAll('.workshop-card:not([style*="opacity: 0.5"])')];
    return draggableElements.reduce((closest, child) => {
        const box = child.getBoundingClientRect();
        const offset = y - box.top - box.height / 2;
        if (offset < 0 && offset > closest.offset) {
            return { offset: offset, element: child };
        } else {
            return closest;
        }
    }, { offset: Number.NEGATIVE_INFINITY }).element;
}

async function saveNewOrder() {
    const cards = document.querySelectorAll('.workshop-card');
    let order = [];
    cards.forEach(card => {
        if (card.dataset.id) order.push(card.dataset.id);
    });
    
    // update UI text immediately
    cards.forEach((card, index) => {
        const titleSpan = card.querySelector('.workshop-title-text');
        if (titleSpan) {
            const currentText = titleSpan.innerText;
            const parts = currentText.split(' - ');
            if (parts.length > 1) {
                titleSpan.innerText = (index + 1) + " - " + parts[1];
            }
        }
    });

    try {
        await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'batch_reorder_workshops',
                orders: order,
                csrf: '<?= wcc_csrf_token() ?>'
            })
        });
    } catch(err) {
        console.error(err);
    }
}

// Filter Functionality
function filterHierarchy() {
    let q = document.getElementById('searchBox').value.toLowerCase();
    document.querySelectorAll('.workshop-card').forEach(card => {
        let wName = card.dataset.name.toLowerCase();
        let matchWorkshop = wName.includes(q);
        
        let hasVisibleLine = false;
        card.querySelectorAll('.line-row').forEach(row => {
            let text = row.innerText.toLowerCase();
            if (text.includes(q) || matchWorkshop) {
                row.style.display = '';
                hasVisibleLine = true;
            } else {
                row.style.display = 'none';
            }
        });
        
        if (matchWorkshop || hasVisibleLine) {
            card.style.display = '';
            // If searching and there's a match, auto-expand the card so lines are visible
            if (q.length > 0) {
                card.classList.remove('collapsed');
            }
        } else {
            card.style.display = 'none';
        }
    });
}

function toggleWorkshop(cardElement) {
    cardElement.classList.toggle('collapsed');
    
    // Save state to localStorage
    const expanded = [];
    document.querySelectorAll('.workshop-card:not(.collapsed)').forEach(c => {
        if (c.dataset.id) expanded.push(c.dataset.id);
    });
    localStorage.setItem('wcc_expanded_workshops', JSON.stringify(expanded));
}

// Restore expanded state on load
document.addEventListener('DOMContentLoaded', () => {
    try {
        const expanded = JSON.parse(localStorage.getItem('wcc_expanded_workshops')) || [];
        if (expanded.length > 0) {
            document.querySelectorAll('.workshop-card').forEach(c => {
                if (c.dataset.id && expanded.includes(c.dataset.id)) {
                    c.classList.remove('collapsed');
                }
            });
        }
    } catch (e) {}
});

// Batch Selection Logic
function toggleWsSelection(cb) {
    const wsId = cb.dataset.ws;
    const checkboxes = document.querySelectorAll('.ws-cb-' + wsId);
    checkboxes.forEach(c => c.checked = cb.checked);
    updateBatchBar();
}

function updateBatchBar() {
    const selected = document.querySelectorAll('.line-checkbox:checked');
    const bar = document.getElementById('batchActionBar');
    const countSpan = document.getElementById('batchCountNum');
    
    if (selected.length > 0) {
        countSpan.innerText = selected.length;
        bar.classList.add('show');
    } else {
        bar.classList.remove('show');
    }
}

function clearBatchSelection() {
    document.querySelectorAll('.line-checkbox, .ws-select-all').forEach(c => c.checked = false);
    updateBatchBar();
}

async function executeBatchMove() {
    const selected = document.querySelectorAll('.line-checkbox:checked');
    const targetWs = document.getElementById('batchTargetWorkshop').value;
    
    if (selected.length === 0) return;
    if (!targetWs) {
        alert(<?= __js('mgmt.setup_workshops_lines.select_destination_workshop') ?>);
        return;
    }
    
    const lineIds = Array.from(selected).map(c => c.value);
    
    const btn = document.querySelector('#batchActionBar .btn-primary');
    btn.innerText = <?= __js('mgmt.setup_workshops_lines.moving') ?>;
    btn.disabled = true;
    
    try {
        const resp = await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'batch_move_lines',
                line_ids: lineIds,
                workshop_id: targetWs,
                csrf: '<?= wcc_csrf_token() ?>'
            })
        });
        const res = await resp.json();
        if (res.status === 'success') {
            linesFlash(res.notice);
            window.location.reload();
            return;
        } else {
            alert(res.message || <?= __js('mgmt.setup_workshops_lines.error_moving_lines') ?>);
        }
    } catch (e) {
        console.error(e);
        alert(<?= __js('mgmt.setup_workshops_lines.connection_error') ?>);
    }

    btn.innerText = <?= __js('mgmt.setup_workshops_lines.move_selected') ?>;
    btn.disabled = false;
}

/* A batch names the lines it left alone and why (OP-60); the page reloads, so the note rides in sessionStorage. */
function linesFlash(notice) {
    if (typeof notice !== 'string' || notice === '') return;
    try { sessionStorage.setItem('wcc_lines_flash', notice); } catch (e) {}
}
document.addEventListener('DOMContentLoaded', () => {
    let m = null;
    try { m = sessionStorage.getItem('wcc_lines_flash'); sessionStorage.removeItem('wcc_lines_flash'); } catch (e) {}
    if (m) labelToast(m, 'warning');
});

function executeBatchDelete() {
    const selected = document.querySelectorAll('.line-checkbox:checked');
    if (selected.length === 0) return;
    const n = selected.length;
    const msg = tn('mgmt.setup_workshops_lines.confirm_batch_delete', n);
    openWccConfirm(msg, function() { performBatchDelete(); }, n === 1 ? <?= __js('mgmt.setup_workshops_lines.delete_line') ?> : <?= __js('mgmt.setup_workshops_lines.delete_lines') ?>);
}

async function performBatchDelete() {
    const selected = document.querySelectorAll('.line-checkbox:checked');
    if (selected.length === 0) return;
    const lineIds = Array.from(selected).map(c => c.value);
    const btn = document.querySelector('#batchActionBar .pill-danger');
    if (btn) { btn.innerText = <?= __js('mgmt.setup_workshops_lines.deleting') ?>; btn.disabled = true; }
    try {
        const resp = await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'batch_delete_lines',
                line_ids: lineIds,
                csrf: '<?= wcc_csrf_token() ?>'
            })
        });
        const res = await resp.json();
        if (res.status === 'success') {
            linesFlash(res.notice);
            window.location.reload();
            return;
        }
        alert(res.message || <?= __js('mgmt.setup_workshops_lines.error_deleting_lines') ?>);
    } catch (e) {
        console.error(e);
        alert(<?= __js('mgmt.setup_workshops_lines.connection_error') ?>);
    }
    if (btn) { btn.innerText = '🗑 ' + <?= __js('mgmt.setup_workshops_lines.delete_selected') ?>; btn.disabled = false; }
}

// Modal Handlers
function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}

function openWorkshopModal(data = null) {
    document.getElementById('workshopModal').style.display = 'block';
    if (data) {
        document.getElementById('workshopModalTitle').innerText = <?= __js('mgmt.setup_workshops_lines.edit_workshop') ?>;
        document.getElementById('workshopAction').value = 'edit_workshop';
        document.getElementById('modalWorkshopId').value = data.id;
        document.getElementById('modalWorkshopName').value = data.name;
        document.getElementById('modalWorkshopLocation').value = data.location;
    } else {
        document.getElementById('workshopModalTitle').innerText = <?= __js('mgmt.setup_workshops_lines.add_workshop') ?>;
        document.getElementById('workshopAction').value = 'add_workshop';
        document.getElementById('modalWorkshopId').value = '';
        document.getElementById('modalWorkshopName').value = '';
        document.getElementById('modalWorkshopLocation').value = '';
    }
}

function openLineModal(data = null) {
    document.getElementById('lineModal').style.display = 'block';
    if (data) {
        document.getElementById('lineModalTitle').innerText = <?= __js('mgmt.setup_workshops_lines.edit_production_line') ?>;
        document.getElementById('lineAction').value = 'edit_line';
        document.getElementById('modalLineId').value = data.id;
        document.getElementById('modalLineWorkshopId').value = data.workshop_id;
        document.getElementById('modalLineName').value = data.name;
        document.getElementById('modalLineWSCode').value = data.ws_code !== '-' ? data.ws_code : '';
        document.getElementById('modalLinePUCID').value = data.pu_c_id !== '-' ? data.pu_c_id : '';
        document.getElementById('modalLineNum').value = data.line_num !== '-' ? data.line_num : '';
        document.getElementById('modalLineProducts').value = data.products_built;
    } else {
        document.getElementById('lineModalTitle').innerText = <?= __js('mgmt.setup_workshops_lines.add_production_line') ?>;
        document.getElementById('lineAction').value = 'add_line';
        document.getElementById('modalLineId').value = '';
        document.getElementById('modalLineWorkshopId').value = '';
        document.getElementById('modalLineName').value = '';
        document.getElementById('modalLineWSCode').value = '';
        document.getElementById('modalLinePUCID').value = '';
        document.getElementById('modalLineNum').value = '';
        document.getElementById('modalLineProducts').value = '';
    }
}
// ---- LINE CONFIGURATOR JS ----
let currentConfigLineId = null;

function openConfigModal(lineId, lineName) {
    currentConfigLineId = lineId;
    document.getElementById('configLineId').value = lineId;
    document.getElementById('configLineTitle').innerText = lineName;
    document.getElementById('configModal').style.display = 'block';
    clearSlotForm();
    loadSlots();
}

async function loadSlots() {
    const container = document.getElementById('slotsContainer');
    container.innerHTML = escapeHtml(<?= __js('mgmt.setup_workshops_lines.loading') ?>);
    try {
        const resp = await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'get_slots', line_id: currentConfigLineId, csrf: '<?= wcc_csrf_token() ?>' })
        });
        const res = await resp.json();
        if (res.status === 'success') {
            if (res.data.length === 0) {
                container.innerHTML = '<p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted);">' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.no_slots_defined') ?>) + '</p>';
            } else {
                let html = '<table class="line-table" data-cn="<?= WCC_CN ?>" data-css="width:100%;">';
                html += '<thead><tr><th>' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.slot_name') ?>) + '</th><th>' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.expected_type') ?>) + '</th><th>' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.allocated_equip') ?>) + '</th><th>' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.action') ?>) + '</th></tr></thead><tbody>';
                res.data.forEach(s => {
                    html += `<tr>`;
                    html += `<td><strong>${escapeHtml(s.slot_name)}</strong></td>`;
                    html += `<td>${escapeHtml(s.equipment_type || '-')}</td>`;
                    
                    if (s.allocated_equip_id && Number(s.is_placeholder) === 1) {
                        /* DR-06 / A18: a placeholder holds the slot until a real machine is mapped into it */
                        html += `<td><span data-cn="<?= WCC_CN ?>" data-css="color:var(--warning);">${escapeHtml(s.equip_name)}</span> <br><small data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted);">${escapeHtml(t('mgmt.setup_workshops_lines.placeholder_badge'))}</small></td>`;
                    } else if (s.allocated_equip_id) {
                        html += `<td><span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);">${escapeHtml(s.equip_name)}</span> <br><small data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted);">${escapeHtml(s.oem_brand || '')} ${escapeHtml(s.oem_model || '')}</small></td>`;
                    } else {
                        html += `<td><span data-cn="<?= WCC_CN ?>" data-css="color:#ef4444;">${escapeHtml(<?= __js('mgmt.setup_workshops_lines.unmapped') ?>)}</span></td>`;
                    }
                    
                    html += `<td>
                        <button class="pill-btn pill-sm" data-slot-id="${Number(s.slot_id)}" data-slot-name="${escapeHtml(s.slot_name)}" data-slot-type="${escapeHtml(s.equipment_type || '')}" data-cn="<?= WCC_CN ?>" data-on-click="editSlotFrom(this)">✏️ ${escapeHtml(<?= __js('mgmt.setup_workshops_lines.edit_slot') ?>)}</button>
                        <button class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openMapModal(${s.slot_id})">🔗 ${escapeHtml(<?= __js('mgmt.setup_workshops_lines.map_equip') ?>)}</button>
                        ${s.allocated_equip_id && Number(s.is_placeholder) !== 1 ? `<button class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="unmapSlot(${s.slot_id})">❌ ${escapeHtml(<?= __js('mgmt.setup_workshops_lines.unmap') ?>)}</button>` : ''}
                        <button class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="deleteSlot(${s.slot_id})">🗑 ${escapeHtml(<?= __js('mgmt.setup_workshops_lines.delete_slot') ?>)}</button>
                    </td>`;
                    html += `</tr>`;
                });
                html += '</tbody></table>';
                container.innerHTML = html;
            }
        }
    } catch (e) {
        container.innerHTML = escapeHtml(<?= __js('mgmt.setup_workshops_lines.error_loading_slots') ?>);
    }
}

function clearSlotForm() {
    document.getElementById('editSlotId').value = '';
    document.getElementById('slotNameInput').value = '';
    document.getElementById('slotTypeInput').value = '';
}

/* R22: the Edit button used to carry the slot's name and type INSIDE its handler code, escaping quotes
   but not the backslash - a name ending in \ swallowed the closing quote and the type ran as code.
   The values now travel as escaped data attributes and never become code. */
function editSlotFrom(btn) {
    editSlot(Number(btn.dataset.slotId), btn.dataset.slotName || '', btn.dataset.slotType || '');
}
function editSlot(id, name, type) {
    document.getElementById('editSlotId').value = id;
    document.getElementById('slotNameInput').value = name;
    document.getElementById('slotTypeInput').value = type;
}

/* Every slot write goes through here and succeeds only when the server says so (2026-10-21). The five writes used to
   fire the request, ignore the answer and carry on as if it had worked: a refused or failed write reloaded the old list
   with no word, and a refused rename dropped the slot being edited. */
async function slotPost(body) {
    let ok = false;
    let res = null;
    try {
        const resp = await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(body)
        });
        res = await resp.json().catch(() => null);
        /* DR-06: the machine sits in a slot on another line - the warning is confirmed (and logged) before it moves */
        if (resp.status === 409 && res && res.status === 'need_ack' && !body.ack) {
            return confirm(String(res.warning || '')) ? slotPost(Object.assign({}, body, { ack: true })) : false;
        }
        ok = resp.ok && !!res && res.status === 'success';
    } catch (e) {
        ok = false;
    }
    if (!ok && typeof showToast === 'function') {
        /* the server's reason when it gave one (a slot holding a machine, a placeholder), else the general one */
        showToast(res && typeof res.message === 'string' && res.message !== '' ? res.message : t('mgmt.setup_workshops_lines.slot_failed'), 'error');
    }
    return ok;
}
async function saveSlot() {
    const id = document.getElementById('editSlotId').value;
    const name = document.getElementById('slotNameInput').value;
    const type = document.getElementById('slotTypeInput').value;
    if (!name.trim()) return alert(<?= __js('mgmt.setup_workshops_lines.slot_name_required') ?>);
    
    /* a refused save keeps the slot being edited (it used to drop its id, so a retry inserted a duplicate) */
    if (await slotPost({ action: 'save_slot', line_id: currentConfigLineId, slot_id: id, slot_name: name, equipment_type: type, csrf: '<?= wcc_csrf_token() ?>' })) {
        clearSlotForm();
    }
    loadSlots();
}

async function deleteSlot(id) {
    if(!confirm(<?= __js('mgmt.setup_workshops_lines.confirm_delete_slot') ?>)) return;
    await slotPost({ action: 'delete_slot', slot_id: id, csrf: '<?= wcc_csrf_token() ?>' });
    loadSlots();
}

async function cloneConfig() {
    const source = document.getElementById('cloneSourceLine').value;
    if (!source) return alert(<?= __js('mgmt.setup_workshops_lines.select_a_source_line') ?>);
    if (!confirm(<?= __js('mgmt.setup_workshops_lines.confirm_clone') ?>)) return;
    
    await slotPost({ action: 'clone_config', source_line_id: source, target_line_id: currentConfigLineId, csrf: '<?= wcc_csrf_token() ?>' });
    loadSlots();
}

function openMapModal(slotId) {
    document.getElementById('mappingSlotId').value = slotId;
    document.getElementById('equipSearchInput').value = '';
    document.getElementById('equipSearchResults').innerHTML = '';
    document.getElementById('mapEquipModal').style.display = 'block';
}

async function searchEquipment() {
    const q = document.getElementById('equipSearchInput').value;
    const resDiv = document.getElementById('equipSearchResults');
    if (q.length < 2) {
        resDiv.innerHTML = '';
        return;
    }
    
    try {
        const resp = await fetch('/_mgmt/setup_workshops_lines.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({ action: 'search_equip', query: q, csrf: '<?= wcc_csrf_token() ?>' })
        });
        const res = await resp.json();
        if (res.status === 'success') {
            let html = '';
            res.data.forEach(e => {
                html += `<div data-cn="<?= WCC_CN ?>" data-css="padding:10px; border-bottom:1px solid var(--panel-border); display:flex; justify-content:space-between; align-items:center;">
                    <div>
                        <strong>${escapeHtml(e.equip_name)}</strong><br>
                        <small data-cn="<?= WCC_CN ?>" data-css="color:var(--text-muted);">${escapeHtml(e.oem_brand||'')} ${escapeHtml(e.oem_model||'')} | ${escapeHtml(e.asset_uuid)}</small>
                    </div>
                    <button class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="mapEquip(${e.equip_id})">${escapeHtml(<?= __js('common.select') ?>)}</button>
                </div>`;
            });
            if (res.data.length === 0) html = '<p>' + escapeHtml(<?= __js('mgmt.setup_workshops_lines.no_matching_equipment') ?>) + '</p>';
            resDiv.innerHTML = html;
        }
    } catch(e) {}
}

async function mapEquip(equipId) {
    const slotId = document.getElementById('mappingSlotId').value;
    /* a failed mapping keeps the dialog open */
    if (await slotPost({ action: 'map_equip', slot_id: slotId, equip_id: equipId, csrf: '<?= wcc_csrf_token() ?>' })) {
        closeModal('mapEquipModal');
    }
    loadSlots();
}

async function unmapSlot(slotId) {
    await slotPost({ action: 'map_equip', slot_id: slotId, equip_id: null, csrf: '<?= wcc_csrf_token() ?>' });
    loadSlots();
}

// ---- Line label system (config, selection, print) ----
const LABEL_CSRF = '<?= wcc_csrf_token() ?>';
let labelCfg = <?= json_encode($label_cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function labelToast(msg, type) {
    if (typeof showToast === 'function') showToast(msg, type || 'info');
    else alert(msg);
}
function selectedLineIds() {
    return [...document.querySelectorAll('.line-checkbox:checked')].map(cb => parseInt(cb.value, 10)).filter(n => n > 0);
}
function printSelectedLineLabels() {
    const ids = selectedLineIds();
    if (!ids.length) { labelToast(<?= __js('mgmt.setup_workshops_lines.select_at_least_one_line') ?>, 'warning'); return; }
    printLineLabels(ids);
}
async function printLineLabels(ids) {
    if (!ids || !ids.length) return;
    if (labelCfg.line_label_method === 'network_zpl') {
        try {
            const resp = await fetch('/_prod/line_labels.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'print_labels', csrf: LABEL_CSRF, ids: ids })
            });
            const res = await resp.json();
            labelToast(res.message, res.status === 'success' ? 'success' : 'error');
        } catch (e) {
            labelToast(<?= __js('mgmt.setup_workshops_lines.print_service_unreachable') ?>, 'error');
        }
        return;
    }
    window.open('/_prod/line_labels.php?ids=' + ids.join(','), 'WccLineLabels', 'width=980,height=800,menubar=no,toolbar=no');
}
function openLabelSetup() {
    document.getElementById('ls_method').value = labelCfg.line_label_method;
    document.getElementById('ls_label_w').value = labelCfg.line_label_width_mm;
    document.getElementById('ls_label_h').value = labelCfg.line_label_height_mm;
    document.getElementById('ls_symbology').value = labelCfg.line_label_symbology || 'qrcode';
    document.getElementById('ls_preset').value = labelCfg.line_label_page_preset;
    document.getElementById('ls_page_w').value = labelCfg.line_label_page_width_mm;
    document.getElementById('ls_page_h').value = labelCfg.line_label_page_height_mm;
    document.getElementById('ls_margin').value = labelCfg.line_label_margin_mm;
    document.getElementById('ls_gap_x').value = labelCfg.line_label_gap_x_mm;
    document.getElementById('ls_gap_y').value = labelCfg.line_label_gap_y_mm;
    document.getElementById('ls_ip').value = labelCfg.line_label_printer_ip;
    document.getElementById('ls_port').value = labelCfg.line_label_printer_port;
    document.getElementById('ls_dpi').value = labelCfg.line_label_dpi;
    document.getElementById('ls_darkness').value = labelCfg.line_label_darkness;
    document.getElementById('ls_speed').value = labelCfg.line_label_speed;
    let f = {};
    try { f = JSON.parse(labelCfg.line_label_fields || '{}') || {}; } catch (e) { f = {}; }
    ['old_code', 'sub_segment', 'workshop', 'products', 'codes'].forEach(k => {
        const el = document.getElementById('lsf_' + k);
        if (el) el.checked = !!f[k];
    });
    if (window.loadZplLayoutJson) {
        let layout = labelCfg.line_label_layout_json;
        if (typeof layout === 'string') {
            try { layout = JSON.parse(layout); } catch (e) { /* keep string for loader */ }
        }
        loadZplLayoutJson(layout);
    }
    labelSetupSections();
    labelSetupReadout();
    document.getElementById('labelSetupModal').style.display = 'block';
}
function labelSetupSections() {
    const m = document.getElementById('ls_method').value;
    document.getElementById('ls_sheet_section').style.display = (m === 'browser_sheet') ? '' : 'none';
    document.getElementById('ls_zebra_section').style.display = (m === 'network_zpl') ? '' : 'none';
    document.getElementById('ls_legacy_fields').style.display = (m !== 'network_zpl') ? '' : 'none';
    if (document.getElementById('zplDesignerBlock')) {
        document.getElementById('zplDesignerBlock').style.display = (m === 'network_zpl') ? 'block' : 'none';
    }
}
function labelPresetChanged() {
    const p = document.getElementById('ls_preset').value;
    if (p === 'a4') { document.getElementById('ls_page_w').value = 210; document.getElementById('ls_page_h').value = 297; }
    if (p === 'letter') { document.getElementById('ls_page_w').value = 215.9; document.getElementById('ls_page_h').value = 279.4; }
    labelSetupReadout();
}
function labelSetupReadout() {
    const num = id => parseFloat(document.getElementById(id).value) || 0;
    const pw = num('ls_page_w'), ph = num('ls_page_h'), m = num('ls_margin');
    const lw = num('ls_label_w'), lh = num('ls_label_h'), gx = num('ls_gap_x'), gy = num('ls_gap_y');
    let text = '—';
    if (lw > 0 && lh > 0 && pw > 0 && ph > 0) {
        const cols = Math.max(1, Math.floor((pw - 2 * m + gx) / (lw + gx)));
        const rows = Math.max(1, Math.floor((ph - 2 * m + gy) / (lh + gy)));
        text = '📐 ' + cols + ' × ' + rows + ' = <strong>' + escapeHtml(tn('mgmt.setup_workshops_lines.labels_per_page', cols * rows)) + '</strong> ' + escapeHtml(t('mgmt.setup_workshops_lines.labels_on_paper', { label: lw + '×' + lh + 'mm', paper: pw + '×' + ph + 'mm' }));
    }
    document.getElementById('ls_readout').innerHTML = text;
}
function gatherLabelSettings() {
    return {
        line_label_method: document.getElementById('ls_method').value,
        line_label_symbology: document.getElementById('ls_symbology').value,
        line_label_width_mm: document.getElementById('ls_label_w').value,
        line_label_height_mm: document.getElementById('ls_label_h').value,
        line_label_page_preset: document.getElementById('ls_preset').value,
        line_label_page_width_mm: document.getElementById('ls_page_w').value,
        line_label_page_height_mm: document.getElementById('ls_page_h').value,
        line_label_margin_mm: document.getElementById('ls_margin').value,
        line_label_gap_x_mm: document.getElementById('ls_gap_x').value,
        line_label_gap_y_mm: document.getElementById('ls_gap_y').value,
        line_label_printer_ip: document.getElementById('ls_ip').value,
        line_label_printer_port: document.getElementById('ls_port').value,
        line_label_dpi: document.getElementById('ls_dpi').value,
        line_label_darkness: document.getElementById('ls_darkness').value,
        line_label_speed: document.getElementById('ls_speed').value,
        line_label_fields: {
            old_code: document.getElementById('lsf_old_code').checked,
            sub_segment: document.getElementById('lsf_sub_segment').checked,
            workshop: document.getElementById('lsf_workshop').checked,
            products: document.getElementById('lsf_products').checked,
            codes: document.getElementById('lsf_codes').checked
        },
        line_label_layout_json: window.gatherZplLayoutJson ? gatherZplLayoutJson() : '{}'
    };
}
async function postLabelSettings(settings, okMsg) {
    try {
        const resp = await fetch('/_prod/line_labels.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'save_label_settings', csrf: LABEL_CSRF, settings: settings })
        });
        const res = await resp.json();
        if (res.status === 'success') {
            labelToast(okMsg || res.message, 'success');
            return true;
        }
        labelToast(res.message, 'error');
        return false;
    } catch (e) {
        labelToast(<?= __js('mgmt.setup_workshops_lines.could_not_save_label_settings') ?>, 'error');
        return false;
    }
}
async function saveLabelSettings() {
    const s = gatherLabelSettings();
    if (await postLabelSettings(s, <?= __js('mgmt.setup_workshops_lines.label_settings_saved') ?>)) {
        Object.keys(s).forEach(k => {
            if (k === 'line_label_fields') {
                labelCfg[k] = typeof s[k] === 'string' ? s[k] : JSON.stringify(s[k]);
            } else if (k === 'line_label_layout_json') {
                labelCfg[k] = s[k];
            } else {
                labelCfg[k] = String(s[k]);
            }
        });
        closeModal('labelSetupModal');
    }
}
async function labelTestPrint() {
    const m = document.getElementById('ls_method').value;
    if (m !== 'network_zpl') {
        const first = document.querySelector('.line-checkbox');
        if (first) printLineLabels([parseInt(first.value, 10)]);
        else labelToast(<?= __js('mgmt.setup_workshops_lines.no_lines_for_test_label') ?>, 'warning');
        return;
    }
    if (!(await postLabelSettings(gatherLabelSettings(), <?= __js('mgmt.setup_workshops_lines.sending_test_label') ?>))) return;
    labelCfg.line_label_method = 'network_zpl';
    try {
        const resp = await fetch('/_prod/line_labels.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'test_print', csrf: LABEL_CSRF })
        });
        const res = await resp.json();
        labelToast(res.message, res.status === 'success' ? 'success' : 'error');
    } catch (e) {
        labelToast(<?= __js('mgmt.setup_workshops_lines.test_print_failed') ?>, 'error');
    }
}
</script>
</body>
</html>
