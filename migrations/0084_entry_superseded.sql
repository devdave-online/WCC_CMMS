-- 0084 - the newest entry by when it was made sets a ticket's status (X-09 step 7, David's grill answer Q3 2026-10-22).
--
-- An entry the companion app queued that was made BEFORE the newest entry already on the ticket is kept and marked
-- after_state = 'superseded': it changes no status and rings nobody ('keep last ones too but marked'). The marks an entry
-- can carry are now enforced on ticket_actions too (they were only on client_actions).

ALTER TABLE client_actions DROP CONSTRAINT IF EXISTS chk_client_actions_after;
ALTER TABLE client_actions
    ADD CONSTRAINT chk_client_actions_after CHECK (after_state IS NULL OR after_state IN ('closed', 'voided', 'completed', 'cancelled', 'superseded'));

ALTER TABLE ticket_actions DROP CONSTRAINT IF EXISTS chk_ticket_actions_after;
ALTER TABLE ticket_actions
    ADD CONSTRAINT chk_ticket_actions_after CHECK (after_state IS NULL OR after_state IN ('closed', 'voided', 'superseded'));
