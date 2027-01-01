-- 0050 - People & Competence: training documents and electronic signatures - phase P5. DTMS ends here.
--
-- A document has versions: draft -> review -> approved -> superseded (or withdrawn). An approved version is
-- frozen: its content_hash is what every signature on it names. People are ASSIGNED a version - to read and
-- sign, or for a practical sign-off by a trainer - and a revision marked "requires retraining" assigns itself
-- again on approval.
--
-- SIGNATURES (21 CFR 11.50 manifestation): each row carries the printed name, the time, the meaning and the
-- exact statement signed, and the hash of the version's content. Rows are never deleted; one that must not
-- count is VOIDED with a reason (a CHECK insists on the reason). Every new row is chained: record_hash covers
-- its own fields and the previous row's record_hash, so a removed or altered row breaks the chain where it was
-- (inc/pcm_documents.php pcm_sig_chain_verify()). user_id is deliberately not a foreign key: a signature
-- outlives the account; the printed name is the snapshot.
--
-- DTMS. Its rows are copied here (each document becomes one version; assignments and signatures follow;
-- signatures keep DTMS's own hash as legacy_hash and stay outside the chain, flagged legacy). Then a GUARD
-- compares the counts - a CHECK that only holds when every row arrived - and only after it passes are the
-- dtms_* tables dropped. The runner executes one statement at a time and stops at the first failure, so a
-- short copy stops this file before any drop.

CREATE TABLE IF NOT EXISTS pcm_documents (
    document_id     INT          NOT NULL AUTO_INCREMENT,
    code            VARCHAR(40)  NOT NULL,
    title           VARCHAR(200) NOT NULL,
    doc_type        ENUM('document','procedure','work_instruction','training_session') NOT NULL DEFAULT 'document',
    owner_id        INT          NULL,
    active          TINYINT(1)   NOT NULL DEFAULT 1,
    legacy_dtms_id  INT          NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (document_id),
    UNIQUE KEY uq_pcm_doc_code (code),
    UNIQUE KEY uq_pcm_doc_legacy (legacy_dtms_id),
    CONSTRAINT fk_pcm_doc_owner FOREIGN KEY (owner_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_doc_versions (
    version_id           INT          NOT NULL AUTO_INCREMENT,
    document_id          INT          NOT NULL,
    major                SMALLINT     NOT NULL DEFAULT 0,
    minor                SMALLINT     NOT NULL DEFAULT 1,
    status               ENUM('draft','review','approved','superseded','withdrawn') NOT NULL DEFAULT 'draft',
    body_kind            ENUM('blocks','pdf') NOT NULL DEFAULT 'blocks',
    content              LONGTEXT     NULL,                 -- blocks: {"blocks":[{"type":"heading|text","title":..,"body":..}]}
    file_name            VARCHAR(120) NULL,                 -- pdf: random name in uploads/pcm_docs ("dtms/<name>" for a migrated one)
    file_sha256          CHAR(64)     NULL,
    content_hash         CHAR(64)     NULL,                 -- frozen when sent for review; what signatures name
    change_note          VARCHAR(500) NULL,
    requires_retraining  TINYINT(1)   NOT NULL DEFAULT 0,
    has_evaluation       TINYINT(1)   NOT NULL DEFAULT 0,   -- a practical sign-off by a trainer is part of it
    review_note          VARCHAR(500) NULL,
    created_by           INT          NULL,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_by         INT          NULL,
    submitted_at         DATETIME     NULL,
    approved_by          INT          NULL,
    approved_at          DATETIME     NULL,
    legacy_dtms_id       INT          NULL,
    PRIMARY KEY (version_id),
    UNIQUE KEY uq_pcm_ver_number (document_id, major, minor),
    KEY idx_pcm_ver_status (status),
    CONSTRAINT fk_pcm_ver_doc FOREIGN KEY (document_id) REFERENCES pcm_documents (document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- what a version trains: a skill, up to a level (a practical sign-off proposes that level)
CREATE TABLE IF NOT EXISTS pcm_doc_skills (
    version_id  INT     NOT NULL,
    skill_id    INT     NOT NULL,
    level       TINYINT NOT NULL DEFAULT 1,
    PRIMARY KEY (version_id, skill_id),
    KEY idx_pcm_docsk_skill (skill_id),
    CONSTRAINT fk_pcm_docsk_ver   FOREIGN KEY (version_id) REFERENCES pcm_doc_versions (version_id) ON DELETE CASCADE,
    CONSTRAINT fk_pcm_docsk_skill FOREIGN KEY (skill_id)   REFERENCES pcm_skills (skill_id) ON DELETE CASCADE,
    CONSTRAINT chk_pcm_docsk_level CHECK (level BETWEEN 1 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_assignments (
    assignment_id   INT       NOT NULL AUTO_INCREMENT,
    version_id      INT       NOT NULL,
    user_id         INT       NOT NULL,
    kind            ENUM('read','practical') NOT NULL DEFAULT 'read',
    source          ENUM('manual','retraining','carried','migrated') NOT NULL DEFAULT 'manual',
    status          ENUM('open','signed','voided') NOT NULL DEFAULT 'open',
    due_on          DATE      NULL,
    assigned_by     INT       NULL,
    assigned_at     DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME  NULL,
    legacy_dtms_id  INT       NULL,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uq_pcm_asg (version_id, user_id, kind),
    KEY idx_pcm_asg_user (user_id, status),
    CONSTRAINT fk_pcm_asg_ver  FOREIGN KEY (version_id) REFERENCES pcm_doc_versions (version_id),
    CONSTRAINT fk_pcm_asg_user FOREIGN KEY (user_id)    REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_signatures (
    signature_id     INT          NOT NULL AUTO_INCREMENT,
    version_id       INT          NOT NULL,
    assignment_id    INT          NULL,
    user_id          INT          NOT NULL,                 -- the signer; not a foreign key: the record outlives the account
    meaning          ENUM('read','trainer','review','approval') NOT NULL,
    intent           VARCHAR(255) NOT NULL,                 -- the exact statement the signer saw and signed
    printed_name     VARCHAR(150) NOT NULL,
    signed_at        DATETIME     NOT NULL,
    content_hash     CHAR(64)     NULL,
    signature_image  MEDIUMTEXT   NULL,                     -- an optional drawn signature (PNG data URL)
    evaluation       TEXT         NULL,                     -- a trainer's sign-off: {"result":"pass|practice","notes":".."}
    ip_address       VARCHAR(45)  NULL,
    prev_hash        CHAR(64)     NULL,
    record_hash      CHAR(64)     NULL,
    legacy           TINYINT(1)   NOT NULL DEFAULT 0,
    legacy_hash      VARCHAR(64)  NULL,
    voided_at        DATETIME     NULL,
    voided_by        INT          NULL,
    void_reason      VARCHAR(255) NULL,
    PRIMARY KEY (signature_id),
    KEY idx_pcm_sig_ver (version_id),
    KEY idx_pcm_sig_user (user_id),
    KEY idx_pcm_sig_asg (assignment_id),
    CONSTRAINT fk_pcm_sig_ver FOREIGN KEY (version_id)    REFERENCES pcm_doc_versions (version_id),
    CONSTRAINT fk_pcm_sig_asg FOREIGN KEY (assignment_id) REFERENCES pcm_assignments (assignment_id) ON DELETE SET NULL,
    CONSTRAINT chk_pcm_sig_void  CHECK (voided_at IS NULL OR (void_reason IS NOT NULL AND void_reason <> '')),
    CONSTRAINT chk_pcm_sig_chain CHECK (legacy = 1 OR record_hash IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_doc_comments (
    comment_id  INT       NOT NULL AUTO_INCREMENT,
    version_id  INT       NOT NULL,
    user_id     INT       NULL,
    body        TEXT      NOT NULL,
    resolved    TINYINT(1) NOT NULL DEFAULT 0,
    created_at  DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (comment_id),
    KEY idx_pcm_dc_ver (version_id),
    CONSTRAINT fk_pcm_dc_ver FOREIGN KEY (version_id) REFERENCES pcm_doc_versions (version_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ---------------------------------------------------------------- DTMS -> PCM (idempotent: legacy ids are unique)

INSERT IGNORE INTO pcm_documents (code, title, doc_type, owner_id, active, legacy_dtms_id, created_at)
SELECT CONCAT('DTMS-', d.id), LEFT(d.title, 200),
       CASE WHEN d.doc_type = 'Training Session' THEN 'training_session' ELSE 'document' END,
       (SELECT u.user_id FROM users u WHERE u.user_id = d.author_id), COALESCE(d.is_active, 1), d.id, COALESCE(d.uploaded_at, NOW())
  FROM dtms_documents d;

INSERT IGNORE INTO pcm_doc_versions (document_id, major, minor, status, body_kind, content, file_name, has_evaluation,
                                     created_by, created_at, legacy_dtms_id)
SELECT p.document_id, COALESCE(d.major_version, 0), COALESCE(d.minor_version, 1),
       CASE d.status WHEN 'Approved' THEN 'approved' WHEN 'In Review' THEN 'review' ELSE 'draft' END,
       CASE WHEN d.file_name IS NOT NULL AND d.file_name <> '' THEN 'pdf' ELSE 'blocks' END,
       CASE WHEN d.file_name IS NOT NULL AND d.file_name <> '' THEN NULL ELSE d.content END,
       CASE WHEN d.file_name IS NOT NULL AND d.file_name <> '' THEN CONCAT('dtms/', d.file_name) ELSE NULL END,
       COALESCE(d.has_evaluation, 0), p.owner_id, COALESCE(d.uploaded_at, NOW()), d.id
  FROM dtms_documents d JOIN pcm_documents p ON p.legacy_dtms_id = d.id;

INSERT IGNORE INTO pcm_assignments (version_id, user_id, kind, source, status, assigned_at, completed_at, legacy_dtms_id)
SELECT v.version_id, a.user_id, 'read', 'migrated', CASE WHEN a.status = 'completed' THEN 'signed' ELSE 'open' END,
       COALESCE(a.assigned_at, NOW()), NULL, a.id
  FROM dtms_assignments a
  JOIN pcm_doc_versions v ON v.legacy_dtms_id = a.document_id
  JOIN users u ON u.user_id = a.user_id;

-- signatures follow their assignment's document; one whose account is gone keeps the number as its name
INSERT INTO pcm_signatures (version_id, assignment_id, user_id, meaning, intent, printed_name, signed_at, signature_image,
                            evaluation, ip_address, legacy, legacy_hash)
SELECT v.version_id, pa.assignment_id, a.user_id, CASE WHEN s.signer_type = 'trainer' THEN 'trainer' ELSE 'read' END,
       LEFT(s.intent, 255), LEFT(COALESCE(NULLIF(TRIM(u.full_name), ''), u.username, CONCAT('#', a.user_id)), 150),
       COALESCE(s.timestamp, NOW()), s.signature_image, s.evaluation_data, s.ip_address, 1, s.cryptographic_hash
  FROM dtms_signatures s
  JOIN dtms_assignments a ON a.id = s.assignment_id
  JOIN pcm_doc_versions v ON v.legacy_dtms_id = a.document_id
  LEFT JOIN pcm_assignments pa ON pa.legacy_dtms_id = a.id
  LEFT JOIN users u ON u.user_id = a.user_id
 WHERE NOT EXISTS (SELECT 1 FROM pcm_signatures x WHERE x.legacy = 1 AND x.legacy_hash = s.cryptographic_hash);

INSERT INTO pcm_doc_comments (version_id, user_id, body, resolved, created_at)
SELECT v.version_id, c.user_id, c.comment, COALESCE(c.resolved, 0), COALESCE(c.created_at, NOW())
  FROM dtms_document_comments c JOIN pcm_doc_versions v ON v.legacy_dtms_id = c.doc_id
 WHERE NOT EXISTS (SELECT 1 FROM pcm_doc_comments x WHERE x.version_id = v.version_id AND x.created_at = COALESCE(c.created_at, x.created_at)
                     AND x.body = (c.comment COLLATE utf8mb4_general_ci) AND (x.user_id <=> c.user_id));

-- DTMS approvals carried no signature; they are kept as history in the shared audit trail
INSERT INTO audit_log (module, actor_user_id, action, entity_type, entity_id, after_json, notes, created_at)
SELECT 'pcm', ap.approver_id, CASE WHEN ap.status = 'Approved' THEN 'pcm.doc.legacy_approve' ELSE 'pcm.doc.legacy_reject' END,
       'pcm_doc_versions', CAST(v.version_id AS CHAR), JSON_OBJECT('dtms_approval_id', ap.id, 'status', ap.status), ap.comment, ap.created_at
  FROM dtms_document_approvals ap JOIN pcm_doc_versions v ON v.legacy_dtms_id = ap.doc_id
 WHERE NOT EXISTS (SELECT 1 FROM audit_log x WHERE x.module = 'pcm' AND x.action LIKE 'pcm.doc.legacy%'
                     AND JSON_VALUE(x.after_json, '$.dtms_approval_id') = ap.id);

-- ---------------------------------------------------------------- the guard: every DTMS row arrived, or nothing is dropped

CREATE TEMPORARY TABLE pcm_dtms_copy_guard (
    complete TINYINT NOT NULL,
    CONSTRAINT chk_pcm_dtms_copy_complete CHECK (complete = 1)
);

INSERT INTO pcm_dtms_copy_guard (complete)
SELECT ((SELECT COUNT(*) FROM dtms_documents) = (SELECT COUNT(*) FROM pcm_documents WHERE legacy_dtms_id IS NOT NULL))
   AND ((SELECT COUNT(*) FROM dtms_documents) = (SELECT COUNT(*) FROM pcm_doc_versions WHERE legacy_dtms_id IS NOT NULL))
   AND ((SELECT COUNT(*) FROM dtms_assignments a JOIN users u ON u.user_id = a.user_id)
        = (SELECT COUNT(*) FROM pcm_assignments WHERE source = 'migrated'))
   AND ((SELECT COUNT(*) FROM dtms_signatures) = (SELECT COUNT(*) FROM pcm_signatures WHERE legacy = 1))
   AND ((SELECT COUNT(*) FROM dtms_document_comments)
        = (SELECT COUNT(*) FROM pcm_doc_comments c JOIN pcm_doc_versions v ON v.version_id = c.version_id WHERE v.legacy_dtms_id IS NOT NULL));

DROP TEMPORARY TABLE pcm_dtms_copy_guard;

DROP TABLE IF EXISTS dtms_signatures;
DROP TABLE IF EXISTS dtms_document_approvals;
DROP TABLE IF EXISTS dtms_document_comments;
DROP TABLE IF EXISTS dtms_assignments;
DROP TABLE IF EXISTS dtms_documents;
