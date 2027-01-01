<?php
/**
 * Workshop multi-module JSON snapshot (CMMS + PPR + PPCL + DTMS).
 *
 * GET  ?action=status   — last backup, schedule, disk list
 * GET  ?action=list     — recent backups
 * GET  ?action=download&id=… — download a backup JSON
 * POST { action: "run", mode: "manual"|"auto" }
 * CLI:  php workshop_backup.php run|auto|status
 *
 * Writes under htdocs/workshop-backups/
 * Includes every live base table in workshop_db except retired identity tables
 * (ppr_users / ppcl_s_users / dtms_users). Password hashes included — keep private.
 *
 * The canonical full-suite dump is still mysqldump via inc/dbadmin.php
 * (Admin Panel → Data Administration). This JSON path is
 * the portable screenshot used by studio restore tools.
 */

/* WB_DB_HOST / _NAME / _USER / _PASS were here: localhost, workshop_db, root, empty password.
   The connection now comes from inc/db.php and honours WCC_DB_* (2026-09-16). */
require_once __DIR__ . '/../inc/db.php';
/** Auto interval hours */
const WB_AUTO_HOURS = 24;
/** Keep this many backup files */
const WB_KEEP = 30;

function wb_ok(array $data = [], int $code = 200): void {
    http_response_code($code);
    echo json_encode(array_merge(['status' => 'success'], $data), JSON_UNESCAPED_UNICODE);
    exit;
}
function wb_err(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function wb_pdo(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $pdo = get_wcc_db_connection();
    return $pdo;
}

function wb_dir(): string {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'workshop-backups';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // deny script execution
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|phar)$\">\n  Require all denied\n</FilesMatch>\n");
    }
    return $dir;
}

function wb_state_path(): string {
    return wb_dir() . DIRECTORY_SEPARATOR . 'state.json';
}

function wb_load_state(): array {
    $p = wb_state_path();
    if (!is_file($p)) return [];
    $j = json_decode((string)file_get_contents($p), true);
    return is_array($j) ? $j : [];
}

function wb_save_state(array $state): void {
    file_put_contents(wb_state_path(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/** Retired identity tables — never export or restore. CMMS `users` is the roster. */
function wb_retired_identity_tables(): array {
    return ['ppr_users', 'ppcl_s_users', 'dtms_users'];
}

function wb_list_tables(PDO $pdo): array {
    $all = $pdo->query("SELECT table_name FROM information_schema.tables
                         WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'
                         ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $skip = array_flip(wb_retired_identity_tables());
    $want = [];
    foreach ($all as $t) {
        $t = (string)$t;
        if (isset($skip[$t])) continue;
        $want[] = $t;
    }
    return array_values($want);
}

function wb_module_for_table(string $t): string {
    if (str_starts_with($t, 'ppr_'))  return 'ppr';
    if (str_starts_with($t, 'ppcl'))  return 'ppcl';
    if (str_starts_with($t, 'pcm_') || str_starts_with($t, 'dtms_')) return 'pcm';   /* dtms_: an older database */
    return 'cmms';
}

function wb_schedule_from_db(PDO $pdo): array {
    $hours = WB_AUTO_HOURS;
    $keep  = WB_KEEP;
    try {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM app_settings
                             WHERE setting_key IN ('auto_backup_interval_hours','auto_backup_keep')")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (isset($rows['auto_backup_interval_hours']) && (int)$rows['auto_backup_interval_hours'] > 0) {
            $hours = max(1, min(168, (int)$rows['auto_backup_interval_hours']));
        }
        if (isset($rows['auto_backup_keep']) && (int)$rows['auto_backup_keep'] > 0) {
            $keep = max(1, min(365, (int)$rows['auto_backup_keep']));
        }
    } catch (Throwable $e) {
        // app_settings may be missing on a brand-new install
    }
    return ['hours' => $hours, 'keep' => $keep];
}

function wb_build_backup(PDO $pdo, string $mode = 'manual'): array {
    $tables = [];
    $counts = ['cmms' => 0, 'ppr' => 0, 'ppcl' => 0, 'pcm' => 0, 'tables' => 0, 'rows' => 0];
    $byModule = ['cmms' => [], 'ppr' => [], 'ppcl' => [], 'pcm' => []];

    foreach (wb_list_tables($pdo) as $table) {
        try {
            $safe = str_replace('`', '', $table);
            $cols = $pdo->query('SHOW COLUMNS FROM `' . $safe . '`')->fetchAll(PDO::FETCH_COLUMN);
            $rows = $pdo->query('SELECT * FROM `' . $safe . '`')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            continue;
        }
        $mod = wb_module_for_table($table);
        if (!isset($counts[$mod])) {
            $counts[$mod] = 0;
            $byModule[$mod] = [];
        }
        $entry = [
            'columns' => array_map('strval', $cols ?: []),
            'rows' => $rows,
            'count' => count($rows),
            'module' => $mod,
        ];
        $tables[$table] = $entry;
        $byModule[$mod][$table] = ['count' => count($rows)];
        $counts[$mod] += count($rows);
        $counts['tables']++;
        $counts['rows'] += count($rows);
    }

    $id = 'wb_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    return [
        'format' => 'workshop-backup',
        'version' => 2,
        'id' => $id,
        'mode' => $mode,
        'createdAt' => date('c'),
        'database' => (string)wb_pdo()->query('SELECT DATABASE()')->fetchColumn(),
        'modules' => ['cmms', 'ppr', 'ppcl', 'pcm'],
        'counts' => $counts,
        'moduleTables' => $byModule,
        'tables' => $tables,
        'note' => 'Full workshop_db snapshot (CMMS + PPR + PPCL + People & Competence). Includes password hashes and signatures; certification evidence and document files are in uploads/, not here. Keep private.',
    ];
}

function wb_prune(string $dir, int $keep = WB_KEEP): void {
    $files = glob($dir . DIRECTORY_SEPARATOR . 'workshop-backup-*.json') ?: [];
    usort($files, static function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
    foreach (array_slice($files, $keep) as $old) {
        @unlink($old);
    }
}

function wb_run(string $mode = 'manual'): array {
    $pdo = wb_pdo();
    $sched = wb_schedule_from_db($pdo);
    $payload = wb_build_backup($pdo, $mode);
    $dir = wb_dir();
    $fname = 'workshop-backup-' . date('Ymd_His') . '.json';
    $path = $dir . DIRECTORY_SEPARATOR . $fname;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new RuntimeException('JSON encode failed');
    }
    if (file_put_contents($path, $json) === false) {
        throw new RuntimeException('Could not write backup file');
    }
    $bytes = filesize($path) ?: strlen($json);
    wb_prune($dir, $sched['keep']);

    $state = [
        'lastBackupAt' => $payload['createdAt'],
        'lastBackupId' => $payload['id'],
        'lastFile' => $fname,
        'lastMode' => $mode,
        'lastBytes' => $bytes,
        'lastCounts' => $payload['counts'],
        'autoHours' => $sched['hours'],
        'keep' => $sched['keep'],
        'updatedAt' => date('c'),
    ];
    wb_save_state($state);

    return [
        'id' => $payload['id'],
        'file' => $fname,
        'path' => 'workshop-backups/' . $fname,
        'bytes' => $bytes,
        'counts' => $payload['counts'],
        'createdAt' => $payload['createdAt'],
        'mode' => $mode,
    ];
}

function wb_list_backups(int $limit = 20): array {
    $dir = wb_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . 'workshop-backup-*.json') ?: [];
    usort($files, static function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        $meta = [
            'file' => basename($f),
            'path' => 'workshop-backups/' . basename($f),
            'bytes' => filesize($f) ?: 0,
            'mtime' => date('c', filemtime($f) ?: time()),
        ];
        // lightweight peek of counts from first 8KB is unreliable; read JSON head only if small
        if (($meta['bytes'] ?? 0) < 2_000_000) {
            $j = json_decode((string)file_get_contents($f), true);
            if (is_array($j)) {
                $meta['id'] = $j['id'] ?? null;
                $meta['counts'] = $j['counts'] ?? null;
                $meta['mode'] = $j['mode'] ?? null;
                $meta['createdAt'] = $j['createdAt'] ?? $meta['mtime'];
            }
        }
        $out[] = $meta;
    }
    return $out;
}

function wb_status(): array {
    $pdo = wb_pdo();
    $sched = wb_schedule_from_db($pdo);
    $state = wb_load_state();
    $lastAt = $state['lastBackupAt'] ?? null;
    $due = true;
    $nextDue = null;
    if ($lastAt) {
        $ts = strtotime($lastAt);
        if ($ts) {
            $next = $ts + ($sched['hours'] * 3600);
            $nextDue = date('c', $next);
            $due = time() >= $next;
        }
    }
    $list = wb_list_backups(5);
    $modules = ['cmms' => 0, 'ppr' => 0, 'ppcl' => 0, 'pcm' => 0];
    foreach (wb_list_tables($pdo) as $t) {
        $modules[wb_module_for_table($t)]++;
    }
    return [
        'autoHours' => $sched['hours'],
        'keep' => $sched['keep'],
        'backupDir' => 'workshop-backups/',
        'database' => (string)wb_pdo()->query('SELECT DATABASE()')->fetchColumn(),
        'modules' => ['cmms', 'ppr', 'ppcl', 'pcm'],
        'tableCounts' => $modules,
        'last' => $state ?: null,
        'autoDue' => $due,
        'nextDueAt' => $nextDue,
        'recent' => $list,
        'serverTime' => date('c'),
        'note' => 'JSON snapshot of every live workshop_db table (CMMS + PPR + PPCL + People & Competence). Canonical SQL dump is Data Administration.',
    ];
}

if (defined('WB_LIB_ONLY') && WB_LIB_ONLY) {
    return;
}

// ---------- CLI ----------
if (PHP_SAPI === 'cli') {
    $cmd = $argv[1] ?? 'status';
    try {
        if ($cmd === 'run' || $cmd === 'manual') {
            $r = wb_run('manual');
            echo json_encode(['status' => 'success', 'backup' => $r], JSON_PRETTY_PRINT) . "\n";
            exit(0);
        }
        if ($cmd === 'auto') {
            $st = wb_status();
            if (empty($st['autoDue'])) {
                echo json_encode(['status' => 'success', 'skipped' => true, 'reason' => 'not due', 'statusInfo' => $st], JSON_PRETTY_PRINT) . "\n";
                exit(0);
            }
            $r = wb_run('auto');
            echo json_encode(['status' => 'success', 'backup' => $r], JSON_PRETTY_PRINT) . "\n";
            exit(0);
        }
        echo json_encode(['status' => 'success'] + wb_status(), JSON_PRETTY_PRINT) . "\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

// ---------- HTTP ----------
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
// Same-origin only. This previously reflected $_SERVER['HTTP_ORIGIN'] back, which
// lets any site name itself as an allowed origin. Audit 2026-09-06.
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Every HTTP action here reads or writes a full multi-module database snapshot,
// including password hashes (see the file header). It had NO authentication of any
// kind: ?action=download served the dump to anonymous callers. Gated on the same
// permission _mgmt/admin_backup.php uses for the equivalent SQL dump. The CLI path
// above is unaffected, so Data Administration snapshots keep working. Audit 2026-09-06.
require_once __DIR__ . '/../inc/api_guard.php';
api_guard_perm('manage_settings');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = strtolower(trim((string)($_GET['action'] ?? '')));
    $body = [];
    if ($method === 'POST') {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw ?: '', true);
        if (!is_array($body)) $body = $_POST ?: [];
        if ($action === '') $action = strtolower(trim((string)($body['action'] ?? 'run')));
    }
    if ($action === '') $action = 'status';

    if ($action === 'status') {
        wb_ok(wb_status());
    }
    if ($action === 'list') {
        wb_ok(['backups' => wb_list_backups((int)($_GET['limit'] ?? 20))]);
    }
    if ($action === 'download') {
        $file = basename((string)($_GET['file'] ?? $_GET['id'] ?? ''));
        if ($file === '' || !preg_match('/^workshop-backup-[\w\-.]+\.json$/', $file)) {
            wb_err('Invalid file');
        }
        $path = wb_dir() . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) wb_err('Backup not found', 404);
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    if ($action === 'run' || $action === 'backup' || $action === 'manual') {
        $mode = strtolower(trim((string)($body['mode'] ?? 'manual')));
        if (!in_array($mode, ['manual', 'auto'], true)) $mode = 'manual';
        if ($mode === 'auto') {
            $st = wb_status();
            if (empty($st['autoDue'])) {
                wb_ok(['skipped' => true, 'reason' => 'Backup not due yet', 'statusInfo' => $st]);
            }
        }
        $r = wb_run($mode);
        wb_ok(['backup' => $r, 'message' => 'Backup created']);
    }
    if ($action === 'auto') {
        $st = wb_status();
        if (empty($st['autoDue'])) {
            wb_ok(['skipped' => true, 'reason' => 'Backup not due yet', 'statusInfo' => $st]);
        }
        $r = wb_run('auto');
        wb_ok(['backup' => $r, 'message' => 'Automatic backup created']);
    }

    wb_err('Unknown action. Use status|list|download|run|auto');
} catch (Throwable $e) {
    wb_err('Backup error: ' . $e->getMessage(), 500);
}
