-- 0100 - Yearly maintenance plan (OP-105).
--
-- pm_plan_jobs            one row per planned day of a PM schedule. pm_schedules.next_run_date stays the day the engine reads:
--                         while a schedule has open planned days it is always the earliest of them (inc/pm_plan.php keeps it so).
--                         Without rows a schedule follows its own interval, as before.
-- pm_plan_groups          named groups of workshops and lines, each with its own way of planning. None is needed.
-- pm_plan_group_members   a workshop or a line; each belongs to one group at most, and a line's own group wins.
-- pm_plan_closures        shut-down periods, for every group or for one. Plant holidays stay where they are (app_settings).
-- equipment_categories.pm_minutes   the effort of one PM job on a machine of this category, when the plan counts by category.
--
-- wo_id has no foreign key: the plan has to notice that an order is gone. Idempotent.

CREATE TABLE IF NOT EXISTS `pm_plan_groups` (
  `group_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `use_pattern` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = levels over the months, 0 = the schedules'' own intervals',
  `pattern` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT '{"level id": [months]}' CHECK (json_valid(`pattern`)),
  `spread` enum('even','line','same_day') NOT NULL DEFAULT 'even',
  `day_minutes` int(11) NOT NULL DEFAULT 0 COMMENT 'effort that fits in one day; 0 = no limit',
  PRIMARY KEY (`group_id`),
  UNIQUE KEY `uq_pm_plan_group_name` (`name`),
  CONSTRAINT `chk_pm_plan_group_pattern` CHECK (`use_pattern` IN (0, 1)),
  CONSTRAINT `chk_pm_plan_group_spread` CHECK (`spread` <> ''),
  CONSTRAINT `chk_pm_plan_group_minutes` CHECK (`day_minutes` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pm_plan_group_members` (
  `member_id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` int(11) NOT NULL,
  `workshop_id` int(11) DEFAULT NULL,
  `line_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`member_id`),
  UNIQUE KEY `uq_pm_plan_member_workshop` (`workshop_id`),
  UNIQUE KEY `uq_pm_plan_member_line` (`line_id`),
  KEY `fk_pm_plan_member_group` (`group_id`),
  CONSTRAINT `fk_pm_plan_member_group` FOREIGN KEY (`group_id`) REFERENCES `pm_plan_groups` (`group_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_plan_member_workshop` FOREIGN KEY (`workshop_id`) REFERENCES `workshops` (`workshop_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_plan_member_line` FOREIGN KEY (`line_id`) REFERENCES `production_lines` (`line_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pm_plan_closures` (
  `closure_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `date_from` date NOT NULL,
  `date_to` date NOT NULL,
  `group_id` int(11) DEFAULT NULL COMMENT 'NULL = every group',
  PRIMARY KEY (`closure_id`),
  KEY `idx_pm_plan_closures_dates` (`date_from`, `date_to`),
  KEY `fk_pm_plan_closure_group` (`group_id`),
  CONSTRAINT `fk_pm_plan_closure_group` FOREIGN KEY (`group_id`) REFERENCES `pm_plan_groups` (`group_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_plan_closure_dates` CHECK (`date_to` >= `date_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pm_plan_jobs` (
  `job_id` int(11) NOT NULL AUTO_INCREMENT,
  `schedule_id` int(11) NOT NULL,
  `due_date` date NOT NULL,
  `plan_date` date NOT NULL COMMENT 'where the plan first put it',
  `state` enum('open','ordered','done','skipped') NOT NULL DEFAULT 'open' COMMENT 'ordered = wo_id tells the rest; done = finished with a higher order, without one of its own',
  `wo_id` int(11) DEFAULT NULL,
  `reason` varchar(255) NOT NULL DEFAULT '' COMMENT 'why it was skipped, in the planner''s words',
  `reason_code` varchar(20) NOT NULL DEFAULT '' COMMENT 'skipped by the system: overtaken | gone',
  `version` int(11) NOT NULL DEFAULT 1,
  `by_hand` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'a planner moved it or set it back: a new plan leaves it alone',
  `changed_by` int(11) DEFAULT NULL,
  `changed_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`job_id`),
  UNIQUE KEY `uq_pm_plan_job_day` (`schedule_id`, `due_date`),
  UNIQUE KEY `uq_pm_plan_job_order` (`wo_id`),
  KEY `idx_pm_plan_jobs_due` (`state`, `due_date`),
  KEY `fk_pm_plan_job_by` (`changed_by`),
  CONSTRAINT `fk_pm_plan_job_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_plan_job_by` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_pm_plan_job_state` CHECK (`state` <> ''),
  CONSTRAINT `chk_pm_plan_job_order` CHECK (`state` <> 'ordered' OR `wo_id` IS NOT NULL),
  CONSTRAINT `chk_pm_plan_job_by_hand` CHECK (`by_hand` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `equipment_categories` ADD COLUMN IF NOT EXISTS `pm_minutes` int(11) DEFAULT NULL COMMENT 'effort of one PM job, for the yearly plan';
ALTER TABLE `work_orders` ADD INDEX IF NOT EXISTS `idx_wo_scheduled_date` (`scheduled_date`);
ALTER TABLE `pm_schedules` ADD INDEX IF NOT EXISTS `idx_pm_schedules_machine` (`equipment_id`);
