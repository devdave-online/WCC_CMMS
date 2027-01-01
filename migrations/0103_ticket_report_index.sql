-- 0103 - an index for the reliability figures (load test, 2027-01-01).
--
-- Every figure asks for the closed tickets of a date range, and Statistics' trend asks about eighty times. Without an index
-- on the report date each of those read every ticket the plant ever had: 3 seconds with 30,000 tickets. The new index starts
-- with the status, so it also does the work of the old one on the status alone, which goes.
--
-- Idempotent.

ALTER TABLE active_tickets ADD KEY IF NOT EXISTS idx_active_tickets_status_report (status, report_date);
ALTER TABLE active_tickets DROP KEY IF EXISTS idx_active_tickets_status;
