<?php
/**
 * PPCL data flush / factory reset (ppcl.data).
 *
 * POST JSON:
 *   {
 *     "scope": "records" | "hierarchy" | "all",
 *     "password": "<master password confirmation>",
 *     "confirm": "FLUSH RECORDS" | "FLUSH HIERARCHY" | "FLUSH ALL"
 *   }
 *
 * Never deletes users, roles, or active sessions.
 * Always writes an audit log entry for the flush (for scope=all, prior audit rows are cleared first, then the flush event is recorded).
 * The record counter (app_settings ppcl.record_seq) is never lowered here: it only grows (2026-10-14). Setting it
 * back to 0 is the separate full reset on the page _ppcl/data.php, which this API does not offer.
 *
 * The delete itself lives in inc/ppcl_data.php since 2026-10-13, shared with the page _ppcl/data.php; this file
 * is the HTTP door to it and keeps exactly the request/response contract it had (the REST v1 gateway proxies here).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppcl_data.php';

try {
    $pdo = ppcl_pdo();
    ppcl_ensure_schema($pdo);

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ppcl_err('Method not allowed', 405);
    }

    $actor = ppcl_require_login();
    /* OB1.5.0 (A25): was a role-slug test, and role_level >= 4 handed that slug to
       every custom role. Destructive flush now needs the real permission. */
    if (!ppcl_user_has_perm($actor, 'ppcl.data')) {
        ppcl_err('Deleting PPCL data needs the ppcl.data permission', 403);
    }

    $input = ppcl_json_input();
    $scope = strtolower(trim((string)($input['scope'] ?? '')));
    $password = (string)($input['password'] ?? '');
    $confirm = trim((string)($input['confirm'] ?? ''));

    if (!isset(PPCL_DATA_FLUSH_PHRASES[$scope])) {
        ppcl_err('Invalid scope. Use records, hierarchy, or all');
    }

    // Typed confirmation tokens
    $expectedConfirm = PPCL_DATA_FLUSH_PHRASES[$scope];
    if (!ppcl_data_phrase_ok($confirm, $expectedConfirm)) {
        ppcl_err('Type the confirmation phrase exactly: ' . $expectedConfirm);
    }

    if ($password === '') {
        ppcl_err('Master password is required to confirm');
    }
    if (!ppcl_cmms_verify_password($pdo, $actor['id'], $password)) {
        ppcl_err('Password incorrect — flush aborted', 403);
    }

    $r = ppcl_data_flush($pdo, $scope, $actor);
    if (!$r['ok']) {
        ppcl_err($r['error']);
    }

    ppcl_ok([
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
    ppcl_err('Server error: ' . $e->getMessage(), 500);
}
