-- 0042 - void_tickets: its own permission, because voiding disposes of a record.
--
-- When the ticket workflow changes (migration 0041), a ticket can be left with no next step: in
-- the one-pass workflow nothing picks up a ticket that is merely OPEN, because that workflow has
-- no takeover. David's rule for those is fill in what is missing, or VOID it - and a voided
-- ticket goes to history marked VOIDED with who, when and why, and never reaches a KPI.
--
-- That is a disposal decision, so it does not ride on closeout_tickets. In this database
-- Operators and Technicians both hold closeout_tickets, and reusing it would have handed every
-- technician the ability to make a ticket disappear from the plant's numbers with a sentence.
--
-- Granted to level 4 only. NOT because 4 is "the top" - role_level is an identifier and not a
-- rank, and code that read it as a rank has caused privilege escalation here more than once -
-- but because level 4 is the only role in this database that already holds manage_users and
-- manage_settings, which is the company this decision belongs in. Every other level, including
-- the custom ones at 5, 6 and 7, gets it only if a site grants it deliberately.
--
-- rbac.php resolves an absent key to false (wcc_get_permissions builds the full registry as
-- false before overlaying anything), so the roles not named here need no row of their own.

UPDATE `role_definitions`
   SET `permissions_json` = JSON_SET(`permissions_json`, '$.void_tickets', TRUE)
 WHERE `role_level` = 4
   AND JSON_VALID(`permissions_json`);

-- Everyone else is explicit rather than absent, so the Access & Roles screen shows the switch
-- in its off position instead of an empty cell an administrator has to interpret.
UPDATE `role_definitions`
   SET `permissions_json` = JSON_SET(`permissions_json`, '$.void_tickets', FALSE)
 WHERE `role_level` IN (1, 2, 3, 5, 6, 7)
   AND JSON_VALID(`permissions_json`);
