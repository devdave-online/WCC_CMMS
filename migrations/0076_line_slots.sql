-- 0076 - line slots follow the vault (DR-06, David 2026-10-22): the schema half.
--
-- 1. equipment.is_placeholder. A placeholder ("phantom") machine holds a line's slot until the real machine arrives.
--    Until now two signs meant it and pages disagreed (DR-07 A18): a name ending in "_ph" (the Line Config page,
--    scripts/ensure_line_phantoms.php, inventory checks, the audit page) or no asset UUID (the smoke script, the
--    phantom script's "real machine" test). David chose an explicit flag, set once from both signs; every page reads
--    the flag from now on. No UUID counts only for a machine that also sits in a line slot (David 2026-10-28): the setup
--    wizard's import and REST POST make REAL machines without a UUID, and a placeholder always holds a slot. See what it
--    marks first (read-only):
--        php migrations/0076_placeholder_preview.php
--    One audit row keeps how many it marked, by which sign, and their ids.
-- 2. A machine sits in at most one slot (d9, "Yes, add the DB rule"). PM cycles are credited through the slots
--    (inc/pm_cycles.php), so a machine in two slots was counted on both lines; the Line Config page allowed it.
--    Duplicates are freed first - the slot on the machine's own line is kept, else the oldest - with one audit row
--    naming each freed slot. A database without duplicates writes no row.

SET SESSION group_concat_max_len = 1000000;

ALTER TABLE equipment ADD COLUMN IF NOT EXISTS is_placeholder TINYINT(1) NOT NULL DEFAULT 0 AFTER equip_name;

INSERT INTO audit_log (module, action, entity_type, entity_id, after_json, notes)
SELECT 'cmms', 'equipment.placeholder_flag', 'equipment', 'migration-0076',
       JSON_OBJECT('marked', COUNT(*),
                   'by_name', SUM(RIGHT(IFNULL(equip_name, ''), 3) = '_ph'),
                   'by_no_uuid_in_slot', SUM(NULLIF(TRIM(IFNULL(asset_uuid, '')), '') IS NULL),
                   'ids', JSON_EXTRACT(CONCAT('[', GROUP_CONCAT(equip_id ORDER BY equip_id), ']'), '$')),
       'DR-06 / A18: the placeholder flag set once from both signs (a name ending in _ph, or no asset UUID while in a line slot)'
  FROM equipment
 WHERE is_placeholder = 0
   AND (RIGHT(IFNULL(equip_name, ''), 3) = '_ph'
        OR (NULLIF(TRIM(IFNULL(asset_uuid, '')), '') IS NULL
            AND EXISTS (SELECT 1 FROM line_equipment_slots s WHERE s.allocated_equip_id = equipment.equip_id)))
HAVING COUNT(*) > 0;

UPDATE equipment
   SET is_placeholder = 1
 WHERE is_placeholder = 0
   AND (RIGHT(IFNULL(equip_name, ''), 3) = '_ph'
        OR (NULLIF(TRIM(IFNULL(asset_uuid, '')), '') IS NULL
            AND EXISTS (SELECT 1 FROM line_equipment_slots s WHERE s.allocated_equip_id = equipment.equip_id)));

CREATE TEMPORARY TABLE tmp_0076_keep AS
SELECT s.allocated_equip_id AS equip_id,
       COALESCE(MIN(CASE WHEN s.line_id = e.line_id THEN s.slot_id END), MIN(s.slot_id)) AS keep_slot
  FROM line_equipment_slots s
  JOIN equipment e ON e.equip_id = s.allocated_equip_id
 GROUP BY s.allocated_equip_id
HAVING COUNT(*) > 1;

INSERT INTO audit_log (module, action, entity_type, entity_id, after_json, notes)
SELECT 'cmms', 'line_slot.free', 'line_equipment_slots', 'migration-0076',
       JSON_OBJECT('freed', COUNT(*)),
       CONCAT('DR-06: a machine sits in one slot; freed: ',
              GROUP_CONCAT(CONCAT('slot ', s.slot_id, ' on line ', s.line_id, ' (machine ', s.allocated_equip_id, ', kept slot ', k.keep_slot, ')')
                           ORDER BY s.slot_id SEPARATOR '; '))
  FROM line_equipment_slots s
  JOIN tmp_0076_keep k ON k.equip_id = s.allocated_equip_id
 WHERE s.slot_id <> k.keep_slot
HAVING COUNT(*) > 0;

UPDATE line_equipment_slots s
  JOIN tmp_0076_keep k ON k.equip_id = s.allocated_equip_id
   SET s.allocated_equip_id = NULL
 WHERE s.slot_id <> k.keep_slot;

DROP TEMPORARY TABLE tmp_0076_keep;

ALTER TABLE line_equipment_slots ADD UNIQUE KEY IF NOT EXISTS uq_les_allocated (allocated_equip_id);
ALTER TABLE line_equipment_slots DROP INDEX IF EXISTS fk_les_equip;
