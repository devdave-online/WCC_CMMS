<?php


require_once __DIR__ . '/../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
include __DIR__ . '/../auth.php';
require_once __DIR__ . '/../rbac.php';
require_perm('manage_settings');

require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/audit.php';
require_once __DIR__ . '/../inc/dbadmin.php';
require_once __DIR__ . '/../inc/demo_mode.php';

// Data Administration can back up, restore and TRUNCATE the whole database, and
// it hands out dumps containing every password hash. There is no safe subset to
// expose publicly, so on a demo instance the page is closed outright.
wcc_demo_block_page('Data Administration (backup, restore and flush)');

$pdo = get_wcc_db_connection();
require_once __DIR__ . '/../inc/capacity.php';
require_once __DIR__ . '/../inc/appkey.php';

/* The capacity script, downloadable for as long as the installation exists. It used to live only
   on the setup wizard's final page, which answers 403 once an administrator exists - so anyone who
   did not download it in that one moment could never get it again, and the script's own closing
   line pointed at a tool that does not ship. A GET for the same reason as the wizard's: it hands
   over text and changes nothing; the only input is a clamped user count. */
if (($_GET['download'] ?? '') === 'capacity' && wcc_capacity_applies()) {
    $users = max(1, min(5000, (int)($_GET['users'] ?? 500)));
    $body  = wcc_capacity_script(wcc_capacity_plan($users, $pdo));
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="wcc-capacity-setup.ps1"');
    header('Content-Length: ' . strlen($body));
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

// ------------------------------------------------------------------
// POST handlers — every action is manage_settings-gated + CSRF-checked.
// Destructive actions (restore/flush) auto-take a full backup first and
// require a typed confirmation word. Uses Post/Redirect/Get so a refresh
// never re-fires a destructive action.
// ------------------------------------------------------------------
function wcc_da_flash($type, $msg) { $_SESSION['wcc_dataadmin_flash'] = ['type' => $type, 'msg' => $msg]; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = $_POST['action'] ?? '';

    if ($action === 'download_backup') {
        $r = wcc_db_backup();
        if ($r['ok']) {
            wcc_audit_log('data.backup', 'database', WCC_DB_NAME, null, ['file' => $r['filename'], 'bytes' => $r['bytes']], 'Full DB backup (download)');
            header('Content-Type: application/sql');
            header('Content-Disposition: attachment; filename="' . $r['filename'] . '"');
            header('Content-Length: ' . $r['bytes']);
            readfile($r['path']);
            exit;
        }
        wcc_da_flash('error', $r['error']);
        header('Location: /_mgmt/admin_backup.php'); exit;
    }

    if ($action === 'save_backup') {
        $r = wcc_db_backup();
        if ($r['ok']) {
            wcc_audit_log('data.backup', 'database', WCC_DB_NAME, null, ['file' => $r['filename']], 'Full DB snapshot to server');
            wcc_da_flash('success', __('mgmt.admin_backup.snapshot_saved', ['file' => $r['filename'], 'kb' => round($r['bytes'] / 1024)]));
        } else {
            wcc_da_flash('error', $r['error']);
        }
        header('Location: /_mgmt/admin_backup.php'); exit;
    }

    if ($action === 'restore') {
        if (($_POST['confirm_word'] ?? '') !== 'RESTORE') {
            wcc_da_flash('error', __('mgmt.admin_backup.type_restore'));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        $src = null; $srcLabel = '';
        if (!empty($_FILES['sql_file']['name']) && ($_FILES['sql_file']['error'] ?? 1) === UPLOAD_ERR_OK) {
            $tmp = $_FILES['sql_file']['tmp_name'];
            if (is_uploaded_file($tmp) && strtolower(pathinfo($_FILES['sql_file']['name'], PATHINFO_EXTENSION)) === 'sql') {
                $src = $tmp; $srcLabel = 'upload: ' . basename((string)$_FILES['sql_file']['name']);
            } else {
                wcc_da_flash('error', __('mgmt.admin_backup.upload_valid_sql'));
                header('Location: /_mgmt/admin_backup.php'); exit;
            }
        } elseif (!empty($_POST['backup_file'])) {
            $src = wcc_backup_path($_POST['backup_file']); $srcLabel = basename((string)$_POST['backup_file']);
            if (!$src) { wcc_da_flash('error', __('mgmt.admin_backup.backup_not_found')); header('Location: /_mgmt/admin_backup.php'); exit; }
        } else {
            wcc_da_flash('error', __('mgmt.admin_backup.pick_source'));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }

        $pre = wcc_db_backup('pre_restore');           // mandatory undo point
        /* mandatory means it: without the safety snapshot the page promised, nothing is restored (2026-10-29 - a failed
           snapshot used to be reported only after the restore had already replaced every table) */
        if (empty($pre['ok'])) {
            wcc_audit_log('data.restore', 'database', WCC_DB_NAME, null, ['source' => $srcLabel, 'ok' => false, 'refused' => 'no safety snapshot'], 'DB restore refused');
            wcc_da_flash('error', __('mgmt.admin_backup.safety_failed_restore', ['error' => (string)($pre['error'] ?? '')]));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        $res = wcc_db_restore($src);
        wcc_audit_log('data.restore', 'database', WCC_DB_NAME, null, ['source' => $srcLabel, 'pre_backup' => $pre['filename'] ?? null, 'ok' => $res['ok']], 'DB restore');
        if ($res['ok']) {
            wcc_da_flash('success', __('mgmt.admin_backup.restored_from', ['source' => $srcLabel, 'snapshot' => $pre['filename'] ?? '—']));
        } else {
            /* the safety snapshot exists (refused above otherwise), so the message always names it */
            wcc_da_flash('error', __('mgmt.admin_backup.restore_failed_snapshot', ['error' => $res['error'], 'snapshot' => $pre['filename'] ?? '—']));
        }
        header('Location: /_mgmt/admin_backup.php'); exit;
    }

    if ($action === 'save_snapshot_retention') {
        $keep = max(1, min(365, (int)($_POST['auto_backup_keep'] ?? 30)));
        wcc_backup_set('auto_backup_keep', (string)$keep);
        wcc_audit_log('data.backup', 'database', WCC_DB_NAME, null, ['keep' => $keep], 'Snapshot retention saved');
        wcc_da_flash('success', __('mgmt.admin_backup.keeping_last_n', ['n' => $keep]));
        header('Location: /_mgmt/admin_backup.php'); exit;
    }

    if ($action === 'run_auto_now') {
        $r = wcc_auto_backup_run();
        if ($r['ok']) {
            wcc_da_flash('success', (int)$r['pruned'] > 0
                ? __('mgmt.admin_backup.suite_snapshot_saved_pruned', ['file' => $r['filename'], 'kb' => round($r['bytes'] / 1024), 'pruned' => (int)$r['pruned']])
                : __('mgmt.admin_backup.suite_snapshot_saved', ['file' => $r['filename'], 'kb' => round($r['bytes'] / 1024)]));
        } else {
            wcc_da_flash('error', $r['error'] ?? __('mgmt.admin_backup.auto_backup_failed'));
        }
        header('Location: /_mgmt/admin_backup.php'); exit;
    }

    /* Open the first-run wizard in preview, for testing. It sets app_settings.installed to 0 and
       touches NOTHING else - no flush, no backup, no rows. The wizard then refuses every write
       because an administrator still exists, and its "Close preview" button sets the flag back. */
    if ($action === 'preview_setup') {
        require_once __DIR__ . '/../inc/install.php';
        $pdo = get_wcc_db_connection();
        $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'System\', ?, ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute(['installed', '0']);
        wcc_audit_log('settings.update', 'setting', 'installed', null,
            ['value' => '0', 'why' => 'first-run setup opened in preview from Backup & data']);
        wcc_da_flash('ok', __('mgmt.admin_backup.preview_open'));
        header('Location: /install/'); exit;
    }

    /* OP-99 I (David 2026-11-04: "Make this manageable / flush setup"): Factory Reset empties the groups ticked on this page
       (wcc_factory_reset_groups()). One path with the flush, so it keeps every guard below: the typed word, the refusal of
       module tables, the safety snapshot (P3-323), the re-opened setup when no administrator is left (wcc_db_flush()), and
       the audit row, written AFTER the tables are emptied so that it survives an emptied audit log. */
    if ($action === 'flush' || $action === 'factory_reset') {
        if (($_POST['confirm_word'] ?? '') !== 'FLUSH') {
            wcc_da_flash('error', __('mgmt.admin_backup.type_flush'));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        $resetGroups = $action === 'factory_reset' ? array_values(array_filter((array)($_POST['reset_groups'] ?? []), 'is_string')) : null;
        $tables = $resetGroups !== null ? wcc_factory_reset_tables($resetGroups) : ($_POST['tables'] ?? []);
        if (!is_array($tables) || !$tables) {
            wcc_da_flash('error', $resetGroups !== null ? __('mgmt.admin_backup.select_one_reset') : __('mgmt.admin_backup.select_one_table'));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        /* DR-07 A10 (David, 2026-10-21: "owner: the module pages"): PPR and PPCL data is emptied on the module's own
           data page (_ppr/data.php, _ppcl/data.php), which asks for the module's permission and a password. This form asked
           only for manage_settings and a typed word. A posted module table is refused, the whole request with it. */
        $moduleOwned = array_values(array_filter($tables, static fn($t): bool => in_array(wcc_backup_module_for_table((string)$t), ['ppr', 'ppcl'], true)));
        if ($moduleOwned !== []) {
            wcc_da_flash('error', __('mgmt.admin_backup.module_tables_refused', ['tables' => implode(', ', array_map('strval', $moduleOwned))]));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        $pre = wcc_db_backup('pre_flush');             // mandatory undo point
        if (empty($pre['ok'])) {                       /* as the restore above: no snapshot, nothing emptied */
            wcc_audit_log('data.flush', 'database', WCC_DB_NAME, null, ['tables' => array_values($tables), 'refused' => 'no safety snapshot'], 'DB flush refused');
            wcc_da_flash('error', __('mgmt.admin_backup.safety_failed_flush', ['error' => (string)($pre['error'] ?? '')]));
            header('Location: /_mgmt/admin_backup.php'); exit;
        }
        $res = wcc_db_flush($tables);
        if ($resetGroups !== null) { $res += wcc_factory_reset_after($tables); }
        $cleared = 0; $failed = [];
        foreach ($res as $name => $r) {
            if (!empty($r['ok'])) $cleared += (int)($r['cleared'] ?? 0);
            else $failed[] = $name;
        }
        wcc_audit_log('data.flush', 'database', WCC_DB_NAME, null, ['tables' => array_keys($res), 'rows_cleared' => $cleared, 'pre_backup' => $pre['filename'] ?? null] + ($resetGroups !== null ? ['reset_groups' => $resetGroups] : []), $resetGroups !== null ? 'Factory reset' : 'DB flush');
        /* __ladder__, __setup__ and __budget__ are what else was done, not tables */
        $flushedTables = count(array_filter(array_keys($res), static fn ($n): bool => !str_starts_with((string)$n, '__')));
        $msg = __('mgmt.admin_backup.flushed', ['tables' => $flushedTables - count(array_filter($failed, static fn ($n): bool => !str_starts_with((string)$n, '__'))), 'rows' => $cleared, 'snapshot' => $pre['filename'] ?? '—']);
        if ($failed) $msg = __('mgmt.admin_backup.flush_failed_tables', ['message' => $msg, 'tables' => implode(', ', $failed)]);
        wcc_da_flash($failed ? 'warning' : 'success', $msg);
        header('Location: /_mgmt/admin_backup.php'); exit;
    }
}

$groups  = wcc_db_tables();
$backups = wcc_list_backups();
$flash   = $_SESSION['wcc_dataadmin_flash'] ?? null;
unset($_SESSION['wcc_dataadmin_flash']);
$csrf    = wcc_csrf_token();
$auto    = wcc_backup_settings($pdo);
$autoLastAt  = trim((string)($auto['auto_backup_last_at'] ?? ''));
$autoLastFile = trim((string)($auto['auto_backup_last_file'] ?? ''));
$autoLastErr  = trim((string)($auto['auto_backup_last_error'] ?? ''));

$keyDir    = wcc_config_dir(false);
$keyPath   = $keyDir !== null ? $keyDir . '/app_key.php' : null;
$keyInRoot = $keyDir !== null && wcc_config_dir_in_webroot();
$capPlan   = wcc_capacity_plan(max(1, min(5000, (int)($_GET['users'] ?? 500))), $pdo);
$capTodo   = count(array_filter($capPlan['items'], static fn($i) => !$i['ok']));

$moduleLive = ['cmms' => 0, 'ppr' => 0, 'ppcl' => 0, 'pcm' => 0];
$tableRows = [];   /* table => rows, for Factory Reset's groups */
foreach ($groups as $rows) {
    foreach ($rows as $t) {
        $tableRows[$t['name']] = (int)$t['rows'];
        $m = wcc_backup_module_for_table($t['name']);
        if (!isset($moduleLive[$m])) $moduleLive[$m] = 0;
        $moduleLive[$m]++;
    }
}

$groupMeta = [
    'transactional' => ['label' => '📊 ' . __('mgmt.admin_backup.group_transactional'), 'tone' => 'ok',     'note' => __('mgmt.admin_backup.note_transactional')],
    'ppr'           => ['label' => '📈 PPR',                   'tone' => 'warn',   'note' => __('mgmt.admin_backup.note_ppr')],
    'ppcl'          => ['label' => '🧪 PPCL',                  'tone' => 'warn',   'note' => __('mgmt.admin_backup.note_ppcl')],
    'pcm'           => ['label' => '🎓 ' . __('pcm.name'),    'tone' => 'warn',   'note' => __('mgmt.admin_backup.note_pcm')],
    'reference'     => ['label' => '🏭 ' . __('mgmt.admin_backup.group_reference'), 'tone' => 'warn', 'note' => __('mgmt.admin_backup.note_reference')],
    'config'        => ['label' => '⚙️ ' . __('mgmt.admin_backup.group_config'), 'tone' => 'danger', 'note' => __('mgmt.admin_backup.note_config')],
    'system'        => ['label' => '🧬 ' . __('mgmt.admin_backup.group_system'), 'tone' => 'danger', 'note' => __('mgmt.admin_backup.note_system')],
];

/* what Factory Reset's groups are called, written out so the translation gate sees the keys */
$resetText = [
    'work'         => [__('mgmt.admin_backup.reset_work'), __('mgmt.admin_backup.reset_work_note')],
    'purchasing'   => [__('mgmt.admin_backup.reset_purchasing'), __('mgmt.admin_backup.reset_purchasing_note')],
    'time_off'     => [__('mgmt.admin_backup.reset_time_off'), __('mgmt.admin_backup.reset_time_off_note')],
    'boards'       => [__('mgmt.admin_backup.reset_boards'), __('mgmt.admin_backup.reset_boards_note')],
    'bells'        => [__('mgmt.admin_backup.reset_bells'), __('mgmt.admin_backup.reset_bells_note')],
    'pm_schedules' => [__('mgmt.admin_backup.reset_pm'), __('mgmt.admin_backup.reset_pm_note')],
    'departments'  => [__('mgmt.admin_backup.reset_departments'), __('mgmt.admin_backup.reset_departments_note')],
    'audit'        => [__('mgmt.admin_backup.reset_audit'), __('mgmt.admin_backup.reset_audit_note')],
];

$page_title = __('admin.tile.data_admin');
require_once __DIR__ . '/../inc/head.php';
?>
<style nonce="<?= WCC_CN ?>">
    .da-grid { display: grid; grid-template-columns: 1fr; gap: var(--space-5); max-width: 920px; }
    .da-card { background: var(--panel-bg); border: 1px solid var(--panel-border); border-radius: var(--radius-lg); padding: var(--space-5); }
    .da-card h3 { margin: 0 0 6px; color: var(--text-accent); }
    .da-card p.hint { color: var(--text-secondary); font-size: var(--fs-sm); margin: 0 0 16px; }
    .da-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
    .da-danger { border-color: var(--danger-border); }
    .da-group { border: 1px solid var(--panel-border); border-radius: var(--radius-md); padding: 12px 14px; margin-bottom: 12px; }
    .da-group.warn { border-color: var(--warning-border); background: var(--warning-bg); }
    .da-group.danger { border-color: var(--danger-border); background: var(--danger-bg); }
    .da-group-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
    .da-group-head strong { color: var(--text-primary); }
    .da-group-note { font-size: var(--fs-xs); color: var(--text-secondary); margin-bottom: 8px; }
    .da-tables { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 4px 16px; }
    .da-tbl { display: flex; align-items: center; gap: 8px; font-size: 0.9em; padding: 3px 0; }
    .da-tbl code { color: var(--text-primary); }
    .da-tbl .rows { margin-left: auto; color: var(--text-muted); font-size: var(--fs-xs); }
    .da-reset-note { display: block; color: var(--text-secondary); font-size: var(--fs-xs); }
    #resetForm .da-tbl { align-items: flex-start; }
    .da-confirm { display: flex; align-items: center; gap: 10px; margin-top: 14px; flex-wrap: wrap; }
    .da-confirm input[type=text] { width: 160px; font-family: monospace; letter-spacing: 1px; text-transform: uppercase; }
    .da-backuplist { max-height: 140px; overflow-y: auto; font-size: var(--fs-sm); border: 1px solid var(--panel-border); border-radius: var(--radius-sm); padding: 8px 10px; margin-top: 8px; }
    .da-backuplist div { color: var(--text-secondary); padding: 2px 0; }
    .da-kv { border-collapse: collapse; font-size: var(--fs-sm); width: 100%; }
    .da-kv th { text-align: left; color: var(--text-secondary); font-weight: 600; padding: 6px 14px 6px 0; vertical-align: top; white-space: nowrap; }
    .da-kv td { color: var(--text-primary); padding: 6px 0; overflow-wrap: anywhere; }
    .da-warn-text { color: var(--warning) !important; }
    .da-capform { margin: 0 0 14px; }
    .da-capform input[type=number] { width: 110px; }
    .da-captable { width: 100%; font-size: var(--fs-sm); }
    .da-capwhere { color: var(--text-muted); font-size: var(--fs-xs); overflow-wrap: anywhere; }
    .da-muted { color: var(--text-muted); }
    .da-capnote { margin: 12px 0 10px; }
    .da-state { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: var(--fs-xs); font-weight: 700; border: 1px solid; }
    .da-state-ok { color: var(--success); background: var(--success-bg); border-color: var(--success-border); }
    .da-state-change { color: var(--warning); background: var(--warning-bg); border-color: var(--warning-border); }
</style>
<?php include __DIR__ . '/../nav.php'; ?>

<main class="dashboard-container">
    <div class="page-header" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:10px;">
        <h1>🗄️ <?= __e('admin.tile.data_admin') ?></h1>
        <?php if (can('manage_settings')): ?>
        <a href="/_mgmt/admin_panel.php" class="nav-btn" data-cn="<?= WCC_CN ?>" data-css="white-space:nowrap;">← <?= __e('settings.return_admin') ?></a>
        <?php endif; ?>
    </div>
    <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); max-width:920px;">
        <?= __('mgmt.admin_backup.intro_pcm', ['db' => htmlspecialchars(WCC_DB_NAME), 'cmms' => (int)$moduleLive['cmms'], 'ppr' => (int)$moduleLive['ppr'], 'ppcl' => (int)$moduleLive['ppcl'], 'pcm' => (int)$moduleLive['pcm']]) ?>
    </p>

    <div class="da-grid">

        <!-- BACKUP -->
        <div class="da-card">
            <h3>💾 <?= __e('mgmt.admin_backup.backup') ?></h3>
            <p class="hint"><?= __('mgmt.admin_backup.backup_hint', ['db' => htmlspecialchars(WCC_DB_NAME)]) ?> <?= __e('mgmt.admin_backup.backup_covers') ?></p>
            <div class="da-actions">
                <form method="POST">
                    <input type="hidden" name="action" value="download_backup">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="pill-btn pill-success">⬇️ <?= __e('mgmt.admin_backup.download_full_backup') ?></button>
                </form>
                <form method="POST">
                    <input type="hidden" name="action" value="save_backup">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="pill-btn pill-info">🗄️ <?= __e('mgmt.admin_backup.save_snapshot_to_server') ?></button>
                </form>
            </div>
            <?php if ($backups): ?>
            <div class="da-backuplist" tabindex="0" role="region" aria-label="<?= __e('a11y.region.backups') ?>">
                <?php foreach (array_slice($backups, 0, 12) as $b): ?>
                    <div>📄 <?= htmlspecialchars((string)$b['name']) ?> — <?= round($b['bytes'] / 1024) ?> KB · <?= wcc_date('M j, H:i', $b['mtime']) ?></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- ROTATING SNAPSHOTS -->
        <div class="da-card">
            <h3>&#x1F5C2;&#xFE0F; <?= __e('mgmt.admin_backup.rotating_snapshots') ?></h3>
            <p class="hint"><?= __('mgmt.admin_backup.the_same_full_suite_sql') ?></p>
            <form method="POST">
                <input type="hidden" name="action" value="save_snapshot_retention">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="auto_keep"><?= __e('mgmt.admin_backup.keep_last_n_rotating_snapshots') ?></label>
                    <input type="number" id="auto_keep" name="auto_backup_keep" min="1" max="365" value="<?= (int)$auto['auto_backup_keep'] ?>" data-cn="<?= WCC_CN ?>" data-css="max-width:160px;">
                    <span class="help"><?= __e('mgmt.admin_backup.older_rotating_files_are_deleted') ?></span>
                </div>
                <div class="da-actions">
                    <button type="submit" class="pill-btn pill-info">&#x1F4BE; <?= __e('mgmt.admin_backup.save_retention') ?></button>
                </div>
            </form>
            <p class="hint" data-cn="<?= WCC_CN ?>" data-css="margin:16px 0 8px;">
                <?= __e('mgmt.admin_backup.last_snapshot') ?>
                <?php if ($autoLastFile): ?>
                    <code><?= htmlspecialchars($autoLastFile) ?></code>
                    <?= $autoLastAt ? ' &middot; ' . htmlspecialchars(wcc_date('M j, H:i', strtotime($autoLastAt) ?: time())) : '' ?>
                <?php else: ?>
                    <?= __e('mgmt.admin_backup.never') ?>
                <?php endif; ?>
            </p>
            <?php if ($autoLastErr): ?>
            <p class="hint" data-cn="<?= WCC_CN ?>" data-css="color:var(--danger);"><?= __e('mgmt.admin_backup.last_error', ['error' => $autoLastErr]) ?></p>
            <?php endif; ?>
            <div class="da-actions" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:12px;">
                <form method="POST">
                    <input type="hidden" name="action" value="run_auto_now">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="pill-btn pill-success">&#x25B6;&#xFE0F; <?= __e('mgmt.admin_backup.take_a_rotating_snapshot_now') ?></button>
                </form>
            </div>
        </div>

        <!-- RESTORE -->
        <div class="da-card da-danger">
            <h3>♻️ <?= __e('mgmt.admin_backup.restore') ?></h3>
            <p class="hint"><?= __e('mgmt.admin_backup.replace_current_data_from_a') ?></p>
            <form method="POST" enctype="multipart/form-data" id="restoreForm">
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="da_sql"><?= __('mgmt.admin_backup.upload_a_sql_backup') ?></label>
                    <input type="file" id="da_sql" name="sql_file" accept=".sql">
                </div>
                <div class="field">
                    <label for="da_pick"><?= __e('mgmt.admin_backup.or_restore_a_saved_snapshot') ?></label>
                    <select id="da_pick" name="backup_file" data-cn="<?= WCC_CN ?>" data-css="width:100%; max-width:520px;">
                        <option value=""><?= __e('mgmt.admin_backup.choose_a_saved_backup') ?></option>
                        <?php foreach ($backups as $b): ?>
                            <option value="<?= htmlspecialchars((string)$b['name']) ?>"><?= htmlspecialchars((string)$b['name']) ?> (<?= round($b['bytes'] / 1024) ?> KB)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="da-confirm">
                    <label for="restoreConfirm" data-cn="<?= WCC_CN ?>" data-css="margin:0;"><?= __('mgmt.admin_backup.type_word', ['word' => 'RESTORE']) ?></label>
                    <input type="text" id="restoreConfirm" name="confirm_word" autocomplete="off" data-cn="<?= WCC_CN ?>" data-on-input="armRestore()">
                    <button type="button" id="restoreBtn" class="pill-btn pill-danger" disabled data-cn="<?= WCC_CN ?>" data-on-click="doRestore()">♻️ <?= __e('mgmt.admin_backup.restore_now') ?></button>
                </div>
            </form>
        </div>

        <!-- FLUSH -->
        <div class="da-card da-danger">
            <h3>🧹 <?= __e('mgmt.admin_backup.flush_tables') ?></h3>
            <p class="hint"><?= __('mgmt.admin_backup.flush_hint') ?></p>
            <form method="POST" id="resetForm" class="da-group warn">
                <input type="hidden" name="action" value="factory_reset">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">
                <div class="da-group-head"><strong>↺ <?= __e('mgmt.admin_backup.factory_reset') ?></strong></div>
                <div class="da-group-note"><?= __e('mgmt.admin_backup.reset_hint') ?></div>
                <?php foreach (wcc_factory_reset_groups() as $rk => $rg): ?>
                <label class="da-tbl">
                    <input type="checkbox" class="reset-cb" name="reset_groups[]" value="<?= htmlspecialchars((string)$rk, ENT_QUOTES, 'UTF-8') ?>"<?= $rg['default'] ? ' checked' : '' ?> data-cn="<?= WCC_CN ?>" data-on-change="syncResetGroups()">
                    <span><?= htmlspecialchars((string)($resetText[$rk][0] ?? $rk)) ?><span class="da-reset-note"><?= htmlspecialchars((string)($resetText[$rk][1] ?? '')) ?></span></span>
                    <span class="rows"><?= number_format(array_sum(array_intersect_key($tableRows, array_flip($rg['tables'])))) ?></span>
                </label>
                <?php endforeach; ?>
                <div class="da-group-note"><?= __e('mgmt.admin_backup.reset_always') ?></div>
                <div class="da-confirm">
                    <label for="resetConfirm" data-cn="<?= WCC_CN ?>" data-css="margin:0;"><?= __('mgmt.admin_backup.type_word', ['word' => 'FLUSH']) ?></label>
                    <input type="text" id="resetConfirm" name="confirm_word" autocomplete="off" data-cn="<?= WCC_CN ?>" data-on-input="armReset()">
                    <button type="button" id="resetBtn" class="pill-btn pill-warning" disabled data-cn="<?= WCC_CN ?>" data-on-click="doReset()">↺ <?= __e('mgmt.admin_backup.factory_reset') ?></button>
                </div>
            </form>

            <form method="POST" id="flushForm">
                <input type="hidden" name="action" value="flush">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string)($csrf), ENT_QUOTES, 'UTF-8') ?>">

                <div class="da-actions" data-cn="<?= WCC_CN ?>" data-css="margin-bottom:12px;">
                    <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="clearFlushSelection()"><?= __e('mgmt.admin_backup.clear_selection') ?></button>
                </div>

                <p class="hint" id="flushModuleNote"><?= __e('mgmt.admin_backup.module_tables_elsewhere') ?>
                    <a href="/_ppr/data.php">PPR</a> · <a href="/_ppcl/data.php">PPCL</a></p>
                <?php /* DR-07 A10: PPR and PPCL tables are emptied on their module's data page, not here */ ?>
                <?php foreach (['transactional','pcm','reference','config','system'] as $gk): $rows = $groups[$gk] ?? []; if (!$rows) continue; $m = $groupMeta[$gk]; ?>
                <div class="da-group <?= $m['tone'] === 'ok' ? '' : $m['tone'] ?>">
                    <div class="da-group-head">
                        <strong><?= htmlspecialchars((string)($m['label']), ENT_QUOTES, 'UTF-8') ?></strong>
                        <label data-cn="<?= WCC_CN ?>" data-css="font-size:var(--fs-xs); color:var(--text-secondary); display:flex; align-items:center; gap:6px; cursor:pointer;">
                            <input type="checkbox" data-cn="<?= WCC_CN ?>" data-on-change="toggleGroup(this, '<?= htmlspecialchars((string)($gk), ENT_QUOTES, 'UTF-8') ?>')"> <?= __e('mgmt.admin_backup.select_all') ?>
                        </label>
                    </div>
                    <div class="da-group-note"><?= $m['tone'] === 'danger' ? '⚠ ' : '' ?><?= htmlspecialchars((string)($m['note']), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="da-tables">
                        <?php foreach ($rows as $t): ?>
                        <label class="da-tbl">
                            <input type="checkbox" class="flush-cb grp-<?= htmlspecialchars((string)($gk), ENT_QUOTES, 'UTF-8') ?>" name="tables[]" value="<?= htmlspecialchars((string)$t['name']) ?>">
                            <code><?= htmlspecialchars((string)$t['name']) ?></code>
                            <span class="rows"><?= number_format((float)$t['rows']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <div class="da-confirm">
                    <span data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); font-size:var(--fs-sm);"><?= __('mgmt.admin_backup.n_tables_selected', ['n' => '<span id="flushCount">0</span>']) ?></span>
                    <label for="flushConfirm" data-cn="<?= WCC_CN ?>" data-css="margin:0;"><?= __('mgmt.admin_backup.type_word', ['word' => 'FLUSH']) ?></label>
                    <input type="text" id="flushConfirm" name="confirm_word" autocomplete="off" data-cn="<?= WCC_CN ?>" data-on-input="armFlush()">
                    <button type="button" id="flushBtn" class="pill-btn pill-danger" disabled data-cn="<?= WCC_CN ?>" data-on-click="doFlush()">🧹 <?= __e('mgmt.admin_backup.flush_selected') ?></button>
                </div>
            </form>

            <!-- Separate from the flush on purpose: this one deletes nothing (David, 2026-09-19). -->
            <form method="POST" data-cn="<?= WCC_CN ?>" data-css="margin-top:18px; padding-top:16px; border-top:1px solid var(--panel-border);">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="preview_setup">
                <h3 data-cn="<?= WCC_CN ?>" data-css="margin:0 0 6px;"><?= __e('mgmt.admin_backup.first_run_setup') ?></h3>
                <p data-cn="<?= WCC_CN ?>" data-css="color:var(--text-secondary); margin:0 0 10px; font-size:.92em;">
                    <?= __('mgmt.admin_backup.opens_install_the_way_a') ?>
                </p>
                <div data-cn="<?= WCC_CN ?>" data-css="display:flex; gap:10px; flex-wrap:wrap;">
                    <button type="submit" class="pill-btn pill-info">🧭 <?= __e('mgmt.admin_backup.preview_first_run_setup') ?></button>
                </div>
            </form>
        </div>

        <!-- INSTALLATION KEY -->
        <div class="da-card" id="installation-key">
            <h3>🔑 <?= __e('mgmt.admin_backup.installation_key') ?></h3>
            <p class="hint"><?= __('mgmt.admin_backup.visual_passcodes_and_api_keys') ?></p>
            <table class="da-kv">
                <tr><th scope="row"><?= __e('mgmt.admin_backup.the_key') ?></th>
                    <td><code><?= htmlspecialchars((string)($keyPath ?? __('mgmt.admin_backup.key_not_created'))) ?></code></td></tr>
                <tr><th scope="row"><?= __e('mgmt.admin_backup.if_it_is_lost') ?></th>
                    <td><?= __e('mgmt.admin_backup.every_visual_passcode_has_to') ?></td></tr>
                <?php if ($keyInRoot): ?>
                <tr><th scope="row"><?= __e('mgmt.admin_backup.where_it_sits') ?></th>
                    <td class="da-warn-text"><?= __('mgmt.admin_backup.inside_the_web_folder_because') ?></td></tr>
                <?php endif; ?>
            </table>
        </div>

        <!-- SERVER CAPACITY -->
        <?php if (wcc_capacity_applies()): ?>
        <div class="da-card" id="server-capacity">
            <h3>📶 <?= __e('mgmt.admin_backup.server_capacity') ?></h3>
            <p class="hint"><?= __('mgmt.admin_backup.capacity_intro', ['people' => (int)$capPlan['target'], 'peak' => (int)$capPlan['peak']]) ?></p>
            <form method="GET" action="#server-capacity" class="da-actions da-capform">
                <label for="capUsers"><?= __e('mgmt.admin_backup.signed_in_people') ?></label>
                <input type="number" id="capUsers" name="users" min="1" max="5000" step="1"
                       value="<?= (int)$capPlan['target'] ?>">
                <button type="submit" class="pill-btn pill-outline"><?= __e('mgmt.admin_backup.recalculate') ?></button>
            </form>
            <table class="data-table da-captable">
                <thead><tr><th scope="col"><?= __e('mgmt.admin_backup.setting') ?></th><th scope="col"><?= __e('mgmt.admin_backup.now') ?></th><th scope="col"><?= __e('mgmt.admin_backup.needed') ?></th><th scope="col"><?= __e('mgmt.admin_backup.state') ?></th></tr></thead>
                <tbody>
                <?php foreach ($capPlan['items'] as $i): ?>
                    <tr>
                        <td><?= htmlspecialchars((string)$i['label']) ?><div class="da-capwhere"><?= htmlspecialchars((string)$i['where']) ?></div></td>
                        <td><?= $i['now'] === null ? '<span class="da-muted">' . __e('mgmt.admin_backup.not_set') . '</span>' : (int)$i['now'] ?></td>
                        <td><?= (int)$i['want'] ?></td>
                        <td><?= $i['ok'] ? '<span class="da-state da-state-ok">' . __e('mgmt.admin_backup.state_ok') . '</span>'
                                          : '<span class="da-state da-state-change">' . __e('mgmt.admin_backup.state_change') . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($capTodo > 0): ?>
            <p class="hint da-capnote"><?= htmlspecialchars(__n('mgmt.admin_backup.n_settings_to_change', $capTodo)) ?></p>
            <div class="da-actions">
                <a class="pill-btn pill-info" href="?download=capacity&amp;users=<?= (int)$capPlan['target'] ?>">⬇️ <?= __e('mgmt.admin_backup.download_script') ?></a>
            </div>
            <?php else: ?>
            <p class="hint da-capnote"><?= __('mgmt.admin_backup.nothing_to_change', ['people' => (int)$capPlan['target']]) ?></p>
            <?php endif; ?>
        </div>
        <?php endif; /* wcc_capacity_applies() */ ?>

    </div>
</main>

<script nonce="<?= WCC_CN ?>">
    <?php if ($flash): ?>
    document.addEventListener('DOMContentLoaded', () => { if (typeof showToast === 'function') showToast(<?= json_encode($flash['msg'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($flash['type'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 7000); });
    <?php endif; ?>

    // ---- Restore arming ----
    function armRestore() {
        document.getElementById('restoreBtn').disabled = (document.getElementById('restoreConfirm').value.toUpperCase() !== 'RESTORE');
    }
    function doRestore() {
        const f = document.getElementById('restoreForm');
        const hasUpload = document.getElementById('da_sql').files.length > 0;
        const hasPick = document.getElementById('da_pick').value !== '';
        if (!hasUpload && !hasPick) { showToast(t('mgmt.admin_backup.choose_source_js'), 'warning'); return; }
        openWccConfirm(t('mgmt.admin_backup.confirm_restore'), () => f.submit(), t('mgmt.admin_backup.restore_now'));
    }

    // ---- Flush selection + arming ----
    function updateFlushCount() {
        document.getElementById('flushCount').textContent = document.querySelectorAll('.flush-cb:checked').length;
    }
    function toggleGroup(master, gk) {
        document.querySelectorAll('.grp-' + gk).forEach(cb => cb.checked = master.checked);
        updateFlushCount();
    }
    /* Factory Reset: departments cannot go without the purchase orders that point at them (the server adds them too) */
    function syncResetGroups() {
        const dept = document.querySelector('.reset-cb[value="departments"]');
        const buy = document.querySelector('.reset-cb[value="purchasing"]');
        if (dept.checked) { buy.checked = true; }
        buy.disabled = dept.checked;
    }
    function armReset() {
        document.getElementById('resetBtn').disabled = (document.getElementById('resetConfirm').value !== 'FLUSH');
    }
    function doReset() {
        if (!document.querySelector('.reset-cb:checked')) { showToast(t('mgmt.admin_backup.select_one_reset'), 'warning'); return; }
        openWccConfirm(t('mgmt.admin_backup.confirm_reset'), () => document.getElementById('resetForm').submit(), t('mgmt.admin_backup.factory_reset'));
    }
    function clearFlushSelection() {
        document.querySelectorAll('.flush-cb').forEach(cb => cb.checked = false);
        document.querySelectorAll('#flushForm input[type=checkbox]').forEach(cb => cb.checked = false);
        updateFlushCount();
    }
    function armFlush() {
        document.getElementById('flushBtn').disabled = (document.getElementById('flushConfirm').value !== 'FLUSH');
    }
    function doFlush() {
        const n = document.querySelectorAll('.flush-cb:checked').length;
        if (!n) { showToast(t('mgmt.admin_backup.select_one_table'), 'warning'); return; }
        openWccConfirm(t('mgmt.admin_backup.confirm_flush', { n: n }), () => document.getElementById('flushForm').submit(), tn('mgmt.admin_backup.flush_n_tables', n));
    }
    document.addEventListener('change', (e) => { if (e.target.classList && e.target.classList.contains('flush-cb')) updateFlushCount(); });
</script>
</body>
</html>
