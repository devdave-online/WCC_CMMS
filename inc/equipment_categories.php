<?php
/**
 * Equipment categories (OP-109, table equipment_categories, migration 0098): the one list machines are sorted by.
 *
 * A machine keeps the category's NAME, as before: the code rules (uuid_rules), the skills and responsibilities of People &
 * Competence and the REST answers read it. So a rename or a merge changes every copy, in one transaction, here
 * (wcc_eqcat_move). Two names are the same category only when they are spelled the same, byte for byte; names that differ
 * in letter case or spaces are shown as look-alikes and merged by a person, never by themselves.
 *
 *   wcc_eqcat_all($pdo)                            every category with its machines and what else names it (the page)
 *   wcc_eqcat_offered($pdo)                        the names a person may pick
 *   wcc_eqcat_choices($pdo)                        [name => label], retired ones marked (skills, responsibilities)
 *   wcc_eqcat_input($pdo, $raw, $stored, ...)      what a save of a machine should store
 *   wcc_eqcat_hold($pdo, $name)                    inside a save's transaction: still offered, and not renamed until it commits
 *   wcc_eqcat_impact($pdo, $id, $intoId)           what a rename or a merge takes with it, for the question asked first
 *   wcc_eqcat_add / _rename / _merge / _set_active the manager's changes (manage_equipment_categories), audited
 *   wcc_eqcat_import($pdo, $name)                  the setup import: a sheet's categories join the list
 *
 * Lock order: the categories first, then machines. A manager's change locks every row of this small table; a machine's save
 * holds a shared lock on the one it picks. So a name can never be written to a machine after it was renamed.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';

const WCC_EQCAT_MAX = 100;   /* equipment.category is varchar(100) */

/** A name as typed: outer spaces gone, inner ones single. */
function wcc_eqcat_clean(string $name): string
{
    return trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $name));
}

/** What two look-alikes share: letters and signs, without case and spaces. */
function wcc_eqcat_fold(string $name): string
{
    return mb_strtolower((string)preg_replace('/[\s\x{00A0}]+/u', '', $name), 'UTF-8');
}

function wcc_eqcat_key(string $name): string
{
    return hash('sha256', $name);
}

/** @return array<string,mixed>|null */
function wcc_eqcat_find(PDO $pdo, string $name): ?array
{
    $st = $pdo->prepare('SELECT * FROM equipment_categories WHERE name_key = ?');
    $st->execute([wcc_eqcat_key($name)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return list<string> the names a person may pick */
function wcc_eqcat_offered(PDO $pdo): array
{
    return array_map('strval', $pdo->query('SELECT name FROM equipment_categories WHERE is_active = 1 ORDER BY name, category_id')->fetchAll(PDO::FETCH_COLUMN));
}

/** @return array<string,string> name => label; a retired one says so (a skill or a responsibility may still concern its machines) */
function wcc_eqcat_choices(PDO $pdo): array
{
    $o = [];
    foreach ($pdo->query('SELECT name, is_active FROM equipment_categories ORDER BY name, category_id') as $r) {
        $o[(string)$r['name']] = (int)$r['is_active'] === 1 ? (string)$r['name'] : __('eam.categories.retired_label', ['name' => (string)$r['name']]);
    }
    return $o;
}

/** @return list<string> the names live machines carry, each spelling once - for the lists' filters */
function wcc_eqcat_in_use(PDO $pdo): array
{
    return array_map('strval', $pdo->query("SELECT MIN(category) FROM equipment WHERE deleted_at IS NULL AND TRIM(COALESCE(category, '')) <> ''
                                             GROUP BY BINARY category ORDER BY MIN(category)")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The category a machine's save should store.
 *
 * write = false: leave the stored one exactly as it is - the field was not sent, or came back as it was when the form opened
 * ($was) or as it is stored now. That keeps a retired or an unlisted old name on its machine, and a rename made while the
 * form was open. Error codes: not_text, unknown, retired.
 *
 * @param mixed $raw
 * @return array{ok:bool, write:bool, value:?string, error:string}
 */
function wcc_eqcat_input(PDO $pdo, $raw, ?string $stored, bool $isUpdate, ?string $was = null): array
{
    $keep = ['ok' => true, 'write' => false, 'value' => $stored, 'error' => ''];
    if ($raw === null) { return $isUpdate ? $keep : ['ok' => true, 'write' => true, 'value' => null, 'error' => '']; }
    if (!is_string($raw)) { return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'not_text']; }
    if ($isUpdate && ($raw === (string)$stored || ($was !== null && $raw === $was))) { return $keep; }
    if (trim($raw) === '') { return ['ok' => true, 'write' => true, 'value' => null, 'error' => '']; }
    $row = wcc_eqcat_find($pdo, $raw) ?? wcc_eqcat_find($pdo, wcc_eqcat_clean($raw));
    if ($row === null) { return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'unknown']; }
    if ($isUpdate && (string)$row['name'] === (string)$stored) { return $keep; }
    if ((int)$row['is_active'] !== 1) { return ['ok' => false, 'write' => false, 'value' => null, 'error' => 'retired']; }
    return ['ok' => true, 'write' => true, 'value' => (string)$row['name'], 'error' => ''];
}

/**
 * Inside the transaction that writes $name to a machine, before the machine is touched: is it still in the list (and, unless
 * $retiredToo, still offered)? The shared lock keeps a rename or a merge waiting until the save is done. An empty name passes.
 */
function wcc_eqcat_hold(PDO $pdo, ?string $name, bool $retiredToo = false): bool
{
    if ($name === null || $name === '') { return true; }
    $st = $pdo->prepare('SELECT is_active FROM equipment_categories WHERE name_key = ? LOCK IN SHARE MODE');
    $st->execute([wcc_eqcat_key($name)]);
    $active = $st->fetchColumn();
    return $active !== false && ($retiredToo || (int)$active === 1);
}

/** The categories that look the same as $name (letter case or spaces apart), itself left out. @return list<string> */
function wcc_eqcat_lookalikes(string $name, array $names): array
{
    $fold = wcc_eqcat_fold($name);
    return array_values(array_filter($names, static fn($n): bool => (string)$n !== $name && wcc_eqcat_fold((string)$n) === $fold));
}

/**
 * The places besides the machines that hold a category by its name: table => [id column, name column, the rows that do].
 * A new place that stores the name belongs here, or it is left behind by a rename.
 */
const WCC_EQCAT_PLACES = [
    'uuid_rules'           => ['rule_id', 'category', "target_entity = 'Equipment'"],
    'pcm_skills'           => ['skill_id', 'context_ref', "context_type = 'equipment_category'"],
    'pcm_responsibilities' => ['resp_id', 'scope_ref', "scope_type = 'equipment_category'"],
];

/**
 * The rows of those places that follow $name: spelled the same, or - these match ignoring letter case and outer spaces - a
 * spelling no category of the list has, when $name is the only one it can mean.
 * @param list<string> $names every category
 * @return array<string,list<int>> table => ids
 */
function wcc_eqcat_followers(PDO $pdo, string $name, array $names): array
{
    $loose = static fn(string $s): string => mb_strtolower(trim($s), 'UTF-8');
    $same = array_values(array_filter($names, static fn($n): bool => $loose((string)$n) === $loose($name)));
    $out = [];
    foreach (WCC_EQCAT_PLACES as $table => [$idCol, $nameCol, $where]) {
        $out[$table] = [];
        $st = $pdo->prepare("SELECT $idCol, $nameCol FROM $table WHERE $where AND LOWER(TRIM($nameCol)) = LOWER(TRIM(?))");
        $st->execute([$name]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$id, $ref]) {
            if ((string)$ref === $name || (!in_array((string)$ref, $names, true) && count($same) === 1)) { $out[$table][] = (int)$id; }
        }
    }
    return $out;
}

/** @return array{live:int, retired:int} the machines that carry exactly this name */
function wcc_eqcat_machines(PDO $pdo, string $name): array
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(deleted_at IS NULL), 0), COALESCE(SUM(deleted_at IS NOT NULL), 0) FROM equipment WHERE BINARY category = BINARY ?');
    $st->execute([$name]);
    [$live, $gone] = $st->fetch(PDO::FETCH_NUM);
    return ['live' => (int)$live, 'retired' => (int)$gone];
}

/**
 * Every category for the page: machines (live / retired), rules that name it, and its look-alikes.
 * @return array<int,array{id:int, name:string, active:bool, live:int, retired:int, rules:int, skills:int, people:int, alike:list<string>}>
 */
function wcc_eqcat_all(PDO $pdo): array
{
    $rows = $pdo->query('SELECT category_id, name, is_active FROM equipment_categories ORDER BY name, category_id')->fetchAll(PDO::FETCH_ASSOC);
    $names = array_map(static fn($r): string => (string)$r['name'], $rows);
    $n = [];
    foreach ($pdo->query("SELECT MIN(category), SUM(deleted_at IS NULL), SUM(deleted_at IS NOT NULL) FROM equipment
                           WHERE category IS NOT NULL AND category <> '' GROUP BY BINARY category")->fetchAll(PDO::FETCH_NUM) as [$c, $live, $gone]) {
        $n[(string)$c] = [(int)$live, (int)$gone];
    }
    $alike = [];
    foreach ($names as $nm) { $alike[wcc_eqcat_fold($nm)][] = $nm; }
    $out = [];
    foreach ($rows as $r) {
        $nm = (string)$r['name'];
        $f = wcc_eqcat_followers($pdo, $nm, $names);
        $out[(int)$r['category_id']] = [
            'id' => (int)$r['category_id'], 'name' => $nm, 'active' => (int)$r['is_active'] === 1,
            'live' => $n[$nm][0] ?? 0, 'retired' => $n[$nm][1] ?? 0,
            'rules' => count($f['uuid_rules']), 'skills' => count($f['pcm_skills']), 'people' => count($f['pcm_responsibilities']),
            'alike' => array_values(array_filter($alike[wcc_eqcat_fold($nm)], static fn($o): bool => $o !== $nm)),
        ];
    }
    return $out;
}

/** @return list<array{name:string, n:int}> names live machines carry that are not in the list (a direct change of the database) */
function wcc_eqcat_unlisted(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query("SELECT MIN(e.category), COUNT(*) FROM equipment e
                       LEFT JOIN equipment_categories c ON c.name_key = SHA2(e.category, 256)
                           WHERE e.deleted_at IS NULL AND TRIM(COALESCE(e.category, '')) <> '' AND c.category_id IS NULL
                           GROUP BY BINARY e.category ORDER BY MIN(e.category)")->fetchAll(PDO::FETCH_NUM) as [$c, $k]) {
        $out[] = ['name' => (string)$c, 'n' => (int)$k];
    }
    return $out;
}

/**
 * What a rename of $id, or its merge into $intoId, takes with it - for the question a person answers first.
 * code_dropped: the merged one's own code rule, when the other already has one. backups: people accountable for both at the
 * same time - the one of the merged category becomes the backup, because a category has one accountable person.
 * @return array{live:int, retired:int, rules:int, skills:int, people:int, alike:list<string>, code_dropped:int, backups:int, standards:int, standards_dropped:int}|null
 */
function wcc_eqcat_impact(PDO $pdo, int $id, int $intoId = 0): ?array
{
    $all = [];
    foreach ($pdo->query('SELECT category_id, name FROM equipment_categories') as $r) { $all[(int)$r['category_id']] = (string)$r['name']; }
    if (!isset($all[$id]) || ($intoId > 0 && (!isset($all[$intoId]) || $intoId === $id))) { return null; }
    $names = array_values($all);
    $f = wcc_eqcat_followers($pdo, $all[$id], $names);
    $m = wcc_eqcat_machines($pdo, $all[$id]);
    $loose = static fn(string $s): string => mb_strtolower(trim($s), 'UTF-8');
    $alike = array_values(array_filter($names, static fn(string $n): bool => $n !== $all[$id] && $loose($n) === $loose($all[$id]) && ($intoId === 0 || $n !== $all[$intoId])));
    $out = ['live' => $m['live'], 'retired' => $m['retired'], 'rules' => count($f['uuid_rules']), 'skills' => count($f['pcm_skills']),
            'people' => count($f['pcm_responsibilities']), 'alike' => $f['pcm_skills'] !== [] || $f['pcm_responsibilities'] !== [] || $f['uuid_rules'] !== [] ? $alike : [],
            'code_dropped' => 0, 'backups' => 0, 'standards' => 0, 'standards_dropped' => 0];
    if ($intoId > 0) {
        /* OP-106: which checklist is the standard of the category, per maintenance level */
        $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(EXISTS (SELECT 1 FROM pm_checklist_standards t WHERE t.scope = 'category' AND t.category_id = ? AND t.level_id = s.level_id)), 0)
                               FROM pm_checklist_standards s WHERE s.scope = 'category' AND s.category_id = ?");
        $st->execute([$intoId, $id]);
        [$n, $drop] = array_map('intval', (array)$st->fetch(PDO::FETCH_NUM));
        $out['standards'] = $n - $drop;
        $out['standards_dropped'] = $drop;
        $t = wcc_eqcat_followers($pdo, $all[$intoId], $names);
        $out['code_dropped'] = $t['uuid_rules'] !== [] ? count($f['uuid_rules']) : 0;
        foreach (wcc_eqcat_people_plan($pdo, $f['pcm_responsibilities'], $all[$intoId]) as $p) { $out['backups'] += $p['do'] === 'backup' ? 1 : 0; }
    }
    return $out;
}

/**
 * How the responsibilities of a merged category join those of the other: 'move'; 'join' - the same person already has the same
 * role there, so that row takes the longer period; 'backup' - a second accountable person for the same days becomes the backup.
 * $to is matched as that table's unique key does, so a look-alike of it counts too.
 * @param list<int> $from
 * @return list<array{id:int, do:string, into?:int}>
 */
function wcc_eqcat_people_plan(PDO $pdo, array $from, string $to): array
{
    if ($from === []) { return []; }
    require_once __DIR__ . '/pcm_resp.php';   /* pcm_resp_overlap */
    $st = $pdo->prepare("SELECT * FROM pcm_responsibilities WHERE scope_type = 'equipment_category' AND LOWER(TRIM(scope_ref)) = LOWER(TRIM(?)) ORDER BY resp_id");
    $st->execute([$to]);
    $there = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), static fn($r): bool => !in_array((int)$r['resp_id'], $from, true)));
    $st = $pdo->prepare('SELECT * FROM pcm_responsibilities WHERE resp_id IN (' . implode(',', array_fill(0, count($from), '?')) . ') ORDER BY resp_id');
    $st->execute($from);
    $plan = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        foreach ($there as $t) {
            if ((int)$t['user_id'] === (int)$r['user_id'] && $t['raci'] === $r['raci']) { $plan[] = ['id' => (int)$r['resp_id'], 'do' => 'join', 'into' => (int)$t['resp_id']]; continue 2; }
        }
        $clash = false;
        if ($r['raci'] === 'A' && (int)$r['is_backup'] === 0) {
            foreach ($there as $t) {
                if ($t['raci'] === 'A' && (int)$t['is_backup'] === 0 && pcm_resp_overlap($r['valid_from'], $r['valid_to'], $t['valid_from'], $t['valid_to'])) { $clash = true; break; }
            }
        }
        $plan[] = ['id' => (int)$r['resp_id'], 'do' => $clash ? 'backup' : 'move'];
    }
    return $plan;
}

/**
 * Give every copy of $from the name $to: the machines (retired ones too: an undone retire brings them back), the places of
 * WCC_EQCAT_PLACES and the batch runs that can still be undone. Inside the caller's transaction, with the list locked.
 * @param list<string> $names every category, $from included
 * @return array{machines:list<int>, uuid_rules:int, pcm_skills:int, pcm_responsibilities:int}
 */
function wcc_eqcat_move(PDO $pdo, string $from, string $to, array $names, bool $merge): array
{
    $f = wcc_eqcat_followers($pdo, $from, $names);
    $t = $merge ? wcc_eqcat_followers($pdo, $to, $names) : array_fill_keys(array_keys(WCC_EQCAT_PLACES), []);
    $in = static fn(array $ids): string => implode(',', array_fill(0, count($ids), '?'));

    $st = $pdo->prepare('SELECT equip_id FROM equipment WHERE BINARY category = BINARY ? ORDER BY equip_id');
    $st->execute([$from]);
    $machines = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    foreach (array_chunk($machines, 500) as $chunk) {
        $pdo->prepare('UPDATE equipment SET category = ? WHERE equip_id IN (' . $in($chunk) . ') AND BINARY category = BINARY ?')->execute([$to, ...$chunk, $from]);
    }

    if ($f['uuid_rules'] !== []) {
        if ($t['uuid_rules'] !== []) {
            $pdo->prepare('DELETE FROM uuid_rules WHERE rule_id IN (' . $in($f['uuid_rules']) . ')')->execute($f['uuid_rules']);
        } else {
            $pdo->prepare('UPDATE uuid_rules SET category = ? WHERE rule_id IN (' . $in($f['uuid_rules']) . ')')->execute([$to, ...$f['uuid_rules']]);
        }
    }
    if ($f['pcm_skills'] !== []) {
        $pdo->prepare('UPDATE pcm_skills SET context_ref = ? WHERE skill_id IN (' . $in($f['pcm_skills']) . ')')->execute([$to, ...$f['pcm_skills']]);
    }
    foreach ($merge ? wcc_eqcat_people_plan($pdo, $f['pcm_responsibilities'], $to)
                    : array_map(static fn(int $id): array => ['id' => $id, 'do' => 'move'], $f['pcm_responsibilities']) as $p) {
        if ($p['do'] === 'join') {
            $pdo->prepare('UPDATE pcm_responsibilities k JOIN pcm_responsibilities g ON g.resp_id = ?
                              SET k.valid_from = IF(k.valid_from IS NULL OR g.valid_from IS NULL, NULL, LEAST(k.valid_from, g.valid_from)),
                                  k.valid_to = IF(k.valid_to IS NULL OR g.valid_to IS NULL, NULL, GREATEST(k.valid_to, g.valid_to))
                            WHERE k.resp_id = ?')->execute([$p['id'], $p['into']]);
            $pdo->prepare('DELETE FROM pcm_responsibilities WHERE resp_id = ?')->execute([$p['id']]);
        } else {
            $pdo->prepare('UPDATE pcm_responsibilities SET scope_ref = ?, is_backup = IF(? = 1, 1, is_backup) WHERE resp_id = ?')->execute([$to, $p['do'] === 'backup' ? 1 : 0, $p['id']]);
        }
    }

    /* a batch on the category that can still be undone puts the old name back: it learns the new one */
    foreach ($pdo->query("SELECT run_id, items_json FROM batch_runs WHERE page = 'equipment' AND field = 'category' AND undone_at IS NULL AND undo_until > NOW() FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC) as $run) {
        $items = json_decode((string)$run['items_json'], true);
        if (!is_array($items)) { continue; }
        foreach ($items as &$it) {
            foreach (['old', 'new'] as $k) { if (($it[$k] ?? null) === $from) { $it[$k] = $to; } }
        }
        unset($it);
        $pdo->prepare('UPDATE batch_runs SET items_json = ? WHERE run_id = ?')->execute([json_encode($items, JSON_UNESCAPED_UNICODE), (int)$run['run_id']]);
    }
    return ['machines' => $machines, 'uuid_rules' => count($f['uuid_rules']), 'pcm_skills' => count($f['pcm_skills']), 'pcm_responsibilities' => count($f['pcm_responsibilities'])];
}

/**
 * One change of the list, in one transaction with every category locked: $do gets [id => row] and returns null (done) or
 * the refusal to show.
 * @param callable(array<int,array<string,mixed>>):?string $do
 */
function wcc_eqcat_change(PDO $pdo, callable $do): ?string
{
    $pdo->beginTransaction();
    try {
        $rows = [];
        foreach ($pdo->query('SELECT * FROM equipment_categories ORDER BY category_id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC) as $r) { $rows[(int)$r['category_id']] = $r; }
        $err = $do($rows);
        if ($err !== null) { $pdo->rollBack(); return $err; }
        $pdo->commit();
        return null;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC equipment categories] ' . $e->getMessage());
        return __('eam.categories.err_failed');
    }
}

/** The refusal of a name, or null. $selfId: the category being renamed. */
function wcc_eqcat_name_error(string $name, array $rows, int $selfId = 0): ?string
{
    if ($name === '' || mb_strlen($name, 'UTF-8') > WCC_EQCAT_MAX) { return __('eam.categories.err_name', ['max' => WCC_EQCAT_MAX]); }
    foreach ($rows as $id => $r) {
        if ($id === $selfId || wcc_eqcat_fold((string)$r['name']) !== wcc_eqcat_fold($name)) { continue; }
        return __($selfId > 0 ? 'eam.categories.err_exists_merge' : ((int)$r['is_active'] === 1 ? 'eam.categories.err_exists' : 'eam.categories.err_exists_retired'), ['name' => (string)$r['name']]);
    }
    return null;
}

function wcc_eqcat_add(PDO $pdo, string $name, ?int $actor): ?string
{
    $name = wcc_eqcat_clean($name);
    return wcc_eqcat_change($pdo, static function (array $rows) use ($pdo, $name, $actor): ?string {
        $err = wcc_eqcat_name_error($name, $rows);
        if ($err !== null) { return $err; }
        $pdo->prepare('INSERT INTO equipment_categories (name, name_key, created_by) VALUES (?, ?, ?)')->execute([$name, wcc_eqcat_key($name), $actor]);
        wcc_audit_log('equipment_category.create', 'equipment_categories', (string)$pdo->lastInsertId(), null, ['name' => $name], 'Equipment categories');
        return null;
    });
}

/** $seen: the machine count the person agreed to; when it changed meanwhile nothing is done and they look again. */
function wcc_eqcat_rename(PDO $pdo, int $id, string $name, ?int $seen = null): ?string
{
    $name = wcc_eqcat_clean($name);
    return wcc_eqcat_change($pdo, static function (array $rows) use ($pdo, $id, $name, $seen): ?string {
        if (!isset($rows[$id])) { return __('eam.categories.err_gone'); }
        $old = (string)$rows[$id]['name'];
        if ($name === $old) { return __('eam.categories.err_same'); }
        $err = wcc_eqcat_name_error($name, $rows, $id);
        if ($err !== null) { return $err; }
        if ($seen !== null && wcc_eqcat_machines($pdo, $old)['live'] !== $seen) { return __('eam.categories.err_count_changed'); }
        $moved = wcc_eqcat_move($pdo, $old, $name, array_map(static fn($r): string => (string)$r['name'], $rows), false);
        $pdo->prepare('UPDATE equipment_categories SET name = ?, name_key = ? WHERE category_id = ?')->execute([$name, wcc_eqcat_key($name), $id]);
        wcc_audit_log('equipment_category.rename', 'equipment_categories', (string)$id, ['name' => $old], ['name' => $name] + $moved, 'Equipment categories');
        return null;
    });
}

function wcc_eqcat_merge(PDO $pdo, int $id, int $intoId, ?int $seen = null): ?string
{
    return wcc_eqcat_change($pdo, static function (array $rows) use ($pdo, $id, $intoId, $seen): ?string {
        if (!isset($rows[$id], $rows[$intoId]) || $id === $intoId) { return __('eam.categories.err_gone'); }
        if ((int)$rows[$intoId]['is_active'] !== 1) { return __('eam.categories.err_into_retired', ['name' => (string)$rows[$intoId]['name']]); }
        $from = (string)$rows[$id]['name'];
        $to = (string)$rows[$intoId]['name'];
        if ($seen !== null && wcc_eqcat_machines($pdo, $from)['live'] !== $seen) { return __('eam.categories.err_count_changed'); }
        $moved = wcc_eqcat_move($pdo, $from, $to, array_map(static fn($r): string => (string)$r['name'], $rows), true);
        require_once __DIR__ . '/pm_levels.php';   /* OP-106: standard checklists of the category */
        $moved['checklist_standards_dropped'] = wcc_pm_standards_merge($pdo, $id, $intoId);
        $pdo->prepare('DELETE FROM equipment_categories WHERE category_id = ?')->execute([$id]);
        wcc_audit_log('equipment_category.merge', 'equipment_categories', (string)$id, ['name' => $from], ['into' => $intoId, 'name' => $to] + $moved, 'Equipment categories');
        return null;
    });
}

function wcc_eqcat_set_active(PDO $pdo, int $id, bool $active): ?string
{
    return wcc_eqcat_change($pdo, static function (array $rows) use ($pdo, $id, $active): ?string {
        if (!isset($rows[$id])) { return __('eam.categories.err_gone'); }
        if ((int)$rows[$id]['is_active'] === (int)$active) { return null; }
        $pdo->prepare('UPDATE equipment_categories SET is_active = ? WHERE category_id = ?')->execute([(int)$active, $id]);
        wcc_audit_log($active ? 'equipment_category.restore' : 'equipment_category.retire', 'equipment_categories', (string)$id,
            ['name' => (string)$rows[$id]['name'], 'is_active' => (int)!$active], ['is_active' => (int)$active], 'Equipment categories');
        return null;
    });
}

/**
 * The category a row of the setup import stores: the list's own spelling when it has one, else a new entry - before the first
 * machine there is no list, and the person running setup is the administrator. Inside the import's transaction.
 */
function wcc_eqcat_import(PDO $pdo, string $name): string
{
    $name = mb_substr(wcc_eqcat_clean($name), 0, WCC_EQCAT_MAX, 'UTF-8');
    foreach ($pdo->query('SELECT name FROM equipment_categories')->fetchAll(PDO::FETCH_COLUMN) as $n) {
        if (wcc_eqcat_fold((string)$n) === wcc_eqcat_fold($name)) { return (string)$n; }
    }
    $pdo->prepare('INSERT INTO equipment_categories (name, name_key) VALUES (?, ?)')->execute([$name, wcc_eqcat_key($name)]);
    wcc_audit_log('equipment_category.create', 'equipment_categories', (string)$pdo->lastInsertId(), null, ['name' => $name], 'Setup import');
    return $name;
}

/** The refusal of wcc_eqcat_input() in words, for the web forms. */
function wcc_eqcat_input_text(string $error, string $name): string
{
    return __($error === 'retired' ? 'eam.categories.err_retired' : 'eam.categories.err_unknown', ['name' => $name]);
}
