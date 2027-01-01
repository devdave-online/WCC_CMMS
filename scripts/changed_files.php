<?php
/**
 * Which files of this installation were changed since it was unpacked, and what a newer package means for them (OP-118).
 *
 *   php scripts/changed_files.php                      # what this site changed, added or removed
 *   php scripts/changed_files.php --new <folder>       # the same against a newer, unpacked package: what to do per file
 *   php scripts/changed_files.php ... --json           # for a program or an AI agent
 *   php scripts/changed_files.php --root <folder> ...  # look at another copy of WCC than this one
 *
 * WCC is a base: a site changes it to its needs. MANIFEST.sha256 holds the checksum of every file as it shipped, so the
 * difference is measured, not remembered. Nothing is written: this only reads and prints.
 *
 * With --new every file falls into one group:
 *   take    only the new package changed it         -> use the new file
 *   carry   only this site changed it               -> carry the site's file over
 *   merge   both changed it                         -> a person or an agent merges the two
 * A file that differs only in its line endings (a transfer in text mode does that) counts as unchanged.
 * The site's own data is never listed: uploads, _doc, backups, reports, ppr-exports, the install key and cert.crt.
 *
 * Exit 0 = the list was made, 2 = it could not be (no MANIFEST.sha256, a damaged package, a wrong option).
 */
require_once __DIR__ . '/../inc/cli_only.php';

/** @return array<string,string> path => sha256 as shipped */
function wcc_cf_manifest(string $root): array
{
    $file = $root . '/MANIFEST.sha256';
    if (!is_file($file)) { throw new RuntimeException("no MANIFEST.sha256 in $root - it comes with a release package and must stay in the folder"); }
    $out = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (!preg_match('/^([0-9a-f]{64})  (.+)$/', rtrim($line, "\r"), $m)) { throw new RuntimeException("$file has a line that is not a checksum: " . substr($line, 0, 80)); }
        $out[$m[2]] = $m[1];
    }
    if ($out === []) { throw new RuntimeException("$file is empty"); }
    return $out;
}

/** Is the file the one with this checksum? Line endings alone do not make it another file. */
function wcc_cf_same(string $file, ?string $sha): bool
{
    if ($sha === null || !is_file($file)) { return false; }
    $body = file_get_contents($file);
    if ($body === false) { throw new RuntimeException("cannot read $file"); }
    if (hash('sha256', $body) === $sha) { return true; }
    if (str_contains(substr($body, 0, 8000), "\0")) { return false; }   /* binary: every byte counts */
    $lf = str_replace("\r\n", "\n", $body);
    return hash('sha256', $lf) === $sha || hash('sha256', str_replace("\n", "\r\n", $lf)) === $sha;
}

/** @return list<string> every program file in the folder, without the site's own data and tools */
function wcc_cf_files(string $root): array
{
    $data = ['uploads', '_doc', 'backups', 'reports', 'ppr-exports', '.wcc_config', 'cert.crt'];   /* cert.crt: the site's own certificate, docs/LOCAL_HTTPS_SETUP.md */
    $tools = ['.git', '.svn', '.idea', '.vscode', 'node_modules'];
    $walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static function (SplFileInfo $f) use ($root, $data, $tools): bool {
            $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1);
            return !in_array($rel, $data, true) && !in_array($f->getFilename(), $tools, true);
        }
    ));
    $out = [];
    foreach ($walk as $f) {
        if ($f->isFile()) { $out[] = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1); }
    }
    return $out;
}

/** @return array<string,list<string>> */
function wcc_cf_compare(string $root, ?string $newRoot): array
{
    $written = ['MANIFEST.sha256' => true, 'README.txt' => true];   /* written by the build itself */
    $old = array_diff_key(wcc_cf_manifest($root), $written);
    $r = ['changed' => [], 'added' => [], 'removed' => []];
    foreach ($old as $path => $sha) {
        if (!is_file("$root/$path")) { $r['removed'][] = $path; }
        elseif (!wcc_cf_same("$root/$path", $sha)) { $r['changed'][] = $path; }
    }
    foreach (wcc_cf_files($root) as $path) {
        if (!isset($old[$path]) && !isset($written[$path])) { $r['added'][] = $path; }
    }

    if ($newRoot !== null) {
        $new = array_diff_key(wcc_cf_manifest($newRoot), $written);
        $broken = array_values(array_filter(array_keys($new), static fn(string $p): bool => !wcc_cf_same("$newRoot/$p", $new[$p])));
        if ($broken !== []) { throw new RuntimeException("the new package is not intact: " . count($broken) . " file(s) differ from its own list, first " . $broken[0]); }
        $mine = array_flip(array_merge($r['changed'], $r['added'], $r['removed']));
        $r += ['take' => [], 'carry' => [], 'merge' => []];
        foreach (array_keys($old + $new + $mine) as $path) {
            $path = (string)$path;
            $shipped = ($old[$path] ?? null) !== ($new[$path] ?? null);
            if (!isset($mine[$path])) {
                if ($shipped) { $r['take'][] = $path; }
                continue;
            }
            /* the site already has what the new package brings: nothing left to do */
            if (isset($new[$path]) ? wcc_cf_same("$root/$path", $new[$path]) : !is_file("$root/$path")) { continue; }
            $r[$shipped ? 'merge' : 'carry'][] = $path;
        }
    }
    foreach ($r as &$list) { sort($list); }
    return $r;
}

$opt = ['--root' => dirname(__DIR__), '--new' => null];
$json = false;
$args = array_slice($argv ?? [], 1);
while ($args !== []) {
    $a = array_shift($args);
    if ($a === '--json') { $json = true; }
    elseif (array_key_exists($a, $opt) && $args !== []) { $opt[$a] = array_shift($args); }
    else { fwrite(STDERR, "usage: php scripts/changed_files.php [--new <unpacked newer package>] [--root <WCC folder>] [--json]\n"); exit(2); }
}

try {
    foreach ($opt as $k => $dir) {
        if ($dir === null) { continue; }
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) { throw new RuntimeException("$k: there is no folder $dir"); }
        $opt[$k] = rtrim(str_replace('\\', '/', $real), '/');
    }
    $r = wcc_cf_compare((string)$opt['--root'], $opt['--new']);
} catch (RuntimeException $e) {
    fwrite(STDERR, 'changed files: ' . $e->getMessage() . "\n");
    exit(2);
}

if ($json) {
    echo json_encode(['root' => $opt['--root'], 'new' => $opt['--new']] + $r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
$titles = [
    'changed' => 'Changed by this site', 'added' => 'Added by this site', 'removed' => 'Removed by this site',
    'merge' => 'MERGE: this site and the new package both changed it', 'carry' => "CARRY OVER: only this site changed it",
    'take' => 'TAKE: only the new package changed it',
];
foreach ($titles as $k => $title) {
    if (!isset($r[$k])) { continue; }
    printf("%s: %d\n", $title, count($r[$k]));
    foreach ($r[$k] as $path) { echo "  $path\n"; }
}
exit(0);
