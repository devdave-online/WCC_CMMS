<?php
/**
 * POST generate shift report → HTML export (date + link). Nothing is sent anywhere.
 * POST action=export format=csv|xlsx → spreadsheet download (blocks + hourly rows).
 * GET  ?action=list → archived HTML files in ppr-exports/
 * POST action=delete { file } → remove one archived HTML report (ppr.data).
 *
 * The rules live in inc/ppr_reports.php since the rebuild of 2026-10-13 (the Reports and Archive pages use the same
 * functions); this file keeps the request and response it always had - the REST v1 gateway proxies here.
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_reports.php';

/** @param array{ok:bool,status:int,error:string,extra:array<string,mixed>,data:array<string,mixed>} $r */
function ppr_reports_answer(array $r): never
{
    if (!$r['ok']) {
        ppr_err($r['error'], $r['status'], $r['extra']);
    }
    ppr_ok($r['data']);
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $actor = ppr_require_perm('ppr.reports');

    if ($method === 'GET') {
        $action = strtolower(trim((string)($_GET['action'] ?? 'list')));
        if ($action === 'list' || $action === '') {
            ppr_ok(['files' => ppr_list_archived_reports(), 'dir' => 'ppr-exports/']);
        }
        ppr_err('Unknown action. Use list');
    }

    if ($method !== 'POST') {
        ppr_err('Method not allowed', 405);
    }

    $in = ppr_json_input();
    $action = strtolower(trim((string)($in['action'] ?? 'generate')));

    if ($action === 'list') {
        ppr_ok(['files' => ppr_list_archived_reports(), 'dir' => 'ppr-exports/']);
    }
    if ($action === 'delete') {
        ppr_reports_answer(ppr_reports_delete($pdo, $actor, $in));
    }
    if ($action === 'export') {
        $r = ppr_reports_export($pdo, $actor, $in);
        if (!$r['ok']) {
            ppr_reports_answer($r);
        }
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: ' . $r['data']['contentType']);
        header('Content-Disposition: attachment; filename="' . $r['data']['fileName'] . '"');
        header('Cache-Control: no-store');
        echo $r['data']['body'];
        exit;
    }
    ppr_reports_answer(ppr_reports_generate($pdo, $actor, $in));
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
