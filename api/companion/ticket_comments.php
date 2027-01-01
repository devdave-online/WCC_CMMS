<?php
/**
 * Companion App — ticket comments (JSON).
 *
 * Complementary to legacy get_comments.php / add_comment.php which serve the web UI
 * (HTML fragments). This endpoint does not replace or modify those files.
 *
 * GET  ?ticket_id=TK-…  → { status, data: [ { comment_id, ticket_id, user_name, user_display_name, comment_text, created_at,
 *                            made_at, after_state } ] }   user_name as stamped (a badge); user_display_name to show
 * POST JSON { ticket_id, comment_text } → { status, message }
 */
require_once __DIR__ . '/../../inc/session.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */

require_once __DIR__ . '/../../inc/db.php';
require_once __DIR__ . '/../../inc/api_guard.php';
$pdo = get_wcc_db_connection();

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        api_guard_perm('view_tickets');
        $ticket_id = $_GET['ticket_id'] ?? '';
        if ($ticket_id === '') {
            echo json_encode(['status' => 'error', 'message' => 'Ticket ID required']);
            exit;
        }
        $stmt = $pdo->prepare(
            "SELECT comment_id, ticket_id, user_name, comment_text, created_at, made_at, after_state   -- X-09: when written, and if after close-out
             FROM ticket_comments WHERE ticket_id = ? ORDER BY COALESCE(made_at, created_at) ASC, comment_id ASC"
        );
        $stmt->execute([$ticket_id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        /* user_name is the author as stamped (wcc_tech_name(): a badge, or a username); user_display_name is the person's
           name by the web list's rule (api/get_comments.php) - a value that matches no account shows as stored
           (companion CA-41, 2026-10-28: the app showed "DEV-0201" where the web shows the name) */
        require_once __DIR__ . '/../../inc/techident.php';
        foreach ($rows as &$row) {
            $stored = trim((string)$row['user_name']);
            $row['user_display_name'] = ($stored === '' || strcasecmp($stored, 'None') === 0) ? (string)$row['user_name'] : wcc_resolve_badge_to_name($stored);
        }
        unset($row);
        echo json_encode(['status' => 'success', 'data' => $rows]);
        exit;
    }

    if ($method === 'POST') {
        api_guard_perm('view_tickets');
        $data = json_decode(file_get_contents('php://input'), true) ?: [];
        /* OP-83 (David, 2026-10-21): the JSON CSRF check api/add_comment.php applies; header-authenticated app exempt */
        require_once __DIR__ . '/../../inc/csrf.php';
        wcc_csrf_require_json(is_string($data['csrf'] ?? null) ? $data['csrf'] : null);
        if (empty($data['ticket_id']) || empty(trim((string)($data['comment_text'] ?? '')))) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Ticket ID and Comment Text are required.']);
            exit;
        }
        $ticket_id = (string)$data['ticket_id'];
        $check = $pdo->prepare("SELECT CONCAT(report_date, ' ', IFNULL(report_time, '00:00:00')) FROM active_tickets WHERE ticket_id = ?");
        $check->execute([$ticket_id]);
        $reported = $check->fetchColumn();
        if ($reported === false) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Ticket not found.']);
            exit;
        }
        /* X-09 (David 2026-10-22): a comment the phone queued is taken once and keeps when it was written; on a closed
           or voided ticket it is kept and marked, never refused - the one writer, inc/ticket_comments.php */
        require_once __DIR__ . '/../../inc/client_actions.php';
        require_once __DIR__ . '/../../inc/ticket_comments.php';
        require_once __DIR__ . '/../../inc/techident.php';
        $ca = wcc_client_action_start($pdo, 'ticket.comment', (int)($_SESSION['user_id'] ?? 0), (string)$reported);
        $r = wcc_ticket_comment_add($pdo, $ticket_id, (string)$data['comment_text'], wcc_tech_name(), $ca);
        if (!$r['ok']) {
            http_response_code($r['code']);
            echo json_encode(['status' => 'error', 'message' => wcc_ticket_comment_error_text($r['error'])]);
            exit;
        }
        echo json_encode(['status' => 'success', 'message' => 'Comment added successfully!', 'comment_id' => $r['comment_id'], 'after_state' => $r['after_state']]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
} catch (PDOException $e) {
    /* not a 200: with X-09 a queued comment's answer is kept with its action id, and a 200 here kept a failure as done -
       the phone cleared the comment and it was lost. A 5xx releases the id and the phone sends it again. */
    error_log('[WCC companion ticket_comments] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
}
