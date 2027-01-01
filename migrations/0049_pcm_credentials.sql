-- 0049 - People & Competence: credentials (certificates, licences, authorisations) - phase P4.
--
-- A credential is a dated record, not a flag: issued on a day, valid to a day (or for good), backed by
-- evidence, and - when its type says so - approved by someone other than the holder. A RENEWAL IS A NEW
-- RECORD that supersedes the old one, so the history of who held what, and when, is never rewritten.
-- Nothing is deleted: a credential that should not count is revoked, with the reason.
--
-- The rules live in inc/pcm_credentials.php. Two of them are also constraints here, so no other writer
-- can break them: nobody approves their own credential, and a revocation carries its reason.

CREATE TABLE IF NOT EXISTS pcm_credential_types (
    type_id            INT          NOT NULL AUTO_INCREMENT,
    code               VARCHAR(40)  NOT NULL,
    name               VARCHAR(150) NOT NULL,
    category           VARCHAR(80)  NULL,
    description        TEXT         NULL,
    validity_months    SMALLINT     NULL,                 -- NULL: does not expire
    evidence_required  TINYINT(1)   NOT NULL DEFAULT 1,
    approval_required  TINYINT(1)   NOT NULL DEFAULT 1,
    active             TINYINT(1)   NOT NULL DEFAULT 1,
    created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (type_id),
    UNIQUE KEY uq_pcm_ct_code (code),
    CONSTRAINT chk_pcm_ct_validity CHECK (validity_months IS NULL OR validity_months BETWEEN 1 AND 240)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_credentials (
    credential_id    INT          NOT NULL AUTO_INCREMENT,
    user_id          INT          NOT NULL,
    type_id          INT          NOT NULL,
    status           ENUM('pending','active','rejected','revoked','superseded') NOT NULL DEFAULT 'pending',
    issued_on        DATE         NOT NULL,
    expires_on       DATE         NULL,
    reference        VARCHAR(100) NULL,                   -- the certificate or licence number
    issuer           VARCHAR(150) NULL,
    evidence_file    VARCHAR(80)  NULL,                   -- stored name in uploads/pcm_evidence: random, no part of it from the upload
    evidence_name    VARCHAR(200) NULL,                   -- the uploader's file name: shown, never used as a path
    evidence_mime    VARCHAR(60)  NULL,
    evidence_size    INT          NULL,
    evidence_sha256  CHAR(64)     NULL,
    submitted_by     INT          NULL,
    submitted_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by       INT          NULL,
    decided_at       DATETIME     NULL,
    decision_note    VARCHAR(255) NULL,
    supersedes_id    INT          NULL,
    revoked_by       INT          NULL,
    revoked_at       DATETIME     NULL,
    revoke_reason    VARCHAR(255) NULL,
    warned_stage     SMALLINT     NULL,                   -- the closest expiry warning already sent, in days (-1 = the expiry notice)
    PRIMARY KEY (credential_id),
    KEY idx_pcm_cred_user (user_id, status),
    KEY idx_pcm_cred_type (type_id, status),
    KEY idx_pcm_cred_expiry (status, expires_on),
    CONSTRAINT fk_pcm_cred_user       FOREIGN KEY (user_id)       REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_pcm_cred_type       FOREIGN KEY (type_id)       REFERENCES pcm_credential_types (type_id),
    CONSTRAINT fk_pcm_cred_supersedes FOREIGN KEY (supersedes_id) REFERENCES pcm_credentials (credential_id) ON DELETE SET NULL,
    CONSTRAINT fk_pcm_cred_submitter  FOREIGN KEY (submitted_by)  REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_pcm_cred_decider    FOREIGN KEY (decided_by)    REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_pcm_cred_revoker    FOREIGN KEY (revoked_by)    REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_pcm_cred_dates    CHECK (expires_on IS NULL OR expires_on >= issued_on),
    -- no chk_pcm_cred_not_self: a newer MariaDB refuses a CHECK on a column ON DELETE SET NULL changes (0095); inc/pcm_credentials.php refuses it
    CONSTRAINT chk_pcm_cred_revoke   CHECK (status <> 'revoked' OR (revoke_reason IS NOT NULL AND revoke_reason <> ''))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- a skill that cannot be done without a credential: forklift operation needs the forklift licence. A person
-- counts as qualified on the skill only while they hold every one of these, valid.
CREATE TABLE IF NOT EXISTS pcm_skill_prereqs (
    skill_id  INT NOT NULL,
    type_id   INT NOT NULL,
    PRIMARY KEY (skill_id, type_id),
    KEY idx_pcm_pr_type (type_id),
    CONSTRAINT fk_pcm_pr_skill FOREIGN KEY (skill_id) REFERENCES pcm_skills (skill_id) ON DELETE CASCADE,
    CONSTRAINT fk_pcm_pr_type  FOREIGN KEY (type_id)  REFERENCES pcm_credential_types (type_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
