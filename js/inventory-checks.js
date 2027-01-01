/* Inventory checks (_mgmt/inventory_checks.php): the item actions in place.
 *
 * Every row's actions are ordinary forms that post to the page (and work without this file). Here a form marked
 * data-invc-ajax is sent to api/inventory_check.php instead, with the CSRF token in the X-CSRF-Token header
 * (wccJsonHeaders) and the body (wccWithCsrf), and the row is redrawn from the reply: its data-state - which
 * css/inventory-checks.css turns into the actions on screen - its chip, its record and, after a count, the
 * reveal: expected against counted with a pulsing green (within tolerance) or red (outside it) border.
 *
 * Everything is written with textContent / createElement. The expected quantity of a part is only ever in a
 * reply to its own count: the page never had it.
 */
(function () {
    'use strict';

    var API = '/api/inventory_check.php';
    var CHIP = { pending: '', found: ' is-ok', missing: ' is-err', counted: ' is-ok', awaiting_approval: ' is-warn', approved: ' is-info' };

    function payloadOf(form) {
        var out = {};
        new FormData(form).forEach(function (v, k) {
            if (k !== 'csrf' && k !== 'back' && typeof v === 'string') { out[k] = v; }
        });
        return out;
    }

    function fail(res) {
        var msg = (res && res.message) ? String(res.message) : t('invc.err.failed');
        if (typeof showToast === 'function') { showToast(msg, 'error'); }
        else if (typeof openWccAlert === 'function') { openWccAlert(t('common.error'), msg); }
    }

    function when(s) { return s ? String(s).slice(0, 16) : ''; }

    function pct(n) {
        var s = (Math.round(Number(n) * 100) / 100).toFixed(2);
        return s.replace(/\.?0+$/, '');
    }

    function span(text, cls) {
        var el = document.createElement('span');
        if (cls) { el.className = cls; }
        el.textContent = text;
        return el;
    }

    function clear(el) { while (el.firstChild) { el.removeChild(el.firstChild); } }

    function renderRecord(row, item) {
        var cell = row.querySelector('[data-invc-record]');
        if (!cell) { return; }
        clear(cell);
        if (item.done_by) { cell.appendChild(span(item.done_by + ' · ' + when(item.done_at))); }
        if (item.state === 'missing') {
            cell.appendChild(document.createElement('br'));
            cell.appendChild(span(t('invc.record.ticket', { ticket: item.ticket_id || '' }), 'pcm-chip is-err'));
            cell.appendChild(document.createElement('br'));
            cell.appendChild(span(item.missing_comment || '', 'pcm-empty'));
        }
        if (item.state === 'approved') {
            cell.appendChild(document.createElement('br'));
            cell.appendChild(span(t('invc.record.approved', { name: item.approved_by || '', at: when(item.approved_at) })));
            if (item.ledger_id) {
                cell.appendChild(document.createElement('br'));
                cell.appendChild(span(t('invc.record.ledger', { id: item.ledger_id }), 'pcm-empty'));
            }
        }
    }

    function renderResult(row, item, pulse) {
        var cell = row.querySelector('[data-invc-result]');
        if (!cell) { return; }
        clear(cell);
        if (item.state === 'pending' || typeof item.expected_qty !== 'number') { return; }
        var box = document.createElement('div');
        box.className = 'invc-result ' + (item.within_tolerance ? 'is-ok' : 'is-bad') + (pulse ? ' invc-pulse' : '');
        var diff = Number(item.difference);
        var parts = [
            [t('invc.result.expected'), String(item.expected_qty)],
            [t('invc.result.counted'), String(item.counted_qty)],
            [t('invc.result.difference'), (diff > 0 ? '+' : '') + String(diff)]
        ];
        parts.forEach(function (p) {
            var s = document.createElement('span');
            s.appendChild(document.createTextNode(p[0] + ' '));
            var b = document.createElement('b');
            b.textContent = p[1];
            s.appendChild(b);
            box.appendChild(s);
        });
        box.appendChild(span(t('invc.result.tolerance', { pct: pct(item.tolerance_pct) })));
        cell.appendChild(box);
    }

    function renderSummary(sum) {
        if (!sum) { return; }
        document.querySelectorAll('[data-invc-sum]').forEach(function (el) {
            var k = el.getAttribute('data-invc-sum');
            if (Object.prototype.hasOwnProperty.call(sum, k)) { el.textContent = String(sum[k]); }
        });
    }

    function apply(row, res, pulse) {
        var item = res.item;
        if (!item || typeof item.state !== 'string') { return; }
        row.setAttribute('data-state', item.state);
        if (item.self_done) { row.setAttribute('data-self', '1'); } else { row.removeAttribute('data-self'); }
        var chip = row.querySelector('[data-invc-chip]');
        if (chip) {
            chip.className = 'pcm-chip' + (CHIP[item.state] || '');
            chip.textContent = t('invc.state.' + item.state);
        }
        renderRecord(row, item);
        renderResult(row, item, pulse);
        renderSummary(res.summary);
        row.querySelectorAll('details[open]').forEach(function (d) { d.removeAttribute('open'); });
        row.querySelectorAll('input[name="counted"], textarea[name="comment"]').forEach(function (el) { el.value = ''; });
    }

    function busy(row, form, on) {
        if (row) { row.classList.toggle('is-busy', on); }
        form.querySelectorAll('button, input, textarea').forEach(function (el) { el.disabled = on; });
    }

    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form || typeof form.matches !== 'function' || !form.matches('form[data-invc-ajax]')) { return; }
        if (typeof fetch !== 'function' || typeof wccWithCsrf !== 'function' || typeof wccJsonHeaders !== 'function') { return; }
        ev.preventDefault();
        var row = form.closest('.invc-row');
        var body = payloadOf(form);
        busy(row, form, true);
        fetch(API, {
            method: 'POST',
            credentials: 'same-origin',
            headers: wccJsonHeaders(),
            body: JSON.stringify(wccWithCsrf(body))
        }).then(function (r) {
            return r.json().catch(function () { return { status: 'error' }; });
        }).then(function (res) {
            busy(row, form, false);
            if (!res || res.status !== 'success') { fail(res); return; }
            if (row) { apply(row, res, body.action === 'count'); }
            /* the page's notice belongs to the last full load; after a row action it would describe the past (OP-39) */
            var flash = document.querySelector('[data-invc-flash]');
            if (flash) { flash.hidden = true; }
            if (typeof showToast === 'function' && res.message) {
                showToast(String(res.message), (body.action === 'count' && res.within === false) ? 'warning' : 'success');
            }
        }).catch(function () {
            busy(row, form, false);
            fail(null);
        });
    });
})();
