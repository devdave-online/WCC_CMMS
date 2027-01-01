-- 0080 - entries the companion app queued offline arrive later: each is kept once, with when it was made (X-09, David's
-- grill answers 2026-10-22).
--
-- The app sends every queued action with X-Client-Action-Id (one id per action, the phone's queue id) and
-- X-Client-Made-At (when the person pressed Save, corrected to server time). client_actions remembers each id the
-- server has taken, who sent it, the made time it used - the phone's claim kept beside it and flagged when it could not
-- be used (more than 5 minutes ahead, before the ticket was reported, unreadable) - and the answer it gave, so a resend
-- after a lost reply gets that same answer instead of doing the work twice. Rows stay 'pending' while the request runs.
--
-- Photos and comments get the made time and, when they arrive after the ticket or work order was closed, completed or
-- voided, that state ('after close-out' is kept and shown, never refused). Existing rows: made_at NULL = made when stored.

CREATE TABLE IF NOT EXISTS client_actions (
    client_action_id VARCHAR(64) NOT NULL,
    user_id          INT(11)     NOT NULL,
    device_id        INT(11)     DEFAULT NULL,
    kind             VARCHAR(40) NOT NULL,
    state            VARCHAR(10) NOT NULL DEFAULT 'pending',
    made_at          DATETIME    DEFAULT NULL,
    made_claimed     VARCHAR(64) DEFAULT NULL,
    made_flag        VARCHAR(16) NOT NULL DEFAULT '',
    entity_type      VARCHAR(30) DEFAULT NULL,
    entity_id        VARCHAR(64) DEFAULT NULL,
    after_state      VARCHAR(10) DEFAULT NULL,
    http_code        SMALLINT    DEFAULT NULL,
    response         MEDIUMTEXT  DEFAULT NULL,
    received_at      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    done_at          DATETIME    DEFAULT NULL,
    PRIMARY KEY (client_action_id),
    KEY idx_client_actions_user (user_id, received_at),
    KEY idx_client_actions_entity (entity_type, entity_id),
    CONSTRAINT fk_client_actions_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT chk_client_actions_state CHECK (state IN ('pending', 'done')),
    CONSTRAINT chk_client_actions_flag CHECK (made_flag IN ('', 'future', 'before_report', 'unreadable')),
    CONSTRAINT chk_client_actions_after CHECK (after_state IS NULL OR after_state IN ('closed', 'voided', 'completed', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE ticket_attachments
    ADD COLUMN IF NOT EXISTS made_at DATETIME DEFAULT NULL AFTER uploaded_at,
    ADD COLUMN IF NOT EXISTS client_action_id VARCHAR(64) DEFAULT NULL AFTER made_at,
    ADD COLUMN IF NOT EXISTS after_state VARCHAR(10) DEFAULT NULL AFTER client_action_id;

ALTER TABLE wo_attachments
    ADD COLUMN IF NOT EXISTS made_at DATETIME DEFAULT NULL AFTER uploaded_at,
    ADD COLUMN IF NOT EXISTS client_action_id VARCHAR(64) DEFAULT NULL AFTER made_at,
    ADD COLUMN IF NOT EXISTS after_state VARCHAR(10) DEFAULT NULL AFTER client_action_id;

ALTER TABLE ticket_comments
    ADD COLUMN IF NOT EXISTS made_at DATETIME DEFAULT NULL AFTER created_at,
    ADD COLUMN IF NOT EXISTS client_action_id VARCHAR(64) DEFAULT NULL AFTER made_at,
    ADD COLUMN IF NOT EXISTS after_state VARCHAR(10) DEFAULT NULL AFTER client_action_id;
