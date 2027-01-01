<?php
/**
 * Ensure every production line with no real machine in a slot has at least
 * one slot + placeholder ({slot}_ph). Lines that already have a live real
 * machine in a slot are left alone. DR-06 / A18: "real" is the flag
 * (equipment.is_placeholder = 0), and placeholders are made by the one
 * function every door uses (inc/line_slots.php wcc_placeholder_create).
 */
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/line_slots.php';

$pdo = get_wcc_db_connection();

$lines = $pdo->query("
    SELECT l.line_id, l.name, l.old_code, l.workshop_id, l.sub_segment_id
    FROM production_lines l
    ORDER BY l.line_id
")->fetchAll(PDO::FETCH_ASSOC);

$hasReal = $pdo->query("
    SELECT s.line_id
    FROM line_equipment_slots s
    JOIN equipment e ON e.equip_id = s.allocated_equip_id
    WHERE e.deleted_at IS NULL
      AND e.is_placeholder = 0
    GROUP BY s.line_id
")->fetchAll(PDO::FETCH_COLUMN);
$hasReal = array_flip(array_map('intval', $hasReal));

$insSlot = $pdo->prepare("INSERT INTO line_equipment_slots (line_id, slot_name, equipment_type, display_order) VALUES (?, ?, ?, 0)");
$bindPh = $pdo->prepare("UPDATE line_equipment_slots SET allocated_equip_id = ? WHERE slot_id = ?");
$emptySlots = $pdo->prepare("
    SELECT slot_id, slot_name, equipment_type
    FROM line_equipment_slots
    WHERE line_id = ? AND allocated_equip_id IS NULL
");

$createdSlots = 0;
$filledEmpty = 0;
$skippedReal = 0;
$alreadyPh = 0;
$touched = [];

foreach ($lines as $l) {
    $lid = (int)$l['line_id'];
    if (isset($hasReal[$lid])) {
        $skippedReal++;
        continue;
    }

    $emptySlots->execute([$lid]);
    $empties = $emptySlots->fetchAll(PDO::FETCH_ASSOC);
    foreach ($empties as $es) {
        $sname = trim((string)$es['slot_name']) ?: ('Line ' . ($l['sub_segment_id'] ?: $lid));
        $etype = trim((string)$es['equipment_type']);
        $bindPh->execute([wcc_placeholder_create($pdo, $lid, $sname, $etype !== '' ? $etype : 'Production line', ' (scripts/ensure_line_phantoms.php)'), (int)$es['slot_id']]);
        $filledEmpty++;
        $touched[] = $lid . ':' . $sname;
    }

    $nSlots = (int)$pdo->query('SELECT COUNT(*) FROM line_equipment_slots WHERE line_id = ' . $lid)->fetchColumn();
    if ($nSlots > 0) {
        $alreadyPh++;
        continue;
    }

    $base = trim((string)($l['old_code'] ?: ''));
    if ($base === '') {
        $base = preg_replace('/^\s*\d+\s*-\s*/', '', (string)$l['name']);
        $base = trim((string)$base);
    }
    if ($base === '') {
        $base = 'Line ' . ($l['sub_segment_id'] ?: $lid);
    }
    $insSlot->execute([$lid, $base, 'Production line']);
    $slotId = (int)$pdo->lastInsertId();
    $bindPh->execute([wcc_placeholder_create($pdo, $lid, $base, 'Production line', ' (scripts/ensure_line_phantoms.php)'), $slotId]);
    $createdSlots++;
    $touched[] = $lid . ':' . $base;
}

echo "lines_total=" . count($lines) . PHP_EOL;
echo "skipped_have_real_machine=" . $skippedReal . PHP_EOL;
echo "already_had_slots_no_real=" . $alreadyPh . PHP_EOL;
echo "created_new_slot_phantom=" . $createdSlots . PHP_EOL;
echo "filled_empty_slots=" . $filledEmpty . PHP_EOL;
if ($touched) {
    echo "touched:\n  " . implode("\n  ", $touched) . PHP_EOL;
}
