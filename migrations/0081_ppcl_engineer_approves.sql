-- 0081 - Engineers approve out-of-limit PPCL readings (X-10 Q5, David 2026-10-22: "Engineers + Admins, scoped").
--
-- ppcl.override.approve defaulted to Admin only (level 4 and up in inc/pcm_permissions.php), and the built-in Engineer
-- role stored it as false, so an out-of-limit reading needed an Admin. The built-in Engineer holds it now; built-in roles
-- only, as in 0069 and 0071 - a custom role keeps what its owner set.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$."ppcl.override.approve"', true)
 WHERE role_level = 7 AND name = 'Engineer';
