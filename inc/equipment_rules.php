<?php
/**
 * Equipment: the rules one change follows, whether it comes from the vault's form, its batch bar (DR-01) or an undo.
 * Every change writes one audit row (DR-01: "single edits too"), named equipment.update / .retire / .restore.
 *
 *   wcc_equipment_batch_config($pdo)                   the vault bar's config for inc/batch_bar.php
 *   wcc_equipment_load($pdo, $ids)                     live machines by id
 *   wcc_equipment_matching($pdo, $filter)              every live machine the vault's filters match
 *   wcc_equipment_set_field($pdo, $id, $f, $v, $how)   change one field of one machine, audited; null = done
 *   wcc_equipment_retire($pdo, $id, $how, $ack)        retire one machine (the vault's delete), audited; frees its slot
 *   wcc_equipment_restore($pdo, $id, $old, $how)       undo a retire; takes a slot by the rule again
 *   wcc_equipment_slot_warning($pdo, $ids, $lineId)    the warning a line change needs acknowledged, or null
 *   wcc_equipment_retire_warning($pdo, $ids)           the warning a retire needs acknowledged, or null
 *
 * A machine's slot follows its line (DR-06): every change of line, retire and restore goes through
 * inc/line_slots.php wcc_slot_sync_machine, in the same transaction as the change.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/pagination.php';
require_once __DIR__ . '/line_slots.php';
require_once __DIR__ . '/equipment_status.php';
require_once __DIR__ . '/equipment_export.php';
require_once __DIR__ . '/equipment_categories.php';

/** The columns a batch may change, and how (DR-01: a curated safe list - never names, UUIDs, serials or codes). */
function wcc_equipment_batch_fields(PDO $pdo): array
{
    $lines = [];
    foreach ($pdo->query("SELECT l.line_id, l.name, w.name AS ws FROM production_lines l LEFT JOIN workshops w ON w.workshop_id = l.workshop_id ORDER BY w.display_order, l.name") as $l) {
        $lines[(string)$l['line_id']] = trim(($l['ws'] ? $l['ws'] . ' · ' : '') . $l['name']);
    }
    return [
        /* OP-109: picked from the list, never typed */
        'category'        => ['label' => __('eam.vault_equipment.category'), 'kind' => 'choice', 'options' => wcc_eqcat_offered($pdo), 'search' => true],
        'line_id'         => ['label' => __('batch.eq.line'), 'kind' => 'choice', 'options' => array_map('strval', array_keys($lines)), 'labels' => $lines,
                              'ack' => static fn(PDO $p, array $ids, string $v): ?string => wcc_equipment_slot_warning($p, $ids, (int)$v)],
        'criticality'     => ['label' => __('eam.vault_equipment.criticality'), 'kind' => 'choice', 'options' => ['A', 'B', 'C'], 'sensitive' => true,
                              'labels' => ['A' => __('eam.vault_equipment.class_badge', ['c' => 'A']), 'B' => __('eam.vault_equipment.class_badge', ['c' => 'B']), 'C' => __('eam.vault_equipment.class_badge', ['c' => 'C'])]],
        'is_active'       => ['label' => __('batch.eq.active'), 'kind' => 'bool', 'sensitive' => true],
        'oem_brand'       => ['label' => __('eam.vault_equipment.oem_brand'), 'kind' => 'text', 'max_len' => 100],
        'oem_model'       => ['label' => __('eam.vault_equipment.oem_model'), 'kind' => 'text', 'max_len' => 100],
        'building_nr'     => ['label' => __('batch.eq.building'), 'kind' => 'text', 'max_len' => 50],
        'lifecycle_years' => ['label' => __('batch.eq.lifecycle'), 'kind' => 'int', 'min' => 1, 'max' => 100],
        'base_voltage'    => ['label' => __('batch.eq.voltage'), 'kind' => 'text', 'max_len' => 50],
        'base_pressure'   => ['label' => __('batch.eq.pressure'), 'kind' => 'text', 'max_len' => 50],
    ];
}

/** @return array<string,mixed> the vault bar's config for inc/batch_bar.php */
function wcc_equipment_batch_config(PDO $pdo): array
{
    return [
        'page'     => 'equipment',
        'label'    => static fn(array $r): string => (string)($r['equip_name'] ?? ('#' . ($r['equip_id'] ?? ''))),
        'load'     => 'wcc_equipment_load',
        'matching' => 'wcc_equipment_matching',
        'fields'   => wcc_equipment_batch_fields($pdo),
        'write'    => 'wcc_equipment_set_field',
        'retire'   => 'wcc_equipment_retire',
        'restore'  => 'wcc_equipment_restore',
        /* DR-06: a retire frees the slot - acknowledged first (A17); an undo of a line change goes back to the exact
           slot the machine left, when it is still free (d8) */
        'retire_ack' => 'wcc_equipment_retire_warning',
        'memo'     => static fn(PDO $p, int $id, string $field): array
                          => $field === 'line_id' && ($s = wcc_slot_of($p, $id)) ? ['slot_id' => (int)$s['slot_id']] : [],
    ];
}

/**
 * @param list<int> $ids
 * @return array<int,array<string,mixed>>
 */
function wcc_equipment_load(PDO $pdo, array $ids): array
{
    if ($ids === []) { return []; }
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $pdo->prepare('SELECT * FROM equipment WHERE deleted_at IS NULL AND equip_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(int)$r['equip_id']] = $r; }
    }
    return $out;
}

/**
 * Every live machine the vault's filters match: the search box (the same columns as the list) and the workshop, line
 * and category filters (by name, as the list's filter menus hold them).
 * @param array<string,mixed> $filter  q, workshops[], lines[], categories[]
 * @return list<int>
 */
function wcc_equipment_matching(PDO $pdo, array $filter): array
{
    $q = is_string($filter['q'] ?? null) ? trim((string)$filter['q']) : '';
    [$searchSql, $bind] = wcc_search_clause($q, wcc_equipment_search_columns());
    $where = ['e.deleted_at IS NULL'];
    if ($searchSql) { $where[] = $searchSql; }
    foreach (['workshops' => 'w.name', 'lines' => 'l.name', 'categories' => 'e.category'] as $k => $col) {
        $vals = array_values(array_filter(array_map(static fn($v) => is_scalar($v) ? (string)$v : '', (array)($filter[$k] ?? [])), static fn($v) => $v !== ''));
        if ($vals !== []) {
            /* a category by its exact spelling, as the list filters: two look-alikes are two categories (OP-109) */
            $where[] = $k === 'categories' ? 'BINARY e.category IN (' . implode(',', array_fill(0, count($vals), 'BINARY ?')) . ')'
                                           : $col . ' IN (' . implode(',', array_fill(0, count($vals), '?')) . ')';
            array_push($bind, ...$vals);
        }
    }
    $st = $pdo->prepare('SELECT e.equip_id FROM equipment e LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
                         LEFT JOIN production_lines l ON e.line_id = l.line_id WHERE ' . implode(' AND ', $where) . ' ORDER BY e.equip_id');
    $st->execute($bind);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The warning a move to another line needs acknowledged (DR-01: "free its old slot + warn with acknowledge"), or null
 * when none of the machines sits in a slot of another line.
 * @param list<int> $ids
 */
function wcc_equipment_slot_warning(PDO $pdo, array $ids, int $lineId): ?string
{
    return wcc_slot_warning($pdo, $ids, $lineId);
}

/**
 * The warning a retire needs acknowledged: the machines that hold a line slot, which the retire frees (A17, David: "Yes,
 * free it"), and the open work orders of their PM schedules, which stay open (DR-07: "warn, don't refuse"). Null when
 * neither applies.
 * @param list<int> $ids
 */
function wcc_equipment_retire_warning(PDO $pdo, array $ids): ?string
{
    require_once __DIR__ . '/pm_setup.php';
    $parts = [];
    $slot = wcc_slot_warning($pdo, $ids, null);
    if ($slot !== null) { $parts[] = $slot; }
    $open = array_merge([], ...array_values(wcc_pm_open_work_for_machines($pdo, $ids)));
    if ($open !== []) { $parts[] = __n('pm.open_work.retire', count($open), ['n' => count($open), 'list' => wcc_pm_open_work_list($open)]); }
    return $parts === [] ? null : implode(' ', $parts);
}

/**
 * Change one field of one live machine. Null when done; otherwise why it was not (the batch names it and goes on).
 * The line carries its workshop and both names with it; the machine leaves any slot on another line and takes one on
 * its new line (DR-06). $memo: what the batch kept when it changed it - an undo goes back to that exact slot when free.
 * @param array<string,mixed> $memo
 */
function wcc_equipment_set_field(PDO $pdo, int $id, string $field, ?string $value, string $how = '', array $memo = []): ?string
{
    $allowed = ['category', 'line_id', 'criticality', 'is_active', 'oem_brand', 'oem_model', 'building_nr', 'lifecycle_years', 'base_voltage', 'base_pressure'];
    if (!in_array($field, $allowed, true)) { return __('batch.why.not_editable'); }
    $st = $pdo->prepare('SELECT * FROM equipment WHERE equip_id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if (!$before) { return __('batch.why.gone'); }

    $set = [$field => $value];
    if ($field === 'line_id') {
        if ($value === null || $value === '') {
            $set = ['line_id' => null, 'line_name' => null];
        } else {
            $l = $pdo->prepare('SELECT l.line_id, l.name, l.workshop_id, w.name AS ws FROM production_lines l LEFT JOIN workshops w ON w.workshop_id = l.workshop_id WHERE l.line_id = ?');
            $l->execute([(int)$value]);
            $line = $l->fetch(PDO::FETCH_ASSOC);
            if (!$line) { return __('batch.why.no_line'); }
            $set = ['line_id' => (int)$line['line_id'], 'line_name' => $line['name'], 'workshop_id' => $line['workshop_id'] !== null ? (int)$line['workshop_id'] : null, 'workshop_name' => $line['ws']];
        }
    }
    $cols = array_keys($set);
    $pdo->beginTransaction();
    try {
        /* OP-109: still in the list; an undo may put a retired one back, the machine had it */
        if ($field === 'category' && !wcc_eqcat_hold($pdo, $value, str_contains($how, 'undo')) && !str_contains($how, 'undo')) {
            $pdo->rollBack();
            return wcc_eqcat_input_text('unknown', (string)$value);
        }
        $pdo->prepare('UPDATE equipment SET ' . implode(', ', array_map(static fn($c) => "$c = ?", $cols)) . ' WHERE equip_id = ?')
            ->execute([...array_values($set), $id]);
        if ($field === 'is_active') { wcc_equipment_status_note($pdo, $id, 'batch'); }   /* OP-98 A: the batch bar and its undo */
        if ($field === 'line_id') {
            /* its slot follows the line - its cycles follow the slot (inc/pm_cycles.php) */
            wcc_slot_sync_machine($pdo, $id, ' (equipment vault' . $how . ')', null, isset($memo['slot_id']) ? (int)$memo['slot_id'] : null);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC equipment] set ' . $field . ' failed: ' . $e->getMessage());
        return __('batch.why.failed');
    }
    $old = array_intersect_key($before, $set);
    wcc_audit_log('equipment.update', 'equipment', (string)$id, $old, $set, 'Equipment vault' . $how);
    return null;
}

/**
 * Retire one live machine - the vault's delete (soft): it leaves the lists and stops being active, and frees its line
 * slot (A17) - $ack is the warning the person acknowledged, logged on the slot. Audited. The vault, the batch bar and
 * REST v1 retire through here.
 */
function wcc_equipment_retire(PDO $pdo, int $id, string $how = '', ?string $ack = null): ?string
{
    $own = !$pdo->inTransaction();
    try {
        if ($own) { $pdo->beginTransaction(); }
        $st = $pdo->prepare('SELECT equip_name, is_active FROM equipment WHERE equip_id = ? AND deleted_at IS NULL FOR UPDATE');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            if ($own) { $pdo->rollBack(); }
            return __('batch.why.gone');
        }
        $pdo->prepare('UPDATE equipment SET deleted_at = NOW(), is_active = 0 WHERE equip_id = ? AND deleted_at IS NULL')->execute([$id]);
        wcc_equipment_status_note($pdo, $id, 'retire');   /* OP-98 A */
        $freed = wcc_slot_sync_machine($pdo, $id, ' (equipment vault' . $how . ')', $ack)['freed'];
        /* the acknowledged warning goes with the retire too - also when no slot was freed (open PM work, DR-07) */
        wcc_audit_log('equipment.retire', 'equipment', (string)$id, ['equip_name' => $row['equip_name'], 'is_active' => (int)$row['is_active']],
            ['retired' => true] + ($freed !== null ? ['slot_freed' => $freed['slot_id']] : []),
            'Equipment vault' . $how . ($ack !== null && $ack !== '' ? ' - acknowledged: ' . $ack : ''));
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC equipment] retire ' . $id . ' failed: ' . $e->getMessage());
        return __('batch.why.failed');
    }
    return null;
}

/**
 * Undo a retire: back in the lists with the active flag it had, and in a slot on its line by the normal rule (d6:
 * "Normal rule again" - its old slot may hold another machine by now). Only while it is still retired.
 */
function wcc_equipment_restore(PDO $pdo, int $id, array $old, string $how = ''): ?string
{
    $own = !$pdo->inTransaction();
    try {
        if ($own) { $pdo->beginTransaction(); }
        $st = $pdo->prepare('UPDATE equipment SET deleted_at = NULL, is_active = ? WHERE equip_id = ? AND deleted_at IS NOT NULL');
        $st->execute([(int)($old['is_active'] ?? 0), $id]);
        if ($st->rowCount() < 1) {
            if ($own) { $pdo->rollBack(); }
            return __('batch.why.changed_since');
        }
        wcc_equipment_status_note($pdo, $id, 'restore');   /* OP-98 A */
        $taken = wcc_slot_sync_machine($pdo, $id, ' (equipment vault' . $how . ')')['taken'];
        wcc_audit_log('equipment.restore', 'equipment', (string)$id, ['retired' => true],
            ['is_active' => (int)($old['is_active'] ?? 0)] + ($taken !== null ? ['slot_taken' => $taken['slot_id']] : []), 'Equipment vault' . $how);
        if ($own) { $pdo->commit(); }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('[WCC equipment] restore ' . $id . ' failed: ' . $e->getMessage());
        return __('batch.why.failed');
    }
    return null;
}
