-- 0041 - The ticket workflow becomes a choice, and a stranded ticket gets a way out.
--
-- WCC has had exactly one ticket workflow, and it is the long one:
--
--   register.php -> OPEN -> takeover "Finish job" -> PENDING -> closeout sign-off -> CLOSED
--
-- David, 2026-09-22: not every plant wants a supervisor in that loop, and some want one person to
-- log a finished job in a single pass. So the workflow becomes three modes, chosen once in the
-- Admin panel or during first-run setup:
--
--   1  one form (register_s1.php) carries the whole job and goes straight to history;
--      only an ESCALATED ticket ever appears in the active hub, and it closes under mode 2 rules
--   2  register as today, a technician takes over and finishing ARCHIVES the ticket
--   3  today's behaviour, unchanged: finishing sends it for a supervisor sign-off
--
-- Mode 3 is the default, so this migration changes no behaviour on any existing install.
--
-- The second half is what happens to tickets already in flight when the mode changes. David's
-- rule: they conclude under the new system, and where the new system cannot move them, the
-- Takeover button becomes VOID / FILL - fill in what is missing, or void the ticket with a
-- recorded who, when and why. That is what the three columns below hold.
--
-- Voiding writes status = 'VOIDED' rather than closing the ticket with a flag beside it. That is
-- deliberate and it is the whole reason this is cheap: every KPI, report and export in the
-- codebase filters `status = 'CLOSED'` (inc/kpi.php:366,373, api/get_historical_kpis.php:67,74,
-- api/tickets_export.php:44, api/export_maintenance_record.php:52, inc/daily_report_core.php,
-- inc/weekly_report_core.php, api/v1/index.php:150, api/companion/profile_achievements.php:99),
-- and _maint/active_tickets.php lists only OPEN/ESCALATED/PENDING/HOLD. A new status therefore
-- drops out of every metric and out of the hub without one of those queries being touched. A flag
-- would have required finding all of them and changing every one correctly - and a voided ticket
-- counted as a repair is exactly the kind of number nobody can later explain.
--
-- active_tickets.status is VARCHAR(50) with no CHECK constraint, so no enum can silently blank
-- here (the failure mode behind the 14 CHECK constraints added earlier this month).

ALTER TABLE `active_tickets`
    ADD COLUMN `voided_by` VARCHAR(100) NULL DEFAULT NULL
        COMMENT 'display name of whoever voided this ticket (0041)',
    ADD COLUMN `voided_at` TIMESTAMP NULL DEFAULT NULL
        COMMENT 'when it was voided, on the database clock (0041)',
    ADD COLUMN `void_reason` TEXT NULL DEFAULT NULL
        COMMENT 'why - required at the point of voiding, never blank (0041)';

-- history reads CLOSED and VOIDED together and orders by closed_at; the hub reads the live
-- statuses. One index serves both.
CREATE INDEX `idx_active_tickets_status` ON `active_tickets` (`status`);

-- The mode itself. 3 = today's behaviour, so an install that never opens the setting keeps the
-- workflow it already has.
INSERT INTO `app_settings` (`category`, `setting_key`, `setting_value`)
VALUES ('Tickets', 'ticket_workflow_mode', '3')
ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`;
