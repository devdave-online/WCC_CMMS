<?php
/**
 * Convert existing plaintext secrets to the installation-keyed encrypted form (G57).
 *
 *   php migrations/0044_encrypt_lite_2fa_secret.php --dry
 *   php migrations/0044_encrypt_lite_2fa_secret.php --apply
 *
 * Runs AFTER 0044_encrypt_lite_2fa_secret.sql, which widens the two columns. Separate from the
 * .sql because encryption needs the application's key, and a migration ledger that runs raw SQL
 * cannot do it.
 *
 * SAFE TO RE-RUN. Every row is checked before it is touched: a value that already carries the v2
 * prefix is left alone, and a plaintext value is only written back once it has been decrypted
 * again and compared against what it came from. A row that cannot be read is REPORTED and skipped
 * rather than overwritten - a passcode this cannot understand is somebody's way into the plant,
 * and destroying it to tidy up a column would lock them out.
 *
 * WHY IT READS BACK. This database runs without STRICT_TRANS_TABLES, so a value too long for its
 * column is silently cut to fit and the UPDATE still reports success. That is exactly how every
 * passcode set before 2026-09-22 came to be stored half-finished while the page said "saved"
 * (migration 0043). The encrypted form is 235 characters at its longest against 145 plaintext, so
 * this migration moves the value into precisely the size range that caused that, and the only
 * honest check is to read each row back and decrypt it.
 */

require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
require_once __DIR__ . '/../inc/lite2fa.php';
require_once __DIR__ . '/../inc/appkey.php';
require_once __DIR__ . '/../inc/crypto.php';

$apply = in_array('--apply', $argv, true);
if (!$apply && !in_array('--dry', $argv, true)) {
    exit("usage: php migrations/0044_encrypt_lite_2fa_secret.php --dry | --apply\n");
}

$pdo = get_wcc_db_connection();
printf("installation key: %s\n", wcc_app_key_source());
printf("config directory: %s%s\n\n", (string)wcc_config_dir(false),
    wcc_config_dir_in_webroot() ? '  (INSIDE the webroot - see inc/appkey.php)' : '  (outside the webroot)');

/* ------------------------------------------------------------------ passcodes */

echo "users.lite_2fa_secret\n";
$rows = $pdo->query('SELECT user_id, username, lite_2fa_secret FROM users
                     WHERE lite_2fa_secret IS NOT NULL AND lite_2fa_secret <> \'\'')->fetchAll(PDO::FETCH_ASSOC);
printf("  %d row(s) hold a passcode\n", count($rows));

$already = $converted = $unreadable = $failed = 0;
$upd = $pdo->prepare('UPDATE users SET lite_2fa_secret = ? WHERE user_id = ?');
$read = $pdo->prepare('SELECT lite_2fa_secret FROM users WHERE user_id = ?');

foreach ($rows as $r) {
    $raw = (string)$r['lite_2fa_secret'];
    if (wcc_is_encrypted($raw)) { $already++; continue; }

    $secret = wcc_lite2fa_decode($raw);
    if ($secret === null) {
        printf("  SKIP  %-24s its stored value is not a readable passcode (%d bytes) - left untouched\n",
            $r['username'], strlen($raw));
        $unreadable++;
        continue;
    }

    $payload = wcc_lite2fa_encode_for_storage($secret);
    if (!$apply) {
        printf("  would convert %-24s %d -> %d chars\n", $r['username'], strlen($raw), strlen($payload));
        $converted++;
        continue;
    }

    $upd->execute([$payload, $r['user_id']]);

    /* read it back and decrypt it: the only check that catches a silent truncation */
    $read->execute([$r['user_id']]);
    $stored = (string)$read->fetchColumn();
    $roundTrip = wcc_lite2fa_decode($stored);

    if ($roundTrip !== $secret) {
        /* put the plaintext back rather than leave an unreadable passcode behind */
        $upd->execute([$raw, $r['user_id']]);
        printf("  FAIL  %-24s did not survive the write (%d sent, %d stored) - plaintext restored\n",
            $r['username'], strlen($payload), strlen($stored));
        $failed++;
        continue;
    }
    printf("  ok    %-24s %d -> %d chars, decrypts to the same passcode\n",
        $r['username'], strlen($raw), strlen($stored));
    $converted++;
}

/* ------------------------------------------------------------------ api keys */

echo "\nusers.api_key\n";
$keys = $pdo->query('SELECT user_id, username, api_key FROM users
                     WHERE api_key IS NOT NULL AND api_key <> \'\'')->fetchAll(PDO::FETCH_ASSOC);
printf("  %d row(s) hold an api key\n", count($keys));

$kAlready = $kConverted = $kUnreadable = 0;
$kUpd = $pdo->prepare('UPDATE users SET api_key = ? WHERE user_id = ?');
foreach ($keys as $r) {
    $raw = (string)$r['api_key'];
    if (wcc_is_encrypted($raw)) { $kAlready++; continue; }

    /* legacy CBC under the shipped literal - wcc_decrypt_api_key() still reads those */
    $plain = wcc_decrypt_api_key($raw);
    if (!is_string($plain) || $plain === '') {
        printf("  SKIP  %-24s cannot be decrypted with either key - left untouched\n", $r['username']);
        $kUnreadable++;
        continue;
    }
    if (!$apply) { printf("  would re-key %-24s\n", $r['username']); $kConverted++; continue; }

    $kUpd->execute([wcc_encrypt_api_key($plain), $r['user_id']]);
    $back = $pdo->prepare('SELECT api_key FROM users WHERE user_id = ?');
    $back->execute([$r['user_id']]);
    $ok = wcc_decrypt_api_key((string)$back->fetchColumn()) === $plain;
    if (!$ok) { $kUpd->execute([$raw, $r['user_id']]); printf("  FAIL  %-24s restored\n", $r['username']); }
    else { printf("  ok    %-24s re-keyed to the installation key\n", $r['username']); $kConverted++; }
}

printf("\npasscodes : %d already encrypted, %d %s, %d unreadable, %d failed\n",
    $already, $converted, $apply ? 'converted' : 'to convert', $unreadable, $failed);
printf("api keys  : %d already encrypted, %d %s, %d unreadable\n",
    $kAlready, $kConverted, $apply ? 're-keyed' : 'to re-key', $kUnreadable);

if (!$apply) { echo "\nDRY RUN - nothing was written. Re-run with --apply.\n"; }
exit($failed > 0 ? 1 : 0);
