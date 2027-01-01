-- 0057 - Paired devices: how the companion app signs in when the picture passcode (MFA) is switched on.
--
-- The companion app used HTTP Basic - a password on every request. A password is one factor, so since
-- 2026-10-12 Basic is refused while the passcode is on, which left the app no way in on such a site.
-- David, 2026-10-13: device pairing. The person signs in on the web (password AND passcode), opens My
-- Profile and pairs the phone by QR code. The phone keeps a personal device token and presents it on every
-- request; it never sends a password again. Because the pairing itself required the full sign-in, a request
-- carrying a valid token counts as having answered the second factor.
--
-- The token ("WCD-<device_id>-<48 hex>") is shown ONCE, in the QR code and as text; only its SHA-256 is
-- stored, so a database read does not hand out working tokens (unlike the API key, which the admin can
-- reveal again and is therefore encrypted, not hashed). Each device is listed with when it was paired and
-- last used, and is revoked - never deleted - by its owner, by an administrator, or when the account's
-- password is reset. Timestamps are on the DB clock. A device goes with its account (ON DELETE CASCADE).

CREATE TABLE IF NOT EXISTS user_devices (
    device_id      INT          NOT NULL AUTO_INCREMENT,
    user_id        INT          NOT NULL,
    label          VARCHAR(80)  NOT NULL,
    token_hash     CHAR(64)     NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at   DATETIME     NULL,
    last_ip        VARCHAR(45)  NULL,
    revoked_at     DATETIME     NULL,
    revoked_by     INT          NULL,
    revoke_reason  VARCHAR(120) NULL,
    PRIMARY KEY (device_id),
    KEY idx_user_devices_user (user_id),
    CONSTRAINT fk_user_devices_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT chk_user_devices_hash CHECK (token_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
