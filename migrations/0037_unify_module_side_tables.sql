-- 0037 - E10: the four remaining PPR/PPCL table pairs become one table each.
--
--   ppr_api_keys            + ppcl_s_api_keys            -> module_api_keys
--   ppr_sessions            + ppcl_s_sessions            -> module_sessions
--   ppr_webhooks            + ppcl_s_webhooks            -> module_webhooks
--   ppr_webhook_deliveries  + ppcl_s_webhook_deliveries  -> module_webhook_deliveries
--   ppr_attachments         + ppcl_s_attachments         -> module_attachments
--
-- These were exact structural twins - the E10 review measured seven pairs at Jaccard 1.00 and
-- named them the copy-paste twin architecture of the two modules. Every pair is empty today,
-- so nothing is migrated in this database; the INSERT ... SELECT statements are still here
-- because another install (the demo box) may have rows, and a migration that only works on an
-- empty database is a trap rather than a migration.
--
-- WHAT THIS CHANGES BEYOND TIDINESS, stated plainly: `module` is now a SECURITY BOUNDARY. Two
-- modules' API keys and session tokens sit in one table, so a query that forgets its module
-- predicate would let a PPCL key authenticate against PPR. Every query gained that predicate
-- in the same change, and _audit/verify_module_isolation.php proves it by planting a key, a
-- session, a webhook and an attachment in one module and requiring the other to reject them.

CREATE TABLE IF NOT EXISTS `module_api_keys` (
    `module`           VARCHAR(8)   NOT NULL,
    `id`               VARCHAR(64)  NOT NULL,
    `name`             VARCHAR(120) NOT NULL,
    `key_prefix`       VARCHAR(16)  NOT NULL DEFAULT '',
    `key_hash`         VARCHAR(64)  NOT NULL,
    `permissions_json` LONGTEXT     NULL,
    `project_ids_json` LONGTEXT     NULL,          -- PPR only; NULL for PPCL keys
    `active`           TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`       VARCHAR(40)  NULL,
    `last_used_at`     VARCHAR(40)  NULL,
    `created_by`       VARCHAR(64)  NULL,
    PRIMARY KEY (`module`, `id`),
    KEY `idx_mak_hash` (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `module_api_keys`
    (`module`, `id`, `name`, `key_prefix`, `key_hash`, `permissions_json`, `project_ids_json`, `active`, `created_at`, `last_used_at`, `created_by`)
SELECT 'ppr', `id`, `name`, `key_prefix`, `key_hash`, `permissions_json`, `project_ids_json`, `active`, `created_at`, `last_used_at`, `created_by`
FROM `ppr_api_keys`;

INSERT IGNORE INTO `module_api_keys`
    (`module`, `id`, `name`, `key_prefix`, `key_hash`, `permissions_json`, `project_ids_json`, `active`, `created_at`, `last_used_at`, `created_by`)
SELECT 'ppcl', `id`, `name`, `key_prefix`, `key_hash`, `permissions_json`, NULL, `active`, `created_at`, `last_used_at`, `created_by`
FROM `ppcl_s_api_keys`;

CREATE TABLE IF NOT EXISTS `module_sessions` (
    `module`     VARCHAR(8)  NOT NULL,
    `token`      VARCHAR(64) NOT NULL,
    `user_id`    VARCHAR(64) NOT NULL,
    `expires_at` DATETIME    NOT NULL,
    `created_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`module`, `token`),
    KEY `idx_msess_user` (`module`, `user_id`),
    KEY `idx_msess_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `module_sessions` (`module`, `token`, `user_id`, `expires_at`, `created_at`)
SELECT 'ppr', `token`, `user_id`, `expires_at`, `created_at` FROM `ppr_sessions`;
INSERT IGNORE INTO `module_sessions` (`module`, `token`, `user_id`, `expires_at`, `created_at`)
SELECT 'ppcl', `token`, `user_id`, `expires_at`, `created_at` FROM `ppcl_s_sessions`;

CREATE TABLE IF NOT EXISTS `module_webhooks` (
    `module`           VARCHAR(8)   NOT NULL,
    `id`               VARCHAR(64)  NOT NULL,
    `name`             VARCHAR(120) NOT NULL,
    `url`              TEXT         NOT NULL,
    `secret`           VARCHAR(128) NULL,
    `events_json`      LONGTEXT     NULL,
    `active`           TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`       VARCHAR(40)  NULL,
    `last_fired_at`    VARCHAR(40)  NULL,
    `last_status_code` INT          NULL,
    `last_error`       TEXT         NULL,
    `created_by`       VARCHAR(64)  NULL,
    PRIMARY KEY (`module`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `module_webhooks`
    (`module`, `id`, `name`, `url`, `secret`, `events_json`, `active`, `created_at`, `last_fired_at`, `last_status_code`, `last_error`, `created_by`)
SELECT 'ppr', `id`, `name`, `url`, `secret`, `events_json`, `active`, `created_at`, `last_fired_at`, `last_status_code`, `last_error`, `created_by`
FROM `ppr_webhooks`;

INSERT IGNORE INTO `module_webhooks`
    (`module`, `id`, `name`, `url`, `secret`, `events_json`, `active`, `created_at`, `last_fired_at`, `last_status_code`, `last_error`, `created_by`)
SELECT 'ppcl', `id`, `name`, `url`, `secret`, `events_json`, `active`, `created_at`, `last_fired_at`, `last_status_code`, `last_error`, `created_by`
FROM `ppcl_s_webhooks`;

CREATE TABLE IF NOT EXISTS `module_webhook_deliveries` (
    `module`           VARCHAR(8)   NOT NULL,
    `id`               VARCHAR(64)  NOT NULL,
    `webhook_id`       VARCHAR(64)  NOT NULL,
    `event`            VARCHAR(80)  NOT NULL,
    `payload_json`     LONGTEXT     NULL,
    `success`          TINYINT(1)   NOT NULL DEFAULT 0,
    `status_code`      INT          NULL,
    `response_snippet` VARCHAR(500) NULL,
    `created_at`       VARCHAR(40)  NULL,
    PRIMARY KEY (`module`, `id`),
    KEY `idx_mwd_hook` (`module`, `webhook_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `module_webhook_deliveries`
    (`module`, `id`, `webhook_id`, `event`, `payload_json`, `success`, `status_code`, `response_snippet`, `created_at`)
SELECT 'ppr', `id`, `webhook_id`, `event`, `payload_json`, `success`, `status_code`, `response_snippet`, `created_at`
FROM `ppr_webhook_deliveries`;

INSERT IGNORE INTO `module_webhook_deliveries`
    (`module`, `id`, `webhook_id`, `event`, `payload_json`, `success`, `status_code`, `response_snippet`, `created_at`)
SELECT 'ppcl', `id`, `webhook_id`, `event`, `payload_json`, `success`, `status_code`, `response_snippet`, `created_at`
FROM `ppcl_s_webhook_deliveries`;

CREATE TABLE IF NOT EXISTS `module_attachments` (
    `module`           VARCHAR(8)   NOT NULL,
    `id`               VARCHAR(64)  NOT NULL,
    `entity_type`      VARCHAR(64)  NOT NULL,
    `entity_id`        VARCHAR(64)  NOT NULL,
    `filename`         VARCHAR(255) NOT NULL,
    `original_name`    VARCHAR(255) NULL,
    `mime`             VARCHAR(120) NULL,
    `size_bytes`       INT UNSIGNED NOT NULL DEFAULT 0,
    `note`             VARCHAR(500) NULL,
    `uploaded_by`      VARCHAR(64)  NULL,
    `uploaded_by_name` VARCHAR(120) NULL,
    `created_at`       VARCHAR(40)  NULL,
    PRIMARY KEY (`module`, `id`),
    KEY `idx_matt_entity` (`module`, `entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `module_attachments`
    (`module`, `id`, `entity_type`, `entity_id`, `filename`, `original_name`, `mime`, `size_bytes`, `note`, `uploaded_by`, `uploaded_by_name`, `created_at`)
SELECT 'ppr', `id`, `entity_type`, `entity_id`, `filename`, `original_name`, `mime`, `size_bytes`, `note`, `uploaded_by`, `uploaded_by_name`, `created_at`
FROM `ppr_attachments`;

INSERT IGNORE INTO `module_attachments`
    (`module`, `id`, `entity_type`, `entity_id`, `filename`, `original_name`, `mime`, `size_bytes`, `note`, `uploaded_by`, `uploaded_by_name`, `created_at`)
SELECT 'ppcl', `id`, `entity_type`, `entity_id`, `filename`, `original_name`, `mime`, `size_bytes`, `note`, `uploaded_by`, `uploaded_by_name`, `created_at`
FROM `ppcl_s_attachments`;

DROP TABLE IF EXISTS `ppr_api_keys`;
DROP TABLE IF EXISTS `ppcl_s_api_keys`;
DROP TABLE IF EXISTS `ppr_sessions`;
DROP TABLE IF EXISTS `ppcl_s_sessions`;
DROP TABLE IF EXISTS `ppr_webhooks`;
DROP TABLE IF EXISTS `ppcl_s_webhooks`;
DROP TABLE IF EXISTS `ppr_webhook_deliveries`;
DROP TABLE IF EXISTS `ppcl_s_webhook_deliveries`;
DROP TABLE IF EXISTS `ppr_attachments`;
DROP TABLE IF EXISTS `ppcl_s_attachments`;
