<?php

require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * Gated delivery for generated maintenance reports.
 *
 *   GET /api/report.php?ticket=TK-WEB-260904-084340
 *
 * Before OB1.5.0 these were served straight off disk by Apache from /reports/Tickets/.
 * That made every report world-readable to anyone who could guess a filename, and the
 * filenames are date+time stamps, so they are enumerable. An audit on 2026-09-06 pulled
 * 692 real reports anonymously - badge numbers, full names, fault text and individual
 * response times. /reports/ is now denied at the web server and everything comes
 * through here.
 *
 * Three independent checks, in order:
 *   1. the caller holds view_history (the same permission the history page requires)
 *   2. the ticket id matches a strict charset - no separators, so no traversal
 *   3. the resolved realpath is inside reports/Tickets, or nothing is sent
 */
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/../inc/db.php';

/* require_perm() renders an Access Denied page with HTTP *200*, which is wrong for an
   endpoint that returns a document - a caller cannot tell success from refusal by
   status. Check explicitly and answer 403. */
if (!can('view_history')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo __('api.msg.forbidden_view_history_required');
    exit;
}

$ticket = (string)($_GET['ticket'] ?? '');

/* 2. strict id. Ticket ids are "TK-WEB-ymd-His" style: letters, digits, dash, underscore.
      No dot and no slash can appear, which removes traversal at the source. */
if ($ticket === '' || !preg_match('/^[A-Za-z0-9_-]{1,50}$/', $ticket)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo __('api.msg.invalid_ticket_reference');
    exit;
}

/* The report is only released for a ticket that actually exists. */
$row = null;
$actions = [];
try {
    $pdo  = get_wcc_db_connection();
    $stmt = $pdo->prepare('SELECT t.*, e.asset_uuid, e.equip_name
                            FROM active_tickets t
                            LEFT JOIN equipment e ON e.equip_id = t.equip_id
                            WHERE t.ticket_id = ? LIMIT 1');
    $stmt->execute([$ticket]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($row) {
        $a = $pdo->prepare('SELECT * FROM ticket_actions WHERE ticket_id = ? ORDER BY action_start ASC');
        $a->execute([$ticket]);
        $actions = $a->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    error_log('[WCC report] ' . $e->getMessage());
    $row = null;
}
if (!$row) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo __('api.msg.report_not_found');
    exit;
}

/* 3. Render from the database, now, and send it. Nothing is read from or written to
      disk: there is no file to leak, no stale snapshot to regenerate, and no archive
      of personal data accumulating in the webroot. */
require_once __DIR__ . '/../inc/html_report_builder.php';
$html = wcc_render_report($ticket, $row, $actions);

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
/* the document policy: inline styles, script only by this response's nonce (the CLOSE button, which
   the old policy - no script-src - blocked outright) */
require_once __DIR__ . '/../inc/csp.php';
wcc_csp_document();
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
header('Content-Disposition: inline; filename="' . $ticket . '.html"');
header('Content-Length: ' . (string)strlen($html));
echo $html;
