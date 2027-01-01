<?php
/**
 * Inventory checks (OP-44): checks of MACHINES (the walk-round: found / missing) and of SPARE PARTS (blind stock
 * counts), each scoped to the plant, a workshop or a line and open for a time window; every check kept as history.
 * Reached from its Admin Panel tile. The rules are in inc/inventory_checks.php; this page shows them and posts
 * forms to them (PRG). js/inventory-checks.js does the item actions in place through api/inventory_check.php.
 *
 *   /_mgmt/inventory_checks.php                       open checks; the start form for managers
 *   ?check=N[&state=..][&q=..][&page=..]              one check: progress, its items and their actions, its report
 *   ?check=N&export=csv|xlsx                          the check as a file (managers)
 *   ?view=history                                     every check (managers)
 *   ?view=tolerances                                  each part's count tolerance (manage_inventory)
 *
 * Who gets in: a manage_inventory_checks holder always. Anyone else who holds tick_equipment_checks,
 * count_stock_checks or approve_stock_counts only while a check they can work on is open and inside its window;
 * when the window is over the page refuses them (403) and the check reads EXPIRED.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/inventory_checks.php';

$pdo   = get_wcc_db_connection();
$actor = (int)($_SESSION['user_id'] ?? 0);

/* the time lock: expiry runs first, then only a manager or someone with a live check of their kind gets in */
if (!invc_can_open_page($pdo)) {
    require_perm(INVC_PERM_MANAGE);
}
$isManager  = can(INVC_PERM_MANAGE);
$canTick    = can(INVC_PERM_TICK);
$canCount   = can(INVC_PERM_COUNT);
$canApprove = can(INVC_PERM_APPROVE);
$canTol     = can(INVC_PERM_TOLERANCE);

/* ------------------------------------------------------------------------------------------------ writes (PRG) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    /* the view the form was posted from, carried as ret_* fields and rebuilt from numbers and whitelisted words */
    $ret = ['check' => $_POST['ret_check'] ?? null, 'view' => $_POST['ret_view'] ?? null, 'state' => $_POST['ret_state'] ?? null,
            'page' => $_POST['ret_page'] ?? null, 'per' => $_POST['ret_per'] ?? null];
    $back = invc_return_url($ret);
    $r = invc_dispatch($pdo, $actor, $action, $_POST);
    if (!empty($r['ok'])) {
        $msg = invc_done_message($action, $r);
        $_SESSION['invc_notice'] = ['ok', $msg];
        if ($action === 'start') { $back = invc_return_url(['check' => (int)$r['check_id']]); }
        if ($action === 'count' && isset($r['item']['item_id'])) { $back = invc_return_url($ret, (int)$r['item']['item_id']); }
    } else {
        $_SESSION['invc_notice'] = ['err', (string)($r['error'] ?? __('invc.err.failed'))];
        /* a refused start keeps what was chosen, so the person corrects one thing instead of starting over (OP-39) */
        if ($action === 'start') {
            $_SESSION['invc_start_form'] = ['kind' => (string)($_POST['kind'] ?? ''), 'scope' => (string)($_POST['scope'] ?? ''),
                                            'ends_at' => (string)($_POST['ends_at'] ?? ''), 'note' => mb_substr((string)($_POST['note'] ?? ''), 0, 255)];
        }
    }
    header('Location: ' . $back);
    exit;
}
$notice = $_SESSION['invc_notice'] ?? null;
$startForm = is_array($_SESSION['invc_start_form'] ?? null) ? $_SESSION['invc_start_form'] : [];
unset($_SESSION['invc_start_form']);
unset($_SESSION['invc_notice']);

$h  = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$dt = static fn(mixed $s): string => ($s === null || $s === '') ? '—' : wcc_date('j M Y H:i', (int)strtotime((string)$s));
$stateChip = ['pending' => '', 'found' => ' is-ok', 'missing' => ' is-err', 'counted' => ' is-ok', 'awaiting_approval' => ' is-warn', 'approved' => ' is-info'];
$statusChip = ['open' => ' is-info', 'closed' => ' is-ok', 'expired' => ' is-err', 'aborted' => ' is-warn'];

/* ------------------------------------------------------------------------------------------------ what to show */
$checkId = isset($_GET['check']) && ctype_digit((string)$_GET['check']) ? (int)$_GET['check'] : 0;
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'open';
if (!in_array($view, ['open', 'history', 'tolerances'], true)) { $view = 'open'; }
if ($view === 'history' && !$isManager) { require_perm(INVC_PERM_MANAGE); }
if ($view === 'tolerances' && !$canTol) { require_perm(INVC_PERM_TOLERANCE); }

$check = null;
if ($checkId > 0) {
    $check = invc_get($pdo, $checkId);
    if ($check === null) {
        $_SESSION['invc_notice'] = ['err', __('invc.err.no_check')];
        header('Location: ' . INVC_PAGE);
        exit;
    }
    if (!invc_can_view($check)) { require_perm(INVC_PERM_MANAGE); }
    $exp = is_string($_GET['export'] ?? null) ? $_GET['export'] : '';
    if ($exp !== '') {
        if (!$isManager) { require_perm(INVC_PERM_MANAGE); }
        $rows = invc_export_rows($pdo, $checkId);
        $name = 'inventory-check-' . $checkId . '-' . date('Ymd');
        if ($exp === 'xlsx') {
            require_once __DIR__ . '/../inc/xlsx.php';
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
            echo wcc_xlsx_write($rows, 'Check ' . $checkId);
        } else {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '.csv"');
            echo invc_csv($rows);
        }
        exit;
    }
}

$revealed = isset($_GET['revealed']) && ctype_digit((string)$_GET['revealed']) ? (int)$_GET['revealed'] : 0;
$csrf = $h(wcc_csrf_token());
/* every form carries the token and the view it was posted from (ret_*), which the POST branch above rebuilds */
$retFields = '';
foreach (['check', 'view', 'state', 'page', 'per'] as $__k) {
    if (is_string($_GET[$__k] ?? null) && $_GET[$__k] !== '') {
        $retFields .= '<input type="hidden" name="ret_' . $__k . '" value="' . $h($_GET[$__k]) . '">';
    }
}
$hidden = static function (array $fields) use ($csrf, $retFields, $h): string {
    $out = '<input type="hidden" name="csrf" value="' . $csrf . '">' . $retFields;
    foreach ($fields as $k => $v) { $out .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">'; }
    return $out;
};

$openChecks = invc_visible_open_checks($pdo);
$until = invc_access_until($pdo);
$dbNow = $pdo->query("SELECT DATE_FORMAT(NOW() + INTERVAL 8 HOUR, '%Y-%m-%dT%H:%i') AS def,
                             DATE_FORMAT(NOW() + INTERVAL " . INVC_WINDOW_MIN_MINUTES . " MINUTE, '%Y-%m-%dT%H:%i') AS min,
                             DATE_FORMAT(NOW() + INTERVAL " . INVC_WINDOW_MAX_DAYS . " DAY, '%Y-%m-%dT%H:%i') AS max")->fetch(PDO::FETCH_ASSOC) ?: [];

$page_title = __('invc.page.title');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/inventory-checks.css')];
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
?>
<main class="dashboard-container pcm-wrap pcm-wide invc-wrap">
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('invc.page.title') ?></h1>
            <p><?= __e('invc.page.intro') ?></p>
        </div>
        <?php if (wcc_admin_panel_opens()): ?><a class="pill-btn" href="/_mgmt/admin_panel.php">← <?= __e('settings.return_admin') ?></a><?php endif; ?>
    </header>

    <?php if ($notice): ?>
        <div class="pcm-notice <?= $notice[0] === 'ok' ? 'is-ok' : 'is-err' ?>" role="status" data-invc-flash><?= $h($notice[1]) ?></div>
    <?php endif; ?>
    <?php if ($until !== null): ?>
        <div class="pcm-notice is-ok invc-until" role="status"><?= __e('invc.page.access_until', ['at' => $dt($until)]) ?></div>
    <?php endif; ?>

    <nav class="wcc-tabs" aria-label="<?= __e('invc.page.title') ?>">
        <a class="wcc-tab<?= $checkId === 0 && $view === 'open' ? ' active' : '' ?>" href="<?= INVC_PAGE ?>"><?= __e('invc.tab.open') ?> <span class="pcm-chip"><?= count($openChecks) ?></span></a>
        <?php if ($check !== null): ?>
            <a class="wcc-tab active" href="<?= INVC_PAGE ?>?check=<?= (int)$checkId ?>" aria-current="page"><?= __e('invc.tab.check', ['id' => $checkId]) ?></a>
        <?php endif; ?>
        <?php if ($isManager): ?>
            <a class="wcc-tab<?= $checkId === 0 && $view === 'history' ? ' active' : '' ?>" href="<?= INVC_PAGE ?>?view=history"><?= __e('invc.tab.history') ?></a>
        <?php endif; ?>
        <?php if ($canTol): ?>
            <a class="wcc-tab<?= $checkId === 0 && $view === 'tolerances' ? ' active' : '' ?>" href="<?= INVC_PAGE ?>?view=tolerances"><?= __e('invc.tab.tolerances') ?></a>
        <?php endif; ?>
    </nav>

<?php if ($check !== null):
    /* ============================================================================================ one check */
    $sum = invc_summary($pdo, $checkId);
    $live = (int)$check['live'] === 1;
    $isMachines = (string)$check['kind'] === 'machines';
    $pg = wcc_page_params(50);
    $stateF = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    if ($stateF !== 'done' && !in_array($stateF, INVC_ITEM_STATES, true)) { $stateF = ''; }
    $items = invc_items($pdo, $checkId, $stateF, $pg['q'], wcc_limit_clause($pg));
    $status = (string)$check['status'];
?>
    <section class="pcm-panel" aria-labelledby="invcCheckHead">
        <h2 id="invcCheckHead">
            <?= __e('invc.check.title', ['id' => $checkId]) ?> · <?= $h(invc_kind_text($check)) ?> · <?= $h(invc_scope_text($check)) ?>
            <span class="pcm-chip<?= $statusChip[$status] ?? '' ?>"><?= __e('invc.status.' . $status) ?></span>
        </h2>
        <dl class="pcm-facts">
            <dt><?= __e('invc.check.started') ?></dt><dd><?= $h($dt($check['started_at'])) ?> · <?= $h($check['started_by_name'] ?? '—') ?></dd>
            <dt><?= __e('invc.check.window_end') ?></dt><dd><?= $h($dt($check['ends_at'])) ?></dd>
            <?php if ($status !== 'open'): ?>
                <dt><?= __e('invc.check.ended') ?></dt><dd><?= $h($dt($check['ended_at'])) ?> · <?= $status === 'expired' ? __e('invc.check.ended_by_window') : $h($check['ended_by_name'] ?? '—') ?></dd>
            <?php endif; ?>
            <?php if (!empty($check['note'])): ?><dt><?= __e('invc.check.note') ?></dt><dd><?= $h($check['note']) ?></dd><?php endif; ?>
        </dl>
        <p class="invc-progress" aria-live="polite">
            <span class="pcm-chip"><?= __e('invc.sum.total') ?> <b data-invc-sum="total"><?= (int)$sum['total'] ?></b></span>
            <span class="pcm-chip is-ok"><?= __e('invc.sum.checked') ?> <b data-invc-sum="done"><?= (int)$sum['done'] ?></b></span>
            <span class="pcm-chip<?= $sum['left'] > 0 ? ' is-warn' : '' ?>"><?= __e('invc.sum.left') ?> <b data-invc-sum="left"><?= (int)$sum['left'] ?></b></span>
            <?php if ($isMachines): ?>
                <span class="pcm-chip is-err"><?= __e('invc.sum.missing') ?> <b data-invc-sum="missing"><?= (int)$sum['missing'] ?></b></span>
            <?php else: ?>
                <span class="pcm-chip is-warn"><?= __e('invc.sum.waiting') ?> <b data-invc-sum="awaiting_approval"><?= (int)$sum['awaiting_approval'] ?></b></span>
                <span class="pcm-chip is-info"><?= __e('invc.sum.adjusted') ?> <b data-invc-sum="approved"><?= (int)$sum['approved'] ?></b></span>
            <?php endif; ?>
        </p>
        <?php if (in_array($status, ['expired', 'aborted'], true)): ?>
            <div class="pcm-notice is-err" role="status">
                <?= __e('invc.check.reported_as_is_' . $status . '_' . ($isMachines ? 'machines' : 'parts'), ['n' => (int)$sum['left'], 'missing' => (int)$sum['missing'], 'waiting' => (int)$sum['awaiting_approval']]) ?>
                <?php if ($sum['left'] > 0): ?> <a href="<?= INVC_PAGE ?>?check=<?= (int)$checkId ?>&amp;state=pending"><?= __e('invc.check.show_not_checked') ?></a><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($isManager): ?>
        <div class="pcm-toolbar invc-manage">
            <?php if ($live): ?>
                <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form">
                    <?= $hidden(['action' => 'close', 'check_id' => $checkId]) ?>
                    <button type="submit" class="pill-btn pill-success"<?= $sum['left'] > 0 || $sum['awaiting_approval'] > 0 ? ' title="' . __e('invc.check.close_blocked') . '"' : '' ?>>✅ <?= __e('invc.check.close') ?></button>
                </form>
                <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-extend">
                    <?= $hidden(['action' => 'extend', 'check_id' => $checkId]) ?>
                    <label><?= __e('invc.check.extend_to') ?>
                        <input type="datetime-local" name="ends_at" required min="<?= $h($dbNow['min'] ?? '') ?>" max="<?= $h($dbNow['max'] ?? '') ?>" value="<?= $h(str_replace(' ', 'T', substr((string)$check['ends_at'], 0, 16))) ?>"></label>
                    <button type="submit" class="pill-btn pill-sm"><?= __e('invc.check.extend') ?></button>
                </form>
                <details class="invc-abort">
                    <summary class="pill-btn pill-danger pill-sm"><?= __e('invc.check.abort') ?></summary>
                    <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-form">
                        <?= $hidden(['action' => 'abort', 'check_id' => $checkId]) ?>
                        <p class="pcm-empty full"><?= __e('invc.check.abort_help') ?></p>
                        <label><?= __e('invc.check.password') ?>
                            <input type="password" name="password" required autocomplete="current-password"></label>
                        <div class="full"><button type="submit" class="pill-btn pill-danger"><?= __e('invc.check.abort_confirm') ?></button></div>
                    </form>
                </details>
            <?php endif; ?>
            <span class="grow"></span>
            <a class="pill-btn pill-sm" href="<?= INVC_PAGE ?>?check=<?= (int)$checkId ?>&amp;export=csv">⬇ CSV</a>
            <a class="pill-btn pill-sm" href="<?= INVC_PAGE ?>?check=<?= (int)$checkId ?>&amp;export=xlsx">⬇ XLSX</a>
        </div>
        <?php endif; ?>
    </section>

    <section class="pcm-panel" aria-labelledby="invcItemsHead">
        <h2 id="invcItemsHead"><?= __e($isMachines ? 'invc.items.machines' : 'invc.items.parts') ?> <span class="pcm-chip"><?= (int)$items['total'] ?></span></h2>
        <?php if (!$isMachines && $live && $canCount): ?><p class="pcm-empty"><?= __e('invc.items.blind_hint') ?></p><?php endif; ?>
        <form method="GET" action="<?= INVC_PAGE ?>" class="pcm-toolbar">
            <input type="hidden" name="check" value="<?= (int)$checkId ?>">
            <select name="state" aria-label="<?= __e('invc.col.state') ?>">
                <option value=""><?= __e('invc.filter.all') ?></option>
                <option value="pending"<?= $stateF === 'pending' ? ' selected' : '' ?>><?= __e('invc.filter.pending') ?></option>
                <option value="done"<?= $stateF === 'done' ? ' selected' : '' ?>><?= __e('invc.filter.done') ?></option>
                <?php foreach ($isMachines ? ['found', 'missing'] : ['counted', 'awaiting_approval', 'approved'] as $s): ?>
                    <option value="<?= $s ?>"<?= $stateF === $s ? ' selected' : '' ?>><?= __e('invc.state.' . $s) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="search" name="q" value="<?= $h($pg['q']) ?>" placeholder="<?= __e('invc.filter.search') ?>" aria-label="<?= __e('invc.filter.search') ?>">
            <button type="submit" class="pill-btn pill-sm"><?= __e('invc.filter.apply') ?></button>
        </form>
        <?php if ($items['rows'] === []): ?>
            <p class="pcm-empty"><?= __e('invc.items.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack invc-items" data-invc-check="<?= (int)$checkId ?>">
            <thead><tr>
                <th><?= __e($isMachines ? 'invc.col.machine' : 'invc.col.part') ?></th>
                <th><?= __e('invc.col.state') ?></th>
                <?php if (!$isMachines): ?><th><?= __e('invc.col.result') ?></th><?php endif; ?>
                <th><?= __e('invc.col.record') ?></th>
                <?php if ($live): ?><th><?= __e('invc.col.actions') ?></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($items['rows'] as $i):
                $st = (string)$i['state'];
                $self = $i['done_by'] !== null && (int)$i['done_by'] === $actor;
                $key = $isMachines ? ['equip_id' => (int)$i['equip_id']] : ['part_id' => (int)$i['part_id']];
            ?>
                <tr class="invc-row" id="invc-item-<?= (int)$i['item_id'] ?>" data-state="<?= $h($st) ?>"<?= $self ? ' data-self="1"' : '' ?>>
                    <td data-label="<?= __e($isMachines ? 'invc.col.machine' : 'invc.col.part') ?>">
                        <strong><?= $h($i['label']) ?></strong>
                        <?php if ((string)$i['location'] !== ''): ?><br><span class="pcm-empty"><?= $h($i['location']) ?></span><?php endif; ?>
                    </td>
                    <td data-label="<?= __e('invc.col.state') ?>"><span class="pcm-chip<?= $stateChip[$st] ?? '' ?>" data-invc-chip><?= __e('invc.state.' . $st) ?></span></td>
                    <?php if (!$isMachines): ?>
                    <td data-label="<?= __e('invc.col.result') ?>" data-invc-result>
                        <?php if ($st !== 'pending'): $ok = (int)$i['within_tolerance'] === 1; ?>
                            <div class="invc-result <?= $ok ? 'is-ok' : 'is-bad' ?><?= $revealed === (int)$i['item_id'] ? ' invc-pulse' : '' ?>">
                                <span><?= __e('invc.result.expected') ?> <b><?= (int)$i['expected_qty'] ?></b></span>
                                <span><?= __e('invc.result.counted') ?> <b><?= (int)$i['counted_qty'] ?></b></span>
                                <span><?= __e('invc.result.difference') ?> <b><?= ((int)$i['difference'] > 0 ? '+' : '') . (int)$i['difference'] ?></b></span>
                                <span><?= __e('invc.result.tolerance', ['pct' => rtrim(rtrim(number_format((float)$i['tolerance_pct'], 2, '.', ''), '0'), '.')]) ?></span>
                            </div>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td data-label="<?= __e('invc.col.record') ?>" data-invc-record>
                        <?php if ($i['done_by'] !== null): ?>
                            <span><?= $h($i['done_by_name'] ?? '') ?> · <?= $h($dt($i['done_at'])) ?></span>
                        <?php endif; ?>
                        <?php if ($st === 'missing'): ?>
                            <br><span class="pcm-chip is-err"><?= __e('invc.record.ticket', ['ticket' => (string)$i['ticket_id']]) ?></span>
                            <br><span class="pcm-empty"><?= $h($i['missing_comment'] ?? '') ?></span>
                        <?php endif; ?>
                        <?php if ($st === 'approved'): ?>
                            <br><span><?= __e('invc.record.approved', ['name' => (string)($i['approved_by_name'] ?? ''), 'at' => $dt($i['approved_at'])]) ?></span>
                            <?php if ($i['ledger_id'] !== null): ?><br><span class="pcm-empty"><?= __e('invc.record.ledger', ['id' => (int)$i['ledger_id']]) ?></span><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <?php if ($live): ?>
                    <td class="pcm-row-actions" data-label="<?= __e('invc.col.actions') ?>">
                        <?php if ($isMachines && $canTick): ?>
                            <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-when-pending invc-when-missing" data-invc-ajax>
                                <?= $hidden(['action' => 'found', 'check_id' => $checkId] + $key) ?>
                                <button type="submit" class="pill-btn pill-sm pill-success">✔ <?= __e('invc.act.found') ?></button>
                            </form>
                            <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-when-found" data-invc-ajax>
                                <?= $hidden(['action' => 'undo', 'check_id' => $checkId] + $key) ?>
                                <button type="submit" class="pill-btn pill-sm">↺ <?= __e('invc.act.undo') ?></button>
                            </form>
                            <details class="invc-missing invc-when-pending invc-when-found">
                                <summary class="pill-btn pill-sm pill-danger"><?= __e('invc.act.missing') ?></summary>
                                <form method="POST" action="<?= INVC_PAGE ?>" class="invc-missing-form" data-invc-ajax>
                                    <?= $hidden(['action' => 'missing', 'check_id' => $checkId] + $key) ?>
                                    <label><?= __e('invc.act.missing_comment') ?>
                                        <textarea name="comment" rows="2" required minlength="<?= INVC_COMMENT_MIN ?>" maxlength="<?= INVC_COMMENT_MAX ?>"></textarea></label>
                                    <button type="submit" class="pill-btn pill-sm pill-danger"><?= __e('invc.act.missing_confirm') ?></button>
                                </form>
                            </details>
                        <?php elseif (!$isMachines): ?>
                            <?php if ($canCount): ?>
                            <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-when-pending invc-count" data-invc-ajax>
                                <?= $hidden(['action' => 'count', 'check_id' => $checkId] + $key) ?>
                                <input type="number" name="counted" min="0" step="1" required inputmode="numeric" aria-label="<?= __e('invc.act.counted_qty', ['part' => (string)$i['label']]) ?>">
                                <button type="submit" class="pill-btn pill-sm pill-success"><?= __e('invc.act.count') ?></button>
                            </form>
                            <?php endif; ?>
                            <?php if ($canApprove): ?>
                            <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-when-awaiting invc-decide" data-invc-ajax>
                                <?= $hidden(['action' => 'approve', 'check_id' => $checkId] + $key) ?>
                                <button type="submit" class="pill-btn pill-sm pill-warning"><?= __e('invc.act.approve') ?></button>
                            </form>
                            <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-when-awaiting invc-decide" data-invc-ajax>
                                <?= $hidden(['action' => 'recount', 'check_id' => $checkId] + $key) ?>
                                <button type="submit" class="pill-btn pill-sm"><?= __e('invc.act.recount') ?></button>
                            </form>
                            <span class="pcm-empty invc-self-note"><?= __e('invc.act.needs_other_approver') ?></span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?= wcc_pager_html($pg, (int)$items['total'], 'items') ?>
        <?php endif; ?>
    </section>

<?php elseif ($view === 'history'):
    /* ============================================================================================ history */
    $pg = wcc_page_params(25);
    $fStatus = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
    $fKind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '';
    $hist = invc_history($pdo, $pg, $fStatus, $fKind);
?>
    <section class="pcm-panel" aria-labelledby="invcHistHead">
        <h2 id="invcHistHead"><?= __e('invc.history.title') ?> <span class="pcm-chip"><?= (int)$hist['total'] ?></span></h2>
        <form method="GET" action="<?= INVC_PAGE ?>" class="pcm-toolbar">
            <input type="hidden" name="view" value="history">
            <select name="status" aria-label="<?= __e('invc.col.status') ?>">
                <option value=""><?= __e('invc.filter.all') ?></option>
                <?php foreach (INVC_STATUSES as $s): ?><option value="<?= $s ?>"<?= $fStatus === $s ? ' selected' : '' ?>><?= __e('invc.status.' . $s) ?></option><?php endforeach; ?>
            </select>
            <select name="kind" aria-label="<?= __e('invc.col.kind') ?>">
                <option value=""><?= __e('invc.filter.all') ?></option>
                <?php foreach (INVC_KINDS as $k): ?><option value="<?= $k ?>"<?= $fKind === $k ? ' selected' : '' ?>><?= __e('invc.kind.' . $k) ?></option><?php endforeach; ?>
            </select>
            <input type="search" name="q" value="<?= $h($pg['q']) ?>" placeholder="<?= __e('invc.filter.search_checks') ?>" aria-label="<?= __e('invc.filter.search_checks') ?>">
            <button type="submit" class="pill-btn pill-sm"><?= __e('invc.filter.apply') ?></button>
        </form>
        <?php if ($hist['rows'] === []): ?>
            <p class="pcm-empty"><?= __e('invc.history.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack">
            <thead><tr>
                <th><?= __e('invc.col.check') ?></th><th><?= __e('invc.col.status') ?></th><th><?= __e('invc.col.started') ?></th>
                <th><?= __e('invc.col.window_end') ?></th><th><?= __e('invc.col.ended') ?></th><th><?= __e('invc.col.result') ?></th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($hist['rows'] as $c): $s = (string)$c['status']; ?>
                <tr>
                    <td data-label="<?= __e('invc.col.check') ?>"><a href="<?= INVC_PAGE ?>?check=<?= (int)$c['check_id'] ?>"><strong>#<?= (int)$c['check_id'] ?></strong></a> <?= $h(invc_kind_text($c)) ?><br><span class="pcm-empty"><?= $h(invc_scope_text($c)) ?></span></td>
                    <td data-label="<?= __e('invc.col.status') ?>"><span class="pcm-chip<?= $statusChip[$s] ?? '' ?>"><?= __e('invc.status.' . $s) ?></span></td>
                    <td data-label="<?= __e('invc.col.started') ?>"><?= $h($dt($c['started_at'])) ?><br><span class="pcm-empty"><?= $h($c['started_by_name'] ?? '—') ?></span></td>
                    <td data-label="<?= __e('invc.col.window_end') ?>"><?= $h($dt($c['ends_at'])) ?></td>
                    <td data-label="<?= __e('invc.col.ended') ?>"><?= $h($dt($c['ended_at'])) ?><?php if ($s !== 'open'): ?><br><span class="pcm-empty"><?= $s === 'expired' ? __e('invc.check.ended_by_window') : $h($c['ended_by_name'] ?? '—') ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('invc.col.result') ?>">
                        <?= __e('invc.history.line', ['done' => (int)$c['n_total'] - (int)$c['n_left'], 'total' => (int)$c['n_total']]) ?>
                        <?php if ((int)$c['n_left'] > 0 && $s !== 'open'): ?><br><span class="pcm-chip is-err"><?= $h(__n('invc.history.not_checked', (int)$c['n_left'])) ?></span><?php endif; ?>
                        <?php if ((int)$c['n_missing'] > 0): ?><br><span class="pcm-chip is-err"><?= $h(__n('invc.history.missing', (int)$c['n_missing'])) ?></span><?php endif; ?>
                        <?php if ((int)$c['n_waiting'] > 0): ?><br><span class="pcm-chip is-warn"><?= $h(__n('invc.history.waiting', (int)$c['n_waiting'])) ?></span><?php endif; ?>
                        <?php if ((int)$c['n_adjusted'] > 0): ?><br><span class="pcm-chip is-info"><?= $h(__n('invc.history.adjusted', (int)$c['n_adjusted'])) ?></span><?php endif; ?>
                    </td>
                    <td class="pcm-row-actions">
                        <a class="pill-btn pill-sm" href="<?= INVC_PAGE ?>?check=<?= (int)$c['check_id'] ?>"><?= __e('invc.history.report') ?></a>
                        <a class="pill-btn pill-sm" href="<?= INVC_PAGE ?>?check=<?= (int)$c['check_id'] ?>&amp;export=csv">CSV</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?= wcc_pager_html($pg, (int)$hist['total'], 'checks') ?>
        <?php endif; ?>
    </section>

<?php elseif ($view === 'tolerances'):
    /* ============================================================================================ tolerances */
    $pg = wcc_page_params(50);
    $where = ' WHERE p.deleted_at IS NULL';
    $args = [];
    if ($pg['q'] !== '') {
        $like = '%' . addcslashes($pg['q'], '%_\\') . '%';
        $where .= ' AND (p.part_name LIKE ? OR p.internal_code LIKE ?)';
        array_push($args, $like, $like);
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM inventory_parts p' . $where);
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    /* no stock figure on this page: it is open during a count, and the count is blind */
    $st = $pdo->prepare("SELECT p.part_id, p.part_name, p.internal_code, p.count_tolerance_pct,
                                EXISTS(SELECT 1 FROM inventory_check_items i JOIN inventory_checks c ON c.check_id = i.check_id
                                        WHERE c.status = 'open' AND i.part_id = p.part_id) AS in_check
                           FROM inventory_parts p" . $where . ' ORDER BY p.part_name, p.part_id' . wcc_limit_clause($pg));
    $st->execute($args);
    $parts = $st->fetchAll(PDO::FETCH_ASSOC);
?>
    <section class="pcm-panel" aria-labelledby="invcTolHead">
        <h2 id="invcTolHead"><?= __e('invc.tol.title') ?> <span class="pcm-chip"><?= $total ?></span></h2>
        <p class="pcm-empty"><?= __e('invc.tol.intro') ?></p>
        <form method="GET" action="<?= INVC_PAGE ?>" class="pcm-toolbar">
            <input type="hidden" name="view" value="tolerances">
            <input type="search" name="q" value="<?= $h($pg['q']) ?>" placeholder="<?= __e('invc.filter.search_parts') ?>" aria-label="<?= __e('invc.filter.search_parts') ?>">
            <button type="submit" class="pill-btn pill-sm"><?= __e('invc.filter.apply') ?></button>
        </form>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack">
            <thead><tr><th><?= __e('invc.col.part') ?></th><th><?= __e('invc.col.tolerance') ?></th></tr></thead>
            <tbody>
            <?php foreach ($parts as $p): ?>
                <tr>
                    <td data-label="<?= __e('invc.col.part') ?>"><strong><?= $h($p['part_name']) ?></strong><br><span class="pcm-empty"><?= $h($p['internal_code']) ?></span></td>
                    <td data-label="<?= __e('invc.col.tolerance') ?>">
                        <?php if ((int)$p['in_check'] === 1): ?>
                            <span><?= $h(rtrim(rtrim(number_format((float)$p['count_tolerance_pct'], 2, '.', ''), '0'), '.')) ?> %</span>
                            <span class="pcm-chip is-warn"><?= __e('invc.tol.locked') ?></span>
                        <?php else: ?>
                        <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-inline-form invc-tol-form">
                            <?= $hidden(['action' => 'tolerance', 'part_id' => (int)$p['part_id']]) ?>
                            <input type="number" name="tolerance_pct" min="0" max="100" step="0.01" required value="<?= $h(rtrim(rtrim(number_format((float)$p['count_tolerance_pct'], 2, '.', ''), '0'), '.')) ?>" aria-label="<?= __e('invc.tol.input', ['part' => (string)$p['part_name']]) ?>"> %
                            <button type="submit" class="pill-btn pill-sm"><?= __e('invc.tol.save') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?= wcc_pager_html($pg, $total, 'parts') ?>
    </section>

<?php else:
    /* ============================================================================================ open checks */
?>
    <?php if ($isManager):
        $scopes = invc_scope_options($pdo); ?>
    <section class="pcm-panel" aria-labelledby="invcStartHead">
        <h2 id="invcStartHead"><?= __e('invc.start.title') ?></h2>
        <form method="POST" action="<?= INVC_PAGE ?>" class="pcm-form">
            <?= $hidden(['action' => 'start']) ?>
            <label><?= __e('invc.start.kind') ?>
                <select name="kind" required>
                    <option value="machines"><?= __e('invc.kind.machines') ?></option>
                    <option value="parts"<?= ($startForm['kind'] ?? '') === 'parts' ? ' selected' : '' ?>><?= __e('invc.kind.parts') ?></option>
                </select>
                <span class="hint"><?= __e('invc.start.kind_hint') ?></span></label>
            <label><?= __e('invc.start.scope') ?>
                <select name="scope" required>
                    <option value="plant"><?= __e('invc.scope.plant') ?></option>
                    <?php foreach ($scopes as $w): ?>
                        <optgroup label="<?= $h($w['name']) ?>">
                            <option value="workshop:<?= (int)$w['workshop_id'] ?>"<?= ($startForm['scope'] ?? '') === 'workshop:' . (int)$w['workshop_id'] ? ' selected' : '' ?>><?= __e('invc.scope.workshop', ['name' => $w['name']]) ?></option>
                            <?php foreach ($w['lines'] as $l): ?>
                                <option value="line:<?= (int)$l['line_id'] ?>"<?= ($startForm['scope'] ?? '') === 'line:' . (int)$l['line_id'] ? ' selected' : '' ?>><?= __e('invc.scope.line', ['workshop' => $w['name'], 'name' => $l['name']]) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <span class="hint"><?= __e('invc.start.scope_hint') ?></span></label>
            <label><?= __e('invc.start.ends_at') ?>
                <input type="datetime-local" name="ends_at" required min="<?= $h($dbNow['min'] ?? '') ?>" max="<?= $h($dbNow['max'] ?? '') ?>" value="<?= $h(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', (string)($startForm['ends_at'] ?? '')) ? (string)$startForm['ends_at'] : ($dbNow['def'] ?? '')) ?>">
                <span class="hint"><?= __e('invc.start.ends_hint', ['min' => INVC_WINDOW_MIN_MINUTES, 'days' => INVC_WINDOW_MAX_DAYS]) ?></span></label>
            <label><?= __e('invc.start.note') ?>
                <input type="text" name="note" maxlength="255" value="<?= $h((string)($startForm['note'] ?? '')) ?>"></label>
            <div class="full pcm-toolbar">
                <button type="submit" class="pill-btn pill-success">🔍 <?= __e('invc.start.submit') ?></button>
                <span class="pcm-empty grow"><?= __e('invc.start.notify_hint') ?></span>
            </div>
        </form>
    </section>
    <?php endif; ?>

    <section class="pcm-panel" aria-labelledby="invcOpenHead">
        <h2 id="invcOpenHead"><?= __e('invc.open.title') ?> <span class="pcm-chip"><?= count($openChecks) ?></span></h2>
        <?php if ($openChecks === []): ?>
            <p class="pcm-empty"><?= __e('invc.open.none') ?></p>
        <?php else: ?>
        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack">
            <thead><tr><th><?= __e('invc.col.check') ?></th><th><?= __e('invc.col.progress') ?></th><th><?= __e('invc.col.window_end') ?></th><th><?= __e('invc.col.started') ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($openChecks as $c): $s = invc_summary($pdo, (int)$c['check_id']); ?>
                <tr>
                    <td data-label="<?= __e('invc.col.check') ?>"><strong>#<?= (int)$c['check_id'] ?></strong> <?= $h(invc_kind_text($c)) ?><br><span class="pcm-empty"><?= $h(invc_scope_text($c)) ?></span></td>
                    <td data-label="<?= __e('invc.col.progress') ?>"><?= __e('invc.history.line', ['done' => (int)$s['done'], 'total' => (int)$s['total']]) ?>
                        <?php if ($s['missing'] > 0): ?> <span class="pcm-chip is-err"><?= $h(__n('invc.history.missing', (int)$s['missing'])) ?></span><?php endif; ?>
                        <?php if ($s['awaiting_approval'] > 0): ?> <span class="pcm-chip is-warn"><?= $h(__n('invc.history.waiting', (int)$s['awaiting_approval'])) ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('invc.col.window_end') ?>"><?= $h($dt($c['ends_at'])) ?></td>
                    <td data-label="<?= __e('invc.col.started') ?>"><?= $h($dt($c['started_at'])) ?><br><span class="pcm-empty"><?= $h($c['started_by_name'] ?? '—') ?></span></td>
                    <td class="pcm-row-actions"><a class="pill-btn pill-sm pill-info" href="<?= INVC_PAGE ?>?check=<?= (int)$c['check_id'] ?>&amp;state=pending"><?= __e('invc.open.work') ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
</main>
<script src="<?= wcc_asset('/js/inventory-checks.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
