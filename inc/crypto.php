<?php
declare(strict_types=1);

/**
 * WCC CMMS — Cryptographic Helpers
 * Provides symmetric encryption for API keys, allowing them to be
 * securely stored in the database but decrypted for the Admin UI.
 */

/* THE KEY IS PER-INSTALLATION AND LIVES OUTSIDE THE DATABASE (G57).
 *
 * This used to be:
 *   define('WCC_APP_KEY', getenv('WCC_APP_KEY') ?: 'vErY_S3cr3t_F4llb4ck_K3y_For_WCC_2026!');
 *
 * That fallback is a literal in the source, and the source ships in the release package -
 * so on every install that did not set the environment variable, users.api_key was encrypted
 * with a constant anyone who downloaded WCC could read. inc/appkey.php mints a random key
 * per installation instead and stores it outside the document root.
 *
 * The literal is still named below for ONE purpose: reading values that were encrypted with
 * it before this change, so existing API keys keep working. It is never used to encrypt. */
require_once __DIR__ . '/appkey.php';

const WCC_LEGACY_APP_KEY = 'vErY_S3cr3t_F4llb4ck_K3y_For_WCC_2026!';

/**
 * Encrypts an API key with the INSTALLATION's key (G57).
 *
 * Writes the v2 AES-256-GCM payload from inc/appkey.php. It used to write AES-256-CBC keyed off a
 * literal that ships in the release package, which made the encryption decorative on every
 * install that did not set an environment variable.
 */
function wcc_encrypt_api_key(string $plain_text): ?string {
    if ($plain_text === '') return null;
    try {
        return wcc_encrypt_value($plain_text);
    } catch (Throwable $e) {
        error_log('[WCC crypto] cannot encrypt without an installation key: ' . $e->getMessage());
        return null;      /* refuse rather than store something weakly encrypted */
    }
}

/**
 * Decrypts an API key, new format or old.
 *
 * TWO formats on purpose. A v2 payload is the installation-keyed GCM one. Anything else is a
 * legacy CBC payload written with the shipped literal, and it is still read so that keys issued
 * before 2026-09-24 keep working - an integration that stops authenticating on deploy is an
 * outage, and the key is not made any weaker by being readable here than it already was by
 * anybody holding the package. Legacy values are re-encrypted when they are next written; see
 * migrations/0044_encrypt_lite_2fa_secret.php, which converts them in place.
 */
function wcc_decrypt_api_key(string $encrypted_payload): ?string {
    if ($encrypted_payload === '') return null;

    if (wcc_is_encrypted($encrypted_payload)) {
        try {
            return wcc_decrypt_value($encrypted_payload);
        } catch (Throwable $e) {
            error_log('[WCC crypto] cannot decrypt: ' . $e->getMessage());
            return null;
        }
    }

    /* ---- legacy: AES-256-CBC under the shipped literal ---- */
    $method = 'aes-256-cbc';
    $key = hash('sha256', WCC_LEGACY_APP_KEY, true);

    $decoded = base64_decode($encrypted_payload);
    if ($decoded === false) return null;

    $iv_length = openssl_cipher_iv_length($method);
    if (strlen($decoded) < $iv_length) return null;

    $iv = substr($decoded, 0, $iv_length);
    $encrypted = substr($decoded, $iv_length);
    
    $decrypted = openssl_decrypt($encrypted, $method, $key, 0, $iv);
    return $decrypted !== false ? $decrypted : null;
}

/**
 * Issue a new API key for one account: "WCC-<user id>-<32 hex>", stored ENCRYPTED with the installation
 * key, returned in plain text exactly once. Replaces any key the account had. Audited without the key.
 *
 * One function for every place a key is issued - the People page, Agent Access and REST v1. REST's
 * POST /api-keys had its own: it stored 64 raw hex characters UNENCRYPTED, in a shape api_authenticate()
 * cannot match, so it destroyed the account's working key and wrote a secret into the database in clear
 * (2026-10-12). Who may issue a key for whom stays with each caller.
 *
 * @return string|null  the key, or null when the account does not exist or encryption is unavailable
 */
function wcc_issue_api_key(PDO $pdo, int $userId): ?string
{
    if ($userId <= 0) { return null; }
    $chk = $pdo->prepare('SELECT username FROM users WHERE user_id = ?');
    $chk->execute([$userId]);
    $username = $chk->fetchColumn();
    if ($username === false) { return null; }

    $plain = 'WCC-' . $userId . '-' . bin2hex(random_bytes(16));
    $enc = wcc_encrypt_api_key($plain);
    if ($enc === null) { return null; }      /* never store a key we could not encrypt */
    $pdo->prepare('UPDATE users SET api_key = ? WHERE user_id = ?')->execute([$enc, $userId]);

    require_once __DIR__ . '/audit.php';
    wcc_audit_log('user.api_key_issued', 'user', (string)$userId, null, ['username' => (string)$username],
        'A new API key was issued; any previous key stopped working');
    return $plain;
}

/**
 * Revoke an account's API key, audited like issuing one. The People page and Agent Access both revoke through this;
 * until 2026-10-20 each cleared the column itself and neither left a record (DR-07). $onlyRoleLevel limits it to
 * one role (Agent Access revokes agents only). Returns whether a key was there to revoke.
 */
function wcc_revoke_api_key(PDO $pdo, int $userId, ?int $onlyRoleLevel = null): bool
{
    if ($userId <= 0) { return false; }
    $sql = 'SELECT username FROM users WHERE user_id = ? AND api_key IS NOT NULL' . ($onlyRoleLevel !== null ? ' AND role_level = ?' : '');
    $chk = $pdo->prepare($sql);
    $chk->execute($onlyRoleLevel !== null ? [$userId, $onlyRoleLevel] : [$userId]);
    $username = $chk->fetchColumn();
    if ($username === false) { return false; }
    $pdo->prepare('UPDATE users SET api_key = NULL WHERE user_id = ?')->execute([$userId]);
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('user.api_key_revoked', 'user', (string)$userId, ['username' => (string)$username], null,
        'The API key was revoked; it stopped working');
    return true;
}
