-- 0073 - a notification keeps its text key and values, so it shows in each reader's language (OP-72, David 2026-10-22).
--
-- A bell was stored as finished English text (or, from People & Competence and inventory checks, as text composed in the
-- recipient's language at the time of sending). msg_key + msg_vars let the bell and the phone poll render it in the
-- reader's current language; message keeps the English text as the fallback for a retired key and for older rows.
-- The (user_id, is_read) index from 0015 was missing on live databases; created here if absent.

ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS msg_key VARCHAR(100) NULL AFTER message,
    ADD COLUMN IF NOT EXISTS msg_vars LONGTEXT NULL CHECK (msg_vars IS NULL OR JSON_VALID(msg_vars)) AFTER msg_key;

CREATE INDEX IF NOT EXISTS idx_notif_user_read ON notifications (user_id, is_read);
