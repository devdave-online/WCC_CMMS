-- 0097 - monthly leave days are added by WCC itself, when a site switches it on (OP-110). inc/pto_monthly.php writes these.
--
--   pto_logs.period       what the entry is for: '2026-12' monthly days of that month | '2027' the balance taken into that year.
--                         NULL on every other entry. Unique per person and kind, so a month can never be credited twice.
--   pto_logs.full_amount  what the amount would be without the highest balance or the new-year limit
--   action_type 'carry'   the balance taken into a new year
--
-- The settings are app_settings rows (pto.monthly_*, pto.new_year, pto.carry_max); none = off.
-- Idempotent.

ALTER TABLE `pto_logs` MODIFY COLUMN `action_type` enum('manual_edit','replenish','consume','refund','carry') NOT NULL;
ALTER TABLE `pto_logs`
    ADD COLUMN IF NOT EXISTS `period` varchar(7) DEFAULT NULL COMMENT 'YYYY-MM monthly days, YYYY carried into that year' AFTER `amount`,
    ADD COLUMN IF NOT EXISTS `full_amount` decimal(10,2) DEFAULT NULL COMMENT 'the amount without a limit' AFTER `period`;

-- entries of the monthly job of older versions name their month in the note; the first one of a month gets it as its period
UPDATE `pto_logs` l
  JOIN (SELECT MIN(id) AS id FROM `pto_logs`
         WHERE action_type = 'replenish' AND notes REGEXP '^Monthly replenishment for month [0-9]{1,2}$'
         GROUP BY user_id, pto_year, notes HAVING SUM(period IS NOT NULL) = 0) f ON f.id = l.id
   SET l.period = CONCAT(l.pto_year, '-', LPAD(SUBSTRING_INDEX(l.notes, ' ', -1), 2, '0')), l.full_amount = l.amount;

ALTER TABLE `pto_logs` ADD UNIQUE KEY IF NOT EXISTS `uq_pto_logs_period` (`user_id`, `action_type`, `period`);
