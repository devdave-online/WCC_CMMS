/* Boards (DR-02): the boards pages' behaviour - everything here is an enhancement; every control is an ordinary link or
 * form that works without this file.
 *
 *   - filters: a select marked data-brd-autosubmit sends its form when it changes;
 *   - several points at once: the row checkboxes (data-brd-pick, form="brdBatch") show the batch bar with their count;
 *     "select the page" ticks them all, Clear unticks them;
 *   - a new board: the workshop / line picker shows only for the scope that needs it;
 *   - the one-minute refresh (David: "the page refreshes every minute and after each change" - after each change is the
 *     server's redirect): main[data-brd-poll] names api/boards/stamp.php and data-brd-rev the revision the page was
 *     built with. When the board changed, the page reloads - unless something is being typed, then a line offers the
 *     reload instead, so nobody loses a half-written comment. A hidden tab checks again when it is shown.
 *
 * Nothing here builds markup from data: text goes through textContent only.
 */
(function () {
    'use strict';

    var POLL_MS = 60000;

    function each(sel, fn, root) {
        Array.prototype.forEach.call((root || document).querySelectorAll(sel), fn);
    }

    /* ------------------------------------------------------------------ filters */
    each('[data-brd-autosubmit]', function (el) {
        el.addEventListener('change', function () {
            if (el.form) { el.form.submit(); }
        });
    });

    /* ------------------------------------------------------------------ batch */
    var bar = document.querySelector('[data-brd-batch]');
    var countEl = bar ? bar.querySelector('[data-brd-batch-count]') : null;
    var pickAll = document.querySelector('[data-brd-pickall]');

    function picks() { return document.querySelectorAll('[data-brd-pick]'); }

    function syncBatch() {
        if (!bar) { return; }
        var n = 0, all = picks();
        Array.prototype.forEach.call(all, function (cb) {
            if (cb.checked) { n++; }
            var row = cb.closest('.brd-row');
            if (row) { row.classList.toggle('is-picked', cb.checked); }
        });
        bar.hidden = n === 0;
        if (countEl) { countEl.textContent = String(n); }
        if (pickAll) {
            pickAll.checked = n > 0 && n === all.length;
            pickAll.indeterminate = n > 0 && n < all.length;
        }
    }
    each('[data-brd-pick]', function (cb) { cb.addEventListener('change', syncBatch); });
    if (pickAll) {
        pickAll.addEventListener('change', function () {
            Array.prototype.forEach.call(picks(), function (cb) { cb.checked = pickAll.checked; });
            syncBatch();
        });
    }
    each('[data-brd-batch-clear]', function (btn) {
        btn.addEventListener('click', function () {
            Array.prototype.forEach.call(picks(), function (cb) { cb.checked = false; });
            syncBatch();
        });
    });
    syncBatch();   /* a page restored from the back-forward cache keeps its ticks */

    /* ------------------------------------------------------------------ new board: the scope picker */
    var scope = document.querySelector('[data-brd-scope]');
    function syncScope() {
        if (!scope) { return; }
        each('[data-brd-scope-for]', function (label) {
            var on = label.getAttribute('data-brd-scope-for') === scope.value;
            label.hidden = !on;
            var sel = label.querySelector('select');
            if (sel) { sel.required = on; }
        });
    }
    if (scope) { scope.addEventListener('change', syncScope); syncScope(); }

    /* ------------------------------------------------------------------ the one-minute refresh */
    var main = document.querySelector('main[data-brd-poll]');
    if (!main) { return; }
    var url = main.getAttribute('data-brd-poll');
    var rev = String(main.getAttribute('data-brd-rev') || '');
    var stale = document.querySelector('[data-brd-stale]');
    var dirty = false, stopped = false, lastCheck = Date.now(), timer = null;

    each('form[data-brd-form]', function (form) {
        form.addEventListener('input', function () { dirty = true; });
        form.addEventListener('change', function () { dirty = true; });
        form.addEventListener('submit', function () { dirty = false; stopped = true; });
    });

    function busy() {
        if (dirty) { return true; }
        var a = document.activeElement;
        return !!(a && (a.tagName === 'TEXTAREA' || (a.tagName === 'INPUT' && a.type !== 'checkbox' && a.type !== 'submit') || a.tagName === 'SELECT'));
    }

    function changed() {
        stopped = true;
        if (timer !== null) { clearInterval(timer); }
        var picked = Array.prototype.some.call(picks(), function (cb) { return cb.checked; });
        if (busy() || picked) {
            if (stale) { stale.hidden = false; }
        } else {
            window.location.reload();
        }
    }

    function check() {
        if (stopped || document.hidden) { return; }
        lastCheck = Date.now();
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
            .then(function (r) {
                /* this session was locked in another tab (lock.php), as nav.php's own poll handles it */
                if (r.status === 423) { window.location.href = '/lock.php'; return null; }
                return r.ok ? r.json() : null;
            })
            .then(function (res) {
                if (!res || res.status !== 'success') { return; }
                if (String(res.rev) !== rev) { changed(); }
            })
            .catch(function () { /* offline for a moment: the next minute tries again */ });
    }

    timer = setInterval(check, POLL_MS);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && Date.now() - lastCheck >= POLL_MS) { check(); }
    });
})();
