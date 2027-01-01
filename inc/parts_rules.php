<?php
/**
 * Spare parts: the rules one change follows, whether it comes from the Parts page's edit form, its batch bar (DR-01)
 * or an undo. Every change writes one audit row: inventory.update / .retire / .restore (the names REST and the stock
 * counts already use for parts: inventory.retire, inventory.adjust).
 *
 * What may change here, and what may not (DR-01 B4, 2026-10-20):
 *   - stock_level never: it moves only through ledger entries (receipts, issues, counts);
 *   - part_name, cost_per_unit, currency and minimum_threshold may change (David 2026-10-22, DR-01: "Editable,
 *     audited"): a new price applies to purchase requests raised from now on - an order line keeps the price, currency
 *     and name it was raised with - and raising the minimum runs the reorder check for that part at once;
 *   - internal_code stays as registered (it is the part's identity in stock counts, labels and REST);
 *   - count_tolerance_pct belongs to the stock-count page (OP-44, _mgmt/inventory_checks.php);
 *   - "retired" is lifecycle_status 'Obsolete', as REST DELETE and the Inventory Health control have always done.
 *     inventory_parts.deleted_at is read by nothing and is not set.
 *
 *   wcc_part_edit_fields()                     every column the edit form writes, with its rule
 *   wcc_part_clean($pdo, $col, $raw)           one value, checked: ['ok' => bool, 'value' => ?string]
 *   wcc_part_update($pdo, $id, $in, $how)      change any of those columns on one live part, audited once
 *   wcc_part_register($pdo, $in, $how)          register a new part (the Parts page and REST POST), audited
 *   wcc_part_batch_config($pdo)                the bar's config for inc/batch_bar.php
 *   wcc_part_load / _matching / _set_field / _retire / _restore
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/pagination.php';

const WCC_PART_CONDITIONS = ['New', 'Refurbished', 'Defective', 'Awaiting QA'];
/** The lifecycle states an edit or a batch may set: every one but Obsolete, which is the Retire action. */
const WCC_PART_LIVE_LIFECYCLES = ['Active', 'Phasing Out'];
const WCC_PART_COMPLIANCE_MAX = 2000;
/** A live part: anything not Obsolete. The column allows NULL, and a NULL is live (REST DELETE reads it the same way). */
const WCC_PART_LIVE_SQL = "COALESCE(lifecycle_status, 'Active') <> 'Obsolete'";

/**
 * The parts a picker offers, by name (OP-101 B, David 2026-11-04: "all but Obsolete, everywhere"): the take-over and one-pass forms, the
 * work-order page, a machine's and a tooling's parts list, PM setup. Phasing Out stays in: it may still be on the shelf. A purchase request
 * keeps its own rule (Active only, _logi/purchase_requests.php): nobody buys what is being phased out. Writes do not ask this: an entry
 * naming a part retired since the phone last synced is still taken.
 * @return list<array<string,mixed>>  part_id, part_name, internal_code, stock_level, minimum_threshold
 */
function wcc_parts_pickable(PDO $pdo): array
{
    return $pdo->query('SELECT part_id, part_name, internal_code, stock_level, minimum_threshold FROM inventory_parts WHERE ' . WCC_PART_LIVE_SQL . ' ORDER BY part_name ASC')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The columns the edit form writes. kind: text (max), int (min, max, null = may be empty), date, bool, choice
 * (options), vendor (a vendors_suppliers id, or empty), money (0 or more, two decimals, the column's decimal(10,2)),
 * currency (the plant currency or an active one).
 * @return array<string,array<string,mixed>>
 */
function wcc_part_edit_fields(): array
{
    return [
        'part_name'           => ['kind' => 'text', 'max' => 100, 'required' => true],
        'cost_per_unit'       => ['kind' => 'money'],
        'currency'            => ['kind' => 'currency'],
        'minimum_threshold'   => ['kind' => 'int', 'min' => 0, 'max' => 2147483647],
        'standardized_desc'   => ['kind' => 'text', 'max' => 255],
        'material_spec'       => ['kind' => 'text', 'max' => 255],
        'compliance_docs'     => ['kind' => 'text', 'max' => WCC_PART_COMPLIANCE_MAX],
        'vendor_sku'          => ['kind' => 'text', 'max' => 100],
        'oem_name'            => ['kind' => 'text', 'max' => 100],
        'oem_part_number'     => ['kind' => 'text', 'max' => 100],
        'supersession_sku'    => ['kind' => 'text', 'max' => 100],
        'primary_vendor_id'   => ['kind' => 'vendor'],
        'uom'                 => ['kind' => 'text', 'max' => 50, 'required' => true],
        'moq'                 => ['kind' => 'int', 'min' => 1, 'max' => 2147483647],
        'maximum_stock'       => ['kind' => 'int', 'min' => 0, 'max' => 2147483647, 'null' => true],
        'standard_lead_time'  => ['kind' => 'int', 'min' => 0, 'max' => 3650, 'null' => true],
        'expedited_lead_time' => ['kind' => 'int', 'min' => 0, 'max' => 3650, 'null' => true],
        'shelf_life_months'   => ['kind' => 'int', 'min' => 0, 'max' => 1200, 'null' => true],
        'price_expiration'    => ['kind' => 'date'],
        'eol_date'            => ['kind' => 'date'],
        'auto_reorder'        => ['kind' => 'bool'],
        'warehouse_id'        => ['kind' => 'int', 'min' => 1, 'max' => 2147483647, 'null' => true],
        'aisle'               => ['kind' => 'text', 'max' => 50],
        'rack'                => ['kind' => 'text', 'max' => 50],
        'shelf'               => ['kind' => 'text', 'max' => 50],
        'bin_code'            => ['kind' => 'text', 'max' => 50],
        'serial_number'       => ['kind' => 'text', 'max' => 100],
        'batch_lot'           => ['kind' => 'text', 'max' => 100],
        'part_condition'      => ['kind' => 'choice', 'options' => WCC_PART_CONDITIONS],
        'lifecycle_status'    => ['kind' => 'choice', 'options' => WCC_PART_LIVE_LIFECYCLES],
    ];
}

/**
 * One value for one column, checked. Text is trimmed; an empty int/date/vendor is NULL where the column allows it.
 * @return array{ok:bool, value:?string, error:string}
 */
function wcc_part_clean(PDO $pdo, string $col, $raw): array
{
    $f = wcc_part_edit_fields()[$col] ?? null;
    if ($f === null) { return ['ok' => false, 'value' => null, 'error' => 'not_editable']; }
    if (is_array($raw) || is_object($raw)) { return ['ok' => false, 'value' => null, 'error' => 'bad_value']; }
    $v = trim((string)($raw ?? ''));
    $bad = ['ok' => false, 'value' => null, 'error' => 'bad_value'];
    switch ($f['kind']) {
        case 'text':
            if (!empty($f['required']) && $v === '') { return $bad; }
            if (mb_strlen($v, 'UTF-8') > (int)$f['max']) { return ['ok' => false, 'value' => null, 'error' => 'too_long']; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'int':
            if ($v === '' && !empty($f['null'])) { return ['ok' => true, 'value' => null, 'error' => '']; }
            if (!preg_match('/^\d+$/', $v)) { return $bad; }
            $n = (int)$v;
            if ($n < (int)$f['min'] || $n > (int)$f['max']) { return $bad; }
            return ['ok' => true, 'value' => (string)$n, 'error' => ''];
        case 'date':
            if ($v === '') { return ['ok' => true, 'value' => null, 'error' => '']; }
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
            if (!$d || $d->format('Y-m-d') !== $v) { return $bad; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'bool':
            if (!in_array($v, ['0', '1'], true)) { return $bad; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'choice':
            if (!in_array($v, (array)$f['options'], true)) { return $bad; }
            return ['ok' => true, 'value' => $v, 'error' => ''];
        case 'money':
            $v = str_replace(',', '.', $v);
            if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $v)) { return $bad; }
            return ['ok' => true, 'value' => number_format((float)$v, 2, '.', ''), 'error' => ''];
        case 'currency':
            require_once __DIR__ . '/currency.php';
            $v = strtoupper($v);
            return in_array($v, wcc_fx_txn_choices($pdo), true) ? ['ok' => true, 'value' => $v, 'error' => ''] : $bad;
        case 'vendor':
            if ($v === '') { return ['ok' => true, 'value' => null, 'error' => '']; }
            if (!preg_match('/^\d+$/', $v)) { return $bad; }
            $st = $pdo->prepare('SELECT 1 FROM vendors_suppliers WHERE vendor_id = ?');
            $st->execute([(int)$v]);
            return $st->fetchColumn() ? ['ok' => true, 'value' => (string)(int)$v, 'error' => ''] : $bad;
    }
    return $bad;
}

/** Two stored values that read the same: NULL and '' are one "empty". */
function wcc_part_same(?string $a, ?string $b): bool
{
    return (string)($a ?? '') === (string)($b ?? '');
}

/**
 * Change any of the editable columns of one live (not Obsolete) part. Every value is checked first; when one fails,
 * nothing is written. One audit row lists the old and new value of each column that changed.
 * @param array<string,mixed> $in  column => raw value; columns not in wcc_part_edit_fields() are refused
 * A raised minimum runs the reorder check for the part (David 2026-10-22) - it may raise a purchase request at once
 * when the part is on auto-reorder; 'reorder' is that request's number, or null.
 * @return array{ok:bool, gone:bool, changed:array<string,?string>, errors:array<string,string>, reorder?:?string}
 */
function wcc_part_update(PDO $pdo, int $id, array $in, string $how = ''): array
{
    $st = $pdo->prepare("SELECT * FROM inventory_parts WHERE part_id = ? AND " . WCC_PART_LIVE_SQL);
    $st->execute([$id]);
    $before = $st->fetch(PDO::FETCH_ASSOC);
    if (!$before) { return ['ok' => false, 'gone' => true, 'changed' => [], 'errors' => []]; }
    $changes = [];
    $errors = [];
    foreach ($in as $col => $raw) {
        $c = wcc_part_clean($pdo, (string)$col, $raw);
        if (!$c['ok']) { $errors[(string)$col] = $c['error']; continue; }
        $old = $before[$col] === null ? null : (string)$before[$col];
        if (!wcc_part_same($old, $c['value'])) { $changes[(string)$col] = $c['value']; }
    }
    if ($errors !== []) { return ['ok' => false, 'gone' => false, 'changed' => [], 'errors' => $errors]; }
    if ($changes === []) { return ['ok' => true, 'gone' => false, 'changed' => [], 'errors' => []]; }
    /* the column names come from wcc_part_edit_fields() only (wcc_part_clean refused every other one) */
    $set = implode(', ', array_map(static fn(string $c): string => "`$c` = ?", array_keys($changes)));
    try {
        $up = $pdo->prepare("UPDATE inventory_parts SET $set WHERE part_id = ? AND " . WCC_PART_LIVE_SQL);
        $up->execute([...array_values($changes), $id]);
    } catch (Throwable $e) {
        error_log('[WCC parts] update of part ' . $id . ' failed: ' . $e->getMessage());
        return ['ok' => false, 'gone' => false, 'changed' => [], 'errors' => ['_' => 'failed']];
    }
    if ($up->rowCount() < 1) { return ['ok' => false, 'gone' => true, 'changed' => [], 'errors' => []]; }
    $old = [];
    foreach (array_keys($changes) as $c) { $old[$c] = $before[$c]; }
    wcc_audit_log('inventory.update', 'inventory_parts', (string)$id, $old, $changes, 'Parts' . $how);
    $reorder = null;
    if (isset($changes['minimum_threshold']) && (int)$changes['minimum_threshold'] > (int)$before['minimum_threshold']) {
        require_once __DIR__ . '/reorder.php';
        $actor = (int)($_SESSION['user_id'] ?? 0);
        $reorder = wcc_check_and_reorder($pdo, $id, $actor > 0 ? $actor : null);
    }
    return ['ok' => true, 'gone' => false, 'changed' => $changes, 'errors' => [], 'reorder' => $reorder];
}

/**
 * Register a new part - the Parts page's "Register a part" and REST v1 POST /inventory both come here (DR-01, David
 * 2026-10-22: parts belong to manage_inventory; the Admin Panel's dialog, which checked nothing and audited nothing, is
 * gone). The code is required, at most 50 characters and unique; the name required; the opening stock and the minimum
 * whole numbers of 0 or more; the price 0 or more with two decimals; the currency the plant's (by default) or an active
 * one. Any other editable column may come along and is checked by its own rule. Audited as inventory.create.
 * @param array<string,mixed> $in
 * @return array{ok:bool, part_id:?int, errors:array<string,string>, duplicate:bool}
 */
function wcc_part_register(PDO $pdo, array $in, string $how = ''): array
{
    $errors = [];
    $row = [];
    $code = is_string($in['internal_code'] ?? null) ? trim((string)$in['internal_code']) : '';
    if ($code === '') { $errors['internal_code'] = 'bad_value'; }
    elseif (mb_strlen($code, 'UTF-8') > 50) { $errors['internal_code'] = 'too_long'; }
    else { $row['internal_code'] = $code; }
    $stockRaw = $in['stock_level'] ?? '0';
    $stock = is_scalar($stockRaw) ? trim((string)$stockRaw) : '';
    if ($stock === '') { $stock = '0'; }
    if (!preg_match('/^\d{1,9}$/', $stock)) { $errors['stock_level'] = 'bad_value'; } else { $row['stock_level'] = (string)(int)$stock; }
    if (!array_key_exists('currency', $in) || $in['currency'] === null || $in['currency'] === '') {
        require_once __DIR__ . '/currency.php';
        $in['currency'] = wcc_plant_currency($pdo);
    }
    $in += ['minimum_threshold' => '5', 'cost_per_unit' => '0', 'uom' => 'Each', 'moq' => '1', 'part_condition' => 'New', 'lifecycle_status' => 'Active'];
    foreach (wcc_part_edit_fields() as $col => $_) {
        if (!array_key_exists($col, $in)) { continue; }
        $c = wcc_part_clean($pdo, $col, $in[$col]);
        if (!$c['ok']) { $errors[$col] = $c['error']; continue; }
        $row[$col] = $c['value'];
    }
    if (!isset($row['part_name']) && !isset($errors['part_name'])) { $errors['part_name'] = 'bad_value'; }
    if ($errors !== []) { return ['ok' => false, 'part_id' => null, 'errors' => $errors, 'duplicate' => false]; }
    $dup = $pdo->prepare('SELECT 1 FROM inventory_parts WHERE internal_code = ?');
    $dup->execute([$code]);
    if ($dup->fetchColumn()) { return ['ok' => false, 'part_id' => null, 'errors' => ['internal_code' => 'duplicate'], 'duplicate' => true]; }
    /* the column names come from wcc_part_edit_fields() and the two above only */
    $cols = array_keys($row);
    try {
        $pdo->prepare('INSERT INTO inventory_parts (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($row));
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {   /* 1062 only: 23000 is shared with foreign-key refusals */
            return ['ok' => false, 'part_id' => null, 'errors' => ['internal_code' => 'duplicate'], 'duplicate' => true];
        }
        error_log('[WCC parts] register ' . $code . ' failed: ' . $e->getMessage());
        return ['ok' => false, 'part_id' => null, 'errors' => ['_' => 'failed'], 'duplicate' => false];
    }
    $id = (int)$pdo->lastInsertId();
    wcc_audit_log('inventory.create', 'inventory_parts', (string)$id, null, $row, 'Parts' . $how);
    return ['ok' => true, 'part_id' => $id, 'errors' => [], 'duplicate' => false];
}

/** Retire one live part: lifecycle Obsolete (what REST DELETE and Inventory Health do). Audited. Null = done. */
function wcc_part_retire(PDO $pdo, int $id, string $how = ''): ?string
{
    $st = $pdo->prepare("SELECT part_name, lifecycle_status FROM inventory_parts WHERE part_id = ? AND " . WCC_PART_LIVE_SQL);
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) { return __('batch.why.gone'); }
    $up = $pdo->prepare("UPDATE inventory_parts SET lifecycle_status = 'Obsolete' WHERE part_id = ? AND " . WCC_PART_LIVE_SQL);
    $up->execute([$id]);
    if ($up->rowCount() < 1) { return __('batch.why.gone'); }
    wcc_audit_log('inventory.retire', 'inventory_parts', (string)$id, ['part_name' => $row['part_name'], 'lifecycle_status' => $row['lifecycle_status']],
        ['lifecycle_status' => 'Obsolete'], 'Parts' . $how);
    return null;
}

/**
 * Bring an Obsolete part back. From an undo, with the lifecycle it had ($old); from the page's Restore (no $old), as
 * Active. Audited. Null = done.
 * @param array<string,mixed> $old
 */
function wcc_part_restore(PDO $pdo, int $id, array $old = [], string $how = ''): ?string
{
    $to = in_array((string)($old['lifecycle_status'] ?? ''), WCC_PART_LIVE_LIFECYCLES, true) ? (string)$old['lifecycle_status'] : 'Active';
    $up = $pdo->prepare("UPDATE inventory_parts SET lifecycle_status = ? WHERE part_id = ? AND lifecycle_status = 'Obsolete'");
    $up->execute([$to, $id]);
    if ($up->rowCount() < 1) { return __('batch.why.changed_since'); }
    wcc_audit_log('inventory.restore', 'inventory_parts', (string)$id, ['lifecycle_status' => 'Obsolete'], ['lifecycle_status' => $to], 'Parts' . $how);
    return null;
}

/* ------------------------------------------------------------------ the batch bar (DR-01) */

/** Units of measure in use, for "pick one in use or type a new one". @return list<string> */
function wcc_part_uoms_in_use(PDO $pdo): array
{
    return array_values(array_map('strval', $pdo->query("SELECT DISTINCT uom FROM inventory_parts WHERE uom IS NOT NULL AND uom <> '' ORDER BY uom")->fetchAll(PDO::FETCH_COLUMN)));
}

/** @return array<string,string> vendor_id => name */
function wcc_part_vendor_names(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT vendor_id, vendor_name FROM vendors_suppliers ORDER BY vendor_name')->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $out[(string)$v['vendor_id']] = (string)$v['vendor_name'];
    }
    return $out;
}

/**
 * The columns a batch may change (DR-01: a curated safe list - never the code, SKUs, serial or lot, never stock).
 * 'Describe' (David: either text field, chosen in the dialog; replace, append, find and replace) is the standard
 * description, the material spec or the compliance documents. Name, unit price, currency and minimum joined on
 * 2026-10-22 (David: "Editable, audited", singly and in batch); the name takes the text changes (replace, append,
 * find and replace). Price, currency and minimum are marked sensitive like the automatic reorder they drive: they
 * reprice future requests and decide when a part is reordered.
 * @return array<string,array<string,mixed>>
 */
function wcc_part_batch_fields(PDO $pdo): array
{
    $vendors = wcc_part_vendor_names($pdo);
    $cond = [];
    foreach (WCC_PART_CONDITIONS as $c) { $cond[$c] = __enum('inv.condition', $c); }
    $life = [];
    foreach (WCC_PART_LIVE_LIFECYCLES as $l) { $life[$l] = __enum('inv.lifecycle', $l); }
    require_once __DIR__ . '/currency.php';
    $cur = wcc_fx_txn_choices($pdo);
    return [
        'part_name'           => ['label' => __('parts.f.part_name'), 'kind' => 'text', 'max_len' => 100],
        'cost_per_unit'       => ['label' => __('parts.f.cost_per_unit'), 'kind' => 'decimal', 'sensitive' => true],
        'currency'            => ['label' => __('parts.f.currency'), 'kind' => 'choice', 'options' => $cur, 'labels' => array_combine($cur, $cur), 'sensitive' => true],
        'minimum_threshold'   => ['label' => __('parts.f.minimum_threshold'), 'kind' => 'int', 'min' => 0, 'max' => 2147483647, 'sensitive' => true],
        'standardized_desc'   => ['label' => __('parts.f.standardized_desc'), 'quick_label' => __('parts.batch.describe'), 'kind' => 'text', 'max_len' => 255],
        'material_spec'       => ['label' => __('parts.f.material_spec'), 'kind' => 'text', 'max_len' => 255],
        'compliance_docs'     => ['label' => __('parts.f.compliance_docs'), 'kind' => 'text', 'max_len' => WCC_PART_COMPLIANCE_MAX],
        'primary_vendor_id'   => ['label' => __('parts.f.primary_vendor_id'), 'kind' => 'choice', 'options' => array_map('strval', array_keys($vendors)), 'labels' => $vendors],
        'lifecycle_status'    => ['label' => __('parts.f.lifecycle_status'), 'kind' => 'choice', 'options' => WCC_PART_LIVE_LIFECYCLES, 'labels' => $life, 'sensitive' => true],
        'auto_reorder'        => ['label' => __('parts.f.auto_reorder'), 'kind' => 'bool', 'sensitive' => true],
        'part_condition'      => ['label' => __('parts.f.part_condition'), 'kind' => 'choice', 'options' => WCC_PART_CONDITIONS, 'labels' => $cond],
        'uom'                 => ['label' => __('parts.f.uom'), 'kind' => 'choice_new', 'options' => wcc_part_uoms_in_use($pdo), 'max_len' => 50],
        'oem_name'            => ['label' => __('parts.f.oem_name'), 'kind' => 'text', 'max_len' => 100],
        'moq'                 => ['label' => __('parts.f.moq'), 'kind' => 'int', 'min' => 1, 'max' => 2147483647],
        'maximum_stock'       => ['label' => __('parts.f.maximum_stock'), 'kind' => 'int', 'min' => 0, 'max' => 2147483647],
        'standard_lead_time'  => ['label' => __('parts.f.standard_lead_time'), 'kind' => 'int', 'min' => 0, 'max' => 3650],
        'expedited_lead_time' => ['label' => __('parts.f.expedited_lead_time'), 'kind' => 'int', 'min' => 0, 'max' => 3650],
        'shelf_life_months'   => ['label' => __('parts.f.shelf_life_months'), 'kind' => 'int', 'min' => 0, 'max' => 1200],
        'warehouse_id'        => ['label' => __('parts.f.warehouse_id'), 'kind' => 'int', 'min' => 1, 'max' => 2147483647],
        'aisle'               => ['label' => __('parts.f.aisle'), 'kind' => 'text', 'max_len' => 50],
        'rack'                => ['label' => __('parts.f.rack'), 'kind' => 'text', 'max_len' => 50],
        'shelf'               => ['label' => __('parts.f.shelf'), 'kind' => 'text', 'max_len' => 50],
        'bin_code'            => ['label' => __('parts.f.bin_code'), 'kind' => 'text', 'max_len' => 50],
    ];
}

/** The batch fields' columns, without building their labels and options (the writer checks each item against it). */
const WCC_PART_BATCH_COLUMNS = ['part_name', 'cost_per_unit', 'currency', 'minimum_threshold',
    'standardized_desc', 'material_spec', 'compliance_docs', 'primary_vendor_id', 'lifecycle_status',
    'auto_reorder', 'part_condition', 'uom', 'oem_name', 'moq', 'maximum_stock', 'standard_lead_time', 'expedited_lead_time',
    'shelf_life_months', 'warehouse_id', 'aisle', 'rack', 'shelf', 'bin_code'];

/** @return array<string,mixed> */
function wcc_part_batch_config(PDO $pdo): array
{
    return [
        'page'     => 'parts',
        'label'    => static fn(array $r): string => trim((string)($r['internal_code'] ?? '') . ' ' . (string)($r['part_name'] ?? '')) ?: ('#' . ($r['part_id'] ?? '')),
        'load'     => 'wcc_part_load',
        'matching' => 'wcc_part_matching',
        'fields'   => wcc_part_batch_fields($pdo),
        'write'    => 'wcc_part_set_field',
        'retire'   => 'wcc_part_retire',
        'restore'  => 'wcc_part_restore',
    ];
}

/**
 * @param list<int> $ids
 * @return array<int,array<string,mixed>>
 */
function wcc_part_load(PDO $pdo, array $ids): array
{
    if ($ids === []) { return []; }
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $st = $pdo->prepare('SELECT * FROM inventory_parts WHERE ' . WCC_PART_LIVE_SQL . ' AND part_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $out[(int)$r['part_id']] = $r; }
    }
    return $out;
}

/** The columns the Parts page's search reads - the list and "all N matching" use the same ones. */
const WCC_PART_SEARCH_COLUMNS = ['p.internal_code', 'p.part_name', 'p.standardized_desc', 'p.material_spec', 'p.oem_name',
    'p.oem_part_number', 'p.vendor_sku', 'p.uom', 'p.bin_code', 'v.vendor_name'];

/**
 * The page's filter as SQL: the search and the vendor and lifecycle filters.
 * @param array<string,mixed> $filter  q, vendor (id, or 'none'), life (Active / Phasing Out)
 * @return array{0:string, 1:list<mixed>}
 */
function wcc_part_filter_sql(array $filter): array
{
    $where = [str_replace('lifecycle_status', 'p.lifecycle_status', WCC_PART_LIVE_SQL)];
    $bind = [];
    $q = is_string($filter['q'] ?? null) ? trim((string)$filter['q']) : '';
    [$searchSql, $searchBind] = wcc_search_clause($q, WCC_PART_SEARCH_COLUMNS);
    if ($searchSql !== '') { $where[] = $searchSql; $bind = array_merge($bind, $searchBind); }
    $vendor = is_scalar($filter['vendor'] ?? null) ? (string)$filter['vendor'] : '';
    if ($vendor === 'none') { $where[] = 'p.primary_vendor_id IS NULL'; }
    elseif (preg_match('/^\d+$/', $vendor)) { $where[] = 'p.primary_vendor_id = ?'; $bind[] = (int)$vendor; }
    $life = is_scalar($filter['life'] ?? null) ? (string)$filter['life'] : '';
    if (in_array($life, WCC_PART_LIVE_LIFECYCLES, true)) { $where[] = 'p.lifecycle_status = ?'; $bind[] = $life; }
    return [implode(' AND ', $where), $bind];
}

/**
 * Every live part the page's filter matches.
 * @param array<string,mixed> $filter
 * @return list<int>
 */
function wcc_part_matching(PDO $pdo, array $filter): array
{
    [$where, $bind] = wcc_part_filter_sql($filter);
    $st = $pdo->prepare("SELECT p.part_id FROM inventory_parts p LEFT JOIN vendors_suppliers v ON v.vendor_id = p.primary_vendor_id WHERE $where ORDER BY p.part_id");
    $st->execute($bind);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Change one field of one live part (the batch's writer). Null when done; otherwise why it was not. */
function wcc_part_set_field(PDO $pdo, int $id, string $field, ?string $value, string $how = ''): ?string
{
    if (!in_array($field, WCC_PART_BATCH_COLUMNS, true)) { return __('batch.why.not_editable'); }
    $r = wcc_part_update($pdo, $id, [$field => $value], $how);
    if ($r['gone']) { return __('batch.why.gone'); }
    if (!$r['ok']) {
        if (isset($r['errors']['_'])) { return __('batch.why.failed'); }
        /* a value the part's own rule refuses (an empty name, a price out of range) says so - it is editable */
        return in_array('too_long', $r['errors'], true) ? __('batch.why.too_long') : __('batch.why.bad_value');
    }
    return null;
}
