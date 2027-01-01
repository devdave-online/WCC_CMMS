<?php
/**
 * PPR data flush / factory reset (ppr.data).
 *
 * POST JSON:
 *   {
 *     "scope": "records" | "hierarchy" | "all",
 *     "password": "<master password confirmation>",
 *     "confirm": "FLUSH RECORDS" | "FLUSH HIERARCHY" | "FLUSH ALL"
 *   }
 *
 * scopes:
 *   records   — production WorkBlocks only
 *   hierarchy — lines, projects, products, shifts, breaks
 *   all       — records + hierarchy + clear audit (then re-log flush)
 *
 * Never deletes users, roles, sessions, or meta (webhook settings).
 *
 * The delete itself lives in inc/ppr_data.php since 2026-10-13, shared with the page _ppr/data.php; this file is
 * the HTTP door to it and keeps exactly the request/response contract it had (the REST v1 gateway proxies here).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_data.php';

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ppr_err('Method not allowed', 405);
    }

    $actor = ppr_require_login();
    /* OB1.5.0 (A25): was a role-slug test, and role_level >= 4 handed that slug to
       every custom role. Destructive flush now needs the real permission. */
    if (!ppr_user_has_perm($actor, 'ppr.data')) {
        ppr_err('Deleting PPR data needs the ppr.data permission', 403);
    }

    $input = ppr_json_input();
    $scope = strtolower(trim((string)($input['scope'] ?? '')));
    $password = (string)($input['password'] ?? '');
    $confirm = trim((string)($input['confirm'] ?? ''));

    if (!isset(PPR_DATA_FLUSH_PHRASES[$scope])) {
        ppr_err('Invalid scope. Use records, hierarchy, or all');
    }

    $expectedConfirm = PPR_DATA_FLUSH_PHRASES[$scope];
    if (!ppr_data_phrase_ok($confirm, $expectedConfirm)) {
        ppr_err('Type the confirmation phrase exactly: ' . $expectedConfirm);
    }

    if ($password === '') {
        ppr_err('Master password is required to confirm');
    }
    if (!ppr_cmms_verify_password($pdo, $actor['id'], $password)) {
        ppr_err('Password incorrect — flush aborted', 403);
    }

    $r = ppr_data_flush($pdo, $scope, $actor);
    if (!$r['ok']) {
        ppr_err($r['error']);
    }

    ppr_ok([
        'message' => 'Flush completed: ' . $r['scopeLabel'],
        'scope' => $r['scope'],
        'before' => $r['before'],
        'after' => $r['after'],
        'kept' => $r['kept'],
        'summary' => $r['summary'],
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        try { $pdo->rollBack(); } catch (Throwable $e2) { /* ignore */ }
    }
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
