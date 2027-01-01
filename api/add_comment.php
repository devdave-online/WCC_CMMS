<?php
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

/* OP-80: the guard answers 401 itself and also takes a paired phone's token */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_tickets');
require_once __DIR__ . '/../inc/csrf.php';

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = [];
    }
    wcc_csrf_require_json($data['csrf'] ?? null);

    if (empty($data['ticket_id']) || empty(trim($data['comment_text'] ?? ''))) {
        echo json_encode(['status' => 'error', 'message' => __('ticket.comment_required')]);
        exit;
    }

    require_once __DIR__ . '/../inc/techident.php';
    /* the one comment writer (inc/ticket_comments.php). X-09 (David 2026-10-22, Q13): a comment on a closed or voided
       ticket is no longer refused - it is kept and marked 'after close-out' / 'after void' */
    require_once __DIR__ . '/../inc/ticket_comments.php';
    $r = wcc_ticket_comment_add($pdo, (string)$data['ticket_id'], (string)$data['comment_text'], wcc_tech_name());
    if (!$r['ok']) {
        http_response_code($r['code']);
        echo json_encode(['status' => 'error', 'message' => wcc_ticket_comment_error_text($r['error'])]);
        exit;
    }

    echo json_encode(['status' => 'success', 'message' => __('ticket.comment_added'), 'after_state' => $r['after_state']]);
} catch (PDOException $e) {
    error_log('[WCC add_comment] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('api.database_error')]);
}
?>
