-- 0072 - putting a ticket on hold gets its own permission (OP-64, David 2026-10-22: "Own permission").
--
-- A hold used to need takeover_tickets, so a Supervisor - who signs tickets off but does not take them over - could not
-- park a ticket that waits for parts or a vendor. hold_tickets is now its own key. A role that never had it inherits it
-- from takeover_tickets (rbac.php wcc_backfill_tooling_perms), so Technician, Admin, Engineer and any custom role keep
-- what they had. The built-in Supervisor gets it explicitly here; built-in roles only, as in 0069 and 0071.

UPDATE role_definitions
   SET permissions_json = JSON_SET(permissions_json, '$.hold_tickets', true)
 WHERE role_level = 3 AND name = 'Supervisor';
