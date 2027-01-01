-- 0068 - Batch bars on setup pages (DR-01, David's decisions of 2026-10-17).
--
-- batch_runs   one row per batch that changed something: which page and action, who ran it, when, until when it may be
--              undone (24 hours), whether it was undone, and what it changed - items_json is a list of
--              {"id": <item id>, "field": <column>, "old": <value before>, "new": <value written>}. Undo writes "old" back
--              only where the item still holds "new" (an item changed since is left as it is - David: undo the last
--              batch, 24 h). Written by inc/batch_bar.php; every item change also has its own audit_log row.
--
-- batch_sensitive_fields   a new permission: changing a sensitive field (criticality, active / status, budget, role)
--              in a batch needs it on top of the page's own permission (David: "page perm + own for sensitive").
--              Default: Admin only; set per role or per person in People & Competence. rbac's fallback
--              (inc/pcm_permissions.php ROLE_PERMISSIONS) and the registry are kept in step.

CREATE TABLE IF NOT EXISTS batch_runs (
    run_id         INT           NOT NULL AUTO_INCREMENT,
    page           VARCHAR(40)   NOT NULL COMMENT 'equipment | toolings | parts ...',
    action         VARCHAR(40)   NOT NULL COMMENT 'edit | retire',
    field          VARCHAR(64)   NULL     COMMENT 'the column an edit changed; NULL for retire',
    actor_user_id  INT           NOT NULL,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    undo_until     DATETIME      NOT NULL,
    undone_at      DATETIME      NULL,
    item_count     INT           NOT NULL DEFAULT 0,
    items_json     LONGTEXT      NOT NULL CHECK (JSON_VALID(items_json)),
    PRIMARY KEY (run_id),
    KEY idx_batch_runs_actor (actor_user_id, page, created_at),
    CONSTRAINT fk_batch_runs_actor FOREIGN KEY (actor_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.batch_sensitive_fields', role_level = 4)
 WHERE role_level IN (1, 2, 3, 4, 5, 6, 7)
   AND JSON_VALID(permissions_json);
