-- 0059 - PPCL must-check schedule: when a configuration is expected to be checked (rebuild of 2026-10-13).
--
-- The studio let an engineer set "Must-check schedule (Coverage)" on a configuration, but the value lived only in
-- the browser's store: no column held it, so the next pull from the server lost it and the Coverage board never
-- showed a "missed" day for anybody else. The rebuilt configuration page (_ppcl/configuration.php) stores it here.
--
-- ppcl_s_processes.schedule_json - NULL = no schedule (nothing is ever "missed"), otherwise one JSON object:
--   {"mode": "none"|"daily"|"shift"|"hours",
--    "days":   [1,2,3,4,5],   ISO-8601 weekdays (1 = Monday .. 7 = Sunday) on which a check is due; ascending, unique
--    "shifts": ["A","B"],     mode "shift" only: every named shift needs its own registration on a due day
--    "hours":  8}             mode "hours" only: a check is due every N hours (1..168); null otherwise
-- The full contract, and how Coverage reads it, is documented at the top of inc/ppcl_params.php.
--
-- Idempotent: ADD COLUMN IF NOT EXISTS (MariaDB 10.4). The CHECK refuses anything that is not JSON.

ALTER TABLE ppcl_s_processes
    ADD COLUMN IF NOT EXISTS schedule_json LONGTEXT NULL
        COMMENT 'must-check schedule {mode, days, shifts, hours}; NULL = none (inc/ppcl_params.php)'
        CHECK (schedule_json IS NULL OR JSON_VALID(schedule_json));
