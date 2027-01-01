-- 0065 - PPCL: the void history of a record (OP-53) and the starter of a shared draft (OP-55). David, 2026-10-14.
--
-- 1. ppcl_s_record_void_notes. A void is made once and never changes: the reason, who and when are in the record's
--    payload (inc/ppcl_records.php ppcl_records_void()). PATCH api/ppcl/records.php used to void a void record again,
--    overwriting the first reason and time; it now follows the record page, and a second void's reason is kept as a
--    NOTE in the record's void history - "added later by <name> at <server time>" (e.g. a late update for a scrap
--    report). One row per note, never updated; the time is the database clock (the audit trail's clock). The notes go
--    with the record: a permanent delete (ppcl_records_delete) and the data page's deletes remove records with DELETE,
--    and the foreign key takes their notes in the same statement.
--    added_by is the caller's id as the API resolves it: a CMMS user id, or the id of a PPCL API key (a device holding
--    ppcl.records.void) - hence a string, as module_attachments.uploaded_by. The name and username are stored as they
--    were at the time, so the history still reads right after an account is renamed or removed.
--
-- 2. ppcl_s_drafts.started_by. A shared draft (user_id NULL, written only by api/ppcl/drafts.php) could be changed and
--    deleted by anybody with ppcl.view. Now only the person who started it, or a holder of ppcl.records.void (Supervisor
--    and up), may change or delete it. Shared drafts that exist already have no known starter (NULL): only a
--    ppcl.records.void holder may change them. Personal drafts (user_id set) leave it NULL - user_id is their owner.
--    A string for the same reason as added_by above (a device key may start one).

CREATE TABLE IF NOT EXISTS ppcl_s_record_void_notes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_id VARCHAR(64) NOT NULL,
    note VARCHAR(500) NOT NULL,
    added_by VARCHAR(64) NULL,
    added_by_username VARCHAR(120) NULL,
    added_by_name VARCHAR(120) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ppcl_void_notes_record (record_id, id),
    CONSTRAINT fk_ppcl_void_notes_record FOREIGN KEY (record_id) REFERENCES ppcl_s_records (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE ppcl_s_drafts
    ADD COLUMN IF NOT EXISTS started_by VARCHAR(64) NULL AFTER user_key,
    ADD COLUMN IF NOT EXISTS started_by_name VARCHAR(120) NULL AFTER started_by;
