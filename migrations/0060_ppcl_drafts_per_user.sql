-- 0060 - A PPCL draft belongs to the person filling it in.
--
-- ppcl_s_drafts was keyed by the configuration alone: one draft per configuration for the whole site, so two
-- operators running the same checklist on two lines overwrote each other's readings, and anyone with ppcl.view
-- read everybody's. The rebuilt Execute page (_ppcl/execute.php, David 2026-10-13: server-authoritative) keeps
-- each person's checklist in progress on the server, keyed by (configuration, person), and deletes it when the
-- record is registered.
--
-- The key. A PRIMARY KEY column cannot be NULL in MariaDB, and the rows written before this migration (and by the
-- legacy api/ppcl/drafts.php and api/ppcl/store.php, which do not know the person) must keep user_id NULL. A
-- plain UNIQUE (process_id, user_id) would let any number of NULL rows pile up for one configuration and break the
-- legacy writers' ON DUPLICATE KEY UPDATE. So the uniqueness is on (process_id, user_key), user_key being a STORED
-- copy of user_id with NULL folded to 0 (no account has id 0): one shared legacy draft and one draft per person for
-- each configuration. The primary key becomes a surrogate draft_id (MariaDB 10.4 refuses a primary key on a
-- generated column). Proven on scratch tables before writing this file: a second NULL row for the same
-- configuration is refused, and deleting an account removes its drafts through the foreign key.
--
-- Existing rows keep user_id NULL and are numbered by draft_id. The process_id foreign key (0027) keeps its index
-- through the new unique key, which starts with process_id - both changes are in ONE statement so the column is
-- never without an index.

ALTER TABLE ppcl_s_drafts
    ADD COLUMN IF NOT EXISTS user_id INT NULL AFTER process_id,
    ADD COLUMN IF NOT EXISTS user_key INT AS (IFNULL(user_id, 0)) STORED AFTER user_id;

ALTER TABLE ppcl_s_drafts
    DROP PRIMARY KEY,
    ADD COLUMN draft_id INT NOT NULL AUTO_INCREMENT FIRST,
    ADD PRIMARY KEY (draft_id),
    ADD UNIQUE KEY uq_ppcl_drafts_process_user (process_id, user_key),
    ADD KEY idx_ppcl_drafts_user (user_id),
    ADD CONSTRAINT fk_ppcl_s_drafts_user_id FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE;
