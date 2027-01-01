-- 0082 - out-of-limit PPCL readings wait in a queue for an engineer, who approves from their own phone or the queue
-- page (X-10, David's grill answers 2026-10-22 and 2026-10-28).
--
-- Until now an engineer approved only on the operator's device, typing their password there (that window stays, as a
-- fallback). A request names the operator who asked, the run's configuration, line, set and parameter and the value
-- as the approval binds it; the run goes on, only registering the record waits (Q1). It is valid until the end of the
-- shift it was raised in, 12 hours when the shift cannot be known (Q2, Q10). A rejection needs its reason; the same
-- value may be asked once more, of a different engineer (attempt 2, previous_request_id) (Q4). An approval stores the
-- signed token the record checks (inc/ppcl_override.php) and, for a set that must be signed, the engineer's drawing
-- (Q7). The operator or a supervisor withdraws a request; it withdraws itself on re-measure, discard or a changed
-- configuration (Q14, Q16). Nobody decides their own request (a CHECK too).

CREATE TABLE IF NOT EXISTS ppcl_s_override_requests (
    request_id          INT(11)      NOT NULL AUTO_INCREMENT,
    requester_id        INT(11)      NOT NULL,
    process_id          VARCHAR(64)  NOT NULL,
    line_id             VARCHAR(64)  NOT NULL,
    set_id              VARCHAR(64)  NOT NULL,
    param_id            VARCHAR(64)  NOT NULL,
    set_name            VARCHAR(255) NOT NULL DEFAULT '',
    param_label         VARCHAR(255) NOT NULL DEFAULT '',
    value               VARCHAR(255) NOT NULL,
    value_display       VARCHAR(255) NOT NULL DEFAULT '',
    limit_min           VARCHAR(32)  DEFAULT NULL,
    limit_max           VARCHAR(32)  DEFAULT NULL,
    unit                VARCHAR(32)  NOT NULL DEFAULT '',
    direction           VARCHAR(10)  NOT NULL DEFAULT '',
    must_sign           TINYINT(1)   NOT NULL DEFAULT 0,
    note                VARCHAR(500) DEFAULT NULL,
    status              VARCHAR(10)  NOT NULL DEFAULT 'pending',
    attempt             TINYINT(1)   NOT NULL DEFAULT 1,
    previous_request_id INT(11)      DEFAULT NULL,
    requested_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at          DATETIME     NOT NULL,
    escalated_at        DATETIME     DEFAULT NULL,
    decided_by          INT(11)      DEFAULT NULL,
    decided_at          DATETIME     DEFAULT NULL,
    decision_reason     VARCHAR(500) DEFAULT NULL,
    signature           MEDIUMTEXT   DEFAULT NULL,
    token               VARCHAR(1000) DEFAULT NULL,
    withdrawn_by        INT(11)      DEFAULT NULL,
    withdrawn_at        DATETIME     DEFAULT NULL,
    withdraw_reason     VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (request_id),
    KEY idx_ppcl_ovr_status (status, expires_at),
    KEY idx_ppcl_ovr_run (requester_id, process_id, line_id, set_id, param_id),
    KEY idx_ppcl_ovr_decider (decided_by),
    CONSTRAINT fk_ppcl_ovr_requester FOREIGN KEY (requester_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ppcl_ovr_decider FOREIGN KEY (decided_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_ppcl_ovr_previous FOREIGN KEY (previous_request_id) REFERENCES ppcl_s_override_requests (request_id) ON DELETE SET NULL,
    CONSTRAINT chk_ppcl_ovr_status CHECK (status IN ('pending', 'approved', 'rejected', 'expired', 'withdrawn')),
    CONSTRAINT chk_ppcl_ovr_attempt CHECK (attempt IN (1, 2)),
    -- no chk_ppcl_ovr_not_self: a newer MariaDB refuses a CHECK on a column ON DELETE SET NULL changes (0095); inc/ppcl_override_queue.php refuses it
    CONSTRAINT chk_ppcl_ovr_reason CHECK (status <> 'rejected' OR TRIM(IFNULL(decision_reason, '')) <> ''),
    CONSTRAINT chk_ppcl_ovr_token CHECK (status <> 'approved' OR token IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
