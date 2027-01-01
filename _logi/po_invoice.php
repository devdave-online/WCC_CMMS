<?php
/**
 * A purchase order's supplier invoice (2026-10-29).
 *
 *   GET /_logi/po_invoice.php?po_id=<id>
 *
 * uploads/invoices denies every HTTP request; this is the only way out, for the people the two pages that show an
 * invoice already show it to: Purchase Orders (approve or fulfil orders) and Purchase Requests (view requests). Only
 * the file the order records is served, by the order's id - a guessed file name opens nothing. A PDF opens in the
 * browser, an image as an image; nosniff and a sandbox policy either way.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
if (!can('approve_purchase_orders') && !can('fulfill_purchase_orders') && !can('view_purchase_requests')) {
    require_perm('approve_purchase_orders');   /* the standard refusal (403) */
}
require_once __DIR__ . '/../inc/db.php';

const PO_INVOICE_TYPES = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

$st = get_wcc_db_connection()->prepare("SELECT file_path, original_name FROM po_documents WHERE po_id = ? AND doc_type = 'invoice' ORDER BY doc_id DESC LIMIT 1");
$st->execute([(int)($_GET['po_id'] ?? 0)]);
$doc = $st->fetch(PDO::FETCH_ASSOC) ?: [];
$name = basename((string)($doc['file_path'] ?? ''));
$path = __DIR__ . '/../uploads/invoices/' . $name;
if (!preg_match('/^invoice_po\d+_\d+\.(pdf|png|jpg|jpeg|webp)$/', $name, $m) || !is_file($path)) {
    wcc_user_error(__('logi.purchase_requests.no_invoice'), '', 404);
}
$download = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)($doc['original_name'] ?? $name)) ?: $name;
header('Content-Type: ' . PO_INVOICE_TYPES[$m[1]]);
header('Content-Disposition: inline; filename="' . $download . '"');
header('X-Content-Type-Options: nosniff');
/* the evidence viewer's policy (_pcm/evidence.php): no script, and no `sandbox` - the browser's PDF viewer refuses to
   open inside one */
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'");
header('Cache-Control: private, no-store');
header('Content-Length: ' . filesize($path));
readfile($path);
exit;
