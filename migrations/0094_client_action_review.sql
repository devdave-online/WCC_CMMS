-- 0094 - X-09 steps 12 and 13 (David 2026-11-04, questions C and E), and OP-101 D (nobody is stopped by a qualification check).
--
-- client_actions gains what the review list and the grouped late-entry bell need. No new table.
--   request       what the phone sent, for the review list: without a token, a password or a drawn signature
--   sync_id       one phone sync (X-Client-Sync-Id); a late entry without one gets the group the server worked out
--   left_unsent   the app says this was left unsent when its author signed out (X-Client-Left-Unsent: 1)
--   late_why      why this entry rang: after_close, left_unsent, over_hour, duplicate
--   dismissed_*   a supervisor has reviewed it; the row stays
--   state parked  refused before a door took the action: on the review list, but a resend runs again instead of being replayed

ALTER TABLE client_actions
    ADD COLUMN IF NOT EXISTS sync_id      VARCHAR(64) DEFAULT NULL AFTER device_id,
    ADD COLUMN IF NOT EXISTS left_unsent  TINYINT(1)  NOT NULL DEFAULT 0 AFTER sync_id,
    ADD COLUMN IF NOT EXISTS late_why     VARCHAR(12) DEFAULT NULL AFTER after_state,
    ADD COLUMN IF NOT EXISTS request      MEDIUMTEXT  DEFAULT NULL AFTER response,
    ADD COLUMN IF NOT EXISTS dismissed_at DATETIME    DEFAULT NULL AFTER done_at,
    ADD COLUMN IF NOT EXISTS dismissed_by INT(11)     DEFAULT NULL AFTER dismissed_at,
    ADD INDEX IF NOT EXISTS idx_client_actions_review (dismissed_at, http_code, received_at),
    ADD INDEX IF NOT EXISTS idx_client_actions_late (user_id, late_why, received_at);

ALTER TABLE client_actions DROP CONSTRAINT chk_client_actions_state;
ALTER TABLE client_actions ADD CONSTRAINT chk_client_actions_state CHECK (`state` IN ('pending', 'done', 'parked'));
ALTER TABLE client_actions ADD CONSTRAINT chk_client_actions_late CHECK (`late_why` IS NULL OR `late_why` IN ('after_close', 'left_unsent', 'over_hour', 'duplicate'));
ALTER TABLE client_actions ADD CONSTRAINT fk_client_actions_dismissed FOREIGN KEY (dismissed_by) REFERENCES users (user_id) ON DELETE SET NULL;

-- OP-101 D: a start refused 403 not_qualified would be replayed for ever (the phone retries a 403 it cannot read); released, the resend runs.
DELETE FROM client_actions WHERE state = 'done' AND http_code = 403 AND kind = 'wo.start' AND response LIKE '%not_qualified%';
-- OP-101 D: the event pcm.gate_block is gone from inc/notify_events.php; a site's stored choice for it means nothing now.
DELETE FROM app_settings WHERE setting_key = 'notify.audience.pcm.gate_block';
