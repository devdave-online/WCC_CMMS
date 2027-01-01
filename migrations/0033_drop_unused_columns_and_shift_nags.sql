-- 0033 - Schema cleanup: 13 columns nothing uses, and the last table nothing writes to.
--
-- E11 (columns) and E6 (tables), decided by David 2026-09-16: "clean schema - no redundancy".
--
-- Every column below was checked two ways by _audit/check_e11_columns.php before this file
-- was written: no served code names it, and (where the table has rows) nothing has put a
-- value in it. The only references anywhere were in docker/initdb/00_wcc_demo.sql, a
-- mysqldump from 2026-08-01 that is already 17 tables behind the live schema and is itself
-- filed as a finding - it is not a reason to keep a column.
--
-- Two of these are worth naming, because they are more than dead weight:
--   equipment.parent_asset_id     a self-referencing FK, 64 of 322 rows filled - an asset
--                                 hierarchy that was modelled and never surfaced.
--   inventory_parts.manufacturer_id  an FK to vendors_suppliers, filled on every part - a
--                                 part manufacturer that nothing displays.
-- Both are dropped as agreed. If either feature is wanted later it comes back as a feature,
-- with the UI that justifies the column, rather than as a column waiting for one.
--
-- KEPT deliberately (proposed for removal, not dropped):
--   equipment.cycle_count_updated   cycle-based PM (G8) will write it.
--   schema_migrations.applied_at    the migration ledger's own audit trail.
--
-- ppr_shift_nags: per-shift reminder bookkeeping with no writer and no reader. Empty, and the last
-- table in the schema with no write path - the same class E8 dropped six of. The PPR schema
-- bootstrap does not recreate it.

ALTER TABLE `equipment` DROP FOREIGN KEY `equipment_ibfk_1`;
ALTER TABLE `equipment`
    DROP COLUMN `parent_asset_id`,
    DROP COLUMN `station_name`,
    DROP COLUMN `geo_coords`,
    DROP COLUMN `depreciation_rule`,
    DROP COLUMN `base_speed`,
    DROP COLUMN `base_temp`;

ALTER TABLE `inventory_parts` DROP FOREIGN KEY `fk_inv_vendor`;
ALTER TABLE `inventory_parts` DROP COLUMN `manufacturer_id`;

ALTER TABLE `ppcl_s_records`
    DROP COLUMN `order_id`,
    DROP COLUMN `routing_step_id`;

ALTER TABLE `ppr_production_logs`
    DROP COLUMN `order_id`,
    DROP COLUMN `signature_data`;

ALTER TABLE `production_lines` DROP COLUMN `project_code`;

ALTER TABLE `dtms_document_approvals` DROP COLUMN `action_at`;

DROP TABLE IF EXISTS `ppr_shift_nags`;
