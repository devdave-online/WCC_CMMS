<?php
/**
 * Take a rotating snapshot, for the server's scheduler (OP-100 C, David 2026-11-04).
 *
 *   php scripts/backup_run.php
 *
 * The same thing as "Take a rotating snapshot now" on Admin Panel -> Backup & Data, through the same function,
 * wcc_auto_backup_run() in inc/dbadmin.php: a full dump in backups/ named *_auto.sql, the older rotating ones removed down
 * to "Keep last N rotating snapshots", the last snapshot (or its error) recorded for that page, and the audit row. Only
 * the audit row's mode differs: 'task' instead of 'auto-now'. Run it as the web server's account, with the WCC_DB_* variables.
 *
 * Windows Task Scheduler, with the full php.exe path:
 *
 *   schtasks /Create /SC DAILY /ST 04:30 /TN "WCC rotating snapshot" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\scripts\backup_run.php"
 *
 * or cron:  30 4 * * *  php /path/to/wcc/scripts/backup_run.php
 *
 * Exit 0 = a snapshot was taken (its name is printed), 1 = it failed (the reason on stderr; the page shows it too).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/dbadmin.php';

try {
    $r = wcc_auto_backup_run('task');
    if (!$r['ok']) {
        fwrite(STDERR, 'rotating snapshot FAILED: ' . (string)($r['error'] ?? 'unknown') . "\n");
        exit(1);
    }
    printf("rotating snapshot: %s, %d KB, %d older one(s) removed\n", (string)$r['filename'], (int)round($r['bytes'] / 1024), (int)$r['pruned']);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'rotating snapshot FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
