-- 0062 - A PPCL register record carries its configuration and its product as indexed columns.
--
-- A record keeps where it was filled inside payload_json (hierarchy.processId, hierarchy.productId). Every query
-- that filters or groups by the configuration or the product - the register's process= and product= filters
-- (inc/ppcl_records.php), Coverage and Analytics (inc/ppcl_insight.php), the records per configuration and the
-- guard that refuses to delete a configuration a record names (inc/ppcl_structure.php) - parsed the JSON of every
-- row, signature images included, on every request. The delete guard did it under LOCK IN SHARE MODE, so with no
-- index to walk it locked the whole table.
--
-- process_id / product_id are STORED generated columns: the database computes them on every INSERT and UPDATE, so
-- no writer (api/ppcl/records.php, api/ppcl/store.php, the Execute page) needs to know they exist, and the copy can
-- never disagree with the payload.
--
-- The expression is JSON_VALUE, not JSON_UNQUOTE(JSON_EXTRACT(...)). Proven on a scratch copy of this table
-- (2026-10-14): JSON_UNQUOTE(JSON_EXTRACT(...)) turns a JSON null into the string 'null' and an object into its
-- text, and under STRICT_TRANS_TABLES it makes the INSERT of a payload that is not valid JSON fail (warning 4038
-- raised to an error). JSON_VALUE gives NULL for all three in every sql_mode - exactly what the JSON_VALUE queries
-- it replaces saw. An id longer than the column (64 characters) is no id this module can hold (every id column is
-- VARCHAR(64)): it becomes NULL, instead of a truncated id (default mode) or a failed INSERT (strict mode).
--
-- Indexes (process_id, completed_at) and (product_id, completed_at): the leading column serves the equality filters,
-- the IN () of the delete guard and the GROUP BY; completed_at serves the register's newest-first order and the
-- Analytics date range within one configuration or product.
--
-- Idempotent: ADD COLUMN IF NOT EXISTS and ADD INDEX IF NOT EXISTS (MariaDB 10.4). The ALTER computes the columns
-- of the rows already stored. schema.sql is regenerated separately.

ALTER TABLE ppcl_s_records
    ADD COLUMN IF NOT EXISTS process_id VARCHAR(64)
        AS (IF(CHAR_LENGTH(JSON_VALUE(payload_json, '$.hierarchy.processId')) <= 64, JSON_VALUE(payload_json, '$.hierarchy.processId'), NULL)) STORED
        COMMENT 'payload hierarchy.processId (the configuration), computed by the database - 0062'
        AFTER payload_json,
    ADD COLUMN IF NOT EXISTS product_id VARCHAR(64)
        AS (IF(CHAR_LENGTH(JSON_VALUE(payload_json, '$.hierarchy.productId')) <= 64, JSON_VALUE(payload_json, '$.hierarchy.productId'), NULL)) STORED
        COMMENT 'payload hierarchy.productId, computed by the database - 0062'
        AFTER process_id,
    ADD INDEX IF NOT EXISTS idx_ppcl_rec_process (process_id, completed_at),
    ADD INDEX IF NOT EXISTS idx_ppcl_rec_product (product_id, completed_at);
