-- 0058: PPR / PPCL permission split (David 2026-10-13: accounts and permissions all in People & Competence).
--
-- ppr.users.manage and ppcl.users.manage meant "module master": edit anybody's hours and WorkBlocks, manage
-- exceptions, back up / restore / flush, API keys, webhooks and user project scopes. They are replaced by
--   ppr.supervise     anybody's blocks and hours, exceptions          (default: Supervisor and Admin)
--   ppr.integrations  API keys and webhooks                          (default: Admin)
--   ppr.data          backup, restore, flush, delete archived reports (default: Admin)
--   ppcl.integrations / ppcl.data                                     (default: Admin)
-- User administration itself is CMMS manage_users (People & Competence).
--
-- Explicit grants carry over: a role or person that held users.manage keeps every power it gave (true -> all
-- three new keys true; an explicit false -> explicit false). ppr.settings also opened exceptions (a hidden
-- grant): an explicit ppr.settings = true becomes ppr.supervise = true where supervise is not already set.
-- The per-user role slugs ppr_role / ppcl_role are removed: module authority is permissions only.
-- Levels 1-4 that store no module keys take the new defaults from rbac.php; custom roles (5+) are never
-- back-filled (role_level is not a rank).
-- Module API keys: a key listing users.manage gets the three keys instead. A key with NO list used to get every
-- permission; from now on it gets view/execute/reports only (api/ppr/db.php, api/ppcl/db.php).

-- ---------- role_definitions ----------
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppr.supervise"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.supervise"');
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppr.integrations"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.integrations"');
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppr.data"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.data"');
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppr.supervise"', JSON_EXTRACT('[true]', '$[0]'))
 WHERE JSON_VALID(permissions_json) AND JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."ppr.settings"')) = 'true'
   AND JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."ppr.supervise"')) IS NULL;
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppcl.integrations"', JSON_EXTRACT(permissions_json, '$."ppcl.users.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.integrations"');
UPDATE role_definitions SET permissions_json = JSON_SET(permissions_json, '$."ppcl.data"', JSON_EXTRACT(permissions_json, '$."ppcl.users.manage"'))
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.data"');
UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."ppr.users.manage"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"');
UPDATE role_definitions SET permissions_json = JSON_REMOVE(permissions_json, '$."ppcl.users.manage"')
 WHERE JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"');

-- ---------- users (per-person exceptions) ----------
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppr.supervise"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.supervise"');
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppr.integrations"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.integrations"');
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppr.data"', JSON_EXTRACT(permissions_json, '$."ppr.users.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.data"');
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppr.supervise"', JSON_EXTRACT('[true]', '$[0]'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."ppr.settings"')) = 'true'
   AND JSON_UNQUOTE(JSON_EXTRACT(permissions_json, '$."ppr.supervise"')) IS NULL;
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppcl.integrations"', JSON_EXTRACT(permissions_json, '$."ppcl.users.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.integrations"');
UPDATE users SET permissions_json = JSON_SET(permissions_json, '$."ppcl.data"', JSON_EXTRACT(permissions_json, '$."ppcl.users.manage"'))
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"')
   AND NOT JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.data"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."ppr.users.manage"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppr.users.manage"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$."ppcl.users.manage"')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$."ppcl.users.manage"');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$.ppr_role')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$.ppr_role');
UPDATE users SET permissions_json = JSON_REMOVE(permissions_json, '$.ppcl_role')
 WHERE permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS_PATH(permissions_json, 'one', '$.ppcl_role');

-- ---------- module API keys (permission lists are JSON arrays) ----------
UPDATE module_api_keys SET permissions_json = JSON_ARRAY_APPEND(permissions_json, '$', 'ppr.supervise', '$', 'ppr.integrations', '$', 'ppr.data')
 WHERE module = 'ppr' AND permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS(permissions_json, '"ppr.users.manage"');
UPDATE module_api_keys SET permissions_json = JSON_REMOVE(permissions_json, JSON_UNQUOTE(JSON_SEARCH(permissions_json, 'one', 'ppr.users.manage')))
 WHERE module = 'ppr' AND permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_SEARCH(permissions_json, 'one', 'ppr.users.manage') IS NOT NULL;
UPDATE module_api_keys SET permissions_json = JSON_ARRAY_APPEND(permissions_json, '$', 'ppcl.integrations', '$', 'ppcl.data')
 WHERE module = 'ppcl' AND permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_CONTAINS(permissions_json, '"ppcl.users.manage"');
UPDATE module_api_keys SET permissions_json = JSON_REMOVE(permissions_json, JSON_UNQUOTE(JSON_SEARCH(permissions_json, 'one', 'ppcl.users.manage')))
 WHERE module = 'ppcl' AND permissions_json IS NOT NULL AND JSON_VALID(permissions_json) AND JSON_SEARCH(permissions_json, 'one', 'ppcl.users.manage') IS NOT NULL;
