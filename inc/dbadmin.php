<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * WCC CMMS — Data Administration helpers (backup / restore / flush).
 *
 * Shells out to the MariaDB client tools (mysqldump / mysql), found by wcc_db_tool() rather
 * than assumed to be under C:\xampp. These are powerful, destructive operations — callers MUST
 * gate on require_perm('manage_settings') + CSRF, and every destructive path auto-takes a full
 * backup first.
 */

require_once __DIR__ . '/db.php';

/* The database these tools act on is the one the application is connected to - the same
   settings inc/db.php uses, never a second copy. These constants used to be the literals
   'workshop_db' and 'root', which is how a site with its own WCC_DB_NAME got a pre-restore
   safety dump of the wrong database and a restore written into workshop_db. */
if (!defined('WCC_DB_NAME')) { define('WCC_DB_NAME', WccDatabase::config()['name']); }
if (!defined('WCC_DB_USER')) { define('WCC_DB_USER', WccDatabase::config()['user']); }
const WCC_BACKUP_DIR = __DIR__ . '/../backups';

/**
 * Absolute path to a MariaDB client tool ('mysqldump' or 'mysql', by either name: newer MariaDB may install only
 * 'mariadb-dump' and 'mariadb'), or null when none is found.
 *
 * In order: WCC_MYSQL_BIN (a directory, for a site whose tools live somewhere unusual), then
 * the server's own @@basedir/bin - which is where the client that matches the running server
 * lives, and on XAMPP resolves to C:\xampp\mysql\bin wherever XAMPP was installed - then PATH.
 * It used to be the literal C:\xampp\mysql\bin\, so a copy of WCC installed anywhere else had
 * no backups at all: the wizard's mandatory baseline was skipped with one line in the error
 * log, and the admin page reported a failure it could not explain.
 */
function wcc_db_tool(string $tool): ?string
{
    if (!in_array($tool, ['mysqldump', 'mysql'], true)) { return null; }
    $names = $tool === 'mysqldump' ? ['mysqldump', 'mariadb-dump'] : ['mysql', 'mariadb'];
    $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';

    $dirs = [];
    $env = getenv('WCC_MYSQL_BIN');
    if (is_string($env) && $env !== '') { $dirs[] = $env; }
    try {
        $base = (string)get_wcc_db_connection()->query('SELECT @@basedir')->fetchColumn();
        if ($base !== '') { $dirs[] = rtrim($base, '/\\') . '/bin'; }
    } catch (Throwable $e) { /* no connection: fall through to PATH */ }

    foreach ($dirs as $d) {
        foreach ($names as $name) {
            $p = rtrim(str_replace('\\', '/', $d), '/') . '/' . $name . $ext;
            if (is_file($p)) { return $p; }
        }
    }

    $which = PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ';
    foreach ($names as $name) {
        $found = trim((string)@shell_exec($which . escapeshellarg($name) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        $first = strtok($found, "\r\n");
        if ($first !== false && is_file($first)) { return str_replace('\\', '/', $first); }
    }
    return null;
}

/**
 * Run a MariaDB client tool against the configured database.
 *
 * The password goes to the child in MYSQL_PWD, not on the command line, where any user on the
 * server could read it from the process list. The child gets the parent's whole environment
 * plus that one variable: on Windows a process started without SystemRoot cannot open a socket,
 * so a trimmed environment turns into "can't connect" with nothing to say why.
 *
 * The command is passed to proc_open as an ARRAY, so no shell parses it and nothing is quoted:
 * on Windows escapeshellarg() silently turns % and ! into spaces, which would corrupt a backup
 * path or a database name that happens to contain one.
 *
 * @param list<string> $args  extra arguments, passed verbatim
 * @return array{rc:int,stdout:string,stderr:string}|null  null when the tool or process is unavailable
 */
function wcc_db_run_tool(string $tool, array $args, ?string $stdinFile = null): ?array
{
    $bin = wcc_db_tool($tool);
    if ($bin === null) { return null; }
    $c = WccDatabase::config();

    $cmd = array_merge([$bin, '--host=' . $c['host'], '--port=' . $c['port'], '--user=' . $c['user']],
                       array_values($args));

    $env = getenv();
    if ($c['pass'] !== '') { $env['MYSQL_PWD'] = $c['pass']; }

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $desc, $pipes, null, $env);
    if (!is_resource($proc)) { return null; }

    if ($stdinFile !== null) {
        // Stream in 1 MB chunks - no full-file memory load, no dependence on upload limits.
        $fh = fopen($stdinFile, 'rb');
        if ($fh) {
            while (!feof($fh)) { fwrite($pipes[0], (string)fread($fh, 1 << 20)); }
            fclose($fh);
        }
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['rc' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * Full mysqldump of the configured database into $file. Returns [ok,bytes,error].
 * Used by wcc_db_backup() and by the first-run baseline, so there is one way to take a dump.
 *
 * @return array{ok:bool,bytes:int,error:?string}
 */
function wcc_db_dump_to(string $file): array
{
    $r = wcc_db_run_tool('mysqldump', [
        '--single-transaction', '--routines', '--events', '--add-drop-table',
        '--result-file=' . $file, WccDatabase::config()['name'],
    ]);
    if ($r === null) {
        return ['ok' => false, 'bytes' => 0,
                'error' => __('mgmt.admin_backup.err_mysqldump_was_not_found_set_wcc_mysql_bin_to_the_6f9d')];
    }
    clearstatcache(true, $file);
    $ok = ($r['rc'] === 0 && is_file($file) && filesize($file) > 0);
    if (!$ok && is_file($file)) { @unlink($file); }
    return [
        'ok'    => $ok,
        'bytes' => $ok ? (int)filesize($file) : 0,
        'error' => $ok ? null : __('mgmt.admin_backup.err_mysqldump_failed', ['code' => $r['rc'], 'detail' => trim($r['stderr'] . ' ' . $r['stdout'])]),
    ];
}

/** Full mysqldump of the whole database into backups/. Returns [ok,path,filename,bytes,error]. */
function wcc_db_backup(?string $label = null): array
{
    $dir = WCC_BACKUP_DIR;
    if (!is_dir($dir)) @mkdir($dir, 0777, true);

    $safe = $label ? '_' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $label) : '';
    $file = $dir . '/wcc_backup_' . date('Ymd_His') . $safe . '.sql';

    $r  = wcc_db_dump_to($file);
    $ok = $r['ok'];
    return [
        'ok'       => $ok,
        'path'     => $ok ? $file : null,
        'filename' => $ok ? basename($file) : null,
        'bytes'    => $r['bytes'],
        'error'    => $r['error']];
}

/** Restore a .sql dump by streaming it to the mysql client's stdin. Returns [ok,error]. */
function wcc_db_restore(string $sqlPath): array
{
    if (!is_file($sqlPath)) return ['ok' => false, 'error' => __('mgmt.admin_backup.err_backup_file_not_found')];

    /* Into the database the application is connected to - see WCC_DB_NAME above. */
    $r = wcc_db_run_tool('mysql', [WccDatabase::config()['name']], $sqlPath);
    if ($r === null) {
        return ['ok' => false, 'error' => __('mgmt.admin_backup.err_the_mysql_client_was_not_found_set_wcc_mysql_bin_to_3fc8')];
    }
    $ok = ($r['rc'] === 0);
    return ['ok' => $ok, 'error' => $ok ? null : __('mgmt.admin_backup.err_restore_failed', ['code' => $r['rc'], 'detail' => trim((string)$r['stderr'])])];
}

/**
 * Live base tables grouped for the flush UI, each with an exact row count.
 * Groups: transactional (safe-ish), reference, config, system (danger).
 */
/* The classification arrays below no longer name eam_directory,
 * notification_broadcast, scheduled_reports, system_audit_logs, team_directory or
 * ticket_parts_consumed: those six were dropped on 2026-09-10 (findings E8/E9/E6) after
 * verifying no statement anywhere queried them and no foreign key referenced them.
 *
 * Removing the names was housekeeping, not a fix - this function reads the live table
 * list from information_schema and uses these arrays only for in_array() grouping, so a
 * name with no matching table was simply never matched. Worth knowing when reading the
 * drop check in _audit/drop_dead_tables.php, whose first version treated these very
 * entries as coupling and refused to drop anything. */
function wcc_db_tables(): array
{
    $pdo = get_wcc_db_connection();
    $names = $pdo->query("SELECT table_name FROM information_schema.tables
                           WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'
                           ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);

    // Transactional = day-to-day CMMS records (safe-ish to clear).
    $transactional = ['active_tickets','ticket_actions','ticket_comments','ticket_attachments',
                      'work_orders','wo_attachments','work_order_levels','pm_overlaps','pm_plan_jobs','wo_step_times','wo_time_proposals','wo_time_periods','user_drafts','purchase_orders','po_items','po_status_logs','po_documents',
                      'inventory_ledger','department_budget_logs','notifications',
                      'analytics_logs','rate_limit',
                      'pto_logs','pto_requests','user_schedules','client_actions','ppcl_s_override_requests',
                      /* Boards (DR-02, 0087) */ 'boards','board_members','board_points','board_point_tasks','board_point_links','board_point_comments'];
    // Reference = master/setup data (clearing means re-setting up the plant).
    $reference = ['inventory_parts','equipment','equipment_categories','production_lines','workshops','vendors_suppliers','uuid_rules','departments','pm_schedules',
                  'pm_checklists','pm_checklist_items','pm_checklist_includes','pm_checklist_standards','pm_plan_groups','pm_plan_group_members','pm_plan_closures','equipment_bom','equipment_documents','equipment_status_history',
                  'line_equipment_slots','toolings','tooling_bom','tooling_documents',
                  'currencies','exchange_rates',   /* 0067 (OP-47) */
                  'ppcl_s_printers'];   /* 0101 (OP-111) */
    // Config = accounts / RBAC / settings (clearing breaks login & app config).
    $config = ['users','role_definitions','app_settings','user_registration_config',
               'user_pto_balances','donation_prompt_prefs'];
    // System = migration bookkeeping and the audit log, the one log of all four modules.
    $system = ['schema_migrations', 'audit_log'];

    $groups = [
        'transactional' => [],
        'ppr'           => [],
        'ppcl'          => [],
        'pcm'           => [],
        'reference'     => [],
        'config'        => [],
        'system'        => []];
    $skip = array_flip(wcc_retired_identity_tables());
    foreach ($names as $t) {
        if (isset($skip[$t])) continue;
        try { $count = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); }
        catch (Throwable $e) { $count = 0; }
        $mod = wcc_backup_module_for_table((string)$t);
        if ($mod === 'ppr')                         $g = 'ppr';
        elseif ($mod === 'ppcl')                    $g = 'ppcl';
        elseif ($mod === 'pcm')                     $g = 'pcm';
        elseif (in_array($t, $transactional, true)) $g = 'transactional';
        elseif (in_array($t, $reference, true))     $g = 'reference';
        elseif (in_array($t, $config, true))        $g = 'config';
        elseif (in_array($t, $system, true))        $g = 'system';
        else                                        $g = 'reference'; // unknown/new CMMS table → reference
        $groups[$g][] = ['name' => $t, 'rows' => $count];
    }
    return $groups;
}

/** FK-safe TRUNCATE of validated tables. Returns [table => [ok, cleared|error]]. */
function wcc_db_flush(array $tables): array
{
    $pdo = get_wcc_db_connection();
    $valid = $pdo->query("SELECT table_name FROM information_schema.tables
                           WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    $map = [];
    foreach ($valid as $v) $map[strtolower($v)] = $v; // exact-case lookup, anti-injection whitelist

    $results = [];
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
    foreach ($tables as $t) {
        $key = strtolower((string)$t);
        if (!isset($map[$key])) { $results[(string)$t] = ['ok' => false, 'error' => __('mgmt.admin_backup.err_unknown_table')]; continue; }
        $name = $map[$key];
        try {
            $before = (int)$pdo->query("SELECT COUNT(*) FROM `$name`")->fetchColumn();
            $pdo->exec("TRUNCATE TABLE `$name`");
            /* OP-98 A: machine ids start over after this, and the old rows would land on the new machines */
            if ($name === 'equipment') { $pdo->exec('TRUNCATE TABLE `equipment_status_history`'); }
            /* 0096: the same for order ids, and proposals live inside their period */
            if ($name === 'work_orders') { $pdo->exec('TRUNCATE TABLE `wo_step_times`'); }
            if ($name === 'wo_time_periods') { $pdo->exec('TRUNCATE TABLE `wo_time_proposals`'); }
            $results[$name] = ['ok' => true, 'cleared' => $before];
        } catch (Throwable $e) {
            $results[$name] = ['ok' => false, 'error' => $e->getMessage()];
        }
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS=1");

    /* The proficiency ladder is computed from tickets, work orders, equipment and skills. Flushing any of them
       left everyone's hours standing (pcm_experience is only refreshed when work closes), so a site that
       cleared its test tickets still showed the hours. Re-count it from what is left. */
    $ladderSources = ['active_tickets', 'ticket_actions', 'work_orders', 'equipment', 'pcm_skills', 'pm_schedules', 'pm_checklist_items', 'work_order_levels', 'users'];
    if (array_intersect(array_map('strtolower', array_keys($results)), $ladderSources) !== []) {
        try {
            require_once __DIR__ . '/pcm_experience.php';
            $r = pcm_experience_refresh($pdo, null, false);
            $results['__ladder__'] = ['ok' => true, 'cleared' => 0, 'note' => 'proficiency ladder re-counted (' . $r['rows'] . ' rows)'];
        } catch (Throwable $e) {
            error_log('[WCC flush] ladder rebuild failed: ' . $e->getMessage());
            $results['__ladder__'] = ['ok' => false, 'error' => __('mgmt.admin_backup.err_ladder_rebuild_failed_run_it_from_the_ladder_page')];
        }
    }

    /* David, 2026-09-19: "even can be a feature". A flush that takes the last administrator with
       it leaves a database nobody can sign in to, so the first-run toggle goes back to 0 and the
       site lands on the setup wizard again instead of a login form that cannot succeed. Judged by
       asking RBAC who can still manage users - never by whether `users` happens to be empty. */
    try {
        require_once __DIR__ . '/install.php';
        if (wcc_install_admin_missing($pdo)) {
            $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'System\', ?, ?)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute(['installed', '0']);
            $results['__setup__'] = ['ok' => true, 'cleared' => 0,
                'note' => 'no administrator remains - first-run setup re-opened at /install/'];
        }
    } catch (Throwable $e) {
        error_log('dbadmin: could not re-open first-run setup after a flush: ' . $e->getMessage());
    }

    return $results;
}

/**
 * What Factory Reset can empty (OP-99 I, David 2026-11-04: "Make this manageable / flush setup"): one tick per group on
 * Backup & Data. 'default' is what is ticked when the page opens: the day-to-day records yes, setup (PM schedules,
 * departments) and the audit log no. 'needs' goes along and cannot be unticked: a flush runs with FOREIGN_KEY_CHECKS off,
 * so a department emptied under its purchase orders would leave orphans, not an error. Tables that point at each other
 * share a group for the same reason. Accounts, roles, settings, master data and module tables are never here.
 *
 * @return array<string,array{default:bool,needs:list<string>,tables:list<string>}>
 */
function wcc_factory_reset_groups(): array
{
    return [
        'work'         => ['default' => true,  'needs' => [], 'tables' => ['active_tickets', 'ticket_actions', 'ticket_comments', 'ticket_attachments', 'work_orders', 'wo_attachments', 'work_order_levels', 'pm_overlaps', 'pm_plan_jobs', 'wo_step_times', 'wo_time_proposals', 'wo_time_periods', 'user_drafts', 'client_actions']],
        'purchasing'   => ['default' => true,  'needs' => [], 'tables' => ['purchase_orders', 'po_items', 'po_status_logs', 'po_documents', 'department_budget_logs', 'inventory_ledger']],
        'time_off'     => ['default' => true,  'needs' => [], 'tables' => ['pto_requests', 'pto_logs', 'user_schedules']],
        'boards'       => ['default' => true,  'needs' => [], 'tables' => ['boards', 'board_members', 'board_points', 'board_point_tasks', 'board_point_links', 'board_point_comments']],
        'bells'        => ['default' => true,  'needs' => [], 'tables' => ['notifications', 'analytics_logs', 'rate_limit']],
        'pm_schedules' => ['default' => false, 'needs' => [], 'tables' => ['pm_schedules', 'pm_overlaps', 'pm_plan_jobs']],
        'departments'  => ['default' => false, 'needs' => ['purchasing'], 'tables' => ['departments']],
        'audit'        => ['default' => false, 'needs' => [], 'tables' => ['audit_log']],
    ];
}

/**
 * The tables a chosen reset empties, with what each chosen group needs. [] when nothing is chosen or a name is not a
 * group: a stale or forged form empties nothing, not the part of it that could be read.
 *
 * @param list<string> $chosen
 * @return list<string>
 */
function wcc_factory_reset_tables(array $chosen): array
{
    $groups = wcc_factory_reset_groups();
    $tables = [];
    foreach ($chosen as $g) {
        if (!isset($groups[$g])) { return []; }
        foreach (array_merge([$g], $groups[$g]['needs']) as $k) {
            $tables = array_merge($tables, $groups[$k]['tables'] ?? []);
        }
    }
    return array_values(array_unique($tables));
}

/**
 * What a reset does beyond emptying tables. Purchase orders gone and departments kept: what the departments consumed was
 * those orders, so it goes back to 0 and the allocated budgets stay - the same shape of result as wcc_db_flush().
 *
 * @param list<string> $tables
 * @return array<string,array<string,mixed>>
 */
function wcc_factory_reset_after(array $tables): array
{
    if (!in_array('purchase_orders', $tables, true) || in_array('departments', $tables, true)) { return []; }
    try {
        $n = get_wcc_db_connection()->exec('UPDATE departments SET budget_consumed = 0');
        return ['__budget__' => ['ok' => true, 'cleared' => 0, 'note' => 'budget consumed set to 0 on ' . (int)$n . ' department(s)']];
    } catch (Throwable $e) {
        error_log('[WCC factory reset] budget_consumed: ' . $e->getMessage());
        return ['__budget__' => ['ok' => false, 'error' => __('mgmt.admin_backup.err_budget_consumed_could_not_be_reset')]];
    }
}

/** Saved backups in backups/, newest first. */
function wcc_list_backups(): array
{
    if (!is_dir(WCC_BACKUP_DIR)) return [];
    $list = [];
    foreach (glob(WCC_BACKUP_DIR . '/*.sql') as $f) {
        $list[] = ['name' => basename($f), 'bytes' => (int)filesize($f), 'mtime' => (int)filemtime($f)];
    }
    usort($list, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $list;
}

/** Resolve a chosen backup filename to a real path inside backups/ (traversal-safe). */
function wcc_backup_path(string $filename): ?string
{
    $base = basename($filename); // strip any directory component
    if (substr($base, -4) !== '.sql') return null;
    $p = WCC_BACKUP_DIR . '/' . $base;
    return is_file($p) ? $p : null;
}

/** Retired per-module identity tables — never dump, restore, or flush. CMMS `users` is the roster. */
function wcc_retired_identity_tables(): array
{
    return ['ppr_users', 'ppcl_s_users', 'dtms_users'];
}

/** Which suite module a base table belongs to. */
function wcc_backup_module_for_table(string $t): string
{
    if (str_starts_with($t, 'ppr_'))  return 'ppr';
    if (str_starts_with($t, 'ppcl'))  return 'ppcl';
    if (str_starts_with($t, 'pcm_') || str_starts_with($t, 'dtms_')) return 'pcm';   /* dtms_: an older database or backup */
    return 'cmms';
}

/** Every live base table in workshop_db except retired identity tables. */
function wcc_backup_include_tables(PDO $pdo): array
{
    $names = $pdo->query("SELECT table_name FROM information_schema.tables
                           WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'
                           ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $skip = array_flip(wcc_retired_identity_tables());
    $out = [];
    foreach ($names as $t) {
        $t = (string)$t;
        if (isset($skip[$t])) continue;
        $out[] = $t;
    }
    return $out;
}

function wcc_backup_setting_defaults(): array
{
    return [
        /* auto_backup_enabled and auto_backup_interval_hours were removed with the scheduled
           jobs (G7, 2026-09-15): nothing fires on an interval any more, so a setting that
           claims otherwise would be untrue. Retention still applies to rotating snapshots. */
        'auto_backup_keep'           => '30',
        'auto_backup_last_at'        => '',
        'auto_backup_last_file'      => '',
        'auto_backup_last_bytes'     => '',
        'auto_backup_last_error'     => ''];
}

function wcc_backup_settings(?PDO $pdo = null): array
{
    $pdo = $pdo ?: get_wcc_db_connection();
    $out = wcc_backup_setting_defaults();
    foreach ($out as $key => $default) {
        $st = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        if ($v === false) {
            $ins = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Backup', ?, ?)");
            $ins->execute([$key, $default]);
            $out[$key] = $default;
        } else {
            $out[$key] = (string)$v;
        }
    }
    return $out;
}

function wcc_backup_set(string $key, string $value, ?PDO $pdo = null): void
{
    $pdo = $pdo ?: get_wcc_db_connection();
    $st = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value) VALUES ('Backup', ?, ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $st->execute([$key, $value]);
}

/** Newest-first auto snapshots (`*_auto.sql`). Manual dumps are never pruned. */
function wcc_prune_auto_backups(int $keep): int
{
    $keep = max(1, $keep);
    $files = glob(WCC_BACKUP_DIR . '/wcc_backup_*_auto.sql') ?: [];
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    $removed = 0;
    foreach (array_slice($files, $keep) as $old) {
        if (@unlink($old)) $removed++;
    }
    return $removed;
}

/**
 * Take a rotating snapshot now and prune old ones to the configured retention.
 *
 * There is no interval any more: the scheduled job that consulted one was deleted (G7), so
 * this always runs. Named "auto" for the *_auto.sql filename it rotates, which manual dumps
 * are never part of.
 */
function wcc_auto_backup_run(string $mode = 'auto-now'): array
{
    $pdo = get_wcc_db_connection();
    $settings = wcc_backup_settings($pdo);

    $r = wcc_db_backup('auto');
    $keep = max(1, (int)($settings['auto_backup_keep'] ?? 30));
    $pruned = 0;
    if ($r['ok']) {
        $pruned = wcc_prune_auto_backups($keep);
        wcc_backup_set('auto_backup_last_at', date('c'), $pdo);
        wcc_backup_set('auto_backup_last_file', (string)$r['filename'], $pdo);
        wcc_backup_set('auto_backup_last_bytes', (string)$r['bytes'], $pdo);
        wcc_backup_set('auto_backup_last_error', '', $pdo);
        /* here and not in each caller: the button and scripts/backup_run.php leave the same record */
        require_once __DIR__ . '/audit.php';
        wcc_audit_log('data.backup', 'database', WCC_DB_NAME, null, [
            'file' => $r['filename'], 'bytes' => $r['bytes'], 'mode' => $mode,
        ], $mode === 'task' ? 'Full suite auto backup (scheduled)' : 'Full suite auto backup (run now)');
    } else {
        wcc_backup_set('auto_backup_last_error', (string)$r['error'], $pdo);
    }

    return [
        'ok'       => (bool)$r['ok'],
        'skipped'  => false,
        'path'     => $r['path'] ?? null,
        'filename' => $r['filename'] ?? null,
        'bytes'    => (int)($r['bytes'] ?? 0),
        'pruned'   => $pruned,
        'error'    => $r['error'] ?? null];
}
