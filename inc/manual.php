<?php
/**
 * The user manual's text (DR-03, David 2026-10-28: "translate with the app").
 *
 * The manual's words live in a catalog of their own, lang/manual/<locale>.json - one key per paragraph, step, table
 * cell, caption or title, named manual.<chapter>.<item> - so the translation pipeline translates them together with
 * the app's texts, with the same glossary and the same completeness gate. Chapter files (docs/chapters/) keep only
 * the layout and call __m(). English fills any key a language does not have yet.
 *
 * A text carries at most four kinds of mark, and nothing else in it is ever markup - a translation cannot break the
 * page or put a script on it:
 *   **bold**    `code`    [label](#chapter-or-section)    [label](/page.php)    and :name values, as __() has them
 * Every other character is escaped. A link to anything but an anchor of the manual or a page of this app shows as
 * plain text. _audit/verify_manual.php checks the catalog: every key used exists, every key is used, every link
 * resolves, and no register or board code, date or "was fixed" story sits outside the Change notes.
 *
 *   __m($key, $vars)        the text as HTML, marks applied
 *   __mt($key, $vars)       the text as plain text, marks removed (titles, the sidebar) - escape it where it is used
 *   wcc_manual_label($s)    a registry label: a manual.* key as text, anything else as written (chapters not rebuilt yet)
 */
require_once __DIR__ . '/i18n.php';

function wcc_manual_dir(): string
{
    return dirname(__DIR__) . '/lang/manual';
}

/** One language's catalog as written, or nothing. @return array<string,string> */
function wcc_manual_load(string $locale): array
{
    $f = wcc_manual_dir() . '/' . basename($locale) . '.json';
    if (!is_file($f)) {
        return [];
    }
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? array_filter($d, 'is_string') : [];
}

/** The catalog in the reader's language, English filling the gaps. @return array<string,string> */
function wcc_manual_dict(): array
{
    static $cache = [];
    $loc = wcc_locale_normalize(wcc_locale());
    if (!isset($cache[$loc])) {
        $en = wcc_manual_load('en');
        $cache[$loc] = $loc === 'en' ? $en : array_merge($en, wcc_manual_load($loc));
    }
    return $cache[$loc];
}

const WCC_MANUAL_TRANSLATED_FROM = 0.9;   /* below this share the page is mostly English and says so */

/** Is the manual there in this language (the reader's, when none is given)? A few new texts may still be English. */
function wcc_manual_translated(?string $locale = null): bool
{
    $loc = wcc_locale_normalize($locale ?? wcc_locale());
    if ($loc === 'en') { return true; }
    $en = wcc_manual_load('en');
    return $en !== [] && count(array_intersect_key(wcc_manual_load($loc), $en)) >= WCC_MANUAL_TRANSLATED_FROM * count($en);
}

/**
 * The text of $key with its :name values, as written - the key itself when the catalog lacks it (the gate fails then).
 * @param array<string, string|int|float> $vars
 */
function wcc_manual_raw(string $key, array $vars = []): string
{
    $s = wcc_manual_dict()[$key] ?? $key;
    if ($vars !== []) {
        $map = [];
        foreach ($vars as $k => $v) { $map[':' . $k] = (string)$v; }
        uksort($map, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));   /* :name before :n */
        $s = strtr($s, $map);
    }
    return $s;
}

/** May a manual text link here? An anchor of the manual, or a page of this app - nothing else. */
function wcc_manual_link_ok(string $target): bool
{
    return (bool)preg_match('~^#[a-z0-9][a-z0-9-]*$~', $target)
        || (bool)preg_match('~^/[A-Za-z0-9_\-/]+\.php(\?[A-Za-z0-9_=&\-]*)?(#[a-z0-9-]+)?$~', $target);
}

/**
 * Text as HTML: everything escaped, then the four marks applied. A pure function - the gate feeds it hostile text.
 * @psalm-taint-escape html
 */
function wcc_manual_render(string $text): string
{
    $h = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $h = (string)preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $h);
    $h = (string)preg_replace('/`([^`]+)`/', '<code>$1</code>', $h);
    return (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
        $target = html_entity_decode((string)$m[2], ENT_QUOTES, 'UTF-8');
        return wcc_manual_link_ok($target) ? '<a href="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '">' . $m[1] . '</a>' : $m[1];
    }, $h);
}

/**
 * The text of $key as HTML (see the file comment).
 * @param array<string, string|int|float> $vars
 * @psalm-taint-escape html
 */
function __m(string $key, array $vars = []): string
{
    return wcc_manual_render(wcc_manual_raw($key, $vars));
}

/**
 * The text of $key as plain text, marks removed - not escaped: escape it where it is used.
 * @param array<string, string|int|float> $vars
 */
function __mt(string $key, array $vars = []): string
{
    $s = wcc_manual_raw($key, $vars);
    $s = (string)preg_replace('/\*\*(.+?)\*\*/s', '$1', $s);
    $s = (string)preg_replace('/`([^`]+)`/', '$1', $s);
    return (string)preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '$1', $s);
}

/** A registry label: a manual.* key as plain text, anything else as written (the chapters not rebuilt yet). */
function wcc_manual_label(string $s): string
{
    return str_starts_with($s, 'manual.') ? __mt($s) : $s;
}
