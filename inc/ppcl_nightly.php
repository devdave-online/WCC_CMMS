<?php
/**
 * PPCL - the finished checklists of a day as Excel files in a folder, every night (OP-115, David 2026-12-24).
 *
 * Off until someone with ppcl.settings switches it on in Module settings. scripts/ppcl_nightly_export.php runs it for the
 * server's scheduler, "Run now" on the settings page for yesterday; both call ppcl_nightly_run(). The files hold what the
 * Excel export of the records page holds (inc/ppcl_records.php), nothing more.
 *
 * A day's run writes the checklists finished on that day, and writes again the earlier days for which a checklist was registered
 * on that day (a phone without a connection sends it later). Names are made from the day and the record number, so a second run
 * replaces its own files and adds none.
 *
 * Settings (app_settings): ppcl.nightly_on 0|1, nightly_dir, nightly_per day|checklist, nightly_voided 0|1, nightly_last (JSON).
 */
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/ppcl_core.php';
require_once __DIR__ . '/ppcl_records.php';
require_once __DIR__ . '/module_settings.php';
require_once __DIR__ . '/net_private.php';
require_once __DIR__ . '/xlsx.php';

const PPCL_NIGHTLY_PER = ['day', 'checklist'];
const PPCL_NIGHTLY_DIR_MAX = 200;
const PPCL_NIGHTLY_LATE_MAX = 60;   /* earlier days written again in one run */

/** @return array{on:bool,dir:string,per:string,voided:bool,last:?array<string,mixed>} */
function ppcl_nightly_settings(PDO $pdo): array
{
    $s = wcc_module_settings($pdo, 'ppcl');
    $last = json_decode($s['nightly_last'] ?? '', true);
    return [
        'on' => ($s['nightly_on'] ?? '0') === '1',
        'dir' => $s['nightly_dir'] ?? '',
        'per' => in_array($s['nightly_per'] ?? '', PPCL_NIGHTLY_PER, true) ? $s['nightly_per'] : 'day',
        'voided' => ($s['nightly_voided'] ?? '0') === '1',
        'last' => is_array($last) ? $last : null,
    ];
}

/** A run's or a folder's error code as text. */
function ppcl_nightly_error_text(string $code): string
{
    return match ($code) {
        'dir_empty' => __('ppcl.nightly.err_dir_empty'),
        'dir_form' => __('ppcl.nightly.err_dir_form'),
        'dir_network' => __('ppcl.nightly.err_dir_network'),
        'dir_missing' => __('ppcl.nightly.err_dir_missing'),
        'dir_web' => __('ppcl.nightly.err_dir_web'),
        'dir_write' => __('ppcl.nightly.err_dir_write'),
        'per' => __('ppcl.nightly.err_per'),
        'busy' => __('ppcl.nightly.err_busy'),
        'files' => __('ppcl.nightly.err_files'),
        'off' => __('ppcl.nightly.err_off'),
        default => __('ppcl.nightly.err_failed'),
    };
}

/** Is $path the web folder, or inside it? Compared as text and, going up, as the same folder on disk (a drive letter or a share that leads there). */
function ppcl_nightly_in_web(string $path): bool
{
    $norm = static function (string $p): string {
        $p = rtrim(str_replace('\\', '/', $p), '/') . '/';
        return DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($p) : $p;
    };
    $id = static function (string $p): ?string {
        $s = @stat($p);
        return $s !== false && (int)$s['ino'] !== 0 ? $s['dev'] . ':' . $s['ino'] : null;
    };
    $roots = [];
    foreach ([dirname(__DIR__), (string)($_SERVER['DOCUMENT_ROOT'] ?? '')] as $r) {
        $r = $r !== '' ? realpath($r) : false;
        if ($r !== false) { $roots[$norm($r)] = $id($r); }
    }
    foreach (array_keys($roots) as $r) { if (str_starts_with($norm($path), (string)$r)) { return true; } }
    for ($p = $path, $n = 0; $n < 64; $n++) {
        $i = $id($p);
        if ($i !== null && in_array($i, $roots, true)) { return true; }
        $up = dirname($p);
        if ($up === $p) { break; }
        $p = $up;
    }
    return false;
}

/**
 * May the files go here? A full path to an existing folder outside the web folder that this account can write to. Asked when the
 * setting is saved and again by every run: a link or a share can lead somewhere else later.
 * @return array{ok:bool,dir:string,error:string} dir: the real path
 */
function ppcl_nightly_dir_check(string $dir): array
{
    $bad = static fn(string $code): array => ['ok' => false, 'dir' => '', 'error' => $code];
    $dir = trim($dir);
    if ($dir === '') { return $bad('dir_empty'); }
    if (mb_strlen($dir) > PPCL_NIGHTLY_DIR_MAX || !mb_check_encoding($dir, 'UTF-8') || preg_match('/[\x00-\x1F\x7F"<>|?*]/', $dir) === 1) { return $bad('dir_form'); }
    $win = DIRECTORY_SEPARATOR === '\\';
    $path = $win ? str_replace('/', '\\', $dir) : $dir;
    foreach (preg_split('~[\\\\/]~', $dir) ?: [] as $part) { if ($part === '..' || $part === '.') { return $bad('dir_form'); } }
    if ($win && preg_match('~^\\\\\\\\([^\\\\]+)\\\\[^\\\\]+~', $path, $m) === 1) {
        /* a share on another computer of this network. This server's own folders are written with their drive letter: a share of
           its own could hide that they are web folders */
        if (str_contains($path, ':')) { return $bad('dir_form'); }
        $ips = wcc_net_is_self($m[1]) ? [] : wcc_net_addresses($m[1]);
        if ($ips === []) { return $bad('dir_network'); }
        foreach ($ips as $ip) { if (wcc_net_ip_kind($ip) !== 'private') { return $bad('dir_network'); } }
    } elseif (preg_match($win ? '~^[A-Za-z]:\\\\[^:]*$~' : '~^/[^\\\\]*$~', $path) !== 1) {
        return $bad('dir_form');
    }
    $real = @realpath($path);
    if ($real === false || !@is_dir($real)) { return $bad('dir_missing'); }
    if (ppcl_nightly_in_web($real)) { return $bad('dir_web'); }
    /* is_writable() does not know Windows rights: try */
    $probe = rtrim($real, '\\/') . DIRECTORY_SEPARATOR . '.wcc_' . bin2hex(random_bytes(6)) . '.tmp';
    $done = @file_put_contents($probe, 'x') === 1;
    if (is_file($probe)) { @unlink($probe); }
    return $done ? ['ok' => true, 'dir' => $real, 'error' => ''] : $bad('dir_write');
}

/**
 * Save the settings. The folder is checked when it changes or when the export is on; switching off always works.
 * @param array<string,mixed> $actor
 * @param array{on:bool,dir:string,per:string,voided:bool} $in
 * @return array{ok:bool,changed:bool,error:string}
 */
function ppcl_nightly_save(PDO $pdo, array $actor, array $in): array
{
    $cur = ppcl_nightly_settings($pdo);
    $dir = trim((string)$in['dir']);
    if (!in_array($in['per'], PPCL_NIGHTLY_PER, true)) { return ['ok' => false, 'changed' => false, 'error' => ppcl_nightly_error_text('per')]; }
    if ($in['on'] || ($dir !== $cur['dir'] && $dir !== '')) {
        $c = ppcl_nightly_dir_check($dir);
        if (!$c['ok']) { return ['ok' => false, 'changed' => false, 'error' => ppcl_nightly_error_text($c['error'])]; }
    }
    $flag = static fn(bool $b): string => $b ? '1' : '0';
    $new = ['nightly_on' => $flag($in['on']), 'nightly_dir' => $dir, 'nightly_per' => $in['per'], 'nightly_voided' => $flag($in['voided'])];
    $old = ['nightly_on' => $flag($cur['on']), 'nightly_dir' => $cur['dir'], 'nightly_per' => $cur['per'], 'nightly_voided' => $flag($cur['voided'])];
    $changed = array_filter($new, static fn(string $v, string $k): bool => $v !== $old[$k], ARRAY_FILTER_USE_BOTH);
    if ($changed === []) { return ['ok' => true, 'changed' => false, 'error' => '']; }
    $pdo->beginTransaction();
    try {
        foreach ($changed as $k => $v) {
            wcc_module_setting_set($pdo, 'ppcl', $k, $v);
            ppcl_audit_log($pdo, [
                'action' => 'settings.update', 'entityType' => 'settings', 'entityId' => 'meta', 'entityLabel' => 'PPCL settings',
                'fieldName' => $k, 'oldValue' => $old[$k], 'newValue' => $v,
                'summary' => ($actor['username'] ?? 'user') . ' changed the nightly Excel export of finished checklists (' . $k . ')',
                'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? null, 'displayName' => $actor['displayName'] ?? null,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
    return ['ok' => true, 'changed' => true, 'error' => ''];
}

/** A real calendar day YYYY-MM-DD, not after today; null otherwise. */
function ppcl_nightly_day(string $v): ?string
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && $v <= date('Y-m-d') ? $v : null;
}

/** Text as a part of a file name that Windows and Linux both take. */
function ppcl_nightly_name(string $v, int $max = 60): string
{
    $v = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '-', $v) ?? '';
    $v = trim((string)preg_replace('/\s+/u', ' ', $v), " .\t-");
    return rtrim(mb_strcut(mb_substr($v, 0, $max), 0, 120, 'UTF-8'), ' .-');   /* Linux counts bytes */
}

/**
 * The days a run for $day writes: that day, and earlier ones with a checklist registered on it.
 * @return list<string>
 */
function ppcl_nightly_days(PDO $pdo, string $day): array
{
    $next = date('Y-m-d', (int)strtotime($day . ' +1 day'));
    $st = $pdo->prepare('SELECT DISTINCT LEFT(completed_at, 10) FROM ppcl_s_records WHERE created_at >= ? AND created_at < ? AND completed_at < ? ORDER BY 1 DESC LIMIT ' . PPCL_NIGHTLY_LATE_MAX);
    $st->execute([$day, $next, $day]);
    return array_merge([$day], array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), static fn(string $d): bool => ppcl_nightly_day($d) !== null)));
}

/** Write a file so that nobody ever sees half of it: beside its place first, then moved over it. */
function ppcl_nightly_put(string $dir, string $name, string $bytes): bool
{
    $to = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $name;
    $tmp = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . '.wcc_' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, $bytes) === strlen($bytes) && !is_link($to) && !is_dir($to) && @rename($tmp, $to)) { return true; }
    if (is_file($tmp)) { @unlink($tmp); }
    return false;
}

/**
 * Run the export for one day. Nothing is written when it is off, or with $dry.
 * @param string $mode 'task' (the script) or 'now' (the button)
 * @param array<string,mixed>|null $actor who pressed the button
 * @return array{ok:bool,error:string,day:string,files:list<string>,failed:list<string>,records:int}
 */
function ppcl_nightly_run(PDO $pdo, string $day, string $mode, ?array $actor = null, bool $dry = false): array
{
    $s = ppcl_nightly_settings($pdo);
    $r = ['ok' => false, 'error' => '', 'day' => $day, 'files' => [], 'failed' => [], 'records' => 0];
    if (!$s['on']) { return ['error' => 'off'] + $r; }
    $lock = 'wcc_ppcl_nightly_' . substr(sha1((string)$pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 16);
    $g = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $g->execute([$lock]);
    if ((int)$g->fetchColumn() !== 1) { return ['error' => 'busy'] + $r; }
    try {
        $c = ppcl_nightly_dir_check($s['dir']);
        if (!$c['ok']) {
            $r['error'] = $c['error'];
        } else {
            foreach (ppcl_nightly_days($pdo, $day) as $d) { ppcl_nightly_write_day($pdo, $s, $c['dir'], $d, $dry, $r); }
            $r['error'] = $r['failed'] !== [] ? 'files' : '';
            $r['ok'] = $r['failed'] === [];
        }
    } catch (Throwable $e) {
        error_log('[WCC PPCL nightly export] ' . $e->getMessage());
        $r['error'] = 'failed';
        $r['ok'] = false;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
    if (!$dry) {
        wcc_module_setting_set($pdo, 'ppcl', 'nightly_last', (string)json_encode(['at' => date('c'), 'day' => $day, 'mode' => $mode, 'ok' => $r['ok'],
            'error' => $r['error'], 'files' => count($r['files']), 'failed' => count($r['failed']), 'records' => $r['records']]));
        ppcl_audit_log($pdo, [
            'userId' => $actor['id'] ?? null, 'username' => $actor['username'] ?? 'system', 'displayName' => $actor['displayName'] ?? null,
            'action' => 'record.export', 'entityType' => 'record', 'entityId' => '', 'entityLabel' => 'XLSX',
            'summary' => ($actor['username'] ?? 'the scheduler') . ' ran the nightly Excel export for ' . $day . ': '
                . ($r['ok'] ? count($r['files']) . ' file(s), ' . $r['records'] . ' record(s)' : 'failed (' . $r['error'] . ')'),
            'meta' => ['format' => 'xlsx', 'mode' => $mode, 'day' => $day, 'records' => $r['records'], 'files' => count($r['files']), 'failed' => count($r['failed']), 'error' => $r['error']],
        ]);
    }
    return $r;
}

/**
 * One day's files, noted in $r.
 * @param array{on:bool,dir:string,per:string,voided:bool,last:?array<string,mixed>} $s
 * @param array{ok:bool,error:string,day:string,files:list<string>,failed:list<string>,records:int} $r
 */
function ppcl_nightly_write_day(PDO $pdo, array $s, string $dir, string $day, bool $dry, array &$r, int $cap = PPCL_RECORDS_XLSX_ROW_CAP): void
{
    $ids = ppcl_records_export_ids($pdo, ppcl_records_filters(['from' => $day, 'to' => $day, 'voided' => $s['voided'] ? '1' : ''], ''), 1000000);
    if ($ids === []) { return; }
    $header = ppcl_records_export_header();
    $put = static function (string $name, array $rows) use ($dir, $dry, $header, &$r): void {
        $done = $dry || ppcl_nightly_put($dir, $name, wcc_xlsx_write(array_merge([$header], $rows), 'PPCL records'));
        $r[$done ? 'files' : 'failed'][] = $name;
    };
    if ($s['per'] === 'checklist') {
        foreach (ppcl_records_export_records($pdo, $ids) as $i => $rows) {
            $no = (string)($rows[0][0] ?? '');
            $clean = ppcl_nightly_name($no);
            if ($clean !== $no || $no === '') { $clean = ltrim($clean . ' ' . substr(sha1((string)$ids[$i]), 0, 8)); }   /* two numbers may become one name */
            $what = ppcl_nightly_name((string)($rows[0][(int)array_search('configuration', $header, true)] ?? ''));
            $put($day . ' ' . $clean . ($what !== '' ? ' ' . $what : '') . '.xlsx', array_map('ppcl_records_xlsx_row', $rows));
            $r['records']++;
        }
        return;
    }
    $part = 1; $all = [];
    $name = static fn(int $n): string => 'PPCL ' . $day . ($n > 1 ? ' part ' . $n : '') . '.xlsx';
    foreach (ppcl_records_export_records($pdo, $ids) as $rows) {
        if ($all !== [] && count($all) + count($rows) > $cap) { $put($name($part), $all); $part++; $all = []; }   /* memory: another file, never a cut */
        foreach ($rows as $row) { $all[] = ppcl_records_xlsx_row($row); }
        $r['records']++;
    }
    $put($name($part), $all);
    /* an earlier run of this day had more parts */
    for ($n = $part + 1; !$dry && is_file($dir . DIRECTORY_SEPARATOR . $name($n)); $n++) { @unlink($dir . DIRECTORY_SEPARATOR . $name($n)); }
}

/** The php program for the command line; under Apache PHP_BINARY is Apache. '' when it is not found. */
function ppcl_nightly_php(): string
{
    if (PHP_SAPI === 'cli') { return PHP_BINARY; }
    $exe = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';
    $ini = php_ini_loaded_file();
    foreach ([$ini !== false ? dirname($ini) : '', dirname((string)ini_get('extension_dir')), PHP_BINDIR] as $d) {
        if ($d !== '' && $d !== '.' && @is_file($d . DIRECTORY_SEPARATOR . $exe)) { return (string)realpath($d . DIRECTORY_SEPARATOR . $exe); }
    }
    return '';
}

/** The line that schedules the script on this server, every night at 01:00. */
function ppcl_nightly_command(): string
{
    $php = ppcl_nightly_php();
    $script = (string)realpath(__DIR__ . '/../scripts/ppcl_nightly_export.php');
    if (DIRECTORY_SEPARATOR === '\\') {
        $q = static fn(string $p): string => str_contains($p, ' ') ? '\\"' . $p . '\\"' : $p;
        return 'schtasks /Create /SC DAILY /ST 01:00 /TN "WCC checklists to Excel" /TR "' . $q($php !== '' ? $php : 'php.exe') . ' ' . $q($script) . '"';
    }
    return '0 1 * * *  ' . escapeshellarg($php !== '' ? $php : 'php') . ' ' . escapeshellarg($script);
}
