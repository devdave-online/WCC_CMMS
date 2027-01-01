/**
 * A search box over a <select> (OP-109): the list stays a list - only its own options can be chosen - but a long one is
 * found by typing. The select keeps the value, its name and its place in the form; the box is drawn beside it and follows it.
 *
 *   <select data-wcc-combo id="..."> with its <label for="...">   wired on load
 *   WccCombo.enhance(select)   the same for a select made by a script; gives the box back, also as select.wccCombo
 *   WccCombo.sync(select)      after a script changed the options or the value without a change event
 *
 * Keyboard: type to narrow, arrows to move, Enter to choose, Escape to leave it as it was, Tab to go on.
 * Every text is an option's own, set with textContent.
 */
window.WccCombo = (function () {
    'use strict';
    var count = 0;
    var tr = function (key, fallback) { return typeof t === 'function' ? t(key) : fallback; };

    function enhance(select) {
        if (!select || select.wccCombo) { return select ? select.wccCombo : null; }
        count++;
        var base = select.id || 'wccCombo' + count;
        var wrap = document.createElement('div');
        wrap.className = 'wcc-combo';
        var box = document.createElement('input');
        box.type = 'text';
        box.id = base + '_box';
        box.className = 'wcc-combo-box';
        box.autocomplete = 'off';
        box.setAttribute('role', 'combobox');
        box.setAttribute('aria-autocomplete', 'list');
        box.setAttribute('aria-expanded', 'false');
        box.setAttribute('aria-controls', base + '_list');
        var list = document.createElement('div');
        list.id = base + '_list';
        list.className = 'wcc-combo-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        select.parentNode.insertBefore(wrap, select);
        wrap.appendChild(select);
        wrap.appendChild(box);
        wrap.appendChild(list);
        select.hidden = true;
        var label = select.id ? document.querySelector('label[for="' + select.id + '"]') : null;
        if (label) { label.htmlFor = box.id; } else if (select.getAttribute('aria-label')) { box.setAttribute('aria-label', select.getAttribute('aria-label')); }

        var at = -1;       /* the marked item */
        var shown = [];    /* the options in the open list */

        function chosen() { return select.options[select.selectedIndex] || null; }
        function sync() {
            var o = chosen();
            box.value = o && o.value !== '' ? o.textContent : '';
            box.placeholder = o && o.value === '' ? o.textContent : '';
            box.disabled = select.disabled;
        }
        function mark(i) {
            var items = list.querySelectorAll('[role="option"]');
            if (at >= 0 && items[at]) { items[at].classList.remove('is-at'); }
            at = items.length ? Math.max(0, Math.min(i, items.length - 1)) : -1;
            if (at >= 0) {
                items[at].classList.add('is-at');
                items[at].scrollIntoView({ block: 'nearest' });
                box.setAttribute('aria-activedescendant', items[at].id);
            } else {
                box.removeAttribute('aria-activedescendant');
            }
        }
        function open(query) {
            var q = String(query || '').trim().toLowerCase();
            shown = Array.prototype.filter.call(select.options, function (o) {
                return !o.disabled && !o.hidden && (q === '' || (o.value !== '' && o.textContent.toLowerCase().indexOf(q) !== -1));
            });
            list.replaceChildren();
            shown.forEach(function (o, i) {
                var d = document.createElement('div');
                d.setAttribute('role', 'option');
                d.id = base + '_o' + i;
                d.className = 'wcc-combo-item' + (o.value === '' ? ' is-empty' : '');
                d.setAttribute('aria-selected', o === chosen() ? 'true' : 'false');
                d.textContent = o.textContent;
                d.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); pick(o); });
                list.appendChild(d);
            });
            if (!shown.length) {
                var none = document.createElement('div');
                none.className = 'wcc-combo-none';
                none.textContent = tr('common.no_results', 'No results found.');
                list.appendChild(none);
            }
            list.hidden = false;
            box.setAttribute('aria-expanded', 'true');
            at = -1;
            mark(q === '' ? Math.max(0, shown.indexOf(chosen())) : 0);
        }
        function close() {
            list.hidden = true;
            box.setAttribute('aria-expanded', 'false');
            box.removeAttribute('aria-activedescendant');
            sync();   /* what was typed and not chosen is gone: the box always says what will be saved */
        }
        function pick(o) {
            var changed = chosen() !== o;
            select.value = o.value;
            if (chosen() !== o) { o.selected = true; }   /* two options may share a value */
            close();
            if (changed) { select.dispatchEvent(new Event('change', { bubbles: true })); }
        }

        list.addEventListener('mousedown', function (e) { e.preventDefault(); });   /* the box keeps the focus */
        box.addEventListener('focus', function () { box.select(); });
        box.addEventListener('click', function () { if (list.hidden) { open(''); } });
        box.addEventListener('input', function () { open(box.value); });
        box.addEventListener('blur', close);
        box.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (list.hidden) { open(''); } else { mark(at + (e.key === 'ArrowDown' ? 1 : -1)); }
            } else if (e.key === 'Enter' && !list.hidden) {
                e.preventDefault();
                if (shown[at]) { pick(shown[at]); }
            } else if (e.key === 'Escape' && !list.hidden) {
                e.preventDefault();
                e.stopPropagation();
                close();
            }
        });
        select.addEventListener('change', sync);
        if (select.form) { select.form.addEventListener('reset', function () { setTimeout(sync, 0); }); }
        select.wccCombo = box;
        select.wccComboSync = sync;
        sync();
        return box;
    }
    function sync(select) { if (select && select.wccComboSync) { select.wccComboSync(); } }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('select[data-wcc-combo]').forEach(enhance);
    });
    return { enhance: enhance, sync: sync };
})();
