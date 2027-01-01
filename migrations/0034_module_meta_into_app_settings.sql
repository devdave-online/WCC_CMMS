-- 0034 - E10: ppr_meta and ppcl_s_meta fold into app_settings.
--
-- Two one-row tables holding eleven values between them, each with its own shape and its own
-- accessors, next to an app_settings table that already stores every other setting in the
-- product. Consolidated on David's decision, 2026-09-16.
--
-- Keys are prefixed with the module because app_settings is UNIQUE on setting_key alone:
-- "theme" from one module would otherwise overwrite "theme" from the other. `category` is the
-- Admin Panel's grouping label, not part of the key.
--
-- The values are carried over rather than reset - the PPR retention window and the PPCL record
-- sequence are live settings, and record_seq in particular must not go backwards: it names
-- production records kept for 15 years.

INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPR', 'ppr.webhook_url', COALESCE(webhook_url, '') FROM ppr_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPR', 'ppr.base_public_url', COALESCE(base_public_url, '') FROM ppr_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPR', 'ppr.retention_days', CAST(COALESCE(retention_days, 730) AS CHAR) FROM ppr_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPR', 'ppr.target_band_pct', CAST(COALESCE(target_band_pct, 5) AS CHAR) FROM ppr_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPR', 'ppr.max_log_hours', CAST(COALESCE(max_log_hours, 8) AS CHAR) FROM ppr_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPCL', 'ppcl.app_user', COALESCE(app_user, 'Operator') FROM ppcl_s_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPCL', 'ppcl.theme', COALESCE(theme, 'light') FROM ppcl_s_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPCL', 'ppcl.record_seq', CAST(COALESCE(record_seq, 0) AS CHAR) FROM ppcl_s_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = GREATEST(CAST(setting_value AS SIGNED), CAST(VALUES(setting_value) AS SIGNED));
INSERT INTO app_settings (category, setting_key, setting_value)
SELECT 'PPCL', 'ppcl.retention_years', CAST(COALESCE(retention_years, 15) AS CHAR) FROM ppcl_s_meta WHERE id = 1
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);

DROP TABLE IF EXISTS ppr_meta;
DROP TABLE IF EXISTS ppcl_s_meta;
