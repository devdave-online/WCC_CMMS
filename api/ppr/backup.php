<?php
/**
 * PPR full backup / restore (ppr.data).
 *
 * GET  ?action=export          — download JSON backup (also saved under ppr-exports/backups/)
 * POST { action: "export" }    — same as GET export (JSON body with path info; use GET for file)
 * POST {
 *   action: "restore",
 *   password: "...",
 *   confirm: "RESTORE BACKUP",
 *   backup: { ... } | raw JSON string
 * }
 *   OR multipart: action, password, confirm, file=<backup.json>
 *
 * Includes: meta, roles, audit, lines, projects, products, shifts, breaks, logs.
 * Excludes: sessions (cleared on restore) and retired ppr_users (identity is CMMS `users`).
 *
 * The work itself lives in inc/ppr_data.php since 2026-10-13, shared with the page _ppr/data.php; this file is
 * the HTTP door to it and keeps exactly the request/response contract it had (the REST v1 gateway proxies here).
 */
require_once __DIR__ . '/db.php';
require_once dirname(__DIR__, 2) . '/inc/ppr_data.php';

function ppr_backup_require_master(): array {
    $actor = ppr_require_login();
    /* OB1.5.0 (A25): was a role-slug test, and role_level >= 4 handed that slug to
       every custom role. Full module export/restore now needs the real permission. */
    if (!ppr_user_has_perm($actor, 'ppr.data')) {
        ppr_err('Backing up or restoring PPR data needs the ppr.data permission', 403);
    }
    return $actor;
}

function ppr_backup_verify_password(PDO $pdo, array $actor, string $password): void {
    if ($password === '') {
        ppr_err('Master password is required');
    }
    if (!ppr_cmms_verify_password($pdo, $actor['id'], $password)) {
        ppr_err('Password incorrect — operation aborted', 403);
    }
}

/** The backup in a request, or the JSON error the endpoint has always answered with. */
function ppr_parse_backup_payload($raw): array {
    $parsed = ppr_data_parse_backup($raw);
    if (!$parsed['ok']) {
        ppr_err($parsed['error']);
    }
    return $parsed['backup'];
}

/** Restore, audit and answer. */
function ppr_backup_restore_reply(PDO $pdo, array $backup, array $actor, array $extraMeta): never {
    $result = ppr_data_restore($pdo, $backup, $actor, $extraMeta);
    ppr_ok([
        'message' => 'Restore completed. Sign in again if your session was reset.',
        'summary' => $result['summary'],
        'before' => $result['before'],
        'after' => $result['after'],
        'restored' => $result['restored'],
        'reloginRequired' => true,
    ]);
}

try {
    $pdo = ppr_pdo();
    ppr_ensure_schema($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $jsonInput = null; // read at most once (php://input is not rewindable)

    $wantsExport = false;
    if ($method === 'GET') {
        $action = strtolower(trim((string)($_GET['action'] ?? 'export')));
        if ($action !== 'export' && $action !== 'backup' && $action !== '') {
            ppr_err('Unknown action');
        }
        $wantsExport = true;
    } elseif ($method === 'POST' && isset($_POST['action']) && $_POST['action'] === 'export') {
        $wantsExport = true;
    } elseif ($method === 'POST' && empty($_FILES) && empty($_POST)) {
        $jsonInput = ppr_json_input();
        $ja = strtolower(trim((string)($jsonInput['action'] ?? '')));
        if ($ja === 'export' || $ja === 'backup') {
            $wantsExport = true;
        }
    }

    // ---- EXPORT ----
    if ($wantsExport) {
        $actor = ppr_backup_require_master();
        $export = ppr_data_backup_export($pdo, $actor);
        if (!$export['ok']) {
            ppr_err($export['error']);
        }

        // Download response
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
        header('X-PPR-Backup-File: ' . $export['filename']);
        if ($export['savedPath']) {
            header('X-PPR-Backup-Saved: ' . $export['savedPath']);
        }
        header('Cache-Control: no-store');
        echo $export['json'];
        exit;
    }

    if ($method !== 'POST') {
        ppr_err('Method not allowed', 405);
    }

    $actor = ppr_backup_require_master();

    // Multipart restore
    $isMultipart = !empty($_FILES['file']) || (isset($_POST['action']) && $_POST['action'] !== '');
    if ($isMultipart && (($_POST['action'] ?? '') === 'restore' || !empty($_FILES['file']))) {
        $password = (string)($_POST['password'] ?? '');
        $confirm = trim((string)($_POST['confirm'] ?? ''));
        if (!ppr_data_phrase_ok($confirm, PPR_DATA_RESTORE_PHRASE)) {
            ppr_err('Type the confirmation phrase exactly: RESTORE BACKUP');
        }
        ppr_backup_verify_password($pdo, $actor, $password);
        if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'] ?? '')) {
            ppr_err('Backup file required');
        }
        $raw = file_get_contents($_FILES['file']['tmp_name']);
        $backup = ppr_parse_backup_payload($raw);
        ppr_backup_restore_reply($pdo, $backup, $actor, ['uploadName' => $_FILES['file']['name'] ?? null]);
    }

    // JSON body restore
    $input = $jsonInput !== null ? $jsonInput : ppr_json_input();
    $action = strtolower(trim((string)($input['action'] ?? 'restore')));
    if ($action === 'export' || $action === 'backup') {
        ppr_err('Use GET backup.php?action=export to download a backup file');
    }
    if ($action !== 'restore') {
        ppr_err('Unknown action. Use export or restore');
    }

    $confirm = trim((string)($input['confirm'] ?? ''));
    if (!ppr_data_phrase_ok($confirm, PPR_DATA_RESTORE_PHRASE)) {
        ppr_err('Type the confirmation phrase exactly: RESTORE BACKUP');
    }
    ppr_backup_verify_password($pdo, $actor, (string)($input['password'] ?? ''));

    $payload = $input['backup'] ?? $input['data'] ?? null;
    if ($payload === null && !empty($input['backupJson'])) {
        $payload = $input['backupJson'];
    }
    if ($payload === null) {
        ppr_err('backup object or backupJson required');
    }
    $backup = ppr_parse_backup_payload($payload);
    ppr_backup_restore_reply($pdo, $backup, $actor, []);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        try { $pdo->rollBack(); } catch (Throwable $e2) { /* ignore */ }
    }
    ppr_err('Server error: ' . $e->getMessage(), 500);
}
