<?php
/**
 * PPCL audit / event history
 * GET  — list events (requires ppcl.audit.view or ppcl.config.edit)
 * POST — append one or more events { events: [...] } or single event
 *        (requires login; typically config.edit for set modifications)
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $u = ppcl_current_user();
        if (!$u || (!ppcl_user_has_perm($u, 'ppcl.audit.view') && !ppcl_user_has_perm($u, 'ppcl.config.edit'))) {
            // Allow master/engineer/supervisor via audit.view; fallback deny
            if (!$u || !ppcl_user_has_perm($u, 'ppcl.config.view')) {
                ppcl_err('Permission denied', 403);
            }
        }
        $limit = min(500, max(1, (int)($_GET['limit'] ?? 100)));
        $q = trim($_GET['q'] ?? '');
        $user = trim($_GET['user'] ?? $_GET['username'] ?? '');
        $from = trim($_GET['from'] ?? '');
        $to = trim($_GET['to'] ?? '');

        /* One table, three modules (E10): this is PPCL's slice of it. */
        $sql = "SELECT * FROM audit_log WHERE module = 'ppcl'";
        $params = [];
        if ($q !== '') {
            $sql .= ' AND (summary LIKE ? OR username LIKE ? OR display_name LIKE ? OR path_label LIKE ? OR entity_label LIKE ? OR field_name LIKE ?)';
            $like = '%' . $q . '%';
            $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
        }
        if ($user !== '') {
            $sql .= ' AND (username = ? OR actor_ref = ?)';
            $params[] = $user;
            $params[] = $user;
        }
        /* created_at is a DATETIME since E10, so the bounds are DATETIMEs: an ISO string
           with a 'T' in it would silently match nothing. */
        if ($from !== '') {
            $sql .= ' AND created_at >= ?';
            $params[] = date('Y-m-d H:i:s', strtotime(strlen($from) <= 10 ? $from . ' 00:00:00' : $from));
        }
        if ($to !== '') {
            $sql .= ' AND created_at <= ?';
            $params[] = date('Y-m-d H:i:s', strtotime(strlen($to) <= 10 ? $to . ' 23:59:59' : $to));
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . (int)$limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $events = [];
        foreach ($stmt->fetchAll() as $r) {
            $events[] = [
                'id' => $r['event_id'],
                'createdAt' => date('c', strtotime((string)$r['created_at'])),
                'userId' => $r['actor_ref'],
                'username' => $r['username'],
                'displayName' => $r['display_name'],
                'action' => $r['action'],
                'entityType' => $r['entity_type'],
                'entityId' => $r['entity_id'],
                'entityLabel' => $r['entity_label'],
                'pathLabel' => $r['path_label'],
                'fieldName' => $r['field_name'],
                'oldValue' => $r['old_value'],
                'newValue' => $r['new_value'],
                'summary' => $r['summary'],
                'meta' => ppcl_jdec($r['meta_json'], null),
            ];
        }

        // Distinct usernames for filter dropdown
        $userRows = $pdo->query(
            "SELECT DISTINCT username, display_name FROM audit_log
             WHERE module = 'ppcl' AND username IS NOT NULL AND username <> ''
             ORDER BY username"
        )->fetchAll();
        $filterUsers = array_map(function ($r) {
            return [
                'username' => $r['username'],
                'displayName' => $r['display_name'] ?: $r['username'],
            ];
        }, $userRows);

        ppcl_ok([
            'events' => $events,
            'count' => count($events),
            'filterUsers' => $filterUsers,
        ]);
    }

    if ($method === 'POST') {
        $u = ppcl_require_login();
        // Config editors and masters log set modifications
        if (!ppcl_user_has_perm($u, 'ppcl.config.edit')) {
            ppcl_err('Permission denied', 403);
        }
        $input = ppcl_json_input();
        $events = $input['events'] ?? null;
        if (!is_array($events)) {
            $events = [$input];
        }
        $n = 0;
        foreach ($events as $ev) {
            if (!is_array($ev)) continue;
            $summary = trim((string)($ev['summary'] ?? ''));
            if ($summary === '') continue;
            /* id and time are the server's: a client-chosen createdAt back-dated an audit row (2026-10-13) */
            ppcl_audit_log($pdo, [
                'userId' => $u['id'],
                'username' => $u['username'],
                'displayName' => $u['displayName'],
                'action' => $ev['action'] ?? 'set.modify',
                'entityType' => $ev['entityType'] ?? 'parameter',
                'entityId' => $ev['entityId'] ?? null,
                'entityLabel' => $ev['entityLabel'] ?? null,
                'pathLabel' => $ev['pathLabel'] ?? null,
                'fieldName' => $ev['fieldName'] ?? null,
                'oldValue' => $ev['oldValue'] ?? null,
                'newValue' => $ev['newValue'] ?? null,
                'summary' => $summary,
                'meta' => $ev['meta'] ?? null,
            ]);
            $n++;
        }
        ppcl_ok(['message' => "Logged {$n} event(s)", 'count' => $n]);
    }

    ppcl_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
