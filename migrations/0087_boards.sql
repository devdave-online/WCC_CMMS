-- 0087 - Boards (DR-02, David's grill answers 2026-10-28): the shared board the OB1.5.0 release was run on, built into WCC.
--
-- Many boards, one per scope (a workshop, a line, a project ...). The board's owner adds members, who add points and work
-- the ones assigned to them, and viewers, who read. A point has ONE assignee; its author owns it: locks it (= agreed, the
-- assignee may start) and closes it. Status is open / in_progress / done / parked; a point is done when all its subtasks
-- are done. Points carry a due date and a priority, link to WCC records and have a comment thread. Every write is
-- recorded in audit_log (entity_type 'board', entity_id the board, entity_label the point code), not in a log table.
--
-- Times are the database's own (DATETIME columns written with NOW()). The CHECK constraints hold the closed lists and the
-- lock rule even against a write that skips inc/boards.php: no STRICT_TRANS_TABLES here, so a bad value would otherwise
-- be stored blank. No CHECK names a column that a foreign key sets to NULL, so deleting a user never fails on one.
--
-- Permissions: boards.view (everyone), boards.create (Supervisor, Admin) and boards.admin (Admin) default through
-- inc/pcm_permissions.php wcc_module_default_flags() for the four built-in levels. The built-in Storekeeper and Engineer
-- (levels 6 and 7, which take no backfill) get boards.view here - built-in roles only, as in 0071 and 0081; a custom role
-- keeps what its owner set.

CREATE TABLE IF NOT EXISTS boards (
    board_id     INT(11)       NOT NULL AUTO_INCREMENT,
    code         VARCHAR(8)    NOT NULL,
    name         VARCHAR(120)  NOT NULL,
    description  VARCHAR(1000) DEFAULT NULL,
    scope_type   VARCHAR(10)   NOT NULL DEFAULT 'project',
    scope_ref    INT(11)       DEFAULT NULL,
    owner_id     INT(11)       DEFAULT NULL,
    created_by   INT(11)       DEFAULT NULL,
    created_at   DATETIME      NOT NULL DEFAULT current_timestamp(),
    archived_at  DATETIME      DEFAULT NULL,
    next_seq     INT(11)       NOT NULL DEFAULT 1,
    rev          INT(11)       NOT NULL DEFAULT 0,
    PRIMARY KEY (board_id),
    UNIQUE KEY uq_boards_code (code),
    KEY idx_boards_owner (owner_id),
    KEY idx_boards_scope (scope_type, scope_ref),
    CONSTRAINT fk_boards_owner   FOREIGN KEY (owner_id)   REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_boards_creator FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_boards_code   CHECK (CHAR_LENGTH(code) BETWEEN 2 AND 8),
    CONSTRAINT chk_boards_name   CHECK (name <> ''),
    CONSTRAINT chk_boards_scope  CHECK (scope_type IN ('workshop', 'line', 'project', 'other')),
    CONSTRAINT chk_boards_ref    CHECK ((scope_type IN ('workshop', 'line')) = (scope_ref IS NOT NULL)),
    CONSTRAINT chk_boards_counts CHECK (next_seq >= 1 AND rev >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS board_members (
    board_id  INT(11)    NOT NULL,
    user_id   INT(11)    NOT NULL,
    role      VARCHAR(8) NOT NULL DEFAULT 'member',
    added_by  INT(11)    DEFAULT NULL,
    added_at  DATETIME   NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (board_id, user_id),
    KEY idx_board_members_user (user_id),
    CONSTRAINT fk_board_members_board FOREIGN KEY (board_id) REFERENCES boards (board_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_members_user  FOREIGN KEY (user_id)  REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_members_adder FOREIGN KEY (added_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_board_members_role CHECK (role IN ('member', 'viewer'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS board_points (
    point_id     INT(11)      NOT NULL AUTO_INCREMENT,
    board_id     INT(11)      NOT NULL,
    seq          INT(11)      NOT NULL,
    title        VARCHAR(200) NOT NULL,
    detail       TEXT         DEFAULT NULL,
    area         VARCHAR(60)  DEFAULT NULL,
    status       VARCHAR(12)  NOT NULL DEFAULT 'open',
    priority     TINYINT(4)   NOT NULL DEFAULT 2,
    due_date     DATE         DEFAULT NULL,
    author_id    INT(11)      DEFAULT NULL,
    assignee_id  INT(11)      DEFAULT NULL,
    locked_at    DATETIME     DEFAULT NULL,
    locked_by    INT(11)      DEFAULT NULL,
    done_at      DATETIME     DEFAULT NULL,
    done_by      INT(11)      DEFAULT NULL,
    created_at   DATETIME     NOT NULL DEFAULT current_timestamp(),
    updated_at   DATETIME     NOT NULL DEFAULT current_timestamp(),
    version      INT(11)      NOT NULL DEFAULT 1,
    PRIMARY KEY (point_id),
    UNIQUE KEY uq_board_points_seq (board_id, seq),
    KEY idx_board_points_status (board_id, status),
    KEY idx_board_points_due (board_id, due_date),
    KEY idx_board_points_assignee (assignee_id, status),
    KEY idx_board_points_author (author_id),
    CONSTRAINT fk_board_points_board    FOREIGN KEY (board_id)    REFERENCES boards (board_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_points_author   FOREIGN KEY (author_id)   REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_board_points_assignee FOREIGN KEY (assignee_id) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_board_points_locker   FOREIGN KEY (locked_by)   REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_board_points_closer   FOREIGN KEY (done_by)     REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_board_points_status   CHECK (status IN ('open', 'in_progress', 'done', 'parked')),
    CONSTRAINT chk_board_points_priority CHECK (priority BETWEEN 1 AND 3),
    CONSTRAINT chk_board_points_title    CHECK (title <> ''),
    CONSTRAINT chk_board_points_done     CHECK ((status = 'done') = (done_at IS NOT NULL)),
    CONSTRAINT chk_board_points_lock     CHECK ((status <> 'in_progress' OR locked_at IS NOT NULL) AND (status <> 'parked' OR locked_at IS NULL)),
    CONSTRAINT chk_board_points_counts   CHECK (seq >= 1 AND version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS board_point_tasks (
    task_id     INT(11)      NOT NULL AUTO_INCREMENT,
    point_id    INT(11)      NOT NULL,
    position    INT(11)      NOT NULL DEFAULT 0,
    title       VARCHAR(200) NOT NULL,
    done_at     DATETIME     DEFAULT NULL,
    done_by     INT(11)      DEFAULT NULL,
    created_by  INT(11)      DEFAULT NULL,
    created_at  DATETIME     NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (task_id),
    KEY idx_board_tasks_point (point_id, position),
    CONSTRAINT fk_board_tasks_point   FOREIGN KEY (point_id)   REFERENCES board_points (point_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_tasks_doer    FOREIGN KEY (done_by)    REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_board_tasks_creator FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_board_tasks_title  CHECK (title <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- No foreign key to the linked record: a link names a record of another module and outlives it (shown as removed).
CREATE TABLE IF NOT EXISTS board_point_links (
    link_id   INT(11)     NOT NULL AUTO_INCREMENT,
    point_id  INT(11)     NOT NULL,
    ref_type  VARCHAR(16) NOT NULL,
    ref_id    VARCHAR(64) NOT NULL,
    added_by  INT(11)     DEFAULT NULL,
    added_at  DATETIME    NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (link_id),
    UNIQUE KEY uq_board_links (point_id, ref_type, ref_id),
    CONSTRAINT fk_board_links_point FOREIGN KEY (point_id) REFERENCES board_points (point_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_links_adder FOREIGN KEY (added_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_board_links_type CHECK (ref_type IN ('ticket', 'work_order', 'equipment', 'tooling', 'part', 'purchase_order', 'ppr_log', 'ppcl_record')),
    CONSTRAINT chk_board_links_ref  CHECK (ref_id <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS board_point_comments (
    comment_id  INT(11)  NOT NULL AUTO_INCREMENT,
    point_id    INT(11)  NOT NULL,
    user_id     INT(11)  DEFAULT NULL,
    body        TEXT     NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (comment_id),
    KEY idx_board_comments_point (point_id, comment_id),
    CONSTRAINT fk_board_comments_point FOREIGN KEY (point_id) REFERENCES board_points (point_id) ON DELETE CASCADE,
    CONSTRAINT fk_board_comments_user  FOREIGN KEY (user_id)  REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_board_comments_body CHECK (body <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- The built-in Storekeeper and Engineer open Boards (levels 1-4 take the default from wcc_module_default_flags()).
UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."boards.view"', true)
 WHERE ((role_level = 6 AND name = 'Storekeeper') OR (role_level = 7 AND name = 'Engineer'))
   AND JSON_VALID(permissions_json);
