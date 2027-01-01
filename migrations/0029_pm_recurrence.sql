-- 0029  PM recurrence: levels, cycles, and a schedule that can actually fire
--
-- WHY. David, 2026-09-10: a PM schedule is created manually, but it "should retrigger
-- based on the defined cycle time (days / cycles) and levels (lvl 1,2,3 or 4 of
-- maintenance + customs)".
--
-- What already worked: maintenance_levels holds the levels, pm_checklists.level_id carries
-- one onto a checklist, pm_schedules stores frequency_days and a next_run_date, and
-- creating a schedule generates its first work order.
--
-- What did not, measured by _audit/functional/wf_pm.php on 2026-09-11:
--   * nothing ever FIRED a due schedule. No PM cron existed, and the only generator was
--     the manual button in _mgmt - so a schedule whose next_run_date had passed produced
--     nothing, for ever.
--   * next_run_date was written once at creation and never advanced. No UPDATE to that
--     column existed anywhere in the tree.
--   * the maintenance level did not travel from the checklist onto the generated work
--     order, so L1 Autonomous and L4 Overhaul were indistinguishable once created.
--   * cycle-based triggering had nothing to count. equipment.pm_hours_interval existed as
--     an interval with no meter behind it, and docs/chapters/13-workorders.php already
--     admitted "scheduling is driven by days".
--
-- This migration adds the columns those four gaps need. cron_pm.php does the firing.
--
-- On the cycle counter: equipment.cycle_count is a plain running total that something
-- increments - a meter reading entered by hand, an integration, or a future derivation
-- from ppr_production_logs through line_equipment_slots. The trigger does not care where
-- the number comes from, only that it goes up. next_run_cycles stores the absolute count
-- at which the schedule is next due, so a counter that is reset or replaced does not
-- silently skip a service.

-- ---------------------------------------------------------------- pm_schedules

ALTER TABLE `pm_schedules`
    ADD COLUMN IF NOT EXISTS `level_id`         INT(11)     NULL DEFAULT NULL
        COMMENT 'maintenance_levels.id - the level this service is; falls back to the checklist level',
    ADD COLUMN IF NOT EXISTS `frequency_cycles` INT(11)     NULL DEFAULT NULL
        COMMENT 'fire every N cycles of equipment.cycle_count; NULL = time-based only',
    ADD COLUMN IF NOT EXISTS `next_run_cycles`  INT(11)     NULL DEFAULT NULL
        COMMENT 'absolute equipment.cycle_count at which this is next due',
    ADD COLUMN IF NOT EXISTS `last_run_date`    DATE        NULL DEFAULT NULL
        COMMENT 'when it last generated a work order',
    ADD COLUMN IF NOT EXISTS `last_run_cycles`  INT(11)     NULL DEFAULT NULL
        COMMENT 'the counter reading when it last fired',
    ADD COLUMN IF NOT EXISTS `active`           TINYINT(1)  NOT NULL DEFAULT 1
        COMMENT 'a retired schedule stops firing without losing its history';

-- ---------------------------------------------------------------- work_orders

ALTER TABLE `work_orders`
    ADD COLUMN IF NOT EXISTS `level_id`        INT(11) NULL DEFAULT NULL
        COMMENT 'maintenance_levels.id carried from the schedule or its checklist',
    ADD COLUMN IF NOT EXISTS `pm_schedule_id`  INT(11) NULL DEFAULT NULL
        COMMENT 'the schedule that generated this, so recurrence can dedupe on open work',
    ADD COLUMN IF NOT EXISTS `trigger_reason`  VARCHAR(32) NULL DEFAULT NULL
        COMMENT 'days | cycles | manual - why this work order exists';

-- Dedupe reads (schedule, status); the badge and list already have their own indexes.
ALTER TABLE `work_orders`
    ADD INDEX IF NOT EXISTS `idx_wo_pm_schedule` (`pm_schedule_id`, `status`);

-- ---------------------------------------------------------------- equipment

ALTER TABLE `equipment`
    ADD COLUMN IF NOT EXISTS `cycle_count`         INT(11)   NOT NULL DEFAULT 0
        COMMENT 'running usage total; whatever increments it, PM triggers off it',
    ADD COLUMN IF NOT EXISTS `cycle_count_updated` TIMESTAMP NULL DEFAULT NULL
        COMMENT 'when the counter was last advanced, so a stale meter is visible';

-- Backfill: give every existing schedule a level from its checklist where it has one,
-- so nothing is left level-less just because it predates this column.
UPDATE `pm_schedules` s
   JOIN `pm_checklists` c ON c.checklist_id = s.checklist_id
    SET s.level_id = c.level_id
  WHERE s.level_id IS NULL AND c.level_id IS NOT NULL;

-- Any schedule that has a frequency but never got a next_run_date can fire from today
-- rather than never.
UPDATE `pm_schedules`
   SET `next_run_date` = DATE_ADD(CURDATE(), INTERVAL COALESCE(`frequency_days`, 30) DAY)
 WHERE `next_run_date` IS NULL;
