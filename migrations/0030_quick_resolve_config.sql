-- 0030 - Quick Resolve becomes configurable, and estimated durations become visible.
--
-- Until now api/submit_instant_resolve.php fabricated a fixed 10-minute repair window for
-- every quick fix, and those minutes flowed into plant MTTR as if somebody had timed them.
-- The technician now picks the duration, and the row records that it was an ESTIMATE, so
-- the statistics page can separate estimated durations from measured ones.

ALTER TABLE ticket_actions
    ADD COLUMN duration_source VARCHAR(16) NOT NULL DEFAULT 'measured' AFTER action_end;

-- This box has no STRICT_TRANS_TABLES, so an invalid value would be stored silently as ''.
-- Same reasoning as the 14 CHECK constraints added for the enum columns.
ALTER TABLE ticket_actions
    ADD CONSTRAINT chk_ticket_actions_duration_source
    CHECK (duration_source IN ('measured','estimated'));

-- Backfill: quick resolve is the only writer that ever invented a window, and it stamps
-- both of these values itself.
UPDATE ticket_actions
   SET duration_source = 'estimated'
 WHERE fault_type = 'Quick Fix' AND root_cause = 'Minor Adjustment';

INSERT INTO app_settings (category, setting_key, setting_value) VALUES
  ('Maintenance', 'quick_resolve_enabled',         '1'),
  ('Maintenance', 'quick_resolve_default_minutes', '10'),
  ('Maintenance', 'quick_resolve_presets',         '5,10,15,30,45,60'),
  ('Maintenance', 'quick_resolve_max_minutes',     '120')
ON DUPLICATE KEY UPDATE setting_value = setting_value;
