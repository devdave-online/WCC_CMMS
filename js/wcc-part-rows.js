/*
 * Several parts with a quantity each on a ticket form (OP-96, David 2026-10-30).
 *
 * The page's <datalist> stays the source of the list: option value = "name (part number)", data-part-id, data-stock. A
 * pick becomes a row; text that names no listed part stays in the box as a note and takes nothing from stock.
 *
 * No markup is built from text: every value goes through textContent, so a part name cannot become an element. A row has
 * no data-on-* either: one delegated listener per form. The server decides what really leaves the shelf and says so in
 * its answer; the row's warning only tells the person beforehand.
 */
(function (root) {
    'use strict';

    function tr(key, vars) { return typeof root.t === 'function' ? root.t(key, vars) : key; }

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = String(text); }
        return e;
    }

    /** ids: { input, list, rows }. Returns the form's handle. */
    function init(ids) {
        var input = document.getElementById(ids.input);
        var list = document.getElementById(ids.list);
        var box = document.getElementById(ids.rows);
        var parts = [];   /* { id, label, stock, qty, rowEl, qtyEl, stockEl } - the state; the DOM only shows it */

        function optionFor(text) {
            if (!text) { return null; }
            for (var i = 0; i < list.options.length; i++) {
                var o = list.options[i];
                if (o.value === text) {
                    var id = parseInt(o.getAttribute('data-part-id'), 10);
                    if (id > 0) { return { id: id, label: o.value, stock: parseInt(o.getAttribute('data-stock'), 10) || 0 }; }
                    return null;
                }
            }
            return null;
        }

        function paint(p) {
            p.qtyEl.value = String(p.qty);
            var over = p.qty > p.stock;
            p.stockEl.className = 'wcc-part-stock' + (over ? ' warn' : '');
            p.stockEl.textContent = over ? tr('ticket.parts_over_stock', { stock: p.stock, qty: p.qty })
                                         : tr('wo.in_stock_line', { stock: p.stock, after: p.stock - p.qty });
        }

        function build(p) {
            var li = el('li', 'wcc-part-row');
            li.setAttribute('data-part-id', String(p.id));
            var info = el('div', 'wcc-part-info');
            info.appendChild(el('span', 'wcc-part-name', p.label));
            p.stockEl = el('div', 'wcc-part-stock');
            info.appendChild(p.stockEl);
            li.appendChild(info);
            var stepper = el('div', 'wcc-qty-stepper');
            var minus = el('button', 'qty-btn', '−');
            minus.setAttribute('type', 'button'); minus.setAttribute('data-step', '-1'); minus.setAttribute('aria-label', tr('wo.decrease'));
            stepper.appendChild(minus);
            p.qtyEl = el('input', 'qty-input');
            p.qtyEl.setAttribute('type', 'number'); p.qtyEl.setAttribute('min', '1'); p.qtyEl.setAttribute('step', '1');
            p.qtyEl.setAttribute('inputmode', 'numeric'); p.qtyEl.setAttribute('aria-label', tr('wo.qty_used'));
            stepper.appendChild(p.qtyEl);
            var plus = el('button', 'qty-btn', '+');
            plus.setAttribute('type', 'button'); plus.setAttribute('data-step', '1'); plus.setAttribute('aria-label', tr('wo.increase'));
            stepper.appendChild(plus);
            li.appendChild(stepper);
            var rm = el('button', 'wcc-part-remove', '✕');
            rm.setAttribute('type', 'button'); rm.setAttribute('data-remove', '1'); rm.setAttribute('aria-label', tr('wo.remove_part'));
            li.appendChild(rm);
            p.rowEl = li;
            paint(p);
            box.appendChild(li);
        }

        function find(id) {
            for (var i = 0; i < parts.length; i++) { if (parts[i].id === id) { return parts[i]; } }
            return null;
        }

        /** Add the part this text names; the same part again adds one to its row. False when the text names no listed part. */
        function add(text) {
            var o = optionFor(text);
            if (!o) { return false; }
            var hit = find(o.id);
            if (hit) { hit.qty += 1; paint(hit); return true; }
            var p = { id: o.id, label: o.label, stock: o.stock, qty: 1 };
            parts.push(p);
            build(p);
            return true;
        }

        function setQty(id, value) {
            var p = find(id);
            if (!p) { return; }
            var n = parseInt(value, 10);
            if (n >= 1 && String(n) === String(value).trim()) { p.qty = n; }   /* anything else: the row keeps its number */
            paint(p);
        }

        function remove(id) {
            var p = find(id);
            if (!p) { return; }
            box.removeChild(p.rowEl);
            parts = parts.filter(function (x) { return x !== p; });
        }

        /* a pick from the list fires input with the whole text; typing that does not match stays as a note */
        input.addEventListener('input', function () {
            if (add(String(input.value || '').trim())) { input.value = ''; }
        });
        box.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('button') : null;
            var row = e.target.closest ? e.target.closest('[data-part-id]') : null;
            if (!btn || !row) { return; }
            var id = parseInt(row.getAttribute('data-part-id'), 10);
            if (btn.getAttribute('data-remove')) { remove(id); return; }
            var p = find(id);
            if (p) { setQty(id, Math.max(1, p.qty + parseInt(btn.getAttribute('data-step'), 10))); }
        });
        box.addEventListener('change', function (e) {
            var row = e.target.closest ? e.target.closest('[data-part-id]') : null;
            if (row) { setQty(parseInt(row.getAttribute('data-part-id'), 10), e.target.value); }
        });

        return {
            add: add, setQty: setQty, remove: remove,
            /** a part by its stock id with its quantity, from a kept draft; one the list no longer has is left out */
            put: function (id, qty) {
                for (var i = 0; i < list.options.length; i++) {
                    if (parseInt(list.options[i].getAttribute('data-part-id'), 10) === id && !find(id) && add(list.options[i].value)) { setQty(id, qty); return; }
                }
            },
            /** what the form posts */
            lines: function () { return parts.map(function (p) { return { part_id: p.id, qty: p.qty }; }); },
            note: function () { return String(input.value || '').trim(); },
            /** before sending: a whole name left in the box is a pick */
            flush: function () { if (add(String(input.value || '').trim())) { input.value = ''; } }
        };
    }

    root.WccPartRows = { init: init };
})(typeof window !== 'undefined' ? window : this);
