-- 0096 - work orders: measured step times and learned targets (David 2026-12-19, ten decisions; 8 h per step 2026-12-24).
--
-- One clock per order, from Start. Each task's time runs from the tick before it (or Start) to its own tick, in seconds;
-- used as minutes rounded up. Every step of every order is logged for good. At the end of each period (1 to 12 months, set on
-- PM setup, step 6) the median of the counted steps becomes a proposal, per action code and per checklist; applied by a person,
-- it is the target of the next period. inc/wo_times.php is the only writer of these tables.
--
--   wo_step_times.flag      '' counted | long: over the limit | clock: the tick's own time could not be right | gap: another task of
--                           the order has no time, so nobody knows whose minutes these are. verdict: what a person decided on it.
--   wo_time_proposals       kept after a code or checklist is deleted: ids without foreign keys, their names beside them.
--                           checklist_id 0 = the action code itself.
--   work_orders.fast_reason why it went faster than the expected time; set = "faster than usual"
--   expected_time_mins 0    no target yet: no time check
--
-- Idempotent.

CREATE TABLE IF NOT EXISTS `wo_step_times` (
  `step_id` int(11) NOT NULL AUTO_INCREMENT,
  `wo_id` int(11) NOT NULL,
  `task_idx` smallint(5) unsigned NOT NULL COMMENT 'index in work_orders.checklist_data',
  `action_id` int(11) DEFAULT NULL COMMENT 'pm_action_codes, as it was when the order was made',
  `checklist_id` int(11) DEFAULT NULL COMMENT 'pm_checklists, the same',
  `target_mins` int(11) NOT NULL DEFAULT 0 COMMENT 'the task''s target on this order; 0 = none',
  `ticked_at` datetime NOT NULL COMMENT 'database clock',
  `secs` int(11) DEFAULT NULL COMMENT 'from the tick before (or Start); NULL = cannot be worked out',
  `user_id` int(11) DEFAULT NULL,
  `source` varchar(8) NOT NULL COMMENT 'pc | phone',
  `made_claimed` varchar(64) DEFAULT NULL COMMENT 'the time the device sent, as sent',
  `made_flag` varchar(16) NOT NULL DEFAULT '' COMMENT 'why the claimed time was not used, as client_actions.made_flag',
  `flag` varchar(8) NOT NULL DEFAULT '',
  `verdict` varchar(8) DEFAULT NULL COMMENT 'count | leave: decided by a person on a flagged step',
  `verdict_by` int(11) DEFAULT NULL,
  `verdict_at` datetime DEFAULT NULL,
  `logged_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`step_id`),
  UNIQUE KEY `uq_wo_step_times_task` (`wo_id`, `task_idx`),
  KEY `idx_wo_step_times_code` (`action_id`, `checklist_id`),
  KEY `idx_wo_step_times_flag` (`flag`, `verdict`),
  KEY `fk_wo_step_times_user` (`user_id`),
  KEY `fk_wo_step_times_verdict` (`verdict_by`),
  CONSTRAINT `fk_wo_step_times_wo` FOREIGN KEY (`wo_id`) REFERENCES `work_orders` (`wo_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_wo_step_times_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_wo_step_times_verdict` FOREIGN KEY (`verdict_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_wo_step_times_source` CHECK (`source` IN ('pc', 'phone')),
  CONSTRAINT `chk_wo_step_times_flag` CHECK (`flag` IN ('', 'long', 'clock', 'gap')),
  CONSTRAINT `chk_wo_step_times_verdict` CHECK (`verdict` IS NULL OR `verdict` IN ('count', 'leave'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `wo_time_periods` (
  `period_id` int(11) NOT NULL AUTO_INCREMENT,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL COMMENT 'the last day; moves with the period length while the period is open',
  `closed_at` datetime DEFAULT NULL COMMENT 'when its proposals were made; NULL = running',
  PRIMARY KEY (`period_id`),
  UNIQUE KEY `uq_wo_time_periods_start` (`starts_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `wo_time_proposals` (
  `proposal_id` int(11) NOT NULL AUTO_INCREMENT,
  `period_id` int(11) NOT NULL,
  `action_id` int(11) NOT NULL,
  `checklist_id` int(11) NOT NULL DEFAULT 0 COMMENT '0 = the action code itself',
  `code_label` varchar(400) NOT NULL COMMENT 'code and title when proposed',
  `checklist_label` varchar(255) NOT NULL DEFAULT '',
  `steps_counted` int(11) NOT NULL,
  `steps_left_out` int(11) NOT NULL DEFAULT 0 COMMENT 'flagged and not counted',
  `median_secs` int(11) NOT NULL,
  `min_secs` int(11) NOT NULL,
  `max_secs` int(11) NOT NULL,
  `proposed_mins` int(11) NOT NULL COMMENT 'the median, rounded up',
  `target_mins` int(11) NOT NULL DEFAULT 0 COMMENT 'the target in force when the period ended; 0 = none',
  `state` varchar(10) NOT NULL DEFAULT 'pending' COMMENT 'superseded: a later period proposed again before anybody decided',
  `applied_mins` int(11) DEFAULT NULL COMMENT 'what became the target: the proposal, or what was typed instead',
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`proposal_id`),
  UNIQUE KEY `uq_wo_time_proposals_key` (`period_id`, `action_id`, `checklist_id`),
  KEY `idx_wo_time_proposals_subject` (`action_id`, `checklist_id`),
  KEY `fk_wo_time_proposals_by` (`decided_by`),
  CONSTRAINT `fk_wo_time_proposals_period` FOREIGN KEY (`period_id`) REFERENCES `wo_time_periods` (`period_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_wo_time_proposals_by` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_wo_time_proposals_state` CHECK (`state` IN ('pending', 'applied', 'rejected', 'superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `work_orders`
    ADD COLUMN IF NOT EXISTS `closing_secs` INT(11) DEFAULT NULL COMMENT 'from the last tick to Complete' AFTER `time_source`,
    ADD COLUMN IF NOT EXISTS `fast_reason` VARCHAR(500) DEFAULT NULL COMMENT 'why it went faster than expected; set = faster than usual' AFTER `closing_secs`;

-- a new code has no target until it was measured, or somebody types one
ALTER TABLE `pm_action_codes` MODIFY COLUMN `expected_time_mins` INT(11) NOT NULL DEFAULT 0 COMMENT 'the target; 0 = not known yet';
ALTER TABLE `pm_checklist_items` MODIFY COLUMN `expected_time_mins` INT(11) NOT NULL DEFAULT 0 COMMENT 'the target in this checklist; 0 = not known yet';
