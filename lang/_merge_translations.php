<?php
require_once __DIR__ . '/../inc/cli_only.php';  // translation merge tool, not an HTTP endpoint
/**
 * Merge a batch of translations into the locale packs, refusing anything that would ship broken.
 *
 *   php lang/_merge_translations.php <dir-of-code.json-files> [--dry] [--manual]
 *
 * --manual merges into the manual's catalogs, lang/manual/<code>.json, which also keep their links, code and bold marks.
 *
 * Each <code>.json in the directory maps en keys to that locale's strings. For every one:
 *   - the key must exist in en.json (a typo'd key would be dead weight nobody notices);
 *   - the value must be non-empty;
 *   - every :placeholder in the English string must appear in the translation, and no new one -
 *     `Help, then hide for :days days` with :days dropped renders a sentence with no number in it,
 *     and one with :dias renders the literal word;
 *   - it must not contain markup unless the English does.
 * The pack is then rewritten in en.json's key order, so a diff of any pack against en lines up.
 * What each text was translated from is recorded under _audit/i18n/sources/: the day the English moves, the gate says so.
 *
 * Written 2026-09-27 for release-check finding R1: all 33 packs were missing the same 182 keys -
 * every string added since the packs were last filled (the master schedule, voiding, Quick Resolve
 * durations, the one-pass workflow). The UI fell back to English per key, so roughly a fifth of
 * every translated screen was English, and the pack checker had been failing the whole time
 * without anything running it.
 */

$dir = $argv[1] ?? '';
$dry = in_array('--dry', $argv, true);
$manual = in_array('--manual', $argv, true);
if ($dir === '' || !is_dir($dir)) { fwrite(STDERR, "usage: _merge_translations.php <dir> [--dry] [--manual]\n"); exit(2); }

$catalog = $manual ? 'manual' : 'app';
$home = __DIR__ . ($manual ? '/manual' : '');
$en = json_decode((string)file_get_contents($home . '/en.json'), true);
if (!is_array($en)) { fwrite(STDERR, "cannot read en.json\n"); exit(2); }

$record = dirname(__DIR__) . '/_audit/i18n/pass_lib.php';
if (is_file($record)) { require_once $record; }

$placeholders = static function (string $s): array {
    preg_match_all('/:[a-z_]+\b/', $s, $m);
    $p = $m[0];
    sort($p);
    return $p;
};
/* a manual text's marks: the link targets and the code stay exactly as they are, whatever the words around them */
$marks = static function (string $s): array {
    preg_match_all('/\]\(([^)\s]+)\)/', $s, $l);
    preg_match_all('/`([^`]+)`/', $s, $c);
    $links = $l[1];
    $code = $c[1];
    sort($links);
    sort($code);
    return [$links, $code];
};

$problems = 0;
$files = glob(rtrim($dir, '/\\') . '/*.json') ?: [];
foreach ($files as $file) {
    $code = basename($file, '.json');
    $pack = $home . '/' . $code . '.json';
    if ((!$manual && !is_file($pack)) || !is_file(__DIR__ . '/' . $code . '.json') || $code === 'en') { echo "$code: no such pack - skipped\n"; $problems++; continue; }

    $tr = json_decode((string)file_get_contents($file), true);
    if (!is_array($tr)) { echo "$code: batch is not valid JSON\n"; $problems++; continue; }
    $cur = is_file($pack) ? json_decode((string)file_get_contents($pack), true) : [];
    if (!is_array($cur)) { echo "$code: pack is not valid JSON\n"; $problems++; continue; }

    $bad = [];
    foreach ($tr as $k => $v) {
        if (!isset($en[$k]))                    { $bad[] = "$k: not an en key"; continue; }
        if (!is_string($v) || trim($v) === '') { $bad[] = "$k: empty"; continue; }
        if ($placeholders($en[$k]) !== $placeholders($v)) {
            $bad[] = "$k: placeholders " . implode(',', $placeholders($v)) . ' != ' . implode(',', $placeholders($en[$k]));
        }
        $tags = static function (string $s): array {
            preg_match_all('/<\/?[a-z][a-z0-9]*\b[^>]*>/i', $s, $m);
            $t = array_map(static fn($x) => strtolower((string)preg_replace('/\s+/', ' ', $x)), $m[0]);
            sort($t);
            return $t;
        };
        if ($tags($v) !== $tags($en[$k])) { $bad[] = "$k: markup differs from the English (" . implode(' ', $tags($v)) . ')'; }
        if (preg_match('/\s(on[a-z]+|style)\s*=|javascript:|<\s*script/i', $v)) { $bad[] = "$k: script, handler or style attribute"; }
        /* the guard brackets a machine-translation pass wraps protected terms in. 67 of them were
           shipped in the packs before this check existed, and rendered on screen verbatim. */
        if (preg_match('/[⟦⟧]|\{\{|\}\}/u', $v)) { $bad[] = "$k: translation-pipeline marker left in the text"; }
        if ($manual) {
            [$enLinks, $enCode] = $marks($en[$k]);
            [$trLinks, $trCode] = $marks($v);
            if ($enLinks !== $trLinks) { $bad[] = "$k: links " . implode(' ', $trLinks) . ' != ' . implode(' ', $enLinks); }
            if ($enCode !== $trCode) { $bad[] = "$k: code " . implode(' ', $trCode) . ' != ' . implode(' ', $enCode); }
            if (substr_count($v, '**') % 2 !== 0) { $bad[] = "$k: an unmatched ** bold mark"; }
        }
    }
    if ($bad) {
        echo "$code: REFUSED\n";
        foreach ($bad as $b) { echo "    $b\n"; }
        $problems += count($bad);
        continue;
    }

    $merged = [];
    foreach ($en as $k => $_) {
        if (isset($tr[$k]))       { $merged[$k] = $tr[$k]; }
        elseif (isset($cur[$k]))  { $merged[$k] = $cur[$k]; }
    }
    $missing = count(array_diff_key($en, $merged));
    $dropped = count(array_diff_key($cur, $en));   /* keys en no longer has */
    printf("%-6s +%d  -> %d/%d keys, %d missing, %d stale key(s) dropped%s\n",
        $code, count(array_diff_key($tr, $cur)), count($merged), count($en), $missing, $dropped, $dry ? '  (dry)' : '');
    if (!$dry) {
        file_put_contents($pack, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if (function_exists('wcc_pass_source_record')) { wcc_pass_source_record($catalog, $code, array_intersect_key($en, $tr)); }
    }
}

echo $problems === 0 ? "OK\n" : "$problems problem(s)\n";
exit($problems === 0 ? 0 : 1);
