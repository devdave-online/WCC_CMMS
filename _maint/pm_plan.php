<?php
/**
 * The yearly maintenance plan (OP-105): the PM calendar's year view. One page for everybody who may see the calendar
 * (view_work_orders); whoever holds manage_pm changes the plan right here, the others see the same page without the buttons.
 *
 *   ?year=              the year, by machine and month, with filters; &export=xlsx the same as an Excel file, &print=a3|a4 to print
 *   ?view=make          make the plan of a year: the numbers first, then the plan (inc/pm_plan_make.php)
 *   ?view=settings      how it is planned: orders ahead, effort, free days, groups (inc/pm_plan_settings.php)
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!$edit = can('manage_pm')) { require_perm('view_work_orders'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/demo_mode.php';
require_once __DIR__ . '/../inc/pagination.php';
require_once __DIR__ . '/../inc/pm_plan_view.php';
require_once __DIR__ . '/../inc/pm_plan_settings.php';

$pdo = get_wcc_db_connection();
$self = '/_maint/pm_plan.php';
wcc_demo_guard_post(['make' => 'Yearly plan', 'settings' => 'Yearly plan', 'rest' => 'Yearly plan', 'group' => 'Yearly plan', 'group_delete' => 'Yearly plan', 'closure' => 'Yearly plan', 'closure_delete' => 'Yearly plan']);
$num = static fn(mixed $v): int => is_string($v) && ctype_digit($v) && strlen($v) <= 9 ? (int)$v : 0;
$e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
$options = static fn(array $in): array => ['missing' => ($in['what'] ?? '') === 'missing', 'create' => ($in['create'] ?? '') === '1',
    'group' => is_string($in['group'] ?? null) && ctype_digit($in['group']) ? (int)$in['group'] : null];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_perm('manage_pm');
    wcc_csrf_require($_POST['csrf'] ?? null);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $actor = (int)($_SESSION['user_id'] ?? 0);
    $go = '?view=settings';
    try {
        if ($action === 'make') {
            $year = $num($_POST['year'] ?? '');
            $r = in_array($year, wcc_pm_plan_years($today), true) ? wcc_pm_plan_make($pdo, $year, $options($_POST), is_string($_POST['hash'] ?? null) ? $_POST['hash'] : '', $actor)
                : ['ok' => false, 'message' => __('pm_plan.err.setting')];
            $err = $r['ok'] ? null : $r['message'];
            $text = $r['ok'] ? __n('pm_plan.made', $r['new'], ['year' => $year]) . ' ' . __('pm_plan.made_orders', ['date' => wcc_pm_plan_day(wcc_pm_plan_horizon(wcc_pm_plan_settings($pdo)['lead'], $today))]) : '';
            $go = $r['ok'] ? '?year=' . $year : '?' . http_build_query(['view' => 'make', 'preview' => '1'] + array_filter(array_intersect_key($_POST, ['year' => 1, 'what' => 1, 'create' => 1, 'group' => 1]), 'is_string'));
        } elseif ($action === 'closure_delete') {
            $err = null;
            wcc_pm_plan_closure_delete($pdo, $num($_POST['closure_id'] ?? ''));
            $text = __('pm_plan.saved');
        } else {
            $err = match ($action) {
                'settings' => wcc_pm_plan_settings_save($pdo, $_POST),
                'rest' => wcc_pm_plan_rest_save($pdo, $_POST),
                'group' => wcc_pm_plan_group_save($pdo, $_POST),
                'group_delete' => wcc_pm_plan_group_delete($pdo, $num($_POST['group_id'] ?? '')),
                'closure' => wcc_pm_plan_closure_add($pdo, $_POST),
                default => __('pm_plan.err.setting'),
            };
            $text = __('pm_plan.saved');
        }
    } catch (Throwable $x) {
        error_log('[WCC pm_plan] ' . $action . ': ' . $x->getMessage());
        $err = __('pm_levels.err_failed');
        $text = '';
    }
    $_SESSION['pm_plan_notice'] = $err !== null ? ['err', $err] : ['ok', $text];
    header('Location: ' . $self . $go, true, 303);
    exit;
}
$notice = $_SESSION['pm_plan_notice'] ?? null;
unset($_SESSION['pm_plan_notice']);

$view = is_string($_GET['view'] ?? null) && in_array($_GET['view'], ['make', 'settings'], true) ? $_GET['view'] : '';
if ($view !== '') { require_perm('manage_pm'); }
$year = $num($_GET['year'] ?? '');
if ($year < 1970 || $year > 2999) { $year = (int)substr($today, 0, 4); }
$levels = wcc_pm_levels($pdo);
$filter = wcc_pm_plan_filter($_GET);
$keep = array_filter($filter, static fn($v): bool => $v !== '' && $v !== 0);
$link = static fn(array $more): string => $e($self . '?' . http_build_query($more + ['year' => $year] + $keep));
$months = array_map(static fn(int $m): string => wcc_date('M', (int)mktime(12, 0, 0, $m, 1, 2026)), array_combine(range(1, 12), range(1, 12)));

$data = null;
if ($view === '') {
    try {
        $data = wcc_pm_plan_year($pdo, $year, $filter);
    } catch (PDOException $x) {
        wcc_user_error(__('error.load.page'), 'DB Error: ' . $x->getMessage());
    }
    if (($_GET['export'] ?? '') === 'xlsx') {
        require_once __DIR__ . '/../inc/xlsx.php';
        $bin = wcc_xlsx_write(wcc_pm_plan_sheet($data, $levels), (string)$year);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="maintenance-plan-' . $year . '.xlsx"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: no-store');
        echo $bin;
        exit;
    }
    if (is_string($_GET['print'] ?? null) && in_array($_GET['print'], ['a3', 'a4'], true)) {
        require __DIR__ . '/../inc/pm_plan_print.php';
        exit;
    }
}

$page_title = __('pm_plan.title');
$extra_css = [wcc_asset('/css/pm-levels.css'), wcc_asset('/css/pm-plan.css')];
$extra_head = '<script src="' . $e(wcc_asset('/js/pm-plan.js')) . '" nonce="' . WCC_CN . '" defer></script>' . "\n";
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$csrf = '<input type="hidden" name="csrf" value="' . $e(wcc_csrf_token()) . '">';
?>
<main class="dashboard-container pmp-wrap">
    <header class="pmp-head">
        <h1>🗓️ <?= __e('pm_plan.title') ?></h1>
        <nav class="pmp-switch" aria-label="<?= __e('pm_plan.view') ?>">
            <?php if (can('view_work_orders')): ?><a class="pill-btn" href="/_maint/pm_calendar.php?<?= $e(http_build_query(['year' => $year, 'month' => $year === (int)substr($today, 0, 4) ? (int)substr($today, 5, 2) : 1])) ?>"><?= __e('pm_plan.month_view') ?></a><?php endif; ?>
            <a class="pill-btn<?= $view === '' ? ' pill-success' : '' ?>" href="<?= $link([]) ?>"<?= $view === '' ? ' aria-current="page"' : '' ?>><?= __e('pm_plan.year_view') ?></a>
            <?php if ($edit): ?>
            <a class="pill-btn<?= $view === 'make' ? ' pill-success' : '' ?>" href="<?= $self ?>?view=make"<?= $view === 'make' ? ' aria-current="page"' : '' ?>><?= __e('pm_plan.make') ?></a>
            <a class="pill-btn<?= $view === 'settings' ? ' pill-success' : '' ?>" href="<?= $self ?>?view=settings"<?= $view === 'settings' ? ' aria-current="page"' : '' ?>><?= __e('pm_plan.settings') ?></a>
            <?php endif; ?>
        </nav>
    </header>
    <?php if (is_array($notice)): ?><p class="pm-run-result pmp-notice is-<?= $notice[0] === 'ok' ? 'ok' : 'err' ?>" id="pmPlanNotice" role="status"><?= $e($notice[1]) ?></p><?php endif; ?>
<?php
if ($view === 'settings') {
    require __DIR__ . '/../inc/pm_plan_page_settings.php';
} elseif ($view === 'make') {
    require __DIR__ . '/../inc/pm_plan_page_make.php';
} else {
    $pg = wcc_page_params(50);
    $rows = $pg['all'] ? $data['rows'] : array_slice($data['rows'], $pg['offset'], $pg['per']);
    $shops = $pdo->query('SELECT workshop_id, name FROM workshops ORDER BY display_order, name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $lines = $pdo->query('SELECT line_id, name FROM production_lines ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
    $cats = $pdo->query("SELECT DISTINCT category FROM equipment WHERE category <> '' AND deleted_at IS NULL ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);
    $select = static function (string $name, string $label, array $opt, string $now) use ($e): void {
        echo '<label>' . $e($label) . '<select name="' . $name . '"><option value="">' . __e('common.all') . '</option>';
        foreach ($opt as $k => $v) { echo '<option value="' . $e($k) . '"' . ((string)$k === $now ? ' selected' : '') . '>' . $e($v) . '</option>'; }
        echo '</select></label>';
    };
    $n = array_sum(array_column($data['months'], 'n'));
    $min = array_sum(array_column($data['months'], 'minutes'));
    ?>
    <div class="pmp-bar">
        <a class="pill-btn" href="<?= $link(['year' => $year - 1]) ?>" aria-label="<?= $e((string)($year - 1)) ?>">◀</a>
        <h2 id="pmPlanYear"><?= $year ?></h2>
        <a class="pill-btn" href="<?= $link(['year' => $year + 1]) ?>" aria-label="<?= $e((string)($year + 1)) ?>">▶</a>
        <span class="pmp-sum" id="pmPlanSum"><?= $e(__n('pm_plan.total', $n, ['hours' => wcc_pm_plan_hours($min)])) ?></span>
        <span class="pmp-tools">
            <?php if ($edit): ?><button type="button" class="pill-btn" id="pmPlanSelect" aria-pressed="false"><?= __e('pm_plan.select') ?></button><?php endif; ?>
            <a class="pill-btn" href="<?= $link(['export' => 'xlsx']) ?>"><?= __e('eam.equipment_export.button') ?></a>
            <a class="pill-btn" target="_blank" rel="noopener" href="<?= $link(['print' => 'a4']) ?>"><?= __e('pm_plan.print', ['paper' => 'A4']) ?></a>
            <a class="pill-btn" target="_blank" rel="noopener" href="<?= $link(['print' => 'a3']) ?>"><?= __e('pm_plan.print', ['paper' => 'A3']) ?></a>
        </span>
    </div>
    <form method="get" action="<?= $self ?>" class="pmp-filter" id="pmPlanFilter">
        <input type="hidden" name="year" value="<?= $year ?>">
        <label><?= __e('common.search') ?><input type="search" name="q" maxlength="100" value="<?= $e($filter['q']) ?>" placeholder="<?= __e('pm_plan.search_hint') ?>"></label>
        <?php
        if (count($data['groups']) > 1) { $select('group', __('pm_plan.group'), $data['groups'], $filter['group']); }
        $select('shop', __('pm_plan.workshop'), $shops, (string)($filter['shop'] ?: ''));
        $select('line', __('pm_plan.line'), $lines, (string)($filter['line'] ?: ''));
        $select('category', __('pm_plan.category'), array_combine($cats, $cats), $filter['category']);
        $select('level', __('pm_plan.level'), array_map(static fn(array $l): string => $l['name'], $levels), (string)($filter['level'] ?: ''));
        $select('state', __('common.status'), array_combine(array_keys(WCC_PM_PLAN_STATES), array_map(wcc_pm_plan_state_name(...), array_keys(WCC_PM_PLAN_STATES))) + ['none' => __('pm_plan.state.none')], $filter['state']);
        ?>
        <button type="submit" class="pill-btn pill-success"><?= __e('pm_plan.show') ?></button>
        <?php if ($keep !== []): ?><a class="pill-btn" href="<?= $e($self . '?year=' . $year) ?>"><?= __e('pm_plan.clear') ?></a><?php endif; ?>
    </form>
    <p class="pmp-legend" id="pmPlanLegend"><?php foreach (WCC_PM_PLAN_STATES as $s => $sign): ?><span class="pmp-key is-<?= $s ?>"><span aria-hidden="true"><?= $sign ?></span> <?= $e(wcc_pm_plan_state_name($s)) ?> <b><?= (int)$data['states'][$s] ?></b></span> <?php endforeach; ?></p>

    <?php if ($data['rows'] === []): ?>
    <div class="pmp-panel" id="pmPlanEmpty"><p><?= __e($keep !== [] ? 'pm_plan.empty_filter' : 'pm_plan.empty') ?></p>
        <?php if ($keep === [] && $edit): ?><a class="pill-btn" href="/_eam/setup_vault_pm_actions.php"><?= __e('pm_plan.to_setup') ?></a><?php endif; ?></div>
    <?php else: ?>
    <div class="pmp-table-wrap" tabindex="0" role="region" aria-labelledby="pmPlanYear">
    <table class="pmp-table" id="pmPlanTable">
        <thead><tr><th scope="col"><?= __e('pm_plan.machine') ?></th>
            <?php foreach ($months as $m => $name): ?><th scope="col" data-m="<?= $m ?>"><span class="pmp-m"><?= $e($name) ?></span><button type="button" class="pmp-pick" data-pick-month="<?= $m ?>" aria-label="<?= __e('pm_plan.pick_month', ['month' => $name]) ?>"><?= $e($name) ?></button>
                <small><?= $e(__n('pm_plan.n_jobs', $data['months'][$m]['n'])) ?><br><?= __e('pm_plan.n_hours', ['n' => wcc_pm_plan_hours($data['months'][$m]['minutes'])]) ?></small></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php $where = null;
        foreach ($rows as $r):
            $here = [$r['group'], $r['shop'], $r['line']];
            if ($here !== $where): $where = $here; ?>
            <tr class="pmp-place"><th scope="colgroup" colspan="13"><span dir="auto"><?= $e(implode(' › ', array_filter([count($data['groups']) > 1 ? $data['groups'][$r['group']] : '', $r['shop'], $r['line']], static fn(string $s): bool => $s !== ''))) ?></span></th></tr>
            <?php endif; ?>
            <tr><th scope="row"><span dir="auto"><?= $e($r['name']) ?></span><button type="button" class="pmp-pick" data-pick-row aria-label="<?= __e('pm_plan.pick_machine', ['name' => $r['name']]) ?>" dir="auto"><?= $e($r['name']) ?></button></th>
            <?php foreach ($months as $m => $name): $items = $r['months'][$m] ?? []; ?><td data-m="<?= $m ?>" data-label="<?= $e($name) ?>"<?= $items === [] ? ' class="is-empty"' : '' ?>><?php
                foreach ($items as $k => $i) {
                    if ($k === 5 && count($items) > 6) { echo '<span class="pmp-more" hidden>'; }
                    echo wcc_pm_plan_chip($i, $levels, $r['name']);
                }
                if (count($items) > 6) { echo '</span><button type="button" class="pmp-chip pmp-open" data-more aria-expanded="false" aria-label="' . __e('pm_plan.show_more', ['n' => count($items) - 5]) . '">+' . (count($items) - 5) . '</button>'; }
            ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?= wcc_pager_html($pg, count($data['rows']), 'machines') ?>
    <details class="pmp-panel" id="pmPlanWeeks"><summary><?= __e('pm_plan.per_week') ?></summary>
        <?php $most = max(1, ...array_column($data['weeks'], 'minutes')); ?>
        <ol class="pmp-weeks"><?php foreach ($data['weeks'] as $w => $x): ?><li><b><?= __e('pm_plan.week', ['n' => (int)substr((string)$w, 5)]) ?></b> <small><?= $e(wcc_date('d M', (int)strtotime((string)$x['from']))) ?></small>
            <meter min="0" max="<?= $most ?>" value="<?= $x['minutes'] ?>" aria-hidden="true"></meter> <span><?= $e(__n('pm_plan.n_jobs', $x['n'])) ?>, <?= __e('pm_plan.n_hours', ['n' => wcc_pm_plan_hours($x['minutes'])]) ?></span></li><?php endforeach; ?></ol>
    </details>
    <p class="pmp-note"><?= __e('pm_plan.count_note') ?></p>
    <?php endif; ?>
    <?php if ($edit): ?>
    <div class="pmp-selbar" id="pmPlanBar" role="region" aria-label="<?= __e('pm_plan.select') ?>" hidden><span id="pmPlanCount" role="status"></span>
        <button type="button" class="pill-btn pill-success" id="pmPlanChange"><?= __e('pm_plan.change') ?></button><button type="button" class="pill-btn" id="pmPlanStop"><?= __e('btn.cancel') ?></button></div>
    <?php endif; ?>
    <?= wcc_pm_plan_dialog($edit, $today, wcc_line_days_ahead_json($pdo, $today)) ?>
    <?php
}
?>
</main>
</body>
</html>
