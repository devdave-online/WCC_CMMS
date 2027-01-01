<?php
/**
 * Boards (DR-02) - a board as a printout (Print, or Save as PDF in the browser's print dialog): its figures and every
 * point matching the page's filter, with subtasks and notes when ?full=1. A standalone page - no navigation - so the
 * printout is the board and nothing else; on every page the board code and "page N of M".
 *
 *   /_boards/print.php?id=N[&full=1][&st=..&q=..]   filters as on /_boards/board.php
 *
 * Whoever may read the board may print it. A board the reader may not read answers 404, like one that does not exist.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../inc/version.php';
require_once __DIR__ . '/../auth.php';
require_perm('boards.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/boards.php';

$pdo     = get_wcc_db_connection();
$self    = (int)$_SESSION['user_id'];
$perms   = boards_perms_of($pdo, $self);
$boardId = boards_int($_GET['id'] ?? null);
$board   = boards_get($pdo, $boardId);
if ($board === null || !boards_access($pdo, $board, $self, $perms)['read']) {
    wcc_user_error(__('boards.err.not_found'), '', 404);
}
wcc_csp_send();
wcc_i18n_boot();

$f      = boards_filters($_GET);
$full   = ($_GET['full'] ?? '') === '1';
$list   = boards_points($pdo, $board, $f, $self);
$counts = boards_counts($pdo, $boardId);
$fq     = boards_filter_query($f);
$e      = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$fmtD   = static fn(?string $d): string => $d ? wcc_date('j M Y', (int)strtotime($d)) : '';
$filterWords = [];
if ($f['st'] !== 'all') { $filterWords[] = $f['st'] === 'notdone' ? __('boards.filter.notdone') : boards_status_label($f['st']); }
if ($f['due'] === 'overdue') { $filterWords[] = __('boards.filter.overdue'); }
if ($f['lock'] === 'locked') { $filterWords[] = __('boards.filter.locked'); } elseif ($f['lock'] === 'unlocked') { $filterWords[] = __('boards.filter.unlocked'); }
if ($f['prio'] > 0) { $filterWords[] = boards_prio_label($f['prio']); }
if ($f['area'] !== '') { $filterWords[] = $f['area']; }
if ($f['q'] !== '') { $filterWords[] = '"' . $f['q'] . '"'; }

/* the page-margin text: a CSS string, every character outside [A-Za-z0-9 ] written as a hex escape - nothing from the
   board can close the string or the rule (the same guard as _pcm/print.php) */
$css = static function (string $s): string {
    return '"' . preg_replace_callback('/[^A-Za-z0-9 ]/u', static fn($m) => '\\' . dechex(mb_ord($m[0], 'UTF-8')) . ' ', $s) . '"';
};
$pageOf = explode("\x01", __('boards.print.page_of', ['n' => "\x01", 'total' => "\x01"]));
$pageCss = count($pageOf) === 3
    ? $css($pageOf[0]) . ' counter(page) ' . $css($pageOf[1]) . ' counter(pages) ' . $css($pageOf[2])
    : 'counter(page) " / " counter(pages)';
?><!DOCTYPE html>
<html lang="<?= $e(wcc_locale()) ?>" dir="<?= $e(wcc_locale_dir()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $e($board['code'] . ' · ' . $board['name'] . ' — ' . __('boards.title')) ?></title>
<link rel="stylesheet" href="<?= $e(wcc_asset('/css/boards-print.css')) ?>">
<style nonce="<?= WCC_CN ?>">
@page {
    size: A4 landscape; margin: 12mm 12mm 16mm;
    @bottom-left  { content: <?= $css($board['code'] . ' · ' . mb_substr((string)$board['name'], 0, 60)) ?>; font: 8pt system-ui, sans-serif; color: #444; }
    @bottom-right { content: <?= $pageCss ?>; font: 8pt system-ui, sans-serif; color: #444; }
}
</style>
</head>
<body class="brdp">
<div class="brdp-bar">
    <a href="/_boards/board.php?id=<?= $boardId ?><?= $fq !== '' ? '&amp;' . $e($fq) : '' ?>">← <?= __e('boards.print.back') ?></a>
    <button type="button" id="brdPrintBtn"><?= __e('boards.print.button') ?></button>
    <a href="/_boards/print.php?id=<?= $boardId ?><?= $fq !== '' ? '&amp;' . $e($fq) : '' ?><?= $full ? '' : '&amp;full=1' ?>"><?= __e($full ? 'boards.print.compact' : 'boards.print.full') ?></a>
    <span><?= __e('boards.print.hint') ?></span>
</div>
<main class="brdp-sheet" data-brd-print="<?= $boardId ?>">
    <header class="brdp-head">
        <h1><?= $e($board['name']) ?> <span class="brdp-code"><?= $e($board['code']) ?></span></h1>
        <p><?= $e(boards_scope_label($board, boards_scope_options($pdo))) ?> · <?= __e('boards.print.owner', ['name' => boards_user_name($pdo, (int)($board['owner_id'] ?? 0)) ?: '—']) ?></p>
        <p class="brdp-figs"><b><?= (int)$counts['pct'] ?>%</b> · <?= __e('boards.index.done_of', ['done' => $counts['done'], 'total' => $counts['all'] - $counts['parked']]) ?>
            · <?= (int)$counts['active'] ?> <?= __e('boards.fig.active') ?> · <?= (int)$counts['overdue'] ?> <?= __e('boards.fig.overdue') ?> · <?= (int)$counts['parked'] ?> <?= __e('boards.fig.parked') ?></p>
        <?php if ($filterWords !== []): ?><p class="brdp-filter"><?= __e('boards.print.filter', ['filter' => implode(' · ', $filterWords)]) ?></p><?php endif; ?>
    </header>
    <table class="brdp-table">
        <thead><tr>
            <th><?= __e('boards.export.c_code') ?></th><th><?= __e('boards.f.title') ?></th><th><?= __e('boards.export.c_status') ?></th>
            <th><?= __e('boards.f.priority') ?></th><th><?= __e('boards.f.due') ?></th><th><?= __e('boards.f.assignee') ?></th><th><?= __e('boards.detail.tasks') ?></th>
        </tr></thead>
        <tbody>
        <?php if ($list['rows'] === []): ?><tr><td colspan="7"><?= __e('boards.board.no_match') ?></td></tr><?php endif; ?>
        <?php foreach ($list['rows'] as $p): $st = (string)$p['status']; ?>
            <tr class="is-<?= $e($st) ?><?= $p['overdue'] ? ' is-overdue' : '' ?>" data-point="<?= (int)$p['point_id'] ?>">
                <td class="brdp-mono"><?= $e($p['code']) ?></td>
                <td dir="auto"><?= $e($p['title']) ?><?= (string)($p['area'] ?? '') !== '' ? ' <span class="brdp-area">' . $e($p['area']) . '</span>' : '' ?>
                    <?php if ($full):
                        if ((string)($p['detail'] ?? '') !== ''): ?><div class="brdp-notes" dir="auto"><?= nl2br($e($p['detail'])) ?></div><?php endif;
                        $tasks = boards_tasks_of($pdo, (int)$p['point_id']);
                        if ($tasks !== []): ?><ul class="brdp-tasks"><?php foreach ($tasks as $t): ?><li><?= $t['done_at'] !== null ? '☑' : '☐' ?> <?= $e($t['title']) ?></li><?php endforeach; ?></ul><?php endif;
                    endif; ?></td>
                <td><?= $e(boards_status_label($st)) ?><?= $p['locked_at'] !== null && $st !== 'done' ? ' · 🔒' : '' ?></td>
                <td><?= $e(boards_prio_label((int)$p['priority'])) ?></td>
                <td><?= $p['due_date'] !== null ? ($p['overdue'] ? '⚠ ' : '') . $e($fmtD((string)$p['due_date'])) : '—' ?></td>
                <td><?= $p['assignee_id'] !== null ? $e($p['assignee_name']) : '—' ?></td>
                <td class="brdp-mono"><?= (int)$p['tasks_total'] > 0 ? (int)$p['tasks_done'] . '/' . (int)$p['tasks_total'] : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="brdp-meta"><?= __e('boards.print.printed_by', ['name' => boards_user_name($pdo, $self), 'date' => wcc_date('j M Y, H:i')]) ?> · <?= $e(__n('boards.print.points', count($list['rows']))) ?></p>
</main>
<script nonce="<?= WCC_CN ?>">
document.getElementById('brdPrintBtn').addEventListener('click', function () { window.print(); });
</script>
</body>
</html>
