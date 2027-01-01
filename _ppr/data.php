<?php
/**
 * Production Performance (PPR) - data: download a full backup, restore one, delete data by scope. ppr.data.
 * Replaces the studio's backup/restore and "delete & flush" (Accounts view). The work is inc/ppr_data.php's, the
 * same code api/ppr/backup.php and api/ppr/flush.php run, so a backup taken here restores there and back.
 *
 * A restore or a delete needs the typed phrase AND the person's own password, checked through wcc_signin_reauth()
 * (inc/signin.php: throttled, 10 wrong tries per 15 minutes); the phrase is checked first, so a typo does not use up
 * a password try. Every one of them, and every backup, is audited (data.backup / data.restore / data.flush).
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppr.data');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/signin.php';
require_once __DIR__ . '/../inc/ppr_core.php';
require_once __DIR__ . '/../inc/ppr_data.php';

$pdo = get_wcc_db_connection();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = (string)($_POST['action'] ?? '');
    $actor = ppr_current_user();
    $notice = null;
    $pwOk = static fn(): bool => wcc_signin_reauth($pdo, (int)$_SESSION['user_id'], (string)($_POST['password'] ?? ''));
    if (!is_array($actor)) {
        $notice = ['err', __('modadmin.no_actor')];
    } elseif ($action === 'backup') {
        $export = ppr_data_backup_export($pdo, $actor);
        if ($export['ok']) {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
            header('X-Content-Type-Options: nosniff');
            echo $export['json'];
            exit;
        }
        $notice = ['err', __('ppr.data.err_backup')];
    } elseif ($action === 'restore') {
        if (!ppr_data_phrase_ok((string)($_POST['confirm'] ?? ''), PPR_DATA_RESTORE_PHRASE)) {
            $notice = ['err', __('modadmin.data.err_phrase', ['phrase' => PPR_DATA_RESTORE_PHRASE])];
        } elseif ((string)($_POST['password'] ?? '') === '') {
            $notice = ['err', __('modadmin.data.err_no_password')];
        } elseif (!$pwOk()) {
            $notice = ['err', __('modadmin.data.err_password')];
        } elseif (empty($_FILES['file']) || !is_uploaded_file((string)($_FILES['file']['tmp_name'] ?? ''))) {
            $notice = ['err', __('ppr.data.err_no_file')];
        } else {
            $parsed = ppr_data_parse_backup((string)file_get_contents((string)$_FILES['file']['tmp_name']));
            if (!$parsed['ok']) {
                $notice = ['err', __('ppr.data.err_not_backup', ['detail' => $parsed['error']])];
            } else {
                try {
                    $res = ppr_data_restore($pdo, $parsed['backup'], $actor, ['uploadName' => (string)($_FILES['file']['name'] ?? '')]);
                    $notice = ['ok', __('ppr.data.restored', [
                        'date' => (string)($parsed['backup']['createdAt'] ?? '?'),
                        'logs' => (string)($res['after']['ppr_production_logs'] ?? 0),
                        'products' => (string)($res['after']['ppr_products'] ?? 0),
                    ])];
                } catch (Throwable $e) {
                    error_log('[WCC _ppr/data] restore failed: ' . $e->getMessage());
                    $notice = ['err', __('ppr.data.err_restore') . ($e instanceof RuntimeException ? ' ' . $e->getMessage() : '')];
                }
            }
        }
    } elseif ($action === 'flush') {
        $scope = (string)($_POST['scope'] ?? '');
        if (!isset(PPR_DATA_FLUSH_PHRASES[$scope])) {
            $notice = ['err', __('modadmin.data.err_scope')];
        } elseif (!ppr_data_phrase_ok((string)($_POST['confirm'] ?? ''), PPR_DATA_FLUSH_PHRASES[$scope])) {
            $notice = ['err', __('modadmin.data.err_phrase', ['phrase' => PPR_DATA_FLUSH_PHRASES[$scope]])];
        } elseif ((string)($_POST['password'] ?? '') === '') {
            $notice = ['err', __('modadmin.data.err_no_password')];
        } elseif (!$pwOk()) {
            $notice = ['err', __('modadmin.data.err_password')];
        } else {
            try {
                $r = ppr_data_flush($pdo, $scope, $actor);
                $notice = $r['ok'] ? ['ok', __('ppr.data.flushed.' . $scope)] : ['err', __('modadmin.data.err_scope')];
            } catch (Throwable $e) {
                error_log('[WCC _ppr/data] flush failed: ' . $e->getMessage());
                $notice = ['err', __('modadmin.data.err_flush')];
            }
        }
    }
    $_SESSION['ppr_notice'] = $notice ?? ['err', __('modadmin.integrations.err_generic')];
    header('Location: /_ppr/data.php');
    exit;
}
$notice = $_SESSION['ppr_notice'] ?? null;
unset($_SESSION['ppr_notice']);

$counts = ppr_backup_counts($pdo);
$auditN = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE module = 'ppr'")->fetchColumn();
$labels = [
    'ppr_projects' => 'ppr.data.t_projects', 'ppr_shifts' => 'ppr.data.t_shifts', 'ppr_lines' => 'ppr.data.t_lines',
    'ppr_products' => 'ppr.data.t_products', 'ppr_breaks' => 'ppr.data.t_breaks', 'ppr_reason_codes' => 'ppr.data.t_reason_codes',
    'ppr_shift_line_state' => 'ppr.data.t_shift_line_state', 'ppr_production_logs' => 'ppr.data.t_logs',
    'ppr_workblock_exceptions' => 'ppr.data.t_exceptions', 'ppr_shift_plans' => 'ppr.data.t_shift_plans', 'ppr_schedule_rows' => 'ppr.data.t_schedule_rows',
];
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');

$page_title = __('ppr.page.data');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppr.page.data') ?></h1>
        <p><?= __e('ppr.data.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="pprDataHolds">
        <h2 id="pprDataHolds"><?= __e('modadmin.data.holds') ?></h2>
        <dl class="pcm-facts mad-counts">
            <?php foreach ($counts as $t => $n): ?>
                <dt><?= __e($labels[$t] ?? $t) ?></dt><dd class="pcm-num" data-table="<?= htmlspecialchars($t, ENT_QUOTES, 'UTF-8') ?>"><?= (int)$n ?></dd>
            <?php endforeach; ?>
            <dt><?= __e('modadmin.data.t_events') ?></dt><dd class="pcm-num"><?= $auditN ?></dd>
        </dl>
    </section>

    <section class="pcm-panel" aria-labelledby="pprBackup">
        <h2 id="pprBackup"><?= __e('ppr.data.backup') ?></h2>
        <p><?= __e('ppr.data.backup_hint') ?></p>
        <form method="POST" action="/_ppr/data.php" class="pcm-toolbar">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="backup">
            <button type="submit" class="pill-btn pill-info">⬇ <?= __e('ppr.data.backup_download') ?></button>
        </form>
    </section>

    <section class="pcm-panel mad-danger" aria-labelledby="pprRestore">
        <h2 id="pprRestore"><?= __e('ppr.data.restore') ?></h2>
        <p><?= __e('ppr.data.restore_hint') ?></p>
        <form method="POST" action="/_ppr/data.php" class="pcm-form" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="restore">
            <label class="full"><?= __e('ppr.data.restore_file') ?>
                <input type="file" name="file" accept=".json,application/json" required></label>
            <label><?= __e('modadmin.data.type_phrase', ['phrase' => PPR_DATA_RESTORE_PHRASE]) ?>
                <input type="text" name="confirm" required autocomplete="off" spellcheck="false" placeholder="<?= htmlspecialchars(PPR_DATA_RESTORE_PHRASE, ENT_QUOTES, 'UTF-8') ?>"></label>
            <label><?= __e('modadmin.data.your_password') ?>
                <input type="password" name="password" required autocomplete="current-password"></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-danger"><?= __e('ppr.data.restore_go') ?></button>
            </div>
        </form>
    </section>

    <section class="pcm-panel mad-danger" aria-labelledby="pprFlush">
        <h2 id="pprFlush"><?= __e('modadmin.data.delete') ?></h2>
        <p><?= __e('ppr.data.delete_hint') ?></p>
        <form method="POST" action="/_ppr/data.php" class="pcm-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="flush">
            <fieldset class="pcm-prereqs full mad-scopes"><legend><?= __e('modadmin.data.scope') ?></legend>
                <?php foreach (PPR_DATA_FLUSH_PHRASES as $scope => $phrase): ?>
                    <label class="check"><input type="radio" name="scope" value="<?= $scope ?>" required>
                        <span><strong><?= __e('ppr.data.scope.' . $scope) ?></strong><br><span class="hint"><?= __e('ppr.data.scope.' . $scope . '_hint') ?>
                        <?= __e('modadmin.data.scope_phrase') ?> <code class="mad-code"><?= htmlspecialchars($phrase, ENT_QUOTES, 'UTF-8') ?></code></span></span></label>
                <?php endforeach; ?>
            </fieldset>
            <label><?= __e('modadmin.data.type_scope_phrase') ?>
                <input type="text" name="confirm" required autocomplete="off" spellcheck="false"></label>
            <label><?= __e('modadmin.data.your_password') ?>
                <input type="password" name="password" required autocomplete="current-password"></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-danger"><?= __e('modadmin.data.delete_go') ?></button>
            </div>
        </form>
    </section>
</main>
</body>
</html>
