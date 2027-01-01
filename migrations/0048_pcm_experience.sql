-- 0048 - People & Competence: the proficiency ladder, rebuilt (David, 2026-10-01).
--
-- WHY THE FIRST LADDER WAS WRONG (removed 2026-09-16, measured from its snapshot):
--   1. hours were matched to a person by ticket_actions.tech_name TEXT plus aliases (full name, username) -
--      and the writers stamp the BADGE first (inc/techident.php wcc_tech_name), which no alias matched;
--   2. SUM(action_end - action_start) with no guard: a reversed interval subtracted hours;
--   3. elapsed time, not labour: on-hold time and overnight parking counted as experience;
--   4. voided and still-open tickets counted;  5. estimated Quick-Resolve durations counted as measured;
--   6. work orders and PM earned nothing;  7. a category allow-list keyed on the exact category STRING;
--   8. the same query copied into four pages inside catch {}.
--
-- THIS FILE: the person an action belongs to becomes a column (who wrote it is the session's user; the
-- writers set it from now on), and the computed experience gets a table. The figures themselves come from
-- inc/pcm_experience.php, on the KPI engine's labour rule. Existing rows are attributed by
-- migrations/0048_pcm_experience.php (badge, username or full name - unambiguous matches only), which
-- REPORTS the names it could not match instead of dropping their hours.

ALTER TABLE ticket_actions ADD COLUMN IF NOT EXISTS tech_user_id INT NULL AFTER tech_name;
ALTER TABLE ticket_actions ADD INDEX IF NOT EXISTS idx_ta_tech_user (tech_user_id);
ALTER TABLE ticket_actions ADD CONSTRAINT fk_ta_tech_user FOREIGN KEY (tech_user_id) REFERENCES users (user_id) ON DELETE SET NULL;

-- one row per person per skill, plus skill_id = 0: the career total (every minute, whatever its skill).
-- notified_level remembers the highest "ready for assessment" already raised, so a rebuild never repeats it.
CREATE TABLE IF NOT EXISTS pcm_experience (
    user_id            INT       NOT NULL,
    skill_id           INT       NOT NULL,               -- 0 = career
    minutes            INT       NOT NULL DEFAULT 0,     -- measured labour, shift-adjusted
    estimated_minutes  INT       NOT NULL DEFAULT 0,     -- stated durations (Quick Resolve), kept apart
    recent_minutes     INT       NOT NULL DEFAULT 0,     -- measured, last 12 months
    unmapped_minutes   INT       NOT NULL DEFAULT 0,     -- career row only: work no tracked skill covers
    actions            INT       NOT NULL DEFAULT 0,
    last_activity      DATETIME  NULL,
    notified_level     TINYINT   NULL,
    computed_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, skill_id),
    KEY idx_pcm_exp_skill (skill_id, minutes),
    CONSTRAINT fk_pcm_exp_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT chk_pcm_exp_nonneg CHECK (minutes >= 0 AND estimated_minutes >= 0 AND recent_minutes >= 0 AND unmapped_minutes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
