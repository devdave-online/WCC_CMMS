-- 0101 - finished checklists as PDF and to network printers (OP-111, David 2026-12-24).
--
-- ppcl_s_printers     the network printers entered in Process Parameters -> Module settings. Empty on every installation.
--                     Port and path are fixed by the kind (raw 9100; ipp 631, /ipp/print), so they are no columns.
-- ppcl.records.print  save a record as PDF and send it to a printer. Everyone who may see records and holds it: the levels 1 to 4
--                     get it from wcc_module_default_flags(); the built-in Engineer stores its keys, so it is granted here.
--
-- Idempotent.

CREATE TABLE IF NOT EXISTS `ppcl_s_printers` (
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
  CONSTRAINT `chk_ppcl_s_printers_kind` CHECK (`kind` IN ('raw', 'ipp')),
  CONSTRAINT `chk_ppcl_s_printers_paper` CHECK (`paper` IN ('A4', 'A3', 'Letter'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."ppcl.records.print"', true)
 WHERE role_level = 7 AND name = 'Engineer' AND JSON_VALID(permissions_json)
   AND JSON_EXTRACT(permissions_json, '$."ppcl.records.print"') IS NULL;
