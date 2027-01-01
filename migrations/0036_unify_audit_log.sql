-- 0036 - E10: one audit trail. audit_log absorbs ppr_audit_log and ppcl_s_audit_log.
--
-- Three trails for one product: the CMMS one (actor/action/entity with before+after JSON), and
-- a near-identical pair in the two modules (actor/action/entity with a summary and meta), one
-- of which had four extra columns for field-level changes. Answering "what happened to this
-- plant at 14:00" meant three queries and three shapes. Consolidated on David's decision,
-- 2026-09-16 (E10).
--
-- THE CLOCK. This mattered more than the columns. The CMMS trail stamped rows with MariaDB's
-- CURRENT_TIMESTAMP; both module trails wrote PHP's date('c') into a VARCHAR. On this machine
-- those two clocks are an hour apart, so merging them as-written would have produced a single
-- ordered trail in which an event can precede its own cause. Everything now takes its time
-- from the database: created_at keeps DEFAULT CURRENT_TIMESTAMP and the module writers no
-- longer send a timestamp. The rows carried over below are converted from their ISO strings -
-- they keep the time they were written with, which is the honest thing to do with history.
--
-- IDENTITY. Module rows had their own string ids ('aud_9f3c…'), which appear in their APIs, so
-- they are preserved in event_id rather than thrown away; (module, event_id) is unique. The
-- CMMS rows keep log_id, which is what its REST resource addresses.

ALTER TABLE `audit_log`
    ADD COLUMN `module`       VARCHAR(8)   NOT NULL DEFAULT 'cmms' AFTER `log_id`,
    ADD COLUMN `event_id`     VARCHAR(64)  NULL AFTER `module`,
    ADD COLUMN `actor_ref`    VARCHAR(64)  NULL AFTER `actor_user_id`,
    ADD COLUMN `username`     VARCHAR(80)  NULL AFTER `actor_ref`,
    ADD COLUMN `display_name` VARCHAR(120) NULL AFTER `username`,
    ADD COLUMN `entity_label` VARCHAR(255) NULL AFTER `entity_id`,
    ADD COLUMN `path_label`   VARCHAR(512) NULL AFTER `entity_label`,
    ADD COLUMN `field_name`   VARCHAR(120) NULL AFTER `path_label`,
    ADD COLUMN `old_value`    TEXT         NULL AFTER `field_name`,
    ADD COLUMN `new_value`    TEXT         NULL AFTER `old_value`,
    ADD COLUMN `summary`      TEXT         NULL AFTER `after_json`,
    ADD COLUMN `meta_json`    LONGTEXT     NULL AFTER `notes`,
    ADD KEY `idx_audit_module` (`module`, `created_at`),
    ADD UNIQUE KEY `uq_audit_module_event` (`module`, `event_id`);

-- entity_type/entity_id are NOT NULL on the CMMS table but nullable in the modules; a module
-- row without an entity becomes '' rather than being dropped or blocking the migration.
INSERT INTO `audit_log`
    (`module`, `event_id`, `created_at`, `actor_ref`, `username`, `display_name`,
     `action`, `entity_type`, `entity_id`, `entity_label`, `summary`, `meta_json`)
SELECT 'ppr', `id`,
       CAST(REPLACE(LEFT(`created_at`, 19), 'T', ' ') AS DATETIME),
       `user_id`, `username`, `display_name`,
       `action`, COALESCE(`entity_type`, ''), COALESCE(`entity_id`, ''), `entity_label`,
       `summary`, `meta_json`
FROM `ppr_audit_log`;

INSERT INTO `audit_log`
    (`module`, `event_id`, `created_at`, `actor_ref`, `username`, `display_name`,
     `action`, `entity_type`, `entity_id`, `entity_label`, `path_label`, `field_name`,
     `old_value`, `new_value`, `summary`, `meta_json`)
SELECT 'ppcl', `id`,
       CAST(REPLACE(LEFT(`created_at`, 19), 'T', ' ') AS DATETIME),
       `user_id`, `username`, `display_name`,
       `action`, COALESCE(`entity_type`, ''), COALESCE(`entity_id`, ''), `entity_label`,
       `path_label`, `field_name`, `old_value`, `new_value`, `summary`, `meta_json`
FROM `ppcl_s_audit_log`;

DROP TABLE IF EXISTS `ppr_audit_log`;
DROP TABLE IF EXISTS `ppcl_s_audit_log`;
