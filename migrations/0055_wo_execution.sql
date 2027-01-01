-- 0055 - Work-order execution: draft autosave (F021) and times entered by hand at completion (F022).
--
-- Both come from the plant's field fork (live_in_plantv1.2), rebuilt to live's rules rather than copied.
--
-- user_drafts - one half-filled completion form per person per work order, so a technician who is called
-- away (or whose tablet sleeps) gets the notes, parts and ticked checklist back. The fork keyed drafts by a
-- free-text (reference_type, reference_id) pair with no foreign key; here the draft belongs to a real
-- account and a real work order, and goes with either (ON DELETE CASCADE). The draft is the server's own
-- normalised JSON (api/autosave.php rebuilds it field by field), capped at 32 KiB - the same cap the
-- endpoint enforces, so a write that bypassed the endpoint still cannot store more. Timestamps are on the
-- DB clock. A draft is deleted when its form is submitted, and every draft of an order goes when the order
-- is closed.

CREATE TABLE IF NOT EXISTS user_drafts (
    draft_id    INT       NOT NULL AUTO_INCREMENT,
    user_id     INT       NOT NULL,
    wo_id       INT       NOT NULL,
    draft_json  TEXT      NOT NULL,
    created_at  DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (draft_id),
    UNIQUE KEY uq_user_drafts_owner_wo (user_id, wo_id),
    KEY idx_user_drafts_wo (wo_id),
    CONSTRAINT fk_user_drafts_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_user_drafts_wo   FOREIGN KEY (wo_id) REFERENCES work_orders (wo_id) ON DELETE CASCADE,
    CONSTRAINT chk_user_drafts_json CHECK (json_valid(draft_json)),
    CONSTRAINT chk_user_drafts_size CHECK (LENGTH(draft_json) <= 32768)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- work_orders.time_source - where started_at / completed_date came from.
--   measured: stamped by the server as the buttons were pressed (Start, then Log & Close) - the default, and
--             what every existing row is;
--   entered:  stated by the technician at completion ("the job really ran 09:10 - 11:45"), validated by
--             _maint/wo_takeover.php (readable, end not before start, not in the future, not before the order
--             was due or first started minus 7 days, not more than 30 days ago) and audit-logged as
--             work_order.time_entered with the measured values as "before".
-- The same idea as ticket_actions.duration_source = 'estimated' for Quick Resolve: a statement, not a
-- measurement, so the consumers of these two columns can keep it apart.
ALTER TABLE work_orders
    ADD COLUMN IF NOT EXISTS time_source ENUM('measured','entered') NOT NULL DEFAULT 'measured'
        COMMENT 'measured = stamped by the server; entered = stated by the technician at completion (see 0055)'
        AFTER started_at;

-- no STRICT_TRANS_TABLES here: an invalid enum value would be stored as '' instead of failing
ALTER TABLE work_orders
    ADD CONSTRAINT chk_work_orders_time_source CHECK (time_source <> '');
