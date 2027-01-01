<?php
/**
 * The finished checklists of the previous day as Excel files, for the server's scheduler (OP-115, David 2026-12-24).
 *
 *   php scripts/ppcl_nightly_export.php [--date=YYYY-MM-DD] [--dry-run]
 *
 * It is switched on, and the folder chosen, in Process Parameters -> Module settings; while it is off this script says so and does
 * nothing. --date: another day than yesterday, for a night that was missed. --dry-run: only names the files. Running it again
 * replaces the same files. Run it as an account that may write to the folder, with the web server's WCC_DB_* variables.
 *
 * Windows Task Scheduler (the settings page shows the line with the paths of the server):
 *
 *   schtasks /Create /SC DAILY /ST 01:00 /TN "WCC checklists to Excel" /TR "C:\path\to\php.exe C:\path\to\wcc\scripts\ppcl_nightly_export.php"
 *
 * or cron:  0 1 * * *  php /path/to/wcc/scripts/ppcl_nightly_export.php
 *
 * Exit 0 = ran, or it is off; 1 = it failed (the reason on stderr; the settings page shows it too); 2 = a wrong option.
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/i18n.php';
wcc_i18n_boot('en');
require_once __DIR__ . '/../inc/ppcl_nightly.php';

$day = date('Y-m-d', strtotime('yesterday'));
$dry = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--dry-run') { $dry = true; continue; }
    $d = str_starts_with($a, '--date=') ? ppcl_nightly_day(substr($a, 7)) : null;
    if ($d === null) {
        fwrite(STDERR, "usage: php scripts/ppcl_nightly_export.php [--date=YYYY-MM-DD, not after today] [--dry-run]\n");
        exit(2);
    }
    $day = $d;
}
try {
    $r = ppcl_nightly_run(get_wcc_db_connection(), $day, 'task', null, $dry);
    if ($r['error'] === 'off') {
        echo "the nightly Excel export is off (Process Parameters, Module settings) - nothing done\n";
        exit(0);
    }
    if ($r['error'] === 'busy') {
        echo "another export is running - nothing done\n";
        exit(0);
    }
    foreach ($r['files'] as $f) { echo '  ' . $f . "\n"; }
    foreach ($r['failed'] as $f) { fwrite(STDERR, '  not written: ' . $f . "\n"); }
    if (!$r['ok']) {
        fwrite(STDERR, 'checklists to Excel, ' . $day . ' FAILED: ' . ppcl_nightly_error_text($r['error']) . "\n");
        exit(1);
    }
    printf("checklists to Excel, %s%s: %d checklist(s) in %d file(s)\n", $day, $dry ? ' (dry run, nothing written)' : '', $r['records'], count($r['files']));
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'checklists to Excel FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
