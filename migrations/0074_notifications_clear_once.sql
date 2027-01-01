-- 0074 - the bells written before OP-66/OP-72 are cleared once (David 2026-10-22: "Clear them once").
--
-- Until OP-66 a ticket event rang for everyone holding a permission (up to ~400 people per event) and every bell was
-- English text. 0073 has just added msg_key, so at this point every row without one was written by the old code: those
-- rows are cleared once, with one audit row that keeps how many there were, the oldest, the newest and the count per
-- type. Keyed on the old format, not on a date, so a site that upgrades months later clears its own old bells too;
-- a database with none writes no audit row.

INSERT INTO audit_log (module, action, entity_type, entity_id, after_json, notes)
SELECT 'cmms', 'notifications.clear', 'notifications', 'old-format',
       JSON_OBJECT('rows', COUNT(*), 'oldest', MIN(created_at), 'newest', MAX(created_at)),
       (SELECT CONCAT('OP-66 one-time clear; by type: ', GROUP_CONCAT(CONCAT(g.type, '=', g.n) ORDER BY g.type SEPARATOR ', '))
          FROM (SELECT type, COUNT(*) AS n FROM notifications WHERE msg_key IS NULL GROUP BY type) g)
  FROM notifications
 WHERE msg_key IS NULL
HAVING COUNT(*) > 0;

DELETE FROM notifications WHERE msg_key IS NULL;
