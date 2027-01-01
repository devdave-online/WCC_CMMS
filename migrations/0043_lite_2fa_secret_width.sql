-- 0043 - lite_2fa_secret was half the size of what the code writes, so every passcode was
-- silently truncated and nobody could ever log in with one.
--
-- Reported by David, 2026-09-22, after setting a passcode through the wizard: "after setting the
-- visual passcode when logging in the KEYS required are not in the list". He suspected a mangled
-- obfuscation algorithm. There is no obfuscation - the secret is stored as plain JSON.
--
-- What actually happened:
--
--   lite_2fa_setup.php writes json_encode of three {icon,color} pairs. The shortest real secret
--   is 105 characters; the longest the 40-icon pool can produce is 145. The column, added by
--   migration 0025, is VARCHAR(64). MariaDB here runs without STRICT_TRANS_TABLES, so the value
--   was CUT to 64 bytes without an error and the page reported success:
--
--     [{"icon":"flame","color":"#ef4444"},{"icon":"circle-key","color"
--
--   json_decode() of that returns null. lite_2fa.php builds its nine-symbol challenge by first
--   adding the three correct symbols - `foreach ($secret as $s)` - which over null adds nothing.
--   The grid is then six random decoys and none of the answers. Unanswerable by construction.
--
-- 0025's docblock says the column shapes were "taken from the code's own contract in
-- lite_2fa_setup.php:18". That line is the UPDATE statement: it shows WHAT is written, not how
-- long it is. The size was a guess, and no test had ever written a secret to find out.
--
-- 255 rather than 145: the pool can grow, and the next person to add a few icons should not
-- silently break every passcode in the plant. The write path now checks the length before it
-- writes and refuses rather than letting the database shorten it (lite_2fa_setup.php), and the
-- challenge refuses to render an unanswerable grid (lite_2fa.php) - because widening the column
-- does nothing for secrets that were already truncated.

ALTER TABLE `users`
    MODIFY COLUMN `lite_2fa_secret` VARCHAR(255) NULL DEFAULT NULL
        COMMENT 'JSON: three {icon,color} pairs. 105-145 chars in practice (0043)';

-- A truncated secret cannot be repaired - the icons that were cut off are gone - so the accounts
-- holding one are returned to "no passcode set" and enrol again next time they sign in. Detected
-- by shape, not by length: anything that does not decode to three pairs is unusable regardless of
-- how it got that way.
UPDATE `users`
   SET `lite_2fa_secret` = NULL,
       `lite_2fa_last_time` = NULL,
       `lite_2fa_last_ip` = NULL
 WHERE `lite_2fa_secret` IS NOT NULL
   AND (NOT JSON_VALID(`lite_2fa_secret`) OR JSON_LENGTH(`lite_2fa_secret`) <> 3);
