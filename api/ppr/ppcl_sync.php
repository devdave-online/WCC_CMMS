<?php
/**
 * Sync PPCL projects/products into isolated PPR tables (copy, not live join).
 * GET  — preview counts from PPCL + current PPR catalog size
 * POST — run sync { action: "sync" }
 */
require_once __DIR__ . '/db.php';

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        ppr_require_perm('ppr.config.view');
        $ppcl = ['available' => false, 'projects' => 0, 'products' => 0];
        try {
            $ppcl['projects'] = (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_projects')->fetchColumn();
            $ppcl['products'] = (int)$pdo->query('SELECT COUNT(*) FROM ppcl_s_products')->fetchColumn();
            $ppcl['available'] = true;
        } catch (Throwable $e) {
            $ppcl['error'] = 'PPCL tables not found';
        }
        $ppr = [
            'projects' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_projects')->fetchColumn(),
            'products' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_products')->fetchColumn(),
            'fromPpcl' => (int)$pdo->query("SELECT COUNT(*) FROM ppr_products WHERE source='ppcl'")->fetchColumn(),
        ];
        ppr_ok(['ppcl' => $ppcl, 'ppr' => $ppr]);
    }

    if ($method === 'POST') {
        $actor = ppr_require_perm('ppr.config.edit');
        $in = ppr_json_input();
        $action = $in['action'] ?? 'sync';
        if ($action !== 'sync') ppr_err('Unknown action');
        try {
            $stats = ppr_sync_from_ppcl($pdo);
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
            'action' => 'ppcl.sync',
            'entityType' => 'catalog',
            'entityId' => 'ppcl',
            'entityLabel' => 'PPCL catalog',
            'summary' => "{$actor['username']} synced PPCL catalog → PPR (+{$stats['projects']} proj, +{$stats['products']} prod, upd {$stats['updated']}, skip {$stats['skipped']})",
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
