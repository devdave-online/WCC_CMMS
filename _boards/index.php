<?php
/**
 * Boards (DR-02, David 2026-10-28) - the boards a person is on, the points waiting for them, and a new board.
 *
 *   /_boards/index.php              open boards
 *   /_boards/index.php?archived=1   archived boards
 *
 * Viewing: boards.view - each board only to its owner, members and viewers, every board to boards.admin. Creating:
 * boards.create (Supervisor and Admin by default). A new board is created as a POST with the CSRF token and opens on
 * its own page. The rules are inc/boards.php; js/boards.js re-reads this page every minute when a board changed.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('boards.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/boards.php';

$pdo   = get_wcc_db_connection();
$self  = (int)$_SESSION['user_id'];
$perms = boards_perms_of($pdo, $self);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = is_string($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
    $r = $action === 'create' ? boards_create($pdo, $self, $perms, $_POST) : ['ok' => false, 'error' => 'bad_action'];
    $err = boards_known_error($r['error'] ?? 'failed');
    header(boards_result_header((bool)$r['ok'], 'create', $err));
    if ($r['ok']) {
        $_SESSION['boards_notice'] = ['ok', __('boards.done.created'), 'create'];
        header('Location: /_boards/board.php?id=' . (int)$r['board_id'] . '#brdMembers');
        exit;
    }
    $_SESSION['boards_notice'] = ['err', boards_err_text($err), $err];
    $keep = [];
    foreach (['name', 'code', 'scope_type', 'workshop_id', 'line_id', 'description'] as $k) {
        if (is_string($_POST[$k] ?? null)) { $keep[$k] = mb_substr((string)$_POST[$k], 0, 1200); }
    }
    $_SESSION['boards_new_form'] = $keep;
    header('Location: /_boards/index.php?new=1#brdNew');
    exit;
}
$notice = $_SESSION['boards_notice'] ?? null;
unset($_SESSION['boards_notice']);
$form = is_array($_SESSION['boards_new_form'] ?? null) ? $_SESSION['boards_new_form'] : [];
unset($_SESSION['boards_new_form']);
$val = static fn(string $k): string => is_string($form[$k] ?? null) ? (string)$form[$k] : '';

$archived  = ($_GET['archived'] ?? '') === '1';
$boards    = boards_list($pdo, $self, $perms, $archived);
$mine      = $archived ? [] : boards_my_points($pdo, $self, $perms, 30);
$options   = boards_scope_options($pdo);
$canCreate = !empty($perms['boards.create']);
$today     = boards_today($pdo);
$e    = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmtD = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '';

$page_title = __('boards.title');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/boards.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container brd-wrap" id="brdMain" data-brd-poll="/api/boards/stamp.php?index=1" data-brd-rev="<?= $e(boards_index_stamp($pdo, $self, $perms)) ?>">
    <header class="brd-head">
        <div class="brd-head-text">
            <h1><?= __e('boards.title') ?></h1>
            <p class="brd-desc"><?= __e('boards.index.subtitle') ?></p>
        </div>
        <div class="brd-head-tools">
            <a class="pill-btn" href="/_boards/index.php<?= $archived ? '' : '?archived=1' ?>"><?= __e($archived ? 'boards.index.show_open' : 'boards.index.show_archived') ?></a>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" id="brdNotice"
             data-brd-notice="<?= $e($notice[0]) ?>" data-brd-code="<?= $e($notice[2] ?? '') ?>"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <div class="brd-stale" data-brd-stale hidden role="status"><?= __e('boards.board.changed') ?> <a href="/_boards/index.php<?= $archived ? '?archived=1' : '' ?>"><?= __e('boards.board.reload') ?></a></div>

    <?php if (!$archived): ?>
    <section class="pcm-ready brd-mine" aria-labelledby="brdMineTitle">
        <h2 id="brdMineTitle"><?= __e('boards.index.waiting') ?></h2>
        <?php if ($mine === []): ?>
            <span class="pcm-ready-empty"><?= __e('boards.index.nothing_waiting') ?></span>
        <?php else: ?>
        <ul class="brd-mine-list">
            <?php foreach ($mine as $p):
                $late = $p['due_date'] !== null && (string)$p['due_date'] < $today;
                $locked = $p['locked_at'] !== null; ?>
            <li class="brd-mine-row is-<?= $e($p['status']) ?><?= $locked && $p['status'] === 'open' ? ' is-ready' : '' ?><?= $late ? ' is-overdue' : '' ?>" data-point="<?= (int)$p['point_id'] ?>">
                <a href="/_boards/board.php?id=<?= (int)$p['board_id'] ?>&amp;point=<?= (int)$p['point_id'] ?>#brdDetail">
                    <span class="brd-code"><?= $e($p['code'] . '-' . (int)$p['seq']) ?></span>
                    <span class="brd-title" dir="auto"><?= $e($p['title']) ?></span>
                </a>
                <span class="brd-mine-board" dir="auto"><?= $e($p['board_name']) ?></span>
                <?php if ($p['due_date'] !== null): ?><span class="brd-chip brd-due<?= $late ? ' is-late' : '' ?>"><?= $late ? '⚠ ' : '' ?><?= $e($fmtD((string)$p['due_date'])) ?></span><?php endif; ?>
                <?php if ($p['status'] === 'open'): ?><span class="brd-chip <?= $locked ? 'brd-lock' : 'brd-unlock' ?>"><?= $locked ? '🔒 ' . __e('boards.lock.locked_ready') : __e('boards.lock.not_locked') ?></span><?php endif; ?>
                <span class="brd-state is-<?= $e($p['status']) ?>"><?= $e(boards_status_label((string)$p['status'])) ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section aria-labelledby="brdListTitle">
        <h2 id="brdListTitle" class="pcm-section-title"><?= __e($archived ? 'boards.index.archived' : 'boards.index.boards') ?> <span class="pcm-chip"><?= count($boards) ?></span></h2>
        <?php if ($boards === []): ?>
            <p class="brd-empty" data-brd-empty="1"><?= __e($archived ? 'boards.index.none_archived' : ($canCreate ? 'boards.index.none_create' : 'boards.index.none')) ?></p>
        <?php else: ?>
        <div class="brd-grid">
            <?php foreach ($boards as $b):
                $base = max(1, (int)$b['n_all'] - (int)$b['n_parked']);
                $pct = (int)$b['n_all'] - (int)$b['n_parked'] > 0 ? (int)floor((int)$b['n_done'] * 100 / $base) : 0;
                $role = (string)($b['my_role'] ?? '') !== '' ? (string)$b['my_role'] : 'admin'; ?>
            <a class="brd-card" href="/_boards/board.php?id=<?= (int)$b['board_id'] ?>" data-board="<?= (int)$b['board_id'] ?>">
                <span class="brd-card-top"><span class="brd-mono"><?= $e($b['code']) ?></span><span class="pcm-chip<?= $role === 'owner' ? ' is-info' : '' ?>"><?= $e(boards_role_label($role)) ?></span></span>
                <h3 dir="auto"><?= $e($b['name']) ?></h3>
                <span class="brd-card-scope"><?= $e(boards_scope_label($b, $options)) ?> · <?= $e(__('boards.index.owner', ['name' => (string)($b['owner_name'] ?? '—')])) ?> · <?= $e(__n('boards.index.people', (int)$b['n_people'])) ?></span>
                <span class="brd-bar is-small" aria-hidden="true"><span class="brd-bar-done" data-cn="<?= WCC_CN ?>" data-css="width: <?= round((int)$b['n_done'] * 100 / $base, 2) ?>%"></span><span class="brd-bar-active" data-cn="<?= WCC_CN ?>" data-css="width: <?= round((int)$b['n_active'] * 100 / $base, 2) ?>%"></span></span>
                <span class="brd-card-figs">
                    <b class="brd-pct-sm"><?= $pct ?>%</b>
                    <span><?= __e('boards.index.done_of', ['done' => (int)$b['n_done'], 'total' => (int)$b['n_all'] - (int)$b['n_parked']]) ?></span>
                    <?php if ((int)$b['n_active'] > 0): ?><span>· <?= (int)$b['n_active'] ?> <?= __e('boards.fig.active') ?></span><?php endif; ?>
                    <?php if ((int)$b['n_overdue'] > 0): ?><span class="brd-late">· ⚠ <?= (int)$b['n_overdue'] ?> <?= __e('boards.fig.overdue') ?></span><?php endif; ?>
                    <?php if ((int)$b['n_mine'] > 0): ?><span class="brd-mine-n">· <?= $e(__n('boards.index.mine', (int)$b['n_mine'])) ?></span><?php endif; ?>
                </span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($canCreate && !$archived): ?>
    <details class="pcm-panel brd-panel" id="brdNew"<?= isset($_GET['new']) ? ' open' : '' ?>>
        <summary><h2>＋ <?= __e('boards.new.title') ?></h2></summary>
        <form method="POST" action="/_boards/index.php" class="pcm-form" data-brd-form>
            <input type="hidden" name="csrf" value="<?= $e(wcc_csrf_token()) ?>">
            <input type="hidden" name="action" value="create">
            <label class="full"><?= __e('boards.f.name') ?><input type="text" name="name" maxlength="<?= BOARDS_MAX['name'] ?>" required dir="auto" value="<?= $e($val('name')) ?>"></label>
            <label><?= __e('boards.new.scope') ?>
                <select name="scope_type" data-brd-scope>
                    <?php $sv = $val('scope_type') !== '' ? $val('scope_type') : 'project';
                    foreach (['workshop' => 'boards.scope.workshop', 'line' => 'boards.scope.line', 'project' => 'boards.scope.project', 'other' => 'boards.scope.other'] as $k => $key): ?>
                        <option value="<?= $k ?>"<?= $sv === $k ? ' selected' : '' ?>><?= __e($key) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <label data-brd-scope-for="workshop"><?= __e('boards.scope.workshop') ?>
                <select name="workshop_id">
                    <option value=""><?= __e('boards.members.choose') ?></option>
                    <?php foreach ($options['workshop'] as $id => $n): ?><option value="<?= (int)$id ?>"<?= $val('workshop_id') === (string)$id ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?>
                </select></label>
            <label data-brd-scope-for="line"><?= __e('boards.scope.line') ?>
                <select name="line_id">
                    <option value=""><?= __e('boards.members.choose') ?></option>
                    <?php foreach ($options['line'] as $id => $n): ?><option value="<?= (int)$id ?>"<?= $val('line_id') === (string)$id ? ' selected' : '' ?>><?= $e($n) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('boards.new.code') ?><input type="text" name="code" maxlength="8" pattern="[A-Za-z][A-Za-z0-9]{1,7}" value="<?= $e($val('code')) ?>" placeholder="<?= __e('boards.new.code_hint') ?>"></label>
            <label class="full"><?= __e('boards.f.description') ?><textarea name="description" rows="2" maxlength="<?= BOARDS_MAX['description'] ?>" dir="auto"><?= $e($val('description')) ?></textarea></label>
            <p class="full hint"><?= __e('boards.new.hint') ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('boards.new.submit') ?></button></div>
        </form>
    </details>
    <?php endif; ?>
</main>
<script src="<?= htmlspecialchars(wcc_asset('/js/boards.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
