<?php
/**
 * Toolings: the rules one change follows, whether it comes from the tooling vault's form, its batch bar (DR-01) or an
 * undo. Every change writes one audit row: tooling.update / .retire / .restore.
 *
 *   wcc_tooling_batch_config($pdo)                  the bar's config for inc/batch_bar.php
 *   wcc_tooling_load($pdo, $ids)                    live toolings by id
 *   wcc_tooling_matching($pdo, $filter)             every live tooling the search matches
 *   wcc_tooling_set_field($pdo, $id, $f, $v, $how)  change one field of one tooling, audited; null = done
 *   wcc_tooling_retire($pdo, $id, $how)             retire one tooling (the vault's Retire), audited
 *   wcc_tooling_restore($pdo, $id, $old, $how)      bring a retired tooling back, audited
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/pagination.php';
require_once __DIR__ . '/vault_saves.php';   /* wcc_tooling_categories_in_use, WCC_TOOLING_CATEGORY_MAX */

/** The statuses a batch may set: every one but Retired, which is the Retire action. */
const WCC_TOOLING_BATCH_STATUSES = ['Available', 'In Use', 'Maintenance', 'Calibration Due'];
const WCC_TOOLING_CONDITIONS = ['New', 'Good', 'Fair', 'Poor'];

/** The columns a batch may change (DR-01: a curated safe list - never the code, name, barcode, asset tag or serial). */
function wcc_tooling_batch_fields(PDO $pdo): array
{
    $status = [];
    foreach (WCC_TOOLING_BATCH_STATUSES as $s) { $status[$s] = __enum('tooling.status', $s); }
    $cond = [];
    foreach (WCC_TOOLING_CONDITIONS as $c) { $cond[$c] = __enum('tooling.condition', $c); }
    return [
        'category'         => ['label' => __('eam.setup_vault_toolings.category'), 'kind' => 'choice_new',
                               'options' => array_map('strval', wcc_tooling_categories_in_use($pdo)), 'max_len' => WCC_TOOLING_CATEGORY_MAX],
        'status'           => ['label' => __('eam.setup_vault_toolings.status'), 'kind' => 'choice', 'options' => WCC_TOOLING_BATCH_STATUSES, 'labels' => $status, 'sensitive' => true],
        'condition_rating' => ['label' => __('eam.setup_vault_toolings.condition'), 'kind' => 'choice', 'options' => WCC_TOOLING_CONDITIONS, 'labels' => $cond],
        'is_active'        => ['label' => __('eam.setup_vault_toolings.active'), 'kind' => 'bool', 'sensitive' => true],
        'location'         => ['label' => __('batch.tl.location'), 'kind' => 'text', 'max_len' => 150],
        'owner_dept'       => ['label' => __('batch.tl.owner'), 'kind' => 'text', 'max_len' => 100],
        'tooling_type'     => ['label' => __('batch.tl.type'), 'kind' => 'text', 'max_len' => 80],
        'oem_brand'        => ['label' => __('batch.tl.brand'), 'kind' => 'text', 'max_len' => 100],
        'oem_model'        => ['label' => __('batch.tl.model'), 'kind' => 'text', 'max_len' => 100],
    ];
}

/** @return array<string,mixed> */
function wcc_tooling_batch_config(PDO $pdo): array
{
    return [
        'page'     => 'toolings',
        'label'    => static fn(array $r): string => (string)($r['tooling_name'] ?? ('#' . ($r['tooling_id'] ?? ''))),
        'load'     => 'wcc_tooling_load',
        'matching' => 'wcc_tooling_matching',
        'fields'   => wcc_tooling_batch_fields($pdo),
        'write'    => 'wcc_tooling_set_field',
        'retire'   => 'wcc_tooling_retire',
        'restore'  => 'wcc_tooling_restore',
    ];
}

/**
 * @param list<int> $ids
 * @return array<int,array<string,mixed>>
 */
function wcc_tooling_load(PDO $pdo, array $ids): array
{
    if ($ids === []) { return []; }
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $pdo->prepare('SELECT * FROM toolings WHERE deleted_at IS NULL AND tooling_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(int)$r['tooling_id']] = $r; }
    }
    return $out;
}

/**
 * Every live tooling the vault's search matches (the same columns as the list).
 * @param array<string,mixed> $filter  q
 * @return list<int>
 */
function wcc_tooling_matching(PDO $pdo, array $filter): array
{
    $q = is_string($filter['q'] ?? null) ? trim((string)$filter['q']) : '';
    [$searchSql, $bind] = wcc_search_clause($q, ['t.tooling_code', 't.tooling_name', 't.category', 't.tooling_type',
        't.barcode', 't.asset_tag', 't.serial_number', 't.status', 't.location', 'e.equip_name']);
    $st = $pdo->prepare('SELECT t.tooling_id FROM toolings t LEFT JOIN equipment e ON e.equip_id = t.linked_equip_id
                         WHERE t.deleted_at IS NULL' . ($searchSql ? ' AND ' . $searchSql : '') . ' ORDER BY t.tooling_id');
    $st->execute($bind);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Change one field of one live tooling. Null when done; otherwise why it was not. */
function wcc_tooling_set_field(PDO $pdo, int $id, string $field, ?string $value, string $how = ''): ?string
{
    $allowed = ['category', 'status', 'condition_rating', 'is_active', 'location', 'owner_dept', 'tooling_type', 'oem_brand', 'oem_model'];
    if (!in_array($field, $allowed, true)) { return __('batch.why.not_editable'); }
    $st = $pdo->prepare('SELECT * FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if (!$before) { return __('batch.why.gone'); }
    if ($field === 'status' && !in_array((string)$value, WCC_TOOLING_BATCH_STATUSES, true)) { return __('batch.why.not_editable'); }
    if ($field === 'condition_rating' && !in_array((string)$value, WCC_TOOLING_CONDITIONS, true)) { return __('batch.why.not_editable'); }
    try {
        $pdo->prepare("UPDATE toolings SET $field = ?, updated_at = NOW() WHERE tooling_id = ?")->execute([$value, $id]);
    } catch (Throwable $e) {
        error_log('[WCC tooling] set ' . $field . ' failed: ' . $e->getMessage());
        return __('batch.why.failed');
    }
    wcc_audit_log('tooling.update', 'toolings', (string)$id, [$field => $before[$field]], [$field => $value], 'Tooling vault' . $how);
    return null;
}

/** Retire one live tooling - the vault's Retire: status Retired, inactive, out of the list. Audited. */
function wcc_tooling_retire(PDO $pdo, int $id, string $how = ''): ?string
{
    $st = $pdo->prepare('SELECT tooling_name, status, is_active FROM toolings WHERE tooling_id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { return __('batch.why.gone'); }
    $pdo->prepare("UPDATE toolings SET deleted_at = NOW(), status = 'Retired', is_active = 0, updated_at = NOW() WHERE tooling_id = ? AND deleted_at IS NULL")->execute([$id]);
    wcc_audit_log('tooling.retire', 'toolings', (string)$id, ['tooling_name' => $row['tooling_name'], 'status' => $row['status'], 'is_active' => (int)$row['is_active']],
        ['status' => 'Retired'], 'Tooling vault' . $how);
    return null;
}

/**
 * Bring a retired tooling back. From an undo, with the status and active flag it had ($old); from the vault's Restore
 * (no $old), as Available and active - what the Restore button has always done.
 */
function wcc_tooling_restore(PDO $pdo, int $id, array $old = [], string $how = ''): ?string
{
    $status = in_array((string)($old['status'] ?? ''), WCC_TOOLING_BATCH_STATUSES, true) ? (string)$old['status'] : 'Available';
    $active = array_key_exists('is_active', $old) ? (int)$old['is_active'] : 1;
    $st = $pdo->prepare('UPDATE toolings SET deleted_at = NULL, status = ?, is_active = ?, updated_at = NOW() WHERE tooling_id = ? AND deleted_at IS NOT NULL');
    $st->execute([$status, $active, $id]);
    if ($st->rowCount() < 1) { return __('batch.why.changed_since'); }
    wcc_audit_log('tooling.restore', 'toolings', (string)$id, ['status' => 'Retired'], ['status' => $status, 'is_active' => $active], 'Tooling vault' . $how);
    return null;
}

/**
 * DR-07 A15 (David 2026-10-22, "Refuse everywhere"): the tooling that already has this code, or null. A code is unique
 * across every tooling, retired ones too (uq_tooling_code, case-insensitive like the column's collation). $exceptId: the
 * tooling being edited.
 * @return array{tooling_id:int, tooling_name:string, tooling_code:string, retired:bool}|null
 */
function wcc_tooling_code_owner(PDO $pdo, string $code, ?int $exceptId = null): ?array
{
    $st = $pdo->prepare('SELECT tooling_id, tooling_name, tooling_code, deleted_at FROM toolings WHERE tooling_code = ? AND tooling_id <> ? LIMIT 1');
    $st->execute([trim($code), (int)$exceptId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['tooling_id' => (int)$r['tooling_id'], 'tooling_name' => (string)$r['tooling_name'],
                 'tooling_code' => (string)$r['tooling_code'], 'retired' => $r['deleted_at'] !== null] : null;
}

/** The refusal that names the tooling a code belongs to - the same words on every door (A15). */
function wcc_tooling_code_taken_message(string $code, array $owner): string
{
    return __($owner['retired'] ? 'tooling.code_taken_retired' : 'tooling.code_taken',
        ['code' => $code, 'name' => $owner['tooling_name'], 'id' => $owner['tooling_id']]);
}

/* DR-07 A15 (David, 2026-10-21): the vault and REST v1 make a tooling's code by the same rules - REST used to invent
   'TL-' + random hex, outside every code rule. */
/**
 * Auto tooling code from uuid_rules (target_entity = Tooling) — same engine as equipment UUIDs.
 * Falls back to TL-{CAT}-### if no rule is configured. A15: a code another tooling already has is skipped - the rule's
 * serial or the fallback number moves on until the code is free (it used to hand out a taken code, which the save then
 * refused for a code the person never chose).
 */
function wcc_next_tooling_code(PDO $pdo, string $category = ''): string
{
    for ($try = 0; $try < 1000; $try++) {
        $code = wcc_next_tooling_code_once($pdo, $category);
        if (wcc_tooling_code_owner($pdo, $code) === null) { return $code; }
    }
    throw new RuntimeException('no free tooling code after 1000 tries for category "' . $category . '"');
}

/** One candidate from the rule (its serial moves on) or the fallback. wcc_next_tooling_code() checks it is free. */
function wcc_next_tooling_code_once(PDO $pdo, string $category = ''): string
{
    $rule = null;
    if ($category !== '') {
        $st = $pdo->prepare("SELECT * FROM uuid_rules WHERE target_entity = 'Tooling' AND category = ? LIMIT 1");
        $st->execute([$category]);
        $rule = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$rule) {
        $st = $pdo->prepare("SELECT * FROM uuid_rules WHERE target_entity = 'Tooling' AND category = 'GLOBAL_DEFAULT' LIMIT 1");
        $st->execute();
        $rule = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($rule) {
        $prefix = (string)($rule['prefix'] ?? '');
        $serial = str_pad((string)(int)$rule['current_serial'], max(1, (int)$rule['serial_length']), '0', STR_PAD_LEFT);
        $random_part = '';
        $rChars = (int)($rule['random_chars'] ?? 0);
        if ($rChars > 0) {
            $chars = '0123456789';
            if (($rule['char_type'] ?? '') === 'ALPHANUMERIC') $chars .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            if (($rule['char_type'] ?? '') === 'SPECIAL') $chars .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ!@#$%^&*';
            for ($i = 0; $i < $rChars; $i++) {
                $random_part .= $chars[mt_rand(0, strlen($chars) - 1)];
            }
        }
        $code = $prefix . $serial . ($random_part !== '' ? '-' . $random_part : '');
        $pdo->prepare("UPDATE uuid_rules SET current_serial = current_serial + 1 WHERE rule_id = ?")
            ->execute([(int)$rule['rule_id']]);
        return $code;
    }

    // Legacy fallback when no Tooling rules exist yet
    $map = [
        'Die' => 'DIE', 'Mold' => 'MLD', 'Fixture' => 'FIX', 'Jig' => 'JIG',
        'Gauge' => 'GAU', 'Hand Tool' => 'HND', 'Cutting Tool' => 'CUT', 'Other' => 'GEN',
    ];
    $prefix = $map[$category] ?? 'GEN';
    /* the highest number in use, not the newest row's: a row added by hand with a higher number used to be passed over,
       and the next code collided with it */
    $like = 'TL-' . $prefix . '-%';
    $st = $pdo->prepare("SELECT tooling_code FROM toolings WHERE tooling_code LIKE ?");
    $st->execute([$like]);
    $n = 1;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $last) {
        if (preg_match('/-(\d+)$/', (string)$last, $m)) { $n = max($n, (int)$m[1] + 1); }
    }
    return sprintf('TL-%s-%03d', $prefix, $n);
}
