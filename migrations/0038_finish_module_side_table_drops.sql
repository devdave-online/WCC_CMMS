-- 0038 - Finish what 0037 started: drop the five module side-tables it did not reach.
--
-- 0037 stopped partway. The runner executed the whole file in ONE PDO::exec, so MySQL applied
-- statements until one failed and PDO reported a single unhelpful "FAILED" - the unified
-- tables existed, five of the ten old tables were dropped, five were not, and the ledger
-- recorded nothing. That defect is fixed in migrations/migrate.php (statements are executed
-- one at a time now, and a failure names the statement and says what already ran), and 0037
-- was closed with the new --mark repair after its end state was verified table by table.
--
-- This file finishes the job. Each table below was confirmed EMPTY, and its rows in the
-- unified table confirmed present, before this was written.
--
-- ORDER MATTERS: migration 0027 gave the deliveries tables a foreign key to their webhooks
-- table, so a child must go before its parent. The first attempt at this file listed the
-- parent first and was refused - by the database, correctly.

DROP TABLE IF EXISTS `ppr_webhook_deliveries`;
DROP TABLE IF EXISTS `ppcl_s_webhook_deliveries`;
DROP TABLE IF EXISTS `ppcl_s_webhooks`;
DROP TABLE IF EXISTS `ppr_attachments`;
DROP TABLE IF EXISTS `ppcl_s_attachments`;
