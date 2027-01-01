<?php
/**
 * Audit Log Resource (read-only for most users)
 */

function handle_audit($method, $id, $input) {
    global $pdo;

    if ($method !== 'GET') {
        api_error('Audit is read-only', 405);
    }

    require_api_perm('view_history'); // or manage_users for full

    if ($id) {
        /* A single event is addressed by log_id, which is unique across every module, so this
           branch needs no module filter - asking for a known id and being told "not found"
           because it belongs to PPR would be worse than answering it. */
        $stmt = $pdo->prepare("SELECT * FROM audit_log WHERE log_id = ?");
        $stmt->execute([$id]);
        $log = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$log) api_error('Audit log not found', 404);
        api_response(true, $log);
    } else {
        list($page, $per_page, $offset) = get_pagination();

        $entity_type = $_GET['entity_type'] ?? null;
        $action = $_GET['action'] ?? null;

        /* E10 (2026-09-16): audit_log now also holds the PPR and PPCL trails, tagged by
           module. This resource is the CMMS's, so it keeps answering with CMMS events and
           nothing else by default - a client that started seeing production-line events in
           its maintenance history would be a silent behaviour change. ?module=ppr|ppcl|all
           asks for the others explicitly. */
        $module = strtolower(trim((string)($_GET['module'] ?? 'cmms')));
        if (!in_array($module, ['cmms', 'ppr', 'ppcl', 'all'], true)) {
            api_error('Unknown module filter (cmms, ppr, ppcl, all)', 400);
        }

        $sql = "SELECT * FROM audit_log WHERE 1=1";
        $params = [];

        if ($module !== 'all') {
            $sql .= " AND module = ?";
            $params[] = $module;
        }
        if ($entity_type) {
            $sql .= " AND entity_type = ?";
            $params[] = $entity_type;
        }
        if ($action) {
            $sql .= " AND action = ?";
            $params[] = $action;
        }

        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $params[] = $per_page;
        $params[] = $offset;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        api_response(true, $logs);
    }
}
