<?php
/**
 * Maintenance levels that add up, and checklist templates (OP-106; migration 0099).
 *
 * ORDER. maintenance_levels.sort_order says which level is lower; the names say nothing.
 * TICKS. pm_checklist_includes: "also do level n", one row per ticked lower level. Only the ticks of the order's own checklist
 *        count: what a lower level's checklist has ticked itself adds nothing, so what is ticked is what is done.
 * CLOSEST. pm_checklist_standards: a checklist can be the standard for one machine, an equipment type or a category. For a
 *        machine and a level the machine's own wins, then its type's, then its category's.
 * AN ORDER is composed once, when it is made: lower levels first, the same action once, parts added up, the safety notes.
 *        It keeps that: a checklist changed later changes no order.
 *
 *   wcc_pm_compose()                 what an order will hold; the preview and every door that makes an order use it
 *   wcc_wo_levels_write()            the levels of a new order (work_order_levels)
 *   wcc_pm_standard() / _standards() the closest checklist for a machine and a level / for all levels
 *   wcc_pm_checklist_save()          the checklist form
 *   wcc_pm_level_save() / _move() / _delete()
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/partslist.php';
require_once __DIR__ . '/wo_times.php';

const WCC_PM_NOTE_MAX = 4000;
const WCC_PM_PART_QTY_MAX = 9999;

/** Run $do in a transaction: the caller's if one is open, else its own. */
function wcc_pm_tx(PDO $pdo, callable $do): mixed
{
    return $pdo->inTransaction() ? $do() : wcc_pm_tx_own($pdo, $do);
}

function wcc_pm_tx_own(PDO $pdo, callable $do): mixed
{
    $pdo->beginTransaction();
    try {
        $r = $do();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/* ================================================================================ levels */

/** @return array<int, array{id:int, name:string, description:string, days:int, order:int}> by id, the lowest level first */
function wcc_pm_levels(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT id, level_name, description, default_days, sort_order FROM maintenance_levels ORDER BY sort_order, id') as $r) {
        $out[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['level_name'], 'description' => (string)$r['description'],
                               'days' => (int)$r['default_days'], 'order' => (int)$r['sort_order']];
    }
    return $out;
}

/** The ids of the levels below this one. @return list<int> */
function wcc_pm_levels_below(array $levels, int $levelId): array
{
    if (!isset($levels[$levelId])) { return []; }
    $out = [];
    foreach ($levels as $id => $l) {
        if ($id === $levelId) { return $out; }
        $out[] = $id;
    }
    return $out;
}

/** @return ?string an error in words, or null */
function wcc_pm_level_save(PDO $pdo, array $in): ?string
{
    $name = is_string($in['level_name'] ?? null) ? trim((string)$in['level_name']) : '';
    $desc = is_string($in['description'] ?? null) ? trim((string)$in['description']) : '';
    $days = is_scalar($in['default_days'] ?? null) ? trim((string)$in['default_days']) : '';
    $id = (int)($in['level_id'] ?? 0);
    if ($name === '' || mb_strlen($name, 'UTF-8') > 100 || mb_strlen($desc, 'UTF-8') > 255) { return __('pm_levels.err_name'); }
    if (!ctype_digit($days) || (int)$days < 1 || (int)$days > 36500) { return __('pm_setup.err.bad_days'); }
    $now = ['level_name' => $name, 'description' => $desc, 'default_days' => (int)$days];
    if ($id > 0) {
        $st = $pdo->prepare('SELECT level_name, description, default_days FROM maintenance_levels WHERE id = ?');
        $st->execute([$id]);
        $was = $st->fetch(PDO::FETCH_ASSOC);
        if (!$was) { return __('pm_levels.err_gone'); }
        $was = ['level_name' => (string)$was['level_name'], 'description' => (string)$was['description'], 'default_days' => (int)$was['default_days']];
        if ($was === $now) { return null; }
        $pdo->prepare('UPDATE maintenance_levels SET level_name = ?, description = ?, default_days = ? WHERE id = ?')->execute([$name, $desc, (int)$days, $id]);
        wcc_audit_log('pm_level.update', 'maintenance_levels', (string)$id, array_diff_assoc($was, $now), array_diff_assoc($now, $was), 'PM setup, step 1');
        return null;
    }
    /* a new level is the highest until somebody moves it */
    $pdo->prepare('INSERT INTO maintenance_levels (level_name, description, default_days, sort_order)
                   SELECT ?, ?, ?, COALESCE(MAX(sort_order), 0) + 1 FROM maintenance_levels')->execute([$name, $desc, (int)$days]);
    wcc_audit_log('pm_level.create', 'maintenance_levels', (string)$pdo->lastInsertId(), null, $now, 'PM setup, step 1');
    return null;
}

/** Move a level one place down (-1: lower) or up (+1: higher). */
function wcc_pm_level_move(PDO $pdo, int $id, int $dir): ?string
{
    return wcc_pm_tx($pdo, static function () use ($pdo, $id, $dir): ?string {
        $ids = array_map('intval', $pdo->query('SELECT id FROM maintenance_levels ORDER BY sort_order, id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN));
        $at = array_search($id, $ids, true);
        if ($at === false) { return __('pm_levels.err_gone'); }
        $to = $at + ($dir < 0 ? -1 : 1);
        if (!isset($ids[$to])) { return null; }
        $was = $ids;
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        $st = $pdo->prepare('UPDATE maintenance_levels SET sort_order = ? WHERE id = ?');
        foreach ($ids as $i => $lid) { $st->execute([$i + 1, $lid]); }
        wcc_audit_log('pm_level.order', 'maintenance_levels', (string)$id, ['order' => $was], ['order' => $ids], 'PM setup, step 1');
        return null;
    });
}

/** A level in use is not deleted: its checklists, schedules and ticks would point at nothing. */
function wcc_pm_level_delete(PDO $pdo, int $id): ?string
{
    $st = $pdo->prepare('SELECT level_name FROM maintenance_levels WHERE id = ?');
    $st->execute([$id]);
    $name = $st->fetchColumn();
    if ($name === false) { return null; }
    $n = [];
    foreach (['checklists' => 'SELECT COUNT(DISTINCT c.checklist_id) FROM pm_checklists c LEFT JOIN pm_checklist_includes i ON i.checklist_id = c.checklist_id AND i.level_id = ? WHERE c.level_id = ? OR i.level_id IS NOT NULL',
              'schedules' => 'SELECT COUNT(*) FROM pm_schedules WHERE level_id = ? AND ? > 0'] as $k => $sql) {
        $st = $pdo->prepare($sql);
        $st->execute([$id, $id]);
        $n[$k] = (int)$st->fetchColumn();
    }
    if (array_sum($n) > 0) { return __('pm_levels.err_in_use', ['name' => (string)$name, 'checklists' => $n['checklists'], 'schedules' => $n['schedules']]); }
    $pdo->prepare('DELETE FROM maintenance_levels WHERE id = ?')->execute([$id]);
    wcc_audit_log('pm_level.delete', 'maintenance_levels', (string)$id, ['level_name' => (string)$name], null, 'PM setup, step 1');
    return null;
}

/* ================================================================================ the closest checklist */

/** How a type is compared: letter case and spaces do not make another type (as the line slots do). */
function wcc_pm_type_key(string $type): string
{
    return mb_substr(mb_strtolower((string)preg_replace('/\s+/u', '', $type), 'UTF-8'), 0, 110, 'UTF-8');
}

/**
 * The closest checklist of every level for a machine.
 * @return array<int, array{checklist_id:int, title:string, scope:string}> by level id
 */
function wcc_pm_standards(PDO $pdo, int $equipId): array
{
    $st = $pdo->prepare('SELECT e.equipment_type, c.category_id FROM equipment e
                           LEFT JOIN equipment_categories c ON c.name_key = SHA2(e.category, 256) WHERE e.equip_id = ?');
    $st->execute([$equipId]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) { return []; }
    $type = wcc_pm_type_key((string)$m['equipment_type']);
    $st = $pdo->prepare("SELECT s.level_id, s.scope, s.checklist_id, c.title FROM pm_checklist_standards s JOIN pm_checklists c ON c.checklist_id = s.checklist_id
                          WHERE (s.scope = 'machine' AND s.target_key = ?) OR (s.scope = 'type' AND s.target_key = ? AND ? <> '')
                             OR (s.scope = 'category' AND s.target_key = ?)
                          ORDER BY FIELD(s.scope, 'machine', 'type', 'category')");
    $st->execute([(string)$equipId, $type, $type, (string)(int)$m['category_id']]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['level_id']] ??= ['checklist_id' => (int)$r['checklist_id'], 'title' => (string)$r['title'], 'scope' => (string)$r['scope']];
    }
    return $out;
}

/** @return array{checklist_id:int, title:string, scope:string}|null */
function wcc_pm_standard(PDO $pdo, int $equipId, int $levelId): ?array
{
    return wcc_pm_standards($pdo, $equipId)[$levelId] ?? null;
}

/* ================================================================================ what an order holds */

/** What makes two tasks the same: the action code, or the same words where there is none. */
function wcc_pm_task_key(array $task): string
{
    $a = (int)($task['action_id'] ?? 0);
    return $a > 0 ? 'a' . $a : 't' . mb_strtolower(trim((string)($task['task_desc'] ?? '')), 'UTF-8');
}

/**
 * What an order for this machine will hold. Without ticks it is exactly the checklist (and nothing without one).
 * $levelId: the order's own level when it was chosen, else the checklist's. $partsJson: parts of the schedule or order itself.
 *
 * @return array{level_id:?int, levels:list<array{level_id:int, name:string, checklist_id:?int, title:string, scope:string, own:bool, tasks:int}>,
 *               missing:list<string>, tasks:list<array<string,mixed>>, tasks_json:?string, twice:int, minutes:int,
 *               parts_json:string, safety_note:?string}
 */
function wcc_pm_compose(PDO $pdo, int $equipId, ?int $checklistId, ?int $levelId = null, ?string $partsJson = null): array
{
    $levels = wcc_pm_levels($pdo);
    $own = null;
    if ($checklistId !== null) {
        $st = $pdo->prepare('SELECT checklist_id, title, level_id, parts_list, safety_note FROM pm_checklists WHERE checklist_id = ?');
        $st->execute([$checklistId]);
        $own = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $clLevel = $own !== null && $own['level_id'] !== null ? (int)$own['level_id'] : null;
    $levelId ??= $clLevel;
    $out = ['level_id' => $levelId, 'levels' => [], 'missing' => [], 'tasks' => [], 'tasks_json' => null, 'twice' => 0, 'minutes' => 0,
            'parts_json' => $partsJson === null || $partsJson === '' ? '[]' : $partsJson, 'safety_note' => null];

    /* the ticked lower levels, lowest first, each with the closest checklist for this machine; then the order's own */
    $use = [];
    if ($own !== null && $clLevel !== null) {
        $st = $pdo->prepare('SELECT level_id FROM pm_checklist_includes WHERE checklist_id = ?');
        $st->execute([$checklistId]);
        $ticked = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $std = $ticked !== [] ? wcc_pm_standards($pdo, $equipId) : [];
        $get = $pdo->prepare('SELECT checklist_id, title, parts_list, safety_note FROM pm_checklists WHERE checklist_id = ?');
        foreach (wcc_pm_levels_below($levels, $clLevel) as $lid) {
            if (!in_array($lid, $ticked, true) || $lid === $levelId) { continue; }
            if (!isset($std[$lid])) { $out['missing'][] = $levels[$lid]['name']; continue; }
            $get->execute([$std[$lid]['checklist_id']]);
            $c = $get->fetch(PDO::FETCH_ASSOC);
            if ($c) { $use[] = ['level' => $lid, 'cl' => $c, 'scope' => $std[$lid]['scope'], 'own' => false]; }
        }
    }
    if ($own !== null || $levelId !== null) { $use[] = ['level' => $levelId, 'cl' => $own, 'scope' => '', 'own' => true]; }

    $grouped = count(array_filter($use, static fn(array $u): bool => $u['cl'] !== null)) > 1;
    $seen = [];
    $parts = [];
    $anyParts = false;
    $notes = [];
    foreach ($use as $u) {
        $lid = $u['level'];
        $name = $lid !== null && isset($levels[$lid]) ? $levels[$lid]['name'] : '';
        $n = 0;
        if ($u['cl'] !== null) {
            foreach (wcc_checklist_tasks($pdo, (int)$u['cl']['checklist_id']) as $t) {
                if ($grouped) {
                    /* within one checklist a repeated action stays: somebody listed it twice on purpose */
                    $k = wcc_pm_task_key($t);
                    if (isset($seen[$k]) && $seen[$k] !== $lid) { $out['twice']++; continue; }
                    $seen[$k] = $lid;
                    $t += ['level_id' => $lid, 'level_name' => $name !== '' ? $name : (string)$u['cl']['title']];
                }
                $out['tasks'][] = $t;
                $n++;
            }
            foreach (wcc_parts_list_decode($u['cl']['parts_list']) as $p) {
                $parts[$p['part_id']] = ($parts[$p['part_id']] ?? 0) + $p['qty'];
                $anyParts = true;
            }
            $note = trim((string)$u['cl']['safety_note']);
            if ($note !== '') { $notes[$note] = true; }
        }
        if ($lid !== null) {
            $out['levels'][] = ['level_id' => $lid, 'name' => $name, 'checklist_id' => $u['cl'] !== null ? (int)$u['cl']['checklist_id'] : null,
                                'title' => (string)($u['cl']['title'] ?? ''), 'scope' => $u['scope'], 'own' => $u['own'], 'tasks' => $n];
        }
    }
    if ($anyParts) {
        foreach (wcc_parts_list_decode($partsJson) as $p) { $parts[$p['part_id']] = ($parts[$p['part_id']] ?? 0) + $p['qty']; }
        ksort($parts);
        $out['parts_json'] = wcc_parts_list_encode(array_map(static fn(int $id, int $q): array => ['part_id' => $id, 'qty' => $q], array_keys($parts), $parts));
    }
    $out['minutes'] = wcc_wo_expected_mins($out['tasks']);
    $out['tasks_json'] = $out['tasks'] === [] ? null : wcc_wo_tasks_json($out['tasks']);
    $out['safety_note'] = $notes === [] ? null : implode("\n\n", array_keys($notes));
    return $out;
}

/** Every tick and standard, for wcc_pm_holds() and wcc_pm_standard_of(). @return array<string,array<int|string,mixed>> */
function wcc_pm_holds_cache(PDO $pdo): array
{
    $c = ['tick' => [], 'std' => [], 'made' => []];
    foreach ($pdo->query('SELECT checklist_id, level_id FROM pm_checklist_includes ORDER BY level_id') as $r) { $c['tick'][(int)$r['checklist_id']][] = (int)$r['level_id']; }
    foreach ($pdo->query('SELECT scope, target_key, level_id, checklist_id FROM pm_checklist_standards') as $r) { $c['std'][$r['scope'] . '|' . $r['target_key']][(int)$r['level_id']] = (int)$r['checklist_id']; }
    return $c;
}

/** The closest checklist of a level for a machine, or 0; the order of wcc_pm_standards(). @param array<string,mixed> $m equip_id, equipment_type, category_id */
function wcc_pm_standard_of(array $c, array $m, int $levelId): int
{
    $type = wcc_pm_type_key((string)$m['equipment_type']);
    return $c['std']['machine|' . (int)$m['equip_id']][$levelId] ?? ($type !== '' ? $c['std']['type|' . $type][$levelId] ?? null : null) ?? $c['std']['category|' . (int)$m['category_id']][$levelId] ?? 0;
}

/**
 * wcc_pm_compose() for many machines at once (OP-105): machines whose ticked levels bring in the same checklists share one answer.
 * $m: equip_id, equipment_type, category_id. $c: the caller's cache, empty at first.
 * @return array{levels:list<int>, tasks:list<array<string,mixed>>, minutes:int} levels = the lower levels it also does
 */
function wcc_pm_holds(PDO $pdo, array &$c, array $m, ?int $checklistId, ?int $levelId): array
{
    if ($checklistId === null) { return ['levels' => [], 'tasks' => [], 'minutes' => 0]; }
    $c = $c === [] ? wcc_pm_holds_cache($pdo) : $c;
    $sig = $checklistId . '|' . $levelId;
    foreach ($c['tick'][$checklistId] ?? [] as $lid) { $sig .= '|' . wcc_pm_standard_of($c, $m, $lid); }
    if (!isset($c['made'][$sig])) {
        $o = wcc_pm_compose($pdo, (int)$m['equip_id'], $checklistId, $levelId);
        $c['made'][$sig] = ['levels' => array_column(array_filter($o['levels'], static fn(array $l): bool => !$l['own']), 'level_id'), 'tasks' => $o['tasks'], 'minutes' => $o['minutes']];
    }
    return $c['made'][$sig];
}

/** The levels a new order holds. A lower level counts only when a checklist with tasks came in for it. */
function wcc_wo_levels_write(PDO $pdo, int $woId, array $compose): void
{
    $st = $pdo->prepare('INSERT INTO work_order_levels (wo_id, level_id, level_name, checklist_id, is_own) VALUES (?, ?, ?, ?, ?)');
    foreach ($compose['levels'] as $l) {
        if ($l['name'] === '' || (!$l['own'] && $l['checklist_id'] === null)) { continue; }
        $st->execute([$woId, $l['level_id'], $l['name'], $l['checklist_id'], $l['own'] ? 1 : 0]);
    }
}

/** @return list<array{level_id:int, name:string, own:bool}> the order's levels, as they were called then */
function wcc_wo_levels(PDO $pdo, int $woId): array
{
    $st = $pdo->prepare('SELECT l.level_id, l.level_name, l.is_own FROM work_order_levels l LEFT JOIN maintenance_levels m ON m.id = l.level_id
                          WHERE l.wo_id = ? ORDER BY l.is_own, m.sort_order, l.level_id');
    $st->execute([$woId]);
    return array_map(static fn(array $r): array => ['level_id' => (int)$r['level_id'], 'name' => (string)$r['level_name'], 'own' => (int)$r['is_own'] === 1],
        $st->fetchAll(PDO::FETCH_ASSOC));
}

/** The parts of an order in words. @return list<array{part_id:int, name:string, qty:int}> */
function wcc_pm_parts_named(PDO $pdo, ?string $partsJson): array
{
    $list = wcc_parts_list_decode($partsJson);
    if ($list === []) { return []; }
    $st = $pdo->prepare('SELECT part_id, part_name, internal_code FROM inventory_parts WHERE part_id IN (' . implode(',', array_fill(0, count($list), '?')) . ')');
    $st->execute(array_column($list, 'part_id'));
    $names = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $names[(int)$p['part_id']] = trim($p['part_name'] . ((string)$p['internal_code'] !== '' ? ' (' . $p['internal_code'] . ')' : ''));
    }
    $out = [];
    foreach ($list as $p) {
        if (isset($names[$p['part_id']])) { $out[] = ['part_id' => $p['part_id'], 'name' => $names[$p['part_id']], 'qty' => $p['qty']]; }
    }
    return $out;
}

/* ================================================================================ checklists */

/** What the checklist list and form show beside the tasks. @return array{includes:array<int,list<int>>, standards:array<int,list<array{scope:string, target:string, name:string}>>} */
function wcc_pm_checklist_extras(PDO $pdo): array
{
    $inc = [];
    foreach ($pdo->query('SELECT checklist_id, level_id FROM pm_checklist_includes') as $r) { $inc[(int)$r['checklist_id']][] = (int)$r['level_id']; }
    $std = [];
    foreach ($pdo->query("SELECT s.checklist_id, s.scope, s.equipment_id, s.equipment_type, s.category_id, e.equip_name, c.name AS category_name
                            FROM pm_checklist_standards s LEFT JOIN equipment e ON e.equip_id = s.equipment_id
                            LEFT JOIN equipment_categories c ON c.category_id = s.category_id
                           ORDER BY FIELD(s.scope, 'machine', 'type', 'category'), s.standard_id") as $r) {
        $std[(int)$r['checklist_id']][] = match ((string)$r['scope']) {
            'machine' => ['scope' => 'machine', 'target' => (string)$r['equipment_id'], 'name' => (string)$r['equip_name']],
            'type' => ['scope' => 'type', 'target' => (string)$r['equipment_type'], 'name' => (string)$r['equipment_type']],
            default => ['scope' => 'category', 'target' => (string)$r['category_id'], 'name' => (string)$r['category_name']],
        };
    }
    return ['includes' => $inc, 'standards' => $std];
}

/**
 * Save a checklist: its tasks, "also do level", standards, default parts and safety note, all or nothing.
 * Fields: checklist_id (0 = new), title, description, level_id, action_ids[], expected_time_mins[], include_levels[],
 * std_scope[] / std_target[], part_ids[] / part_qtys[], safety_note.
 * @param array<string,mixed> $in
 * @return array{ok:bool, message:string, checklist_id:int}
 */
function wcc_pm_checklist_save(PDO $pdo, array $in): array
{
    $no = static fn(string $m): array => ['ok' => false, 'message' => $m, 'checklist_id' => 0];
    $text = static fn(string $k): string => is_string($in[$k] ?? null) ? trim((string)$in[$k]) : '';
    $list = static fn(string $k): array => is_array($in[$k] ?? null) ? array_values(array_map(static fn($v): string => is_scalar($v) ? trim((string)$v) : '', $in[$k])) : [];
    $id = (int)$text('checklist_id');
    $title = $text('title');
    $note = str_replace("\r\n", "\n", $text('safety_note'));
    if ($title === '' || mb_strlen($title, 'UTF-8') > 255) { return $no(__('pm_levels.err_title')); }
    if (mb_strlen($note, 'UTF-8') > WCC_PM_NOTE_MAX) { return $no(__('pm_levels.err_note', ['n' => WCC_PM_NOTE_MAX])); }
    $levels = wcc_pm_levels($pdo);
    $level = $text('level_id') !== '' ? (int)$text('level_id') : null;
    if ($level !== null && !isset($levels[$level])) { return $no(__('pm_setup.err.bad_level')); }
    $below = $level !== null ? wcc_pm_levels_below($levels, $level) : [];
    $includes = array_values(array_intersect($below, array_map('intval', $list('include_levels'))));

    $tasks = [];
    $mins = $list('expected_time_mins');
    foreach ($list('action_ids') as $i => $a) {
        if (!ctype_digit($a) || (int)$a < 1) { return $no(__('pm_levels.err_action')); }
        $tasks[] = [(int)$a, min(WCC_WO_TIME_MINS_MAX, max(0, (int)($mins[$i] ?? 0)))];
    }
    $known = static function (string $sql, array $ids) use ($pdo): bool {
        $ids = array_values(array_unique($ids));
        if ($ids === []) { return true; }
        $st = $pdo->prepare($sql . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        return (int)$st->fetchColumn() === count($ids);
    };
    if (!$known('SELECT COUNT(*) FROM pm_action_codes WHERE action_id', array_column($tasks, 0))) { return $no(__('pm_levels.err_action')); }

    $parts = [];
    $qtys = $list('part_qtys');
    foreach ($list('part_ids') as $i => $p) {
        if ($p === '') { continue; }
        $q = $qtys[$i] ?? '';
        if (!ctype_digit($p) || !ctype_digit($q) || (int)$q < 1 || (int)$q > WCC_PM_PART_QTY_MAX) { return $no(__('pm_levels.err_parts')); }
        $parts[(int)$p] = ($parts[(int)$p] ?? 0) + (int)$q;
    }
    if (!$known('SELECT COUNT(*) FROM inventory_parts WHERE part_id', array_keys($parts))) { return $no(__('pm_levels.err_parts')); }
    $partsJson = $parts === [] ? null : wcc_parts_list_encode(array_map(static fn(int $k, int $q): array => ['part_id' => $k, 'qty' => $q], array_keys($parts), $parts));

    $std = [];
    $targets = $list('std_target');
    foreach ($list('std_scope') as $i => $scope) {
        $target = $targets[$i] ?? '';
        if ($scope === '' || $target === '') { continue; }
        $row = ['scope' => $scope, 'equipment_id' => null, 'equipment_type' => null, 'category_id' => null, 'key' => $target];
        if ($scope === 'machine' && ctype_digit($target) && $known('SELECT COUNT(*) FROM equipment WHERE deleted_at IS NULL AND equip_id', [(int)$target])) {
            $row['equipment_id'] = (int)$target;
        } elseif ($scope === 'category' && ctype_digit($target) && $known('SELECT COUNT(*) FROM equipment_categories WHERE category_id', [(int)$target])) {
            $row['category_id'] = (int)$target;
        } elseif ($scope === 'type' && mb_strlen($target, 'UTF-8') <= 100) {
            $row['equipment_type'] = $target;
            $row['key'] = wcc_pm_type_key($target);
        } else {
            return $no(__('pm_levels.err_standard'));
        }
        $std[$scope . '|' . $row['key']] = $row;
    }
    if ($std !== [] && $level === null) { return $no(__('pm_levels.err_standard_level')); }

    try {
        return wcc_pm_tx($pdo, static function () use ($pdo, $id, $title, $text, $level, $note, $partsJson, $tasks, $includes, $std, $no, $levels): array {
            $was = null;
            if ($id > 0) {
                $st = $pdo->prepare('SELECT title, description, level_id, parts_list, safety_note FROM pm_checklists WHERE checklist_id = ? FOR UPDATE');
                $st->execute([$id]);
                $was = $st->fetch(PDO::FETCH_ASSOC);
                if (!$was) { return $no(__('pm_levels.err_checklist_gone')); }
                $was = wcc_pm_checklist_state($pdo, $id);
            }
            foreach ($std as $s) {
                $st = $pdo->prepare('SELECT c.title FROM pm_checklist_standards s JOIN pm_checklists c ON c.checklist_id = s.checklist_id
                                      WHERE s.scope = ? AND s.target_key = ? AND s.level_id = ? AND s.checklist_id <> ? FOR UPDATE');
                $st->execute([$s['scope'], $s['key'], $level, $id]);
                $other = $st->fetchColumn();
                if ($other !== false) {
                    return $no(__('pm_levels.err_standard_taken', ['name' => (string)$other, 'level' => $levels[(int)$level]['name'], 'target' => wcc_pm_standard_target($pdo, $s)]));
                }
            }
            $new = $id;
            if ($id > 0) {
                $pdo->prepare('UPDATE pm_checklists SET title = ?, description = ?, level_id = ?, parts_list = ?, safety_note = ? WHERE checklist_id = ?')
                    ->execute([$title, $text('description'), $level, $partsJson, $note !== '' ? $note : null, $id]);
                foreach (['pm_checklist_items', 'pm_checklist_includes', 'pm_checklist_standards'] as $t) {
                    $pdo->prepare("DELETE FROM $t WHERE checklist_id = ?")->execute([$id]);
                }
            } else {
                $pdo->prepare('INSERT INTO pm_checklists (title, description, level_id, parts_list, safety_note) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$title, $text('description'), $level, $partsJson, $note !== '' ? $note : null]);
                $new = (int)$pdo->lastInsertId();
            }
            $st = $pdo->prepare("INSERT INTO pm_checklist_items (checklist_id, action_id, task_desc, expected_time_mins) VALUES (?, ?, 'Auto linked action', ?)");
            foreach ($tasks as [$a, $m]) { $st->execute([$new, $a, $m]); }
            $st = $pdo->prepare('INSERT INTO pm_checklist_includes (checklist_id, level_id) VALUES (?, ?)');
            foreach ($includes as $l) { $st->execute([$new, $l]); }
            $st = $pdo->prepare('INSERT INTO pm_checklist_standards (checklist_id, level_id, scope, equipment_id, equipment_type, category_id, target_key) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($std as $s) { $st->execute([$new, $level, $s['scope'], $s['equipment_id'], $s['equipment_type'], $s['category_id'], $s['key']]); }
            $now = wcc_pm_checklist_state($pdo, $new);
            if ($was === null) {
                wcc_audit_log('pm_checklist.create', 'pm_checklists', (string)$new, null, $now, 'PM setup, step 3');
            } elseif ($was !== $now) {
                $changed = array_filter($now, static fn($v, string $k): bool => $was[$k] !== $v, ARRAY_FILTER_USE_BOTH);
                wcc_audit_log('pm_checklist.update', 'pm_checklists', (string)$new, array_intersect_key($was, $changed), $changed, 'PM setup, step 3');
            }
            return ['ok' => true, 'message' => '', 'checklist_id' => $new];
        });
    } catch (PDOException $e) {
        error_log('[WCC pm_levels] checklist save: ' . $e->getMessage());
        return $no(__('pm_levels.err_failed'));
    }
}

/** A checklist as the audit trail records it. @return array<string,mixed> */
function wcc_pm_checklist_state(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT title, description, level_id, parts_list, safety_note FROM pm_checklists WHERE checklist_id = ?');
    $st->execute([$id]);
    $c = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $col = static function (string $sql) use ($pdo, $id): array {
        $st = $pdo->prepare($sql);
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    };
    return ['title' => (string)($c['title'] ?? ''), 'description' => (string)($c['description'] ?? ''), 'level_id' => isset($c['level_id']) ? (int)$c['level_id'] : null,
            'parts' => (string)($c['parts_list'] ?? ''), 'safety_note' => (string)($c['safety_note'] ?? ''),
            'tasks' => $col("SELECT CONCAT(COALESCE(action_id, 0), ':', expected_time_mins) FROM pm_checklist_items WHERE checklist_id = ? ORDER BY item_id"),
            'also_levels' => $col('SELECT level_id FROM pm_checklist_includes WHERE checklist_id = ? ORDER BY level_id'),
            'standard_for' => $col("SELECT CONCAT(scope, ':', target_key) FROM pm_checklist_standards WHERE checklist_id = ? ORDER BY scope, target_key")];
}

/** @param array<string,mixed> $s a row of wcc_pm_checklist_save()'s standards */
function wcc_pm_standard_target(PDO $pdo, array $s): string
{
    if ($s['equipment_type'] !== null) { return (string)$s['equipment_type']; }
    $st = $pdo->prepare($s['equipment_id'] !== null ? 'SELECT equip_name FROM equipment WHERE equip_id = ?' : 'SELECT name FROM equipment_categories WHERE category_id = ?');
    $st->execute([$s['equipment_id'] ?? $s['category_id']]);
    return (string)$st->fetchColumn();
}

/**
 * The standards of a merged category go to the other one; where that has its own for a level, its own stays.
 * Inside wcc_eqcat_merge()'s transaction, before the row goes. @return int how many did not move
 */
function wcc_pm_standards_merge(PDO $pdo, int $fromCategory, int $toCategory): int
{
    $pdo->prepare("UPDATE IGNORE pm_checklist_standards SET category_id = ?, target_key = ? WHERE scope = 'category' AND category_id = ?")
        ->execute([$toCategory, (string)$toCategory, $fromCategory]);
    $st = $pdo->prepare("DELETE FROM pm_checklist_standards WHERE scope = 'category' AND category_id = ?");
    $st->execute([$fromCategory]);
    return $st->rowCount();
}
