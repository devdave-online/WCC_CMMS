<?php
/**
 * PPCL health + schema ensure.
 *
 * A35: this used to answer anonymously with the database name, the retention settings and
 * per-table row counts, and, on failure, with the raw exception message. Detail is now
 * privileged; liveness is not. See inc/health_detail.php for who counts as privileged and
 * why the loopback test reads REMOTE_ADDR only.
 *
 * The schema ensure stays unconditional - it is what makes this endpoint useful as a
 * first-run check, and it creates nothing a caller can observe.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/health_detail.php';

/* Decided inside the try: deciding it means loading inc/ratelimit.php, which opens the database connection when it
   is loaded - a database that is down threw from that line, outside any catch, and inc/api_fatal.php answered 500,
   not the 503 below (2026-10-14, OP-54). A caller that cannot be judged is not given the detail. */
$mayDetail = false;

try {
    $mayDetail = wcc_health_may_see_detail(static function (): bool {
        $u = ppcl_current_user();
        return $u !== null && ppcl_user_has_perm($u, 'ppcl.view');
    });
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);

    /* Liveness. 'ok' and 'api' are kept because ppcl_docs.php documents them as what a
       reader should see, and the PPCL studio boots by checking this endpoint answers. */
    $out = [
        'ok'         => true,
        'api'        => 'ppcl-v2',
        'serverTime' => date('c'),
    ];

    if ($mayDetail) {
        $out['database'] = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        require_once dirname(__DIR__, 2) . '/inc/module_settings.php';
        $pplMeta         = wcc_module_settings($pdo, 'ppcl');   // E10: was the ppcl_s_meta row
        $out['meta']     = [
            'record_seq'      => (int)($pplMeta['record_seq'] ?? 0),
            'retention_years' => (int)($pplMeta['retention_years'] ?? 15),
        ];
        $out['counts']   = [
            'buildings' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_buildings')->fetchColumn(),
            'processes' => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_processes')->fetchColumn(),
            'lines'     => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_production_lines')->fetchColumn(),
            'records'   => (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_records')->fetchColumn(),
        ];
    } else {
        $out['detail'] = 'omitted - authenticate with ppcl.view, or call from the server itself';
    }

    ppcl_ok($out);
} catch (Throwable $e) {
    ppcl_err(wcc_health_safe_error($e, 'ppcl', $mayDetail), 503);
}
