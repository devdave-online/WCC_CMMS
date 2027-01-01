-- 0085 - a part taken for a ticket names the work entry it was used in (X-09 step 9, David's grill answer Q6 2026-10-22).
--
-- "While 2 submissions take place (PC and companion app) make sure it doesn't consume double the parts": the same part on the
-- same ticket by the same person with overlapping work times comes off the shelf once; the second is recorded as
-- 'ticket_consume_dup' with change_qty 0 ("duplicate, not consumed"). Different people, or work that does not overlap,
-- consume both. To compare work times the ledger row must know its work entry: action_id (ticket_actions.action_id), NULL
-- for older rows and for every other kind of movement. No foreign key: the ledger keeps its history whatever happens to
-- the entry.

ALTER TABLE inventory_ledger
    ADD COLUMN IF NOT EXISTS action_id INT(11) DEFAULT NULL AFTER reference_id,
    ADD INDEX IF NOT EXISTS idx_ledger_action (action_id);
