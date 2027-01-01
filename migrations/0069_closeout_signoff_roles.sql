-- 0069 - Who may sign off a repair (OP-65, David 2026-10-21: "build it as suggested").
--
-- In the three-pass workflow the sign-off (close-out) is the check that a repair is done; closeout_tickets let Operator,
-- Technician, Supervisor, Admin and Engineer do it, so a technician signed off their own repair and an operator signed
-- off anyone's. By default only Supervisor and Admin sign off now. The two-pass "Finish Job", the one-pass form and
-- Quick Resolve use other permissions and are untouched.
--
-- Built-in roles only: Operator (1), Technician (2), and level 7 where it is still the built-in Engineer. Custom roles and
-- personal exceptions (users.permissions_json) are left as each site set them. rbac's fallback (inc/pcm_permissions.php
-- ROLE_PERMISSIONS) is kept in step.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.closeout_tickets', false)
 WHERE role_level IN (1, 2)
    OR (role_level = 7 AND name = 'Engineer');
