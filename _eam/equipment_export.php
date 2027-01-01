<?php
/**
 * The equipment register as an Excel file (OP-108): every machine the list shows with the filters and search the person
 * has set - all of them, not only the loaded page - in the list's order. Posted by js/equipment-export.js from
 * _eam/equipment.php and _eam/setup_vault_equipment.php; the rules and columns are inc/equipment_export.php's.
 *
 *   POST csrf, view = {page, q, text, workshops[], lines[], categories[], cols[[field, text]]} as JSON
 *
 * Readable by whoever may open one of the two lists; each download is in the audit trail.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
if (!can('manage_equipment')) { require_perm('view_equipment'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/equipment_export.php';
require_once __DIR__ . '/../inc/xlsx.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: /_eam/equipment.php', true, 303);
    exit;
}
wcc_csrf_require();

$view = wcc_equipment_view_clean(json_decode(is_string($_POST['view'] ?? null) ? $_POST['view'] : '', true));
/* the vault's list belongs to those who may open the vault */
if ($view['page'] === 'vault') { require_perm('manage_equipment'); }

try {
    $pdo = get_wcc_db_connection();
    $items = wcc_equipment_view_rows($pdo, $view);
    $sheet = wcc_equipment_export_sheet($pdo, $items, ['checks' => can('manage_inventory_checks'), 'remarks' => can('manage_equipment')]);
    $file = wcc_xlsx_write($sheet['rows'], __('nav.equipment'), ['text' => $sheet['text'], 'widths' => $sheet['widths'], 'freeze' => true]);
} catch (PDOException $e) {
    wcc_user_error(__('error.load.equipment'), $e->getMessage());
}

wcc_audit_log('equipment.export', 'equipment', $view['page'], null,
    ['rows' => count($items)] + (wcc_equipment_view_filtered($view) ? ['filter' => array_filter(array_diff_key($view, ['page' => 1]))] : []), 'Equipment list to Excel');
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="equipment_' . date('Y-m-d') . '.xlsx"');
header('Content-Length: ' . strlen($file));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $file;
