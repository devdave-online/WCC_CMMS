<?php
/**
 * A folder of uploads that the web server never serves: made when missing, with a deny-all .htaccess, and read only
 * through a page that checks permission (the checklist photos through /_maint/wo_photo.php, supplier invoices through
 * /_logi/po_invoice.php).
 *
 * Shared since 2026-10-29. Both folders were missing on this box - every checklist photo and every invoice upload died
 * on the move ("Something went wrong") - and both were meant to be served straight from the web root to anyone with
 * the address. False when the folder cannot be made safe: the caller then stores nothing and says so.
 */
function wcc_private_dir_ready(string $dir, string $note): bool
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, '# ' . str_replace(["\r", "\n"], ' ', $note) . "\nRequire all denied\nOptions -ExecCGI -Indexes\n");
    }
    return is_file($ht) && preg_match('/^\s*Require\s+all\s+denied\s*$/mi', (string)file_get_contents($ht)) === 1;
}
