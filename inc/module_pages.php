<?php
/**
 * Page registries for the PPR and PPCL modules (the rebuild of 2026-10-13), on the pattern of inc/pcm.php.
 *
 * One list per module (inc/ppr.php, inc/ppcl.php) feeds both the sidebar (nav.php in that module's context) and
 * the landing tiles, so a page is linked from both places or from neither - and only once its file exists.
 * While the rebuild is under way an entry may name a `fallback`: the studio view that does the job today. It is
 * linked only when its file exists too (the query string is not part of the file).
 *
 * An entry: section, key (lang <module>.page.<key> and <key>_desc), href, icon, any_of (shown to holders of ANY of
 * these permissions), fallback (optional).
 */
require_once __DIR__ . '/../rbac.php';
require_once __DIR__ . '/i18n.php';

/**
 * @param list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}> $pages
 * @return list<array{section:string,key:string,href:string,icon:string,any_of:list<string>,fallback?:string}>
 *         the entries this user may open, each with the href that exists (the fallback while the page does not)
 */
function wcc_module_visible_pages(array $pages): array
{
    $root = dirname(__DIR__);
    $out = [];
    foreach ($pages as $p) {
        $allowed = false;
        foreach ($p['any_of'] as $perm) {
            if (can($perm)) { $allowed = true; break; }
        }
        if (!$allowed) { continue; }
        if (!is_file($root . (string)parse_url($p['href'], PHP_URL_PATH))) {
            $fallback = (string)($p['fallback'] ?? '');
            if ($fallback === '' || !is_file($root . (string)parse_url($fallback, PHP_URL_PATH))) { continue; }
            $p['href'] = $fallback;
        }
        $out[] = $p;
    }
    return $out;
}

/** Is this entry the page being served? */
function wcc_module_page_is_current(array $p): bool
{
    return (string)($_SERVER['PHP_SELF'] ?? '') === (string)parse_url($p['href'], PHP_URL_PATH);
}

/**
 * The sidebar's middle sections for a module: `.nav-section` headings and `a.wcc-nav-link` entries, as
 * _pcm/nav_sections.php prints them.
 *
 * @param list<string> $sections
 * @param list<array{section:string,key:string,href:string,icon:string}> $visible
 */
function wcc_module_nav_html(string $module, array $sections, array $visible): string
{
    $html = '';
    foreach ($sections as $section) {
        $items = array_values(array_filter($visible, static fn($p) => $p['section'] === $section));
        if ($items === []) { continue; }
        $html .= '<div class="nav-section">' . __e($module . '.section.' . $section) . "</div>\n";
        foreach ($items as $p) {
            $html .= '<a href="' . htmlspecialchars((string)$p['href'], ENT_QUOTES, 'UTF-8') . '" class="wcc-nav-link'
                   . (wcc_module_page_is_current($p) ? ' active' : '') . '">'
                   . '<span class="icon" aria-hidden="true">' . htmlspecialchars((string)$p['icon'], ENT_QUOTES, 'UTF-8') . '</span>'
                   . '<span class="text">' . __e($module . '.page.' . $p['key']) . "</span></a>\n";
        }
    }
    return $html;
}

/**
 * The landing page's tile grid, one heading per section (the overview section is the landing itself).
 *
 * @param list<string> $sections
 * @param list<array{section:string,key:string,href:string,icon:string}> $visible
 */
function wcc_module_tiles_html(string $module, array $sections, array $visible): string
{
    $html = '';
    foreach ($sections as $section) {
        if ($section === 'overview') { continue; }
        $tiles = array_values(array_filter($visible, static fn($p) => $p['section'] === $section));
        if ($tiles === []) { continue; }
        $html .= '<h2 class="pcm-section-title">' . __e($module . '.section.' . $section) . "</h2>\n<div class=\"pcm-grid\">\n";
        foreach ($tiles as $p) {
            $html .= '<a class="pcm-tile" href="' . htmlspecialchars((string)$p['href'], ENT_QUOTES, 'UTF-8') . '">'
                   . '<span class="icon" aria-hidden="true">' . htmlspecialchars((string)$p['icon'], ENT_QUOTES, 'UTF-8') . '</span>'
                   . '<h3>' . __e($module . '.page.' . $p['key']) . '</h3>'
                   . '<p>' . __e($module . '.page.' . $p['key'] . '_desc') . "</p></a>\n";
        }
        $html .= "</div>\n";
    }
    return $html;
}
