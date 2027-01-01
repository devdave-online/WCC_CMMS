/*
 * PPR Scheduling - the day planner's in-page behaviour on _ppr/schedule.php (rebuild of 2026-10-13).
 *
 * Only what a form cannot do: add and remove product rows, keep a line's hour split and its expected quantities
 * in step (the studio's schAutofillHours, the same arithmetic as ppr_schedule_autofill() in inc/ppr_schedule.php),
 * and send the day as JSON with the CSRF token. The server checks everything again and decides; nothing is stored in
 * the browser - unsaved changes only ask before the page is left, and a refused save leaves every value on screen.
 *
 * Markup contract (server-rendered): #pprSchData (JSON: url, date, shift, nH, start, hours, uph), #pprSchPlanner >
 * section[data-line] with [data-sch-on], tbody[data-sch-rows] > tr[data-sch-row] ([data-sch-product], [data-sch-qty],
 * [data-sch-hour=i], [data-sch-first], [data-sch-remove]), [data-sch-total], [data-sch-htotal=i], template
 * [data-sch-template], [data-sch-cuts] > [data-sch-cut=i] + output[data-sch-clock], [data-sch-add], [data-sch-fill],
 * [data-sch-dirty], [data-sch-save]; the save bar's [data-sch-also], [data-sch-all], [data-sch-save="all"], #pprSchError.
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('pprSchData');
    var planner = document.getElementById('pprSchPlanner');
    if (!dataEl || !planner) { return; }
    var cfg;
    try { cfg = JSON.parse(dataEl.textContent || '{}'); } catch (e) { return; }
    var nH = Number(cfg.nH) || 0;
    var dirty = false;
    var sending = false;

    function tr(key, vars) { return typeof window.t === 'function' ? window.t(key, vars) : key; }
    function each(list, fn) { Array.prototype.forEach.call(list, fn); }
    function num(v) {
        var s = String(v == null ? '' : v).trim();
        if (s === '') { return 0; }
        var n = Number(s);
        return isFinite(n) ? n : NaN;
    }
    function fmt(n) { return String(Math.round(n * 1000) / 1000); }
    function pad2(n) { return (n < 10 ? '0' : '') + n; }
    function clock(frac) {
        var t = (Number(cfg.start) || 0) + Math.floor((Number(frac) || 0) * 3600 + 1e-6);
        var sec = ((t % 86400) + 86400) % 86400;
        return pad2(Math.floor(sec / 3600)) + ':' + pad2(Math.floor((sec % 3600) / 60));
    }

    /* ---------------------------------------------------------------- the studio's split arithmetic */
    function defaultCuts(nPn) {
        var cuts = [], i;
        for (i = 1; i < nPn; i++) { cuts.push(Math.round((nH * i) / nPn * 20) / 20); }
        for (i = 0; i < cuts.length; i++) {
            var min = i === 0 ? 0 : cuts[i - 1];
            if (cuts[i] < min) { cuts[i] = min; }
            if (cuts[i] > nH) { cuts[i] = nH; }
        }
        return cuts;
    }
    function hourShare(cuts, nPn, h) {
        var bounds = [0].concat(cuts.map(Number), [nH]);
        var shares = [], i;
        for (i = 0; i < nPn; i++) {
            var a = Number(bounds[i]) || 0;
            var b = Number(bounds[i + 1] != null ? bounds[i + 1] : nH);
            var lo = Math.max(h, a), hi = Math.min(h + 1, b);
            shares.push(hi > lo ? hi - lo : 0);
        }
        return shares;
    }
    /* product number pi of nPn: total spread over the hours of its window, to 0.1, remainder on its last hour.
       No quantity: the catalogue's lower rate x the window (only when asked to fill - useUph) */
    function autofill(cuts, nPn, pi, total, uph, useUph) {
        var shares = [], shareSum = 0, h;
        for (h = 0; h < nH; h++) {
            var s = hourShare(cuts, nPn, h)[pi] || 0;
            shares.push(s);
            shareSum += s;
        }
        var qty = Number(total);
        if (!(qty > 0) && useUph && uph > 0) { qty = Math.round(uph * shareSum * 10) / 10; }
        if (!(qty > 0) || shareSum <= 0) { return shares.map(function () { return 0; }); }
        var arr = shares.map(function (x) { return Math.round(qty * x / shareSum * 10) / 10; });
        var diff = Math.round((qty - arr.reduce(function (a, b) { return a + b; }, 0)) * 10) / 10;
        for (h = nH - 1; h >= 0; h--) {
            if (shares[h] > 0) { arr[h] = Math.round((arr[h] + diff) * 10) / 10; break; }
        }
        return arr;
    }

    /* ---------------------------------------------------------------- one line card */
    function rowsOf(card) { return card.querySelectorAll('tbody[data-sch-rows] > tr[data-sch-row]'); }
    function activeRows(card) {
        return Array.prototype.filter.call(rowsOf(card), function (row) {
            var sel = row.querySelector('[data-sch-product]');
            return sel && sel.value !== '';
        });
    }
    function cutsOf(card) {
        return Array.prototype.map.call(card.querySelectorAll('[data-sch-cut]'), function (inp) { return num(inp.value) || 0; });
    }
    function renderCuts(card, cuts) {
        var box = card.querySelector('[data-sch-cuts]');
        if (!box) { return; }
        while (box.firstChild) { box.removeChild(box.firstChild); }
        cuts.forEach(function (c, i) {
            var label = document.createElement('label');
            label.className = 'ppr-sch-cut';
            label.appendChild(document.createTextNode(tr('ppr.schedule.changeover', { n: i + 1 }) + ' '));
            var inp = document.createElement('input');
            inp.type = 'number';
            inp.min = '0';
            inp.max = String(nH);
            inp.step = '0.05';
            inp.value = fmt(c);
            inp.setAttribute('data-sch-cut', String(i));
            inp.setAttribute('aria-label', tr('ppr.schedule.changeover_hours', { n: i + 1 }));
            var out = document.createElement('output');
            out.setAttribute('data-sch-clock', '');
            out.textContent = clock(c);
            label.appendChild(inp);
            label.appendChild(document.createTextNode(' '));
            label.appendChild(out);
            box.appendChild(label);
        });
    }
    /* the cuts follow the number of products: a product more or less starts from an even split */
    function syncCuts(card) {
        var want = Math.max(0, activeRows(card).length - 1);
        var have = cutsOf(card);
        if (have.length !== want) {
            have = defaultCuts(want + 1);
            renderCuts(card, have);
        }
        return have;
    }
    function fillRow(card, row, useUph) {
        var rows = activeRows(card);
        var pi = rows.indexOf(row);
        if (pi < 0) { return; }
        var sel = row.querySelector('[data-sch-product]');
        var qtyInp = row.querySelector('[data-sch-qty]');
        var uph = cfg.uph && sel ? Number(cfg.uph[sel.value]) || 0 : 0;
        var arr = autofill(cutsOf(card), rows.length, pi, num(qtyInp.value) || 0, uph, useUph);
        each(row.querySelectorAll('[data-sch-hour]'), function (inp) {
            var h = Number(inp.getAttribute('data-sch-hour'));
            inp.value = fmt(arr[h] || 0);
        });
        if (useUph && !(num(qtyInp.value) > 0)) {
            var sum = arr.reduce(function (a, b) { return a + b; }, 0);
            if (sum > 0) { qtyInp.value = fmt(sum); }
        }
    }
    function fillAll(card, useUph) {
        syncCuts(card);
        activeRows(card).forEach(function (row) { fillRow(card, row, useUph); });
        totals(card);
    }
    function totals(card) {
        var sumQty = 0, perHour = [], h;
        for (h = 0; h < nH; h++) { perHour.push(0); }
        each(rowsOf(card), function (row) {
            sumQty += num(row.querySelector('[data-sch-qty]').value) || 0;
            each(row.querySelectorAll('[data-sch-hour]'), function (inp) {
                var i = Number(inp.getAttribute('data-sch-hour'));
                perHour[i] += num(inp.value) || 0;
            });
        });
        var tot = card.querySelector('[data-sch-total]');
        if (tot) { tot.textContent = fmt(sumQty); }
        each(card.querySelectorAll('[data-sch-htotal]'), function (td) {
            td.textContent = fmt(perHour[Number(td.getAttribute('data-sch-htotal'))] || 0);
        });
    }
    function markDirty(card) {
        dirty = true;
        if (card) {
            card.setAttribute('data-dirty', '1');
            var flag = card.querySelector('[data-sch-dirty]');
            if (flag) { flag.hidden = false; }
        }
    }
    function cardOf(el) { return el.closest('section[data-line]'); }

    /* ---------------------------------------------------------------- events */
    planner.addEventListener('input', function (e) {
        var el = e.target;
        var card = cardOf(el);
        if (!card) { return; }
        if (el.hasAttribute('data-sch-qty')) {
            fillRow(card, el.closest('tr'), false);
            totals(card);
            markDirty(card);
        } else if (el.hasAttribute('data-sch-hour')) {
            var row = el.closest('tr');
            var sum = 0;
            each(row.querySelectorAll('[data-sch-hour]'), function (inp) { sum += num(inp.value) || 0; });
            row.querySelector('[data-sch-qty]').value = fmt(sum);
            totals(card);
            markDirty(card);
        } else if (el.hasAttribute('data-sch-cut')) {
            var cuts = card.querySelectorAll('[data-sch-cut]');
            var i = Number(el.getAttribute('data-sch-cut'));
            var lo = i > 0 ? num(cuts[i - 1].value) || 0 : 0;
            var hi = i < cuts.length - 1 ? num(cuts[i + 1].value) : nH;
            if (!isFinite(hi)) { hi = nH; }
            var v = num(el.value);
            if (isFinite(v)) {
                var clamped = Math.min(hi, Math.max(lo, v));
                if (clamped !== v && el.value !== '') { el.value = fmt(clamped); }
                var out = el.parentNode.querySelector('[data-sch-clock]');
                if (out) { out.textContent = clock(clamped); }
                activeRows(card).forEach(function (row) { fillRow(card, row, false); });
                totals(card);
            }
            markDirty(card);
        }
    });

    planner.addEventListener('change', function (e) {
        var el = e.target;
        var card = cardOf(el);
        if (!card) { return; }
        if (el.hasAttribute('data-sch-product')) {
            var row = el.closest('tr');
            var qty = row.querySelector('[data-sch-qty]');
            if (el.value !== '' && !(num(qty.value) > 0)) {
                var uph = cfg.uph ? Number(cfg.uph[el.value]) || 0 : 0;
                if (uph > 0) { qty.value = fmt(Math.round(uph * (Number(cfg.hours) || nH))); }
            }
            fillAll(card, false);
            markDirty(card);
        } else if (el.hasAttribute('data-sch-first')) {
            var r = el.closest('tr');
            var body = r.parentNode;
            if (body.firstElementChild !== r) { body.insertBefore(r, body.firstElementChild); }
            fillAll(card, false);
            markDirty(card);
        } else if (el.hasAttribute('data-sch-on')) {
            card.classList.toggle('is-off', !el.checked);
            markDirty(card);
        }
    });

    planner.addEventListener('click', function (e) {
        var btn = e.target.closest('button');
        if (!btn) { return; }
        var card = cardOf(btn);
        if (!card) { return; }
        if (btn.hasAttribute('data-sch-add')) {
            var tpl = card.querySelector('template[data-sch-template]');
            var body = card.querySelector('tbody[data-sch-rows]');
            if (!tpl || !body) { return; }
            var frag = tpl.content.cloneNode(true);
            var row = frag.querySelector('tr');
            body.appendChild(frag);
            if (!body.querySelector('[data-sch-first]:checked')) {
                var radio = body.querySelector('[data-sch-first]');
                if (radio) { radio.checked = true; }
            }
            var sel = row ? row.querySelector('[data-sch-product]') : null;
            if (sel) { sel.focus(); }
            markDirty(card);
        } else if (btn.hasAttribute('data-sch-remove')) {
            var tr0 = btn.closest('tr');
            var tbody = tr0.parentNode;
            var wasFirst = !!tr0.querySelector('[data-sch-first]:checked');
            if (rowsOf(card).length > 1) {
                tbody.removeChild(tr0);
            } else {
                each(tr0.querySelectorAll('input[type="number"]'), function (inp) { inp.value = ''; });
                var s0 = tr0.querySelector('[data-sch-product]');
                if (s0) { s0.value = ''; }
            }
            if (wasFirst || !tbody.querySelector('[data-sch-first]:checked')) {
                var r0 = tbody.querySelector('[data-sch-first]');
                if (r0) { r0.checked = true; }
            }
            fillAll(card, false);
            markDirty(card);
        } else if (btn.hasAttribute('data-sch-fill')) {
            fillAll(card, true);
            markDirty(card);
        }
    });

    /* ---------------------------------------------------------------- all on / off, save */
    each(document.querySelectorAll('[data-sch-all]'), function (btn) {
        btn.addEventListener('click', function () {
            var on = btn.getAttribute('data-sch-all') === '1';
            each(planner.querySelectorAll('section[data-line]'), function (card) {
                var box = card.querySelector('[data-sch-on]');
                if (box && box.checked !== on) {
                    box.checked = on;
                    card.classList.toggle('is-off', !on);
                    markDirty(card);
                }
            });
        });
    });

    function payloadLine(card) {
        var rows = [];
        each(rowsOf(card), function (row) {
            rows.push({
                product: row.querySelector('[data-sch-product]').value,
                qty: row.querySelector('[data-sch-qty]').value,
                hours: Array.prototype.map.call(row.querySelectorAll('[data-sch-hour]'), function (inp) { return inp.value; })
            });
        });
        var firstRadio = card.querySelector('[data-sch-first]:checked');
        var firstSel = firstRadio ? firstRadio.closest('tr').querySelector('[data-sch-product]') : null;
        return {
            on: !!(card.querySelector('[data-sch-on]') || {}).checked,
            first: firstSel ? firstSel.value : '',
            cuts: Array.prototype.map.call(card.querySelectorAll('[data-sch-cut]'), function (inp) { return inp.value; }),
            rows: rows
        };
    }

    function showError(msg) {
        var box = document.getElementById('pprSchError');
        if (box) { box.textContent = msg; box.hidden = false; }
        if (typeof window.showToast === 'function') { window.showToast(msg, 'error'); }
    }

    function send(payload) {
        if (sending) { return; }
        sending = true;
        var box = document.getElementById('pprSchError');
        if (box) { box.hidden = true; }
        var headers = typeof window.wccJsonHeaders === 'function' ? window.wccJsonHeaders() : { 'Content-Type': 'application/json' };
        payload.csrf = typeof window.wccCsrfToken === 'function' ? window.wccCsrfToken() : '';
        fetch(cfg.url, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(payload) })
            .then(function (res) { return res.json().catch(function () { return { ok: false, error: tr('ppr.schedule.err_network') }; }); })
            .then(function (j) {
                if (j && j.ok) {
                    dirty = false;
                    window.location.reload();
                    return;
                }
                sending = false;
                showError((j && j.error) || tr('ppr.schedule.err_network'));
            })
            .catch(function () {
                sending = false;
                showError(tr('ppr.schedule.err_network'));
            });
    }

    function save(scope) {
        var cards = scope === 'all'
            ? Array.prototype.slice.call(planner.querySelectorAll('section[data-line]'))
            : Array.prototype.filter.call(planner.querySelectorAll('section[data-line]'), function (c) { return c.getAttribute('data-line') === scope; });
        if (!cards.length) { return; }
        var lines = {};
        var goingOff = [];
        cards.forEach(function (card) {
            var id = card.getAttribute('data-line');
            lines[id] = payloadLine(card);
            if (card.getAttribute('data-on') === '1' && !lines[id].on) {
                var name = card.querySelector('h3');
                goingOff.push(name ? name.textContent.trim() : id);
            }
        });
        var also = Array.prototype.map.call(document.querySelectorAll('[data-sch-also]:checked:not(:disabled)'), function (b) { return b.value; });
        var payload = { action: 'save', date: cfg.date, shift: cfg.shift, also: also, scope: scope, lines: lines };
        if (goingOff.length && typeof window.openWccConfirm === 'function') {
            window.openWccConfirm(tr('ppr.schedule.confirm_off', { n: goingOff.length, lines: goingOff.join(', ') }),
                function () { send(payload); }, tr('ppr.schedule.confirm_off_btn'));
            return;
        }
        send(payload);
    }

    each(document.querySelectorAll('[data-sch-save]'), function (btn) {
        btn.addEventListener('click', function () { save(btn.getAttribute('data-sch-save') || 'all'); });
    });

    window.addEventListener('beforeunload', function (e) {
        if (!dirty || sending) { return; }
        e.preventDefault();
        e.returnValue = '';
    });
}());
