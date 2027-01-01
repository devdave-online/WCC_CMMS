/* The drawer of the admin panels (OP-86, David 2026-10-17) - see inc/drawer.php for the markup and the why.
 *
 * Behaviour, after WCC2.1's module switcher:
 *   - the chip opens and closes the drawer; Escape, a click on the backdrop or outside close it;
 *   - search filters the group cards and lists each card's matching tools as chips; a chip opens its tool;
 *   - choosing a group closes the drawer, names it on the chip, and shows only that group's tiles;
 *   - the person's last group is remembered (localStorage, per account and panel); the very first visit
 *     opens the drawer on the group cards; ?group=<id> in the address chooses a group directly.
 * Strict CSP: no inline handlers, no innerHTML; text through textContent, styles through classes or CSSOM.
 * window.wccDrawerSelect(scope, groupId) chooses a group from other code (and the browser tests).
 */
(function () {
    'use strict';

    var MAX_HITS = 6;
    var roots = {};

    function lower(s) { return String(s == null ? '' : s).toLowerCase(); }
    function t(key, fallback, vars) {
        if (typeof window.t === 'function') {
            var s = window.t(key, vars || {});
            if (s && s !== key) { return s; }
        }
        return fallback;
    }

    function initDrawer(root) {
        var scope = root.getAttribute('data-wcc-drawer') || 'panel';
        var uid = root.getAttribute('data-drawer-user') || '0';
        var storeKey = 'wcc-drawer:' + scope + ':' + uid;
        var panel = root.querySelector('.wcc-drawer-panel');
        var chip = root.querySelector('.wcc-drawer-chip');
        var chipLabel = root.querySelector('.wcc-drawer-chip-label');
        var chipIcon = root.querySelector('.wcc-drawer-chip-icon');
        var search = root.querySelector('.wcc-drawer-search-input');
        var empty = root.querySelector('.wcc-drawer-empty');
        var backdrop = root.querySelector('.wcc-drawer-backdrop');
        var items = Array.prototype.slice.call(root.querySelectorAll('.wcc-drawer-item'));
        var grid = document.getElementById(root.getAttribute('data-drawer-grid') || '');
        var bar = root.querySelector('.wcc-drawer-bar');
        var bay = root.querySelector('.wcc-drawer-bay');
        var skin = root.querySelector('.wcc-drawer-skin');
        var accentNow = '';
        if (!panel || !chip || !items.length) { return null; }

        function itemFor(groupId) {
            for (var i = 0; i < items.length; i++) { if (items[i].getAttribute('data-group-id') === groupId) { return items[i]; } }
            return null;
        }
        function toolsOf(item) {
            try { return JSON.parse(item.getAttribute('data-group-items') || '[]'); } catch (e) { return []; }
        }
        function isOpen() { return root.classList.contains('is-open'); }

        /* ---------- the panel's height: fits its content, never past the window ---------- */
        function resize() {
            if (!isOpen()) { return; }
            panel.style.maxHeight = '';
            var room = Math.max(240, window.innerHeight - Math.max(bar ? bar.offsetHeight : 34, 34) - 12);
            panel.style.maxHeight = Math.min(room, panel.scrollHeight) + 'px';
        }

        /* ---------- search ---------- */
        function showHits(item, matched, q) {
            var hits = item.querySelector('.wcc-drawer-hits');
            var card = item.querySelector('.wcc-drawer-card');
            if (!hits) { return; }
            hits.replaceChildren();
            if (!q || !matched.length) { hits.hidden = true; return; }
            matched.slice(0, MAX_HITS).forEach(function (tool) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'wcc-drawer-hit';
                b.textContent = tool.label;
                b.title = tool.hint || tool.label;
                b.setAttribute('data-tool-id', tool.id);
                hits.appendChild(b);
            });
            if (matched.length > MAX_HITS) {
                var more = document.createElement('span');
                more.className = 'wcc-drawer-hit is-more';
                more.textContent = t('drawer.more', '+' + (matched.length - MAX_HITS), { n: matched.length - MAX_HITS });
                hits.appendChild(more);
            }
            hits.hidden = false;
        }
        function filter(raw) {
            var q = lower(raw).trim();
            var any = false;
            items.forEach(function (item) {
                var tools = toolsOf(item);
                var matched = q ? tools.filter(function (tool) {
                    return lower(tool.label + ' ' + (tool.hint || '') + ' ' + tool.id).indexOf(q) !== -1;
                }) : [];
                var show = !q || lower(item.getAttribute('data-group-search')).indexOf(q) !== -1 || matched.length > 0;
                item.classList.toggle('is-filtered-out', !show);
                showHits(item, matched, q);
                if (show) { any = true; }
            });
            if (empty) { empty.hidden = !q || any; }
            resize();
        }

        /* ---------- open / close ---------- */
        var hideTimer = null;
        function open() {
            if (isOpen()) { return; }
            if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
            root.classList.add('is-open');
            panel.inert = false;
            panel.removeAttribute('inert');
            if (backdrop) {
                backdrop.hidden = false;
                window.requestAnimationFrame(function () { backdrop.classList.add('is-shown'); });
            }
            chip.setAttribute('aria-expanded', 'true');
            if (search) { search.value = ''; }
            filter('');
            resize();
            setTimeout(function () {
                if (!isOpen()) { return; }
                if (search) { search.focus(); }
            }, 50);
        }
        function close(returnFocus) {
            if (!isOpen()) { return; }
            var wasInside = root.contains(document.activeElement);
            root.classList.remove('is-open');
            panel.inert = true;
            panel.setAttribute('inert', '');
            panel.style.maxHeight = '';
            if (backdrop) {
                /* gone at once: a backdrop fading out would still swallow the next click on a tile */
                backdrop.classList.remove('is-shown');
                backdrop.hidden = true;
            }
            chip.setAttribute('aria-expanded', 'false');
            if (search) { search.value = ''; }
            filter('');
            if (returnFocus !== false && wasInside) { chip.focus(); }
        }

        /* ---------- choosing a group ---------- */
        function select(groupId, save) {
            var item = itemFor(groupId);
            if (!item) { return false; }
            items.forEach(function (it) {
                var on = it === item;
                it.querySelector('.wcc-drawer-card').classList.toggle('is-active', on);
                it.querySelector('.wcc-drawer-card').setAttribute('aria-pressed', on ? 'true' : 'false');
                var check = it.querySelector('.wcc-drawer-card-check');
                if (check) { check.hidden = !on; }
            });
            if (chipLabel) { chipLabel.textContent = item.getAttribute('data-group-title') || groupId; }
            if (chipIcon) { chipIcon.textContent = item.getAttribute('data-group-icon') || ''; }
            var acc = item.getAttribute('data-group-accent') || '';
            if (accentNow) { root.classList.remove('acc-' + accentNow); }
            if (acc) { root.classList.add('acc-' + acc); }
            accentNow = acc;
            root.setAttribute('data-active-group', groupId);
            if (grid) {
                grid.querySelectorAll('[data-drawer-group]').forEach(function (tile) {
                    tile.classList.toggle('wcc-drawer-out', tile.getAttribute('data-drawer-group') !== groupId);
                });
            }
            if (save !== false) {
                try { localStorage.setItem(storeKey, groupId); } catch (e) { /* private mode: not remembered */ }
            }
            close(false);
            return true;
        }

        /* a tool chosen from the search: show its group, then open it */
        function openTool(groupId, toolId) {
            var item = itemFor(groupId);
            if (!item) { return; }
            var tool = null;
            toolsOf(item).forEach(function (x) { if (x.id === toolId) { tool = x; } });
            select(groupId, true);
            if (!tool) { return; }
            if (tool.modal) {
                var m = document.getElementById(tool.modal);
                if (m) { m.style.display = 'flex'; }
            } else if (tool.href) {
                window.location.href = tool.href;
            }
        }

        /* ---------- the rail and pill: one SVG outline, drawn to the chip's measured size ---------- */
        function drawBar() {
            if (!skin || !bar || !bay) { return; }
            var fill = skin.querySelector('.skin-fill');
            var line = skin.querySelector('.skin-line');
            var barR = bar.getBoundingClientRect();
            var bayR = bay.getBoundingClientRect();
            if (!barR.width || !bayR.width || !fill || !line) { return; }
            var W = barR.width, H = barR.height;
            var L = bayR.left - barR.left, Rt = bayR.right - barR.left, bottom = bayR.bottom - barR.top;
            var railY = (parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--wcc-drawer-thin-h')) || 3) - 0.5;
            var pillH = bottom - railY, sx = pillH * 0.55, sy = pillH * 0.43, c1 = sx * 0.72, c2 = sy * 0.64;
            var baseR = Math.max(Math.min(pillH - sy, (Rt - L) / 2), 2);
            var outline = 'M 0 ' + railY + ' L ' + (L - sx) + ' ' + railY
                + ' C ' + (L - sx + c1) + ' ' + railY + ', ' + L + ' ' + (railY + sy - c2) + ', ' + L + ' ' + (railY + sy)
                + ' L ' + L + ' ' + (bottom - baseR) + ' A ' + baseR + ' ' + baseR + ' 0 0 0 ' + (L + baseR) + ' ' + bottom
                + ' L ' + (Rt - baseR) + ' ' + bottom + ' A ' + baseR + ' ' + baseR + ' 0 0 0 ' + Rt + ' ' + (bottom - baseR)
                + ' L ' + Rt + ' ' + (railY + sy) + ' C ' + Rt + ' ' + (railY + sy - c2) + ', ' + (Rt + sx - c1) + ' ' + railY + ', ' + (Rt + sx) + ' ' + railY
                + ' L ' + W + ' ' + railY;
            skin.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
            fill.setAttribute('d', outline + ' L ' + W + ' 0 L 0 0 Z');
            line.setAttribute('d', outline);
        }

        /* ---------- wiring ---------- */
        chip.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); if (isOpen()) { close(); } else { open(); } });
        chip.addEventListener('keydown', function (e) { if (e.key === 'ArrowDown') { e.preventDefault(); open(); } });
        if (backdrop) { backdrop.addEventListener('click', function () { close(); }); }
        if (search) {
            search.addEventListener('input', function () { filter(search.value); });
            search.addEventListener('search', function () { filter(search.value); });
            search.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    e.preventDefault(); e.stopPropagation();
                    if (search.value) { search.value = ''; filter(''); } else { close(); }
                } else if (e.key === 'ArrowDown') {
                    var first = root.querySelector('.wcc-drawer-item:not(.is-filtered-out) .wcc-drawer-card');
                    if (first) { e.preventDefault(); first.focus(); }
                }
            });
        }
        panel.addEventListener('click', function (e) {
            var hit = e.target.closest ? e.target.closest('.wcc-drawer-hit[data-tool-id]') : null;
            if (hit) {
                var holder = hit.closest('.wcc-drawer-item');
                if (holder) { openTool(holder.getAttribute('data-group-id'), hit.getAttribute('data-tool-id')); }
                return;
            }
            var card = e.target.closest ? e.target.closest('.wcc-drawer-card') : null;
            if (card) {
                var it = card.closest('.wcc-drawer-item');
                if (it) { select(it.getAttribute('data-group-id'), true); }
            }
        });
        panel.addEventListener('keydown', function (e) {
            if (e.target === search) { return; }
            var cards = Array.prototype.slice.call(root.querySelectorAll('.wcc-drawer-item:not(.is-filtered-out) .wcc-drawer-card'));
            var i = cards.indexOf(document.activeElement);
            if (i < 0) { return; }
            if (e.key === 'ArrowDown') { e.preventDefault(); cards[(i + 1) % cards.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); if (i === 0 && search) { search.focus(); } else { cards[(i - 1 + cards.length) % cards.length].focus(); } }
            else if (e.key === 'Home') { e.preventDefault(); cards[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); cards[cards.length - 1].focus(); }
        });
        /* Escape closes the drawer before anything else on the page reacts to it */
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && isOpen()) { e.preventDefault(); e.stopPropagation(); close(); }
        }, true);
        document.addEventListener('click', function (e) {
            if (isOpen() && !root.contains(e.target)) { close(false); }
        });

        drawBar();
        if (document.fonts && document.fonts.ready) { document.fonts.ready.then(drawBar).catch(function () {}); }
        if (typeof ResizeObserver === 'function') {
            var pending = false;
            var ro = new ResizeObserver(function () {
                if (pending) { return; }
                pending = true;
                window.requestAnimationFrame(function () { pending = false; drawBar(); });
            });
            if (bar) { ro.observe(bar); }
            if (bay) { ro.observe(bay); }
        } else {
            window.addEventListener('resize', drawBar);
        }
        window.addEventListener('resize', resize);

        /* the starting group: ?group= first, then the remembered one; otherwise the drawer opens on the cards */
        var want = null;
        try { want = new URLSearchParams(window.location.search).get('group'); } catch (e) { want = null; }
        if (!want || !itemFor(want)) {
            try { want = localStorage.getItem(storeKey); } catch (e) { want = null; }
        }
        if (want && itemFor(want)) { select(want, false); }
        else { open(); }

        return { select: select, open: open, close: close };
    }

    window.wccDrawerSelect = function (scope, groupId) {
        var d = roots[scope];
        return d ? d.select(groupId, true) : false;
    };

    function boot() {
        document.querySelectorAll('[data-wcc-drawer]').forEach(function (root) {
            var api = initDrawer(root);
            if (api) { roots[root.getAttribute('data-wcc-drawer')] = api; }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
