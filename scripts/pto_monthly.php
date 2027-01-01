<?php
/**
 * Monthly leave days - add what is due (OP-110).
 *
 *   php scripts/pto_monthly.php              add the monthly days that are due, and open a new year
 *   php scripts/pto_monthly.php --dry-run    say what is due, change nothing
 *
 * Not needed for the days to be added: the first signed-in request after midnight does the same. This script is for sites
 * that prefer a scheduled task, for example when nobody signs in for weeks. It follows the settings on the time-off requests
 * page (off by default) and changes nothing while they are off. Once a day is enough, shortly after midnight:
 *
 *   schtasks /Create /SC DAILY /ST 00:15 /TN "WCC monthly leave days" /TR "C:\xampp\php\php.exe C:\xampp\htdocs\scripts\pto_monthly.php"
 *
 * or cron:  15 0 * * *  php /path/to/wcc/scripts/pto_monthly.php
 *
 * Safe to run more often, by hand, or while people use WCC: a month is added once per person.
 *
 * Exit 0 = ran (or nothing was due, or it is off), 1 = it failed (the reason on stderr).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/pto_monthly.php';
wcc_i18n_boot('en');

try {
    $pdo = get_wcc_db_connection();
    if (in_array('--dry-run', $argv, true)) {
        $s = wcc_pto_monthly_settings($pdo);
        $due = wcc_pto_monthly_due($s, (string)$pdo->query('SELECT CURDATE()')->fetchColumn());
        echo $s['on'] ? 'due: ' . ($due === [] ? 'nothing' : implode(', ', $due)) . " (dry run, nothing changed)\n" : "monthly leave days are switched off\n";
        exit(0);
    }
    $r = wcc_pto_monthly_run($pdo, null, 10);
    if (!$r['on']) {
        echo "monthly leave days are switched off - nothing done\n";
    } elseif ($r['busy']) {
        echo "another request is adding the days - nothing done\n";
    } elseif ($r['done'] === []) {
        echo "nothing is due\n";
    } else {
        printf("done: %s; last month: %d people, %s days\n", implode(', ', $r['done']), $r['people'], wcc_pto_days_text($r['days']));
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'monthly leave days FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
