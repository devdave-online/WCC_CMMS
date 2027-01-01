<?php

require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/i18n.php';  /* __() / __enum() below - loaded here, not assumed */
// Details for the inventory audit overlay — same permission as the audit page.
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../rbac.php';

/* One styled line of fragment text: the inventory audit page inserts this markup as it is. */
function wcc_audit_note(string $text, string $css = 'color:#ef4444;'): string
{
    return '<div data-cn="' . WCC_CN . '" data-css="' . $css . '">' . htmlspecialchars($text) . '</div>';
}
/* A label/value cell of the 4-column summary grid. $valueHtml is already escaped. */
function wcc_audit_cell(string $label, string $valueHtml, string $valueCss = 'color:var(--text-primary);'): string
{
    return '<div><strong data-cn="' . WCC_CN . '" data-css="color:var(--text-secondary); display:block; font-size:0.85em; text-transform:uppercase;">'
        . htmlspecialchars($label) . '</strong><span data-cn="' . WCC_CN . '" data-css="' . $valueCss . '">' . $valueHtml . '</span></div>';
}
/* Money in its own currency, as the inventory page shows it: "12.50 EUR". */
function wcc_audit_money(float $amount, string $currency): string
{
    return number_format($amount, 2) . ' ' . htmlspecialchars($currency);
}

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    die(wcc_audit_note(__('common.access_denied')));
}
if (!can('view_inventory')) {
    http_response_code(403);
    die(wcc_audit_note(__('logi.audit_details.denied')));
}

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

$type = $_GET['type'] ?? '';
$id = (int)($_GET['id'] ?? 0);

if (!$type || !$id) {
    http_response_code(400);
    die(wcc_audit_note(__('logi.audit_details.invalid')));
}

$grid = '<div data-cn="' . WCC_CN . '" data-css="display:grid; grid-template-columns: repeat(4, 1fr); gap:15px; margin-bottom: 15px;">';

try {
    if ($type === 'work_orders') {
        $stmt = $pdo->prepare("
            SELECT w.*, e.equip_name as equipment_name, COALESCE(NULLIF(u.full_name, ''), u.username) AS assigned_user
            FROM work_orders w
            LEFT JOIN equipment e ON w.equipment_id = e.equip_id
            LEFT JOIN users u ON w.assigned_to = u.user_id
            WHERE w.wo_id = ?
        ");
        $stmt->execute([$id]);
        $wo = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$wo) {
            http_response_code(404);
            die(wcc_audit_note(__('logi.audit_details.wo_not_found')));
        }

        $badgeStyle = 'background:rgba(255,255,255,0.1);';
        if ($wo['status'] === 'Completed') $badgeStyle = 'background:rgba(16,185,129,0.2); color:#10b981; border:1px solid #10b981;';
        if ($wo['status'] === 'In Progress') $badgeStyle = 'background:rgba(59,130,246,0.2); color:#3b82f6; border:1px solid #3b82f6;';

        echo $grid;
        echo wcc_audit_cell(__('logi.audit_details.wo_title'), htmlspecialchars((string)$wo['title']));
        echo wcc_audit_cell(__('common.equipment'), htmlspecialchars($wo['equipment_name'] ?? __('common.na')));
        echo wcc_audit_cell(__('logi.audit_details.assigned_tech'), htmlspecialchars($wo['assigned_user'] ?? __('logi.audit_details.unassigned')));
        echo wcc_audit_cell(__('logi.audit_details.status'), htmlspecialchars(__enum('wo.status', (string)$wo['status'])),
            'padding:2px 8px; border-radius:12px; font-size:0.85em; font-weight:bold; ' . $badgeStyle);
        echo '</div>';

        if (!empty($wo['description'])) {
            echo '<div data-cn="' . WCC_CN . '" data-css="margin-top:10px; padding:15px; background:rgba(0,0,0,0.2); border-radius:8px; border-left:3px solid var(--text-accent);">';
            echo '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-secondary); font-size:0.85em; text-transform:uppercase;">' . __e('logi.audit_details.instructions') . '</strong><br>';
            echo '<span data-cn="' . WCC_CN . '" data-css="color:var(--text-primary); font-size:0.95em;">' . nl2br(htmlspecialchars((string)$wo['description'])) . '</span>';
            echo '</div>';
        }

    } elseif ($type === 'purchase_orders') {
        $stmt = $pdo->prepare("
            SELECT p.*, v.vendor_name
            FROM purchase_orders p
            LEFT JOIN vendors_suppliers v ON p.vendor_id = v.vendor_id
            WHERE p.po_id = ?
        ");
        $stmt->execute([$id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$po) {
            http_response_code(404);
            die(wcc_audit_note(__('logi.audit_details.po_not_found')));
        }

        $itemsStmt = $pdo->prepare("
            SELECT pi.*, p.part_name, p.internal_code
            FROM po_items pi
            LEFT JOIN inventory_parts p ON pi.part_id = p.part_id
            WHERE pi.po_id = ?
        ");
        $itemsStmt->execute([$id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        /* OP-47: the order's total in its transaction currency and, when that is not the plant currency, its
           plant amount; an order stored before 0067 with mixed lines shows the old plain sum, marked. This used
           to name a currency only when the lines agreed (and before that printed "$"). */
        require_once __DIR__ . '/../inc/currency.php';
        $mv = wcc_po_money_view($po, $items);
        $totalHtml = htmlspecialchars((string)$mv['total']) . ($mv['plant'] !== null ? '<br>' . htmlspecialchars((string)$mv['plant']) : '')
            . ($mv['state'] !== 'fixed' ? '<br>' . htmlspecialchars((string)$mv['chip']) : '');

        echo $grid;
        echo wcc_audit_cell(__('logi.audit_details.po_number'), htmlspecialchars((string)$po['po_number']));
        echo wcc_audit_cell(__('logi.audit_details.vendor'), htmlspecialchars($po['vendor_name'] ?? __('common.unknown')));
        echo wcc_audit_cell(__('logi.audit_details.total_amount'), $totalHtml, 'color:var(--text-accent); font-family:monospace; font-size:1.1em;');
        echo wcc_audit_cell(__('logi.audit_details.status'), htmlspecialchars(__enum('po.status', (string)$po['status'])));
        echo '</div>';

        if ($items) {
            echo '<table class="items-table" data-cn="' . WCC_CN . '" data-css="background:rgba(0,0,0,0.2); border-radius:8px; overflow:hidden;">';
            echo '<thead><tr><th>' . __e('logi.audit_details.sku') . '</th><th>' . __e('logi.audit_details.part_name') . '</th><th>'
                . __e('logi.audit_details.ordered') . '</th><th>' . __e('logi.audit_details.received') . '</th><th>'
                . __e('logi.audit_details.unit_price') . '</th><th>' . __e('logi.audit_details.status') . '</th></tr></thead><tbody>';
            foreach ($items as $i) {
                echo '<tr>';
                echo '<td data-cn="' . WCC_CN . '" data-css="color:var(--text-accent);">' . htmlspecialchars((string)$i['internal_code']) . '</td>';
                echo '<td>' . htmlspecialchars((string)$i['part_name']) . '</td>';
                echo '<td>' . (int)$i['ordered_qty'] . '</td>';
                echo '<td>' . (int)$i['received_qty'] . '</td>';
                echo '<td data-cn="' . WCC_CN . '" data-css="font-family:monospace;">' . wcc_audit_money((float)$i['unit_price'], (string)($i['currency'] ?? 'USD')) . '</td>';
                echo '<td>' . htmlspecialchars(__enum('po.item_status', (string)$i['status'])) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

    } else {
        echo wcc_audit_note(__('logi.audit_details.not_available'), 'color:var(--text-secondary);');
    }
} catch (Exception $e) {
    /* the reason goes to the log, not to the page: it used to print the exception message */
    error_log('[WCC audit details] ' . $e->getMessage());
    http_response_code(500);
    echo wcc_audit_note(__('logi.inventory_audit.load_failed'));
}
