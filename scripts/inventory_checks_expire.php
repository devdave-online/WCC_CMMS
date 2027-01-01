<?php
/**
 * Inventory checks - expire every open check whose time window has ended.
 *
 *   php scripts/inventory_checks_expire.php
 *
 * Nothing depends on this being scheduled: every request that touches checks (the Inventory checks page, the
 * Admin Panel's time-locked view, api/inventory_check.php) expires due checks first. Scheduling it (Windows Task
 * Scheduler with the full php.exe path, or cron, e.g. every 15 minutes) makes the expiry - the EXPIRED status, its
 * audit row and the notification to the people who should have finished the check - arrive on time even when
 * nobody opens a page. Idempotent: a check is expired, and notified about, exactly once.
 *
 * Exit 0 = ran (the count is printed), 1 = it failed (the reason on stderr).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/inventory_checks.php';
wcc_i18n_boot('en');

try {
    $pdo = get_wcc_db_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $n = invc_expire_due($pdo);
    $open = (int)$pdo->query("SELECT COUNT(*) FROM inventory_checks WHERE status = 'open'")->fetchColumn();
    printf("inventory checks: %d expired now, %d still open\n", $n, $open);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'inventory check expiry FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
