<?php
/**
 * Process Parameters (PPCL) - data: delete the module's data by scope. ppcl.data. Replaces the studio's "Master
 * flush", which asked for the password in an UNMASKED prompt(). The work is inc/ppcl_data.php's, the same code
 * api/ppcl/flush.php runs.
 *
 * A delete needs the typed phrase AND the person's own password (a password field), checked through
 * wcc_signin_reauth() (inc/signin.php: throttled); the phrase first, so a typo does not use up a password try. It is
 * audited (data.flush). The record counter (app_settings ppcl.record_seq) only grows (David, 2026-10-14): no delete
 * lowers it. The separate "Full reset" panel deletes everything AND sets the counter back to 0 - its own phrase
 * (FULL RESET) and the same password check; audited as data.full_reset. It is for an Admin only (David, 2026-10-14:
 * "own password, Admin role only"): role_level EXACTLY 4, read from the account (inc/ppcl_data.php
 * ppcl_data_full_reset_actor) - custom roles sit at 5-7, above Admin's 4. Anyone else holding ppcl.data does not see
 * the panel, and a forged POST answers 403 before the phrase or the password is looked at.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('ppcl.data');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/signin.php';
require_once __DIR__ . '/../inc/ppcl_core.php';
require_once __DIR__ . '/../inc/ppcl_data.php';

$pdo = get_wcc_db_connection();
/* the full reset's own gate: the signed-in account is an Admin (role_level 4 exactly) holding ppcl.data */
$fullResetActor = ppcl_data_full_reset_actor($pdo, (int)($_SESSION['user_id'] ?? 0));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $actor = ppcl_current_user();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'full_reset') {
        if ($fullResetActor === null) { wcc_user_error(__('rbac.access_denied'), '', 403); }
        $actor = $fullResetActor;   /* the account itself, never a key a request might carry */
    }
    /* the full reset is its own form: scope 'full', phrase FULL RESET */
    $scope = $action === 'full_reset' ? 'full' : (string)($_POST['scope'] ?? '');
    $phrase = $scope === 'full' ? PPCL_DATA_FULL_RESET_PHRASE : (PPCL_DATA_FLUSH_PHRASES[$scope] ?? '');
    if (!is_array($actor)) {
        $notice = ['err', __('modadmin.no_actor')];
    } elseif (!(($action === 'flush' && isset(PPCL_DATA_FLUSH_PHRASES[$scope])) || $action === 'full_reset')) {
        $notice = ['err', __('modadmin.data.err_scope')];
    } elseif (!ppcl_data_phrase_ok((string)($_POST['confirm'] ?? ''), $phrase)) {
        $notice = ['err', __('modadmin.data.err_phrase', ['phrase' => $phrase])];
    } elseif ((string)($_POST['password'] ?? '') === '') {
        $notice = ['err', __('modadmin.data.err_no_password')];
    } elseif (!wcc_signin_reauth($pdo, (int)$_SESSION['user_id'], (string)($_POST['password'] ?? ''))) {
        $notice = ['err', __('modadmin.data.err_password')];
    } else {
        try {
            $r = ppcl_data_flush($pdo, $scope, $actor, 'Process Parameters · Data');
            $notice = $r['ok'] ? ['ok', __('ppcl.data.flushed.' . $scope)] : ['err', __('modadmin.data.err_scope')];
        } catch (Throwable $e) {
            error_log('[WCC _ppcl/data] flush failed: ' . $e->getMessage());
            $notice = ['err', __('modadmin.data.err_flush')];
        }
    }
    $_SESSION['ppcl_notice'] = $notice;
    header('Location: /_ppcl/data.php');
    exit;
}
$notice = $_SESSION['ppcl_notice'] ?? null;
unset($_SESSION['ppcl_notice']);

$counts = ppcl_data_counts($pdo);
$seq = ppcl_settings_current($pdo)['record_seq'];
$csrf = htmlspecialchars(wcc_csrf_token(), ENT_QUOTES, 'UTF-8');

$page_title = __('ppcl.page.data');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/module-admin.css')];
$wcc_nav_module = 'ppcl';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap">
    <header class="pcm-head">
        <h1><?= __e('ppcl.page.data') ?></h1>
        <p><?= __e('ppcl.data.intro') ?></p>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status"><?= htmlspecialchars((string)$notice[1]) ?></div>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="ppclDataHolds">
        <h2 id="ppclDataHolds"><?= __e('modadmin.data.holds') ?></h2>
        <dl class="pcm-facts mad-counts">
            <?php foreach ($counts as $k => $n): ?>
                <dt><?= __e($k === 'audit' ? 'modadmin.data.t_events' : 'ppcl.data.t_' . $k) ?></dt><dd class="pcm-num" data-count="<?= htmlspecialchars($k, ENT_QUOTES, 'UTF-8') ?>"><?= (int)$n ?></dd>
            <?php endforeach; ?>
            <dt><?= __e('ppcl.settings.counter_last') ?></dt><dd class="pcm-num"><?= (int)$seq ?></dd>
        </dl>
    </section>

    <section class="pcm-panel mad-danger" aria-labelledby="ppclFlush">
        <h2 id="ppclFlush"><?= __e('modadmin.data.delete') ?></h2>
        <p><?= __e('ppcl.data.delete_hint') ?></p>
        <div class="pcm-notice is-info" role="note"><?= __e('ppcl.data.counter_kept', ['n' => (string)$seq]) ?></div>
        <form method="POST" action="/_ppcl/data.php" class="pcm-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="flush">
            <fieldset class="pcm-prereqs full mad-scopes"><legend><?= __e('modadmin.data.scope') ?></legend>
                <?php foreach (PPCL_DATA_FLUSH_PHRASES as $scope => $phrase): ?>
                    <label class="check"><input type="radio" name="scope" value="<?= $scope ?>" required>
                        <span><strong><?= __e('ppcl.data.scope.' . $scope) ?></strong><br><span class="hint"><?= __e('ppcl.data.scope.' . $scope . '_hint') ?>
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

    <?php if ($fullResetActor !== null): ?>
    <section class="pcm-panel mad-danger" aria-labelledby="ppclFullReset">
        <h2 id="ppclFullReset"><?= __e('ppcl.data.full_reset') ?></h2>
        <p><?= __e('ppcl.data.full_reset_hint', ['n' => (string)$seq]) ?></p>
        <form method="POST" action="/_ppcl/data.php" class="pcm-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="full_reset">
            <label class="full"><?= __e('modadmin.data.type_phrase', ['phrase' => PPCL_DATA_FULL_RESET_PHRASE]) ?>
                <input type="text" name="confirm" required autocomplete="off" spellcheck="false"></label>
            <label class="full"><?= __e('modadmin.data.your_password') ?>
                <input type="password" name="password" required autocomplete="current-password"></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-danger"><?= __e('ppcl.data.full_reset_go') ?></button>
            </div>
        </form>
    </section>
    <?php endif; ?>
</main>
</body>
</html>
