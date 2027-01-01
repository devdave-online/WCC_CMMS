<?php
declare(strict_types=1);

/**
 * WCC CMMS — Database connection (single source of truth).
 *
 * Defaults are the standard XAMPP / LAN setup:
 *   host: this computer   database: workshop_db   user: root   password: (empty)
 *
 * Those defaults can be overridden by environment variables (WCC_DB_HOST/PORT/
 * NAME/USER/PASS) so the same code runs unchanged inside a Docker container, on a
 * managed host, or anywhere the database is not local. When none are set — which
 * is the case under plain XAMPP — behaviour is identical to the fixed credentials.
 *
 * No runtime credential UI — keep the kitchen free of nukes.
 */

final class WccDatabase
{
    /**
     * The SQL mode WCC was built and tested in, set on every connection (OP-91, David 2026-10-21). This XAMPP's my.ini
     * drops STRICT_TRANS_TABLES; a stock MariaDB or MySQL keeps it, and WCC used to take whatever the server had - so a
     * site with its own database server ran a mode nobody had tested. Pinning the mode makes every site behave as tested.
     * Making WCC strict-safe is a later item; _audit/verify_strict_mode.php already keeps the install files strict-safe.
     */
    public const SQL_MODE = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION';

    private static ?PDO $connection = null;

    /** The last attempt to connect failed. inc/error.php asks: a page that cannot reach the database must not build a menu from it. */
    public static bool $unreachable = false;

    /**
     * The connection settings, resolved once, for everything that talks to the database.
     *
     * Public because the PDO connection is not the only client. Backup, restore and the first-run
     * baseline dump shell out to mysqldump / mysql, and until 2026-09-27 they carried their own
     * copy of these values - hardcoded to workshop_db / root / localhost with no password. On a
     * site that set WCC_DB_NAME the pre-restore safety dump captured the WRONG database and the
     * restore then wrote into workshop_db; on a site with a password every backup failed. One
     * source, read by both, is the only way the two cannot disagree.
     *
     * @return array{host:string,port:string,name:string,user:string,pass:string}
     */
    public static function config(): array
    {
        // An empty password is valid, so only fall back when truly unset.
        $password = getenv('WCC_DB_PASS');
        return [
            /* On Windows the address, not the name: 'localhost' is tried as ::1 first, and a database that listens on 127.0.0.1
               only (the new stack, OP-77) then costs 2 seconds on every connection. Elsewhere 'localhost' means the local socket. */
            'host' => getenv('WCC_DB_HOST') ?: (PHP_OS_FAMILY === 'Windows' ? '127.0.0.1' : 'localhost'),
            'port' => getenv('WCC_DB_PORT') ?: '3306',
            'name' => getenv('WCC_DB_NAME') ?: 'workshop_db',
            'user' => getenv('WCC_DB_USER') ?: 'root',
            'pass' => $password === false ? '' : (string)$password,
        ];
    }

    public static function getConnection(): PDO
    {
        if (self::$connection === null) {
            $c = self::config();
            $host = $c['host']; $port = $c['port']; $dbname = $c['name'];
            $user = $c['user']; $password = $c['pass'];

            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

            /* Connection reuse is OPT-IN (G65). Measured 2026-09-24 with k6: the read paths are
               comfortable at 50 concurrent users (p95 41 ms, zero failures), and above that
               connections start failing with SQLSTATE[HY000] [2002] "Only one usage of each
               socket address" - 20,298 sockets in TIME_WAIT to port 3306. That is the Windows
               ephemeral port pool, not the database: max_connections is 151 and the peak in
               use was 56.

               The right fix for a Windows deployment is the OS setting (MaxUserPort 65534,
               TcpTimedWaitDelay 30) - see docs chapter 28. This flag is the code-side option,
               and it is off by default ON PURPOSE: a persistent PDO connection is handed to
               the next request carrying whatever session state the last one left - SET
               variables, temporary tables, an open transaction from a request that died. That
               needs testing against this application rather than a default nobody chose.
               Set WCC_DB_PERSISTENT=1 only with that testing done. */
            $persistent = getenv('WCC_DB_PERSISTENT');
            $persistent = ($persistent !== false && $persistent !== '' && $persistent !== '0');

            $options = [
                PDO::ATTR_PERSISTENT         => $persistent,
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            ];

            try {
                self::$connection = new PDO($dsn, $user, $password, $options);
                self::$connection->exec("SET SESSION sql_mode = '" . self::SQL_MODE . "'");
                self::$unreachable = false;
            } catch (PDOException $e) {
                self::$unreachable = true;
                error_log('[WCC DB] Connection failed: ' . $e->getMessage());
                throw new RuntimeException('Critical database connection failure. Check server logs.', 0, $e);
            }
        }

        return self::$connection;
    }
}

function get_wcc_db_connection(): PDO
{
    return WccDatabase::getConnection();
}

// Backward compatibility: many pages expect $pdo after require.
/* ...but a database that cannot be reached must not end the request HERE, at the include: the setup wizard catches
   that failure to say "cannot reach a database" and how to fix it, and never got the chance (2026-10-29). $pdo stays
   null; whoever needs the connection calls get_wcc_db_connection(), which throws as before. */
try {
    $pdo = get_wcc_db_connection();
} catch (RuntimeException $e) {
    $pdo = null;
}
