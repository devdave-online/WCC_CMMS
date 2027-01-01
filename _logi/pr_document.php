<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
/* Purchase Requests and Purchase Orders both offer this document on every line, so whoever opens either page may read it. It asked for
   approve_purchase_orders alone, and refused the people who raise and who receive (2027-01-01). Same rule as po_invoice.php. */
if (!can('view_purchase_requests') && !can('fulfill_purchase_orders')) {
    require_perm('approve_purchase_orders');   /* the standard refusal (403) */
}

if (!isset($_GET['po_id'])) {
    wcc_user_error(__('logi.pr_document.no_id'), '', 400);
}

$po_id = (int)($_GET['po_id'] ?? 0);

// Enterprise centralized DB (Phase 1 complete)
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/install.php';   /* wcc_site_name() - the name the wizard recorded */
require_once __DIR__ . '/../inc/currency.php';  /* OP-47: transaction / plant currency of the document */
$pdo = get_wcc_db_connection();

try {
    // Fetch PO
    $stmt = $pdo->prepare("
        SELECT p.*, v.vendor_name, v.primary_contact_name AS contact_name, v.contact_email AS email, u.username, u.email as requestor_email
        FROM purchase_orders p
        LEFT JOIN vendors_suppliers v ON p.vendor_id = v.vendor_id
        LEFT JOIN users u ON p.created_by = u.user_id
        WHERE p.po_id = ?
    ");
    $stmt->execute([$po_id]);
    $po = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$po) wcc_user_error(__('logi.pr_document.not_found'), '', 404);
    
    // Fetch Items
    $stmt = $pdo->prepare("
        SELECT i.*, COALESCE(i.part_name, p.part_name) AS part_name, p.internal_code   -- DR-01: the name the line was raised with
        FROM po_items i
        LEFT JOIN inventory_parts p ON i.part_id = p.part_id
        WHERE i.po_id = ?
    ");
    $stmt->execute([$po_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Fetch Audit Log
    $stmt = $pdo->prepare("
        SELECT l.*, u.username 
        FROM po_status_logs l
        LEFT JOIN users u ON l.changed_by = u.user_id
        WHERE l.po_id = ?
        ORDER BY l.created_at ASC
    ");
    $stmt->execute([$po_id]);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    wcc_user_error(__('error.load.page'), $e->getMessage());
}
$siteName = wcc_site_name($pdo);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(wcc_locale(), ENT_QUOTES, 'UTF-8') ?>" dir="<?= wcc_locale_dir() ?>">
<head>
<?= wcc_csp_script_tag() ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta charset="UTF-8">
    <title><?= __e('logi.pr_document.title', ['po' => $po['po_number']]) ?></title>
    <style nonce="<?= WCC_CN ?>">
        body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; background: #fff; color: #000; margin: 0; padding: 40px; }
        .doc-container { max-width: 800px; margin: 0 auto; border: 1px solid #ccc; padding: 40px; box-shadow: 0 0 10px rgba(0,0,0,0.1); }
        .header { display: flex; justify-content: space-between; border-bottom: 2px solid #000; padding-bottom: 20px; margin-bottom: 20px; }
        .header-left h1 { margin: 0; font-size: 24px; text-transform: uppercase; letter-spacing: 1px; }
        .header-left p { margin: 5px 0 0 0; font-size: 14px; color: #555; }
        .header-right { text-align: right; }
        .header-right h2 { margin: 0; font-size: 28px; color: #333; }
        .header-right p { margin: 5px 0 0 0; font-size: 14px; font-weight: bold; }
        
        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-bottom: 30px; }
        .info-block { border: 1px solid #ddd; padding: 15px; }
        .info-block h3 { margin: 0 0 10px 0; font-size: 12px; text-transform: uppercase; color: #666; border-bottom: 1px solid #eee; padding-bottom: 5px; }
        .info-block p { margin: 5px 0; font-size: 14px; }
        
        table { width: 100%; border-collapse: collapse; margin-bottom: 30px; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: left; font-size: 14px; }
        th { background: #f9f9f9; text-transform: uppercase; font-size: 12px; }
        .total-row td { font-weight: bold; background: #f1f1f1; }
        
        .audit-trail { border: 1px solid #ddd; padding: 15px; margin-bottom: 30px; }
        .audit-trail h3 { margin: 0 0 10px 0; font-size: 12px; text-transform: uppercase; color: #666; border-bottom: 1px solid #eee; padding-bottom: 5px; }
        .audit-item { font-size: 13px; margin: 5px 0; display: flex; justify-content: space-between; border-bottom: 1px dashed #eee; padding: 5px 0; }
        
        .footer { text-align: center; margin-top: 50px; font-size: 12px; color: #888; border-top: 1px solid #ddd; padding-top: 20px; }
        
        @media print {
            body { padding: 0; background: none; }
            .doc-container { border: none; box-shadow: none; padding: 0; }
            button.print-btn { display: none; }
        }
        
        .print-btn { background: #000; color: #fff; border: none; padding: 10px 20px; cursor: pointer; font-size: 14px; border-radius: 4px; display: block; margin: 0 auto 20px auto; }
        .print-btn:hover { background: #333; }
    </style>
</head>
<body>

<button class="print-btn" data-cn="<?= WCC_CN ?>" data-on-click="window.print()">🖨️ <?= __e('logi.pr_document.print') ?></button>

<div class="doc-container">
    <div class="header">
        <div class="header-left">
            <h1><?= htmlspecialchars($siteName) ?></h1>
        </div>
        <div class="header-right">
            <h2><?= __e('logi.pr_document.purchase_requisition') ?></h2>
            <p><?= __e('logi.pr_document.document_no', ['no' => $po['po_number']]) ?></p>
            <p data-cn="<?= WCC_CN ?>" data-css="color:#666;"><?= __e('logi.pr_document.date', ['date' => wcc_date('F j, Y', strtotime((string)$po['created_at']))]) ?></p>
        </div>
    </div>
    
    <div class="info-grid">
        <div class="info-block">
            <h3><?= __e('logi.pr_document.vendor_information') ?></h3>
            <p><strong><?= htmlspecialchars($po['vendor_name'] ?? __('logi.pr_document.unknown_vendor')) ?></strong></p>
            <p><?= __e('logi.pr_document.contact', ['name' => $po['contact_name'] ?? __('common.na')]) ?></p>
            <p><?= __e('logi.pr_document.email', ['email' => $po['email'] ?? __('common.na')]) ?></p>
        </div>
        <div class="info-block">
            <h3><?= __e('logi.pr_document.requisition_details') ?></h3>
            <p><strong><?= __e('logi.pr_document.requestor') ?></strong> <?= htmlspecialchars($po['username'] ?? '') ?></p>
            <p><strong><?= __e('logi.pr_document.routing_level') ?></strong> <?= htmlspecialchars(__enum('po.approval', (string)$po['approval_level'])) ?></p>
            <p><strong><?= __e('logi.pr_document.current_status') ?></strong> <?= htmlspecialchars(__enum('po.status', $po['status'])) ?></p>
        </div>
    </div>
    
    <table>
        <thead>
            <tr>
                <th><?= __e('logi.pr_document.item_code') ?></th>
                <th><?= __e('logi.pr_document.description') ?></th>
                <th><?= __e('logi.pr_document.qty_ordered') ?></th>
                <th><?= __e('logi.pr_document.qty_received') ?></th>
                <th><?= __e('logi.pr_document.unit_price') ?></th>
                <th><?= __e('logi.pr_document.line_total') ?></th>
            </tr>
        </thead>
        <tbody>
            <?php
            /* OP-47: each line in its own currency, converted into the document's transaction currency with the
               rate stored on the line; the grand total is the order's total in that currency, then its plant
               amount. A document stored before 0067 with mixed lines shows the old plain sum, marked. */
            $mv = wcc_po_money_view($po, $items);
            $calculated_total = 0;
            foreach($items as $itm):
                $line_src = $itm['ordered_qty'] * $itm['unit_price'];
                $line_txn = $itm['line_total_txn'] !== null ? (float)$itm['line_total_txn'] : null;
                $calculated_total += ($mv['txn'] !== null && $line_txn !== null) ? $line_txn : $line_src;
                $sameCur = $mv['txn'] === null || wcc_fx_norm($itm['currency'] ?? null) === $mv['txn'];
            ?>
            <tr>
                <td><?= htmlspecialchars($itm['internal_code'] ?? __('common.na')) ?></td>
                <td><?= htmlspecialchars($itm['part_name'] ?? __('logi.pr_document.unknown_part')) ?></td>
                <td><?= htmlspecialchars((string)$itm['ordered_qty']) ?></td>
                <td><?= htmlspecialchars((string)$itm['received_qty']) ?></td>
                <td><?= number_format((float)$itm['unit_price'], 2) ?> <?= htmlspecialchars((string)($itm['currency'] ?? 'USD')) ?></td>
                <td class="fx-line-total">
                    <?php if ($sameCur): ?>
                        <?= number_format($line_src, 2) ?> <?= htmlspecialchars((string)($mv['txn'] ?? ($itm['currency'] ?? 'USD'))) ?>
                    <?php else: ?>
                        <?= htmlspecialchars($line_txn !== null ? wcc_fx_money($line_txn, $mv['txn']) : __('logi.fx.rate_missing_short')) ?><br>
                        <span data-cn="<?= WCC_CN ?>" data-css="font-size:12px; color:#666;"><?= htmlspecialchars(wcc_fx_money((float)$line_src, (string)$itm['currency'])) ?><?= $itm['fx_rate_to_txn'] !== null ? ' · ' . __e('logi.fx.line_rate', ['from' => (string)$itm['currency'], 'rate' => wcc_fx_rate_label((float)$itm['fx_rate_to_txn']), 'to' => (string)$mv['txn']]) : '' ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align: right;"><?= __e('logi.pr_document.grand_total') ?></td>
                <td class="fx-grand-total" data-fx-state="<?= htmlspecialchars((string)$mv['state']) ?>"><?= htmlspecialchars((string)$mv['total']) ?></td>
            </tr>
            <?php if ($po['total_plant'] !== null && (string)$po['plant_currency'] !== (string)$po['transaction_currency']): ?>
            <tr class="total-row">
                <td colspan="5" data-cn="<?= WCC_CN ?>" data-css="text-align: right;"><?= __e('logi.fx.total_plant') ?></td>
                <td class="fx-grand-plant"><?= htmlspecialchars((string)$mv['plant']) ?></td>
            </tr>
            <?php endif; ?>
        </tbody>
    </table>
    <p class="fx-doc-state" data-cn="<?= WCC_CN ?>" data-css="font-size:13px; color:#555; margin:-20px 0 30px;">
        <strong><?= htmlspecialchars((string)$mv['chip']) ?></strong><?= $mv['rates'] !== null ? ' · ' . htmlspecialchars((string)$mv['rates']) : '' ?><?= !empty($po['fx_note']) ? ' · ' . htmlspecialchars((string)$po['fx_note']) : '' ?>
    </p>

    <div class="audit-trail">
        <h3><?= __e('logi.pr_document.iatf_vda_compliance_audit_trail') ?></h3>
        <?php if(count($logs) > 0): ?>
            <?php foreach($logs as $log): ?>
                <div class="audit-item">
                    <span><strong><?= htmlspecialchars((string)$log['created_at']) ?></strong></span>
                    <span><?= __e('logi.pr_document.action', ['action' => __enum('po.action', (string)$log['action_type'])]) ?> <?php if($log['status_to']) echo "(&rarr; " . htmlspecialchars(__enum('po.status', $log['status_to'])) . ")"; ?></span>
                    <span><?= __e('logi.pr_document.user') ?> <strong><?= htmlspecialchars($log['username'] ?? __('logi.pr_document.system_user')) ?></strong></span>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p data-cn="<?= WCC_CN ?>" data-css="font-size:13px; color:#888;"><?= __e('logi.pr_document.no_logs') ?></p>
        <?php endif; ?>
    </div>
    
    <div class="footer">
        <?= __e('logi.pr_document.footer_generated', ['site' => $siteName]) ?><br>
        <?= __e('logi.pr_document.signature_hash', ['hash' => hash('sha256', $po['po_number'] . $po['created_at'] . $calculated_total)]) ?>
    </div>
</div>

</body>
</html>

