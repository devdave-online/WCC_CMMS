<?php
/**
 * First-run setup: the logic behind /install/.
 *
 * A fresh install has a schema and a seed but no account, so there is nobody to log in as and
 * nothing to click. Until 2026-09-19 the only way through that was a CLI command
 * (migrations/create_admin.php), which is exactly the step a site cannot do for itself.
 *
 * THE GATE, and it is the whole security model here: the wizard is available only while the
 * database has no active account holding `manage_users`. The moment one exists - which the
 * wizard's own third step creates - every endpoint in /install/ refuses. It is not a flag anyone
 * can flip back, not a file anyone must remember to delete: it is a question asked of the
 * database on every single request. `_audit/verify_install_wizard.php` proves both halves.
 *
 * The permission is resolved through wcc_get_permissions(), never `role_level >= 4`: role levels
 * are identifiers, not ranks, and a Storekeeper (6) administers nothing.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/i18n.php';   /* __() below - loaded here, not assumed */

/**
 * The routing toggle: app_settings `installed` (0 = run the wizard, 1 = run the application).
 * David's idea, 2026-09-19, and it is the right one - explicit beats inferred, and a site can
 * deliberately re-open setup. It decides ROUTING only. Everything the wizard WRITES is still
 * gated on wcc_install_needed(), so flipping this back to 0 on a live system shows the
 * "already set up" page rather than handing somebody a fresh administrator account.
 *
 * Three states, because an install that predates the toggle must not suddenly see a wizard:
 *   '1'      -> installed
 *   '0'      -> not installed
 *   no row   -> infer it: an existing administrator means this is a working install
 */
function wcc_install_flag(PDO $pdo): ?string
{
    try {
        $v = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'installed'")->fetchColumn();
    } catch (Throwable $e) {
        return null;   /* no app_settings table yet: nothing is installed */
    }
    if ($v === false || $v === null || trim((string)$v) === '') { return null; }
    return trim((string)$v) === '1' ? '1' : '0';
}

/** Does the application route to itself, or to the wizard? */
function wcc_install_completed(PDO $pdo): bool
{
    if (!wcc_install_schema_present($pdo)) { return false; }
    $flag = wcc_install_flag($pdo);
    if ($flag === '1') { return true; }
    if ($flag === '0') { return false; }
    return !wcc_install_admin_missing($pdo);   /* older install, no toggle row */
}

/**
 * The connection for the two pages anybody may open first (/ and login.php). On a new server the database does not exist yet: that is
 * setup, which creates it. A server that cannot be reached is not: people get the plain error page. Both used to be an empty page, because
 * the failure came before inc/error.php was loaded (2027-01-01).
 */
function wcc_entry_connection(): PDO
{
    require_once __DIR__ . '/error.php';
    try {
        return get_wcc_db_connection();
    } catch (RuntimeException $e) {
        $cause = $e->getPrevious();
        if ($cause instanceof PDOException && (int)($cause->errorInfo[1] ?? $cause->getCode()) === 1049) {   /* unknown database */
            header('Location: /install/');
            exit;
        }
        throw $e;   /* inc/error.php's handler */
    }
}

/** Record that setup is finished. Called once, when the first administrator exists. */
function wcc_install_mark_done(PDO $pdo): void
{
    try {
        $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'System\', ?, ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
            ->execute(['installed', '1']);
    } catch (Throwable $e) {
        error_log('install: could not set the installed flag: ' . $e->getMessage());
    }

    wcc_install_baseline_backup($pdo);
}

/**
 * The finished-setup backup, taken once, automatically (G57).
 *
 * David's requirement: "an initial finished setup backup is mandatory so users (admins) can
 * restore if anything happens." The moment worth capturing is this one - the schema is current,
 * the master data is seeded, exactly one administrator exists and nothing operational has
 * happened yet. Restoring it later puts a broken installation back to a known-good start without
 * anyone having remembered to take a backup first.
 *
 * TWO PLACES, NEVER ONE. The database goes in backups/, the copy of the installation key beside
 * .wcc_config (OP-100 B, David 2026-11-04: it sat in backups/, so every copy of that folder carried
 * it along), and the note written beside the dump says why: the key is what makes a stolen dump
 * useless, so a "complete" archive containing both hands back exactly what the key was added to
 * protect (G57).
 *
 * Failure here is logged and never fatal. An installation that comes up correctly but could not
 * write a backup is a problem to report, not a reason to refuse to finish setup.
 */
function wcc_install_baseline_backup(PDO $pdo): void
{
    try {
        $root = dirname(__DIR__);
        $dir  = $root . '/backups';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { return; }

        $stamp = date('Ymd_His');
        $sqlFile = $dir . '/wcc_install_baseline_' . $stamp . '.sql';
        if (glob($dir . '/wcc_install_baseline_*.sql')) { return; }   /* taken once, not per visit */

        /* The same dump path the admin backup uses (inc/dbadmin.php). This used to call
           C:/xampp/mysql/bin/mysqldump.exe by literal path, so on any install that was not at
           exactly that location the MANDATORY baseline was skipped with one line in the error
           log - and it passed the password as -p on the command line, readable in the process
           list. wcc_db_dump_to() finds the tool from the server's own basedir and hands the
           password over in the environment. */
        require_once __DIR__ . '/dbadmin.php';
        $db   = WccDatabase::config()['name'];
        $dump = wcc_db_dump_to($sqlFile);
        if (!$dump['ok']) {
            error_log('install: cannot take the baseline backup: ' . (string)$dump['error']);
            return;
        }
        if ($dump['bytes'] < 10000) {
            error_log('install: the baseline backup came out empty or tiny - not keeping it');
            @unlink($sqlFile);
            return;
        }

        /* The key, separately, and said out loud. It is minted lazily, on first use (inc/appkey.php), and nothing in
           setup encrypts anything - so on a fresh install it did not exist yet: nothing was copied beside this baseline,
           the finished page said "could not be created", and the key appeared later, silently, on the first passcode
           or API key, with nobody told to back it up (found on the first install from the package, 2026-10-15). Mint
           it here, while the person installing is reading about backing it up. */
        require_once __DIR__ . '/appkey.php';
        try {
            wcc_app_key();
        } catch (Throwable $e) {
            error_log('install: the installation key could not be created: ' . $e->getMessage());
        }
        $keyDir = wcc_config_dir(false);
        $keySrc = $keyDir !== null ? $keyDir . '/app_key.php' : null;
        $keyDst = wcc_install_key_copy_path($sqlFile);
        $keyCopied = ($keySrc !== null && $keyDst !== null && is_file($keySrc)) ? @copy($keySrc, $keyDst) : false;
        if ($keyCopied) { @chmod((string)$keyDst, 0600); }   /* the folder beside .wcc_config is not as closed as .wcc_config */

        file_put_contents($dir . '/wcc_install_baseline_' . $stamp . '_README.txt',
            "WCC - finished-setup baseline, taken automatically on " . date('Y-m-d H:i') . "\n"
            . str_repeat('=', 72) . "\n\n"
            . "WHAT THIS IS\n"
            . "  The database exactly as setup left it: current schema, seeded master data, one\n"
            . "  administrator, nothing operational. Restoring it returns a broken installation to a\n"
            . "  known-good start.\n\n"
            . "THE TWO FILES ARE DELIBERATELY APART - KEEP THEM APART\n"
            . "  " . basename($sqlFile) . "\n"
            . "      The database, in this folder. Visual passcodes and API keys inside it are ENCRYPTED.\n"
            . "  " . ($keyCopied ? (string)$keyDst : '(the key could not be copied - see below)') . "\n"
            . "      A copy of this installation's key, outside the web folder and outside this backups\n"
            . "      folder. It is what makes the dump above unreadable to anyone who only has the dump.\n\n"
            . "  Storing both in the same place undoes the protection entirely. Copy the key off the\n"
            . "  server, somewhere the database backups are not - a different machine, or a safe.\n\n"
            . "  Losing the key is not recoverable: every visual passcode has to be re-enrolled and\n"
            . "  every API key re-issued. The data itself is fine.\n\n"
            . "THE KEY ALSO LIVES AT\n"
            . "  " . ($keySrc ?? '(no configuration directory was available)') . "\n"
            . (($keyDir !== null && wcc_config_dir_in_webroot())
                ? "  NOTE: that is INSIDE the web folder, because the folder above it was not\n"
                . "  writable. It is denied by the web server, but outside would be safer.\n"
                : "")
            . "\nTO RESTORE\n"
            . "  mysql -u " . WccDatabase::config()['user'] . " -p " . $db . " < " . basename($sqlFile) . "\n"
            . "  then put the key file back at the path above.\n");

        error_log('install: baseline backup written to ' . $sqlFile
                . ($keyCopied ? ' (key copied separately)' : ' (KEY NOT COPIED)'));
    } catch (Throwable $e) {
        error_log('install: baseline backup failed: ' . $e->getMessage());
    }
}

/**
 * Where setup's copy of the install key goes: beside .wcc_config, outside the web folder and outside backups/ (OP-100 B,
 * David 2026-11-04). Inside .wcc_config when the folder above it cannot be written - someone made .wcc_config by hand, as
 * the guide allows. Null when .wcc_config itself is inside the web folder: no place is left, and the finished page then
 * names the key alone. Named after the baseline: <baseline>_KEY.php.
 */
function wcc_install_key_copy_path(string $baselineSql): ?string
{
    require_once __DIR__ . '/appkey.php';
    $dir = wcc_config_dir(false);
    if ($dir === null || wcc_config_dir_in_webroot()) { return null; }
    $name = basename((string)preg_replace('/\.sql$/', '_KEY.php', $baselineSql));
    $beside = dirname($dir) . '/' . $name;
    return (is_file($beside) || is_writable(dirname($dir))) ? $beside : $dir . '/' . $name;
}

/** Is this database still waiting to be set up? THE authority for anything the wizard writes. */
function wcc_install_needed(PDO $pdo): bool
{
    return wcc_install_admin_missing($pdo);
}

/** Does no active account hold manage_users? */
function wcc_install_admin_missing(PDO $pdo): bool
{
    require_once dirname(__DIR__) . '/rbac.php';
    try {
        $rows = $pdo->query('SELECT role_level, permissions_json, status FROM users')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        /* No users table yet: the schema has not been imported, so setup is certainly needed. */
        return true;
    }
    foreach ($rows as $u) {
        $status = strtolower(trim((string)($u['status'] ?? 'active')));
        if ($status !== '' && $status !== 'active') { continue; }
        $perms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
        if (!empty($perms['manage_users'])) { return false; }
    }
    return true;
}

/** Does this database have the application's tables? */
function wcc_install_schema_present(PDO $pdo): bool
{
    try {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables
                                WHERE table_schema = DATABASE()
                                  AND table_name IN ('users','equipment','active_tickets','role_definitions')")->fetchColumn();
        return $n === 4;
    } catch (Throwable $e) {
        return false;
    }
}

/** Are the configuration rows (role presets and the rest of seed.sql) in place? */
function wcc_install_seed_present(PDO $pdo): bool
{
    try {
        return (int)$pdo->query('SELECT COUNT(*) FROM role_definitions')->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** How far PHP's clock and the database's may be apart, in seconds: wcc_install_clock_skew(). */
const WCC_INSTALL_CLOCK_TOLERANCE = 60;

/**
 * The seconds between two wall-clock readings ('Y-m-d H:i:s'), or null when one cannot be read. Wall clocks, not timestamps:
 * UNIX_TIMESTAMP() would agree across a time-zone split, which is the fault this looks for. Both go through strtotime() in
 * PHP's zone, so an hour a clock change repeats reads the same on both sides.
 */
function wcc_install_clock_skew(string $phpNow, string $dbNow): ?int
{
    $a = strtotime($phpNow);
    $b = strtotime($dbNow);
    return ($a === false || $b === false) ? null : abs($a - $b);
}

/**
 * The folders the web server must be able to write: the package's empty folders, and _doc, which ships with only its
 * .htaccess. _audit/verify_install_wizard.php compares this with the package's list, which does not ship.
 *
 * @return list<string>
 */
function wcc_install_writable_dirs(): array
{
    return ['uploads', 'uploads/pcm_evidence', 'uploads/pcm_docs', 'uploads/checklists', 'uploads/invoices', 'uploads/companion_evidence',
            'uploads/ppcl', 'uploads/ppr', 'ppr-exports', 'ppr-exports/backups', 'backups', 'reports', '_doc'];
}

/**
 * What the environment looks like, as a list of checks the page renders.
 * Each entry: ['label', 'state' => ok|warn|fail, 'detail', 'fix'].
 */
function wcc_install_environment(PDO $pdo): array
{
    $root = dirname(__DIR__);
    $out  = [];
    $add  = static function (string $label, string $state, string $detail, string $fix = '') use (&$out): void {
        $out[] = ['label' => $label, 'state' => $state, 'detail' => $detail, 'fix' => $fix];
    };

    /* 8.1, not 8.0: the code uses the never return type, array_is_list() and first-class callables (2026-10-29) */
    $add('PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'fail',
        version_compare(PHP_VERSION, '8.1', '>=') ? __('install.env.php_ok') : __('install.env.php_old'),
        __('install.env.php_fix'));

    foreach (['pdo_mysql', 'json', 'mbstring', 'openssl', 'fileinfo', 'curl'] as $ext) {   /* openssl: passcodes and API keys; fileinfo: the type check of every upload */
        $has = extension_loaded($ext);
        $add(__('install.env.extension', ['name' => $ext]), $has ? 'ok' : ($ext === 'curl' ? 'warn' : 'fail'),
            __($has ? 'install.env.loaded' : 'install.env.not_loaded'),
            $ext === 'curl' ? __('install.env.curl_only') : __('install.env.enable_extension', ['name' => $ext]));
    }

    try {
        $server = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
        $add(__('install.env.db'), 'ok', __('install.env.db_ok', ['server' => $server]));
    } catch (Throwable $e) {
        $add(__('install.env.db'), 'fail', __('install.env.db_no'), __('install.env.db_fix'));
    }

    /* OP-100 E (David 2026-11-04): WCC stamps some times with PHP and some with the database and reads them across, so with
       the two an hour apart a report whose day ends on one clock lost what the other stamped. */
    try {
        $dbNow = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    } catch (Throwable $e) {
        $dbNow = '';
    }
    $phpNow = date('Y-m-d H:i:s');
    $skew = wcc_install_clock_skew($phpNow, $dbNow);
    $clocksOk = $skew !== null && $skew <= WCC_INSTALL_CLOCK_TOLERANCE;
    $add(__('install.env.clocks'), $skew === null ? 'warn' : ($clocksOk ? 'ok' : 'fail'),
        $skew === null ? __('install.env.clocks_unknown')
            : ($clocksOk ? __('install.env.clocks_ok') : __('install.env.clocks_differ', ['php' => $phpNow, 'db' => $dbNow])),
        __('install.env.clocks_fix'));

    $schema = wcc_install_schema_present($pdo);
    $add(__('install.env.schema'), $schema ? 'ok' : 'fail', __($schema ? 'install.env.schema_ok' : 'install.env.schema_no'),
        __('install.env.schema_fix'));
    $seed = $schema && wcc_install_seed_present($pdo);
    $add(__('install.env.seed'), $seed ? 'ok' : ($schema ? 'fail' : 'warn'),
        __($seed ? 'install.env.seed_ok' : 'install.env.seed_no'),
        __('install.env.seed_fix'));

    /* .htaccess must be honoured, or the security rules in this tree do nothing at all. The proof
       is a request for a file those rules deny, made against this very host. */
    $probe = wcc_install_probe_self('/schema.sql');
    if ($probe === 403) {
        $add(__('install.env.htaccess'), 'ok', __('install.env.htaccess_ok'));
    } elseif ($probe === null) {
        $add(__('install.env.htaccess'), 'warn', __('install.env.not_checked_here'), __('install.env.htaccess_check'));
    } else {
        $add(__('install.env.htaccess'), 'fail', __('install.env.htaccess_answered', ['code' => $probe]), __('install.env.htaccess_fix'));
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $add('HTTPS', $https ? 'ok' : 'warn', __($https ? 'install.env.https_ok' : 'install.env.https_no'), __('install.env.https_fix'));

    foreach (wcc_install_writable_dirs() as $rel) {
        $dir = $root . '/' . $rel;
        $ok  = is_dir($dir) && is_writable($dir);
        $add(__('install.env.writable', ['dir' => $rel]), $ok ? 'ok' : 'warn', __($ok ? 'install.env.writable_ok' : 'install.env.writable_no'),
            __('install.env.writable_fix'));
    }
    /* the install key's folder (inc/appkey.php): it exists, or the folder above the web folder can take it */
    require_once __DIR__ . '/appkey.php';
    $cfgOut = wcc_config_dir(false) !== null ? !wcc_config_dir_in_webroot() : is_writable(dirname($root));
    $add(__('install.env.writable', ['dir' => '.wcc_config']), $cfgOut ? 'ok' : 'warn', $cfgOut ? __('install.env.config_outside') : __('install.env.config_inside'), __('install.env.config_fix'));

    return $out;
}

/**
 * The security half of the environment step. Measured against this server right now, over HTTP
 * where that is the only honest way to ask - a rule you can read in a file is not a rule the
 * server is applying.
 *
 * @return array<int,array{label:string,state:string,detail:string,fix:string}>
 */
function wcc_install_security(PDO $pdo): array
{
    $out = [];
    $add = static function (string $label, string $state, string $detail, string $fix = '') use (&$out): void {
        $out[] = ['label' => $label, 'state' => $state, 'detail' => $detail, 'fix' => $fix];
    };

    /* --- files that must not be served ------------------------------------------------ */
    $denied = ['/schema.sql' => __('install.sec.what_schema'), '/seed.sql' => __('install.sec.what_seed')];
    foreach ($denied as $path => $what) {
        $code = wcc_install_probe_self($path);
        if ($code === null) {
            $add(__('install.sec.not_served', ['path' => $path]), 'warn', __('install.env.not_checked_here'),
                __('install.sec.check_browser', ['path' => $path]));
        } else {
            $refused = $code === 403 || $code === 404;
            $add(__('install.sec.not_served', ['path' => $path]), $refused ? 'ok' : 'fail',
                __($refused ? 'install.sec.http_refused' : 'install.sec.http_served', ['code' => $code]),
                __('install.sec.served_fix', ['what' => $what]));
        }
    }
    $listing = wcc_install_probe_self('/uploads/');
    $add(__('install.sec.listing'), $listing === null ? 'warn' : (($listing === 403 || $listing === 404) ? 'ok' : 'fail'),
        $listing === null ? __('install.sec.not_checked') : __('install.sec.uploads_answered', ['code' => $listing]),
        __('install.sec.listing_fix'));

    /* --- transport --------------------------------------------------------------------- */
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $add(__('install.sec.transit'), $https ? 'ok' : 'fail',
        __($https ? 'install.sec.page_https' : 'install.sec.page_http'),
        __('install.sec.transit_fix'));
    if ($https) {
        $params = session_get_cookie_params();
        $secure = !empty($params['secure']);
        $add(__('install.sec.cookie'), ($secure && !empty($params['httponly'])) ? 'ok' : 'warn',
            __($secure ? 'install.sec.cookie_secure' : 'install.sec.cookie_not_secure') . ', '
            . __(!empty($params['httponly']) ? 'install.sec.cookie_httponly' : 'install.sec.cookie_not_httponly'),
            __('install.sec.cookie_fix'));
    }

    /* --- the database account ----------------------------------------------------------- */
    try {
        $who = (string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn();
    } catch (Throwable $e) {
        $who = '';
    }
    $user = strtolower(trim(explode('@', $who)[0] ?? ''));
    $isRoot = ($user === 'root');
    $noPass = false;
    try {
        /* mysql.user is readable only by a privileged account - which is itself the point */
        $st = $pdo->prepare('SELECT COUNT(*) FROM mysql.user WHERE CONCAT(user, "@", host) = ? AND
                             (authentication_string = "" OR authentication_string IS NULL) AND
                             (password = "" OR password IS NULL)');
        $st->execute([$who]);
        $noPass = (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        $noPass = false;   /* cannot read mysql.user: usually a good sign, never a bad one */
    }
    $state = ($isRoot || $noPass) ? 'fail' : 'ok';
    $add(__('install.sec.db_account'), $state,
        ($who !== '' ? $who : __('install.sec.db_unknown'))
        . ($noPass ? ' - ' . __('install.sec.db_no_password') : '') . ($isRoot ? ' - ' . __('install.sec.db_superuser') : ''),
        __('install.sec.db_fix'));

    /* --- what the server tells strangers ------------------------------------------------ */
    $pma = wcc_install_probe_self('/phpmyadmin/');
    if ($pma !== null && $pma < 400) {
        $add(__('install.sec.pma'), 'fail', __('install.sec.pma_answered', ['code' => $pma]), __('install.sec.pma_fix'));
    } else {
        $add(__('install.sec.pma'), 'ok', $pma === null ? __('install.sec.pma_unreachable') : 'HTTP ' . $pma);
    }

    $disp = strtolower(trim((string)ini_get('display_errors')));
    $showing = ($disp === '1' || $disp === 'on');
    $add(__('install.sec.errors'), $showing ? 'fail' : 'ok',
        __($showing ? 'install.sec.errors_on' : 'install.sec.errors_off'),
        __('install.sec.errors_fix'));

    return $out;
}

/** A loopback request to this very site, used to prove .htaccess is in force. */
function wcc_install_probe_self(string $path): ?int
{
    /* The address the visitor used. In a container that name or port may exist outside only: there WCC_SELF_BASE_URL says how this
       server reaches itself, and is asked instead (OP-116). */
    require_once __DIR__ . '/self_request.php';
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base = getenv('WCC_SELF_BASE_URL') ? wcc_self_base() : $scheme . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return wcc_install_probe_url($base . $path);
}

/** The status one address answers with, or null when it does not answer. */
function wcc_install_probe_url(string $url): ?int
{
    if (!function_exists('curl_init')) { return null; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_NOBODY => true,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($ok === false || $code === 0) ? null : $code;
}

/**
 * Import a bundled .sql file. Only ever called while setup is needed, and only for the two files
 * the package ships - never a path from a request.
 *
 * @return array{ok:bool, statements:int, error:?string}
 */
function wcc_install_import(PDO $pdo, string $which): array
{
    $files = ['schema' => 'schema.sql', 'seed' => 'seed.sql'];
    if (!isset($files[$which])) { return ['ok' => false, 'statements' => 0, 'error' => __('install.err.unknown_file')]; }
    $path = dirname(__DIR__) . '/' . $files[$which];
    if (!is_file($path)) { return ['ok' => false, 'statements' => 0, 'error' => __('install.err.not_in_package', ['file' => $files[$which]])]; }

    /* seed.sql fills tables schema.sql creates, so the order is not optional. Say that, rather
       than letting MySQL answer with "Table 'role_definitions' doesn't exist", which tells an
       operator nothing about what to do next. */
    if ($which === 'seed' && !wcc_install_schema_present($pdo)) {
        return ['ok' => false, 'statements' => 0,
                'error' => __('install.err.import_order')];
    }

    require_once __DIR__ . '/sql_split.php';   /* wcc_split_sql_statements() - NOT migrate.php, which is CLI only */
    $sql = (string)file_get_contents($path);
    $statements = function_exists('wcc_split_sql_statements') ? wcc_split_sql_statements($sql) : array_filter(array_map('trim', explode(";\n", $sql)));
    $done = 0;
    try {
        /* A mysqldump carries its own preamble inside /*!40014 ... *​/ versioned comments, which the
           splitter drops along with every other comment - so the settings they exist to apply have
           to be set here. Without FOREIGN_KEY_CHECKS=0 the very first CREATE TABLE fails with
           errno 150, because a dump lists tables alphabetically, not parents-first (seen in the
           browser, 2026-09-19). They are restored in the finally block whatever happens. */
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'");
        foreach ($statements as $stmt) {
            $stmt = trim((string)$stmt);
            if ($stmt === '' || str_starts_with($stmt, '--')) { continue; }
            $current = $stmt;
            $pdo->exec($stmt);
            $done++;
        }
    } catch (Throwable $e) {
        /* Name the statement that failed. "SQLSTATE[42S02]" alone tells an operator nothing about
           which line of a 73-statement file to look at. */
        $where = isset($current) ? ' | ' . __('install.err.failing_statement', ['sql' => substr(preg_replace('/\s+/', ' ', (string)$current), 0, 120)]) : '';
        return ['ok' => false, 'statements' => $done, 'error' => $e->getMessage() . $where];
    } finally {
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable $e) { /* nothing left to do */ }
    }
    return ['ok' => true, 'statements' => $done, 'error' => null];
}

/**
 * Create the first administrator. Refuses once one exists - the same question the gate asks.
 *
 * @return array{ok:bool, error:?string, user_id:?string}
 */
function wcc_install_create_admin(PDO $pdo, string $username, string $password, string $fullName = ''): array
{
    if (!wcc_install_needed($pdo)) {
        return ['ok' => false, 'error' => __('install.err.has_admin'), 'user_id' => null];
    }
    /* Step 2 can be skipped, so this can be reached before the tables exist - and asking `users`
       for a username then threw an uncaught PDOException straight out as a white page (2026-09-19).
       An empty database is a normal state here, not an exception. */
    if (!wcc_install_schema_present($pdo)) {
        return ['ok' => false, 'user_id' => null,
                'error' => __('install.err.no_tables_account')];
    }
    if (!wcc_install_seed_present($pdo)) {
        return ['ok' => false, 'user_id' => null,
                'error' => __('install.err.no_presets')];
    }
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        return ['ok' => false, 'error' => __('install.err.username'), 'user_id' => null];
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => __('install.err.password_short'), 'user_id' => null];
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    $st->execute([$username]);
    if ((int)$st->fetchColumn() > 0) {
        return ['ok' => false, 'error' => __('install.err.username_taken'), 'user_id' => null];
    }

    try {
    $cols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    $row = [
        'username'      => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role_level'    => 4,
        'full_name'     => $fullName !== '' ? $fullName : $username,
    ];
    if (in_array('status', $cols, true))     { $row['status'] = 'active'; }
    if (in_array('created_at', $cols, true)) { $row['created_at'] = date('Y-m-d H:i:s'); }
    $names = array_keys($row);
    $pdo->prepare('INSERT INTO users (`' . implode('`, `', $names) . '`) VALUES ('
        . implode(', ', array_fill(0, count($names), '?')) . ')')->execute(array_values($row));
    $id = (string)$pdo->lastInsertId();

    try {
        $pdo->prepare("INSERT INTO audit_log (module, event_id, actor_ref, username, display_name,
                            action, entity_type, entity_id, entity_label, summary)
                       VALUES ('cmms', ?, ?, ?, ?, 'create', 'user', ?, ?, ?)")
            ->execute(['inst_' . bin2hex(random_bytes(6)), $id, $username, $row['full_name'], $id, $username,
                       'First-run setup created the administrator account "' . $username . '"']);
    } catch (Throwable $e) {
        error_log('install: audit row failed: ' . $e->getMessage());
    }

    /* setup is complete the moment an administrator exists: flip the routing toggle so the
       application serves itself from here on (David, 2026-09-19) */
    wcc_install_mark_done($pdo);

    } catch (Throwable $e) {
        error_log('install: creating the first administrator failed: ' . $e->getMessage());
        return ['ok' => false, 'user_id' => null,
                'error' => __('install.err.account_failed', ['detail' => $e->getMessage()])];
    }

    return ['ok' => true, 'error' => null, 'user_id' => $id];
}

/** Store the site name and create the first workshop / line. Allowed only while setup is needed. */
function wcc_install_site(PDO $pdo, string $siteName, string $workshop, string $location, string $line): array
{
    $siteName = trim($siteName);
    $workshop = trim($workshop);
    $created  = ['workshop' => null, 'line' => null, 'error' => null];

    if (!wcc_install_schema_present($pdo)) {
        $created['error'] = __('install.err.no_tables');
        return $created;
    }
    try {

    if ($siteName !== '') {
        wcc_site_name_save($pdo, $siteName);
    }
    if ($workshop !== '') {
        $pdo->prepare('INSERT INTO workshops (name, location, status, display_order) VALUES (?,?,?,?)')
            ->execute([mb_substr($workshop, 0, 100), mb_substr(trim($location), 0, 120), 'active', 1]);
        $created['workshop'] = (int)$pdo->lastInsertId();

        if (trim($line) !== '') {
            $pdo->prepare('INSERT INTO production_lines (workshop_id, name) VALUES (?, ?)')
                ->execute([$created['workshop'], mb_substr(trim($line), 0, 100)]);
            $created['line'] = (int)$pdo->lastInsertId();
        }
    }
    } catch (Throwable $e) {
        error_log('install: saving the site failed: ' . $e->getMessage());
        $created['error'] = __('install.err.not_saved', ['detail' => $e->getMessage()]);
    }
    return $created;
}

/**
 * Step 5: how this plant works - the ticket workflow, and whether sign-in asks for a picture
 * passcode.
 *
 * Both are ordinary settings that the Admin panel can change afterwards; asking here only saves
 * a new site the trip. The ticket workflow is validated by inc/ticket_workflow.php, which owns
 * what a workflow is, so the wizard and the Admin panel cannot disagree about it.
 *
 * NOTE, and it is not a small one: the three lite2fa settings written here are stored but NOT
 * yet enforced. Findings G52, G53 and G54 (2026-09-22) record that $_SESSION['2fa_verified'] is
 * never read by auth.php, that the passcode can be re-enrolled without proving the old one, and
 * that the re-prompt rules the Admin panel describes are not implemented anywhere. David's call
 * was to log those and ship the wizard choice now. The step's wording therefore describes what
 * the feature IS and promises nothing about when it will ask.
 *
 * @return array{ok:bool, mode:int, error:?string}
 */
function wcc_install_workflow(PDO $pdo, array $in): array
{
    $out = ['ok' => false, 'mode' => 3, 'error' => null];

    if (!wcc_install_schema_present($pdo)) {
        $out['error'] = __('install.err.no_tables');
        return $out;
    }

    require_once __DIR__ . '/ticket_workflow.php';

    try {
        $mode = wcc_ticket_mode_valid($in['ticket_workflow_mode'] ?? null);
        if ($mode === null) {
            $out['error'] = __('install.err.choose_workflow');
            return $out;
        }
        wcc_ticket_mode_set($pdo, $mode);
        $out['mode'] = $mode;

        $set = $pdo->prepare("INSERT INTO app_settings (category, setting_key, setting_value)
                              VALUES ('Security', ?, ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        $mfaOn = !empty($in['mfa_enabled']) ? '1' : '0';
        $set->execute(['mfa_enabled', $mfaOn]);

        /* Only meaningful when it is on, but stored either way so turning it on later in the
           Admin panel finds the site's answers already there rather than the shipped defaults. */
        $hoursRaw = trim((string)($in['mfa_shift_hours'] ?? '10'));
        $hours    = (ctype_digit($hoursRaw) && (int)$hoursRaw >= 1 && (int)$hoursRaw <= 72)
                  ? (int)$hoursRaw : 10;
        $set->execute(['mfa_shift_hours',        (string)$hours]);
        $set->execute(['mfa_reprompt_on_new_ip', !empty($in['mfa_reprompt_on_new_ip']) ? '1' : '0']);
        $set->execute(['mfa_reprompt_on_lockout', !empty($in['mfa_reprompt_on_lockout']) ? '1' : '0']);

        $out['ok'] = true;
    } catch (Throwable $e) {
        error_log('install: saving the workflow failed: ' . $e->getMessage());
        $out['error'] = __('install.err.not_saved', ['detail' => $e->getMessage()]);
    }
    return $out;
}

/** The site's display name, on purchase-request documents and in the setup wizard. Falls back to the product name. */
function wcc_site_name(PDO $pdo): string
{
    try {
        $v = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'site_name'")->fetchColumn();
    } catch (Throwable $e) {
        $v = false;
    }
    $v = is_string($v) ? trim($v) : '';
    return $v !== '' ? $v : 'Workshop Control Center';
}

/**
 * Store the site's name (OP-100 F, David 2026-11-04: also on System Settings, for everyone who manages settings). The wizard
 * and that page both come here, so they cannot differ on what a name is. Empty = back to the product name. Audited; false
 * when nothing changed.
 */
function wcc_site_name_save(PDO $pdo, string $name): bool
{
    $name = mb_substr(trim($name), 0, 120);
    $before = wcc_site_name($pdo);
    if ($name === $before) { return false; }
    $pdo->prepare('INSERT INTO app_settings (category, setting_key, setting_value) VALUES (\'System\', ?, ?)
                   ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute(['site_name', $name]);
    require_once __DIR__ . '/audit.php';
    wcc_audit_log('settings.update', 'setting', 'site_name', ['value' => $before], ['value' => $name], 'Site name');
    return true;
}

/* ==========================================================================================
   Equipment and tooling import (wizard steps 5 and 6)
   ========================================================================================== */

/**
 * The columns a site may fill in, per kind. Deliberately a SUBSET of the table: no primary keys,
 * no foreign keys to rows that do not exist yet, nothing the application computes for itself.
 * Each entry: column => [required, hint shown in the template's example row].
 */
function wcc_install_import_columns(string $kind): array
{
    if ($kind === 'toolings') {
        return [
            'tooling_code'     => [true,  'TL-DIE-001'],
            'tooling_name'     => [true,  'Blanking die 120mm'],
            'category'         => [false, 'Die'],
            'tooling_type'     => [false, 'Progressive'],
            'barcode'          => [false, ''],
            'asset_tag'        => [false, ''],
            'oem_brand'        => [false, 'Schuler'],
            'oem_model'        => [false, 'PD-120'],
            'serial_number'    => [false, 'SN-00421'],
            'status'           => [false, 'Available'],
            'condition_rating' => [false, 'Good'],
            'location'         => [false, 'Hall A - rack 3'],
        ];
    }
    return [
        'equip_name'       => [true,  'CNC lathe 01'],
        'asset_uuid'       => [false, ''],
        'category'         => [false, 'Machining'],
        'equipment_type'   => [false, 'CNC lathe'],
        'criticality'      => [false, 'B'],
        'oem_brand'        => [false, 'Mazak'],
        'oem_model'        => [false, 'QTN-200'],
        'oem_serial'       => [false, 'SN-11234'],
        'plant_name'       => [false, 'Plant 2'],
        'building_nr'      => [false, '4'],
        'workshop_name'    => [false, 'Hall A - Machining'],
        'line_name'        => [false, 'Line A1'],
        'is_active'        => [false, '1'],
        'lifecycle_years'  => [false, '10'],
        'date_of_purchase' => [false, '2024-03-15'],
    ];
}

/** Enum-ish columns, checked before the write: this database has no STRICT mode, so an invalid
    value would be silently blanked rather than refused. */
function wcc_install_import_enums(string $kind): array
{
    if ($kind === 'toolings') {
        return [
            'status'           => ['Available', 'In Use', 'Maintenance', 'Calibration Due', 'Retired'],
            'condition_rating' => ['New', 'Good', 'Fair', 'Poor'],
        ];
    }
    return ['criticality' => ['A', 'B', 'C']];
}

/** The template a site downloads: header row, one example row, and nothing else. */
function wcc_install_template_csv(string $kind): string
{
    $cols = wcc_install_import_columns($kind);
    $out = fopen('php://temp', 'r+');
    /* Excel on a Windows machine reads UTF-8 correctly only with the BOM */
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_keys($cols), ',', '"', '');
    fputcsv($out, array_map(static fn($c) => $c[1], $cols), ',', '"', '');
    rewind($out);
    $csv = (string)stream_get_contents($out);
    fclose($out);
    return $csv;
}

/** The same template as a real Excel workbook, with a bold header row. */
function wcc_install_template_xlsx(string $kind): string
{
    require_once __DIR__ . '/xlsx.php';
    $cols = wcc_install_import_columns($kind);
    $rows = [
        array_keys($cols),
        array_map(static fn($c) => $c[1], $cols),
    ];
    return wcc_xlsx_write($rows, $kind === 'toolings' ? 'Toolings' : 'Equipment');
}

/**
 * Read an uploaded sheet into [header, rows], whatever format it arrived in.
 *
 * @return array{ok:bool, header:array<int,string>, rows:array<int,array<int,string>>, error:?string}
 */
function wcc_install_read_sheet(string $tmpFile, string $originalName): array
{
    $fail = static fn(string $msg) => ['ok' => false, 'header' => [], 'rows' => [], 'error' => $msg];
    $ext  = strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION));

    if (!is_file($tmpFile))                       { return $fail(__('install.imp.no_file')); }
    if (filesize($tmpFile) > 8 * 1024 * 1024)     { return $fail(__('install.imp.too_large')); }

    $head = (string)file_get_contents($tmpFile, false, null, 0, 512);
    $isZip = str_starts_with($head, "PK\x03\x04");

    if ($ext === 'xls' && !$isZip) {
        return $fail(__('install.imp.old_xls'));
    }
    if ($ext === 'xlsx' || $ext === 'xlsm' || $isZip) {
        require_once __DIR__ . '/xlsx.php';
        $r = wcc_xlsx_read($tmpFile);
        if (!$r['ok']) { return $fail((string)$r['error']); }
        $rows = $r['rows'];
        $header = array_shift($rows) ?? [];
        return ['ok' => true, 'header' => array_map('strval', $header), 'rows' => $rows, 'error' => null];
    }
    if ($ext !== 'csv' && $ext !== 'txt') {
        return $fail(__('install.imp.wrong_type'));
    }
    /* a spreadsheet is text - anything that looks like code is not one (the rule DTMS learned
       the hard way, finding G40) */
    if (stripos($head, '<?php') !== false || stripos($head, '<script') !== false) {
        return $fail(__('install.imp.not_sheet'));
    }

    $fh = fopen($tmpFile, 'r');
    if (!$fh) { return $fail(__('install.imp.cannot_open')); }
    $header = fgetcsv($fh, null, ',', '"', '');
    if (!is_array($header)) { fclose($fh); return $fail(__('install.imp.empty')); }
    $rows = [];
    while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
        if ($row === [null]) { continue; }
        $rows[] = array_map(static fn($v) => trim((string)$v), $row);
    }
    fclose($fh);
    return ['ok' => true, 'header' => array_map('strval', $header), 'rows' => $rows, 'error' => null];
}

/**
 * Read an uploaded CSV and insert it. Only ever called while setup is open.
 *
 * @return array{ok:bool, inserted:int, skipped:int, errors:array<int,string>, unknown:array<int,string>}
 */
function wcc_install_import_csv(PDO $pdo, string $kind, string $tmpFile, string $originalName): array
{
    $res = ['ok' => false, 'inserted' => 0, 'skipped' => 0, 'errors' => [], 'unknown' => []];
    $table = $kind === 'toolings' ? 'toolings' : 'equipment';
    $cols  = wcc_install_import_columns($kind);
    $enums = wcc_install_import_enums($kind);

    $sheet = wcc_install_read_sheet($tmpFile, $originalName);
    if (!$sheet['ok']) { $res['errors'][] = (string)$sheet['error']; return $res; }

    /* strip the BOM Excel writes into CSV, and normalise */
    $header = array_map(static fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $sheet['header']);

    $known = array_keys($cols);
    $map = [];
    foreach ($header as $i => $name) {
        if ($name === '') { continue; }
        if (in_array($name, $known, true)) { $map[$i] = $name; }
        else { $res['unknown'][] = $name; }
    }
    $required = array_keys(array_filter($cols, static fn($c) => $c[0]));
    $missing = array_diff($required, array_values($map));
    if ($missing) {
        $res['errors'][] = __('install.imp.no_column', ['columns' => implode(', ', $missing)]);
        return $res;
    }

    $line = 1;
    $rows = [];
    $seenCodes = [];
    $dupSt = $pdo->prepare('SELECT tooling_name, deleted_at FROM toolings WHERE tooling_code = ? LIMIT 1');
    foreach ($sheet['rows'] as $row) {
        $line++;
        if (!is_array($row) || $row === []) { continue; }
        $data = [];
        foreach ($map as $i => $name) {
            $data[$name] = isset($row[$i]) ? trim((string)$row[$i]) : '';
        }
        if (implode('', $data) === '') { continue; }          /* a blank line in the sheet */

        $bad = null;
        foreach ($required as $req) {
            if (($data[$req] ?? '') === '') { $bad = "row {$line}: {$req} is empty"; break; }
        }
        foreach ($enums as $col => $allowed) {
            $v = $data[$col] ?? '';
            if ($bad === null && $v !== '' && !in_array($v, $allowed, true)) {
                $bad = __('install.imp.bad_value', ['row' => $line, 'column' => $col, 'allowed' => implode(', ', $allowed), 'value' => $v]);
            }
        }
        if ($bad !== null) {
            $res['skipped']++;
            if (count($res['errors']) < 8) { $res['errors'][] = $bad; }
            continue;
        }
        /* DR-07 A15: a tooling code already in the sheet or in the database names the row and what has it - it used to
           roll the whole import back with the database's own text */
        if ($kind === 'toolings') {
            $codeKey = mb_strtolower((string)$data['tooling_code']);
            if (isset($seenCodes[$codeKey])) {
                $res['skipped']++;
                if (count($res['errors']) < 8) { $res['errors'][] = __('install.imp.code_repeated', ['row' => $line, 'code' => $data['tooling_code'], 'first' => $seenCodes[$codeKey]]); }
                continue;
            }
            $dupSt->execute([$data['tooling_code']]);
            $taken = $dupSt->fetch(PDO::FETCH_ASSOC);
            if ($taken) {
                $res['skipped']++;
                if (count($res['errors']) < 8) {
                    $res['errors'][] = __($taken['deleted_at'] !== null ? 'install.imp.code_used_retired' : 'install.imp.code_used',
                        ['row' => $line, 'code' => $data['tooling_code'], 'name' => $taken['tooling_name']]);
                }
                continue;
            }
            $seenCodes[$codeKey] = $line;
        }
        /* empty optional cells become NULL rather than '' - an empty string in a date column is
           another silent blank */
        foreach ($data as $k => $v) { if ($v === '') { $data[$k] = null; } }
        $rows[] = $data;
    }

    if (!$rows) {
        if (!$res['errors']) { $res['errors'][] = __('install.imp.no_rows'); }
        return $res;
    }

    /* a cell left empty, or a column the sheet does not have, takes the column's own default - it used to be written as
       NULL, and a tooling's status or condition (NOT NULL, default Available / Good) then rolled the whole import back.
       One statement per set of filled columns. */
    $stmts = [];
    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            /* OP-109: the sheet's categories become the list, spelled as the list has them */
            if ($table === 'equipment' && ($r['category'] ?? null) !== null) {
                require_once __DIR__ . '/equipment_categories.php';
                $r['category'] = wcc_eqcat_import($pdo, (string)$r['category']);
            }
            $filled = array_keys(array_filter($r, static fn($v) => $v !== null));
            $key = implode(',', $filled);
            $stmts[$key] ??= $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', $filled) . '`) VALUES ('
                . implode(', ', array_fill(0, count($filled), '?')) . ')');
            $stmts[$key]->execute(array_map(static fn($n) => $r[$n], $filled));
            if ($table === 'equipment') {
                require_once __DIR__ . '/equipment_status.php';
                wcc_equipment_status_note($pdo, (int)$pdo->lastInsertId(), 'import');   /* OP-98 A */
            }
            $res['inserted']++;
        }
        $pdo->commit();
        $res['ok'] = true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        $res['inserted'] = 0;
        $res['errors'][] = __('install.imp.nothing_imported', ['detail' => $e->getMessage()]);
    }
    return $res;
}

/** How many rows are already in the two tables, for the wizard to show. */
function wcc_install_counts(PDO $pdo): array
{
    $out = [];
    foreach (['equipment', 'toolings'] as $t) {
        try {
            $out[$t] = (int)$pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
        } catch (Throwable $e) {
            $out[$t] = 0;
        }
    }
    return $out;
}

/** How many tables this database holds - one of the facts the hand-over reads out. */
function wcc_install_table_count(PDO $pdo): int
{
    try {
        return (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables
                                  WHERE table_schema = DATABASE()')->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Migration ledger state, read-only: applied files versus what is in migrations/ - the .sql files and their data
    steps (<name>.php beside <name>.sql), counted as migrations/migrate.php counts them. */
function wcc_install_migration_state(PDO $pdo): array
{
    $files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
    $names = array_map('basename', $files);
    foreach ($files as $f) {
        if (is_file(substr($f, 0, -4) . '.php')) { $names[] = basename(substr($f, 0, -4) . '.php'); }
    }
    sort($names);
    $applied = [];
    try {
        $applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $e) {
        $applied = [];
    }
    $applied = array_values(array_intersect(array_map('strval', $applied), $names));
    $pending = array_values(array_diff($names, $applied));
    return ['files' => count($names), 'applied' => count($applied), 'pending' => $pending];
}
