<?php
/**
 * The equipment register as an Excel file, and the list view it follows (OP-108).
 *
 *   wcc_equipment_search_columns()             the columns the search box looks in, for both lists, the batch bar and the export
 *   wcc_equipment_cell_texts($row, $page)      what the filters of a list compare a row with - printed into data-search by
 *                                              the pages, so the browser's filter and the export read the same text
 *   wcc_equipment_view_clean($raw)             a list view as the page posted it, checked
 *   wcc_equipment_view_rows($pdo, $view)       every machine that view shows, in the page's order - not only the loaded page
 *   wcc_equipment_export_sheet($pdo, $rows, $see)   heading row + one row per machine, ready for wcc_xlsx_write()
 *
 * Two lists exist: 'list' (_eam/equipment.php, readers) and 'vault' (_eam/setup_vault_equipment.php, editors).
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/pagination.php';

const WCC_EQUIP_VIEW_FIELDS = ['uuid', 'name', 'category', 'criticality', 'location', 'active'];

/** @return list<string> */
function wcc_equipment_search_columns(): array
{
    return ['e.equip_name', 'e.asset_uuid', 'e.oem_brand', 'e.oem_model', 'e.oem_serial', 'e.category', 'e.equipment_type', 'w.name', 'l.name'];
}

/**
 * The text each column of a list is filtered by. The keys are the columns that list has.
 * @param array<string,mixed> $r  an equipment row with plant_name and line_name from the joined tables
 * @return array<string,string>
 */
function wcc_equipment_cell_texts(array $r, string $page): array
{
    $na = __('common.na');
    $or = static fn(string $k): string => trim((string)($r[$k] ?? '')) !== '' ? (string)$r[$k] : $na;
    $crit = strtoupper((string)($r['criticality'] ?? 'B'));
    $label = ['A' => __('eam.vault_equipment.crit_critical'), 'B' => __('eam.vault_equipment.crit_important'), 'C' => __('eam.vault_equipment.crit_standard')][$crit]
        ?? __('eam.vault_equipment.crit_unrated');
    $critText = '|' . $crit . '|' . mb_strtoupper($label) . '|CLASS ' . $crit . '|CLASS-' . $crit . '|CRITICALITY ' . $crit . '|';
    $on = !empty($r['is_active']);
    if ($page === 'vault') {
        return [
            'uuid'        => (string)($r['asset_uuid'] ?? ''),
            'name'        => (string)($r['equip_name'] ?? ''),
            'category'    => $or('category'),
            'criticality' => $critText,
            'active'      => $on ? '|YES|Y|ACTIVE|ONLINE|1|TRUE|' : '|NO|N|INACTIVE|OFFLINE|0|FALSE|',
        ];
    }
    return [
        'name'        => trim((string)($r['equip_name'] ?? '') . ' ' . (string)($r['asset_purchase_id'] ?? '')),
        'uuid'        => $or('asset_uuid'),
        'category'    => $or('category'),
        'criticality' => $critText,
        'location'    => $or('plant_name') . ' / ' . $or('line_name'),
        'active'      => $on ? '|ONLINE|YES|ACTIVE|ON|1|' : '|OFFLINE|NO|INACTIVE|OFF|0|',
    ];
}

/**
 * A list view: q = the search the server ran, text = what is typed in the box on top of it, the three filter menus, and
 * the column filters as [field, text] pairs. Anything else in $raw is dropped.
 * @param mixed $raw
 * @return array{page:string, q:string, text:string, workshops:list<string>, lines:list<string>, categories:list<string>, cols:list<array{0:string,1:string}>}
 */
function wcc_equipment_view_clean(mixed $raw): array
{
    $raw = is_array($raw) ? $raw : [];
    $str = static fn(mixed $v): string => is_string($v) ? trim(mb_substr($v, 0, 200)) : '';
    $list = static function (mixed $v): array {
        $out = [];
        foreach (is_array($v) ? array_slice($v, 0, 1000) : [] as $x) { if (is_string($x) && $x !== '') { $out[] = $x; } }
        return $out;
    };
    $cols = [];
    foreach (is_array($raw['cols'] ?? null) ? array_slice($raw['cols'], 0, 50) : [] as $c) {
        if (is_array($c) && in_array($c[0] ?? null, WCC_EQUIP_VIEW_FIELDS, true) && $str($c[1] ?? null) !== '') { $cols[] = [(string)$c[0], $str($c[1])]; }
    }
    /* the list itself searches for the first 100 bytes (wcc_page_params) */
    $q = $str($raw['q'] ?? null);
    return [
        'page' => ($raw['page'] ?? '') === 'vault' ? 'vault' : 'list', 'q' => mb_strcut($q, 0, 100), 'text' => $str($raw['text'] ?? null),
        'workshops' => $list($raw['workshops'] ?? null), 'lines' => $list($raw['lines'] ?? null), 'categories' => $list($raw['categories'] ?? null), 'cols' => $cols,
    ];
}

/** Does this view narrow anything? @param array<string,mixed> $view */
function wcc_equipment_view_filtered(array $view): bool
{
    return $view['q'] !== '' || $view['text'] !== '' || $view['workshops'] || $view['lines'] || $view['categories'] || $view['cols'];
}

/**
 * @param array{page:string, q:string, text:string, workshops:list<string>, lines:list<string>, categories:list<string>, cols:list<array{0:string,1:string}>} $view
 * @return list<array<string,mixed>>
 */
function wcc_equipment_view_rows(PDO $pdo, array $view): array
{
    [$searchSql, $bind] = wcc_search_clause($view['q'], wcc_equipment_search_columns());
    $st = $pdo->prepare('SELECT e.*, w.name AS plant_name, l.name AS line_name FROM equipment e
                         LEFT JOIN workshops w ON e.workshop_id = w.workshop_id
                         LEFT JOIN production_lines l ON e.line_id = l.line_id
                         WHERE e.deleted_at IS NULL' . ($searchSql ? ' AND ' . $searchSql : '') . ' ORDER BY e.equip_id ASC');
    $st->execute($bind);
    $has = static fn(string $hay, string $needle): bool => str_contains(mb_strtoupper($hay), mb_strtoupper($needle));
    $out = [];
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        /* the filter menus hold names, compared whole, as the page does */
        if ($view['workshops'] && !in_array((string)$r['plant_name'], $view['workshops'], true)) { continue; }
        if ($view['lines'] && !in_array((string)$r['line_name'], $view['lines'], true)) { continue; }
        if ($view['categories'] && !in_array((string)$r['category'], $view['categories'], true)) { continue; }
        if ($view['text'] !== '' || $view['cols']) {
            $texts = wcc_equipment_cell_texts($r, $view['page']);
            if ($view['text'] !== '' && !array_filter($texts, static fn(string $t): bool => $has($t, $view['text']))) { continue; }
            foreach ($view['cols'] as [$field, $want]) {
                if (isset($texts[$field]) && !$has($texts[$field], $want)) { continue 2; }
            }
        }
        $out[] = $r;
    }
    return $out;
}

/**
 * The last time each machine was looked for in an inventory check: when, and with what result. A check that ended with the
 * machine still on its list counts as "not checked"; one that is open or was aborted says nothing about it yet.
 * @return array<int,array{state:string, at:string}>
 */
function wcc_equipment_last_checks(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query("SELECT i.equip_id, i.state, COALESCE(i.done_at, c.ended_at, c.ends_at) AS at_
                            FROM inventory_check_items i JOIN inventory_checks c ON c.check_id = i.check_id
                           WHERE c.kind = 'machines' AND i.equip_id IS NOT NULL
                             AND (i.state IN ('found', 'missing') OR (i.state = 'pending' AND c.status IN ('closed', 'expired')))
                           ORDER BY at_, i.item_id") as $r) {
        $out[(int)$r['equip_id']] = ['state' => (string)$r['state'], 'at' => (string)$r['at_']];
    }
    return $out;
}

/**
 * The sheet. $see: 'checks' = the inventory check history (manage_inventory_checks), 'remarks' = the vault's remarks
 * (manage_equipment); a column the person may not see elsewhere is left out whole, heading included.
 * @param list<array<string,mixed>> $items
 * @param array{checks:bool, remarks:bool} $see
 * @return array{rows:list<list<mixed>>, text:list<int>, widths:array<int,int>}
 */
function wcc_equipment_export_sheet(PDO $pdo, array $items, array $see): array
{
    $date = static function (mixed $v): ?DateTimeImmutable {
        $d = is_string($v) && $v !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10)) : false;
        return $d !== false && (int)$d->format('Y') >= 1900 ? $d : null;
    };
    $int = static fn(mixed $v): ?int => (int)$v > 0 ? (int)$v : null;
    $nextPm = $pdo->query('SELECT equipment_id, MIN(next_run_date) FROM pm_schedules WHERE active = 1 AND next_run_date IS NOT NULL GROUP BY equipment_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $checks = $see['checks'] ? wcc_equipment_last_checks($pdo) : [];
    $tech = static function (array $r): array {
        $t = json_decode((string)($r['technical_details'] ?? ''), true);
        return is_array($t) ? $t : [];
    };
    $details = static function (array $r) use ($tech): string {
        $t = $tech($r);
        $f = $t['custom_fields'] ?? (array_is_list($t) ? $t : (isset($t['custom_name']) ? [['key' => $t['custom_name'], 'value' => $t['custom_val'] ?? '']] : []));
        $out = [];
        foreach (is_array($f) ? $f : [] as $c) {
            if (is_array($c) && is_scalar($c['key'] ?? null) && (string)$c['key'] !== '') { $out[] = $c['key'] . ': ' . (is_scalar($c['value'] ?? null) ? $c['value'] : ''); }
        }
        return implode('; ', $out);
    };

    /* heading, width, text only (a code keeps its leading zeros, also when it is edited in Excel), value */
    $cols = [
        [__('eam.vault_equipment.asset_uuid'), 18, true, static fn($r) => (string)$r['asset_uuid']],
        [__('eam.vault_equipment.name'), 34, true, static fn($r) => (string)$r['equip_name']],
        [__('eam.vault_equipment.category'), 22, true, static fn($r) => (string)$r['category']],
        [__('eam.vault_equipment.equipment_type'), 24, true, static fn($r) => (string)$r['equipment_type']],
        [__('eam.vault_equipment.oem_brand'), 18, true, static fn($r) => (string)$r['oem_brand']],
        [__('eam.vault_equipment.oem_model'), 18, true, static fn($r) => (string)$r['oem_model']],
        [__('eam.vault_equipment.oem_serial'), 20, true, static fn($r) => (string)$r['oem_serial']],
        [__('filter.workshop'), 26, true, static fn($r) => (string)$r['plant_name']],
        [__('filter.line'), 22, true, static fn($r) => (string)$r['line_name']],
        [__('eam.vault_equipment.building_no'), 13, true, static fn($r) => (string)$r['building_nr']],
        [__('eam.vault_equipment.criticality'), 12, true, static fn($r) => strtoupper((string)$r['criticality'])],
        [__('eam.vault_equipment.active'), 10, true, static fn($r) => !empty($r['is_active']) ? __('common.yes') : __('common.no')],
    ];
    if ($see['checks']) {
        $cols[] = [__('eam.equipment_export.last_check'), 19, false, static fn($r) => $date($checks[(int)$r['equip_id']]['at'] ?? null)];
        $cols[] = [__('eam.equipment_export.last_check_result'), 19, true, static fn($r) => isset($checks[(int)$r['equip_id']]) ? __('invc.state.' . $checks[(int)$r['equip_id']]['state']) : ''];
    }
    array_push($cols,
        [__('eam.equipment_export.next_pm'), 14, false, static fn($r) => $date($nextPm[(int)$r['equip_id']] ?? null)],
        [__('eam.equipment_export.pm_interval_days'), 16, false, static fn($r) => $int($r['pm_days_interval'])],
        [__('eam.equipment.base_voltage'), 16, true, static fn($r) => (string)$r['base_voltage']],
        [__('eam.equipment.base_pressure'), 16, true, static fn($r) => (string)$r['base_pressure']],
        [__('eam.equipment_export.purchase_date'), 14, false, static fn($r) => $date($r['date_of_purchase'])],
        [__('eam.vault_equipment.fat_signoff'), 14, false, static fn($r) => $date($r['fat_date'])],
        [__('eam.vault_equipment.sat_signoff'), 14, false, static fn($r) => $date($r['sat_date'])],
        [__('eam.equipment_export.warranty_until'), 14, false, static fn($r) => $date($r['warranty_expiry'])],
        [__('eam.vault_equipment.lifecycle_horizon_years'), 16, false, static fn($r) => $int($r['lifecycle_years'])],
        [__('parts.f.eol_date'), 14, false, static fn($r) => $date($r['eol_date'])],
        [__('eam.vault_equipment.asset_purchase_id_po'), 20, true, static fn($r) => (string)$r['asset_purchase_id']],
        [__('eam.vault_equipment.purchase_order_value_short'), 18, false, static fn($r) => (float)$r['po_value'] != 0.0 ? (float)$r['po_value'] : null],
        [__('eam.vault_equipment.legacy_code'), 16, true, static fn($r) => (string)$r['legacy_code']],
        [__('eam.equipment_export.other_details'), 36, true, static fn($r) => $details($r)]
    );
    if ($see['remarks']) {
        $cols[] = [__('eam.vault_equipment.remarks'), 40, true, static fn($r) => is_scalar($tech($r)['remarks'] ?? null) ? (string)$tech($r)['remarks'] : ''];
    }

    $rows = [array_column($cols, 0)];
    foreach ($items as $r) { $rows[] = array_map(static fn(array $c): mixed => $c[3]($r), $cols); }
    return ['rows' => $rows, 'text' => array_keys(array_filter(array_column($cols, 2))), 'widths' => array_column($cols, 1)];
}
