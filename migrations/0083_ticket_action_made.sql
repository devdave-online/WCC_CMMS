-- 0083 - a ticket entry the companion app queued keeps when it was made, and one that arrives after the ticket was
-- closed or voided is kept and marked (X-09 step 5, David's grill answers 2026-10-22).
--
-- ticket_actions.timestamp_logged is when the server stored the row (the sync time); made_at is when the person pressed
-- Save on the phone (NULL: made where it was stored - the PC); client_action_id ties the row to its client_actions row;
-- after_state is 'closed' / 'voided' when it arrived after that - such an entry never reopens the ticket or moves its
-- status, and fires no bell or webhook (Q5: record only).

ALTER TABLE ticket_actions
    ADD COLUMN IF NOT EXISTS made_at DATETIME DEFAULT NULL AFTER timestamp_logged,
    ADD COLUMN IF NOT EXISTS client_action_id VARCHAR(64) DEFAULT NULL AFTER made_at,
    ADD COLUMN IF NOT EXISTS after_state VARCHAR(10) DEFAULT NULL AFTER client_action_id;
