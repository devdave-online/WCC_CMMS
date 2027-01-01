-- 0025_add_lite_2fa_columns.sql
--
-- lite_2fa.php and lite_2fa_setup.php shipped without their schema. login.php:159
-- redirects EVERY login to /lite_2fa.php when app_settings.mfa_enabled is truthy,
-- and _mgmt/admin_panel.php:334 exposes that as an admin checkbox. Because
-- lite_2fa.php:13 selects three columns that did not exist, ticking that checkbox
-- would have locked every user out of the application, including the admin who
-- ticked it. Found by the authenticated sweep, 2026-09-06.
--
-- Column shapes are taken from the code's own contract in
-- lite_2fa_setup.php:18 (UPDATE users SET lite_2fa_secret = ?, lite_2fa_last_ip = ?,
-- lite_2fa_last_time = NOW()).

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS lite_2fa_secret    VARCHAR(64) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS lite_2fa_last_time DATETIME    NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS lite_2fa_last_ip   VARCHAR(45) NULL DEFAULT NULL;
