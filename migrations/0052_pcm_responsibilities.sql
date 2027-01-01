-- 0052 - People & Competence: the responsibility matrix (RACI) - plan phase P6.
--
-- Who is Responsible (does the work), Accountable (answers for it - exactly ONE at a time), Consulted and
-- Informed, per scope: a workshop, a line, a machine, a machine category, a PPCL process or a PM plan.
-- A backup stands in for an R or an A. Validity dates let a hand-over be planned (the next A from a date)
-- and keep who answered for what, when - the matrix is not overwritten, an assignment is ended.
--
-- Rules (inc/pcm_resp.php): one primary A per scope on any day (enforced on save, under a lock - a planned
-- hand-over may follow, never overlap); at least one R (reported); an R who lacks a critical skill of the
-- scope is flagged. Used to suggest the person in charge of a ticket and to tell the A and the Is.

CREATE TABLE IF NOT EXISTS pcm_responsibilities (
    resp_id     INT          NOT NULL AUTO_INCREMENT,
    scope_type  ENUM('workshop','line','equipment','equipment_category','process','pm_plan') NOT NULL,
    scope_ref   VARCHAR(100) NOT NULL,                  -- the id, or a category's name
    user_id     INT          NOT NULL,
    raci        ENUM('R','A','C','I') NOT NULL,
    is_backup   TINYINT(1)   NOT NULL DEFAULT 0,        -- stands in for the R or the A
    valid_from  DATE         NULL,
    valid_to    DATE         NULL,
    note        VARCHAR(255) NULL,
    created_by  INT          NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (resp_id),
    UNIQUE KEY uq_pcm_resp (scope_type, scope_ref, user_id, raci),
    KEY idx_pcm_resp_user (user_id),
    CONSTRAINT fk_pcm_resp_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT chk_pcm_resp_scope  CHECK (scope_type <> '' AND scope_ref <> ''),
    CONSTRAINT chk_pcm_resp_raci   CHECK (raci <> ''),
    CONSTRAINT chk_pcm_resp_dates  CHECK (valid_to IS NULL OR valid_from IS NULL OR valid_to >= valid_from),
    CONSTRAINT chk_pcm_resp_backup CHECK (is_backup = 0 OR raci IN ('R','A'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
