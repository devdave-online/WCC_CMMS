-- 0090 - the built-in Storekeeper opens People & Competence: their own record and the training assigned to them
-- (OP-99 C, David 2026-11-04: "Storekeeper gets own record and assigned training by default").
--
-- Levels 1-4 get pcm.view from wcc_module_default_flags(); level 6 takes no backfill, so a training document assigned to a
-- Storekeeper could not be opened. Built-in role only, as in 0071 and 0087; a custom role keeps what its owner set, and a
-- site that has already set the key on this role keeps that. Safe to re-run.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."pcm.view"', true)
 WHERE role_level = 6 AND name = 'Storekeeper'
   AND JSON_VALID(permissions_json)
   AND JSON_EXTRACT(permissions_json, '$."pcm.view"') IS NULL;
