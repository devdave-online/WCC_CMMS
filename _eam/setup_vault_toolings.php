<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * Tooling Setup Vault
 * Structural clone of setup_vault_equipment.php — same CSS, table, accordion, search, modals.
 * Domain: tooling codes, machine allocation, tooling BOM (parts on tools), barcode gen.
 */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_toolings');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/vault_saves.php';   /* OP-59: saves that keep what they do not edit */
require_once __DIR__ . '/../inc/parts_rules.php';   /* wcc_parts_pickable() */
require_once __DIR__ . '/../inc/tooling_rules.php';   /* wcc_next_tooling_code (DR-07 A15) */
require_once __DIR__ . '/../inc/demo_mode.php';
wcc_demo_guard_destructive_get();   // public demo: block ?delete_*=… style handlers
require_once __DIR__ . '/label_lib.php';
$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/pagination.php';

$label_cfg = wcc_label_settings($pdo);

/* DR-01: the batch bar posts JSON {batch: true, ...}; inc/batch_bar.php does the rest (page permission above). */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && wcc_request_is_json()) {
    $batchIn = wcc_request_json() ?? [];
    if (!empty($batchIn['batch'])) {
        require_once __DIR__ . '/../inc/batch_bar.php';
        require_once __DIR__ . '/../inc/tooling_rules.php';
        header('Content-Type: application/json; charset=utf-8');
        if (!wcc_csrf_valid($batchIn['csrf'] ?? null)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'csrf', 'message' => __('batch.err.csrf')]);
            exit;
        }
        $batchRes = wcc_batch_handle($pdo, wcc_tooling_batch_config($pdo), $batchIn, (int)$_SESSION['user_id']);
        http_response_code((int)($batchRes['http'] ?? 200));
        unset($batchRes['http']);
        echo json_encode($batchRes, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
$tooling_symbology = $label_cfg['tooling_label_symbology'] ?? 'code128';
if (!in_array($tooling_symbology, ['code128', 'qrcode', 'datamatrix'], true)) {
    $tooling_symbology = 'code128';
}

/* The categories the first code rules are seeded with, and the legacy code prefixes. NOT the form's list any
   more (OP-59): the form offered only these while the toolings use other values, so saving any tooling wrote
   NULL over its category. The form now suggests the categories in use and accepts new ones. */
$CATEGORIES = ['Die', 'Mold', 'Fixture', 'Jig', 'Gauge', 'Hand Tool', 'Cutting Tool', 'Other'];
$STATUSES = ['Available', 'In Use', 'Maintenance', 'Calibration Due', 'Retired'];
$CONDITIONS = ['New', 'Good', 'Fair', 'Poor'];

/* wcc_next_tooling_code() lives in inc/tooling_rules.php since DR-07 A15 (2026-10-21): REST v1 makes codes by the same rules */

function wcc_tooling_barcode_from_code(string $code): string
{
    $safe = preg_replace('/[^A-Za-z0-9\-]/', '', $code);
    return 'BC-' . ($safe !== '' ? $safe : ('TL-' . strtoupper(bin2hex(random_bytes(3)))));
}

try {
    if (isset($_GET['retire_id'])) {
        wcc_csrf_require();
        require_once __DIR__ . '/../inc/tooling_rules.php';   /* the same retire as the batch bar, audited (DR-01) */
        wcc_tooling_retire($pdo, (int)$_GET['retire_id']);
        header('Location: /_eam/setup_vault_toolings.php');
        exit;
    }
    if (isset($_GET['restore_id'])) {
        wcc_csrf_require();
        require_once __DIR__ . '/../inc/tooling_rules.php';   /* Available and active, as before - now audited (DR-01) */
        wcc_tooling_restore($pdo, (int)$_GET['restore_id']);
        header('Location: /_eam/setup_vault_toolings.php?show_retired=1');
        exit;
    }
    if (isset($_GET['delete_bom_id'])) {
        wcc_csrf_require();
        $pdo->prepare("DELETE FROM tooling_bom WHERE bom_id = ?")->execute([(int)$_GET['delete_bom_id']]);
        header('Location: /_eam/setup_vault_toolings.php');
        exit;
    }
    if (isset($_GET['delete_rule_id'])) {
        wcc_csrf_require();
        $pdo->prepare("DELETE FROM uuid_rules WHERE rule_id = ? AND target_entity = 'Tooling'")
            ->execute([(int)$_GET['delete_rule_id']]);
        header('Location: /_eam/setup_vault_toolings.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        wcc_csrf_require();

        // Code generation rule (mirrors equipment UUID configurator)
        if (isset($_POST['action']) && $_POST['action'] === 'add_code_rule') {
            $cat = trim((string)($_POST['rule_category'] ?? ''));
            $prefix = trim((string)($_POST['rule_prefix'] ?? ''));
            $s_len = max(1, min(10, (int)($_POST['serial_length'] ?? 3)));
            $r_chars = max(0, min(10, (int)($_POST['random_chars'] ?? 0)));
            $c_type = $_POST['char_type'] ?? 'NUMERIC';
            if (!in_array($c_type, ['NUMERIC', 'ALPHANUMERIC', 'SPECIAL'], true)) $c_type = 'NUMERIC';
            if ($cat !== '') {
                $pdo->prepare("INSERT INTO uuid_rules (target_entity, category, prefix, serial_length, random_chars, char_type) VALUES ('Tooling', ?, ?, ?, ?, ?)")
                    ->execute([$cat, $prefix, $s_len, $r_chars, $c_type]);
            }
            header('Location: /_eam/setup_vault_toolings.php');
            exit;
        }

        if (isset($_POST['action']) && $_POST['action'] === 'add_bom') {
            $tid = (int)($_POST['bom_tooling_id'] ?? 0);
            $pid = (int)($_POST['part_id'] ?? 0);
            $qty = max(1, (int)($_POST['quantity'] ?? 1));
            if ($tid && $pid) {
                $pdo->prepare("INSERT INTO tooling_bom (tooling_id, part_id, quantity) VALUES (?, ?, ?)
                               ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)")
                    ->execute([$tid, $pid, $qty]);
            }
            header('Location: /_eam/setup_vault_toolings.php');
            exit;
        }

        $id = !empty($_POST['tooling_id']) ? (int)$_POST['tooling_id'] : null;
        $code = trim((string)($_POST['tooling_code'] ?? ''));
        $name = trim((string)($_POST['tooling_name'] ?? ''));

        /* OP-59: the category is written only when the person changed it (inc/vault_saves.php) */
        $stored = null;
        if ($id) {
            $stStored = $pdo->prepare('SELECT * FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL');
            $stStored->execute([$id]);
            $stored = $stStored->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $catIn = wcc_tooling_category_input($_POST, $stored['category'] ?? null, $id !== null);
        if ($name !== '' && !$catIn['ok']) {
            header('Location: /_eam/setup_vault_toolings.php?msg=category_invalid');
            exit;
        }
        $category = $catIn['write'] ? (string)$catIn['value'] : (string)($stored['category'] ?? '');
        $tooling_type = trim((string)($_POST['tooling_type'] ?? ''));
        $barcode = trim((string)($_POST['barcode'] ?? ''));
        $asset_tag = trim((string)($_POST['asset_tag'] ?? ''));
        $oem_brand = trim((string)($_POST['oem_brand'] ?? ''));
        $oem_model = trim((string)($_POST['oem_model'] ?? ''));
        $serial_number = trim((string)($_POST['serial_number'] ?? ''));
        $status = $_POST['status'] ?? 'Available';
        if (!in_array($status, $STATUSES, true)) $status = 'Available';
        $condition_rating = $_POST['condition_rating'] ?? 'Good';
        if (!in_array($condition_rating, $CONDITIONS, true)) $condition_rating = 'Good';
        $location = trim((string)($_POST['location'] ?? ''));
        $workshop_id = !empty($_POST['workshop_id']) ? (int)$_POST['workshop_id'] : null;
        $line_id = !empty($_POST['line_id']) ? (int)$_POST['line_id'] : null;
        $linked_equip_id = !empty($_POST['linked_equip_id']) ? (int)$_POST['linked_equip_id'] : null;
        $owner_dept = trim((string)($_POST['owner_dept'] ?? ''));
        $calibration_due = !empty($_POST['calibration_due']) ? $_POST['calibration_due'] : null;
        $last_calibration = !empty($_POST['last_calibration']) ? $_POST['last_calibration'] : null;
        $purchase_date = !empty($_POST['purchase_date']) ? $_POST['purchase_date'] : null;
        $cost = ($_POST['cost'] ?? '') !== '' ? (float)$_POST['cost'] : null;
        $notes = trim((string)($_POST['notes'] ?? ''));
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if ($name !== '') {
            /* DR-07 A15 ("Refuse everywhere"): what the person typed, to give the form back with a refusal */
            $typed = ['tooling_id' => $id, 'tooling_code' => $code, 'tooling_name' => $name, 'category' => $category,
                      'tooling_type' => $tooling_type, 'barcode' => $barcode, 'asset_tag' => $asset_tag, 'oem_brand' => $oem_brand,
                      'oem_model' => $oem_model, 'serial_number' => $serial_number, 'status' => $status,
                      'condition_rating' => $condition_rating, 'location' => $location, 'workshop_id' => $workshop_id,
                      'line_id' => $line_id, 'linked_equip_id' => $linked_equip_id, 'owner_dept' => $owner_dept,
                      'last_calibration' => $last_calibration, 'calibration_due' => $calibration_due,
                      'purchase_date' => $purchase_date, 'cost' => $cost, 'notes' => $notes, 'is_active' => $is_active];
            $refuseTaken = static function (string $taken, array $owner) use ($typed): void {
                $_SESSION['tooling_form_back'] = ['error' => wcc_tooling_code_taken_message($taken, $owner), 'data' => $typed];
                header('Location: /_eam/setup_vault_toolings.php?msg=code_taken');
                exit;
            };
            if ($code === '') {
                $code = wcc_next_tooling_code($pdo, $category);   /* skips a code another tooling has (A15) */
            }
            /* a code another tooling has - retired ones too - is refused here, naming it; it used to reach the database and
               end on a generic "already in use" page with the form lost */
            $owner = wcc_tooling_code_owner($pdo, $code, $id);
            if ($owner !== null) {
                $refuseTaken($code, $owner);
            }
            if ($barcode === '') {
                $barcode = wcc_tooling_barcode_from_code($code);
            }
            if ($asset_tag === '') {
                $asset_tag = 'AT-' . preg_replace('/^TL-/', '', $code);
            }

            try {
                if ($id) {
                    $pdo->prepare("UPDATE toolings SET
                        tooling_code=?, tooling_name=?, category=?, tooling_type=?, barcode=?, asset_tag=?,
                        oem_brand=?, oem_model=?, serial_number=?, status=?, condition_rating=?, location=?,
                        workshop_id=?, line_id=?, linked_equip_id=?, owner_dept=?,
                        calibration_due=?, last_calibration=?, purchase_date=?, cost=?, notes=?, is_active=?,
                        updated_at=NOW()
                        WHERE tooling_id=? AND deleted_at IS NULL")->execute([
                        $code, $name, $category !== '' ? $category : null, $tooling_type ?: null, $barcode ?: null, $asset_tag ?: null,
                        $oem_brand ?: null, $oem_model ?: null, $serial_number ?: null, $status, $condition_rating, $location ?: null,
                        $workshop_id, $line_id, $linked_equip_id, $owner_dept ?: null,
                        $calibration_due, $last_calibration, $purchase_date, $cost, $notes ?: null, $is_active,
                        $id,
                    ]);
                } else {
                    $pdo->prepare("INSERT INTO toolings
                        (tooling_code, tooling_name, category, tooling_type, barcode, asset_tag,
                         oem_brand, oem_model, serial_number, status, condition_rating, location,
                         workshop_id, line_id, linked_equip_id, owner_dept,
                         calibration_due, last_calibration, purchase_date, cost, notes, is_active)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([
                        $code, $name, $category !== '' ? $category : null, $tooling_type ?: null, $barcode ?: null, $asset_tag ?: null,
                        $oem_brand ?: null, $oem_model ?: null, $serial_number ?: null, $status, $condition_rating, $location ?: null,
                        $workshop_id, $line_id, $linked_equip_id, $owner_dept ?: null,
                        $calibration_due, $last_calibration, $purchase_date, $cost, $notes ?: null, $is_active,
                    ]);
                }
            } catch (PDOException $e) {
                /* another save took the code between the check and the write: the same named refusal */
                $race = (int)($e->errorInfo[1] ?? 0) === 1062 ? wcc_tooling_code_owner($pdo, $code, $id) : null;
                if ($race === null) { throw $e; }
                $refuseTaken($code, $race);
            }
            $written = ['tooling_code' => $code, 'tooling_name' => $name, 'category' => $category !== '' ? $category : null,
                        'status' => $status, 'condition_rating' => $condition_rating, 'workshop_id' => $workshop_id,
                        'line_id' => $line_id, 'linked_equip_id' => $linked_equip_id, 'is_active' => $is_active];
            if ($id) {
                [$auditBefore, $auditAfter] = wcc_vault_diff($stored ?? [], $written);
                if ($stored !== null && $auditAfter) {
                    wcc_audit_log('tooling.update', 'toolings', (string)$id, $auditBefore, $auditAfter, 'Tooling vault');
                }
            } else {
                wcc_audit_log('tooling.create', 'toolings', (string)$pdo->lastInsertId(), null, $written, 'Tooling vault');
            }
            header('Location: /_eam/setup_vault_toolings.php');
            exit;
        }
    }

    /* DR-07 A15: a save given back to the form (a taken code) - shown once */
    $toolingFormBack = $_SESSION['tooling_form_back'] ?? null;
    unset($_SESSION['tooling_form_back']);

    $show_retired = isset($_GET['show_retired']);
    $sqlItems = "
        SELECT t.*, e.equip_name AS linked_equip_name
        FROM toolings t
        LEFT JOIN equipment e ON e.equip_id = t.linked_equip_id
        " . ($show_retired ? "" : "WHERE t.deleted_at IS NULL") . "
        ORDER BY t.deleted_at IS NULL DESC, t.tooling_id ASC
    ";
    /* OB1.5.0 (P1). $show_retired flips the WHERE, so the count has to use the same
       predicate or the pager would report a total the list cannot reach. */
    $pg = wcc_page_params(50);
    [$searchSql, $searchBind] = wcc_search_clause($pg['q'], [
        't.tooling_code', 't.tooling_name', 't.category', 't.tooling_type',
        't.barcode', 't.asset_tag', 't.serial_number', 't.status', 't.location', 'e.equip_name',
    ]);
    $vaultBase = ' FROM toolings t
                   LEFT JOIN equipment e ON e.equip_id = t.linked_equip_id
                   WHERE ' . ($show_retired ? '1=1' : 't.deleted_at IS NULL')
                 . ($searchSql ? ' AND ' . $searchSql : '');
    $c = $pdo->prepare('SELECT COUNT(*)' . $vaultBase);
    $c->execute($searchBind);
    $totalItems = (int)$c->fetchColumn();
    $stmt = $pdo->prepare('SELECT t.*, e.equip_name AS linked_equip_name' . $vaultBase
        . ' ORDER BY t.deleted_at IS NULL DESC, t.tooling_id ASC' . wcc_limit_clause($pg));
    $stmt->execute($searchBind);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $boms_by_tool = [];
    try {
        $bomRows = $pdo->query("
            SELECT b.bom_id, b.tooling_id, b.quantity, p.part_name, p.internal_code
            FROM tooling_bom b
            JOIN inventory_parts p ON p.part_id = b.part_id
            ORDER BY p.part_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($bomRows as $b) {
            $boms_by_tool[$b['tooling_id']][] = $b;
        }
    } catch (Throwable $e) {
        $boms_by_tool = [];
    }

    try {
        $equipment = $pdo->query("SELECT equip_id, equip_name FROM equipment WHERE deleted_at IS NULL ORDER BY equip_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $equipment = $pdo->query("SELECT equip_id, equip_name FROM equipment ORDER BY equip_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    $all_parts = wcc_parts_pickable($pdo);

    /* Unwrapped since 2026-10-21, like the queries around them: in empty catches a failed read left the edit form's
       dropdowns with "Unassigned" alone, and saving any tooling then cleared its workshop and line. */
    $workshops = $pdo->query("SELECT workshop_id, name FROM workshops ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $production_lines = $pdo->query("SELECT line_id, name FROM production_lines ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

    $code_rules = $pdo->query("SELECT * FROM uuid_rules WHERE target_entity = 'Tooling' ORDER BY category ASC")->fetchAll(PDO::FETCH_ASSOC);

    /* OP-59: the category suggestions are the categories in use, from the whole table (not this page of it) */
    $tooling_categories = wcc_tooling_categories_in_use($pdo);

    // Seed sensible defaults once (same idea as equipment UUID rules)
    if (empty($code_rules)) {
        $defaults = [
            ['Die', 'TL-DIE-', 3],
            ['Mold', 'TL-MLD-', 3],
            ['Fixture', 'TL-FIX-', 3],
            ['Jig', 'TL-JIG-', 3],
            ['Gauge', 'TL-GAU-', 3],
            ['Hand Tool', 'TL-HND-', 3],
            ['Cutting Tool', 'TL-CUT-', 3],
            ['Other', 'TL-GEN-', 3],
            ['GLOBAL_DEFAULT', 'TL-GEN-', 3],
        ];
        foreach ($defaults as $d) {
            // Advance serial past any existing codes with this prefix
            $like = $d[1] . '%';
            $st = $pdo->prepare("SELECT tooling_code FROM toolings WHERE tooling_code LIKE ? ORDER BY tooling_id DESC LIMIT 1");
            $st->execute([$like]);
            $last = $st->fetchColumn();
            $serial = 1;
            if ($last && preg_match('/(\d+)$/', (string)$last, $m)) {
                $serial = (int)$m[1] + 1;
            }
            $pdo->prepare("INSERT INTO uuid_rules (target_entity, category, prefix, serial_length, current_serial, random_chars, char_type) VALUES ('Tooling', ?, ?, ?, ?, 0, 'NUMERIC')")
                ->execute([$d[0], $d[1], $d[2], $serial]);
        }
        $code_rules = $pdo->query("SELECT * FROM uuid_rules WHERE target_entity = 'Tooling' ORDER BY category ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (PDOException $e) {
    wcc_user_error(__('error.load.page'), 'DB Error: ' . $e->getMessage()); /* was die() echoing the raw PDO message. Audit 2026-09-06 */
}

$csrf = wcc_csrf_token();
$statusClass = [
    'Available' => 'badge-low', 'In Use' => 'badge-high', 'Maintenance' => 'badge-normal',
    'Calibration Due' => 'badge-critical', 'Retired' => 'badge-normal',
];

$page_title = __('tooling.vault_title');
/* DR-01: the batch bar */
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../inc/batch_bar.php';
require_once __DIR__ . '/../inc/tooling_rules.php';
$extra_css = array_merge($extra_css ?? [], [wcc_asset('/css/wcc-batch-bar.css')]);
$extra_head = ($extra_head ?? '') . '<script src="' . htmlspecialchars(wcc_asset('/js/wcc-batch-bar.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
?>
    <style nonce="<?= WCC_CN ?>">
        /* DR-07 A15: a save the form gives back (a taken code), with the reason */
        .vault-form-error {
            margin: 0 0 14px;
            padding: 10px 12px;
            border: 1px solid var(--danger-border, rgba(239, 68, 68, 0.45));
            border-radius: 8px;
            background: var(--danger-bg, rgba(239, 68, 68, 0.12));
            color: var(--text-primary);
        }
        .vault-form-error[hidden] { display: none; }
        /* EXACT copy of setup_vault_equipment.php page styles — no width clamps */
        .vault-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }
        .layer-panel {
            background: transparent !important;
            border: 1px solid var(--panel-border) !important;
            border-radius: 8px;
            padding: 15px;
            box-shadow: none !important;
        }
        .layer-box h4, .layer-panel h4 {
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
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            backdrop-filter: blur(10px);
            animation: fadeIn 0.2s ease-out;
        }
        .filter-token span { font-weight: bold; color: var(--text-accent); }
        .filter-token-close { cursor: pointer; color: #ef4444; font-weight: bold; transition: transform 0.2s; }
        .filter-token-close:hover { transform: scale(1.2); }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
        .retired-row { opacity: 0.65; }
    </style>
    <script src="/js/bwip-js-min.js"></script>
    <script nonce="<?= WCC_CN ?>">
        
        function handleSearchInput(ev) {
            filterTable();
        }

        function filterTable() {
            var globalInput = document.getElementById("ledgerSearch");
            var globalFilter = globalInput ? globalInput.value.toUpperCase() : "";
            var table = document.querySelector(".data-table"); // Find the table
            if(!table) return;
            var tr = table.getElementsByClassName("parent-row");
            var colFilters = document.querySelectorAll(".col-filter");

            for (let i = 0; i < tr.length; i++) {
                let matchFound = true;
                let tds = tr[i].getElementsByTagName("td");

                const cellMatch = (typeof wccTableCellMatches === 'function')
                    ? wccTableCellMatches
                    : function (cell, q) {
                        const txt = (cell.textContent || cell.innerText || '').toUpperCase();
                        return txt.indexOf(String(q || '').toUpperCase()) !== -1;
                    };

                // Column filters
                for (let input of colFilters) {
                    let colIdx = parseInt(input.getAttribute("data-col"));
                    let q = input.value.toUpperCase();
                    if (q !== "") {
                        let cell = tds[colIdx];
                        if (cell && !cellMatch(cell, q)) { matchFound = false; break; }
                    }
                }

                // Dropdown Candy Filters
                if (typeof activeCandyFilters !== 'undefined') {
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
                }

                // Global filter
                if (matchFound && globalFilter !== "") {
                    let globalMatch = false;
                    for (let j = 0; j < tds.length; j++) {
                        if (tds[j] && cellMatch(tds[j], globalFilter)) { globalMatch = true; break; }
                    }
                    if (!globalMatch) matchFound = false;
                }

                if (matchFound) {
                    tr[i].style.display = "";
                } else {
                    tr[i].style.display = "none";
                    tr[i].classList.remove('is-expanded');
                    let nextRow = tr[i].nextElementSibling;
                    if (nextRow && nextRow.classList.contains('child-row')) {
                        nextRow.style.display = "none";
                    }
                }
            }
        
            if (typeof wccRefreshSearchMatchCount === 'function') {
                let anyColFilter = Array.from(colFilters).some(inp => inp.value !== "");
                wccRefreshSearchMatchCount(tr, globalFilter !== '' || anyColFilter);
            }
        }
    

        function openEditModal(data) {
            document.getElementById('f_tooling_id').value = data.tooling_id || '';
            document.getElementById('f_tooling_code').value = data.tooling_code || '';
            document.getElementById('f_tooling_name').value = data.tooling_name || '';
            document.getElementById('f_category').value = data.category || '';
            document.getElementById('f_tooling_type').value = data.tooling_type || '';
            document.getElementById('f_barcode').value = data.barcode || '';
            document.getElementById('f_asset_tag').value = data.asset_tag || '';
            document.getElementById('f_oem_brand').value = data.oem_brand || '';
            document.getElementById('f_oem_model').value = data.oem_model || '';
            document.getElementById('f_serial').value = data.serial_number || '';
            document.getElementById('f_status').value = data.status || 'Available';
            document.getElementById('f_condition').value = data.condition_rating || 'Good';
            document.getElementById('f_location').value = data.location || '';
            document.getElementById('f_workshop').value = data.workshop_id || '';
            document.getElementById('f_line').value = data.line_id || '';
            document.getElementById('f_linked_equip').value = data.linked_equip_id || '';
            document.getElementById('f_owner').value = data.owner_dept || '';
            document.getElementById('f_last_cal').value = data.last_calibration || '';
            document.getElementById('f_cal_due').value = data.calibration_due || '';
            document.getElementById('f_purchase').value = data.purchase_date || '';
            document.getElementById('f_cost').value = data.cost != null ? data.cost : '';
            document.getElementById('f_notes').value = data.notes || '';
            document.getElementById('f_is_active').checked = data.is_active == 1 || data.is_active === true || data.is_active === '1';
            document.getElementById('modalTitle').innerText = t('eam.setup_vault_toolings.modify_tooling_setup');
            document.getElementById('addModal').style.display = 'block';
        }

        function openAddModal() {
            document.getElementById('toolingForm').reset();
            document.getElementById('f_tooling_id').value = '';
            document.getElementById('f_is_active').checked = true;
            document.getElementById('f_status').value = 'Available';
            document.getElementById('f_condition').value = 'Good';
            document.getElementById('modalTitle').innerText = t('eam.setup_vault_toolings.register_new_tooling');
            document.getElementById('addModal').style.display = 'block';
        }

        const bomData = <?= json_encode($boms_by_tool, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function bomRowsForTool(toolingId) {
            if (!bomData) return [];
            if (bomData[toolingId] && bomData[toolingId].length) return bomData[toolingId];
            if (bomData[String(toolingId)] && bomData[String(toolingId)].length) return bomData[String(toolingId)];
            return [];
        }

        async function openBOMModal(toolingId, toolingName) {
            document.getElementById('bom_tooling_id').value = toolingId;
            document.getElementById('bomModalTitle').innerText = t('eam.setup_vault_toolings.manage_tool_bom_for', { name: toolingName });

            let tbody = document.getElementById('bomTableBody');
            tbody.innerHTML = '<tr><td colspan="4" data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:16px;">' + escapeHtml(t('common.loading')) + '</td></tr>';
            document.getElementById('bomModal').style.display = 'block';

            const esc = (typeof escapeHtml === 'function') ? escapeHtml : function (s) { return String(s ?? ''); };
            let rows = bomRowsForTool(toolingId);

            // Live refresh from API (same source as ledger) if page-cache is empty/stale
            try {
                const resp = await fetch('/api/get_tooling_bom.php?tooling_id=' + toolingId);
                const result = await resp.json();
                if (result.status === 'success' && Array.isArray(result.data)) {
                    rows = result.data.map(function (p) {
                        return {
                            bom_id: p.bom_id || 0,
                            internal_code: p.sku,
                            part_name: p.part_name,
                            quantity: p.quantity
                        };
                    });
                }
            } catch (e) { /* keep cached rows */ }

            tbody.innerHTML = '';
            if (rows.length > 0) {
                rows.forEach(function (bom) {
                    const removeCell = bom.bom_id
                        ? '<a href="?delete_bom_id=' + bom.bom_id + '&csrf=<?= wcc_csrf_token() ?>" class="pill-btn pill-danger pill-sm">' + escapeHtml(t('common.remove')) + '</a>'
                        : '';
                    tbody.innerHTML += '<tr>'
                        + '<td>' + esc(bom.internal_code) + '</td>'
                        + '<td>' + esc(bom.part_name) + '</td>'
                        + '<td>' + esc(bom.quantity) + '</td>'
                        + '<td>' + removeCell + '</td></tr>';
                });
            } else {
                tbody.innerHTML = '<tr><td colspan="4" data-cn="<?= WCC_CN ?>" data-css="text-align:center;">' + escapeHtml(t('eam.setup_vault_toolings.no_bom_parts')) + '</td></tr>';
            }
        }

        const LABEL_CSRF = <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        let toolingLabelSymbology = <?= json_encode($tooling_symbology, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        function toolingSymbologyLabel(v) {
            if (v === 'datamatrix') return t('equip.datamatrix');
            if (v === 'qrcode') return t('equip.qr_code');
            return t('eam.setup_vault_toolings.code_128');
        }

        function generateBarcodeNow() {
            var code = document.getElementById('f_tooling_code').value.trim();
            if (!code) {
                var cat = document.getElementById('f_category').value || 'Other';
                var map = {Die:'DIE',Mold:'MLD',Fixture:'FIX',Jig:'JIG',Gauge:'GAU','Hand Tool':'HND','Cutting Tool':'CUT',Other:'GEN'};
                code = 'TL-' + (map[cat] || 'GEN') + '-TMP';
            }
            var safe = code.replace(/[^A-Za-z0-9\-]/g, '');
            document.getElementById('f_barcode').value = 'BC-' + safe;
        }

        /** Persist tooling label code type (same API as equipment label settings). */
        async function saveToolingLabelSymbology(v) {
            v = (v || 'code128').toString();
            if (['code128', 'qrcode', 'datamatrix'].indexOf(v) === -1) v = 'code128';
            toolingLabelSymbology = v;
            var sel = document.getElementById('labelSymbology');
            if (sel) sel.value = v;
            try {
                var resp = await fetch('/_eam/equipment_labels.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'save_label_settings',
                        csrf: LABEL_CSRF,
                        settings: { tooling_label_symbology: v }
                    })
                });
                var res = await resp.json();
                if (res.status === 'success') {
                    var msg = t('eam.vault_equipment.code_type_saved', { code: toolingSymbologyLabel(v) });
                    if (typeof showToast === 'function') showToast(msg, 'success');
                    else if (typeof openWccAlert === 'function') openWccAlert(t('eam.setup_vault_toolings.saved'), msg);
                    else alert(msg);
                    return true;
                }
                var errMsg = res.message || t('eam.setup_vault_toolings.could_not_save_code_type');
                if (typeof showToast === 'function') showToast(errMsg, 'error');
                else alert(errMsg);
                return false;
            } catch (e) {
                if (typeof showToast === 'function') showToast(t('eam.vault_equipment.could_not_save_label_settings'), 'error');
                else alert(t('eam.vault_equipment.could_not_save_label_settings'));
                return false;
            }
        }

        function openBarcodePreview() {
            var val = (document.getElementById('f_barcode').value || document.getElementById('f_tooling_code').value || '').trim();
            var canvas = document.getElementById('barcodeCanvas');
            var err = document.getElementById('barcodeError');
            var payload = document.getElementById('barcodePayload');
            var title = document.getElementById('barcodeModalTitle');
            var sel = document.getElementById('labelSymbology');
            var symb = (sel && sel.value) ? sel.value : toolingLabelSymbology;
            if (['code128', 'qrcode', 'datamatrix'].indexOf(symb) === -1) symb = 'code128';

            if (!val) {
                err.style.display = 'block';
                err.innerText = t('eam.setup_vault_toolings.enter_barcode');
                document.getElementById('barcodeModal').style.display = 'block';
                return;
            }
            // Clear previous drawing so a failed render does not leave Code 128 on screen
            try {
                var ctx = canvas.getContext('2d');
                if (ctx) { ctx.clearRect(0, 0, canvas.width || 1, canvas.height || 1); }
            } catch (e0) {}

            payload.innerText = val;
            err.style.display = 'none';
            title.innerText = t('eam.vault_equipment.code_preview', { code: toolingSymbologyLabel(symb) });
            document.getElementById('barcodeModal').style.display = 'block';

            if (typeof bwipjs === 'undefined') {
                err.style.display = 'block';
                err.innerText = t('eam.setup_vault_toolings.bwip_missing');
                return;
            }
            try {
                var opts = { bcid: symb, text: val, scale: 3, includetext: symb === 'code128' };
                if (symb === 'code128') { opts.height = 12; opts.textxalign = 'center'; opts.scale = 2; }
                else { opts.includetext = false; }
                bwipjs.toCanvas(canvas, opts);
            } catch (e) {
                err.innerText = t('eam.vault_equipment.error_generating_code', { error: String(e) });
                err.style.display = 'block';
            }
        }

        function previewRowBarcode(payload) {
            // Preview uses saved/global symbology — do not clobber the edit form barcode
            // unless the modal form field is empty / matching.
            var f = document.getElementById('f_barcode');
            if (f) f.value = payload || f.value || '';
            var sel = document.getElementById('labelSymbology');
            if (sel) sel.value = toolingLabelSymbology;
            openBarcodePreview();
        }

        // ---- Tooling documents (list + upload) ----
        let docsToolingId = 0;

        function toolingDocIcon(type) {
            if (type === 'SOP') return '🛡️';
            if (type === 'Manual') return '📘';
            if (type === 'Diagram' || type === 'Drawing') return '📐';
            if (type === 'Calibration') return '📏';
            return '📄';
        }

        async function loadToolingDocsList() {
            var box = document.getElementById('toolingDocsList');
            if (!box || !docsToolingId) return;
            box.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:16px; color:var(--text-secondary);">' + escapeHtml(t('common.loading')) + '</div>';
            try {
                var resp = await fetch('/api/get_tooling_docs.php?tooling_id=' + docsToolingId);
                var result = await resp.json();
                var esc = (typeof escapeHtml === 'function') ? escapeHtml : function (s) { return String(s ?? ''); };
                if (result.status !== 'success') {
                    box.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="text-align:center; color:#ef4444; padding:16px;">' + esc(result.message || t('common.error')) + '</div>';
                    return;
                }
                if (!result.data || !result.data.length) {
                    box.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:16px; color:var(--text-secondary);">' + esc(t('eam.setup_vault_toolings.no_documents')) + '</div>';
                    return;
                }
                var html = '';
                result.data.forEach(function (d) {
                    var safePath = String(d.file_path || '').replace(/[^a-zA-Z0-9_\-.\/]/g, '');
                    html += '<a href="/_doc/' + esc(safePath) + '" target="_blank" rel="noopener" data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; padding:12px; margin-bottom:8px; background:rgba(255,255,255,0.05); border:1px solid rgba(255,255,255,0.1); border-radius:8px; text-decoration:none; color:inherit;">'
                        + '<div data-cn="<?= WCC_CN ?>" data-css="font-size:1.6em; margin-right:12px;">' + toolingDocIcon(d.doc_type) + '</div>'
                        + '<div data-cn="<?= WCC_CN ?>" data-css="flex:1; min-width:0;">'
                        + '<div data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; margin-bottom:4px;">' + esc(d.doc_title) + '</div>'
                        + '<div data-cn="<?= WCC_CN ?>" data-css="font-size:0.85em; color:var(--text-secondary);">' + esc(t('eam.setup_vault_toolings.doc_meta', { type: d.doc_type, by: d.uploaded_by })) + '</div>'
                        + '</div><div data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);">' + esc(t('common.open')) + ' ↗</div></a>';
                });
                box.innerHTML = html;
            } catch (e) {
                box.innerHTML = '<div data-cn="<?= WCC_CN ?>" data-css="text-align:center; color:#ef4444; padding:16px;">' + esc(t('eam.equipment.error_loading_docs')) + '</div>';
            }
        }

        function openToolingDocsModal(toolingId, toolingName) {
            docsToolingId = toolingId;
            document.getElementById('toolingDocsTitle').innerText = t('eam.setup_vault_toolings.documents_for', { name: toolingName });
            document.getElementById('doc_tooling_id').value = toolingId;
            document.getElementById('toolingDocUploadForm').reset();
            document.getElementById('doc_tooling_id').value = toolingId;
            document.getElementById('toolingDocsModal').style.display = 'block';
            loadToolingDocsList();
        }

        async function submitToolingDocUpload() {
            var form = document.getElementById('toolingDocUploadForm');
            if (!form.reportValidity()) return;
            var formData = new FormData(form);
            formData.set('entity', 'tooling');
            formData.set('tooling_id', String(docsToolingId));
            formData.set('csrf', LABEL_CSRF);
            var btn = document.getElementById('toolingDocUploadBtn');
            btn.disabled = true;
            btn.innerText = t('eam.setup_vault_toolings.uploading');
            try {
                var resp = await fetch('/api/upload_document.php', {
                    method: 'POST',
                    headers: LABEL_CSRF ? { 'X-CSRF-Token': LABEL_CSRF } : {},
                    body: formData
                });
                var res = await resp.json();
                if (res.status === 'success') {
                    if (typeof showToast === 'function') showToast(res.message, 'success');
                    else alert(res.message);
                    form.reset();
                    document.getElementById('doc_tooling_id').value = docsToolingId;
                    await loadToolingDocsList();
                } else {
                    if (typeof showToast === 'function') showToast(res.message || t('eam.setup_vault_toolings.upload_failed'), 'error');
                    else alert(res.message || t('eam.setup_vault_toolings.upload_failed'));
                }
            } catch (e) {
                if (typeof showToast === 'function') showToast(t('eam.setup_vault_toolings.upload_failed_reason', { reason: e.message }), 'error');
                else alert(t('eam.setup_vault_toolings.upload_failed_reason', { reason: e.message }));
            }
            btn.disabled = false;
            btn.innerText = '⬆️ ' + t('eam.setup_vault_toolings.upload_link_document');
        }
    
        // search match count init — show total on load
        (function () {
            function wccInitSearchMatchCount() {
                if (typeof filterTable === 'function') filterTable();
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', wccInitSearchMatchCount);
            } else {
                wccInitSearchMatchCount();
            }
        })();

        /* DR-07 A15: a save refused because its code is taken - the form opens again with what was typed and the reason */
        const toolingFormBack = <?= json_encode($toolingFormBack, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        document.addEventListener('DOMContentLoaded', function () {
            if (!toolingFormBack) { return; }
            openEditModal(toolingFormBack.data || {});
            if (!(toolingFormBack.data || {}).tooling_id) {
                document.getElementById('modalTitle').innerText = t('eam.setup_vault_toolings.register_new_tooling');
            }
            const box = document.getElementById('toolingFormError');
            box.textContent = toolingFormBack.error || '';
            box.hidden = false;
            document.getElementById('f_tooling_code').focus();
        });

        /* OP-59: a save refused because the category was not valid text of at most 80 characters */
        document.addEventListener('DOMContentLoaded', function () {
            var params = new URLSearchParams(window.location.search);
            if (params.get('msg') === 'code_taken') {
                params.delete('msg');
                var keep = params.toString();
                window.history.replaceState({}, document.title, window.location.pathname + (keep ? '?' + keep : ''));
            }
            if (params.get('msg') === 'category_invalid') {
                if (typeof showToast === 'function') showToast(t('eam.setup_vault_toolings.category_invalid'), 'error');
                params.delete('msg');
                var rest = params.toString();
                window.history.replaceState({}, document.title, window.location.pathname + (rest ? '?' + rest : ''));
            }
        });
    </script>
<?php include __DIR__ . '/../nav.php'; ?>
    <main class="dashboard-container">
        <div class="page-header">
            <h2>🔧 <?= __e('tooling.vault_title') ?></h2>
            <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:12px; align-items:center; flex-wrap:wrap; justify-content:flex-end;">
                <?php if (wcc_admin_panel_opens()): ?>
                <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
                <?php endif; ?>
                <?php if (can('view_toolings')): ?><a href="/_eam/toolings.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">📋 <?= __e('eam.setup_vault_toolings.ledger') ?></a><?php endif; ?>
                <div id="searchWrapper">
                    <div class="search-container" id="searchContainerOrig" data-cn="<?= WCC_CN ?>" data-css="display:inline-block; position:relative; width:100%;" >
                        <span data-cn="<?= WCC_CN ?>" data-css="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-secondary); pointer-events:none; font-size:1.1em;">🔍</span>
                        <input type="text" id="ledgerSearch" data-cn="<?= WCC_CN ?>" data-css="padding:8px 35px 8px 35px; border-radius:20px; border: 1px solid var(--text-accent); background:var(--input-bg); color:var(--text-primary); transition: all 0.3s; box-sizing: border-box;" data-on-keyup="handleSearchInput(event)"  placeholder="<?= __e('search.placeholder_vault') ?>">
                        
                    </div>
                </div>
                <button type="button" class="pill-btn pill-warning" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="document.getElementById('codeConfigModal').style.display='block'">⚙️ <?= __e('eam.setup_vault_toolings.code_configurator') ?></button>
                <?php if ($show_retired): ?>
                <a href="/_eam/setup_vault_toolings.php" class="pill-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; text-decoration:none;"><?= __e('eam.setup_vault_toolings.hide_retired') ?></a>
                <?php else: ?>
                <a href="/_eam/setup_vault_toolings.php?show_retired=1" class="pill-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap; text-decoration:none;"><?= __e('eam.setup_vault_toolings.show_retired') ?></a>
                <?php endif; ?>
                <button type="button" class="pill-btn pill-success" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;" data-on-click="openAddModal()">+ <?= __e('eam.setup_vault_toolings.add_tooling') ?></button>
            </div>
        </div>
        <div id="activeFiltersArea" data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; margin-bottom:15px; flex-wrap:wrap; min-height:30px; align-items:center;">
            <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
        </div>
        <?= wcc_pager_html($pg, $totalItems, 'toolings') ?>
        <table class="data-table" id="vaultTable">
            <thead>
                <tr>
                    <!-- Same column pattern as setup_vault_equipment.php (Code≈UUID, Name, Category, Status≈Criticality, Active, Actions) -->
                    <th  class="col-min"><?= __e('eam.setup_vault_toolings.code') ?></th>
                    <th  class="col-main"><?= __e('eam.setup_vault_toolings.name') ?></th>
                    <th  class="col-min"><?= __e('eam.setup_vault_toolings.category') ?></th>
                    <th  class="col-min"><?= __e('eam.setup_vault_toolings.status') ?></th>
                    <th  class="col-min"><?= __e('eam.setup_vault_toolings.active') ?></th>
                    <th class="col-min"><?= __e('eam.setup_vault_toolings.actions') ?></th>
                </tr>
                <tr class="filter-row">
                    <th><input type="text" class="col-filter" data-col="0" placeholder="<?= __e('eam.setup_vault_toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="1" placeholder="<?= __e('eam.setup_vault_toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="2" placeholder="<?= __e('eam.setup_vault_toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="3" placeholder="<?= __e('eam.setup_vault_toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th><input type="text" class="col-filter" data-col="4" placeholder="<?= __e('eam.setup_vault_toolings.filter') ?>" data-cn="<?= WCC_CN ?>" data-on-keyup="filterTable()" data-css="width:100%; box-sizing:border-box; padding:4px; border-radius:4px; border:1px solid var(--panel-border); background:rgba(0,0,0,0.1); color:var(--text-primary);"></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $i):
                $cid = (int)$i['tooling_id'];
                $retired = !empty($i['deleted_at']);
                $st = $i['status'] ?? 'Available';
                $badge = $statusClass[$st] ?? 'badge-normal';
                $bomCount = isset($boms_by_tool[$cid]) ? count($boms_by_tool[$cid]) : 0;
                $jsonData = htmlspecialchars(json_encode($i), ENT_QUOTES, 'UTF-8');

                $cal = $i['calibration_due'] ?? null;
                $calClass = '';
                $calPill = 'status-closed';
                $calLabel = !empty($cal) ? $cal : __('common.na');
                if ($cal) {
                    $ts = strtotime($cal . ' 23:59:59');
                    if ($ts !== false && $ts < time()) {
                        $calClass = 'cal-overdue';
                        $calPill = 'status-open'; // red candy
                        $calLabel = $cal . ' ⚠';
                        // Surface overdue on status badge when still "Available"
                        if ($st === 'Available') {
                            $st = 'Calibration Due';
                            $badge = $statusClass[$st] ?? 'badge-critical';
                        }
                    } elseif ($ts !== false && $ts < strtotime('+60 days')) {
                        $calClass = 'cal-soon';
                        $calPill = 'status-pending';
                    }
                }
            ?>
            <tr class="parent-row<?= $retired ? ' retired-row' : '' ?>" data-id="<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>">
                <td data-cn="<?= WCC_CN ?>" data-css="font-family: monospace; font-size: 0.8em; color: var(--text-secondary);">
                    <?php if (!$retired): ?><input type="checkbox" class="batch-select" value="<?= (int)$cid ?>" aria-label="<?= __e('batch.select_row', ['name' => (string)($i['tooling_name'] ?? '')]) ?>" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation()"><?php endif; ?>
                    <span class="row-arrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </span>
                    <?= htmlspecialchars($i['tooling_code'] ?? '') ?>
                </td>
                <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color: var(--text-accent);"><?= htmlspecialchars($i['tooling_name'] ?? '') ?></td>
                <td><?= !empty($i['category']) ? htmlspecialchars(__enum('tooling.category', $i['category'])) : __e('common.na') ?></td>
                <td data-search="|<?= htmlspecialchars(strtoupper($st)) ?>|<?= htmlspecialchars(mb_strtoupper(__enum('tooling.status', $st))) ?>|<?= $retired ? 'RETIRED|' : '' ?>">
                    <span class="<?= htmlspecialchars((string)($badge), ENT_QUOTES, 'UTF-8') ?> prio-badge"><?= $retired ? __e('eam.setup_vault_toolings.retired_suffix', ['status' => __enum('tooling.status', $st)]) : htmlspecialchars(__enum('tooling.status', $st)) ?></span>
                </td>
                <td data-search="<?= !empty($i['is_active']) ? '|YES|Y|ACTIVE|ONLINE|1|' : '|NO|N|INACTIVE|OFFLINE|0|' ?>">
                    <?= !empty($i['is_active']) ? '🟢 ' . __e('common.yes') : '🔴 ' . __e('common.no') ?>
                </td>
                <td>
                    <?php if (!$retired): ?>
                    <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openBOMModal(<?= $cid ?>, <?= wcc_jsa($i['tooling_name'] ?? '') ?>)" class="pill-btn pill-info pill-sm" data-css="margin-right: 5px;"><?= __e('eam.vault_equipment.manage_bom') ?></button>
                    <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openToolingDocsModal(<?= $cid ?>, <?= wcc_jsa($i['tooling_name'] ?? '') ?>)" class="pill-btn pill-info pill-sm" data-css="margin-right: 5px;"><?= __e('eam.setup_vault_toolings.docs') ?></button>
                    <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="openEditModal(<?= $jsonData ?>)" class="pill-btn pill-warning pill-sm" data-css="margin-right: 5px;"><?= __e('eam.vault_equipment.configure') ?></button>
                    <button type="button" data-cn="<?= WCC_CN ?>" data-on-click="event.stopPropagation(); previewRowBarcode(<?= htmlspecialchars(json_encode($i['barcode'] ?: $i['tooling_code']), ENT_QUOTES) ?>);" class="pill-btn pill-info pill-sm" title="<?= __e('eam.setup_vault_toolings.preview_barcode') ?>" data-css="margin-right: 5px;">🏷️</button>
                    <a href="#" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('eam.setup_vault_toolings.confirm_retire') ?>, 'setup_vault_toolings.php?retire_id=<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('eam.setup_vault_toolings.retire_tooling') ?>); return false;" class="pill-btn pill-danger pill-sm"><?= __e('eam.setup_vault_toolings.retire') ?></a>
                    <?php else: ?>
                    <a href="setup_vault_toolings.php?restore_id=<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>&csrf=<?= urlencode($csrf) ?>" class="pill-btn pill-success pill-sm"><?= __e('eam.setup_vault_toolings.restore') ?></a>
                    <?php endif; ?>
                </td>
            </tr>
            <tr class="child-row" id="acc-<?= htmlspecialchars((string)($cid), ENT_QUOTES, 'UTF-8') ?>">
                <td colspan="12">
                    <div class="child-content" data-cn="<?= WCC_CN ?>" data-css="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">
                        <div class="layer-panel">
                            <h4><?= __e('eam.setup_vault_toolings.identity_context') ?></h4>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.type_label') ?>:</strong> <span><?= htmlspecialchars(!empty($i['tooling_type']) ? $i['tooling_type'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.barcode') ?>:</strong> <span><?= htmlspecialchars(!empty($i['barcode']) ? $i['barcode'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.asset_tag') ?>:</strong> <span><?= htmlspecialchars(!empty($i['asset_tag']) ? $i['asset_tag'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.oem_brand') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_brand']) ? $i['oem_brand'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.oem_model') ?>:</strong> <span><?= htmlspecialchars(!empty($i['oem_model']) ? $i['oem_model'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.serial') ?>:</strong> <span><?= htmlspecialchars(!empty($i['serial_number']) ? $i['serial_number'] : __('common.na')) ?></span></div>
                        </div>
                        <div class="layer-panel">
                            <h4><?= __e('eam.setup_vault_toolings.allocation') ?></h4>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.machine') ?>:</strong> <span><?= htmlspecialchars(!empty($i['linked_equip_name']) ? $i['linked_equip_name'] : __('eam.setup_vault_toolings.unallocated_value')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('common.location') ?>:</strong> <span><?= htmlspecialchars(!empty($i['location']) ? $i['location'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.owner_dept') ?>:</strong> <span><?= htmlspecialchars(!empty($i['owner_dept']) ? $i['owner_dept'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.condition') ?>:</strong> <span><?= !empty($i['condition_rating']) ? htmlspecialchars(__enum('tooling.condition', $i['condition_rating'])) : __e('common.na') ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.parts_on_tool') ?>:</strong> <span><?= __e('eam.setup_vault_toolings.n_skus', ['n' => (int)$bomCount]) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.documents') ?>:</strong> <span><a href="#" data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent);" data-on-click="event.stopPropagation(); openToolingDocsModal(<?= $cid ?>, <?= wcc_jsa($i['tooling_name'] ?? '') ?>); return false;"><?= __e('eam.setup_vault_toolings.manage_docs') ?></a></span></div>
                        </div>
                        <div class="layer-panel">
                            <h4><?= __e('eam.setup_vault_toolings.metrology') ?></h4>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.last_cal') ?>:</strong> <span><?= htmlspecialchars(!empty($i['last_calibration']) ? $i['last_calibration'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.cal_due') ?>:</strong> <span class="cal-pill <?= htmlspecialchars((string)($calPill), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string)($calClass), ENT_QUOTES, 'UTF-8') ?>" data-cn="<?= WCC_CN ?>" data-css="padding:2px 8px; border-radius:10px; font-size:0.85em;"><?= htmlspecialchars($calLabel) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.purchase') ?>:</strong> <span><?= htmlspecialchars(!empty($i['purchase_date']) ? $i['purchase_date'] : __('common.na')) ?></span></div>
                            <div class="data-pair"><strong><?= __e('eam.setup_vault_toolings.notes') ?>:</strong> <span data-cn="<?= WCC_CN ?>" data-css="font-family:inherit;"><?= htmlspecialchars(!empty($i['notes']) ? $i['notes'] : __('common.na')) ?></span></div>
                        </div>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($items)): ?>
            <tr><td colspan="6" data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:24px; color:var(--text-secondary);"><?= __e('eam.setup_vault_toolings.no_tooling') ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </main>

    <!-- Configuration Modal (same pattern as equipment vault) -->
    <div id="addModal" class="modal">
      <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5);">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('addModal').style.display='none'">&times;</span>
        <h2 id="modalTitle"><?= __e('eam.setup_vault_toolings.register_tooling') ?></h2>
        <form method="POST" id="toolingForm">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="tooling_id" id="f_tooling_id">
            <div id="toolingFormError" class="vault-form-error" role="alert" hidden></div>

            <div class="vault-grid">
                <div class="layer-box">
                    <h4><?= __e('eam.setup_vault_toolings.layer_1_identity_context') ?></h4>
                    <label><?= __e('eam.setup_vault_toolings.tooling_code_leave_blank_to') ?></label>
                    <input type="text" name="tooling_code" id="f_tooling_code" placeholder="<?= __e('eam.setup_vault_toolings.e_g_tl_die_001') ?>">
                    <label><?= __e('eam.setup_vault_toolings.tooling_name') ?></label>
                    <input type="text" name="tooling_name" id="f_tooling_name" required>
                    <label for="f_category"><?= __e('eam.setup_vault_toolings.category') ?></label>
                    <input type="text" name="category" id="f_category" list="toolingCategoryList" maxlength="<?= (int)WCC_TOOLING_CATEGORY_MAX ?>" autocomplete="off" placeholder="<?= __e('eam.setup_vault_toolings.category_placeholder') ?>">
                    <datalist id="toolingCategoryList">
                        <?php foreach ($tooling_categories as $c): ?>
                        <option value="<?= htmlspecialchars((string)$c, ENT_QUOTES, 'UTF-8') ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <label><?= __e('eam.setup_vault_toolings.type_subtype') ?></label>
                    <input type="text" name="tooling_type" id="f_tooling_type">
                    <label><?= __e('eam.setup_vault_toolings.oem_brand') ?></label>
                    <input type="text" name="oem_brand" id="f_oem_brand">
                    <label><?= __e('eam.setup_vault_toolings.oem_model') ?></label>
                    <input type="text" name="oem_model" id="f_oem_model">
                    <label><?= __e('eam.setup_vault_toolings.serial_number') ?></label>
                    <input type="text" name="serial_number" id="f_serial">
                </div>

                <div class="layer-box">
                    <h4><?= __e('eam.setup_vault_toolings.layer_2_allocation_to_machine') ?></h4>
                    <label><?= __e('eam.setup_vault_toolings.allocated_equipment') ?></label>
                    <select name="linked_equip_id" id="f_linked_equip">
                        <option value=""><?= __e('eam.setup_vault_toolings.unallocated') ?></option>
                        <?php foreach ($equipment as $eq): ?>
                        <option value="<?= (int)$eq['equip_id'] ?>"><?= htmlspecialchars((string)$eq['equip_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?= __e('eam.setup_vault_toolings.location_crib') ?></label>
                    <input type="text" name="location" id="f_location">
                    <label><?= __e('eam.setup_vault_toolings.workshop') ?></label>
                    <select name="workshop_id" id="f_workshop">
                        <option value=""><?= __e('eam.setup_vault_toolings.unassigned') ?></option>
                        <?php foreach ($workshops as $w): ?>
                        <option value="<?= (int)$w['workshop_id'] ?>"><?= htmlspecialchars((string)$w['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?= __e('eam.setup_vault_toolings.production_line') ?></label>
                    <select name="line_id" id="f_line">
                        <option value=""><?= __e('eam.setup_vault_toolings.unassigned') ?></option>
                        <?php foreach ($production_lines as $l): ?>
                        <option value="<?= (int)$l['line_id'] ?>"><?= htmlspecialchars((string)$l['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?= __e('eam.setup_vault_toolings.owner_department') ?></label>
                    <input type="text" name="owner_dept" id="f_owner">
                    <label><?= __e('eam.setup_vault_toolings.status') ?></label>
                    <select name="status" id="f_status">
                        <?php foreach ($STATUSES as $s): ?>
                        <option value="<?= htmlspecialchars($s) ?>"><?= htmlspecialchars(__enum('tooling.status', $s)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label><?= __e('eam.setup_vault_toolings.condition') ?></label>
                    <select name="condition_rating" id="f_condition">
                        <?php foreach ($CONDITIONS as $c): ?>
                        <option value="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars(__enum('tooling.condition', $c)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div data-cn="<?= WCC_CN ?>" data-css="margin-top: 15px;">
                        <label data-cn="<?= WCC_CN ?>" data-css="display:inline-flex; align-items:center; cursor:pointer;">
                            <input type="checkbox" name="is_active" id="f_is_active" value="1" data-cn="<?= WCC_CN ?>" data-css="width:20px !important; margin:0 10px 0 0 !important; display:inline-block !important;" checked>
                            <span><?= __e('eam.setup_vault_toolings.active_issueable') ?></span>
                        </label>
                    </div>
                </div>

                <div class="layer-box">
                    <h4><?= __e('eam.setup_vault_toolings.layer_3_barcode_metrology') ?></h4>
                    <label><?= __e('eam.setup_vault_toolings.barcode_leave_blank_to_auto') ?></label>
                    <input type="text" name="barcode" id="f_barcode" placeholder="<?= __e('eam.setup_vault_toolings.e_g_bc_tl_die') ?>">
                    <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:8px; align-items:center; margin: 8px 0 12px; flex-wrap:wrap;">
                        <button type="button" class="pill-btn pill-info pill-sm" data-cn="<?= WCC_CN ?>" data-css="width:auto; margin:0;" data-on-click="generateBarcodeNow()"><?= __e('eam.setup_vault_toolings.generate_barcode') ?></button>
                        <label data-cn="<?= WCC_CN ?>" data-css="display:flex; align-items:center; gap: 8px; margin:0; font-weight:normal;">
                            <?= __e('eam.vault_equipment.label_generator') ?>
                            <select id="labelSymbology" title="<?= __e('eam.setup_vault_toolings.code_type_title') ?>" data-cn="<?= WCC_CN ?>" data-css="margin-left:auto; width:auto; padding:4px 8px;"
                                    data-on-change="saveToolingLabelSymbology(this.value)">
                                <option value="code128" <?= $tooling_symbology === 'code128' ? 'selected' : '' ?>><?= __e('eam.setup_vault_toolings.code_128') ?></option>
                                <option value="qrcode" <?= $tooling_symbology === 'qrcode' ? 'selected' : '' ?>><?= __e('equip.qr_code') ?></option>
                                <option value="datamatrix" <?= $tooling_symbology === 'datamatrix' ? 'selected' : '' ?>><?= __e('equip.datamatrix') ?></option>
                            </select>
                            <span data-cn="<?= WCC_CN ?>" data-css="cursor: pointer; font-size: 1.2em;" title="<?= __e('eam.vault_equipment.preview_label_code') ?>" data-on-click="openBarcodePreview()">🔲</span>
                        </label>
                    </div>
                    <label><?= __e('eam.setup_vault_toolings.asset_tag') ?></label>
                    <input type="text" name="asset_tag" id="f_asset_tag" placeholder="<?= __e('eam.setup_vault_toolings.auto_from_code_if_blank') ?>">
                    <label><?= __e('eam.setup_vault_toolings.last_calibration') ?></label>
                    <input type="date" name="last_calibration" id="f_last_cal">
                    <label><?= __e('eam.setup_vault_toolings.calibration_due') ?></label>
                    <input type="date" name="calibration_due" id="f_cal_due">
                    <label><?= __e('eam.setup_vault_toolings.purchase_date') ?></label>
                    <input type="date" name="purchase_date" id="f_purchase">
                    <label><?= __e('eam.setup_vault_toolings.cost') ?></label>
                    <input type="number" step="0.01" name="cost" id="f_cost">
                    <label><?= __e('eam.setup_vault_toolings.notes') ?></label>
                    <textarea name="notes" id="f_notes" rows="3"></textarea>
                    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.85em; margin-top:12px;">
                        <?= __('eam.setup_vault_toolings.after_save_use_manage_bom') ?>
                    </p>
                </div>
            </div>
            <button type="submit" class="pill-btn pill-success pill-block">💾 <?= __e('eam.setup_vault_toolings.save_tooling_configuration') ?></button>
        </form>
      </div>
    </div>

    <!-- BOM Modal — parts on the TOOL itself -->
    <div id="bomModal" class="modal">
      <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 700px;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('bomModal').style.display='none'">&times;</span>
        <h2 id="bomModalTitle"><?= __e('eam.setup_vault_toolings.manage_tool_bom') ?></h2>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em;"><?= __('eam.setup_vault_toolings.bom_intro') ?></p>

        <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:20px;">
            <thead>
                <tr>
                    <th><?= __e('eam.setup_vault_toolings.part_sku') ?></th>
                    <th><?= __e('eam.setup_vault_toolings.part_name') ?></th>
                    <th><?= __e('eam.setup_vault_toolings.quantity') ?></th>
                    <th><?= __e('eam.setup_vault_toolings.action') ?></th>
                </tr>
            </thead>
            <tbody id="bomTableBody"></tbody>
        </table>

        <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin-top:30px; border-top:1px solid var(--panel-border); padding-top:15px;"><?= __e('eam.setup_vault_toolings.add_part_to_tool_bom') ?></h4>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="add_bom">
            <input type="hidden" name="bom_tooling_id" id="bom_tooling_id">

            <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns: 2fr 1fr; gap:15px; align-items:end;">
                <div>
                    <label><?= __e('eam.setup_vault_toolings.select_part') ?></label>
                    <select name="part_id" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                        <?php foreach ($all_parts as $p): ?>
                            <option value="<?= (int)$p['part_id'] ?>"><?= htmlspecialchars((string)$p['part_name']) ?> (<?= htmlspecialchars((string)$p['internal_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label><?= __e('eam.setup_vault_toolings.quantity_per_tool') ?></label>
                    <input type="number" name="quantity" value="1" min="1" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                </div>
            </div>
            <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:20px;">+ <?= __e('eam.setup_vault_toolings.add_part_to_tool_bom') ?></button>
        </form>
      </div>
    </div>

    <!-- Tooling Documents Modal (list + upload) -->
    <div id="toolingDocsModal" class="modal">
      <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 720px;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('toolingDocsModal').style.display='none'">&times;</span>
        <h2 id="toolingDocsTitle"><?= __e('eam.setup_vault_toolings.documents') ?></h2>
        <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:0.9em;"><?= __('eam.setup_vault_toolings.docs_intro') ?></p>

        <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin:16px 0 10px;"><?= __e('eam.setup_vault_toolings.linked_documents') ?></h4>
        <div id="toolingDocsList" data-cn="<?= WCC_CN ?>" data-css="max-height:280px; overflow-y:auto; margin-bottom:20px;">
            <div data-cn="<?= WCC_CN ?>" data-css="text-align:center; padding:16px; color:var(--text-secondary);"><?= __e('common.loading') ?></div>
        </div>

        <h4 data-cn="<?= WCC_CN ?>" data-css="color:var(--text-accent); margin:20px 0 12px; border-top:1px solid var(--panel-border); padding-top:16px;"><?= __e('eam.setup_vault_toolings.upload_document') ?></h4>
        <form id="toolingDocUploadForm" enctype="multipart/form-data" data-cn="<?= WCC_CN ?>" data-on-submit="event.preventDefault(); submitToolingDocUpload();">
            <input type="hidden" name="tooling_id" id="doc_tooling_id" value="">
            <input type="hidden" name="entity" value="tooling">
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:12px;">
                <label><?= __e('eam.setup_vault_toolings.document_title') ?></label>
                <input type="text" name="doc_title" required placeholder="<?= __e('eam.setup_vault_toolings.e_g_die_setup_sop') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:12px;">
                <label><?= __e('eam.setup_vault_toolings.document_type') ?></label>
                <select name="doc_type" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    <option value="SOP"><?= __e('eam.setup_vault_toolings.safety_sop') ?></option>
                    <option value="Manual"><?= __e('eam.setup_vault_toolings.user_manual') ?></option>
                    <option value="Drawing"><?= __e('eam.setup_vault_toolings.drawing') ?></option>
                    <option value="Calibration"><?= __e('eam.setup_vault_toolings.calibration_cert') ?></option>
                    <option value="Diagram"><?= __e('eam.setup_vault_toolings.technical_diagram') ?></option>
                    <option value="Other"><?= __e('eam.setup_vault_toolings.other') ?></option>
                </select>
            </div>
            <div data-cn="<?= WCC_CN ?>" data-css="margin-bottom:16px;">
                <label><?= __e('eam.setup_vault_toolings.select_file_pdf_docx_txt') ?></label>
                <input type="file" name="doc_file" required accept=".pdf,.docx,.txt,.png,.jpg,.jpeg" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
            </div>
            <button type="submit" id="toolingDocUploadBtn" class="pill-btn pill-info pill-block">⬆️ <?= __('eam.setup_vault_toolings.upload_link_document') ?></button>
        </form>
      </div>
    </div>

    <!-- Code Configurator Modal (mirrors equipment UUID Configurator) -->
    <div id="codeConfigModal" class="modal">
      <div class="modal-content vault-modal-content" data-cn="<?= WCC_CN ?>" data-css="padding: 30px; box-shadow: 0 20px 40px rgba(0,0,0,0.5); max-width: 800px;">
        <span class="close" data-cn="<?= WCC_CN ?>" data-on-click="document.getElementById('codeConfigModal').style.display='none'">&times;</span>
        <h2>⚙️ <?= __e('eam.setup_vault_toolings.tooling_code_generation_rules') ?></h2>

        <div class="form-section" data-cn="<?= WCC_CN ?>" data-css="border-top:none; margin-top:0; padding-top:0;">
            <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin-bottom: 20px;"><?= __('eam.setup_vault_toolings.rules_intro') ?></p>

            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="background: rgba(0,0,0,0.1); padding: 15px; border-radius: 8px; border: 1px solid var(--panel-border);">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="add_code_rule">
                <div data-cn="<?= WCC_CN ?>" data-css="display:grid; grid-template-columns: 1fr 1fr; gap:15px; align-items:end;">
                    <div>
                        <label><?= __e('eam.setup_vault_toolings.category_target') ?></label>
                        <input type="text" name="rule_category" list="toolingCatList" placeholder="<?= __e('eam.setup_vault_toolings.e_g_die_fixture_or') ?>" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                        <datalist id="toolingCatList">
                            <?php foreach ($tooling_categories as $c): ?>
                            <option value="<?= htmlspecialchars((string)$c, ENT_QUOTES, 'UTF-8') ?>"></option>
                            <?php endforeach; ?>
                            <option value="GLOBAL_DEFAULT"></option>
                        </datalist>
                    </div>
                    <div>
                        <label><?= __e('eam.setup_vault_toolings.static_prefix') ?></label>
                        <input type="text" name="rule_prefix" placeholder="<?= __e('eam.setup_vault_toolings.e_g_tl_die') ?>" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div>
                        <label><?= __e('eam.setup_vault_toolings.auto_increment_serial_length') ?></label>
                        <input type="number" name="serial_length" value="3" min="1" max="10" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div>
                        <label><?= __e('eam.setup_vault_toolings.appended_random_chars_length') ?></label>
                        <input type="number" name="random_chars" value="0" min="0" max="10" required data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                    </div>
                    <div data-cn="<?= WCC_CN ?>" data-css="grid-column: span 2;">
                        <label><?= __e('eam.setup_vault_toolings.random_character_set_type') ?></label>
                        <select name="char_type" data-cn="<?= WCC_CN ?>" data-css="width:100%;">
                            <option value="NUMERIC" selected><?= __e('eam.setup_vault_toolings.numeric_only_0_9') ?></option>
                            <option value="ALPHANUMERIC"><?= __e('eam.setup_vault_toolings.alphanumeric_a_z_0_9') ?></option>
                            <option value="SPECIAL"><?= __e('eam.setup_vault_toolings.alphanumeric_special_characters') ?></option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="pill-btn pill-success pill-block" data-cn="<?= WCC_CN ?>" data-css="margin-top:15px;">+ <?= __e('eam.vault_equipment.create_rule') ?></button>
            </form>

            <h4 data-cn="<?= WCC_CN ?>" data-css="margin-top: 25px; color: var(--text-accent);"><?= __e('eam.vault_equipment.active_configuration_rules') ?></h4>
            <div data-cn="<?= WCC_CN ?>" data-css="overflow-x: auto;">
                <table class="data-table" data-cn="<?= WCC_CN ?>" data-css="font-size: 0.85em;">
                    <thead><tr><th><?= __e('eam.setup_vault_toolings.category_target_2') ?></th><th><?= __e('eam.setup_vault_toolings.generation_template') ?></th><th><?= __e('eam.setup_vault_toolings.current_serial') ?></th><th><?= __e('eam.setup_vault_toolings.act') ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($code_rules as $r): ?>
                        <tr>
                            <td data-cn="<?= WCC_CN ?>" data-css="font-weight:bold; color:var(--text-accent);"><?= htmlspecialchars((string)$r['category']) ?></td>
                            <td data-cn="<?= WCC_CN ?>" data-css="font-family:monospace;"><?= htmlspecialchars((string)$r['prefix']) ?>[{SERIAL:<?= (int)$r['serial_length'] ?>}]<?= ((int)$r['random_chars'] > 0) ? '-{RAND:' . (int)$r['random_chars'] . ':' . htmlspecialchars((string)$r['char_type']) . '}' : '' ?></td>
                            <td><?= (int)$r['current_serial'] ?></td>
                            <td><a href="#" data-cn="<?= WCC_CN ?>" data-on-click="openWccConfirm(<?= __jsa('eam.setup_vault_toolings.confirm_delete_rule') ?>, '?delete_rule_id=<?= (int)$r['rule_id'] ?>&csrf=<?= wcc_csrf_token() ?>', <?= __jsa('eam.vault_equipment.delete_rule') ?>); return false;" class="pill-btn pill-danger pill-sm">✕</a></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($code_rules)): ?>
                        <tr><td colspan="4" data-cn="<?= WCC_CN ?>" data-css="text-align:center;"><?= __e('eam.setup_vault_toolings.no_code_rules') ?></td></tr>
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
      </div>
    </div>

<script nonce="<?= WCC_CN ?>">
window.addEventListener('click', function(e) {
    if (e.target.classList && e.target.classList.contains('modal')) e.target.style.display = 'none';
});
</script>
<?= wcc_pager_script($pg, $totalItems) ?>
<?php /* DR-01: the batch bar over the live rows' boxes; sensitive fields (status, active) only with batch_sensitive_fields */
echo wcc_batch_bar_html('toolings', wcc_tooling_batch_fields($pdo), ['category', 'status', 'condition_rating', 'location'],
    true, can(WCC_BATCH_SENSITIVE_PERM), '#vaultTable .batch-select'); ?>
<script nonce="<?= WCC_CN ?>">
/* the vault's search, as the batch bar's "all N matching" sends it; while a column filter is set it is not offered */
window.wccBatchFilter = function () {
    if ([...document.querySelectorAll('#vaultTable .col-filter')].some(el => String(el.value || '').trim() !== '')) { return null; }
    return { q: new URL(window.location.href).searchParams.get('q') || '' };
};
</script>
</body>
</html>
