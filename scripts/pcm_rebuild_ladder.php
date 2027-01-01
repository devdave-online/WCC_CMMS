<?php
/**
 * People & Competence - re-count the proficiency ladder for everyone.
 *
 *   php scripts/pcm_rebuild_ladder.php                  rebuild, and raise any "ready for assessment" notice
 *   php scripts/pcm_rebuild_ladder.php --no-notices     rebuild only
 *
 * The ladder is kept current as work happens: a ticket close or a work order completion refreshes the
 * people involved. This is the repair path, and the way the "last 12 months" figures age for someone who
 * has stopped logging work. The ladder page runs the same rebuild behind a button (People & Competence ->
 * Proficiency ladder -> Rebuild now), so nothing depends on this being scheduled. A site that wants it
 * nightly can schedule it (Windows Task Scheduler with the full php.exe path, or cron): it is idempotent
 * and never repeats a notice.
 *
 * Exit 0 = rebuilt, 1 = it failed (the reason on stderr).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/pcm_experience.php';
wcc_i18n_boot('en');

try {
    $pdo = get_wcc_db_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t0 = microtime(true);
    $r = pcm_experience_refresh($pdo, null, !in_array('--no-notices', $argv, true));
    printf("ladder rebuilt in %.1fs: %d people, %d rows, %d readiness notice(s) raised\n",
           microtime(true) - $t0, $r['people'], $r['rows'], $r['raised']);
    printf("not counted: %d reversed interval(s), %d with a missing or unreadable time, %d action(s) on closed tickets with no account\n",
           $r['reversed'], $r['unusable'], $r['unattributed']);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ladder rebuild FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
