<?php
/**
 * Create the first administrator of a fresh install.
 *
 *   php migrations/create_admin.php <username> [--level=4]
 *
 * The password is asked for on the terminal and never passed as an argument, so it does not land
 * in the shell history or in the process list. It is stored as a password_hash() - nothing here
 * can read it back.
 *
 * Why this exists: seed.sql ships NO account. Every install that shipped one shipped a password
 * anybody could look up in the repository, and this one is meant to run on a plant network
 * (finding G44, 2026-09-18). It refuses to run if an administrator already exists, so it cannot
 * be used to quietly add a second one on a live system - use People & Competence -> People for that.
 */

require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';

$argvv = $argv ?? [];
$username = '';
$level = 4;
foreach (array_slice($argvv, 1) as $a) {
    if (preg_match('/^--level=(\d+)$/', (string)$a, $m)) { $level = (int)$m[1]; continue; }
    if ($username === '') { $username = trim((string)$a); }
}
if ($username === '' || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
    fwrite(STDERR, "usage: php migrations/create_admin.php <username> [--level=4]\n"
                 . "       username: 3-50 chars, letters digits _ . -\n");
    exit(2);
}

$pdo = get_wcc_db_connection();

/* The role presets must be there, or the account would have no permissions at all. */
$roles = (int)$pdo->query('SELECT COUNT(*) FROM role_definitions')->fetchColumn();
if ($roles === 0) {
    fwrite(STDERR, "role_definitions is empty - import seed.sql first.\n");
    exit(1);
}
$st = $pdo->prepare('SELECT COUNT(*) FROM role_definitions WHERE role_level = ?');
$st->execute([$level]);
if ((int)$st->fetchColumn() === 0) {
    fwrite(STDERR, "there is no role_definitions row for level {$level}.\n");
    exit(1);
}

/* Refuse on a database that already has an administrator.
   NOT by role_level >= 4: role_level is an IDENTIFIER, not a rank - custom roles sit at 5, 6 and 7
   and a Storekeeper (6) administers nothing. The question is who can manage users, so ask RBAC,
   which is the same authority every page uses. */
require_once __DIR__ . '/../rbac.php';
$admins = 0;
foreach ($pdo->query('SELECT role_level, permissions_json, status FROM users') as $u) {
    $status = strtolower(trim((string)($u['status'] ?? 'active')));
    if ($status !== '' && $status !== 'active') { continue; }
    $perms = wcc_get_permissions((int)$u['role_level'], $u['permissions_json'] ?? null);
    if (!empty($perms['manage_users'])) { $admins++; }
}
if ($admins > 0) {
    fwrite(STDERR, "this database already has {$admins} administrator account(s) - use People & Competence -> People instead.\n");
    exit(1);
}
$st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
$st->execute([$username]);
if ((int)$st->fetchColumn() > 0) {
    fwrite(STDERR, "username '{$username}' is taken.\n");
    exit(1);
}

/* Read the password without echoing it where the platform allows it. */
function ca_prompt(string $label): string
{
    fwrite(STDOUT, $label);
    $viaEnv = getenv('WCC_ADMIN_PASSWORD');
    if (is_string($viaEnv) && $viaEnv !== '') {
        /* For unattended installs and for _audit/verify_fresh_install.php. */
        fwrite(STDOUT, "(from WCC_ADMIN_PASSWORD)\n");
        return $viaEnv;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $p = shell_exec('powershell -NoProfile -Command "$p = Read-Host -AsSecureString;'
            . ' [Runtime.InteropServices.Marshal]::PtrToStringAuto('
            . '[Runtime.InteropServices.Marshal]::SecureStringToBSTR($p))"');
        return trim((string)$p);
    }
    shell_exec('stty -echo 2>/dev/null');
    $p = fgets(STDIN);
    shell_exec('stty echo 2>/dev/null');
    fwrite(STDOUT, "\n");
    return trim((string)$p);
}

$pass = ca_prompt("password for {$username}: ");
if (strlen($pass) < 8) {
    fwrite(STDERR, "password must be at least 8 characters.\n");
    exit(1);
}
if (getenv('WCC_ADMIN_PASSWORD') === false || getenv('WCC_ADMIN_PASSWORD') === '') {
    $again = ca_prompt('repeat it: ');
    if ($again !== $pass) {
        fwrite(STDERR, "the two passwords differ.\n");
        exit(1);
    }
}

$cols = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
$row = [
    'username'      => $username,
    'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
    'role_level'    => $level,
    'full_name'     => $username,
];
if (in_array('status', $cols, true))     { $row['status'] = 'active'; }
if (in_array('created_at', $cols, true)) { $row['created_at'] = date('Y-m-d H:i:s'); }
$names = array_keys($row);
$pdo->prepare('INSERT INTO users (`' . implode('`, `', $names) . '`) VALUES ('
    . implode(', ', array_fill(0, count($names), '?')) . ')')->execute(array_values($row));

/* same toggle the browser wizard sets: app_settings.installed = 1 */
require_once __DIR__ . '/../inc/install.php';
wcc_install_mark_done($pdo);

printf("created %s (level %d, user_id %s). Sign in at /login.php and change nothing else here.\n",
    $username, $level, $pdo->lastInsertId());

/* no finished page on this road: the same instruction, here (OP-100 B) */
$baseline = glob(dirname(__DIR__) . '/backups/wcc_install_baseline_*.sql') ?: [];
$keyCopy = $baseline !== [] ? wcc_install_key_copy_path($baseline[0]) : null;
echo ($keyCopy !== null && is_file($keyCopy))
    ? "a copy of the install key is at {$keyCopy}: copy it off the server, apart from the database backups.\n"
    : "no copy of the install key was made: copy the key in .wcc_config off the server yourself.\n";
