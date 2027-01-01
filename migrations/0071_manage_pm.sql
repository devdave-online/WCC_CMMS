-- 0071 - PM gets its own permission (OP-67, David 2026-10-22: "Own PM permission").
--
-- PM schedules, checklists and the PM setup steps were gated by manage_equipment, which also edits and retires machines,
-- and only Admin held it - Engineers could see a machine's PM but not set it. manage_pm is now its own key. A role that
-- never had it inherits it from manage_equipment (rbac.php wcc_backfill_tooling_perms), so Admin and any custom role keep
-- what they had. The built-in Engineer gets it explicitly here; built-in roles only, as in 0069.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.manage_pm', true)
 WHERE role_level = 7 AND name = 'Engineer';
