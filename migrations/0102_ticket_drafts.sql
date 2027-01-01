-- 0102 - the ticket take-over form keeps a draft, as the phone does (DR-12, David 2026-12-24 and 2026-12-30).
--
-- user_drafts held one half-filled form per person and work order. It now holds one per person and ticket too: a row belongs
-- to a work order or to a ticket, never to both. The same rules as before: the server's own JSON (inc/ticket_draft.php), at
-- most 32 KiB, gone with the account or the ticket.
--
-- Idempotent.

ALTER TABLE user_drafts MODIFY wo_id INT(11) DEFAULT NULL;
ALTER TABLE user_drafts ADD COLUMN IF NOT EXISTS ticket_id VARCHAR(50) DEFAULT NULL COMMENT 'the ticket whose take-over form this is; NULL for a work order' AFTER wo_id;
ALTER TABLE user_drafts ADD UNIQUE KEY IF NOT EXISTS uq_user_drafts_owner_ticket (user_id, ticket_id);
ALTER TABLE user_drafts ADD KEY IF NOT EXISTS idx_user_drafts_ticket (ticket_id);
ALTER TABLE user_drafts ADD CONSTRAINT fk_user_drafts_ticket FOREIGN KEY IF NOT EXISTS (ticket_id) REFERENCES active_tickets (ticket_id) ON DELETE CASCADE;
ALTER TABLE user_drafts DROP CONSTRAINT IF EXISTS chk_user_drafts_one;
ALTER TABLE user_drafts ADD CONSTRAINT chk_user_drafts_one CHECK ((wo_id IS NULL) <> (ticket_id IS NULL));
