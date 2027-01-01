-- 0063 - Permissions for inventory checks (OP-44) and currencies (OP-47), David's decisions of 2026-10-14.
--
-- Nothing vital is hardcoded to one role ("hard no no"): each step of a check is its own permission, granted per role
-- here and changeable per role or per person in People & Competence afterwards.
--   manage_inventory_checks  start, scope, time window, close a check                    default: Admin
--   tick_equipment_checks    confirm machines in an open check (the walk-round)           default: Admin (David)
--   count_stock_checks       count spare parts in an open check                           default: Admin, Storekeeper
--   approve_stock_counts     approve a counted difference, which then changes stock       default: Admin, Storekeeper (David)
--   manage_currencies        plant currency, exchange rates, the auto-approve mode        default: Admin
-- The rows below are the defaults for the shipped roles; Custom Role (5) and Engineer (7) start without them.
-- System Agent (99) is left alone: it carries only its own key. rbac.php ROLE_PERMISSIONS (levels 1-4) and the
-- registry are kept in step (verify_permission_registries.php compares them).

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json,
         '$.manage_inventory_checks', role_level = 4,
         '$.tick_equipment_checks',   role_level = 4,
         '$.count_stock_checks',      role_level IN (4, 6),
         '$.approve_stock_counts',    role_level IN (4, 6),
         '$.manage_currencies',       role_level = 4)
 WHERE role_level IN (1, 2, 3, 4, 5, 6, 7)
   AND JSON_VALID(permissions_json);
