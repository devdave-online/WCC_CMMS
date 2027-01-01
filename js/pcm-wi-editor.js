/*
 * People & Competence - the work-instruction editor (a draft on _pcm/document.php).
 *
 * Markup (document.php):
 *   <form id="pcmWiForm"> ... <input type="hidden" name="wi_json" id="pcmWiJson">
 *     <div id="pcmWiTabs"> <button data-wi-tab="edit"> <button data-wi-tab="preview"> </div>
 *     <div id="pcmWiEditor" data-version="N"></div>  <div id="pcmWiPreview" hidden></div>
 *   <script type="application/json" id="pcmWiData">{"wi": {...}, "photos": {"id": "url"}}</script>
 *
 * The model is the work instruction of inc/pcm_wi.php; the server's pcm_wi_parse() is the gate, this only
 * helps. Everything an author types is placed with textContent / value - never as HTML. The Preview is the
 * server's own rendering (escaped there). A photo is shrunk in the browser to 1600 px on its long edge -
 * which also drops the phone's EXIF, location included - then uploaded at once to _pcm/doc_image.php.
 */
(function () {
    'use strict';
    var root = document.getElementById('pcmWiEditor');
    if (!root) { return; }
    var form = root.closest('form');
    var preview = document.getElementById('pcmWiPreview');
    var out = document.getElementById('pcmWiJson');
    var data = null;
    try { data = JSON.parse(document.getElementById('pcmWiData').textContent); } catch (e) { data = null; }
    if (!form || !out || !data || !data.wi) { return; }

    var versionId = root.getAttribute('data-version');
    var csrfField = form.querySelector('input[name="csrf"]');
    var csrf = csrfField ? csrfField.value : (window.WCC_CSRF || '');
    var MAX = { sections: 50, steps: 100, lines: 10, items: 30, edge: 1600 };
    var KINDS = ['ppe', 'tools', 'parts'];
    var photos = data.photos || {};
    var dirty = false;
    var seq = 0;
    var tr = function (k, v) { return typeof window.t === 'function' ? window.t(k, v) : k; };
    var trn = function (k, n, v) { return typeof window.tn === 'function' ? window.tn(k, n, v) : String(n); };
    var key = function () { seq += 1; return 'k' + seq; };

    /* ------------------------------------------------------------ the model */
    function stepFrom(s) {
        s = s || {};
        return { k: key(), text: s.text || '', kp: (s.key_points || []).join('\n'), why: (s.reasons || []).join('\n'),
                 ck: s.callout ? s.callout.kind : '', ct: s.callout ? s.callout.text : '',
                 image: s.image ? { id: s.image.id, alt: s.image.alt || '' } : null, busy: false, err: '' };
    }
    function sectionFrom(s) {
        s = s || {};
        return { k: key(), title: s.title || '', steps: (s.steps || []).map(stepFrom) };
    }
    var wi = { purpose: data.wi.purpose || '', ppe: (data.wi.ppe || []).slice(), tools: (data.wi.tools || []).slice(),
               parts: (data.wi.parts || []).slice(), sections: (data.wi.sections || []).map(sectionFrom) };
    if (!wi.sections.length) { wi.sections.push(sectionFrom({})); }
    if (!wi.sections.some(function (s) { return s.steps.length; })) { wi.sections[0].steps.push(stepFrom()); }

    function lines(s) { return String(s).split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean); }
    function serialise() {
        return { wi: 1, purpose: wi.purpose, ppe: wi.ppe, tools: wi.tools, parts: wi.parts,
            sections: wi.sections.map(function (s) {
                return { title: s.title, steps: s.steps.map(function (st) {
                    return { text: st.text, key_points: lines(st.kp), reasons: lines(st.why),
                             callout: st.ck && st.ct.trim() ? { kind: st.ck, text: st.ct } : null,
                             image: st.image ? { id: st.image.id, alt: st.image.alt } : null };
                }) };
            }) };
    }
    function find(stepKey) {
        for (var si = 0; si < wi.sections.length; si++) {
            for (var ti = 0; ti < wi.sections[si].steps.length; ti++) {
                if (wi.sections[si].steps[ti].k === stepKey) { return { si: si, ti: ti, step: wi.sections[si].steps[ti] }; }
            }
        }
        return null;
    }
    function sectionIndex(secKey) {
        for (var i = 0; i < wi.sections.length; i++) { if (wi.sections[i].k === secKey) { return i; } }
        return -1;
    }
    function hasContent(st) { return !!(st.text.trim() || st.kp.trim() || st.why.trim() || st.ct.trim() || st.image); }

    /* ------------------------------------------------------------ building the editor (no HTML strings) */
    function el(tag, attrs, kids) {
        var n = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (a) {
            var v = attrs[a];
            if (v === false || v === null || v === undefined) { return; }
            if (a === 'text') { n.textContent = v; } else if (a === 'value') { n.value = v; } else if (a === 'class') { n.className = v; }
            else { n.setAttribute(a, v === true ? '' : String(v)); }
        });
        (kids || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
        return n;
    }
    function tool(act, label, glyph, disabled) {
        return el('button', { type: 'button', class: 'pcm-wie-tool', 'data-act': act, 'aria-label': label, title: label, disabled: !!disabled, text: glyph });
    }
    function field(label, control, extra) {
        return el('label', { class: 'pcm-wie-field' + (extra ? ' ' + extra : '') }, [el('span', { class: 'pcm-wie-label', text: label }), control]);
    }

    function renderChips(kind) {
        var list = el('ul', { class: 'pcm-wie-chips' });
        wi[kind].forEach(function (item, i) {
            list.appendChild(el('li', {}, [el('span', { dir: 'auto', text: item }),
                el('button', { type: 'button', class: 'pcm-wie-chip-x', 'data-act': 'chip-remove', 'data-kind': kind, 'data-i': i,
                               'aria-label': tr('pcm.wi.chip_remove', { item: item }), title: tr('pcm.wi.chip_remove', { item: item }), text: '×' })]));
        });
        var full = wi[kind].length >= MAX.items;
        return el('div', { class: 'pcm-wie-chipset', role: 'group', 'aria-labelledby': 'pcmWieL-' + kind }, [
            el('span', { class: 'pcm-wie-label', id: 'pcmWieL-' + kind, text: tr('pcm.wi.' + kind) }),
            list,
            el('div', { class: 'pcm-wie-chipadd' }, [
                el('input', { type: 'text', maxlength: 100, 'data-chip': kind, placeholder: tr('pcm.wi.chip_ph.' + kind), 'aria-label': tr('pcm.wi.' + kind), disabled: full }),
                el('button', { type: 'button', class: 'pill-btn pill-sm', 'data-act': 'chip-add', 'data-kind': kind, disabled: full, text: tr('pcm.wi.chip_add') })
            ])
        ]);
    }

    function renderStep(st, si, ti, nSections) {
        var sec = wi.sections[si];
        var first = si === 0 && ti === 0;
        var last = si === nSections - 1 && ti === sec.steps.length - 1;
        var callout = el('select', { 'data-f': 'ck' }, ['', 'warning', 'caution', 'note'].map(function (k) {
            return el('option', { value: k, selected: st.ck === k, text: tr(k ? 'pcm.wi.callout.' + k : 'pcm.wi.callout_none') });
        }));
        var message = field(tr('pcm.wi.callout_text'), el('input', { type: 'text', maxlength: 500, 'data-f': 'ct', value: st.ct, placeholder: tr('pcm.wi.callout_ph'), dir: 'auto' }), 'grow');
        message.hidden = !st.ck;
        var photo;
        if (st.image) {
            photo = el('div', { class: 'pcm-wie-photo has-photo' }, [
                el('img', { src: photos[st.image.id] || '', alt: '' }),
                el('div', { class: 'pcm-wie-photo-side' }, [
                    field(tr('pcm.wi.photo_alt'), el('input', { type: 'text', maxlength: 200, 'data-f': 'alt', value: st.image.alt, placeholder: tr('pcm.wi.photo_alt_ph'), dir: 'auto' })),
                    el('button', { type: 'button', class: 'pill-btn pill-sm', 'data-act': 'photo-remove', text: tr('pcm.wi.photo_remove') })
                ])
            ]);
        } else {
            photo = el('div', { class: 'pcm-wie-photo' }, [
                el('label', { class: 'pill-btn pill-sm pcm-wie-file' + (st.busy ? ' is-busy' : '') }, [
                    el('span', { 'aria-hidden': 'true', text: '📷 ' }), st.busy ? tr('pcm.wi.photo_uploading') : tr('pcm.wi.photo_add'),
                    el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', 'data-file': 'photo', class: 'sr-only', disabled: st.busy })
                ]),
                el('span', { class: 'pcm-wie-hint', text: tr('pcm.wi.photo_hint') })
            ]);
        }
        var kpCount = lines(st.kp).length, whyCount = lines(st.why).length;
        return el('li', { class: 'pcm-wie-step', 'data-tk': st.k }, [
            el('div', { class: 'pcm-wie-stephead' }, [
                el('span', { class: 'pcm-wie-steplabel', text: tr('pcm.wi.step_n', { n: (si + 1) + '.' + (ti + 1) }) }),
                el('span', { class: 'pcm-wie-tools' }, [
                    tool('step-up', tr('pcm.wi.move_up'), '↑', first), tool('step-down', tr('pcm.wi.move_down'), '↓', last),
                    tool('step-remove', tr('pcm.wi.remove_step'), '✕', false)
                ])
            ]),
            field(tr('pcm.wi.step_text'), el('textarea', { rows: 2, maxlength: 1000, 'data-f': 'text', value: st.text, placeholder: tr('pcm.wi.step_text_ph'), dir: 'auto' }), 'is-main'),
            el('div', { class: 'pcm-wie-two' }, [
                field(tr('pcm.wi.key_points_label'), el('textarea', { rows: 3, 'data-f': 'kp', value: st.kp, placeholder: tr('pcm.wi.key_points_ph'), dir: 'auto',
                    'aria-invalid': kpCount > MAX.lines ? 'true' : false })),
                field(tr('pcm.wi.reasons_label'), el('textarea', { rows: 3, 'data-f': 'why', value: st.why, placeholder: tr('pcm.wi.reasons_ph'), dir: 'auto',
                    'aria-invalid': whyCount > MAX.lines ? 'true' : false }))
            ]),
            el('div', { class: 'pcm-wie-callout' + (st.ck ? ' is-' + st.ck : '') }, [field(tr('pcm.wi.callout_label'), callout), message]),
            photo,
            st.err ? el('p', { class: 'pcm-wie-err', role: 'alert', text: st.err }) : null
        ]);
    }

    function renderSection(sec, si) {
        var n = wi.sections.length;
        var steps = el('ol', { class: 'pcm-wie-steps' });
        sec.steps.forEach(function (st, ti) { steps.appendChild(renderStep(st, si, ti, n)); });
        return el('section', { class: 'pcm-wie-section', 'data-sk': sec.k, 'aria-label': tr('pcm.wi.section_n', { n: si + 1 }) }, [
            el('div', { class: 'pcm-wie-sechead' }, [
                el('span', { class: 'pcm-wie-secno', 'aria-hidden': 'true', text: String(si + 1) }),
                el('input', { type: 'text', class: 'pcm-wie-sectitle', maxlength: 200, 'data-f': 'title', value: sec.title, dir: 'auto',
                              placeholder: tr('pcm.wi.section_title_ph'), 'aria-label': tr('pcm.wi.section_title', { n: si + 1 }) }),
                el('span', { class: 'pcm-wie-tools' }, [
                    tool('sec-up', tr('pcm.wi.move_section_up'), '↑', si === 0), tool('sec-down', tr('pcm.wi.move_section_down'), '↓', si === n - 1),
                    tool('sec-remove', tr('pcm.wi.remove_section'), '✕', false)
                ])
            ]),
            sec.steps.length ? steps : el('p', { class: 'pcm-wie-hint', text: tr('pcm.wi.section_empty') }),
            el('button', { type: 'button', class: 'pill-btn pill-sm', 'data-act': 'add-step', disabled: sec.steps.length >= MAX.steps, text: '+ ' + tr('pcm.wi.add_step') })
        ]);
    }

    var problem = el('p', { class: 'pcm-notice is-err', role: 'alert', hidden: true });
    function render(focus) {
        root.textContent = '';
        root.appendChild(problem);
        root.appendChild(el('div', { class: 'pcm-wie-intro' }, [
            field(tr('pcm.wi.purpose'), el('textarea', { rows: 2, maxlength: 2000, 'data-f': 'purpose', value: wi.purpose, placeholder: tr('pcm.wi.purpose_ph'), dir: 'auto' })),
            el('div', { class: 'pcm-wie-req' }, [el('span', { class: 'pcm-wie-label pcm-wie-req-title', text: tr('pcm.wi.before_start') })].concat(KINDS.map(renderChips)))
        ]));
        var list = el('div', { class: 'pcm-wie-sections' });
        wi.sections.forEach(function (s, si) { list.appendChild(renderSection(s, si)); });
        root.appendChild(list);
        root.appendChild(el('button', { type: 'button', class: 'pill-btn pill-info', 'data-act': 'add-section', disabled: wi.sections.length >= MAX.sections, text: '+ ' + tr('pcm.wi.add_section') }));
        if (focus) {
            var f = root.querySelector(focus);
            if (f && !f.disabled) { f.focus(); } else if (f) { var alt = f.closest('[data-tk],[data-sk]'); if (alt) { var b = alt.querySelector('button:not([disabled]), input, textarea'); if (b) { b.focus(); } } }
        }
    }
    function says(msg) { problem.textContent = msg; problem.hidden = !msg; }

    /* ------------------------------------------------------------ editing */
    function touch() { dirty = true; says(''); }

    root.addEventListener('input', function (e) {
        var f = e.target.getAttribute('data-f');
        if (!f) { return; }
        var stepEl = e.target.closest('[data-tk]');
        var secEl = e.target.closest('[data-sk]');
        if (f === 'purpose') { wi.purpose = e.target.value; }
        else if (stepEl) {
            var at = find(stepEl.getAttribute('data-tk'));
            if (!at) { return; }
            if (f === 'alt') { if (at.step.image) { at.step.image.alt = e.target.value; } }
            else { at.step[f] = e.target.value; }
            if (f === 'ck') {
                stepEl.querySelector('[data-f="ct"]').closest('label').hidden = !e.target.value;
                stepEl.querySelector('.pcm-wie-callout').className = 'pcm-wie-callout' + (e.target.value ? ' is-' + e.target.value : '');
            }
            if (f === 'kp' || f === 'why') { e.target.setAttribute('aria-invalid', lines(e.target.value).length > MAX.lines ? 'true' : 'false'); }
        } else if (secEl && f === 'title') {
            var si = sectionIndex(secEl.getAttribute('data-sk'));
            if (si >= 0) { wi.sections[si].title = e.target.value; }
        }
        touch();
    });
    root.addEventListener('change', function (e) {
        if (e.target.getAttribute('data-file') === 'photo' && e.target.files && e.target.files[0]) {
            var at = find(e.target.closest('[data-tk]').getAttribute('data-tk'));
            if (at) { upload(at.step, e.target.files[0]); }
        }
    });
    root.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.hasAttribute('data-chip')) { e.preventDefault(); addChip(e.target.getAttribute('data-chip')); }
    });

    function addChip(kind) {
        var input = root.querySelector('input[data-chip="' + kind + '"]');
        var v = input ? input.value.trim() : '';
        if (!v || wi[kind].length >= MAX.items) { return; }
        if (wi[kind].indexOf(v) < 0) { wi[kind].push(v.slice(0, 100)); }
        touch();
        render('input[data-chip="' + kind + '"]');
    }

    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-act]');
        if (!b || b.disabled || !root.contains(b)) { return; }
        var act = b.getAttribute('data-act');
        var stepEl = b.closest('[data-tk]');
        var secEl = b.closest('[data-sk]');
        var at = stepEl ? find(stepEl.getAttribute('data-tk')) : null;
        var si = secEl ? sectionIndex(secEl.getAttribute('data-sk')) : -1;
        var sec = si >= 0 ? wi.sections[si] : null;
        var focus = null;
        switch (act) {
            case 'chip-add': addChip(b.getAttribute('data-kind')); return;
            case 'chip-remove':
                wi[b.getAttribute('data-kind')].splice(Number(b.getAttribute('data-i')), 1);
                focus = 'input[data-chip="' + b.getAttribute('data-kind') + '"]';
                break;
            case 'add-section':
                var ns = sectionFrom({}); ns.steps.push(stepFrom());
                wi.sections.push(ns);
                focus = '[data-sk="' + ns.k + '"] .pcm-wie-sectitle';
                break;
            case 'sec-up': case 'sec-down':
                var to = si + (act === 'sec-up' ? -1 : 1);
                if (to < 0 || to >= wi.sections.length) { return; }
                wi.sections.splice(to, 0, wi.sections.splice(si, 1)[0]);
                focus = '[data-sk="' + sec.k + '"] [data-act="' + act + '"]';
                break;
            case 'sec-remove':
                var filled = sec.steps.filter(hasContent).length;
                if ((filled || sec.title.trim()) && !window.confirm(trn('pcm.wi.confirm_remove_section', filled))) { return; }
                wi.sections.splice(si, 1);
                if (!wi.sections.length) { var fresh = sectionFrom({}); fresh.steps.push(stepFrom()); wi.sections.push(fresh); }
                focus = '[data-act="add-section"]';
                break;
            case 'add-step':
                var st = stepFrom();
                sec.steps.push(st);
                focus = '[data-tk="' + st.k + '"] [data-f="text"]';
                break;
            case 'step-up': case 'step-down':
                if (!at) { return; }
                var steps = wi.sections[at.si].steps;
                steps.splice(at.ti, 1);
                if (act === 'step-up') {
                    if (at.ti > 0) { steps.splice(at.ti - 1, 0, at.step); }
                    else if (at.si > 0) { wi.sections[at.si - 1].steps.push(at.step); }          /* across: to the end of the section above */
                    else { steps.splice(0, 0, at.step); }
                } else if (at.ti < steps.length) { steps.splice(at.ti + 1, 0, at.step); }
                else if (at.si < wi.sections.length - 1) { wi.sections[at.si + 1].steps.unshift(at.step); }   /* to the top of the one below */
                else { steps.push(at.step); }
                focus = '[data-tk="' + at.step.k + '"] [data-act="' + act + '"]';
                break;
            case 'step-remove':
                if (!at) { return; }
                if (hasContent(at.step) && !window.confirm(tr('pcm.wi.confirm_remove_step'))) { return; }
                wi.sections[at.si].steps.splice(at.ti, 1);
                focus = '[data-sk="' + wi.sections[at.si].k + '"] [data-act="add-step"]';
                break;
            case 'photo-remove':
                if (!at) { return; }
                at.step.image = null;
                focus = '[data-tk="' + at.step.k + '"] [data-file="photo"]';
                break;
            default: return;
        }
        touch();
        render(focus);
    });

    /* ------------------------------------------------------------ photos */
    function shrink(file) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type) || typeof window.createImageBitmap !== 'function') { return Promise.resolve(file); }
        return window.createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
            var s = Math.min(1, MAX.edge / Math.max(bmp.width, bmp.height));
            var png = file.type === 'image/png';
            if (png && s === 1) { if (bmp.close) { bmp.close(); } return file; }   /* a small drawing or screenshot stays exact */
            var c = document.createElement('canvas');
            c.width = Math.max(1, Math.round(bmp.width * s));
            c.height = Math.max(1, Math.round(bmp.height * s));
            var ctx = c.getContext('2d');
            if (!png) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); }
            ctx.drawImage(bmp, 0, 0, c.width, c.height);
            if (bmp.close) { bmp.close(); }
            return new Promise(function (res) { c.toBlob(function (b) { res(b || file); }, png ? 'image/png' : 'image/jpeg', 0.85); });
        }).catch(function () { return file; });
    }
    function upload(step, file) {
        step.busy = true;
        step.err = '';
        render(null);
        shrink(file).then(function (blob) {
            var fd = new FormData();
            fd.append('csrf', csrf);
            fd.append('version_id', versionId);
            fd.append('photo', blob, blob.type === 'image/png' ? 'photo.png' : (blob.type === 'image/webp' ? 'photo.webp' : 'photo.jpg'));
            return fetch('/_pcm/doc_image.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: tr('pcm.wi.photo_failed_generic') }; });
        }).then(function (j) {
            step.busy = false;
            if (j && j.ok) {
                photos[j.id] = j.url;
                step.image = { id: j.id, alt: '' };
                touch();
                render('[data-tk="' + step.k + '"] [data-f="alt"]');
            } else {
                step.err = tr('pcm.wi.photo_failed', { error: (j && j.error) || tr('pcm.wi.photo_failed_generic') });
                render('[data-tk="' + step.k + '"] [data-file="photo"]');
            }
        }).catch(function () {
            step.busy = false;
            step.err = tr('pcm.wi.photo_failed', { error: tr('pcm.wi.photo_failed_generic') });
            render('[data-tk="' + step.k + '"] [data-file="photo"]');
        });
    }

    /* ------------------------------------------------------------ saving, leaving, previewing */
    function check() {
        var busy = false, bad = null;
        wi.sections.forEach(function (s) {
            s.steps.forEach(function (st) {
                if (st.busy) { busy = true; }
                if (!bad && (lines(st.kp).length > MAX.lines || lines(st.why).length > MAX.lines)) { bad = st; }
            });
        });
        if (busy) { return { msg: tr('pcm.wi.wait_upload') }; }
        if (bad) { return { msg: tr('pcm.wi.too_many_lines', { max: MAX.lines }), focus: '[data-tk="' + bad.k + '"] [aria-invalid="true"]' }; }
        return null;
    }
    form.addEventListener('submit', function (e) {
        var p = check();
        if (p) {
            e.preventDefault();
            says(p.msg);
            var f = p.focus ? root.querySelector(p.focus) : null;
            if (f) { f.focus(); } else { problem.scrollIntoView({ block: 'center' }); }
            return;
        }
        out.value = JSON.stringify(serialise());
        dirty = false;
    });
    form.addEventListener('input', function (e) { if (!root.contains(e.target)) { dirty = true; } });
    window.addEventListener('beforeunload', function (e) {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    var tabs = document.querySelectorAll('[data-wi-tab]');
    function show(which) {
        tabs.forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-wi-tab') === which ? 'true' : 'false'); });
        root.hidden = which !== 'edit';
        if (preview) { preview.hidden = which !== 'preview'; }
    }
    /* the Preview: the unsaved draft is POSTed into a sandboxed frame and the server renders it - the same
       renderer as every saved view; nothing is built from HTML here, and nothing can run in the frame */
    var frame = document.getElementById('pcmWiPreviewFrame');
    var pform = null;
    function hidden(f, name, value) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = name; i.value = value;
        f.appendChild(i);
    }
    if (frame) {
        frame.addEventListener('load', function () {
            try {
                var d = frame.contentDocument;
                if (d && d.documentElement) { frame.style.height = Math.max(160, d.documentElement.scrollHeight + 4) + 'px'; }
            } catch (e) { /* not ours to measure */ }
        });
    }
    tabs.forEach(function (b) {
        b.addEventListener('click', function () {
            var which = b.getAttribute('data-wi-tab');
            if (which === 'edit' || !preview || !frame) { show('edit'); return; }
            show('preview');
            if (pform) { pform.remove(); }
            pform = document.createElement('form');
            pform.method = 'POST';
            pform.action = '/_pcm/doc_preview.php';
            pform.target = frame.name;
            pform.hidden = true;
            hidden(pform, 'csrf', csrf);
            hidden(pform, 'version_id', versionId);
            hidden(pform, 'title', (form.querySelector('input[name="title"]') || {}).value || '');
            hidden(pform, 'wi_json', JSON.stringify(serialise()));
            hidden(pform, 'theme', document.documentElement.classList.contains('light-theme') ? 'light' : 'dark');
            document.body.appendChild(pform);
            pform.submit();
        });
    });

    render(null);
    show('edit');
})();
