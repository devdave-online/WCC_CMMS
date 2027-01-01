-- 0098 - Equipment categories are a list (OP-109).
--
-- equipment.category was free text and nothing stood behind it. The categories in use become the rows of this table, each
-- spelling as it is: two that differ only in letter case or spaces stay two, and the page (_eam/equipment_categories.php)
-- shows them as look-alikes for a person to merge. The machines keep the NAME: uuid_rules, pcm_skills, pcm_responsibilities
-- and the REST answers all read it. inc/equipment_categories.php is the only writer of this table and renames every copy.
--
--   name_key   SHA2 of the name's own bytes: this collation sees "Press", "press" and "Press " as one, a unique key on the
--              name itself would refuse the rows an old site already has
--   is_active  0 = retired: stays on its machines, is not offered any more
--
-- A category only retired machines carry starts retired. The built-in AUX_RO numbering (it was written in the equipment
-- vault's code) becomes a code rule, so it follows a rename too.
--
-- Idempotent.

CREATE TABLE IF NOT EXISTS `equipment_categories` (
  `category_id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `name_key` char(64) NOT NULL COMMENT 'SHA2(name, 256): the exact spelling, once',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = retired: stays on its machines, not offered',
  `created_by` int(11) DEFAULT NULL COMMENT 'NULL = taken over from the machines',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uq_equipment_categories_key` (`name_key`),
  KEY `idx_equipment_categories_name` (`name`),
  KEY `fk_equipment_categories_by` (`created_by`),
  CONSTRAINT `fk_equipment_categories_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `chk_equipment_categories_active` CHECK (`is_active` IN (0, 1)),
  CONSTRAINT `chk_equipment_categories_name` CHECK (`name` <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `equipment_categories` (`name`, `name_key`, `is_active`)
SELECT MIN(x.`category`), x.k, MAX(x.live)
  FROM (SELECT `category`, SHA2(`category`, 256) AS k, `deleted_at` IS NULL AS live FROM `equipment` WHERE TRIM(COALESCE(`category`, '')) <> ''
        UNION ALL
        SELECT LEFT(`category`, 100), SHA2(LEFT(`category`, 100), 256), 1 FROM `uuid_rules` WHERE `target_entity` = 'Equipment' AND TRIM(COALESCE(`category`, '')) <> '') x
 GROUP BY x.k;

INSERT INTO `uuid_rules` (`target_entity`, `category`, `prefix`, `serial_length`, `current_serial`, `random_chars`, `char_type`)
SELECT 'Equipment', c.`name`, 'AUX_RO-', 5,
       (SELECT COALESCE(MAX(CAST(SUBSTRING(e.`asset_uuid`, 8) AS UNSIGNED)), 0) + 1 FROM `equipment` e WHERE e.`asset_uuid` LIKE 'AUX\_RO-%'), 0, 'NUMERIC'
  FROM `equipment_categories` c
 WHERE c.`name_key` = SHA2('AUX_RO', 256)
   AND NOT EXISTS (SELECT 1 FROM `uuid_rules` r WHERE r.`target_entity` = 'Equipment' AND r.`category` = 'AUX_RO');

-- who manages the list: Admin from the start; every other shipped role only picks. System Agent (99) carries only its own key.
UPDATE `role_definitions`
   SET `permissions_json` = JSON_SET(`permissions_json`, '$.manage_equipment_categories', `role_level` = 4)
 WHERE `role_level` IN (1, 2, 3, 4, 5, 6, 7)
   AND JSON_VALID(`permissions_json`)
   AND JSON_EXTRACT(`permissions_json`, '$.manage_equipment_categories') IS NULL;
