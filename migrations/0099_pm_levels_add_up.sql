-- 0099 - Maintenance levels that add up, checklist standards, overlaps (OP-106).
--
-- maintenance_levels.sort_order   which level is lower; a person can change it. The five shipped levels keep ids and names.
-- pm_checklist_includes           "also do level n": one row per ticked lower level. Empty at first, so nothing changes by itself.
-- pm_checklist_standards          the checklist to propose for one machine, an equipment type or a category; one per level and
--                                 target (target_key: the machine's or category's id, or the type's folded name).
-- pm_checklists.parts_list, safety_note, and the same note on the order: an order keeps what it was made with.
-- work_order_levels               the levels an order holds and the checklist each came from (is_own = 0: brought in).
-- work_orders.covered_by_wo_id    this order was closed because a higher one holds its work. Its status is Cancelled; the
--                                 figures leave it out.
-- pm_overlaps                     one row per lower job and the higher job it met: who does what, decided by whom, how it ended.
--
-- Orders are named without a foreign key: an overlap has to notice that its order is gone. checklist_data becomes
-- mediumtext: a combined order holds the tasks of several checklists. Idempotent.

ALTER TABLE `maintenance_levels` ADD COLUMN IF NOT EXISTS `sort_order` int(11) NOT NULL DEFAULT 0 COMMENT 'the order of the levels: a smaller number is a lower level' AFTER `default_days`;
UPDATE `maintenance_levels` SET `sort_order` = `id` WHERE `sort_order` = 0;

ALTER TABLE `pm_checklists`
  ADD COLUMN IF NOT EXISTS `parts_list` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'default parts: [{part_id, qty}]' CHECK (json_valid(`parts_list`)),
  ADD COLUMN IF NOT EXISTS `safety_note` text DEFAULT NULL COMMENT 'shown on top of the work order before the work starts';

CREATE TABLE IF NOT EXISTS `pm_checklist_includes` (
  `checklist_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL COMMENT 'a lower level this checklist also does',
  PRIMARY KEY (`checklist_id`, `level_id`),
  KEY `fk_pm_includes_level` (`level_id`),
  CONSTRAINT `fk_pm_includes_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`checklist_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_includes_level` FOREIGN KEY (`level_id`) REFERENCES `maintenance_levels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pm_checklist_standards` (
  `standard_id` int(11) NOT NULL AUTO_INCREMENT,
  `checklist_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL COMMENT 'the checklist''s own level, kept here for the unique key',
  `scope` enum('machine','type','category') NOT NULL,
  `equipment_id` int(11) DEFAULT NULL,
  `equipment_type` varchar(100) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `target_key` varchar(110) NOT NULL,
  PRIMARY KEY (`standard_id`),
  UNIQUE KEY `uq_pm_standard` (`scope`, `target_key`, `level_id`),
  KEY `fk_pm_standard_checklist` (`checklist_id`),
  KEY `fk_pm_standard_level` (`level_id`),
  KEY `fk_pm_standard_machine` (`equipment_id`),
  KEY `fk_pm_standard_category` (`category_id`),
  CONSTRAINT `fk_pm_standard_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`checklist_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_level` FOREIGN KEY (`level_id`) REFERENCES `maintenance_levels` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_machine` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_category` FOREIGN KEY (`category_id`) REFERENCES `equipment_categories` (`category_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_standard_scope` CHECK (`scope` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `work_orders` MODIFY COLUMN `checklist_data` mediumtext DEFAULT NULL COMMENT 'JSON array snapshot of checklist items';
ALTER TABLE `work_orders`
  ADD COLUMN IF NOT EXISTS `safety_note` text DEFAULT NULL COMMENT 'the checklists'' safety notes when the order was made',
  ADD COLUMN IF NOT EXISTS `covered_by_wo_id` int(11) DEFAULT NULL COMMENT 'closed because this higher order holds its work; status is Cancelled';
ALTER TABLE `work_orders`
  ADD INDEX IF NOT EXISTS `idx_wo_equipment` (`equipment_id`, `status`),
  ADD INDEX IF NOT EXISTS `idx_wo_covered_by` (`covered_by_wo_id`);

CREATE TABLE IF NOT EXISTS `work_order_levels` (
  `wo_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL,
  `level_name` varchar(100) NOT NULL COMMENT 'as it was called when the order was made',
  `checklist_id` int(11) DEFAULT NULL,
  `is_own` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = the order''s own level, 0 = a lower level it also does',
  PRIMARY KEY (`wo_id`, `level_id`),
  KEY `idx_wo_levels_level` (`level_id`, `is_own`),
  CONSTRAINT `fk_wo_levels_order` FOREIGN KEY (`wo_id`) REFERENCES `work_orders` (`wo_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_wo_levels_own` CHECK (`is_own` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `pm_overlaps` (
  `overlap_id` int(11) NOT NULL AUTO_INCREMENT,
  `equipment_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL COMMENT 'the lower level',
  `schedule_id` int(11) DEFAULT NULL COMMENT 'the lower schedule',
  `due_date` date NOT NULL COMMENT 'when the lower job was due',
  `covered_wo_id` int(11) DEFAULT NULL COMMENT 'the lower order, when it had been made',
  `covering_schedule_id` int(11) DEFAULT NULL,
  `covering_wo_id` int(11) DEFAULT NULL COMMENT 'NULL = the higher order is not made yet',
  `covering_date` date NOT NULL,
  `state` enum('ask','covered','separate','done','returned') NOT NULL COMMENT 'ask = waits for the planner; separate = both are done; done = finished with the higher order; returned = the lower job came back',
  `reason` varchar(20) NOT NULL DEFAULT '' COMMENT 'started | tasks | undecided | missed | cancelled | deleted | moved | late | covered',
  `extra_tasks` int(11) NOT NULL DEFAULT 0 COMMENT 'tasks of the lower checklist the higher order does not hold',
  `decided_by` int(11) DEFAULT NULL COMMENT 'NULL = decided by the setting',
  `decided_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `closed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`overlap_id`),
  KEY `idx_pm_overlaps_lower` (`schedule_id`, `state`),
  KEY `idx_pm_overlaps_covering` (`covering_wo_id`, `state`),
  KEY `idx_pm_overlaps_covered` (`covered_wo_id`),
  KEY `idx_pm_overlaps_date` (`due_date`),
  KEY `fk_pm_overlaps_higher` (`covering_schedule_id`),
  KEY `fk_pm_overlaps_machine` (`equipment_id`),
  KEY `fk_pm_overlaps_by` (`decided_by`),
  CONSTRAINT `fk_pm_overlaps_machine` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_overlaps_lower` FOREIGN KEY (`schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_overlaps_higher` FOREIGN KEY (`covering_schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_overlaps_by` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_pm_overlaps_state` CHECK (`state` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
