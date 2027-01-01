-- 0089 - who may close a work order (OP-97, David 2026-11-04: "only the assignee (and supervisors) may close it").
--
-- supervise_work_orders is new: closing or reassigning an order someone else holds. A Supervisor could not open a work order
-- at all until now. The built-in Supervisor gets it here and the Engineer is told no, by David's answer C; Admin and any custom
-- role holding both work orders and ticket sign-off get it from rbac.php wcc_backfill_tooling_perms.
--
-- A completion queued on a phone that may not close the order is kept and marked (OP-97 E): client_actions gains the mark.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.supervise_work_orders', true)
 WHERE role_level = 3;

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.supervise_work_orders', false)
 WHERE role_level = 7;

ALTER TABLE client_actions DROP CONSTRAINT chk_client_actions_after;
ALTER TABLE client_actions ADD CONSTRAINT chk_client_actions_after
    CHECK (`after_state` IS NULL OR `after_state` IN ('closed','voided','completed','cancelled','missed','superseded','refused'));
