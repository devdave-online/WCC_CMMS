<?php
/**
 * Preventive maintenance - generate the work orders that are due (OP-89).
 *
 *   php scripts/pm_run.php              generate, record the run (the PM calendar shows it), audit it
 *   php scripts/pm_run.php --dry-run    report what would be generated, change nothing, record nothing
 *
 * A PM schedule makes its first work order when it is saved; every one after that comes from here. Schedule it ONCE
 * A DAY (David's choice, 2026-10-21: a daily task, with a "Generate due PM work orders" button on the PM calendar as
 * the manual fallback). Windows Task Scheduler, with the full php.exe path:
 *
 *   schtasks /Create /SC DAILY /ST 05:30 /TN "WCC PM work orders" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\scripts\pm_run.php"
 *
 * or cron:  30 5 * * *  php /path/to/wcc/scripts/pm_run.php
 *
 * Safe to run more often or by hand: it is idempotent (a schedule with open work is skipped, and a schedule moves to its
 * next due date when it fires), and one run at a time is enforced - a run that finds another in progress exits 0 and
 * says so. Run it away from midnight: "today" is read once at the start.
 *
 * Exit 0 = ran (or another run was in progress), 1 = it failed (the reason on stderr).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/pm_engine.php';
wcc_i18n_boot('en');

$dry = in_array('--dry-run', $argv, true);
try {
    $pdo = get_wcc_db_connection();
    $r = wcc_pm_run_recorded($pdo, 'task', null, $dry);
    if (!empty($r['busy'])) {
        echo "another PM run is in progress - nothing done\n";
        exit(0);
    }
    if (!$r['ok']) {
        fwrite(STDERR, 'PM run FAILED: ' . (string)($r['error'] ?? 'unknown') . "\n");
        exit(1);
    }
    printf("PM run%s: %d due, %d %s, %d skipped\n", $dry ? ' (dry run, nothing changed)' : '',
           $r['due'], $r['created'], $dry ? 'would be generated' : 'work order(s) generated', $r['skipped']);
    foreach ($r['details'] as $line) { echo '  ' . $line . "\n"; }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'PM run FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
