-- 0095 - Three "nobody decides their own" rules leave the tables (P3-353; found moving to MariaDB 10.11, OP-77).
--
-- A newer MariaDB refuses a CHECK that names a column one of the table's foreign keys can change (ERROR 1901): decided_by is
-- ON DELETE SET NULL, so schema.sql would not load and a fresh install would stop there. The foreign key stays, because an account
-- that decided something can still be deleted. The rule stays too: inc/pcm_credentials.php, inc/ppcl_override_queue.php and
-- inc/pto_requests.php each refuse it, and each is the only writer of its decided_by (_audit/verify_schema_portable.php).
--
-- 0049, 0078 and 0082 no longer create these three, so a site that has not run them yet can run them on a newer server.
--
-- Idempotent.

ALTER TABLE pcm_credentials DROP CONSTRAINT IF EXISTS chk_pcm_cred_not_self;
ALTER TABLE pto_requests DROP CONSTRAINT IF EXISTS chk_pto_req_not_self;
ALTER TABLE ppcl_s_override_requests DROP CONSTRAINT IF EXISTS chk_ppcl_ovr_not_self;
