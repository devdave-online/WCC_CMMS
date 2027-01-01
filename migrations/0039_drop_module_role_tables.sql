-- 0039 - Drop the module role tables: CMMS RBAC is the only source of PPR/PPCL authority.
--
-- ppr_roles and ppcl_s_roles mapped a role SLUG to a permission list, editable from each
-- studio's own role editor. Access itself was already checked against CMMS permissions
-- (wcc_get_permissions, through ppr_user_has_perm / ppcl_user_has_perm), but two readers still
-- went through these tables: the PPCL approver picker and its counts, and the has_perm fallback
-- for a user payload without a resolved list. They were a second source of authority, and they
-- disagreed with the first for most users: measured before this migration, the "Select
-- engineer" picker for ppcl.override.approve offered 355 users, of whom 10 could approve
-- (finding G23).
--
-- David's decision, 2026-09-16: drop them. The code that read them is gone in the same change;
-- roles and permissions for both modules are edited in CMMS Access & Roles.
--
-- Content at the time of dropping: the 5 + 4 seeded system roles, no custom roles, and no
-- foreign key references either table. The dropped definitions and the removed endpoints are
-- kept in C:/xampp/_wcc_snapshots/role_tables_20260916 (outside the web root).
--
-- Proof: _audit/verify_module_authority.php (picker == check for every permission, no slug
-- fallback, tables absent after ensure_schema, editors 404 over HTTP).

DROP TABLE IF EXISTS `ppr_roles`;
DROP TABLE IF EXISTS `ppcl_s_roles`;
