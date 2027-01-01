-- 0044 - the visual passcode is encrypted at rest with the installation's own key (G57).
--
-- WHAT WAS WRONG. users.lite_2fa_secret held the passcode as plain JSON:
--
--   [{"icon":"anchor","color":"#ef4444"},{"icon":"feather","color":"#10b981"},...]
--
-- There are 56 full SQL dumps in backups/, so a dump was a list of everybody's passcode. And the
-- key that protected everything else - inc/crypto.php's WCC_APP_KEY - fell back to a literal
-- written in the source, which ships inside the release package; on any install that did not set
-- the environment variable, that "secret" was known to anyone who downloaded WCC.
--
-- ENCRYPT, NOT HASH, AND WHY. The first plan was a keyed HASH (HMAC plus a per-user salt),
-- because hashing is what you do to a secret you only ever compare. That plan predates David's
-- decision that the challenge shows each of the three answers IN THE COLOUR IT WAS ENROLLED IN,
-- so the passcode is recognised rather than recalled. Rendering that rail requires the server to
-- know the colours, which a hash cannot give back. The two are incompatible and the colour
-- decision is the better product, so the secret is encrypted with a key held OUTSIDE the
-- database instead: a stolen dump on its own is useless, which is the exposure that is real.
--
-- Encryption happens in PHP, not here: see migrations/0044_encrypt_lite_2fa_secret.php, which
-- reads each plaintext row and writes back a v2. payload. This file only widens the column,
-- because the payload is larger than the plaintext and that has already caused one lockout.
--
-- THE WIDTH, COUNTED RATHER THAN GUESSED. Longest plaintext the 40-icon pool can produce: 145
-- characters. AES-256-GCM with a 12-byte IV and a 16-byte tag, base64-encoded, plus the "v2."
-- prefix: 235. The column was VARCHAR(255) after migration 0043 - it would have FIT, with twenty
-- characters to spare, and twenty characters of headroom on a value whose length depends on icon
-- names and a cipher is precisely how 0043's defect happened. 512 removes the question.

ALTER TABLE `users`
    MODIFY COLUMN `lite_2fa_secret` VARCHAR(512) NULL DEFAULT NULL
    COMMENT 'AES-256-GCM, v2. prefix, key in .wcc_config - see inc/appkey.php';

-- Same reasoning for the API key: it is encrypted with the same installation key now, and the
-- old CBC payload from the shipped literal is shorter than the new GCM one.
ALTER TABLE `users`
    MODIFY COLUMN `api_key` VARCHAR(512) NULL DEFAULT NULL
    COMMENT 'AES-256-GCM, v2. prefix; legacy CBC payloads are still readable - see inc/crypto.php';
