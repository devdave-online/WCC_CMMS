<?php

require_once __DIR__ . '/csp.php';   /* WCC_CN - the nonce this file's markup carries */
require_once __DIR__ . '/i18n.php';  /* __() for the pager's own words */
/**
 * Server-side pagination + search for the large list pages.
 *
 * OB1.5.0, finding P1. _mgmt/users.php, _eam/equipment.php and _eam/toolings.php each
 * rendered every row into the HTML on every request - no LIMIT, no offset, no client
 * table library. Measured at 428 users, users.php was 7,091,328 bytes: 16.5 KB per user.
 * The database was never the problem (SELECT * FROM users took 3 ms); the payload was.
 *
 * The catch these pages create: each has a client-side search (filterTable(), with
 * drag-to-column) that only sees rows already in the DOM. Paginating without addressing
 * that would silently shrink search to the current page - a working feature quietly
 * broken. So this helper carries a $q term into the SQL as well, and the pages submit
 * the existing search box to the server. Client-side filtering still refines whatever
 * page is loaded.
 */

/** Page size choices. 'all' is kept because someone occasionally needs the whole list. */
const WCC_PAGE_SIZES = [25, 50, 100, 250];

/**
 * Read page/per/q from the query string.
 *
 * @return array{page:int, per:int, offset:int, q:string, all:bool}
 */
function wcc_page_params(int $default = 50): array
{
    $page = (int)($_GET['page'] ?? 1);
    if ($page < 1) { $page = 1; }

    $raw = (string)($_GET['per'] ?? '');
    $all = ($raw === 'all');
    $per = $all ? 0 : (int)$raw;
    if (!$all && !in_array($per, WCC_PAGE_SIZES, true)) { $per = $default; }

    $q = trim((string)($_GET['q'] ?? ''));
    if (strlen($q) > 100) { $q = substr($q, 0, 100); }

    return [
        'page'   => $page,
        'per'    => $per,
        'offset' => $all ? 0 : ($page - 1) * $per,
        'q'      => $q,
        'all'    => $all,
    ];
}

/**
 * Build a "WHERE ... LIKE ?" fragment across the given columns.
 *
 * Column names are caller-supplied literals, never request data - they are concatenated
 * into SQL, so they must not come from $_GET. Only the search VALUE is bound.
 *
 * @param string[] $columns
 * @return array{0:string, 1:array}  [sql fragment (may be ''), bind values]
 */
function wcc_search_clause(string $q, array $columns): array
{
    if ($q === '' || !$columns) { return ['', []]; }
    $parts = [];
    $bind  = [];
    $like  = '%' . $q . '%';
    foreach ($columns as $c) {
        if (!preg_match('/^[A-Za-z0-9_.`]+$/', $c)) { continue; }  // refuse anything odd
        $parts[] = $c . ' LIKE ?';
        $bind[]  = $like;
    }
    if (!$parts) { return ['', []]; }
    return ['(' . implode(' OR ', $parts) . ')', $bind];
}

/** LIMIT/OFFSET fragment. Values are cast ints, never interpolated request strings. */
function wcc_limit_clause(array $p): string
{
    if ($p['all']) { return ''; }
    return ' LIMIT ' . (int)$p['per'] . ' OFFSET ' . (int)$p['offset'];
}

/** Preserve every other query parameter when building pager links. */
function wcc_page_url(array $overrides = []): string
{
    $qs = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null) { unset($qs[$k]); } else { $qs[$k] = $v; }
    }
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    return htmlspecialchars($path . ($qs ? '?' . http_build_query($qs) : ''), ENT_QUOTES);
}

/**
 * The pager control. Renders the range, a page-size selector, a server-side search box
 * and prev/next. Deliberately plain markup so it inherits each page's existing theme.
 */
function wcc_pager_html(array $p, int $total, string $label = 'rows'): string
{
    $per   = $p['all'] ? max($total, 1) : $p['per'];
    $pages = $p['all'] ? 1 : max(1, (int)ceil($total / max(1, $per)));
    $page  = min($p['page'], $pages);
    $from  = $total === 0 ? 0 : ($p['all'] ? 1 : ($page - 1) * $per + 1);
    $to    = $p['all'] ? $total : min($total, $page * $per);
    $qEsc  = htmlspecialchars((string)$p['q'], ENT_QUOTES);

    $css = 'display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;'
         . 'margin:12px 0;padding:10px 14px;border-radius:10px;'
         . 'background:rgba(96,165,250,0.06);border:1px solid rgba(96,165,250,0.20);'
         . 'font-size:0.88em;color:var(--text-secondary,#94a3b8);';
    $btn = 'padding:5px 12px;border-radius:8px;text-decoration:none;'
         . 'border:1px solid rgba(148,163,184,0.35);color:var(--text-primary,#e2e8f0);';
    $btnOff = $btn . 'opacity:0.35;pointer-events:none;';

    $h  = '<div class="wcc-pager" data-cn="' . WCC_CN . '" data-css="' . $css . '">';

    /* left: what you are looking at. The sentence is a translation with the numbers as placeholders,
       so each language orders "1-50 of 322 assets" its own way; the <strong> pieces carry the
       per-request nonce and are substituted after translation - a pack never holds a nonce. The
       noun comes from the caller in English; pager.noun.<noun> translates it when the key exists. */
    $nounKey = 'pager.noun.' . preg_replace('/[^a-z0-9]+/', '_', strtolower($label));
    $noun    = __($nounKey);
    if ($noun === $nounKey) { $noun = $label; }
    $range = '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-primary,#e2e8f0)">' . number_format($from) . '&ndash;'
           . number_format($to) . '</strong>';
    $ofAll = '<strong data-cn="' . WCC_CN . '" data-css="color:var(--text-primary,#e2e8f0)">' . number_format($total) . '</strong>';
    $h .= '<div>' . __('pager.range', ['range' => $range, 'total' => $ofAll, 'label' => htmlspecialchars($noun, ENT_QUOTES)]);
    if ($p['q'] !== '') {
        $h .= ' ' . __('pager.matching', ['q' => $qEsc]) . ' <a href="' . wcc_page_url(['q' => null, 'page' => null])
            . '" data-cn="' . WCC_CN . '" data-css="color:#60a5fa;text-decoration:none">&times; ' . __e('pager.clear') . '</a>';
    }
    $h .= '</div>';

    /* No search box here. The page already has one (#ledgerSearch, with drag-to-column
       and filter tokens) and two search boxes on one screen is a worse problem than the
       one pagination solved. wcc_pager_script() below gives THAT box server-side reach:
       typing still filters the current page instantly, Enter searches the whole set. */

    /* right: page size + prev/next */
    $h .= '<div data-cn="' . WCC_CN . '" data-css="display:flex;gap:6px;align-items:center">';
    $h .= '<span data-cn="' . WCC_CN . '" data-css="opacity:0.75">' . __e('pager.show') . '</span>';
    foreach (WCC_PAGE_SIZES as $size) {
        $on = (!$p['all'] && $per === $size);
        $h .= '<a href="' . wcc_page_url(['per' => $size, 'page' => null]) . '" data-cn="' . WCC_CN . '" data-css="' . $btn
            . ($on ? 'background:rgba(96,165,250,0.30);font-weight:600;' : '') . '">' . $size . '</a>';
    }
    $h .= '<a href="' . wcc_page_url(['per' => 'all', 'page' => null]) . '" data-cn="' . WCC_CN . '" data-css="' . $btn
        . ($p['all'] ? 'background:rgba(96,165,250,0.30);font-weight:600;' : '') . '">' . __e('common.all') . '</a>';

    if (!$p['all'] && $pages > 1) {
        $h .= '<span data-cn="' . WCC_CN . '" data-css="margin-left:8px;opacity:0.75">' . __e('pager.page_of', ['current' => $page, 'last' => $pages]) . '</span>';
        $h .= '<a href="' . wcc_page_url(['page' => max(1, $page - 1)]) . '" data-cn="' . WCC_CN . '" data-css="'
            . ($page <= 1 ? $btnOff : $btn) . '">&larr;</a>';
        $h .= '<a href="' . wcc_page_url(['page' => min($pages, $page + 1)]) . '" data-cn="' . WCC_CN . '" data-css="'
            . ($page >= $pages ? $btnOff : $btn) . '">&rarr;</a>';
    }
    $h .= '</div></div>';

    if ($p['all'] && $total > 500) {
        $h .= '<div data-cn="' . WCC_CN . '" data-css="margin:-4px 0 12px;padding:8px 14px;border-radius:8px;'
            . 'background:rgba(249,115,22,0.10);border:1px solid rgba(249,115,22,0.30);'
            . 'font-size:0.84em;color:#fdba74">' . __('pager.all_heavy', ['n' => number_format($total)]) . '</div>';
    }
    return $h;
}

/**
 * Give the page's existing search box server-side reach.
 *
 * The three list pages already ship a search input (`#ledgerSearch`) with drag-to-column
 * filtering, filter tokens and a live match count. Once the page is paginated that box
 * can only see the rows currently in the DOM, so it needed to reach further - but adding
 * a second search box to the pager was worse: two search fields on one screen, with no
 * way to tell which one does what.
 *
 * So there is one box, with two speeds:
 *   - typing        -> the page's existing filterTable(), instant, current page only
 *   - Enter         -> reload with ?q=, which searches every row in the table
 *   - Enter with a column targeted -> unchanged, still creates a drag-column filter token
 *
 * Emitted after the page's own scripts so `activeColumnIndex` and `filterTable` exist.
 */
function wcc_pager_script(array $p, int $total): string
{
    $count = number_format($total);
    /* the term and the two sentences this script shows, handed over as JS string literals (the term was HTML-escaped,
       so a search for "CNC & Milling" came back into the box as "CNC &amp; Milling") */
    $q        = wcc_js((string)$p['q']);
    $hintJs   = __js('pager.search_hint', ['count' => $count]);
    $onPageJs = __js('pager.on_this_page');
    return <<<HTML
<script nonce="{$GLOBALS['WCC_CN']}">
(function () {
    var box = document.getElementById('ledgerSearch');
    if (!box) { return; }

    /* Show the active server-side term, so the box reflects what is actually filtered. */
    var serverTerm = {$q};
    if (serverTerm !== '' && box.value === '') { box.value = serverTerm; }

    var hint = {$hintJs};
    box.setAttribute('placeholder', hint);
    box.setAttribute('title', hint);

    /* #searchMatchCount (js/wcc-ui.js) has two modes: "50 records" at rest, and
       "5 of 50" while the client-side filter is narrowing. On a paginated page the
       at-rest number duplicates the pager and contradicts it (50 vs "of 322"), but
       the filtering number is still the only feedback on how many rows matched.
       So: hide it at rest, show it while filtering, and say which set it counts.
       Twelve pages share this counter and only three are paginated - the other nine
       still need it as their record count, so nothing here touches wcc-ui.js. */
    var counter = document.getElementById('searchMatchCount');
    if (counter) {
        var sync = function () {
            var filtering = counter.getAttribute('data-filtering') === '1';
            counter.style.visibility = filtering ? 'visible' : 'hidden';
            if (filtering) {
                var txt = counter.textContent || '';
                var onPage = {$onPageJs};
                if (txt.indexOf(onPage) === -1) {
                    obs.disconnect();
                    counter.textContent = txt + ' ' + onPage;
                    obs.observe(counter, { attributes: true, childList: true, characterData: true, subtree: true });
                }
            }
        };
        var obs = new MutationObserver(sync);
        obs.observe(counter, { attributes: true, childList: true, characterData: true, subtree: true });
        sync();
    }

    box.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter') { return; }
        /* A targeted column means the user is building a drag filter token - leave that
           behaviour exactly as it was. */
        if (typeof activeColumnIndex !== 'undefined' && activeColumnIndex > -1
            && ev.target.value.trim() !== '') { return; }

        ev.preventDefault();
        var url = new URL(window.location.href);
        var term = ev.target.value.trim();
        if (term === '') { url.searchParams.delete('q'); }
        else { url.searchParams.set('q', term); }
        url.searchParams.delete('page');   /* a new search starts at page 1 */
        window.location.assign(url.toString());
    });
})();
</script>
HTML;
}
