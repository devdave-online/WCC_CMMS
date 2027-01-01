<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
header('Content-Type: application/json');

require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('view_tickets');

require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    $ticket_id = $_GET['ticket_id'] ?? '';
    if (empty($ticket_id)) {
        echo json_encode(['status' => 'error', 'message' => __('api.msg.ticket_id_required')]);
        exit;
    }

    $stmtCmt = $pdo->prepare("SELECT * FROM ticket_comments WHERE ticket_id = ? ORDER BY COALESCE(made_at, created_at) ASC, comment_id ASC");   /* X-09: where it was written */
    $stmtCmt->execute([$ticket_id]);
    $comments = $stmtCmt->fetchAll(PDO::FETCH_ASSOC);

    /* The author by name, not badge number (fork F006): user_name is what add_comment.php stamped through
       wcc_tech_name() - a badge, or a username - and it is resolved here for display only. A value that
       matches no account shows as stored. The same rule as the server-rendered list in active_tickets.php,
       so a comment does not change its author's name when the 3-second refresh replaces the list. */
    require_once __DIR__ . '/../inc/techident.php';
    require_once __DIR__ . '/../inc/client_actions.php';   /* X-09: the made / synced / after close-out marks */

    $html = "";
    if (empty($comments)) {
        $html = '<div data-cn="' . WCC_CN . '" data-css="font-size: 0.9em; color: var(--text-secondary); font-style: italic;">' . __e('ticket.no_comments_yet') . '</div>';
    } else {
        foreach($comments as $cmt) {
            $stored = trim((string)$cmt['user_name']);
            $name = htmlspecialchars(($stored === '' || strcasecmp($stored, 'None') === 0) ? (string)$cmt['user_name'] : wcc_resolve_badge_to_name($stored));
            $date = htmlspecialchars(wcc_date('M d, H:i', strtotime((string)$cmt['created_at'])));
            $text = nl2br(htmlspecialchars((string)$cmt['comment_text']));
            $html .= '
            <div data-cn="' . WCC_CN . '" data-css="background: rgba(255,255,255,0.05); padding: 8px 12px; border-radius: 8px; border-left: 3px solid #38bdf8;">
                <div data-cn="' . WCC_CN . '" data-css="display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 0.85em;">
                    <strong class="cmt-author" data-cn="' . WCC_CN . '" data-css="color: var(--text-primary);">' . $name . '</strong>
                    <span data-cn="' . WCC_CN . '" data-css="color: var(--text-secondary);">' . $date . wcc_entry_marks_html($cmt['made_at'] ?? null, (string)$cmt['created_at'], $cmt['after_state'] ?? null) . '</span>
                </div>
                <div data-cn="' . WCC_CN . '" data-css="font-size: 0.95em; color: var(--text-primary);">
                    ' . $text . '
                </div>
            </div>';
        }
    }

    echo json_encode(['status' => 'success', 'html' => $html]);
} catch (PDOException $e) {
    echo json_encode(['status' => 'error', 'message' => __('api.msg.database_error')]);
}
?>
