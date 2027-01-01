<?php
/**
 * The per-installation secret key, and where it lives (G57).
 *
 * WHAT WAS WRONG. inc/crypto.php read WCC_APP_KEY from the environment and fell back to a literal
 * written in the source:
 *
 *     define('WCC_APP_KEY', getenv('WCC_APP_KEY') ?: 'vErY_S3cr3t_F4llb4ck_K3y_For_WCC_2026!');
 *
 * That source ships inside the release package, and no plain XAMPP install sets the environment
 * variable - so on a typical install the "secret key" was known to anyone who downloaded WCC, and
 * users.api_key was encrypted with a published constant.
 *
 * ENCRYPT, DO NOT HASH - AND WHY THAT CHANGED. The first recommendation for the visual passcode
 * was a keyed HASH (HMAC + per-user salt), because hashing is what you do to a secret you only
 * need to compare. David then chose, correctly, that the challenge shows each of the three answers
 * IN THE COLOUR IT WAS ENROLLED IN, so the passcode is recognised rather than recalled. That
 * requires the server to know the colours at challenge time, which a hash cannot give back. The
 * two decisions are incompatible, and the colour one is the better product: so the passcode is
 * ENCRYPTED at rest with this key instead.
 *
 * That still answers the exposure that is real. The threat is a stolen SQL dump - there are 56 in
 * backups/ - and a dump encrypted with a key that is not in the database, not in the dump and not
 * in the package is useless on its own. What it does not defend against is somebody who already
 * has the server, and at that point they can add an account anyway.
 *
 * WHERE THE KEY LIVES, in order of preference:
 *   1. $WCC_APP_KEY in the environment - an explicit deployment choice, always wins.
 *   2. <parent of the webroot>/.wcc_config/app_key.php - OUTSIDE the document root, so it cannot
 *      be served whatever happens to .htaccess, it survives replacing the application folder on
 *      upgrade, and it is not swept into a release package or a backup of the webroot.
 *   3. <webroot>/.wcc_config/app_key.php - only if (2) is not writable. Covered by the dot-path
 *      deny at .htaccess:26, which was verified by request rather than by reading the rule; but it
 *      depends on that rule staying correct, which is why it is second choice.
 *
 * The file is PHP returning a string, not JSON or text: if it is ever served it executes and
 * outputs nothing, instead of printing the key.
 */

if (!function_exists('wcc_config_dir')) {

/** The chosen configuration directory, created if it does not exist. Null if none is usable. */
function wcc_config_dir(bool $create = true): ?string
{
    static $resolved = null;
    if ($resolved !== null) { return $resolved === '' ? null : $resolved; }

    $env = getenv('WCC_CONFIG_DIR');
    $webroot = str_replace(chr(92), '/', dirname(__DIR__));
    $candidates = [];
    if (is_string($env) && $env !== '') { $candidates[] = rtrim(str_replace(chr(92), '/', $env), '/'); }
    $candidates[] = dirname($webroot) . '/.wcc_config';     /* preferred: outside the webroot */
    $candidates[] = $webroot . '/.wcc_config';              /* fallback */

    foreach ($candidates as $dir) {
        if (is_dir($dir) && is_writable($dir)) { return $resolved = $dir; }
        if (!$create) { continue; }
        $parent = dirname($dir);
        if (!is_dir($parent) || !is_writable($parent)) { continue; }
        if (@mkdir($dir, 0700, true) || is_dir($dir)) {
            /* Belt and braces for the in-webroot fallback: a local deny as well as the global
               dot-path rule, so the directory does not rely on one line of a file somebody else
               maintains. Harmless where it is not served. */
            @file_put_contents($dir . '/.htaccess',
                "# WCC: this directory holds per-installation secrets. Never serve it.\n"
                . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
            return $resolved = $dir;
        }
    }

    /* Remember a failure only when this call was allowed to create: a look-up that may not create (the setup wizard's
       report) must not stop a later call in the same request that may - that would make wcc_app_key() fail. */
    if ($create) { $resolved = ''; }
    return null;
}

/** Is the configuration directory inside the document root? Reported, not assumed. */
function wcc_config_dir_in_webroot(): bool
{
    $dir = wcc_config_dir(false);
    if ($dir === null) { return false; }
    $webroot = str_replace(chr(92), '/', dirname(__DIR__));
    return strpos($dir, $webroot) === 0;
}

/**
 * The installation's key, 64 hex characters. Generated once, on first use, and persisted.
 *
 * Never returns the old shipped literal. A caller that cannot get a key gets an exception rather
 * than a default, because silently encrypting with a published constant is the defect being fixed.
 *
 * @throws RuntimeException when no key exists and none can be written
 */
function wcc_app_key(): string
{
    static $key = null;
    if ($key !== null) { return $key; }

    $env = getenv('WCC_APP_KEY');
    if (is_string($env) && strlen($env) >= 32 && $env !== 'vErY_S3cr3t_F4llb4ck_K3y_For_WCC_2026!') {
        return $key = $env;
    }

    $dir = wcc_config_dir();
    if ($dir === null) {
        throw new RuntimeException(
            'No writable configuration directory for the installation key. Set WCC_CONFIG_DIR '
            . 'or make the folder above the document root writable.');
    }

    $file = $dir . '/app_key.php';
    if (is_file($file)) {
        /** @var mixed $loaded */
        $loaded = @include $file;
        if (is_string($loaded) && strlen($loaded) >= 32) { return $key = $loaded; }
        error_log('[WCC appkey] ' . $file . ' exists but holds no usable key');
    }

    /* First use on this installation: mint one. 32 bytes from the CSPRNG, hex-encoded. */
    $fresh = bin2hex(random_bytes(32));
    $php = "<?php\n"
         . "/* Per-installation secret for WCC. Generated " . date('c') . ".\n"
         . " * DO NOT COMMIT, DO NOT COPY BETWEEN INSTALLATIONS, DO NOT PUT IT IN A BACKUP THAT\n"
         . " * ALSO CONTAINS THE DATABASE - that combination is what this key exists to prevent.\n"
         . " * Losing it makes every encrypted value unreadable: visual passcodes have to be\n"
         . " * re-enrolled and API keys re-issued. Back it up SEPARATELY. */\n"
         . 'return ' . var_export($fresh, true) . ";\n";

    if (@file_put_contents($file, $php, LOCK_EX) === false) {
        throw new RuntimeException('Could not write the installation key to ' . $file);
    }
    @chmod($file, 0600);
    error_log('[WCC appkey] generated a new installation key at ' . $file);
    return $key = $fresh;
}

/** Where the key came from, for the wizard and the verifier to report honestly. */
function wcc_app_key_source(): string
{
    $env = getenv('WCC_APP_KEY');
    if (is_string($env) && strlen($env) >= 32 && $env !== 'vErY_S3cr3t_F4llb4ck_K3y_For_WCC_2026!') {
        return 'environment';
    }
    $dir = wcc_config_dir(false);
    if ($dir !== null && is_file($dir . '/app_key.php')) {
        return wcc_config_dir_in_webroot() ? 'file (inside the webroot)' : 'file (outside the webroot)';
    }
    return 'not yet created';
}

/**
 * Authenticated encryption for values that must be readable again - the visual passcode, an API
 * key shown once in the admin UI.
 *
 * AES-256-GCM rather than the CBC in inc/crypto.php: GCM detects tampering, and a passcode that
 * can be altered in the database without detection is worth less than one that cannot. The
 * payload is versioned so a later change of cipher does not have to guess what it is reading.
 */
function wcc_encrypt_value(string $plain): string
{
    if ($plain === '') { return ''; }
    $key = hash('sha256', wcc_app_key(), true);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) { throw new RuntimeException('encryption failed'); }
    return 'v2.' . base64_encode($iv . $tag . $ct);
}

/** Null means "this is not something we wrote, or it has been tampered with". */
function wcc_decrypt_value(string $payload): ?string
{
    if (strncmp($payload, 'v2.', 3) !== 0) { return null; }
    $raw = base64_decode(substr($payload, 3), true);
    if ($raw === false || strlen($raw) < 29) { return null; }
    $key = hash('sha256', wcc_app_key(), true);
    $iv  = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ct  = substr($raw, 28);
    $out = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $out === false ? null : $out;
}

/** Is this value one of ours, as opposed to legacy plaintext? */
function wcc_is_encrypted(string $value): bool
{
    return strncmp($value, 'v2.', 3) === 0;
}

}
