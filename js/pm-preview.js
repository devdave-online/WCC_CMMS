/* OP-106: the closest checklist is proposed when a machine and a level are chosen, and what the order will hold is shown.
   One binding for every form that makes a schedule or an order:
     wccPmPreview({ machine: () => id, level: select or null, checklist: select, parts: () => [ids] or null, box: element })
   or in the markup: <div class="pm-preview" data-pm-preview data-machine="#a" data-level="#b" data-checklist="#c" hidden></div>
   Answers are drawn with textContent only. */
(function () {
    'use strict';

    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = text; }
        return e;
    }
    function auto(node) { node.dir = 'auto'; return node; }

    async function ask(machine, level, checklist, parts) {
        const q = new URLSearchParams({ machine: String(machine) });
        if (level) { q.set('level', level); }
        if (checklist) { q.set('checklist', checklist); }
        (parts || []).forEach((p) => q.append('parts[]', p));
        const r = await fetch('/api/pm_preview.php?' + q.toString(), { credentials: 'same-origin' });
        const d = await r.json();
        if (!r.ok || d.status !== 'success') { throw new Error(d.message || ''); }
        return d;
    }

    const SCOPE = { machine: 'pm_levels.closest_machine', type: 'pm_levels.closest_type', category: 'pm_levels.closest_category' };

    function draw(box, order, scope) {
        box.replaceChildren();
        if (scope) { box.appendChild(el('p', 'pm-preview-scope', t(SCOPE[scope] || SCOPE.category))); }
        if (!order) { box.hidden = !scope; return; }
        box.appendChild(el('strong', '', t('pm_levels.preview_title')));
        if (order.safety_note) { box.appendChild(auto(el('p', 'pm-preview-note', order.safety_note))); }
        let tasks = 0;
        order.levels.forEach((l) => {
            const several = order.levels.length > 1;
            if (l.name || l.title) { box.appendChild(auto(el('h4', '', several && l.name ? l.name : (l.title || l.name)))); }
            if (!l.tasks.length) { box.appendChild(el('p', 'pm-note', t('pm_levels.preview_no_tasks'))); return; }
            const ul = el('ul');
            l.tasks.forEach((k) => {
                tasks += 1;
                const li = el('li');
                li.appendChild(auto(el('span', '', k.text)));
                if (k.mins > 0) { li.appendChild(el('span', 'text-muted', ' ' + t('pm_levels.preview_mins', { n: k.mins }))); }
                ul.appendChild(li);
            });
            box.appendChild(ul);
        });
        if (order.parts.length) {
            box.appendChild(el('h4', '', t('pm_levels.preview_parts')));
            const ul = el('ul');
            order.parts.forEach((p) => { const li = el('li'); li.appendChild(auto(el('span', '', p.name))); li.appendChild(el('span', '', ' × ' + p.qty)); ul.appendChild(li); });
            box.appendChild(ul);
        }
        box.appendChild(el('p', 'pm-note', order.minutes > 0 ? t('pm_levels.preview_total', { tasks: tasks, mins: order.minutes }) : t('pm_levels.preview_total_none', { tasks: tasks })));
        if (order.twice > 0) { box.appendChild(el('p', 'pm-note', t('pm_levels.preview_twice', { n: order.twice }))); }
        order.missing.forEach((m) => box.appendChild(auto(el('p', 'pm-preview-warn', t('pm_levels.preview_missing', { level: m })))));
        box.hidden = false;
    }

    function bind(o) {
        let proposed = null;   /* what was proposed last: a choice the person made is never replaced */
        let turn = 0;
        o.box.setAttribute('role', 'status');
        async function run(propose) {
            const machine = o.machine();
            const mine = ++turn;
            if (!machine) { o.box.hidden = true; return; }
            try {
                const level = o.level ? o.level.value : '';
                let d = await ask(machine, level, o.checklist.value, o.parts ? o.parts() : null);
                if (mine !== turn) { return; }
                let scope = '';
                if (propose && level && (o.checklist.value === '' || o.checklist.value === proposed)) {
                    const s = d.standards.find((x) => String(x.level_id) === String(level));
                    const want = s ? String(s.checklist_id) : '';
                    if (o.checklist.value !== want) {
                        o.checklist.value = want;
                        d = await ask(machine, level, o.checklist.value, o.parts ? o.parts() : null);
                        if (mine !== turn) { return; }
                    }
                    proposed = s ? want : null;
                    scope = s ? s.scope : '';
                } else if (level && proposed !== null && o.checklist.value === proposed) {
                    const s = d.standards.find((x) => String(x.level_id) === String(level));
                    scope = s ? s.scope : '';
                }
                draw(o.box, d.order, scope);
            } catch (e) {
                if (mine !== turn) { return; }
                o.box.replaceChildren(el('p', 'pm-preview-warn', t('pm_levels.preview_failed')));
                o.box.hidden = false;
            }
        }
        if (o.level) { o.level.addEventListener('change', () => run(true)); }
        o.checklist.addEventListener('change', () => run(false));
        return { machineChanged: () => run(true), refresh: () => run(false) };
    }
    window.wccPmPreview = bind;
    window.wccPmStandards = (machine) => ask(machine).then((d) => d.standards);

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-pm-preview]').forEach((box) => {
            const get = (k) => (box.dataset[k] ? document.querySelector(box.dataset[k]) : null);
            const machine = get('machine');
            const checklist = get('checklist');
            if (!machine || !checklist) { return; }
            const form = checklist.form;
            const parts = box.dataset.parts ? () => Array.from(form.querySelectorAll('input[name="' + box.dataset.parts + '"]:checked')).map((i) => i.value) : null;
            const b = bind({ machine: () => machine.value, level: get('level'), checklist: checklist, parts: parts, box: box });
            machine.addEventListener('change', b.machineChanged);
            if (parts) { form.addEventListener('change', (ev) => { if (ev.target.name === box.dataset.parts) { b.refresh(); } }); }
        });
    });
}());
