-- 0086 - work orders sent from the phone keep when they were made (X-09 step 10, David's grill answer Q15 2026-10-22:
-- "the same design for work orders").
--
-- A start or completion the companion app queued that arrives after the order was marked Missed is kept and marked
-- after_state = 'missed' (it was 'cancelled' or nothing - Missed is its own final status, set by the technician).
-- A completion whose made time lies before the order was started is stored at the server's time with the phone's claim
-- kept beside it, flagged 'before_start' ('before_report' is the ticket's floor).

ALTER TABLE client_actions DROP CONSTRAINT IF EXISTS chk_client_actions_after;
ALTER TABLE client_actions
    ADD CONSTRAINT chk_client_actions_after CHECK (after_state IS NULL OR after_state IN ('closed', 'voided', 'completed', 'cancelled', 'missed', 'superseded'));

ALTER TABLE client_actions DROP CONSTRAINT IF EXISTS chk_client_actions_flag;
ALTER TABLE client_actions
    ADD CONSTRAINT chk_client_actions_flag CHECK (made_flag IN ('', 'future', 'before_report', 'before_start', 'unreadable'));
