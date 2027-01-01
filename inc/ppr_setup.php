<?php
/**
 * Production Performance (PPR) - master data for the server-rendered setup pages: _ppr/catalog.php (lines,
 * projects, products and the two catalog syncs), _ppr/shifts.php (shifts and their breaks) and _ppr/reasons.php
 * (downtime reasons and scrap categories). Replaces the studio's Config tab (rebuild of 2026-10-13).
 *
 * THE API WRITES THROUGH HERE (since 2026-10-14). api/ppr/lines.php, projects.php, products.php, shifts.php, breaks.php,
 * downtime.php and scrap.php answer JSON and exit, so a page cannot call them; their CRUD was re-implemented here and
 * the endpoints now call it back (the ppr_setup_api_* section at the end) - same columns, id prefixes (line_, proj_,
 * prod_, shift_, brk_, dt_/sc_), derived values (target_uph = middle of the UPH range, search_blob, crosses_midnight),
 * PHP-clock row stamps and audit action names (line.create, project.update, product.delete, shift.*, break.*,
 * downtime_code.*, scrap_code.*, ppcl.sync, cmms.line_sync). The two syncs are NOT re-implemented: they call
 * ppr_sync_from_ppcl() and ppr_sync_from_cmms_lines() from inc/ppr_core.php. Only their PREVIEW is computed here, read-only, by the same
 * matching rules - _audit/verify_ppr_setup.php runs both real syncs inside a rolled-back transaction and proves
 * the preview predicts them exactly.
 *
 * Stricter than the API was until 2026-10-14 (the endpoints follow these rules now):
 *  - nothing a production record, an exception, a schedule row, a plan or a line-state row refers to can be
 *    deleted - it is deactivated instead (the API deleted and left logs pointing at nothing);
 *  - a project is deleted with its products only when neither it nor any of them is referenced and no line is
 *    locked to it (the API cascaded blindly);
 *  - a break must lie inside its shift and must not overlap another break, and a shift's times cannot move away
 *    from its breaks; a shift that has breaks is deleted only when the caller confirmed the cascade (the API's
 *    DELETE is that confirmation);
 *  - the built-in reason codes (PPR_REASON_SEEDS) are never deleted, only deactivated;
 *  - UPH values must be numbers >= 0 (the API cast anything to float);
 *  - every change is audited, including the break and reason-code edits and deletes the API never recorded.
 *
 * Pure functions: PDO and arguments in, arrays out. No echo, no exit, no headers. Messages come back translated.
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppr_core.php';

const PPR_SETUP_ID_RE = '/^[A-Za-z0-9_\-]{1,64}$/';

/* ------------------------------------------------------------------ results, actor, audit */

/** @return array{ok:false, error:string} */
function ppr_setup_fail(string $error): array
{
    return ['ok' => false, 'error' => $error];
}

/** @return array{ok:true, id:string, msg:string} */
function ppr_setup_done(string $id, string $msg): array
{
    return ['ok' => true, 'id' => $id, 'msg' => $msg];
}

/**
 * The module identity of the signed-in account (ppr_current_user()); a page that got past auth.php always has one,
 * the fallback only keeps the audit row honest if the core cannot resolve it.
 *
 * @return array<string, mixed>
 */
function ppr_setup_actor(): array
{
    $u = ppr_current_user();
    if (is_array($u)) { return $u; }
    $id = (string)($_SESSION['user_id'] ?? '');
    $name = (string)($_SESSION['username'] ?? $id);
    return ['id' => $id, 'username' => $name, 'displayName' => $name, 'active' => true, 'permissions' => [],
            'projectIds' => null, 'allProjects' => true, 'noProjects' => false];
}

/**
 * One audit_log row (module='ppr', DB clock) through the core's ppr_audit_log(). Never throws: the change it
 * describes has already been made.
 *
 * @param array<string, mixed> $actor
 * @param array<string, mixed>|null $meta
 */
function ppr_setup_audit(PDO $pdo, array $actor, string $action, string $type, string $id, string $label, string $summary, ?array $meta = null): void
{
    $entry = [
        'action' => $action, 'entityType' => $type, 'entityId' => $id, 'entityLabel' => $label,
        'summary' => (string)($actor['username'] ?? '') . ' ' . $summary,
        'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
    ];
    if ($meta !== null) { $entry['meta'] = $meta; }
    try {
        ppr_audit_log($pdo, $entry);
    } catch (Throwable $e) {
        error_log('[ppr_setup] audit failed for ' . $action . ' ' . $id . ': ' . $e->getMessage());
    }
}

/** A text field: trimmed, and refused when longer than $max characters. Returns null when too long. */
function ppr_setup_text(mixed $v, int $max): ?string
{
    $s = trim((string)(is_scalar($v) ? $v : ''));
    return mb_strlen($s) > $max ? null : $s;
}

/** An integer sort order; '' is 0. Null when it is not a whole number in -999999..999999. */
function ppr_setup_sort(mixed $v): ?int
{
    $s = trim((string)(is_scalar($v) ? $v : ''));
    if ($s === '') { return 0; }
    return preg_match('/^-?\d{1,6}$/', $s) ? (int)$s : null;
}

/** HH:MM or HH:MM:SS -> HH:MM:SS, or null. */
function ppr_setup_time(mixed $v): ?string
{
    $s = trim((string)(is_scalar($v) ? $v : ''));
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $s, $m)) { return null; }
    return sprintf('%02d:%02d:%02d', (int)$m[1], (int)$m[2], (int)($m[3] ?? 0));
}

/** HH:MM for display. */
function ppr_setup_hm(string $t): string
{
    return substr($t, 0, 5);
}

/** A form value as a field shows it: a *_time field as HH:MM (what an <input type="time"> takes), anything else as is. */
function ppr_setup_hm_or(string $value, string $key): string
{
    return str_ends_with($key, '_time') && preg_match('/^\d{2}:\d{2}/', $value) ? substr($value, 0, 5) : $value;
}

/** A duration in seconds as "7 h 30 min" / "45 min". */
function ppr_setup_duration(int $sec): string
{
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    return $h > 0 ? __('ppr.shifts.hours_minutes', ['h' => $h, 'm' => sprintf('%02d', $m)]) : __('ppr.shifts.minutes', ['m' => $m]);
}

/* ------------------------------------------------------------------ references */

/**
 * What refers to a row, as [kind => count] with only the non-zero kinds. Empty means it may be deleted.
 * Kinds: logs (production records), exceptions (archived WorkBlocks), schedule, plans, line_states, lines
 * (lines locked to a project), products (a project's referenced products).
 *
 * @return array<string, int>
 */
function ppr_setup_refs(PDO $pdo, string $entity, string $id): array
{
    $json = '%"' . addcslashes($id, '%_\\') . '"%';   /* the id as a JSON string inside hours/items/snapshot */
    $q = static function (string $sql, array $args) use ($pdo): int {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    };
    $out = [];
    switch ($entity) {
        case 'line':
            $out['logs'] = $q('SELECT COUNT(*) FROM ppr_production_logs WHERE line_id = ?', [$id]);
            $out['exceptions'] = $q('SELECT COUNT(*) FROM ppr_workblock_exceptions WHERE line_id = ?', [$id]);
            $out['schedule'] = $q('SELECT COUNT(*) FROM ppr_schedule_rows WHERE line_id = ?', [$id]);
            $out['plans'] = $q('SELECT COUNT(*) FROM ppr_shift_plans WHERE line_id = ?', [$id]);
            $out['line_states'] = $q('SELECT COUNT(*) FROM ppr_shift_line_state WHERE line_id = ?', [$id]);
            break;
        case 'shift':
            $out['logs'] = $q('SELECT COUNT(*) FROM ppr_production_logs WHERE shift_id = ?', [$id]);
            $out['exceptions'] = $q('SELECT COUNT(*) FROM ppr_workblock_exceptions WHERE shift_id = ?', [$id]);
            $out['schedule'] = $q('SELECT COUNT(*) FROM ppr_schedule_rows WHERE shift_id = ?', [$id]);
            $out['plans'] = $q('SELECT COUNT(*) FROM ppr_shift_plans WHERE shift_id = ?', [$id]);
            $out['line_states'] = $q('SELECT COUNT(*) FROM ppr_shift_line_state WHERE shift_id = ?', [$id]);
            break;
        case 'product':
            $out['logs'] = $q('SELECT COUNT(*) FROM ppr_production_logs WHERE product_id = ? OR items_json LIKE ? OR hours_json LIKE ?', [$id, $json, $json]);
            $out['exceptions'] = $q('SELECT COUNT(*) FROM ppr_workblock_exceptions WHERE product_id = ? OR snapshot_json LIKE ?', [$id, $json]);
            $out['schedule'] = $q('SELECT COUNT(*) FROM ppr_schedule_rows WHERE product_id = ?', [$id]);
            $out['plans'] = $q('SELECT COUNT(*) FROM ppr_shift_plans WHERE product_id = ?', [$id]);
            break;
        case 'project':
            $out['logs'] = $q('SELECT COUNT(*) FROM ppr_production_logs WHERE project_id = ?', [$id]);
            $out['exceptions'] = $q('SELECT COUNT(*) FROM ppr_workblock_exceptions WHERE project_id = ?', [$id]);
            $out['lines'] = $q('SELECT COUNT(*) FROM ppr_lines WHERE project_id = ?', [$id]);
            $st = $pdo->prepare('SELECT id FROM ppr_products WHERE project_id = ?');
            $st->execute([$id]);
            $used = 0;
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                if (ppr_setup_refs($pdo, 'product', (string)$pid) !== []) { $used++; }
            }
            $out['products'] = $used;
            break;
        case 'reason':
            $out['logs'] = $q('SELECT COUNT(*) FROM ppr_production_logs WHERE hours_json LIKE ? OR items_json LIKE ?', [$json, $json]);
            $out['exceptions'] = $q('SELECT COUNT(*) FROM ppr_workblock_exceptions WHERE snapshot_json LIKE ?', [$json]);
            break;
    }
    return array_filter($out, static fn(int $n): bool => $n > 0);
}

/**
 * "used by 3 production records, 1 schedule row" - the refusal a delete answers with.
 *
 * @param array<string, int> $refs
 */
function ppr_setup_in_use(string $name, array $refs): string
{
    $parts = [];
    foreach ($refs as $kind => $n) { $parts[] = __n('ppr.setup.ref_' . $kind, $n); }
    return __('ppr.setup.in_use', ['name' => $name, 'refs' => implode(', ', $parts)]);
}

/** @return array<string, mixed>|null */
function ppr_setup_row(PDO $pdo, string $table, string $id): ?array
{
    if (!in_array($table, ['ppr_lines', 'ppr_projects', 'ppr_products', 'ppr_shifts', 'ppr_breaks'], true)) { return null; }
    $st = $pdo->prepare("SELECT * FROM `$table` WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}

/**
 * The server's error number behind a PDOException. SQLSTATE 23000 alone says nothing: a duplicate key (1062), a row
 * still referenced by a foreign key (1451) and a missing parent row (1452) all carry it.
 */
function ppr_setup_db_errno(PDOException $e): int
{
    return (int)($e->errorInfo[1] ?? 0);
}

/**
 * Runs a DELETE. The reference check comes first, but a record added since then is still protected by the foreign
 * keys (migration 0027: RESTRICT from the production records): that is reported as false, not as a server error.
 *
 * @param list<string> $args
 */
function ppr_setup_delete_row(PDO $pdo, string $sql, array $args): bool
{
    try {
        $pdo->prepare($sql)->execute($args);
        return true;
    } catch (PDOException $e) {
        if (ppr_setup_db_errno($e) === 1451) { return false; }
        throw $e;
    }
}

/* ------------------------------------------------------------------ lines */

/**
 * Every line with its project lock, its CMMS link and workshop. Restricted viewers (no ppr.config.edit) see only the
 * lines their project scope reaches - the rule of api/ppr/lines.php GET.
 *
 * @param array<string, mixed> $actor
 * @return list<array<string, mixed>>
 */
function ppr_setup_lines(PDO $pdo, array $actor, string $q = ''): array
{
    $sql = 'SELECT l.*, p.name AS project_name, p.active AS project_active, pl.name AS cmms_name, w.name AS workshop_name
              FROM ppr_lines l
              LEFT JOIN ppr_projects p ON p.id = l.project_id
              LEFT JOIN production_lines pl ON pl.line_id = l.cmms_line_id
              LEFT JOIN workshops w ON w.workshop_id = l.cmms_workshop_id';
    $args = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $sql .= ' WHERE (l.name LIKE ? OR l.code LIKE ? OR pl.name LIKE ? OR p.name LIKE ?)';
        $args = [$like, $like, $like, $like];
    }
    $st = $pdo->prepare($sql . ' ORDER BY l.sort_order, l.name');
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (ppr_user_has_perm($actor, 'ppr.config.edit')) { return $rows; }
    ppr_workshop_project_map($pdo);   /* warm the core's cache with this connection */
    return array_values(array_filter($rows, static fn(array $r): bool => ppr_user_can_line($actor, $r)));
}

/**
 * The CMMS production lines a PPR line can be linked to, with the PPR line already linked to each.
 *
 * @return list<array{line_id:string, name:string, workshop:string, status:string, linked_to:string, linked_name:string}>
 */
function ppr_setup_cmms_lines(PDO $pdo): array
{
    try {
        $rows = $pdo->query('SELECT CAST(pl.line_id AS CHAR) AS line_id, pl.name, COALESCE(pl.status, \'\') AS status, COALESCE(w.name, \'\') AS workshop,
                                    COALESCE(l.id, \'\') AS linked_to, COALESCE(l.name, \'\') AS linked_name
                               FROM production_lines pl
                               LEFT JOIN workshops w ON w.workshop_id = pl.workshop_id
                               LEFT JOIN ppr_lines l ON l.cmms_line_id = pl.line_id
                              ORDER BY w.name, pl.name')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn(array $r): array => [
        'line_id' => (string)$r['line_id'], 'name' => (string)$r['name'], 'workshop' => (string)$r['workshop'],
        'status' => (string)$r['status'], 'linked_to' => (string)$r['linked_to'], 'linked_name' => (string)$r['linked_name'],
    ], $rows);
}

/**
 * Create (no id) or update a line. Fields: name, code, project_id (a lock: logging then offers only that project's
 * products), cmms_line_id (the CMMS production line it is - its workshop comes with it), sort_order.
 *
 * @param array<string, mixed> $in
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_line_save(PDO $pdo, array $in, array $actor): array
{
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_row($pdo, 'ppr_lines', $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $name = ppr_setup_text($in['name'] ?? '', 255);
    $code = ppr_setup_text($in['code'] ?? '', 64);
    $sort = ppr_setup_sort($in['sort_order'] ?? '');
    if ($name === null || $name === '') { return ppr_setup_fail(__('ppr.setup.err_name')); }
    if ($code === null) { return ppr_setup_fail(__('ppr.setup.err_too_long', ['field' => __('ppr.catalog.f_code')])); }
    if ($sort === null) { return ppr_setup_fail(__('ppr.setup.err_sort')); }

    $projectId = trim((string)($in['project_id'] ?? ''));
    if ($projectId !== '' && ppr_setup_row($pdo, 'ppr_projects', $projectId) === null) {
        return ppr_setup_fail(__('ppr.catalog.err_project'));
    }
    $cmms = trim((string)($in['cmms_line_id'] ?? ''));
    $workshop = null;
    if ($cmms !== '') {
        if (!ctype_digit($cmms)) { return ppr_setup_fail(__('ppr.catalog.err_cmms_line')); }
        $st = $pdo->prepare('SELECT workshop_id FROM production_lines WHERE line_id = ?');
        $st->execute([(int)$cmms]);
        $ws = $st->fetchColumn();
        if ($ws === false) { return ppr_setup_fail(__('ppr.catalog.err_cmms_line')); }
        $workshop = $ws === null ? null : (int)$ws;
        $st = $pdo->prepare('SELECT name FROM ppr_lines WHERE cmms_line_id = ? AND id <> ?');
        $st->execute([$cmms, $id]);
        $other = $st->fetchColumn();
        if ($other !== false) { return ppr_setup_fail(__('ppr.catalog.err_cmms_taken', ['name' => (string)$other])); }
    }
    $now = date('c');
    $lock = $projectId !== '' ? $projectId : null;
    $link = $cmms !== '' ? $cmms : null;
    try {
        if ($row === null) {
            $id = ppr_uid('line');
            $pdo->prepare('INSERT INTO ppr_lines (id, code, name, active, sort_order, project_id, cmms_line_id, cmms_workshop_id, created_at, updated_at)
                           VALUES (?,?,?,1,?,?,?,?,?,?)')
                ->execute([$id, $code !== '' ? $code : null, $name, $sort, $lock, $link, $workshop, $now, $now]);
            ppr_setup_audit($pdo, $actor, 'line.create', 'line', $id, $name,
                "created line {$name}" . ($lock ? " → project {$lock}" : ''), ['cmmsLineId' => $link]);
            return ppr_setup_done($id, __('ppr.catalog.line_created', ['name' => $name]));
        }
        $pdo->prepare('UPDATE ppr_lines SET code=?, name=?, sort_order=?, project_id=?, cmms_line_id=?, cmms_workshop_id=?, updated_at=? WHERE id=?')
            ->execute([$code !== '' ? $code : null, $name, $sort, $lock, $link, $workshop, $now, $id]);
    } catch (PDOException $e) {
        if (ppr_setup_db_errno($e) === 1062) { return ppr_setup_fail(__('ppr.catalog.err_cmms_taken', ['name' => '?'])); }
        if (ppr_setup_db_errno($e) === 1452) { return ppr_setup_fail(__('ppr.catalog.err_project')); }
        throw $e;
    }
    ppr_setup_audit($pdo, $actor, 'line.update', 'line', $id, $name,
        "updated line {$name}" . ($lock ? " · project={$lock}" : ' · no project lock'), ['cmmsLineId' => $link]);
    return ppr_setup_done($id, __('ppr.catalog.line_saved', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_line_toggle(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_lines', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $to = (int)$row['active'] === 1 ? 0 : 1;
    $pdo->prepare('UPDATE ppr_lines SET active=?, updated_at=? WHERE id=?')->execute([$to, date('c'), $id]);
    $name = (string)$row['name'];
    ppr_setup_audit($pdo, $actor, 'line.update', 'line', $id, $name, ($to ? 'reactivated' : 'deactivated') . " line {$name}", ['active' => $to]);
    return ppr_setup_done($id, __($to ? 'ppr.setup.reactivated' : 'ppr.setup.deactivated', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_line_delete(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_lines', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $name = (string)$row['name'];
    $refs = ppr_setup_refs($pdo, 'line', $id);
    if ($refs !== []) { return ppr_setup_fail(ppr_setup_in_use($name, $refs)); }
    if (!ppr_setup_delete_row($pdo, 'DELETE FROM ppr_lines WHERE id=?', [$id])) { return ppr_setup_fail(__('ppr.setup.in_use_now', ['name' => $name])); }
    ppr_setup_audit($pdo, $actor, 'line.delete', 'line', $id, $name, "deleted line {$name}");
    return ppr_setup_done($id, __('ppr.setup.deleted', ['name' => $name]));
}

/* ------------------------------------------------------------------ projects */

/**
 * Projects with how many products they hold and how many lines are locked to them.
 *
 * @return list<array<string, mixed>>
 */
function ppr_setup_projects(PDO $pdo, string $q = ''): array
{
    $sql = 'SELECT p.*, (SELECT COUNT(*) FROM ppr_products x WHERE x.project_id = p.id) AS n_products,
                   (SELECT COUNT(*) FROM ppr_lines l WHERE l.project_id = p.id) AS n_lines
              FROM ppr_projects p';
    $args = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $sql .= ' WHERE (p.name LIKE ? OR p.description LIKE ?)';
        $args = [$like, $like];
    }
    $st = $pdo->prepare($sql . ' ORDER BY p.name');
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @param array<string, mixed> $in name, description
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_project_save(PDO $pdo, array $in, array $actor): array
{
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_row($pdo, 'ppr_projects', $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $name = ppr_setup_text($in['name'] ?? '', 255);
    $desc = ppr_setup_text($in['description'] ?? '', 2000);
    if ($name === null || $name === '') { return ppr_setup_fail(__('ppr.setup.err_name')); }
    if ($desc === null) { return ppr_setup_fail(__('ppr.setup.err_too_long', ['field' => __('common.description')])); }
    $blob = mb_strtolower(trim($name . ' ' . $desc));
    $now = date('c');
    if ($row === null) {
        $id = ppr_uid('proj');
        $pdo->prepare('INSERT INTO ppr_projects (id, name, description, active, source, search_blob, created_at, updated_at) VALUES (?,?,?,1,\'manual\',?,?,?)')
            ->execute([$id, $name, $desc, $blob, $now, $now]);
        ppr_setup_audit($pdo, $actor, 'project.create', 'project', $id, $name, "created project {$name}");
        return ppr_setup_done($id, __('ppr.catalog.project_created', ['name' => $name]));
    }
    $pdo->prepare('UPDATE ppr_projects SET name=?, description=?, search_blob=?, updated_at=? WHERE id=?')
        ->execute([$name, $desc, $blob, $now, $id]);
    ppr_setup_audit($pdo, $actor, 'project.update', 'project', $id, $name, "updated project {$name}");
    return ppr_setup_done($id, __('ppr.catalog.project_saved', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_project_toggle(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_projects', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $to = (int)$row['active'] === 1 ? 0 : 1;
    $pdo->prepare('UPDATE ppr_projects SET active=?, updated_at=? WHERE id=?')->execute([$to, date('c'), $id]);
    $name = (string)$row['name'];
    ppr_setup_audit($pdo, $actor, 'project.update', 'project', $id, $name, ($to ? 'reactivated' : 'deactivated') . " project {$name}", ['active' => $to]);
    return ppr_setup_done($id, __($to ? 'ppr.setup.reactivated' : 'ppr.setup.deactivated', ['name' => $name]));
}

/**
 * Deletes the project and its products - the API's cascade - but only when nothing refers to the project or to any
 * of its products and no line is locked to it.
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_project_delete(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_projects', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $name = (string)$row['name'];
    $refs = ppr_setup_refs($pdo, 'project', $id);
    if ($refs !== []) { return ppr_setup_fail(ppr_setup_in_use($name, $refs)); }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('DELETE FROM ppr_products WHERE project_id=?');
        $st->execute([$id]);
        $products = $st->rowCount();
        $pdo->prepare('DELETE FROM ppr_projects WHERE id=?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($e instanceof PDOException && ppr_setup_db_errno($e) === 1451) { return ppr_setup_fail(__('ppr.setup.in_use_now', ['name' => $name])); }
        throw $e;
    }
    ppr_setup_audit($pdo, $actor, 'project.delete', 'project', $id, $name, "deleted project {$name}" . ($products ? " and its {$products} products" : ''), ['products' => $products]);
    return ppr_setup_done($id, $products > 0 ? __n('ppr.catalog.project_deleted', $products, ['name' => $name]) : __('ppr.setup.deleted', ['name' => $name]));
}

/* ------------------------------------------------------------------ products */

/**
 * One page of products. $f: q (name, part number, family), project (id), status (''|active|inactive).
 *
 * @param array{q:string, project:string, status:string} $f
 * @param array{page:int, per:int, offset:int, q:string, all:bool} $pg
 * @return array{total:int, rows:list<array<string, mixed>>}
 */
function ppr_setup_products(PDO $pdo, array $f, array $pg): array
{
    $where = [];
    $args = [];
    if ($f['q'] !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $where[] = '(x.name LIKE ? OR x.code LIKE ? OR x.family_name LIKE ? OR x.search_blob LIKE ?)';
        array_push($args, $like, $like, $like, $like);
    }
    if ($f['project'] !== '') { $where[] = 'x.project_id = ?'; $args[] = $f['project']; }
    if ($f['status'] === 'active') { $where[] = 'x.active = 1'; }
    if ($f['status'] === 'inactive') { $where[] = 'x.active = 0'; }
    $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $from = ' FROM ppr_products x LEFT JOIN ppr_projects p ON p.id = x.project_id';
    $st = $pdo->prepare('SELECT COUNT(*)' . $from . $w);
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $limit = $pg['all'] ? '' : ' LIMIT ' . (int)$pg['per'] . ' OFFSET ' . (int)$pg['offset'];
    $st = $pdo->prepare('SELECT x.*, p.name AS project_name' . $from . $w . ' ORDER BY x.name, x.code' . $limit);
    $st->execute($args);
    return ['total' => $total, 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/** A UPH bound: '' is none (null); otherwise a number 0..1,000,000 (a decimal comma is accepted). False when invalid. */
function ppr_setup_uph(mixed $v): float|null|false
{
    $s = str_replace(',', '.', trim((string)(is_scalar($v) ? $v : '')));
    if ($s === '') { return null; }
    if (!is_numeric($s) || (float)$s < 0 || (float)$s > 1000000) { return false; }
    return (float)$s;
}

/**
 * @param array<string, mixed> $in project_id, name, code (internal part number), uph_min, uph_max
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_product_save(PDO $pdo, array $in, array $actor): array
{
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_row($pdo, 'ppr_products', $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $projectId = trim((string)($in['project_id'] ?? ''));
    $name = ppr_setup_text($in['name'] ?? '', 255);
    $code = ppr_setup_text($in['code'] ?? '', 64);
    if ($projectId === '' || ppr_setup_row($pdo, 'ppr_projects', $projectId) === null) { return ppr_setup_fail(__('ppr.catalog.err_project')); }
    if ($name === null || $name === '') { return ppr_setup_fail(__('ppr.setup.err_name')); }
    if ($code === null) { return ppr_setup_fail(__('ppr.setup.err_too_long', ['field' => __('ppr.catalog.f_pn')])); }
    $min = ppr_setup_uph($in['uph_min'] ?? '');
    $max = ppr_setup_uph($in['uph_max'] ?? '');
    if ($min === false || $max === false) { return ppr_setup_fail(__('ppr.catalog.err_uph')); }
    if ($min !== null && $max !== null && $min > $max) { return ppr_setup_fail(__('ppr.catalog.err_uph_order')); }
    $target = ($min !== null && $max !== null) ? ($min + $max) / 2.0 : ($min ?? $max);   /* the legacy target_uph column */
    $family = (string)($row['family_name'] ?? '');
    $blob = mb_strtolower(trim($name . ' ' . $code . ($family !== '' ? ' ' . $family : '')));
    $now = date('c');
    if ($row === null) {
        $id = ppr_uid('prod');
        $pdo->prepare('INSERT INTO ppr_products
            (id, project_id, name, code, active, target_uph, target_uph_min, target_uph_max, source, ppcl_product_id, family_name, search_blob, created_at, updated_at)
            VALUES (?,?,?,?,1,?,?,?,\'manual\',NULL,\'\',?,?,?)')
            ->execute([$id, $projectId, $name, $code, $target, $min, $max, $blob, $now, $now]);
        ppr_setup_audit($pdo, $actor, 'product.create', 'product', $id, $name, "created product {$name}");
        return ppr_setup_done($id, __('ppr.catalog.product_created', ['name' => $name]));
    }
    $pdo->prepare('UPDATE ppr_products SET project_id=?, name=?, code=?, target_uph=?, target_uph_min=?, target_uph_max=?, search_blob=?, updated_at=? WHERE id=?')
        ->execute([$projectId, $name, $code, $target, $min, $max, $blob, $now, $id]);
    ppr_setup_audit($pdo, $actor, 'product.update', 'product', $id, $name, "updated product {$name}");
    return ppr_setup_done($id, __('ppr.catalog.product_saved', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_product_toggle(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_products', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $to = (int)$row['active'] === 1 ? 0 : 1;
    $pdo->prepare('UPDATE ppr_products SET active=?, updated_at=? WHERE id=?')->execute([$to, date('c'), $id]);
    $name = (string)$row['name'];
    ppr_setup_audit($pdo, $actor, 'product.update', 'product', $id, $name, ($to ? 'reactivated' : 'deactivated') . " product {$name}", ['active' => $to]);
    return ppr_setup_done($id, __($to ? 'ppr.setup.reactivated' : 'ppr.setup.deactivated', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_product_delete(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_products', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $name = (string)$row['name'];
    $refs = ppr_setup_refs($pdo, 'product', $id);
    if ($refs !== []) { return ppr_setup_fail(ppr_setup_in_use($name, $refs)); }
    if (!ppr_setup_delete_row($pdo, 'DELETE FROM ppr_products WHERE id=?', [$id])) { return ppr_setup_fail(__('ppr.setup.in_use_now', ['name' => $name])); }
    ppr_setup_audit($pdo, $actor, 'product.delete', 'product', $id, $name, "deleted product {$name}");
    return ppr_setup_done($id, __('ppr.setup.deleted', ['name' => $name]));
}

/* ------------------------------------------------------------------ catalog syncs: preview (read-only) and run */

/**
 * What "Sync products from Process Parameters" (ppr_sync_from_ppcl) would do, without writing: the same matching -
 * a PPCL project by ppcl_project_id, a product by ppcl_product_id, a product whose family has no project skipped.
 *
 * @return array{available:bool, ppcl_projects:int, ppcl_products:int, ppr_projects:int, ppr_products:int, from_ppcl:int,
 *               add_projects:list<string>, update_projects:list<string>, add_products:list<string>, update_products:list<string>,
 *               skip:list<string>, stats:array{projects:int, products:int, updated:int, skipped:int}}
 */
function ppr_setup_preview_ppcl(PDO $pdo): array
{
    $out = ['available' => false, 'ppcl_projects' => 0, 'ppcl_products' => 0,
            'ppr_projects' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_projects')->fetchColumn(),
            'ppr_products' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_products')->fetchColumn(),
            'from_ppcl' => (int)$pdo->query("SELECT COUNT(*) FROM ppr_products WHERE source='ppcl'")->fetchColumn(),
            'add_projects' => [], 'update_projects' => [], 'add_products' => [], 'update_products' => [], 'skip' => [],
            'stats' => ['projects' => 0, 'products' => 0, 'updated' => 0, 'skipped' => 0]];
    try {
        $pdo->query('SELECT 1 FROM ppcl_s_products LIMIT 1');
        $projects = $pdo->query('SELECT id, name FROM ppcl_s_projects ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        $families = $pdo->query('SELECT id, project_id FROM ppcl_s_product_families')->fetchAll(PDO::FETCH_KEY_PAIR);
        $products = $pdo->query('SELECT id, product_family_id, name FROM ppcl_s_products ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $out;
    }
    $out['available'] = true;
    $out['ppcl_projects'] = count($projects);
    $out['ppcl_products'] = count($products);
    $have = $pdo->query("SELECT ppcl_project_id, id FROM ppr_projects WHERE ppcl_project_id IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    $mapped = [];
    foreach ($projects as $p) {
        if (isset($have[$p['id']])) { $out['update_projects'][] = (string)$p['name']; }
        else { $out['add_projects'][] = (string)$p['name']; }
        $mapped[(string)$p['id']] = true;
    }
    $haveProd = array_flip($pdo->query("SELECT ppcl_product_id FROM ppr_products WHERE ppcl_product_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    foreach ($products as $pd) {
        $proj = $families[$pd['product_family_id']] ?? null;
        if ($proj === null || !isset($mapped[(string)$proj])) { $out['skip'][] = (string)$pd['name']; continue; }
        if (isset($haveProd[$pd['id']])) { $out['update_products'][] = trim((string)$pd['name']); }
        else { $out['add_products'][] = trim((string)$pd['name']); }
    }
    $out['stats'] = ['projects' => count($out['add_projects']), 'products' => count($out['add_products']),
                     'updated' => count($out['update_projects']) + count($out['update_products']), 'skipped' => count($out['skip'])];
    return $out;
}

/**
 * What "Sync lines from the CMMS" (ppr_sync_from_cmms_lines) would do, without writing: a CMMS line matches a PPR line
 * by cmms_line_id, else by code among unlinked lines (each claimed once); a nameless CMMS line is skipped; a linked
 * PPR line whose CMMS line is gone is deactivated; empty project locks are stamped from the workshop map.
 *
 * @return array{available:bool, cmms_lines:int, cmms_active:int, ppr_lines:int, from_cmms:int,
 *               add:list<string>, update:list<array{name:string, changes:list<string>}>, deactivate:list<string>, skip:list<string>,
 *               stats:array{inserted:int, updated:int, deactivated:int, skipped:int, stamped:int}}
 */
function ppr_setup_preview_cmms(PDO $pdo): array
{
    $out = ['available' => false, 'cmms_lines' => 0, 'cmms_active' => 0,
            'ppr_lines' => (int)$pdo->query('SELECT COUNT(*) FROM ppr_lines')->fetchColumn(),
            'from_cmms' => (int)$pdo->query("SELECT COUNT(*) FROM ppr_lines WHERE cmms_line_id IS NOT NULL AND cmms_line_id <> ''")->fetchColumn(),
            'add' => [], 'update' => [], 'deactivate' => [], 'skip' => [],
            'stats' => ['inserted' => 0, 'updated' => 0, 'deactivated' => 0, 'skipped' => 0, 'stamped' => 0]];
    try {
        $hasSub = (bool)$pdo->query("SHOW COLUMNS FROM production_lines LIKE 'sub_segment_id'")->fetch();
        $rows = $pdo->query('SELECT line_id, workshop_id, name, status' . ($hasSub ? ', sub_segment_id' : '') . ' FROM production_lines ORDER BY line_id')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return $out;
    }
    $out['available'] = true;
    $out['cmms_lines'] = count($rows);
    $lines = [];
    foreach ($pdo->query('SELECT id, code, name, active, sort_order, project_id, cmms_line_id, cmms_workshop_id FROM ppr_lines')->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[(string)$l['id']] = $l;
    }
    $byCmms = [];
    foreach ($lines as $lid => $l) {
        if ((string)($l['cmms_line_id'] ?? '') !== '' && !isset($byCmms[(string)$l['cmms_line_id']])) { $byCmms[(string)$l['cmms_line_id']] = $lid; }
    }
    $wsMap = ppr_workshop_project_map($pdo);
    $seen = [];
    $after = [];   /* id => [project_id, workshop] once the sync ran, for the stamp count */
    $new = 0;
    foreach ($rows as $r) {
        $cmmsId = (string)$r['line_id'];
        $code = $hasSub ? trim((string)($r['sub_segment_id'] ?? '')) : '';
        $name = trim((string)preg_replace('/\s+/', ' ', (string)($r['name'] ?? '')));
        if ($name === '') { $out['skip'][] = '#' . $cmmsId; continue; }
        $st = strtolower(trim((string)($r['status'] ?? 'active')));
        $active = ($st === '' || $st === 'active') ? 1 : 0;
        if ($active === 1) { $out['cmms_active']++; }
        $ws = ($r['workshop_id'] !== null && $r['workshop_id'] !== '') ? (int)$r['workshop_id'] : null;
        $match = $byCmms[$cmmsId] ?? null;
        if ($match === null && $code !== '') {
            foreach ($lines as $lid => $l) {
                if ((string)($l['cmms_line_id'] ?? '') === '' && (string)($l['code'] ?? '') === $code) { $match = $lid; break; }
            }
        }
        if ($match !== null) {
            $l = $lines[$match];
            $changes = [];
            if ((string)$l['name'] !== $name) { $changes[] = 'name'; }
            if ((string)($l['code'] ?? '') !== $code) { $changes[] = 'code'; }
            if ((int)$l['active'] !== $active) { $changes[] = $active ? 'activate' : 'deactivate'; }
            if ((string)($l['cmms_workshop_id'] ?? '') !== (string)($ws ?? '')) { $changes[] = 'workshop'; }
            if ((string)($l['cmms_line_id'] ?? '') !== $cmmsId) { $changes[] = 'link'; }
            if ((int)$l['sort_order'] !== (($code !== '' && ctype_digit($code)) ? (int)$code : (int)$r['line_id'])) { $changes[] = 'sort'; }
            $out['update'][] = ['name' => $name, 'changes' => $changes];
            $lines[$match]['cmms_line_id'] = $cmmsId;   /* claimed: no longer matchable by code */
            $byCmms[$cmmsId] = $match;
            $seen[$match] = true;
            $after[$match] = [(string)($l['project_id'] ?? ''), $ws];
        } else {
            $out['add'][] = $name;
            $after['#new' . (++$new)] = ['', $ws];
        }
    }
    foreach ($lines as $lid => $l) {
        if ((string)($l['cmms_line_id'] ?? '') === '') { $after[$lid] ??= [(string)($l['project_id'] ?? ''), $l['cmms_workshop_id'] !== null ? (int)$l['cmms_workshop_id'] : null]; continue; }
        if (!isset($seen[$lid])) {
            $out['deactivate'][] = (string)$l['name'];
            $after[$lid] ??= [(string)($l['project_id'] ?? ''), $l['cmms_workshop_id'] !== null ? (int)$l['cmms_workshop_id'] : null];
        }
    }
    $stamped = 0;
    foreach ($after as [$lock, $ws]) {
        if ($lock === '' && $ws !== null && !empty($wsMap[$ws]['primary'])) { $stamped++; }
    }
    $out['stats'] = ['inserted' => count($out['add']), 'updated' => count($out['update']), 'deactivated' => count($out['deactivate']),
                     'skipped' => count($out['skip']), 'stamped' => $stamped];
    return $out;
}

/**
 * Runs ppr_sync_from_ppcl() and audits it as api/ppr/ppcl_sync.php does (ppcl.sync).
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_sync_ppcl(PDO $pdo, array $actor): array
{
    $pdo->beginTransaction();
    try {
        $s = ppr_sync_from_ppcl($pdo);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[ppr_setup] PPCL sync failed: ' . $e->getMessage());
        return ppr_setup_fail(__('ppr.catalog.sync_failed'));
    }
    ppr_setup_audit($pdo, $actor, 'ppcl.sync', 'catalog', 'ppcl', 'PPCL catalog',
        "synced PPCL catalog → PPR (+{$s['projects']} proj, +{$s['products']} prod, upd {$s['updated']}, skip {$s['skipped']})", $s);
    return ppr_setup_done('ppcl', __('ppr.catalog.ppcl_synced', ['projects' => $s['projects'], 'products' => $s['products'], 'updated' => $s['updated'], 'skipped' => $s['skipped']]));
}

/**
 * Runs ppr_sync_from_cmms_lines() and audits it as api/ppr/cmms_line_sync.php does (cmms.line_sync).
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_sync_cmms(PDO $pdo, array $actor): array
{
    $pdo->beginTransaction();
    try {
        $s = ppr_sync_from_cmms_lines($pdo);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[ppr_setup] CMMS line sync failed: ' . $e->getMessage());
        return ppr_setup_fail(__('ppr.catalog.sync_failed'));
    }
    ppr_setup_audit($pdo, $actor, 'cmms.line_sync', 'catalog', 'cmms-lines', 'CMMS production lines',
        "synced CMMS lines → PPR (+{$s['inserted']} new, upd {$s['updated']}, off {$s['deactivated']}, skip {$s['skipped']})", $s);
    return ppr_setup_done('cmms-lines', __('ppr.catalog.cmms_synced', ['inserted' => $s['inserted'], 'updated' => $s['updated'], 'deactivated' => $s['deactivated'], 'skipped' => $s['skipped']]));
}

/* ------------------------------------------------------------------ shifts and breaks */

/** Seconds from the shift's start to clock time $t, 0..86399 - a break of a night shift may sit after midnight. */
function ppr_setup_offset(string $shiftStart, string $t): int
{
    return (ppr_time_to_sec($t) - ppr_time_to_sec($shiftStart) + 86400) % 86400;
}

/** Length of a shift in seconds (a shift that ends at or before its start crosses midnight). */
function ppr_setup_shift_length(string $start, string $end): int
{
    return (ppr_time_to_sec($end) - ppr_time_to_sec($start) + 86400) % 86400;
}

/**
 * Why a break cannot sit in this shift, or null: it must start and end inside the shift, end after it starts, and
 * not overlap another break of the same shift.
 *
 * @param array{start_time:string, end_time:string} $shift
 * @param list<array<string, mixed>> $others the shift's breaks
 */
function ppr_setup_break_problem(array $shift, string $start, string $end, array $others, string $exceptId = ''): ?string
{
    $len = ppr_setup_shift_length((string)$shift['start_time'], (string)$shift['end_time']);
    $bs = ppr_setup_offset((string)$shift['start_time'], $start);
    $be = ppr_setup_offset((string)$shift['start_time'], $end);   /* a break ending at the shift's end gives $len */
    if ($bs >= $len || $be > $len || $be <= $bs) {
        return __('ppr.shifts.err_break_outside', ['start' => ppr_setup_hm((string)$shift['start_time']), 'end' => ppr_setup_hm((string)$shift['end_time'])]);
    }
    foreach ($others as $o) {
        if ($exceptId !== '' && (string)$o['id'] === $exceptId) { continue; }
        $os = ppr_setup_offset((string)$shift['start_time'], (string)$o['start_time']);
        $oe = ppr_setup_offset((string)$shift['start_time'], (string)$o['end_time']);
        if ($oe <= $os) { $oe = $len; }
        if ($bs < $oe && $os < $be) {
            return __('ppr.shifts.err_break_overlap', ['name' => (string)$o['name'], 'start' => ppr_setup_hm((string)$o['start_time']), 'end' => ppr_setup_hm((string)$o['end_time'])]);
        }
    }
    return null;
}

/** @return list<array<string, mixed>> */
function ppr_setup_breaks_of(PDO $pdo, string $shiftId): array
{
    $st = $pdo->prepare('SELECT * FROM ppr_breaks WHERE shift_id = ? ORDER BY start_time, name');
    $st->execute([$shiftId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Shifts in the order the API lists them (start time, name), each with 'breaks' and 'refs'.
 *
 * @return list<array<string, mixed>>
 */
function ppr_setup_shifts(PDO $pdo): array
{
    $rows = $pdo->query('SELECT * FROM ppr_shifts ORDER BY start_time, name')->fetchAll(PDO::FETCH_ASSOC);
    $breaks = [];
    foreach ($pdo->query('SELECT * FROM ppr_breaks ORDER BY start_time, name')->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $breaks[(string)$b['shift_id']][] = $b;
    }
    foreach ($rows as &$r) {
        $list = $breaks[(string)$r['id']] ?? [];
        /* a night shift's breaks in shift order: 23:30 before 02:00 */
        usort($list, static fn(array $a, array $b): int => ppr_setup_offset((string)$r['start_time'], (string)$a['start_time'])
                                                           <=> ppr_setup_offset((string)$r['start_time'], (string)$b['start_time']));
        $r['breaks'] = $list;
    }
    unset($r);
    return $rows;
}

/**
 * Create or update a shift: name, code, start_time, end_time. It crosses midnight exactly when it ends at or before it
 * starts (equal times are refused: a 0- or 24-hour shift is a typing error). An edit may not leave a break outside.
 *
 * @param array<string, mixed> $in
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_shift_save(PDO $pdo, array $in, array $actor): array
{
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_row($pdo, 'ppr_shifts', $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $name = ppr_setup_text($in['name'] ?? '', 120);
    $code = ppr_setup_text($in['code'] ?? '', 40);
    $start = ppr_setup_time($in['start_time'] ?? '');
    $end = ppr_setup_time($in['end_time'] ?? '');
    if ($name === null || $name === '') { return ppr_setup_fail(__('ppr.setup.err_name')); }
    if ($code === null) { return ppr_setup_fail(__('ppr.setup.err_too_long', ['field' => __('ppr.shifts.f_code')])); }
    if ($start === null || $end === null) { return ppr_setup_fail(__('ppr.shifts.err_time')); }
    if ($start === $end) { return ppr_setup_fail(__('ppr.shifts.err_same_time')); }
    $cross = ppr_time_to_sec($end) <= ppr_time_to_sec($start) ? 1 : 0;
    $now = date('c');
    if ($row !== null) {
        $shape = ['start_time' => $start, 'end_time' => $end];
        foreach (ppr_setup_breaks_of($pdo, $id) as $b) {
            if (ppr_setup_break_problem($shape, (string)$b['start_time'], (string)$b['end_time'], []) !== null) {
                return ppr_setup_fail(__('ppr.shifts.err_breaks_outside', ['name' => (string)$b['name'], 'start' => ppr_setup_hm((string)$b['start_time']), 'end' => ppr_setup_hm((string)$b['end_time'])]));
            }
        }
        $pdo->prepare('UPDATE ppr_shifts SET name=?, code=?, start_time=?, end_time=?, crosses_midnight=?, updated_at=? WHERE id=?')
            ->execute([$name, $code, $start, $end, $cross, $now, $id]);
        ppr_setup_audit($pdo, $actor, 'shift.update', 'shift', $id, $name, "updated shift {$name}", ['start' => $start, 'end' => $end, 'crossesMidnight' => $cross]);
        return ppr_setup_done($id, __('ppr.shifts.saved', ['name' => $name]));
    }
    $id = ppr_uid('shift');
    $pdo->prepare('INSERT INTO ppr_shifts (id, name, code, start_time, end_time, crosses_midnight, active, created_at, updated_at) VALUES (?,?,?,?,?,?,1,?,?)')
        ->execute([$id, $name, $code, $start, $end, $cross, $now, $now]);
    ppr_setup_audit($pdo, $actor, 'shift.create', 'shift', $id, $name, "created shift {$name}", ['start' => $start, 'end' => $end, 'crossesMidnight' => $cross]);
    return ppr_setup_done($id, __('ppr.shifts.created', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_shift_toggle(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_shifts', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $to = (int)$row['active'] === 1 ? 0 : 1;
    $pdo->prepare('UPDATE ppr_shifts SET active=?, updated_at=? WHERE id=?')->execute([$to, date('c'), $id]);
    $name = (string)$row['name'];
    ppr_setup_audit($pdo, $actor, 'shift.update', 'shift', $id, $name, ($to ? 'reactivated' : 'deactivated') . " shift {$name}", ['active' => $to]);
    return ppr_setup_done($id, __($to ? 'ppr.setup.reactivated' : 'ppr.setup.deactivated', ['name' => $name]));
}

/**
 * Deletes a shift and its breaks - only when nothing refers to the shift, and when it has breaks only if the caller
 * confirmed the cascade ($cascade).
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_shift_delete(PDO $pdo, string $id, bool $cascade, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_shifts', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $name = (string)$row['name'];
    $refs = ppr_setup_refs($pdo, 'shift', $id);
    if ($refs !== []) { return ppr_setup_fail(ppr_setup_in_use($name, $refs)); }
    $n = count(ppr_setup_breaks_of($pdo, $id));
    if ($n > 0 && !$cascade) { return ppr_setup_fail(__n('ppr.shifts.err_confirm_cascade', $n, ['name' => $name])); }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM ppr_breaks WHERE shift_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM ppr_shifts WHERE id=?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if ($e instanceof PDOException && ppr_setup_db_errno($e) === 1451) { return ppr_setup_fail(__('ppr.setup.in_use_now', ['name' => $name])); }
        throw $e;
    }
    ppr_setup_audit($pdo, $actor, 'shift.delete', 'shift', $id, $name, "deleted shift {$name}" . ($n ? " and its {$n} breaks" : ''), ['breaks' => $n]);
    return ppr_setup_done($id, __('ppr.setup.deleted', ['name' => $name]));
}

/**
 * Create (no id) or update a break: shift_id, name (default "Break", as the API), start_time, end_time.
 *
 * @param array<string, mixed> $in
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_break_save(PDO $pdo, array $in, array $actor): array
{
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_row($pdo, 'ppr_breaks', $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $shiftId = $row !== null ? (string)$row['shift_id'] : trim((string)($in['shift_id'] ?? ''));
    $shift = $shiftId !== '' ? ppr_setup_row($pdo, 'ppr_shifts', $shiftId) : null;
    if ($shift === null) { return ppr_setup_fail(__('ppr.shifts.err_shift')); }
    $name = ppr_setup_text($in['name'] ?? '', 120);
    if ($name === null) { return ppr_setup_fail(__('ppr.setup.err_too_long', ['field' => __('common.name')])); }
    if ($name === '') { $name = 'Break'; }
    $start = ppr_setup_time($in['start_time'] ?? '');
    $end = ppr_setup_time($in['end_time'] ?? '');
    if ($start === null || $end === null) { return ppr_setup_fail(__('ppr.shifts.err_time')); }
    $problem = ppr_setup_break_problem(['start_time' => (string)$shift['start_time'], 'end_time' => (string)$shift['end_time']],
        $start, $end, ppr_setup_breaks_of($pdo, $shiftId), $id);
    if ($problem !== null) { return ppr_setup_fail($problem); }
    $now = date('c');
    $meta = ['shiftId' => $shiftId, 'start' => $start, 'end' => $end];
    if ($row === null) {
        $id = ppr_uid('brk');
        $pdo->prepare('INSERT INTO ppr_breaks (id, shift_id, name, start_time, end_time, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$id, $shiftId, $name, $start, $end, $now, $now]);
        ppr_setup_audit($pdo, $actor, 'break.create', 'break', $id, $name, "created break {$name}", $meta);
        return ppr_setup_done($id, __('ppr.shifts.break_created', ['name' => $name]));
    }
    $pdo->prepare('UPDATE ppr_breaks SET name=?, start_time=?, end_time=?, updated_at=? WHERE id=?')->execute([$name, $start, $end, $now, $id]);
    ppr_setup_audit($pdo, $actor, 'break.update', 'break', $id, $name, "updated break {$name}", $meta);
    return ppr_setup_done($id, __('ppr.shifts.break_saved', ['name' => $name]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_break_delete(PDO $pdo, string $id, array $actor): array
{
    $row = ppr_setup_row($pdo, 'ppr_breaks', $id);
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $name = (string)$row['name'];
    $pdo->prepare('DELETE FROM ppr_breaks WHERE id=?')->execute([$id]);
    ppr_setup_audit($pdo, $actor, 'break.delete', 'break', $id, $name, "deleted break {$name}", ['shiftId' => (string)$row['shift_id']]);
    return ppr_setup_done($id, __('ppr.setup.deleted', ['name' => $name]));
}

/* ------------------------------------------------------------------ reason codes */

/** The built-in rows of PPR_REASON_SEEDS, by kind => [id => true]. They are never deleted. */
function ppr_setup_is_seed(string $kind, string $id): bool
{
    foreach (PPR_REASON_SEEDS[$kind] ?? [] as $s) {
        if ($s[0] === $id) { return true; }
    }
    return false;
}

/** @return list<array<string, mixed>> */
function ppr_setup_reasons(PDO $pdo, string $kind): array
{
    $st = $pdo->prepare('SELECT * FROM ppr_reason_codes WHERE kind = ? ORDER BY sort_order, name');
    $st->execute([$kind]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function ppr_setup_reason_row(PDO $pdo, string $kind, string $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM ppr_reason_codes WHERE kind = ? AND id = ?');
    $st->execute([$kind, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}

/**
 * Create (no id) or update a reason code of one kind: code (upper-cased, unique within the kind), name (the label),
 * sort_order (50 when empty on create, as the API).
 *
 * @param array<string, mixed> $in
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_reason_save(PDO $pdo, string $kind, array $in, array $actor): array
{
    if (!in_array($kind, PPR_REASON_KINDS, true)) { return ppr_setup_fail(__('ppr.reasons.err_kind')); }
    $id = trim((string)($in['id'] ?? ''));
    $row = null;
    if ($id !== '') {
        $row = ppr_setup_reason_row($pdo, $kind, $id);
        if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    }
    $code = strtoupper(trim((string)(is_scalar($in['code'] ?? null) ? $in['code'] : '')));
    $name = ppr_setup_text($in['name'] ?? '', 160);
    if (!preg_match('/^[A-Z0-9][A-Z0-9_.\-]{0,31}$/', $code)) { return ppr_setup_fail(__('ppr.reasons.err_code')); }
    if ($name === null || $name === '') { return ppr_setup_fail(__('ppr.reasons.err_label')); }
    $sortRaw = trim((string)(is_scalar($in['sort_order'] ?? null) ? $in['sort_order'] : ''));
    $sort = $sortRaw === '' && $row === null ? 50 : ppr_setup_sort($sortRaw);
    if ($sort === null) { return ppr_setup_fail(__('ppr.setup.err_sort')); }
    $dup = $pdo->prepare('SELECT COUNT(*) FROM ppr_reason_codes WHERE kind = ? AND code = ? AND id <> ?');
    $dup->execute([$kind, $code, $id]);
    if ((int)$dup->fetchColumn() > 0) { return ppr_setup_fail(__('ppr.reasons.err_duplicate', ['code' => $code])); }
    $now = date('c');
    try {
        if ($row === null) {
            $id = ppr_uid($kind === 'downtime' ? 'dt' : 'sc');
            $pdo->prepare('INSERT INTO ppr_reason_codes (kind, id, code, name, active, sort_order, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
                ->execute([$kind, $id, $code, $name, $sort, $now, $now]);
            ppr_setup_audit($pdo, $actor, $kind . '_code.create', $kind . '_code', $id, $code, "created {$kind} code {$code}");
            return ppr_setup_done($id, __('ppr.reasons.created', ['code' => $code]));
        }
        $pdo->prepare('UPDATE ppr_reason_codes SET code=?, name=?, sort_order=?, updated_at=? WHERE kind=? AND id=?')
            ->execute([$code, $name, $sort, $now, $kind, $id]);
    } catch (PDOException $e) {
        if (ppr_setup_db_errno($e) === 1062) { return ppr_setup_fail(__('ppr.reasons.err_duplicate', ['code' => $code])); }
        throw $e;
    }
    ppr_setup_audit($pdo, $actor, $kind . '_code.update', $kind . '_code', $id, $code, "updated {$kind} code {$code}");
    return ppr_setup_done($id, __('ppr.reasons.saved', ['code' => $code]));
}

/**
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_reason_toggle(PDO $pdo, string $kind, string $id, array $actor): array
{
    $row = in_array($kind, PPR_REASON_KINDS, true) ? ppr_setup_reason_row($pdo, $kind, $id) : null;
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $to = (int)$row['active'] === 1 ? 0 : 1;
    $pdo->prepare('UPDATE ppr_reason_codes SET active=?, updated_at=? WHERE kind=? AND id=?')->execute([$to, date('c'), $kind, $id]);
    $code = (string)$row['code'];
    ppr_setup_audit($pdo, $actor, $kind . '_code.update', $kind . '_code', $id, $code, ($to ? 'reactivated' : 'deactivated') . " {$kind} code {$code}", ['active' => $to]);
    return ppr_setup_done($id, __($to ? 'ppr.setup.reactivated' : 'ppr.setup.deactivated', ['name' => $code]));
}

/**
 * A built-in code or one a record uses is deactivated, never deleted.
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_reason_delete(PDO $pdo, string $kind, string $id, array $actor): array
{
    $row = in_array($kind, PPR_REASON_KINDS, true) ? ppr_setup_reason_row($pdo, $kind, $id) : null;
    if ($row === null) { return ppr_setup_fail(__('ppr.setup.err_not_found')); }
    $code = (string)$row['code'];
    if (ppr_setup_is_seed($kind, $id)) { return ppr_setup_fail(__('ppr.reasons.err_builtin', ['code' => $code])); }
    $refs = ppr_setup_refs($pdo, 'reason', $id);
    if ($refs !== []) { return ppr_setup_fail(ppr_setup_in_use($code, $refs)); }
    $pdo->prepare('DELETE FROM ppr_reason_codes WHERE kind=? AND id=?')->execute([$kind, $id]);
    ppr_setup_audit($pdo, $actor, $kind . '_code.delete', $kind . '_code', $id, $code, "deleted {$kind} code {$code}");
    return ppr_setup_done($id, __('ppr.setup.deleted', ['name' => $code]));
}

/* ------------------------------------------------------------------ the legacy JSON endpoints (2026-10-14) */

/*
 * api/ppr/lines.php, projects.php, products.php, shifts.php, breaks.php, downtime.php and scrap.php - and the REST v1
 * gateway in front of them - write through the functions above, so the API and the pages enforce the same rules and
 * write the same audit rows. They used to write straight to the tables: a project was deleted with every product, a
 * refused shift delete had already lost its breaks, a reason code went while records named it, breaks overlapped,
 * 25:00 was a time, and break and reason-code edits were never audited. What the endpoints need that the pages do not
 * is below: their camelCase fields, the partial update of PUT/PATCH, their "active" flag, and an HTTP status for each
 * refusal. Their own answers ("Name required", "Not found", "Updated", the id of a new row) stay in the endpoints.
 * Proven by _audit/verify_ppr_setup_api.php against the answers recorded before the change.
 */

/** Per entity: [the API's field (null: the API never sends it), the save function's field, the table column]. */
const PPR_SETUP_API_FIELDS = [
    'line'     => [['name', 'name', 'name'], ['code', 'code', 'code'], ['sortOrder', 'sort_order', 'sort_order'],
                   ['projectId', 'project_id', 'project_id'], [null, 'cmms_line_id', 'cmms_line_id']],
    'project'  => [['name', 'name', 'name'], ['description', 'description', 'description']],
    'product'  => [['projectId', 'project_id', 'project_id'], ['name', 'name', 'name'], ['code', 'code', 'code'],
                   ['targetUphMin', 'uph_min', 'target_uph_min'], ['targetUphMax', 'uph_max', 'target_uph_max']],
    'shift'    => [['name', 'name', 'name'], ['code', 'code', 'code'], ['startTime', 'start_time', 'start_time'], ['endTime', 'end_time', 'end_time']],
    'break'    => [['shiftId', 'shift_id', 'shift_id'], ['name', 'name', 'name'], ['startTime', 'start_time', 'start_time'], ['endTime', 'end_time', 'end_time']],
    'downtime' => [['code', 'code', 'code'], ['name', 'name', 'name'], ['sortOrder', 'sort_order', 'sort_order']],
    'scrap'    => [['code', 'code', 'code'], ['name', 'name', 'name'], ['sortOrder', 'sort_order', 'sort_order']],
];

/** The table behind each entity that is not a reason code. */
const PPR_SETUP_API_TABLES = ['line' => 'ppr_lines', 'project' => 'ppr_projects', 'product' => 'ppr_products', 'shift' => 'ppr_shifts', 'break' => 'ppr_breaks'];

/**
 * The stored row of a line, project, product, shift, break, or reason code (entity 'downtime' / 'scrap').
 *
 * @return array<string, mixed>|null
 */
function ppr_setup_api_row(PDO $pdo, string $entity, string $id): ?array
{
    if (in_array($entity, PPR_REASON_KINDS, true)) { return ppr_setup_reason_row($pdo, $entity, $id); }
    return isset(PPR_SETUP_API_TABLES[$entity]) ? ppr_setup_row($pdo, PPR_SETUP_API_TABLES[$entity], $id) : null;
}

/**
 * What a save function takes, from an API request. On create: the request's fields. On update (a PUT or PATCH names
 * only what it changes): the stored row, with the fields the request names on top - and the fields the API never
 * sends (a line's CMMS link) always from the row, so an API edit cannot drop them. JSON null is an empty field, a
 * value that is not a scalar is empty too (the save function then refuses it).
 *
 * @param array<string, mixed>|null $row
 * @param array<string, mixed> $in
 * @return array<string, string>
 */
function ppr_setup_api_input(string $entity, ?array $row, array $in): array
{
    $text = static fn(mixed $v): string => is_bool($v) ? ($v ? '1' : '') : (is_scalar($v) ? (string)$v : '');
    $out = $row !== null ? ['id' => (string)$row['id']] : [];
    foreach (PPR_SETUP_API_FIELDS[$entity] ?? [] as [$api, $field, $col]) {
        if ($api !== null && array_key_exists($api, $in)) {
            $out[$field] = $text($in[$api]);
        } elseif ($row !== null) {
            $out[$field] = $text($row[$col] ?? '');
        }
    }
    return $out;
}

/**
 * Whether a PUT / PATCH names any field of the entity besides id and active - one that only switches "active" is
 * not a save (no "updated" audit row for nothing, and a row is deactivated without having to pass the rules first).
 *
 * @param array<string, mixed> $in
 */
function ppr_setup_api_names_fields(string $entity, array $in): bool
{
    foreach (PPR_SETUP_API_FIELDS[$entity] ?? [] as [$api]) {
        if ($api !== null && array_key_exists($api, $in)) { return true; }
    }
    return false;
}

/**
 * Create ($row null) or update one row through the save function its page uses. Every refusal is a rule of that
 * page (the caller answers it with 422 and the message).
 *
 * @param array<string, mixed>|null $row
 * @param array<string, mixed> $in the request body
 * @param array<string, mixed> $actor
 * @return array{ok:bool, error?:string, id?:string, msg?:string}
 */
function ppr_setup_api_save(PDO $pdo, string $entity, ?array $row, array $in, array $actor): array
{
    $form = ppr_setup_api_input($entity, $row, $in);
    return match ($entity) {
        'line'              => ppr_setup_line_save($pdo, $form, $actor),
        'project'           => ppr_setup_project_save($pdo, $form, $actor),
        'product'           => ppr_setup_product_save($pdo, $form, $actor),
        'shift'             => ppr_setup_shift_save($pdo, $form, $actor),
        'break'             => ppr_setup_break_save($pdo, $form, $actor),
        'downtime', 'scrap' => ppr_setup_reason_save($pdo, $entity, $form, $actor),
        default             => ppr_setup_fail(__('ppr.setup.err_action')),
    };
}

/**
 * The API's "active" flag: applied through the page's toggle, so a change is audited the same way; no change, no write.
 *
 * @param array<string, mixed> $actor
 */
function ppr_setup_api_set_active(PDO $pdo, string $entity, string $id, bool $active, array $actor): void
{
    $row = ppr_setup_api_row($pdo, $entity, $id);
    if ($row === null || ((int)$row['active'] === 1) === $active) { return; }
    switch ($entity) {
        case 'line':     ppr_setup_line_toggle($pdo, $id, $actor); break;
        case 'project':  ppr_setup_project_toggle($pdo, $id, $actor); break;
        case 'product':  ppr_setup_product_toggle($pdo, $id, $actor); break;
        case 'shift':    ppr_setup_shift_toggle($pdo, $id, $actor); break;
        case 'downtime':
        case 'scrap':    ppr_setup_reason_toggle($pdo, $entity, $id, $actor); break;
    }
}

/**
 * Delete through the page's delete function. 404 when the row does not exist; 409 for every refusal of a row that
 * does - still used (the message names what uses it, ppr_setup_in_use()), a built-in reason code, or a record that
 * arrived between the check and the delete - and nothing is deleted then. A shift goes with its breaks (the API's
 * DELETE always took them; the page asks first), a project with its unused products, in one transaction.
 *
 * @param array<string, mixed> $actor
 * @return array{ok:bool, status:int, error?:string, id?:string, msg?:string}
 */
function ppr_setup_api_delete(PDO $pdo, string $entity, string $id, array $actor): array
{
    if (ppr_setup_api_row($pdo, $entity, $id) === null) { return ['ok' => false, 'status' => 404, 'error' => __('ppr.setup.err_not_found')]; }
    $r = match ($entity) {
        'line'              => ppr_setup_line_delete($pdo, $id, $actor),
        'project'           => ppr_setup_project_delete($pdo, $id, $actor),
        'product'           => ppr_setup_product_delete($pdo, $id, $actor),
        'shift'             => ppr_setup_shift_delete($pdo, $id, true, $actor),
        'break'             => ppr_setup_break_delete($pdo, $id, $actor),
        'downtime', 'scrap' => ppr_setup_reason_delete($pdo, $entity, $id, $actor),
        default             => ppr_setup_fail(__('ppr.setup.err_action')),
    };
    if ($r['ok']) { return $r + ['status' => 200]; }
    /* gone between the two reads: not found; any other refusal of a row that exists: in use, built in */
    return $r + ['status' => ($r['error'] ?? '') === __('ppr.setup.err_not_found') ? 404 : 409];
}

/**
 * POST / PUT / PATCH / DELETE of api/ppr/downtime.php and scrap.php (one handler for both kinds, as
 * ppr_reason_codes_request() in inc/ppr_core.php still is for their GET). The endpoint's own answers first, exactly as
 * before - "code and name required", "Code already exists", "id required", "Not found", "Updated", "Deleted" (also for
 * an id that is not there, as it always answered) - then the reasons page's rules: a refused write answers 422, a
 * refused delete 409 (still named by a record, or built in). The caller has checked ppr.config.edit.
 *
 * @param array<string, mixed> $in the request body
 * @param array<string, mixed> $query the query string
 * @param array<string, mixed> $actor
 * @return array{0:int, 1:array<string, mixed>} the HTTP status and the answer's fields (an error carries 'message')
 */
function ppr_setup_api_reason_write(PDO $pdo, string $kind, string $method, array $in, array $query, array $actor): array
{
    if (!in_array($kind, PPR_REASON_KINDS, true)) { return [500, ['message' => 'Unknown reason kind']]; }
    $str = static fn(mixed $v): string => is_scalar($v) ? trim((string)$v) : '';

    if ($method === 'POST') {
        $code = strtoupper($str($in['code'] ?? ''));
        if ($code === '' || $str($in['name'] ?? '') === '') { return [400, ['message' => 'code and name required']]; }
        $st = $pdo->prepare('SELECT COUNT(*) FROM ppr_reason_codes WHERE kind = ? AND code = ?');
        $st->execute([$kind, $code]);
        if ((int)$st->fetchColumn() > 0) { return [400, ['message' => 'Code already exists']]; }
        $r = ppr_setup_api_save($pdo, $kind, null, $in, $actor);
        return $r['ok'] ? [201, ['id' => (string)$r['id']]] : [422, ['message' => (string)$r['error']]];
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        $id = $str($in['id'] ?? '');
        if ($id === '') { return [400, ['message' => 'id required']]; }
        $row = ppr_setup_reason_row($pdo, $kind, $id);
        if ($row === null) { return [404, ['message' => 'Not found']]; }
        if (ppr_setup_api_names_fields($kind, $in)) {
            $r = ppr_setup_api_save($pdo, $kind, $row, $in, $actor);
            if (!$r['ok']) { return [422, ['message' => (string)$r['error']]]; }
        }
        if (array_key_exists('active', $in)) { ppr_setup_api_set_active($pdo, $kind, $id, !empty($in['active']), $actor); }
        return [200, ['message' => 'Updated']];
    }

    if ($method === 'DELETE') {
        $id = $str($in['id'] ?? $query['id'] ?? '');
        if ($id === '') { return [400, ['message' => 'id required']]; }
        if (ppr_setup_reason_row($pdo, $kind, $id) === null) { return [200, ['message' => 'Deleted']]; }
        $r = ppr_setup_api_delete($pdo, $kind, $id, $actor);
        return $r['ok'] ? [200, ['message' => 'Deleted']] : [$r['status'], ['message' => (string)($r['error'] ?? '')]];
    }

    return [405, ['message' => 'Method not allowed']];
}
