-- 0064 - PPCL signatures: mandated by a tick or not used at all; pins belong to one person; registrations over the
-- expected rate are flagged (OP-12 and OP-15, David's decisions of 2026-10-14; code: inc/ppcl_execute.php,
-- inc/ppcl_params.php, inc/ppcl_overrate.php).
--
-- 1. SIGNATURES. "We either mandate it (through a tick box) or we don't use it at all; this is individual for every
--    set or report." A set whose requireSignature is ticked (parameter_sets_json) is signed when it is finished, by
--    the person filling it in and by every engineer who approved an out-of-limit value in it; an unticked set shows
--    no signature pad. The configuration gets its own tick for the final sign-off of the record:
--      ppcl_s_processes.require_record_signature        1 = the sign-off signature is mandatory, 0 = no pad at all
--      ppcl_s_config_templates.require_record_signature  copied to every configuration made from the template
--    Both default to 0: no configuration asked for a record signature before, and the owner decided below that
--    every existing tick is cleared - nothing is mandated until somebody ticks it again on purpose.
--
-- 2. EXISTING TICKS ARE CLEARED (David: "CLEAR every existing requireSignature tick"). Before this migration the
--    tick did not mean what it means now: the run page drew one signature at the end and copied it into every ticked
--    set. Every set of every configuration and template is set to "requireSignature": false. Each configuration and
--    template that had a tick gets an audit row first (module ppcl, action signature.ticks_cleared, field
--    requireSignature, true -> false, meta naming this migration), so the trail says when and why the tick went.
--    The revision is NOT raised: a checklist in progress keeps going, and only loses a requirement.
--    How: REGEXP_REPLACE on the stored JSON text, value true / a number / a plain string -> false (PHP read all of
--    them with !empty()). A string value cannot match inside another string: there every quote is escaped. The
--    JSON_VALID guard skips a row the replacement would break (a value holding an escaped quote) - none exists;
--    such a row would keep its tick and show up in the audit as not cleared (no audit row for it).
--    Proven on sample texts before writing this file (scratchpad psg_probe2.php): true, 1, 1.0, "yes", "" become
--    false; null and false stay; a parameter label quoting "requireSignature":true is untouched; pretty-printed JSON
--    works; an escaped quote in the value is refused by the guard.
--    Records registered before this change keep their single signature (payload "signature", copied into the sets
--    it applied to); the record page shows it once.
--
-- 3. REGISTRATION LIMIT. ppcl_s_processes.rate_allowance (1.00 .. 10.00, default 2.00): registrations of the
--    configuration on one calendar day above (its must-check schedule's expected count per day, schedule_json of
--    0059) x allowance are ACCEPTED BUT FLAGGED. A configuration without a schedule has no limit. The flag is the
--    record's payload "overRate" {flagged, count, expected, allowance, limit, day, mode}; ppcl_s_records.over_rate is
--    a STORED copy computed by the database (the 0062 pattern: no writer needs to know it, it can never disagree with
--    the payload) and indexed for the register's filter. JSON_VALUE of a JSON true is '1' on MariaDB 10.4 (checked).
--
-- 4. PINS. A pin is one person's favourite configuration: ppcl_s_config_pins (user, configuration), removed with
--    either. The global ppcl_s_processes.pinned is cleared and no code reads it any more; the column stays because
--    GET api/ppcl/store.php returns it (an API contract) - always 0 from now on. Each configuration that was pinned
--    gets an audit row (action pin.global_cleared).
--
-- Idempotent: ADD COLUMN / INDEX IF NOT EXISTS, CREATE TABLE IF NOT EXISTS, INSERT IGNORE on the audit event ids,
-- and the UPDATEs change nothing on a second run. schema.sql is regenerated separately.

ALTER TABLE ppcl_s_processes
    ADD COLUMN IF NOT EXISTS require_record_signature TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = the record sign-off signature is mandatory, 0 = no signature pad at sign-off (0064)',
    ADD COLUMN IF NOT EXISTS rate_allowance DECIMAL(4,2) NOT NULL DEFAULT 2.00
        COMMENT 'registrations per day above schedule x allowance are flagged; no schedule = no limit (0064)'
        CHECK (rate_allowance >= 1 AND rate_allowance <= 10);

ALTER TABLE ppcl_s_config_templates
    ADD COLUMN IF NOT EXISTS require_record_signature TINYINT(1) NOT NULL DEFAULT 0
        COMMENT 'copied to every configuration made from this template (0064)';

ALTER TABLE ppcl_s_records
    ADD COLUMN IF NOT EXISTS over_rate TINYINT(1)
        AS (IF(JSON_VALUE(payload_json, '$.overRate.flagged') IN ('1', 'true'), 1, 0)) STORED
        COMMENT 'payload overRate.flagged: registered above the expected rate, computed by the database (0064)'
        AFTER voided,
    ADD INDEX IF NOT EXISTS idx_ppcl_rec_over_rate (over_rate, completed_at);

CREATE TABLE IF NOT EXISTS ppcl_s_config_pins (
    user_id    INT NOT NULL,
    process_id VARCHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, process_id),
    KEY idx_ppcl_pins_process (process_id),
    CONSTRAINT fk_ppcl_pins_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ppcl_pins_process FOREIGN KEY (process_id) REFERENCES ppcl_s_processes (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='PPCL: one person''s pinned configurations, listed first on the run page (0064)';

-- the trail first, then the change
INSERT IGNORE INTO audit_log (module, event_id, actor_ref, username, display_name, action, entity_type, entity_id, entity_label,
                              field_name, old_value, new_value, summary, meta_json)
SELECT 'ppcl', CONCAT('mig0064_sig_', MD5(id)), 'system', 'system', 'Migration 0064', 'signature.ticks_cleared', 'configuration', id, LEFT(name, 255),
       'requireSignature', 'true', 'false',
       CONCAT('Migration 0064 cleared the "must sign" ticks of configuration "', LEFT(name, 200), '": signatures are mandated per set or not used (OP-12)'),
       '{"migration":"0064","decision":"OP-12 2026-10-14"}'
  FROM ppcl_s_processes
 WHERE parameter_sets_json REGEXP '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")'
   AND JSON_VALID(REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false'))
   AND parameter_sets_json <> REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false');

INSERT IGNORE INTO audit_log (module, event_id, actor_ref, username, display_name, action, entity_type, entity_id, entity_label,
                              field_name, old_value, new_value, summary, meta_json)
SELECT 'ppcl', CONCAT('mig0064_tsig_', MD5(id)), 'system', 'system', 'Migration 0064', 'signature.ticks_cleared', 'template', id, LEFT(name, 255),
       'requireSignature', 'true', 'false',
       CONCAT('Migration 0064 cleared the "must sign" ticks of template "', LEFT(name, 200), '": signatures are mandated per set or not used (OP-12)'),
       '{"migration":"0064","decision":"OP-12 2026-10-14"}'
  FROM ppcl_s_config_templates
 WHERE parameter_sets_json REGEXP '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")'
   AND JSON_VALID(REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false'))
   AND parameter_sets_json <> REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false');

INSERT IGNORE INTO audit_log (module, event_id, actor_ref, username, display_name, action, entity_type, entity_id, entity_label,
                              field_name, old_value, new_value, summary, meta_json)
SELECT 'ppcl', CONCAT('mig0064_pin_', MD5(id)), 'system', 'system', 'Migration 0064', 'pin.global_cleared', 'configuration', id, LEFT(name, 255),
       'pinned', '1', '0',
       CONCAT('Migration 0064 cleared the shared pin of configuration "', LEFT(name, 200), '": pins belong to one person now (OP-15)'),
       '{"migration":"0064","decision":"OP-15 2026-10-14"}'
  FROM ppcl_s_processes
 WHERE pinned <> 0;

UPDATE ppcl_s_processes
   SET parameter_sets_json = REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false')
 WHERE parameter_sets_json REGEXP '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")'
   AND JSON_VALID(REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false'));

UPDATE ppcl_s_config_templates
   SET parameter_sets_json = REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false')
 WHERE parameter_sets_json REGEXP '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")'
   AND JSON_VALID(REGEXP_REPLACE(parameter_sets_json, '"requireSignature"[[:space:]]*:[[:space:]]*(true|-?[0-9][0-9.eE+-]*|"[^"]*")', '"requireSignature":false'));

UPDATE ppcl_s_processes SET pinned = 0 WHERE pinned <> 0;
