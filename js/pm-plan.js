/* OP-105: the planner's window for one job or a selection, on the yearly plan and in the PM calendar's month. The list itself is made by
   the server; after a change the page is loaded again. Endpoint: api/pm_plan.php. */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const box = $('pmPlanJob');
    if (!box) { return; }
    const edit = $('pmPlanEdit');
    const back = $('pmPlanBack');
    const KEY = 'wccPmPlanSaid';
    let items = [];
    let picking = false;
    let opener = null;

    const said = sessionStorage.getItem(KEY);
    if (said) {
        sessionStorage.removeItem(KEY);
        const m = JSON.parse(said);
        if (m.failed.length) { openWccAlert(t('common.error'), t('pm_plan.not_all') + '\n' + m.text + '\n' + m.failed.join('\n')); } else { showToast(m.text, 'success'); }
    }

    const data = (chip) => JSON.parse(chip.dataset.j);
    /* OP-57: the production of the job's line, day by day from today */
    const ahead = $('pmPlanLines') ? JSON.parse($('pmPlanLines').textContent) : null;
    const lineOf = (j) => ahead && j.m in ahead.machines ? ahead.lines[ahead.machines[j.m]] : null;
    const line = (parent, tag, text) => { const n = document.createElement(tag); n.dir = 'auto'; n.textContent = text; parent.appendChild(n); return n; };
    const fail = (text) => { const p = $('pmPlanErr'); if (!p) { return; } p.textContent = text; p.hidden = text === ''; };

    function production(info, j) {
        const next = $('pmPlanFree');
        if (next) { next.hidden = true; next.textContent = ''; }
        const l = lineOf(j);
        if (!l) { return; }
        const now = l.days[ahead.dates.findIndex((d) => d[0] === j.date)];
        if (now === 'r' || now === 'f') { line(info, 'p', t(now === 'r' ? 'pm_lines.job_runs' : 'pm_lines.job_free', { line: l.name })).id = 'pmPlanJobLine'; }
        if (!next) { return; }
        line(next, 'span', t('pm_lines.next', { line: l.name }));
        const free = ahead.dates.map((d, i) => ({ date: d[0], name: d[1], off: l.off[i] === '1', free: l.days[i] === 'f' })).filter((d) => d.free && d.date !== j.date).slice(0, 8);
        if (free.length === 0) { line(next, 'p', t('pm_lines.next_none')); }
        free.forEach((d) => {
            const b = line(next, 'button', d.name + (d.off ? ' (' + t('pm_lines.day_off') + ')' : ''));
            b.type = 'button'; b.className = 'pill-btn'; b.dataset.day = d.date;
        });
        next.hidden = false;
    }

    function open(list, from) {
        const info = $('pmPlanJobInfo');
        const one = list.length === 1 ? list[0] : null;
        opener = from;
        items = list.filter((j) => j.job > 0);
        info.textContent = '';
        fail('');
        $('pmPlanJobTitle').textContent = one ? one.machine : tn('pm_plan.selected', list.length);
        if (one) {
            line(info, 'p', one.title);
            if (one.level) { line(info, 'p', one.level); }
            line(info, 'p', one.day + ', ' + one.time);
            line(info, 'p', one.sign + ' ' + one.state).id = 'pmPlanJobState';
            production(info, one);
            if (one.notes.length) { const ul = document.createElement('ul'); one.notes.forEach((n) => line(ul, 'li', n)); info.appendChild(ul); }
        }
        const order = $('pmPlanOrder');
        order.hidden = !(one && one.wo);
        if (one && one.wo) { order.href = '/_maint/wo_takeover.php?wo_id=' + one.wo; }
        if (edit) {
            edit.hidden = one ? one.may !== 'edit' : false;
            if (!one && $('pmPlanFree')) { $('pmPlanFree').hidden = true; }
            back.hidden = !(one && one.may === 'back');
            $('pmPlanReason').value = '';
            const first = one || list[0];
            $('pmPlanDate').value = first.date >= $('pmPlanDate').min ? first.date : $('pmPlanDate').min;
            $('pmPlanMonth').value = first.date.slice(0, 7);
            if ($('pmPlanMonth').selectedIndex < 0) { $('pmPlanMonth').selectedIndex = 0; }
        }
        openWccModal('pmPlanJob');
    }

    function close() {
        closeWccModal('pmPlanJob');
        if (opener && opener.isConnected) { opener.focus(); }
    }

    async function send(act, extra) {
        const buttons = box.querySelectorAll('[data-do]');
        fail('');
        buttons.forEach((b) => { b.disabled = true; });
        try {
            const r = await fetch('/api/pm_plan.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ csrf: window.WCC_CSRF || '', action: act, items: items.map((j) => [j.job, j.v]) }, extra)) });
            const a = await r.json();
            if (a.status !== 'success') { throw new Error(a.message || t('pm_plan.err.net')); }
            const name = (id) => { const j = items.find((x) => x.job === id); return j ? j.machine + ', ' + j.day : ''; };
            if (items.length === 1 && a.failed.length === 1) { throw new Error(a.failed[0].text); }
            sessionStorage.setItem(KEY, JSON.stringify({ text: a.message, failed: a.failed.slice(0, 10).map((f) => name(f.job) + ': ' + f.text) }));
            location.reload();
        } catch (e) {
            fail(e instanceof TypeError || e instanceof SyntaxError ? t('pm_plan.err.net') : e.message);
            buttons.forEach((b) => { b.disabled = false; });
        }
    }

    box.addEventListener('click', (e) => {
        const b = e.target.closest('button');
        if (e.target === box || (b && 'close' in b.dataset)) { close(); return; }
        if (b && b.dataset.day) { $('pmPlanDate').value = b.dataset.day; $('pmPlanDate').focus(); return; }
        if (!b || !b.dataset.do) { return; }
        if (b.dataset.do === 'move') { send('move', { to: $(b.dataset.from).value }); }
        else if (b.dataset.do === 'skip') {
            const reason = $('pmPlanReason').value.trim();
            if (!reason) { fail(t('pm_plan.err.reason')); $('pmPlanReason').focus(); return; }
            send('skip', { reason: reason });
        } else { send('back', {}); }
    });
    box.addEventListener('keydown', (e) => { if (e.key === 'Escape') { close(); } });

    /* a selection */
    const table = $('pmPlanTable');
    const may = (chip) => data(chip).may === 'edit';
    const picked = () => Array.from(document.querySelectorAll('.pmp-chip[data-j][aria-pressed="true"]'));
    function count() {
        $('pmPlanCount').textContent = tn('pm_plan.selected', picked().length);
        $('pmPlanChange').disabled = picked().length === 0;
    }
    function pick(on) {
        picking = on;
        table.classList.toggle('is-picking', on);
        $('pmPlanSelect').setAttribute('aria-pressed', on ? 'true' : 'false');
        $('pmPlanBar').hidden = !on;
        table.querySelectorAll('.pmp-chip[data-j]').forEach((c) => {
            if (on && may(c)) { c.setAttribute('aria-pressed', 'false'); } else { c.removeAttribute('aria-pressed'); }
            c.classList.toggle('is-fixed', on && !may(c));
        });
        count();
    }
    function toggle(chips) {
        const all = chips.filter((c) => c.hasAttribute('aria-pressed'));
        const on = all.some((c) => c.getAttribute('aria-pressed') === 'false');
        all.forEach((c) => c.setAttribute('aria-pressed', on ? 'true' : 'false'));
        count();
    }
    if (table && $('pmPlanSelect')) {
        $('pmPlanSelect').addEventListener('click', () => pick(!picking));
        $('pmPlanStop').addEventListener('click', () => { pick(false); $('pmPlanSelect').focus(); });
        $('pmPlanChange').addEventListener('click', () => open(picked().map(data), $('pmPlanChange')));
    }

    document.addEventListener('click', (e) => {
        const b = e.target.closest('button');
        if (!b) { return; }
        if (b.dataset.j) {
            if (picking) { if (b.hasAttribute('aria-pressed')) { toggle([b]); } return; }
            open([data(b)], b);
        } else if ('more' in b.dataset) {
            b.previousElementSibling.hidden = false;
            b.remove();
        } else if (b.dataset.pickMonth) {
            toggle(Array.from(table.querySelectorAll('td[data-m="' + b.dataset.pickMonth + '"] .pmp-chip[data-j]')));
        } else if ('pickRow' in b.dataset) {
            toggle(Array.from(b.closest('tr').querySelectorAll('.pmp-chip[data-j]')));
        }
    });
});
document.addEventListener('submit', function (e) {
    'use strict';
    const f = e.target;
    if (!f.dataset || !f.dataset.confirm || f.dataset.sure) { return; }
    e.preventDefault();
    openWccConfirm(f.dataset.confirm, function () { f.dataset.sure = '1'; f.requestSubmit(); });
});
