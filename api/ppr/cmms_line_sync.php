<?php
/**
 * Sync CMMS production_lines into isolated ppr_lines (copy, not live join).
 * GET  — preview counts
 * POST — run sync { action: "sync" }
 * Does not create ppr_projects; brand lock stays on ppr_lines.project_id (Config).
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.config.view');
        $cmms = ['available' => false, 'lines' => 0, 'active' => 0];
        try {
            $cmms['lines'] = (int)$pdo->query('SELECT COUNT(*) FROM production_lines')->fetchColumn();
            $cmms['active'] = (int)$pdo->query("SELECT COUNT(*) FROM production_lines WHERE status IS NULL OR status='' OR LOWER(status)='active'")->fetchColumn();
            $cmms['available'] = true;
        } catch (Throwable $e) {
            $cmms['error'] = 'CMMS production_lines not found';
        }
        $ppr = [
            'lines' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_lines')->fetchColumn(),
            'fromCmms' => (int)$pdo->query("SELECT COUNT(*) FROM ppr_lines WHERE cmms_line_id IS NOT NULL AND cmms_line_id <> ''")->fetchColumn(),
        ];
        ppr_ok(['cmms' => $cmms, 'ppr' => $ppr]);
    }

    if ($method === 'POST') {
        $actor = ppr_require_perm('ppr.config.edit');
        $in = ppr_json_input();
        $action = $in['action'] ?? 'sync';
        if ($action !== 'sync') ppr_err('Unknown action');
        try {
            $stats = ppr_sync_from_cmms_lines($pdo);
        } catch (PDOException $e) {
            /* a database fault: logged with a reference, never sent (inc/module_errors.php). PDOException IS a
               RuntimeException, so it is caught first - it used to go out as a 400 carrying the SQL text */
            ppr_err('Server error: ' . $e->getMessage(), 500);
        } catch (RuntimeException $e) {
            ppr_err($e->getMessage(), 400);   /* the sync's own refusal ("... not found in workshop_db") */
        } catch (Throwable $e) {
            ppr_err('Server error: ' . $e->getMessage(), 500);
        }
        ppr_audit_log($pdo, [
            'action' => 'cmms.line_sync',
            'entityType' => 'catalog',
            'entityId' => 'cmms-lines',
            'entityLabel' => 'CMMS production lines',
            'summary' => "{$actor['username']} synced CMMS lines → PPR (+{$stats['inserted']} new, upd {$stats['updated']}, off {$stats['deactivated']}, skip {$stats['skipped']})",
            'userId' => $actor['id'],
            'username' => $actor['username'],
            'displayName' => $actor['displayName'],
            'meta' => $stats,
        ]);
        ppr_ok(['message' => 'Sync complete', 'stats' => $stats]);
    }

    ppr_err('Method not allowed', 405);
} catch (Throwable $e) {
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
