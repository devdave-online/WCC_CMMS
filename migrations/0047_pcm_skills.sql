-- 0047 - People & Competence: the skills catalog, each person's validated level, and its history.
--
-- David, 2026-10-01 (PCM plan, phase P3). Levels follow the shop-floor skills matrix (TPS / ILUO):
--   0 not trained · 1 learning (works under supervision) · 2 qualified (works alone)
--   3 experienced (handles the exceptions) · 4 trainer (may teach and sign others off)
-- A level counts once someone entitled to validate it has done so (pcm.skills.assess, or level 4 on
-- that skill - and only pcm.skills.assess may make someone a trainer). A person may REQUEST a level
-- for themselves; it stays a request until validated. Every change is appended to pcm_skill_events.
--
-- A skill's context says what it is about, so that coverage, enforcement and the proficiency ladder
-- can find it from a machine: task (free), workshop, line, equipment, equipment_category (by its name -
-- equipment.category is free text with no table of its own), process (a PPCL process id), pm_action.
--
-- Enforcement (off / warn / block) is stored now and applied in phase P7; 'block' only for a skill
-- marked critical - a CHECK, so no page can store it otherwise.

CREATE TABLE IF NOT EXISTS pcm_skills (
    skill_id       INT AUTO_INCREMENT PRIMARY KEY,
    code           VARCHAR(40)  NOT NULL,
    name           VARCHAR(150) NOT NULL,
    category       VARCHAR(80)  NULL,
    description    TEXT         NULL,
    context_type   ENUM('task','workshop','line','equipment','equipment_category','process','pm_action') NOT NULL DEFAULT 'task',
    context_ref    VARCHAR(100) NULL,
    critical       TINYINT(1)   NOT NULL DEFAULT 0,
    target_level   TINYINT      NOT NULL DEFAULT 2,
    min_qualified  SMALLINT     NOT NULL DEFAULT 2,
    recert_months  SMALLINT     NULL,
    enforcement    ENUM('off','warn','block') NOT NULL DEFAULT 'off',
    active         TINYINT(1)   NOT NULL DEFAULT 1,
    created_by     INT          NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pcm_skills_code (code),
    KEY idx_pcm_skills_context (context_type, context_ref),
    CONSTRAINT chk_pcm_skills_target   CHECK (target_level BETWEEN 1 AND 4),
    CONSTRAINT chk_pcm_skills_minq     CHECK (min_qualified BETWEEN 0 AND 999),
    CONSTRAINT chk_pcm_skills_recert   CHECK (recert_months IS NULL OR recert_months BETWEEN 1 AND 240),
    CONSTRAINT chk_pcm_skills_block    CHECK (enforcement <> 'block' OR critical = 1),
    CONSTRAINT chk_pcm_skills_ref      CHECK (context_type = 'task' OR context_ref IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_person_skills (
    user_id          INT       NOT NULL,
    skill_id         INT       NOT NULL,
    level            TINYINT   NOT NULL DEFAULT 0,
    requested_level  TINYINT   NULL,          -- a self-request waiting for an assessor
    requested_at     DATETIME  NULL,
    assessed_by      INT       NULL,
    assessed_at      DATETIME  NULL,
    valid_until      DATE      NULL,          -- set from the skill's recert_months when assessed
    note             VARCHAR(255) NULL,
    PRIMARY KEY (user_id, skill_id),
    KEY idx_pcm_ps_skill (skill_id, level),
    CONSTRAINT fk_pcm_ps_user  FOREIGN KEY (user_id)  REFERENCES users (user_id)       ON DELETE CASCADE,
    CONSTRAINT fk_pcm_ps_skill FOREIGN KEY (skill_id) REFERENCES pcm_skills (skill_id) ON DELETE CASCADE,
    CONSTRAINT chk_pcm_ps_level CHECK (level BETWEEN 0 AND 4),
    CONSTRAINT chk_pcm_ps_req   CHECK (requested_level IS NULL OR requested_level BETWEEN 1 AND 4)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS pcm_skill_events (
    event_id       BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT       NOT NULL,
    skill_id       INT       NOT NULL,
    kind           ENUM('assess','request','approve','reject','withdraw','expire') NOT NULL,
    from_level     TINYINT   NULL,
    to_level       TINYINT   NULL,
    actor_user_id  INT       NULL,
    reason         VARCHAR(255) NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,   -- the DB clock, as audit_log
    KEY idx_pcm_se_person (user_id, skill_id, created_at),
    CONSTRAINT fk_pcm_se_user  FOREIGN KEY (user_id)  REFERENCES users (user_id)       ON DELETE CASCADE,
    CONSTRAINT fk_pcm_se_skill FOREIGN KEY (skill_id) REFERENCES pcm_skills (skill_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
