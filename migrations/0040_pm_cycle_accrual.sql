-- 0040 - Cycle-based PM gets a source: production output advances equipment.cycle_count.
--
-- equipment.cycle_count has existed since 0029 and inc/pm_engine.php fires a schedule when the
-- counter reaches next_run_cycles, but nothing ever advanced it, so cycle-based PM could not fire
-- (finding G8, deferred by David until the rest was closed).
--
-- David's decision, 2026-09-18: production output is the source - a closed PPR WorkBlock adds its
-- quantity to every equipment allocated to a slot on that line - with a manual correction field
-- kept in the equipment vault, and BOTH unit modes available: good units (the default) or good +
-- scrap. The mode is the app_settings key `pm_cycle_unit`.
--
-- The chain that resolves a WorkBlock to equipment already exists:
--   ppr_production_logs.line_id -> ppr_lines.id -> ppr_lines.cmms_line_id
--     -> line_equipment_slots.line_id -> line_equipment_slots.allocated_equip_id -> equipment
--
-- This file adds only what accrual needs to be repeatable: a marker per WorkBlock saying it has
-- already been counted. Without it, every run would add the same output again - the kind of
-- silent double-count that ends up in a KPI nobody can explain. It is a timestamp rather than a
-- flag so the accrual can be audited ("when was this block counted?") and so a re-run after a
-- correction can be done deliberately by clearing it.

ALTER TABLE `ppr_production_logs`
    ADD COLUMN `cycles_applied_at` DATETIME NULL DEFAULT NULL
        COMMENT 'when this WorkBlock was counted into equipment.cycle_count (0040)',
    ADD COLUMN `cycles_applied_qty` DECIMAL(14,3) NULL DEFAULT NULL
        COMMENT 'how many cycles it contributed, so a correction can be reasoned about (0040)';

-- the accrual scans for closed, unvoided, not-yet-counted blocks
CREATE INDEX `idx_ppr_logs_cycles_pending` ON `ppr_production_logs` (`status`, `voided`, `cycles_applied_at`);
