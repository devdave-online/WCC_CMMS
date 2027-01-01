<?php
/**
 * Production Performance - the Hour board: one shift on the floor. Which lines run, a WorkBlock per line (project,
 * product, plan quantity), and its hour matrix - good / scrap / rework, changeover and downtime minutes with a reason,
 * scrap finds with a category - logged hour by hour, then closed, archived as an exception, or submitted with the
 * whole shift as the handover report. ppr.execute or ppr.supervise (registry inc/ppr.php).
 *
 *   GET  ?date=Y-m-d&shift=<id>&proj=<project>&q=<line search>&show=on|off|missing   the shift overview
 *   GET  ...&line=<id>                                                              one line: its WorkBlock
 *   POST (form, PRG) action = line | lines | open | overtime | close | archive | archive_many | submit
 *   POST (JSON)      {csrf, action: "save", id, hours: [...], planQuantity?, remarks?} -> {ok, error?, model?}
 *
 * The rules are the API's (inc/ppr_logs.php, the same functions api/ppr/logs.php and shift_lines.php answer with):
 * project and line scope, another person's WorkBlock only per ppr_actor_can_mutate_workblock(), future hours only
 * with ppr.supervise, exceptions with ppr.supervise, the shift's report with ppr.reports. The page's own save is
 * stricter than the API (a future hour or a downtime without a reason is refused, not clamped or kept). Every
 * number shown is computed on the server; js/ppr-logging.js recomputes the same way while somebody types and takes
 * the server's numbers after each save. No polling: Refresh, or a 60-second reload while the tab is visible and
 * nothing is unsaved.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
if (!can('ppr.execute') && !can('ppr.supervise')) { require_perm('ppr.execute'); }
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/csrf.php';
require_once __DIR__ . '/../inc/ppr.php';
require_once __DIR__ . '/../inc/ppr_logs.php';
require_once __DIR__ . '/../inc/ppr_analytics.php';

$pdo   = get_wcc_db_connection();
$actor = ppr_current_user();
if ($actor === null) { require_perm('ppr.execute'); exit; }
$self  = '/_ppr/logging.php';

/** The page's context (date, shift, filters, selected line) from a request, every value checked. */
$ctxFrom = static function (array $src): array {
    $s = static fn(string $k, int $max = 64): string => (isset($src[$k]) && is_string($src[$k]) && strlen(trim((string)$src[$k])) <= $max) ? trim((string)$src[$k]) : '';
    $date = $s('date', 10);
    return [
        'date'  => $date !== '' ? ppr_analytics_valid_date($date, '') : '',
        'shift' => $s('shift'),
        'proj'  => $s('proj'),
        'q'     => $s('q', 60),
        'show'  => in_array($s('show'), ['on', 'off', 'missing'], true) ? $s('show') : '',
        'line'  => $s('line'),
    ];
};
$urlFor = static function (array $ctx, array $over = []) use ($self): string {
    $q = array_filter(array_merge($ctx, $over), static fn($v) => $v !== '' && $v !== null);
    return $self . ($q ? '?' . http_build_query($q) : '');
};

/* ------------------------------------------------------------------ in-page JSON write: save hours */
$isJson = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');
if ($isJson) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    $body = json_decode((string)file_get_contents('php://input'), true);
    $body = is_array($body) ? $body : [];
    wcc_csrf_require_json(isset($body['csrf']) && is_string($body['csrf']) ? $body['csrf'] : null);
    if (($body['action'] ?? '') !== 'save') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => __('ppr.logging.err_action')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $r = ppr_logs_page_save($pdo, $actor, $body);
    } catch (Throwable $e) {
        error_log('[ppr logging save] ' . $e->getMessage());
        $r = ppr_logs_fail(__('ppr.logging.err_server'), 500);
    }
    if (!$r['ok']) {
        http_response_code($r['status'] >= 500 ? 500 : ($r['status'] === 403 ? 403 : 422));
        echo json_encode(['ok' => false, 'error' => ppr_logs_page_message($r)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $log = $r['data']['log'];
    $shiftRow = ppr_logs_shift($pdo, (string)$log['shiftId']) ?? [];
    echo json_encode(['ok' => true, 'error' => null, 'behindHours' => $r['data']['behindHours'] ?? 0,
                      'model' => ppr_logs_block_model($actor, $log, $shiftRow, ppr_logs_breaks($pdo, (string)$log['shiftId']))],
                     JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/* ------------------------------------------------------------------ form writes (PRG) */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    wcc_csrf_require(isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : null);
    $ctx = $ctxFrom($_POST);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $date = $ctx['date'];
    $shiftId = $ctx['shift'];
    $note = null;
    $ids = static function (mixed $v): array {
        $out = [];
        foreach (is_array($v) ? $v : [] as $x) {
            if (is_string($x) && $x !== '' && strlen($x) <= 64) $out[] = $x;
        }
        return array_values(array_unique(array_slice($out, 0, 500)));
    };
    $fromResult = static function (array $r, string $okText): array {
        return $r['ok'] ? ['ok', $okText] : ['err', ppr_logs_page_message($r)];
    };
    try {
        if ($date === '' || ppr_logs_shift($pdo, $shiftId) === null) {
            $note = ['err', __('ppr.logging.err_context')];
        } elseif ($action === 'line' || $action === 'lines') {
            $on = ($_POST['on'] ?? '') === '1';
            $lines = $action === 'line' ? $ids([$_POST['lineId'] ?? '']) : $ids($_POST['lines'] ?? []);
            if (!$lines) {
                $note = ['err', __('ppr.logging.err_no_lines')];
            } else {
                $r = ppr_shift_lines_set($pdo, $actor, ['action' => 'setMany', 'businessDate' => $date, 'shiftId' => $shiftId, 'lineIds' => $lines, 'enabled' => $on]);
                $skipped = $r['ok'] ? count($r['data']['skippedLineIds']) : 0;
                $note = $fromResult($r, $skipped > 0
                    ? __n('ppr.logging.lines_off_skipped', $skipped, ['done' => count($lines) - $skipped])
                    : __n($on ? 'ppr.logging.lines_on' : 'ppr.logging.lines_off', count($lines)));
            }
        } elseif ($action === 'open') {
            $lineId = $ctx['line'];
            $busy = $pdo->prepare("SELECT COUNT(*) FROM ppr_production_logs WHERE voided = 0 AND status = 'open' AND line_id = ? AND business_date = ? AND shift_id = ?");
            $busy->execute([$lineId, $date, $shiftId]);
            $plan = ppr_logs_num($_POST['plan'] ?? null, 0, 10000000);
            /* the page-wide picker (js/wcc-ui.js) shows m/d/Y H:i and may post it; both forms are accepted */
            $start = is_string($_POST['start'] ?? null) ? trim((string)$_POST['start']) : '';
            $startAt = $start === '' ? null : ppr_logs_local_dt($start);
            if ((int)$busy->fetchColumn() > 0) {
                $note = ['err', __('ppr.logging.err_line_open')];
            } elseif ($plan === false) {
                $note = ['err', __('ppr.logging.err_plan')];
            } elseif ($start !== '' && $startAt === null) {
                $note = ['err', __('ppr.logging.err_start')];
            } else {
                $in = ['lineId' => $lineId, 'projectId' => is_string($_POST['project'] ?? null) ? $_POST['project'] : '',
                       'productId' => is_string($_POST['product'] ?? null) ? $_POST['product'] : '', 'shiftId' => $shiftId,
                       'businessDate' => $date, 'planQuantity' => $plan];
                if ($startAt !== null) $in['startAt'] = $startAt;
                $r = ppr_logs_create($pdo, $actor, $in);
                $note = $fromResult($r, __('ppr.logging.opened'));
            }
        } elseif (in_array($action, ['overtime', 'close', 'archive'], true)) {
            $id = $ids([$_POST['id'] ?? ''])[0] ?? '';
            $reason = is_string($_POST['reason'] ?? null) ? mb_substr(trim((string)$_POST['reason']), 0, 400) : '';
            $map = ['overtime' => 'addOvertime', 'close' => 'close', 'archive' => 'archiveException'];
            $r = ppr_logs_change($pdo, $actor, ['id' => $id, 'action' => $map[$action], 'reason' => $reason]);
            $note = $fromResult($r, __('ppr.logging.done_' . $action));
        } elseif ($action === 'archive_many') {
            $reason = is_string($_POST['reason'] ?? null) ? mb_substr(trim((string)$_POST['reason']), 0, 400) : '';
            $list = $ids($_POST['logs'] ?? []);
            $r = ppr_logs_change($pdo, $actor, ['action' => 'archiveExceptionMany', 'logIds' => $list, 'reason' => $reason]);
            $note = $list === [] ? ['err', __('ppr.logging.err_none_selected')]
                  : $fromResult($r, __n('ppr.logging.done_archive_many', (int)($r['data']['archivedCount'] ?? 0)));
        } elseif ($action === 'submit') {
            $r = ppr_logs_submit_shift($pdo, $actor, $date, $shiftId);
            $note = $r['ok']
                ? ['ok', __n('ppr.logging.submitted', count($r['data']['closed']), ['report' => $r['data']['fileName']]), $r['data']['url']]
                : ['err', ppr_page_message((string)$r['error'])];
        } else {
            $note = ['err', __('ppr.logging.err_action')];
        }
    } catch (Throwable $e) {
        error_log('[ppr logging] ' . $action . ': ' . $e->getMessage());
        $note = ['err', __('ppr.logging.err_server')];
    }
    $_SESSION['ppr_notice'] = $note;
    header('Location: ' . $urlFor($ctx));
    exit;
}

/* ------------------------------------------------------------------ GET: the shift, the board, one line */
$notice = $_SESSION['ppr_notice'] ?? null;
unset($_SESSION['ppr_notice']);

$ctx    = $ctxFrom($_GET);
$shifts = ppr_analytics_shifts($pdo);
$now    = ppr_analytics_current_shift($shifts);
if ($ctx['date'] === '') { $ctx['date'] = $now['businessDate']; }
$shift  = ppr_logs_shift($pdo, $ctx['shift'] !== '' ? $ctx['shift'] : $now['shiftId']);
if ($shift === null && $ctx['shift'] !== '') { $shift = ppr_logs_shift($pdo, $now['shiftId']); }
$ctx['shift'] = $shift !== null ? (string)$shift['id'] : '';
$listedShifts = $shifts;
if ($shift !== null && !in_array((string)$shift['id'], array_map(static fn($s) => (string)$s['id'], $shifts), true)) {
    $listedShifts[] = $shift;                       /* an inactive shift opened by link keeps its blocks reachable */
}

$sup        = ppr_user_is_master($actor);
$mayExecute = ppr_user_has_perm($actor, 'ppr.execute');
$maySet     = ppr_shift_lines_may_set($actor);
$mayReport  = $mayExecute && ppr_user_has_perm($actor, 'ppr.reports');
$projects   = ppr_logs_projects($pdo);
$lineView   = $ctx['line'] !== '';
$board      = null;
$breaks     = [];
if ($shift !== null) {
    $breaks = ppr_logs_breaks($pdo, (string)$shift['id']);
    $board = ppr_logs_board($pdo, $actor, $ctx['date'], $shift, $lineView ? [] : $ctx);
}
$row = ($lineView && $board !== null) ? ($board['rows'][$ctx['line']] ?? null) : null;
if ($lineView && $row === null) { $lineView = false; $ctx['line'] = ''; if ($shift !== null) { $board = ppr_logs_board($pdo, $actor, $ctx['date'], $shift, $ctx); } }

$model = null; $startForm = null; $ref = null;
if ($row !== null && $shift !== null) {
    if ($row['open'] !== null) {
        $model = ppr_logs_block_model($actor, $row['open'], $shift, $breaks);
        $ref = [
            'downtime' => ppr_logs_reason_codes($pdo, 'downtime'),
            'scrap'    => ppr_logs_reason_codes($pdo, 'scrap'),
            'products' => ppr_logs_products($pdo, [$model['projectId']]),
        ];
    } elseif ($mayExecute && !$row['orphan']) {
        $accepted = array_values(array_filter($row['line']['mapped'], static fn($p) => ppr_user_can_project($actor, (string)$p) && isset($projects[$p])));
        $sugg = ppr_logs_get($pdo, $actor, ['suggestStart' => 1, 'lineId' => $ctx['line'], 'shiftId' => $ctx['shift'], 'businessDate' => $ctx['date']]);
        $suggested = $sugg['ok'] ? (string)$sugg['data']['suggestedStartAt'] : '';
        $sched = $row['schedule'];
        $startForm = [
            'projects' => $accepted,
            'products' => ppr_logs_products($pdo, $accepted),
            'schedule' => $sched,
            'plan'     => $sched[0]['expectedQty'] ?? null,
            'product'  => $sched[0]['productId'] ?? '',
            'start'    => $suggested !== '' ? date('Y-m-d\TH:i', (int)strtotime($suggested)) : '',
        ];
    }
}

$h    = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$num  = static fn($v, int $dec = 0): string => ppr_analytics_num($v, $dec);
$hm   = static fn(?string $dt): string => ($dt !== null && $dt !== '' && strtotime($dt)) ? wcc_date('H:i', (int)strtotime($dt)) : '—';
$band = static fn(?string $b): string => in_array($b, ['behind', 'on', 'above'], true) ? (string)$b : 'none';
/* "No target" only when there is none: a target with nothing measured against it yet reads "Not measured yet" -
   the board said "No target" next to "Target 50-70" before the first hour (OP-39). Display only. */
$bandKey = static fn(string $b, $min, $max): string => ($b === 'none' && ($min !== null || $max !== null)) ? 'ppr.rpt.band.waiting' : 'ppr.rpt.band.' . $b;
$projName = static fn(string $pid): string => $projects[$pid] ?? $pid;
$here = $urlFor($ctx);

$page_title = __('ppr.page.logging');
$extra_css = [wcc_asset('/css/pcm.css'), wcc_asset('/css/ppr-reports.css'), wcc_asset('/css/ppr-logging.css')];
$wcc_nav_module = 'ppr';
require_once __DIR__ . '/../inc/head.php';
include __DIR__ . '/../nav.php';
$k = $board['kpis'] ?? null;
?>
<main class="dashboard-container pcm-wrap pcm-wide pprl" data-pprl-page>
    <header class="pcm-head pcm-person-head">
        <div>
            <h1><?= __e('ppr.page.logging') ?></h1>
            <p><?= __e('ppr.logging.intro') ?></p>
        </div>
        <div class="ppr-refresh">
            <a class="pill-btn pill-info" href="<?= $h($here) ?>" data-pprl-refresh>↻ <?= __e('ppr.dashboard.refresh') ?></a>
            <label><input type="checkbox" id="pprlAuto"> <?= __e('ppr.dashboard.auto') ?></label>
            <span class="ppr-muted ppr-num" id="pprlCountdown" aria-live="off"></span>
        </div>
    </header>

    <?php if (is_array($notice)): ?>
        <div class="pcm-notice is-<?= $notice[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= $h($notice[1] ?? '') ?>
            <?php if (!empty($notice[2]) && is_string($notice[2]) && str_starts_with((string)$notice[2], '/ppr-exports/')): ?>
                <a href="<?= $h($notice[2]) ?>" target="_blank" rel="noopener" data-pprl-report><?= __e('ppr.logging.open_report') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form method="GET" action="<?= $h($self) ?>" class="pcm-toolbar ppr-toolbar pprl-ctx" role="search">
        <label class="check"><?= __e('ppr.rpt.date') ?> <input type="date" name="date" value="<?= $h($ctx['date']) ?>" required></label>
        <select name="shift" aria-label="<?= __e('ppr.rpt.shift') ?>">
            <?php foreach ($listedShifts as $s): ?><option value="<?= $h($s['id']) ?>"<?= (string)$s['id'] === $ctx['shift'] ? ' selected' : '' ?>><?= $h($s['name']) ?> (<?= $h(substr((string)$s['start_time'], 0, 5)) ?>–<?= $h(substr((string)$s['end_time'], 0, 5)) ?>)</option><?php endforeach; ?>
        </select>
        <?php if (!$lineView): ?>
        <select name="proj" aria-label="<?= __e('ppr.logging.f_project') ?>">
            <option value=""><?= __e('ppr.logging.all_projects') ?></option>
            <?php foreach (($board['projectIds'] ?? []) as $pid): ?><option value="<?= $h($pid) ?>"<?= $pid === $ctx['proj'] ? ' selected' : '' ?>><?= $h($projName((string)$pid)) ?></option><?php endforeach; ?>
        </select>
        <input type="search" name="q" value="<?= $h($ctx['q']) ?>" placeholder="<?= __e('ppr.logging.search_line') ?>" aria-label="<?= __e('ppr.logging.search_line') ?>">
        <select name="show" aria-label="<?= __e('ppr.logging.f_show') ?>">
            <option value=""><?= __e('ppr.logging.show_all') ?></option>
            <option value="on"<?= $ctx['show'] === 'on' ? ' selected' : '' ?>><?= __e('ppr.logging.show_on') ?></option>
            <option value="off"<?= $ctx['show'] === 'off' ? ' selected' : '' ?>><?= __e('ppr.logging.show_off') ?></option>
            <option value="missing"<?= $ctx['show'] === 'missing' ? ' selected' : '' ?>><?= __e('ppr.logging.show_missing') ?></option>
        </select>
        <?php else: ?>
            <input type="hidden" name="line" value="<?= $h($ctx['line']) ?>">
        <?php endif; ?>
        <button type="submit" class="pill-btn pill-info"><?= __e('common.apply') ?></button>
        <span class="grow"></span>
        <span class="ppr-muted"><?= $now['running'] && ($rs = array_values(array_filter($shifts, static fn($s) => (string)$s['id'] === $now['shiftId']))[0] ?? null)
            ? __e('ppr.dashboard.running_now', ['shift' => (string)$rs['name'], 'from' => substr((string)$rs['start_time'], 0, 5), 'to' => substr((string)$rs['end_time'], 0, 5)])
            : __e('ppr.dashboard.none_running') ?></span>
    </form>

<?php if ($shift === null): ?>
    <section class="pcm-panel"><p class="pcm-empty"><?= __e('ppr.logging.no_shifts') ?></p></section>
</main></body></html>
<?php return; endif; ?>

    <?php if (empty($shift['active'])): ?><p class="pcm-notice is-err" role="status"><?= __e('ppr.logging.shift_inactive', ['shift' => (string)$shift['name']]) ?></p><?php endif; ?>
    <?php if (!empty($actor['noProjects'])): ?><div class="pcm-notice is-err" role="status"><?= __e('ppr.rpt.no_projects') ?></div><?php endif; ?>

    <dl class="ppr-kpis" aria-label="<?= __e('ppr.logging.shift_kpis') ?>" data-pprl-shift-kpis>
        <div class="ppr-kpi" data-kpi="blocks" data-value="<?= (int)$k['blockCount'] ?>" data-open="<?= (int)$k['openCount'] ?>">
            <dt><?= __e('ppr.logging.k_blocks') ?></dt>
            <dd><span class="ppr-kpi-v"><?= (int)$k['blockCount'] ?></span>
                <span class="ppr-kpi-s"><?= __e('ppr.logging.k_blocks_sub', ['open' => (int)$k['openCount'], 'closed' => (int)$k['closedCount'], 'on' => (int)$board['onCount'], 'lines' => (int)$board['lineCount']]) ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['attainment'] !== null ? ($k['attainment'] >= 1 ? ' is-ok' : '') : '' ?>" data-kpi="totalQty" data-value="<?= $h($k['totalQty']) ?>" data-expected="<?= $h($k['expectedQty']) ?>">
            <dt><?= __e('ppr.dashboard.k_output') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h($num($k['totalQty'])) ?></span>
                <span class="ppr-kpi-s"><?= $k['expectedQty'] > 0
                    ? __e('ppr.dashboard.k_output_plan', ['plan' => $num($k['expectedQty']), 'pct' => $num((float)$k['attainment'] * 100)])
                    : __e('ppr.dashboard.k_output_noplan') ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['behindHours'] > 0 ? ' is-warn' : '' ?>" data-kpi="avgUph" data-value="<?= $k['avgUph'] === null ? '' : $h($k['avgUph']) ?>" data-behind="<?= (int)$k['behindHours'] ?>">
            <dt><?= __e('ppr.dashboard.k_pace') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h($num($k['avgUph'], 1)) ?></span>
                <span class="ppr-kpi-s"><?= $h(__n('ppr.dashboard.k_below', (int)$k['behindHours'])) ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['scrapQty'] > 0 ? ' is-err' : '' ?>" data-kpi="scrapQty" data-value="<?= $h($k['scrapQty']) ?>" data-pct="<?= $k['scrapPct'] === null ? '' : $h(round((float)$k['scrapPct'], 6)) ?>">
            <dt><?= __e('ppr.dashboard.k_scrap') ?></dt>
            <dd><span class="ppr-kpi-v"><?= $h($num($k['scrapQty'])) ?></span>
                <span class="ppr-kpi-s"><?= $k['scrapPct'] !== null ? __e('ppr.dashboard.k_scrap_rate', ['pct' => $num((float)$k['scrapPct'] * 100, 1)]) : '—' ?></span></dd>
        </div>
        <div class="ppr-kpi<?= $k['downtimeSeconds'] > 0 ? ' is-warn' : '' ?>" data-kpi="downtimeSeconds" data-value="<?= (int)$k['downtimeSeconds'] ?>">
            <dt><?= __e('ppr.dashboard.k_downtime') ?></dt>
            <dd><span class="ppr-kpi-v"><?= __e('ppr.rpt.min', ['n' => $num($k['downtimeSeconds'] / 60)]) ?></span>
                <span class="ppr-kpi-s"><?= __e('ppr.dashboard.k_changeover', ['n' => $num($k['changeoverSeconds'] / 60)]) ?></span></dd>
        </div>
    </dl>

<?php if (!$lineView): /* ======================================================== the shift overview */ ?>
    <section class="pcm-panel" aria-labelledby="pprlLinesH">
        <h2 id="pprlLinesH"><?= __e('ppr.logging.lines_title') ?> <span class="pcm-chip"><?= $h(__n('ppr.logging.n_lines', count($board['rows']))) ?></span></h2>
        <p class="ppr-hint"><?= __e('ppr.logging.lines_hint') ?></p>
        <?php if ($board['rows'] === []): ?>
            <p class="pcm-empty"><?= __e($board['lineCount'] === 0 ? 'ppr.logging.no_lines' : 'ppr.logging.no_lines_filter') ?></p>
        <?php else: ?>
        <div class="pprl-bulk">
            <?php if ($maySet): ?>
            <form method="POST" action="<?= $h($self) ?>" id="pprlAllOn" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="lines"><input type="hidden" name="on" value="1">
                <?php foreach (['date', 'shift', 'proj', 'q', 'show'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <?php foreach ($board['rows'] as $lid => $r): if (!$r['orphan']): ?><input type="hidden" name="lines[]" value="<?= $h($lid) ?>"><?php endif; endforeach; ?>
                <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('pprlAllOn', <?= __jsa('ppr.logging.confirm_all_on', ['n' => count($board['rows'])]) ?>, <?= __jsa('ppr.logging.all_on') ?>)"><?= __e('ppr.logging.all_on') ?></button>
            </form>
            <form method="POST" action="<?= $h($self) ?>" id="pprlAllOff" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="lines"><input type="hidden" name="on" value="0">
                <?php foreach (['date', 'shift', 'proj', 'q', 'show'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <?php foreach ($board['rows'] as $lid => $r): if (!$r['orphan']): ?><input type="hidden" name="lines[]" value="<?= $h($lid) ?>"><?php endif; endforeach; ?>
                <button type="button" class="pill-btn pill-sm" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('pprlAllOff', <?= __jsa('ppr.logging.confirm_all_off', ['n' => count($board['rows'])]) ?>, <?= __jsa('ppr.logging.all_off') ?>)"><?= __e('ppr.logging.all_off') ?></button>
            </form>
            <?php endif; ?>
            <span class="grow"></span>
            <?php if ($mayReport):
                $mine = static fn(array $l): bool => $sup || (string)($l['openedBy'] ?? '') === (string)$actor['id'];
                $toClose = count(array_filter($board['logs'], static fn($l) => ($l['status'] ?? '') === 'open' && $mine($l)));
                $missingAll = array_sum(array_map(static fn($r) => $r['on'] ? $r['missing'] : 0, $board['rows'])); ?>
            <form method="POST" action="<?= $h($self) ?>" id="pprlSubmit" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="submit">
                <?php foreach (['date', 'shift', 'proj', 'q', 'show'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <button type="button" class="pill-btn pill-success" data-pprl-submit="pprlSubmit" data-confirm-btn="<?= __e('ppr.logging.submit') ?>"
                        data-confirm="<?= $h(($toClose === 0 ? __('ppr.logging.confirm_submit_none') : __n($sup ? 'ppr.logging.confirm_submit_all' : 'ppr.logging.confirm_submit_mine', $toClose))
                            . ($missingAll > 0 ? ' ' . __n('ppr.logging.confirm_submit_missing', $missingAll) : '')) ?>"><?= __e('ppr.logging.submit') ?></button>
            </form>
            <?php endif; ?>
        </div>

        <?php if ($sup): ?>
        <form method="POST" action="<?= $h($self) ?>" id="pprlBatch" class="pprl-batch">
            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="archive_many">
            <?php foreach (['date', 'shift', 'proj', 'q', 'show'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
            <span class="ppr-muted" data-pprl-batch-count><?= __e('ppr.logging.batch_hint') ?></span>
            <input type="text" name="reason" maxlength="400" placeholder="<?= __e('ppr.logging.reason_ph') ?>" aria-label="<?= __e('ppr.logging.reason') ?>">
            <button type="button" class="pill-btn pill-sm pill-danger" data-cn="<?= WCC_CN ?>" data-on-click="wccConfirmSubmit('pprlBatch', <?= __jsa('ppr.logging.confirm_batch') ?>, <?= __jsa('ppr.logging.archive_selected') ?>)"><?= __e('ppr.logging.archive_selected') ?></button>
        </form>
        <?php endif; ?>

        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table pprl-lines">
            <thead><tr>
                <?php if ($sup): ?><th scope="col"><span class="sr-only"><?= __e('ppr.logging.select') ?></span></th><?php endif; ?>
                <th scope="col"><?= __e('ppr.rpt.line') ?></th>
                <th scope="col"><?= __e('ppr.logging.status') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.logging.hours_logged') ?></th>
                <th scope="col"><?= __e('ppr.logging.output') ?></th>
                <th scope="col"><?= __e('ppr.rpt.pace') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.rpt.scrap') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.rpt.downtime') ?></th>
                <th scope="col"><span class="sr-only"><?= __e('ppr.logging.actions') ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($board['rows'] as $lid => $r):
                $l = $r['line']; $log = $r['main']; $open = $r['open'];
                $good = $log !== null ? (float)($log['goodQuantity'] ?? $log['totalQuantity'] ?? 0) : 0.0;
                $plan = $log !== null && $log['planQuantity'] !== null ? (float)$log['planQuantity'] : ((float)array_sum(array_column($r['schedule'], 'expectedQty')) ?: null);
                $lineUrl = $urlFor($ctx, ['line' => $lid, 'proj' => '', 'q' => '', 'show' => '']); ?>
                <tr data-line="<?= $h($lid) ?>" class="<?= $r['on'] ? '' : 'is-inactive' ?>">
                    <?php if ($sup): ?><td data-label="<?= __e('ppr.logging.select') ?>"><?php if ($open !== null): ?><input type="checkbox" name="logs[]" value="<?= $h($open['id']) ?>" form="pprlBatch" data-pprl-batch aria-label="<?= __e('ppr.logging.select_block', ['line' => (string)$l['name']]) ?>"><?php endif; ?></td><?php endif; ?>
                    <td data-label="<?= __e('ppr.rpt.line') ?>"><a href="<?= $h($lineUrl) ?>"><strong><?= $h(trim(($l['code'] !== '' ? $l['code'] . ' · ' : '') . $l['name'])) ?></strong></a>
                        <span class="ppr-sub"><?= $h(implode(' / ', array_map($projName, $l['mapped']))) ?></span></td>
                    <td data-label="<?= __e('ppr.logging.status') ?>">
                        <span class="pcm-chip <?= $r['on'] ? 'is-ok' : '' ?>"><?= __e($r['on'] ? 'ppr.logging.on' : 'ppr.logging.off') ?></span>
                        <?php if ($open !== null): ?><span class="pcm-chip <?= $r['on'] ? 'is-info' : 'is-warn' ?>" data-block="open"><?= __e($r['on'] ? 'ppr.logging.block_open' : 'ppr.logging.block_leftover') ?></span>
                        <?php elseif ($log !== null): ?><span class="pcm-chip" data-block="closed"><?= __e('ppr.logging.block_closed') ?></span><?php endif; ?>
                        <?php if ($log !== null): ?><span class="ppr-sub"><?= __e('ppr.rpt.opened_by', ['name' => (string)($log['openedByName'] ?? '—')]) ?></span><?php endif; ?>
                    </td>
                    <td data-label="<?= __e('ppr.logging.hours_logged') ?>" class="ppr-num"><?= $log !== null ? $h($r['hoursFilled'] . ' / ' . $r['hoursPast']) : '—' ?>
                        <?php if ($r['missing'] > 0): ?><span class="pcm-chip is-err" data-missing="<?= (int)$r['missing'] ?>"><?= $h(__n('ppr.logging.n_missing', $r['missing'])) ?></span><?php endif; ?></td>
                    <td data-label="<?= __e('ppr.logging.output') ?>"><span class="ppr-num" data-good="<?= $h($good) ?>"><?= $h($num($good)) ?></span><?php if ($plan !== null && $plan > 0): ?> <span class="ppr-muted ppr-num">/ <?= $h($num($plan)) ?></span>
                        <progress class="pprl-meter" max="<?= $h($plan) ?>" value="<?= $h(min($good, $plan)) ?>"><?= $h($num($good / $plan * 100)) ?>%</progress><?php endif; ?></td>
                    <td data-label="<?= __e('ppr.rpt.pace') ?>"><?php if ($log !== null): $b = $band($log['band'] ?? null); ?><span class="ppr-band is-<?= $b ?>"><?= __e($bandKey($b, $log['targetUphMin'] ?? null, $log['targetUphMax'] ?? null)) ?></span>
                        <span class="ppr-sub ppr-num"><?= __e('ppr.rpt.uph', ['n' => $num($log['uph'], 1)]) ?></span><?php else: ?>—<?php endif; ?></td>
                    <td data-label="<?= __e('ppr.rpt.scrap') ?>" class="ppr-num"><?= $log !== null ? $h($num($log['scrapQuantity'] ?? 0)) : '—' ?></td>
                    <td data-label="<?= __e('ppr.rpt.downtime') ?>" class="ppr-num"><?= $log !== null ? __e('ppr.rpt.min', ['n' => $num((int)($log['downtimeSeconds'] ?? 0) / 60)]) : '—' ?></td>
                    <td class="pcm-row-actions" data-label="<?= __e('ppr.logging.actions') ?>">
                        <a class="pill-btn pill-sm <?= $open !== null ? 'pill-info' : '' ?>" href="<?= $h($lineUrl) ?>"><?= __e($open !== null && $mayExecute && ppr_logs_can_mutate($actor, $open) ? 'ppr.logging.log_hours'
                            : ($open === null && $mayExecute && !$r['orphan'] ? 'ppr.logging.start' : 'ppr.logging.view')) ?></a>
                        <?php if ($maySet && !$r['orphan'] && !($r['on'] && $open !== null)): ?>
                        <form method="POST" action="<?= $h($self) ?>" class="pcm-inline-form">
                            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="line">
                            <input type="hidden" name="lineId" value="<?= $h($lid) ?>"><input type="hidden" name="on" value="<?= $r['on'] ? '0' : '1' ?>">
                            <?php foreach (['date', 'shift', 'proj', 'q', 'show'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                            <button type="submit" class="pill-btn pill-sm <?= $r['on'] ? '' : 'pill-success' ?>" data-toggle="<?= $r['on'] ? 'off' : 'on' ?>"><?= __e($r['on'] ? 'ppr.logging.turn_off' : 'ppr.logging.turn_on') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>

<?php else: /* ============================================================ one line */
    $l = $row['line'];
    $overviewUrl = $urlFor($ctx, ['line' => '']); ?>
    <p class="pprl-back"><a href="<?= $h($overviewUrl) ?>">← <?= __e('ppr.logging.back_overview') ?></a></p>
    <section class="pcm-panel" aria-labelledby="pprlLineH" data-pprl-line="<?= $h($l['id']) ?>">
        <h2 id="pprlLineH"><?= $h(trim(($l['code'] !== '' ? $l['code'] . ' · ' : '') . $l['name'])) ?>
            <span class="pcm-chip <?= $row['on'] ? 'is-ok' : '' ?>"><?= __e($row['on'] ? 'ppr.logging.on' : 'ppr.logging.off') ?></span>
            <?php foreach ($l['mapped'] as $pid): ?><span class="pcm-chip is-info"><?= $h($projName((string)$pid)) ?></span><?php endforeach; ?>
        </h2>
        <?php if ($maySet && !$row['orphan'] && !($row['on'] && $row['open'] !== null)): ?>
        <form method="POST" action="<?= $h($self) ?>" class="pcm-inline-form">
            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="line">
            <input type="hidden" name="lineId" value="<?= $h($l['id']) ?>"><input type="hidden" name="on" value="<?= $row['on'] ? '0' : '1' ?>">
            <?php foreach (['date', 'shift', 'line'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
            <button type="submit" class="pill-btn pill-sm <?= $row['on'] ? '' : 'pill-success' ?>"><?= __e($row['on'] ? 'ppr.logging.turn_off' : 'ppr.logging.turn_on') ?></button>
        </form>
        <?php endif; ?>

        <?php foreach ($row['blocks'] as $b): if (($b['status'] ?? '') !== 'closed') continue; ?>
            <p class="pprl-closed" data-closed="<?= $h($b['id']) ?>"><span class="pcm-chip"><?= __e('ppr.logging.block_closed') ?></span>
                <?= __e('ppr.logging.closed_line', ['product' => (string)($b['productName'] ?? $b['productId']), 'from' => $hm((string)$b['startAt']), 'to' => $hm((string)($b['endAt'] ?? '')),
                    'good' => $num($b['goodQuantity'] ?? $b['totalQuantity'] ?? 0), 'uph' => $num($b['uph'], 1), 'by' => (string)($b['signedByName'] ?? '—')]) ?>
                <a href="/_ppr/workblock.php?<?= $h(http_build_query(['id' => $b['id'], 'back' => $here])) ?>"><?= __e('ppr.logging.details') ?></a></p>
        <?php endforeach; ?>

<?php if ($model !== null): /* -------------------------------------------- the open WorkBlock */
    $km = $model['kpis']; $mb = $band($km['band']); ?>
        <div class="pprl-facts">
            <p><strong><?= $h($model['productLabel']) ?></strong> · <?= $h($model['projectName']) ?></p>
            <p class="ppr-muted"><?= __e('ppr.logging.block_facts', ['by' => $model['openedByName'], 'from' => $hm($model['startAt'])]) ?>
                <?php if ($model['overtimeHours'] > 0): ?> · <?= $h(__n('ppr.logging.n_overtime', $model['overtimeHours'])) ?><?php endif; ?></p>
            <?php if (!$model['mine'] && $model['canEdit']): ?><p class="pcm-notice is-ok" role="note"><?= __e('ppr.logging.behalf', ['name' => $model['openedByName']]) ?></p>
            <?php elseif (!$model['canEdit']): ?><p class="pcm-notice is-err" role="note" data-pprl-readonly><?= __e(!$mayExecute ? 'ppr.logging.readonly_perm' : (!empty($model['inProject']) ? 'ppr.logging.readonly_handover' : 'ppr.logging.readonly_other'), ['name' => $model['openedByName']]) ?></p><?php endif; ?>
        </div>

        <dl class="ppr-kpis pprl-kpis" aria-label="<?= __e('ppr.logging.block_kpis') ?>" data-pprl-kpis>
            <div class="ppr-kpi" data-k="output" data-value="<?= $h($km['good']) ?>" data-plan="<?= $h($km['plan']) ?>">
                <dt><?= __e('ppr.dashboard.k_output') ?></dt>
                <dd><span class="ppr-kpi-v" data-kv="good"><?= $h($num($km['good'])) ?></span>
                    <span class="ppr-kpi-s" data-kv="plan"><?= $km['plan'] !== null && (float)$km['plan'] > 0
                        ? __e('ppr.dashboard.k_output_plan', ['plan' => $num($km['plan']), 'pct' => $num((float)$km['attainment'] * 100)]) : __e('ppr.dashboard.k_output_noplan') ?></span></dd>
            </div>
            <div class="ppr-kpi" data-k="pace" data-value="<?= $km['uph'] === null ? '' : $h($km['uph']) ?>" data-band="<?= $mb ?>">
                <dt><?= __e('ppr.rpt.pace') ?></dt>
                <dd><span class="ppr-kpi-v" data-kv="uph"><?= $h($num($km['uph'], 1)) ?></span>
                    <span class="ppr-kpi-s"><span class="ppr-band is-<?= $mb ?>" data-kv="band"><?= __e($bandKey($mb, $model['targetUphMin'], $model['targetUphMax'])) ?></span>
                        <span data-kv="range"><?= __e('ppr.logging.range', ['min' => $num($model['targetUphMin']), 'max' => $num($model['targetUphMax'])]) ?></span>
                        <span data-kv="behind"><?= $h(__n('ppr.dashboard.k_below', (int)$km['behindHours'])) ?></span></span></dd>
            </div>
            <div class="ppr-kpi" data-k="scrap" data-value="<?= $h($km['scrap']) ?>">
                <dt><?= __e('ppr.dashboard.k_scrap') ?></dt>
                <dd><span class="ppr-kpi-v" data-kv="scrap"><?= $h($num($km['scrap'])) ?></span>
                    <span class="ppr-kpi-s" data-kv="scrapPct"><?= $km['scrapPct'] !== null ? __e('ppr.dashboard.k_scrap_rate', ['pct' => $num((float)$km['scrapPct'] * 100, 1)]) : '—' ?></span></dd>
            </div>
            <div class="ppr-kpi" data-k="downtime" data-value="<?= (int)$km['downtimeSeconds'] ?>">
                <dt><?= __e('ppr.dashboard.k_downtime') ?></dt>
                <dd><span class="ppr-kpi-v" data-kv="dt"><?= __e('ppr.rpt.min', ['n' => $num($km['downtimeSeconds'] / 60)]) ?></span>
                    <span class="ppr-kpi-s" data-kv="co"><?= __e('ppr.dashboard.k_changeover', ['n' => $num($km['changeoverSeconds'] / 60)]) ?></span></dd>
            </div>
            <div class="ppr-kpi" data-k="oee" data-value="<?= $km['oee'] === null ? '' : $h($km['oee']) ?>">
                <dt><?= __e('ppr.rpt.oee') ?></dt>
                <dd><span class="ppr-kpi-v" data-kv="oee"><?= $km['oee'] !== null ? __e('ppr.rpt.pct', ['n' => $num((float)$km['oee'] * 100)]) : '—' ?></span>
                    <span class="ppr-kpi-s" data-kv="apq"><?= __e('ppr.logging.apq', ['a' => $km['oeeAvailability'] !== null ? $num((float)$km['oeeAvailability'] * 100) : '—',
                        'p' => $km['oeePerformance'] !== null ? $num((float)$km['oeePerformance'] * 100) : '—', 'q' => $km['oeeQuality'] !== null ? $num((float)$km['oeeQuality'] * 100) : '—']) ?></span></dd>
            </div>
        </dl>

        <div class="pprl-toolbar">
            <label><?= __e('ppr.logging.plan_qty') ?> <input type="number" min="0" step="any" inputmode="decimal" id="pprlPlan" value="<?= $h($model['planQuantity'] ?? '') ?>"<?= $model['canEdit'] ? '' : ' disabled' ?>></label>
            <label class="grow"><?= __e('ppr.logging.remarks') ?> <input type="text" maxlength="500" id="pprlRemarks" value="<?= $h($model['remarks']) ?>"<?= $model['canEdit'] ? '' : ' disabled' ?>></label>
            <?php if ($model['canEdit']): ?>
                <span class="ppr-muted" id="pprlDirty" aria-live="polite"></span>
                <button type="button" class="pill-btn pill-success" id="pprlSaveAll" disabled><?= __e('ppr.logging.save_all') ?></button>
            <?php endif; ?>
        </div>

        <details class="pcm-how pprl-how"><summary><h3><?= __e('ppr.logging.how_title') ?></h3></summary>
            <p><?= __e($sup ? 'ppr.logging.how_supervise' : 'ppr.logging.how_operator') ?></p>
            <p><?= __e('ppr.logging.how_numbers') ?></p>
        </details>

        <div class="pcm-table-wrap">
        <table class="data-table pcm-table pcm-stack ppr-table pprl-matrix" data-pprl-matrix>
            <thead><tr>
                <th scope="col"><?= __e('ppr.workblock.hour') ?></th>
                <th scope="col"><?= __e('ppr.logging.product') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.rpt.good') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.rpt.scrap') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.logging.rework') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.logging.co_min') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.logging.dt_min') ?></th>
                <th scope="col"><?= __e('ppr.logging.dt_reason') ?></th>
                <th scope="col" class="ppr-num"><?= __e('ppr.logging.run_min') ?></th>
                <th scope="col"><?= __e('ppr.rpt.pace') ?></th>
                <th scope="col"><?= __e('ppr.logging.note') ?></th>
                <th scope="col"><span class="sr-only"><?= __e('ppr.logging.save') ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($model['hours'] as $hr):
                $dis = $hr['editable'] ? '' : ' disabled';
                $hb = $band($hr['band']);
                $lab = $hm($hr['hourStart']) . '–' . $hm($hr['hourEnd']);
                $status = !$hr['editable'] && $hr['state'] === 'future' ? 'locked' : ($hr['state'] === 'current' ? 'now'
                        : ($hr['backfilled'] ? 'backfilled' : ($hr['filled'] ? 'ok' : ($hr['missing'] ? 'missing' : 'empty'))));
                $findsBad = (int)($hr['scrap'] ?? 0) > 0 && count(array_filter($hr['finds'], static fn($f) => $f['codeId'] === '' || $f['note'] === '')) > 0; ?>
                <tr data-hour="<?= (int)$hr['i'] ?>" data-state="<?= $h($hr['state']) ?>" class="<?= $hr['state'] === 'current' ? 'is-current' : '' ?><?= $hr['editable'] ? '' : ' pprl-locked' ?>">
                    <td data-label="<?= __e('ppr.workblock.hour') ?>"><strong class="ppr-num"><?= $h($lab) ?></strong>
                        <span class="pcm-chip pprl-st is-<?= $status ?>" data-c="status"><?= __e('ppr.logging.st_' . $status) ?></span></td>
                    <td data-label="<?= __e('ppr.logging.product') ?>"><input type="text" list="pprlProducts" data-f="product" value="<?= $h($hr['productLabel']) ?>" aria-label="<?= __e('ppr.logging.product_hour', ['hour' => $lab]) ?>"<?= $dis ?>>
                        <?php foreach ($hr['extraRuns'] as $x): ?><span class="ppr-sub">+ <?= $h($x['label']) ?> × <?= $h($num($x['good'])) ?></span><?php endforeach; ?></td>
                    <td data-label="<?= __e('ppr.rpt.good') ?>"><input type="number" min="0" step="any" inputmode="decimal" data-f="good" value="<?= $h($hr['good'] ?? '') ?>" aria-label="<?= __e('ppr.logging.good_hour', ['hour' => $lab]) ?>"<?= $dis ?>></td>
                    <td data-label="<?= __e('ppr.rpt.scrap') ?>"><input type="number" min="0" step="1" inputmode="numeric" data-f="scrap" value="<?= $h($hr['scrap'] !== null ? (int)$hr['scrap'] : '') ?>" aria-label="<?= __e('ppr.logging.scrap_hour', ['hour' => $lab]) ?>"<?= $dis ?>>
                        <button type="button" class="pill-btn pill-sm pprl-finds<?= $findsBad ? ' is-bad' : '' ?>" data-pprl-finds data-c="finds"<?= (int)($hr['scrap'] ?? 0) > 0 ? '' : ' hidden' ?>><?= $h(__n($findsBad ? 'ppr.logging.finds_todo' : 'ppr.logging.finds', (int)($hr['scrap'] ?? 0))) ?></button></td>
                    <td data-label="<?= __e('ppr.logging.rework') ?>"><input type="number" min="0" step="any" inputmode="decimal" data-f="rework" value="<?= $h($hr['rework'] ?? '') ?>" aria-label="<?= __e('ppr.logging.rework_hour', ['hour' => $lab]) ?>"<?= $dis ?>></td>
                    <td data-label="<?= __e('ppr.logging.co_min') ?>"><input type="number" min="0" max="60" step="0.5" inputmode="decimal" data-f="coMin" value="<?= $hr['coMin'] > 0 ? $h($hr['coMin']) : '' ?>" aria-label="<?= __e('ppr.logging.co_hour', ['hour' => $lab]) ?>"<?= $dis ?>></td>
                    <td data-label="<?= __e('ppr.logging.dt_min') ?>"><input type="number" min="0" max="60" step="0.5" inputmode="decimal" data-f="dtMin" value="<?= $hr['dtMin'] > 0 ? $h($hr['dtMin']) : '' ?>" aria-label="<?= __e('ppr.logging.dt_hour', ['hour' => $lab]) ?>"<?= $dis ?>></td>
                    <td data-label="<?= __e('ppr.logging.dt_reason') ?>"><select data-f="dtCode" aria-label="<?= __e('ppr.logging.reason_hour', ['hour' => $lab]) ?>"<?= $dis ?>>
                        <option value=""><?= __e('ppr.logging.no_reason') ?></option>
                        <?php foreach ($ref['downtime'] as $c): ?><option value="<?= $h($c['id']) ?>"<?= $c['id'] === $hr['dtCode'] ? ' selected' : '' ?>><?= $h($c['code'] . ' · ' . $c['name']) ?></option><?php endforeach; ?>
                    </select></td>
                    <td data-label="<?= __e('ppr.logging.run_min') ?>" class="ppr-num" data-c="run"><?= $h($num($hr['netSeconds'] / 60)) ?></td>
                    <td data-label="<?= __e('ppr.rpt.pace') ?>"><span class="ppr-band is-<?= $hb ?>" data-c="band"><?= __e($bandKey($hb, $model['targetUphMin'], $model['targetUphMax'])) ?></span>
                        <span class="ppr-sub ppr-num" data-c="uph"><?= __e('ppr.rpt.uph', ['n' => $num($hr['uph'], 1)]) ?></span></td>
                    <td data-label="<?= __e('ppr.logging.note') ?>"><input type="text" maxlength="500" data-f="note" value="<?= $h($hr['note']) ?>" aria-label="<?= __e('ppr.logging.note_hour', ['hour' => $lab]) ?>"<?= $dis ?>></td>
                    <td class="pcm-row-actions"><?php if ($model['canEdit']): ?><button type="button" class="pill-btn pill-sm" data-pprl-save disabled><?= __e('ppr.logging.save') ?></button><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <datalist id="pprlProducts"><?php foreach ($ref['products'] as $p): ?><option value="<?= $h($p['label']) ?>"></option><?php endforeach; ?></datalist>

        <?php if ($model['canEdit']): ?>
        <div class="ppr-wb-actions pprl-actions">
            <form method="POST" action="<?= $h($self) ?>" id="pprlOvertime" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="overtime"><input type="hidden" name="id" value="<?= $h($model['id']) ?>">
                <?php foreach (['date', 'shift', 'line'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <button type="button" class="pill-btn" data-pprl-submit="pprlOvertime" data-confirm="<?= __e('ppr.logging.confirm_overtime') ?>" data-confirm-btn="<?= __e('ppr.logging.overtime') ?>">+ <?= __e('ppr.logging.overtime') ?></button>
            </form>
            <form method="POST" action="<?= $h($self) ?>" id="pprlClose" class="pcm-inline-form">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="close"><input type="hidden" name="id" value="<?= $h($model['id']) ?>">
                <?php foreach (['date', 'shift', 'line'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <button type="button" class="pill-btn pill-success" data-pprl-submit="pprlClose" data-confirm="<?= __e($model['mine'] ? 'ppr.logging.confirm_close' : 'ppr.logging.confirm_close_other', ['name' => $model['openedByName']]) ?>" data-confirm-btn="<?= __e('ppr.logging.close') ?>"><?= __e('ppr.logging.close') ?></button>
            </form>
            <span class="grow"></span>
            <?php if ($model['supervise']): ?>
            <form method="POST" action="<?= $h($self) ?>" id="pprlArchive" class="pcm-inline-form pprl-archive">
                <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= $h($model['id']) ?>">
                <?php foreach (['date', 'shift', 'line'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
                <input type="text" name="reason" maxlength="400" placeholder="<?= __e('ppr.logging.reason_ph') ?>" aria-label="<?= __e('ppr.logging.reason') ?>">
                <button type="button" class="pill-btn pill-danger" data-pprl-submit="pprlArchive" data-discard="1" data-confirm="<?= __e('ppr.logging.confirm_archive') ?>" data-confirm-btn="<?= __e('ppr.logging.archive') ?>"><?= __e('ppr.logging.archive') ?></button>
            </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <script type="application/json" id="pprlModel" nonce="<?= WCC_CN ?>"><?= json_encode($model, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>
        <script type="application/json" id="pprlRef" nonce="<?= WCC_CN ?>"><?= json_encode($ref, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?></script>

<?php elseif ($startForm !== null): /* -------------------------------------- no open WorkBlock: start one */ ?>
        <h3 class="pprl-sub-h"><?= __e('ppr.logging.start_title') ?></h3>
        <?php if (!$row['on']): ?><p class="ppr-hint"><?= __e('ppr.logging.start_turns_on') ?></p><?php endif; ?>
        <?php if ($startForm['projects'] === []): ?>
            <p class="pcm-notice is-err" role="status"><?= __e('ppr.logging.no_project_for_line') ?></p>
        <?php else: ?>
        <?php if ($startForm['schedule'] !== []): ?>
            <div class="pprl-sched" aria-label="<?= __e('ppr.logging.scheduled') ?>"><span class="ppr-muted"><?= __e('ppr.logging.scheduled') ?></span>
                <?php foreach ($startForm['schedule'] as $i => $s): ?><button type="button" class="pcm-chip is-info pprl-chip" data-pprl-sched data-product="<?= $h($s['productId']) ?>" data-qty="<?= $h($s['expectedQty']) ?>"><?= $h($s['label']) ?> · <?= $h($num($s['expectedQty'])) ?></button><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <form method="POST" action="<?= $h($self) ?>" class="pcm-form pprl-start" id="pprlStart">
            <input type="hidden" name="csrf" value="<?= $h(wcc_csrf_token()) ?>"><input type="hidden" name="action" value="open">
            <?php foreach (['date', 'shift', 'line'] as $c): ?><input type="hidden" name="<?= $c ?>" value="<?= $h($ctx[$c]) ?>"><?php endforeach; ?>
            <label><?= __e('ppr.logging.project') ?>
                <select name="project" required data-pprl-project>
                    <?php foreach ($startForm['projects'] as $pid): ?><option value="<?= $h($pid) ?>"><?= $h($projName((string)$pid)) ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppr.logging.find_product') ?>
                <input type="search" data-pprl-product-filter placeholder="<?= __e('ppr.logging.find_product_ph') ?>" autocomplete="off"></label>
            <label class="full"><?= __e('ppr.logging.product') ?>
                <select name="product" required data-pprl-product size="6">
                    <?php foreach ($startForm['products'] as $p): ?><option value="<?= $h($p['id']) ?>" data-project="<?= $h($p['projectId']) ?>"<?= $p['id'] === $startForm['product'] ? ' selected' : '' ?>><?= $h($p['label']) ?><?= $p['min'] !== null || $p['max'] !== null ? ' (' . $h($num($p['min'])) . '–' . $h($num($p['max'])) . ')' : '' ?></option><?php endforeach; ?>
                </select></label>
            <label><?= __e('ppr.logging.plan_qty') ?>
                <input type="number" name="plan" min="0" step="any" inputmode="decimal" value="<?= $h($startForm['plan'] ?? '') ?>" data-pprl-plan>
                <span class="hint"><?= __e($startForm['schedule'] !== [] ? 'ppr.logging.plan_from_schedule' : 'ppr.logging.plan_hint') ?></span></label>
            <label><?= __e('ppr.logging.start_at') ?>
                <input type="datetime-local" name="start" value="<?= $h($startForm['start']) ?>">
                <span class="hint"><?= __e('ppr.logging.start_hint') ?></span></label>
            <div class="full"><button type="submit" class="pill-btn pill-success"><?= __e('ppr.logging.start_btn') ?></button></div>
        </form>
        <?php endif; ?>
<?php elseif ($row['blocks'] === []): ?>
        <p class="pcm-empty"><?= __e('ppr.logging.nothing_here') ?></p>
<?php endif; ?>
    </section>
<?php endif; ?>
    <p class="ppr-hint"><?= __e('ppr.dashboard.updated', ['time' => wcc_date('H:i:s')]) ?> · <?= __e('ppr.rpt.band_help') ?></p>
</main>

<div class="wcc-modal" id="pprlFindsModal" role="dialog" aria-modal="true" aria-labelledby="pprlFindsTitle">
    <div class="wcc-modal-content wcc-modal-md">
        <div class="wcc-modal-header">
            <h3 id="pprlFindsTitle"><?= __e('ppr.logging.finds_title') ?></h3>
            <button type="button" class="wcc-close-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('pprlFindsModal')" aria-label="<?= __e('btn.close') ?>">✕</button>
        </div>
        <div class="pcm-modal-body">
            <p class="ppr-hint"><?= __e('ppr.logging.finds_hint') ?></p>
            <div id="pprlFindsRows" class="pprl-finds-rows"></div>
            <p id="pprlFindsErr" class="pcm-notice is-err" role="alert" hidden></p>
        </div>
        <div class="wcc-modal-footer">
            <button type="button" class="pill-btn" data-cn="<?= WCC_CN ?>" data-on-click="closeWccModal('pprlFindsModal')"><?= __e('ppr.logging.later') ?></button>
            <button type="button" class="pill-btn pill-success" id="pprlFindsApply"><?= __e('ppr.logging.finds_apply') ?></button>
        </div>
    </div>
</div>
<script src="<?= wcc_asset('/js/ppr-logging.js') ?>" nonce="<?= WCC_CN ?>" defer></script>
</body>
</html>
