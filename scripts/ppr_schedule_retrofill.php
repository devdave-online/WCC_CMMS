<?php
/**
 * Backfill empty schedules from closed WorkBlocks (source=retro).
 *
 *   php scripts/ppr_schedule_retrofill.php [YYYY-MM-DD] [shiftId]
 *   php scripts/ppr_schedule_retrofill.php --dry-run [YYYY-MM-DD] [shiftId]
 *
 * Skips any line that already has a planner save. CLI only.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: ppr_schedule_retrofill.php runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/api/ppr/db.php';

$dry = in_array('--dry-run', $argv ?? [], true);
$args = [];
foreach (array_slice($argv ?? [], 1) as $a) {
    if ($a !== '--dry-run') $args[] = $a;
}
$date = $args[0] ?? date('Y-m-d');
$shiftArg = $args[1] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    fwrite(STDERR, "Invalid date\n");
    exit(1);
}

$pdo = ppr_pdo();
ppr_ensure_schema($pdo);
$actor = ['id' => null, 'username' => 'cli', 'displayName' => 'retrofill-cli'];
$shifts = [];
if ($shiftArg !== '') {
    $shifts[] = $shiftArg;
} else {
    foreach ($pdo->query('SELECT id FROM ppr_shifts WHERE active = 1') as $s) {
        $shifts[] = (string)$s['id'];
    }
}

$n = 0;
foreach ($shifts as $sid) {
    $r = ppr_schedule_retrofill_shift($pdo, $date, $sid, $actor, $dry);
    $n += (int)$r['filled'];
    echo ($dry ? 'DRY ' : '') . "{$date} {$sid} filled={$r['filled']} skipped={$r['skipped']}\n";
}
echo ($dry ? "DRY-RUN lines={$n}\n" : "OK filled_lines={$n}\n");
exit(0);
