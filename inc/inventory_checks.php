<?php
/**
 * Inventory checks (OP-44): the walk-round that confirms MACHINES are where the register says, and the blind
 * stock count of SPARE PARTS. Every rule lives here; _mgmt/inventory_checks.php (the page), api/inventory_check.php
 * (JSON) and scripts/inventory_checks_expire.php (cron) are thin callers. Storage: migration 0066.
 *
 * David's decisions of 2026-10-14, and where each one is enforced:
 *   - a check has a KIND (machines | parts), a SCOPE (whole plant, a workshop, a line) and a TIME WINDOW whose end
 *     is set when it starts (invc_start). Machines are scoped by their workshop / line. Parts have no location
 *     data in the register (warehouse / aisle / bin are empty everywhere), so a workshop or line scope means the
 *     parts on the bill of materials of the machines there (equipment_bom); the whole plant means every part that
 *     is not retired. Two open checks of the same kind never share an item (refused at start). A machine created
 *     while a machine check covering it is open joins that check, unchecked (invc_join_new_machine, DR-05).
 *   - nothing vital is tied to one role: manage_inventory_checks starts / closes / extends / aborts,
 *     tick_equipment_checks confirms machines and marks them missing, count_stock_checks counts parts,
 *     approve_stock_counts approves a count outside tolerance. The tolerance itself is a part setting, changed by
 *     manage_inventory.
 *   - the window is a lock: an item action is refused once the window is over, and the check is then EXPIRED -
 *     flagged and reported as it stands, the items still pending being the list of what was not checked
 *     (invc_expire_due, run on every request that touches checks and by the cron script). Who may open the Admin
 *     Panel / the page because of a check is decided by invc_panel_mode() / invc_can_open_page().
 *   - holders of the kind's permission (tick for machines, count for parts) and the managers are notified when a
 *     check starts, closes, expires or is aborted; approvers when a count waits for them.
 *   - a machine not found is marked MISSING with a comment, and that raises a follow-up ticket in the SAME
 *     transaction (the schema refuses a missing item without a ticket: chk_invc_item_missing).
 *   - parts are counted BLIND: the expected quantity is read from stock only when the count is submitted, so it
 *     does not exist anywhere in the check before that. Within tolerance the count is recorded and stock is left
 *     alone; outside it the item waits for an approver (never the counter), and only the approval moves stock -
 *     by the DIFFERENCE, applied to the stock as it is at approval, through the inventory ledger (reason
 *     'stock_count', naming counter and approver), the audit log and the reorder check, the same path as the
 *     REST stock adjustment.
 *   - every check is history: who started / closed it, scope, window, who confirmed what and when, the missing
 *     machines with their tickets, every count with expected / counted / difference / tolerance / approver /
 *     ledger row (invc_items, invc_export_rows).
 *
 * Results are arrays: ['ok' => true, ...] or ['ok' => false, 'code' => HTTP status, 'reason' => slug,
 * 'error' => message in the caller's language]. Times are the DATABASE clock throughout (NOW() in SQL).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/../rbac.php';

const INVC_PERM_MANAGE    = 'manage_inventory_checks';
const INVC_PERM_TICK      = 'tick_equipment_checks';
const INVC_PERM_COUNT     = 'count_stock_checks';
const INVC_PERM_APPROVE   = 'approve_stock_counts';
const INVC_PERM_TOLERANCE = 'manage_inventory';
const INVC_PAGE           = '/_mgmt/inventory_checks.php';
const INVC_KINDS          = ['machines', 'parts'];
const INVC_STATUSES       = ['open', 'closed', 'expired', 'aborted'];
const INVC_ITEM_STATES    = ['pending', 'found', 'missing', 'counted', 'awaiting_approval', 'approved'];
/** the window: at least this far ahead when it starts or is extended, at most this far */
const INVC_WINDOW_MIN_MINUTES = 15;
const INVC_WINDOW_MAX_DAYS    = 31;
const INVC_LEDGER_REASON      = 'stock_count';
const INVC_COMMENT_MIN        = 3;
const INVC_COMMENT_MAX        = 500;
/* a line's empty slot is held by a placeholder machine (equipment.is_placeholder, DR-06 / A18): nothing to find */

/* ===================================================================================================== results */

/**
 * @param array<string, string|int|float> $vars
 * @return array{ok:false, code:int, reason:string, error:string}
 */
function invc_fail(int $code, string $reason, array $vars = []): array
{
    return ['ok' => false, 'code' => $code, 'reason' => $reason, 'error' => __('invc.err.' . $reason, $vars)];
}

/**
 * An audit row. A system event (an expiry found by whoever's request, or by cron) is written with no actor, so
 * the trail does not name a person who did nothing.
 */
function invc_audit(PDO $pdo, string $action, string $entityType, string $entityId, mixed $before, mixed $after, string $notes, bool $system = false): void
{
    if (!$system) {
        wcc_audit_log($action, $entityType, $entityId, $before, $after, $notes);
        return;
    }
    try {
        $pdo->prepare("INSERT INTO audit_log (actor_user_id, actor_ref, action, entity_type, entity_id, before_json, after_json, notes)
                       VALUES (NULL, 'system', ?, ?, ?, ?, ?, ?)")
            ->execute([$action, $entityType, $entityId,
                $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
                $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
                $notes]);
    } catch (Throwable $e) {
        error_log('[WCC invc audit] ' . $action . ': ' . $e->getMessage());
    }
}

/* ===================================================================================================== reading */

/** @return array<string, mixed>|null the check with the names of who started and ended it */
function invc_get(PDO $pdo, int $checkId): ?array
{
    $st = $pdo->prepare("SELECT c.*, (c.status = 'open' AND c.ends_at > NOW()) AS live,
                                COALESCE(NULLIF(us.full_name, ''), us.username) AS started_by_name,
                                COALESCE(NULLIF(ue.full_name, ''), ue.username) AS ended_by_name
                           FROM inventory_checks c
                           LEFT JOIN users us ON us.user_id = c.started_by
                           LEFT JOIN users ue ON ue.user_id = c.ended_by
                          WHERE c.check_id = ?");
    $st->execute([$checkId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * How far a check has got: one count per item state, the total, and 'left' = not checked / not counted yet.
 * @return array<string, int>
 */
function invc_summary(PDO $pdo, int $checkId): array
{
    $out = array_fill_keys(INVC_ITEM_STATES, 0);
    $st = $pdo->prepare('SELECT state, COUNT(*) FROM inventory_check_items WHERE check_id = ? GROUP BY state');
    $st->execute([$checkId]);
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $state => $n) {
        $out[(string)$state] = (int)$n;
    }
    $out['total'] = array_sum(array_intersect_key($out, array_flip(INVC_ITEM_STATES)));
    $out['left'] = $out['pending'];
    $out['done'] = $out['total'] - $out['pending'];
    return $out;
}

/**
 * The items of a check, with the people's names. Filtered by state ('' = all, 'pending', 'done') and a search
 * over label / location / ticket, paginated by the caller's LIMIT clause (pass '' for everything).
 *
 * For a part still pending, expected_qty is NULL in the table itself - it is read from stock only when the count
 * is submitted - so nothing here can show it early.
 *
 * @return array{rows: list<array<string, mixed>>, total: int}
 */
function invc_items(PDO $pdo, int $checkId, string $state = '', string $q = '', string $limit = ''): array
{
    $where = ['i.check_id = ?'];
    $args = [$checkId];
    if ($state === 'pending') {
        $where[] = "i.state = 'pending'";
    } elseif ($state === 'done') {
        $where[] = "i.state <> 'pending'";
    } elseif ($state !== '' && in_array($state, INVC_ITEM_STATES, true)) {
        $where[] = 'i.state = ?';
        $args[] = $state;
    }
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(i.label LIKE ? OR i.location LIKE ? OR i.ticket_id LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $w = ' WHERE ' . implode(' AND ', $where);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM inventory_check_items i' . $w);
    $cnt->execute($args);
    $st = $pdo->prepare("SELECT i.*,
                                COALESCE(NULLIF(ud.full_name, ''), ud.username) AS done_by_name,
                                COALESCE(NULLIF(ua.full_name, ''), ua.username) AS approved_by_name
                           FROM inventory_check_items i
                           LEFT JOIN users ud ON ud.user_id = i.done_by
                           LEFT JOIN users ua ON ua.user_id = i.approved_by" . $w . '
                          ORDER BY i.label, i.item_id' . $limit);
    $st->execute($args);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn()];
}

/** @return array<string, mixed>|null one item with names, by its machine / part */
function invc_item(PDO $pdo, int $checkId, string $kind, int $id): ?array
{
    $col = $kind === 'machines' ? 'equip_id' : 'part_id';
    $st = $pdo->prepare("SELECT i.*,
                                COALESCE(NULLIF(ud.full_name, ''), ud.username) AS done_by_name,
                                COALESCE(NULLIF(ua.full_name, ''), ua.username) AS approved_by_name
                           FROM inventory_check_items i
                           LEFT JOIN users ud ON ud.user_id = i.done_by
                           LEFT JOIN users ua ON ua.user_id = i.approved_by
                          WHERE i.check_id = ? AND i.$col = ?");
    $st->execute([$checkId, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * An item as the API and the page script receive it. Nothing about stock is in it until the item was counted.
 * @param array<string, mixed> $i
 * @return array<string, mixed>
 */
function invc_item_public(array $i, int $viewer): array
{
    $out = [
        'item_id'   => (int)$i['item_id'],
        'equip_id'  => $i['equip_id'] !== null ? (int)$i['equip_id'] : null,
        'part_id'   => $i['part_id'] !== null ? (int)$i['part_id'] : null,
        'label'     => (string)$i['label'],
        'location'  => (string)$i['location'],
        'state'     => (string)$i['state'],
        'done_by'   => (string)($i['done_by_name'] ?? ''),
        'done_at'   => (string)($i['done_at'] ?? ''),
        'self_done' => $i['done_by'] !== null && (int)$i['done_by'] === $viewer,
    ];
    if ($i['equip_id'] !== null) {
        $out['missing_comment'] = (string)($i['missing_comment'] ?? '');
        $out['ticket_id'] = (string)($i['ticket_id'] ?? '');
    } elseif ((string)$i['state'] !== 'pending') {
        $out += [
            'expected_qty'     => (int)$i['expected_qty'],
            'counted_qty'      => (int)$i['counted_qty'],
            'difference'       => (int)$i['difference'],
            'tolerance_pct'    => (float)$i['tolerance_pct'],
            'within_tolerance' => (int)$i['within_tolerance'] === 1,
            'approved_by'      => (string)($i['approved_by_name'] ?? ''),
            'approved_at'      => (string)($i['approved_at'] ?? ''),
            'ledger_id'        => $i['ledger_id'] !== null ? (int)$i['ledger_id'] : null,
        ];
    }
    return $out;
}

/**
 * A check as the API returns it.
 * @param array<string, mixed> $c
 * @return array<string, mixed>
 */
function invc_check_public(PDO $pdo, array $c): array
{
    return [
        'check_id'    => (int)$c['check_id'],
        'kind'        => (string)$c['kind'],
        'scope_type'  => (string)$c['scope_type'],
        'scope_id'    => $c['scope_id'] !== null ? (int)$c['scope_id'] : null,
        'scope_label' => invc_scope_text($c),
        'note'        => (string)($c['note'] ?? ''),
        'status'      => (string)$c['status'],
        'started_at'  => (string)$c['started_at'],
        'started_by'  => (string)($c['started_by_name'] ?? ''),
        'ends_at'     => (string)$c['ends_at'],
        'ended_at'    => (string)($c['ended_at'] ?? ''),
        'ended_by'    => (string)($c['ended_by_name'] ?? ''),
        'summary'     => invc_summary($pdo, (int)$c['check_id']),
    ];
}

/** @param array<string, mixed> $c */
function invc_scope_text(array $c): string
{
    return (string)$c['scope_type'] === 'plant' ? __('invc.scope.plant') : (string)$c['scope_label'];
}

/** @param array<string, mixed> $c */
function invc_kind_text(array $c): string
{
    return __('invc.kind.' . (string)$c['kind']);
}

/* ===================================================================================================== expiry */

/**
 * Close every open check whose window has ended, as EXPIRED. Called at the top of every request that touches
 * checks, and by scripts/inventory_checks_expire.php. Each check is flipped by one guarded UPDATE, so two requests
 * racing here expire it - and notify about it - exactly once.
 *
 * @return int how many checks expired now
 */
function invc_expire_due(PDO $pdo): int
{
    $n = 0;
    try {
        $due = $pdo->query("SELECT check_id FROM inventory_checks WHERE status = 'open' AND ends_at <= NOW()")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        error_log('[WCC invc] expiry scan: ' . $e->getMessage());
        return 0;
    }
    $flip = $pdo->prepare("UPDATE inventory_checks SET status = 'expired', ended_at = ends_at, ended_by = NULL
                            WHERE check_id = ? AND status = 'open' AND ends_at <= NOW()");
    foreach ($due as $id) {
        $flip->execute([(int)$id]);
        if ($flip->rowCount() !== 1) { continue; }
        $n++;
        $c = invc_get($pdo, (int)$id);
        if ($c === null) { continue; }
        $sum = invc_summary($pdo, (int)$id);
        invc_audit($pdo, 'inventory_check.expire', 'inventory_checks', (string)$id,
            ['status' => 'open'], ['status' => 'expired', 'ends_at' => $c['ends_at']] + $sum,
            'The time window ended: the check is closed as it stands; ' . $sum['left'] . ' item(s) not checked', true);
        invc_notify_event($pdo, $c, 'expired', null);
    }
    return $n;
}

/* ===================================================================================================== access */

/** @return list<string> the kinds of check the signed-in person can work on (tick / count / approve) */
function invc_work_kinds(): array
{
    $kinds = [];
    if (can(INVC_PERM_TICK)) { $kinds[] = 'machines'; }
    if (can(INVC_PERM_COUNT) || can(INVC_PERM_APPROVE)) { $kinds[] = 'parts'; }
    return $kinds;
}

/**
 * The open checks, inside their window, that the signed-in person can work on. A manager sees every open check.
 * @return list<array<string, mixed>>
 */
function invc_visible_open_checks(PDO $pdo): array
{
    $kinds = can(INVC_PERM_MANAGE) ? INVC_KINDS : invc_work_kinds();
    if ($kinds === []) { return []; }
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $st = $pdo->prepare("SELECT c.*, 1 AS live, COALESCE(NULLIF(us.full_name, ''), us.username) AS started_by_name, NULL AS ended_by_name
                           FROM inventory_checks c LEFT JOIN users us ON us.user_id = c.started_by
                          WHERE c.status = 'open' AND c.ends_at > NOW() AND c.kind IN ($in)
                          ORDER BY c.ends_at, c.check_id");
    $st->execute($kinds);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Holds the person any of the four check permissions? */
function invc_has_any_perm(): bool
{
    return can(INVC_PERM_MANAGE) || can(INVC_PERM_TICK) || can(INVC_PERM_COUNT) || can(INVC_PERM_APPROVE);
}

/**
 * May the signed-in person open the Inventory checks page? A manager always; anyone else only while a check they
 * can work on is open and inside its window. Expired checks are expired first, so "inside its window" is current.
 */
function invc_can_open_page(PDO $pdo): bool
{
    invc_expire_due($pdo);
    if (can(INVC_PERM_MANAGE)) { return true; }
    return invc_visible_open_checks($pdo) !== [];
}

/**
 * What the Admin Panel may show the signed-in person:
 *   'full'   - holds manage_settings: the whole panel, as before
 *   'checks' - no manage_settings, but may open the Inventory checks page now: that tile, and any other they hold (OP-99 A)
 *   'none'   - refused
 */
function invc_panel_mode(PDO $pdo): string
{
    if (can('manage_settings')) { return 'full'; }
    if (!invc_has_any_perm()) { return 'none'; }
    return invc_can_open_page($pdo) ? 'checks' : 'none';
}

/** When the time-locked access of a non-manager ends: the latest window end among their open checks, or null. */
function invc_access_until(PDO $pdo): ?string
{
    if (can(INVC_PERM_MANAGE)) { return null; }
    $end = null;
    foreach (invc_visible_open_checks($pdo) as $c) {
        if ($end === null || (string)$c['ends_at'] > $end) { $end = (string)$c['ends_at']; }
    }
    return $end;
}

/**
 * May the signed-in person look at this check? Managers: any. Others: only an open, live check of a kind they
 * work on - the history is the managers'.
 * @param array<string, mixed> $c
 */
function invc_can_view(array $c): bool
{
    if (can(INVC_PERM_MANAGE)) { return true; }
    return (int)($c['live'] ?? 0) === 1 && in_array((string)$c['kind'], invc_work_kinds(), true);
}

/* ===================================================================================================== scope */

/**
 * Workshops with their lines, for the start form.
 * @return list<array{workshop_id:int, name:string, lines: list<array{line_id:int, name:string}>}>
 */
function invc_scope_options(PDO $pdo): array
{
    $ws = [];
    foreach ($pdo->query('SELECT workshop_id, name FROM workshops ORDER BY display_order, name')->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $ws[(int)$w['workshop_id']] = ['workshop_id' => (int)$w['workshop_id'], 'name' => (string)$w['name'], 'lines' => []];
    }
    foreach ($pdo->query('SELECT line_id, workshop_id, name FROM production_lines ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $l) {
        if (isset($ws[(int)$l['workshop_id']])) {
            $ws[(int)$l['workshop_id']]['lines'][] = ['line_id' => (int)$l['line_id'], 'name' => (string)$l['name']];
        }
    }
    return array_values($ws);
}

/**
 * 'plant', 'workshop:12' or 'line:34' -> the scope with its name, or null when it names nothing.
 * @return array{type:string, id:?int, label:string}|null
 */
function invc_resolve_scope(PDO $pdo, string $scope): ?array
{
    if ($scope === 'plant') {
        return ['type' => 'plant', 'id' => null, 'label' => ''];
    }
    if (!preg_match('/^(workshop|line):([1-9][0-9]{0,9})$/', $scope, $m)) { return null; }
    $id = (int)$m[2];
    if ($m[1] === 'workshop') {
        $st = $pdo->prepare('SELECT name FROM workshops WHERE workshop_id = ?');
        $st->execute([$id]);
        $name = $st->fetchColumn();
        return $name === false ? null : ['type' => 'workshop', 'id' => $id, 'label' => (string)$name];
    }
    $st = $pdo->prepare('SELECT l.name, w.name AS ws FROM production_lines l JOIN workshops w ON w.workshop_id = l.workshop_id WHERE l.line_id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['type' => 'line', 'id' => $id, 'label' => $r['ws'] . ' / ' . $r['name']] : null;
}

/**
 * What a check of this kind and scope covers, as it is right now.
 * @param array{type:string, id:?int, label:string} $scope
 * @return list<array{id:int, label:string, location:string}>
 */
function invc_scope_items(PDO $pdo, string $kind, array $scope): array
{
    $args = [];
    if ($kind === 'machines') {
        $sql = "SELECT e.equip_id AS id, e.equip_name AS label,
                       TRIM(BOTH ' / ' FROM CONCAT(COALESCE(w.name, ''), ' / ', COALESCE(l.name, ''))) AS location
                  FROM equipment e
                  LEFT JOIN workshops w ON w.workshop_id = e.workshop_id
                  LEFT JOIN production_lines l ON l.line_id = e.line_id
                 WHERE e.deleted_at IS NULL AND e.is_placeholder = 0";
        if ($scope['type'] === 'workshop') { $sql .= ' AND e.workshop_id = ?'; $args[] = $scope['id']; }
        if ($scope['type'] === 'line')     { $sql .= ' AND e.line_id = ?';     $args[] = $scope['id']; }
        $sql .= ' ORDER BY e.equip_name, e.equip_id';
    } else {
        $sql = "SELECT p.part_id AS id, CONCAT(p.part_name, ' (', p.internal_code, ')') AS label,
                       CONCAT_WS(' · ', NULLIF(p.aisle, ''), NULLIF(p.rack, ''), NULLIF(p.shelf, ''), NULLIF(p.bin_code, '')) AS location
                  FROM inventory_parts p
                 WHERE p.deleted_at IS NULL AND (p.lifecycle_status IS NULL OR p.lifecycle_status <> 'Obsolete')";
        if ($scope['type'] !== 'plant') {
            $sql .= ' AND p.part_id IN (SELECT b.part_id FROM equipment_bom b JOIN equipment e ON e.equip_id = b.equip_id
                                         WHERE e.deleted_at IS NULL AND ' . ($scope['type'] === 'workshop' ? 'e.workshop_id' : 'e.line_id') . ' = ?)';
            $args[] = $scope['id'];
        }
        $sql .= ' ORDER BY p.part_name, p.part_id';
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['id' => (int)$r['id'], 'label' => (string)$r['label'], 'location' => (string)($r['location'] ?? '')];
    }
    return $out;
}

/**
 * A window end typed into a datetime-local field ('2026-10-15T18:00') or sent by the API ('2026-10-15 18:00[:00]')
 * as 'Y-m-d H:i:s', or null. Read as the server's local time, which is the database clock.
 */
function invc_parse_end(mixed $raw): ?string
{
    if (!is_string($raw)) { return null; }
    $raw = str_replace('T', ' ', trim($raw));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
        $d = DateTime::createFromFormat('!' . $fmt, $raw);
        if ($d !== false && $d->format($fmt) === $raw) { return $d->format('Y-m-d H:i:s'); }
    }
    return null;
}

/** Is this end inside the allowed window, on the database clock? Returns a failure reason or null. */
function invc_window_problem(PDO $pdo, string $end): ?string
{
    $st = $pdo->prepare('SELECT ? >= NOW() + INTERVAL ' . INVC_WINDOW_MIN_MINUTES . ' MINUTE AS ok_min,
                                ? <= NOW() + INTERVAL ' . INVC_WINDOW_MAX_DAYS . ' DAY AS ok_max');
    $st->execute([$end, $end]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    if ((int)($r['ok_min'] ?? 0) !== 1) { return 'window_too_short'; }
    if ((int)($r['ok_max'] ?? 0) !== 1) { return 'window_too_long'; }
    return null;
}

/* ===================================================================================================== start */

/**
 * Open a check. $in: kind, scope ('plant' | 'workshop:N' | 'line:N'), ends_at, note.
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function invc_start(PDO $pdo, int $actor, array $in): array
{
    if (!can(INVC_PERM_MANAGE)) { return invc_fail(403, 'forbidden'); }
    $kind = (string)($in['kind'] ?? '');
    if (!in_array($kind, INVC_KINDS, true)) { return invc_fail(422, 'bad_kind'); }
    $scope = invc_resolve_scope($pdo, is_string($in['scope'] ?? null) ? $in['scope'] : '');
    if ($scope === null) { return invc_fail(422, 'bad_scope'); }
    $end = invc_parse_end($in['ends_at'] ?? null);
    if ($end === null) { return invc_fail(422, 'bad_end'); }
    $why = invc_window_problem($pdo, $end);
    if ($why !== null) { return invc_fail(422, $why, ['min' => INVC_WINDOW_MIN_MINUTES, 'days' => INVC_WINDOW_MAX_DAYS]); }
    $note = is_string($in['note'] ?? null) ? trim((string)$in['note']) : '';
    if (mb_strlen($note) > 255) { return invc_fail(422, 'note_too_long'); }

    $items = invc_scope_items($pdo, $kind, $scope);
    if ($items === []) { return invc_fail(422, 'empty_scope'); }

    /* one start at a time, so two managers cannot open overlapping checks side by side */
    $lock = (int)$pdo->query("SELECT GET_LOCK('wcc_invc_start', 10)")->fetchColumn();
    if ($lock !== 1) { return invc_fail(409, 'busy'); }
    try {
        invc_expire_due($pdo);   /* a check whose window just ended no longer holds its items */
        $col = $kind === 'machines' ? 'equip_id' : 'part_id';
        $st = $pdo->prepare("SELECT i.$col AS id, i.check_id FROM inventory_check_items i JOIN inventory_checks c ON c.check_id = i.check_id
                              WHERE c.status = 'open' AND c.kind = ?");
        $st->execute([$kind]);
        $taken = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $taken[(int)$r['id']] = (int)$r['check_id']; }
        foreach ($items as $it) {
            if (isset($taken[$it['id']])) {
                return invc_fail(409, 'overlap', ['id' => $taken[$it['id']], 'item' => $it['label']]);
            }
        }

        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO inventory_checks (kind, scope_type, scope_id, scope_label, note, status, started_at, started_by, ends_at)
                       VALUES (?, ?, ?, ?, ?, 'open', NOW(), ?, ?)")
            ->execute([$kind, $scope['type'], $scope['id'], $scope['label'], $note !== '' ? $note : null, $actor > 0 ? $actor : null, $end]);
        $checkId = (int)$pdo->lastInsertId();
        foreach (array_chunk($items, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), "(?, ?, ?, ?, 'pending')"));
            $args = [];
            foreach ($chunk as $it) { array_push($args, $checkId, $it['id'], mb_substr((string)$it['label'], 0, 255), mb_substr((string)$it['location'], 0, 255)); }
            $pdo->prepare("INSERT INTO inventory_check_items (check_id, $col, label, location, state) VALUES $ph")->execute($args);
            if ($kind === 'machines') {
                /* 0054's flag keeps its meaning for the APIs that return it: 0 = not found (yet) in the open check */
                $ids = array_column($chunk, 'id');
                $pdo->prepare('UPDATE equipment SET equipment_checked_ok = 0 WHERE equip_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                    ->execute($ids);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] start: ' . $e->getMessage());
        return invc_fail(500, 'failed');
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('wcc_invc_start')");
    }

    $c = invc_get($pdo, $checkId);
    invc_audit($pdo, 'inventory_check.start', 'inventory_checks', (string)$checkId, null,
        ['kind' => $kind, 'scope' => $scope, 'ends_at' => $end, 'items' => count($items), 'note' => $note],
        'Inventory check opened: ' . count($items) . ' item(s), window until ' . $end);
    if ($c !== null) { invc_notify_event($pdo, $c, 'started', $actor); }
    return ['ok' => true, 'check_id' => $checkId, 'items' => count($items)];
}

/* ===================================================================================================== new machines */

/**
 * DR-05 (David, 2026-10-20 / 21): a machine created while a machine check is open whose scope covers it - the whole
 * plant, its workshop or its line - joins that check as PENDING: it gets a row and the confirm button, and its flag
 * (equipment_checked_ok) is 0, "not found yet". A check used to work only from the list frozen at its start, so a
 * machine copied or registered during the check was on no list and could never be checked. Every new machine, copied
 * or registered from scratch: the equipment vault and REST v1 call this right after their INSERT. Outside an open
 * check nothing changes - the flag keeps its default.
 *
 * The narrowest covering check wins (line, then workshop, then plant), with the scope rules of invc_scope_items; a
 * machine already in an open check is left alone (two open machine checks never share one); a line placeholder never
 * joins. Runs under the start lock, so it cannot race a check being opened, and inside the caller's transaction when
 * there is one. Never throws: a failure is logged and the machine is simply not in the check - creating a machine must
 * not fail because of a check.
 *
 * Returns the check it joined, or null.
 */
function invc_join_new_machine(PDO $pdo, int $equipId): ?int
{
    $own = !$pdo->inTransaction();
    $locked = false;
    $m = null;
    $checkId = 0;
    try {
        $st = $pdo->prepare("SELECT e.equip_name, e.is_placeholder, e.workshop_id, e.line_id,
                                    TRIM(BOTH ' / ' FROM CONCAT(COALESCE(w.name, ''), ' / ', COALESCE(l.name, ''))) AS location
                               FROM equipment e
                               LEFT JOIN workshops w ON w.workshop_id = e.workshop_id
                               LEFT JOIN production_lines l ON l.line_id = e.line_id
                              WHERE e.equip_id = ? AND e.deleted_at IS NULL");
        $st->execute([$equipId]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        if (!$m || (int)$m['is_placeholder'] === 1) { return null; }
        $locked = (int)$pdo->query("SELECT GET_LOCK('wcc_invc_start', 10)")->fetchColumn() === 1;
        if (!$locked) {
            error_log('[WCC invc] new machine ' . $equipId . ': the check lock was busy, so it did not join an open check');
            return null;
        }
        if (invc_open_check_for($pdo, 'machines', $equipId) !== null) { return null; }
        $st = $pdo->prepare("SELECT check_id FROM inventory_checks
                              WHERE kind = 'machines' AND status = 'open' AND ends_at > NOW()
                                AND (scope_type = 'plant' OR (scope_type = 'workshop' AND scope_id = ?) OR (scope_type = 'line' AND scope_id = ?))
                              ORDER BY FIELD(scope_type, 'line', 'workshop', 'plant'), check_id DESC LIMIT 1");
        $st->execute([$m['workshop_id'], $m['line_id']]);
        $found = $st->fetchColumn();
        if ($found === false) { return null; }
        $checkId = (int)$found;
        if ($own) { $pdo->beginTransaction(); }
        $ins = $pdo->prepare("INSERT IGNORE INTO inventory_check_items (check_id, equip_id, label, location, state) VALUES (?, ?, ?, ?, 'pending')");
        $ins->execute([$checkId, $equipId, mb_substr((string)$m['equip_name'], 0, 255), mb_substr((string)$m['location'], 0, 255)]);
        $joined = $ins->rowCount() === 1;
        if ($joined) {
            $pdo->prepare('UPDATE equipment SET equipment_checked_ok = 0 WHERE equip_id = ?')->execute([$equipId]);
        }
        if ($own) { $pdo->commit(); }
        if (!$joined) { return null; }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] new machine ' . $equipId . ' could not join the open check: ' . $e->getMessage());
        return null;
    } finally {
        if ($locked) { $pdo->query("SELECT RELEASE_LOCK('wcc_invc_start')"); }
    }
    invc_audit($pdo, 'inventory_check.machine_joined', 'inventory_checks', (string)$checkId, null,
        ['equip_id' => $equipId, 'label' => (string)$m['equip_name']], 'A machine created during the check joined it: ' . (string)$m['equip_name']);
    return $checkId;
}

/* ===================================================================================================== locking */

/**
 * Inside a transaction: the check, locked (share for item actions that may run side by side, update for the
 * ones that must run alone), refused unless it is open and inside its window.
 * @return array<string, mixed>|array{ok:false, code:int, reason:string, error:string}
 */
function invc_lock_open_check(PDO $pdo, int $checkId, bool $exclusive): array
{
    $st = $pdo->prepare('SELECT *, (ends_at > NOW()) AS in_window FROM inventory_checks WHERE check_id = ?'
        . ($exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE'));
    $st->execute([$checkId]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) { return invc_fail(404, 'no_check'); }
    if ((string)$c['status'] !== 'open') { return invc_fail(409, 'not_open_' . (string)$c['status']); }
    if ((int)$c['in_window'] !== 1) { return invc_fail(409, 'not_open_expired'); }
    return $c;
}

/**
 * The open machine check that holds this machine (two open machine checks never share one). For the old API
 * contract, whose tick named only the machine.
 */
function invc_open_check_for(PDO $pdo, string $kind, int $id): ?int
{
    $col = $kind === 'machines' ? 'equip_id' : 'part_id';
    $st = $pdo->prepare("SELECT c.check_id FROM inventory_check_items i JOIN inventory_checks c ON c.check_id = i.check_id
                          WHERE c.status = 'open' AND c.kind = ? AND i.$col = ? ORDER BY c.check_id DESC LIMIT 1");
    $st->execute([$kind, $id]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * Lock the check (share) and the item (update) for an item action. Returns [check, item] or a failure.
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}|array{ok:false, code:int, reason:string, error:string}
 */
function invc_lock_item(PDO $pdo, int $checkId, string $kind, int $id): array
{
    $c = invc_lock_open_check($pdo, $checkId, false);
    if (isset($c['ok'])) { return $c; }
    if ((string)$c['kind'] !== $kind) { return invc_fail(409, 'wrong_kind'); }
    $col = $kind === 'machines' ? 'equip_id' : 'part_id';
    $st = $pdo->prepare("SELECT * FROM inventory_check_items WHERE check_id = ? AND $col = ? FOR UPDATE");
    $st->execute([$checkId, $id]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) { return invc_fail(404, 'no_item'); }
    return [$c, $item];
}

/* ===================================================================================================== machines */

/**
 * Confirm a machine as found ($to = 'found'), or take a confirmation back ($to = 'pending'). A machine marked
 * missing that turns up can be confirmed found; its ticket stays, as the record that it was looked for.
 * @return array<string, mixed>
 */
function invc_set_machine(PDO $pdo, int $actor, int $checkId, int $equipId, string $to): array
{
    if (!can(INVC_PERM_TICK)) { return invc_fail(403, 'forbidden'); }
    if ($to !== 'found' && $to !== 'pending') { return invc_fail(400, 'bad_action'); }
    try {
        $pdo->beginTransaction();
        $got = invc_lock_item($pdo, $checkId, 'machines', $equipId);
        if (isset($got['ok'])) { $pdo->rollBack(); return $got; }
        [, $item] = $got;
        $from = (string)$item['state'];
        if ($from === $to) {
            $pdo->rollBack();
            return ['ok' => true, 'changed' => false, 'item' => invc_item($pdo, $checkId, 'machines', $equipId), 'summary' => invc_summary($pdo, $checkId)];
        }
        if ($to === 'pending' && $from !== 'found') {
            $pdo->rollBack();
            return invc_fail(409, 'undo_missing');
        }
        $pdo->prepare('UPDATE inventory_check_items SET state = ?, done_by = ?, done_at = ' . ($to === 'found' ? 'NOW()' : 'NULL') . ' WHERE item_id = ?')
            ->execute([$to, $to === 'found' ? $actor : null, (int)$item['item_id']]);
        $pdo->prepare('UPDATE equipment SET equipment_checked_ok = ? WHERE equip_id = ?')->execute([$to === 'found' ? 1 : 0, $equipId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] machine ' . $to . ': ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }
    invc_audit($pdo, $to === 'found' ? 'inventory_check.machine_found' : 'inventory_check.machine_undo',
        'inventory_check_items', (string)$item['item_id'],
        ['state' => $from, 'equip_id' => $equipId], ['state' => $to, 'equip_id' => $equipId],
        'Inventory check #' . $checkId);
    return ['ok' => true, 'changed' => true, 'item' => invc_item($pdo, $checkId, 'machines', $equipId), 'summary' => invc_summary($pdo, $checkId)];
}

/**
 * The machine is not where it should be: mark it MISSING with a comment, and raise a follow-up ticket for it, in
 * one transaction - an item is never missing without its ticket (and the schema refuses it besides).
 * @return array<string, mixed>
 */
function invc_mark_missing(PDO $pdo, int $actor, int $checkId, int $equipId, mixed $comment): array
{
    if (!can(INVC_PERM_TICK)) { return invc_fail(403, 'forbidden'); }
    $comment = is_string($comment) ? trim($comment) : '';
    $len = mb_strlen($comment);
    if ($len < INVC_COMMENT_MIN || $len > INVC_COMMENT_MAX) {
        return invc_fail(422, 'comment_required', ['min' => INVC_COMMENT_MIN, 'max' => INVC_COMMENT_MAX]);
    }
    require_once __DIR__ . '/ticketid.php';
    require_once __DIR__ . '/techident.php';
    $reporter = wcc_tech_name();
    try {
        $pdo->beginTransaction();
        $got = invc_lock_item($pdo, $checkId, 'machines', $equipId);
        if (isset($got['ok'])) { $pdo->rollBack(); return $got; }
        [, $item] = $got;
        $from = (string)$item['state'];
        if ($from === 'missing') { $pdo->rollBack(); return invc_fail(409, 'already_missing'); }
        $desc = __('invc.ticket.fault_desc', ['id' => $checkId, 'machine' => (string)$item['label'], 'comment' => $comment]);
        $ins = $pdo->prepare("INSERT INTO active_tickets (ticket_id, equip_id, report_date, report_time, announced_by, fault_desc, priority, event_class, status)
                              VALUES (?, ?, CURDATE(), CURTIME(), ?, ?, 'normal', 'inspection', 'OPEN')");
        $ticketId = wcc_insert_ticket($pdo, static function (string $id) use ($ins, $equipId, $reporter, $desc): void {
            $ins->execute([$id, $equipId, $reporter, $desc]);
        });
        $pdo->prepare("UPDATE inventory_check_items SET state = 'missing', missing_comment = ?, ticket_id = ?, done_by = ?, done_at = NOW() WHERE item_id = ?")
            ->execute([$comment, $ticketId, $actor, (int)$item['item_id']]);
        $pdo->prepare('UPDATE equipment SET equipment_checked_ok = 0 WHERE equip_id = ?')->execute([$equipId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] missing: ' . get_class($e) . ': ' . $e->getMessage());
        return invc_fail(500, 'ticket_failed');
    }

    /* the ticket's own trail, as every ticket creation writes it (api/submit_ticket.php, REST v1) */
    wcc_audit_log('ticket.create', 'active_tickets', $ticketId, null,
        ['equip_id' => $equipId, 'priority' => 'normal', 'event_class' => 'inspection', 'announced_by' => $reporter],
        'Raised by inventory check #' . $checkId . ': machine marked missing');
    invc_audit($pdo, 'inventory_check.machine_missing', 'inventory_check_items', (string)$item['item_id'],
        ['state' => $from, 'equip_id' => $equipId], ['state' => 'missing', 'equip_id' => $equipId, 'ticket_id' => $ticketId, 'comment' => $comment],
        'Inventory check #' . $checkId . ': follow-up ticket ' . $ticketId);
    /* OP-66: a new ticket's audience - the technicians and the supervisors of the machine's workshop */
    require_once __DIR__ . '/ticket_notify.php';
    $told = wcc_ticket_notify($pdo, 'new', $ticketId, $actor, 'ticket_new',
        ['key' => 'notify.ticket.new', 'vars' => ['desc' => mb_substr($desc, 0, 60), 'id' => $ticketId]], '/_maint/active_tickets.php', 'info');
    require_once __DIR__ . '/pcm_resp.php';
    pcm_raci_ticket_raised($pdo, $ticketId, $equipId, $actor, false, $told);

    return ['ok' => true, 'changed' => true, 'ticket_id' => $ticketId,
            'item' => invc_item($pdo, $checkId, 'machines', $equipId), 'summary' => invc_summary($pdo, $checkId)];
}

/* ===================================================================================================== parts */

/**
 * Is a difference within a tolerance (% of the expected quantity)? Whole numbers only - the percentage has two
 * decimals - so there is no float rounding at the edge: |diff| * 10000 <= expected * pct * 100.
 */
function invc_within_tolerance(int $expected, int $counted, float $tolerancePct): bool
{
    $diff = abs($counted - $expected);
    return $diff * 10000 <= abs($expected) * (int)round($tolerancePct * 100);
}

/**
 * Submit a BLIND count. The expected quantity is the stock level read now, under a lock; until this moment it is
 * not part of the check. Returns the reveal: expected, counted, difference, the tolerance used, within or not.
 * @return array<string, mixed>
 */
function invc_submit_count(PDO $pdo, int $actor, int $checkId, int $partId, mixed $counted): array
{
    if (!can(INVC_PERM_COUNT)) { return invc_fail(403, 'forbidden'); }
    if (is_bool($counted) || is_array($counted) || $counted === null || $counted === '') { return invc_fail(422, 'bad_count'); }
    $n = filter_var(is_string($counted) ? trim($counted) : $counted, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
    if ($n === false) { return invc_fail(422, 'bad_count'); }
    try {
        $pdo->beginTransaction();
        $got = invc_lock_item($pdo, $checkId, 'parts', $partId);
        if (isset($got['ok'])) { $pdo->rollBack(); return $got; }
        [, $item] = $got;
        if ((string)$item['state'] !== 'pending') { $pdo->rollBack(); return invc_fail(409, 'already_counted'); }
        $p = $pdo->prepare('SELECT stock_level, count_tolerance_pct FROM inventory_parts WHERE part_id = ? LOCK IN SHARE MODE');
        $p->execute([$partId]);
        $part = $p->fetch(PDO::FETCH_ASSOC);
        if (!$part) { $pdo->rollBack(); return invc_fail(404, 'no_item'); }
        $expected = (int)$part['stock_level'];
        $tol = (float)$part['count_tolerance_pct'];
        $within = invc_within_tolerance($expected, $n, $tol);
        $state = $within ? 'counted' : 'awaiting_approval';
        $pdo->prepare('UPDATE inventory_check_items SET state = ?, expected_qty = ?, counted_qty = ?, difference = ?, tolerance_pct = ?,
                              within_tolerance = ?, done_by = ?, done_at = NOW() WHERE item_id = ?')
            ->execute([$state, $expected, $n, $n - $expected, $tol, $within ? 1 : 0, $actor, (int)$item['item_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] count: ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }
    invc_audit($pdo, 'inventory_check.count', 'inventory_check_items', (string)$item['item_id'],
        ['state' => 'pending', 'part_id' => $partId],
        ['state' => $state, 'part_id' => $partId, 'expected' => $expected, 'counted' => $n, 'difference' => $n - $expected, 'tolerance_pct' => $tol],
        'Inventory check #' . $checkId . ($within ? ': within tolerance, recorded - stock unchanged' : ': outside tolerance, waiting for approval - stock unchanged'));
    if (!$within) {
        $c = invc_get($pdo, $checkId);
        if ($c !== null) {
            invc_notify_holders($pdo, [INVC_PERM_APPROVE], 'invc_count_approval', 'invc.notify.approval',
                ['id' => $checkId, 'part' => (string)$item['label']], INVC_PAGE . '?check=' . $checkId . '&state=awaiting_approval', 'warning', $actor);
        }
    }
    return ['ok' => true, 'changed' => true, 'within' => $within, 'expected' => $expected, 'counted' => $n,
            'difference' => $n - $expected, 'tolerance_pct' => $tol,
            'item' => invc_item($pdo, $checkId, 'parts', $partId), 'summary' => invc_summary($pdo, $checkId)];
}

/**
 * An approver decides a count outside tolerance: 'approve' corrects stock by the counted difference, 'recount'
 * throws the count away and puts the part back to be counted. Never by the person who counted it.
 * @return array<string, mixed>
 */
function invc_decide_count(PDO $pdo, int $actor, int $checkId, int $partId, string $decision): array
{
    if (!can(INVC_PERM_APPROVE)) { return invc_fail(403, 'forbidden'); }
    if ($decision !== 'approve' && $decision !== 'recount') { return invc_fail(400, 'bad_action'); }
    $ledgerId = null;
    $old = $new = 0;
    try {
        $pdo->beginTransaction();
        $got = invc_lock_item($pdo, $checkId, 'parts', $partId);
        if (isset($got['ok'])) { $pdo->rollBack(); return $got; }
        [, $item] = $got;
        if ((string)$item['state'] !== 'awaiting_approval') { $pdo->rollBack(); return invc_fail(409, 'not_awaiting'); }
        if ((int)$item['done_by'] === $actor) { $pdo->rollBack(); return invc_fail(409, 'approver_is_counter'); }

        if ($decision === 'recount') {
            $pdo->prepare("UPDATE inventory_check_items SET state = 'pending', expected_qty = NULL, counted_qty = NULL, difference = NULL,
                                  tolerance_pct = NULL, within_tolerance = NULL, done_by = NULL, done_at = NULL WHERE item_id = ?")
                ->execute([(int)$item['item_id']]);
        } else {
            /* the REST stock adjustment's path (api/v1/resources/inventory.php PUT): a locked read, the stock,
               a ledger row, an audit row, then the reorder check - by the counted DIFFERENCE, so whatever moved
               between the count and this approval is not wiped out */
            $cur = $pdo->prepare('SELECT stock_level FROM inventory_parts WHERE part_id = ? FOR UPDATE');
            $cur->execute([$partId]);
            $oldRaw = $cur->fetchColumn();
            if ($oldRaw === false) { $pdo->rollBack(); return invc_fail(404, 'no_item'); }
            $old = (int)$oldRaw;
            $new = max(0, $old + (int)$item['difference']);
            if ($new !== $old) {
                $names = invc_names($pdo, [(int)$item['done_by'], $actor]);
                $notes = __('invc.ledger.note', [
                    'id' => $checkId, 'counted' => (int)$item['counted_qty'], 'expected' => (int)$item['expected_qty'],
                    'counter' => $names[(int)$item['done_by']] ?? ('#' . (int)$item['done_by']),
                    'approver' => $names[$actor] ?? ('#' . $actor),
                ]);
                $pdo->prepare('UPDATE inventory_parts SET stock_level = ? WHERE part_id = ?')->execute([$new, $partId]);
                $pdo->prepare("INSERT INTO inventory_ledger (part_id, change_qty, reason, reference_type, reference_id, notes, actor_user_id)
                               VALUES (?, ?, ?, 'inventory_checks', ?, ?, ?)")
                    ->execute([$partId, $new - $old, INVC_LEDGER_REASON, (string)$checkId, $notes, $actor]);
                $ledgerId = (int)$pdo->lastInsertId();
            }
            $pdo->prepare("UPDATE inventory_check_items SET state = 'approved', approved_by = ?, approved_at = NOW(), ledger_id = ? WHERE item_id = ?")
                ->execute([$actor, $ledgerId, (int)$item['item_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] ' . $decision . ': ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }

    $before = ['state' => 'awaiting_approval', 'part_id' => $partId, 'expected' => (int)$item['expected_qty'],
               'counted' => (int)$item['counted_qty'], 'difference' => (int)$item['difference'], 'counted_by' => (int)$item['done_by']];
    if ($decision === 'recount') {
        invc_audit($pdo, 'inventory_check.recount', 'inventory_check_items', (string)$item['item_id'], $before, ['state' => 'pending'],
            'Inventory check #' . $checkId . ': count sent back to be counted again - stock unchanged');
    } else {
        if ($ledgerId !== null) {
            wcc_audit_log('inventory.adjust', 'inventory_parts', (string)$partId, ['stock_level' => $old],
                ['stock_level' => $new, 'qty' => $new - $old, 'ledger_id' => $ledgerId], 'Stock count, inventory check #' . $checkId);
        }
        invc_audit($pdo, 'inventory_check.approve', 'inventory_check_items', (string)$item['item_id'], $before,
            ['state' => 'approved', 'stock_before' => $old, 'stock_after' => $new, 'ledger_id' => $ledgerId],
            'Inventory check #' . $checkId . ': difference approved' . ($ledgerId === null ? ' - stock already at the floor, nothing moved' : ''));
        if ($new < $old) {
            require_once __DIR__ . '/reorder.php';
            wcc_check_and_reorder($pdo, $partId, $actor);
        }
    }
    return ['ok' => true, 'changed' => true, 'ledger_id' => $ledgerId,
            'item' => invc_item($pdo, $checkId, 'parts', $partId), 'summary' => invc_summary($pdo, $checkId)];
}

/* ===================================================================================================== the check */

/**
 * Close a check. Refused while anything is still to be checked / counted or a count waits for approval - an
 * incomplete check ends by expiring or by an abort, both of which report what was left.
 * @return array<string, mixed>
 */
function invc_close(PDO $pdo, int $actor, int $checkId): array
{
    if (!can(INVC_PERM_MANAGE)) { return invc_fail(403, 'forbidden'); }
    try {
        $pdo->beginTransaction();
        $c = invc_lock_open_check($pdo, $checkId, true);
        if (isset($c['ok'])) { $pdo->rollBack(); return $c; }
        $sum = invc_summary($pdo, $checkId);
        if ($sum['pending'] > 0) { $pdo->rollBack(); return invc_fail(409, 'items_left', ['n' => $sum['pending']]) + ['summary' => $sum]; }
        if ($sum['awaiting_approval'] > 0) { $pdo->rollBack(); return invc_fail(409, 'approvals_left', ['n' => $sum['awaiting_approval']]) + ['summary' => $sum]; }
        $pdo->prepare("UPDATE inventory_checks SET status = 'closed', ended_at = NOW(), ended_by = ? WHERE check_id = ?")->execute([$actor, $checkId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] close: ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }
    invc_audit($pdo, 'inventory_check.close', 'inventory_checks', (string)$checkId, ['status' => 'open'], ['status' => 'closed'] + $sum,
        'Inventory check closed: ' . $sum['missing'] . ' machine(s) missing, ' . $sum['approved'] . ' count(s) corrected');
    $c = invc_get($pdo, $checkId);
    if ($c !== null) { invc_notify_event($pdo, $c, 'closed', $actor); }
    return ['ok' => true, 'summary' => $sum];
}

/**
 * Give up on an open check: the password again (throttled, like the 0054 endpoint), then status 'aborted' and the
 * report as it stands. Machines not found keep their 0 flag - the record of what was not found.
 * @return array<string, mixed>
 */
function invc_abort(PDO $pdo, int $actor, int $checkId, mixed $password): array
{
    if (!can(INVC_PERM_MANAGE)) { return invc_fail(403, 'forbidden'); }
    $c = invc_get($pdo, $checkId);
    if ($c === null) { return invc_fail(404, 'no_check'); }
    if ((int)$c['live'] !== 1) { return invc_fail(409, 'not_open_' . ((string)$c['status'] === 'open' ? 'expired' : (string)$c['status'])); }
    $password = is_string($password) ? $password : '';
    if ($password === '') { return invc_fail(422, 'password_required'); }
    require_once __DIR__ . '/signin.php';
    if (wcc_rate_blocked('reauth', WCC_SIGNIN_MAX_TRIES, WCC_SIGNIN_WINDOW)) { return invc_fail(429, 'throttled'); }
    if (!wcc_signin_reauth($pdo, $actor, $password)) { return invc_fail(403, 'password_wrong'); }
    try {
        $pdo->beginTransaction();
        $c = invc_lock_open_check($pdo, $checkId, true);
        if (isset($c['ok'])) { $pdo->rollBack(); return $c; }
        $pdo->prepare("UPDATE inventory_checks SET status = 'aborted', ended_at = NOW(), ended_by = ? WHERE check_id = ?")->execute([$actor, $checkId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] abort: ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }
    $sum = invc_summary($pdo, $checkId);
    invc_audit($pdo, 'inventory_check.abort', 'inventory_checks', (string)$checkId, ['status' => 'open'], ['status' => 'aborted'] + $sum,
        'Inventory check aborted with the password re-check: ' . $sum['left'] . ' item(s) not checked');
    $c = invc_get($pdo, $checkId);
    if ($c !== null) { invc_notify_event($pdo, $c, 'aborted', $actor); }
    return ['ok' => true, 'summary' => $sum];
}

/**
 * Move the end of an open check's window later.
 * @return array<string, mixed>
 */
function invc_extend(PDO $pdo, int $actor, int $checkId, mixed $endsAt): array
{
    if (!can(INVC_PERM_MANAGE)) { return invc_fail(403, 'forbidden'); }
    $end = invc_parse_end($endsAt);
    if ($end === null) { return invc_fail(422, 'bad_end'); }
    $why = invc_window_problem($pdo, $end);
    if ($why !== null) { return invc_fail(422, $why, ['min' => INVC_WINDOW_MIN_MINUTES, 'days' => INVC_WINDOW_MAX_DAYS]); }
    try {
        $pdo->beginTransaction();
        $c = invc_lock_open_check($pdo, $checkId, true);
        if (isset($c['ok'])) { $pdo->rollBack(); return $c; }
        if ($end <= (string)$c['ends_at']) { $pdo->rollBack(); return invc_fail(422, 'not_later'); }
        $pdo->prepare('UPDATE inventory_checks SET ends_at = ? WHERE check_id = ?')->execute([$end, $checkId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC invc] extend: ' . $e->getMessage());
        return invc_fail(500, 'failed');
    }
    invc_audit($pdo, 'inventory_check.extend', 'inventory_checks', (string)$checkId, ['ends_at' => $c['ends_at']], ['ends_at' => $end],
        'Inventory check window moved');
    return ['ok' => true, 'ends_at' => $end];
}

/* ===================================================================================================== tolerance */

/**
 * A part's count tolerance, in % of the expected quantity (0..100, two decimals). manage_inventory. Refused while
 * the part is in an open check, so nobody moves the goalposts in the middle of a count.
 * @return array<string, mixed>
 */
function invc_set_tolerance(PDO $pdo, int $actor, int $partId, mixed $pct): array
{
    if (!can(INVC_PERM_TOLERANCE)) { return invc_fail(403, 'forbidden'); }
    $raw = is_string($pct) ? str_replace(',', '.', trim($pct)) : $pct;
    if (is_bool($raw) || is_array($raw) || $raw === null || $raw === '' || !is_numeric($raw)
        || !preg_match('/^\d{1,3}(\.\d{1,2})?$/', (string)$raw) || (float)$raw > 100) {
        return invc_fail(422, 'bad_tolerance');
    }
    $value = round((float)$raw, 2);
    $cur = $pdo->prepare('SELECT count_tolerance_pct FROM inventory_parts WHERE part_id = ?');
    $cur->execute([$partId]);
    $old = $cur->fetchColumn();
    if ($old === false) { return invc_fail(404, 'no_part'); }
    if (invc_open_check_for($pdo, 'parts', $partId) !== null) { return invc_fail(409, 'part_in_open_check'); }
    if ((float)$old === $value) { return ['ok' => true, 'changed' => false, 'tolerance_pct' => $value]; }
    $pdo->prepare('UPDATE inventory_parts SET count_tolerance_pct = ? WHERE part_id = ?')->execute([$value, $partId]);
    invc_audit($pdo, 'inventory.count_tolerance', 'inventory_parts', (string)$partId,
        ['count_tolerance_pct' => (float)$old], ['count_tolerance_pct' => $value], 'Stock count tolerance');
    return ['ok' => true, 'changed' => true, 'tolerance_pct' => $value];
}

/* ===================================================================================================== dispatch */

/**
 * One entry for every write, shared by the page (form posts) and the API (JSON). $in is the request body.
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function invc_dispatch(PDO $pdo, int $actor, string $action, array $in): array
{
    if ($actor <= 0) { return invc_fail(401, 'no_actor'); }
    invc_expire_due($pdo);
    $int = static function (mixed $v): int {
        if (is_bool($v) || is_array($v)) { return 0; }
        $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $n === false ? 0 : (int)$n;
    };
    $check = $int($in['check_id'] ?? null);
    $equip = $int($in['equip_id'] ?? null);
    $part = $int($in['part_id'] ?? null);
    if (in_array($action, ['found', 'undo', 'missing', 'tick'], true) && $equip === 0) { return invc_fail(422, 'bad_item'); }
    if (in_array($action, ['count', 'approve', 'recount'], true) && $part === 0) { return invc_fail(422, 'bad_item'); }
    if (in_array($action, ['found', 'undo', 'missing', 'tick'], true) && $check === 0) {
        /* the 0054 contract named only the machine: it is in at most one open machine check */
        $check = invc_open_check_for($pdo, 'machines', $equip) ?? 0;
        if ($check === 0) { return invc_fail(409, 'no_open_check'); }
    }
    if (in_array($action, ['close', 'abort', 'extend', 'count', 'approve', 'recount'], true) && $check === 0) {
        return invc_fail(422, 'bad_check');
    }
    return match ($action) {
        'start'     => invc_start($pdo, $actor, $in),
        'found'     => invc_set_machine($pdo, $actor, $check, $equip, 'found'),
        'undo'      => invc_set_machine($pdo, $actor, $check, $equip, 'pending'),
        /* 0054's tick: {checked: true|false} */
        'tick'      => invc_set_machine($pdo, $actor, $check, $equip,
                           in_array($in['checked'] ?? true, [false, 0, '0', 'false'], true) ? 'pending' : 'found'),
        'missing'   => invc_mark_missing($pdo, $actor, $check, $equip, $in['comment'] ?? null),
        'count'     => invc_submit_count($pdo, $actor, $check, $part, $in['counted'] ?? null),
        'approve'   => invc_decide_count($pdo, $actor, $check, $part, 'approve'),
        'recount'   => invc_decide_count($pdo, $actor, $check, $part, 'recount'),
        'close'     => invc_close($pdo, $actor, $check),
        'abort'     => invc_abort($pdo, $actor, $check, $in['password'] ?? null),
        'extend'    => invc_extend($pdo, $actor, $check, $in['ends_at'] ?? null),
        'tolerance' => invc_set_tolerance($pdo, $actor, $part, $in['tolerance_pct'] ?? null),
        'restart'   => invc_fail(410, 'restart_gone'),
        default     => invc_fail(400, 'bad_action'),
    };
}

/**
 * What to tell the person after a write went through.
 * @param array<string, mixed> $r
 */
function invc_done_message(string $action, array $r): string
{
    if ($action === 'missing' && isset($r['ticket_id'])) { return __('invc.done.missing_ticket', ['ticket' => (string)$r['ticket_id']]); }
    if ($action === 'count') { return __(!empty($r['within']) ? 'invc.done.count_ok' : 'invc.done.count_bad'); }
    if ($action === 'tick') { $action = (($r['item']['state'] ?? '') === 'found') ? 'found' : 'undo'; }
    $known = ['start', 'found', 'undo', 'approve', 'recount', 'close', 'extend', 'abort', 'tolerance'];
    return __('invc.done.' . (in_array($action, $known, true) ? $action : 'saved'));
}

/**
 * Where the page goes back to after a form post (post-redirect-get): rebuilt from whole numbers and whitelisted
 * words only, so nothing the client posted reaches the Location header as text. The search text is not carried.
 * @param array<string, mixed> $p check, view, state, page, per - as posted (ret_*) or as read from the query
 */
function invc_return_url(array $p, int $revealed = 0): string
{
    $num = static fn(mixed $v): int => (is_int($v) || (is_string($v) && ctype_digit($v))) ? (int)$v : 0;
    $q = [];
    if ($num($p['check'] ?? null) > 0) { $q[] = 'check=' . $num($p['check']); }
    foreach (['view' => ['history', 'tolerances'], 'state' => array_merge(['done'], INVC_ITEM_STATES)] as $k => $allowed) {
        $i = array_search(is_string($p[$k] ?? null) ? $p[$k] : '', $allowed, true);
        if ($i !== false) { $q[] = $k . '=' . $allowed[$i]; }
    }
    if ($num($p['page'] ?? null) > 1) { $q[] = 'page=' . $num($p['page']); }
    $per = $num($p['per'] ?? null);
    if (in_array($per, [25, 50, 100, 250], true)) { $q[] = 'per=' . $per; }
    if ($revealed > 0) { $q[] = 'revealed=' . $revealed; }
    return INVC_PAGE . ($q !== [] ? '?' . implode('&', $q) : '');
}

/* ===================================================================================================== history */

/**
 * The checks, newest first, with their progress, for the history list.
 * @param array{page:int, per:int, offset:int, q:string, all:bool} $pg
 * @return array{rows: list<array<string, mixed>>, total: int}
 */
function invc_history(PDO $pdo, array $pg, string $status = '', string $kind = ''): array
{
    $where = [];
    $args = [];
    if (in_array($status, INVC_STATUSES, true)) { $where[] = 'c.status = ?'; $args[] = $status; }
    if (in_array($kind, INVC_KINDS, true)) { $where[] = 'c.kind = ?'; $args[] = $kind; }
    if ($pg['q'] !== '') {
        $like = '%' . addcslashes($pg['q'], '%_\\') . '%';
        $where[] = '(c.scope_label LIKE ? OR c.note LIKE ?)';
        array_push($args, $like, $like);
    }
    $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM inventory_checks c' . $w);
    $cnt->execute($args);
    $lim = $pg['all'] ? '' : ' LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset'];
    $st = $pdo->prepare("SELECT c.*, (c.status = 'open' AND c.ends_at > NOW()) AS live,
                                COALESCE(NULLIF(us.full_name, ''), us.username) AS started_by_name,
                                COALESCE(NULLIF(ue.full_name, ''), ue.username) AS ended_by_name,
                                (SELECT COUNT(*) FROM inventory_check_items i WHERE i.check_id = c.check_id) AS n_total,
                                (SELECT COUNT(*) FROM inventory_check_items i WHERE i.check_id = c.check_id AND i.state = 'pending') AS n_left,
                                (SELECT COUNT(*) FROM inventory_check_items i WHERE i.check_id = c.check_id AND i.state = 'missing') AS n_missing,
                                (SELECT COUNT(*) FROM inventory_check_items i WHERE i.check_id = c.check_id AND i.state IN ('awaiting_approval')) AS n_waiting,
                                (SELECT COUNT(*) FROM inventory_check_items i WHERE i.check_id = c.check_id AND i.state = 'approved') AS n_adjusted
                           FROM inventory_checks c
                           LEFT JOIN users us ON us.user_id = c.started_by
                           LEFT JOIN users ue ON ue.user_id = c.ended_by" . $w . '
                          ORDER BY c.started_at DESC, c.check_id DESC' . $lim);
    $st->execute($args);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn()];
}

/**
 * A check as rows for an export: a header block about the check, then one row per item.
 * @return list<list<string|int|float>>
 */
function invc_export_rows(PDO $pdo, int $checkId): array
{
    $c = invc_get($pdo, $checkId);
    if ($c === null) { return []; }
    $sum = invc_summary($pdo, $checkId);
    $rows = [
        [__('invc.export.check'), '#' . $checkId, invc_kind_text($c), invc_scope_text($c)],
        [__('invc.export.status'), __('invc.status.' . $c['status']), __('invc.export.note'), (string)($c['note'] ?? '')],
        [__('invc.export.started'), (string)$c['started_at'], (string)($c['started_by_name'] ?? '')],
        [__('invc.export.window_end'), (string)$c['ends_at']],
        [__('invc.export.ended'), (string)($c['ended_at'] ?? ''), (string)($c['ended_by_name'] ?? '')],
        [__('invc.export.summary'), __('invc.export.summary_line', ['total' => $sum['total'], 'left' => $sum['left'], 'missing' => $sum['missing'],
            'waiting' => $sum['awaiting_approval'], 'adjusted' => $sum['approved']])],
        [],
    ];
    if ((string)$c['kind'] === 'machines') {
        $rows[] = [__('invc.col.machine_id'), __('invc.col.machine'), __('invc.col.location'), __('invc.col.state'),
                   __('invc.col.by'), __('invc.col.at'), __('invc.col.ticket'), __('invc.col.comment')];
    } else {
        $rows[] = [__('invc.col.part_id'), __('invc.col.part'), __('invc.col.location'), __('invc.col.state'),
                   __('invc.col.expected'), __('invc.col.counted'), __('invc.col.difference'), __('invc.col.tolerance'),
                   __('invc.col.counted_by'), __('invc.col.at'), __('invc.col.approved_by'), __('invc.col.approved_at'), __('invc.col.ledger')];
    }
    foreach (invc_items($pdo, $checkId)['rows'] as $i) {
        $state = __('invc.state.' . $i['state']);
        if ((string)$c['kind'] === 'machines') {
            $rows[] = [(int)$i['equip_id'], (string)$i['label'], (string)$i['location'], $state, (string)($i['done_by_name'] ?? ''),
                       (string)($i['done_at'] ?? ''), (string)($i['ticket_id'] ?? ''), (string)($i['missing_comment'] ?? '')];
        } else {
            $counted = (string)$i['state'] !== 'pending';
            $rows[] = [(int)$i['part_id'], (string)$i['label'], (string)$i['location'], $state,
                       $counted ? (int)$i['expected_qty'] : '', $counted ? (int)$i['counted_qty'] : '', $counted ? (int)$i['difference'] : '',
                       $counted ? (float)$i['tolerance_pct'] : '', (string)($i['done_by_name'] ?? ''), (string)($i['done_at'] ?? ''),
                       (string)($i['approved_by_name'] ?? ''), (string)($i['approved_at'] ?? ''), $i['ledger_id'] !== null ? (int)$i['ledger_id'] : ''];
        }
    }
    return $rows;
}

/**
 * CSV text of export rows. A cell that a spreadsheet would read as a formula (= + - @ at the start) is prefixed
 * with a quote: a machine name is typed by people, and an export is opened by others.
 * @param list<list<string|int|float>> $rows
 */
function invc_csv(array $rows): string
{
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) { return ''; }
    fwrite($fh, "\xEF\xBB\xBF");   /* so a spreadsheet reads the names as UTF-8 */
    foreach ($rows as $r) {
        $cells = [];
        foreach ($r as $v) {
            $s = (string)$v;
            if (is_string($v) && $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) { $s = "'" . $s; }
            $cells[] = $s;
        }
        fputcsv($fh, $cells, ',', '"', '');
    }
    rewind($fh);
    $out = (string)stream_get_contents($fh);
    fclose($fh);
    return $out;
}

/* ===================================================================================================== people */

/**
 * Display names by user id.
 * @param list<int> $ids
 * @return array<int, string>
 */
function invc_names(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $v): bool => $v > 0)));
    if ($ids === []) { return []; }
    $st = $pdo->prepare("SELECT user_id, COALESCE(NULLIF(full_name, ''), username) FROM users WHERE user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $name]) { $out[(int)$id] = (string)$name; }
    return $out;
}

/**
 * Ring the check event $type (invc_started, invc_closed, invc_expired, invc_aborted, invc_count_approval) through the
 * event registry (OP-66: the site's choice on the Notifications page; by default the holders of ANY of $perms - the
 * "check_people" group - or, for an approval, whoever may approve counts), never $exclude. Stored as $key and its
 * values, shown in each reader's language (OP-72): a kind_key / scope_key value is itself a text key.
 * @param list<string> $perms
 * @param array<string, string|int|float> $vars
 */
function invc_notify_holders(PDO $pdo, array $perms, string $type, string $key, array $vars, string $link, string $severity, ?int $exclude): int
{
    require_once __DIR__ . '/notify_events.php';
    if (isset($vars['kind_key'])) { $vars['kind'] = ['t' => (string)$vars['kind_key']]; unset($vars['kind_key']); }
    if (isset($vars['scope_key'])) { $vars['scope'] = ['t' => (string)$vars['scope_key']]; unset($vars['scope_key']); }
    $event = $type === 'invc_count_approval' ? 'invc.approval' : 'invc.' . substr($type, strlen('invc_'));
    return count(wcc_notify_event_send($pdo, $event, ['check_people' => static fn(): array => wcc_notif_holders($perms)],
        $exclude ?? 0, $key, $vars, $link, $severity));
}

/**
 * Started / closed / expired / aborted: to the holders of the kind's permission (tick for machines, count for
 * parts) and to the managers, linking to the check.
 * @param array<string, mixed> $c
 */
function invc_notify_event(PDO $pdo, array $c, string $event, ?int $actor): int
{
    $perm = (string)$c['kind'] === 'machines' ? INVC_PERM_TICK : INVC_PERM_COUNT;
    $sum = invc_summary($pdo, (int)$c['check_id']);
    $vars = ['id' => (int)$c['check_id'], 'kind_key' => 'invc.kind.' . $c['kind'], 'ends' => substr((string)$c['ends_at'], 0, 16),
             'left' => $sum['left'], 'missing' => $sum['missing'], 'total' => $sum['total']];
    if ((string)$c['scope_type'] === 'plant') { $vars['scope_key'] = 'invc.scope.plant'; } else { $vars['scope'] = (string)$c['scope_label']; }
    $severity = ['started' => 'info', 'closed' => 'success', 'expired' => 'warning', 'aborted' => 'warning'][$event] ?? 'info';
    return invc_notify_holders($pdo, [$perm, INVC_PERM_MANAGE], 'invc_' . $event, 'invc.notify.' . $event, $vars,
        INVC_PAGE . '?check=' . (int)$c['check_id'], $severity, $actor);
}
