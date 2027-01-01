-- 0056 - Drop PPR's webhook setting: nothing reads it and PPR sends nothing.
--
-- api/ppr/config.php ignores a 'webhookUrl' an older client still sends.
--
-- The CMMS's own generic webhook setting (app_settings 'webhook_url', inc/notifications.php) is a different
-- thing and stays: it posts plain JSON to an address a site configures, and ships empty.
--
-- Idempotent.

DELETE FROM app_settings WHERE setting_key = 'ppr.webhook_url';
