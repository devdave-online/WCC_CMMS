-- 0091 - The maintenance webhook is gone, bells only (OP-99 L, David 2026-11-04).
--
-- Nothing reads these two settings any more: 'webhook_url', the address ticket events were posted to, and
-- 'notify.plant_locale', the language those posts were written in. The webhooks on the Integrations pages of
-- Production Performance and Process Parameters are separate (module_webhooks) and never read either. A stored address
-- can carry a key, so the rows go rather than stay behind unread. A site that used the address finds it in the backup
-- the upgrade guide asks for.
--
-- Idempotent.

DELETE FROM app_settings WHERE setting_key IN ('webhook_url', 'notify.plant_locale');
