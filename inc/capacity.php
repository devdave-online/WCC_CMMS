<?php

require_once __DIR__ . '/i18n.php';   /* __() / __e() below - loaded here, not assumed */
/**
 * What this box has to be told before it can carry a given number of people.
 *
 * WHY THIS EXISTS. The first load test said the read paths were comfortable at 50 concurrent
 * users (p95 41 ms) and fell over somewhere above that, and the cause looked like the Windows
 * ephemeral port pool - 20,298 sockets in TIME_WAIT to port 3306. That was real but it was the
 * SECOND limit. The first one is `ThreadsPerChild 25` in conf/extra/httpd-mpm.conf: Apache on
 * Windows runs ONE child process with that many worker threads, so the server serves 25 requests
 * at a time and queues everything else. Fifty users only passed because each page takes 41 ms, so
 * twenty-five threads absorbed them. Nothing in the application can raise that.
 *
 * WHAT "CONCURRENT USERS" MEANS HERE, because the two numbers are very different. 500 people
 * signed in are not 500 requests in flight: people read a page, then click. The share actually
 * requesting at any instant is what the server has to size for, and for an internal tool where
 * people work in the UI rather than hammering it, 15% is a realistic planning figure and a
 * conservative one. 500 users therefore means ~75 simultaneous requests.
 *
 * THREADS ARE COUNTED IN PEOPLE, NOT IN REQUESTS. Until 2027-01-01 the plan asked for 128 threads for those 75 requests. The
 * load test with 500 people arriving within half a minute turned people away with 150 and with 256: Apache on Windows gives a
 * thread to every open CONNECTION, and browsers hold several open between two clicks, some of them never used. What carried
 * all 500, every page real and 95 of 100 within 0.12 s: one thread per person, and silent connections closed after 5 s. Without
 * the second, the silent ones took all 512. At 512 threads Apache reserves about 3 GB of memory.
 *
 * NOTHING HERE WRITES A SETTING. Every one of them needs elevation (the registry, Apache's
 * config, MariaDB's config) and an Apache restart, and a web request that could rewrite the
 * server's own configuration would be a far worse problem than the one it solved. So this
 * measures, computes, and hands back a script for a human to run once.
 */

/* At file scope, not inside the function_exists guard below: PHP does not allow `const` in a
   conditional block, and it is a parse error rather than a runtime one - the whole file fails to
   load, which on this application means the friendly error page and no clue why. */
/** Planning assumption: what share of signed-in people have a request in flight at any instant. */
if (!defined('WCC_CAPACITY_ACTIVE_SHARE')) { define('WCC_CAPACITY_ACTIVE_SHARE', 0.15); }

/** mpm_winnt cannot exceed this many threads in its single child process. */
if (!defined('WCC_CAPACITY_THREAD_LIMIT')) { define('WCC_CAPACITY_THREAD_LIMIT', 1920); }

/** How long a connection may say nothing before Apache closes it. */
if (!defined('WCC_CAPACITY_SILENT_SECONDS')) { define('WCC_CAPACITY_SILENT_SECONDS', 5); }

if (!function_exists('wcc_capacity_plan')) {

/**
 * Where this server's Apache MPM config, MariaDB config and httpd binary actually are.
 *
 * These were literal paths of a XAMPP on drive C, in the reader AND in the
 * generated script, so on any install that was not at exactly that path the plan said "unknown"
 * for Apache and the script warned "not found" and changed nothing - after the administrator had
 * elevated a shell to run it. Resolved instead, in order:
 *   - WCC_APACHE_ROOT / WCC_MYSQL_INI, for a site that knows better;
 *   - the XAMPP folder this PHP belongs to (php.ini's parent's parent), and the one the web root
 *     sits in - on XAMPP both are the install folder wherever it was put;
 *   - MariaDB's own @@basedir, which is where the server that is actually running lives.
 * Any that cannot be found come back null, and the caller says so rather than guessing.
 *
 * @return array{mpm:?string,conf:?string,myini:?string,httpd:?string}
 */
function wcc_capacity_paths(?PDO $pdo = null): array
{
    static $cache = null;
    if ($cache !== null) { return $cache; }

    $norm = static fn(string $p): string => rtrim(str_replace('\\', '/', $p), '/');

    $apacheRoots = [];
    $env = getenv('WCC_APACHE_ROOT');
    if (is_string($env) && $env !== '') { $apacheRoots[] = $norm($env); }
    $ini = php_ini_loaded_file();
    if (is_string($ini)) { $apacheRoots[] = $norm(dirname($ini, 2)) . '/apache'; }   /* php_ini_loaded_file(): a path or false */
    $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($docRoot !== '') { $apacheRoots[] = $norm(dirname($docRoot)) . '/apache'; }
    $apacheRoots[] = $norm(dirname(__DIR__, 2)) . '/apache';      /* <xampp>/htdocs/inc -> <xampp> */

    $mpm = $httpd = null;
    foreach (array_unique($apacheRoots) as $r) {
        if ($mpm === null && is_file($r . '/conf/extra/httpd-mpm.conf')) { $mpm = $r . '/conf/extra/httpd-mpm.conf'; }
        if ($httpd === null && is_file($r . '/bin/httpd.exe')) { $httpd = $r . '/bin/httpd.exe'; }
    }

    $myini = null;
    $env = getenv('WCC_MYSQL_INI');
    if (is_string($env) && $env !== '' && is_file($env)) { $myini = $norm($env); }
    if ($myini === null) {
        $base = '';
        try {
            $conn = $pdo ?? (function_exists('get_wcc_db_connection') ? get_wcc_db_connection() : null);
            if ($conn instanceof PDO) { $base = (string)$conn->query('SELECT @@basedir')->fetchColumn(); }
        } catch (Throwable $e) { $base = ''; }
        if ($base !== '') {
            foreach (['/bin/my.ini', '/my.ini', '/data/my.ini', '/my.cnf'] as $c) {
                if (is_file($norm($base) . $c)) { $myini = $norm($base) . $c; break; }
            }
        }
    }

    $conf = $mpm !== null && is_file(dirname($mpm, 2) . '/httpd.conf') ? dirname($mpm, 2) . '/httpd.conf' : null;
    $cache = ['mpm' => $mpm, 'conf' => $conf, 'myini' => $myini, 'httpd' => $httpd];
    return $cache;
}

/**
 * Read a directive out of an Apache MPM config, from the block that is actually in effect.
 *
 * THE BLOCK MATTERS AND THIS GOT IT WRONG ONCE. httpd-mpm.conf declares ThreadsPerChild inside
 * several <IfModule> blocks - prefork, worker, event, netware, winnt - and only one of them is
 * the running MPM. A plain grep of the file returns the first one it meets, which on this box is
 * `ThreadsPerChild 25` in the mpm_worker block; the value Apache is actually using is the 150 in
 * mpm_winnt. Reading the wrong block produced a confident report that the server was six times
 * smaller than it is. Scoped to the named module, so the answer is right for the right reason.
 *
 * Returns null when the file or the block cannot be read, so the caller says "unknown" rather
 * than printing a default that is not what the server is running.
 */
function wcc_capacity_apache_directive(string $name, string $module = 'mpm_winnt_module', ?string $file = null): ?int
{
    $file = $file ?? wcc_capacity_paths()['mpm'];
    if ($file === null) { return null; }
    $src = @file_get_contents($file);
    if ($src === false) { return null; }

    /* the module's own block, non-greedy so a later block cannot be swallowed into it */
    if (!preg_match('/<IfModule\s+' . preg_quote($module, '/') . '\s*>(.*?)<\/IfModule>/is', $src, $block)) {
        return null;
    }

    $found = null;
    foreach (preg_split('/\R/', $block[1]) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') { continue; }
        if (preg_match('/^' . preg_quote($name, '/') . '\s+(\d+)\s*$/i', $line, $m)) {
            $found = (int)$m[1];     /* last uncommented one in the block, as Apache reads it */
        }
    }
    return $found;
}

/**
 * After how many seconds Apache closes a connection that says nothing (RequestReadTimeout header=N), or null when it does not:
 * without mod_reqtimeout such a connection holds its thread for the whole Timeout. httpd.conf is read with the files it includes
 * from conf/, in Apache's order: the last value counts.
 */
function wcc_capacity_silent_seconds(?string $conf): ?int
{
    $src = $conf === null ? false : @file_get_contents($conf);
    if ($src === false) { return null; }
    $root = dirname((string)$conf, 2);
    $src = preg_replace_callback('/^[ \t]*Include(?:Optional)?[ \t]+"?(conf\/[\w.\/-]+)"?[ \t]*\r?$/mi',
        static fn(array $m): string => (string)@file_get_contents($root . '/' . $m[1]), $src) ?? $src;
    if (!preg_match('/^[ \t]*LoadModule[ \t]+reqtimeout_module\b/mi', $src)) { return null; }
    return preg_match_all('/^[ \t]*RequestReadTimeout\b.*?\bheader=(\d+)/mi', $src, $m) ? (int)end($m[1]) : null;
}

/** A MariaDB server variable, or null when it cannot be read. */
function wcc_capacity_mysql_var(PDO $pdo, string $name): ?int
{
    /* NOT a prepared statement. This connection runs with ATTR_EMULATE_PREPARES = false, and
       MySQL does not accept a placeholder in SHOW VARIABLES LIKE ? - the call throws and the
       variable is reported as "not set", which reads as "you need to change this" about a
       setting that was already correct. The name is restricted to an identifier charset instead,
       which is the whole of the injection surface here. */
    if (!preg_match('/^[a-z0-9_]+$/i', $name)) { return null; }
    try {
        $row = $pdo->query("SHOW VARIABLES LIKE '" . $name . "'")->fetch(PDO::FETCH_ASSOC);
        return $row ? (int)$row['Value'] : null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Whether the plan means anything here: it reads Windows' Apache settings and registry, and its script is PowerShell. On Linux
 * (the Docker image, OP-116) it called four settings wrong that do not exist there, so both pages leave the section out.
 */
function wcc_capacity_applies(): bool
{
    return PHP_OS_FAMILY === 'Windows';
}

/**
 * A Windows TCP parameter, or null when it is not set.
 *
 * Absent is the normal case and it MATTERS: Windows then uses its built-in default (16,384
 * usable ephemeral ports and a 240-second TIME_WAIT), which is exactly the configuration that
 * ran out. "Not set" is therefore reported as a value to change, not as unknown.
 */
function wcc_capacity_tcp_param(string $name): ?int
{
    if (!wcc_capacity_applies()) { return null; }
    $out = @shell_exec('reg query "HKLM\SYSTEM\CurrentControlSet\Services\Tcpip\Parameters" /v '
        . escapeshellarg($name) . ' 2>NUL');
    if (!is_string($out) || !preg_match('/REG_DWORD\s+0x([0-9a-f]+)/i', $out, $m)) { return null; }
    return (int)hexdec($m[1]);
}

/**
 * The plan for a target number of signed-in people.
 *
 * @return array{target:int,peak:int,items:array<int,array{key:string,label:string,now:mixed,
 *               want:int,ok:bool,why:string,where:string}>}
 */
function wcc_capacity_plan(int $targetUsers, ?PDO $pdo = null): array
{
    $targetUsers = max(1, min(5000, $targetUsers));
    $peak = (int)max(10, ceil($targetUsers * WCC_CAPACITY_ACTIVE_SHARE));

    /* Apache: one thread per person, rounded up (see the file header). Capped at the mpm_winnt
       ThreadLimit, because a value above it does not start. */
    $wantThreads = (int)min(WCC_CAPACITY_THREAD_LIMIT, ceil($targetUsers / 64) * 64);

    /* MariaDB: a thread that finds no free connection shows an error page instead of waiting, so the limit lies above the
       threads, with room for the CLI tools, the companion app and whoever is in phpMyAdmin. Only connections in use cost
       memory; the load test used 54 at most. */
    $wantMysql = (int)max(151, $wantThreads + 50);

    /* Ports: each request that is not reusing a connection burns one, and it stays in TIME_WAIT
       afterwards. peak x TIME_WAIT seconds is the pool it needs; the two settings together give
       roughly 48,000 usable ports recycled every 30 seconds. */
    $paths      = wcc_capacity_paths($pdo);
    $nowThreads = wcc_capacity_apache_directive('ThreadsPerChild', 'mpm_winnt_module', $paths['mpm']);
    $nowIdle    = wcc_capacity_silent_seconds($paths['conf']);
    $nowMysql   = $pdo instanceof PDO ? wcc_capacity_mysql_var($pdo, 'max_connections') : null;
    $nowPorts   = wcc_capacity_tcp_param('MaxUserPort');
    $nowWait    = wcc_capacity_tcp_param('TcpTimedWaitDelay');

    $items = [
        [
            'key' => 'ThreadsPerChild', 'label' => __('capacity.threads'),
            'now' => $nowThreads, 'want' => $wantThreads,
            'ok' => $nowThreads !== null && $nowThreads >= $wantThreads,
            'why' => __('capacity.threads_why'),
            'where' => $paths['mpm'] ?? __('capacity.mpm_not_found'),
        ],
        [
            'key' => 'RequestReadTimeout', 'label' => __('capacity.silent'),
            'now' => $nowIdle, 'want' => WCC_CAPACITY_SILENT_SECONDS,
            'ok' => $nowIdle !== null && $nowIdle > 0 && $nowIdle <= WCC_CAPACITY_SILENT_SECONDS,
            'why' => __('capacity.silent_why'),
            'where' => $paths['conf'] ?? 'httpd.conf',
        ],
        [
            'key' => 'max_connections', 'label' => __('capacity.connections'),
            'now' => $nowMysql, 'want' => $wantMysql,
            'ok' => $nowMysql !== null && $nowMysql >= $wantMysql,
            'why' => __('capacity.connections_why'),
            'where' => isset($paths['myini']) ? __('capacity.myini_where', ['path' => $paths['myini']]) : __('capacity.myini_not_found'),
        ],
        [
            'key' => 'MaxUserPort', 'label' => __('capacity.ports'),
            'now' => $nowPorts, 'want' => 65534,
            'ok' => $nowPorts !== null && $nowPorts >= 65534,
            'why' => __('capacity.ports_why'),
            'where' => __('capacity.registry', ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\Tcpip\\Parameters']),
        ],
        [
            'key' => 'TcpTimedWaitDelay', 'label' => __('capacity.time_wait'),
            'now' => $nowWait, 'want' => 30,
            'ok' => $nowWait !== null && $nowWait <= 30 && $nowWait > 0,
            'why' => __('capacity.time_wait_why'),
            'where' => __('capacity.registry', ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\Tcpip\\Parameters']),
        ],
    ];

    return ['target' => $targetUsers, 'peak' => $peak, 'items' => $items, 'paths' => $paths];
}

/**
 * A script an administrator runs once, elevated.
 *
 * Written out rather than executed for the reason in the file header. It is deliberately
 * readable: somebody is about to run it as administrator on their own server, and a script they
 * cannot read is one they should not run. It backs up both config files before touching them and
 * prints what it changed.
 */
function wcc_capacity_script(array $plan): string
{
    /* A setting that is already good enough keeps its value: the plan holds the least a server needs, and writing that
       over a higher one would take capacity away. */
    $want = [];
    foreach ($plan['items'] as $i) { $want[$i['key']] = $i['ok'] ? $i['now'] : $i['want']; }

    $target = (int)$plan['target'];
    $peak   = (int)$plan['peak'];

    /* Paths as THIS server resolved them, not C:\xampp literals. A PowerShell single-quoted string
       escapes a quote by doubling it. A path that could not be found is left EMPTY with a note
       saying what belongs there: a script that silently skips a step after somebody elevated a
       shell to run it is worse than one that stops and says what it needs. */
    $p = $plan['paths'] ?? wcc_capacity_paths();
    $ps = static fn(?string $v): string => str_replace("'", "''", str_replace('/', '\\', (string)$v));
    $mpmPath   = $ps($p['mpm']);
    $confPath  = $ps($p['conf'] ?? null);
    $myiniPath = $ps($p['myini']);
    $httpdPath = $ps($p['httpd']);

    return <<<PS1
# WCC - server capacity for about {$target} signed-in people (~{$peak} requests in flight).
#
# RUN THIS AS ADMINISTRATOR, ONCE. Generated by the WCC setup wizard; nothing in the web
# application can apply these, and nothing should be able to.
#
# It changes five things and restarts Apache. The config files are backed up next to
# themselves first. The two registry values need a REBOOT to take effect.

#Requires -RunAsAdministrator
\$ErrorActionPreference = 'Stop'

Write-Host "WCC capacity setup - target {$target} users, ~{$peak} concurrent requests" -ForegroundColor Cyan

# ---------------------------------------------------------------- 1. Apache worker threads
\$mpm = '{$mpmPath}'    # full path to httpd-mpm.conf (fill in if empty)
if (\$mpm -and (Test-Path \$mpm)) {
    Copy-Item \$mpm "\$mpm.bak-\$(Get-Date -Format yyyyMMdd-HHmmss)"
    (Get-Content \$mpm -Encoding Default) -replace '^(\\s*ThreadsPerChild\\s+)\\d+', "`\${1}{$want['ThreadsPerChild']}" |
        Set-Content \$mpm -Encoding Default
    Write-Host "  ThreadsPerChild -> {$want['ThreadsPerChild']}" -ForegroundColor Green
} else {
    Write-Warning "  httpd-mpm.conf not found ('\$mpm') - put its full path on the `\$mpm = line and run again"
}

# ---------------------------------------------------------------- 2. Apache: connections that say nothing
# Browsers open connections they may never use, and each one holds a worker thread until it is closed.
\$conf = '{$confPath}'    # full path to httpd.conf (fill in if empty)
if (\$conf -and (Test-Path \$conf)) {
    @'
# Written by WCC's server capacity script.
<IfModule !reqtimeout_module>
    LoadModule reqtimeout_module modules/mod_reqtimeout.so
</IfModule>
RequestReadTimeout header={$want['RequestReadTimeout']}-20,MinRate=500 body=20,MinRate=500
KeepAliveTimeout 2
'@ | Set-Content (Join-Path (Split-Path \$conf) 'extra\wcc-capacity.conf') -Encoding ASCII
    if (-not (Select-String -Path \$conf -Pattern '^\s*Include\s+"?conf/extra/wcc-capacity\.conf' -Quiet)) {
        Copy-Item \$conf "\$conf.bak-\$(Get-Date -Format yyyyMMdd-HHmmss)"
        Add-Content \$conf "`r`nInclude conf/extra/wcc-capacity.conf" -Encoding ASCII
    }
    Write-Host "  silent connections closed after {$want['RequestReadTimeout']} s" -ForegroundColor Green
} else {
    Write-Warning "  httpd.conf not found ('\$conf') - put its full path on the `\$conf = line and run again"
}

# ---------------------------------------------------------------- 3. MariaDB connections
\$myini = '{$myiniPath}'    # full path to MariaDB's my.ini (fill in if empty)
if (\$myini -and (Test-Path \$myini)) {
    Copy-Item \$myini "\$myini.bak-\$(Get-Date -Format yyyyMMdd-HHmmss)"
    \$ini = Get-Content \$myini -Encoding Default
    if (\$ini -match '^\\s*max_connections\\s*=') {
        \$ini = \$ini -replace '^(\\s*max_connections\\s*=\\s*)\\d+', "`\${1}{$want['max_connections']}"
    } else {
        \$ini = \$ini -replace '^(\\[mysqld\\])', "`\$1`nmax_connections={$want['max_connections']}"
    }
    \$ini | Set-Content \$myini -Encoding Default
    Write-Host "  max_connections -> {$want['max_connections']}" -ForegroundColor Green
} else {
    Write-Warning "  my.ini not found ('\$myini') - put its full path on the `\$myini = line and run again"
}

# ---------------------------------------------------------------- 4. Windows TCP (needs a reboot)
\$tcp = 'HKLM:\\SYSTEM\\CurrentControlSet\\Services\\Tcpip\\Parameters'
New-ItemProperty -Path \$tcp -Name MaxUserPort       -Value {$want['MaxUserPort']} -PropertyType DWord -Force | Out-Null
New-ItemProperty -Path \$tcp -Name TcpTimedWaitDelay -Value {$want['TcpTimedWaitDelay']} -PropertyType DWord -Force | Out-Null
Write-Host "  MaxUserPort -> {$want['MaxUserPort']}, TcpTimedWaitDelay -> {$want['TcpTimedWaitDelay']} (reboot required)" -ForegroundColor Green

# ---------------------------------------------------------------- 5. restart Apache
\$httpd = '{$httpdPath}'    # full path to httpd.exe (fill in if empty)
if (\$httpd -and (Test-Path \$httpd)) {
    & \$httpd -t
    if (\$LASTEXITCODE -eq 0) {
        # -k restart only reaches Apache when it runs as a Windows service. Started from the XAMPP
        # Control Panel instead, it has no service to restart - say so rather than claim success.
        & \$httpd -k restart 2>\$null
        if (\$LASTEXITCODE -eq 0) {
            Write-Host "  Apache restarted" -ForegroundColor Green
        } else {
            Write-Warning "  Apache is not running as a service - restart it from the XAMPP Control Panel (Stop, then Start)."
        }
    } else {
        Write-Warning "  Apache config did not pass -t; NOT restarting. Restore the .bak file."
    }
} else {
    Write-Warning "  httpd.exe not found - restart Apache yourself (XAMPP Control Panel: Stop, then Start)."
}

Write-Host ""
Write-Host "Done. Reboot to activate the two TCP settings." -ForegroundColor Yellow
Write-Host "Afterwards, sign in to WCC and open Admin panel -> Backup & data -> Server capacity: every row should read OK." -ForegroundColor Yellow
PS1;
}

}
