-- 0045 - DTMS becomes People & Competence (PCM). Its four permissions become pcm.* ones.
--
-- David, 2026-10-01: the document-training module is reworked into People & Competence - accounts,
-- roles, skills, certifications, training documents and a responsibility matrix in one module.
-- rbac.php no longer knows dtms.*; this carries every EXPLICIT grant across so nobody gains or loses
-- access by the rename:
--
--   dtms.view OR dtms.sign  ->  pcm.view          (open the module, sign own assignments)
--   dtms.manage             ->  pcm.docs.author   (write and assign documents)
--   dtms.admin              ->  pcm.docs.approve  (approve, reject, void)
--
-- Only keys that are PRESENT are carried. An absent key is not a "false" - for role levels 1-4 it is
-- a backfill from wcc_module_default_flags(), which now supplies the pcm.* defaults, so writing a
-- value here would freeze today's default into that row forever. Levels 5+ are never backfilled
-- (role_level is not a rank); they keep exactly what an admin granted them.
--
-- MariaDB 10.4 specifics that decide the shape of this file (each measured before writing it):
--   * JSON_EXTRACT on a missing path returns NULL, and JSON_SET would store that null - hence the
--     JSON_CONTAINS_PATH guard on every statement.
--   * IF(cond, JSON_EXTRACT(...), ...) loses the JSON type and stores the STRING "true" - hence one
--     UPDATE per value instead of a conditional expression.
--   * a JSON true compares equal to the string 'true' after JSON_UNQUOTE.
-- Re-runnable: every statement is guarded by the presence of a dtms.* key, and the last ones remove
-- them.

-- ---------------------------------------------------------------- role_definitions
UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.view"', JSON_EXTRACT('[true]', '$[0]'))
 WHERE JSON_VALID(permissions_json)
   AND (JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."dtms.view"')) = 'true'
     OR JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."dtms.sign"')) = 'true');

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.view"', JSON_EXTRACT('[false]', '$[0]'))
 WHERE JSON_VALID(permissions_json)
   AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.view"', '$."dtms.sign"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."pcm.view"');

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.docs.author"', JSON_EXTRACT(permissions_json, '$."dtms.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.manage"');

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.docs.approve"', JSON_EXTRACT(permissions_json, '$."dtms.admin"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.admin"');

UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.view"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.view"');
UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.sign"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.sign"');
UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.manage"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.manage"');
UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.admin"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.admin"');

-- ---------------------------------------------------------------- users (per-user overrides)
UPDATE users
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.view"', JSON_EXTRACT('[true]', '$[0]'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json)
   AND (JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."dtms.view"')) = 'true'
     OR JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."dtms.sign"')) = 'true');

UPDATE users
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.view"', JSON_EXTRACT('[false]', '$[0]'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json)
   AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.view"', '$."dtms.sign"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."pcm.view"');

UPDATE users
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.docs.author"', JSON_EXTRACT(permissions_json, '$."dtms.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.manage"');

UPDATE users
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.docs.approve"', JSON_EXTRACT(permissions_json, '$."dtms.admin"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.admin"');

UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.view"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.view"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.sign"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.sign"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.manage"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.manage"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."dtms.admin"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."dtms.admin"');
