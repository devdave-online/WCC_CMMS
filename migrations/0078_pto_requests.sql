-- 0078 - time off is requested, and a manage_pto holder accepts it (DR-07 A14, David 2026-10-28: "people should be able
-- to manage their own pto, admin can modify, everything below needs to request, and if admin accepts, it gets deducted").
--
-- A person asks for their own time off (a date range, full or half days, a note) on My Profile. A holder of manage_pto
-- - never for their own request - accepts it: each date in the range that has a work shift on the master schedule costs
-- one day (half a day for a half-day request), comes off that year's balance, and its cell is marked PTO. Approval keeps
-- what each cell was (marks_json), so withdrawing before the first day gives the days back and puts the shifts back. A
-- rejection carries its reason. pto_logs.request_id ties each consume / refund to the request it came from.

CREATE TABLE IF NOT EXISTS pto_requests (
  request_id    INT NOT NULL AUTO_INCREMENT,
  user_id       INT NOT NULL,
  start_date    DATE NOT NULL,
  end_date      DATE NOT NULL,
  day_part      ENUM('full','half') NOT NULL DEFAULT 'full',
  days          DECIMAL(6,2) NOT NULL DEFAULT 0,
  note          VARCHAR(255) NULL,
  status        ENUM('pending','approved','rejected','withdrawn') NOT NULL DEFAULT 'pending',
  submitted_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by    INT NULL,
  decided_at    TIMESTAMP NULL DEFAULT NULL,
  decision_note VARCHAR(255) NULL,
  withdrawn_at  TIMESTAMP NULL DEFAULT NULL,
  marks_json    LONGTEXT NULL,
  PRIMARY KEY (request_id),
  KEY idx_pto_req_user (user_id, status, start_date),
  KEY idx_pto_req_queue (status, start_date),
  CONSTRAINT fk_pto_req_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
  CONSTRAINT fk_pto_req_decider FOREIGN KEY (decided_by) REFERENCES users (user_id) ON DELETE SET NULL,
  CONSTRAINT chk_pto_req_dates CHECK (end_date >= start_date),
  CONSTRAINT chk_pto_req_days CHECK (days >= 0),
  -- no chk_pto_req_not_self: a newer MariaDB refuses a CHECK on a column ON DELETE SET NULL changes (0095); inc/pto_requests.php refuses it
  CONSTRAINT chk_pto_req_reason CHECK (status <> 'rejected' OR (decision_note IS NOT NULL AND decision_note <> '')),
  CONSTRAINT chk_pto_req_marks CHECK (marks_json IS NULL OR JSON_VALID(marks_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE pto_logs ADD COLUMN IF NOT EXISTS request_id INT NULL AFTER notes;
ALTER TABLE pto_logs ADD COLUMN IF NOT EXISTS actor_user_id INT NULL AFTER request_id;
ALTER TABLE pto_logs ADD CONSTRAINT fk_pto_log_request FOREIGN KEY IF NOT EXISTS (request_id) REFERENCES pto_requests (request_id) ON DELETE SET NULL;
