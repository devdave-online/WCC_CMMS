-- 0092 - a machine's status history (OP-98 A, David 2026-11-04: "keep a status history, so each period uses the state the machine had then").
--
-- equipment.is_active is today's state only. This table keeps every change of in_service - the Active box ticked (is_active = 1)
-- and the machine not retired (deleted_at IS NULL) - on the database clock. inc/equipment_status.php writes it, from every door
-- that writes the flag; inc/kpi.php wcc_kpi_in_service() reads it. A placeholder is no machine and has no rows.
--
-- Existing machines start with the state they have today, from 2000-01-01: as far back as any period, so a period before this
-- migration reads today's flag, the best that is known. A machine already retired counts as in service until its deleted_at:
-- the retirement zeroed its flag, so the flag it had before is not on the row.

CREATE TABLE IF NOT EXISTS `equipment_status_history` (
  `history_id` int(11) NOT NULL AUTO_INCREMENT,
  `equip_id` int(11) NOT NULL,
  `in_service` tinyint(1) NOT NULL COMMENT '1 = the Active box ticked and not retired, from changed_at until the next row of the machine',
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp() COMMENT 'database clock; 2000-01-01 on a baseline row = as far back as any period',
  `source` varchar(16) NOT NULL COMMENT 'baseline | vault | batch | rest | retire | restore | import',
  PRIMARY KEY (`history_id`),
  KEY `idx_esh_machine_time` (`equip_id`, `changed_at`, `history_id`),
  CONSTRAINT `fk_esh_equip` FOREIGN KEY (`equip_id`) REFERENCES `equipment` (`equip_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_esh_in_service` CHECK (`in_service` IN (0, 1)),
  CONSTRAINT `chk_esh_source` CHECK (`source` IN ('baseline', 'vault', 'batch', 'rest', 'retire', 'restore', 'import'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `equipment_status_history` (`equip_id`, `in_service`, `changed_at`, `source`)
SELECT `equip_id`, (COALESCE(`is_active`, 0) = 1 OR `deleted_at` IS NOT NULL), '2000-01-01 00:00:00', 'baseline'
  FROM `equipment`
 WHERE `is_placeholder` = 0
   AND NOT EXISTS (SELECT 1 FROM `equipment_status_history` h WHERE h.`equip_id` = `equipment`.`equip_id`);

INSERT INTO `equipment_status_history` (`equip_id`, `in_service`, `changed_at`, `source`)
SELECT `equip_id`, 0, `deleted_at`, 'retire'
  FROM `equipment`
 WHERE `is_placeholder` = 0 AND `deleted_at` IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM `equipment_status_history` h WHERE h.`equip_id` = `equipment`.`equip_id` AND h.`source` = 'retire');
