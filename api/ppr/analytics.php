<?php
/**
 * Dashboard + trends + comparisons + handoff summary.
 * GET ?view=dashboard|trends|compare|handoff
 *
 * The rules live in inc/ppr_analytics.php since the rebuild of 2026-10-13 (the Live board and Reports pages use
 * the same functions); this file keeps the request and response it always had - the REST v1 gateway proxies here.
 * The dashboard view is the floor board: every open WorkBlock, not filtered by the viewer's project lock (the Live
 * board PAGE applies the scope); trends, compare and handoff are scoped to the viewer's projects.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_analytics.php';

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        ppr_err('Method not allowed', 405);
    }
    $actor = ppr_require_perm('ppr.view');
    $r = ppr_analytics_view($pdo, $_GET, $actor);
    if (!$r['ok']) {
        ppr_err($r['error'], $r['status']);
    }
    ppr_ok($r['data']);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
