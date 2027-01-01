<?php
require_once __DIR__ . '/db.php';
try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    ppr_require_perm('ppr.audit.view');
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method !== 'GET') ppr_err('Method not allowed', 405);

    $user = trim((string)($_GET['user'] ?? ''));
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    $limit = min(500, max(1, (int)($_GET['limit'] ?? 200)));

    /* One table, three modules (E10): everything here is PPR's slice of it. */
    $sql = "SELECT * FROM audit_log WHERE module = 'ppr'";
    $params = [];
    if ($user !== '') {
        $sql .= ' AND username = ?';
        $params[] = $user;
    }
    if ($from !== '') {
        /* created_at is a DATETIME now, not an ISO string, so the bound is a DATETIME too -
           comparing it against '2026-09-16T00:00:00' would match nothing at all. */
        $sql .= ' AND created_at >= ?';
        $params[] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $sql .= ' AND created_at <= ?';
        $params[] = $to . ' 23:59:59';
    }
    if ($q !== '') {
        $sql .= ' AND (summary LIKE ? OR entity_label LIKE ? OR action LIKE ?)';
        $like = '%' . $q . '%';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= ' ORDER BY created_at DESC LIMIT ' . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $events = array_map(function ($r) {
        return [
            /* the module's own event id, and an ISO timestamp - the studio parses it in JS */
            'id' => $r['event_id'],
            'createdAt' => date('c', strtotime((string)$r['created_at'])),
            'username' => $r['username'],
            'displayName' => $r['display_name'],
            'action' => $r['action'],
            'entityType' => $r['entity_type'],
            'entityId' => $r['entity_id'],
            'entityLabel' => $r['entity_label'],
            'summary' => $r['summary'],
            'meta' => ppr_jdec($r['meta_json'], null),
        ];
    }, $stmt->fetchAll());
    ppr_ok(['events' => $events]);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
