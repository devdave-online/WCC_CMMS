-- 0077 - a ticket says when its person in charge is not one the ticket form offers (OP-69, David 2026-10-28:
-- "Accept, but flag it").
--
-- The person in charge is picked from the People Pickers list (audience ticket.pic), but the server stores whatever name
-- is sent: a hand-made request, an old form or a phone could name someone outside it, or nobody real. Such a ticket is
-- kept as sent and marked here; the ticket pages show the mark and the audit log names the person. Existing tickets are
-- not judged after the fact (0).

ALTER TABLE active_tickets ADD COLUMN IF NOT EXISTS pic_unlisted TINYINT(1) NOT NULL DEFAULT 0 AFTER pic;