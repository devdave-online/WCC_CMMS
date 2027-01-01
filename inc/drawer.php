<?php
/**
 * The drawer of the admin panels (OP-86, David 2026-10-17).
 *
 * WCC2.1's top-drawer module switcher, carried over to the admin panels with GROUP cards instead of modules:
 * a rail with a chip naming the open group; the drawer holds one card per group (icon, name, hint) and a search
 * at the bottom that lists the matching tools. Choosing a group closes the drawer and shows that group's tiles,
 * which stay in the page's own grid (so the Admin Panel's drag-to-reorder keeps working). The panel opens on the
 * person's last group; the very first time, on the group cards.
 *
 * One renderer for every panel: the CMMS Admin Panel and the PPR, PPCL and People & Competence panels.
 * Markup only - css/wcc-drawer.css styles it, js/wcc-drawer.js drives it. Strict CSP: no style or on* attribute,
 * accents by class, the tool list as escaped JSON in a data attribute (read back with JSON.parse, written with
 * textContent). No side effects on include.
 *
 *   wcc_drawer_assets()                      the CSS and JS a page adds to its head ($extra_css / $extra_head)
 *   wcc_drawer_render($scope, $groups, $tools, $gridId)
 *       $scope   storage name of the person's last group ('cmms', 'ppr', 'ppcl', 'pcm')
 *       $groups  [id => ['icon', 'title_key', 'hint_key', 'accent' (sky|amber|green|violet|slate|rose|teal)]],
 *                in display order
 *       $tools   [id => ['group', 'icon', 'title_key', 'desc_key', 'type' (link|modal), 'href' | 'modal']]: the
 *                tools this person may see; the page renders their tiles itself, each with data-drawer-group
 *       $gridId  the id of the element that holds those tiles
 */

require_once __DIR__ . '/i18n.php';

/** @return array{css: list<string>, head: string} */
function wcc_drawer_assets(): array
{
    $js = function_exists('wcc_asset') ? wcc_asset('/js/wcc-drawer.js') : '/js/wcc-drawer.js';
    $css = function_exists('wcc_asset') ? wcc_asset('/css/wcc-drawer.css') : '/css/wcc-drawer.css';
    return ['css' => [$css], 'head' => '<script src="' . htmlspecialchars($js, ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n"];
}

/**
 * The search text of a group: its name, hint and every tool's name and description, lower-cased - the drawer
 * filters on this in the browser, so the page carries no second copy of the tool list.
 *
 * @param array<string,mixed> $group
 * @param list<array{id:string,label:string,hint:string}> $items
 */
function wcc_drawer_search_text(string $id, array $group, array $items): string
{
    $parts = [$id, __((string)$group['title_key']), __((string)$group['hint_key'])];
    foreach ($items as $it) { $parts[] = $it['label']; $parts[] = $it['hint']; }
    $s = trim((string)preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

/**
 * @param array<string,array<string,mixed>> $groups
 * @param array<string,array<string,mixed>> $tools
 */
function wcc_drawer_render(string $scope, array $groups, array $tools, string $gridId): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $json = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $accents = ['sky', 'amber', 'green', 'violet', 'slate', 'rose', 'teal'];

    /* each group's tools, as the search needs them; a group with no tool for this person is not shown */
    $byGroup = [];
    foreach ($tools as $tid => $t) {
        $g = (string)($t['group'] ?? '');
        if (!isset($groups[$g])) { continue; }
        $item = ['id' => (string)$tid, 'label' => __((string)$t['title_key']), 'hint' => __((string)$t['desc_key'])];
        if (($t['type'] ?? '') === 'modal') { $item['modal'] = (string)$t['modal']; } else { $item['href'] = (string)($t['href'] ?? ''); }
        $byGroup[$g][] = $item;
    }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $rootId = 'wccDrawer-' . preg_replace('/[^a-z0-9_-]/i', '', $scope);

    $o  = '<div class="wcc-drawer-root" id="' . $e($rootId) . '" data-wcc-drawer="' . $e($scope) . '" data-drawer-user="' . $uid . '"'
        . ' data-drawer-grid="' . $e($gridId) . '" data-drawer-choose="' . $e(__('drawer.choose')) . '">' . "\n";
    $o .= '  <div class="wcc-drawer">' . "\n";
    $o .= '    <div class="wcc-drawer-panel" id="' . $e($rootId) . '-panel" role="region" aria-label="' . $e(__('drawer.areas')) . '" inert>' . "\n";
    $o .= '      <div class="wcc-drawer-head">' . $e(__('drawer.areas')) . '</div>' . "\n";
    $o .= '      <div class="wcc-drawer-grid">' . "\n";
    foreach ($groups as $gid => $g) {
        if (empty($byGroup[$gid])) { continue; }
        $acc = in_array($g['accent'] ?? '', $accents, true) ? $g['accent'] : 'slate';
        $n = count($byGroup[$gid]);
        /* the card is a button; the tool chips a search finds sit under it, not inside (no button in a button) */
        $o .= '        <div class="wcc-drawer-item acc-' . $e($acc) . '" data-group-id="' . $e($gid) . '"'
            . ' data-group-icon="' . $e($g['icon']) . '" data-group-title="' . $e(__((string)$g['title_key'])) . '" data-group-accent="' . $e($acc) . '"'
            . ' data-group-search="' . $e(wcc_drawer_search_text((string)$gid, $g, $byGroup[$gid])) . '"'
            . ' data-group-items="' . $e($json($byGroup[$gid])) . '">' . "\n";
        $o .= '          <button type="button" class="wcc-drawer-card" aria-pressed="false">' . "\n";
        $o .= '            <span class="wcc-drawer-card-icon" aria-hidden="true">' . $e($g['icon']) . '</span>' . "\n";
        $o .= '            <span class="wcc-drawer-card-text">' . "\n";
        $o .= '              <span class="wcc-drawer-card-title">' . $e(__((string)$g['title_key'])) . '</span>' . "\n";
        $o .= '              <span class="wcc-drawer-card-hint">' . $e(__((string)$g['hint_key'])) . '</span>' . "\n";
        $o .= '              <span class="wcc-drawer-card-count">' . $e(__n('drawer.tools', $n, ['n' => $n])) . '</span>' . "\n";
        $o .= '            </span>' . "\n";
        $o .= '            <span class="wcc-drawer-card-check" aria-hidden="true" hidden>✓</span>' . "\n";
        $o .= '          </button>' . "\n";
        $o .= '          <div class="wcc-drawer-hits" hidden></div>' . "\n";
        $o .= '        </div>' . "\n";
    }
    $o .= '      </div>' . "\n";
    $o .= '      <div class="wcc-drawer-search">' . "\n";
    $o .= '        <label class="wcc-drawer-search-label"><span aria-hidden="true">🔍</span>'
        . '<input type="search" class="wcc-drawer-search-input" autocomplete="off" spellcheck="false" enterkeyhint="search"'
        . ' placeholder="' . $e(__('drawer.search_placeholder')) . '" aria-label="' . $e(__('drawer.search_placeholder')) . '"></label>' . "\n";
    $o .= '        <p class="wcc-drawer-empty" hidden>' . $e(__('drawer.search_empty')) . '</p>' . "\n";
    $o .= '      </div>' . "\n";
    $o .= '    </div>' . "\n";
    $o .= '    <div class="wcc-drawer-handle">' . "\n";
    $o .= '      <div class="wcc-drawer-bar">' . "\n";
    $o .= '        <svg class="wcc-drawer-skin" aria-hidden="true" focusable="false" preserveAspectRatio="none">'
        . '<defs><linearGradient id="wccDrawerFill" x1="0" y1="0" x2="0" y2="1">'
        . '<stop offset="0%" class="skin-stop1"/><stop offset="100%" class="skin-stop2"/></linearGradient></defs>'
        . '<path class="skin-fill" d=""/><path class="skin-line" d=""/></svg>' . "\n";
    $o .= '        <div class="wcc-drawer-thin" aria-hidden="true"></div>' . "\n";
    $o .= '        <div class="wcc-drawer-bay"><div class="wcc-drawer-bay-cap" aria-hidden="true"></div><div class="wcc-drawer-bay-body">'
        . '<button type="button" class="wcc-drawer-chip" aria-haspopup="true" aria-expanded="false" aria-controls="' . $e($rootId) . '-panel"'
        . ' title="' . $e(__('drawer.open')) . '">'
        . '<span class="wcc-drawer-blob" aria-hidden="true"></span><span class="wcc-drawer-chip-icon" aria-hidden="true">🧭</span>'
        . '<span class="wcc-drawer-chip-label">' . $e(__('drawer.choose')) . '</span><span class="wcc-drawer-caret" aria-hidden="true">▾</span>'
        . '</button></div></div>' . "\n";
    $o .= '        <div class="wcc-drawer-thin" aria-hidden="true"></div>' . "\n";
    $o .= '      </div>' . "\n";
    $o .= '    </div>' . "\n";
    $o .= '  </div>' . "\n";
    $o .= '  <div class="wcc-drawer-backdrop" hidden></div>' . "\n";
    $o .= '</div>' . "\n";
    return $o;
}
