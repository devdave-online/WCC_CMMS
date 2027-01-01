-- 0088: the built-in Supervisor's description says what the role holds (2026-10-29).
--
-- It read "full ticket lifecycle + manage equipment/tooling and work orders", but the preset holds none of the manage
-- permissions: a Supervisor signs repairs off, holds tickets, reads the figures and follows the floor. Nothing in the
-- application shows this text; REST GET /roles does, to integrators. Changed only where it is still the shipped text, so
-- a site that wrote its own keeps it. Safe to re-run.

UPDATE `role_definitions`
   SET `description` = 'Supervisors - sign off repairs, hold tickets, read the figures and follow the floor.'
 WHERE `role_level` = 3
   AND `description` = 'Supervisors - full ticket lifecycle + manage equipment/tooling and work orders.';
