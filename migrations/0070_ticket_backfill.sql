-- 0070 - Repair entries that start before the ticket was reported (OP-71, David 2026-10-21).
--
-- A start before the report used to be refused. Now it is accepted in one of two ways, each with a short reason:
-- the report time is corrected to the start (audited), or the report time is kept and the entry is a backfill.
-- A backfill is flagged on the entry and on its ticket, shown as a badge, and left out of MTTA only.
--
-- How far back a start may go is a site setting (app_settings 'ticket_start_limit': 'none' = no limit, the default;
-- 'prev_close' = not before the machine's previous closed ticket) with a per-machine override (equipment.start_limit,
-- NULL = the site setting). Tickets only.

ALTER TABLE ticket_actions
    ADD COLUMN IF NOT EXISTS backfill TINYINT(1) NOT NULL DEFAULT 0 CHECK (backfill IN (0, 1)),
    ADD COLUMN IF NOT EXISTS backfill_reason VARCHAR(200) NULL;

ALTER TABLE active_tickets
    ADD COLUMN IF NOT EXISTS backfill TINYINT(1) NOT NULL DEFAULT 0 CHECK (backfill IN (0, 1));

ALTER TABLE equipment
    ADD COLUMN IF NOT EXISTS start_limit VARCHAR(16) NULL CHECK (start_limit IS NULL OR start_limit IN ('none', 'prev_close'));
