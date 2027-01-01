-- 0054 - Equipment inventory check: a physical walk-round that confirms every machine is really there.
--
-- Brought in from the plant's field fork (migration review item F004), where it was added by a one-shot
-- ALTER script (setup_db_inventory_check.php), not a migration. The behaviour is ported, the code is not:
-- api/inventory_check.php drives it and _eam/setup_vault_equipment.php shows it.
--
-- equipment.equipment_checked_ok: 1 = found in the current check (or no check has ever run), 0 = not found
-- yet. The default is 1 so that nothing looks unchecked before a check starts and a machine registered while
-- a check is open counts as found - it was just put in front of someone. Starting a check sets every live
-- (deleted_at IS NULL) machine to 0. After an ABORTED check the zeros are left as they are, on purpose: they
-- are the record of what was not found, and the next start overwrites them anyway.
-- Changed by DR-05 (2026-10-21): a machine created while a machine check covering it is open joins that check and
-- starts at 0, not found yet (inc/inventory_checks.php invc_join_new_machine). The default still applies outside a check.
--
-- app_settings, category 'Equipment':
--   equipment_check_confirmed   '1' = no check open, '0' = a check is open. The fork's own key and meaning,
--                               kept so that a plant database which already carries the row means the same
--                               thing here (INSERT IGNORE leaves it, and its value, untouched).
--   equipment_check_started_at  when the open check began (database clock), '' when none is open
--   equipment_check_started_by  users.user_id of whoever began it, '' when none is open
--
-- Idempotent: ADD COLUMN IF NOT EXISTS (MariaDB 10.4) and INSERT IGNORE on the unique setting_key.

ALTER TABLE equipment
    ADD COLUMN IF NOT EXISTS equipment_checked_ok TINYINT(1) NOT NULL DEFAULT 1
        COMMENT 'inventory check: 1 = found (or no check ever ran), 0 = not found yet in the open check'
        CHECK (equipment_checked_ok IN (0, 1));

INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES
    ('Equipment', 'equipment_check_confirmed',  '1'),
    ('Equipment', 'equipment_check_started_at', ''),
    ('Equipment', 'equipment_check_started_by', '');
