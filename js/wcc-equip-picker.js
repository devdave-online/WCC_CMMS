/**
 * The equipment picker: workshop filter, line filter, equipment search, line-slot mode.
 *
 * Extracted from register.php on 2026-09-22, when the one-pass ticket workflow
 * (inc/ticket_workflow.php) gave a second page the same job. Both register.php and
 * register_s1.php call WccEquipPicker.init() over identical markup; the ids the functions below
 * reach for - equip_search, equip_id, filter_workshop, filter_line, searchbox_dropdown,
 * equip_name, equip_line, repeat_warning - are that contract.
 *
 * Behaviour is register.php's, unchanged: the search matches name, asset UUID and old purchase
 * code; choosing a production line switches to slot mode and offers the line's slots, marking
 * one with no equipment behind it as Phantom; and a machine with a fault in the last 48 hours
 * raises the repeat warning.
 *
 * 2026-10-15 (usability walkthrough): each equipment suggestion also says where the machine stands
 * (workshop / line), so two machines with the same name can be told apart, and every word the
 * picker shows comes from the language pack.
 */
window.WccEquipPicker = (function () {
    'use strict';

    /* Every suggestion is built with createElement + textContent: names, codes and places are data and
       never reach markup. (They used to go through innerHTML behind an escaper whose fallback was once
       String(s) - no escaping - on a page without js/wcc-ui.js, which made a missing script a stored XSS.) */
    const tr = (key, fallback, vars) => (typeof t === 'function' ? t(key, vars) : fallback);
    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined && text !== null) { e.textContent = String(text); }
        return e;
    }
    /* "-- Clear selection --": first entry of the workshop and line lists */
    function clearItem(onPick) {
        const div = el('div', 'searchbox-item');
        const span = el('span', 'item-name', tr('ticket.picker.clear', '-- Clear selection --'));
        span.style.color = 'var(--text-secondary)';
        div.appendChild(span);
        div.onclick = onPick;
        return div;
    }
    function emptyNote(text) { return el('div', 'searchbox-empty', text); }

    let equipmentData = [];
    let filteredEquipment = [];
    let productionLines = [];

    /* Wire the page up. Called by each page's own load handler, so a page can do its own
       work as well - the one-pass form has repair fields to default. */
    async function init(cfg) {
        cfg = cfg || {};
        allWorkshops = cfg.workshops || [];
        allLines = cfg.lines || [];
        productionLines = allLines;

        /* Today and now on the reporter's clock. valueAsDate writes the UTC date, so from midnight until the
           UTC offset (00:00-03:00 here) a report defaulted to yesterday beside a local time; and hour12:false
           can print midnight as "24:05", which a time field refuses (2026-10-14). */
        const now = new Date();
        const p2 = (n) => String(n).padStart(2, '0');
        document.getElementById('report_date').value = `${now.getFullYear()}-${p2(now.getMonth() + 1)}-${p2(now.getDate())}`;
        document.getElementById('report_time').value = `${p2(now.getHours())}:${p2(now.getMinutes())}`;

        try {
            const resp = await fetch('/api/get_equipment.php');
            const result = await resp.json();
            if(result.status === 'success') {
                equipmentData = result.data;
                filteredEquipment = [...equipmentData];
            }
        } catch (e) { console.error("Equip load error"); }

        /* 2026-10-22: the listeners go on as soon as the machines are known. They used to wait for the team list
           below as well, so text typed in that gap (a quick person, or a slow server) found no listener and the
           dropdown stayed shut until the next key. Whatever was typed meanwhile is shown at once. */
        // Setup Searchbox Listeners
        document.getElementById('equip_search').addEventListener('input', function() { renderSearchDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('equip_search').addEventListener('focus', function() { renderSearchDropdown(this.value.trim().toLowerCase()); });

        document.getElementById('filter_workshop_input').addEventListener('input', function() { renderWorkshopDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_workshop_input').addEventListener('focus', function() { renderWorkshopDropdown(this.value.trim().toLowerCase()); });

        document.getElementById('filter_line_input').addEventListener('input', function() { renderLineDropdown(this.value.trim().toLowerCase()); });
        document.getElementById('filter_line_input').addEventListener('focus', function() { renderLineDropdown(this.value.trim().toLowerCase()); });

        // Hide dropdowns on click outside
        document.addEventListener('click', function(e) {
            if(!e.target.closest('#filter_workshop_input') && !e.target.closest('#workshop_dropdown')) {
                document.getElementById('workshop_dropdown').style.display = 'none';
            }
            if(!e.target.closest('#filter_line_input') && !e.target.closest('#line_dropdown')) {
                document.getElementById('line_dropdown').style.display = 'none';
            }
            if(!e.target.closest('#equip_search') && !e.target.closest('#searchbox_dropdown')) {
                document.getElementById('searchbox_dropdown').style.display = 'none';
            }
        });

        const typed = document.getElementById('equip_search');
        if (document.activeElement === typed && typed.value.trim() !== '') {
            renderSearchDropdown(typed.value.trim().toLowerCase());
        }

        await loadTeamMembers('ticket.pic', 'pic');
    }

    let allWorkshops = [];
    let allLines = [];

    function renderWorkshopDropdown(query) {
        const dropdown = document.getElementById('workshop_dropdown');
        dropdown.innerHTML = '';
        
        let matches = allWorkshops.filter(w => !query || w.name.toLowerCase().includes(query));

        // Add "All Workshops" clear option
        dropdown.appendChild(clearItem(function() {
            document.getElementById('filter_workshop').value = '';
            document.getElementById('filter_workshop_input').value = '';
            document.getElementById('filter_line').value = '';
            document.getElementById('filter_line_input').value = '';
            dropdown.style.display = 'none';
            filterEquipment();
        }));

        if (matches.length === 0) {
            dropdown.appendChild(emptyNote(tr('ticket.picker.no_workshops', 'No workshops found.')));
            dropdown.style.display = 'block'; return;
        }

        matches.forEach(w => {
            const div = el('div', 'searchbox-item');
            div.appendChild(el('span', 'item-name', w.name));
            div.appendChild(el('span', 'item-uuid', tr('ticket.picker.workshop_no', 'Workshop #' + w.display_order, { n: w.display_order })));
            div.onclick = function() {
                document.getElementById('filter_workshop').value = w.workshop_id;
                document.getElementById('filter_workshop_input').value = w.name;
                document.getElementById('filter_line').value = '';
                document.getElementById('filter_line_input').value = '';
                dropdown.style.display = 'none';
                filterEquipment();
            };
            dropdown.appendChild(div);
        });
        dropdown.style.display = 'block';
    }

    function renderLineDropdown(query) {
        const dropdown = document.getElementById('line_dropdown');
        dropdown.innerHTML = '';
        
        const w_id = document.getElementById('filter_workshop').value;
        let validLines = allLines;
        if (w_id) {
            validLines = allLines.filter(l => String(l.workshop_id) === String(w_id));
        }
        
        let matches = validLines.filter(l => !query || l.name.toLowerCase().includes(query));
        
        dropdown.appendChild(clearItem(function() {
            document.getElementById('filter_line').value = '';
            document.getElementById('filter_line_input').value = '';
            dropdown.style.display = 'none';
            filterEquipment();
        }));

        if (matches.length === 0) {
            dropdown.appendChild(emptyNote(tr('ticket.picker.no_lines', 'No lines found.')));
            dropdown.style.display = 'block'; return;
        }

        matches.forEach(l => {
            const div = el('div', 'searchbox-item');
            const code = l.sub_segment_id || l.line_id;
            div.appendChild(el('span', 'item-name', l.name));
            div.appendChild(el('span', 'item-uuid', tr('ticket.picker.line_code', 'Line code: ' + code, { code: code })));
            div.onclick = function() {
                document.getElementById('filter_line').value = l.line_id;
                document.getElementById('filter_line_input').value = l.name;
                
                // Reverse autocomplete workshop
                if (!w_id) {
                    const ws = allWorkshops.find(w => String(w.workshop_id) === String(l.workshop_id));
                    if (ws) {
                        document.getElementById('filter_workshop').value = ws.workshop_id;
                        document.getElementById('filter_workshop_input').value = ws.name;
                    }
                }
                dropdown.style.display = 'none';
                filterEquipment();
            };
            dropdown.appendChild(div);
        });
        dropdown.style.display = 'block';
    }

    let isSlotMode = false;
    let currentLineSlots = [];

    async function fetchLineSlots(line_id) {
        try {
            const resp = await fetch('/api/get_line_slots.php?line_id=' + line_id);
            const res = await resp.json();
            if (res.status === 'success') {
                isSlotMode = true;
                currentLineSlots = res.data;
                document.getElementById('equip_id').value = '';
                document.getElementById('equip_search').value = '';
                autoFillEquipment();
                renderSearchDropdown(document.getElementById('equip_search').value.trim().toLowerCase());
            }
        } catch (e) { console.error("Slot load error", e); }
    }

    function filterEquipment() {
        const w_id = document.getElementById('filter_workshop').value;
        const l_id = document.getElementById('filter_line').value;

        if (l_id) {
            fetchLineSlots(l_id);
            return;
        }
        
        isSlotMode = false;

        filteredEquipment = equipmentData.filter(item => {
            if (w_id && String(item.workshop_id) !== String(w_id)) return false;
            return true;
        });

        const currentSelectedId = document.getElementById('equip_id').value;
        if (currentSelectedId) {
            if (!filteredEquipment.find(e => String(e.equip_id) === String(currentSelectedId))) {
                document.getElementById('equip_id').value = '';
                document.getElementById('equip_search').value = '';
                autoFillEquipment();
            }
        }
        renderSearchDropdown(document.getElementById('equip_search').value.trim().toLowerCase());
    }

    function renderSearchDropdown(query) {
        const dropdown = document.getElementById('searchbox_dropdown');
        dropdown.innerHTML = '';

        if (isSlotMode) {
            if (currentLineSlots.length === 0) {
                dropdown.appendChild(emptyNote(tr('ticket.picker.no_slots', 'This line has no slots configured.')));
                dropdown.style.display = 'block'; return;
            }
            const matches = currentLineSlots.filter(item => {
                if(!query) return true;
                return (item.slot_name && item.slot_name.toLowerCase().includes(query)) ||
                       (item.equip_name && item.equip_name.toLowerCase().includes(query));
            });
            
            if (matches.length === 0) {
                dropdown.appendChild(emptyNote(tr('ticket.picker.no_matching_slots', 'No matching slots.')));
                dropdown.style.display = 'block'; return;
            }

            matches.forEach(item => {
                const div = el('div', 'searchbox-item');
                const name = el('span', 'item-name', tr('ticket.picker.slot', 'Slot: ' + item.slot_name, { name: item.slot_name }));
                if (Number(item.is_placeholder) === 1) {   /* DR-06 / A18: the flag, not a missing UUID */
                    const badge = el('span', '', tr('ticket.picker.phantom', '(Phantom)'));
                    badge.style.cssText = 'color:var(--warning); font-size:10px; margin-left:5px;';
                    name.append(' ', badge);
                }
                div.appendChild(name);
                div.appendChild(el('span', 'item-uuid', item.equip_name || tr('ticket.picker.no_equipment_mapped', 'No equipment mapped')));
                div.onclick = function() {
                    if (!item.allocated_equip_id) {
                        const msg = tr('ticket.picker.slot_unallocated', 'This slot has no equipment allocated to it.');
                        if (typeof openWccAlert === 'function') { openWccAlert(tr('common.error', 'Error'), msg); } else { alert(msg); }
                        return;
                    }
                    document.getElementById('equip_id').value = item.allocated_equip_id;
                    document.getElementById('equip_search').value = item.slot_name + " (" + (item.equip_name || tr('ticket.picker.unmapped', 'Unmapped')) + ")";
                    dropdown.style.display = 'none';
                    
                    const spoofed = {
                        equip_id: item.allocated_equip_id,
                        equip_name: item.equip_name || (item.slot_name + "_ph"),
                        plant_name: document.getElementById('filter_workshop_input').value,
                        line_name: document.getElementById('filter_line_input').value,
                        recent_count: item.recent_count || 0
                    };
                    const idx = equipmentData.findIndex(e => String(e.equip_id) === String(item.allocated_equip_id));
                    if (idx === -1) equipmentData.push(spoofed);
                    else equipmentData[idx] = Object.assign(equipmentData[idx], spoofed);
                    
                    autoFillEquipment();
                };
                dropdown.appendChild(div);
            });
            dropdown.style.display = 'block';
            return;
        }

        if (filteredEquipment.length === 0) {
            dropdown.style.display = 'none'; return;
        }

        const matches = filteredEquipment.filter(item => {
            if(!query) return true;
            return (item.equip_name && item.equip_name.toLowerCase().includes(query)) ||
                   (item.asset_uuid && item.asset_uuid.toLowerCase().includes(query)) ||
                   (item.asset_purchase_id && item.asset_purchase_id.toLowerCase().includes(query));
        });

        if (matches.length === 0) {
            dropdown.appendChild(emptyNote(tr('ticket.no_equipment', 'No equipment found.')));
            dropdown.style.display = 'block'; return;
        }

        const na = tr('common.na', 'N/A');
        matches.forEach(item => {
            const div = el('div', 'searchbox-item');
            div.appendChild(el('span', 'item-name', item.equip_name));
            /* the codes, then WHERE it stands: several machines share a name ("3-Axis Machining Centre 01"
               in two workshops), and only the workshop and line tell them apart */
            const uuid = item.asset_uuid || na;
            let codes = tr('ticket.picker.uuid', 'UUID: ' + uuid, { uuid: uuid });
            if (item.asset_purchase_id) {
                codes += ' · ' + tr('ticket.picker.old_code', 'Old code: ' + item.asset_purchase_id, { code: item.asset_purchase_id });
            }
            div.appendChild(el('span', 'item-uuid', codes));
            div.appendChild(el('span', 'item-uuid item-where', '🏭 ' + (item.plant_name || na) + ' / ' + (item.line_name || na)));
            div.onclick = function() {
                document.getElementById('equip_id').value = item.equip_id;
                document.getElementById('equip_search').value = item.equip_name;
                dropdown.style.display = 'none';
                autoFillEquipment();
            };
            dropdown.appendChild(div);
        });

        dropdown.style.display = 'block';
    }

    /**
     * Fill a <select> with the people the SERVER says belong to an audience. The audience is a
     * name ('ticket.pic', 'ticket.escalation'); inc/people.php decides who that is. Passing
     * 'none' as the placeholder gives the escalation picker its "-- No Escalation --" default.
     * With equipId, the people Responsible or Accountable for that machine (People & Competence)
     * come first, in their own group; the choice already made is kept.
     */
    async function loadTeamMembers(role, elementId, placeholder, equipId) {
        const tr = (k, fb) => (typeof t === 'function' ? t(k) : fb);
        try {
            const response = await fetch('/api/get_team.php?audience=' + encodeURIComponent(role)
                + (equipId ? '&equip_id=' + encodeURIComponent(equipId) : ''));
            const result = await response.json();
            const dropdown = document.getElementById(elementId);
            if (!dropdown) { return; }
            const people = Array.isArray(result.data) ? result.data : [];
            const responsible = people.filter(m => m.raci === 'R' || m.raci === 'A')
                .sort((a, b) => (a.raci_rank || 0) - (b.raci_rank || 0));
            dropdown.wccPeople = { placeholder: placeholder, responsible: responsible, rest: people.filter(m => !responsible.includes(m)) };
            const search = document.getElementById(elementId + '_search');
            if (dropdown.tagName === 'INPUT') {   /* DR-09: a search box with the list under it, like the machine picker */
                wirePeopleCombo(dropdown, search);
                if (search && document.activeElement === search) { openPeopleList(dropdown, search); }
                return;
            }
            renderPeople(dropdown, search ? search.value : '');
            wirePeopleSearch(dropdown, search);
        } catch (e) { console.error("Team load error", e); }
    }

    /**
     * DR-09 (David 2026-12-06: "should be one the same as in machine selection, dropdown searchbox / filter combo"):
     * the person picker on the ticket forms is one search box ("<id>_search"), the matching people in a list under it
     * ("<id>_dropdown") and the choice in a hidden field ("<id>"). The machine's Responsible / Accountable come first.
     * Typing again clears the choice: a pick from the list is the only way in, as for the machine.
     */
    function renderPeopleList(hidden, query) {
        const p = hidden.wccPeople;
        const list = document.getElementById(hidden.id + '_dropdown');
        if (!p || !list) { return; }
        const tr = (k, fb, v) => (typeof t === 'function' ? t(k, v) : fb);
        const q = String(query || '').trim().toLowerCase();
        const hit = m => q === '' || String(m.full_name || '').toLowerCase().includes(q) || String(m.badge_number || '').toLowerCase().includes(q);
        const gateMark = m => m.gate === 'block' ? '⛔ ' + tr('pcm.gate.picker_block', 'not qualified - needs a supervisor')
            : (m.gate === 'warn' ? '⚠ ' + tr('pcm.gate.picker_warn', 'not fully qualified') : '');
        const item = (m, raci) => {
            const div = el('div', 'searchbox-item');
            div.setAttribute('role', 'option');
            div.dataset.value = m.badge_number || m.full_name;
            div.appendChild(el('span', 'item-name', m.full_name || m.badge_number));
            const sub = [m.badge_number || '', raci, gateMark(m)].filter(s => s !== '').join(' · ');
            if (sub !== '') { div.appendChild(el('span', 'item-uuid', sub)); }
            div.addEventListener('click', function () { pickPerson(hidden, m); });
            return div;
        };
        const responsible = p.responsible.filter(hit);
        const rest = p.rest.filter(hit);
        list.replaceChildren();
        if (responsible.length === 0 && rest.length === 0) { list.appendChild(emptyNote(tr('common.no_results', 'No results found.'))); return; }
        if (responsible.length) {
            list.appendChild(el('div', 'searchbox-group', tr('pcm.resp.pic_group', 'Responsible for this machine')));
            responsible.forEach(m => list.appendChild(item(m, tr('pcm.resp.raci.' + m.raci.toLowerCase(), m.raci))));
            if (rest.length) { list.appendChild(el('div', 'searchbox-group', tr('pcm.resp.pic_everyone', 'Everyone'))); }
        }
        rest.forEach(m => list.appendChild(item(m, '')));
    }

    function pickPerson(hidden, m) {
        hidden.value = m.badge_number || m.full_name;
        const search = document.getElementById(hidden.id + '_search');
        const list = document.getElementById(hidden.id + '_dropdown');
        if (search) {
            search.value = (m.full_name || m.badge_number) + (m.badge_number && m.full_name ? ' (' + m.badge_number + ')' : '');
            search.dataset.picked = search.value;
            search.classList.remove('is-invalid');
            search.removeAttribute('aria-invalid');
            search.setAttribute('aria-expanded', 'false');
        }
        if (list) { list.style.display = 'none'; }
        hidden.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function openPeopleList(hidden, search) {
        const list = document.getElementById(hidden.id + '_dropdown');
        if (!list) { return; }
        /* the box still showing the choice made lists everyone, so another person is one click away */
        renderPeopleList(hidden, search.value === (search.dataset.picked || null) ? '' : search.value);
        list.style.display = 'block';
        search.setAttribute('aria-expanded', 'true');
    }

    function wirePeopleCombo(hidden, search) {
        if (!search || search.dataset.wccWired === '1') { return; }
        search.dataset.wccWired = '1';
        const list = document.getElementById(hidden.id + '_dropdown');
        const close = () => { if (list) { list.style.display = 'none'; } search.setAttribute('aria-expanded', 'false'); };
        search.addEventListener('focus', function () { openPeopleList(hidden, search); });
        search.addEventListener('input', function () {
            if (hidden.value !== '') { hidden.value = ''; delete search.dataset.picked; hidden.dispatchEvent(new Event('change', { bubbles: true })); }
            openPeopleList(hidden, search);
        });
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { close(); return; }
            if (e.key !== 'Enter') { return; }
            e.preventDefault();
            const people = list ? list.querySelectorAll('.searchbox-item') : [];
            if (people.length === 1) { people[0].click(); }   /* exactly one left: Enter chooses them */
        });
        document.addEventListener('click', function (e) {
            if (!e.target.closest('#' + search.id) && !(list && e.target.closest('#' + list.id))) { close(); }
        });
    }

    /**
     * Draw a people <select> from what loadTeamMembers() fetched, narrowed to the people whose name or badge contains
     * the typed text (OP-69, David 2026-10-22: "Yes, searchable picker"). The machine's Responsible / Accountable stay
     * first; a choice already made is kept even when the text no longer matches it, so typing never drops it silently.
     */
    function renderPeople(dropdown, query) {
        const p = dropdown.wccPeople;
        if (!p) { return; }
        const tr = (k, fb, v) => (typeof t === 'function' ? t(k, v) : fb);
        const q = String(query || '').trim().toLowerCase();
        const keep = dropdown.value;
        const hit = m => q === '' || String(m.full_name || '').toLowerCase().includes(q) || String(m.badge_number || '').toLowerCase().includes(q)
            || (keep !== '' && (m.badge_number || m.full_name) === keep);
        const gateMark = m => m.gate === 'block' ? ' · ⛔ ' + tr('pcm.gate.picker_block', 'not qualified - needs a supervisor')
            : (m.gate === 'warn' ? ' · ⚠ ' + tr('pcm.gate.picker_warn', 'not fully qualified') : '');
        const option = (value, text) => { const o = document.createElement('option'); o.value = value; o.textContent = text; return o; };
        const responsible = p.responsible.filter(hit);
        const rest = p.rest.filter(hit);
        const found = responsible.length + rest.length;
        dropdown.replaceChildren(p.placeholder === 'none'
            ? option('None', tr('ticket.no_escalation', '-- No Escalation --'))
            : option('', q === '' ? '-- ' + tr('common.select', 'Select') + ' --' : '-- ' + tr('ticket.register.pic_found', found + ' found', { n: found }) + ' --'));
        let target = dropdown;
        if (responsible.length) {
            const first = document.createElement('optgroup');
            first.label = tr('pcm.resp.pic_group', 'Responsible for this machine');
            responsible.forEach(m => first.appendChild(option(m.badge_number || m.full_name,
                m.full_name + ' · ' + tr('pcm.resp.raci.' + m.raci.toLowerCase(), m.raci) + gateMark(m))));
            dropdown.appendChild(first);
            target = document.createElement('optgroup');
            target.label = tr('pcm.resp.pic_everyone', 'Everyone');
            dropdown.appendChild(target);
        }
        rest.forEach(m => target.appendChild(option(m.badge_number || m.full_name, m.full_name + gateMark(m))));
        if (keep && [...dropdown.options].some(o => o.value === keep)) { dropdown.value = keep; }
    }

    /* The search box above a people <select> (id "<select id>_search"): typing narrows the list; Enter with exactly one
       person left chooses them and moves on to the list. Wired once per box. */
    function wirePeopleSearch(dropdown, search) {
        if (!search || search.dataset.wccWired === '1') { return; }
        search.dataset.wccWired = '1';
        search.addEventListener('input', function () { renderPeople(dropdown, this.value); });
        search.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') { return; }
            e.preventDefault();
            const people = [...dropdown.options].filter(o => o.value !== '' && o.value !== 'None');
            if (people.length === 1) {
                dropdown.value = people[0].value;
                dropdown.dispatchEvent(new Event('change', { bubbles: true }));
                dropdown.focus();
            }
        });
    }

    let lastPicEquip = '';
    function autoFillEquipment() {
        const selectedId = document.getElementById('equip_id').value;
        const machine = equipmentData.find(item => String(item.equip_id) === String(selectedId));
        const warningDiv = document.getElementById('repeat_warning');
        /* OP-104: the page may say more about the machine just picked (inc/open_ticket_notice.php); '' = none picked */
        document.dispatchEvent(new CustomEvent('wcc:equipment', { detail: { equip_id: machine ? String(machine.equip_id) : '' } }));

        if (machine) {
            /* the person-in-charge list, with the machine's Responsible / Accountable people first */
            if (document.getElementById('pic') && lastPicEquip !== String(machine.equip_id)) {
                lastPicEquip = String(machine.equip_id);
                loadTeamMembers('ticket.pic', 'pic', undefined, machine.equip_id);
            }
            document.getElementById('equip_name').value = machine.equip_name || '';
            const na = (typeof t === 'function' ? t('common.na') : 'N/A');
            document.getElementById('equip_line').value = (machine.plant_name || na) + " / " + (machine.line_name || na);

            // Repeat offender (OP-98 I, as Active Tickets marks it): one earlier ticket in 48 hours makes this one the second
            if (parseInt(machine.recent_count) >= 1) {
                warningDiv.style.display = 'block';
                const warn = parseInt(machine.recent_count) === 1
                    ? (typeof t === 'function' ? t('ticket.repeat_warning_one') : 'WARNING: This machine has had 1 fault in the last 48 hours. Look for a root cause!')
                    : (typeof t === 'function' ? t('ticket.repeat_warning', { count: machine.recent_count }) : `WARNING: This machine has had ${machine.recent_count} faults in the last 48 hours. Look for a root cause!`);
                warningDiv.innerText = '⚠️ ' + warn;
            } else {
                warningDiv.style.display = 'none';
            }
        } else {
            document.getElementById('equip_name').value = "";
            document.getElementById('equip_line').value = "";
            warningDiv.style.display = 'none';
        }
    }

    return {
        init: init,
        loadTeamMembers: loadTeamMembers,
        autoFillEquipment: autoFillEquipment,
        filterEquipment: filterEquipment,
        renderSearchDropdown: renderSearchDropdown,
        /** The equipment currently loaded - a page may want to look something up. */
        equipment: function () { return equipmentData; }
    };
})();
