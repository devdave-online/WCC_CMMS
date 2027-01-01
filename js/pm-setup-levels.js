/* OP-106: the checklist form of PM setup, step 3 - lower levels, standards, default parts, safety note.
   wccPmChecklistForm.fill({ includes: [ids], standards: [{scope, target, name}], parts: [{part_id, name, qty}], note: '' }) */
window.wccPmChecklistForm = (function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const FOR = { machine: 'pm_levels.for_machine', type: 'pm_levels.for_type', category: 'pm_levels.for_category' };

    function hidden(name, value) {
        const i = document.createElement('input');
        i.type = 'hidden';
        i.name = name;
        i.value = String(value);
        return i;
    }

    function row(list, key, text) {
        if (Array.from(list.children).some((li) => li.dataset.key === key)) { return null; }
        const li = document.createElement('li');
        li.dataset.key = key;
        const s = document.createElement('span');
        s.dir = 'auto';
        s.textContent = text;
        li.appendChild(s);
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'pill-btn pill-outline pill-sm';
        x.textContent = '×';
        x.setAttribute('aria-label', t('pm_levels.take_off', { name: text }));
        x.addEventListener('click', () => li.remove());
        li.appendChild(x);
        list.appendChild(li);
        return li;
    }

    function addStandard(scope, target, name) {
        const li = row($('pmClStandards'), scope + '|' + target, t(FOR[scope], { name: name }));
        if (li) { li.append(hidden('std_scope[]', scope), hidden('std_target[]', target)); }
    }

    function addPart(id, name, qty) {
        const li = row($('pmClParts'), String(id), name);
        if (!li) { return; }
        const q = document.createElement('input');
        q.type = 'number';
        q.name = 'part_qtys[]';
        q.min = '1';
        q.max = '9999';
        q.required = true;
        q.value = String(qty);
        q.setAttribute('aria-label', t('pm_levels.qty_of', { name: name }));
        li.insertBefore(q, li.lastChild);
        li.append(hidden('part_ids[]', id));
    }

    /* only the levels below the checklist's own can be ticked; a level that is no longer lower loses its tick */
    function levels() {
        const own = $('checklist_level').value;
        const rows = Array.from(document.querySelectorAll('#pmClIncludes [data-level-id]'));
        const at = rows.find((r) => r.dataset.levelId === own);
        let shown = 0;
        rows.forEach((r) => {
            const lower = !!at && Number(r.dataset.levelOrder) < Number(at.dataset.levelOrder);
            r.hidden = !lower;
            if (lower) { shown += 1; } else { r.querySelector('input').checked = false; }
        });
        $('pmClIncludesNone').hidden = shown > 0;
    }

    function fill(d) {
        $('pmClStandards').replaceChildren();
        $('pmClParts').replaceChildren();
        document.querySelectorAll('#pmClIncludes input').forEach((i) => { i.checked = (d.includes || []).indexOf(Number(i.value)) !== -1; });
        levels();
        (d.standards || []).forEach((s) => addStandard(s.scope, s.target, s.name));
        (d.parts || []).forEach((p) => addPart(p.part_id, p.name, p.qty));
        $('pmClNote').value = d.note || '';
    }

    document.addEventListener('DOMContentLoaded', () => {
        if (!$('pmClMore')) { return; }
        $('checklist_level').addEventListener('change', levels);
        const taker = (select, take) => select.addEventListener('change', () => {
            const o = select.options[select.selectedIndex];
            if (!o || o.value === '') { return; }
            take(o.value, o.textContent);
            select.value = '';
            if (window.WccCombo) { window.WccCombo.sync(select); }
        });
        document.querySelectorAll('[data-std-scope]').forEach((s) => taker(s, (v, name) => addStandard(s.dataset.stdScope, v, name)));
        taker($('pmClPartAdd'), (v, name) => addPart(v, name, 1));
        levels();
    });
    return { fill: fill };
}());
