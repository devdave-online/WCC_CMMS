<?php
/**
 * Boards (DR-02): what a board page - or the boards list - compares every minute to know whether something changed.
 * Only a revision number leaves here; js/boards.js reloads the page when it differs from the one the page was built with.
 *
 *   GET /api/boards/stamp.php?board=N   {"status":"success","rev":34}        the board's revision (every write adds one)
 *   GET /api/boards/stamp.php?index=1   {"status":"success","rev":"<md5>"}   the revisions of every board the caller reads
 *
 * boards.view; a board the caller may not read answers 404, the same as one that does not exist. Read-only: no CSRF.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../../inc/api_guard.php';
api_guard_perm('boards.view');
require_once __DIR__ . '/../../inc/i18n.php';
require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/boards.php';

$uid = (int)($_SESSION['user_id'] ?? 0);
session_write_close();   /* nothing below writes the session: let the page's other requests through */
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

try {
    $pdo = get_wcc_db_connection();
    $perms = boards_perms_of($pdo, $uid);
    if (($_GET['index'] ?? '') === '1') {
        echo json_encode(['status' => 'success', 'rev' => boards_index_stamp($pdo, $uid, $perms)], $flags);
        exit;
    }
    $board = boards_get($pdo, boards_int($_GET['board'] ?? null));
    if ($board === null || !boards_access($pdo, $board, $uid, $perms)['read']) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => __('boards.err.not_found')], $flags);
        exit;
    }
    echo json_encode(['status' => 'success', 'rev' => (int)$board['rev']], $flags);
} catch (Throwable $e) {
    error_log('[WCC boards stamp] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => __('boards.err.failed')], $flags);
}
