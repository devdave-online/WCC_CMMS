-- 0026_dtms_qms_schema.sql
--
-- DTMS's document-control workflow shipped without its schema. dtms/api.php reads and
-- writes four columns on dtms_documents that do not exist, across six statements:
--
--   :106-107  reads major_version / minor_version for the document payload
--   :328      INSERT ... (status, author_id, major_version, minor_version) VALUES (...)
--   :357      SELECT id, title, version, uploaded_at, status, major_version, minor_version
--   :427      UPDATE ... SET status = 'In Review'
--   :441      UPDATE ... SET status = 'Approved', major_version = major_version + 1, ...
--   :464      UPDATE ... SET status = 'Draft', minor_version = minor_version + 1
--
-- and two tables it queries are absent entirely. The whole upload -> review -> approve ->
-- revise cycle was therefore dead: GET /dtms/api.php?action=get_all_documents answered
-- HTTP 500 with an empty body, which is the signature of the handler-less api/ branch
-- (finding D5) rather than anything visible to a user. Found 2026-09-09.
--
-- WHY NO SWEEP CAUGHT IT: /dtms/ returns 200 and renders fine, because the dashboard,
-- assignments, users and audit actions all work. Only the Document Library tab touches
-- these columns, and only when the SPA fetches that action.
--
-- Shapes are taken from the code's own contract in dtms/alter_schema.php, an ad-hoc
-- one-shot script that was never applied to this database (the clean-slate rebuild
-- dropped the columns it had added). That script is superseded by this migration and has
-- been quarantined, so the schema now has exactly one source of truth.
--
-- dtms_signatures.evaluation_data, which the same script also adds, IS already present -
-- verified before writing this, so it is deliberately not repeated here.
--
-- dtms_documents holds 0 rows, so the defaults below affect no existing data. They match
-- what dtms/api.php:328 inserts for a new document (status 'Draft', major 0, minor 1).

ALTER TABLE dtms_documents
    ADD COLUMN IF NOT EXISTS status        VARCHAR(50) DEFAULT 'Draft',
    ADD COLUMN IF NOT EXISTS author_id     INT         NULL,
    ADD COLUMN IF NOT EXISTS major_version INT         DEFAULT 0,
    ADD COLUMN IF NOT EXISTS minor_version INT         DEFAULT 1;

-- Review comments raised against a document while it sits in 'In Review'.
CREATE TABLE IF NOT EXISTS dtms_document_comments (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    doc_id     INT NOT NULL,
    user_id    INT NOT NULL,
    comment    TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    resolved   TINYINT(1) DEFAULT 0,
    INDEX idx_dtms_doc_comments_doc (doc_id),
    INDEX idx_dtms_doc_comments_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per approver per review round.
CREATE TABLE IF NOT EXISTS dtms_document_approvals (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    doc_id      INT NOT NULL,
    approver_id INT NOT NULL,
    status      VARCHAR(50) DEFAULT 'Pending',   -- Pending | Approved | Rejected
    comment     TEXT,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    action_at   TIMESTAMP NULL,
    INDEX idx_dtms_doc_appr_doc (doc_id),
    INDEX idx_dtms_doc_appr_approver (approver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
