/*
 * The batch bar of setup pages (DR-01). Markup: inc/batch_bar.php wcc_batch_bar_html(); server: wcc_batch_handle().
 *
 * The page draws its rows with a checkbox each (the selector is on the bar, data-batch-checkbox) and may define
 * window.wccBatchFilter() -> its current filters, so "all N matching" means the same rows on the server. The bar:
 * shows when something is ticked; Check all / Uncheck all; once every visible row is ticked it offers every row the
 * filters match; quick actions and "Edit fields" open the dialog; Preview shows the count and old -> new; Apply runs
 * it; a skipped item is named; the last batch can be undone for 24 hours.
 *
 * Strict CSP: an external file, listeners only, every value written with textContent.
 */
(function () {
    'use strict';

    var bar = document.getElementById('wccBatchBar');
    if (!bar) { return; }
    var dlg = document.getElementById('wccBatchDialog');
    var undoStrip = document.getElementById('wccBatchUndo');

    var fields = JSON.parse(bar.getAttribute('data-batch-fields') || '{}');
    var text = JSON.parse(bar.getAttribute('data-batch-text') || '{}');
    var selector = bar.getAttribute('data-batch-checkbox') || '';
    var endpoint = location.pathname;

    var scope = 'ids';        /* or 'matching' */
    var matchingCount = 0;
    var op = 'edit';          /* or 'retire' */
    var lastPreview = null;

    var countEl = bar.querySelector('.wcc-batch-n');
    var countLabel = bar.querySelector('.wcc-batch-n-label');
    var allLink = bar.querySelector('.wcc-batch-all');

    function fill(tpl, vars) {
        return String(tpl || '').replace(/:([a-z_]+)/g, function (m, k) { return Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m; });
    }
    function boxes() { return selector ? Array.prototype.slice.call(document.querySelectorAll(selector)) : []; }
    function visible(cb) {
        var row = cb.closest('tr') || cb;
        return row.offsetParent !== null && window.getComputedStyle(row).display !== 'none';
    }
    function selectedIds() {
        return boxes().filter(function (cb) { return cb.checked; }).map(function (cb) { return parseInt(cb.value, 10); }).filter(function (n) { return n > 0; });
    }
    function filterNow() { return typeof window.wccBatchFilter === 'function' ? window.wccBatchFilter() : {}; }
    function scopePayload() { return scope === 'matching' ? { matching: filterNow() } : { ids: selectedIds() }; }
    function notifyPage() {
        /* the page's own listeners (label printing counts the same boxes) */
        var any = boxes()[0];
        if (any) { any.dispatchEvent(new Event('change', { bubbles: true })); }
    }

    function refresh() {
        var n = scope === 'matching' ? matchingCount : selectedIds().length;
        bar.hidden = n === 0;
        countEl.textContent = String(n);
        countLabel.textContent = scope === 'matching' ? text.all_matching_n : text.selected;
        var vis = boxes().filter(visible);
        var allVisible = vis.length > 0 && vis.every(function (cb) { return cb.checked; });
        /* a page answers null while a filter the server cannot repeat is in use (a column filter on this page only):
           "all N matching" would then reach rows the person cannot see, so it is not offered */
        allLink.hidden = !(allVisible && scope === 'ids' && filterNow() !== null);
        allLink.textContent = text.all_matching_link;
    }

    function post(payload) {
        payload.batch = true;
        payload.csrf = window.WCC_CSRF || '';
        return fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload)
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, message: text.error }; });
        }).catch(function () { return { ok: false, message: text.error }; });
    }

    document.addEventListener('change', function (e) {
        if (!selector || !(e.target instanceof Element) || !e.target.matches(selector)) { return; }
        if (scope === 'matching' && !e.target.checked) { scope = 'ids'; }
        refresh();
    });
    /* a page's "select all" header box changes the boxes without a change event per box */
    document.addEventListener('click', function () { window.setTimeout(refresh, 0); }, true);

    allLink.addEventListener('click', function () {
        post({ action: 'count', scope: { matching: filterNow() } }).then(function (r) {
            if (r.ok) { scope = 'matching'; matchingCount = r.count; refresh(); }
        });
    });
    bar.querySelector('.wcc-batch-checkall').addEventListener('click', function () {
        boxes().filter(visible).forEach(function (cb) { cb.checked = true; });
        notifyPage();
        refresh();
    });
    bar.querySelector('.wcc-batch-clear').addEventListener('click', function () {
        boxes().forEach(function (cb) { cb.checked = false; });
        scope = 'ids';
        notifyPage();
        refresh();
    });

    /* ------------------------------------------------------------------ the dialog */
    var fieldSel = dlg.querySelector('.wcc-batch-field');
    var modeWrap = dlg.querySelector('.wcc-batch-mode-wrap');
    var modeSel = dlg.querySelector('.wcc-batch-mode');
    var findWrap = dlg.querySelector('.wcc-batch-find-wrap');
    var findIn = dlg.querySelector('.wcc-batch-find');
    var valueWrap = dlg.querySelector('.wcc-batch-value-wrap');
    var slot = dlg.querySelector('.wcc-batch-value-slot');
    var sensNote = dlg.querySelector('.wcc-batch-sensitive-note');
    var form = dlg.querySelector('.wcc-batch-form');
    var title = dlg.querySelector('#wccBatchTitle');
    var previewBox = dlg.querySelector('.wcc-batch-preview');
    var ackWrap = dlg.querySelector('.wcc-batch-ack-wrap');
    var ackBox = dlg.querySelector('.wcc-batch-ack');
    var ackText = dlg.querySelector('.wcc-batch-ack-text');
    var applyBtn = dlg.querySelector('.wcc-batch-apply');
    var editTitle = title.textContent;
    var opener = null;
    var valueEl = null;

    Object.keys(fields).forEach(function (col) {
        var o = document.createElement('option');
        o.value = col;
        o.textContent = fields[col].label;
        fieldSel.appendChild(o);
    });

    function resetPreview() {
        lastPreview = null;
        previewBox.replaceChildren();
        ackWrap.hidden = true;
        ackBox.checked = false;
        applyBtn.disabled = true;
    }

    function renderValue() {
        var f = fields[fieldSel.value] || {};
        var kind = f.kind || 'text';
        modeWrap.hidden = kind !== 'text';
        findWrap.hidden = !(kind === 'text' && modeSel.value === 'find_replace');
        sensNote.hidden = !f.sensitive;
        var el;
        if (kind === 'bool') {
            el = document.createElement('select');
            [['1', text.yes], ['0', text.no]].forEach(function (p) { var o = document.createElement('option'); o.value = p[0]; o.textContent = p[1]; el.appendChild(o); });
        } else if (kind === 'choice') {
            el = document.createElement('select');
            if (f.search) { el.appendChild(document.createElement('option')).value = ''; }   /* nothing chosen yet */
            (f.options || []).forEach(function (v) {
                var o = document.createElement('option');
                o.value = v;
                o.textContent = (f.labels && f.labels[v]) ? f.labels[v] : v;
                el.appendChild(o);
            });
            if (f.search) { el.id = 'wccBatchValue'; }   /* a long list: js/wcc-combo.js draws a search box over it (OP-109) */
        } else {
            el = document.createElement('input');
            el.type = kind === 'int' ? 'number' : 'text';
            if (kind === 'decimal') { el.inputMode = 'decimal'; el.pattern = '[0-9]{1,8}([.,][0-9]{1,2})?'; }   /* a price (DR-01) */
            if (kind === 'choice_new') {
                var dl = document.createElement('datalist');
                dl.id = 'wccBatchOptions';
                (f.options || []).forEach(function (v) { var o = document.createElement('option'); o.value = v; dl.appendChild(o); });
                slot.replaceChildren(dl);
                el.setAttribute('list', 'wccBatchOptions');
            }
        }
        el.className = 'wcc-batch-value';
        if (kind === 'choice_new') { slot.appendChild(el); } else { slot.replaceChildren(el); }
        valueEl = el;
        if (f.search && window.WccCombo) { WccCombo.enhance(el); }
        el.addEventListener('input', resetPreview);
        el.addEventListener('change', resetPreview);
        resetPreview();
    }

    function openDialog(which, field, from) {
        op = which;
        opener = from || null;
        form.hidden = op === 'retire';
        title.textContent = op === 'retire' ? text.retire_title : editTitle;
        if (field && fields[field]) { fieldSel.value = field; }
        modeSel.value = 'replace';
        findIn.value = '';
        renderValue();
        dlg.hidden = false;
        var first = op === 'retire' ? dlg.querySelector('.wcc-batch-preview-btn') : (field ? (valueEl.wccCombo || valueEl) : fieldSel);
        if (first) { first.focus(); }
        if (op === 'retire') { preview(); }
    }
    function closeDialog() {
        dlg.hidden = true;
        resetPreview();
        if (opener) { opener.focus(); }
    }

    function payload(action) {
        var p = { action: action, op: op, scope: scopePayload() };
        if (op === 'edit') {
            p.field = fieldSel.value;
            p.mode = modeSel.value;
            p.value = valueEl ? valueEl.value : '';
            p.find = findIn.value;
        }
        return p;
    }

    function cell(tag, value) { var c = document.createElement(tag); c.textContent = value; return c; }

    function renderPreview(r) {
        previewBox.replaceChildren();
        if (!r.ok) {
            previewBox.appendChild(cell('p', r.message || text.error)).className = 'wcc-batch-error';
            return;
        }
        var summary = op === 'retire'
            ? fill(text.retire_summary, { count: r.changed })
            : fill(text.summary, { count: r.count, changed: r.changed, unchanged: r.unchanged, skipped: (r.skipped || []).length });
        previewBox.appendChild(cell('p', summary)).className = 'wcc-batch-summary';
        if ((r.sample || []).length) {
            var wrap = document.createElement('div');
            wrap.className = 'wcc-batch-table-wrap';
            var tb = document.createElement('table');
            tb.className = 'wcc-batch-table';
            var head = document.createElement('tr');
            head.appendChild(cell('th', text.col_item));
            if (op === 'edit') { head.appendChild(cell('th', text.col_old)); head.appendChild(cell('th', text.col_new)); }
            tb.appendChild(head);
            r.sample.forEach(function (s) {
                var tr = document.createElement('tr');
                tr.appendChild(cell('td', s.label));
                if (op === 'edit') { tr.appendChild(cell('td', s.old)); tr.appendChild(cell('td', s['new'])); }
                tb.appendChild(tr);
            });
            wrap.appendChild(tb);
            previewBox.appendChild(wrap);
        }
        if ((r.skipped || []).length) {
            previewBox.appendChild(cell('p', fill(text.skipped_head, { n: r.skipped.length }))).className = 'wcc-batch-skipped-head';
            var ul = document.createElement('ul');
            ul.className = 'wcc-batch-skipped';
            r.skipped.forEach(function (s) { ul.appendChild(cell('li', s.label + ': ' + s.why)); });
            previewBox.appendChild(ul);
        }
        if (r.warning) {
            ackText.textContent = r.warning;
            ackWrap.hidden = false;
        }
        applyBtn.disabled = r.changed === 0 || (!!r.warning && !ackBox.checked);
        if (r.changed === 0) { previewBox.appendChild(cell('p', text.nothing_to_apply)); }
    }

    function preview() {
        if (op === 'edit' && valueEl && valueEl.value.trim() === '' && (fields[fieldSel.value] || {}).kind !== 'bool' && modeSel.value !== 'find_replace') {
            previewBox.replaceChildren(cell('p', text.value_required));
            return;
        }
        post(payload('preview')).then(function (r) { lastPreview = r; renderPreview(r); });
    }

    function apply() {
        var p = payload('apply');
        p.ack = ackBox.checked;
        applyBtn.disabled = true;
        post(p).then(function (r) {
            if (!r.ok) { renderPreview(r); return; }
            try { sessionStorage.setItem('wccBatchFlash', JSON.stringify({ message: r.message || '', notice: r.notice || '' })); } catch (e) { /* storage may be off */ }
            location.reload();
        });
    }

    fieldSel.addEventListener('change', renderValue);
    modeSel.addEventListener('change', function () { findWrap.hidden = modeSel.value !== 'find_replace'; resetPreview(); });
    findIn.addEventListener('input', resetPreview);
    ackBox.addEventListener('change', function () { applyBtn.disabled = !lastPreview || !lastPreview.ok || lastPreview.changed === 0 || !ackBox.checked; });
    dlg.querySelector('.wcc-batch-preview-btn').addEventListener('click', preview);
    applyBtn.addEventListener('click', apply);
    dlg.querySelector('.wcc-batch-cancel').addEventListener('click', closeDialog);
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeDialog(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !dlg.hidden) { e.preventDefault(); closeDialog(); } });

    bar.querySelectorAll('.wcc-batch-quick').forEach(function (b) {
        b.addEventListener('click', function () { openDialog('edit', b.getAttribute('data-batch-field'), b); });
    });
    bar.querySelector('.wcc-batch-edit').addEventListener('click', function (e) { openDialog('edit', '', e.currentTarget); });
    var retireBtn = bar.querySelector('.wcc-batch-retire');
    if (retireBtn) { retireBtn.addEventListener('click', function (e) { openDialog('retire', '', e.currentTarget); }); }

    /* ------------------------------------------------------------------ after a reload: the result, and undo */
    function showStrip(message, notice, run) {
        var t = undoStrip.querySelector('.wcc-batch-undo-text');
        var parts = [];
        if (message) { parts.push(message); }
        if (notice) { parts.push(notice); }
        /* date and time: the deadline is this time TOMORROW, so the time alone would read as today */
        if (run) { parts.push(fill(text.undo_text, { n: run.item_count, until: String(run.undo_until).slice(0, 16) })); }
        t.textContent = parts.join(' ');
        undoStrip.querySelector('.wcc-batch-undo-btn').hidden = !run;
        undoStrip.hidden = parts.length === 0;
    }
    var flash = null;
    try { flash = JSON.parse(sessionStorage.getItem('wccBatchFlash') || 'null'); sessionStorage.removeItem('wccBatchFlash'); } catch (e) { flash = null; }
    post({ action: 'last' }).then(function (r) {
        showStrip(flash ? flash.message : '', flash ? flash.notice : '', r.ok ? r.run : null);
    });
    undoStrip.querySelector('.wcc-batch-undo-btn').addEventListener('click', function () {
        if (!window.confirm(text.confirm_undo)) { return; }
        post({ action: 'undo' }).then(function (r) {
            try { sessionStorage.setItem('wccBatchFlash', JSON.stringify({ message: r.message || '', notice: r.notice || '' })); } catch (e) { /* storage may be off */ }
            location.reload();
        });
    });

    refresh();
})();
