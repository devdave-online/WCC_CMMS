<?php
/**
 * Notification actions (per-user). JSON POST, session + CSRF gated.
 * Actions: mark_read (one), mark_all_read, delete_one, delete_all.
 * Every query is scoped to the session user — no cross-user access.
 */
require_once __DIR__ . '/../inc/session.php'; // hardened session bootstrap
require_once __DIR__ . '/../inc/i18n.php';
header('Content-Type: application/json');

/* OP-80: the guard - 401 without a sign-in, a paired phone's token accepted, and the per-request checks auth.php
   applies to every page (inc/session_gate.php: account active, password change, picture passcode). */
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_login();

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';

$pdo  = get_wcc_db_connection();
$uid  = (int)$_SESSION['user_id'];
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];

$action = $body['action'] ?? '';
$csrf   = $body['csrf'] ?? null;

/* OP-80: the JSON check every endpoint uses - a cookie session sends the token; an app authenticated by its
   header (paired phone, API key, Basic) is exempt. It used to refuse every app. */
wcc_csrf_require_json(is_string($csrf) ? $csrf : null);

try {
    switch ($action) {
        case 'mark_read':
            $id = (int)($body['id'] ?? 0);
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
            echo json_encode(['status' => 'success']);
            break;
        case 'poll':
            $last_id = (int)($body['last_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT id, message, msg_key, msg_vars, link, severity, created_at FROM notifications WHERE user_id = ? AND id > ? AND is_read = 0 ORDER BY id ASC");
            $stmt->execute([$uid, $last_id]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $new_notifs = [];
            if (count($rows) > 0) {
                require_once __DIR__ . '/../inc/notifications.php';
                /* OP-72: in the reader's language. A phone's request (paired token, API key) carries no session language,
                   so the account's own is used; a browser session keeps the one it chose. */
                $loc = $_SESSION['locale'] ?? null;
                if (!is_string($loc) || $loc === '') {
                    $ls = $pdo->prepare('SELECT locale FROM users WHERE user_id = ?');
                    $ls->execute([$uid]);
                    $loc = (string)($ls->fetchColumn() ?: 'en');
                }
                $new_notifs = wcc_notif_in_locale($loc, static function () use ($rows): array {
                    $out = [];
                    foreach ($rows as $n) {   /* same shape as before: id, message, link, severity, created_at, ago, icon */
                        $out[] = ['id' => $n['id'], 'message' => wcc_notif_text($n), 'link' => $n['link'], 'severity' => $n['severity'],
                                  'created_at' => $n['created_at'], 'ago' => wcc_notif_ago($n['created_at']), 'icon' => wcc_notif_icon($n['severity'])];
                    }
                    return $out;
                });
            }
            echo json_encode(['status' => 'success', 'notifications' => $new_notifs]);
            break;
        case 'mark_all_read':
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$uid]);
            echo json_encode(['status' => 'success', 'message' => __('notif.all_marked_read')]);
            break;
        case 'delete_one':
            $id = (int)($body['id'] ?? 0);
            $pdo->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
            echo json_encode(['status' => 'success']);
            break;
        case 'delete_all':
            $pdo->prepare("DELETE FROM notifications WHERE user_id = ?")->execute([$uid]);
            echo json_encode(['status' => 'success', 'message' => __('notif.all_cleared')]);
            break;
        default:
            echo json_encode(['status' => 'error', 'message' => __('notif.unknown_action')]);
    }
} catch (Throwable $e) {
    error_log('[WCC notifications] ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => __('notif.could_not_update')]);
}
?>
