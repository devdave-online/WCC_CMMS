-- 0031 - Remove the Skills & Proficiencies feature, and the settings of the deleted scheduler.
--
-- Skills were declared out of scope (David, 2026-09-15). Both tables were empty; the UI, the
-- API, the expiry job and the proficiency ladder are removed in the same change. The two
-- settings rows belonged to the automatic-backup SCHEDULE, which no longer exists (G7):
-- snapshot retention (auto_backup_keep) and last-run bookkeeping stay.

DROP TABLE IF EXISTS user_skills;
DROP TABLE IF EXISTS skill_automation_config;

DELETE FROM app_settings WHERE setting_key IN ('auto_backup_enabled', 'auto_backup_interval_hours');
