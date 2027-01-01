<?php
/**
 * HTML to PDF with a Chrome or Edge installed on the server, started without a window (OP-111, David 2026-12-24).
 *
 * The caller hands over a finished HTML document. It is opened as a local file in a folder made for this one run: no address of this
 * server, no sign-in, no token goes to the program or shows in its command line. The document may load nothing (its policy allows
 * inline styles and data: images only; scripts do not run) and the program reaches no network (every name fails, every connection
 * goes to a closed port). Its environment is reduced to what it needs to start: no database password. The folder with the profile
 * is always removed. At most WCC_PDF_PARALLEL at once, each with a time limit.
 */

const WCC_PDF_PAPERS = ['A4' => '210mm 297mm', 'A3' => '297mm 420mm', 'Letter' => '8.5in 11in'];
const WCC_PDF_PARALLEL = 2;
const WCC_PDF_SECONDS = 40;
/** What the program file may be called: a setting that names another program would start that. */
const WCC_PDF_PROGRAMS = ['chrome.exe', 'msedge.exe', 'chromium.exe', 'chrome', 'google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge', 'microsoft-edge-stable'];

/** May this path be the program? '' = yes, else why not: 'form', 'name', 'missing', 'web'. */
function wcc_pdf_program_error(string $path): string
{
    $win = DIRECTORY_SEPARATOR === '\\';
    if (strlen($path) > 255 || preg_match('/[\x00-\x1F"<>|?*]/', $path) === 1 || preg_match('~(^|[\\\\/])\.\.?([\\\\/]|$)~', $path) === 1
        || preg_match($win ? '~^[A-Za-z]:[\\\\/][^:]+$~D' : '~^/[^\\\\]+$~D', $path) !== 1) { return 'form'; }   /* a full local path: no share, no wrapper */
    if (!in_array($win ? strtolower(basename($path)) : basename($path), WCC_PDF_PROGRAMS, true)) { return 'name'; }
    $real = @realpath($path);
    if ($real === false || !@is_file($real)) { return 'missing'; }
    $root = str_replace('\\', '/', (string)realpath(dirname(__DIR__))) . '/';
    if (stripos(str_replace('\\', '/', $real), $root) === 0 || (!$win && (!@is_executable($real) || @is_writable($real)))) { return 'web'; }   /* never a file the web server could have written */
    return '';
}

/** The program to use: the one that was set, else the first one found where Chrome, Edge and Chromium install themselves. '' = none. */
function wcc_pdf_program(string $set): string
{
    if ($set !== '') { return wcc_pdf_program_error($set) === '' ? $set : ''; }
    if (DIRECTORY_SEPARATOR === '\\') {
        $drive = getenv('SystemDrive') ?: 'C:';
        $dirs = array_unique(array_filter([getenv('ProgramFiles'), getenv('ProgramW6432'), getenv('ProgramFiles(x86)'), $drive . '\\Program Files', $drive . '\\Program Files (x86)']));
        $list = [];
        foreach (['\\Google\\Chrome\\Application\\chrome.exe', '\\Microsoft\\Edge\\Application\\msedge.exe', '\\Chromium\\Application\\chrome.exe'] as $p) { foreach ($dirs as $d) { $list[] = $d . $p; } }
    } else {
        $list = ['/usr/bin/google-chrome-stable', '/usr/bin/google-chrome', '/opt/google/chrome/chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/microsoft-edge-stable', '/usr/bin/microsoft-edge'];
    }
    foreach ($list as $p) { if (wcc_pdf_program_error($p) === '') { return $p; } }
    return '';
}

/** Remove a folder of ours with everything in it; a link is removed, never followed. The program may hold a file for a moment longer. */
function wcc_pdf_remove(string $dir, float $wait = 5.0): bool
{
    $rm = static function (string $d) use (&$rm): void {
        foreach (array_diff(@scandir($d) ?: [], ['.', '..']) as $x) {
            $p = $d . DIRECTORY_SEPARATOR . $x;
            if (is_dir($p) && !is_link($p)) { $rm($p); } else { @unlink($p) || @rmdir($p); }
        }
        @rmdir($d);
    };
    $until = microtime(true) + $wait;
    do {
        $rm($dir);
        clearstatcache();
        if (!is_dir($dir)) { return true; }
        usleep(150000);
    } while (microtime(true) < $until);
    return false;
}

/**
 * A private folder for one run. First goes what a server that lost its power left behind more than an hour ago, and what a run could
 * empty but not remove: on a busy Windows server the program's crash reporter can hold one empty statistics file a little longer.
 */
function wcc_pdf_folder(): ?string
{
    $base = realpath(sys_get_temp_dir());
    if ($base === false) { return null; }
    foreach (glob($base . DIRECTORY_SEPARATOR . 'wcc_pdf_*', GLOB_ONLYDIR) ?: [] as $old) {
        if (preg_match('/wcc_pdf_[0-9a-f]{24}$/D', $old) === 1 && !is_link($old) && (int)@filemtime($old) < time() - (is_file($old . DIRECTORY_SEPARATOR . 'page.html') ? 3600 : 30)) { wcc_pdf_remove($old, 0.0); }
    }
    $dir = $base . DIRECTORY_SEPARATOR . 'wcc_pdf_' . bin2hex(random_bytes(12));
    return @mkdir($dir, 0700) && @mkdir($dir . DIRECTORY_SEPARATOR . 'profile', 0700) ? $dir : null;
}

/**
 * Put a body and its styles into a document that loads nothing.
 * @param string $body trusted markup of this application, escaped where it was made
 */
function wcc_pdf_document(string $body, string $css, string $title, string $lang, string $dir, string $paper, bool $landscape): string
{
    $size = WCC_PDF_PAPERS[$paper] ?? WCC_PDF_PAPERS['A4'];
    if ($landscape) { $size = implode(' ', array_reverse(explode(' ', $size))); }
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<!DOCTYPE html><html lang="' . $e($lang) . '" dir="' . ($dir === 'rtl' ? 'rtl' : 'ltr') . '" class="light-theme"><head><meta charset="UTF-8">'
        . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">'
        . '<title>' . $e($title) . '</title><style>' . str_ireplace('</style', '', $css) . "\n@page { size: " . $size . '; margin: 12mm; }</style></head><body class="light-theme">' . $body . '</body></html>';
}

/**
 * Make the PDF.
 * @return array{ok:bool,error:string,bytes:string} error: program | busy | time | failed
 */
function wcc_pdf_make(PDO $pdo, string $html, string $program, float $seconds = WCC_PDF_SECONDS): array
{
    $bad = static fn(string $code): array => ['ok' => false, 'error' => $code, 'bytes' => ''];
    if ($program === '' || wcc_pdf_program_error($program) !== '') { return $bad('program'); }
    $slot = null;
    $base = 'wcc_pdf_' . substr(sha1((string)$pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 16) . '_';
    $get = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    for ($i = 1; $i <= WCC_PDF_PARALLEL && $slot === null; $i++) {
        $get->execute([$base . $i, $i === WCC_PDF_PARALLEL ? 5 : 0]);
        if ((int)$get->fetchColumn() === 1) { $slot = $base . $i; }
    }
    if ($slot === null) { return $bad('busy'); }
    $run = new stdClass();
    $run->dir = null; $run->proc = null;
    /* also when PHP stops half-way (its own time limit) */
    $end = static function () use ($run): void {
        if (is_resource($run->proc)) { @proc_terminate($run->proc, 9); @proc_close($run->proc); }
        $run->proc = null;
        if (is_string($run->dir)) {   /* the two files with the record in them first; what cannot go now is tried again when the request ends */
            foreach (['page.html', 'out.pdf'] as $n) { @unlink($run->dir . DIRECTORY_SEPARATOR . $n); }
            if (wcc_pdf_remove($run->dir)) { $run->dir = null; }
        }
    };
    register_shutdown_function($end);
    try {
        $dir = wcc_pdf_folder();
        if ($dir === null) { return $bad('failed'); }
        $run->dir = $dir;
        $at = static fn(string $n): string => $dir . DIRECTORY_SEPARATOR . $n;
        if (@file_put_contents($at('page.html'), $html) !== strlen($html)) { return $bad('failed'); }
        $url = 'file://' . (DIRECTORY_SEPARATOR === '\\' ? '/' : '') . implode('/', array_map(static fn(string $p): string => preg_match('/^[A-Za-z]:$/D', $p) === 1 ? $p : rawurlencode($p), explode('/', str_replace('\\', '/', $at('page.html')))));
        $cmd = [$program, '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--disable-background-networking',
            '--disable-component-update', '--disable-sync', '--disable-default-apps', '--disable-domain-reliability', '--metrics-recording-only', '--no-pings', '--disable-breakpad',
            '--host-resolver-rules=MAP * ~NOTFOUND', '--proxy-server=http://127.0.0.1:9', '--proxy-bypass-list=<-loopback>',
            '--user-data-dir=' . $at('profile'), '--no-pdf-header-footer', '--print-to-pdf=' . $at('out.pdf'), $url];
        $env = ['TEMP' => $dir, 'TMP' => $dir, 'TMPDIR' => $dir, 'HOME' => $dir, 'USERPROFILE' => $dir, 'LOCALAPPDATA' => $dir, 'APPDATA' => $dir];
        foreach (['SystemRoot', 'SystemDrive', 'windir', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramData', 'PATH', 'LANG'] as $k) { $v = getenv($k); if (is_string($v)) { $env[$k] = $v; } }
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        /* a list, not a line: no shell reads it */
        $proc = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $dir, $env);
        if (!is_resource($proc)) { return $bad('failed'); }
        $run->proc = $proc;
        $until = microtime(true) + $seconds;
        while (($st = proc_get_status($proc))['running']) {
            if (microtime(true) > $until) { return $bad('time'); }
            usleep(50000);
        }
        $pdf = (string)@file_get_contents($at('out.pdf'));
        return str_starts_with($pdf, '%PDF-') && strlen($pdf) > 500 ? ['ok' => true, 'error' => '', 'bytes' => $pdf] : $bad('failed');
    } finally {
        $end();
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$slot]);
    }
}
