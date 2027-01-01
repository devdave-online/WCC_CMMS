-- 0035 - E10: ppr_downtime_codes + ppr_scrap_codes become one ppr_reason_codes table.
--
-- Two tables with identical structure (id, code, name, active, sort_order, created_at,
-- updated_at), six rows each, and two copies of the same CRUD endpoint to maintain. The E10
-- review recorded them as "structurally identical but semantically distinct - merging is a
-- preference, not a defect"; David's decision on 2026-09-16 was to merge, with a `kind`
-- column carrying the distinction that used to be carried by the table name.
--
-- `kind` is an ENUM so the two meanings stay closed: this database has no STRICT_TRANS_TABLES,
-- but the CHECK constraint below is enforced by MariaDB 10.4 regardless, and an invalid value
-- would otherwise be silently blanked (a defect this codebase has already been bitten by).
--
-- The primary key becomes (kind, id) rather than id: the two tables numbered their rows
-- independently, so "dt-1" and "sc-1" could both exist. Nothing outside PPR references these
-- ids, and the endpoints address a code by id WITHIN its kind.

CREATE TABLE IF NOT EXISTS `ppr_reason_codes` (
    `kind`       VARCHAR(16)  NOT NULL,
    `id`         VARCHAR(64)  NOT NULL,
    `code`       VARCHAR(32)  NOT NULL,
    `name`       VARCHAR(160) NOT NULL,
    `active`     TINYINT(1)   NOT NULL DEFAULT 1,
    `sort_order` INT          NOT NULL DEFAULT 0,
    `created_at` VARCHAR(40)  NULL,
    `updated_at` VARCHAR(40)  NULL,
    PRIMARY KEY (`kind`, `id`),
    -- each table had UNIQUE(code); the merged one keeps that per kind, so "EQP" as a downtime
    -- code and "EQP" as a scrap code can coexist while neither can be duplicated in its own list
    UNIQUE KEY `uq_ppr_reason_code` (`kind`, `code`),
    KEY `idx_reason_kind_sort` (`kind`, `sort_order`),
    CONSTRAINT `chk_ppr_reason_kind` CHECK (`kind` IN ('downtime', 'scrap'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `ppr_reason_codes` (`kind`, `id`, `code`, `name`, `active`, `sort_order`, `created_at`, `updated_at`)
SELECT 'downtime', `id`, `code`, `name`, `active`, `sort_order`, `created_at`, `updated_at` FROM `ppr_downtime_codes`;

INSERT IGNORE INTO `ppr_reason_codes` (`kind`, `id`, `code`, `name`, `active`, `sort_order`, `created_at`, `updated_at`)
SELECT 'scrap', `id`, `code`, `name`, `active`, `sort_order`, `created_at`, `updated_at` FROM `ppr_scrap_codes`;

DROP TABLE IF EXISTS `ppr_downtime_codes`;
DROP TABLE IF EXISTS `ppr_scrap_codes`;
