<?php
/**
 * Boards (DR-02) - a board's points as an Excel file (inc/xlsx.php): the same filter as the page, every matching point
 * (no paging), one row each. Whoever may read the board may export it; the export is recorded in the audit trail.
 *
 *   /_boards/export.php?id=N[&st=..&q=..]   filters as on /_boards/board.php (inc/boards.php boards_filters())
 *
 * Cells are inline strings, so a title starting with "=" stays text in Excel. A board the reader may not read answers
 * 404, like one that does not exist.
 */
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/csp.php';
require_once __DIR__ . '/../auth.php';
require_perm('boards.view');
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/boards.php';
require_once __DIR__ . '/../inc/xlsx.php';

$pdo     = get_wcc_db_connection();
$self    = (int)$_SESSION['user_id'];
$perms   = boards_perms_of($pdo, $self);
$boardId = boards_int($_GET['id'] ?? null);
$board   = boards_get($pdo, $boardId);
if ($board === null || !boards_access($pdo, $board, $self, $perms)['read']) {
    wcc_user_error(__('boards.err.not_found'), '', 404);
}
$f = boards_filters($_GET);
$list = boards_points($pdo, $board, $f, $self);
$yn = static fn(bool $b): string => $b ? __('boards.export.yes') : '';
$d  = static fn($v): string => $v ? date('Y-m-d', (int)strtotime((string)$v)) : '';
$dt = static fn($v): string => $v ? date('Y-m-d H:i', (int)strtotime((string)$v)) : '';

$rows = [[
    __('boards.export.c_code'), __('boards.f.title'), __('boards.f.area'), __('boards.export.c_status'), __('boards.f.priority'),
    __('boards.f.due'), __('boards.export.c_overdue'), __('boards.f.assignee'), __('boards.detail.author'), __('boards.export.c_locked'),
    __('boards.export.c_tasks_done'), __('boards.export.c_tasks_total'), __('boards.detail.links'), __('boards.detail.comments'),
    __('boards.detail.created'), __('boards.export.c_updated'), __('boards.detail.done'), __('boards.f.detail'),
]];
foreach ($list['rows'] as $p) {
    $rows[] = [
        (string)$p['code'], (string)$p['title'], (string)($p['area'] ?? ''), boards_status_label((string)$p['status']),
        boards_prio_label((int)$p['priority']), $d($p['due_date']), $yn((bool)$p['overdue']),
        $p['assignee_id'] !== null ? (string)$p['assignee_name'] : '', $p['author_id'] !== null ? (string)$p['author_name'] : '',
        $dt($p['locked_at']), (int)$p['tasks_done'], (int)$p['tasks_total'], (int)$p['n_links'], (int)$p['n_comments'],
        $dt($p['created_at']), $dt($p['updated_at']), $dt($p['done_at']), (string)($p['detail'] ?? ''),
    ];
}

boards_audit($pdo, $self, 'boards.export', $boardId, null, null, ['rows' => count($rows) - 1, 'filter' => boards_filter_query($f)]);
$file = 'board_' . preg_replace('/[^A-Za-z0-9]/', '', (string)$board['code']) . '_' . date('Y-m-d') . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo wcc_xlsx_write($rows, (string)$board['code']);
