<?php
/**
 * What migration 0076 marks as a placeholder, and which duplicate slots it frees (DR-06 / A18). Read-only.
 *
 *   php migrations/0076_placeholder_preview.php
 *
 * Before 0076 it shows what the migration WILL mark; after it, what carries the flag. Each machine is listed with
 * the sign that marks it: a name ending in "_ph", no asset UUID while in a line slot, or both. No UUID alone does not
 * mark a machine (David 2026-10-28): the setup wizard's import and REST POST make real machines without one - those
 * are listed too, as "no UUID, not in a slot: stays real", so a site sees them before upgrading.
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';

$pdo = get_wcc_db_connection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$hasFlag = (bool)$pdo->query("SHOW COLUMNS FROM equipment LIKE 'is_placeholder'")->fetch();

$byName = "RIGHT(IFNULL(e.equip_name, ''), 3) = '_ph'";
$noUuid = "NULLIF(TRIM(IFNULL(e.asset_uuid, '')), '') IS NULL";
$inSlot = 'EXISTS (SELECT 1 FROM line_equipment_slots s WHERE s.allocated_equip_id = e.equip_id)';
$marks = "($byName OR ($noUuid AND $inSlot))";
$where = $hasFlag ? "e.is_placeholder = 1 OR $byName OR $noUuid" : "$byName OR $noUuid";
$rows = $pdo->query("SELECT e.equip_id, e.equip_name, e.asset_uuid, e.line_id, e.deleted_at,
                            ($byName) AS by_name, ($noUuid) AS no_uuid, ($inSlot) AS in_slot,
                            " . ($hasFlag ? 'e.is_placeholder' : "$marks AS is_placeholder") . "
                       FROM equipment e WHERE $where ORDER BY e.equip_id")->fetchAll(PDO::FETCH_ASSOC);

echo $hasFlag ? "0076 is applied: machines that carry the placeholder flag\n\n" : "0076 is NOT applied yet: what it will mark\n\n";
$count = ['both' => 0, 'name only' => 0, 'no UUID in a slot' => 0, 'no UUID, not in a slot' => 0, 'flag only' => 0];
foreach ($rows as $r) {
    $sign = $r['by_name'] && $r['no_uuid'] ? 'both' : ($r['by_name'] ? 'name only'
          : ($r['no_uuid'] ? ($r['in_slot'] ? 'no UUID in a slot' : 'no UUID, not in a slot') : 'flag only'));
    $count[$sign]++;
    $flag = (int)$r['is_placeholder'] === 1 ? '' : ($sign === 'no UUID, not in a slot' ? '   stays real' : '   (carries a sign but NOT the flag)');
    printf("  #%-6d %-40s line %-6s %-14s%s%s\n", (int)$r['equip_id'], (string)$r['equip_name'], (string)($r['line_id'] ?? '-'),
        $sign, $r['deleted_at'] !== null ? '  retired' : '', $flag);
}
printf("\n%d machine(s) listed: %d by both signs, %d by the name only, %d by no UUID in a slot; %d without a UUID and in no slot stay real%s\n",
    count($rows), $count['both'], $count['name only'], $count['no UUID in a slot'], $count['no UUID, not in a slot'],
    $hasFlag ? ', ' . $count['flag only'] . ' by the flag only (set since)' : '');

$dups = $pdo->query('SELECT s.allocated_equip_id, e.equip_name, COUNT(*) AS n,
                            GROUP_CONCAT(CONCAT(s.slot_id, "@line ", s.line_id) ORDER BY s.slot_id SEPARATOR ", ") AS slots
                       FROM line_equipment_slots s JOIN equipment e ON e.equip_id = s.allocated_equip_id
                      GROUP BY s.allocated_equip_id, e.equip_name HAVING COUNT(*) > 1')->fetchAll(PDO::FETCH_ASSOC);
echo "\nMachines in more than one slot (0076 keeps the slot on the machine's own line, else the oldest): " . count($dups) . "\n";
foreach ($dups as $d) {
    printf("  #%-6d %-40s %d slots: %s\n", (int)$d['allocated_equip_id'], (string)$d['equip_name'], (int)$d['n'], (string)$d['slots']);
}
exit(0);
