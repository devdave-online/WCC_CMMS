-- 0053 - People & Competence: qualification checks (plan phase P7) - the supervisor's grant.
--
-- The checks themselves need no table: the master switch is app_settings 'pcm.gate.mode' (off - the default
-- after install - / warn / enforce) and each skill already says off / warn / block (block only when critical).
-- David, 2026-10-01: work is BLOCKED where it starts (taking a ticket over, starting a work order) and only
-- WARNED and logged where it is recorded after the fact - a refusal there would lose the record of what was
-- done. A blocked person is let through by a SUPERVISOR'S GRANT: someone holding pcm.gate.override allows a
-- named person on a machine, line, workshop or process until a time, with a reason. Never one's own (a CHECK),
-- never open-ended, revoked rather than deleted.

CREATE TABLE IF NOT EXISTS pcm_gate_overrides (
    override_id  INT          NOT NULL AUTO_INCREMENT,
    user_id      INT          NOT NULL,
    scope_type   ENUM('equipment','line','workshop','process') NOT NULL,
    scope_ref    VARCHAR(100) NOT NULL,
    valid_from   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    valid_until  DATETIME     NOT NULL,
    reason       VARCHAR(255) NOT NULL,
    granted_by   INT          NOT NULL,
    granted_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at   DATETIME     NULL,
    revoked_by   INT          NULL,
    PRIMARY KEY (override_id),
    KEY idx_pcm_gate_user (user_id),
    KEY idx_pcm_gate_scope (scope_type, scope_ref),
    CONSTRAINT fk_pcm_gate_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT chk_pcm_gate_scope  CHECK (scope_type <> '' AND scope_ref <> ''),
    CONSTRAINT chk_pcm_gate_window CHECK (valid_until > valid_from),
    CONSTRAINT chk_pcm_gate_reason CHECK (TRIM(reason) <> ''),
    CONSTRAINT chk_pcm_gate_not_self CHECK (granted_by <> user_id),
    CONSTRAINT chk_pcm_gate_revoke CHECK ((revoked_at IS NULL) = (revoked_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
