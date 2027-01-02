/* ==========================================================================
   WCC CMMS — Shared UI Behavior  v2.1
   --------------------------------------------------------------------------
   Loaded once (deferred) by inc/head.php, or by nav.php's fallback shell for
   pages not yet migrated. All public functions live on window because pages
   call them from inline on* attributes.

   Sections:
     1. Theme (light/dark toggle — the ONLY theming layer)
     2. Sidebar (collapse/expand, mobile drawer, active-link pointer)
     3. Accordion rows (delegated)
     4. Scroll-to-top
     5. Modals (wcc-modal system + About modal helpers)
     6. Toasts
     7. Guarded legacy shims (filterTable etc. — page-local copies win
        until each page migrates to the shared versions)
   ========================================================================== */
'use strict';

/* ==========================================================================
   0. CSRF (session-cookie mutations)
   window.WCC_CSRF / <meta name="csrf-token"> is set by inc/head.php.
   ========================================================================== */
function wccCsrfToken() {
    if (typeof window.WCC_CSRF === 'string' && window.WCC_CSRF) return window.WCC_CSRF;
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? (m.getAttribute('content') || '') : '';
}

/** Headers for JSON fetch mutations (includes X-CSRF-Token). */
function wccJsonHeaders(extra) {
    var h = {
        'Content-Type': 'application/json',
        'X-CSRF-Token': wccCsrfToken()
    };
    if (extra) {
        for (var k in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, k)) h[k] = extra[k];
        }
    }
    return h;
}

/** Shallow-clone a payload object and attach csrf for JSON body consumers. */
function wccWithCsrf(payload) {
    var o = payload && typeof payload === 'object' ? Object.assign({}, payload) : {};
    o.csrf = wccCsrfToken();
    return o;
}

window.wccCsrfToken = wccCsrfToken;
window.wccJsonHeaders = wccJsonHeaders;
window.wccWithCsrf = wccWithCsrf;

/* ==========================================================================
   0b. HTML escape (DOM XSS defence for innerHTML sinks)
   ========================================================================== */
function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}
window.escapeHtml = escapeHtml;

/* ==========================================================================
   0c. Table column filter text (drag-to-column search)
   --------------------------------------------------------------------------
   Badge cells like "CLASS A" break substring search: query "A" or "C" matches
   every row because those letters appear inside "CLASS". Pages should set
   data-search="|A|CRITICAL|CLASS A|" on the <td>; this helper:
     - exact token match for short queries (e.g. A, B, C)
     - substring match on the data-search / text for longer queries
   Falls back to visible textContent when data-search is absent.
   ========================================================================== */
function wccTableCellMatches(cell, query) {
    if (!cell) return false;
    var q = String(query == null ? '' : query).toUpperCase().trim();
    if (!q) return true;
    var ds = cell.getAttribute ? cell.getAttribute('data-search') : null;
    if (ds) {
        var hay = String(ds).toUpperCase();
        // Token form: |A|CRITICAL|CLASS A|
        if (hay.indexOf('|' + q + '|') !== -1) return true;
        // Multi-char / phrase (e.g. "CLASS A", "CRITICAL")
        if (q.length >= 2 && hay.indexOf(q) !== -1) return true;
        return false;
    }
    var txt = (cell.textContent || cell.innerText || '').toUpperCase();
    return txt.indexOf(q) !== -1;
}
window.wccTableCellMatches = wccTableCellMatches;

/* ==========================================================================
   0d. Search match count (drag-to-column / ledger search)
   --------------------------------------------------------------------------
   Pages with #ledgerSearch + #activeFiltersArea should include:
     <span id="searchMatchCount" class="search-match-count" aria-live="polite"></span>
   as the last child of #activeFiltersArea. filterTable() updates it after
   showing/hiding parent rows. Token chips must insert before the count.
   ========================================================================== */

/** Keep match-count rightmost when appending a filter-token chip. */
function wccAppendFilterToken(area, tokenEl) {
    if (!area || !tokenEl) return;
    var count = document.getElementById('searchMatchCount');
    if (count && count.parentNode === area) {
        area.insertBefore(tokenEl, count);
    } else {
        area.appendChild(tokenEl);
    }
}
window.wccAppendFilterToken = wccAppendFilterToken;

/**
 * Set #searchMatchCount label.
 * @param {number} visible
 * @param {number} total
 * @param {boolean} [filtering]
 */
function wccUpdateSearchMatchCount(visible, total, filtering) {
    var el = document.getElementById('searchMatchCount');
    if (!el) return;
    total = total | 0;
    visible = visible | 0;
    if (filtering === undefined || filtering === null) {
        filtering = visible !== total;
    }
    if (filtering) {
        el.textContent = (typeof t === 'function')
            ? t('search.n_of_total', { visible: visible, total: total })
            : (visible + ' of ' + total);
        el.setAttribute('data-filtering', '1');
    } else {
        /* "1 records" on every list page until 2026-10-15 - a count needs the plural helper */
        el.textContent = (typeof tn === 'function')
            ? tn('search.n_records_count', total, { total: total })
            : (total + (total === 1 ? ' record' : ' records'));
        el.setAttribute('data-filtering', '0');
    }
}
window.wccUpdateSearchMatchCount = wccUpdateSearchMatchCount;

/**
 * Count rows whose style.display is not 'none' and update the match label.
 * @param {HTMLCollection|NodeList|Array} rows
 * @param {boolean} filtering
 * @param {{skipSingleCell?: boolean}} [opts] skip empty-state colspan rows
 */
function wccRefreshSearchMatchCount(rows, filtering, opts) {
    opts = opts || {};
    if (!rows) {
        wccUpdateSearchMatchCount(0, 0, !!filtering);
        return;
    }
    var total = 0;
    var visible = 0;
    var n = rows.length;
    for (var i = 0; i < n; i++) {
        var r = rows[i];
        if (!r) continue;
        if (opts.skipSingleCell && r.children && r.children.length === 1) continue;
        if (r.closest && r.closest('thead')) continue;
        total++;
        if (!r.style || r.style.display !== 'none') visible++;
    }
    wccUpdateSearchMatchCount(visible, total, filtering);
}
window.wccRefreshSearchMatchCount = wccRefreshSearchMatchCount;

/**
 * Per-tab view state for list pages (search text, filter tokens, dropdowns, scroll, expanded rows).
 * sessionStorage: it survives a reload, a redirect after a save and coming back from another page,
 * and dies with the tab - no stale filter greets anyone tomorrow. Every call is a no-op when storage
 * is unavailable (private mode, blocked site data). First user: _eam/setup_vault_equipment.php (F012).
 *
 * @param {string} key storage key, e.g. 'wcc_vault_equip_view'
 * @param {object} state a plain, JSON-serialisable object
 */
function wccSaveViewState(key, state) {
    try { sessionStorage.setItem(key, JSON.stringify(state)); } catch (e) { /* storage blocked or full */ }
}
window.wccSaveViewState = wccSaveViewState;

/**
 * @param {string} key the key wccSaveViewState() wrote
 * @returns {object|null} the stored object, or null when absent, unreadable or not an object
 */
function wccLoadViewState(key) {
    try {
        var raw = sessionStorage.getItem(key);
        if (!raw) return null;
        var parsed = JSON.parse(raw);
        return (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) ? parsed : null;
    } catch (e) { return null; }
}
window.wccLoadViewState = wccLoadViewState;

/** Forget a stored view state (a page's "Clear filters"). */
function wccClearViewState(key) {
    try { sessionStorage.removeItem(key); } catch (e) { /* storage blocked */ }
}
window.wccClearViewState = wccClearViewState;

/* ==========================================================================
   1. THEME
   ========================================================================== */

/* One-time cleanup: the removed Theme Lab persisted custom colors here.
   Clearing it makes the stylesheet tokens authoritative again. */
try { localStorage.removeItem('wcc_theme_prefs'); } catch (e) { /* private mode */ }

function wccCurrentTheme() {
    return document.documentElement.classList.contains('light-theme') ? 'light' : 'dark';
}

function wccUpdateThemeToggleUI() {
    var isLight = wccCurrentTheme() === 'light';
    var btn = document.getElementById('wccThemeToggle');
    if (!btn) return;
    var icon = document.getElementById('wccThemeIcon');
    var label = document.getElementById('wccThemeLabel');
    if (icon) icon.textContent = isLight ? '☀️' : '🌙'; /* ☀️ / 🌙 */
    if (label) {
        if (typeof t === 'function') {
            label.textContent = isLight ? t('nav.theme_light') : t('nav.theme_dark');
        } else {
            label.textContent = isLight ? 'Theme: Light' : 'Theme: Dark';
        }
    }
    btn.setAttribute('aria-pressed', isLight ? 'true' : 'false');
    var switchTitle = (typeof t === 'function') ? t('nav.switch_theme') : (isLight ? 'Switch to dark theme' : 'Switch to light theme');
    btn.setAttribute('title', switchTitle);
}

function toggleTheme() {
    var isLight = document.documentElement.classList.toggle('light-theme');
    if (document.body) document.body.classList.toggle('light-theme', isLight);
    try { localStorage.setItem('wcc-theme', isLight ? 'light' : 'dark'); } catch (e) {}
    wccUpdateThemeToggleUI();
    /* Charts and other listeners can re-skin on this event */
    window.dispatchEvent(new CustomEvent('wcc:themechange', { detail: { theme: isLight ? 'light' : 'dark' } }));
}

document.addEventListener('DOMContentLoaded', wccUpdateThemeToggleUI);

/* ==========================================================================
   2. SIDEBAR
   ========================================================================== */
function applySidebarState(isInitialLoad) {
    var sidebar = document.getElementById('wccSidebar');
    if (!sidebar) return;
    var backdrop = document.getElementById('sidebarBackdrop');

    if (window.innerWidth <= 768) {
        sidebar.classList.remove('open');
        if (backdrop) backdrop.classList.remove('show');
        document.body.style.marginLeft = '0px';
        return;
    }

    var shouldBeOpen = localStorage.getItem('sidebarState') === 'open';

    if (isInitialLoad) {
        if (window.__sidebarSnapStyle) {
            window.__sidebarSnapStyle.remove();
            window.__sidebarSnapStyle = null;
        }
        document.body.style.transition = 'none';
        sidebar.style.transition = 'none';
    }

    if (shouldBeOpen) {
        sidebar.classList.add('open');
        document.body.style.marginLeft = '240px';
    } else {
        sidebar.classList.remove('open');
        document.body.style.marginLeft = '60px';
    }
    if (backdrop) backdrop.classList.remove('show');

    if (isInitialLoad) {
        void document.body.offsetHeight; /* reflow: snap without animating */
        document.body.style.transition = '';
        sidebar.style.transition = '';
    }
}

function toggleSidebar() {
    var sidebar = document.getElementById('wccSidebar');
    if (!sidebar) return;
    var backdrop = document.getElementById('sidebarBackdrop');
    var isMobile = window.innerWidth <= 768;

    if (sidebar.classList.contains('open')) {
        sidebar.classList.remove('open');
        document.body.style.marginLeft = isMobile ? '0px' : '60px';
        if (backdrop) backdrop.classList.remove('show');
        if (!isMobile) localStorage.setItem('sidebarState', 'closed');
    } else {
        sidebar.classList.add('open');
        document.body.style.marginLeft = isMobile ? '0px' : '240px';
        if (backdrop && isMobile) backdrop.classList.add('show');
        if (!isMobile) localStorage.setItem('sidebarState', 'open');
    }
    window.dispatchEvent(new Event('resize')); /* charts re-measure */
}

document.addEventListener('DOMContentLoaded', function () {
    applySidebarState(true);

    /* Re-evaluate when crossing the mobile breakpoint */
    var lastMobile = window.innerWidth <= 768;
    window.addEventListener('resize', function () {
        var nowMobile = window.innerWidth <= 768;
        if (nowMobile !== lastMobile) {
            lastMobile = nowMobile;
            applySidebarState(false);
        }
    });

    /* Active-link anchored pointer (hover preview, settles on active) */
    var navLinks = document.querySelectorAll('.wcc-nav-link');
    var selectedLink = document.querySelector('.wcc-nav-link.active');
    var setAnchorOnSelected = function () {
        if (selectedLink) selectedLink.style.anchorName = '--selected';
    };
    setAnchorOnSelected();
    navLinks.forEach(function (link) {
        var start = function () {
            if (link !== selectedLink) {
                if (selectedLink) selectedLink.style.anchorName = '';
                link.style.anchorName = '--selected';
            }
        };
        var end = function () {
            if (link !== selectedLink) {
                link.style.anchorName = '';
                setAnchorOnSelected();
            }
        };
        link.addEventListener('mouseenter', start);
        link.addEventListener('focus', start);
        link.addEventListener('mouseleave', end);
        link.addEventListener('blur', end);
    });
});

/* ==========================================================================
   3. ACCORDION ROWS (delegated — one implementation for every table)
   ========================================================================== */

/**
 * Freeze column proportions after a natural single-line layout pass.
 * - Parent cells stay one line (CSS nowrap).
 * - If content needs more room than the default 1400px box, expand
 *   .dashboard-container max-width by N px (no sidescroll inside the box).
 * - Prevents accordion open from reflowing columns.
 */
function wccLockAccordionTableColumns(table) {
    if (!table || !table.tHead) return;
    /* The FIRST header row only. querySelectorAll('tr th') also took the filter row underneath -
       one <th> per column again, each holding a width:100% input - so the widths were summed
       twice, the table's min-width came out double, and on Inventory the Name column alone was
       1,711 px wide with every other column pushed off the right edge (release check R18). */
    var headRow = table.tHead.rows[0];
    var ths = headRow ? headRow.cells : [];
    if (!ths.length) return;

    var dash = table.closest('.dashboard-container');
    var BASE_DASH_MAX = 1400;
    var SLACK_PX = 24; // padding buffer so longest cell fits cleanly

    // Measure with auto layout at content size (clear any previous lock)
    table.removeAttribute('data-wcc-wrap');
    table.removeAttribute('data-wcc-tight');
    table.style.tableLayout = 'auto';
    table.style.width = 'max-content';
    table.style.minWidth = '';
    if (dash) {
        dash.style.maxWidth = '';
        dash.style.overflowX = '';
    }
    for (var i = 0; i < ths.length; i++) {
        ths[i].style.width = '';
        ths[i].style.minWidth = '';
    }

    var colCount = ths.length;
    var widths = [];
    var c;
    for (c = 0; c < colCount; c++) {
        widths[c] = ths[c].getBoundingClientRect().width;
    }

    // Also size to parent-row content (e.g. long codes in col 2)
    var rows = table.querySelectorAll('tbody tr.parent-row');
    var maxRows = Math.min(rows.length, 40);
    for (var r = 0; r < maxRows; r++) {
        var cells = rows[r].children;
        for (c = 0; c < colCount && c < cells.length; c++) {
            var cw = cells[c].scrollWidth;
            if (cw > widths[c]) widths[c] = cw;
        }
    }

    var total = 0;
    for (c = 0; c < colCount; c++) total += widths[c];
    if (total < 80) return; // not laid out yet

    /* Growing the box only helps up to the width the viewport can give it. Past that the box was
       grown anyway, overflow:hidden clipped the right-hand columns, and their controls could not be
       reached at all (release check R18b: Users 1599px, Toolings 1485px in a 1340px box - and every
       longer language, German first, pushed more tables over). When one line per cell cannot fit,
       the cells wrap inside proportional columns instead: everything stays visible, still no
       sidescroll. data-wcc-wrap switches the CSS nowrap rule off (css/global.css). */
    if (dash && dash.parentElement) {
        var pcs = window.getComputedStyle(dash.parentElement);
        var dcs = window.getComputedStyle(dash);
        var room = dash.parentElement.clientWidth
            - (parseFloat(pcs.paddingLeft) || 0) - (parseFloat(pcs.paddingRight) || 0)
            - (parseFloat(dcs.paddingLeft) || 0) - (parseFloat(dcs.paddingRight) || 0)
            - (parseFloat(dcs.borderLeftWidth) || 0) - (parseFloat(dcs.borderRightWidth) || 0);
        if (room > 0 && total + SLACK_PX > room) {
            /* Only wide, text-heavy columns give up room. Narrow ones - badges, dates, codes, and any
               cell whose own markup says nowrap - keep their natural width: scaling every column by
               the same factor squeezed a status badge to one letter per line and pushed a nowrap
               date over its neighbour (Arabic Users table). */
            var RIGID_MAX = 160;
            var firstRow = rows.length ? rows[0].children : [];
            var rigid = [], rigidTotal = 0, flexTotal = 0, flexCount = 0;
            for (c = 0; c < colCount; c++) {
                var cellNowrap = firstRow[c] && firstRow[c].style && firstRow[c].style.whiteSpace === 'nowrap';
                rigid[c] = widths[c] <= RIGID_MAX || !!cellNowrap;
                if (rigid[c]) { rigidTotal += widths[c]; } else { flexTotal += widths[c]; flexCount++; }
            }
            var usable = room - SLACK_PX;
            var flexRoom = usable - rigidTotal;
            var px = [];
            for (c = 0; c < colCount; c++) {
                if (flexCount > 0 && flexRoom >= flexCount * 80) {
                    px[c] = rigid[c] ? widths[c] : widths[c] * flexRoom / flexTotal;
                } else {
                    px[c] = widths[c] * usable / total;   /* nothing sensible to shrink: share it all */
                }
            }
            /* ...but never below what the column can shrink to. A header that is ONE word cannot wrap
               ("HAUPTANSPRECHPARTNER", 200px): shrunk to 140px it ran 44px into the next header
               (German vendor vault). Measure each column's min-content with wrapping on, raise any
               column below it, and take the difference back from columns that still have room. */
            table.setAttribute('data-wcc-wrap', '1');
            table.style.tableLayout = 'auto';
            table.style.width = 'min-content';
            var minW = [];
            var minTotal = 0;
            for (c = 0; c < colCount; c++) { minW[c] = Math.ceil(ths[c].getBoundingClientRect().width); minTotal += minW[c]; }
            /* Not even that fits: a page may let its one-line badges wrap under data-wcc-tight instead of
               having them run into the next column. Measure again, now that they can. */
            if (minTotal > room) {
                table.setAttribute('data-wcc-tight', '1');
                for (c = 0; c < colCount; c++) { minW[c] = Math.ceil(ths[c].getBoundingClientRect().width); }
            }
            var deficit = 0, give = 0;
            for (c = 0; c < colCount; c++) {
                if (px[c] < minW[c]) { deficit += minW[c] - px[c]; px[c] = minW[c]; }
                else { give += px[c] - minW[c]; }
            }
            if (deficit > 0 && give > 0) {
                var share = Math.min(1, deficit / give);
                for (c = 0; c < colCount; c++) {
                    if (px[c] > minW[c]) { px[c] -= (px[c] - minW[c]) * share; }
                }
            }
            usable = 0;
            for (c = 0; c < colCount; c++) { usable += px[c]; }
            table.style.minWidth = '';
            table.style.width = '100%';
            table.style.tableLayout = 'fixed';
            for (c = 0; c < colCount; c++) {
                ths[c].style.width = ((px[c] / usable) * 100).toFixed(3) + '%';
                ths[c].style.minWidth = '';
            }
            dash.style.maxWidth = BASE_DASH_MAX + 'px';
            dash.style.overflowX = 'hidden';
            table.setAttribute('data-wcc-cols-locked', '1');
            return;
        }
    }

    table.style.minWidth = Math.ceil(total) + 'px';
    table.style.width = '100%';
    table.style.tableLayout = 'fixed';
    for (c = 0; c < colCount; c++) {
        ths[c].style.width = ((widths[c] / total) * 100).toFixed(3) + '%';
        ths[c].style.minWidth = Math.ceil(widths[c]) + 'px';
    }

    // Grow the dashboard box to fit content — never sidescroll inside it
    if (dash) {
        var cs = window.getComputedStyle(dash);
        var padX = (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
        var borderX = (parseFloat(cs.borderLeftWidth) || 0) + (parseFloat(cs.borderRightWidth) || 0);
        var needed = Math.ceil(total + padX + borderX + SLACK_PX);
        if (needed > BASE_DASH_MAX) {
            dash.style.maxWidth = needed + 'px';
        } else {
            dash.style.maxWidth = BASE_DASH_MAX + 'px';
        }
        dash.style.overflowX = 'hidden';
    }

    table.setAttribute('data-wcc-cols-locked', '1');
}

function wccLockAllAccordionTables() {
    document.querySelectorAll('table.data-table').forEach(function (table) {
        if (table.querySelector('tr.parent-row')) {
            wccLockAccordionTableColumns(table);
        }
    });
}

document.addEventListener('DOMContentLoaded', function () {
    // Lock after first paint so natural column sizes are correct
    requestAnimationFrame(function () {
        wccLockAllAccordionTables();
        // Second pass after fonts/layout settle
        setTimeout(wccLockAllAccordionTables, 100);
    });

    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(wccLockAllAccordionTables, 150);
    }, { passive: true });

    document.addEventListener('click', function (e) {
        var parentRow = e.target.closest('.parent-row');
        if (!parentRow) return;
        if (e.target.closest('.nav-btn') || e.target.closest('.action-btn') ||
            e.target.closest('a') || e.target.closest('input') ||
            e.target.closest('select') || e.target.closest('button:not(.expander-btn)')) {
            return;
        }
        var nextRow = parentRow.nextElementSibling;
        while (nextRow && nextRow.nodeType !== 1) nextRow = nextRow.nextElementSibling;
        if (nextRow && nextRow.classList.contains('child-row')) {
            var isExpanded = nextRow.style.display === 'table-row';
            nextRow.style.display = isExpanded ? 'none' : 'table-row';
            parentRow.classList.toggle('is-expanded', !isExpanded);
        }
    });
});

/* ==========================================================================
   4. SCROLL-TO-TOP (styles live in global.css → #globalScrollTopBtn)
   ========================================================================== */
document.addEventListener('DOMContentLoaded', function () {
    var scrollBtn = document.createElement('button');
    scrollBtn.type = 'button';
    scrollBtn.textContent = '↑';
    scrollBtn.id = 'globalScrollTopBtn';
    scrollBtn.setAttribute('aria-label', (typeof t === 'function') ? t('nav.scroll_to_top') : 'Scroll to top');
    document.body.appendChild(scrollBtn);

    window.addEventListener('scroll', function () {
        scrollBtn.classList.toggle('visible', window.pageYOffset > 300);
    }, { passive: true });

    scrollBtn.addEventListener('click', function () {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });
});

/* ==========================================================================
   5. MODALS
   ========================================================================== */
function openWccModal(id) {
    var m = document.getElementById(id);
    if (!m) return;
    m.classList.add('open');
    /* Move focus to the first focusable control for keyboard users */
    var focusable = m.querySelector('[autofocus], button, [href], input, select, textarea');
    if (focusable) focusable.focus();
}
function closeWccModal(id) {
    var m = document.getElementById(id);
    if (m) m.classList.remove('open');
}

/* About modal — mechanics preserved exactly (display block/none), now with lazy load */
function openAboutModal() {
    var m = document.getElementById('wccAboutModal');
    if (m) {
        m.style.display = 'block';
    } else {
        var container = document.getElementById('wccAboutModalContainer');
        if (!container) return;
        fetch('/api/v1/about_modal.php')
            .then(function(res) { return res.text(); })
            .then(function(html) {
                container.innerHTML = html;
                /* its own script (the support section) arrives inert through innerHTML */
                if (window.WCC && WCC.runFragmentScripts) { WCC.runFragmentScripts(container); }
                var newlyLoaded = document.getElementById('wccAboutModal');
                if (newlyLoaded) newlyLoaded.style.display = 'block';
            })
            .catch(function(err) { console.error('Failed to load About modal', err); });
    }
}
function closeAboutModal() {
    var m = document.getElementById('wccAboutModal');
    if (m) m.style.display = 'none';
    if (typeof closeWccSupportModal === 'function') closeWccSupportModal();
}

/* Esc closes any open wcc-modal; backdrop click closes too */
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var support = document.getElementById('wccSupportModal');
    if (support && support.classList.contains('open')) {
        if (typeof closeWccSupportModal === 'function') closeWccSupportModal();
        return;
    }
    document.querySelectorAll('.wcc-modal.open').forEach(function (m) { m.classList.remove('open'); });
    var about = document.getElementById('wccAboutModal');
    if (about && about.style.display === 'block') about.style.display = 'none';
});
document.addEventListener('click', function (e) {
    if (e.target.classList && e.target.classList.contains('wcc-modal') && e.target.classList.contains('open')) {
        e.target.classList.remove('open');
    }
});

/* The older dialogs (.modal) close with a <span class="close">: it took no keyboard focus, had no name for a screen
   reader, and Escape did nothing - only .wcc-modal dialogs listened for it (43 such controls on 9 pages, found
   2026-10-15). Each becomes a button for the keyboard and assistive technology (Enter or Space presses it), and Escape
   presses the close control of the dialog that is showing. The page's own close handler runs either way. */
function wccUpgradeCloseControls(root) {
    (root || document).querySelectorAll('span.close').forEach(function (el) {
        if (el.getAttribute('role') === 'button') return;
        el.setAttribute('role', 'button');
        el.setAttribute('tabindex', '0');
        if (!el.getAttribute('aria-label')) {
            el.setAttribute('aria-label', typeof t === 'function' ? t('common.close') : 'Close');
        }
    });
}
document.addEventListener('DOMContentLoaded', function () { wccUpgradeCloseControls(document); });
document.addEventListener('keydown', function (e) {
    var el = e.target;
    if ((e.key === 'Enter' || e.key === ' ') && el && el.classList && el.classList.contains('close') && el.getAttribute('role') === 'button') {
        e.preventDefault();
        el.click();
        return;
    }
    if (e.key !== 'Escape') return;
    var shown = Array.prototype.filter.call(document.querySelectorAll('.modal'), function (m) {
        return window.getComputedStyle(m).display !== 'none';
    });
    var top = shown[shown.length - 1];
    var x = top ? top.querySelector('.close') : null;
    if (x) x.click();
});

/* ==========================================================================
   6. TOASTS
   ========================================================================== */
/**
 * Lightweight confetti burst (no external deps). Used for happy moments
 * like “coffee + hide for 30 days”. Safe to call anytime.
 */
function wccConfettiBurst(opts) {
    opts = opts || {};
    var count = opts.count || 80;
    var duration = opts.duration || 2200;
    var colors = opts.colors || ['#a78bfa', '#34d399', '#fbbf24', '#60a5fa', '#f472b6', '#f97316', '#ffffff'];
    var root = document.createElement('div');
    root.setAttribute('aria-hidden', 'true');
    root.style.cssText = 'position:fixed;inset:0;overflow:hidden;pointer-events:none;z-index:110020;';
    document.body.appendChild(root);
    var pieces = [];
    for (var i = 0; i < count; i++) {
        var p = document.createElement('span');
        var size = 6 + Math.random() * 8;
        var left = Math.random() * 100;
        var delay = Math.random() * 0.35;
        var rot = Math.random() * 360;
        var drift = (Math.random() - 0.5) * 120;
        p.style.cssText = [
            'position:absolute',
            'top:-12px',
            'left:' + left + '%',
            'width:' + size + 'px',
            'height:' + (size * (0.5 + Math.random())) + 'px',
            'background:' + colors[i % colors.length],
            'border-radius:' + (Math.random() > 0.5 ? '2px' : '50%'),
            'opacity:0.95',
            'transform:rotate(' + rot + 'deg)',
            'animation:wccConfettiFall ' + (duration / 1000) + 's cubic-bezier(0.22,0.7,0.35,1) ' + delay + 's forwards'
        ].join(';');
        p.style.setProperty('--wcc-cx', drift + 'px');
        root.appendChild(p);
        pieces.push(p);
    }
    if (!document.getElementById('wccConfettiStyle')) {
        var st = document.createElement('style');
        st.id = 'wccConfettiStyle';
        st.nonce = (window.WCC && WCC.cn) || '';   /* the strict policy admits a created style element only with the nonce */
        st.textContent = '@keyframes wccConfettiFall{0%{transform:translate3d(0,-10px,0) rotate(0deg);opacity:1}100%{transform:translate3d(var(--wcc-cx,0),110vh,0) rotate(720deg);opacity:0}}';
        document.head.appendChild(st);
    }
    setTimeout(function () {
        if (root.parentNode) root.parentNode.removeChild(root);
    }, duration + 600);
}

/**
 * @param {string} message
 * @param {string} [type] success|error|warning|info
 * @param {number} [timeoutMs]
 * @param {string} [iconOverride] optional emoji/icon (e.g. 💨) instead of type default
 */
function showToast(message, type, timeoutMs, iconOverride) {
    type = type || 'info';
    timeoutMs = timeoutMs || 4000;
    var container = document.getElementById('wccToasts');
    if (!container) {
        container = document.createElement('div');
        container.id = 'wccToasts';
        container.setAttribute('aria-live', 'polite');
        document.body.appendChild(container);
    }
    var icons = { success: '✅', error: '⛔', warning: '⚠️', info: 'ℹ️' };
    var toast = document.createElement('div');
    toast.className = 'wcc-toast wcc-toast-' + type;
    toast.setAttribute('role', 'status');
    var icon = document.createElement('span');
    icon.textContent = (iconOverride != null && String(iconOverride) !== '')
        ? String(iconOverride)
        : (icons[type] || icons.info);
    icon.setAttribute('aria-hidden', 'true');
    var text = document.createElement('span');
    text.textContent = message;
    toast.appendChild(icon);
    toast.appendChild(text);
    container.appendChild(toast);
    setTimeout(function () {
        toast.classList.add('closing');
        setTimeout(function () { toast.remove(); }, 250);
    }, timeoutMs);
    return toast;
}

/* ==========================================================================
   7. GUARDED LEGACY SHIMS
   --------------------------------------------------------------------------
   Pages that still carry their own copies keep them (their inline scripts run
   before this deferred file, so the guards below skip). Migrated pages fall
   through to these shared versions.
   ========================================================================== */

/* Generic table text filter. Auto-detects the standard #ledgerSearch input
   and the page's data table; honors [data-wcc-table] override on the input. */
if (typeof window.filterTable === 'undefined') {
    window.filterTable = function () {
        var input = document.getElementById('ledgerSearch') || document.querySelector('[data-wcc-search]');
        if (!input) return;
        var table = null;
        var explicit = input.getAttribute('data-wcc-table');
        if (explicit) table = document.getElementById(explicit);
        if (!table) {
            var scope = input.closest('.dashboard-container') || document;
            table = scope.querySelector('table');
        }
        if (!table) return;
        var q = input.value.toUpperCase();
        var rows = table.querySelectorAll('tbody tr:not(.child-row)');
        rows.forEach(function (row) {
            var txt = (row.textContent || '').toUpperCase();
            var show = q === '' || txt.indexOf(q) > -1;
            row.style.display = show ? '' : 'none';
            var next = row.nextElementSibling;
            if (next && next.classList.contains('child-row') && !show) {
                next.style.display = 'none';
                row.classList.remove('is-expanded');
            }
        });
    };
}

if (typeof window.handleSearchInput === 'undefined') {
    window.handleSearchInput = function () { window.filterTable(); };
}

if (typeof window.toggleAccordion === 'undefined') {
    window.toggleAccordion = function (id, rowElement) {
        var detailsRow = document.getElementById('details-' + id);
        if (!detailsRow) return;
        var isOpen = detailsRow.classList.contains('open');
        document.querySelectorAll('.child-row').forEach(function (r) { r.classList.remove('open'); });
        document.querySelectorAll('.parent-row').forEach(function (r) { r.classList.remove('open'); });
        if (!isOpen) {
            detailsRow.classList.add('open');
            if (rowElement) rowElement.classList.add('open');
        }
    };
}

/* ==========================================================================
   8. WCC CUSTOM DATETIME PICKER
   ========================================================================== */
class WccDateTimePicker {
    constructor(inputEl) {
        this.input = inputEl;
        this.input.type = 'text';
        this.input.readOnly = true;
        this.input.style.cursor = 'pointer';
        
        let initialVal = this.input.value;
        this.currentDate = new Date();
        if (initialVal) {
            let parsed = new Date(initialVal);
            if (!isNaN(parsed)) this.currentDate = parsed;
        }
        this.selectedDate = new Date(this.currentDate);

        this.pickerEl = null;
        this.isOpen = false;

        this.initDOM();
        this.bindEvents();
        this.updateDisplay();

        /* The field now SHOWS m/d/Y H:i, and a form posts what a field shows. Hand the form the ISO value a
           datetime-local input would have sent (2026-10-14: the PCM gate override and the rebuilt PPCL/PPR pages
           posted the display text, which their servers refused). 'formdata' covers a normal submit and any
           new FormData(form); the visible text stays as it is. */
        const form = this.input.form;
        if (form && this.input.name) {
            form.addEventListener('formdata', (e) => {
                if (this.input.dataset.iso) { e.formData.set(this.input.name, this.input.dataset.iso); }
            });
        }
    }
    
    initDOM() {
        this.pickerEl = document.createElement('div');
        this.pickerEl.className = 'wcc-dt-picker';
        
        let hours = Array.from({length: 24}, (_, i) => `<option value="${i}">${i.toString().padStart(2, '0')}</option>`).join('');
        let mins = Array.from({length: 60}, (_, i) => `<option value="${i}">${i.toString().padStart(2, '0')}</option>`).join('');
        
        this.pickerEl.innerHTML = `
            <div class="wcc-dt-header">
                <button type="button" class="wcc-dt-prev">&lsaquo;</button>
                <div class="wcc-dt-month"></div>
                <button type="button" class="wcc-dt-next">&rsaquo;</button>
            </div>
            <div class="wcc-dt-days">
                <div>Su</div><div>Mo</div><div>Tu</div><div>We</div><div>Th</div><div>Fr</div><div>Sa</div>
            </div>
            <div class="wcc-dt-grid"></div>
            <div class="wcc-dt-time">
                <div class="wcc-dt-time-col">
                    <label>Hour (24h)</label>
                    <select class="wcc-dt-hour">${hours}</select>
                </div>
                <div class="wcc-dt-time-col">
                    <label>Minute</label>
                    <select class="wcc-dt-minute">${mins}</select>
                </div>
            </div>
            <div class="wcc-dt-actions">
                <button type="button" class="action-btn wcc-dt-ok">Confirm</button>
            </div>
        `;
        document.body.appendChild(this.pickerEl);
    }
    
    bindEvents() {
        this.input.addEventListener('click', (e) => { e.stopPropagation(); this.togglePicker(); });
        this.pickerEl.addEventListener('click', (e) => e.stopPropagation());
        document.addEventListener('click', () => { if (this.isOpen) this.closePicker(); });
        
        this.pickerEl.querySelector('.wcc-dt-prev').addEventListener('click', () => {
            this.currentDate.setMonth(this.currentDate.getMonth() - 1);
            this.renderCalendar();
        });
        
        this.pickerEl.querySelector('.wcc-dt-next').addEventListener('click', () => {
            this.currentDate.setMonth(this.currentDate.getMonth() + 1);
            this.renderCalendar();
        });
        
        this.pickerEl.querySelector('.wcc-dt-ok').addEventListener('click', () => {
            let h = this.pickerEl.querySelector('.wcc-dt-hour').value;
            let m = this.pickerEl.querySelector('.wcc-dt-minute').value;
            this.selectedDate.setHours(parseInt(h, 10));
            this.selectedDate.setMinutes(parseInt(m, 10));
            this.updateDisplay();
            this.closePicker();
            this.input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    
    renderCalendar() {
        let monthName = this.currentDate.toLocaleString('default', { month: 'long', year: 'numeric' });
        this.pickerEl.querySelector('.wcc-dt-month').textContent = monthName;
        
        let grid = this.pickerEl.querySelector('.wcc-dt-grid');
        grid.innerHTML = '';
        
        let firstDay = new Date(this.currentDate.getFullYear(), this.currentDate.getMonth(), 1).getDay();
        let daysInMonth = new Date(this.currentDate.getFullYear(), this.currentDate.getMonth() + 1, 0).getDate();
        
        for (let i = 0; i < firstDay; i++) {
            grid.insertAdjacentHTML('beforeend', '<div class="wcc-dt-day empty"></div>');
        }
        
        for (let i = 1; i <= daysInMonth; i++) {
            let day = document.createElement('div');
            day.className = 'wcc-dt-day';
            day.textContent = i;
            if (this.selectedDate.getFullYear() === this.currentDate.getFullYear() &&
                this.selectedDate.getMonth() === this.currentDate.getMonth() &&
                this.selectedDate.getDate() === i) {
                day.classList.add('selected');
            }
            day.addEventListener('click', () => {
                this.selectedDate = new Date(this.currentDate.getFullYear(), this.currentDate.getMonth(), i);
                this.renderCalendar();
            });
            grid.appendChild(day);
        }
    }
    
    updateDisplay() {
        let m = (this.selectedDate.getMonth() + 1).toString().padStart(2, '0');
        let d = this.selectedDate.getDate().toString().padStart(2, '0');
        let y = this.selectedDate.getFullYear();
        let hh = this.selectedDate.getHours().toString().padStart(2, '0');
        let mm = this.selectedDate.getMinutes().toString().padStart(2, '0');
        
        this.input.value = `${m}/${d}/${y} ${hh}:${mm}`;
        this.input.dataset.iso = `${y}-${m}-${d}T${hh}:${mm}`;
    }
    
    togglePicker() { if (this.isOpen) this.closePicker(); else this.openPicker(); }
    
    openPicker() {
        this.pickerEl.querySelector('.wcc-dt-hour').value = this.selectedDate.getHours();
        this.pickerEl.querySelector('.wcc-dt-minute').value = this.selectedDate.getMinutes();
        this.renderCalendar();
        
        let rect = this.input.getBoundingClientRect();
        this.pickerEl.style.top = (rect.bottom + window.scrollY + 5) + 'px';
        this.pickerEl.style.left = (rect.left + window.scrollX) + 'px';
        this.pickerEl.classList.add('open');
        this.isOpen = true;
    }
    
    closePicker() { this.pickerEl.classList.remove('open'); this.isOpen = false; }
}

/* ==========================================================================
   9. WCC CUSTOM TIME PICKER
   ========================================================================== */
class WccTimePicker {
    constructor(inputEl) {
        this.input = inputEl;
        this.input.type = 'text';
        this.input.readOnly = true;
        this.input.style.cursor = 'pointer';
        
        let initialVal = this.input.value;
        this.selectedDate = new Date();
        if (initialVal) {
            let parts = initialVal.split(':');
            if (parts.length >= 2) {
                this.selectedDate.setHours(parseInt(parts[0], 10));
                this.selectedDate.setMinutes(parseInt(parts[1], 10));
            }
        }
        
        this.pickerEl = null;
        this.isOpen = false;
        
        this.initDOM();
        this.bindEvents();
        this.updateDisplay();
    }
    
    initDOM() {
        this.pickerEl = document.createElement('div');
        this.pickerEl.className = 'wcc-dt-picker';
        this.pickerEl.style.width = '240px';
        
        let hours = Array.from({length: 24}, (_, i) => `<option value="${i}">${i.toString().padStart(2, '0')}</option>`).join('');
        let mins = Array.from({length: 60}, (_, i) => `<option value="${i}">${i.toString().padStart(2, '0')}</option>`).join('');
        
        this.pickerEl.innerHTML = `
            <div class="wcc-dt-time" data-cn="${WCC.cn}" data-css="margin-top:0; padding-top:0; border-top:none;">
                <div class="wcc-dt-time-col">
                    <label>Hour (24h)</label>
                    <select class="wcc-dt-hour">${hours}</select>
                </div>
                <div class="wcc-dt-time-col">
                    <label>Minute</label>
                    <select class="wcc-dt-minute">${mins}</select>
                </div>
            </div>
            <div class="wcc-dt-actions">
                <button type="button" class="action-btn wcc-dt-ok">Confirm</button>
            </div>
        `;
        document.body.appendChild(this.pickerEl);
    }
    
    bindEvents() {
        this.input.addEventListener('click', (e) => { e.stopPropagation(); this.togglePicker(); });
        this.pickerEl.addEventListener('click', (e) => e.stopPropagation());
        document.addEventListener('click', () => { if (this.isOpen) this.closePicker(); });
        
        this.pickerEl.querySelector('.wcc-dt-ok').addEventListener('click', () => {
            let h = this.pickerEl.querySelector('.wcc-dt-hour').value;
            let m = this.pickerEl.querySelector('.wcc-dt-minute').value;
            this.selectedDate.setHours(parseInt(h, 10));
            this.selectedDate.setMinutes(parseInt(m, 10));
            this.updateDisplay();
            this.closePicker();
            this.input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    
    updateDisplay() {
        let hh = this.selectedDate.getHours().toString().padStart(2, '0');
        let mm = this.selectedDate.getMinutes().toString().padStart(2, '0');
        this.input.value = `${hh}:${mm}`;
    }
    
    togglePicker() { if (this.isOpen) this.closePicker(); else this.openPicker(); }
    
    openPicker() {
        this.pickerEl.querySelector('.wcc-dt-hour').value = this.selectedDate.getHours();
        this.pickerEl.querySelector('.wcc-dt-minute').value = this.selectedDate.getMinutes();
        
        let rect = this.input.getBoundingClientRect();
        this.pickerEl.style.top = (rect.bottom + window.scrollY + 5) + 'px';
        this.pickerEl.style.left = (rect.left + window.scrollX) + 'px';
        this.pickerEl.classList.add('open');
        this.isOpen = true;
    }
    
    closePicker() { this.pickerEl.classList.remove('open'); this.isOpen = false; }
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll("input[type='datetime-local']").forEach(el => new WccDateTimePicker(el));
    document.querySelectorAll("input[type='time']").forEach(el => new WccTimePicker(el));
});
