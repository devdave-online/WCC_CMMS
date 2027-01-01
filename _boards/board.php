<?php
/**
 * Boards (DR-02) - one board: its figures, its points (filtered, searched, sorted, grouped by area), the point open in
 * the side panel (notes, subtasks, links, comments, history), its members and settings, and what happened on it.
 *
 *   /_boards/board.php?id=N                  the board; open and started points first
 *   /_boards/board.php?id=N&point=M          ... with point M open in the side panel
 *   /_boards/board.php?id=N&point=M&edit=1   ... and its edit form
 *   filters: st lock due prio who area q sort dir group per (inc/boards.php boards_filters()), page (the pager)
 *
 * Every change is a POST with the CSRF token, answered by a redirect back to the same view - so the page refreshes after
 * each change - and an X-WCC-Board-Result header (ok:<action> / err:<code>) for scripts. js/boards.js re-reads the
 * page every minute when the board changed (api/boards/stamp.php). The rules are inc/boards.php; a board the reader
 * may not read answers 404, like one that does not exist.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('boards.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/boards.php';

$pdo     = get_wcc_db_connection();
$self    = (int)$_SESSION['user_id'];
$perms   = boards_perms_of($pdo, $self);
$boardId = boards_int($_GET['id'] ?? null);

/* ------------------------------------------------------------------ changes */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    wcc_demo_guard_post(['point_delete' => 'Boards', 'board_delete' => 'Boards', 'member_remove' => 'Boards']);
    $action  = is_string($_POST['action'] ?? null) ? (string)$_POST['action'] : '';
    $pointId = boards_int($_POST['point'] ?? null);
    $ver     = boards_int($_POST['v'] ?? null);
    $retSrc  = [];
    parse_str(is_string($_POST['ret'] ?? null) ? (string)$_POST['ret'] : '', $retSrc);
    $ret     = boards_filter_query(boards_filters($retSrc));
    $open    = $pointId;
    $okKey   = 'boards.done.saved';
    switch ($action) {
        case 'point_add':
            $r = boards_point_create($pdo, $self, $perms, $boardId, $_POST);
            $okKey = 'boards.done.point_add';
            $open = (int)($r['point_id'] ?? 0);
            break;
        case 'point_edit':
            $r = boards_point_update($pdo, $self, $perms, $pointId, $ver, $_POST);
            break;
        case 'point_lock':
        case 'point_unlock':
            $r = boards_point_lock($pdo, $self, $perms, $pointId, $ver, $action === 'point_lock');
            $okKey = $action === 'point_lock' ? 'boards.done.locked' : 'boards.done.unlocked';
            break;
        case 'point_status':
            $r = boards_point_status($pdo, $self, $perms, $pointId, $ver, is_string($_POST['to'] ?? null) ? (string)$_POST['to'] : '');
            $okKey = 'boards.done.status';
            break;
        case 'point_delete':
            $r = boards_point_delete($pdo, $self, $perms, $pointId, $ver);
            $okKey = 'boards.done.point_delete';
            $open = 0;
            break;
        case 'task_add':
            $r = boards_task_add($pdo, $self, $perms, $pointId, $ver, $_POST['title'] ?? null);
            break;
        case 'task_toggle':
            $r = boards_task_toggle($pdo, $self, $perms, boards_int($_POST['task'] ?? null), $ver, ($_POST['done'] ?? '') === '1');
            break;
        case 'task_remove':
            $r = boards_task_remove($pdo, $self, $perms, boards_int($_POST['task'] ?? null), $ver);
            break;
        case 'link_add':
            $r = boards_link_add($pdo, $self, $perms, $pointId, $_POST['ref_type'] ?? null, $_POST['ref'] ?? null);
            $okKey = 'boards.done.link_add';
            break;
        case 'link_remove':
            $r = boards_link_remove($pdo, $self, $perms, boards_int($_POST['link'] ?? null));
            break;
        case 'comment_add':
            $r = boards_comment_add($pdo, $self, $perms, $pointId, $_POST['body'] ?? null);
            $okKey = 'boards.done.comment_add';
            break;
        case 'batch':
            $tokens = is_array($_POST['pts'] ?? null) ? array_values($_POST['pts']) : [];
            $r = boards_batch($pdo, $self, $perms, $boardId, $_POST['batch_action'] ?? null, $tokens);
            $open = 0;
            break;
        case 'member_add':
        case 'member_role':
            $r = boards_member_add($pdo, $self, $perms, $boardId, boards_int($_POST['user_id'] ?? null),
                                   is_string($_POST['role'] ?? null) ? (string)$_POST['role'] : '');
            break;
        case 'member_remove':
            $r = boards_member_remove($pdo, $self, $perms, $boardId, boards_int($_POST['user_id'] ?? null));
            $okKey = 'boards.done.member_remove';
            break;
        case 'handover':
            $r = boards_handover($pdo, $self, $perms, $boardId, boards_int($_POST['user_id'] ?? null));
            $okKey = 'boards.done.handover';
            break;
        case 'board_edit':
            $r = boards_update($pdo, $self, $perms, $boardId, $_POST);
            break;
        case 'board_archive':
        case 'board_unarchive':
            $r = boards_set_archived($pdo, $self, $perms, $boardId, $action === 'board_archive');
            $okKey = $action === 'board_archive' ? 'boards.done.archived' : 'boards.done.unarchived';
            break;
        case 'board_delete':
            $r = boards_delete($pdo, $self, $perms, $boardId);
            $okKey = 'boards.done.board_delete';
            break;
        default:
            $r = ['ok' => false, 'error' => 'bad_action'];
    }
    $err = boards_known_error($r['error'] ?? 'failed');
    if ($r['ok'] && $action === 'batch') {
        $msg = __('boards.done.batch', ['changed' => (int)($r['changed'] ?? 0), 'unchanged' => (int)($r['unchanged'] ?? 0), 'refused' => (int)($r['refused'] ?? 0)]);
        foreach ((array)($r['reasons'] ?? []) as $why => $n) { $msg .= ' ' . boards_err_text(boards_known_error($why)) . ' (' . (int)$n . ')'; }
        $_SESSION['boards_notice'] = [(int)($r['refused'] ?? 0) > 0 ? 'warn' : 'ok', $msg, 'batch'];
    } elseif ($r['ok']) {
        $_SESSION['boards_notice'] = ['ok', __(!empty($r['unchanged']) ? 'boards.done.unchanged' : $okKey), boards_known_action($action)];
    } else {
        $_SESSION['boards_notice'] = ['err', boards_err_text($err), $err];
    }
    header(boards_result_header((bool)$r['ok'], $action, $err));
    if ($action === 'board_delete' && $r['ok']) {
        header('Location: /_boards/index.php');
        exit;
    }
    $target = (int)($r['board_id'] ?? 0) > 0 ? (int)$r['board_id'] : $boardId;
    $tail = $open > 0 ? '&point=' . $open . '#brdDetail' : '';
    if ($action === 'point_add' && !$r['ok']) {
        /* the form opens again with what was typed - a refusal must not cost the text */
        $keep = [];
        foreach (['title', 'assignee_id', 'due_date', 'priority', 'area', 'detail', 'tasks'] as $k) {
            if (is_string($_POST[$k] ?? null)) { $keep[$k] = mb_substr((string)$_POST[$k], 0, 6000); }
        }
        $_SESSION['boards_add_form'] = $keep;
        $tail = '&add=1#brdAdd';
    }
    header('Location: /_boards/board.php?id=' . $target . ($ret !== '' ? '&' . $ret : '') . $tail);
    exit;
}
$notice = $_SESSION['boards_notice'] ?? null;
unset($_SESSION['boards_notice']);
$addForm = is_array($_SESSION['boards_add_form'] ?? null) ? $_SESSION['boards_add_form'] : [];
unset($_SESSION['boards_add_form']);
$addVal = static fn(string $k): string => is_string($addForm[$k] ?? null) ? (string)$addForm[$k] : '';

/* ------------------------------------------------------------------ the board */
$board = boards_get($pdo, $boardId);
$acc   = $board !== null ? boards_access($pdo, $board, $self, $perms) : null;
if ($board === null || $acc === null || !$acc['read']) {
    wcc_user_error(__('boards.err.not_found'), '', 404);
}
$f       = boards_filters($_GET);
$pg      = wcc_page_params(100);
$list    = boards_points($pdo, $board, $f, $self, wcc_limit_clause($pg));
$counts  = boards_counts($pdo, $boardId);
$cells   = boards_cells($pdo, $boardId);
$areas   = boards_areas($pdo, $boardId);
$members = boards_members($pdo, $board);
$assignable = boards_assignable($pdo, $board);
$scopeOptions = boards_scope_options($pdo);
$today   = boards_today($pdo);
$rev     = (int)$board['rev'];
$fq      = boards_filter_query($f);
$base    = '/_boards/board.php?id=' . $boardId . ($fq !== '' ? '&' . $fq : '');
$pageQs  = $pg['page'] > 1 ? '&page=' . (int)$pg['page'] : '';

/* the point open in the side panel - only a point of THIS board */
$pointId = boards_int($_GET['point'] ?? null);
$point = null; $rights = null;
if ($pointId > 0) {
    $c = boards_point_context($pdo, $pointId, $self, $perms, false);
    if ($c['ok'] && (int)$c['board']['board_id'] === $boardId) { $point = $c['point']; $rights = $c['rights']; }
}

$e     = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmtD  = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '';
$fmtDT = static fn(?string $d): string => $d ? wcc_date('j M Y, H:i', (int)strtotime($d)) : '';
$csrf  = $e(wcc_csrf_token());
$retE  = $e($fq);
$hidden = static function (string $action, array $extra = []) use ($csrf, $retE, $e): string {
    $h = '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="' . $e($action) . '">'
       . '<input type="hidden" name="ret" value="' . $retE . '">';
    foreach ($extra as $k => $v) { $h .= '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">'; }
    return $h;
};
$self_url = static fn(array $over = []): string => '/_boards/board.php?id=' . $boardId . (($q = boards_filter_query($f, $over)) !== '' ? '&' . $q : '');
$pointUrl = static fn(int $pid): string => $base . $pageQs . '&point=' . $pid . '#brdDetail';
$dueText = static function (?string $due, bool $overdue, string $status) use ($today, $fmtD): string {
    if ($due === null || $due === '') { return ''; }
    if ($status === 'done' || $status === 'parked') { return __('boards.due.on', ['date' => $fmtD($due)]); }
    $days = (int)round(((int)strtotime($due) - (int)strtotime($today)) / 86400);
    if ($overdue) { return __n('boards.due.late', -$days); }
    if ($days === 0) { return __('boards.due.today'); }
    if ($days === 1) { return __('boards.due.tomorrow'); }
    if ($days > 1 && $days <= 14) { return __n('boards.due.in_days', $days); }
    return __('boards.due.on', ['date' => $fmtD($due)]);
};
$statusChip = static fn(string $s): string => '<span class="brd-state is-' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(boards_status_label($s), ENT_QUOTES, 'UTF-8') . '</span>';
$prioChip = static fn(int $p): string => $p === 2 ? '' : '<span class="brd-chip brd-prio-' . $p . '">' . htmlspecialchars(boards_prio_label($p), ENT_QUOTES, 'UTF-8') . '</span>';
$myRole = $acc['role'] ?? ($acc['admin'] ? 'admin' : '');
$anyPick = false;
foreach ($list['rows'] as $row) { if (boards_point_rights($acc, $row, $self)['manage']) { $anyPick = true; break; } }

$page_title = (string)$board['name'];
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/boards.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container brd-wrap" id="brdMain" data-brd-poll="/api/boards/stamp.php?board=<?= $boardId ?>" data-brd-rev="<?= $rev ?>" data-brd-board="<?= $boardId ?>">
    <header class="brd-head">
        <div class="brd-head-text">
            <p class="brd-eyebrow">
                <a href="/_boards/index.php"><?= __e('boards.title') ?></a> ·
                <?= $e(boards_scope_label($board, $scopeOptions)) ?> ·
                <span class="brd-mono"><?= $e($board['code']) ?></span>
            </p>
            <h1><?= $e($board['name']) ?></h1>
            <?php if (!empty($board['description'])): ?><p class="brd-desc" dir="auto"><?= nl2br($e($board['description'])) ?></p><?php endif; ?>
        </div>
        <div class="brd-head-tools">
            <?php if ($myRole !== ''): ?><span class="pcm-chip is-info" data-brd-role="<?= $e($myRole) ?>"><?= __e('boards.board.your_role', ['role' => boards_role_label($myRole)]) ?></span><?php endif; ?>
            <a class="pill-btn" href="/_boards/export.php?id=<?= $boardId ?><?= $fq !== '' ? '&amp;' . $e($fq) : '' ?>" data-brd-export>⬇ <?= __e('boards.board.export_xlsx') ?></a>
            <a class="pill-btn" href="/_boards/print.php?id=<?= $boardId ?><?= $fq !== '' ? '&amp;' . $e($fq) : '' ?>" target="_blank" rel="noopener">🖨 <?= __e('boards.board.print_pdf') ?></a>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : ($notice[0] === 'warn' ? 'is-warn' : 'is-err') ?>" role="status" id="brdNotice"
             data-brd-notice="<?= $e($notice[0]) ?>" data-brd-code="<?= $e($notice[2] ?? '') ?>"><?= $e($notice[1]) ?></div>
    <?php endif; ?>
    <div class="brd-stale" data-brd-stale hidden role="status"><?= __e('boards.board.changed') ?> <a href="<?= $e($_SERVER['REQUEST_URI'] ?? $base) ?>"><?= __e('boards.board.reload') ?></a></div>
    <?php if (!$acc['open']): ?>
        <div class="pcm-notice is-warn brd-archived" role="status" data-brd-archived="1"><?= __e('boards.board.archived_note', ['date' => $fmtD((string)$board['archived_at'])]) ?></div>
    <?php endif; ?>

    <section class="brd-board" aria-label="<?= __e('boards.board.progress') ?>">
        <div class="brd-figures">
            <span class="brd-pct" data-brd-pct="<?= (int)$counts['pct'] ?>"><?= (int)$counts['pct'] ?>%</span>
            <span class="brd-fig"><b><?= $counts['done'] ?></b> / <b><?= $counts['all'] - $counts['parked'] ?></b> <?= __e('boards.fig.done') ?></span>
            <span class="brd-fig"><b><?= $counts['active'] ?></b> <?= __e('boards.fig.active') ?></span>
            <span class="brd-fig"><b><?= $counts['ready'] ?></b> <?= __e('boards.fig.ready') ?></span>
            <span class="brd-fig"><b><?= $counts['waiting'] ?></b> <?= __e('boards.fig.waiting') ?></span>
            <?php if ($counts['parked'] > 0): ?><span class="brd-fig"><b><?= $counts['parked'] ?></b> <?= __e('boards.fig.parked') ?></span><?php endif; ?>
            <?php if ($counts['overdue'] > 0): ?><span class="brd-fig is-late"><b><?= $counts['overdue'] ?></b> <?= __e('boards.fig.overdue') ?></span><?php endif; ?>
        </div>
        <?php $base100 = max(1, $counts['all'] - $counts['parked']);
              $wDone = round($counts['done'] * 100 / $base100, 2); $wAct = round($counts['active'] * 100 / $base100, 2); ?>
        <div class="brd-bar" role="img" aria-label="<?= __e('boards.board.bar_label', ['done' => $counts['done'], 'active' => $counts['active'], 'total' => $counts['all'] - $counts['parked']]) ?>">
            <span class="brd-bar-done" data-cn="<?= WCC_CN ?>" data-css="width: <?= $wDone ?>%"></span><span class="brd-bar-active" data-cn="<?= WCC_CN ?>" data-css="width: <?= $wAct ?>%"></span>
        </div>
        <?php if ($cells !== []): ?>
        <div class="brd-cells" aria-hidden="true">
            <?php foreach ($cells as $cell):
                $cs = (string)$cell['status'];
                $cls = $cs === 'open' && $cell['locked_at'] !== null ? 'is-ready' : 'is-' . $cs; ?>
                <a class="brd-cell <?= $e($cls) ?>" href="<?= $e($pointUrl((int)$cell['point_id'])) ?>" tabindex="-1"
                   title="<?= $e($board['code'] . '-' . (int)$cell['seq'] . ' · ' . boards_status_label($cs) . ' · ' . $cell['title']) ?>"></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="brd-legend">
            <span><i class="brd-lg is-done"></i><?= __e('boards.status.done') ?></span>
            <span><i class="brd-lg is-in_progress"></i><?= __e('boards.status.in_progress') ?></span>
            <span><i class="brd-lg is-ready"></i><?= __e('boards.legend.ready') ?></span>
            <span><i class="brd-lg is-open"></i><?= __e('boards.legend.waiting') ?></span>
            <span><i class="brd-lg is-parked"></i><?= __e('boards.status.parked') ?></span>
        </div>
    </section>

    <nav class="brd-chips" aria-label="<?= __e('boards.filter.quick') ?>">
        <?php foreach ([['notdone', 'boards.filter.notdone', $counts['open'] + $counts['active']], ['all', 'boards.filter.all', $counts['all']],
                        ['open', 'boards.status.open', $counts['open']], ['in_progress', 'boards.status.in_progress', $counts['active']],
                        ['done', 'boards.status.done', $counts['done']], ['parked', 'boards.status.parked', $counts['parked']]] as [$st, $key, $n]): ?>
            <a class="brd-chip-link<?= $f['st'] === $st ? ' is-on' : '' ?>" href="<?= $e($self_url(['st' => $st])) ?>"<?= $f['st'] === $st ? ' aria-current="true"' : '' ?> data-brd-st="<?= $e($st) ?>"><?= __e($key) ?> <b><?= (int)$n ?></b></a>
        <?php endforeach; ?>
        <span class="brd-chips-sep" aria-hidden="true"></span>
        <a class="brd-chip-link is-toggle<?= $f['due'] === 'overdue' ? ' is-on' : '' ?>" href="<?= $e($self_url(['due' => $f['due'] === 'overdue' ? '' : 'overdue'])) ?>"<?= $f['due'] === 'overdue' ? ' aria-current="true"' : '' ?>>⚠ <?= __e('boards.filter.overdue') ?> <b><?= $counts['overdue'] ?></b></a>
        <a class="brd-chip-link is-toggle<?= $f['who'] === 'me' ? ' is-on' : '' ?>" href="<?= $e($self_url(['who' => $f['who'] === 'me' ? '' : 'me'])) ?>"<?= $f['who'] === 'me' ? ' aria-current="true"' : '' ?>><?= __e('boards.filter.mine') ?></a>
        <a class="brd-chip-link is-toggle<?= $f['lock'] === 'locked' ? ' is-on' : '' ?>" href="<?= $e($self_url(['lock' => $f['lock'] === 'locked' ? '' : 'locked'])) ?>"<?= $f['lock'] === 'locked' ? ' aria-current="true"' : '' ?>>🔒 <?= __e('boards.filter.locked') ?></a>
        <a class="brd-chip-link is-toggle<?= $f['lock'] === 'unlocked' ? ' is-on' : '' ?>" href="<?= $e($self_url(['lock' => $f['lock'] === 'unlocked' ? '' : 'unlocked'])) ?>"<?= $f['lock'] === 'unlocked' ? ' aria-current="true"' : '' ?>><?= __e('boards.filter.unlocked') ?></a>
    </nav>

    <form method="GET" action="/_boards/board.php" class="pcm-toolbar brd-filters" role="search" aria-label="<?= __e('boards.filter.title') ?>">
        <input type="hidden" name="id" value="<?= $boardId ?>">
        <?php foreach (['st' => 'notdone', 'lock' => '', 'due' => '', 'per' => ''] as $k => $dflt): if ($f[$k] !== $dflt): ?>
            <input type="hidden" name="<?= $e($k) ?>" value="<?= $e($f[$k]) ?>">
        <?php endif; endforeach; ?>
        <label class="brd-search"><span class="sr-only"><?= __e('boards.filter.search') ?></span>
            <input type="search" name="q" value="<?= $e($f['q']) ?>" maxlength="100" placeholder="<?= __e('boards.filter.search_hint') ?>"></label>
        <label><span class="sr-only"><?= __e('boards.filter.priority') ?></span>
            <select name="prio" data-brd-autosubmit>
                <option value=""><?= __e('boards.filter.any_priority') ?></option>
                <?php foreach (BOARDS_PRIORITIES as $p): ?><option value="<?= $p ?>"<?= $f['prio'] === $p ? ' selected' : '' ?>><?= $e(boards_prio_label($p)) ?></option><?php endforeach; ?>
            </select></label>
        <label><span class="sr-only"><?= __e('boards.filter.assignee') ?></span>
            <select name="who" data-brd-autosubmit>
                <option value=""><?= __e('boards.filter.anyone') ?></option>
                <option value="me"<?= $f['who'] === 'me' ? ' selected' : '' ?>><?= __e('boards.filter.assigned_me') ?></option>
                <option value="author"<?= $f['who'] === 'author' ? ' selected' : '' ?>><?= __e('boards.filter.authored_me') ?></option>
                <option value="none"<?= $f['who'] === 'none' ? ' selected' : '' ?>><?= __e('boards.filter.unassigned') ?></option>
                <?php foreach ($assignable as $u): ?><option value="<?= (int)$u['user_id'] ?>"<?= $f['who'] === (string)$u['user_id'] ? ' selected' : '' ?>><?= $e($u['name']) ?></option><?php endforeach; ?>
            </select></label>
        <?php if ($areas !== []): ?>
        <label><span class="sr-only"><?= __e('boards.filter.area') ?></span>
            <select name="area" data-brd-autosubmit>
                <option value=""><?= __e('boards.filter.any_area') ?></option>
                <?php foreach ($areas as $a): ?><option value="<?= $e($a) ?>"<?= $f['area'] === $a ? ' selected' : '' ?>><?= $e($a) ?></option><?php endforeach; ?>
            </select></label>
        <?php endif; ?>
        <label><span class="sr-only"><?= __e('boards.filter.sort') ?></span>
            <select name="sort" data-brd-autosubmit>
                <?php foreach (['due' => 'boards.sort.due', 'prio' => 'boards.sort.prio', 'code' => 'boards.sort.code', 'updated' => 'boards.sort.updated',
                                'status' => 'boards.sort.status', 'title' => 'boards.sort.title'] as $k => $key): ?>
                    <option value="<?= $k ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= __e($key) ?></option>
                <?php endforeach; ?>
            </select></label>
        <label><span class="sr-only"><?= __e('boards.filter.direction') ?></span>
            <select name="dir" data-brd-autosubmit>
                <option value=""><?= __e('boards.sort.natural') ?></option>
                <option value="asc"<?= $f['dir'] === 'asc' ? ' selected' : '' ?>><?= __e('boards.sort.asc') ?></option>
                <option value="desc"<?= $f['dir'] === 'desc' ? ' selected' : '' ?>><?= __e('boards.sort.desc') ?></option>
            </select></label>
        <label class="brd-check"><input type="hidden" name="group" value="0"><input type="checkbox" name="group" value="1"<?= $f['group'] === 1 ? ' checked' : '' ?> data-brd-autosubmit> <?= __e('boards.filter.group') ?></label>
        <button type="submit" class="pill-btn pill-info"><?= __e('boards.filter.apply') ?></button>
        <?php if ($fq !== ''): ?><a class="pill-btn" href="/_boards/board.php?id=<?= $boardId ?>"><?= __e('boards.filter.clear') ?></a><?php endif; ?>
    </form>

    <div class="brd-layout<?= $point !== null ? ' has-detail' : '' ?>">
        <section class="brd-list" aria-labelledby="brdListTitle">
            <h2 id="brdListTitle" class="sr-only"><?= __e('boards.board.points') ?></h2>

            <?php if ($acc['contribute']): ?>
            <details class="brd-add" id="brdAdd"<?= isset($_GET['add']) ? ' open' : '' ?>>
                <summary class="pill-btn pill-success">＋ <?= __e('boards.add.title') ?></summary>
                <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-form brd-add-form" data-brd-form>
                    <?= $hidden('point_add') ?>
                    <label class="full"><?= __e('boards.f.title') ?><input type="text" name="title" maxlength="<?= BOARDS_MAX['title'] ?>" required dir="auto" value="<?= $e($addVal('title')) ?>"></label>
                    <label><?= __e('boards.f.assignee') ?>
                        <select name="assignee_id">
                            <option value=""><?= __e('boards.f.nobody') ?></option>
                            <?php foreach ($assignable as $u): ?><option value="<?= (int)$u['user_id'] ?>"<?= $addVal('assignee_id') === (string)$u['user_id'] ? ' selected' : '' ?>><?= $e($u['name']) ?> (<?= $e($u['username']) ?>)</option><?php endforeach; ?>
                        </select></label>
                    <label><?= __e('boards.f.due') ?><input type="date" name="due_date" value="<?= $e($addVal('due_date')) ?>"></label>
                    <label><?= __e('boards.f.priority') ?>
                        <select name="priority">
                            <?php $prioWas = $addVal('priority') !== '' ? $addVal('priority') : '2';
                            foreach (BOARDS_PRIORITIES as $p): ?><option value="<?= $p ?>"<?= $prioWas === (string)$p ? ' selected' : '' ?>><?= $e(boards_prio_label($p)) ?></option><?php endforeach; ?>
                        </select></label>
                    <label><?= __e('boards.f.area') ?><input type="text" name="area" maxlength="<?= BOARDS_MAX['area'] ?>" list="brdAreas" dir="auto" value="<?= $e($addVal('area')) ?>"></label>
                    <label class="full"><?= __e('boards.f.detail') ?><textarea name="detail" rows="3" maxlength="<?= BOARDS_MAX['detail'] ?>" dir="auto"><?= $e($addVal('detail')) ?></textarea></label>
                    <label class="full"><?= __e('boards.f.tasks') ?><textarea name="tasks" rows="3" dir="auto" placeholder="<?= __e('boards.f.tasks_hint') ?>"><?= $e($addVal('tasks')) ?></textarea></label>
                    <p class="full hint"><?= __e('boards.add.hint') ?></p>
                    <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('boards.add.submit') ?></button></div>
                </form>
            </details>
            <?php endif; ?>
            <datalist id="brdAreas"><?php foreach ($areas as $a): ?><option value="<?= $e($a) ?>"></option><?php endforeach; ?></datalist>

            <?php if ($anyPick && $acc['open']): ?>
            <label class="brd-pickall"><input type="checkbox" data-brd-pickall> <?= __e('boards.batch.select_page') ?></label>
            <?php endif; ?>

            <?php if ($list['rows'] === []): ?>
                <p class="brd-empty" data-brd-empty="1"><?= __e($counts['all'] === 0 ? 'boards.board.empty' : 'boards.board.no_match') ?></p>
            <?php else: ?>
            <ul class="brd-rows" data-brd-rows>
                <?php $lastArea = null;
                foreach ($list['rows'] as $row):
                    $pid = (int)$row['point_id'];
                    $st = (string)$row['status'];
                    $locked = $row['locked_at'] !== null;
                    $pr = boards_point_rights($acc, $row, $self);
                    $area = (string)($row['area'] ?? '');
                    if ($f['group'] === 1 && $area !== $lastArea):
                        $lastArea = $area; ?>
                    <li class="brd-group"><h3><?= $area !== '' ? $e($area) : __e('boards.board.no_area') ?></h3></li>
                    <?php endif; ?>
                    <li class="brd-row is-<?= $e($st) ?><?= $locked && $st === 'open' ? ' is-ready' : '' ?><?= $row['overdue'] ? ' is-overdue' : '' ?><?= $pid === $pointId ? ' is-current' : '' ?><?= (int)($row['assignee_id'] ?? 0) === $self ? ' is-mine' : '' ?>"
                        id="p<?= $pid ?>" data-point="<?= $pid ?>" data-status="<?= $e($st) ?>" data-locked="<?= $locked ? 1 : 0 ?>" data-overdue="<?= $row['overdue'] ? 1 : 0 ?>">
                        <?php if ($pr['manage']): ?>
                            <label class="brd-pick"><input type="checkbox" name="pts[]" value="<?= $pid ?>:<?= (int)$row['version'] ?>" form="brdBatch" data-brd-pick
                                   aria-label="<?= __e('boards.batch.select_one', ['code' => $row['code']]) ?>"></label>
                        <?php else: ?><span class="brd-pick" aria-hidden="true"></span><?php endif; ?>
                        <a class="brd-code" href="<?= $e($pointUrl($pid)) ?>"><?= $e($row['code']) ?></a>
                        <div class="brd-main">
                            <a class="brd-title" href="<?= $e($pointUrl($pid)) ?>" dir="auto"><?= $e($row['title']) ?></a>
                            <div class="brd-meta">
                                <?= $prioChip((int)$row['priority']) ?>
                                <?php if ($st !== 'done' && $st !== 'parked'): ?>
                                    <span class="brd-chip <?= $locked ? 'brd-lock' : 'brd-unlock' ?>"><?= $locked ? '🔒 ' . __e('boards.lock.locked_ready') : __e('boards.lock.not_locked') ?></span>
                                <?php endif; ?>
                                <?php if ($row['due_date'] !== null): ?>
                                    <span class="brd-chip brd-due<?= $row['overdue'] ? ' is-late' : '' ?>" title="<?= $e($fmtD((string)$row['due_date'])) ?>"><?= $row['overdue'] ? '⚠ ' : '' ?><?= $e($dueText((string)$row['due_date'], (bool)$row['overdue'], $st)) ?></span>
                                <?php endif; ?>
                                <span class="brd-who"><?= $row['assignee_id'] !== null ? '→ ' . $e($row['assignee_name']) : __e('boards.board.unassigned') ?></span>
                                <?php if ((int)$row['tasks_total'] > 0): ?>
                                    <span class="brd-tasks-n" title="<?= __e('boards.board.tasks_title') ?>">☑ <?= (int)$row['tasks_done'] ?>/<?= (int)$row['tasks_total'] ?></span>
                                <?php endif; ?>
                                <?php if ((int)$row['n_comments'] > 0): ?><span class="brd-count-n" title="<?= __e('boards.board.comments_title') ?>">💬 <?= (int)$row['n_comments'] ?></span><?php endif; ?>
                                <?php if ((int)$row['n_links'] > 0): ?><span class="brd-count-n" title="<?= __e('boards.board.links_title') ?>">🔗 <?= (int)$row['n_links'] ?></span><?php endif; ?>
                            </div>
                        </div>
                        <?= $statusChip($st) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?= wcc_pager_html($pg, $list['total'], 'points') ?>
            <?php endif; ?>

            <?php if ($anyPick && $acc['open']): ?>
            <form id="brdBatch" class="brd-batch" method="POST" action="/_boards/board.php?id=<?= $boardId ?>" data-brd-batch hidden>
                <?= $hidden('batch') ?>
                <span class="brd-batch-n"><b data-brd-batch-count>0</b> <?= __e('boards.batch.selected') ?></span>
                <button type="submit" name="batch_action" value="lock" class="pill-btn pill-info">🔒 <?= __e('boards.act.lock') ?></button>
                <button type="submit" name="batch_action" value="unlock" class="pill-btn"><?= __e('boards.act.unlock') ?></button>
                <button type="submit" name="batch_action" value="in_progress" class="pill-btn pill-warning"><?= __e('boards.act.start') ?></button>
                <button type="submit" name="batch_action" value="done" class="pill-btn pill-success"><?= __e('boards.act.done') ?></button>
                <button type="submit" name="batch_action" value="open" class="pill-btn"><?= __e('boards.act.reopen') ?></button>
                <button type="submit" name="batch_action" value="parked" class="pill-btn"><?= __e('boards.act.park') ?></button>
                <button type="button" class="pill-btn" data-brd-batch-clear><?= __e('boards.batch.clear') ?></button>
            </form>
            <?php endif; ?>
        </section>

        <?php if ($point !== null && $rights !== null):
            $pid    = (int)$point['point_id'];
            $pst    = (string)$point['status'];
            $locked = $point['locked_at'] !== null;
            $code   = boards_point_code($board, $point);
            $tasks  = boards_tasks_of($pdo, $pid);
            $openTasks = count(array_filter($tasks, static fn(array $t): bool => $t['done_at'] === null));
            $links  = boards_link_views($pdo, boards_links_of($pdo, $pid), $perms);
            $comments = boards_comments_of($pdo, $pid);
            $history = boards_activity($pdo, $boardId, 20, $code);
            $overdue = $point['due_date'] !== null && (string)$point['due_date'] < $today && in_array($pst, ['open', 'in_progress'], true);
            $assigneeOnBoard = $point['assignee_id'] !== null && isset($assignable[(int)$point['assignee_id']]);
            $editing = $rights['edit'] && isset($_GET['edit']);
            $pv = ['point' => $pid, 'v' => (int)$point['version']];
            $closeUrl = $base . $pageQs . '#p' . $pid; ?>
        <aside class="brd-detail is-<?= $e($pst) ?><?= $locked && $pst === 'open' ? ' is-ready' : '' ?>" id="brdDetail" aria-labelledby="brdDetailTitle"
               data-point="<?= $pid ?>" data-status="<?= $e($pst) ?>" data-locked="<?= $locked ? 1 : 0 ?>" data-version="<?= (int)$point['version'] ?>">
            <div class="brd-detail-head">
                <span class="brd-code"><?= $e($code) ?></span>
                <?= $statusChip($pst) ?>
                <?php if ($pst !== 'done' && $pst !== 'parked'): ?><span class="brd-chip <?= $locked ? 'brd-lock' : 'brd-unlock' ?>"><?= $locked ? '🔒 ' . __e('boards.lock.locked_ready') : __e('boards.lock.not_locked') ?></span><?php endif; ?>
                <?= $prioChip((int)$point['priority']) ?>
                <a class="brd-close" href="<?= $e($closeUrl) ?>" aria-label="<?= __e('boards.detail.close') ?>">✕</a>
            </div>
            <h2 id="brdDetailTitle" dir="auto"><?= $e($point['title']) ?></h2>

            <dl class="brd-facts">
                <dt><?= __e('boards.f.assignee') ?></dt><dd><?= $point['assignee_id'] !== null ? $e(boards_user_name($pdo, (int)$point['assignee_id'])) : __e('boards.board.unassigned') ?>
                    <?php if ($point['assignee_id'] !== null && !$assigneeOnBoard): ?> <span class="pcm-chip is-warn"><?= __e('boards.detail.assignee_off') ?></span><?php endif; ?></dd>
                <dt><?= __e('boards.detail.author') ?></dt><dd><?= $point['author_id'] !== null ? $e(boards_user_name($pdo, (int)$point['author_id'])) : '—' ?></dd>
                <dt><?= __e('boards.f.due') ?></dt><dd data-brd-due="<?= $e($point['due_date'] ?? '') ?>" data-overdue="<?= $overdue ? 1 : 0 ?>"><?php if ($point['due_date'] === null): ?>—<?php else: ?>
                    <span class="<?= $overdue ? 'brd-late' : '' ?>"><?= $overdue ? '⚠ ' : '' ?><?= $e($fmtD((string)$point['due_date'])) ?> · <?= $e($dueText((string)$point['due_date'], $overdue, $pst)) ?></span><?php endif; ?></dd>
                <?php if ((string)($point['area'] ?? '') !== ''): ?><dt><?= __e('boards.f.area') ?></dt><dd dir="auto"><?= $e($point['area']) ?></dd><?php endif; ?>
                <dt><?= __e('boards.detail.created') ?></dt><dd><?= $e($fmtDT((string)$point['created_at'])) ?></dd>
                <?php if ($locked): ?><dt><?= __e('boards.detail.locked') ?></dt><dd><?= $e($fmtDT((string)$point['locked_at'])) ?><?= $point['locked_by'] !== null ? ' · ' . $e(boards_user_name($pdo, (int)$point['locked_by'])) : '' ?></dd><?php endif; ?>
                <?php if ($point['done_at'] !== null): ?><dt><?= __e('boards.detail.done') ?></dt><dd><?= $e($fmtDT((string)$point['done_at'])) ?><?= $point['done_by'] !== null ? ' · ' . $e(boards_user_name($pdo, (int)$point['done_by'])) : '' ?></dd><?php endif; ?>
            </dl>

            <?php /* ---- what may be done now: one rule, boards_status_check() / boards_lock_check(), the same the actions apply */
            $acts = [];
            foreach (['in_progress' => 'boards.act.start', 'done' => 'boards.act.done', 'open' => ($pst === 'in_progress' ? 'boards.act.pause' : 'boards.act.reopen'), 'parked' => 'boards.act.park'] as $to => $label) {
                if ($to === $pst) { continue; }
                $why = boards_status_check($rights, $point, $openTasks, $to);
                if ($why === null) { $acts[] = [$to, $label]; }
            }
            $startWhy = $pst === 'open' ? boards_status_check($rights, $point, $openTasks, 'in_progress') : null;
            $doneWhy = $pst !== 'done' ? boards_status_check($rights, $point, $openTasks, 'done') : null;
            $lockWhy = $rights['manage'] && !$locked && $pst === 'open' ? boards_lock_check($rights, $point, $assigneeOnBoard, true) : null; ?>
            <div class="brd-actions" data-brd-actions>
                <?php if ($rights['manage'] && !$locked && $pst !== 'done' && $pst !== 'parked'): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('point_lock', $pv) ?>
                        <button type="submit" class="pill-btn pill-info" data-brd-act="lock"<?= $lockWhy !== null ? ' disabled title="' . $e(boards_err_text($lockWhy)) . '"' : '' ?>>🔒 <?= __e('boards.act.lock') ?></button></form>
                <?php elseif ($rights['manage'] && $locked): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('point_unlock', $pv) ?>
                        <button type="submit" class="pill-btn" data-brd-act="unlock"><?= __e('boards.act.unlock') ?></button></form>
                <?php endif; ?>
                <?php foreach ($acts as [$to, $label]): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('point_status', $pv + ['to' => $to]) ?>
                        <button type="submit" class="pill-btn <?= $to === 'done' ? 'pill-success' : ($to === 'in_progress' ? 'pill-warning' : '') ?>" data-brd-act="<?= $e($to) ?>"><?= __e($label) ?></button></form>
                <?php endforeach; ?>
                <?php if ($rights['edit'] && !$editing): ?><a class="pill-btn" href="<?= $e($base . $pageQs . '&point=' . $pid . '&edit=1#brdDetail') ?>"><?= __e('boards.act.edit') ?></a><?php endif; ?>
                <?php if ($rights['manage']): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('point_delete', $pv) ?>
                        <button type="submit" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('boards.act.confirm_delete_point') ?>)"><?= __e('boards.act.delete') ?></button></form>
                <?php endif; ?>
            </div>
            <?php if ($startWhy === 'not_locked' && $rights['work'] === false && $rights['assignee']): ?><p class="brd-hint" data-brd-why="not_locked"><?= __e('boards.hint.wait_lock') ?></p>
            <?php elseif ($startWhy === 'not_locked' && $rights['manage']): ?><p class="brd-hint" data-brd-why="not_locked"><?= __e('boards.hint.lock_to_start') ?></p><?php endif; ?>
            <?php if ($doneWhy === 'tasks_open'): ?><p class="brd-hint" data-brd-why="tasks_open"><?= $e(__n('boards.hint.tasks_open', $openTasks)) ?></p><?php endif; ?>
            <?php if ($lockWhy !== null): ?><p class="brd-hint" data-brd-why="<?= $e($lockWhy) ?>"><?= $e(boards_err_text($lockWhy)) ?></p><?php endif; ?>
            <?php if ($rights['manage'] && $locked): ?><p class="brd-hint"><?= __e('boards.hint.unlock_to_edit') ?></p><?php endif; ?>
            <?php if ($rights['assignee'] && !$rights['manage'] && $locked && ($pst === 'open' || $pst === 'in_progress')): ?>
                <p class="brd-hint" data-brd-why="assignee"><?= __e($tasks === [] ? 'boards.hint.assignee_no_tasks' : 'boards.hint.assignee_tasks') ?></p>
            <?php endif; ?>

            <?php if ($editing): ?>
            <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-form brd-edit" data-brd-form>
                <?= $hidden('point_edit', $pv) ?>
                <label class="full"><?= __e('boards.f.title') ?><input type="text" name="title" maxlength="<?= BOARDS_MAX['title'] ?>" required dir="auto" value="<?= $e($point['title']) ?>"></label>
                <label><?= __e('boards.f.assignee') ?>
                    <select name="assignee_id">
                        <option value=""><?= __e('boards.f.nobody') ?></option>
                        <?php foreach ($assignable as $u): ?><option value="<?= (int)$u['user_id'] ?>"<?= (int)($point['assignee_id'] ?? 0) === (int)$u['user_id'] ? ' selected' : '' ?>><?= $e($u['name']) ?> (<?= $e($u['username']) ?>)</option><?php endforeach; ?>
                        <?php if ($point['assignee_id'] !== null && !$assigneeOnBoard): ?><option value="<?= (int)$point['assignee_id'] ?>" selected><?= $e(boards_user_name($pdo, (int)$point['assignee_id'])) ?></option><?php endif; ?>
                    </select></label>
                <label><?= __e('boards.f.due') ?><input type="date" name="due_date" value="<?= $e($point['due_date'] ?? '') ?>"></label>
                <label><?= __e('boards.f.priority') ?>
                    <select name="priority">
                        <?php foreach (BOARDS_PRIORITIES as $p): ?><option value="<?= $p ?>"<?= (int)$point['priority'] === $p ? ' selected' : '' ?>><?= $e(boards_prio_label($p)) ?></option><?php endforeach; ?>
                    </select></label>
                <label><?= __e('boards.f.area') ?><input type="text" name="area" maxlength="<?= BOARDS_MAX['area'] ?>" list="brdAreas" dir="auto" value="<?= $e($point['area'] ?? '') ?>"></label>
                <label class="full"><?= __e('boards.f.detail') ?><textarea name="detail" rows="5" maxlength="<?= BOARDS_MAX['detail'] ?>" dir="auto"><?= $e($point['detail'] ?? '') ?></textarea></label>
                <div class="full pcm-toolbar">
                    <button type="submit" class="pill-btn pill-success"><?= __e('boards.act.save') ?></button>
                    <a class="pill-btn" href="<?= $e($pointUrl($pid)) ?>"><?= __e('boards.act.cancel') ?></a>
                </div>
            </form>
            <?php elseif ((string)($point['detail'] ?? '') !== ''): ?>
            <section class="brd-sec brd-notes" aria-labelledby="brdNotesTitle">
                <h3 id="brdNotesTitle"><?= __e('boards.f.detail') ?></h3>
                <p dir="auto"><?= nl2br($e($point['detail'])) ?></p>
            </section>
            <?php endif; ?>

            <section class="brd-sec" aria-labelledby="brdTasksTitle">
                <h3 id="brdTasksTitle"><?= __e('boards.detail.tasks') ?> <span class="pcm-chip" data-brd-tasks="<?= count($tasks) - $openTasks ?>/<?= count($tasks) ?>"><?= count($tasks) - $openTasks ?>/<?= count($tasks) ?></span></h3>
                <?php if ($tasks !== []): $tp = round((count($tasks) - $openTasks) * 100 / count($tasks), 2); ?>
                    <div class="brd-minibar" aria-hidden="true"><span data-cn="<?= WCC_CN ?>" data-css="width: <?= $tp ?>%"></span></div>
                    <ul class="brd-tasks">
                    <?php foreach ($tasks as $t): $tdone = $t['done_at'] !== null; ?>
                        <li class="brd-task<?= $tdone ? ' is-done' : '' ?>" data-task="<?= (int)$t['task_id'] ?>" data-done="<?= $tdone ? 1 : 0 ?>">
                            <?php if ($rights['work']): ?>
                                <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('task_toggle', $pv + ['task' => (int)$t['task_id'], 'done' => $tdone ? '0' : '1']) ?>
                                    <button type="submit" class="brd-tick" aria-pressed="<?= $tdone ? 'true' : 'false' ?>"
                                            aria-label="<?= __e($tdone ? 'boards.task.untick' : 'boards.task.tick', ['task' => $t['title']]) ?>"><?= $tdone ? '✓' : '' ?></button></form>
                            <?php else: ?><span class="brd-tick is-static" aria-hidden="true"><?= $tdone ? '✓' : '' ?></span><?php endif; ?>
                            <span class="brd-task-title" dir="auto"><?= $e($t['title']) ?></span>
                            <?php if ($tdone): ?><span class="brd-task-who"><?= $e((string)$t['done_by_name']) ?> · <?= $e($fmtDT((string)$t['done_at'])) ?></span><?php endif; ?>
                            <?php if ($rights['edit']): ?>
                                <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('task_remove', $pv + ['task' => (int)$t['task_id']]) ?>
                                    <button type="submit" class="brd-x" aria-label="<?= __e('boards.task.remove_aria', ['task' => $t['title']]) ?>">✕</button></form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php else: ?><p class="pcm-empty"><?= __e('boards.detail.no_tasks') ?></p><?php endif; ?>
                <?php if ($rights['edit']): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="brd-inline-add" data-brd-form><?= $hidden('task_add', $pv) ?>
                        <label class="sr-only" for="brdTaskNew"><?= __e('boards.task.new') ?></label>
                        <input type="text" id="brdTaskNew" name="title" maxlength="<?= BOARDS_MAX['task'] ?>" required dir="auto" placeholder="<?= __e('boards.task.new') ?>">
                        <button type="submit" class="pill-btn pill-sm"><?= __e('boards.act.add') ?></button></form>
                <?php endif; ?>
            </section>

            <section class="brd-sec" aria-labelledby="brdLinksTitle">
                <h3 id="brdLinksTitle"><?= __e('boards.detail.links') ?> <span class="pcm-chip"><?= count($links) ?></span></h3>
                <?php if ($links !== []): ?>
                <ul class="brd-links">
                    <?php foreach ($links as $l): ?>
                    <li data-link="<?= (int)$l['link_id'] ?>" data-link-type="<?= $e($l['type']) ?>">
                        <span class="brd-link-type"><?= $e(boards_link_type_label($l['type'])) ?></span>
                        <?php if (!$l['visible']): ?>
                            <span class="brd-mono"><?= $e($l['ref']) ?></span> <span class="pcm-chip"><?= __e('boards.link.no_access') ?></span>
                        <?php elseif ($l['gone']): ?>
                            <span class="brd-mono"><?= $e($l['ref']) ?></span> <span class="pcm-chip is-warn"><?= __e('boards.link.gone') ?></span>
                        <?php else: ?>
                            <?php if ($l['url'] !== null): ?><a href="<?= $e($l['url']) ?>" dir="auto"><?= $e($l['label']) ?></a><?php else: ?><span dir="auto"><?= $e($l['label']) ?></span><?php endif; ?>
                            <?php if ($l['state'] !== ''): ?> <span class="pcm-chip"><?= $e($l['state']) ?></span><?php endif; ?>
                        <?php endif; ?>
                        <?php if ($rights['manage'] || ($rights['link'] && $l['added_by'] === $self)): ?>
                            <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('link_remove', $pv + ['link' => $l['link_id']]) ?>
                                <button type="submit" class="brd-x" aria-label="<?= __e('boards.link.remove_aria') ?>">✕</button></form>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?><p class="pcm-empty"><?= __e('boards.detail.no_links') ?></p><?php endif; ?>
                <?php $linkTypes = array_values(array_filter(array_keys(BOARDS_LINK_TYPES), static fn(string $t): bool => boards_can_see_type($perms, $t)));
                if ($rights['link'] && $linkTypes !== []): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="brd-inline-add" data-brd-form><?= $hidden('link_add', $pv) ?>
                        <label class="sr-only" for="brdLinkType"><?= __e('boards.link.kind') ?></label>
                        <select id="brdLinkType" name="ref_type">
                            <?php foreach ($linkTypes as $t): ?><option value="<?= $e($t) ?>"><?= $e(boards_link_type_label($t)) ?></option><?php endforeach; ?>
                        </select>
                        <label class="sr-only" for="brdLinkRef"><?= __e('boards.link.ref') ?></label>
                        <input type="text" id="brdLinkRef" name="ref" maxlength="64" required placeholder="<?= __e('boards.link.ref_hint') ?>">
                        <button type="submit" class="pill-btn pill-sm"><?= __e('boards.act.link') ?></button></form>
                <?php endif; ?>
            </section>

            <section class="brd-sec" aria-labelledby="brdCommentsTitle">
                <h3 id="brdCommentsTitle"><?= __e('boards.detail.comments') ?> <span class="pcm-chip"><?= count($comments) ?></span></h3>
                <?php if ($comments !== []): ?>
                <ol class="brd-comments">
                    <?php foreach ($comments as $cm): ?>
                    <li data-comment="<?= (int)$cm['comment_id'] ?>"<?= (int)($cm['user_id'] ?? 0) === (int)($point['author_id'] ?? -1) ? ' class="is-author"' : '' ?>>
                        <span class="brd-c-who"><?= $e((string)($cm['who'] ?? '')) ?></span> <span class="brd-c-when"><?= $e($fmtDT((string)$cm['created_at'])) ?></span>
                        <p dir="auto"><?= nl2br($e($cm['body'])) ?></p>
                    </li>
                    <?php endforeach; ?>
                </ol>
                <?php else: ?><p class="pcm-empty"><?= __e('boards.detail.no_comments') ?></p><?php endif; ?>
                <?php if ($rights['comment']): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="brd-comment-form" data-brd-form><?= $hidden('comment_add', ['point' => $pid]) ?>
                        <label class="sr-only" for="brdCommentBody"><?= __e('boards.comment.new') ?></label>
                        <textarea id="brdCommentBody" name="body" rows="2" maxlength="<?= BOARDS_MAX['comment'] ?>" required dir="auto" placeholder="<?= __e('boards.comment.new') ?>"></textarea>
                        <button type="submit" class="pill-btn pill-info"><?= __e('boards.act.comment') ?></button></form>
                <?php endif; ?>
            </section>

            <?php if ($history !== []): ?>
            <section class="brd-sec" aria-labelledby="brdHistTitle">
                <h3 id="brdHistTitle"><?= __e('boards.detail.history') ?></h3>
                <ol class="brd-log">
                    <?php foreach ($history as $h): ?><li><span class="brd-c-when"><?= $e($fmtDT((string)$h['created_at'])) ?></span> <?= $e(boards_log_text($h)) ?></li><?php endforeach; ?>
                </ol>
            </section>
            <?php endif; ?>
        </aside>
        <?php endif; ?>
    </div>

    <section class="pcm-panel brd-panel" aria-labelledby="brdMembersTitle" id="brdMembers">
        <h2 id="brdMembersTitle"><?= __e('boards.members.title') ?> <span class="pcm-chip"><?= count($members) ?></span></h2>
        <ul class="brd-members">
            <?php foreach ($members as $m): ?>
            <li data-member="<?= $m['user_id'] ?>" data-role="<?= $e($m['role']) ?>">
                <span class="brd-m-name"><?= $e($m['name']) ?> <span class="brd-mono">(<?= $e($m['username']) ?>)</span></span>
                <span class="pcm-chip<?= $m['role'] === 'owner' ? ' is-info' : '' ?>"><?= $e(boards_role_label($m['role'])) ?></span>
                <?php if (!$m['can_open']): ?><span class="pcm-chip is-warn"><?= __e('boards.members.cannot_open') ?></span><?php endif; ?>
                <?php if ($m['open_points'] > 0): ?><span class="brd-count-n"><?= $e(__n('boards.members.open_points', $m['open_points'])) ?></span><?php endif; ?>
                <?php if ($acc['manage'] && $acc['open'] && $m['role'] !== 'owner'): ?>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('member_role', ['user_id' => $m['user_id'], 'role' => $m['role'] === 'member' ? 'viewer' : 'member']) ?>
                        <button type="submit" class="pill-btn pill-sm"><?= __e($m['role'] === 'member' ? 'boards.members.make_viewer' : 'boards.members.make_member') ?></button></form>
                    <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('member_remove', ['user_id' => $m['user_id']]) ?>
                        <button type="submit" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('boards.members.confirm_remove') ?>)"><?= __e('boards.members.remove') ?></button></form>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($acc['manage'] && $acc['open']):
            $onBoard = array_flip(array_map(static fn(array $m): int => $m['user_id'], $members));
            $cands = array_filter(boards_member_candidates($pdo), static fn(array $u): bool => !isset($onBoard[$u['user_id']])); ?>
            <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="brd-inline-add brd-member-add" data-brd-form><?= $hidden('member_add') ?>
                <label><?= __e('boards.members.person') ?>
                    <select name="user_id" required>
                        <option value=""><?= __e('boards.members.choose') ?></option>
                        <?php foreach ($cands as $u): ?><option value="<?= $u['user_id'] ?>"><?= $e($u['name']) ?> (<?= $e($u['username']) ?>)</option><?php endforeach; ?>
                    </select></label>
                <label><?= __e('boards.members.as') ?>
                    <select name="role">
                        <option value="member"><?= __e('boards.role.member') ?></option>
                        <option value="viewer"><?= __e('boards.role.viewer') ?></option>
                    </select></label>
                <button type="submit" class="pill-btn pill-success"><?= __e('boards.members.add') ?></button>
            </form>
            <p class="brd-hint"><?= __e('boards.members.hint') ?></p>
        <?php endif; ?>
    </section>

    <?php if ($acc['manage']): ?>
    <details class="pcm-panel brd-panel" id="brdSettings">
        <summary><h2><?= __e('boards.settings.title') ?></h2></summary>
        <?php if ($acc['open']): ?>
        <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-form" data-brd-form><?= $hidden('board_edit') ?>
            <label class="full"><?= __e('boards.f.name') ?><input type="text" name="name" maxlength="<?= BOARDS_MAX['name'] ?>" required dir="auto" value="<?= $e($board['name']) ?>"></label>
            <label class="full"><?= __e('boards.f.description') ?><textarea name="description" rows="2" maxlength="<?= BOARDS_MAX['description'] ?>" dir="auto"><?= $e($board['description'] ?? '') ?></textarea></label>
            <p class="full hint"><?= __e('boards.settings.code_fixed', ['code' => $board['code']]) ?></p>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('boards.act.save') ?></button></div>
        </form>
        <?php $memberOnly = array_filter($members, static fn(array $m): bool => $m['role'] === 'member' && $m['can_open']);
        if ($memberOnly !== []): ?>
        <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="brd-inline-add"><?= $hidden('handover') ?>
            <label><?= __e('boards.settings.handover') ?>
                <select name="user_id" required>
                    <option value=""><?= __e('boards.members.choose') ?></option>
                    <?php foreach ($memberOnly as $m): ?><option value="<?= $m['user_id'] ?>"><?= $e($m['name']) ?></option><?php endforeach; ?>
                </select></label>
            <button type="submit" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('boards.settings.confirm_handover') ?>)"><?= __e('boards.settings.handover_btn') ?></button>
        </form>
        <?php endif; endif; ?>
        <div class="pcm-toolbar brd-danger-zone">
            <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden($acc['open'] ? 'board_archive' : 'board_unarchive') ?>
                <?php if ($acc['open']): ?>
                <button type="submit" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('boards.settings.confirm_archive') ?>)"><?= __e('boards.settings.archive') ?></button>
                <?php else: ?>
                <button type="submit" class="pill-btn"><?= __e('boards.settings.unarchive') ?></button>
                <?php endif; ?></form>
            <?php if ($acc['admin'] || $counts['all'] === 0): ?>
            <form method="POST" action="/_boards/board.php?id=<?= $boardId ?>" class="pcm-inline-form"><?= $hidden('board_delete') ?>
                <button type="submit" class="pill-btn pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="return confirm(<?= __jsa('boards.settings.confirm_delete') ?>)"><?= __e('boards.settings.delete') ?></button></form>
            <?php endif; ?>
        </div>
    </details>
    <?php endif; ?>

    <?php $activity = boards_activity($pdo, $boardId, 12); if ($activity !== []): ?>
    <section class="pcm-panel brd-panel" aria-labelledby="brdActivityTitle">
        <h2 id="brdActivityTitle"><?= __e('boards.board.activity') ?></h2>
        <ol class="brd-log">
            <?php foreach ($activity as $h): ?><li><span class="brd-c-when"><?= $e($fmtDT((string)$h['created_at'])) ?></span> <?= $e(boards_log_text($h)) ?></li><?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
</main>
<script src="<?= htmlspecialchars(wcc_asset('/js/boards.js'), ENT_QUOTES, 'UTF-8') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
