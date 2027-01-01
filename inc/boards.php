<?php
/**
 * Boards (DR-02, David's grill answers 2026-10-28) - every rule in one place.
 *
 * A board belongs to one scope (a workshop, a line, a project, anything else) and has ONE owner, who adds members and
 * viewers. Members add points and work the ones assigned to them; viewers read. A point has one assignee, and its author
 * owns it: the author - while still on the board - the board owner and holders of boards.admin lock it (= agreed: the
 * assignee may start), close it (Done), park it, reopen it, edit it while it is unlocked, and delete it.
 *
 *   status   open -> in_progress -> done, or parked. In progress needs the lock (lock = ready, the template board's
 *            rule); done needs every subtask done ("done of all"), and ticking the last one closes the point; parking
 *            unlocks; unlocking a point in progress puts it back to open. The database holds the same lock rule.
 *            The assignee starts the point and ticks its subtasks; closing it by hand (Done), parking and reopening it
 *            are its owner's - so the assignee's way to Done is finishing every part.
 *   bells   the assignee when a point is locked, the author when it is done, the author on a new comment - through the
 *            event registry (inc/notify_events.php), and only ever to someone who can read the board, whatever audience
 *            a site configures.
 *   writes   one transaction each, pinned to the version of the point the page showed (a stale page is refused, never
 *            overwritten), audited in audit_log (entity_type 'board', entity_id the board, entity_label the point
 *            code), and counted in boards.rev - what the page's one-minute check compares (api/boards/stamp.php).
 *   reading  nobody reads a board who is not on it, except holders of boards.admin; a board or point that exists but
 *            cannot be read answers "not found", like one that does not exist.
 *
 * Functions take the acting user and that user's resolved permissions explicitly; nothing here reads the session. Each
 * write answers ['ok' => bool, 'error' => code, ...]; boards_err_text() turns a code into a sentence.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/../rbac.php';

const BOARDS_STATUSES   = ['open', 'in_progress', 'done', 'parked'];
const BOARDS_PRIORITIES = [1, 2, 3];                       /* 1 high, 2 normal, 3 low: ascending = most urgent first */
const BOARDS_SCOPES     = ['workshop', 'line', 'project', 'other'];
const BOARDS_ROLES      = ['member', 'viewer'];            /* the owner is boards.owner_id */
const BOARDS_MAX        = ['name' => 120, 'description' => 1000, 'title' => 200, 'detail' => 4000, 'area' => 60,
                           'task' => 200, 'tasks' => 50, 'links' => 30, 'comment' => 2000, 'batch' => 500];
const BOARDS_SORTS      = ['due', 'prio', 'code', 'updated', 'status', 'title'];
const BOARDS_PAGE_SIZES = ['25', '50', '100', '250', 'all'];
/* what the pages answer in their X-WCC-Board-Result header and notice: written from these lists, never from the request */
const BOARDS_PAGE_ACTIONS = ['create', 'point_add', 'point_edit', 'point_lock', 'point_unlock', 'point_status', 'point_delete', 'task_add',
                             'task_toggle', 'task_remove', 'link_add', 'link_remove', 'comment_add', 'batch', 'member_add', 'member_role',
                             'member_remove', 'handover', 'board_edit', 'board_archive', 'board_unarchive', 'board_delete'];
const BOARDS_ERRORS = ['not_found', 'not_allowed', 'archived', 'stale', 'locked', 'not_locked', 'tasks_open', 'no_assignee', 'bad_assignee',
                       'not_lockable', 'bad_title', 'bad_text', 'bad_area', 'bad_date', 'bad_priority', 'bad_status', 'too_many_tasks',
                       'too_many_links', 'bad_link_type', 'link_not_found', 'link_no_access', 'duplicate_link', 'empty_comment', 'bad_name',
                       'name_taken', 'bad_code', 'code_taken', 'bad_scope', 'scope_taken', 'bad_user', 'cannot_open', 'is_owner', 'bad_role',
                       'has_open_points', 'not_member', 'not_empty', 'nothing_selected', 'bad_action', 'failed'];

/**
 * What a point may link to, and who may see each kind of record: any one of 'see' (the permission of the page the
 * record opens on). A reader without it sees the kind and the reference only, never the record's own text.
 */
const BOARDS_LINK_TYPES = [
    'ticket'         => ['see' => ['view_tickets', 'view_history']],
    'work_order'     => ['see' => ['view_work_orders']],
    'equipment'      => ['see' => ['view_equipment']],
    'tooling'        => ['see' => ['view_toolings']],
    'part'           => ['see' => ['view_inventory']],
    'purchase_order' => ['see' => ['approve_purchase_orders', 'fulfill_purchase_orders', 'view_purchase_requests']],
    'ppr_log'        => ['see' => ['ppr.view']],
    'ppcl_record'    => ['see' => ['ppcl.records.view', 'ppcl.execute']],
];

/* ------------------------------------------------------------------ people and permissions */

/** wcc_get_permissions() for a users row, remembered per (role level, personal exceptions): a picker asks for every account. */
function boards_row_perms(array $u): array
{
    static $memo = [];
    $json = isset($u['permissions_json']) ? (string)$u['permissions_json'] : null;
    $key = (int)($u['role_level'] ?? 0) . '|' . ($json === null ? '-' : md5($json));
    if (!isset($memo[$key])) {
        $memo[$key] = wcc_get_permissions((int)($u['role_level'] ?? 0), $json);
    }
    return $memo[$key];
}

/** Resolved permissions of any account, fresh from the database; an inactive or unknown account holds none (fail closed). */
function boards_perms_of(PDO $pdo, int $userId): array
{
    if ($userId <= 0) { return []; }
    $st = $pdo->prepare('SELECT role_level, permissions_json, status FROM users WHERE user_id = ?');
    $st->execute([$userId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($u) || (string)$u['status'] !== 'active') { return []; }
    return wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] === null ? null : (string)$u['permissions_json']);
}

/** A person's display name in SQL: full name, else user name. $alias is a code literal, never request data. */
function boards_name_sql(string $alias): string
{
    return "COALESCE(NULLIF(TRIM($alias.full_name), ''), $alias.username)";
}

function boards_user_name(PDO $pdo, int $uid): string
{
    if ($uid <= 0) { return ''; }
    $st = $pdo->prepare('SELECT ' . boards_name_sql('u') . ' FROM users u WHERE u.user_id = ?');
    $st->execute([$uid]);
    $n = $st->fetchColumn();
    return is_string($n) ? $n : '';
}

/** Today on the database clock: due dates are judged on it, like every time the database stamps. */
function boards_today(PDO $pdo): string
{
    static $today = null;
    if ($today === null) {
        $today = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
    }
    return $today;
}

function boards_date_add(string $ymd, int $days): string
{
    return (new DateTimeImmutable($ymd))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/* ------------------------------------------------------------------ boards and who may do what */

function boards_get(PDO $pdo, int $boardId, bool $forUpdate = false): ?array
{
    if ($boardId <= 0) { return null; }
    $st = $pdo->prepare('SELECT * FROM boards WHERE board_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$boardId]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($b) ? $b : null;
}

/** 'owner', 'member', 'viewer' or null - the person's place on the board. */
function boards_role_of(PDO $pdo, array $board, int $uid): ?string
{
    if ($uid <= 0) { return null; }
    if ((int)($board['owner_id'] ?? 0) === $uid) { return 'owner'; }
    $st = $pdo->prepare('SELECT role FROM board_members WHERE board_id = ? AND user_id = ?');
    $st->execute([(int)$board['board_id'], $uid]);
    $r = $st->fetchColumn();
    return is_string($r) && in_array($r, BOARDS_ROLES, true) ? $r : null;
}

/**
 * What a person may do on a board. Everything needs boards.view; boards.admin reads and manages every board.
 *   read        see the board, its points, comments and links; export and print it
 *   contribute  add points and comments: the owner and members (and boards.admin) - never on an archived board
 *   manage      the board itself: members, settings, archive (the owner; boards.admin)
 * @return array{role:?string, admin:bool, read:bool, open:bool, contribute:bool, manage:bool}
 */
function boards_access(PDO $pdo, array $board, int $uid, array $perms): array
{
    $view  = !empty($perms['boards.view']);
    $admin = $view && !empty($perms['boards.admin']);
    $role  = $view ? boards_role_of($pdo, $board, $uid) : null;
    $read  = $view && ($admin || $role !== null);
    $open  = ($board['archived_at'] ?? null) === null;
    return [
        'role'       => $role,
        'admin'      => $admin,
        'read'       => $read,
        'open'       => $open,
        'contribute' => $read && $open && ($admin || $role === 'owner' || $role === 'member'),
        'manage'     => $read && ($admin || $role === 'owner'),
    ];
}

/**
 * What a person may do with one point, given boards_access() for its board.
 *   manage   the point's owner - its author while still on the board as owner or member - the board owner, boards.admin:
 *            lock, unlock, close (Done), park, reopen, edit, delete (David: "the owner of a point is its author, who locks
 *            and closes it")
 *   edit     manage, while the point is unlocked (locking freezes it, as on the template board)
 *   work     managers, and the assignee while the point is locked and not yet closed: start, back to open, tick
 *            subtasks - the assignee reaches Done by ticking the last one ("done when all its parts are done")
 *   link     managers and the assignee
 *   comment  the owner, members and boards.admin
 * All of it only on a board that is not archived.
 * @return array{manage:bool, edit:bool, work:bool, link:bool, comment:bool, author:bool, assignee:bool}
 */
function boards_point_rights(array $acc, array $point, int $uid): array
{
    $onBoard  = $acc['role'] === 'owner' || $acc['role'] === 'member';
    $author   = $uid > 0 && (int)($point['author_id'] ?? 0) === $uid;
    $assignee = $uid > 0 && (int)($point['assignee_id'] ?? 0) === $uid;
    $locked   = ($point['locked_at'] ?? null) !== null;
    $working  = in_array((string)($point['status'] ?? ''), ['open', 'in_progress'], true);
    $live     = $acc['read'] && $acc['open'];
    $manage   = $live && ($acc['admin'] || $acc['role'] === 'owner' || ($author && $onBoard));
    return [
        'manage'   => $manage,
        'edit'     => $manage && !$locked,
        'work'     => $live && ($manage || ($assignee && $onBoard && $locked && $working)),
        'link'     => $live && ($manage || ($assignee && $onBoard)),
        'comment'  => $acc['contribute'],
        'author'   => $author,
        'assignee' => $assignee,
    ];
}

/**
 * May the point move to $to? null = yes, else the reason (an error code). The one rule the action and the page's
 * buttons both ask.
 */
function boards_status_check(array $rights, array $point, int $openTasks, string $to): ?string
{
    if (!in_array($to, BOARDS_STATUSES, true)) { return 'bad_status'; }
    $locked = ($point['locked_at'] ?? null) !== null;
    if (!$rights['work']) { return boards_work_refusal($rights, $point); }
    /* closing and parking are the point owner's call; the assignee closes it only by finishing every subtask */
    if (($to === 'done' || $to === 'parked') && !$rights['manage']) { return 'not_allowed'; }
    if ($to === 'in_progress' && !$locked) { return 'not_locked'; }     /* lock = ready: only locked points are started */
    if ($to === 'done' && $openTasks > 0) { return 'tasks_open'; }      /* done when all its parts are done */
    return null;
}

/** Why someone may not work a point: its assignee (on the board) is waiting for the lock; anyone else is not allowed. */
function boards_work_refusal(array $rights, array $point): string
{
    $locked = ($point['locked_at'] ?? null) !== null;
    $working = in_array((string)($point['status'] ?? ''), ['open', 'in_progress'], true);
    return $rights['assignee'] && $rights['link'] && !$locked && $working ? 'not_locked' : 'not_allowed';
}

/** May the point be locked ($lock) or unlocked? null = yes, else the reason. */
function boards_lock_check(array $rights, array $point, bool $assigneeOnBoard, bool $lock): ?string
{
    if (!$rights['manage']) { return 'not_allowed'; }
    if (!$lock) { return null; }
    if (in_array((string)$point['status'], ['done', 'parked'], true)) { return 'not_lockable'; }
    if (($point['assignee_id'] ?? null) === null) { return 'no_assignee'; }     /* lock = assigned and agreed */
    if (!$assigneeOnBoard) { return 'bad_assignee'; }
    return null;
}

function boards_point_code(array $board, array $point): string
{
    return (string)$board['code'] . '-' . (int)$point['seq'];
}

/* ------------------------------------------------------------------ plumbing */

/** Run $fn in a transaction: commit when it answers ok, roll back when it refuses or throws. */
function boards_tx(PDO $pdo, callable $fn): array
{
    $own = !$pdo->inTransaction();
    if ($own) { $pdo->beginTransaction(); }
    try {
        $r = $fn();
        if ($own) {
            if (!empty($r['ok'])) { $pdo->commit(); } else { $pdo->rollBack(); }
        }
        return $r;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC boards] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        return ['ok' => false, 'error' => 'failed'];
    }
}

/** One audit row in the shared audit_log, on the database clock. Point events carry the point code as entity_label. */
function boards_audit(PDO $pdo, int $actor, string $action, int $boardId, ?string $label, $before = null, $after = null, ?string $notes = null): void
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    try {
        $pdo->prepare("INSERT INTO audit_log (module, actor_user_id, action, entity_type, entity_id, entity_label, before_json, after_json, notes)
                       VALUES ('cmms', ?, ?, 'board', ?, ?, ?, ?, ?)")
            ->execute([$actor > 0 ? $actor : null, $action, (string)$boardId, $label,
                       $before === null ? null : json_encode($before, $flags),
                       $after === null ? null : json_encode($after, $flags), $notes]);
    } catch (Throwable $e) {
        error_log('[WCC boards audit] ' . $action . ': ' . $e->getMessage());
    }
}

/** Every write adds one to the board's revision - what the page's one-minute check compares. */
function boards_bump(PDO $pdo, int $boardId): void
{
    $pdo->prepare('UPDATE boards SET rev = rev + 1 WHERE board_id = ?')->execute([$boardId]);
}

function boards_rev(PDO $pdo, int $boardId): int
{
    $st = $pdo->prepare('SELECT rev FROM boards WHERE board_id = ?');
    $st->execute([$boardId]);
    return (int)$st->fetchColumn();
}

/** A one-line text: control characters out, trimmed, 1..$max characters; null when empty, too long or not UTF-8. */
function boards_clean_line(mixed $v, int $max): ?string
{
    if (!is_string($v) && !is_int($v)) { return null; }
    $s = (string)$v;
    if (!mb_check_encoding($s, 'UTF-8')) { return null; }
    $s = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
    return ($s === '' || mb_strlen($s) > $max) ? null : $s;
}

/** Free text keeping its line breaks: '' when empty, null when too long, not text or not UTF-8. */
function boards_clean_text(mixed $v, int $max): ?string
{
    if ($v === null) { return ''; }
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) { return null; }
    $s = str_replace(["\r\n", "\r"], "\n", $v);
    $s = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s));
    return mb_strlen($s) > $max ? null : $s;
}

/** An optional short label (the point's area): '' when empty, null when too long. */
function boards_clean_optional_line(mixed $v, int $max): ?string
{
    if ($v === null || $v === '') { return ''; }
    if (is_string($v) && trim($v) === '') { return ''; }
    return boards_clean_line($v, $max);
}

/** A due date: '' when empty, 'Y-m-d' when valid, null when not. */
function boards_clean_date(mixed $v): ?string
{
    if ($v === null || $v === '') { return ''; }
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) { return null; }
    $y = (int)$m[1];
    if ($y < 2000 || $y > 2100 || !checkdate((int)$m[2], (int)$m[3], $y)) { return null; }
    return $v;
}

function boards_clean_priority(mixed $v): ?int
{
    if (is_int($v)) { $p = $v; }
    elseif (is_string($v) && ctype_digit($v)) { $p = (int)$v; }
    else { return null; }
    return in_array($p, BOARDS_PRIORITIES, true) ? $p : null;
}

/** A positive id from a form value, else 0. */
function boards_int(mixed $v): int
{
    if (is_int($v)) { return max(0, $v); }
    return is_string($v) && $v !== '' && strlen($v) <= 10 && ctype_digit($v) ? (int)$v : 0;
}

/**
 * Subtasks typed one per line: list of titles, or null when one is too long or there are too many.
 * @return list<string>|null
 */
function boards_clean_task_lines(mixed $v): ?array
{
    if ($v === null || $v === '') { return []; }
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) { return null; }
    $out = [];
    foreach (preg_split('/\R/u', $v) ?: [] as $line) {
        $t = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $line));
        if ($t === '') { continue; }
        if (mb_strlen($t) > BOARDS_MAX['task']) { return null; }
        $out[] = $t;
    }
    return count($out) > BOARDS_MAX['tasks'] ? null : $out;
}

/* ------------------------------------------------------------------ scopes */

/** @return array{workshop: array<int,string>, line: array<int,string>} */
function boards_scope_options(PDO $pdo): array
{
    $o = ['workshop' => [], 'line' => []];
    try {
        foreach ($pdo->query('SELECT workshop_id, name FROM workshops ORDER BY display_order, name')->fetchAll(PDO::FETCH_NUM) as $r) {
            $o['workshop'][(int)$r[0]] = (string)$r[1];
        }
        foreach ($pdo->query('SELECT l.line_id, l.name, w.name FROM production_lines l LEFT JOIN workshops w ON w.workshop_id = l.workshop_id
                               ORDER BY w.display_order, w.name, l.name')->fetchAll(PDO::FETCH_NUM) as $r) {
            $o['line'][(int)$r[0]] = ($r[2] !== null ? (string)$r[2] . ' · ' : '') . (string)$r[1];
        }
    } catch (Throwable $e) {
        error_log('[WCC boards] scope options: ' . $e->getMessage());
    }
    return $o;
}

/** What the board is about, in the reader's language. A workshop or line removed since shows as removed. */
function boards_scope_label(array $board, array $options): string
{
    $t = (string)$board['scope_type'];
    if ($t === 'workshop' || $t === 'line') {
        $name = $options[$t][(int)($board['scope_ref'] ?? 0)] ?? __('boards.scope.removed');
        return __($t === 'workshop' ? 'boards.scope.workshop_named' : 'boards.scope.line_named', ['name' => $name]);
    }
    return $t === 'project' ? __('boards.scope.project') : __('boards.scope.other');
}

/** A free point code prefix for a board name: initials, else the first letters, made unique by a number. */
function boards_code_suggest(PDO $pdo, string $name): string
{
    $ascii = strtoupper((string)preg_replace('/[^A-Za-z0-9]+/', ' ', $name));
    $words = array_values(array_filter(explode(' ', $ascii), static fn(string $w): bool => $w !== ''));
    $base = '';
    if (count($words) >= 2) {
        foreach (array_slice($words, 0, 4) as $w) { $base .= $w[0]; }
    } elseif ($words !== []) {
        $base = substr((string)$words[0], 0, 4);
    }
    if ($base === '' || !ctype_alpha($base[0])) { $base = 'B' . $base; }
    $base = substr($base, 0, 6);
    if (strlen($base) < 2) { $base .= 'D'; }
    $st = $pdo->prepare('SELECT COUNT(*) FROM boards WHERE code = ?');
    for ($n = 1; $n < 100; $n++) {
        $code = $n === 1 ? $base : substr($base, 0, 8 - strlen((string)$n)) . $n;
        $st->execute([$code]);
        if ((int)$st->fetchColumn() === 0) { return $code; }
    }
    return 'B' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
}

/* ------------------------------------------------------------------ boards: create, change, archive, delete */

/**
 * Create a board (boards.create); the creator owns it. One open board per workshop and per line; names are unique among
 * open boards; the code - the prefix of every point code - is unique for good, so a code on an old printout stays unambiguous.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_create(PDO $pdo, int $actor, array $perms, array $in): array
{
    if (empty($perms['boards.view']) || empty($perms['boards.create'])) { return ['ok' => false, 'error' => 'not_allowed']; }
    $name = boards_clean_line($in['name'] ?? null, BOARDS_MAX['name']);
    if ($name === null) { return ['ok' => false, 'error' => 'bad_name']; }
    $desc = boards_clean_text($in['description'] ?? '', BOARDS_MAX['description']);
    if ($desc === null) { return ['ok' => false, 'error' => 'bad_text']; }
    $scope = is_string($in['scope_type'] ?? null) && in_array($in['scope_type'], BOARDS_SCOPES, true) ? (string)$in['scope_type'] : '';
    if ($scope === '') { return ['ok' => false, 'error' => 'bad_scope']; }
    $ref = null;
    if ($scope === 'workshop' || $scope === 'line') {
        $ref = boards_int($in[$scope === 'workshop' ? 'workshop_id' : 'line_id'] ?? null);
        if ($ref <= 0 || !isset(boards_scope_options($pdo)[$scope][$ref])) { return ['ok' => false, 'error' => 'bad_scope']; }
    }
    $code = is_string($in['code'] ?? null) ? strtoupper(trim((string)$in['code'])) : '';
    if ($code !== '' && !preg_match('/^[A-Z][A-Z0-9]{1,7}$/', $code)) { return ['ok' => false, 'error' => 'bad_code']; }

    return boards_tx($pdo, static function () use ($pdo, $actor, $name, $desc, $scope, $ref, $code): array {
        if ($ref !== null) {
            $st = $pdo->prepare('SELECT board_id FROM boards WHERE scope_type = ? AND scope_ref = ? AND archived_at IS NULL FOR UPDATE');
            $st->execute([$scope, $ref]);
            if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'scope_taken']; }
        }
        $st = $pdo->prepare('SELECT board_id FROM boards WHERE name = ? AND archived_at IS NULL FOR UPDATE');
        $st->execute([$name]);
        if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'name_taken']; }
        if ($code === '') {
            $code = boards_code_suggest($pdo, $name);
        } else {
            $st = $pdo->prepare('SELECT board_id FROM boards WHERE code = ? FOR UPDATE');
            $st->execute([$code]);
            if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'code_taken']; }
        }
        $pdo->prepare('INSERT INTO boards (code, name, description, scope_type, scope_ref, owner_id, created_by, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$code, $name, $desc === '' ? null : $desc, $scope, $ref, $actor, $actor]);
        $id = (int)$pdo->lastInsertId();
        boards_audit($pdo, $actor, 'boards.create', $id, null, null,
            ['name' => $name, 'code' => $code, 'scope_type' => $scope, 'scope_ref' => $ref]);
        return ['ok' => true, 'board_id' => $id];
    });
}

/**
 * Rename a board or change its description: its owner, boards.admin; not while archived.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_update(PDO $pdo, int $actor, array $perms, int $boardId, array $in): array
{
    $name = boards_clean_line($in['name'] ?? null, BOARDS_MAX['name']);
    if ($name === null) { return ['ok' => false, 'error' => 'bad_name']; }
    $desc = boards_clean_text($in['description'] ?? '', BOARDS_MAX['description']);
    if ($desc === null) { return ['ok' => false, 'error' => 'bad_text']; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $name, $desc): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if (!$acc['open']) { return ['ok' => false, 'error' => 'archived']; }
        $st = $pdo->prepare('SELECT board_id FROM boards WHERE name = ? AND archived_at IS NULL AND board_id <> ? FOR UPDATE');
        $st->execute([$name, $boardId]);
        if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'name_taken']; }
        $pdo->prepare('UPDATE boards SET name = ?, description = ?, rev = rev + 1 WHERE board_id = ?')
            ->execute([$name, $desc === '' ? null : $desc, $boardId]);
        boards_audit($pdo, $actor, 'boards.update', $boardId, null,
            ['name' => $board['name'], 'description' => $board['description']], ['name' => $name, 'description' => $desc]);
        return ['ok' => true, 'board_id' => $boardId];
    });
}

/**
 * Archive a board (read-only from then on) or bring it back: its owner, boards.admin. Bringing one back checks again
 * that its workshop or line has no other open board and its name is free.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_set_archived(PDO $pdo, int $actor, array $perms, int $boardId, bool $archive): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $archive): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ($archive === !$acc['open']) { return ['ok' => true, 'board_id' => $boardId, 'unchanged' => true]; }
        if (!$archive) {
            if ($board['scope_ref'] !== null) {
                $st = $pdo->prepare('SELECT board_id FROM boards WHERE scope_type = ? AND scope_ref = ? AND archived_at IS NULL AND board_id <> ? FOR UPDATE');
                $st->execute([$board['scope_type'], (int)$board['scope_ref'], $boardId]);
                if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'scope_taken']; }
            }
            $st = $pdo->prepare('SELECT board_id FROM boards WHERE name = ? AND archived_at IS NULL AND board_id <> ? FOR UPDATE');
            $st->execute([$board['name'], $boardId]);
            if ($st->fetchColumn() !== false) { return ['ok' => false, 'error' => 'name_taken']; }
        }
        $pdo->prepare('UPDATE boards SET archived_at = ' . ($archive ? 'NOW()' : 'NULL') . ', rev = rev + 1 WHERE board_id = ?')->execute([$boardId]);
        boards_audit($pdo, $actor, $archive ? 'boards.archive' : 'boards.unarchive', $boardId, null);
        return ['ok' => true, 'board_id' => $boardId];
    });
}

/**
 * Delete a board with everything on it: boards.admin, or its owner while it holds no point. The audit trail keeps what
 * it was.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_delete(PDO $pdo, int $actor, array $perms, int $boardId): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        $st = $pdo->prepare('SELECT COUNT(*) FROM board_points WHERE board_id = ?');
        $st->execute([$boardId]);
        $points = (int)$st->fetchColumn();
        if (!$acc['admin'] && $points > 0) { return ['ok' => false, 'error' => 'not_empty']; }
        $pdo->prepare('DELETE FROM boards WHERE board_id = ?')->execute([$boardId]);
        boards_audit($pdo, $actor, 'boards.delete', $boardId, null,
            ['name' => $board['name'], 'code' => $board['code'], 'owner_id' => $board['owner_id'], 'points' => $points], null);
        return ['ok' => true];
    });
}

/* ------------------------------------------------------------------ members */

/**
 * Who is on the board: the owner first, then members and viewers by name, each with whether they can still open Boards
 * and how many open points they are assigned.
 * @return list<array{user_id:int, name:string, username:string, role:string, active:bool, can_open:bool, open_points:int}>
 */
function boards_members(PDO $pdo, array $board): array
{
    $bid = (int)$board['board_id'];
    $st = $pdo->prepare("SELECT u.user_id, " . boards_name_sql('u') . " AS name, u.username, u.status, u.role_level, u.permissions_json, x.role,
                                (SELECT COUNT(*) FROM board_points p WHERE p.board_id = ? AND p.assignee_id = u.user_id
                                    AND p.status IN ('open', 'in_progress')) AS open_points
                           FROM (SELECT owner_id AS user_id, 'owner' AS role FROM boards WHERE board_id = ? AND owner_id IS NOT NULL
                                 UNION ALL
                                 SELECT user_id, role FROM board_members WHERE board_id = ?) x
                           JOIN users u ON u.user_id = x.user_id
                          ORDER BY FIELD(x.role, 'owner', 'member', 'viewer'), name");
    $st->execute([$bid, $bid, $bid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $active = (string)$u['status'] === 'active';
        $out[] = [
            'user_id'     => (int)$u['user_id'],
            'name'        => (string)$u['name'],
            'username'    => (string)$u['username'],
            'role'        => (string)$u['role'],
            'active'      => $active,
            'can_open'    => $active && !empty(boards_row_perms($u)['boards.view']),
            'open_points' => (int)$u['open_points'],
        ];
    }
    return $out;
}

/**
 * Who a point may be assigned to: the owner and the members (not viewers), active, able to open Boards.
 * @return array<int, array{user_id:int, name:string, username:string}>
 */
function boards_assignable(PDO $pdo, array $board): array
{
    $out = [];
    foreach (boards_members($pdo, $board) as $m) {
        if ($m['role'] !== 'viewer' && $m['can_open']) {
            $out[$m['user_id']] = ['user_id' => $m['user_id'], 'name' => $m['name'], 'username' => $m['username']];
        }
    }
    return $out;
}

/**
 * The people the member picker offers: inc/people.php's 'boards.member' audience when the site has it (configurable in
 * the Admin Panel), else everyone active - and in both cases only those who can open Boards.
 * @return array<int, array{user_id:int, name:string, username:string}>
 */
function boards_member_candidates(PDO $pdo): array
{
    require_once __DIR__ . '/people.php';
    $rows = wcc_people_rows_for_audience($pdo, 'boards.member');
    $allowed = $rows === null ? null : array_flip(array_map(static fn(array $r): int => (int)$r['user_id'], $rows));
    $out = [];
    foreach ($pdo->query("SELECT u.user_id, " . boards_name_sql('u') . " AS name, u.username, u.role_level, u.permissions_json
                            FROM users u WHERE u.status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $id = (int)$u['user_id'];
        if ($allowed !== null && !isset($allowed[$id])) { continue; }
        if (empty(boards_row_perms($u)['boards.view'])) { continue; }
        $out[$id] = ['user_id' => $id, 'name' => (string)$u['name'], 'username' => (string)$u['username']];
    }
    return $out;
}

/** How many open or started points $userId is assigned on the board. */
function boards_open_assigned(PDO $pdo, int $boardId, int $userId): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM board_points WHERE board_id = ? AND assignee_id = ? AND status IN ('open', 'in_progress')");
    $st->execute([$boardId, $userId]);
    return (int)$st->fetchColumn();
}

/**
 * Add someone to a board, or change their role there: the owner, boards.admin. They must be able to open Boards and be
 * among the people the picker offers. A member with open points assigned stays a member until those are reassigned.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_member_add(PDO $pdo, int $actor, array $perms, int $boardId, int $userId, string $role): array
{
    if (!in_array($role, BOARDS_ROLES, true)) { return ['ok' => false, 'error' => 'bad_role']; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $userId, $role): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if (!$acc['open']) { return ['ok' => false, 'error' => 'archived']; }
        if ($userId <= 0 || (int)($board['owner_id'] ?? 0) === $userId) { return ['ok' => false, 'error' => $userId <= 0 ? 'bad_user' : 'is_owner']; }
        $cand = boards_member_candidates($pdo);
        if (!isset($cand[$userId])) {
            return ['ok' => false, 'error' => boards_perms_of($pdo, $userId) === [] ? 'bad_user' : 'cannot_open'];
        }
        $was = boards_role_of($pdo, $board, $userId);
        if ($was === $role) { return ['ok' => true, 'board_id' => $boardId, 'unchanged' => true]; }
        if ($was === 'member' && $role === 'viewer' && boards_open_assigned($pdo, $boardId, $userId) > 0) {
            return ['ok' => false, 'error' => 'has_open_points'];
        }
        $pdo->prepare('INSERT INTO board_members (board_id, user_id, role, added_by, added_at) VALUES (?, ?, ?, ?, NOW())
                       ON DUPLICATE KEY UPDATE role = VALUES(role)')->execute([$boardId, $userId, $role, $actor]);
        boards_audit($pdo, $actor, $was === null ? 'boards.member.add' : 'boards.member.role', $boardId, null,
            $was === null ? null : ['user_id' => $userId, 'role' => $was],
            ['user_id' => $userId, 'name' => $cand[$userId]['name'], 'role' => $role]);
        boards_bump($pdo, $boardId);
        return ['ok' => true, 'board_id' => $boardId];
    });
}

/**
 * Take someone off a board: the owner, boards.admin. Refused while they have open points assigned there.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_member_remove(PDO $pdo, int $actor, array $perms, int $boardId, int $userId): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $userId): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if (!$acc['open']) { return ['ok' => false, 'error' => 'archived']; }
        $was = boards_role_of($pdo, $board, $userId);
        if ($was === 'owner') { return ['ok' => false, 'error' => 'is_owner']; }
        if ($was === null) { return ['ok' => false, 'error' => 'not_member']; }
        if (boards_open_assigned($pdo, $boardId, $userId) > 0) { return ['ok' => false, 'error' => 'has_open_points']; }
        $pdo->prepare('DELETE FROM board_members WHERE board_id = ? AND user_id = ?')->execute([$boardId, $userId]);
        boards_audit($pdo, $actor, 'boards.member.remove', $boardId, null, ['user_id' => $userId, 'role' => $was],
            ['user_id' => $userId, 'name' => boards_user_name($pdo, $userId)]);
        boards_bump($pdo, $boardId);
        return ['ok' => true, 'board_id' => $boardId];
    });
}

/**
 * Hand the board to one of its members (the owner, boards.admin); the old owner stays on it as a member.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_handover(PDO $pdo, int $actor, array $perms, int $boardId, int $newOwner): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $newOwner): array {
        $board = boards_get($pdo, $boardId, true);
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if (!$acc['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (boards_role_of($pdo, $board, $newOwner) !== 'member') { return ['ok' => false, 'error' => 'not_member']; }
        if (empty(boards_perms_of($pdo, $newOwner)['boards.view'])) { return ['ok' => false, 'error' => 'cannot_open']; }
        $old = (int)($board['owner_id'] ?? 0);
        $pdo->prepare('DELETE FROM board_members WHERE board_id = ? AND user_id = ?')->execute([$boardId, $newOwner]);
        $pdo->prepare('UPDATE boards SET owner_id = ?, rev = rev + 1 WHERE board_id = ?')->execute([$newOwner, $boardId]);
        if ($old > 0) {
            $pdo->prepare("INSERT INTO board_members (board_id, user_id, role, added_by, added_at) VALUES (?, ?, 'member', ?, NOW())
                           ON DUPLICATE KEY UPDATE role = 'member'")->execute([$boardId, $old, $actor]);
        }
        boards_audit($pdo, $actor, 'boards.handover', $boardId, null, ['owner_id' => $old ?: null],
            ['owner_id' => $newOwner, 'name' => boards_user_name($pdo, $newOwner)]);
        return ['ok' => true, 'board_id' => $boardId];
    });
}

/* ------------------------------------------------------------------ points */

function boards_point_get(PDO $pdo, int $pointId, bool $forUpdate = false): ?array
{
    if ($pointId <= 0) { return null; }
    $st = $pdo->prepare('SELECT * FROM board_points WHERE point_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$pointId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($p) ? $p : null;
}

/**
 * A point, its board and what $actor may do with it (the point row locked when $forUpdate). A point on a board $actor
 * cannot read is "not found", the same answer as a point that does not exist.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code] or ['ok' => true, 'board', 'point', 'acc' (boards_access), 'rights' (boards_point_rights)]
 */
function boards_point_context(PDO $pdo, int $pointId, int $actor, array $perms, bool $forUpdate): array
{
    $point = boards_point_get($pdo, $pointId, $forUpdate);
    $board = $point === null ? null : boards_get($pdo, (int)$point['board_id']);
    if ($point === null || $board === null) { return ['ok' => false, 'error' => 'not_found']; }
    $acc = boards_access($pdo, $board, $actor, $perms);
    if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
    return ['ok' => true, 'board' => $board, 'point' => $point, 'acc' => $acc, 'rights' => boards_point_rights($acc, $point, $actor)];
}

function boards_open_tasks(PDO $pdo, int $pointId): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM board_point_tasks WHERE point_id = ? AND done_at IS NULL');
    $st->execute([$pointId]);
    return (int)$st->fetchColumn();
}

/**
 * The point's fields from a form, checked: title, notes, area, priority, due date, assignee (an id or '' for nobody).
 * @return array<string, mixed>  ['ok' => bool, 'error' => code] or ['ok' => true] + title, detail, area, priority, due, assignee (0 = nobody)
 */
function boards_point_fields(array $in): array
{
    $title = boards_clean_line($in['title'] ?? null, BOARDS_MAX['title']);
    if ($title === null) { return ['ok' => false, 'error' => 'bad_title']; }
    $detail = boards_clean_text($in['detail'] ?? '', BOARDS_MAX['detail']);
    if ($detail === null) { return ['ok' => false, 'error' => 'bad_text']; }
    $area = boards_clean_optional_line($in['area'] ?? '', BOARDS_MAX['area']);
    if ($area === null) { return ['ok' => false, 'error' => 'bad_area']; }
    $prio = boards_clean_priority($in['priority'] ?? '2');
    if ($prio === null) { return ['ok' => false, 'error' => 'bad_priority']; }
    $due = boards_clean_date($in['due_date'] ?? '');
    if ($due === null) { return ['ok' => false, 'error' => 'bad_date']; }
    $rawAssignee = $in['assignee_id'] ?? '';
    $assignee = boards_int($rawAssignee);
    if ($assignee === 0 && $rawAssignee !== '' && $rawAssignee !== '0') { return ['ok' => false, 'error' => 'bad_assignee']; }
    return ['ok' => true, 'title' => $title, 'detail' => $detail, 'area' => $area, 'priority' => $prio, 'due' => $due, 'assignee' => $assignee];
}

/**
 * Add a point to a board: its owner and members (boards.admin). The author owns it; it starts open and unlocked
 * ("lock it when it is ready"). Subtasks may come with it, one per line.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_point_create(PDO $pdo, int $actor, array $perms, int $boardId, array $in): array
{
    $f = boards_point_fields($in);
    if (!$f['ok']) { return $f; }
    $tasks = boards_clean_task_lines($in['tasks'] ?? '');
    if ($tasks === null) { return ['ok' => false, 'error' => 'too_many_tasks']; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $boardId, $f, $tasks): array {
        $board = boards_get($pdo, $boardId, true);     /* the row lock serialises the point numbers */
        if ($board === null) { return ['ok' => false, 'error' => 'not_found']; }
        $acc = boards_access($pdo, $board, $actor, $perms);
        if (!$acc['read']) { return ['ok' => false, 'error' => 'not_found']; }
        if (!$acc['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$acc['contribute']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ($f['assignee'] > 0 && !isset(boards_assignable($pdo, $board)[$f['assignee']])) { return ['ok' => false, 'error' => 'bad_assignee']; }
        $seq = (int)$board['next_seq'];
        $pdo->prepare("INSERT INTO board_points (board_id, seq, title, detail, area, status, priority, due_date, author_id, assignee_id, created_at, updated_at)
                       VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?, ?, NOW(), NOW())")
            ->execute([$boardId, $seq, $f['title'], $f['detail'] === '' ? null : $f['detail'], $f['area'] === '' ? null : $f['area'],
                       $f['priority'], $f['due'] === '' ? null : $f['due'], $actor, $f['assignee'] > 0 ? $f['assignee'] : null]);
        $pid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO board_point_tasks (point_id, position, title, created_by, created_at) VALUES (?, ?, ?, ?, NOW())');
        foreach ($tasks as $i => $t) { $ins->execute([$pid, $i + 1, $t, $actor]); }
        $pdo->prepare('UPDATE boards SET next_seq = next_seq + 1, rev = rev + 1 WHERE board_id = ?')->execute([$boardId]);
        $code = (string)$board['code'] . '-' . $seq;
        boards_audit($pdo, $actor, 'boards.point.create', $boardId, $code, null,
            ['title' => $f['title'], 'assignee_id' => $f['assignee'] ?: null, 'priority' => $f['priority'], 'due_date' => $f['due'] ?: null, 'tasks' => count($tasks)]);
        return ['ok' => true, 'board_id' => $boardId, 'point_id' => $pid];
    });
}

/**
 * Change what a point says - title, notes, area, priority, due date, assignee: its managers, while it is unlocked,
 * pinned to the version the page showed.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_point_update(PDO $pdo, int $actor, array $perms, int $pointId, int $version, array $in): array
{
    $f = boards_point_fields($in);
    if (!$f['ok']) { return $f; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $version, $f): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ($p['locked_at'] !== null) { return ['ok' => false, 'error' => 'locked']; }
        if ($f['assignee'] > 0 && $f['assignee'] !== (int)($p['assignee_id'] ?? 0) && !isset(boards_assignable($pdo, $board)[$f['assignee']])) {
            return ['ok' => false, 'error' => 'bad_assignee'];
        }
        $after = ['title' => $f['title'], 'detail' => $f['detail'] === '' ? null : $f['detail'], 'area' => $f['area'] === '' ? null : $f['area'],
                  'priority' => $f['priority'], 'due_date' => $f['due'] === '' ? null : $f['due'], 'assignee_id' => $f['assignee'] > 0 ? $f['assignee'] : null];
        $upd = $pdo->prepare('UPDATE board_points SET title = ?, detail = ?, area = ?, priority = ?, due_date = ?, assignee_id = ?,
                                     updated_at = NOW(), version = version + 1 WHERE point_id = ? AND version = ?');
        $upd->execute([$after['title'], $after['detail'], $after['area'], $after['priority'], $after['due_date'], $after['assignee_id'], $pointId, $version]);
        if ($upd->rowCount() !== 1) { return ['ok' => false, 'error' => 'stale']; }
        $before = [];
        $changed = [];
        foreach ($after as $k => $v) {
            $old = $p[$k] ?? null;
            if ((string)($old ?? '') !== (string)($v ?? '')) { $before[$k] = $old; $changed[$k] = $v; }
        }
        boards_audit($pdo, $actor, 'boards.point.update', (int)$board['board_id'], boards_point_code($board, $p), $before, $changed);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId];
    });
}

/**
 * Lock a point (= assigned and agreed: its assignee may start, and is told) or unlock it (it can be edited again; a
 * point in progress goes back to open). Its managers only, pinned to the version the page showed.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_point_lock(PDO $pdo, int $actor, array $perms, int $pointId, int $version, bool $lock): array
{
    $r = boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $version, $lock): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ($lock === ($p['locked_at'] !== null)) {
            return $c['rights']['manage'] ? ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'unchanged' => true]
                                          : ['ok' => false, 'error' => 'not_allowed'];
        }
        $onBoard = $p['assignee_id'] !== null && isset(boards_assignable($pdo, $board)[(int)$p['assignee_id']]);
        $why = boards_lock_check($c['rights'], $p, $onBoard, $lock);
        if ($why !== null) { return ['ok' => false, 'error' => $why]; }
        if ($lock) {
            $pdo->prepare('UPDATE board_points SET locked_at = NOW(), locked_by = ?, updated_at = NOW(), version = version + 1 WHERE point_id = ?')
                ->execute([$actor, $pointId]);
        } else {
            $pdo->prepare("UPDATE board_points SET locked_at = NULL, locked_by = NULL, status = IF(status = 'in_progress', 'open', status),
                                  updated_at = NOW(), version = version + 1 WHERE point_id = ?")->execute([$pointId]);
        }
        boards_audit($pdo, $actor, $lock ? 'boards.point.lock' : 'boards.point.unlock', (int)$board['board_id'], boards_point_code($board, $p),
            ['status' => $p['status']], ['assignee_id' => $p['assignee_id'] === null ? null : (int)$p['assignee_id']]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'ring' => $lock ? [$board, $p] : null];
    });
    if ($r['ok'] && is_array($r['ring'] ?? null)) { boards_ring($pdo, 'boards.point_locked', $actor, $r['ring'][0], $r['ring'][1]); }
    unset($r['ring']);
    return $r;
}

/**
 * Move a point to another status (boards_status_check() is the rule), pinned to the version the page showed. Done
 * stamps who and when, and tells the author; parking unlocks.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_point_status(PDO $pdo, int $actor, array $perms, int $pointId, int $version, string $to): array
{
    if (!in_array($to, BOARDS_STATUSES, true)) { return ['ok' => false, 'error' => 'bad_status']; }
    $r = boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $version, $to): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ((string)$p['status'] === $to) {
            return $c['rights']['work'] ? ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'unchanged' => true]
                                        : ['ok' => false, 'error' => 'not_allowed'];
        }
        $why = boards_status_check($c['rights'], $p, boards_open_tasks($pdo, $pointId), $to);
        if ($why !== null) { return ['ok' => false, 'error' => $why]; }
        boards_set_status($pdo, $pointId, $to, $actor);
        boards_audit($pdo, $actor, 'boards.point.status', (int)$board['board_id'], boards_point_code($board, $p), ['status' => $p['status']], ['status' => $to]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'ring' => $to === 'done' ? [$board, $p] : null];
    });
    if ($r['ok'] && is_array($r['ring'] ?? null)) { boards_ring($pdo, 'boards.point_done', $actor, $r['ring'][0], $r['ring'][1]); }
    unset($r['ring']);
    return $r;
}

/** Write a status with what goes with it: done stamps who and when (and leaving done clears them); parking unlocks. */
function boards_set_status(PDO $pdo, int $pointId, string $to, int $actor): void
{
    $done = $to === 'done';
    $park = $to === 'parked';
    $pdo->prepare('UPDATE board_points SET status = ?, done_at = ' . ($done ? 'NOW()' : 'NULL') . ', done_by = ?'
                  . ($park ? ', locked_at = NULL, locked_by = NULL' : '') . ', updated_at = NOW(), version = version + 1 WHERE point_id = ?')
        ->execute([$to, $done ? $actor : null, $pointId]);
}

/**
 * Delete a point with its subtasks, links and comments: its managers, pinned to the version the page showed. The audit
 * trail keeps what it was.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_point_delete(PDO $pdo, int $actor, array $perms, int $pointId, int $version): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $version): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        $n = $pdo->prepare('SELECT (SELECT COUNT(*) FROM board_point_tasks WHERE point_id = ?), (SELECT COUNT(*) FROM board_point_links WHERE point_id = ?),
                                   (SELECT COUNT(*) FROM board_point_comments WHERE point_id = ?)');
        $n->execute([$pointId, $pointId, $pointId]);
        $counts = $n->fetch(PDO::FETCH_NUM) ?: [0, 0, 0];
        $pdo->prepare('DELETE FROM board_points WHERE point_id = ?')->execute([$pointId]);
        boards_audit($pdo, $actor, 'boards.point.delete', (int)$board['board_id'], boards_point_code($board, $p),
            ['title' => $p['title'], 'status' => $p['status'], 'author_id' => $p['author_id'], 'assignee_id' => $p['assignee_id'],
             'tasks' => (int)$counts[0], 'links' => (int)$counts[1], 'comments' => (int)$counts[2]], null);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id']];
    });
}

/* ------------------------------------------------------------------ subtasks ("done of all") */

/**
 * Add a subtask: the point's managers, while it is unlocked. A point that was done is open again - it has an open part now.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_task_add(PDO $pdo, int $actor, array $perms, int $pointId, int $version, mixed $title): array
{
    $t = boards_clean_line($title, BOARDS_MAX['task']);
    if ($t === null) { return ['ok' => false, 'error' => 'bad_text']; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $version, $t): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ($p['locked_at'] !== null) { return ['ok' => false, 'error' => 'locked']; }
        $st = $pdo->prepare('SELECT COUNT(*), COALESCE(MAX(position), 0) FROM board_point_tasks WHERE point_id = ?');
        $st->execute([$pointId]);
        $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        if ((int)$row[0] >= BOARDS_MAX['tasks']) { return ['ok' => false, 'error' => 'too_many_tasks']; }
        $pdo->prepare('INSERT INTO board_point_tasks (point_id, position, title, created_by, created_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$pointId, (int)$row[1] + 1, $t, $actor]);
        if ((string)$p['status'] === 'done') {
            boards_set_status($pdo, $pointId, 'open', $actor);
        } else {
            $pdo->prepare('UPDATE board_points SET updated_at = NOW(), version = version + 1 WHERE point_id = ?')->execute([$pointId]);
        }
        boards_audit($pdo, $actor, 'boards.task.add', (int)$board['board_id'], boards_point_code($board, $p), null, ['task' => $t]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId];
    });
}

/**
 * Tick or untick a subtask: whoever may work the point. Ticking the last open one closes the point (done of all, the
 * author is told); ticking one on a locked open point starts it; unticking one on a done point reopens it.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_task_toggle(PDO $pdo, int $actor, array $perms, int $taskId, int $version, bool $done): array
{
    $r = boards_tx($pdo, static function () use ($pdo, $actor, $perms, $taskId, $version, $done): array {
        $st = $pdo->prepare('SELECT * FROM board_point_tasks WHERE task_id = ? FOR UPDATE');
        $st->execute([$taskId]);
        $task = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($task)) { return ['ok' => false, 'error' => 'not_found']; }
        $pointId = (int)$task['point_id'];
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['work']) { return ['ok' => false, 'error' => boards_work_refusal($c['rights'], $p)]; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ($done === ($task['done_at'] !== null)) { return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'unchanged' => true]; }
        $pdo->prepare('UPDATE board_point_tasks SET done_at = ' . ($done ? 'NOW()' : 'NULL') . ', done_by = ? WHERE task_id = ?')
            ->execute([$done ? $actor : null, $taskId]);
        $open = boards_open_tasks($pdo, $pointId);
        $status = (string)$p['status'];
        $locked = $p['locked_at'] !== null;
        $to = $status;
        if ($done && $open === 0 && ($status === 'open' || $status === 'in_progress')) { $to = 'done'; }
        elseif ($done && $status === 'open' && $locked) { $to = 'in_progress'; }
        elseif (!$done && $status === 'done') { $to = $locked ? 'in_progress' : 'open'; }
        if ($to !== $status) {
            boards_set_status($pdo, $pointId, $to, $actor);
        } else {
            $pdo->prepare('UPDATE board_points SET updated_at = NOW(), version = version + 1 WHERE point_id = ?')->execute([$pointId]);
        }
        boards_audit($pdo, $actor, $done ? 'boards.task.done' : 'boards.task.undone', (int)$board['board_id'], boards_point_code($board, $p),
            ['status' => $status], ['task' => (string)$task['title'], 'status' => $to]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'ring' => $to === 'done' && $status !== 'done' ? [$board, $p] : null];
    });
    if ($r['ok'] && is_array($r['ring'] ?? null)) { boards_ring($pdo, 'boards.point_done', $actor, $r['ring'][0], $r['ring'][1]); }
    unset($r['ring']);
    return $r;
}

/**
 * Remove a subtask: the point's managers, while it is unlocked.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_task_remove(PDO $pdo, int $actor, array $perms, int $taskId, int $version): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $taskId, $version): array {
        $st = $pdo->prepare('SELECT * FROM board_point_tasks WHERE task_id = ? FOR UPDATE');
        $st->execute([$taskId]);
        $task = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($task)) { return ['ok' => false, 'error' => 'not_found']; }
        $c = boards_point_context($pdo, (int)$task['point_id'], $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['manage']) { return ['ok' => false, 'error' => 'not_allowed']; }
        if ((int)$p['version'] !== $version) { return ['ok' => false, 'error' => 'stale']; }
        if ($p['locked_at'] !== null) { return ['ok' => false, 'error' => 'locked']; }
        $pdo->prepare('DELETE FROM board_point_tasks WHERE task_id = ?')->execute([$taskId]);
        $pdo->prepare('UPDATE board_points SET updated_at = NOW(), version = version + 1 WHERE point_id = ?')->execute([(int)$p['point_id']]);
        boards_audit($pdo, $actor, 'boards.task.remove', (int)$board['board_id'], boards_point_code($board, $p), ['task' => (string)$task['title']], null);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => (int)$p['point_id']];
    });
}

/* ------------------------------------------------------------------ links to WCC records */

function boards_can_see_type(array $perms, string $type): bool
{
    foreach (BOARDS_LINK_TYPES[$type]['see'] ?? [] as $k) {
        if (!empty($perms[$k])) { return true; }
    }
    return false;
}

/**
 * The record a person typed a reference for - an id, a code or a number - as its stored key, or null when there is none
 * (or more than one: a name is matched only when it is unique).
 */
function boards_link_resolve(PDO $pdo, string $type, string $ref): ?string
{
    $ref = trim($ref);
    if ($ref === '' || mb_strlen($ref) > 64) { return null; }
    $one = static function (string $sql, array $args) use ($pdo): ?string {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        return count($rows) === 1 ? (string)$rows[0] : null;
    };
    $digits = ctype_digit($ref) && strlen($ref) <= 10;
    switch ($type) {
        case 'ticket':
            return preg_match('/^[A-Za-z0-9_-]{1,50}$/', $ref) ? $one('SELECT ticket_id FROM active_tickets WHERE ticket_id = ? AND deleted_at IS NULL', [$ref]) : null;
        case 'work_order':
            return preg_match('/^(?:WO[-\s#]*|#)?(\d{1,10})$/i', $ref, $m) ? $one('SELECT wo_id FROM work_orders WHERE wo_id = ? AND deleted_at IS NULL', [(int)$m[1]]) : null;
        case 'equipment':
            if ($digits) { return $one('SELECT equip_id FROM equipment WHERE equip_id = ? AND deleted_at IS NULL', [(int)$ref]); }
            return $one('SELECT equip_id FROM equipment WHERE asset_uuid = ? AND deleted_at IS NULL', [$ref])
                ?? $one('SELECT equip_id FROM equipment WHERE equip_name = ? AND deleted_at IS NULL', [$ref]);
        case 'tooling':
            return $one('SELECT tooling_id FROM toolings WHERE tooling_code = ? AND deleted_at IS NULL', [$ref])
                ?? ($digits ? $one('SELECT tooling_id FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL', [(int)$ref]) : null);
        case 'part':
            return $one('SELECT part_id FROM inventory_parts WHERE internal_code = ? AND deleted_at IS NULL', [$ref])
                ?? ($digits ? $one('SELECT part_id FROM inventory_parts WHERE part_id = ? AND deleted_at IS NULL', [(int)$ref]) : null);
        case 'purchase_order':
            return $one('SELECT po_id FROM purchase_orders WHERE po_number = ?', [$ref])
                ?? ($digits ? $one('SELECT po_id FROM purchase_orders WHERE po_id = ?', [(int)$ref]) : null);
        case 'ppr_log':
            return $one('SELECT id FROM ppr_production_logs WHERE id = ?', [$ref]);
        case 'ppcl_record':
            return $one('SELECT id FROM ppcl_s_records WHERE record_number = ?', [$ref]) ?? $one('SELECT id FROM ppcl_s_records WHERE id = ?', [$ref]);
    }
    return null;
}

/**
 * A linked record by its stored key, as a reader who may see that kind of record sees it: its label, its state and the
 * page it opens on (null when the reader's permissions open no page for it). Null when the record is gone.
 * @return array{label:string, state:string, url:?string}|null
 */
function boards_link_lookup(PDO $pdo, string $type, string $id, array $perms): ?array
{
    $row = static function (string $sql, array $args) use ($pdo): ?array {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    };
    $cut = static fn($s, int $n = 60): string => mb_strimwidth((string)$s, 0, $n, '…', 'UTF-8');
    switch ($type) {
        case 'ticket':
            $r = $row('SELECT ticket_id, fault_desc, status FROM active_tickets WHERE ticket_id = ? AND deleted_at IS NULL', [$id]);
            return $r === null ? null : ['label' => $r['ticket_id'] . ' · ' . $cut($r['fault_desc']), 'state' => (string)$r['status'],
                'url' => !empty($perms['view_history']) ? '/api/report.php?ticket=' . rawurlencode((string)$r['ticket_id'])
                       : (!empty($perms['view_tickets']) ? '/_maint/active_tickets.php' : null)];
        case 'work_order':
            $r = $row('SELECT wo_id, title, status FROM work_orders WHERE wo_id = ? AND deleted_at IS NULL', [(int)$id]);
            return $r === null ? null : ['label' => 'WO ' . $r['wo_id'] . ' · ' . $cut($r['title']), 'state' => (string)$r['status'],
                'url' => '/_maint/work_orders.php?q=' . rawurlencode((string)$r['title'])];
        case 'equipment':
            $r = $row('SELECT equip_id, equip_name, asset_uuid FROM equipment WHERE equip_id = ? AND deleted_at IS NULL', [(int)$id]);
            return $r === null ? null : ['label' => (string)$r['equip_name'], 'state' => '',
                'url' => '/_eam/equipment.php?q=' . rawurlencode((string)$r['equip_name'])];
        case 'tooling':
            $r = $row('SELECT tooling_id, tooling_code, tooling_name, status FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL', [(int)$id]);
            return $r === null ? null : ['label' => $r['tooling_code'] . ' · ' . $cut($r['tooling_name']), 'state' => (string)$r['status'],
                'url' => '/_eam/toolings.php?q=' . rawurlencode((string)$r['tooling_code'])];
        case 'part':
            $r = $row('SELECT part_id, internal_code, part_name FROM inventory_parts WHERE part_id = ? AND deleted_at IS NULL', [(int)$id]);
            return $r === null ? null : ['label' => $r['internal_code'] . ' · ' . $cut($r['part_name']), 'state' => '',
                'url' => '/_logi/inventory.php?q=' . rawurlencode((string)$r['internal_code'])];
        case 'purchase_order':
            $r = $row('SELECT po_id, po_number, status FROM purchase_orders WHERE po_id = ?', [(int)$id]);
            $page = !empty($perms['approve_purchase_orders']) || !empty($perms['fulfill_purchase_orders']) ? '/_logi/purchase_orders.php'
                  : (!empty($perms['view_purchase_requests']) ? '/_logi/purchase_requests.php' : null);
            return $r === null ? null : ['label' => (string)$r['po_number'], 'state' => (string)$r['status'],
                'url' => $page === null ? null : $page . '?q=' . rawurlencode((string)$r['po_number'])];
        case 'ppr_log':
            $r = $row('SELECT id, business_date, status, voided FROM ppr_production_logs WHERE id = ?', [$id]);
            return $r === null ? null : ['label' => (string)$r['business_date'] . ' · ' . $cut($r['id'], 20), 'state' => (int)$r['voided'] === 1 ? 'voided' : (string)$r['status'],
                'url' => '/_ppr/workblock.php?id=' . rawurlencode((string)$r['id'])];
        case 'ppcl_record':
            $r = $row('SELECT id, record_number, production_line_name, overall_status, voided FROM ppcl_s_records WHERE id = ?', [$id]);
            return $r === null ? null : ['label' => $r['record_number'] . ($r['production_line_name'] ? ' · ' . $cut($r['production_line_name']) : ''),
                'state' => (int)$r['voided'] === 1 ? 'voided' : (string)$r['overall_status'], 'url' => '/_ppcl/record.php?id=' . rawurlencode((string)$r['id'])];
    }
    return null;
}

/**
 * The point's links as this reader may see them: the record's label, state and page when the reader may see that kind
 * of record, else its kind and reference only. A record that no longer exists says so.
 * @param list<array<string,mixed>> $links
 * @return list<array{link_id:int, type:string, ref:string, visible:bool, gone:bool, label:string, state:string, url:?string, added_by:int}>
 */
function boards_link_views(PDO $pdo, array $links, array $perms): array
{
    $out = [];
    foreach ($links as $l) {
        $type = (string)$l['ref_type'];
        $ref = (string)$l['ref_id'];
        $v = ['link_id' => (int)$l['link_id'], 'type' => $type, 'ref' => $ref, 'visible' => false, 'gone' => false,
              'label' => '', 'state' => '', 'url' => null, 'added_by' => (int)($l['added_by'] ?? 0)];
        if (isset(BOARDS_LINK_TYPES[$type]) && boards_can_see_type($perms, $type)) {
            $v['visible'] = true;
            $rec = null;
            try { $rec = boards_link_lookup($pdo, $type, $ref, $perms); } catch (Throwable $e) { error_log('[WCC boards] link ' . $type . ': ' . $e->getMessage()); }
            if ($rec === null) { $v['gone'] = true; } else { $v['label'] = $rec['label']; $v['state'] = $rec['state']; $v['url'] = $rec['url']; }
        }
        $out[] = $v;
    }
    return $out;
}

/**
 * Link a point to a WCC record: the point's managers and its assignee, for a kind of record they may see themselves.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_link_add(PDO $pdo, int $actor, array $perms, int $pointId, mixed $type, mixed $ref): array
{
    if (!is_string($type) || !isset(BOARDS_LINK_TYPES[$type])) { return ['ok' => false, 'error' => 'bad_link_type']; }
    if (!boards_can_see_type($perms, $type)) { return ['ok' => false, 'error' => 'link_no_access']; }
    $key = is_string($ref) && mb_check_encoding($ref, 'UTF-8') ? boards_link_resolve($pdo, $type, $ref) : null;
    if ($key === null) { return ['ok' => false, 'error' => 'link_not_found']; }
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $type, $key): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['link']) { return ['ok' => false, 'error' => 'not_allowed']; }
        $st = $pdo->prepare('SELECT COUNT(*), SUM(ref_type = ? AND ref_id = ?) FROM board_point_links WHERE point_id = ?');
        $st->execute([$type, $key, $pointId]);
        $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        if ((int)$row[1] > 0) { return ['ok' => false, 'error' => 'duplicate_link']; }
        if ((int)$row[0] >= BOARDS_MAX['links']) { return ['ok' => false, 'error' => 'too_many_links']; }
        $pdo->prepare('INSERT INTO board_point_links (point_id, ref_type, ref_id, added_by, added_at) VALUES (?, ?, ?, ?, NOW())')
            ->execute([$pointId, $type, $key, $actor]);
        $pdo->prepare('UPDATE board_points SET updated_at = NOW() WHERE point_id = ?')->execute([$pointId]);
        boards_audit($pdo, $actor, 'boards.link.add', (int)$board['board_id'], boards_point_code($board, $p), null, ['type' => $type, 'ref' => $key]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId];
    });
}

/**
 * Remove a link: the point's managers, or whoever added it while they may still link.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_link_remove(PDO $pdo, int $actor, array $perms, int $linkId): array
{
    return boards_tx($pdo, static function () use ($pdo, $actor, $perms, $linkId): array {
        $st = $pdo->prepare('SELECT * FROM board_point_links WHERE link_id = ? FOR UPDATE');
        $st->execute([$linkId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($l)) { return ['ok' => false, 'error' => 'not_found']; }
        $c = boards_point_context($pdo, (int)$l['point_id'], $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['manage'] && !($c['rights']['link'] && (int)($l['added_by'] ?? 0) === $actor)) { return ['ok' => false, 'error' => 'not_allowed']; }
        $pdo->prepare('DELETE FROM board_point_links WHERE link_id = ?')->execute([$linkId]);
        boards_audit($pdo, $actor, 'boards.link.remove', (int)$board['board_id'], boards_point_code($board, $p),
            ['type' => $l['ref_type'], 'ref' => $l['ref_id']], null);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => (int)$p['point_id']];
    });
}

/* ------------------------------------------------------------------ comments */

/**
 * Comment on a point: the board's owner, members and boards.admin. The point's author is told (unless it is them).
 * Comments are a record - they are not edited or deleted.
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_comment_add(PDO $pdo, int $actor, array $perms, int $pointId, mixed $body): array
{
    $text = boards_clean_text($body, BOARDS_MAX['comment']);
    if ($text === null) { return ['ok' => false, 'error' => 'bad_text']; }
    if ($text === '') { return ['ok' => false, 'error' => 'empty_comment']; }
    $r = boards_tx($pdo, static function () use ($pdo, $actor, $perms, $pointId, $text): array {
        $c = boards_point_context($pdo, $pointId, $actor, $perms, true);
        if (!$c['ok']) { return $c; }
        [$board, $p] = [$c['board'], $c['point']];
        if (!$c['acc']['open']) { return ['ok' => false, 'error' => 'archived']; }
        if (!$c['rights']['comment']) { return ['ok' => false, 'error' => 'not_allowed']; }
        $pdo->prepare('INSERT INTO board_point_comments (point_id, user_id, body, created_at) VALUES (?, ?, ?, NOW())')->execute([$pointId, $actor, $text]);
        $cid = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE board_points SET updated_at = NOW() WHERE point_id = ?')->execute([$pointId]);
        boards_audit($pdo, $actor, 'boards.comment.add', (int)$board['board_id'], boards_point_code($board, $p), null,
            ['comment_id' => $cid, 'excerpt' => mb_strimwidth($text, 0, 80, '…', 'UTF-8')]);
        boards_bump($pdo, (int)$board['board_id']);
        return ['ok' => true, 'board_id' => (int)$board['board_id'], 'point_id' => $pointId, 'ring' => [$board, $p]];
    });
    if ($r['ok'] && is_array($r['ring'] ?? null)) {
        boards_ring($pdo, 'boards.point_comment', $actor, $r['ring'][0], $r['ring'][1], mb_strimwidth(str_replace("\n", ' ', $text), 0, 80, '…', 'UTF-8'));
    }
    unset($r['ring']);
    return $r;
}

/* ------------------------------------------------------------------ several points at once */

/**
 * One action over several points of one board - lock, unlock or a status - each point by its own rules (the single
 * actions above) and pinned to the version the page showed. $tokens are "point_id:version".
 * @param array<mixed> $tokens
 * @return array<string, mixed>  ['ok' => bool, 'error' => code when not ok, and what the action made or touched]
 */
function boards_batch(PDO $pdo, int $actor, array $perms, int $boardId, mixed $action, array $tokens): array
{
    if (!is_string($action) || !in_array($action, ['lock', 'unlock', 'open', 'in_progress', 'done', 'parked'], true)) {
        return ['ok' => false, 'error' => 'bad_action'];
    }
    $pins = [];
    foreach ($tokens as $t) {
        if (is_string($t) && preg_match('/^(\d{1,10}):(\d{1,10})$/', $t, $m)) { $pins[(int)$m[1]] = (int)$m[2]; }
    }
    if ($pins === []) { return ['ok' => false, 'error' => 'nothing_selected']; }
    if (count($pins) > BOARDS_MAX['batch']) { return ['ok' => false, 'error' => 'bad_action']; }
    $changed = 0; $unchanged = 0; $refused = 0; $reasons = [];
    foreach ($pins as $pid => $ver) {
        $p = boards_point_get($pdo, $pid);
        if ($p === null || (int)$p['board_id'] !== $boardId) {
            $r = ['ok' => false, 'error' => 'not_found'];
        } elseif ($action === 'lock' || $action === 'unlock') {
            $r = boards_point_lock($pdo, $actor, $perms, $pid, $ver, $action === 'lock');
        } else {
            $r = boards_point_status($pdo, $actor, $perms, $pid, $ver, $action);
        }
        if (!$r['ok']) { $refused++; $why = (string)($r['error'] ?? 'failed'); $reasons[$why] = ($reasons[$why] ?? 0) + 1; }
        elseif (!empty($r['unchanged'])) { $unchanged++; }
        else { $changed++; }
    }
    return ['ok' => true, 'changed' => $changed, 'unchanged' => $unchanged, 'refused' => $refused, 'reasons' => $reasons];
}

/* ------------------------------------------------------------------ bells */

/**
 * Ring one of the three board events (inc/notify_events.php) about a point: to the groups in force, never the actor,
 * and never anyone who cannot read the board - whatever audience a site configures, a bell carries the point's title
 * and must not reach past the board.
 */
function boards_ring(PDO $pdo, string $event, int $actor, array $board, array $point, string $excerpt = ''): void
{
    require_once __DIR__ . '/notify_events.php';
    $from = [
        'assignee'     => [(int)($point['assignee_id'] ?? 0)],
        'point_author' => [(int)($point['author_id'] ?? 0)],
        'board_owner'  => [(int)($board['owner_id'] ?? 0)],
    ];
    $pid  = (int)$point['point_id'];
    $link = '/_boards/board.php?id=' . (int)$board['board_id'] . '&point=' . $pid . '#p' . $pid;
    $vars = ['code' => boards_point_code($board, $point), 'title' => mb_strimwidth((string)$point['title'], 0, 80, '…', 'UTF-8'),
             'board' => (string)$board['name'], 'who' => boards_user_name($pdo, $actor)];
    try {
        $skip = [];
        foreach (wcc_notify_audience($pdo, $event, $from, $actor) as $u) {
            if (!boards_access($pdo, $board, (int)$u, boards_perms_of($pdo, (int)$u))['read']) { $skip[] = (int)$u; }
        }
    } catch (Throwable $e) {
        error_log('[WCC boards] ' . $event . ': ' . $e->getMessage());
        return;
    }
    if ($event === 'boards.point_locked') {
        wcc_notify_event_send($pdo, 'boards.point_locked', $from, $actor, 'boards.n.locked', $vars, $link, 'info', $skip);
    } elseif ($event === 'boards.point_done') {
        wcc_notify_event_send($pdo, 'boards.point_done', $from, $actor, 'boards.n.done', $vars, $link, 'success', $skip);
    } elseif ($event === 'boards.point_comment') {
        wcc_notify_event_send($pdo, 'boards.point_comment', $from, $actor, 'boards.n.comment', $vars + ['excerpt' => $excerpt], $link, 'info', $skip);
    }
}

/* ------------------------------------------------------------------ reading: lists, filters, counts */

/**
 * The condition that keeps boards (alias b, with the person's membership row as alias m) to those $perms may read:
 * nothing more for boards.admin, else the boards the person owns or is on. Code literals; the user id is bound
 * (boards_readable_args()).
 */
function boards_readable_sql(array $perms): string
{
    return !empty($perms['boards.admin']) ? '' : ' AND (b.owner_id = ? OR m.user_id IS NOT NULL)';
}

/** @return list<int> */
function boards_readable_args(array $perms, int $uid): array
{
    return !empty($perms['boards.admin']) ? [] : [$uid];
}

/**
 * The boards a person may read, with their counts: open boards, or the archived ones.
 * @return list<array<string,mixed>>
 */
function boards_list(PDO $pdo, int $uid, array $perms, bool $archived): array
{
    if (empty($perms['boards.view'])) { return []; }
    $today = boards_today($pdo);
    $st = $pdo->prepare("SELECT b.*, " . boards_name_sql('o') . " AS owner_name,
                                CASE WHEN b.owner_id = ? THEN 'owner' ELSE m.role END AS my_role,
                                (SELECT COUNT(*) FROM board_members mm WHERE mm.board_id = b.board_id) + (b.owner_id IS NOT NULL) AS n_people,
                                COALESCE(c.n_all, 0) AS n_all, COALESCE(c.n_done, 0) AS n_done, COALESCE(c.n_active, 0) AS n_active,
                                COALESCE(c.n_parked, 0) AS n_parked, COALESCE(c.n_overdue, 0) AS n_overdue, COALESCE(c.n_mine, 0) AS n_mine
                           FROM boards b
                           LEFT JOIN users o ON o.user_id = b.owner_id
                           LEFT JOIN board_members m ON m.board_id = b.board_id AND m.user_id = ?
                           LEFT JOIN (SELECT board_id, COUNT(*) AS n_all, SUM(status = 'done') AS n_done, SUM(status = 'in_progress') AS n_active,
                                             SUM(status = 'parked') AS n_parked,
                                             SUM(status IN ('open', 'in_progress') AND due_date < ?) AS n_overdue,
                                             SUM(status IN ('open', 'in_progress') AND assignee_id = ?) AS n_mine
                                        FROM board_points GROUP BY board_id) c ON c.board_id = b.board_id
                          WHERE b.archived_at IS " . ($archived ? 'NOT NULL' : 'NULL') . boards_readable_sql($perms) . "
                          ORDER BY b.name");
    $st->execute(array_merge([$uid, $uid, $today, $uid], boards_readable_args($perms, $uid)));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * What the boards list page's one-minute check compares: the revision of every board the person may read (a board they
 * were added to or taken off changes it too).
 */
function boards_index_stamp(PDO $pdo, int $uid, array $perms): string
{
    if (empty($perms['boards.view'])) { return ''; }
    $st = $pdo->prepare('SELECT b.board_id, b.rev FROM boards b
                           LEFT JOIN board_members m ON m.board_id = b.board_id AND m.user_id = ?
                          WHERE 1 = 1' . boards_readable_sql($perms) . ' ORDER BY b.board_id');
    $st->execute(array_merge([$uid], boards_readable_args($perms, $uid)));
    $parts = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) { $parts[] = (int)$r[0] . ':' . (int)$r[1]; }
    return md5(implode(',', $parts));
}

/**
 * Open points assigned to a person on boards they can read, most urgent first.
 * @return list<array<string,mixed>>
 */
function boards_my_points(PDO $pdo, int $uid, array $perms, int $limit = 50): array
{
    if (empty($perms['boards.view'])) { return []; }
    $st = $pdo->prepare("SELECT p.point_id, p.seq, p.title, p.status, p.priority, p.due_date, p.locked_at, b.board_id, b.code, b.name AS board_name
                           FROM board_points p
                           JOIN boards b ON b.board_id = p.board_id AND b.archived_at IS NULL
                           LEFT JOIN board_members m ON m.board_id = b.board_id AND m.user_id = ?
                          WHERE p.assignee_id = ? AND p.status IN ('open', 'in_progress')" . boards_readable_sql($perms) . "
                          ORDER BY p.due_date IS NULL, p.due_date, p.priority, b.name, p.seq
                          LIMIT " . max(1, min(500, $limit)));
    $st->execute(array_merge([$uid, $uid], boards_readable_args($perms, $uid)));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** How many open points wait for a person (the hub tile's number). */
function boards_my_open_count(PDO $pdo, int $uid, array $perms): int
{
    if (empty($perms['boards.view'])) { return 0; }
    $st = $pdo->prepare("SELECT COUNT(*) FROM board_points p
                           JOIN boards b ON b.board_id = p.board_id AND b.archived_at IS NULL
                           LEFT JOIN board_members m ON m.board_id = b.board_id AND m.user_id = ?
                          WHERE p.assignee_id = ? AND p.status IN ('open', 'in_progress')" . boards_readable_sql($perms));
    $st->execute(array_merge([$uid, $uid], boards_readable_args($perms, $uid)));
    return (int)$st->fetchColumn();
}

/**
 * The filter a board page, its export and its print view share, read from request data (GET, or a form's ret=). Every
 * value is checked against its list; anything else is the default.
 * @return array{st:string, lock:string, due:string, prio:int, who:string, area:string, q:string, sort:string, dir:string, group:int, per:string}
 */
function boards_filters(array $src): array
{
    $s = static fn(string $k): string => is_string($src[$k] ?? null) ? trim((string)$src[$k]) : '';
    $pick = static fn(string $v, array $ok, string $dflt): string => in_array($v, $ok, true) ? $v : $dflt;
    $who = $s('who');
    if (!in_array($who, ['', 'me', 'author', 'none'], true) && !(ctype_digit($who) && strlen($who) <= 10)) { $who = ''; }
    $area = $s('area');
    if (mb_strlen($area) > BOARDS_MAX['area'] || !mb_check_encoding($area, 'UTF-8')) { $area = ''; }
    $q = $s('q');
    if (!mb_check_encoding($q, 'UTF-8')) { $q = ''; }
    $prio = $s('prio');
    return [
        'st'    => $pick($s('st'), ['notdone', 'all', 'open', 'in_progress', 'done', 'parked'], 'notdone'),
        'lock'  => $pick($s('lock'), ['locked', 'unlocked'], ''),
        'due'   => $pick($s('due'), ['overdue', 'week', 'none'], ''),
        'prio'  => in_array($prio, ['1', '2', '3'], true) ? (int)$prio : 0,
        'who'   => $who,
        'area'  => $area,
        'q'     => mb_substr($q, 0, 100),
        'sort'  => $pick($s('sort'), BOARDS_SORTS, 'due'),
        'dir'   => $pick($s('dir'), ['asc', 'desc'], ''),
        'group' => $s('group') === '0' ? 0 : 1,
        'per'   => $pick($s('per'), BOARDS_PAGE_SIZES, ''),
    ];
}

/**
 * The filter as a query string - only what differs from the default - with $over applied ('' or null drops a key).
 * Every value is percent-encoded by http_build_query(), so nothing in it can end a header line.
 * @psalm-taint-escape header
 */
function boards_filter_query(array $f, array $over = []): string
{
    $dflt = ['st' => 'notdone', 'lock' => '', 'due' => '', 'prio' => 0, 'who' => '', 'area' => '', 'q' => '', 'sort' => 'due', 'dir' => '', 'group' => 1, 'per' => ''];
    $out = [];
    foreach ($dflt as $k => $d) {
        $v = array_key_exists($k, $over) ? $over[$k] : ($f[$k] ?? $d);
        if ($v === null || $v === '' || (string)$v === (string)$d) { continue; }
        $out[$k] = (string)$v;
    }
    return http_build_query($out);
}

/**
 * The WHERE clause of a filter (column names and operators are literals here; only values are bound).
 * @return array{0:string, 1:list<mixed>}
 */
function boards_where(PDO $pdo, int $boardId, array $f, int $uid): array
{
    $w = ['p.board_id = ?'];
    $a = [$boardId];
    if ($f['st'] === 'notdone') { $w[] = "p.status IN ('open', 'in_progress')"; }
    elseif ($f['st'] !== 'all') { $w[] = 'p.status = ?'; $a[] = $f['st']; }
    if ($f['lock'] === 'locked') { $w[] = 'p.locked_at IS NOT NULL'; }
    elseif ($f['lock'] === 'unlocked') { $w[] = 'p.locked_at IS NULL'; }
    $today = boards_today($pdo);
    if ($f['due'] === 'overdue') { $w[] = "p.due_date < ? AND p.status IN ('open', 'in_progress')"; $a[] = $today; }
    elseif ($f['due'] === 'week') { $w[] = 'p.due_date >= ? AND p.due_date <= ?'; $a[] = $today; $a[] = boards_date_add($today, 7); }
    elseif ($f['due'] === 'none') { $w[] = 'p.due_date IS NULL'; }
    if ($f['prio'] > 0) { $w[] = 'p.priority = ?'; $a[] = $f['prio']; }
    if ($f['who'] === 'me') { $w[] = 'p.assignee_id = ?'; $a[] = $uid; }
    elseif ($f['who'] === 'author') { $w[] = 'p.author_id = ?'; $a[] = $uid; }
    elseif ($f['who'] === 'none') { $w[] = 'p.assignee_id IS NULL'; }
    elseif ($f['who'] !== '') { $w[] = 'p.assignee_id = ?'; $a[] = (int)$f['who']; }
    if ($f['area'] !== '') { $w[] = 'p.area = ?'; $a[] = $f['area']; }
    if ($f['q'] !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $or = ['p.title LIKE ?', 'p.detail LIKE ?', 'p.area LIKE ?'];
        array_push($a, $like, $like, $like);
        if (preg_match('/^(?:[A-Za-z][A-Za-z0-9]{0,7}-|#)?(\d{1,9})$/', $f['q'], $m)) { $or[] = 'p.seq = ?'; $a[] = (int)$m[1]; }
        $w[] = '(' . implode(' OR ', $or) . ')';
    }
    return [implode(' AND ', $w), $a];
}

/** The ORDER BY of a filter: sort and direction from their lists only. Grouped by area first unless switched off. */
function boards_order_sql(array $f): string
{
    $dir = $f['dir'] === 'desc' ? 'DESC' : ($f['dir'] === 'asc' ? 'ASC' : '');
    $d = static fn(string $natural): string => $dir !== '' ? $dir : $natural;
    $main = match ($f['sort']) {
        'prio'    => 'p.priority ' . $d('ASC') . ', p.due_date IS NULL, p.due_date ASC, p.seq ASC',
        'code'    => 'p.seq ' . $d('ASC'),
        'updated' => 'p.updated_at ' . $d('DESC') . ', p.seq DESC',
        'status'  => "FIELD(p.status, 'in_progress', 'open', 'parked', 'done') " . $d('ASC') . ', p.seq ASC',
        'title'   => 'p.title ' . $d('ASC') . ', p.seq ASC',
        default   => "p.status IN ('done', 'parked') ASC, p.due_date IS NULL ASC, p.due_date " . $d('ASC') . ', p.priority ASC, p.seq ASC',
    };
    return ($f['group'] === 1 ? "(p.area IS NULL OR p.area = '') ASC, p.area ASC, " : '') . $main;
}

/**
 * The points of a board matching a filter, one row each with its people, counts, code and overdue flag, in the order
 * the filter asks. $limitSql is '' (all) or wcc_limit_clause() - integers only.
 * @return array{rows: list<array<string,mixed>>, total:int}
 */
function boards_points(PDO $pdo, array $board, array $f, int $uid, string $limitSql = ''): array
{
    [$where, $args] = boards_where($pdo, (int)$board['board_id'], $f, $uid);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM board_points p WHERE ' . $where);
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $st = $pdo->prepare('SELECT p.point_id, p.board_id, p.seq, p.title, p.detail, p.area, p.status, p.priority, p.due_date, p.author_id, p.assignee_id,
                                p.locked_at, p.done_at, p.created_at, p.updated_at, p.version,
                                ' . boards_name_sql('au') . ' AS author_name, ' . boards_name_sql('asg') . ' AS assignee_name,
                                (SELECT COUNT(*) FROM board_point_tasks t WHERE t.point_id = p.point_id) AS tasks_total,
                                (SELECT COUNT(*) FROM board_point_tasks t WHERE t.point_id = p.point_id AND t.done_at IS NOT NULL) AS tasks_done,
                                (SELECT COUNT(*) FROM board_point_comments c WHERE c.point_id = p.point_id) AS n_comments,
                                (SELECT COUNT(*) FROM board_point_links l WHERE l.point_id = p.point_id) AS n_links
                           FROM board_points p
                           LEFT JOIN users au ON au.user_id = p.author_id
                           LEFT JOIN users asg ON asg.user_id = p.assignee_id
                          WHERE ' . $where . '
                          ORDER BY ' . boards_order_sql($f) . (preg_match('/^ LIMIT \d+ OFFSET \d+$/', $limitSql) ? $limitSql : ''));
    $st->execute($args);
    $today = boards_today($pdo);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['code'] = boards_point_code($board, $r);
        $r['overdue'] = $r['due_date'] !== null && (string)$r['due_date'] < $today && in_array((string)$r['status'], ['open', 'in_progress'], true);
        $rows[] = $r;
    }
    return ['rows' => $rows, 'total' => $total];
}

/**
 * The board's figures: totals per status, locked and waiting, overdue, and the share done of everything not parked.
 * @return array{all:int, open:int, active:int, done:int, parked:int, ready:int, waiting:int, overdue:int, pct:int}
 */
function boards_counts(PDO $pdo, int $boardId): array
{
    $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(status = 'open'), 0), COALESCE(SUM(status = 'in_progress'), 0), COALESCE(SUM(status = 'done'), 0),
                                COALESCE(SUM(status = 'parked'), 0), COALESCE(SUM(status = 'open' AND locked_at IS NOT NULL), 0),
                                COALESCE(SUM(status = 'open' AND locked_at IS NULL), 0),
                                COALESCE(SUM(status IN ('open', 'in_progress') AND due_date < ?), 0)
                           FROM board_points WHERE board_id = ?");
    $st->execute([boards_today($pdo), $boardId]);
    $n = array_map('intval', $st->fetch(PDO::FETCH_NUM) ?: [0, 0, 0, 0, 0, 0, 0, 0]);
    $base = $n[0] - $n[4];
    return ['all' => $n[0], 'open' => $n[1], 'active' => $n[2], 'done' => $n[3], 'parked' => $n[4], 'ready' => $n[5], 'waiting' => $n[6],
            'overdue' => $n[7], 'pct' => $base > 0 ? (int)floor($n[3] * 100 / $base) : 0];
}

/** One small cell per point, in point order - the board at a glance. @return list<array<string,mixed>> */
function boards_cells(PDO $pdo, int $boardId): array
{
    $st = $pdo->prepare('SELECT point_id, seq, title, status, locked_at FROM board_points WHERE board_id = ? ORDER BY seq LIMIT 1000');
    $st->execute([$boardId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** The areas the board's points use, for the filter and the form. @return list<string> */
function boards_areas(PDO $pdo, int $boardId): array
{
    $st = $pdo->prepare("SELECT DISTINCT area FROM board_points WHERE board_id = ? AND area IS NOT NULL AND area <> '' ORDER BY area LIMIT 200");
    $st->execute([$boardId]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** @return list<array<string,mixed>> */
function boards_tasks_of(PDO $pdo, int $pointId): array
{
    $st = $pdo->prepare('SELECT t.*, ' . boards_name_sql('u') . ' AS done_by_name FROM board_point_tasks t LEFT JOIN users u ON u.user_id = t.done_by
                          WHERE t.point_id = ? ORDER BY t.position, t.task_id');
    $st->execute([$pointId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return list<array<string,mixed>> */
function boards_links_of(PDO $pdo, int $pointId): array
{
    $st = $pdo->prepare('SELECT * FROM board_point_links WHERE point_id = ? ORDER BY link_id');
    $st->execute([$pointId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return list<array<string,mixed>> */
function boards_comments_of(PDO $pdo, int $pointId): array
{
    $st = $pdo->prepare('SELECT c.comment_id, c.user_id, c.body, c.created_at, ' . boards_name_sql('u') . ' AS who
                           FROM board_point_comments c LEFT JOIN users u ON u.user_id = c.user_id WHERE c.point_id = ? ORDER BY c.comment_id');
    $st->execute([$pointId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * What happened on a board, newest first - from the audit trail; one point's when $label is its code.
 * @return list<array<string,mixed>>
 */
function boards_activity(PDO $pdo, int $boardId, int $limit = 12, ?string $label = null): array
{
    $st = $pdo->prepare("SELECT a.log_id, a.created_at, a.action, a.entity_label, a.before_json, a.after_json, " . boards_name_sql('u') . " AS who
                           FROM audit_log a LEFT JOIN users u ON u.user_id = a.actor_user_id
                          WHERE a.entity_type = 'board' AND a.entity_id = ?" . ($label !== null ? ' AND a.entity_label = ?' : '') . '
                          ORDER BY a.log_id DESC LIMIT ' . max(1, min(200, $limit)));
    $st->execute($label !== null ? [(string)$boardId, $label] : [(string)$boardId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ------------------------------------------------------------------ words */

function boards_status_label(string $s): string
{
    return match ($s) {
        'open'        => __('boards.status.open'),
        'in_progress' => __('boards.status.in_progress'),
        'done'        => __('boards.status.done'),
        'parked'      => __('boards.status.parked'),
        default       => $s,
    };
}

function boards_prio_label(int $p): string
{
    return match ($p) {
        1       => __('boards.prio.high'),
        3       => __('boards.prio.low'),
        default => __('boards.prio.normal'),
    };
}

function boards_role_label(string $r): string
{
    return match ($r) {
        'owner'  => __('boards.role.owner'),
        'member' => __('boards.role.member'),
        'viewer' => __('boards.role.viewer'),
        'admin'  => __('boards.role.admin'),
        default  => $r,
    };
}

function boards_link_type_label(string $t): string
{
    return match ($t) {
        'ticket'         => __('boards.link.ticket'),
        'work_order'     => __('boards.link.work_order'),
        'equipment'      => __('boards.link.equipment'),
        'tooling'        => __('boards.link.tooling'),
        'part'           => __('boards.link.part'),
        'purchase_order' => __('boards.link.purchase_order'),
        'ppr_log'        => __('boards.link.ppr_log'),
        'ppcl_record'    => __('boards.link.ppcl_record'),
        default          => $t,
    };
}

/** A page action as named in BOARDS_PAGE_ACTIONS ('unknown' for anything else) - taken from the list, not the request. */
function boards_known_action(mixed $action): string
{
    $i = is_string($action) ? array_search($action, BOARDS_PAGE_ACTIONS, true) : false;
    return $i === false ? 'unknown' : BOARDS_PAGE_ACTIONS[$i];
}

/** An error code as named in BOARDS_ERRORS ('failed' for anything else) - taken from the list. */
function boards_known_error(mixed $code): string
{
    $i = is_string($code) ? array_search($code, BOARDS_ERRORS, true) : false;
    return $i === false ? 'failed' : BOARDS_ERRORS[$i];
}

/** The answer header of a page POST, for scripts and the gate: ok:<action> or err:<code>. */
function boards_result_header(bool $ok, mixed $action, mixed $error): string
{
    return 'X-WCC-Board-Result: ' . ($ok ? 'ok:' . boards_known_action($action) : 'err:' . boards_known_error($error));
}

/** An error code of the functions above, as a sentence. */
function boards_err_text(string $code): string
{
    return match ($code) {
        'not_found'        => __('boards.err.not_found'),
        'not_allowed'      => __('boards.err.not_allowed'),
        'archived'         => __('boards.err.archived'),
        'stale'            => __('boards.err.stale'),
        'locked'           => __('boards.err.locked'),
        'not_locked'       => __('boards.err.not_locked'),
        'tasks_open'       => __('boards.err.tasks_open'),
        'no_assignee'      => __('boards.err.no_assignee'),
        'bad_assignee'     => __('boards.err.bad_assignee'),
        'not_lockable'     => __('boards.err.not_lockable'),
        'bad_title'        => __('boards.err.bad_title'),
        'bad_text'         => __('boards.err.bad_text'),
        'bad_area'         => __('boards.err.bad_area'),
        'bad_date'         => __('boards.err.bad_date'),
        'bad_priority'     => __('boards.err.bad_priority'),
        'bad_status'       => __('boards.err.bad_status'),
        'too_many_tasks'   => __('boards.err.too_many_tasks', ['n' => BOARDS_MAX['tasks']]),
        'too_many_links'   => __('boards.err.too_many_links', ['n' => BOARDS_MAX['links']]),
        'bad_link_type'    => __('boards.err.bad_link_type'),
        'link_not_found'   => __('boards.err.link_not_found'),
        'link_no_access'   => __('boards.err.link_no_access'),
        'duplicate_link'   => __('boards.err.duplicate_link'),
        'empty_comment'    => __('boards.err.empty_comment'),
        'bad_name'         => __('boards.err.bad_name'),
        'name_taken'       => __('boards.err.name_taken'),
        'bad_code'         => __('boards.err.bad_code'),
        'code_taken'       => __('boards.err.code_taken'),
        'bad_scope'        => __('boards.err.bad_scope'),
        'scope_taken'      => __('boards.err.scope_taken'),
        'bad_user'         => __('boards.err.bad_user'),
        'cannot_open'      => __('boards.err.cannot_open'),
        'is_owner'         => __('boards.err.is_owner'),
        'bad_role'         => __('boards.err.bad_role'),
        'has_open_points'  => __('boards.err.has_open_points'),
        'not_member'       => __('boards.err.not_member'),
        'not_empty'        => __('boards.err.not_empty'),
        'nothing_selected' => __('boards.err.nothing_selected'),
        'bad_action'       => __('boards.err.bad_action'),
        default            => __('boards.err.failed'),
    };
}

/** One activity row as a sentence in the reader's language. */
function boards_log_text(array $row): string
{
    $who = (string)($row['who'] ?? '') !== '' ? (string)$row['who'] : __('boards.log.someone');
    $code = (string)($row['entity_label'] ?? '');
    $after = json_decode((string)($row['after_json'] ?? ''), true);
    $after = is_array($after) ? $after : [];
    $before = json_decode((string)($row['before_json'] ?? ''), true);
    $before = is_array($before) ? $before : [];
    $v = ['who' => $who, 'code' => $code];
    return match ((string)$row['action']) {
        'boards.create'        => __('boards.log.create', $v),
        'boards.update'        => __('boards.log.update', $v),
        'boards.archive'       => __('boards.log.archive', $v),
        'boards.unarchive'     => __('boards.log.unarchive', $v),
        'boards.handover'      => __('boards.log.handover', $v + ['name' => (string)($after['name'] ?? '')]),
        'boards.member.add'    => __('boards.log.member_add', $v + ['name' => (string)($after['name'] ?? ''), 'role' => boards_role_label((string)($after['role'] ?? ''))]),
        'boards.member.role'   => __('boards.log.member_role', $v + ['name' => (string)($after['name'] ?? ''), 'role' => boards_role_label((string)($after['role'] ?? ''))]),
        'boards.member.remove' => __('boards.log.member_remove', $v + ['name' => (string)($after['name'] ?? '')]),
        'boards.point.create'  => __('boards.log.point_create', $v),
        'boards.point.update'  => __('boards.log.point_update', $v),
        'boards.point.lock'    => __('boards.log.point_lock', $v),
        'boards.point.unlock'  => __('boards.log.point_unlock', $v),
        'boards.point.status'  => __('boards.log.point_status', $v + ['status' => boards_status_label((string)($after['status'] ?? ''))]),
        'boards.point.delete'  => __('boards.log.point_delete', $v + ['title' => (string)($before['title'] ?? '')]),
        'boards.task.add'      => __('boards.log.task_add', $v + ['task' => (string)($after['task'] ?? '')]),
        'boards.task.done'     => __('boards.log.task_done', $v + ['task' => (string)($after['task'] ?? '')]),
        'boards.task.undone'   => __('boards.log.task_undone', $v + ['task' => (string)($after['task'] ?? '')]),
        'boards.task.remove'   => __('boards.log.task_remove', $v + ['task' => (string)($before['task'] ?? '')]),
        'boards.link.add'      => __('boards.log.link_add', $v + ['type' => boards_link_type_label((string)($after['type'] ?? ''))]),
        'boards.link.remove'   => __('boards.log.link_remove', $v + ['type' => boards_link_type_label((string)($before['type'] ?? ''))]),
        'boards.comment.add'   => __('boards.log.comment_add', $v),
        'boards.export'        => __('boards.log.export', $v),
        default                => (string)$row['action'],
    };
}
