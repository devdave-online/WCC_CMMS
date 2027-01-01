<?php
/**
 * PPR health.
 *
 * A35: this used to answer anonymously with per-table row counts INCLUDING the user count -
 * the seat count of the installation - and, on failure, with the raw exception message.
 * Detail is now privileged; liveness is not. See inc/health_detail.php for who counts as
 * privileged and why the loopback test reads REMOTE_ADDR only.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/health_detail.php';

/* Decided inside the try: deciding it means loading inc/ratelimit.php, which opens the database connection when it
   is loaded - a database that is down threw from that line, outside any catch, and inc/api_fatal.php answered 500
   (2026-10-14, OP-54). A caller that cannot be judged is not given the detail. */
$mayDetail = false;

try {
    $mayDetail = wcc_health_may_see_detail(static function (): bool {
        $u = ppr_current_user();
        return $u !== null && ppr_user_has_perm($u, 'ppr.view');
    });
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);

    /* Liveness. Safe for anyone: it says the service is up and answers, nothing more. */
    $out = [
        'service' => 'ppr',
        'ok'      => true,
        'time'    => date('c'),
    ];

    if ($mayDetail) {
        $out['counts'] = [
            'users'    => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'lines'    => (int)$pdo->query('SELECT COUNT(*) FROM ppr_lines')->fetchColumn(),
            'projects' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_projects')->fetchColumn(),
            'products' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_products')->fetchColumn(),
            'shifts'   => (int)$pdo->query('SELECT COUNT(*) FROM ppr_shifts')->fetchColumn(),
            'logs'     => (int)$pdo->query('SELECT COUNT(*) FROM ppr_production_logs')->fetchColumn(),
            'openLogs' => (int)$pdo->query("SELECT COUNT(*) FROM ppr_production_logs WHERE status='open' AND voided=0")->fetchColumn(),
        ];
    } else {
        /* Say so, rather than leaving a caller to wonder why the counts vanished. */
        $out['detail'] = 'omitted - authenticate with ppr.view, or call from the server itself';
    }

    ppr_ok($out);
} catch (Throwable $e) {
    /* 503 Service Unavailable, as api/ppcl/health.php answers: a database that cannot be reached is the service being
       down, which is what a liveness probe asks - it answered 500 until 2026-10-14 (OP-54) */
    ppr_err(wcc_health_safe_error($e, 'ppr', $mayDetail), 503);
}
