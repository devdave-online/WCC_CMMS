<?php
/**
 * A module's admin panel (OP-86, David 2026-10-17): PPR, PPCL and People & Competence each get one, in the drawer
 * style of the CMMS Admin Panel (inc/drawer.php). Opened with the module's manage key (ppr.manage, ppcl.manage,
 * pcm.manage); every tool on it keeps its own permission, so a tile shows only to someone who may open its page.
 *
 * A panel is built from two kinds of tool:
 *   - the module's OWN pages, named by their key in the module's page list (inc/ppr.php, inc/ppcl.php, inc/pcm.php):
 *     title and description come from <module>.page.<key>(_desc), the permission from the entry's any_of - the
 *     sidebar and the landing page read the same list, so the three cannot disagree;
 *   - LINKED tools owned by another module (the CMMS production lines, People & Competence roles, ...), shown with
 *     the link mark: hovering it says where the tool lives (David: "move to module, but have a special append icon
 *     with a LINK, upon hover explain where it is used besides its own place").
 * No side effects on include.
 */

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/drawer.php';

/**
 * The tools of a panel this person may open, as inc/drawer.php takes them.
 *
 * @param list<array<string,mixed>> $visible the module's pages this person may open (ppr_visible_pages() ...; each
 *                                          module passes its own, since People & Competence has a trainer rule)
 * @param list<array<string,mixed>> $spec    in display order: ['group' => g, 'page' => key] for an own page, or
 *                                           ['group' => g, 'id' => id, 'href' => .., 'icon' => .., 'title_key' => ..,
 *                                            'desc_key' => .., 'any_of' => [perms], 'lives_key' => lang key] for a link
 * @return array<string,array<string,mixed>>
 */
function wcc_module_panel_tools(string $module, array $visible, array $spec): array
{
    $byKey = [];
    foreach ($visible as $p) { $byKey[$p['key']] = $p; }
    $tools = [];
    foreach ($spec as $s) {
        if (isset($s['page'])) {
            $p = $byKey[$s['page']] ?? null;
            if ($p === null) { continue; }   /* not this person's, or the page is not on disk */
            $tools[$module . '_' . $p['key']] = ['group' => $s['group'], 'type' => 'link', 'icon' => $p['icon'], 'href' => $p['href'],
                'title_key' => $module . '.page.' . $p['key'], 'desc_key' => $module . '.page.' . $p['key'] . '_desc'];
            continue;
        }
        $may = false;
        foreach ((array)($s['any_of'] ?? []) as $perm) {
            if (function_exists('can') && can((string)$perm)) { $may = true; break; }
        }
        if (!$may) { continue; }
        $tools[(string)$s['id']] = ['group' => $s['group'], 'type' => 'link', 'icon' => $s['icon'], 'href' => $s['href'],
            'title_key' => $s['title_key'], 'desc_key' => $s['desc_key'], 'lives_key' => $s['lives_key'] ?? null];
    }
    return $tools;
}

/**
 * The drawer and the tile grid of a module panel. Groups with no tool for this person are left out of both.
 *
 * @param array<string,array<string,mixed>> $groups  as inc/drawer.php takes them
 * @param array<string,array<string,mixed>> $tools   from wcc_module_panel_tools()
 */
function wcc_module_panel_html(string $module, array $groups, array $tools): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $gridId = $module . 'PanelGrid';
    $html = wcc_drawer_render($module, $groups, $tools, $gridId);
    $html .= '<main class="dashboard-container pcm-wrap">' . "\n";
    $html .= '    <header class="pcm-head"><h1>' . __e($module . '.page.admin_panel') . '</h1><p>' . __e($module . '.page.admin_panel_desc') . "</p></header>\n";
    if ($tools === []) {
        $html .= '    <p class="pcm-empty">' . __e('drawer.panel_empty') . "</p>\n";
    }
    $html .= '    <div class="pcm-grid" id="' . $e($gridId) . '">' . "\n";
    foreach ($tools as $id => $t) {
        $linked = !empty($t['lives_key']);
        $html .= '        <a class="pcm-tile' . ($linked ? ' wcc-drawer-shared' : '') . '" href="' . $e($t['href']) . '" data-tile-id="' . $e($id) . '" data-drawer-group="' . $e($t['group']) . '">';
        if ($linked) {
            $note = __((string)$t['lives_key']);
            $html .= '<span class="wcc-drawer-shared-mark" title="' . $e($note) . '">🔗<span class="visually-hidden"> ' . $e($note) . '</span></span>';
        }
        $html .= '<span class="icon" aria-hidden="true">' . $e($t['icon']) . '</span>'
               . '<h3>' . __e((string)$t['title_key']) . '</h3>'
               . '<p>' . __e((string)$t['desc_key']) . "</p></a>\n";
    }
    $html .= "    </div>\n</main>\n";
    return $html;
}
