-- 0061: supervisors see Statistics (David, 2026-10-14: "supervisors should see statistics - perm-control it").
--
-- The Supervisor preset (role_level 3) gets view_statistics = true - the permission, so it stays a role setting an
-- administrator can switch off again in People & Competence -> Roles & Permissions, and a person's own exception
-- (users.permissions_json) still wins. rbac.php's fallback for level 3 says the same. Other roles are untouched.
UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.view_statistics', JSON_EXTRACT('[true]', '$[0]'))
 WHERE role_level = 3 AND JSON_VALID(permissions_json);
