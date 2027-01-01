<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_equipment');
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… handlers before they run

// Enterprise centralized DB connection (Phase 1 fix)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/vault_saves.php';   /* OP-59: saves that keep what they do not edit */
require_once __DIR__ . '/../inc/parts_rules.php';   /* wcc_parts_pickable() */
require_once __DIR__ . '/label_lib.php';
require_once __DIR__ . '/../inc/equipment_export.php';   /* OP-108: the list's search columns and filter texts */
require_once __DIR__ . '/../inc/currency.php';   /* amounts are in the plant's currency */
$pdo = get_wcc_db_connection();
$plant_currency = wcc_plant_currency($pdo);
require_once __DIR__ . '/../inc/pagination.php';

$label_cfg = wcc_label_settings($pdo);

/* DR-01: the batch bar posts JSON {batch: true, action, scope, ...}; inc/batch_bar.php does the rest. Page permission
   above (manage_equipment); the token is checked here; the demo block, the sensitive-field permission and every
   item's own rule are the engine's. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && wcc_request_is_json()) {
    $batchIn = wcc_request_json() ?? [];
    if (!empty($batchIn['batch'])) {
        require_once __DIR__ . '/../inc/batch_bar.php';
        require_once __DIR__ . '/../inc/equipment_rules.php';
        header('Content-Type: application/json; charset=utf-8');
        if (!wcc_csrf_valid($batchIn['csrf'] ?? null)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'csrf', 'message' => __('batch.err.csrf')]);
            exit;
        }
        $batchRes = wcc_batch_handle($pdo, wcc_equipment_batch_config($pdo), $batchIn, (int)$_SESSION['user_id']);
        http_response_code((int)($batchRes['http'] ?? 200));
        unset($batchRes['http']);
        echo json_encode($batchRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    // Handle Delete Equipment
    if (isset($_GET['delete_id'])) {
        wcc_csrf_require();
        /* the same retire the batch bar uses (inc/equipment_rules.php): soft, and now audited (DR-01) */
        require_once __DIR__ . '/../inc/equipment_rules.php';
        require_once __DIR__ . '/../inc/batch_rules.php';   /* wcc_batch_ids: a whole number or nothing */
        $delIds = wcc_batch_ids([$_GET['delete_id']]);
        /* DR-06 / A17: the retire frees the machine's line slot; the confirm showed that warning - it is logged with it */
        if ($delIds !== []) { wcc_equipment_retire($pdo, $delIds[0], '', wcc_equipment_retire_warning($pdo, [$delIds[0]])); }
        header("Location: /_eam/setup_vault_equipment.php");
        exit;
    }

    // Handle Delete BOM Item
    if (isset($_GET['delete_bom_id'])) {
        wcc_csrf_require();
        $stmt = $pdo->prepare("DELETE FROM equipment_bom WHERE bom_id = ?");
        $stmt->execute([$_GET['delete_bom_id']]);
        header("Location: /_eam/setup_vault_equipment.php");
        exit;
    }

    // Handle form submission (Add / Edit)
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        require_once __DIR__ . '/../inc/csrf.php';
        wcc_csrf_require();
        if (isset($_POST['action']) && $_POST['action'] === 'add_bom') {
            $equip_id = (int)($_POST['bom_equip_id'] ?? 0);
            $part_id = (int)($_POST['part_id'] ?? 0);
            $quantity = (int)($_POST['quantity'] ?? 0);
            if ($equip_id && $part_id && $quantity > 0) {
                $pdo->prepare("INSERT INTO equipment_bom (equip_id, part_id, quantity) VALUES (?, ?, ?)")->execute([$equip_id, $part_id, $quantity]);
            }
            header("Location: /_eam/setup_vault_equipment.php");
            exit;
        }

        $id = $_POST['equip_id'] ?? '';
        $uuid = $_POST['asset_uuid'] ?? '';

        $name = $_POST['equip_name'] ?? '';
        $oem_brand = $_POST['oem_brand'] ?? '';
        $oem_model = $_POST['oem_model'] ?? '';
        $oem_serial = $_POST['oem_serial'] ?? '';
        $criticality = $_POST['criticality'] ?? 'B';
        $building_nr = $_POST['building_nr'] ?? '';

        /* OP-59: workshop_name / line_name used to be read from POST fields this form has never had, so every
           save blanked the names tickets, the maintenance-record export, labels and the daily and weekly reports
           print. They now come from the workshop and line tables by id (inc/vault_saves.php), on every save. */
        $stored = null;
        if ((int)$id > 0) {
            $stStored = $pdo->prepare('SELECT * FROM equipment WHERE equip_id = ?');
            $stStored->execute([(int)$id]);
            $stored = $stStored->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        /* OP-109: picked from the list; an old value nobody touched stays as it is stored */
        require_once __DIR__ . '/../inc/equipment_categories.php';
        $catIn = wcc_eqcat_input($pdo, $_POST['category'] ?? null, isset($stored['category']) ? (string)$stored['category'] : null, $stored !== null,
            is_string($_POST['category_was'] ?? null) ? $_POST['category_was'] : null);
        if (($_POST['equip_name'] ?? '') !== '' && !$catIn['ok']) {
            header('Location: /_eam/setup_vault_equipment.php?msg=category_' . ($catIn['error'] === 'retired' ? 'retired' : 'unknown'));
            exit;
        }
        $cat = $catIn['value'];
        $workshop_id = wcc_vault_id($_POST['workshop_id'] ?? null);
        $line_id = wcc_vault_id($_POST['line_id'] ?? null);
        $loc = ['ok' => false];
        if ($workshop_id !== false && $line_id !== false) {
            $loc = wcc_equipment_location($pdo, $workshop_id, $line_id, $stored);
        }
        if (($_POST['equip_name'] ?? '') !== '' && !$loc['ok']) {
            header('Location: /_eam/setup_vault_equipment.php?msg=location_invalid');
            exit;
        }
        $workshop_id = $loc['workshop_id'] ?? null;
        $line_id = $loc['line_id'] ?? null;
        $workshop_name = $loc['workshop_name'] ?? null;
        $line_name = $loc['line_name'] ?? null;
        /* DR-06 (d3): the type a slot on the line is matched on - picked from the list or typed; a form that does not send
           it (none of this page's own) keeps the stored one */
        $equipment_type = isset($_POST['equipment_type'])
            ? mb_substr(trim((string)$_POST['equipment_type']), 0, 100)
            : (string)($stored['equipment_type'] ?? '');
        $equipment_type = $equipment_type !== '' ? $equipment_type : null;

        // Layer 2
        $po_value = !empty($_POST['po_value']) ? $_POST['po_value'] : 0.00;
        $asset_purchase_id = $_POST['asset_purchase_id'] ?? '';
        $legacy_code = $_POST['legacy_code'] ?? '';
        $lifecycle = !empty($_POST['lifecycle_years']) ? $_POST['lifecycle_years'] : 10;
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        $fat_na = !empty($_POST['fat_na']);
        $sat_na = !empty($_POST['sat_na']);
        $fat_date = $fat_na ? null : (!empty($_POST['fat_date']) ? $_POST['fat_date'] : null);
        $sat_date = $sat_na ? null : (!empty($_POST['sat_date']) ? $_POST['sat_date'] : null);
        $remarks = trim($_POST['remarks'] ?? '');

        // Layer 3
        $b_voltage = $_POST['base_voltage'] ?? '';
        $b_press = $_POST['base_pressure'] ?? '';
        $custom_fields = [];
        if (!empty($_POST['dimensions'])) {
            $custom_fields[] = ['key' => 'Dimensions / Size', 'value' => trim((string)$_POST['dimensions'])];
        }
        if (!empty($_POST['nominal_amps'])) {
            $custom_fields[] = ['key' => 'Nominal Amps', 'value' => trim((string)$_POST['nominal_amps'])];
        }

        if (isset($_POST['custom_field_keys']) && is_array($_POST['custom_field_keys'])) {
            foreach ($_POST['custom_field_keys'] as $index => $key) {
                $val = $_POST['custom_field_values'][$index] ?? '';
                if (trim($key) !== '') {
                    $custom_fields[] = ['key' => trim($key), 'value' => trim($val)];
                }
            }
        }
        $custom_name = $_POST['custom_field_name'] ?? '';
        $custom_val = $_POST['custom_field_value'] ?? '';
        if ($custom_name !== '') {
            $custom_fields[] = ['key' => $custom_name, 'value' => $custom_val];
        }
        $tech_details_str = json_encode(['custom_fields' => $custom_fields, 'fat_na' => $fat_na, 'sat_na' => $sat_na, 'remarks' => $remarks]);

        if (empty($uuid)) {
            /* this vault's rules only: a machine category named like a tooling one (Die, Gauge...) took the TOOLING rule (2026-10-29);
               the rule of its own spelling before a look-alike's (OP-109) */
            $stmtRule = $pdo->prepare("SELECT * FROM uuid_rules WHERE target_entity = 'Equipment' AND category = ? ORDER BY BINARY category = BINARY ? DESC, rule_id LIMIT 1");
            $stmtRule->execute([(string)$cat, (string)$cat]);
            $rule = $stmtRule->fetch(PDO::FETCH_ASSOC);

            if ($rule) {
                // Generate based on rule
                $prefix = $rule['prefix'];
                $serial = str_pad($rule['current_serial'], $rule['serial_length'], '0', STR_PAD_LEFT);
                $random_part = '';

                if ($rule['random_chars'] > 0) {
                    $chars = '0123456789';
                    if ($rule['char_type'] === 'ALPHANUMERIC') $chars .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
                    if ($rule['char_type'] === 'SPECIAL') $chars .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ!@#$%^&*';

                    for ($i = 0; $i < $rule['random_chars']; $i++) {
                        $random_part .= $chars[mt_rand(0, strlen($chars) - 1)];
                    }
                }

                $uuid = $prefix . $serial . ($random_part ? '-' . $random_part : '');

                // Increment serial
                $pdo->prepare("UPDATE uuid_rules SET current_serial = current_serial + 1 WHERE rule_id = ?")->execute([$rule['rule_id']]);
            } else {
                /* the AUX_RO numbering that stood here is a code rule since migration 0098, so it follows a rename (OP-109) */
                $stmtMax = $pdo->query("SELECT MAX(CAST(SUBSTRING(asset_uuid, 4, 5) AS UNSIGNED)) FROM equipment WHERE asset_uuid LIKE '221%G' AND LENGTH(asset_uuid) = 9");
                $maxId = (int)$stmtMax->fetchColumn();
                $nextId = $maxId > 0 ? $maxId + 1 : 1;
                $uuid = '221' . str_pad($nextId, 5, '0', STR_PAD_LEFT) . 'G';
            }
        }

        if ($name) {
            $is_dup = false;
            $dupStmt = $pdo->prepare("SELECT 1 FROM equipment WHERE (asset_uuid = ? OR equip_name = ?) AND equip_id != ? LIMIT 1");
            $dupStmt->execute([$uuid, $name, $id ?: 0]);
            if ($dupStmt->fetch()) {
                $is_dup = true;
            }

            /* DR-06 (Q3/Q4, d7): a machine that leaves its line slot - moved to another line, or its line cleared - is
               saved only once the person has ticked the warning the form shows; the warning is logged on the freed slot */
            require_once __DIR__ . '/../inc/line_slots.php';
            $slotAck = $id ? wcc_slot_warning($pdo, [(int)$id], $line_id !== null ? (int)$line_id : null) : null;
            if ($slotAck !== null && ($_POST['slot_ack'] ?? '') !== '1') {
                header('Location: /_eam/setup_vault_equipment.php?msg=slot_ack_needed');
                exit;
            }

            $newEquipId = 0;
            $pdo->beginTransaction();
            try {
                /* OP-109: a rename or a retire of the category while this form was being saved */
                if ($catIn['write'] && !wcc_eqcat_hold($pdo, $cat)) {
                    $pdo->rollBack();
                    header('Location: /_eam/setup_vault_equipment.php?msg=category_unknown');
                    exit;
                }
                if ($id) {
                    $stmtUpdate = $pdo->prepare("UPDATE equipment SET asset_uuid=?, oem_brand=?, oem_model=?, oem_serial=?, equip_name=?, category=IF(?=1, ?, category), equipment_type=?, criticality=?, workshop_id=?, line_id=?, building_nr=?, workshop_name=?, line_name=?, po_value=?, asset_purchase_id=?, legacy_code=?, lifecycle_years=?, is_active=?, fat_date=?, sat_date=?, base_voltage=?, base_pressure=?, technical_details=? WHERE equip_id=?");
                    $stmtUpdate->execute([$uuid, $oem_brand, $oem_model, $oem_serial, $name, $catIn['write'] ? 1 : 0, $cat, $equipment_type, $criticality, $workshop_id, $line_id, $building_nr, $workshop_name, $line_name, $po_value, $asset_purchase_id, $legacy_code, $lifecycle, $is_active, $fat_date, $sat_date, $b_voltage, $b_press, $tech_details_str, $id]);
                } else {
                    $stmtInsert = $pdo->prepare("INSERT INTO equipment (asset_uuid, oem_brand, oem_model, oem_serial, equip_name, category, equipment_type, criticality, workshop_id, line_id, building_nr, workshop_name, line_name, po_value, asset_purchase_id, legacy_code, lifecycle_years, is_active, fat_date, sat_date, base_voltage, base_pressure, technical_details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtInsert->execute([$uuid, $oem_brand, $oem_model, $oem_serial, $name, $cat, $equipment_type, $criticality, $workshop_id, $line_id, $building_nr, $workshop_name, $line_name, $po_value, $asset_purchase_id, $legacy_code, $lifecycle, $is_active, $fat_date, $sat_date, $b_voltage, $b_press, $tech_details_str]);
                    $newEquipId = (int)$pdo->lastInsertId();
                }
                /* DR-01 (single edits audited, old and new): every column the form writes, not only the identity ones */
                $written = ['asset_uuid' => $uuid, 'equip_name' => $name, 'category' => $cat, 'equipment_type' => $equipment_type, 'criticality' => $criticality,
                            'workshop_id' => $workshop_id, 'line_id' => $line_id, 'workshop_name' => $workshop_name,
                            'line_name' => $line_name, 'building_nr' => $building_nr, 'is_active' => $is_active,
                            'oem_brand' => $oem_brand, 'oem_model' => $oem_model, 'oem_serial' => $oem_serial, 'po_value' => $po_value,
                            'asset_purchase_id' => $asset_purchase_id, 'legacy_code' => $legacy_code, 'lifecycle_years' => $lifecycle,
                            'fat_date' => $fat_date, 'sat_date' => $sat_date, 'base_voltage' => $b_voltage, 'base_pressure' => $b_press];
                if ($id) {
                    [$auditBefore, $auditAfter] = wcc_vault_diff($stored ?? [], $written);
                    if ($stored !== null && $auditAfter) {
                        wcc_audit_log('equipment.update', 'equipment', (string)(int)$id, $auditBefore, $auditAfter, 'Equipment vault');
                    }
                } else {
                    wcc_audit_log('equipment.create', 'equipment', (string)$newEquipId, null, $written, 'Equipment vault');
                }
                /* DR-06: its slot follows the line just saved - a new machine (copied or from scratch) takes one, a moved one
                   leaves the old and takes one on the new line, a cleared line frees it */
                wcc_slot_sync_machine($pdo, $id ? (int)$id : $newEquipId, ' (equipment vault)', $slotAck);
                require_once __DIR__ . '/../inc/equipment_status.php';
                wcc_equipment_status_note($pdo, $id ? (int)$id : $newEquipId, 'vault');   /* OP-98 A: the Active box */
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                error_log('[WCC vault] equipment save failed: ' . $e->getMessage());
                header('Location: /_eam/setup_vault_equipment.php?msg=save_failed');
                exit;
            }
            if (!$id) {
                /* DR-05: a new machine - copied or from scratch - joins an open machine check that covers it, unchecked */
                require_once __DIR__ . '/../inc/inventory_checks.php';
                invc_join_new_machine($pdo, $newEquipId);
            }

            $msgParam = $is_dup ? '?msg=duplicate' : '?msg=success';
            header("Location: /_eam/setup_vault_equipment.php" . $msgParam);
            exit;
        }
    }

    // Handle UUID Rule addition
    if (isset($_POST['action']) && $_POST['action'] === 'add_uuid_rule') {
        require_once __DIR__ . '/../inc/equipment_categories.php';
        $cat = is_string($_POST['rule_category'] ?? null) ? $_POST['rule_category'] : '';
        if ($cat !== '' && !in_array($cat, wcc_eqcat_offered($pdo), true)) {   /* OP-109: a rule for a category of the list */
            header('Location: /_eam/setup_vault_equipment.php?msg=category_unknown');
            exit;
        }
        $prefix = $_POST['rule_prefix'] ?? '';
        $s_len = (int)($_POST['serial_length'] ?? 0);
        $r_chars = (int)($_POST['random_chars'] ?? 0);
        $c_type = $_POST['char_type'] ?? 'NUMERIC';

        if ($cat) {
            $pdo->prepare("INSERT INTO uuid_rules (target_entity, category, prefix, serial_length, random_chars, char_type) VALUES ('Equipment', ?, ?, ?, ?, ?)")->execute([$cat, $prefix, $s_len, $r_chars, $c_type]);
            header("Location: /_eam/setup_vault_equipment.php");
            exit;
        }
    }

    // Handle Delete UUID Rule
    if (isset($_GET['delete_rule_id'])) {
        wcc_csrf_require();
        /* an equipment rule only, as the tooling and PM vaults do - this page could delete a tooling rule by its id */
        $pdo->prepare("DELETE FROM uuid_rules WHERE rule_id = ? AND target_entity = 'Equipment'")->execute([(int)$_GET['delete_rule_id']]);
        header("Location: /_eam/setup_vault_equipment.php");
        exit;
    }

    /* G8: manual cycle-counter correction. The automatic source is production output
       (inc/pm_cycles.php, run by wcc_pm_run); this is the meter-reading / fix-a-miscount path. */
    if (isset($_POST['action']) && $_POST['action'] === 'set_cycle_count') {
        wcc_csrf_require();
        require_once __DIR__ . '/../inc/pm_cycles.php';
        $equip_id = (int)($_POST['cycle_equip_id'] ?? 0);
        $mode     = ($_POST['cycle_mode'] ?? 'set') === 'add' ? 'add' : 'set';
        $rawValue = trim((string)($_POST['cycle_value'] ?? ''));
        if ($equip_id > 0 && $rawValue !== '' && ctype_digit($rawValue)) {
            try {
                wcc_pm_cycle_manual($pdo, $equip_id, (int)$rawValue, $mode, $_SESSION,
                    trim((string)($_POST['cycle_note'] ?? '')));
                $cycleMsg = 'cycles_saved';
            } catch (Throwable $e) {
                $cycleMsg = 'cycles_failed';
            }
        } else {
            $cycleMsg = 'cycles_failed';
        }
        header('Location: /_eam/setup_vault_equipment.php?msg=' . $cycleMsg);
        exit;
    }

    /* PM schedules save. OP-59: this used to DELETE every schedule of the machine and insert the posted rows
       again - new ids (work orders and PCM responsibilities left pointing at nothing) and every history field
       lost, next_run_date included, so a saved schedule never fired again. Rows are now updated in place. */
    if (isset($_POST['action']) && $_POST['action'] === 'save_pm_schedules') {
        wcc_csrf_require();
        require_perm('manage_pm');   /* OP-67 (David 2026-10-22): PM has its own permission, apart from editing machines */
        $pmSave = wcc_pm_schedules_save($pdo, (int)($_POST['pm_equip_id'] ?? 0), $_POST);
        if (($pmSave['error'] ?? '') === 'open_work') {
            /* DR-07: a removed schedule still has open work - nothing saved, the work orders named */
            $_SESSION['vault_pm_flash'] = __n('pm.open_work.delete', count($pmSave['open_work']),
                ['n' => count($pmSave['open_work']), 'list' => wcc_pm_open_work_list($pmSave['open_work'])]);
            header('Location: /_eam/setup_vault_equipment.php?msg=pm_open_work');
            exit;
        }
        header('Location: /_eam/setup_vault_equipment.php' . ($pmSave['ok'] ? '' : '?msg=pm_invalid'));
        exit;
    }

    /* The inventory check that lived here (migration 0054: a Start button, a tick per row and a bottom bar
       driving ONE global check) moved to its own page on 2026-10-14 (OP-44): _mgmt/inventory_checks.php,
       reached from the Admin Panel, with scopes, time windows, missing machines and stock counts. ?inv= went
       with it; an old bookmark carrying it is an unfiltered view, and the pager links drop it. */
    unset($_GET['inv']);

    /* DR-07: a PM save refused for open work - its text, shown once */
    $vaultPmFlash = is_string($_SESSION['vault_pm_flash'] ?? null) ? $_SESSION['vault_pm_flash'] : null;
    unset($_SESSION['vault_pm_flash']);

    // Fetch data for lists
    /* OB1.5.0 (P1) */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], wcc_equipment_search_columns());
    $base = ' FROM equipment e
               LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
               LEFT JOIN production_lines l ON e.line_id = l.line_id
               WHERE e.deleted_at IS NULL' . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $base);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT e.*, w.name as plant_name, l.name as line_name' . $base . ' ORDER BY e.equip_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    /* DR-06: the slot each machine on the page holds, with the warning the form and the delete confirm show */
    require_once __DIR__ . '/../inc/line_slots.php';
    $slotTexts = wcc_slot_warning_texts($pdo, array_map(static fn($r) => (int)$r['equip_id'], $items));
    /* DR-07: the open PM work orders a retire leaves open, for the delete confirm */
    require_once __DIR__ . '/../inc/pm_setup.php';
    $pmOpen = wcc_pm_open_work_for_machines($pdo, array_map(static fn($r) => (int)$r['equip_id'], $items));
    foreach ($items as &$it) {
        $sl = $slotTexts[(int)$it['equip_id']] ?? null;
        $it['slot_line_id'] = $sl['line_id'] ?? null;
        $it['slot_warn_move'] = $sl['move'] ?? '';
        $it['slot_warn_free'] = $sl['free'] ?? '';
        $ow = $pmOpen[(int)$it['equip_id']] ?? [];
        $it['pm_open_warn'] = $ow !== [] ? __n('pm.open_work.retire', count($ow), ['n' => count($ow), 'list' => wcc_pm_open_work_list($ow)]) : '';
    }
    unset($it);
    /* DR-06 (d3): the types in use, machines and slots, for the type field's pick list */
    $typeChoices = $pdo->query("SELECT t FROM (SELECT TRIM(equipment_type) AS t FROM equipment WHERE deleted_at IS NULL
                                 UNION SELECT TRIM(equipment_type) FROM line_equipment_slots) x
                                 WHERE t IS NOT NULL AND t <> '' ORDER BY t")->fetchAll(PDO::FETCH_COLUMN);

    /* OB1.5.0 (P1): these dropdowns were built by looping $items. With $items now one
       page, that would quietly shrink every filter list to whatever is on screen -
       the same trap as _eam/equipment.php. Read them from the whole table. */
    $filterPlants = $pdo->query('SELECT DISTINCT w.name FROM equipment e
        JOIN workshops w ON e.workshop_id = w.workshop_id
        WHERE e.deleted_at IS NULL AND w.name <> "" ORDER BY w.name')->fetchAll(PDO::FETCH_COLUMN);
    require_once __DIR__ . '/../inc/equipment_categories.php';
    $filterCategories = wcc_eqcat_in_use($pdo);   /* each spelling once, as the rows are filtered (OP-109) */
    $categoryChoices = wcc_eqcat_offered($pdo);
    $filterLinesData = [];
    foreach (
        $pdo->query('SELECT DISTINCT l.name AS line_name, w.name AS plant_name FROM equipment e
        JOIN production_lines l ON e.line_id = l.line_id
        LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
        WHERE e.deleted_at IS NULL ORDER BY l.name') as $r
    ) {
        $filterLinesData[$r['line_name']] = $r['plant_name'] ?? '';
    }
    sort($filterPlants);
    ksort($filterLinesData);
    sort($filterCategories);

    /* OB1.5.0 (P1): these drive the duplicate-row highlight. They were built from
       $items, so once the list is paged they would only ever notice duplicates that
       happened to land on the SAME page - a warning that silently stops warning is
       worse than no warning. Resolve the duplicated values against the whole table,
       then load only the rows involved (there should be very few). */
    $dup_name_map = [];
    $dup_uuid_map = [];
    foreach (['equip_name', 'asset_uuid'] as $col) {
        $dups = $pdo->query('SELECT ' . $col . ' FROM equipment
            WHERE deleted_at IS NULL AND ' . $col . ' IS NOT NULL AND ' . $col . ' <> ""
            GROUP BY ' . $col . ' HAVING COUNT(*) > 1')->fetchAll(PDO::FETCH_COLUMN);
        if (!$dups) {
            continue;
        }
        $in = implode(',', array_fill(0, count($dups), '?'));
        $q  = $pdo->prepare('SELECT * FROM equipment WHERE deleted_at IS NULL AND ' . $col . ' IN (' . $in . ')');
        $q->execute($dups);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($col === 'equip_name') {
                $dup_name_map[$row[$col]][] = $row;
            } else {
                $dup_uuid_map[$row[$col]][] = $row;
            }
        }
    }

    /* G37: the duplicate modal shows three fields, so only those are sent to the page - and
       ONCE, keyed by the duplicated value, instead of the whole group inside every row's onclick
       (N duplicates used to emit N^2 entries; a search over the scanner's rows returned 434 MB). */
    $dup_groups = ['name' => [], 'uuid' => []];
    foreach (['name' => $dup_name_map, 'uuid' => $dup_uuid_map] as $kind => $map) {
        foreach ($map as $value => $rows) {
            foreach ($rows as $row) {
                $dup_groups[$kind][(string)$value][] = [
                    'equip_id'   => $row['equip_id'] ?? null,
                    'equip_name' => $row['equip_name'] ?? '',
                    'asset_uuid' => $row['asset_uuid'] ?? '',
                ];
            }
        }
    }

    /* G8: current cycle counters, keyed by equipment id, for the PM modal's counter block. */
    $equip_cycle_counts = $pdo->query('SELECT equip_id, cycle_count FROM equipment WHERE deleted_at IS NULL')
        ->fetchAll(PDO::FETCH_KEY_PAIR);

    $uuid_rules = $pdo->query("SELECT * FROM uuid_rules WHERE target_entity = 'Equipment' ORDER BY category ASC")->fetchAll(PDO::FETCH_ASSOC);
    $workshops = $pdo->query("
        SELECT w.*, 
               (SELECT SUBSTRING(name, 1, 1) FROM production_lines WHERE workshop_id = w.workshop_id LIMIT 1) as workshop_code 
        FROM workshops w 
        ORDER BY w.display_order ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $production_lines = $pdo->query("SELECT * FROM production_lines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Inventory Parts for BOM

    $pm_checklists = $pdo->query("SELECT * FROM pm_checklists ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);

    $all_parts = wcc_parts_pickable($pdo);

    // Group schedules by equipment
    $all_schedules = $pdo->query("
        SELECT s.*, c.title as checklist_title 
        FROM pm_schedules s 
        LEFT JOIN pm_checklists c ON s.checklist_id = c.checklist_id
        ORDER BY s.frequency_days ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $pm_schedules_map = [];
    foreach ($all_schedules as $sch) {
        $pm_schedules_map[$sch['equipment_id']][] = $sch;
    }

    $pm_checklists = $pdo->query("SELECT * FROM pm_checklists ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Fetch existing BOMs
    $bom_stmt = $pdo->query("
        SELECT b.bom_id, b.equip_id, b.quantity, p.part_name, p.internal_code 
        FROM equipment_bom b 
        JOIN inventory_parts p ON b.part_id = p.part_id
    ");
    $all_boms = $bom_stmt->fetchAll(PDO::FETCH_ASSOC);
    $boms_by_equip = [];
    foreach ($all_boms as $b) {
        $boms_by_equip[$b['equip_id']][] = $b;
    }
} catch (PDOException $e) {
    wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */
}
?>
<?php
$page_title = __('equip.vault_title');
/* DR-01: the batch bar */
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../inc/batch_bar.php';
require_once __DIR__ . '/../inc/equipment_rules.php';
$extra_css = array_merge($extra_css ?? [], [wcc_asset('/css/wcc-batch-bar.css'), wcc_asset('/css/pm-levels.css')]);
$extra_head = ($extra_head ?? '') . '<script src="' . htmlspecialchars(wcc_asset('/js/pm-preview.js'), ENT_QUOTES, 'UTF-8') . '" nonce="' . WCC_CN . '" defer></script>' . "\n";   /* OP-106 */
$extra_head = $extra_head . '<script src="' . htmlspecialchars(wcc_asset('/js/wcc-combo.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n"   /* OP-109 */
    . '<script src="' . htmlspecialchars(wcc_asset('/js/wcc-batch-bar.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n"
    . '<script src="' . htmlspecialchars(wcc_asset('/js/equipment-export.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
?>
<script nonce="<?= WCC_CN ?>">
    /* F012 - this tab remembers the vault view (the rest is vaultView* near the end of the page). The
       server-side part of the view - search ?q=, page, page size - lives in the URL,
       and an explicit query always wins. Only an address with NONE of them (the redirect after a save or a
       delete, or coming back from another page) is taken back to the view this tab last had. That has to
       happen here, before the body is parsed, so the page is not rendered twice; wcc-ui.js is deferred
       and not loaded yet, so storage is read directly - the same key and shape wccLoadViewState() reads. */
    (function () {
        var params = ['q', 'per', 'page'];
        try {
            var url = new URL(window.location.href);
            if (params.some(function (k) { return url.searchParams.has(k); })) { return; }
            var st = JSON.parse(window.sessionStorage.getItem('wcc_vault_equip_view') || 'null');
            var srv = st && st.v === 1 && st.server && typeof st.server === 'object' ? st.server : null;
            if (!srv) { return; }
            var moved = false;
            params.forEach(function (k) {
                var v = srv[k];
                if (typeof v === 'string' && v !== '' && v.length <= 100) { url.searchParams.set(k, v); moved = true; }
            });
            if (moved) {
                window.WCC_VAULT_LEAVING = true;   /* this copy of the page must not save over the state it is restoring */
                window.location.replace(url.toString());
            }
        } catch (e) { /* storage blocked or unreadable: show the page as addressed */ }
    })();
</script>
<style nonce="<?= WCC_CN ?>">
    .vault-grid {
        display: grid;
        grid-template-columns: 1fr 1fr 1fr;
        gap: 20px;
        margin-bottom: 20px;
    }

    .vault-modal-content {
        max-width: 1100px !important;
        width: 90% !important;
    }

    /* DR-06: a save that takes the machine out of its line slot */
    .vault-slot-warn {
        margin-top: 12px;
        padding: 10px 12px;
        border: 1px solid var(--warning-border);
        border-radius: 8px;
        background: var(--warning-bg);
        color: var(--text-primary);
        font-size: 0.9em;
    }
    .vault-slot-warn p { margin: 0 0 8px; }
    .vault-slot-warn .vault-slot-ack { display: flex; align-items: center; gap: 8px; margin: 0; color: var(--text-primary); }
    .vault-slot-warn .vault-slot-ack input { width: auto; margin: 0; }

    .duplicate-row td {
        background-color: rgba(239, 68, 68, 0.05) !important;
        border-top: 1px solid rgba(239, 68, 68, 0.3) !important;
        border-bottom: 1px solid rgba(239, 68, 68, 0.3) !important;
    }

    .data-table th,
    .data-table td {
        padding: 8px 10px !important;
        white-space: nowrap;
    }

    .data-table .pill-btn {
        padding: 4px 8px !important;
        font-size: 0.8em !important;
    }

    .layer-panel {
        background: transparent !important;
        border: 1px solid var(--panel-border) !important;
        border-radius: 8px;
        padding: 15px;
        box-shadow: none !important;
    }

    .layer-box h4,
    .layer-panel h4 {
        margin-top: 0;
        color: var(--text-accent);
        border-bottom: 1px solid var(--panel-border);
        padding-bottom: 8px;
        margin-bottom: 12px;
    }

    .data-pair {
        margin-bottom: 8px;
        font-size: 0.9em;
    }

    .data-pair strong {
        color: var(--text-secondary);
        display: inline-block;
        width: 140px;
    }

    .data-pair span {
        color: var(--text-primary);
        font-family: monospace;
    }

    .filter-token {
        background: var(--panel-bg);
        border: 1px solid var(--text-accent);
        border-radius: 16px;
        padding: 4px 12px;
        font-size: 0.85em;
        color: var(--text-primary);
        display: flex;
        align-items: center;
        gap: 8px;
        box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        backdrop-filter: blur(10px);
        animation: fadeIn 0.2s ease-out;
    }

    .filter-token span {
        font-weight: bold;
        color: var(--text-accent);
    }

    .filter-token-close {
        cursor: pointer;
        color: #ef4444;
        font-weight: bold;
        transition: transform 0.2s;
    }

    .filter-token-close:hover {
        transform: scale(1.2);
    }

    @keyframes fadeIn {
        from {
            opacity: 0;
            transform: translateY(-5px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    /* Candy Buttons Dropdowns */
    .candy-filters {
        display: flex;
        gap: 15px;
        margin-bottom: 20px;
        align-items: center;
    }

    .candy-btn {
        background: linear-gradient(135deg, var(--panel-bg), rgba(255, 255, 255, 0.05));
        border: 1px solid var(--panel-border);
        border-radius: 25px;
        padding: 8px 20px;
        color: var(--text-primary);
        font-weight: 600;
        font-size: 0.9em;
        cursor: pointer;
        box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        backdrop-filter: blur(5px);
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none;
        outline: none;
        transition: all 0.2s ease;
    }

    .candy-btn:hover,
    .candy-btn:focus {
        border-color: var(--text-accent);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
    }

    .candy-btn option {
        background: var(--bg-dark);
        color: var(--text-primary);
    }

    /* Custom Multi-Select Dropdowns */
    .candy-dropdown {
        position: relative;
        display: inline-block;
    }

    .candy-dropdown-menu {
        display: none;
        position: absolute;
        top: 100%;
        left: 0;
        margin-top: 8px;
        background: rgba(15, 23, 42, 0.95);
        border: 1px solid var(--text-accent);
        border-radius: 12px;
        padding: 10px;
        min-width: 220px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5);
        backdrop-filter: blur(15px);
        z-index: 1000;
        max-height: 300px;
        overflow-y: auto;
    }

    .candy-dropdown-menu.show {
        display: block;
        animation: fadeIn 0.15s ease-out;
    }

    .candy-dropdown-item {
        display: flex;
        align-items: center;
        padding: 6px 8px;
        cursor: pointer;
        border-radius: 6px;
        color: var(--text-primary);
        transition: background 0.1s;
    }

    .candy-dropdown-item:hover {
        background: rgba(255, 255, 255, 0.1);
    }

    .candy-dropdown-item input[type="checkbox"] {
        margin-right: 10px;
        cursor: pointer;
        accent-color: var(--text-accent);
        transform: scale(1.1);
    }

    .candy-search {
        width: 100%;
        padding: 6px 10px;
        margin-bottom: 8px;
        box-sizing: border-box;
        background: rgba(0, 0, 0, 0.2);
        border: 1px solid var(--panel-border);
        border-radius: 6px;
        color: var(--text-primary);
        outline: none;
    }

    .candy-search:focus {
        border-color: var(--text-accent);
    }

    .candy-options {
        max-height: 250px;
        overflow-y: auto;
    }

    .candy-dropdown-item.hidden-by-search {
        display: none !important;
    }

    .candy-dropdown-item.hidden-by-cascade {
        display: none !important;
    }
</style>
<script src="/js/chart.js"></script>
<script src="/js/bwip-js-min.js"></script>
<script nonce="<?= WCC_CN ?>">
    // Candy Multi-Select Logic
    let activeCandyFilters = {
        Workshop: [],
        Line: [],
        Category: []
    };

    /* the keys above are data; this is what a person reads for each */
    function candyLabel(name) {
        return t({ Workshop: 'filter.workshop', Line: 'filter.line', Category: 'filter.category' }[name] || name);
    }

    function toggleCandyMenu(id) {
        document.querySelectorAll('.candy-dropdown-menu').forEach(el => {
            if (el.id !== id) el.classList.remove('show');
        });
        document.getElementById(id).classList.toggle('show');
    }

    document.addEventListener('click', function(e) {
        if (!e.target.closest('.candy-dropdown')) {
            document.querySelectorAll('.candy-dropdown-menu').forEach(el => el.classList.remove('show'));
        }
    });

    function updateCandyFilter(filterName, menuId) {
        let menu = document.getElementById(menuId);
        let checks = menu.querySelectorAll('input[type="checkbox"]:checked');
        let vals = Array.from(checks).map(cb => cb.value);
        activeCandyFilters[filterName] = vals;

        let btn = menu.previousElementSibling;
        if (vals.length === 0) {
            btn.textContent = t('filter.chip_all', { name: candyLabel(filterName) }) + ' ▾';
            btn.style.borderColor = '';
            btn.style.background = '';
        } else if (vals.length === 1) {
            btn.textContent = t('filter.chip_one', { name: candyLabel(filterName), value: vals[0] }) + ' ▾';
            btn.style.borderColor = 'var(--text-accent)';
            btn.style.background = 'rgba(56, 189, 248, 0.1)';
        } else {
            btn.textContent = t('filter.chip_n', { name: candyLabel(filterName), n: vals.length }) + ' ▾';
            btn.style.borderColor = 'var(--text-accent)';
            btn.style.background = 'rgba(56, 189, 248, 0.1)';
        }

        if (filterName === 'Workshop') {
            let lineItems = document.querySelectorAll('#menuLine .line-item');
            let lineChanged = false;
            lineItems.forEach(item => {
                let w = item.getAttribute('data-plant');
                if (vals.length === 0 || vals.includes(w)) {
                    item.classList.remove('hidden-by-cascade');
                } else {
                    item.classList.add('hidden-by-cascade');
                    let cb = item.querySelector('input');
                    if (cb.checked) {
                        cb.checked = false;
                        lineChanged = true;
                    }
                }
            });
            if (lineChanged) {
                let checksLine = document.getElementById('menuLine').querySelectorAll('input[type="checkbox"]:checked');
                activeCandyFilters['Line'] = Array.from(checksLine).map(cb => cb.value);
                let btnLine = document.getElementById('menuLine').previousElementSibling;
                if (activeCandyFilters['Line'].length === 0) {
                    btnLine.textContent = t('filter.chip_all', { name: candyLabel('Line') }) + ' ▾';
                    btnLine.style.borderColor = '';
                    btnLine.style.background = '';
                } else if (activeCandyFilters['Line'].length === 1) {
                    btnLine.textContent = t('filter.chip_one', { name: candyLabel('Line'), value: activeCandyFilters['Line'][0] }) + ' ▾';
                } else {
                    btnLine.textContent = t('filter.chip_n', { name: candyLabel('Line'), n: activeCandyFilters['Line'].length }) + ' ▾';
                }
            }
        }

        if (typeof filterTable === 'function') filterTable();
    }

    function filterCandyOptions(menuId, query) {
        let menu = document.getElementById(menuId);
        let labels = menu.querySelectorAll('.candy-dropdown-item');
        query = query.toLowerCase();
        labels.forEach(lbl => {
            let text = lbl.textContent.toLowerCase();
            if (text.includes(query)) {
                lbl.classList.remove('hidden-by-search');
            } else {
                lbl.classList.add('hidden-by-search');
            }
        });
    }

    window.onclick = function(event) {
        if (event.target.classList && event.target.classList.contains('modal')) {
            event.target.style.display = 'none';
        }
    };

    let activeFilters = [];
    let filterIdCounter = 0;
    let activeColumnIndex = -1;

    function getColumnName(index) {
        let th = document.querySelector("#vaultTable thead tr").children[index];
        return th ? (th.innerText || th.textContent).trim() : t('common.column');
    }

    function createFilterToken(colIndex, query) {
        let colName = getColumnName(colIndex);
        let id = 'filter-' + filterIdCounter++;
        activeFilters.push({
            id: id,
            colIndex: colIndex,
            query: query.toUpperCase(),
            raw: query   /* as typed, so the remembered view (F012) can replay the token as it was */
        });

        let area = document.getElementById('activeFiltersArea');
        let token = document.createElement('div');
        token.id = id;
        token.className = 'filter-token';
        /* built from nodes: the query is whatever was typed, and it used to become markup */
        const tokLabel = document.createElement('span');
        tokLabel.textContent = colName + ':';
        const tokClose = document.createElement('div');
        tokClose.className = 'filter-token-close';
        tokClose.textContent = '✖';
        tokClose.addEventListener('click', () => removeFilterToken(id));
        token.append(tokLabel, document.createTextNode(' ' + query + ' '), tokClose);
        if (typeof wccAppendFilterToken === 'function') {
            wccAppendFilterToken(area, token);
        } else {
            area.appendChild(token);
        }
    }

    function removeFilterToken(id) {
        activeFilters = activeFilters.filter(f => f.id !== id);
        let token = document.getElementById(id);
        if (token) token.remove();
        filterTable();
    }

    function handleSearchInput(ev) {
        if (ev.key === 'Enter' && activeColumnIndex > -1 && ev.target.value.trim() !== '') {
            lockToken();
        } else {
            filterTable();
        }
    }

    function lockToken() {
        var input = document.getElementById("ledgerSearch");
        var query = input.value.trim();
        if (query !== '' && activeColumnIndex > -1) {
            createFilterToken(activeColumnIndex, query);
            input.value = '';
            resetSearchPosition();
        }
    }

    function filterTable() {
        var input = document.getElementById("ledgerSearch");
        /* the search the server already ran is not filtered again here: it also looks in columns the table does not show
           (brand, model, serial), and those rows used to vanish (OP-108) */
        var served = (new URL(window.location.href).searchParams.get('q') || '').trim().toUpperCase();
        var globalFilter = input ? input.value.trim().toUpperCase() : "";
        if (globalFilter === served) globalFilter = "";
        var table = document.getElementById("vaultTable");
        var tr = table.getElementsByClassName("parent-row");
        var colFilters = document.querySelectorAll(".col-filter");

        let visibleCount = 0;

        for (let i = 0; i < tr.length; i++) {
            let matchFound = true;
            let tds = tr[i].getElementsByTagName("td");

            // Handle Global Filter
            if (globalFilter) {
                let globalMatch = false;
                for (let j = 1; j < tds.length - 1; j++) {   /* not the tick box, not the buttons */
                    let cell = tds[j];
                    if (cell) {
                        let txt = (cell.getAttribute('data-search') || cell.textContent || cell.innerText || '').toUpperCase();
                        if (txt.indexOf(globalFilter) > -1) {
                            globalMatch = true;
                            break;
                        }
                    }
                }
                if (!globalMatch) matchFound = false;
            }

            // Handle Column Filters (from table headers)
            if (matchFound) {
                for (let cf of colFilters) {
                    let colIdx = parseInt(cf.getAttribute('data-col'));
                    let filterValue = cf.value.trim().toUpperCase();
                    if (filterValue !== '') {
                        let cell = tds[colIdx];
                        if (cell) {
                            let txt = (cell.getAttribute('data-search') || cell.textContent || cell.innerText || '').toUpperCase();
                            if (txt.indexOf(filterValue) === -1) {
                                matchFound = false;
                                break;
                            }
                        }
                    }
                }
            }

            // Dropdown Candy Filters
            if (matchFound && activeCandyFilters.Workshop && activeCandyFilters.Workshop.length > 0) {
                let rPlant = tr[i].getAttribute('data-plant') || '';
                if (!activeCandyFilters.Workshop.includes(rPlant)) matchFound = false;
            }
            if (matchFound && activeCandyFilters.Line && activeCandyFilters.Line.length > 0) {
                let rLine = tr[i].getAttribute('data-line') || '';
                if (!activeCandyFilters.Line.includes(rLine)) matchFound = false;
            }
            if (matchFound && activeCandyFilters.Category && activeCandyFilters.Category.length > 0) {
                let rCat = tr[i].getAttribute('data-cat') || '';
                if (!activeCandyFilters.Category.includes(rCat)) matchFound = false;
            }

            if (matchFound) {
                tr[i].style.display = "";
                visibleCount++;
                let childId = 'acc-' + tr[i].getAttribute('data-id');
                let childRow = document.getElementById(childId);
                if (childRow && childRow.classList.contains('expanded')) {
                    childRow.style.display = "";
                }
            } else {
                tr[i].style.display = "none";
                let childId = 'acc-' + tr[i].getAttribute('data-id');
                let childRow = document.getElementById(childId);
                if (childRow) {
                    childRow.style.display = "none";
                }
            }
        }
        
        let countEl = document.getElementById("searchMatchCount");
        if (countEl) countEl.innerText = t('search.matches', { n: visibleCount });
        /* updateSelectAllState() was called here and is defined nowhere in the tree - a
           leftover from a removed bulk-select feature. It threw on every keystroke, so the
           match-count refresh below never ran. Removed 2026-09-12. */

        if (typeof wccRefreshSearchMatchCount === 'function') {
            wccRefreshSearchMatchCount(tr, globalFilter !== '' || activeFilters.length > 0);
        }

        /* every filter change ends here, so this is where the tab's view is remembered (F012) */
        if (typeof vaultViewSave === 'function') vaultViewSave();
    }

    function allowDrop(ev) {
        ev.preventDefault();
    }

    function dragSearch(ev) {
        ev.dataTransfer.setData("text", ev.target.id);
    }

    function dropSearch(ev, thElement) {
        ev.preventDefault();
        var container = document.getElementById("searchContainerOrig");
        var input = document.getElementById("ledgerSearch");
        var lockBtn = document.getElementById("lockTokenBtn");
        var colIndex = Array.from(thElement.parentNode.children).indexOf(thElement);
        var query = input.value.trim();

        if (query !== '') {
            createFilterToken(colIndex, query);
            input.value = '';
            resetSearchPosition();
        } else {
            thElement.appendChild(container);
            container.style.marginTop = '10px';
            input.style.width = '100%';
            input.placeholder = t('search.type_click_to_lock');
            activeColumnIndex = colIndex;
            lockBtn.style.display = 'block';
            input.focus();
            filterTable();
        }
    }

    function resetSearchPosition() {
        let wrapper = document.getElementById('searchWrapper');
        let container = document.getElementById('searchContainerOrig');
        let input = document.getElementById('ledgerSearch');
        let lockBtn = document.getElementById('lockTokenBtn');

        wrapper.appendChild(container);
        container.style.marginTop = '0';
        input.style.width = '';
        input.placeholder = (typeof t === 'function' ? t('search.placeholder_vault') : 'Search vault... (Drag to column)');
        lockBtn.style.display = 'none';
        activeColumnIndex = -1;
        filterTable();
    }

    /* DR-06: the slot the machine being edited holds, and the two warnings (moved / line cleared). The checkbox is part of
       the form only while the warning shows - the server refuses the save without it (msg=slot_ack_needed). */
    let vaultSlot = { line: '', move: '', free: '' };
    function updateSlotWarn() {
        const box = document.getElementById('edit_slot_warn');
        const ack = document.getElementById('edit_slot_ack');
        const chosen = document.getElementById('edit_line_id').value;
        const text = !vaultSlot.line || chosen === vaultSlot.line ? '' : (chosen === '' ? vaultSlot.free : vaultSlot.move);
        document.getElementById('edit_slot_warn_text').textContent = text;
        box.hidden = text === '';
        ack.disabled = text === '';
        ack.required = text !== '';
        if (text === '') { ack.checked = false; }
    }
    document.addEventListener('DOMContentLoaded', function () {
        document.getElementById('edit_line_id').addEventListener('change', updateSlotWarn);
        document.getElementById('edit_workshop_id').addEventListener('change', updateSlotWarn);
    });

    /* OP-109: the category is one of the list. A machine that carries a retired or an unlisted one keeps it: that value is
       offered for this machine only and sent back as it was. A copy is a new machine and takes only what is offered. */
    function setVaultCategory(value, keep) {
        const sel = document.getElementById('edit_category');
        sel.querySelectorAll('option[data-kept]').forEach(o => o.remove());
        if (value !== '' && ![...sel.options].some(o => o.value === value) && keep) {
            const o = document.createElement('option');
            o.value = value;
            o.dataset.kept = '1';
            o.textContent = t('eam.categories.kept_label', { name: value });
            sel.appendChild(o);
        }
        sel.value = [...sel.options].some(o => o.value === value) ? value : '';
        document.getElementById('edit_category_was').value = keep ? value : '';
        if (window.WccCombo) { WccCombo.sync(sel); }
    }

    function openEditModal(event, data) {
        document.getElementById('addModal').style.display = 'flex';

        if (document.getElementById('edit_uuid_autogen')) {
            document.getElementById('edit_uuid_autogen').checked = false;
            document.getElementById('edit_asset_uuid').readOnly = false;
        }
        document.getElementById('edit_equip_id').value = data.equip_id || '';
        document.getElementById('edit_asset_uuid').value = data.asset_uuid || '';
        document.getElementById('edit_equip_name').value = data.equip_name || '';
        document.getElementById('edit_oem_brand').value = data.oem_brand || '';
        document.getElementById('edit_oem_model').value = data.oem_model || '';
        document.getElementById('edit_oem_serial').value = data.oem_serial || '';
        setVaultCategory(data.category || '', true);
        document.getElementById('edit_equipment_type').value = data.equipment_type || '';
        document.getElementById('edit_criticality').value = data.criticality || 'B';
        document.getElementById('edit_workshop_id').value = data.workshop_id || '';
        if (typeof filterLinesByWorkshop === 'function') filterLinesByWorkshop();
        document.getElementById('edit_line_id').value = data.line_id || '';
        document.getElementById('edit_building_nr').value = data.building_nr || '';
        vaultSlot = { line: data.slot_line_id ? String(data.slot_line_id) : '', move: data.slot_warn_move || '', free: data.slot_warn_free || '' };
        updateSlotWarn();

        document.getElementById('edit_asset_purchase_id').value = data.asset_purchase_id || '';
        document.getElementById('edit_legacy_code').value = data.legacy_code || '';
        document.getElementById('edit_po_value').value = data.po_value || '0.00';
        document.getElementById('edit_lifecycle').value = data.lifecycle_years || '10';
        document.getElementById('edit_is_active').checked = data.is_active == 1;
        document.getElementById('edit_fat').value = data.fat_date || '';
        document.getElementById('edit_sat').value = data.sat_date || '';

        document.getElementById('edit_fat_na').checked = false;
        document.getElementById('edit_sat_na').checked = false;
        document.getElementById('edit_fat').disabled = false;
        document.getElementById('edit_sat').disabled = false;
        document.getElementById('edit_fat').style.textDecoration = 'none';
        document.getElementById('edit_sat').style.textDecoration = 'none';
        document.getElementById('edit_remarks').value = '';

        document.getElementById('edit_base_voltage').value = data.base_voltage || '';
        document.getElementById('edit_base_pressure').value = data.base_pressure || '';

        document.getElementById('edit_dimensions').value = '';
        document.getElementById('edit_nominal_amps').value = '';

        let customFieldsContainer = document.getElementById('custom_fields_container');
        customFieldsContainer.innerHTML = '';

        if (data.technical_details) {
            try {
                let p = JSON.parse(data.technical_details);
                let cfs = [];
                if (Array.isArray(p)) {
                    cfs = p;
                } else if (p.custom_fields && Array.isArray(p.custom_fields)) {
                    cfs = p.custom_fields;
                } else if (p.custom_name) {
                    cfs = [{
                        key: p.custom_name,
                        value: p.custom_val
                    }];
                }

                cfs.forEach(cf => {
                    if (cf.key === 'Dimensions / Size') document.getElementById('edit_dimensions').value = cf.value;
                    else if (cf.key === 'Nominal Amps') document.getElementById('edit_nominal_amps').value = cf.value;
                    else addCustomField(cf.key, cf.value);
                });

                if (p && !Array.isArray(p)) {
                    if (p.fat_na) {
                        document.getElementById('edit_fat_na').checked = true;
                        document.getElementById('edit_fat').disabled = true;
                        document.getElementById('edit_fat').style.textDecoration = 'line-through';
                    }
                    if (p.sat_na) {
                        document.getElementById('edit_sat_na').checked = true;
                        document.getElementById('edit_sat').disabled = true;
                        document.getElementById('edit_sat').style.textDecoration = 'line-through';
                    }
                    if (p.remarks) {
                        document.getElementById('edit_remarks').value = p.remarks;
                    }
                }
            } catch (e) {}
        }

        document.getElementById('modalTitle').innerText = t('eam.vault_equipment.modify_equipment_setup');
    }

    function addCustomField(key = '', val = '') {
        let container = document.getElementById('custom_fields_container');
        let div = document.createElement('div');
        div.style.marginBottom = '15px';
        div.style.padding = '10px';
        div.style.background = 'rgba(0,0,0,0.2)';
        div.style.borderRadius = '5px';

        let kStr = escapeHtml(String(key || ''));   /* & too: a value holding &amp; used to come back as & */
        const tx = k => escapeHtml(t(k));
        let vStr = escapeHtml(String(val || ''));

        div.innerHTML = `
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; margin-bottom: 5px;">
                    <button type="button" class="pill-btn pill-danger pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="this.parentElement.parentElement.remove()">✕ ${tx('common.remove')}</button>
                </div>
                <label data-cn="<?= WCC_CN ?>" data-css="color:#94a3b8; font-size:0.85em; margin-bottom:4px; display:block;">${tx('eam.vault_equipment.parameter_name')}</label>
                <input type="text" name="custom_field_keys[]" list="param_keys_list" placeholder="${tx('eam.vault_equipment.e_g_weight_speed')}" value="${kStr}" required data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px; width:100%; box-sizing:border-box;">
                <label data-cn="<?= WCC_CN ?>" data-css="color:#94a3b8; font-size:0.85em; margin-bottom:4px; display:block;">${tx('common.value')}</label>
                <input type="text" name="custom_field_values[]" placeholder="${escapeHtml(t('common.example', { value: '500kg' }))}" value="${vStr}" required data-cn="<?= WCC_CN ?>" data-css="width:100%; box-sizing:border-box;">
            `;
        container.appendChild(div);

        if (!document.getElementById('param_keys_list')) {
            let dl = document.createElement('datalist');
            dl.id = 'param_keys_list';
            [t('eam.vault_equipment.param_weight'), t('eam.vault_equipment.param_speed'), t('eam.vault_equipment.param_flow'),
             t('eam.vault_equipment.param_power'), t('eam.vault_equipment.param_temp'), t('eam.vault_equipment.param_max_load')].forEach(opt => {
                let option = document.createElement('option');
                option.value = opt;
                dl.appendChild(option);
            });
            document.body.appendChild(dl);
        }
    }

    function openAddModal() {
        document.getElementById('equipForm').reset();
        setVaultCategory('', false);

        const modal = document.getElementById('addModal');
        const content = modal.querySelector('.modal-content');
        content.style.position = '';
        content.style.marginTop = '';
        content.style.left = '';
        content.style.top = '';

        if (document.getElementById('edit_uuid_autogen')) {
            document.getElementById('edit_uuid_autogen').checked = true;
            document.getElementById('edit_asset_uuid').readOnly = true;
            document.getElementById('edit_asset_uuid').value = '';
        }
        document.getElementById('edit_equip_id').value = '';
        document.getElementById('custom_fields_container').innerHTML = '';
        document.getElementById('modalTitle').innerText = t('eam.vault_equipment.register_new_equipment');
        vaultSlot = { line: '', move: '', free: '' };   /* a new machine leaves no slot */
        updateSlotWarn();
        if (typeof filterLinesByWorkshop === 'function') filterLinesByWorkshop();
        document.getElementById('addModal').style.display = 'flex';
    }

    function copyEquipment(event, data) {
        openAddModal();
        document.getElementById('addModal').style.display = 'flex';

        if (document.getElementById('edit_uuid_autogen')) {
            document.getElementById('edit_uuid_autogen').checked = true;
            document.getElementById('edit_asset_uuid').readOnly = true;
            document.getElementById('edit_asset_uuid').dataset.originalUuid = data.asset_uuid || '';

            // Set event listener for unchecking (only once)
            document.getElementById('edit_uuid_autogen').onchange = function() {
                document.getElementById('edit_asset_uuid').readOnly = this.checked;
                if (this.checked) {
                    document.getElementById('edit_asset_uuid').value = '';
                } else if (document.getElementById('edit_asset_uuid').dataset.originalUuid) {
                    document.getElementById('edit_asset_uuid').value = document.getElementById('edit_asset_uuid').dataset.originalUuid;
                }
            };
        }

        document.getElementById('edit_equip_name').value = t('eam.vault_equipment.copy_name', { name: data.equip_name || '' });
        document.getElementById('edit_oem_brand').value = data.oem_brand || '';
        document.getElementById('edit_oem_model').value = data.oem_model || '';
        document.getElementById('edit_oem_serial').value = data.oem_serial || '';
        setVaultCategory(data.category || '', false);
        document.getElementById('edit_equipment_type').value = data.equipment_type || '';   /* DR-06 (d3): a copy carries the type */
        document.getElementById('edit_criticality').value = data.criticality || 'B';
        document.getElementById('edit_workshop_id').value = data.workshop_id || '';
        if (typeof filterLinesByWorkshop === 'function') filterLinesByWorkshop();
        document.getElementById('edit_line_id').value = data.line_id || '';

        document.getElementById('edit_asset_purchase_id').value = data.asset_purchase_id || '';
        document.getElementById('edit_legacy_code').value = data.legacy_code || '';
        document.getElementById('edit_po_value').value = data.po_value || '0.00';
        document.getElementById('edit_lifecycle').value = data.lifecycle_years || '10';
        document.getElementById('edit_is_active').checked = data.is_active == 1;
        document.getElementById('edit_fat').value = data.fat_date || '';
        document.getElementById('edit_sat').value = data.sat_date || '';

        document.getElementById('edit_base_voltage').value = data.base_voltage || '';
        document.getElementById('edit_base_pressure').value = data.base_pressure || '';

        document.getElementById('edit_dimensions').value = '';
        document.getElementById('edit_nominal_amps').value = '';

        if (data.technical_details) {
            try {
                let p = JSON.parse(data.technical_details);
                let cfs = [];
                if (Array.isArray(p)) {
                    cfs = p;
                } else if (p.custom_fields && Array.isArray(p.custom_fields)) {
                    cfs = p.custom_fields;
                } else if (p.custom_name) {
                    cfs = [{
                        key: p.custom_name,
                        value: p.custom_val
                    }];
                }

                cfs.forEach(cf => {
                    if (cf.key === 'Dimensions / Size') document.getElementById('edit_dimensions').value = cf.value;
                    else if (cf.key === 'Nominal Amps') document.getElementById('edit_nominal_amps').value = cf.value;
                    else addCustomField(cf.key, cf.value);
                });
            } catch (e) {}
        }

        document.getElementById('modalTitle').innerText = t('eam.vault_equipment.make_copy_title');

        const modal = document.getElementById('addModal');
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
        const content = modal.querySelector('.modal-content');
        content.style.margin = '0';
        content.style.position = 'absolute';

        let x = event.clientX;
        let y = event.clientY;

        if (x + content.offsetWidth > window.innerWidth) {
            x = window.innerWidth - content.offsetWidth - 20;
        }
        if (y + content.offsetHeight > window.innerHeight) {
            y = window.innerHeight - content.offsetHeight - 20;
        }

        content.style.left = Math.max(10, x + 15) + 'px';
        content.style.top = Math.max(10, y + 15) + 'px';
    }

    function showDuplicateInfo(event, title, kind, key) {
        const groups = (window.WCC_DUP_GROUPS || {})[kind] || {};
        const dataArray = Array.isArray(groups[key]) ? groups[key] : [];
        let html = `<p data-cn="<?= WCC_CN ?>" data-css="margin-bottom:15px; font-size:1.1em; color:var(--text-accent);"><strong>${escapeHtml(title)}</strong></p><ul data-cn="<?= WCC_CN ?>" data-css="padding-left:20px; line-height:1.6; color:var(--text-primary);">`;
        dataArray.forEach(item => {
            /* escaped (2026-09-16): name and UUID are stored text. The server escaped them into the
               onclick JSON correctly, and this function then rebuilt them into innerHTML raw - a
               stored payload in an equipment name ran when anyone clicked the duplicate marker. */
            html += `<li>ID ${escapeHtml(item.equip_id)}: <strong>${escapeHtml(item.equip_name)}</strong> (UUID: ${escapeHtml(item.asset_uuid || t('common.na'))})</li>`;
        });
        if (!dataArray.length) {
            html += `<li>${escapeHtml(t('eam.vault_equipment.dup_rows_gone'))}</li>`;
        }
        html += `</ul>`;
        document.getElementById('duplicateModalBody').innerHTML = html;
        document.getElementById('duplicateModal').style.display = 'flex';
    }

    function showTermInfo(event, term) {
        event.stopPropagation();
        const modal = document.getElementById('termInfoModal');
        const title = document.getElementById('termInfoTitle');
        const body = document.getElementById('termInfoBody');

        if (term === 'FAT') {
            title.innerText = t('eam.vault_equipment.term_fat_title');
            body.innerHTML = t('eam.vault_equipment.term_fat_body');
        } else if (term === 'SAT') {
            title.innerText = t('eam.vault_equipment.term_sat_title');
            body.innerHTML = t('eam.vault_equipment.term_sat_body');
        } else if (term === 'UUID_RULES') {
            title.innerText = t('eam.vault_equipment.term_uuid_title');
            /* the pack's own markup (strong / em) is trusted; the nonced wrappers stay here */
            body.innerHTML = '<p data-cn="<?= WCC_CN ?>" data-css="margin-top:0;">' + escapeHtml(t('eam.vault_equipment.term_uuid_intro')) + '</p>' +
                '<ul data-cn="<?= WCC_CN ?>" data-css="padding-left:20px;">' +
                '<li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;">' + t('eam.vault_equipment.term_uuid_category') + '</li>' +
                '<li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;">' + t('eam.vault_equipment.term_uuid_prefix') + '</li>' +
                '<li data-cn="<?= WCC_CN ?>" data-css="margin-bottom:8px;">' + t('eam.vault_equipment.term_uuid_serial') + '</li>' +
                '<li>' + t('eam.vault_equipment.term_uuid_random') + '</li>' +
                '</ul>' +
                '<p data-cn="<?= WCC_CN ?>" data-css="margin-bottom:0; font-size:0.9em; background:rgba(0,0,0,0.1); padding:10px; border-radius:5px;">' + t('eam.vault_equipment.term_uuid_example') + '</p>';
        }

        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }

        modal.style.display = 'flex';
    }

    const bomData = <?= json_encode($boms_by_equip, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function openBOMModal(event, equipId, equipName) {
        document.getElementById('bom_equip_id').value = equipId;
        document.getElementById('bomModalTitle').innerText = t('eam.vault_equipment.manage_bom_for', { name: equipName });

        let tbody = document.getElementById('bomTableBody');
        tbody.innerHTML = '';

        if (bomData[equipId] && bomData[equipId].length > 0) {
            bomData[equipId].forEach(bom => {
                let row = `<tr>
                        <td>${escapeHtml(bom.internal_code)}</td>
                        <td>${escapeHtml(bom.part_name)}</td>
                        <td>${escapeHtml(bom.quantity)}</td>
                        <td><a href="?delete_bom_id=${encodeURIComponent(bom.bom_id)}&csrf=<?= wcc_csrf_token() ?>" class="pill-btn pill-danger pill-sm">${escapeHtml(t('common.remove'))}</a></td>
                    </tr>`;
                tbody.innerHTML += row;
            });
        } else {
            tbody.innerHTML = '<tr><td colspan="4" data-cn="<?= WCC_CN ?>" data-css="text-align:center;">' + escapeHtml(t('eam.vault_equipment.no_bom_parts')) + '</td></tr>';
        }
        document.getElementById('bomModal').style.display = 'flex';
    }

    // search match count init — show total on load
    (function() {
        function wccInitSearchMatchCount() {
            if (typeof filterTable === 'function') filterTable();
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', wccInitSearchMatchCount);
        } else {
            wccInitSearchMatchCount();
        }
    })();
</script>
<?php include __DIR__ . '/../nav.php'; ?>
<?php require_once __DIR__ . '/../rbac.php'; ?>
<main class="dashboard-container">
    <div class="page-header">
        <h2>🔒 <?= __e('equip.vault_title') ?></h2>
        <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
            <?php if (wcc_admin_panel_opens()): ?>
                <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
            <?php endif; ?>
            <div id="searchWrapper">
                <div class="search-container" id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" draggable="true" data-on-dragstart="dragSearch(event)">
                    <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                    <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;" data-on-keyup="handleSearchInput(event)" data-on-dblclick="resetSearchPosition()" placeholder="<?= __e('search.placeholder_vault') ?>">
                    <span id="lockTokenBtn" data-cn="<?= WCC_CN ?>" data-on-click="lockToken()" data-css="display:none; position:absolute; right:10px; top:50%; transform:translateY(-50%); cursor:pointer; font-size:1.1em; transition: transform 0.2s;" title="<?= __e('search.lock_token') ?>" data-on-mouseover="this.style.transform='translateY(-50%) scale(1.2)'" data-on-mouseout="this.style.transform='translateY(-50%) scale(1)'">🔒</span>
                </div>
            </div>
            <button class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="document.getElementById('uuidConfigModal').style.display='flex'">⚙️ <?= __e('eam.vault_equipment.uuid_configurator') ?></button>
            <button class="pill-btn pill-info" id="printLabelsBtn" disabled data-cn="<?= WCC_CN ?>" data-css="opacity:0.5; white-space:nowrap;" data-on-click="printSelectedLabels()">🏷️ <?= __('eam.vault_equipment.print_labels_n', ['n' => '<span id="labelSelCount">0</span>']) ?></button>
            <button class="pill-btn" title="<?= __e('eam.vault_equipment.label_printer_setup') ?>" aria-label="<?= __e('eam.vault_equipment.label_and_printer_setup') ?>" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="openLabelSetup()">🖨️</button>
            <button type="button" class="pill-btn pill-info" id="equipExportBtn" data-table="vaultTable" data-page="vault" data-csrf="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" title="<?= __e('eam.equipment_export.hint') ?>" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="wccEquipmentExport(this)">⬇️ <?= __e('eam.equipment_export.button') ?></button>
            <button class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="openAddModal()">+ <?= __e('eam.vault_equipment.add_equipment') ?></button>
            <?php if (can('manage_inventory_checks')): ?>
                <a href="/_mgmt/inventory_checks.php" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">🔍 <?= __e('invc.vault.link') ?></a>
            <?php endif; ?>
        </div>
    </div>
    <div id="vaultApp">
        <div class="candy-filters">
            <div class="candy-dropdown" id="dropdownPlant">
                <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuPlant')"><?= __e('filter.chip_all', ['name' => __('filter.workshop')]) ?> ▾</button>
                <div class="candy-dropdown-menu" id="menuPlant">
                    <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_workshop') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuPlant', this.value)" data-on-click="event.stopPropagation()">
                    <div class="candy-options">
                        <?php foreach ($filterPlants as $p): ?>
                            <label class="candy-dropdown-item">
                                <input type="checkbox" value="<?= htmlspecialchars($p) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Workshop', 'menuPlant')">
                                <?= htmlspecialchars($p) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="candy-dropdown" id="dropdownLine">
                <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuLine')"><?= __e('filter.chip_all', ['name' => __('filter.line')]) ?> ▾</button>
                <div class="candy-dropdown-menu" id="menuLine">
                    <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_line') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuLine', this.value)" data-on-click="event.stopPropagation()">
                    <div class="candy-options">
                        <?php foreach ($filterLinesData as $l => $w): ?>
                            <label class="candy-dropdown-item line-item" data-plant="<?= htmlspecialchars($w) ?>">
                                <input type="checkbox" value="<?= htmlspecialchars($l) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Line', 'menuLine')">
                                <?= htmlspecialchars($l) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="candy-dropdown" id="dropdownCategory">
                <button class="candy-btn" data-cn="<?= WCC_CN ?>" data-on-click="toggleCandyMenu('menuCategory')"><?= __e('filter.chip_all', ['name' => __('filter.category')]) ?> ▾</button>
                <div class="candy-dropdown-menu" id="menuCategory">
                    <input type="text" class="candy-search" placeholder="<?= __e('eam.vault_equipment.search_category') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterCandyOptions('menuCategory', this.value)" data-on-click="event.stopPropagation()">
                    <div class="candy-options">
                        <?php foreach ($filterCategories as $c): ?>
                            <label class="candy-dropdown-item">
                                <input type="checkbox" value="<?= htmlspecialchars($c) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateCandyFilter('Category', 'menuCategory')">
                                <?= htmlspecialchars($c) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <button type="button" class="candy-btn" id="vaultClearFilters" title="<?= __e('eam.vault_equipment.clear_filters_title') ?>" data-cn="<?= WCC_CN ?>" data-on-click="vaultViewClear()">✖ <?= __e('eam.vault_equipment.clear_filters') ?></button>
        </div>

        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
        <?= wcc_pager_html($pg, $totalItems, 'assets') ?>
        <table class="data-table" id="vaultTable" data-cn="<?= WCC_CN ?>" data-css="table-layout: fixed; width: 100%;">
            <colgroup>
                <col data-cn="<?= WCC_CN ?>" data-css="width: 40px;"> <!-- Checkbox -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: 180px;"> <!-- UUID -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: auto;"> <!-- Name -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: 200px;"> <!-- Category -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: 180px;"> <!-- Criticality -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: 120px;"> <!-- Active -->
                <col data-cn="<?= WCC_CN ?>" data-css="width: 300px;"> <!-- Actions -->
            </colgroup>
            <thead>
                <tr>
                    <th data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><input type="checkbox" id="labelSelectAll" title="<?= __e('eam.vault_equipment.select_all_visible') ?>" data-cn="<?= WCC_CN ?>" data-on-click="toggleSelectAllLabels(this)" data-css="width:16px; height:16px; cursor:pointer;"></th>
                    <th data-field="uuid">UUID</th>
                    <th data-field="name"><?= __e('eam.vault_equipment.name') ?></th>
                    <th data-field="category"><?= __e('eam.vault_equipment.category') ?></th>
                    <th data-field="criticality"><?= __e('eam.vault_equipment.criticality') ?></th>
                    <th data-field="active"><?= __e('eam.vault_equipment.active') ?></th>
                    <th><?= __e('eam.vault_equipment.actions') ?></th>
                </tr>
                <tr class="filter-row">
                    <th></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('eam.vault_equipment.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('eam.vault_equipment.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th>
                        <select class="col-filter" data-col="3" aria-label="<?= __e('a11y.filter_by', ['column' => __('eam.vault_equipment.category')]) ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                            <option value=""><?= __e('eam.vault_equipment.all_categories') ?></option>
                            <?php foreach ($filterCategories as $c): ?>
                                <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars($c) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </th>
                    <th>
                        <select class="col-filter" data-col="4" aria-label="<?= __e('a11y.filter_by', ['column' => __('eam.vault_equipment.criticality')]) ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                            <option value=""><?= __e('eam.vault_equipment.all_criticalities') ?></option>
                            <option value="CLASS A"><?= __e('eam.vault_equipment.class_a_critical') ?></option>
                            <option value="CLASS B"><?= __e('eam.vault_equipment.class_b_important') ?></option>
                            <option value="CLASS C"><?= __e('eam.vault_equipment.class_c_standard') ?></option>
                        </select>
                    </th>
                    <th>
                        <select class="col-filter" data-col="5" aria-label="<?= __e('a11y.filter_by', ['column' => __('eam.vault_equipment.active')]) ?>" data-cn="<?= WCC_CN ?>" data-on-change="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);">
                            <option value=""><?= __e('eam.vault_equipment.all') ?></option>
                            <option value="YES"><?= __e('eam.vault_equipment.online') ?></option>
                            <option value="NO"><?= __e('eam.vault_equipment.offline') ?></option>
                        </select>
                    </th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $i):
                    $cid = $i['equip_id'];
                    $tech_details = json_decode($i['technical_details'] ?? '{}', true);

                    // Robust parsing for PHP array vs object
                    $custom_fields = [];
                    if (isset($tech_details['custom_fields']) && is_array($tech_details['custom_fields'])) {
                        $custom_fields = $tech_details['custom_fields'];
                    } elseif (is_array($tech_details) && isset($tech_details[0])) {
                        $custom_fields = $tech_details; // Legacy array format
                    } elseif (isset($tech_details['custom_name'])) {
                        $custom_fields[] = ['key' => $tech_details['custom_name'], 'value' => $tech_details['custom_val']];
                    }
                    // Criticality A/B/C -> the design system's real badge classes, computed
                    // once and used for both the table cell and the detail panel below.
                    $crit = strtoupper($i['criticality'] ?? 'B');
                    $critMap = [
                        'A' => [__('eam.vault_equipment.crit_critical'), 'badge-critical'],
                        'B' => [__('eam.vault_equipment.crit_important'), 'badge-crit-b'],
                        'C' => [__('eam.vault_equipment.crit_standard'), 'badge-crit-c'],
                    ];
                    [$critLabel, $critClass] = $critMap[$crit] ?? [__('eam.vault_equipment.crit_unrated'), 'badge-normal'];

                    $dup_name_list = [];
                    $dup_uuid_list = [];
                    if (!empty($i['equip_name']) && count($dup_name_map[$i['equip_name']] ?? []) > 1) {
                        $dup_name_list = $dup_name_map[$i['equip_name']] ?? [];
                    }
                    if (!empty($i['asset_uuid']) && count($dup_uuid_map[$i['asset_uuid']] ?? []) > 1) {
                        $dup_uuid_list = $dup_uuid_map[$i['asset_uuid']] ?? [];
                    }
                    $is_dup = (!empty($dup_name_list) || !empty($dup_uuid_list));
                    $dupClass = $is_dup ? ' duplicate-row ' : '';
                    $seek = wcc_equipment_cell_texts($i, 'vault');   /* what the filters compare, here and in the Excel export */
                ?>
                    <tr class="parent-row <?= htmlspecialchars((string)($dupClass), ENT_QUOTES, 'UTF-8') ?>" data-id="<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>" data-plant="<?= htmlspecialchars($i['plant_name'] ?? '') ?>" data-line="<?= htmlspecialchars($i['line_name'] ?? '') ?>" data-cat="<?= htmlspecialchars($i['category'] ?? '') ?>">
                        <td data-cn="<?= WCC_CN ?>" data-css="text-align:center;" data-on-click="event.stopPropagation();">
                            <input type="checkbox" class="label-select" value="<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= __e('a11y.select_for_labels', ['name' => (string)($i['equip_name'] ?? '')]) ?>" data-cn="<?= WCC_CN ?>" data-on-change="updateLabelSelection()" data-css="width:16px; height:16px; cursor:pointer;">
                        </td>
                        <td data-search="<?= htmlspecialchars((string)$seek['uuid'], ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 0.8em; color: var(--text-secondary);">
                            <span class="row-arrow">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="9 18 15 12 9 6"></polyline>
                                </svg>
                            </span>
                            <?= htmlspecialchars($i['asset_uuid'] ?? '') ?>
                            <?php if (!empty($dup_uuid_list)): ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="cursor:pointer; font-size:1.2em;" title="<?= __e('eam.vault_equipment.duplicate_uuid') ?>" data-on-click="event.stopPropagation(); showDuplicateInfo(event, <?= __jsa('eam.vault_equipment.duplicate_uuid_conflict') ?>, 'uuid', <?= htmlspecialchars(json_encode((string)($i['asset_uuid'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)">⚠️</span>
                            <?php endif; ?>
                        </td>
                        <td data-search="<?= htmlspecialchars((string)$seek['name'], ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent);">
                            <?= htmlspecialchars((string)$i['equip_name']) ?>
                            <?php if (!empty($dup_name_list)): ?>
                                <span data-cn="<?= WCC_CN ?>" data-css="cursor:pointer; font-size:1.2em;" title="<?= __e('eam.vault_equipment.duplicate_name') ?>" data-on-click="event.stopPropagation(); showDuplicateInfo(event, <?= __jsa('eam.vault_equipment.duplicate_name_conflict') ?>, 'name', <?= htmlspecialchars(json_encode((string)($i['equip_name'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>)">⚠️</span>
                            <?php endif; ?>
                        </td>
                        <td data-search="<?= htmlspecialchars((string)$seek['category'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(!empty($i['category']) ? $i['category'] : __('common.na')) ?></td>
                        <td data-search="<?= htmlspecialchars((string)$seek['criticality'], ENT_QUOTES, 'UTF-8') ?>">
                            <span class="<?= htmlspecialchars((string)($critClass), ENT_QUOTES, 'UTF-8') ?> prio-badge" title="<?= __e('eam.vault_equipment.criticality_is', ['label' => $critLabel]) ?>"><?= __e('eam.vault_equipment.class_badge', ['c' => $crit]) ?></span>
                        </td>
                        <td data-search="<?= htmlspecialchars((string)$seek['active'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= $i['is_active'] ? '🟢 ' . __e('common.yes') : '🔴 ' . __e('common.no') ?>
                        </td>
                        <td>
                            <?php $jsonData = htmlspecialchars(json_encode($i), ENT_QUOTES, 'UTF-8'); ?>
                            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openBOMModal(event, <?= $cid ?>, <?= wcc_jsa($i['equip_name']) ?>)" class="pill-btn pill-info pill-sm" data-css="margin-right: 5px;"><?= __e('eam.vault_equipment.manage_bom') ?></button>
                            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openEditModal(event, <?= $jsonData ?>)" class="pill-btn pill-warning pill-sm" data-css="margin-right: 5px;"><?= __e('eam.vault_equipment.configure') ?></button>
                            <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); printLabels([<?= $cid ?>]);" class="pill-btn pill-info pill-sm" title="<?= __e('eam.vault_equipment.print_this_equipment_s_label') ?>" data-css="margin-right: 5px;">🏷️</button>
                            <a href="#" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= wcc_jsa(trim(__('eam.vault_equipment.confirm_delete') . ' ' . $i['slot_warn_free'] . ' ' . $i['pm_open_warn'])) ?>,'setup_vault_equipment.php?delete_id=<?= urlencode((string)$i['equip_id']) ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('eam.vault_equipment.delete_equipment') ?>); return false;" class="pill-btn pill-danger pill-sm"><?= __e('common.delete') ?></a>
                        </td>
                    </tr>
                    <tr class="child-row <?= htmlspecialchars((string)($dupClass), ENT_QUOTES, 'UTF-8') ?>" id="acc-<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>">
                        <td colspan="12">
                            <div data-cn="<?= WCC_CN ?>" data-css="text-align:right; margin: 15px 15px 15px 0;">
                                <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="copyEquipment(event, <?= htmlspecialchars(json_encode($i), ENT_QUOTES, 'UTF-8') ?>)" class="pill-btn pill-warning">📄 <?= __e('eam.vault_equipment.make_copy') ?></button>
                            </div>
                            <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">
                                <div class="layer-panel">
                                    <h4><?= __e('eam.vault_equipment.identity_context') ?></h4>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.criticality') ?>:</strong> <span><span class="<?= htmlspecialchars((string)($critClass), ENT_QUOTES, 'UTF-8') ?> prio-badge"><?= __e('eam.vault_equipment.class_badge', ['c' => $crit]) ?></span> <?= htmlspecialchars((string)($critLabel), ENT_QUOTES, 'UTF-8') ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_brand') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_brand']) ? $i['oem_brand'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_model') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_model']) ? $i['oem_model'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.oem_serial') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_serial']) ? $i['oem_serial'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.plant_location') ?>:</strong> <span><?= htmlspecialchars(!empty($i['plant_name']) ? $i['plant_name'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.building_no_short') ?>:</strong> <span><?= htmlspecialchars(!empty($i['building_nr']) ? $i['building_nr'] : __('common.na')) ?></span></div>
                                </div>
                                <div class="layer-panel">
                                    <h4><?= __e('eam.vault_equipment.lifecycle_finance') ?></h4>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.asset_purchase_id_po') ?>:</strong> <span><?= htmlspecialchars(!empty($i['asset_purchase_id']) ? $i['asset_purchase_id'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.legacy_code') ?>:</strong> <span><?= htmlspecialchars(!empty($i['legacy_code']) ? $i['legacy_code'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.purchase_order_value_short') ?>:</strong> <span><?= htmlspecialchars(wcc_fx_money((float)($i['po_value'] ?? 0), $plant_currency)) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.lifecycle_horizon') ?>:</strong> <span><?= __e('eam.vault_equipment.n_years', ['n' => !empty($i['lifecycle_years']) ? $i['lifecycle_years'] : '10']) ?></span></div>
                                    <?php
                                    $fat_display = !empty($tech_details['fat_na']) ? '<span data-cn="' . WCC_CN . '" data-css="text-decoration:line-through; color:var(--text-muted);">' . __e('common.na') . '</span>' : htmlspecialchars(!empty($i['fat_date']) ? $i['fat_date'] : __('common.pending'));
                                    $sat_display = !empty($tech_details['sat_na']) ? '<span data-cn="' . WCC_CN . '" data-css="text-decoration:line-through; color:var(--text-muted);">' . __e('common.na') . '</span>' : htmlspecialchars(!empty($i['sat_date']) ? $i['sat_date'] : __('common.pending'));
                                    ?>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.fat_signoff') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center;"><button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); showTermInfo(event, 'FAT')" title="<?= __e('eam.vault_equipment.what_is_fat') ?>" aria-label="<?= __e('eam.vault_equipment.what_is_fat') ?>" data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1; border:1px solid var(--text-accent); background:transparent; color:var(--text-accent); font-size:12px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; margin:0 6px 0 0 !important;">?</button> <?= $fat_display ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.sat_signoff') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center;"><button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); showTermInfo(event, 'SAT')" title="<?= __e('eam.vault_equipment.what_is_sat') ?>" aria-label="<?= __e('eam.vault_equipment.what_is_sat') ?>" data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1; border:1px solid var(--text-accent); background:transparent; color:var(--text-accent); font-size:12px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; margin:0 6px 0 0 !important;">?</button> <?= $sat_display ?></span></div>
                                    <?php if (!empty($tech_details['remarks'])): ?>
                                        <div class="data-pair" data-cn="<?= WCC_CN ?>" data-css="grid-column: 1 / -1; margin-top:10px;"><strong><?= __e('eam.vault_equipment.remarks') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="display:block; white-space:pre-wrap; margin-top:5px; color:var(--text-secondary); background:var(--surface-1); padding:10px; border-radius:6px;"><?= htmlspecialchars((string)$tech_details['remarks']) ?></span></div>
                                    <?php endif; ?>
                                </div>
                                <div class="layer-panel">
                                    <h4><?= __e('eam.vault_equipment.ops_parameters') ?></h4>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.voltage') ?>:</strong> <span><?= htmlspecialchars(!empty($i['base_voltage']) ? $i['base_voltage'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.pneumatic_pressure_short') ?>:</strong> <span><?= htmlspecialchars(!empty($i['base_pressure']) ? $i['base_pressure'] : __('common.na')) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.pm_schedules_2') ?>:</strong> <span>
                                            <?php
                                            $pms = $pm_schedules_map[$i['equip_id']] ?? [];
                                            if (empty($pms)) {
                                                echo __e('common.none');
                                            } else {
                                                $lvl_strs = [];
                                                foreach ($pms as $lvl) {
                                                    $lvl_strs[] = htmlspecialchars((string)$lvl['title']) . " (" . __e('common.n_days_short', ['n' => $lvl['frequency_days']]) . "): " . htmlspecialchars($lvl['checklist_title'] ?? __('eam.vault_equipment.no_checklist'));
                                                }
                                                echo implode(' | ', $lvl_strs);
                                            }
                                            ?>
                                        </span></div>
                                    <?php
                                    $dim = __('common.na');
                                    $amps = __('common.na');
                                    $other_cfs = [];
                                    foreach ($custom_fields as $cf) {
                                        if ($cf['key'] === 'Dimensions / Size') $dim = $cf['value'];
                                        else if ($cf['key'] === 'Nominal Amps') $amps = $cf['value'];
                                        else if (!empty($cf['key'])) $other_cfs[] = $cf;
                                    }
                                    ?>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.consumption_amps') ?>:</strong> <span><?= htmlspecialchars($amps) ?></span></div>
                                    <div class="data-pair"><strong><?= __e('eam.vault_equipment.dimensions_size_short') ?>:</strong> <span><?= htmlspecialchars($dim) ?></span></div>
                                    <?php foreach ($other_cfs as $cf): ?>
                                        <div class="data-pair"><strong><?= htmlspecialchars((string)$cf['key']) ?>:</strong> <span><?= htmlspecialchars((string)$cf['value']) ?></span></div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- Duplicate Info Modal -->
    <script nonce="<?= WCC_CN ?>">
      /* G37: every duplicate group on this page, once. Keys are stored equipment text, so this is
         written with the HEX flags and read as data - never interpolated into HTML. */
      window.WCC_DUP_GROUPS = <?= json_encode($dup_groups, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <div id="duplicateModal" class="modal" data-cn="<?= WCC_CN ?>" data-on-click="if(event.target==this) this.style.display='none'">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 20px; box-shadow: 0 10px 30px rgba(0,0,0,0.6); max-width: 500px; margin:0;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('duplicateModal').style.display='none'">&times;</span>
            <h3 data-cn="<?= WCC_CN ?>" data-css="color:#ef4444; margin-top:0; border-bottom:1px solid var(--panel-border); padding-bottom:10px;">⚠️ <?= __e('eam.vault_equipment.duplicate_conflict') ?></h3>
            <div id="duplicateModalBody"></div>
        </div>
    </div>

    <!-- Terminology Info Modal -->
    <div id="termInfoModal" class="modal" data-cn="<?= WCC_CN ?>" data-on-click="if(event.target==this) this.style.display='none'">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 25px; box-shadow: 0 10px 30px rgba(0,0,0,0.6); width: 350px !important; min-height: 250px; margin:0;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('termInfoModal').style.display='none'">&times;</span>
            <h3 id="termInfoTitle" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-top:0; border-bottom:1px solid var(--panel-border); padding-bottom:10px;"><?= __e('common.info') ?></h3>
            <div id="termInfoBody" data-cn="<?= WCC_CN ?>" data-css="line-height:1.5; color:var(--text-primary);"></div>
        </div>
    </div>

    <!-- Configuration Modal -->
    <div id="addModal" class="modal" data-cn="<?= WCC_CN ?>" data-on-click="if(event.target==this) this.style.display='none'">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5);">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addModal').style.display='none'">&times;</span>
            <h2 id="modalTitle"><?= __e('eam.vault_equipment.register_equipment') ?></h2>
            <form method="POST" id="equipForm">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="equip_id" id="edit_equip_id">

                <div class="vault-grid">
                    <div class="layer-box">
                        <h4><?= __e('eam.vault_equipment.layer_1_identity_context') ?></h4>
                        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center;">
                            <span><?= __e('eam.vault_equipment.asset_uuid') ?></span>
                            <span data-cn="<?= WCC_CN ?>" data-css="font-weight:normal; font-size:0.9em; cursor:pointer;">
                                <input type="checkbox" id="edit_uuid_autogen" data-cn="<?= WCC_CN ?>" data-css="margin:0 4px 0 0;" data-on-change="document.getElementById('edit_asset_uuid').readOnly = this.checked; if(this.checked) document.getElementById('edit_asset_uuid').value = '';"> <?= __e('eam.vault_equipment.auto_generate') ?>
                            </span>
                        </label>
                        <input type="text" name="asset_uuid" id="edit_asset_uuid" placeholder="<?= __e('eam.vault_equipment.leave_blank_to_auto_generate') ?>">
                        <label><?= __e('eam.vault_equipment.equipment_name') ?></label>
                        <input type="text" name="equip_name" id="edit_equip_name" required>
                        <label><?= __e('eam.vault_equipment.oem_brand') ?></label>
                        <input type="text" name="oem_brand" id="edit_oem_brand">
                        <label><?= __e('eam.vault_equipment.oem_model') ?></label>
                        <input type="text" name="oem_model" id="edit_oem_model">
                        <label><?= __e('eam.vault_equipment.oem_serial_number') ?></label>
                        <input type="text" name="oem_serial" id="edit_oem_serial">
                        <label for="edit_category"><?= __e('eam.vault_equipment.category') ?></label>
                        <select name="category" id="edit_category" data-wcc-combo>
                            <option value=""><?= __e('eam.categories.none') ?></option>
                            <?php foreach ($categoryChoices as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                        </select>
                        <input type="hidden" name="category_was" id="edit_category_was">
                        <span class="wcc-combo-hint"><?php if (can('manage_equipment_categories')): ?><a href="/_eam/equipment_categories.php"><?= __e('eam.categories.manage_link') ?></a><?php else: ?><?= __e('eam.categories.ask_manager') ?><?php endif; ?></span>
                        <label for="edit_equipment_type"><?= __e('eam.vault_equipment.equipment_type') ?></label>
                        <input type="text" name="equipment_type" id="edit_equipment_type" list="equip_type_list" maxlength="100" autocomplete="off">
                        <datalist id="equip_type_list">
                            <?php foreach ($typeChoices as $tc): ?><option value="<?= htmlspecialchars((string)$tc, ENT_QUOTES, 'UTF-8') ?>"></option><?php endforeach; ?>
                        </datalist>
                        <label><?= __e('eam.vault_equipment.building_no') ?></label>
                        <input type="text" name="building_nr" id="edit_building_nr" placeholder="<?= __e('eam.vault_equipment.e_g_building_1') ?>">
                        <label><?= __e('eam.vault_equipment.criticality_ranking') ?></label>
                        <select name="criticality" id="edit_criticality">
                            <option value="A"><?= __e('eam.vault_equipment.class_a_high') ?></option>
                            <option value="B" selected><?= __e('eam.vault_equipment.class_b_normal') ?></option>
                            <option value="C"><?= __e('eam.vault_equipment.class_c_low') ?></option>
                        </select>
                        <label><?= __e('eam.vault_equipment.workshop') ?></label>
                        <select name="workshop_id" id="edit_workshop_id" data-cn="<?= WCC_CN ?>" data-on-change="if(typeof filterLinesByWorkshop === 'function') filterLinesByWorkshop()">
                            <option value=""><?= __e('eam.vault_equipment.unassigned') ?></option>
                            <?php foreach ($workshops as $w): ?>
                                <option value="<?= htmlspecialchars((string)($w['workshop_id']), ENT_QUOTES, 'UTF-8') ?>"><?= $w['workshop_code'] ? $w['workshop_code'] . ' - ' : '' ?><?= htmlspecialchars((string)$w['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label><?= __e('eam.vault_equipment.production_line') ?></label>
                        <select name="line_id" id="edit_line_id">
                            <option value=""><?= __e('eam.vault_equipment.unassigned') ?></option>
                            <?php foreach ($production_lines as $l): ?>
                                <option value="<?= htmlspecialchars((string)($l['line_id']), ENT_QUOTES, 'UTF-8') ?>" data-workshop="<?= htmlspecialchars((string)$l['workshop_id']) ?>"><?= htmlspecialchars((string)$l['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div id="edit_slot_warn" class="vault-slot-warn" role="alert" hidden>
                            <p id="edit_slot_warn_text"></p>
                            <label class="vault-slot-ack"><input type="checkbox" name="slot_ack" value="1" id="edit_slot_ack" disabled> <?= __e('eam.vault_equipment.slot_ack') ?></label>
                        </div>
                    </div>

                    <div class="layer-box">
                        <h4><?= __e('eam.vault_equipment.layer_2_lifecycle_finance') ?></h4>
                        <label><?= __e('eam.vault_equipment.asset_purchase_id_po_number') ?></label>
                        <input type="text" name="asset_purchase_id" id="edit_asset_purchase_id" placeholder="<?= __e('eam.vault_equipment.e_g_po_2026_x80') ?>">
                        <label><?= __e('eam.vault_equipment.legacy_code') ?></label>
                        <input type="text" name="legacy_code" id="edit_legacy_code" placeholder="<?= __e('common.example', ['value' => '222000243G']) ?>">
                        <label><?= __e('eam.vault_equipment.purchase_order_value', ['currency' => $plant_currency]) ?></label>
                        <input type="number" step="0.01" name="po_value" id="edit_po_value">
                        <label><?= __e('eam.vault_equipment.lifecycle_horizon_years') ?></label>
                        <input type="number" name="lifecycle_years" id="edit_lifecycle">
                        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between;">
                            <span><?= __e('eam.vault_equipment.fat_signoff_date') ?> <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); showTermInfo(event, 'FAT')" title="<?= __e('eam.vault_equipment.what_is_fat') ?>" aria-label="<?= __e('eam.vault_equipment.what_is_fat') ?>" data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1; border:1px solid var(--text-accent); background:transparent; color:var(--text-accent); font-size:12px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; margin:0 0 0 6px !important;">?</button></span>
                            <label data-cn="<?= WCC_CN ?>" data-css="font-weight:normal; font-size:0.9em; display:flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="fat_na" id="edit_fat_na" value="1" data-cn="<?= WCC_CN ?>" data-on-change="document.getElementById('edit_fat').style.textDecoration = this.checked ? 'line-through' : 'none'; document.getElementById('edit_fat').disabled = this.checked;"> <?= __e('common.na') ?></label>
                        </label>
                        <input type="date" name="fat_date" id="edit_fat">

                        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; justify-content:space-between;">
                            <span><?= __e('eam.vault_equipment.sat_signoff_date') ?> <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); showTermInfo(event, 'SAT')" title="<?= __e('eam.vault_equipment.what_is_sat') ?>" aria-label="<?= __e('eam.vault_equipment.what_is_sat') ?>" data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1; border:1px solid var(--text-accent); background:transparent; color:var(--text-accent); font-size:12px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; margin:0 0 0 6px !important;">?</button></span>
                            <label data-cn="<?= WCC_CN ?>" data-css="font-weight:normal; font-size:0.9em; display:flex; align-items:center; gap:4px; margin:0;"><input type="checkbox" name="sat_na" id="edit_sat_na" value="1" data-cn="<?= WCC_CN ?>" data-on-change="document.getElementById('edit_sat').style.textDecoration = this.checked ? 'line-through' : 'none'; document.getElementById('edit_sat').disabled = this.checked;"> <?= __e('common.na') ?></label>
                        </label>
                        <input type="date" name="sat_date" id="edit_sat">

                        <label><?= __e('eam.vault_equipment.remarks') ?></label>
                        <textarea name="remarks" id="edit_remarks" rows="3" placeholder="<?= __e('eam.vault_equipment.additional_notes') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%; border:1px solid var(--panel-border); border-radius:var(--radius-sm); padding:8px; background:var(--surface-1); color:var(--text-primary); margin-bottom:15px; font-family:inherit; resize:vertical;"></textarea>
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
                            <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; cursor:pointer;">
                                <input type="checkbox" name="is_active" id="edit_is_active" value="1" data-cn="<?= WCC_CN ?>" data-css="width:20px !important; margin:0 10px 0 0 !important; display:inline-block !important;">
                                <span><?= __e('eam.vault_equipment.active_production_ready') ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="layer-box">
                        <h4><?= __e('eam.vault_equipment.layer_3_ops_parameters') ?></h4>
                        <label><?= __e('eam.vault_equipment.voltage') ?></label>
                        <input type="text" name="base_voltage" id="edit_base_voltage" placeholder="<?= __e('eam.vault_equipment.e_g_240v_480v_3') ?>">
                        <label><?= __e('eam.vault_equipment.pneumatic_pressure') ?></label>
                        <input type="text" name="base_pressure" id="edit_base_pressure" placeholder="<?= __e('eam.vault_equipment.e_g_yes_120_psi') ?>">
                        <label><?= __e('eam.vault_equipment.nominal_consumption_amps') ?></label>
                        <input type="text" name="nominal_amps" id="edit_nominal_amps" placeholder="<?= __e('common.example', ['value' => '15A']) ?>">
                        <label><?= __e('eam.vault_equipment.dimensions_size') ?></label>
                        <input type="text" name="dimensions" id="edit_dimensions" placeholder="<?= __e('common.example', ['value' => '2m x 3m x 2m']) ?>">

                        <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px; margin-bottom: 15px;">
                            <label><?= __e('eam.vault_equipment.pm_schedules_2') ?></label>
                            <button type="button" class="pill-btn pill-secondary pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="openPMSchedules(event)">⚙️ <?= __e('eam.vault_equipment.manage_pm_schedules') ?></button>
                        </div>

                        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap: 8px;">
                            <?= __e('eam.vault_equipment.label_generator') ?>
                            <select id="labelSymbology" data-cn="<?= WCC_CN ?>" data-on-change="saveLabelSymbology(this.value)" title="<?= __e('eam.vault_equipment.code_type_printed_on_labels') ?>" data-css="margin-left:auto; width:auto; padding:4px 8px;">
                                <option value="qrcode" <?= ($label_cfg['equip_label_symbology'] ?? 'qrcode') === 'qrcode' ? 'selected' : '' ?>><?= __e('equip.qr_code') ?></option>
                                <option value="datamatrix" <?= ($label_cfg['equip_label_symbology'] ?? '') === 'datamatrix' ? 'selected' : '' ?>><?= __e('equip.datamatrix') ?></option>
                            </select>
                            <span data-cn="<?= WCC_CN ?>" data-css="cursor: pointer; font-size: 1.2em;" title="<?= __e('eam.vault_equipment.preview_label_code') ?>" data-on-click="openBarcodePreview()">🔲</span>
                        </label>
                        <div data-cn="<?= WCC_CN ?>" data-css="margin-top:20px; border-top:1px solid var(--panel-border); padding-top:10px;">
                            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                                <label data-cn="<?= WCC_CN ?>" data-css="color: var(--text-accent); margin:0;"><?= __e('eam.vault_equipment.expandable_parameters') ?></label>
                                <button type="button" class="pill-btn pill-warning pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="addCustomField()">+ <?= __e('eam.vault_equipment.add_parameter') ?></button>
                            </div>
                            <div id="custom_fields_container"></div>
                        </div>
                    </div>
                </div>
                <button type="submit" class="pill-btn pill-success pill-block">💾 <?= __e('eam.vault_equipment.save_equipment_configuration') ?></button>
            </form>
        </div>
    </div>

    <!-- BOM Modal -->
    <div id="bomModal" class="modal" data-cn="<?= WCC_CN ?>" data-on-click="if(event.target==this) this.style.display='none'">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 700px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('bomModal').style.display='none'">&times;</span>
            <h2 id="bomModalTitle"><?= __e('eam.vault_equipment.manage_bom') ?></h2>

            <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:20px;">
                <thead>
                    <tr>
                        <th><?= __e('eam.vault_equipment.part_sku') ?></th>
                        <th><?= __e('eam.vault_equipment.part_name') ?></th>
                        <th><?= __e('eam.vault_equipment.quantity') ?></th>
                        <th><?= __e('eam.vault_equipment.action') ?></th>
                    </tr>
                </thead>
                <tbody id="bomTableBody">
                </tbody>
            </table>

            <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-top:30px; border-top:1px solid var(--panel-border); padding-top:15px;"><?= __e('eam.vault_equipment.add_part_to_bom') ?></h4>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add_bom">
                <input type="hidden" name="bom_equip_id" id="bom_equip_id">

                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns: 2fr 1fr; gap:15px; align-items:end;">
                    <div>
                        <label><?= __e('eam.vault_equipment.select_part') ?></label>
                        <select name="part_id" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                            <?php foreach ($all_parts as $p): ?>
                                <option value="<?= htmlspecialchars((string)($p['part_id']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$p['part_name']) ?> (<?= htmlspecialchars((string)$p['internal_code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.quantity_per_machine') ?></label>
                        <input type="number" name="quantity" value="1" min="1" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                </div>
                <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">+ <?= __e('eam.vault_equipment.add_part_to_bom') ?></button>
            </form>
        </div>
    </div>

    <!-- UUID Configurator Modal -->
    <div id="uuidConfigModal" class="modal">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 800px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('uuidConfigModal').style.display='none'">&times;</span>
            <h2 data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center;">
                ⚙️ <?= __e('eam.vault_equipment.uuid_generation_rules') ?>
                <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); showTermInfo(event, 'UUID_RULES')" title="<?= __e('eam.vault_equipment.how_do_uuid_generation_rules') ?>" aria-label="<?= __e('eam.vault_equipment.how_do_uuid_generation_rules') ?>" data-css="width:20px; height:20px; padding:0; border-radius:50%; cursor:pointer; line-height:1; border:1px solid var(--text-accent); background:transparent; color:var(--text-accent); font-size:14px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; vertical-align:middle; margin:0 0 0 8px !important;">?</button>
            </h2>

            <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none; margin-top:0; padding-top:0;">
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom: 20px;"><?= __e('eam.vault_equipment.define_uuid_templates') ?></p>

                <form method="POST" data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.1); padding: 15px; border-radius: 8px; border: 1px solid var(--panel-border);">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">   <?php /* missing until 2026-10-15: every rule was refused (403) by the page-wide check above - found by ZAP */ ?>
                    <input type="hidden" name="action" value="add_uuid_rule">
                    <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns: 1fr 1fr; gap:15px; align-items:end;">
                        <div>
                            <label for="rule_category"><?= __e('eam.vault_equipment.category_target') ?></label>
                            <select name="rule_category" id="rule_category" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                                <option value=""><?= __e('common.select') ?></option>
                                <?php foreach ($categoryChoices as $c): ?><option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label><?= __e('eam.vault_equipment.static_prefix') ?></label>
                            <input type="text" name="rule_prefix" placeholder="<?= __e('eam.vault_equipment.e_g_221_or_mch') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                        </div>
                        <div>
                            <label><?= __e('eam.vault_equipment.auto_increment_serial_length') ?></label>
                            <input type="number" name="serial_length" value="4" min="1" max="10" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                        </div>
                        <div>
                            <label><?= __e('eam.vault_equipment.appended_random_chars_length') ?></label>
                            <input type="number" name="random_chars" value="0" min="0" max="10" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                        </div>
                        <div data-cn="<?= WCC_CN ?>" data-css="grid-column: span 2;">
                            <label><?= __e('eam.vault_equipment.random_character_set_type') ?></label>
                            <select name="char_type" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                                <option value="NUMERIC"><?= __e('eam.vault_equipment.numeric_only_0_9') ?></option>
                                <option value="ALPHANUMERIC" selected><?= __e('eam.vault_equipment.alphanumeric_a_z_0_9') ?></option>
                                <option value="SPECIAL"><?= __e('eam.vault_equipment.alphanumeric_special_characters') ?></option>
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:15px;">+ <?= __e('eam.vault_equipment.create_rule') ?></button>
                </form>

                <h4 data-cn="<?= WCC_CN ?>" data-css="margin-top: 25px; color: var(--text-accent);"><?= __e('eam.vault_equipment.active_configuration_rules') ?></h4>
                <div data-cn="<?= WCC_CN ?>" data-css="overflow-x: auto;">
                    <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em;">
                        <thead>
                            <tr>
                                <th><?= __e('eam.vault_equipment.category_target_2') ?></th>
                                <th><?= __e('eam.vault_equipment.generation_template') ?></th>
                                <th><?= __e('eam.vault_equipment.current_serial') ?></th>
                                <th><?= __e('eam.vault_equipment.act') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($uuid_rules as $r): ?>
                                <tr>
                                    <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-accent);"><?= htmlspecialchars((string)$r['category']) ?></td>
                                    <td data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= htmlspecialchars((string)$r['prefix']) ?>[{SERIAL:<?= htmlspecialchars((string)($r['serial_length']), ENT_QUOTES, 'UTF-8') ?>}]-<?= $r['random_chars'] > 0 ? '{RAND:' . $r['random_chars'] . ':' . $r['char_type'] . '}' : '' ?></td>
                                    <td><?= htmlspecialchars((string)($r['current_serial']), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><a href="#" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('eam.vault_equipment.confirm_delete_rule') ?>, '?delete_rule_id=<?= htmlspecialchars((string)($r['rule_id']), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('eam.vault_equipment.delete_rule') ?>); return false;" class="pill-btn pill-danger pill-sm">✕</a></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($uuid_rules)): ?>
                                <tr>
                                    <td colspan="4" data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><?= __e('eam.vault_equipment.no_uuid_rules') ?></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Barcode Preview Modal -->
    <div id="barcodeModal" class="modal">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 400px; text-align: center;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('barcodeModal').style.display='none'">&times;</span>
            <h3 id="barcodeModalTitle" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom: 20px;"><?= __e('eam.vault_equipment.label_code_preview') ?></h3>
            <div data-cn="<?= WCC_CN ?>" data-css="background: white; padding: 20px; border-radius: 8px; display: inline-block;">
                <canvas id="barcodeCanvas"></canvas>
            </div>
            <div id="barcodePayload" data-cn="<?= WCC_CN ?>" data-css="font-family:monospace; font-size:0.78em; color:var(--text-secondary); margin-top:12px; word-break:break-all;"></div>
            <div id="barcodeError" data-cn="<?= WCC_CN ?>" data-css="color: #ef4444; margin-top: 15px; font-size: 0.9em; display: none;"></div>
            <button type="button" class="pill-btn pill-info" id="barcodePrintBtn" data-cn="<?= WCC_CN ?>" data-css="margin-top:15px;" data-on-click="printLabelFromPreview()">🖨️ <?= __e('eam.vault_equipment.print_this_label') ?></button>
        </div>
    </div>

    <!-- Label & Printer Setup Modal -->
    <div id="labelSetupModal" class="modal">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 760px;">
            <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('labelSetupModal').style.display='none'">&times;</span>
            <h2>🖨️ <?= __('eam.vault_equipment.label_printer_setup_2') ?></h2>
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom:18px;"><?= __e('eam.vault_equipment.label_setup_intro') ?></p>

            <label><?= __e('eam.vault_equipment.print_method_device') ?></label>
            <select id="ls_method" data-cn="<?= WCC_CN ?>" data-on-change="labelSetupSections()" data-css="width:100%;">
                <option value="browser_sheet"><?= __e('eam.vault_equipment.any_printer_sheet_of_labels') ?></option>
                <option value="browser_single"><?= __e('eam.vault_equipment.any_printer_one_label_per') ?></option>
                <option value="network_zpl"><?= __e('eam.vault_equipment.zebra_network_printer_direct_zpl') ?></option>
            </select>

            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-top:15px;">
                <div>
                    <label><?= __e('eam.vault_equipment.label_width_mm') ?></label>
                    <input type="number" id="ls_label_w" step="0.1" min="10" max="300" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                </div>
                <div>
                    <label><?= __e('eam.vault_equipment.label_height_mm') ?></label>
                    <input type="number" id="ls_label_h" step="0.1" min="10" max="300" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                </div>
            </div>

            <div id="ls_sheet_section" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('eam.vault_equipment.page_setup_sheet_mode') ?></h4>
                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(3, 1fr); gap:15px;">
                    <div>
                        <label><?= __e('eam.vault_equipment.page_size') ?></label>
                        <select id="ls_preset" data-cn="<?= WCC_CN ?>" data-on-change="labelPresetChanged()" data-css="width:100%;">
                            <option value="a4">A4 (210 × 297)</option>
                            <option value="letter"><?= __e('eam.vault_equipment.letter_215_9_279_4') ?></option>
                            <option value="custom"><?= __e('eam.vault_equipment.custom') ?></option>
                        </select>
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.page_width_mm') ?></label>
                        <input type="number" id="ls_page_w" step="0.1" min="50" max="500" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.page_height_mm') ?></label>
                        <input type="number" id="ls_page_h" step="0.1" min="50" max="500" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.page_margin_mm') ?></label>
                        <input type="number" id="ls_margin" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.column_gap_mm') ?></label>
                        <input type="number" id="ls_gap_x" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.row_gap_mm') ?></label>
                        <input type="number" id="ls_gap_y" step="0.5" min="0" max="50" data-cn="<?= WCC_CN ?>" data-css="width:100%;" data-on-input="labelSetupReadout()">
                    </div>
                </div>
                <div id="ls_readout" data-cn="<?= WCC_CN ?>" data-css="margin-top:10px; padding:8px 12px; background:rgba(13,148,136,0.12); border:1px solid #0d9488; border-radius:8px; color:var(--text-primary); font-size:0.9em;"></div>
            </div>

            <div id="ls_zebra_section" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('eam.vault_equipment.zebra_device') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; margin:0 0 10px;"><?= __('eam.vault_equipment.zebra_usb_hint') ?></p>
                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns:repeat(3, 1fr); gap:15px;">
                    <div data-cn="<?= WCC_CN ?>" data-css="grid-column: span 2;">
                        <label><?= __e('eam.vault_equipment.printer_ip_hostname') ?></label>
                        <input type="text" id="ls_ip" placeholder="<?= __e('eam.vault_equipment.127_0_0_1_for') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.port') ?></label>
                        <input type="number" id="ls_port" min="1" max="65535" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div>
                        <label>DPI</label>
                        <select id="ls_dpi" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                            <option value="203"><?= __e('eam.vault_equipment.203_dpi') ?></option>
                            <option value="300"><?= __e('eam.vault_equipment.300_dpi') ?></option>
                        </select>
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.darkness_0_30') ?></label>
                        <input type="number" id="ls_darkness" min="0" max="30" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div>
                        <label><?= __e('eam.vault_equipment.speed_ips') ?></label>
                        <input type="number" id="ls_speed" min="1" max="14" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                </div>
            </div>

            <div id="ls_legacy_fields" data-cn="<?= WCC_CN ?>" data-css="border-top:1px solid var(--panel-border); margin-top:15px; padding-top:12px;">
                <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-bottom:10px;"><?= __e('eam.vault_equipment.fields_printed') ?> <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-weight:normal; font-size:0.85em;"><?= __e('eam.vault_equipment.name_always_shown') ?></span></h4>
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:18px; flex-wrap:wrap;">
                    <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_uuid" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('eam.vault_equipment.asset_uuid') ?></label>
                    <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_serial" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('eam.vault_equipment.serial_no') ?></label>
                    <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_brand_model" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('eam.vault_equipment.make_model') ?></label>
                    <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_location" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('common.location') ?></label>
                    <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; gap:6px; cursor:pointer;"><input type="checkbox" id="lsf_category_crit" data-cn="<?= WCC_CN ?>" data-css="width:16px;height:16px;"> <?= __e('eam.vault_equipment.category_class') ?></label>
                </div>
            </div>

            <?php
            $zpl_sample_code = (string)$pdo->query('SELECT asset_uuid FROM equipment WHERE deleted_at IS NULL AND asset_uuid IS NOT NULL ORDER BY CHAR_LENGTH(asset_uuid) DESC, equip_id LIMIT 1')->fetchColumn();
            include __DIR__ . '/inc_zpl_designer.php'; ?>

            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; margin-top:20px; justify-content:flex-end;">
                <button type="button" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-on-click="labelTestPrint()">🧪 <?= __e('eam.vault_equipment.test_print') ?></button>
                <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-on-click="saveLabelSettings()">💾 <?= __e('eam.vault_equipment.save_settings') ?></button>
            </div>
        </div>
    </div>

    <!-- PM Schedules Modal -->
    <div id="pmSchedulesModal" class="modal" data-cn="<?= WCC_CN ?>" data-css="display:none; position:fixed; z-index:10000; inset:0; background:rgba(0,0,0,0.6);">
        <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 700px; margin: 5% auto;">
            <h3 id="pmModalTitle" data-cn="<?= WCC_CN ?>" data-css="margin-top:0; border-bottom:1px solid var(--panel-border); padding-bottom:10px;">⚙️ <?= __e('eam.vault_equipment.manage_pm_schedules') ?></h3>
            <form method="POST">
                <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
                <input type="hidden" name="action" value="save_pm_schedules">
                <input type="hidden" name="pm_equip_id" id="pm_equip_id" value="">

                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom: 20px;"><?= __e('eam.vault_equipment.define_pm_levels') ?></p>

                <div id="pm_schedules_container" data-cn="<?= WCC_CN ?>" data-css="border:1px solid var(--panel-border); padding: 15px; border-radius: 8px; min-height: 100px; margin-bottom: 15px;"></div>
                <button type="button" class="pill-btn pill-secondary pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="addPMScheduleRow()">+ <?= __e('eam.vault_equipment.add_pm_level') ?></button>

                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; justify-content:flex-end; gap: 10px; margin-top: 20px;">
                    <button type="button" class="pill-btn pill-outline" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('pmSchedulesModal').style.display='none'"><?= __e('btn.cancel') ?></button>
                    <button type="submit" class="pill-btn pill-primary"><?= __e('eam.vault_equipment.save_pm_schedules') ?></button>
                </div>
            </form>

            <!-- G8: the cycle counter. A separate form (forms cannot nest) so a correction never
                 rewrites the schedules and a schedule save never moves the counter. -->
            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin-top:22px; border-top:1px solid var(--panel-border); padding-top:16px;">
                <input type="hidden" name="csrf" value="<?= wcc_csrf_token() ?>">
                <input type="hidden" name="action" value="set_cycle_count">
                <input type="hidden" name="cycle_equip_id" id="cycle_equip_id" value="">
                <h4 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 6px;"><?= __e('eam.vault_equipment.cycle_counter') ?></h4>
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin:0 0 12px; font-size:0.9em;">
                    <?= __e('eam.vault_equipment.cycle_based_pm_fires_when') ?>
                </p>
                <p data-cn="<?= WCC_CN ?>" data-css="margin:0 0 12px;"><?= __('eam.vault_equipment.current_value', ['value' => '<strong id="cycle_current_label">-</strong>']) ?></p>
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
                    <label data-cn="<?= WCC_CN ?>" data-css="flex:0 0 130px;"><?= __e('eam.vault_equipment.action') ?>
                        <select name="cycle_mode" class="pill-input" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                            <option value="set"><?= __e('eam.vault_equipment.set_to') ?></option>
                            <option value="add"><?= __e('eam.vault_equipment.add') ?></option>
                        </select>
                    </label>
                    <label data-cn="<?= WCC_CN ?>" data-css="flex:0 0 130px;"><?= __e('eam.vault_equipment.cycles') ?>
                        <input type="number" name="cycle_value" min="0" step="1" required class="pill-input" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </label>
                    <label data-cn="<?= WCC_CN ?>" data-css="flex:1 1 200px;"><?= __e('eam.vault_equipment.note_optional') ?>
                        <input type="text" name="cycle_note" maxlength="120" class="pill-input" data-cn="<?= WCC_CN ?>" data-css="width:100%;"
                               placeholder="<?= __e('eam.vault_equipment.e_g_hour_meter_reading') ?>">
                    </label>
                    <button type="submit" class="pill-btn pill-secondary"><?= __e('eam.vault_equipment.save_counter') ?></button>
                </div>
            </form>
        </div>
</div>
</main>

<script nonce="<?= WCC_CN ?>">
    const pmChecklists = <?= json_encode($pm_checklists, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const equipSchedulesMap = <?= json_encode($pm_schedules_map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    /* G8: the counter belongs to the equipment whose PM modal this is. */
    const equipCycleCounts = <?= json_encode($equip_cycle_counts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function openPMSchedules(event) {
        const equipId = document.getElementById('edit_equip_id').value;
        if (!equipId) {
            alert(t('eam.vault_equipment.save_before_pm'));
            return;
        }
        const cycleIdEl = document.getElementById('cycle_equip_id');
        if (cycleIdEl) { cycleIdEl.value = equipId; }
        const cycleLabel = document.getElementById('cycle_current_label');
        if (cycleLabel) {
            const n = equipCycleCounts[String(equipId)];
            cycleLabel.textContent = t('eam.vault_equipment.n_cycles', { n: (n === undefined || n === null) ? 0 : n });
        }

        document.getElementById('pm_equip_id').value = equipId;
        document.getElementById('pm_schedules_container').innerHTML = '';

        const schedules = equipSchedulesMap[equipId] || [];
        if (schedules.length > 0) {
            schedules.forEach(s => {
                addPMScheduleRow(s.title, s.frequency_days, s.checklist_id, s.schedule_id);
            });
        } else {
            addPMScheduleRow();
        }

        document.getElementById('pmSchedulesModal').style.display = 'flex';

        document.getElementById('pmSchedulesModal').onmousedown = function(e) {
            if (e.target === this) this.style.display = 'none';
        };
    }

    function addPMScheduleRow(title = t('eam.vault_equipment.default_pm_title'), freq = 30, clId = '', scheduleId = '') {
        let div = document.createElement('div');

        /* OP-59: the row carries its schedule's id, so the save updates that schedule in place (keeping its
           history and everything that points at it); a row added here has none and becomes a new schedule. */
        let idInput = document.createElement('input');
        idInput.type = 'hidden';
        idInput.name = 'pm_schedule_ids[]';
        idInput.value = scheduleId === null || scheduleId === undefined ? '' : String(scheduleId);
        div.appendChild(idInput);
        div.style.display = 'flex';
        div.style.gap = '10px';
        div.style.marginBottom = '15px';
        div.style.alignItems = 'center';
        div.style.background = 'rgba(0,0,0,0.1)';
        div.style.padding = '10px';
        div.style.borderRadius = '5px';

        let tInput = document.createElement('input');
        tInput.type = 'text';
        tInput.name = 'pm_titles[]';
        tInput.value = title;
        tInput.placeholder = t('eam.vault_equipment.e_g_l1_monthly');
        tInput.style.flex = '1';
        tInput.required = true;

        let fInput = document.createElement('input');
        fInput.type = 'number';
        fInput.name = 'pm_frequencies[]';
        fInput.value = freq;
        fInput.min = '1';
        fInput.placeholder = t('eam.vault_equipment.days_eg_30');
        fInput.style.width = '100px';
        fInput.required = true;

        let select = document.createElement('select');
        select.name = 'checklist_ids[]';
        select.style.flex = '2';
        select.required = true;

        select.innerHTML = '<option value="">' + escapeHtml(t('eam.vault_equipment.select_pm_checklist')) + '</option>';
        pmChecklists.forEach(cl => {
            let sel = (cl.checklist_id == clId) ? 'selected' : '';
            select.innerHTML += `<option value="${escapeHtml(cl.checklist_id)}" ${sel}>${escapeHtml(cl.title)}</option>`;
        });

        let remBtn = document.createElement('button');
        remBtn.type = 'button';
        remBtn.className = 'pill-btn pill-danger pill-sm';
        remBtn.innerText = 'X';
        remBtn.onclick = () => div.remove();

        /* OP-106: this machine's standard checklists come first in a new row, and what an order will hold can be looked at */
        const box = document.createElement('div');
        box.className = 'pm-preview';
        box.hidden = true;
        box.style.flexBasis = '100%';
        const machineId = () => document.getElementById('pm_equip_id').value;
        const preview = wccPmPreview({ machine: machineId, level: null, checklist: select, parts: null, box: box });
        const look = document.createElement('button');
        look.type = 'button';
        look.className = 'pill-btn pill-outline pill-sm';
        look.textContent = t('pm_levels.preview');
        look.addEventListener('click', () => { if (!box.hidden) { box.hidden = true; } else { preview.refresh(); } });
        if (!scheduleId) {
            wccPmStandards(machineId()).then((list) => {
                if (!list.length || select.value !== '') { return; }
                const group = document.createElement('optgroup');
                group.label = t('pm_levels.closest_group');
                list.forEach((s) => {
                    const o = Array.from(select.options).find((x) => x.value === String(s.checklist_id));
                    if (o) { group.appendChild(o); }
                });
                select.insertBefore(group, select.options[1] || null);
                select.value = '';
            }).catch(() => { /* the plain list stays */ });
        }

        /* the dialog's buttons are full width; here they share the row with the fields */
        div.style.flexWrap = 'wrap';
        [tInput, select].forEach((x) => { x.style.minWidth = '150px'; });
        [look, remBtn].forEach((x) => { x.style.width = 'auto'; x.style.margin = '0'; });
        div.appendChild(tInput);
        div.appendChild(fInput);
        div.appendChild(select);
        div.appendChild(look);
        div.appendChild(remBtn);
        div.appendChild(box);

        document.getElementById('pm_schedules_container').appendChild(div);
    }

    function filterLinesByWorkshop() {
        const workshopId = document.getElementById('edit_workshop_id').value;
        const lineSelect = document.getElementById('edit_line_id');
        const options = lineSelect.querySelectorAll('option');

        let selectionValid = false;

        options.forEach(opt => {
            if (opt.value === "") {
                opt.hidden = false;
                opt.disabled = false;
                return;
            }

            const optWorkshop = opt.getAttribute('data-workshop');
            if (!workshopId || optWorkshop === workshopId) {
                opt.hidden = false;
                opt.disabled = false;
                if (opt.selected) selectionValid = true;
            } else {
                opt.hidden = true;
                opt.disabled = true;
            }
        });

        if (!selectionValid && lineSelect.value !== "") {
            lineSelect.value = "";
        }
    }

    // ---- Equipment label system (config, selection, preview, print) ----
    const LABEL_CSRF = '<?= wcc_csrf_token() ?>';
    let labelCfg = <?= json_encode($label_cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let previewEquipId = null;

    function labelFieldsObj() {
        try {
            return JSON.parse(labelCfg.equip_label_fields || '{}') || {};
        } catch (e) {
            return {};
        }
    }

    // --- Selection ---
    function visibleParentRows() {
        return [...document.querySelectorAll('#vaultTable tr.parent-row')].filter(r => r.style.display !== 'none');
    }

    function updateLabelSelection() {
        const n = document.querySelectorAll('#vaultTable .label-select:checked').length;
        document.getElementById('labelSelCount').innerText = n;
        const btn = document.getElementById('printLabelsBtn');
        btn.disabled = n === 0;
        btn.style.opacity = n === 0 ? '0.5' : '1';
    }

    function toggleSelectAllLabels(master) {
        visibleParentRows().forEach(r => {
            const cb = r.querySelector('.label-select');
            if (cb) cb.checked = master.checked;
        });
        updateLabelSelection();
    }

    function printSelectedLabels() {
        const ids = [...document.querySelectorAll('#vaultTable .label-select:checked')].map(cb => parseInt(cb.value, 10));
        if (ids.length) printLabels(ids);
    }

    // --- Printing (method-aware) ---
    async function printLabels(ids) {
        if (labelCfg.equip_label_method === 'network_zpl') {
            try {
                const resp = await fetch('/_eam/equipment_labels.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        action: 'print_labels',
                        csrf: LABEL_CSRF,
                        ids: ids
                    })
                });
                const res = await resp.json();
                showToast(res.message, res.status === 'success' ? 'success' : 'error');
            } catch (e) {
                showToast(t('eam.vault_equipment.print_failed_unreachable'), 'error');
            }
        } else {
            window.open('/_eam/equipment_labels.php?ids=' + ids.join(','), 'WccLabels', 'width=980,height=800,menubar=no,toolbar=no');
        }
    }

    function printLabelFromPreview() {
        if (previewEquipId) printLabels([parseInt(previewEquipId, 10)]);
    }

    // --- Code preview in the edit modal (compact payload, chosen symbology) ---
    function buildPreviewPayload() {
        const seg = s => (s || '').trim().replace(/\|/g, '/');
        const parts = ['WCC', document.getElementById('edit_equip_id').value || '0'];
        const uuid = seg(document.getElementById('edit_asset_uuid').value);
        if (uuid) parts.push(uuid);
        const name = seg(document.getElementById('edit_equip_name').value);
        if (name) parts.push(name.substring(0, 40));
        const sn = seg(document.getElementById('edit_oem_serial').value);
        if (sn) parts.push('SN:' + sn);
        return parts.join('|');
    }

    function openBarcodePreview() {
        const equipId = document.getElementById('edit_equip_id').value;
        if (!equipId) {
            openWccAlert(t('common.error'), t('eam.vault_equipment.save_before_preview'));
            return;
        }
        previewEquipId = equipId;
        const symb = document.getElementById('labelSymbology').value;
        const payload = buildPreviewPayload();

        document.getElementById('barcodeModalTitle').innerText = t('eam.vault_equipment.code_preview', { code: t(symb === 'datamatrix' ? 'equip.datamatrix' : 'equip.qr_code') });
        document.getElementById('barcodePayload').innerText = payload;
        document.getElementById('barcodeError').style.display = 'none';
        document.getElementById('barcodeModal').style.display = 'flex';

        try {
            bwipjs.toCanvas('barcodeCanvas', {
                bcid: symb,
                text: payload,
                scale: 3,
                includetext: false
            });
        } catch (e) {
            document.getElementById('barcodeError').innerText = t('eam.vault_equipment.error_generating_code', { error: String(e) });
            document.getElementById('barcodeError').style.display = 'block';
        }
    }
    async function saveLabelSymbology(v) {
        labelCfg.equip_label_symbology = v;
        await postLabelSettings({
            equip_label_symbology: v
        }, t('eam.vault_equipment.code_type_saved', { code: t(v === 'datamatrix' ? 'equip.datamatrix' : 'equip.qr_code') }));
    }

    // --- Setup modal ---
    function openLabelSetup() {
        document.getElementById('ls_method').value = labelCfg.equip_label_method;
        document.getElementById('ls_label_w').value = labelCfg.equip_label_width_mm;
        document.getElementById('ls_label_h').value = labelCfg.equip_label_height_mm;
        document.getElementById('ls_preset').value = labelCfg.equip_label_page_preset;
        document.getElementById('ls_page_w').value = labelCfg.equip_label_page_width_mm;
        document.getElementById('ls_page_h').value = labelCfg.equip_label_page_height_mm;
        document.getElementById('ls_margin').value = labelCfg.equip_label_margin_mm;
        document.getElementById('ls_gap_x').value = labelCfg.equip_label_gap_x_mm;
        document.getElementById('ls_gap_y').value = labelCfg.equip_label_gap_y_mm;
        document.getElementById('ls_ip').value = labelCfg.equip_label_printer_ip;
        document.getElementById('ls_port').value = labelCfg.equip_label_printer_port;
        document.getElementById('ls_dpi').value = labelCfg.equip_label_dpi;
        document.getElementById('ls_darkness').value = labelCfg.equip_label_darkness;
        document.getElementById('ls_speed').value = labelCfg.equip_label_speed;
        const f = labelFieldsObj();
        ['uuid', 'serial', 'brand_model', 'location', 'category_crit'].forEach(k => {
            document.getElementById('lsf_' + k).checked = !!f[k];
        });

        if (window.loadZplLayoutJson) {
            loadZplLayoutJson(labelCfg.equip_label_layout_json);
        }

        labelSetupSections();
        labelSetupReadout();
        document.getElementById('labelSetupModal').style.display = 'flex';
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
        if (p === 'a4') {
            document.getElementById('ls_page_w').value = 210;
            document.getElementById('ls_page_h').value = 297;
        }
        if (p === 'letter') {
            document.getElementById('ls_page_w').value = 215.9;
            document.getElementById('ls_page_h').value = 279.4;
        }
        labelSetupReadout();
    }

    function labelSetupReadout() {
        const num = id => parseFloat(document.getElementById(id).value) || 0;
        const pw = num('ls_page_w'),
            ph = num('ls_page_h'),
            m = num('ls_margin');
        const lw = num('ls_label_w'),
            lh = num('ls_label_h'),
            gx = num('ls_gap_x'),
            gy = num('ls_gap_y');
        let text = '—';
        if (lw > 0 && lh > 0 && pw > 0 && ph > 0) {
            const cols = Math.max(1, Math.floor((pw - 2 * m + gx) / (lw + gx)));
            const rows = Math.max(1, Math.floor((ph - 2 * m + gy) / (lh + gy)));
            text = '📐 ' + t('eam.vault_equipment.label_readout', { cols: cols, rows: rows, n: cols * rows, lw: lw, lh: lh, pw: pw, ph: ph });
        }
        document.getElementById('ls_readout').innerHTML = text;
    }

    function gatherLabelSettings() {
        return {
            equip_label_method: document.getElementById('ls_method').value,
            equip_label_width_mm: document.getElementById('ls_label_w').value,
            equip_label_height_mm: document.getElementById('ls_label_h').value,
            equip_label_page_preset: document.getElementById('ls_preset').value,
            equip_label_page_width_mm: document.getElementById('ls_page_w').value,
            equip_label_page_height_mm: document.getElementById('ls_page_h').value,
            equip_label_margin_mm: document.getElementById('ls_margin').value,
            equip_label_gap_x_mm: document.getElementById('ls_gap_x').value,
            equip_label_gap_y_mm: document.getElementById('ls_gap_y').value,
            equip_label_printer_ip: document.getElementById('ls_ip').value,
            equip_label_printer_port: document.getElementById('ls_port').value,
            equip_label_dpi: document.getElementById('ls_dpi').value,
            equip_label_darkness: document.getElementById('ls_darkness').value,
            equip_label_speed: document.getElementById('ls_speed').value,
            equip_label_fields: {
                uuid: document.getElementById('lsf_uuid').checked,
                serial: document.getElementById('lsf_serial').checked,
                brand_model: document.getElementById('lsf_brand_model').checked,
                location: document.getElementById('lsf_location').checked,
                category_crit: document.getElementById('lsf_category_crit').checked
            },
            equip_label_layout_json: window.gatherZplLayoutJson ? gatherZplLayoutJson() : '{}'
        };
    }
    async function postLabelSettings(settings, okMsg) {
        try {
            const resp = await fetch('/_eam/equipment_labels.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    action: 'save_label_settings',
                    csrf: LABEL_CSRF,
                    settings: settings
                })
            });
            const res = await resp.json();
            if (res.status === 'success') {
                showToast(okMsg || res.message, 'success');
                return true;
            }
            showToast(res.message, 'error');
            return false;
        } catch (e) {
            showToast(t('eam.vault_equipment.could_not_save_label_settings'), 'error');
            return false;
        }
    }
    async function saveLabelSettings() {
        const s = gatherLabelSettings();
        if (await postLabelSettings(s, t('eam.vault_equipment.label_settings_saved'))) {
            Object.keys(s).forEach(k => {
                if (k === 'equip_label_fields') {
                    labelCfg[k] = typeof s[k] === 'string' ? s[k] : JSON.stringify(s[k]);
                } else if (k === 'equip_label_layout_json') {
                    labelCfg[k] = s[k];
                } else {
                    labelCfg[k] = String(s[k]);
                }
            });

            document.getElementById('labelSetupModal').style.display = 'none';
        }
    }
    async function labelTestPrint() {
        const m = document.getElementById('ls_method').value;
        if (m !== 'network_zpl') {
            // Browser methods: a test print is just the print window with the first equipment
            const first = document.querySelector('#vaultTable .label-select');
            if (first) {
                printLabels([parseInt(first.value, 10)]);
            } else {
                showToast(t('eam.vault_equipment.no_equipment_for_test'), 'warning');
            }
            return;
        }
        // Save current form first so the test uses what's on screen, then fire the test label
        if (!(await postLabelSettings(gatherLabelSettings(), t('eam.vault_equipment.settings_saved_sending_test')))) return;
        Object.assign(labelCfg, {
            equip_label_method: 'network_zpl'
        });
        try {
            const resp = await fetch('/_eam/equipment_labels.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    action: 'test_print',
                    csrf: LABEL_CSRF
                })
            });
            const res = await resp.json();
            showToast(res.message, res.status === 'success' ? 'success' : 'error');
        } catch (e) {
            showToast(t('eam.vault_equipment.test_print_failed_unreachable'), 'error');
        }
    }

    const VAULT_PM_FLASH = <?= json_encode($vaultPmFlash ?? null, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    document.addEventListener('DOMContentLoaded', function() {
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.has('msg')) {
            const msg = urlParams.get('msg');
            if (msg === 'duplicate') {
                if (typeof openWccAlert === 'function') openWccAlert(t('eam.vault_equipment.duplicate_warning'), t('eam.vault_equipment.saved_with_duplicates'));
                showToast(t('eam.vault_equipment.saved_with_duplicates'), 'warning');
            } else if (msg === 'success') {
                if (typeof openWccAlert === 'function') openWccAlert(t('common.success'), t('eam.vault_equipment.saved_ok'));
                showToast(t('eam.vault_equipment.saved_ok'), 'success');
            } else if (msg === 'cycles_saved') {
                showToast(t('eam.vault_equipment.cycles_saved'), 'success');
            } else if (msg === 'cycles_failed') {
                showToast(t('eam.vault_equipment.cycles_failed'), 'error');
            } else if (msg === 'location_invalid') {
                showToast(t('eam.vault_equipment.location_invalid'), 'error');
            } else if (msg === 'category_unknown') {
                showToast(t('eam.vault_equipment.category_unknown'), 'error');
            } else if (msg === 'category_retired') {
                showToast(t('eam.vault_equipment.category_retired'), 'error');
            } else if (msg === 'slot_ack_needed') {
                showToast(t('eam.vault_equipment.slot_ack_needed'), 'error');
            } else if (msg === 'save_failed') {
                showToast(t('eam.vault_equipment.save_failed'), 'error');
            } else if (msg === 'pm_open_work' && VAULT_PM_FLASH) {
                if (typeof openWccAlert === 'function') openWccAlert(t('eam.vault_equipment.pm_not_saved'), VAULT_PM_FLASH);
                showToast(VAULT_PM_FLASH, 'error');
            } else if (msg === 'pm_invalid') {
                showToast(t('eam.vault_equipment.pm_schedules_invalid'), 'error');
            }
            // Clean up URL
            window.history.replaceState({}, document.title, window.location.pathname);
        }
    });
</script>



<script nonce="<?= WCC_CN ?>">
    /* Fix: backdrop-filter on .dashboard-container creates a new containing block
   for position:fixed children (CSS spec), breaking modal viewport centering.
   Move all .modal overlays to <body> so position:fixed targets the viewport. */
    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.dashboard-container .modal').forEach(function(m) {
            document.body.appendChild(m);
        });
    });
</script>

<script nonce="<?= WCC_CN ?>">
    /* ==================================================================================
       F012 - this tab remembers the vault view: search text, filter tokens, dropdowns, column
       filters, expanded rows and the scroll position, in
       sessionStorage via wccSaveViewState() (js/wcc-ui.js) - it dies with the tab, so no stale
       filter greets anyone tomorrow. The server half - ?q= ?page= ?per= - stays in the URL,
       and the URL always wins: the early script at the top of this page steps in only for an
       address carrying none of them. The browser-side filters replay on every visit in this tab;
       scroll and expanded rows only when the server view is the one they were taken in.
       ================================================================================== */
    const VAULT_VIEW_KEY = 'wcc_vault_equip_view';   /* the early script reads this key directly */
    const VAULT_SERVER_PARAMS = ['q', 'per', 'page'];
    const VAULT_CANDY = { Workshop: 'menuPlant', Line: 'menuLine', Category: 'menuCategory' };
    let vaultViewRestoring = true;      /* nothing is saved until the restore below has finished */
    let vaultSearchIsServer = false;    /* the box holds a server term that a navigation is replacing */
    let vaultViewChanged = false;       /* leaving for ANOTHER server view: this one's scroll and open rows stay behind */
    let vaultServer = vaultServerFrom(window.location.href);

    function vaultServerFrom(href) {
        const out = {};
        try {
            const u = new URL(href, window.location.href);
            VAULT_SERVER_PARAMS.forEach(function (k) {
                const v = u.searchParams.get(k);
                if (v !== null && v !== '') out[k] = v;
            });
        } catch (e) { /* unparsable: no server state */ }
        return out;
    }

    function vaultServerKey(s) {
        return VAULT_SERVER_PARAMS.map(function (k) {
            return k + '=' + ((s && typeof s[k] === 'string') ? s[k] : '');
        }).join('&');
    }

    /** This page is about to load another view of itself (pager, ?q= search, filter link): remember THAT one. */
    function vaultViewNavigating(href) {
        const next = vaultServerFrom(href);
        if ((next.q || '') !== (vaultServer.q || '')) vaultSearchIsServer = true;
        if (vaultServerKey(next) !== vaultServerKey(vaultServer)) vaultViewChanged = true;
        vaultServer = next;
        vaultViewSave();
    }

    function vaultViewCollect() {
        const input = document.getElementById('ledgerSearch');
        let search = input ? input.value : '';
        if (vaultSearchIsServer || search === (vaultServer.q || '')) search = '';   /* the URL owns that one */
        const candy = {};
        Object.keys(VAULT_CANDY).forEach(function (name) {
            const menu = document.getElementById(VAULT_CANDY[name]);
            candy[name] = menu
                ? Array.from(menu.querySelectorAll('input[type="checkbox"]:checked')).map(function (cb) { return cb.value; })
                : [];
        });
        const cols = {};
        document.querySelectorAll('#vaultTable .col-filter').forEach(function (el) {
            if (el.value !== '') cols[el.getAttribute('data-col')] = el.value;
        });
        const expanded = [];
        document.querySelectorAll('#vaultTable tr.child-row').forEach(function (r) {
            if (r.id && r.style.display === 'table-row') expanded.push(r.id.replace(/^acc-/, ''));
        });
        return {
            v: 1,
            server: vaultServer,
            search: search,
            tokens: activeFilters.map(function (f) { return { col: f.colIndex, q: f.raw || f.query }; }),
            candy: candy,
            cols: cols,
            expanded: vaultViewChanged ? [] : expanded,
            scrollY: vaultViewChanged ? 0 : Math.round(window.scrollY || document.documentElement.scrollTop || 0)
        };
    }

    function vaultViewSave() {
        if (vaultViewRestoring || window.WCC_VAULT_LEAVING || typeof wccSaveViewState !== 'function') return;
        wccSaveViewState(VAULT_VIEW_KEY, vaultViewCollect());
    }

    function vaultViewRestore() {
        if (window.WCC_VAULT_LEAVING) return;
        const st = (typeof wccLoadViewState === 'function') ? wccLoadViewState(VAULT_VIEW_KEY) : null;
        if (st && st.v === 1) {
            try {
                const sameView = vaultServerKey(st.server) === vaultServerKey(vaultServer);
                /* dropdowns first: updateCandyFilter() relabels the buttons and runs the Workshop -> Line cascade */
                Object.keys(VAULT_CANDY).forEach(function (name) {
                    const menu = document.getElementById(VAULT_CANDY[name]);
                    const want = (st.candy && Array.isArray(st.candy[name])) ? st.candy[name] : [];
                    if (!menu || !want.length) return;
                    let hit = false;
                    menu.querySelectorAll('input[type="checkbox"]').forEach(function (cb) {
                        if (want.indexOf(cb.value) !== -1) { cb.checked = true; hit = true; }
                    });
                    if (hit) updateCandyFilter(name, VAULT_CANDY[name]);
                });
                if (st.cols && typeof st.cols === 'object') {
                    document.querySelectorAll('#vaultTable .col-filter').forEach(function (el) {
                        const v = st.cols[el.getAttribute('data-col')];
                        if (typeof v === 'string') el.value = v;
                    });
                }
                (Array.isArray(st.tokens) ? st.tokens : []).forEach(function (f) {
                    if (f && typeof f.col === 'number' && typeof f.q === 'string' && f.q !== '') createFilterToken(f.col, f.q);
                });
                /* an explicit ?q= owns the box (wcc_pager_script() has already put it there) */
                const input = document.getElementById('ledgerSearch');
                if (input && !vaultServer.q && typeof st.search === 'string' && st.search !== '') input.value = st.search;
                filterTable();
                if (sameView) {
                    (Array.isArray(st.expanded) ? st.expanded : []).forEach(function (id) {
                        const child = document.getElementById('acc-' + String(id));
                        const parent = child ? child.previousElementSibling : null;
                        if (!child || !parent || parent.style.display === 'none') return;
                        child.style.display = 'table-row';
                        parent.classList.add('is-expanded');
                    });
                }
                const y = Number(st.scrollY) || 0;
                if (sameView && y > 0) {
                    /* last, once the table has its height; again after wcc-ui.js re-locks the columns */
                    requestAnimationFrame(function () { window.scrollTo(0, y); });
                    setTimeout(function () { window.scrollTo(0, y); }, 150);
                }
            } catch (e) { /* a stale or foreign shape: show the page as it loaded */ }
        }
        vaultViewRestoring = false;
        vaultViewSave();
    }

    /* "Clear filters": every filter, the search and what this tab remembers */
    function vaultViewClear() {
        vaultViewRestoring = true;   /* leaving: nothing may be saved on the way out */
        if (typeof wccClearViewState === 'function') wccClearViewState(VAULT_VIEW_KEY);
        const u = new URL(window.location.href);
        ['q', 'page', 'msg'].forEach(function (k) { u.searchParams.delete(k); });
        window.location.assign(u.pathname + u.search);
    }

    document.addEventListener('DOMContentLoaded', vaultViewRestore);
    window.addEventListener('pagehide', vaultViewSave);

    let vaultScrollTimer = null;
    window.addEventListener('scroll', function () {
        clearTimeout(vaultScrollTimer);
        vaultScrollTimer = setTimeout(vaultViewSave, 150);
    }, { passive: true });

    document.addEventListener('click', function (e) {
        const el = e.target && e.target.closest ? e.target : null;
        if (!el) return;
        /* the pager's links load another server view of this page */
        const link = el.closest('.wcc-pager a[href]');
        if (link) { vaultViewNavigating(link.href); return; }
        /* wcc-ui.js opens a row from its own click listener, which runs after this one: read it a tick later */
        if (el.closest('#vaultTable .parent-row')) setTimeout(vaultViewSave, 0);
    }, true);

    /* Enter in the search box is a server search (wcc_pager_script() navigates); mirror its rule */
    (function () {
        const box = document.getElementById('ledgerSearch');
        if (!box) return;
        box.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Enter') return;
            if (typeof activeColumnIndex !== 'undefined' && activeColumnIndex > -1 && ev.target.value.trim() !== '') return;
            const u = new URL(window.location.href);
            const term = ev.target.value.trim();
            if (term === '') { u.searchParams.delete('q'); } else { u.searchParams.set('q', term); }
            u.searchParams.delete('page');
            vaultViewNavigating(u.toString());
        });
    })();
</script>

<?= wcc_pager_script($pg, $totalItems) ?>
<?php /* DR-01: the batch bar - the row boxes it reads are the label boxes; retire with the page permission, sensitive
         fields only for holders of batch_sensitive_fields (the engine checks again) */
echo wcc_batch_bar_html('equipment', wcc_equipment_batch_fields($pdo), ['category', 'line_id', 'is_active', 'criticality'],
    true, can(WCC_BATCH_SENSITIVE_PERM), '#vaultTable .label-select'); ?>
<script nonce="<?= WCC_CN ?>">
/* the vault's filters, as the batch bar's "all N matching" sends them: the search box and the three filter menus */
window.wccBatchFilter = function () {
    /* the column filters work on this page only - while one is set, "all N matching" is not offered */
    if ([...document.querySelectorAll('#vaultTable .col-filter')].some(el => String(el.value || '').trim() !== '')) { return null; }
    const pick = id => [...document.querySelectorAll('#' + id + ' input[type=checkbox]:checked')].map(cb => cb.value);
    return { q: new URL(window.location.href).searchParams.get('q') || '', workshops: pick('menuPlant'), lines: pick('menuLine'), categories: pick('menuCategory') };
};
</script>
</body>

</html>