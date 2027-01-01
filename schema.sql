
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `active_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `active_tickets` (
  `ticket_id` varchar(50) NOT NULL,
  `equip_id` int(11) NOT NULL,
  `report_date` date DEFAULT NULL,
  `report_time` time DEFAULT NULL,
  `announced_by` varchar(100) DEFAULT NULL,
  `pic` varchar(100) DEFAULT NULL,
  `pic_unlisted` tinyint(1) NOT NULL DEFAULT 0,
  `fault_desc` text DEFAULT NULL,
  `priority` varchar(50) DEFAULT 'normal',
  `status` varchar(50) DEFAULT 'OPEN',
  `closed_by` varchar(100) DEFAULT 'Unknown',
  `closed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL,
  `event_class` varchar(32) NOT NULL DEFAULT 'failure' COMMENT 'Reliability event class (failure|induced|inspection|no_fault|setup|request); see inc/kpi.php',
  `remarks` text DEFAULT NULL,
  `voided_by` varchar(100) DEFAULT NULL COMMENT 'display name of whoever voided this ticket (0041)',
  `voided_at` timestamp NULL DEFAULT NULL COMMENT 'when it was voided, on the database clock (0041)',
  `void_reason` text DEFAULT NULL COMMENT 'why - required at the point of voiding, never blank (0041)',
  `backfill` tinyint(1) NOT NULL DEFAULT 0 CHECK (`backfill` in (0,1)),
  PRIMARY KEY (`ticket_id`),
  KEY `equip_id` (`equip_id`),
  KEY `idx_deleted_at` (`deleted_at`),
  KEY `idx_active_tickets_status_report` (`status`,`report_date`),
  CONSTRAINT `active_tickets_ibfk_1` FOREIGN KEY (`equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `analytics_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `analytics_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `metric_name` varchar(50) NOT NULL,
  `metric_value` decimal(10,2) NOT NULL,
  `last_updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`log_id`),
  UNIQUE KEY `metric_name` (`metric_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `app_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `app_settings` (
  `setting_id` int(11) NOT NULL AUTO_INCREMENT,
  `category` varchar(50) NOT NULL,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  PRIMARY KEY (`setting_id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `audit_log` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `module` varchar(8) NOT NULL DEFAULT 'cmms',
  `event_id` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `actor_user_id` int(11) DEFAULT NULL,
  `actor_ref` varchar(64) DEFAULT NULL,
  `username` varchar(80) DEFAULT NULL,
  `display_name` varchar(120) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `entity_type` varchar(50) NOT NULL,
  `entity_id` varchar(100) NOT NULL,
  `entity_label` varchar(255) DEFAULT NULL,
  `path_label` varchar(512) DEFAULT NULL,
  `field_name` varchar(120) DEFAULT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `before_json` longtext DEFAULT NULL CHECK (json_valid(`before_json`) or `before_json` is null),
  `after_json` longtext DEFAULT NULL CHECK (json_valid(`after_json`) or `after_json` is null),
  `summary` text DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `meta_json` longtext DEFAULT NULL,
  PRIMARY KEY (`log_id`),
  UNIQUE KEY `uq_audit_module_event` (`module`,`event_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_action` (`action`),
  KEY `idx_entity` (`entity_type`,`entity_id`),
  KEY `idx_actor` (`actor_user_id`),
  KEY `idx_audit_module` (`module`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `batch_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `batch_runs` (
  `run_id` int(11) NOT NULL AUTO_INCREMENT,
  `page` varchar(40) NOT NULL COMMENT 'equipment | toolings | parts ...',
  `action` varchar(40) NOT NULL COMMENT 'edit | retire',
  `field` varchar(64) DEFAULT NULL COMMENT 'the column an edit changed; NULL for retire',
  `actor_user_id` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `undo_until` datetime NOT NULL,
  `undone_at` datetime DEFAULT NULL,
  `item_count` int(11) NOT NULL DEFAULT 0,
  `items_json` longtext NOT NULL CHECK (json_valid(`items_json`)),
  PRIMARY KEY (`run_id`),
  KEY `idx_batch_runs_actor` (`actor_user_id`,`page`,`created_at`),
  CONSTRAINT `fk_batch_runs_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `board_members` (
  `board_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `role` varchar(8) NOT NULL DEFAULT 'member',
  `added_by` int(11) DEFAULT NULL,
  `added_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`board_id`,`user_id`),
  KEY `idx_board_members_user` (`user_id`),
  KEY `fk_board_members_adder` (`added_by`),
  CONSTRAINT `fk_board_members_adder` FOREIGN KEY (`added_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_members_board` FOREIGN KEY (`board_id`) REFERENCES `boards` (`board_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_board_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_board_members_role` CHECK (`role` in ('member','viewer'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_point_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `board_point_comments` (
  `comment_id` int(11) NOT NULL AUTO_INCREMENT,
  `point_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`comment_id`),
  KEY `idx_board_comments_point` (`point_id`,`comment_id`),
  KEY `fk_board_comments_user` (`user_id`),
  CONSTRAINT `fk_board_comments_point` FOREIGN KEY (`point_id`) REFERENCES `board_points` (`point_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_board_comments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_board_comments_body` CHECK (`body` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_point_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `board_point_links` (
  `link_id` int(11) NOT NULL AUTO_INCREMENT,
  `point_id` int(11) NOT NULL,
  `ref_type` varchar(16) NOT NULL,
  `ref_id` varchar(64) NOT NULL,
  `added_by` int(11) DEFAULT NULL,
  `added_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`link_id`),
  UNIQUE KEY `uq_board_links` (`point_id`,`ref_type`,`ref_id`),
  KEY `fk_board_links_adder` (`added_by`),
  CONSTRAINT `fk_board_links_adder` FOREIGN KEY (`added_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_links_point` FOREIGN KEY (`point_id`) REFERENCES `board_points` (`point_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_board_links_type` CHECK (`ref_type` in ('ticket','work_order','equipment','tooling','part','purchase_order','ppr_log','ppcl_record')),
  CONSTRAINT `chk_board_links_ref` CHECK (`ref_id` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_point_tasks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `board_point_tasks` (
  `task_id` int(11) NOT NULL AUTO_INCREMENT,
  `point_id` int(11) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `title` varchar(200) NOT NULL,
  `done_at` datetime DEFAULT NULL,
  `done_by` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`task_id`),
  KEY `idx_board_tasks_point` (`point_id`,`position`),
  KEY `fk_board_tasks_doer` (`done_by`),
  KEY `fk_board_tasks_creator` (`created_by`),
  CONSTRAINT `fk_board_tasks_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_tasks_doer` FOREIGN KEY (`done_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_tasks_point` FOREIGN KEY (`point_id`) REFERENCES `board_points` (`point_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_board_tasks_title` CHECK (`title` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `board_points`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `board_points` (
  `point_id` int(11) NOT NULL AUTO_INCREMENT,
  `board_id` int(11) NOT NULL,
  `seq` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `detail` text DEFAULT NULL,
  `area` varchar(60) DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'open',
  `priority` tinyint(4) NOT NULL DEFAULT 2,
  `due_date` date DEFAULT NULL,
  `author_id` int(11) DEFAULT NULL,
  `assignee_id` int(11) DEFAULT NULL,
  `locked_at` datetime DEFAULT NULL,
  `locked_by` int(11) DEFAULT NULL,
  `done_at` datetime DEFAULT NULL,
  `done_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  `version` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`point_id`),
  UNIQUE KEY `uq_board_points_seq` (`board_id`,`seq`),
  KEY `idx_board_points_status` (`board_id`,`status`),
  KEY `idx_board_points_due` (`board_id`,`due_date`),
  KEY `idx_board_points_assignee` (`assignee_id`,`status`),
  KEY `idx_board_points_author` (`author_id`),
  KEY `fk_board_points_locker` (`locked_by`),
  KEY `fk_board_points_closer` (`done_by`),
  CONSTRAINT `fk_board_points_assignee` FOREIGN KEY (`assignee_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_points_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_points_board` FOREIGN KEY (`board_id`) REFERENCES `boards` (`board_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_board_points_closer` FOREIGN KEY (`done_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_board_points_locker` FOREIGN KEY (`locked_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_board_points_status` CHECK (`status` in ('open','in_progress','done','parked')),
  CONSTRAINT `chk_board_points_priority` CHECK (`priority` between 1 and 3),
  CONSTRAINT `chk_board_points_title` CHECK (`title` <> ''),
  CONSTRAINT `chk_board_points_done` CHECK (`status` = 'done' = (`done_at` is not null)),
  CONSTRAINT `chk_board_points_lock` CHECK ((`status` <> 'in_progress' or `locked_at` is not null) and (`status` <> 'parked' or `locked_at` is null)),
  CONSTRAINT `chk_board_points_counts` CHECK (`seq` >= 1 and `version` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `boards`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `boards` (
  `board_id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(8) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(1000) DEFAULT NULL,
  `scope_type` varchar(10) NOT NULL DEFAULT 'project',
  `scope_ref` int(11) DEFAULT NULL,
  `owner_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `archived_at` datetime DEFAULT NULL,
  `next_seq` int(11) NOT NULL DEFAULT 1,
  `rev` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`board_id`),
  UNIQUE KEY `uq_boards_code` (`code`),
  KEY `idx_boards_owner` (`owner_id`),
  KEY `idx_boards_scope` (`scope_type`,`scope_ref`),
  KEY `fk_boards_creator` (`created_by`),
  CONSTRAINT `fk_boards_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_boards_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_boards_code` CHECK (char_length(`code`) between 2 and 8),
  CONSTRAINT `chk_boards_name` CHECK (`name` <> ''),
  CONSTRAINT `chk_boards_scope` CHECK (`scope_type` in ('workshop','line','project','other')),
  CONSTRAINT `chk_boards_ref` CHECK (`scope_type` in ('workshop','line') = (`scope_ref` is not null)),
  CONSTRAINT `chk_boards_counts` CHECK (`next_seq` >= 1 and `rev` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `client_actions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `client_actions` (
  `client_action_id` varchar(64) NOT NULL,
  `user_id` int(11) NOT NULL,
  `device_id` int(11) DEFAULT NULL,
  `sync_id` varchar(64) DEFAULT NULL,
  `left_unsent` tinyint(1) NOT NULL DEFAULT 0,
  `kind` varchar(40) NOT NULL,
  `state` varchar(10) NOT NULL DEFAULT 'pending',
  `made_at` datetime DEFAULT NULL,
  `made_claimed` varchar(64) DEFAULT NULL,
  `made_flag` varchar(16) NOT NULL DEFAULT '',
  `entity_type` varchar(30) DEFAULT NULL,
  `entity_id` varchar(64) DEFAULT NULL,
  `after_state` varchar(10) DEFAULT NULL,
  `late_why` varchar(12) DEFAULT NULL,
  `http_code` smallint(6) DEFAULT NULL,
  `response` mediumtext DEFAULT NULL,
  `request` mediumtext DEFAULT NULL,
  `received_at` datetime NOT NULL DEFAULT current_timestamp(),
  `done_at` datetime DEFAULT NULL,
  `dismissed_at` datetime DEFAULT NULL,
  `dismissed_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`client_action_id`),
  KEY `idx_client_actions_user` (`user_id`,`received_at`),
  KEY `idx_client_actions_entity` (`entity_type`,`entity_id`),
  KEY `idx_client_actions_review` (`dismissed_at`,`http_code`,`received_at`),
  KEY `idx_client_actions_late` (`user_id`,`late_why`,`received_at`),
  KEY `fk_client_actions_dismissed` (`dismissed_by`),
  CONSTRAINT `fk_client_actions_dismissed` FOREIGN KEY (`dismissed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_client_actions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_client_actions_flag` CHECK (`made_flag` in ('','future','before_report','before_start','unreadable')),
  CONSTRAINT `chk_client_actions_after` CHECK (`after_state` is null or `after_state` in ('closed','voided','completed','cancelled','missed','superseded','refused')),
  CONSTRAINT `chk_client_actions_state` CHECK (`state` in ('pending','done','parked')),
  CONSTRAINT `chk_client_actions_late` CHECK (`late_why` is null or `late_why` in ('after_close','left_unsent','over_hour','duplicate'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `currencies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `currencies` (
  `currency_code` char(3) NOT NULL,
  `label` varchar(60) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `approve_limit` decimal(14,2) DEFAULT NULL COMMENT 'auto-approve limit in this currency (per-currency mode), NULL = always a person',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`currency_code`),
  KEY `fk_currencies_user` (`created_by`),
  CONSTRAINT `fk_currencies_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_currencies_code` CHECK (cast(`currency_code` as char charset binary) regexp '^[A-Z]{3}$'),
  CONSTRAINT `chk_currencies_limit` CHECK (`approve_limit` is null or `approve_limit` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `department_budget_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `department_budget_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `dept_id` int(11) NOT NULL,
  `action_type` varchar(50) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `notes` text DEFAULT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `dept_id` (`dept_id`),
  KEY `changed_by` (`changed_by`),
  CONSTRAINT `department_budget_logs_ibfk_1` FOREIGN KEY (`dept_id`) REFERENCES `departments` (`dept_id`) ON DELETE CASCADE,
  CONSTRAINT `department_budget_logs_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `departments` (
  `dept_id` int(11) NOT NULL AUTO_INCREMENT,
  `dept_name` varchar(100) NOT NULL,
  `budget_allocated` decimal(12,2) DEFAULT 0.00,
  `budget_consumed` decimal(12,2) DEFAULT 0.00,
  PRIMARY KEY (`dept_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `donation_prompt_prefs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `donation_prompt_prefs` (
  `user_id` int(11) NOT NULL,
  `status` enum('shown','snoozed','dismissed') NOT NULL DEFAULT 'shown',
  `snooze_until` datetime DEFAULT NULL,
  `last_action` varchar(40) DEFAULT NULL COMMENT 'coffee | coffee_snooze | no_coffee',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_donation_prompt_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_donation_prompt_pref_status` CHECK (`status` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `equipment`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment` (
  `equip_id` int(11) NOT NULL AUTO_INCREMENT,
  `asset_uuid` varchar(36) DEFAULT NULL,
  `oem_brand` varchar(100) DEFAULT NULL,
  `oem_model` varchar(100) DEFAULT NULL,
  `oem_serial` varchar(100) DEFAULT NULL,
  `equip_name` varchar(100) NOT NULL,
  `is_placeholder` tinyint(1) NOT NULL DEFAULT 0,
  `category` varchar(100) DEFAULT NULL,
  `criticality` enum('A','B','C') DEFAULT 'B',
  `equipment_type` varchar(100) DEFAULT NULL,
  `plant_name` varchar(100) DEFAULT NULL,
  `building_nr` varchar(50) DEFAULT NULL,
  `workshop_name` varchar(100) DEFAULT NULL,
  `line_name` varchar(100) DEFAULT NULL,
  `date_of_purchase` date DEFAULT NULL,
  `vendor_id` int(11) DEFAULT NULL,
  `po_value` decimal(12,2) DEFAULT 0.00,
  `fat_date` date DEFAULT NULL,
  `sat_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 0,
  `lifecycle_years` int(11) DEFAULT 10,
  `warranty_expiry` date DEFAULT NULL,
  `eol_date` date DEFAULT NULL,
  `base_pressure` varchar(50) DEFAULT NULL,
  `base_voltage` varchar(50) DEFAULT NULL,
  `pm_hours_interval` int(11) DEFAULT NULL,
  `pm_days_interval` int(11) DEFAULT NULL,
  `last_pm_date` date DEFAULT NULL,
  `loto_protocol` text DEFAULT NULL,
  `sop_link` varchar(255) DEFAULT NULL,
  `technical_details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`technical_details`)),
  `workshop_id` int(11) DEFAULT NULL,
  `line_id` int(11) DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `asset_purchase_id` varchar(100) DEFAULT NULL,
  `legacy_code` varchar(100) DEFAULT NULL,
  `cycle_count` int(11) NOT NULL DEFAULT 0 COMMENT 'running usage total; whatever increments it, PM triggers off it',
  `cycle_count_updated` timestamp NULL DEFAULT NULL COMMENT 'when the counter was last advanced, so a stale meter is visible',
  `equipment_checked_ok` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'inventory check: 1 = found (or no check ever ran), 0 = not found yet in the open check' CHECK (`equipment_checked_ok` in (0,1)),
  `start_limit` varchar(16) DEFAULT NULL CHECK (`start_limit` is null or `start_limit` in ('none','prev_close')),
  PRIMARY KEY (`equip_id`),
  KEY `idx_deleted_at` (`deleted_at`),
  CONSTRAINT `chk_equipment_criticality` CHECK (`criticality` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `equipment_bom`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_bom` (
  `bom_id` int(11) NOT NULL AUTO_INCREMENT,
  `equip_id` int(11) NOT NULL,
  `part_id` int(11) NOT NULL,
  `quantity` int(11) DEFAULT 1,
  PRIMARY KEY (`bom_id`),
  UNIQUE KEY `unique_bom_part` (`equip_id`,`part_id`),
  CONSTRAINT `equipment_bom_ibfk_1` FOREIGN KEY (`equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `equipment_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_categories` (
  `category_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `name_key` char(64) NOT NULL COMMENT 'SHA2(name, 256): the exact spelling, once',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = retired: stays on its machines, not offered',
  `created_by` int(11) DEFAULT NULL COMMENT 'NULL = taken over from the machines',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  `pm_minutes` int(11) DEFAULT NULL COMMENT 'effort of one PM job, for the yearly plan',
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uq_equipment_categories_key` (`name_key`),
  KEY `idx_equipment_categories_name` (`name`),
  KEY `fk_equipment_categories_by` (`created_by`),
  CONSTRAINT `fk_equipment_categories_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_equipment_categories_active` CHECK (`is_active` in (0,1)),
  CONSTRAINT `chk_equipment_categories_name` CHECK (`name` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `equipment_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_documents` (
  `doc_id` int(11) NOT NULL AUTO_INCREMENT,
  `equip_id` int(11) NOT NULL,
  `doc_title` varchar(255) NOT NULL,
  `doc_type` varchar(50) DEFAULT 'SOP' COMMENT 'SOP, Manual, Diagram, etc.',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path inside _doc/',
  `uploaded_by` varchar(100) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`doc_id`),
  KEY `fk_equip_docs_equip_id` (`equip_id`),
  CONSTRAINT `fk_equip_docs_equip_id` FOREIGN KEY (`equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `equipment_status_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `equipment_status_history` (
  `history_id` int(11) NOT NULL AUTO_INCREMENT,
  `equip_id` int(11) NOT NULL,
  `in_service` tinyint(1) NOT NULL COMMENT '1 = the Active box ticked and not retired, from changed_at until the next row of the machine',
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp() COMMENT 'database clock; 2000-01-01 on a baseline row = as far back as any period',
  `source` varchar(16) NOT NULL COMMENT 'baseline | vault | batch | rest | retire | restore | import',
  PRIMARY KEY (`history_id`),
  KEY `idx_esh_machine_time` (`equip_id`,`changed_at`,`history_id`),
  CONSTRAINT `fk_esh_equip` FOREIGN KEY (`equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_esh_in_service` CHECK (`in_service` in (0,1)),
  CONSTRAINT `chk_esh_source` CHECK (`source` in ('baseline','vault','batch','rest','retire','restore','import'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `exchange_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `exchange_rates` (
  `rate_id` int(11) NOT NULL AUTO_INCREMENT,
  `currency_code` char(3) NOT NULL,
  `plant_currency` char(3) NOT NULL COMMENT 'the plant currency the rate converts into, when it was entered',
  `rate` decimal(20,10) NOT NULL COMMENT '1 currency_code = rate plant_currency',
  `effective_date` date NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `entered_by` int(11) DEFAULT NULL,
  `entered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`rate_id`),
  KEY `idx_fx_in_force` (`currency_code`,`plant_currency`,`effective_date`,`rate_id`),
  KEY `fk_fx_plant` (`plant_currency`),
  KEY `fk_fx_user` (`entered_by`),
  CONSTRAINT `fk_fx_currency` FOREIGN KEY (`currency_code`) REFERENCES `currencies` (`currency_code`),
  CONSTRAINT `fk_fx_plant` FOREIGN KEY (`plant_currency`) REFERENCES `currencies` (`currency_code`),
  CONSTRAINT `fk_fx_user` FOREIGN KEY (`entered_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_fx_rate` CHECK (`rate` > 0),
  CONSTRAINT `chk_fx_pair` CHECK (`currency_code` <> `plant_currency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_check_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `inventory_check_items` (
  `item_id` int(11) NOT NULL AUTO_INCREMENT,
  `check_id` int(11) NOT NULL,
  `equip_id` int(11) DEFAULT NULL,
  `part_id` int(11) DEFAULT NULL,
  `label` varchar(255) NOT NULL DEFAULT '' COMMENT 'machine name / part name and code at start',
  `location` varchar(255) NOT NULL DEFAULT '' COMMENT 'workshop / line, or the store location, at start',
  `state` enum('pending','found','missing','counted','awaiting_approval','approved') NOT NULL DEFAULT 'pending',
  `done_by` int(11) DEFAULT NULL COMMENT 'who confirmed / marked missing / counted',
  `done_at` datetime DEFAULT NULL,
  `missing_comment` varchar(500) DEFAULT NULL,
  `ticket_id` varchar(50) DEFAULT NULL COMMENT 'the follow-up ticket raised when a machine was marked missing',
  `expected_qty` int(11) DEFAULT NULL COMMENT 'stock_level at the moment the count was submitted',
  `counted_qty` int(11) DEFAULT NULL,
  `difference` int(11) DEFAULT NULL COMMENT 'counted - expected',
  `tolerance_pct` decimal(5,2) DEFAULT NULL COMMENT 'the part tolerance used for this count',
  `within_tolerance` tinyint(1) DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `ledger_id` int(11) DEFAULT NULL COMMENT 'inventory_ledger row written on approval',
  PRIMARY KEY (`item_id`),
  UNIQUE KEY `uq_invc_item_equip` (`check_id`,`equip_id`),
  UNIQUE KEY `uq_invc_item_part` (`check_id`,`part_id`),
  KEY `idx_invc_item_equip` (`equip_id`),
  KEY `idx_invc_item_part` (`part_id`),
  KEY `idx_invc_item_ticket` (`ticket_id`),
  CONSTRAINT `fk_invc_item_check` FOREIGN KEY (`check_id`) REFERENCES `inventory_checks` (`check_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_invc_item_one` CHECK (`equip_id` is null <> (`part_id` is null)),
  CONSTRAINT `chk_invc_item_state` CHECK (`state` <> ''),
  CONSTRAINT `chk_invc_item_missing` CHECK (`state` <> 'missing' or `ticket_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_checks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `inventory_checks` (
  `check_id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` enum('machines','parts') NOT NULL,
  `scope_type` enum('plant','workshop','line') NOT NULL DEFAULT 'plant',
  `scope_id` int(11) DEFAULT NULL COMMENT 'workshops.workshop_id or production_lines.line_id; NULL for the whole plant',
  `scope_label` varchar(255) NOT NULL DEFAULT '' COMMENT 'the scope name at start, for the history',
  `note` varchar(255) DEFAULT NULL,
  `status` enum('open','closed','expired','aborted') NOT NULL DEFAULT 'open',
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `started_by` int(11) DEFAULT NULL,
  `ends_at` datetime NOT NULL COMMENT 'end of the time window, set at start (database clock)',
  `ended_at` datetime DEFAULT NULL,
  `ended_by` int(11) DEFAULT NULL COMMENT 'NULL when the window expired',
  `origin` varchar(20) DEFAULT NULL COMMENT 'legacy_0054 for a check carried over from the old single global check',
  PRIMARY KEY (`check_id`),
  KEY `idx_invc_status` (`status`,`kind`),
  KEY `idx_invc_ends` (`ends_at`),
  CONSTRAINT `chk_invc_kind` CHECK (`kind` <> ''),
  CONSTRAINT `chk_invc_scope` CHECK (`scope_type` <> '' and (`scope_type` = 'plant' or `scope_id` is not null)),
  CONSTRAINT `chk_invc_status` CHECK (`status` <> ''),
  CONSTRAINT `chk_invc_window` CHECK (`ends_at` > `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_ledger`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `inventory_ledger` (
  `ledger_id` int(11) NOT NULL AUTO_INCREMENT,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `part_id` int(11) NOT NULL,
  `change_qty` int(11) NOT NULL COMMENT 'positive for receipts, negative for consumption',
  `reason` varchar(100) NOT NULL COMMENT 'e.g. wo_consume, ticket_action, po_receipt, adjustment',
  `reference_type` varchar(50) DEFAULT NULL COMMENT 'work_orders, active_tickets, purchase_orders',
  `reference_id` varchar(100) DEFAULT NULL,
  `action_id` int(11) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`ledger_id`),
  KEY `idx_part` (`part_id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_reason` (`reason`),
  KEY `idx_ledger_action` (`action_id`),
  CONSTRAINT `fk_ledger_part` FOREIGN KEY (`part_id`) REFERENCES `inventory_parts` (`part_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `inventory_parts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `inventory_parts` (
  `part_id` int(11) NOT NULL AUTO_INCREMENT,
  `part_name` varchar(100) NOT NULL,
  `internal_code` varchar(50) NOT NULL,
  `stock_level` int(11) NOT NULL DEFAULT 0,
  `minimum_threshold` int(11) NOT NULL DEFAULT 5,
  `cost_per_unit` decimal(10,2) NOT NULL DEFAULT 0.00,
  `vendor_sku` varchar(100) DEFAULT NULL,
  `standardized_desc` varchar(255) DEFAULT NULL,
  `oem_name` varchar(100) DEFAULT NULL,
  `oem_part_number` varchar(100) DEFAULT NULL,
  `supersession_sku` varchar(100) DEFAULT NULL,
  `maximum_stock` int(11) DEFAULT 0,
  `standard_lead_time` int(11) DEFAULT 0,
  `expedited_lead_time` int(11) DEFAULT 0,
  `moq` int(11) DEFAULT 1,
  `uom` varchar(50) DEFAULT 'Each',
  `currency` varchar(10) DEFAULT 'USD',
  `price_expiration` date DEFAULT NULL,
  `eol_date` date DEFAULT NULL,
  `shelf_life_months` int(11) DEFAULT 0,
  `material_spec` varchar(255) DEFAULT NULL,
  `compliance_docs` text DEFAULT NULL,
  `warehouse_id` int(11) DEFAULT NULL,
  `aisle` varchar(50) DEFAULT NULL,
  `rack` varchar(50) DEFAULT NULL,
  `shelf` varchar(50) DEFAULT NULL,
  `bin_code` varchar(50) DEFAULT NULL,
  `auto_reorder` tinyint(1) DEFAULT 0,
  `primary_vendor_id` int(11) DEFAULT NULL,
  `serial_number` varchar(100) DEFAULT NULL,
  `batch_lot` varchar(100) DEFAULT NULL,
  `part_condition` enum('New','Refurbished','Defective','Awaiting QA') DEFAULT 'New',
  `lifecycle_status` enum('Active','Phasing Out','Obsolete') DEFAULT 'Active',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `count_tolerance_pct` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'stock count: % a count may differ from the expected quantity and still be accepted (0 = exact)' CHECK (`count_tolerance_pct` >= 0 and `count_tolerance_pct` <= 100),
  PRIMARY KEY (`part_id`),
  UNIQUE KEY `internal_code` (`internal_code`),
  KEY `idx_deleted_at` (`deleted_at`),
  CONSTRAINT `chk_inventory_parts_lifecycle_status` CHECK (`lifecycle_status` <> ''),
  CONSTRAINT `chk_inventory_parts_part_condition` CHECK (`part_condition` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `line_equipment_slots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `line_equipment_slots` (
  `slot_id` int(11) NOT NULL AUTO_INCREMENT,
  `line_id` int(11) NOT NULL,
  `slot_name` varchar(100) NOT NULL,
  `equipment_type` varchar(100) DEFAULT NULL,
  `display_order` int(11) DEFAULT 0,
  `allocated_equip_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`slot_id`),
  UNIQUE KEY `uq_les_allocated` (`allocated_equip_id`),
  KEY `fk_les_line` (`line_id`),
  CONSTRAINT `fk_les_equip` FOREIGN KEY (`allocated_equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_les_line` FOREIGN KEY (`line_id`) REFERENCES `production_lines` (`line_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `maintenance_levels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `maintenance_levels` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `level_name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `default_days` int(11) NOT NULL DEFAULT 30,
  `sort_order` int(11) NOT NULL DEFAULT 0 COMMENT 'the order of the levels: a smaller number is a lower level',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `module_api_keys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `module_api_keys` (
  `module` varchar(8) NOT NULL,
  `id` varchar(64) NOT NULL,
  `name` varchar(120) NOT NULL,
  `key_prefix` varchar(16) NOT NULL DEFAULT '',
  `key_hash` varchar(64) NOT NULL,
  `permissions_json` longtext DEFAULT NULL,
  `project_ids_json` longtext DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` varchar(40) DEFAULT NULL,
  `last_used_at` varchar(40) DEFAULT NULL,
  `created_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`module`,`id`),
  KEY `idx_mak_hash` (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `module_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `module_attachments` (
  `module` varchar(8) NOT NULL,
  `id` varchar(64) NOT NULL,
  `entity_type` varchar(64) NOT NULL,
  `entity_id` varchar(64) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `mime` varchar(120) DEFAULT NULL,
  `size_bytes` int(10) unsigned NOT NULL DEFAULT 0,
  `note` varchar(500) DEFAULT NULL,
  `uploaded_by` varchar(64) DEFAULT NULL,
  `uploaded_by_name` varchar(120) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`module`,`id`),
  KEY `idx_matt_entity` (`module`,`entity_type`,`entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `module_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `module_sessions` (
  `module` varchar(8) NOT NULL,
  `token` varchar(64) NOT NULL,
  `user_id` varchar(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`module`,`token`),
  KEY `idx_msess_user` (`module`,`user_id`),
  KEY `idx_msess_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `module_webhook_deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `module_webhook_deliveries` (
  `module` varchar(8) NOT NULL,
  `id` varchar(64) NOT NULL,
  `webhook_id` varchar(64) NOT NULL,
  `event` varchar(80) NOT NULL,
  `payload_json` longtext DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `status_code` int(11) DEFAULT NULL,
  `response_snippet` varchar(500) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`module`,`id`),
  KEY `idx_mwd_hook` (`module`,`webhook_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `module_webhooks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `module_webhooks` (
  `module` varchar(8) NOT NULL,
  `id` varchar(64) NOT NULL,
  `name` varchar(120) NOT NULL,
  `url` text NOT NULL,
  `secret` varchar(128) DEFAULT NULL,
  `events_json` longtext DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` varchar(40) DEFAULT NULL,
  `last_fired_at` varchar(40) DEFAULT NULL,
  `last_status_code` int(11) DEFAULT NULL,
  `last_error` text DEFAULT NULL,
  `created_by` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`module`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'system',
  `message` text NOT NULL,
  `msg_key` varchar(100) DEFAULT NULL,
  `msg_vars` longtext DEFAULT NULL CHECK (`msg_vars` is null or json_valid(`msg_vars`)),
  `link` varchar(255) DEFAULT NULL,
  `severity` varchar(10) NOT NULL DEFAULT 'info',
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `idx_notif_user_read` (`user_id`,`is_read`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_assignments` (
  `assignment_id` int(11) NOT NULL AUTO_INCREMENT,
  `version_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `kind` enum('read','practical') NOT NULL DEFAULT 'read',
  `source` enum('manual','retraining','carried','migrated') NOT NULL DEFAULT 'manual',
  `status` enum('open','signed','voided') NOT NULL DEFAULT 'open',
  `due_on` date DEFAULT NULL,
  `assigned_by` int(11) DEFAULT NULL,
  `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime DEFAULT NULL,
  `legacy_dtms_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`assignment_id`),
  UNIQUE KEY `uq_pcm_asg` (`version_id`,`user_id`,`kind`),
  KEY `idx_pcm_asg_user` (`user_id`,`status`),
  CONSTRAINT `fk_pcm_asg_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pcm_asg_ver` FOREIGN KEY (`version_id`) REFERENCES `pcm_doc_versions` (`version_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_credential_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_credential_types` (
  `type_id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category` varchar(80) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `validity_months` smallint(6) DEFAULT NULL,
  `evidence_required` tinyint(1) NOT NULL DEFAULT 1,
  `approval_required` tinyint(1) NOT NULL DEFAULT 1,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`type_id`),
  UNIQUE KEY `uq_pcm_ct_code` (`code`),
  CONSTRAINT `chk_pcm_ct_validity` CHECK (`validity_months` is null or `validity_months` between 1 and 240)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_credentials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_credentials` (
  `credential_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  `status` enum('pending','active','rejected','revoked','superseded') NOT NULL DEFAULT 'pending',
  `issued_on` date NOT NULL,
  `expires_on` date DEFAULT NULL,
  `reference` varchar(100) DEFAULT NULL,
  `issuer` varchar(150) DEFAULT NULL,
  `evidence_file` varchar(80) DEFAULT NULL,
  `evidence_name` varchar(200) DEFAULT NULL,
  `evidence_mime` varchar(60) DEFAULT NULL,
  `evidence_size` int(11) DEFAULT NULL,
  `evidence_sha256` char(64) DEFAULT NULL,
  `submitted_by` int(11) DEFAULT NULL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_note` varchar(255) DEFAULT NULL,
  `supersedes_id` int(11) DEFAULT NULL,
  `revoked_by` int(11) DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoke_reason` varchar(255) DEFAULT NULL,
  `warned_stage` smallint(6) DEFAULT NULL,
  PRIMARY KEY (`credential_id`),
  KEY `idx_pcm_cred_user` (`user_id`,`status`),
  KEY `idx_pcm_cred_type` (`type_id`,`status`),
  KEY `idx_pcm_cred_expiry` (`status`,`expires_on`),
  KEY `fk_pcm_cred_supersedes` (`supersedes_id`),
  KEY `fk_pcm_cred_submitter` (`submitted_by`),
  KEY `fk_pcm_cred_decider` (`decided_by`),
  KEY `fk_pcm_cred_revoker` (`revoked_by`),
  CONSTRAINT `fk_pcm_cred_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pcm_cred_revoker` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pcm_cred_submitter` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pcm_cred_supersedes` FOREIGN KEY (`supersedes_id`) REFERENCES `pcm_credentials` (`credential_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pcm_cred_type` FOREIGN KEY (`type_id`) REFERENCES `pcm_credential_types` (`type_id`),
  CONSTRAINT `fk_pcm_cred_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_cred_dates` CHECK (`expires_on` is null or `expires_on` >= `issued_on`),
  CONSTRAINT `chk_pcm_cred_revoke` CHECK (`status` <> 'revoked' or `revoke_reason` is not null and `revoke_reason` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_doc_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_doc_comments` (
  `comment_id` int(11) NOT NULL AUTO_INCREMENT,
  `version_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `body` text NOT NULL,
  `resolved` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`comment_id`),
  KEY `idx_pcm_dc_ver` (`version_id`),
  CONSTRAINT `fk_pcm_dc_ver` FOREIGN KEY (`version_id`) REFERENCES `pcm_doc_versions` (`version_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_doc_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_doc_images` (
  `image_id` int(11) NOT NULL AUTO_INCREMENT,
  `version_id` int(11) NOT NULL,
  `file` varchar(80) NOT NULL,
  `sha256` char(64) NOT NULL,
  `mime` varchar(40) NOT NULL,
  `bytes` int(11) NOT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`image_id`),
  KEY `idx_pcm_dimg_ver` (`version_id`),
  KEY `idx_pcm_dimg_file` (`file`),
  CONSTRAINT `fk_pcm_dimg_ver` FOREIGN KEY (`version_id`) REFERENCES `pcm_doc_versions` (`version_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_doc_skills`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_doc_skills` (
  `version_id` int(11) NOT NULL,
  `skill_id` int(11) NOT NULL,
  `level` tinyint(4) NOT NULL DEFAULT 1,
  PRIMARY KEY (`version_id`,`skill_id`),
  KEY `idx_pcm_docsk_skill` (`skill_id`),
  CONSTRAINT `fk_pcm_docsk_skill` FOREIGN KEY (`skill_id`) REFERENCES `pcm_skills` (`skill_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pcm_docsk_ver` FOREIGN KEY (`version_id`) REFERENCES `pcm_doc_versions` (`version_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_docsk_level` CHECK (`level` between 1 and 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_doc_versions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_doc_versions` (
  `version_id` int(11) NOT NULL AUTO_INCREMENT,
  `document_id` int(11) NOT NULL,
  `major` smallint(6) NOT NULL DEFAULT 0,
  `minor` smallint(6) NOT NULL DEFAULT 1,
  `status` enum('draft','review','approved','superseded','withdrawn') NOT NULL DEFAULT 'draft',
  `content` longtext DEFAULT NULL,
  `content_hash` char(64) DEFAULT NULL,
  `change_note` varchar(500) DEFAULT NULL,
  `requires_retraining` tinyint(1) NOT NULL DEFAULT 0,
  `has_evaluation` tinyint(1) NOT NULL DEFAULT 0,
  `review_note` varchar(500) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `submitted_by` int(11) DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `legacy_dtms_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`version_id`),
  UNIQUE KEY `uq_pcm_ver_number` (`document_id`,`major`,`minor`),
  KEY `idx_pcm_ver_status` (`status`),
  CONSTRAINT `fk_pcm_ver_doc` FOREIGN KEY (`document_id`) REFERENCES `pcm_documents` (`document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_documents` (
  `document_id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `title` varchar(200) NOT NULL,
  `doc_type` enum('document','procedure','work_instruction','training_session') NOT NULL DEFAULT 'document',
  `owner_id` int(11) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `legacy_dtms_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`document_id`),
  UNIQUE KEY `uq_pcm_doc_code` (`code`),
  UNIQUE KEY `uq_pcm_doc_legacy` (`legacy_dtms_id`),
  KEY `fk_pcm_doc_owner` (`owner_id`),
  CONSTRAINT `fk_pcm_doc_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_experience`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_experience` (
  `user_id` int(11) NOT NULL,
  `skill_id` int(11) NOT NULL,
  `minutes` int(11) NOT NULL DEFAULT 0,
  `estimated_minutes` int(11) NOT NULL DEFAULT 0,
  `recent_minutes` int(11) NOT NULL DEFAULT 0,
  `unmapped_minutes` int(11) NOT NULL DEFAULT 0,
  `actions` int(11) NOT NULL DEFAULT 0,
  `last_activity` datetime DEFAULT NULL,
  `notified_level` tinyint(4) DEFAULT NULL,
  `computed_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`,`skill_id`),
  KEY `idx_pcm_exp_skill` (`skill_id`,`minutes`),
  CONSTRAINT `fk_pcm_exp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_exp_nonneg` CHECK (`minutes` >= 0 and `estimated_minutes` >= 0 and `recent_minutes` >= 0 and `unmapped_minutes` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_gate_overrides`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_gate_overrides` (
  `override_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `scope_type` enum('equipment','line','workshop','process') NOT NULL,
  `scope_ref` varchar(100) NOT NULL,
  `valid_from` datetime NOT NULL DEFAULT current_timestamp(),
  `valid_until` datetime NOT NULL,
  `reason` varchar(255) NOT NULL,
  `granted_by` int(11) NOT NULL,
  `granted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `revoked_at` datetime DEFAULT NULL,
  `revoked_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`override_id`),
  KEY `idx_pcm_gate_user` (`user_id`),
  KEY `idx_pcm_gate_scope` (`scope_type`,`scope_ref`),
  CONSTRAINT `fk_pcm_gate_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_gate_scope` CHECK (`scope_type` <> '' and `scope_ref` <> ''),
  CONSTRAINT `chk_pcm_gate_window` CHECK (`valid_until` > `valid_from`),
  CONSTRAINT `chk_pcm_gate_reason` CHECK (trim(`reason`) <> ''),
  CONSTRAINT `chk_pcm_gate_not_self` CHECK (`granted_by` <> `user_id`),
  CONSTRAINT `chk_pcm_gate_revoke` CHECK (`revoked_at` is null = (`revoked_by` is null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_person_skills`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_person_skills` (
  `user_id` int(11) NOT NULL,
  `skill_id` int(11) NOT NULL,
  `level` tinyint(4) NOT NULL DEFAULT 0,
  `requested_level` tinyint(4) DEFAULT NULL,
  `requested_at` datetime DEFAULT NULL,
  `assessed_by` int(11) DEFAULT NULL,
  `assessed_at` datetime DEFAULT NULL,
  `valid_until` date DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`user_id`,`skill_id`),
  KEY `idx_pcm_ps_skill` (`skill_id`,`level`),
  CONSTRAINT `fk_pcm_ps_skill` FOREIGN KEY (`skill_id`) REFERENCES `pcm_skills` (`skill_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pcm_ps_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_ps_level` CHECK (`level` between 0 and 4),
  CONSTRAINT `chk_pcm_ps_req` CHECK (`requested_level` is null or `requested_level` between 1 and 4)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_responsibilities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_responsibilities` (
  `resp_id` int(11) NOT NULL AUTO_INCREMENT,
  `scope_type` enum('workshop','line','equipment','equipment_category','process','pm_plan') NOT NULL,
  `scope_ref` varchar(100) NOT NULL,
  `user_id` int(11) NOT NULL,
  `raci` enum('R','A','C','I') NOT NULL,
  `is_backup` tinyint(1) NOT NULL DEFAULT 0,
  `valid_from` date DEFAULT NULL,
  `valid_to` date DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`resp_id`),
  UNIQUE KEY `uq_pcm_resp` (`scope_type`,`scope_ref`,`user_id`,`raci`),
  KEY `idx_pcm_resp_user` (`user_id`),
  CONSTRAINT `fk_pcm_resp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pcm_resp_scope` CHECK (`scope_type` <> '' and `scope_ref` <> ''),
  CONSTRAINT `chk_pcm_resp_raci` CHECK (`raci` <> ''),
  CONSTRAINT `chk_pcm_resp_dates` CHECK (`valid_to` is null or `valid_from` is null or `valid_to` >= `valid_from`),
  CONSTRAINT `chk_pcm_resp_backup` CHECK (`is_backup` = 0 or `raci` in ('R','A'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_signatures`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_signatures` (
  `signature_id` int(11) NOT NULL AUTO_INCREMENT,
  `version_id` int(11) NOT NULL,
  `assignment_id` int(11) DEFAULT NULL,
  `user_id` int(11) NOT NULL,
  `meaning` enum('read','trainer','review','approval') NOT NULL,
  `intent` varchar(255) NOT NULL,
  `printed_name` varchar(150) NOT NULL,
  `signed_at` datetime NOT NULL,
  `content_hash` char(64) DEFAULT NULL,
  `signature_image` mediumtext DEFAULT NULL,
  `evaluation` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `prev_hash` char(64) DEFAULT NULL,
  `record_hash` char(64) DEFAULT NULL,
  `legacy` tinyint(1) NOT NULL DEFAULT 0,
  `legacy_hash` varchar(64) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by` int(11) DEFAULT NULL,
  `void_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`signature_id`),
  KEY `idx_pcm_sig_ver` (`version_id`),
  KEY `idx_pcm_sig_user` (`user_id`),
  KEY `idx_pcm_sig_asg` (`assignment_id`),
  CONSTRAINT `fk_pcm_sig_asg` FOREIGN KEY (`assignment_id`) REFERENCES `pcm_assignments` (`assignment_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pcm_sig_ver` FOREIGN KEY (`version_id`) REFERENCES `pcm_doc_versions` (`version_id`),
  CONSTRAINT `chk_pcm_sig_void` CHECK (`voided_at` is null or `void_reason` is not null and `void_reason` <> ''),
  CONSTRAINT `chk_pcm_sig_chain` CHECK (`legacy` = 1 or `record_hash` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_skill_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_skill_events` (
  `event_id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `skill_id` int(11) NOT NULL,
  `kind` enum('assess','request','approve','reject','withdraw','expire') NOT NULL,
  `from_level` tinyint(4) DEFAULT NULL,
  `to_level` tinyint(4) DEFAULT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`event_id`),
  KEY `idx_pcm_se_person` (`user_id`,`skill_id`,`created_at`),
  KEY `fk_pcm_se_skill` (`skill_id`),
  CONSTRAINT `fk_pcm_se_skill` FOREIGN KEY (`skill_id`) REFERENCES `pcm_skills` (`skill_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pcm_se_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_skill_prereqs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_skill_prereqs` (
  `skill_id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  PRIMARY KEY (`skill_id`,`type_id`),
  KEY `idx_pcm_pr_type` (`type_id`),
  CONSTRAINT `fk_pcm_pr_skill` FOREIGN KEY (`skill_id`) REFERENCES `pcm_skills` (`skill_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pcm_pr_type` FOREIGN KEY (`type_id`) REFERENCES `pcm_credential_types` (`type_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pcm_skills`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pcm_skills` (
  `skill_id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(150) NOT NULL,
  `category` varchar(80) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `context_type` enum('task','workshop','line','equipment','equipment_category','process','pm_action') NOT NULL DEFAULT 'task',
  `context_ref` varchar(100) DEFAULT NULL,
  `critical` tinyint(1) NOT NULL DEFAULT 0,
  `target_level` tinyint(4) NOT NULL DEFAULT 2,
  `min_qualified` smallint(6) NOT NULL DEFAULT 2,
  `recert_months` smallint(6) DEFAULT NULL,
  `enforcement` enum('off','warn','block') NOT NULL DEFAULT 'off',
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`skill_id`),
  UNIQUE KEY `uq_pcm_skills_code` (`code`),
  KEY `idx_pcm_skills_context` (`context_type`,`context_ref`),
  CONSTRAINT `chk_pcm_skills_target` CHECK (`target_level` between 1 and 4),
  CONSTRAINT `chk_pcm_skills_minq` CHECK (`min_qualified` between 0 and 999),
  CONSTRAINT `chk_pcm_skills_recert` CHECK (`recert_months` is null or `recert_months` between 1 and 240),
  CONSTRAINT `chk_pcm_skills_block` CHECK (`enforcement` <> 'block' or `critical` = 1),
  CONSTRAINT `chk_pcm_skills_ref` CHECK (`context_type` = 'task' or `context_ref` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_action_codes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_action_codes` (
  `action_id` int(11) NOT NULL AUTO_INCREMENT,
  `action_code` varchar(100) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `expected_time_mins` int(11) NOT NULL DEFAULT 0 COMMENT 'the target; 0 = not known yet',
  `category` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`action_id`),
  UNIQUE KEY `action_code` (`action_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_checklist_includes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_checklist_includes` (
  `checklist_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL COMMENT 'a lower level this checklist also does',
  PRIMARY KEY (`checklist_id`,`level_id`),
  KEY `fk_pm_includes_level` (`level_id`),
  CONSTRAINT `fk_pm_includes_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`checklist_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_includes_level` FOREIGN KEY (`level_id`) REFERENCES `maintenance_levels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_checklist_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_checklist_items` (
  `item_id` int(11) NOT NULL AUTO_INCREMENT,
  `checklist_id` int(11) NOT NULL,
  `action_id` int(11) DEFAULT NULL,
  `task_desc` varchar(255) NOT NULL,
  `expected_time_mins` int(11) NOT NULL DEFAULT 0 COMMENT 'the target in this checklist; 0 = not known yet',
  PRIMARY KEY (`item_id`),
  KEY `fk_checklist_id` (`checklist_id`),
  KEY `fk_pm_action_id` (`action_id`),
  CONSTRAINT `fk_checklist_id` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`checklist_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_action_id` FOREIGN KEY (`action_id`) REFERENCES `pm_action_codes` (`action_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_checklist_standards`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_checklist_standards` (
  `standard_id` int(11) NOT NULL AUTO_INCREMENT,
  `checklist_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL COMMENT 'the checklist''s own level, kept here for the unique key',
  `scope` enum('machine','type','category') NOT NULL,
  `equipment_id` int(11) DEFAULT NULL,
  `equipment_type` varchar(100) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `target_key` varchar(110) NOT NULL,
  PRIMARY KEY (`standard_id`),
  UNIQUE KEY `uq_pm_standard` (`scope`,`target_key`,`level_id`),
  KEY `fk_pm_standard_checklist` (`checklist_id`),
  KEY `fk_pm_standard_level` (`level_id`),
  KEY `fk_pm_standard_machine` (`equipment_id`),
  KEY `fk_pm_standard_category` (`category_id`),
  CONSTRAINT `fk_pm_standard_category` FOREIGN KEY (`category_id`) REFERENCES `equipment_categories` (`category_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_checklist` FOREIGN KEY (`checklist_id`) REFERENCES `pm_checklists` (`checklist_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_level` FOREIGN KEY (`level_id`) REFERENCES `maintenance_levels` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_standard_machine` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_standard_scope` CHECK (`scope` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_checklists`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_checklists` (
  `checklist_id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `level_id` int(11) DEFAULT NULL,
  `frequency_days` int(11) DEFAULT NULL,
  `parts_list` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'default parts: [{part_id, qty}]' CHECK (json_valid(`parts_list`)),
  `safety_note` text DEFAULT NULL COMMENT 'shown on top of the work order before the work starts',
  PRIMARY KEY (`checklist_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_overlaps`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_overlaps` (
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
  KEY `idx_pm_overlaps_lower` (`schedule_id`,`state`),
  KEY `idx_pm_overlaps_covering` (`covering_wo_id`,`state`),
  KEY `idx_pm_overlaps_covered` (`covered_wo_id`),
  KEY `idx_pm_overlaps_date` (`due_date`),
  KEY `fk_pm_overlaps_higher` (`covering_schedule_id`),
  KEY `fk_pm_overlaps_machine` (`equipment_id`),
  KEY `fk_pm_overlaps_by` (`decided_by`),
  CONSTRAINT `fk_pm_overlaps_by` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_overlaps_higher` FOREIGN KEY (`covering_schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_overlaps_lower` FOREIGN KEY (`schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_overlaps_machine` FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_overlaps_state` CHECK (`state` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_plan_closures`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_plan_closures` (
  `closure_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `date_from` date NOT NULL,
  `date_to` date NOT NULL,
  `group_id` int(11) DEFAULT NULL COMMENT 'NULL = every group',
  PRIMARY KEY (`closure_id`),
  KEY `idx_pm_plan_closures_dates` (`date_from`,`date_to`),
  KEY `fk_pm_plan_closure_group` (`group_id`),
  CONSTRAINT `fk_pm_plan_closure_group` FOREIGN KEY (`group_id`) REFERENCES `pm_plan_groups` (`group_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_plan_closure_dates` CHECK (`date_to` >= `date_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_plan_group_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_plan_group_members` (
  `member_id` int(11) NOT NULL AUTO_INCREMENT,
  `group_id` int(11) NOT NULL,
  `workshop_id` int(11) DEFAULT NULL,
  `line_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`member_id`),
  UNIQUE KEY `uq_pm_plan_member_workshop` (`workshop_id`),
  UNIQUE KEY `uq_pm_plan_member_line` (`line_id`),
  KEY `fk_pm_plan_member_group` (`group_id`),
  CONSTRAINT `fk_pm_plan_member_group` FOREIGN KEY (`group_id`) REFERENCES `pm_plan_groups` (`group_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_plan_member_line` FOREIGN KEY (`line_id`) REFERENCES `production_lines` (`line_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pm_plan_member_workshop` FOREIGN KEY (`workshop_id`) REFERENCES `workshops` (`workshop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_plan_groups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_plan_groups` (
  `group_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `use_pattern` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = levels over the months, 0 = the schedules'' own intervals',
  `pattern` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT '{"level id": [months]}' CHECK (json_valid(`pattern`)),
  `spread` enum('even','line','same_day') NOT NULL DEFAULT 'even',
  `day_minutes` int(11) NOT NULL DEFAULT 0 COMMENT 'effort that fits in one day; 0 = no limit',
  PRIMARY KEY (`group_id`),
  UNIQUE KEY `uq_pm_plan_group_name` (`name`),
  CONSTRAINT `chk_pm_plan_group_pattern` CHECK (`use_pattern` in (0,1)),
  CONSTRAINT `chk_pm_plan_group_spread` CHECK (`spread` <> ''),
  CONSTRAINT `chk_pm_plan_group_minutes` CHECK (`day_minutes` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_plan_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_plan_jobs` (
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
  UNIQUE KEY `uq_pm_plan_job_day` (`schedule_id`,`due_date`),
  UNIQUE KEY `uq_pm_plan_job_order` (`wo_id`),
  KEY `idx_pm_plan_jobs_due` (`state`,`due_date`),
  KEY `fk_pm_plan_job_by` (`changed_by`),
  CONSTRAINT `fk_pm_plan_job_by` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pm_plan_job_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `pm_schedules` (`schedule_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pm_plan_job_state` CHECK (`state` <> ''),
  CONSTRAINT `chk_pm_plan_job_order` CHECK (`state` <> 'ordered' or `wo_id` is not null),
  CONSTRAINT `chk_pm_plan_job_by_hand` CHECK (`by_hand` in (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pm_schedules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pm_schedules` (
  `schedule_id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `equipment_id` int(11) DEFAULT NULL,
  `assigned_to` int(11) DEFAULT NULL,
  `parts_list` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`parts_list`)),
  `checklist_id` int(11) DEFAULT NULL,
  `frequency_days` int(11) DEFAULT NULL,
  `next_run_date` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `level_id` int(11) DEFAULT NULL COMMENT 'maintenance_levels.id - the level this service is; falls back to the checklist level',
  `frequency_cycles` int(11) DEFAULT NULL COMMENT 'fire every N cycles of equipment.cycle_count; NULL = time-based only',
  `next_run_cycles` int(11) DEFAULT NULL COMMENT 'absolute equipment.cycle_count at which this is next due',
  `last_run_date` date DEFAULT NULL COMMENT 'when it last generated a work order',
  `last_run_cycles` int(11) DEFAULT NULL COMMENT 'the counter reading when it last fired',
  `active` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'a retired schedule stops firing without losing its history',
  PRIMARY KEY (`schedule_id`),
  KEY `idx_pm_schedules_machine` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `po_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `po_documents` (
  `doc_id` int(11) NOT NULL AUTO_INCREMENT,
  `po_id` int(11) NOT NULL,
  `doc_type` varchar(30) NOT NULL COMMENT 'pr_generated | invoice',
  `file_path` varchar(500) DEFAULT NULL COMMENT 'stored path for uploaded docs (invoice); NULL for on-the-fly generated (PR)',
  `original_name` varchar(255) DEFAULT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`doc_id`),
  KEY `idx_po` (`po_id`),
  KEY `idx_type` (`doc_type`),
  CONSTRAINT `fk_podoc_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `po_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `po_items` (
  `po_item_id` int(11) NOT NULL AUTO_INCREMENT,
  `po_id` int(11) NOT NULL,
  `part_id` int(11) NOT NULL,
  `part_name` varchar(100) DEFAULT NULL,
  `ordered_qty` int(11) NOT NULL DEFAULT 1,
  `received_qty` int(11) NOT NULL DEFAULT 0,
  `not_received_qty` int(11) NOT NULL DEFAULT 0,
  `unit_price` decimal(10,2) NOT NULL,
  `currency` varchar(10) DEFAULT 'USD',
  `fx_rate_to_txn` decimal(20,10) DEFAULT NULL COMMENT '1 unit of the line currency = this many units of the order transaction currency',
  `line_total_txn` decimal(14,2) DEFAULT NULL COMMENT 'ordered_qty x unit_price converted into the transaction currency',
  `status` enum('Pending','Received','Backordered','Quarantined','Not Received') DEFAULT 'Pending',
  PRIMARY KEY (`po_item_id`),
  KEY `po_id` (`po_id`),
  KEY `part_id` (`part_id`),
  CONSTRAINT `po_items_ibfk_1` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`) ON DELETE CASCADE,
  CONSTRAINT `po_items_ibfk_2` FOREIGN KEY (`part_id`) REFERENCES `inventory_parts` (`part_id`),
  CONSTRAINT `chk_po_items_status` CHECK (`status` <> ''),
  CONSTRAINT `chk_po_items_qty` CHECK (`received_qty` >= 0 and `not_received_qty` >= 0 and `received_qty` + `not_received_qty` <= `ordered_qty`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `po_status_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `po_status_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `po_id` int(11) NOT NULL,
  `action_type` varchar(50) NOT NULL,
  `status_from` varchar(50) DEFAULT NULL,
  `status_to` varchar(50) DEFAULT NULL,
  `note` text DEFAULT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `po_id` (`po_id`),
  KEY `changed_by` (`changed_by`),
  CONSTRAINT `po_status_logs_ibfk_1` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`po_id`) ON DELETE CASCADE,
  CONSTRAINT `po_status_logs_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_buildings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_buildings` (
  `id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_config_pins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_config_pins` (
  `user_id` int(11) NOT NULL,
  `process_id` varchar(64) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`process_id`),
  KEY `idx_ppcl_pins_process` (`process_id`),
  CONSTRAINT `fk_ppcl_pins_process` FOREIGN KEY (`process_id`) REFERENCES `ppcl_s_processes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ppcl_pins_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='PPCL: one person''s pinned configurations, listed first on the run page (0064)';
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_config_templates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_config_templates` (
  `id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(120) DEFAULT NULL,
  `parameters_json` longtext DEFAULT NULL,
  `parameter_sets_json` longtext DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `require_record_signature` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'copied to every configuration made from this template (0064)',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_drafts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_drafts` (
  `draft_id` int(11) NOT NULL AUTO_INCREMENT,
  `process_id` varchar(64) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `user_key` int(11) GENERATED ALWAYS AS (ifnull(`user_id`,0)) STORED,
  `started_by` varchar(64) DEFAULT NULL,
  `started_by_name` varchar(120) DEFAULT NULL,
  `payload_json` longtext NOT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`draft_id`),
  UNIQUE KEY `uq_ppcl_drafts_process_user` (`process_id`,`user_key`),
  KEY `idx_ppcl_drafts_user` (`user_id`),
  CONSTRAINT `fk_ppcl_s_drafts_process_id` FOREIGN KEY (`process_id`) REFERENCES `ppcl_s_processes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ppcl_s_drafts_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_override_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_override_requests` (
  `request_id` int(11) NOT NULL AUTO_INCREMENT,
  `requester_id` int(11) NOT NULL,
  `process_id` varchar(64) NOT NULL,
  `line_id` varchar(64) NOT NULL,
  `set_id` varchar(64) NOT NULL,
  `param_id` varchar(64) NOT NULL,
  `set_name` varchar(255) NOT NULL DEFAULT '',
  `param_label` varchar(255) NOT NULL DEFAULT '',
  `value` varchar(255) NOT NULL,
  `value_display` varchar(255) NOT NULL DEFAULT '',
  `limit_min` varchar(32) DEFAULT NULL,
  `limit_max` varchar(32) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT '',
  `direction` varchar(10) NOT NULL DEFAULT '',
  `must_sign` tinyint(1) NOT NULL DEFAULT 0,
  `note` varchar(500) DEFAULT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'pending',
  `attempt` tinyint(1) NOT NULL DEFAULT 1,
  `previous_request_id` int(11) DEFAULT NULL,
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `escalated_at` datetime DEFAULT NULL,
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decision_reason` varchar(500) DEFAULT NULL,
  `signature` mediumtext DEFAULT NULL,
  `token` varchar(1000) DEFAULT NULL,
  `withdrawn_by` int(11) DEFAULT NULL,
  `withdrawn_at` datetime DEFAULT NULL,
  `withdraw_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`request_id`),
  KEY `idx_ppcl_ovr_status` (`status`,`expires_at`),
  KEY `idx_ppcl_ovr_run` (`requester_id`,`process_id`,`line_id`,`set_id`,`param_id`),
  KEY `idx_ppcl_ovr_decider` (`decided_by`),
  KEY `fk_ppcl_ovr_previous` (`previous_request_id`),
  CONSTRAINT `fk_ppcl_ovr_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ppcl_ovr_previous` FOREIGN KEY (`previous_request_id`) REFERENCES `ppcl_s_override_requests` (`request_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ppcl_ovr_requester` FOREIGN KEY (`requester_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_ppcl_ovr_status` CHECK (`status` in ('pending','approved','rejected','expired','withdrawn')),
  CONSTRAINT `chk_ppcl_ovr_attempt` CHECK (`attempt` in (1,2)),
  CONSTRAINT `chk_ppcl_ovr_reason` CHECK (`status` <> 'rejected' or trim(ifnull(`decision_reason`,'')) <> ''),
  CONSTRAINT `chk_ppcl_ovr_token` CHECK (`status` <> 'approved' or `token` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_printers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_printers` (
  `printer_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `host` varchar(253) NOT NULL COMMENT 'name or IP address; checked again at every print',
  `kind` varchar(4) NOT NULL COMMENT 'raw: port 9100, the printer reads PDF itself | ipp: port 631',
  `paper` varchar(8) NOT NULL DEFAULT 'A4',
  `colour` tinyint(1) NOT NULL DEFAULT 0,
  `two_sided` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`printer_id`),
  UNIQUE KEY `uq_ppcl_s_printers_name` (`name`),
  KEY `fk_ppcl_s_printers_by` (`created_by`),
  CONSTRAINT `fk_ppcl_s_printers_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_ppcl_s_printers_kind` CHECK (`kind` in ('raw','ipp')),
  CONSTRAINT `chk_ppcl_s_printers_paper` CHECK (`paper` in ('A4','A3','Letter'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_processes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_processes` (
  `id` varchar(64) NOT NULL,
  `product_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `parameters_json` longtext DEFAULT NULL,
  `parameter_sets_json` longtext DEFAULT NULL,
  `assigned_line_ids_json` text DEFAULT NULL,
  `line_param_overrides_json` longtext DEFAULT NULL,
  `pinned` tinyint(1) NOT NULL DEFAULT 0,
  `use_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_used_at` varchar(40) DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `source_template_id` varchar(64) DEFAULT NULL,
  `source_template_revision` int(10) unsigned DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `schedule_json` longtext DEFAULT NULL COMMENT 'must-check schedule {mode, days, shifts, hours}; NULL = none (inc/ppcl_params.php)' CHECK (`schedule_json` is null or json_valid(`schedule_json`)),
  `require_record_signature` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = the record sign-off signature is mandatory, 0 = no signature pad at sign-off (0064)',
  `rate_allowance` decimal(4,2) NOT NULL DEFAULT 2.00 COMMENT 'registrations per day above schedule x allowance are flagged; no schedule = no limit (0064)' CHECK (`rate_allowance` >= 1 and `rate_allowance` <= 10),
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_proc_prod` (`product_id`),
  KEY `idx_ppcl_proc_tmpl` (`source_template_id`),
  CONSTRAINT `fk_ppcl_s_processes_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppcl_s_products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppcl_s_processes_source_template_id` FOREIGN KEY (`source_template_id`) REFERENCES `ppcl_s_config_templates` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_product_families`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_product_families` (
  `id` varchar(64) NOT NULL,
  `project_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_fam_proj` (`project_id`),
  CONSTRAINT `fk_ppcl_s_product_families_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppcl_s_projects` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_production_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_production_lines` (
  `id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `code` varchar(64) DEFAULT NULL,
  `building_id` varchar(64) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_line_bldg` (`building_id`),
  CONSTRAINT `fk_ppcl_s_production_lines_building_id` FOREIGN KEY (`building_id`) REFERENCES `ppcl_s_buildings` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_products` (
  `id` varchar(64) NOT NULL,
  `product_family_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_prod_fam` (`product_family_id`),
  CONSTRAINT `fk_ppcl_s_products_product_family_id` FOREIGN KEY (`product_family_id`) REFERENCES `ppcl_s_product_families` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_projects`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_projects` (
  `id` varchar(64) NOT NULL,
  `building_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_proj_bldg` (`building_id`),
  CONSTRAINT `fk_ppcl_s_projects_building_id` FOREIGN KEY (`building_id`) REFERENCES `ppcl_s_buildings` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_record_void_notes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_record_void_notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` varchar(64) NOT NULL,
  `note` varchar(500) NOT NULL,
  `added_by` varchar(64) DEFAULT NULL,
  `added_by_username` varchar(120) DEFAULT NULL,
  `added_by_name` varchar(120) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ppcl_void_notes_record` (`record_id`,`id`),
  CONSTRAINT `fk_ppcl_void_notes_record` FOREIGN KEY (`record_id`) REFERENCES `ppcl_s_records` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppcl_s_records`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppcl_s_records` (
  `id` varchar(64) NOT NULL,
  `record_number` varchar(64) NOT NULL,
  `payload_json` longtext NOT NULL,
  `process_id` varchar(64) GENERATED ALWAYS AS (if(char_length(json_value(`payload_json`,'$.hierarchy.processId')) <= 64,json_value(`payload_json`,'$.hierarchy.processId'),NULL)) STORED COMMENT 'payload hierarchy.processId (the configuration), computed by the database - 0062',
  `product_id` varchar(64) GENERATED ALWAYS AS (if(char_length(json_value(`payload_json`,'$.hierarchy.productId')) <= 64,json_value(`payload_json`,'$.hierarchy.productId'),NULL)) STORED COMMENT 'payload hierarchy.productId, computed by the database - 0062',
  `overall_status` varchar(16) DEFAULT NULL,
  `production_line_id` varchar(64) DEFAULT NULL,
  `production_line_name` varchar(255) DEFAULT NULL,
  `batch_or_lot` varchar(255) DEFAULT NULL,
  `filled_by` varchar(255) DEFAULT NULL,
  `started_at` varchar(40) DEFAULT NULL,
  `completed_at` varchar(40) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `voided` tinyint(1) NOT NULL DEFAULT 0,
  `over_rate` tinyint(1) GENERATED ALWAYS AS (if(json_value(`payload_json`,'$.overRate.flagged') in ('1','true'),1,0)) STORED COMMENT 'payload overRate.flagged: registered above the expected rate, computed by the database (0064)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ppcl_rec_number` (`record_number`),
  KEY `idx_ppcl_rec_completed` (`completed_at`),
  KEY `idx_ppcl_rec_line` (`production_line_id`),
  KEY `idx_ppcl_rec_status` (`overall_status`),
  KEY `idx_ppcl_rec_process` (`process_id`,`completed_at`),
  KEY `idx_ppcl_rec_product` (`product_id`,`completed_at`),
  KEY `idx_ppcl_rec_over_rate` (`over_rate`,`completed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_breaks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_breaks` (
  `id` varchar(64) NOT NULL,
  `shift_id` varchar(64) NOT NULL,
  `name` varchar(120) NOT NULL DEFAULT 'Break',
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppr_break_shift` (`shift_id`),
  CONSTRAINT `fk_ppr_breaks_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_lines` (
  `id` varchar(64) NOT NULL,
  `code` varchar(64) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `project_id` varchar(64) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `cmms_line_id` varchar(64) DEFAULT NULL,
  `cmms_workshop_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ppr_lines_cmms` (`cmms_line_id`),
  KEY `idx_ppr_lines_cmms_ws` (`cmms_workshop_id`),
  KEY `fk_ppr_lines_project_id` (`project_id`),
  CONSTRAINT `fk_ppr_lines_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_production_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_production_logs` (
  `id` varchar(64) NOT NULL,
  `line_id` varchar(64) NOT NULL,
  `project_id` varchar(64) NOT NULL,
  `product_id` varchar(64) NOT NULL,
  `shift_id` varchar(64) NOT NULL,
  `business_date` date NOT NULL,
  `start_at` datetime NOT NULL,
  `end_at` datetime DEFAULT NULL,
  `quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `remarks` text DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `opened_by` varchar(64) DEFAULT NULL,
  `opened_by_name` varchar(120) DEFAULT NULL,
  `signed_by` varchar(64) DEFAULT NULL,
  `signed_by_name` varchar(120) DEFAULT NULL,
  `signed_at` varchar(40) DEFAULT NULL,
  `gross_seconds` int(10) unsigned DEFAULT NULL,
  `break_seconds` int(10) unsigned DEFAULT NULL,
  `net_seconds` int(10) unsigned DEFAULT NULL,
  `uph` decimal(14,4) DEFAULT NULL,
  `cycle_seconds` decimal(14,4) DEFAULT NULL,
  `anomaly` tinyint(1) NOT NULL DEFAULT 0,
  `anomaly_note` varchar(255) DEFAULT NULL,
  `voided` tinyint(1) NOT NULL DEFAULT 0,
  `void_reason` varchar(255) DEFAULT NULL,
  `items_json` longtext DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `target_uph` decimal(12,4) DEFAULT NULL,
  `target_band_pct` decimal(6,2) DEFAULT NULL,
  `target_uph_min` decimal(12,4) DEFAULT NULL,
  `target_uph_max` decimal(12,4) DEFAULT NULL,
  `hours_json` longtext DEFAULT NULL,
  `changeover_seconds` int(10) unsigned DEFAULT NULL,
  `overtime_hours` int(10) unsigned NOT NULL DEFAULT 0,
  `plan_quantity` decimal(14,3) DEFAULT NULL,
  `good_quantity` decimal(14,3) DEFAULT NULL,
  `scrap_quantity` decimal(14,3) DEFAULT NULL,
  `rework_quantity` decimal(14,3) DEFAULT NULL,
  `downtime_seconds` int(10) unsigned DEFAULT NULL,
  `oee_availability` decimal(8,4) DEFAULT NULL,
  `oee_performance` decimal(8,4) DEFAULT NULL,
  `oee_quality` decimal(8,4) DEFAULT NULL,
  `oee` decimal(8,4) DEFAULT NULL,
  `cycles_applied_at` datetime DEFAULT NULL COMMENT 'when this WorkBlock was counted into equipment.cycle_count (0040)',
  `cycles_applied_qty` decimal(14,3) DEFAULT NULL COMMENT 'how many cycles it contributed, so a correction can be reasoned about (0040)',
  PRIMARY KEY (`id`),
  KEY `idx_ppr_log_line_start` (`line_id`,`start_at`),
  KEY `idx_ppr_log_date_shift` (`business_date`,`shift_id`),
  KEY `idx_ppr_log_status` (`status`),
  KEY `idx_ppr_log_line_status` (`line_id`,`status`),
  KEY `fk_ppr_production_logs_shift_id` (`shift_id`),
  KEY `fk_ppr_production_logs_project_id` (`project_id`),
  KEY `fk_ppr_production_logs_product_id` (`product_id`),
  KEY `idx_ppr_logs_cycles_pending` (`status`,`voided`,`cycles_applied_at`),
  CONSTRAINT `fk_ppr_production_logs_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_production_logs_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_production_logs_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_production_logs_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_products` (
  `id` varchar(64) NOT NULL,
  `project_id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `code` varchar(64) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `target_uph` decimal(12,4) DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'manual',
  `ppcl_product_id` varchar(64) DEFAULT NULL,
  `family_name` varchar(255) DEFAULT NULL,
  `search_blob` varchar(768) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `target_uph_min` decimal(12,4) DEFAULT NULL,
  `target_uph_max` decimal(12,4) DEFAULT NULL,
  `ideal_cycle_seconds` decimal(12,4) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ppr_prod_ppcl` (`ppcl_product_id`),
  KEY `idx_ppr_prod_proj` (`project_id`),
  KEY `idx_ppr_prod_search` (`search_blob`(191)),
  CONSTRAINT `fk_ppr_products_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_projects`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_projects` (
  `id` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `source` varchar(16) NOT NULL DEFAULT 'manual',
  `ppcl_project_id` varchar(64) DEFAULT NULL,
  `search_blob` varchar(512) DEFAULT NULL,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ppr_proj_ppcl` (`ppcl_project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_reason_codes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_reason_codes` (
  `kind` varchar(16) NOT NULL,
  `id` varchar(64) NOT NULL,
  `code` varchar(32) NOT NULL,
  `name` varchar(160) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`kind`,`id`),
  UNIQUE KEY `uq_ppr_reason_code` (`kind`,`code`),
  KEY `idx_reason_kind_sort` (`kind`,`sort_order`),
  CONSTRAINT `chk_ppr_reason_kind` CHECK (`kind` in ('downtime','scrap'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_schedule_rows`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_schedule_rows` (
  `business_date` date NOT NULL,
  `shift_id` varchar(64) NOT NULL,
  `line_id` varchar(64) NOT NULL,
  `product_id` varchar(64) NOT NULL,
  `expected_qty` decimal(14,3) NOT NULL DEFAULT 0.000,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `notes` varchar(255) DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  `updated_by_name` varchar(120) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  `hour_qty_json` longtext DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'planner',
  PRIMARY KEY (`business_date`,`shift_id`,`line_id`,`product_id`),
  KEY `idx_ppr_sch_day` (`business_date`,`shift_id`),
  KEY `idx_ppr_sch_line` (`line_id`,`business_date`),
  KEY `fk_ppr_schedule_rows_shift_id` (`shift_id`),
  KEY `fk_ppr_schedule_rows_product_id` (`product_id`),
  CONSTRAINT `fk_ppr_schedule_rows_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_schedule_rows_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_schedule_rows_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_shift_line_state`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_shift_line_state` (
  `business_date` date NOT NULL,
  `shift_id` varchar(64) NOT NULL,
  `line_id` varchar(64) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `updated_by` varchar(64) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`business_date`,`shift_id`,`line_id`),
  KEY `idx_ppr_sls_shift` (`business_date`,`shift_id`),
  KEY `fk_ppr_shift_line_state_shift_id` (`shift_id`),
  KEY `fk_ppr_shift_line_state_line_id` (`line_id`),
  CONSTRAINT `fk_ppr_shift_line_state_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_shift_line_state_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_shift_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_shift_plans` (
  `business_date` date NOT NULL,
  `shift_id` varchar(64) NOT NULL,
  `line_id` varchar(64) NOT NULL,
  `plan_quantity` decimal(14,3) DEFAULT NULL,
  `product_id` varchar(64) DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `updated_by` varchar(64) DEFAULT NULL,
  `updated_by_name` varchar(120) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`business_date`,`shift_id`,`line_id`),
  KEY `idx_ppr_plan_shift` (`business_date`,`shift_id`),
  KEY `fk_ppr_shift_plans_shift_id` (`shift_id`),
  KEY `fk_ppr_shift_plans_line_id` (`line_id`),
  KEY `fk_ppr_shift_plans_product_id` (`product_id`),
  CONSTRAINT `fk_ppr_shift_plans_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_shift_plans_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ppr_shift_plans_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_shifts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_shifts` (
  `id` varchar(64) NOT NULL,
  `name` varchar(120) NOT NULL,
  `code` varchar(40) DEFAULT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `crosses_midnight` tinyint(1) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` varchar(40) DEFAULT NULL,
  `updated_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ppr_workblock_exceptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ppr_workblock_exceptions` (
  `id` varchar(64) NOT NULL,
  `log_id` varchar(64) NOT NULL,
  `line_id` varchar(64) DEFAULT NULL,
  `project_id` varchar(64) DEFAULT NULL,
  `product_id` varchar(64) DEFAULT NULL,
  `shift_id` varchar(64) DEFAULT NULL,
  `business_date` date DEFAULT NULL,
  `status` varchar(16) DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `snapshot_json` longtext DEFAULT NULL,
  `archived_by` varchar(64) DEFAULT NULL,
  `archived_by_name` varchar(120) DEFAULT NULL,
  `archived_at` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppr_exc_date` (`business_date`,`shift_id`),
  KEY `idx_ppr_exc_log` (`log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `production_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `production_lines` (
  `line_id` int(11) NOT NULL AUTO_INCREMENT,
  `workshop_id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `products_built` text DEFAULT NULL,
  `status` varchar(50) DEFAULT 'Active',
  `pu_c_id` varchar(50) DEFAULT '',
  `sub_segment_id` varchar(50) DEFAULT '',
  `old_code` varchar(255) DEFAULT '',
  PRIMARY KEY (`line_id`),
  KEY `workshop_id` (`workshop_id`),
  CONSTRAINT `production_lines_ibfk_1` FOREIGN KEY (`workshop_id`) REFERENCES `workshops` (`workshop_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pto_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pto_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `pto_year` int(4) NOT NULL,
  `action_type` enum('manual_edit','replenish','consume','refund','carry') NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `period` varchar(7) DEFAULT NULL COMMENT 'YYYY-MM monthly days, YYYY carried into that year',
  `full_amount` decimal(10,2) DEFAULT NULL COMMENT 'the amount without a limit',
  `notes` text DEFAULT NULL,
  `request_id` int(11) DEFAULT NULL,
  `actor_user_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pto_logs_period` (`user_id`,`action_type`,`period`),
  KEY `fk_pto_log_user` (`user_id`),
  KEY `fk_pto_log_request` (`request_id`),
  CONSTRAINT `fk_pto_log_request` FOREIGN KEY (`request_id`) REFERENCES `pto_requests` (`request_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pto_log_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pto_logs_action_type` CHECK (`action_type` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `pto_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `pto_requests` (
  `request_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `day_part` enum('full','half') NOT NULL DEFAULT 'full',
  `days` decimal(6,2) NOT NULL DEFAULT 0.00,
  `note` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `decided_by` int(11) DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `decision_note` varchar(255) DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `marks_json` longtext DEFAULT NULL,
  PRIMARY KEY (`request_id`),
  KEY `idx_pto_req_user` (`user_id`,`status`,`start_date`),
  KEY `idx_pto_req_queue` (`status`,`start_date`),
  KEY `fk_pto_req_decider` (`decided_by`),
  CONSTRAINT `fk_pto_req_decider` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pto_req_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_pto_req_dates` CHECK (`end_date` >= `start_date`),
  CONSTRAINT `chk_pto_req_days` CHECK (`days` >= 0),
  CONSTRAINT `chk_pto_req_reason` CHECK (`status` <> 'rejected' or `decision_note` is not null and `decision_note` <> ''),
  CONSTRAINT `chk_pto_req_marks` CHECK (`marks_json` is null or json_valid(`marks_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `purchase_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `purchase_orders` (
  `po_id` int(11) NOT NULL AUTO_INCREMENT,
  `po_number` varchar(50) NOT NULL,
  `vendor_id` int(11) NOT NULL,
  `created_by` int(11) NOT NULL,
  `dept_id` int(11) DEFAULT NULL,
  `total_amount` decimal(12,2) DEFAULT NULL COMMENT 'total in transaction_currency (sum of po_items.line_total_txn), NULL while a needed rate is missing, legacy_mixed: the old plain sum',
  `transaction_currency` char(3) DEFAULT NULL COMMENT 'the request / order currency, NULL = stored before 0067 with mixed line currencies',
  `plant_currency` char(3) DEFAULT NULL COMMENT 'the plant currency total_plant is in',
  `total_plant` decimal(14,2) DEFAULT NULL COMMENT 'total_amount in plant_currency',
  `fx_rate_to_plant` decimal(20,10) DEFAULT NULL COMMENT '1 transaction_currency = this many plant_currency',
  `fx_rate_date` date DEFAULT NULL COMMENT 'the day whose rates were used',
  `fx_state` varchar(16) NOT NULL DEFAULT 'legacy',
  `fx_fixed_at` datetime DEFAULT NULL COMMENT 'when the amounts became binding (approval), DB clock',
  `fx_note` varchar(255) DEFAULT NULL,
  `status` enum('Draft','Pending Approval','Issued','Shipped','In Transit','Partially Received','Fully Received','Closed','Cancelled') DEFAULT 'Draft',
  `approval_level` varchar(50) DEFAULT 'Auto-Approved',
  `is_emergency_bypass` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`po_id`),
  UNIQUE KEY `po_number` (`po_number`),
  KEY `vendor_id` (`vendor_id`),
  KEY `created_by` (`created_by`),
  KEY `purchase_orders_ibfk_3` (`dept_id`),
  KEY `fk_po_txn_currency` (`transaction_currency`),
  KEY `fk_po_plant_currency` (`plant_currency`),
  CONSTRAINT `fk_po_plant_currency` FOREIGN KEY (`plant_currency`) REFERENCES `currencies` (`currency_code`),
  CONSTRAINT `fk_po_txn_currency` FOREIGN KEY (`transaction_currency`) REFERENCES `currencies` (`currency_code`),
  CONSTRAINT `purchase_orders_ibfk_1` FOREIGN KEY (`vendor_id`) REFERENCES `vendors_suppliers` (`vendor_id`),
  CONSTRAINT `purchase_orders_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`),
  CONSTRAINT `purchase_orders_ibfk_3` FOREIGN KEY (`dept_id`) REFERENCES `departments` (`dept_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_purchase_orders_status` CHECK (`status` <> ''),
  CONSTRAINT `chk_po_fx_state` CHECK (`fx_state` in ('fixed','indicative','rate_missing','legacy','legacy_mixed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rate_limit`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `rate_limit` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `endpoint` varchar(100) NOT NULL,
  `window_start` int(11) NOT NULL,
  `request_count` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_ip_endpoint` (`ip_address`,`endpoint`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_definitions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `role_definitions` (
  `role_level` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `permissions_json` text NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `description` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`role_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `schema_migrations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `filename` varchar(255) NOT NULL,
  `applied_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ticket_actions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ticket_actions` (
  `action_id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `tech_name` varchar(100) DEFAULT NULL,
  `tech_user_id` int(11) DEFAULT NULL,
  `action_start` datetime DEFAULT NULL,
  `action_end` datetime DEFAULT NULL,
  `duration_source` varchar(16) NOT NULL DEFAULT 'measured',
  `fault_type` varchar(100) DEFAULT NULL,
  `root_cause` text DEFAULT NULL,
  `action_taken` text DEFAULT NULL,
  `repair_effectiveness` varchar(50) DEFAULT NULL,
  `parts_used` text DEFAULT NULL,
  `escalated_to` varchar(100) DEFAULT NULL,
  `timestamp_logged` timestamp NOT NULL DEFAULT current_timestamp(),
  `made_at` datetime DEFAULT NULL,
  `client_action_id` varchar(64) DEFAULT NULL,
  `after_state` varchar(10) DEFAULT NULL,
  `backfill` tinyint(1) NOT NULL DEFAULT 0 CHECK (`backfill` in (0,1)),
  `backfill_reason` varchar(200) DEFAULT NULL,
  PRIMARY KEY (`action_id`),
  KEY `ticket_actions_ibfk_1` (`ticket_id`),
  KEY `idx_ta_tech_user` (`tech_user_id`),
  CONSTRAINT `fk_ta_tech_user` FOREIGN KEY (`tech_user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_ticket_actions_duration_source` CHECK (`duration_source` in ('measured','estimated')),
  CONSTRAINT `chk_ticket_actions_after` CHECK (`after_state` is null or `after_state` in ('closed','voided','superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ticket_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ticket_attachments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `caption` varchar(500) DEFAULT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `made_at` datetime DEFAULT NULL,
  `client_action_id` varchar(64) DEFAULT NULL,
  `after_state` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ticket_id` (`ticket_id`),
  CONSTRAINT `ticket_attachments_ibfk_1` FOREIGN KEY (`ticket_id`) REFERENCES `active_tickets` (`ticket_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ticket_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ticket_comments` (
  `comment_id` int(11) NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(50) NOT NULL,
  `user_name` varchar(100) NOT NULL,
  `comment_text` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `made_at` datetime DEFAULT NULL,
  `client_action_id` varchar(64) DEFAULT NULL,
  `after_state` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`comment_id`),
  KEY `ticket_id` (`ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooling_bom`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `tooling_bom` (
  `bom_id` int(11) NOT NULL AUTO_INCREMENT,
  `tooling_id` int(11) NOT NULL,
  `part_id` int(11) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`bom_id`),
  UNIQUE KEY `uq_tooling_bom_part` (`tooling_id`,`part_id`),
  KEY `idx_tooling_bom_tooling` (`tooling_id`),
  KEY `idx_tooling_bom_part` (`part_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tooling_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `tooling_documents` (
  `doc_id` int(11) NOT NULL AUTO_INCREMENT,
  `tooling_id` int(11) NOT NULL,
  `doc_title` varchar(255) NOT NULL,
  `doc_type` varchar(50) DEFAULT 'SOP' COMMENT 'SOP, Manual, Drawing, Calibration, Diagram, Other',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative path inside _doc/',
  `uploaded_by` varchar(100) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`doc_id`),
  KEY `idx_tooling_docs_tooling` (`tooling_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `toolings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `toolings` (
  `tooling_id` int(11) NOT NULL AUTO_INCREMENT,
  `tooling_code` varchar(50) NOT NULL,
  `tooling_name` varchar(150) NOT NULL,
  `category` varchar(80) DEFAULT NULL COMMENT 'Die, Mold, Fixture, Jig, Gauge, Hand Tool, Cutting Tool, Other',
  `tooling_type` varchar(80) DEFAULT NULL,
  `barcode` varchar(100) DEFAULT NULL,
  `asset_tag` varchar(100) DEFAULT NULL,
  `oem_brand` varchar(100) DEFAULT NULL,
  `oem_model` varchar(100) DEFAULT NULL,
  `serial_number` varchar(100) DEFAULT NULL,
  `status` enum('Available','In Use','Maintenance','Calibration Due','Retired') NOT NULL DEFAULT 'Available',
  `condition_rating` enum('New','Good','Fair','Poor') NOT NULL DEFAULT 'Good',
  `location` varchar(150) DEFAULT NULL,
  `workshop_id` int(11) DEFAULT NULL,
  `line_id` int(11) DEFAULT NULL,
  `linked_equip_id` int(11) DEFAULT NULL COMMENT 'Optional home / allocated equipment',
  `owner_dept` varchar(100) DEFAULT NULL,
  `calibration_due` date DEFAULT NULL,
  `last_calibration` date DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `cost` decimal(12,2) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`tooling_id`),
  UNIQUE KEY `uq_tooling_code` (`tooling_code`),
  KEY `idx_toolings_barcode` (`barcode`),
  KEY `idx_toolings_status` (`status`),
  KEY `idx_toolings_category` (`category`),
  KEY `idx_toolings_linked_equip` (`linked_equip_id`),
  KEY `idx_toolings_deleted` (`deleted_at`),
  KEY `idx_toolings_asset_tag` (`asset_tag`),
  CONSTRAINT `chk_toolings_status` CHECK (`status` <> ''),
  CONSTRAINT `chk_toolings_condition_rating` CHECK (`condition_rating` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_devices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_devices` (
  `device_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `label` varchar(80) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  `last_ip` varchar(45) DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `revoked_by` int(11) DEFAULT NULL,
  `revoke_reason` varchar(120) DEFAULT NULL,
  PRIMARY KEY (`device_id`),
  KEY `idx_user_devices_user` (`user_id`),
  CONSTRAINT `fk_user_devices_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_user_devices_hash` CHECK (`token_hash` regexp '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_drafts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_drafts` (
  `draft_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `wo_id` int(11) DEFAULT NULL,
  `ticket_id` varchar(50) DEFAULT NULL COMMENT 'the ticket whose take-over form this is; NULL for a work order',
  `draft_json` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`draft_id`),
  UNIQUE KEY `uq_user_drafts_owner_wo` (`user_id`,`wo_id`),
  UNIQUE KEY `uq_user_drafts_owner_ticket` (`user_id`,`ticket_id`),
  KEY `idx_user_drafts_wo` (`wo_id`),
  KEY `idx_user_drafts_ticket` (`ticket_id`),
  CONSTRAINT `fk_user_drafts_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `active_tickets` (`ticket_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_user_drafts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_user_drafts_wo` FOREIGN KEY (`wo_id`) REFERENCES `work_orders` (`wo_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_user_drafts_json` CHECK (json_valid(`draft_json`)),
  CONSTRAINT `chk_user_drafts_size` CHECK (octet_length(`draft_json`) <= 32768),
  CONSTRAINT `chk_user_drafts_one` CHECK (`wo_id` is null <> (`ticket_id` is null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_pto_balances`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_pto_balances` (
  `user_id` int(11) NOT NULL,
  `pto_year` int(4) NOT NULL,
  `balance` decimal(10,2) NOT NULL DEFAULT 0.00,
  `replenish_rate` decimal(10,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`user_id`,`pto_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_registration_config`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_registration_config` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `field_name` varchar(50) NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `is_required` tinyint(1) NOT NULL DEFAULT 0,
  `label` varchar(100) NOT NULL,
  `display_order` int(11) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `field_name` (`field_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_schedules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `user_schedules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `shift_date` date NOT NULL,
  `shift_start` time DEFAULT NULL,
  `shift_end` time DEFAULT NULL,
  `shift_type` varchar(32) NOT NULL DEFAULT 'work',
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_user_date` (`user_id`,`shift_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `user_id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role_level` int(11) NOT NULL DEFAULT 1,
  `permissions_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `api_key` varchar(512) DEFAULT NULL COMMENT 'AES-256-GCM, v2. prefix; legacy CBC payloads are still readable - see inc/crypto.php',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `theme_pref` text DEFAULT NULL,
  `session_timeout_mins` int(11) DEFAULT NULL,
  `theme_prefs_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `full_name` varchar(100) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `department` varchar(100) DEFAULT NULL,
  `status` enum('active','inactive','pending') NOT NULL DEFAULT 'active',
  `last_login` datetime DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `workshop_id` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `badge_number` varchar(50) DEFAULT NULL,
  `admin_layout_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `locale` varchar(16) NOT NULL DEFAULT 'en',
  `uuid` varchar(64) DEFAULT NULL,
  `in_master_schedule` tinyint(1) NOT NULL DEFAULT 1,
  `schedule_type` enum('shift','central') NOT NULL DEFAULT 'shift',
  `lite_2fa_secret` varchar(512) DEFAULT NULL COMMENT 'AES-256-GCM, v2. prefix, key in .wcc_config - see inc/appkey.php',
  `lite_2fa_last_time` datetime DEFAULT NULL,
  `lite_2fa_last_ip` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `username` (`username`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `badge_number` (`badge_number`),
  UNIQUE KEY `api_key` (`api_key`),
  UNIQUE KEY `uuid` (`uuid`),
  UNIQUE KEY `api_key_2` (`api_key`),
  KEY `idx_status` (`status`),
  KEY `idx_workshop` (`workshop_id`),
  KEY `idx_last_login` (`last_login`),
  CONSTRAINT `chk_users_schedule_type` CHECK (`schedule_type` <> ''),
  CONSTRAINT `chk_users_status` CHECK (`status` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `uuid_rules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `uuid_rules` (
  `rule_id` int(11) NOT NULL AUTO_INCREMENT,
  `target_entity` varchar(100) DEFAULT 'Equipment',
  `category` varchar(255) NOT NULL,
  `prefix` varchar(50) DEFAULT '',
  `suffix` varchar(50) DEFAULT '',
  `serial_length` int(11) DEFAULT 4,
  `current_serial` int(11) DEFAULT 1,
  `random_chars` int(11) DEFAULT 0,
  `char_type` varchar(50) DEFAULT 'NUMERIC',
  PRIMARY KEY (`rule_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `vendors_suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `vendors_suppliers` (
  `vendor_id` int(11) NOT NULL AUTO_INCREMENT,
  `vendor_name` varchar(100) NOT NULL,
  `primary_contact_name` varchar(100) DEFAULT NULL,
  `contact_email` varchar(100) DEFAULT NULL,
  `contact_phone` varchar(50) DEFAULT NULL,
  `emergency_contact` varchar(100) DEFAULT NULL,
  `payment_terms` varchar(50) DEFAULT NULL,
  `vendor_address` text DEFAULT NULL,
  `shipping_time` varchar(100) DEFAULT NULL,
  `vendor_type` varchar(50) DEFAULT NULL,
  `vendor_remarks` text DEFAULT NULL,
  `rating` decimal(3,2) DEFAULT 5.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`vendor_id`),
  UNIQUE KEY `vendor_name` (`vendor_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `wo_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `wo_attachments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `wo_id` varchar(50) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `caption` varchar(500) DEFAULT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `made_at` datetime DEFAULT NULL,
  `client_action_id` varchar(64) DEFAULT NULL,
  `after_state` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `wo_id` (`wo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `wo_step_times`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `wo_step_times` (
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
  UNIQUE KEY `uq_wo_step_times_task` (`wo_id`,`task_idx`),
  KEY `idx_wo_step_times_code` (`action_id`,`checklist_id`),
  KEY `idx_wo_step_times_flag` (`flag`,`verdict`),
  KEY `fk_wo_step_times_user` (`user_id`),
  KEY `fk_wo_step_times_verdict` (`verdict_by`),
  CONSTRAINT `fk_wo_step_times_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_wo_step_times_verdict` FOREIGN KEY (`verdict_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_wo_step_times_wo` FOREIGN KEY (`wo_id`) REFERENCES `work_orders` (`wo_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_wo_step_times_source` CHECK (`source` in ('pc','phone')),
  CONSTRAINT `chk_wo_step_times_flag` CHECK (`flag` in ('','long','clock','gap')),
  CONSTRAINT `chk_wo_step_times_verdict` CHECK (`verdict` is null or `verdict` in ('count','leave'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `wo_time_periods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `wo_time_periods` (
  `period_id` int(11) NOT NULL AUTO_INCREMENT,
  `starts_on` date NOT NULL,
  `ends_on` date NOT NULL COMMENT 'the last day; moves with the period length while the period is open',
  `closed_at` datetime DEFAULT NULL COMMENT 'when its proposals were made; NULL = running',
  PRIMARY KEY (`period_id`),
  UNIQUE KEY `uq_wo_time_periods_start` (`starts_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `wo_time_proposals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `wo_time_proposals` (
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
  UNIQUE KEY `uq_wo_time_proposals_key` (`period_id`,`action_id`,`checklist_id`),
  KEY `idx_wo_time_proposals_subject` (`action_id`,`checklist_id`),
  KEY `fk_wo_time_proposals_by` (`decided_by`),
  CONSTRAINT `fk_wo_time_proposals_by` FOREIGN KEY (`decided_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_wo_time_proposals_period` FOREIGN KEY (`period_id`) REFERENCES `wo_time_periods` (`period_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_wo_time_proposals_state` CHECK (`state` in ('pending','applied','rejected','superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `work_order_levels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `work_order_levels` (
  `wo_id` int(11) NOT NULL,
  `level_id` int(11) NOT NULL,
  `level_name` varchar(100) NOT NULL COMMENT 'as it was called when the order was made',
  `checklist_id` int(11) DEFAULT NULL,
  `is_own` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = the order''s own level, 0 = a lower level it also does',
  PRIMARY KEY (`wo_id`,`level_id`),
  KEY `idx_wo_levels_level` (`level_id`,`is_own`),
  CONSTRAINT `fk_wo_levels_order` FOREIGN KEY (`wo_id`) REFERENCES `work_orders` (`wo_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_wo_levels_own` CHECK (`is_own` in (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `work_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `work_orders` (
  `wo_id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `equipment_id` int(11) DEFAULT NULL,
  `parts_list` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`parts_list`)),
  `checklist_data` mediumtext DEFAULT NULL COMMENT 'JSON array snapshot of checklist items',
  `assigned_to` int(11) DEFAULT NULL,
  `status` enum('Scheduled','In Progress','Completed','Cancelled','Missed') DEFAULT 'Scheduled',
  `completed_date` datetime DEFAULT NULL,
  `completed_by` int(11) DEFAULT NULL,
  `scheduled_date` date DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `time_source` enum('measured','entered') NOT NULL DEFAULT 'measured' COMMENT 'measured = stamped by the server; entered = stated by the technician at completion (see 0055)',
  `closing_secs` int(11) DEFAULT NULL COMMENT 'from the last tick to Complete',
  `fast_reason` varchar(500) DEFAULT NULL COMMENT 'why it went faster than expected; set = faster than usual',
  `deleted_at` timestamp NULL DEFAULT NULL,
  `level_id` int(11) DEFAULT NULL COMMENT 'maintenance_levels.id carried from the schedule or its checklist',
  `pm_schedule_id` int(11) DEFAULT NULL COMMENT 'the schedule that generated this, so recurrence can dedupe on open work',
  `trigger_reason` varchar(32) DEFAULT NULL COMMENT 'days | cycles | manual - why this work order exists',
  `safety_note` text DEFAULT NULL COMMENT 'the checklists'' safety notes when the order was made',
  `covered_by_wo_id` int(11) DEFAULT NULL COMMENT 'closed because this higher order holds its work; status is Cancelled',
  PRIMARY KEY (`wo_id`),
  KEY `assigned_to` (`assigned_to`),
  KEY `idx_deleted_at` (`deleted_at`),
  KEY `idx_wo_pm_schedule` (`pm_schedule_id`,`status`),
  KEY `idx_wo_equipment` (`equipment_id`,`status`),
  KEY `idx_wo_covered_by` (`covered_by_wo_id`),
  KEY `idx_wo_scheduled_date` (`scheduled_date`),
  CONSTRAINT `chk_work_orders_status` CHECK (`status` <> ''),
  CONSTRAINT `chk_work_orders_time_source` CHECK (`time_source` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `workshops`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `workshops` (
  `workshop_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `location` varchar(255) DEFAULT '',
  `status` varchar(50) DEFAULT 'Active',
  `display_order` int(11) DEFAULT 0,
  PRIMARY KEY (`workshop_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

