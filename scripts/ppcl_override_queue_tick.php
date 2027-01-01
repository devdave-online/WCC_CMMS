<?php
/**
 * PPCL out-of-limit approvals (X-10) - expire the requests whose shift has ended and escalate the ones nobody has
 * answered for 30 minutes.
 *
 *   php scripts/ppcl_override_queue_tick.php
 *
 * Nothing depends on this being scheduled: every read of the queue (the Approvals page, the run page, the phone's
 * api/companion/ppcl_approvals.php) does the same first. Scheduling it (Windows Task Scheduler with the full php.exe
 * path, or cron, e.g. every 5 minutes) makes the bells - "ran out with its shift" to the operator, "nobody answered
 * for 30 minutes" to every approver - arrive on time even when nobody opens a page. Idempotent: a request is expired,
 * or escalated, and rung about, exactly once.
 *
 * Exit 0 = ran (the counts are printed), 1 = it failed (the reason on stderr).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/ppcl_override_queue.php';
wcc_i18n_boot('en');

try {
    $pdo = get_wcc_db_connection();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $t = ppcl_ovq_tick($pdo);
    $waiting = (int)$pdo->query("SELECT COUNT(*) FROM ppcl_s_override_requests WHERE status = 'pending'")->fetchColumn();
    printf("ppcl approvals: %d expired now, %d escalated now, %d still waiting\n", count($t['expired']), count($t['escalated']), $waiting);
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ppcl approval queue tick FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
