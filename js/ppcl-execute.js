/*
 * PPCL - Run a checklist (_ppcl/execute.php). Only what a form cannot do:
 *
 *   - live in/out-of-limit feedback beside each input. It MIRRORS the server's rule (ppcl_exe_judge() in
 *     inc/ppcl_execute.php) so the person sees the result as they type; the server decides again on every write
 *     and its answer is the one that counts.
 *   - the debounced autosave of the person's checklist in progress (server-side draft, same page, CSRF);
 *   - "Complete set & continue", the engineer approval dialog and "Register" as JSON writes;
 *   - the signature pads (OP-12): the set's own on a set ticked "must sign", the engineer's in the approval dialog
 *     for such a set, the record's at the sign-off when the configuration says "sign off the record" - each warned
 *     about before anything is sent; the server refuses a missing one as well;
 *   - the person's own pin of the configuration (OP-15).
 *
 * Page data comes from <script type="application/json" id="ppclExeData">. Text is set with textContent only.
 * Handlers named in data-on-click / data-on-change are the window.ppclExe* functions below (strict CSP).
 */
(function () {
    'use strict';

    var D = {};
    try { D = JSON.parse((document.getElementById('ppclExeData') || {}).textContent || '{}') || {}; } catch (e) { D = {}; }
    var params = {};
    (D.params || []).forEach(function (p) { params[p.id] = p; });
    var approved = D.approved || {};
    var needInfo = {};
    (D.needApproval || []).forEach(function (n) { needInfo[n.paramId] = n; });
    /* X-10: the values of completed sets still to be decided (ask, or measure again) */
    var earlier = {};
    (D.earlier || []).forEach(function (n) { needInfo[n.paramId] = n; earlier[n.paramId] = n; });
    /* a value an engineer is already asked about is not offered again (registering waits for it) */
    function unasked(list) {
        var w = D.waiting || {};
        return (list || []).filter(function (n) { return w[n.setId + '|' + n.paramId] !== String(n.approvalValue); });
    }

    function tr(k, v) { return typeof window.t === 'function' ? window.t(k, v) : k; }
    function csrf() { return typeof window.wccCsrfToken === 'function' ? window.wccCsrfToken() : (window.WCC_CSRF || ''); }
    function byId(id) { return document.getElementById(id); }
    function toast(msg, kind) { if (typeof window.showToast === 'function') { window.showToast(msg, kind || 'info'); } }

    /* ------------------------------------------------------------------ server calls */
    function post(body, keepalive) {
        body.csrf = csrf();
        body.process = D.process;
        body.line = D.line;
        return fetch(D.url, {
            method: 'POST', credentials: 'same-origin', keepalive: !!keepalive,
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().then(function (j) { j = j || {}; j._status = r.status; return j; },
                                 function () { return { ok: false, _status: r.status, error: tr('ppcl.execute.err_server') }; });
        }, function () { return { ok: false, _status: 0, error: tr('ppcl.execute.err_network') }; });
    }

    /* ------------------------------------------------------------------ the rule (mirror of ppcl_exe_judge) */
    function blank(v) { return v === null || v === undefined || String(v).trim() === ''; }
    function isNum(v) { return !blank(v) && /^\s*[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?\s*$/.test(String(v)) && isFinite(Number(v)); }
    /* ppcl_approval_value(): 12.5, "12.50" and "12.5" are the same reading */
    function canon(v) {
        if (!isNum(v)) { return blank(v) ? '' : String(v).trim(); }
        var s = Number(v).toFixed(10).replace(/0+$/, '').replace(/\.$/, '');
        return s === '-0' ? '0' : s;
    }
    function decimals(x) {
        var s = Math.abs(Number(x)).toFixed(10).replace(/0+$/, '').replace(/\.$/, '');
        var i = s.indexOf('.');
        return i < 0 ? 0 : s.length - i - 1;
    }
    function onStep(v, step, base) {
        if (step === null || step === undefined || !(Number(step) > 0)) { return true; }
        var dec = Math.max(decimals(step), decimals(v), decimals(base), 6);
        var scale = Math.pow(10, dec);
        var si = Math.round(Number(step) * scale);
        if (si === 0) { return true; }
        return Math.round((v - base) * scale) % si === 0;
    }
    function dir(v, p) {
        if (p.min !== null && p.min !== undefined && v < Number(p.min)) { return 'below'; }
        if (p.max !== null && p.max !== undefined && v > Number(p.max)) { return 'above'; }
        return null;
    }
    function fmt(v) { return v === null || v === undefined || v === '' ? '—' : canon(v); }

    /** @return {{status:string, msg:string, oos:?string, av:?string, display:string, mean:?string}} */
    function judge(p, rd) {
        var out = { status: 'N/A', msg: '', oos: null, av: null, display: '', mean: null };
        var base = p.min !== null && p.min !== undefined ? Number(p.min) : 0;
        var empty = true;
        var v = rd.value;
        if (p.type === 'number' && p.sampleCount > 1) {
            var filled = [], dirs = {}, bad = false;
            (rd.samples || []).forEach(function (s) {
                if (blank(s)) { return; }
                if (!isNum(s)) { bad = true; return; }
                var n = Number(s);
                filled.push(n);
                if (!onStep(n, p.step, base)) { bad = 'step'; }
                var d = dir(n, p);
                if (d) { dirs[d] = true; }
            });
            if (bad || filled.length) { empty = false; }
            if (bad === true) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_invalid'); return out; }
            if (bad === 'step') { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_step', { step: fmt(p.step) }); return out; }
            if (filled.length) {
                var mean = filled.reduce(function (a, b) { return a + b; }, 0) / filled.length;
                mean = p.step ? Math.round(mean / p.step) * p.step : mean;
                out.mean = canon(Math.round(mean * 1e6) / 1e6);
                if (filled.length < p.sampleCount) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_samples_all', { n: p.sampleCount }); return out; }
                var ds = Object.keys(dirs);
                out.status = ds.length ? 'FAIL' : 'PASS';
                if (ds.length) {
                    out.oos = ds.length > 1 ? 'both' : ds[0];
                    out.av = (rd.samples || []).map(function (s) { return blank(s) ? '' : canon(s); }).join(';');
                }
                out.display = (rd.samples || []).map(function (s) { return blank(s) ? '—' : canon(s); }).join('; ');
            }
        } else if (p.type === 'number') {
            if (!blank(v)) {
                empty = false;
                if (!isNum(v)) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_invalid'); return out; }
                var n2 = Number(v);
                if (!onStep(n2, p.step, base)) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_step', { step: fmt(p.step) }); return out; }
                out.oos = dir(n2, p);
                out.status = out.oos ? 'FAIL' : 'PASS';
                out.av = out.oos ? canon(v) : null;
                out.display = canon(v);
            }
        } else if (p.type === 'checkbox') {
            empty = !v;
            out.status = v ? 'PASS' : 'N/A';
        } else if (p.type === 'yesno') {
            if (!blank(v)) { empty = false; out.status = /^(yes|y|1|true)$/i.test(String(v).trim()) ? 'PASS' : 'FAIL'; }
        } else if (p.type === 'select') {
            if (!blank(v)) {
                empty = false;
                if (p.options && p.options.length && p.options.indexOf(String(v).trim()) < 0) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_option'); return out; }
                out.status = 'PASS';
            }
        } else if (p.type === 'date' || p.type === 'time' || p.type === 'datetime-local') {
            if (!blank(v)) { empty = false; out.status = 'PASS'; }
        } else {
            if (!blank(v)) {
                empty = false;
                var len = Array.from(String(v)).length;
                if ((p.varLength && len > p.varLength) || len > 2000) { out.status = 'ERR'; out.msg = tr('ppcl.execute.js_too_long', { max: p.varLength || 2000 }); return out; }
                out.status = 'PASS';
            }
        }
        if (empty && p.required) { out.msg = tr('ppcl.execute.js_required'); }
        return out;
    }

    /* ------------------------------------------------------------------ reading the form */
    function readings() {
        var out = {};
        Object.keys(params).forEach(function (pid) {
            out[pid] = { value: params[pid].type === 'checkbox' ? false : '', samples: params[pid].sampleCount > 1 ? [] : null, comment: '' };
        });
        document.querySelectorAll('#ppclExeChecks [data-p][data-k]').forEach(function (el) {
            var r = out[el.getAttribute('data-p')];
            if (!r) { return; }
            var k = el.getAttribute('data-k');
            if (k === 'comment') { r.comment = el.value; }
            else if (k === 'sample') { r.samples[Number(el.getAttribute('data-i'))] = el.value; }
            else { r.value = el.type === 'checkbox' ? !!el.checked : fieldValue(el); }
        });
        return out;
    }
    /* the page-wide date picker (js/wcc-ui.js) turns every datetime-local input into a text field that SHOWS m/d/Y H:i
       and keeps the ISO value in data-iso; reading .value sent the display text, and the server refused it (2026-10-14) */
    function fieldValue(el) { return (el.dataset && el.dataset.iso) ? el.dataset.iso : el.value; }
    function meta() {
        var m = {};
        document.querySelectorAll('#ppclExeSignoff [data-m]').forEach(function (el) { m[el.getAttribute('data-m')] = fieldValue(el); });
        return m;
    }

    /* ------------------------------------------------------------------ live feedback */
    function refresh(pid) {
        var p = params[pid];
        if (!p) { return; }
        var rd = readings()[pid];
        var j = judge(p, rd);
        var chip = document.querySelector('[data-status-for="' + cssq(pid) + '"]');
        var apRow = document.querySelector('[data-approval-for="' + cssq(pid) + '"]');
        var ok = approved[pid] && j.av !== null && approved[pid].value === j.av;
        /* X-10: this very value is already with an engineer - not offered again (it looked unasked, found 2026-10-28) */
        var waits = !ok && j.oos && j.av !== null && (D.waiting || {})[D.setId + '|' + pid] === String(j.av);
        var text, cls = '';
        if (j.status === 'ERR') { text = j.msg; cls = 'is-err'; }
        else if (j.status === 'N/A') { text = j.msg || tr('ppcl.execute.st_na'); cls = j.msg ? 'is-warn' : ''; }
        else if (j.status === 'PASS') { text = p.type === 'number' ? tr('ppcl.execute.js_in') : tr('ppcl.execute.st_pass'); cls = 'is-ok'; }
        else if (j.oos && waits) { text = tr('ppcl.execute.js_out_waiting'); cls = 'is-warn'; }
        else if (j.oos) { text = ok ? tr('ppcl.execute.js_out_approved', { name: approved[pid].by }) : tr('ppcl.execute.js_out'); cls = ok ? 'is-warn' : 'is-err'; }
        else { text = tr('ppcl.execute.st_fail'); cls = 'is-err'; }
        if (chip) {
            chip.textContent = text;
            chip.className = 'pcm-chip ppcl-exe-status' + (cls ? ' ' + cls : '');
        }
        document.querySelectorAll('#ppclExeChecks [data-p][data-k="value"], #ppclExeChecks [data-p][data-k="sample"]').forEach(function (el) {
            if (el.getAttribute('data-p') !== pid) { return; }
            el.classList.toggle('is-out', j.status === 'FAIL' || j.status === 'ERR');
            el.classList.toggle('is-in', j.status === 'PASS');
        });
        var mean = document.querySelector('[data-mean-for="' + cssq(pid) + '"]');
        if (mean) { mean.textContent = j.mean !== null ? j.mean : '—'; }
        if (apRow) {
            apRow.hidden = !j.oos;
            var btn = apRow.querySelector('button');
            var lab = apRow.querySelector('.ppcl-exe-approved');
            if (btn) { btn.hidden = !!ok || !!waits; }
            if (lab) { lab.textContent = ok ? tr('ppcl.execute.approved_by', { name: approved[pid].by }) : ''; }
        }
    }
    function cssq(s) { return window.CSS && CSS.escape ? CSS.escape(s) : String(s).replace(/["\\]/g, '\\$&'); }
    function refreshAll() { Object.keys(params).forEach(refresh); }

    /* ------------------------------------------------------------------ messages */
    function showErrors(list) {
        var box = byId('ppclExeErrors');
        if (!box) { if (list && list[0]) { toast(list[0], 'error'); } return; }
        box.textContent = '';
        var ul = document.createElement('ul');
        (list || []).filter(Boolean).forEach(function (m) { var li = document.createElement('li'); li.textContent = m; ul.appendChild(li); });
        box.appendChild(ul);
        box.hidden = !ul.children.length;
        if (!box.hidden) { box.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
    }
    function hideErrors() { var box = byId('ppclExeErrors'); if (box) { box.hidden = true; box.textContent = ''; } }
    function setSaved(text) { var s = byId('ppclExeSaved'); if (s) { s.textContent = text; } }
    function hhmm() { var d = new Date(); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }

    /* OP-112: what happened with a value that was not OK, as the server tells it: { paramId: [ {event, kind, at, text, extra} ] } */
    function showHistory(all) {
        Object.keys(all || {}).forEach(function (pid) {
            var box = document.querySelector('#ppclExeChecks [data-history-for="' + cssq(pid) + '"]');
            if (!box) { return; }
            var old = box.querySelector('ol');
            if (old) { box.removeChild(old); }
            var ol = document.createElement('ol');
            ol.className = 'ppcl-hist';
            (all[pid] || []).forEach(function (l) {
                var li = document.createElement('li');
                if (l.kind) { li.className = l.kind; }
                li.setAttribute('data-event', l.event);
                [['text', 'ppcl-hist-text'], ['extra', 'ppcl-hist-extra'], ['at', 'ppcl-hist-at']].forEach(function (f) {
                    if (!l[f[0]]) { return; }
                    var s = document.createElement('span');
                    s.className = f[1];
                    s.textContent = l[f[0]];
                    if (li.firstChild) { li.appendChild(document.createTextNode(' ')); }
                    li.appendChild(s);
                });
                ol.appendChild(li);
            });
            box.hidden = !ol.children.length;
            if (ol.children.length) { box.appendChild(ol); }
        });
    }

    /* ------------------------------------------------------------------ autosave (the server-side draft) */
    var dirty = false, timer = null;
    function schedule() {
        dirty = true;
        setSaved(tr('ppcl.execute.js_unsaved'));
        clearTimeout(timer);
        timer = setTimeout(function () { save(false); }, 1200);
    }
    function save(keepalive) {
        if (!dirty) { return Promise.resolve({ ok: true }); }
        dirty = false;
        var body = { action: 'save' };
        if (D.state === 'checks') { body.set = D.set; body.readings = readings(); }
        else { body.meta = meta(); }
        setSaved(tr('ppcl.execute.js_saving'));
        return post(body, keepalive).then(function (j) {
            if (j.ok) { setSaved(tr('ppcl.execute.js_saved', { time: hhmm() })); showHistory(j.history); }
            else { setSaved(tr('ppcl.execute.js_save_failed')); showErrors([j.error]); }
            return j;
        });
    }

    /* ------------------------------------------------------------------ complete a set / register */
    var pending = null;
    window.ppclExeCompleteSet = function () {
        clearTimeout(timer);
        hideErrors();
        /* a set ticked "must sign" is signed here, before moving on: warned before anything is sent */
        if (D.setSig && !padDrawn('ppclExeSetPad')) { showErrors([tr('ppcl.execute.js_sign_set')]); focusPad('ppclExeSetPad'); return; }
        var btn = byId('ppclExeComplete');
        if (btn) { btn.disabled = true; }
        var body = { action: 'complete_set', set: D.set, readings: readings() };
        if (D.setSig) { body.signature = padPng('ppclExeSetPad'); }
        post(body).then(function (j) {
            if (btn) { btn.disabled = false; }
            if (j.ok) { dirty = false; location.href = D.runUrl; return; }
            if (j.needApproval && j.needApproval.length) { pending = 'complete'; openQueue(j.needApproval); return; }
            if (j.signatureMissing) { focusPad('ppclExeSetPad'); }
            showErrors(j.errors || [j.error]);
        });
    };
    window.ppclExeRegister = function () {
        clearTimeout(timer);
        hideErrors();
        /* "sign off the record": warned before anything is sent (the server refuses it too, naming every gap) */
        if (D.recordSig && !padDrawn('ppclExePad')) { showErrors([tr('ppcl.execute.js_sign_record')]); focusPad('ppclExePad'); return; }
        var btn = byId('ppclExeRegister');
        var label = btn ? btn.textContent : '';
        var sig = D.recordSig ? padPng('ppclExePad') : '';
        if (btn) { btn.disabled = true; btn.textContent = tr('ppcl.execute.js_registering'); }
        post({ action: 'register', meta: meta(), signature: sig }).then(function (j) {
            if (j.ok) { dirty = false; location.href = D.url + '?done=' + encodeURIComponent(j.recordId); return; }
            if (btn) { btn.disabled = false; btn.textContent = label; }
            if (j.waiting) { showErrors([j.error]); return; }   /* X-10: every value is with an engineer - registering waits */
            var ask = unasked(j.needApproval);
            if (ask.length) { pending = 'register'; openQueue(ask); return; }
            showErrors(j.errors || [j.error]);
        });
    };

    /* ------------------------------------------------------------------ the engineer approval */
    var queue = [];
    var reloadAfter = false;   /* an earlier set's value was approved: the page reloads when the queue is done */
    function infoFromInput(pid) {
        var p = params[pid];
        if (!p) { return null; }
        var j = judge(p, readings()[pid]);
        if (!j.oos) { return null; }
        return { paramId: pid, label: p.label, value: j.display, min: p.min, max: p.max, unit: p.unit, direction: j.oos, setId: D.setId };
    }
    function showCurrent() {
        var it = queue[0];
        if (!it) { return; }
        byId('ppclExeApLabel').textContent = it.label + (it.setName ? ' · ' + it.setName : '');
        byId('ppclExeApValue').textContent = tr('ppcl.execute.approve_value', { value: it.value + (it.unit ? ' ' + it.unit : ''), min: fmt(it.min), max: fmt(it.max) });
        byId('ppclExeApQueue').textContent = queue.length > 1 ? tr('ppcl.execute.approve_queue', { n: queue.length }) : '';
        byId('ppclExeApPassword').value = '';
        var err = byId('ppclExeApError');
        err.hidden = true; err.textContent = '';
        var sErr = byId('ppclExeSendError');
        if (sErr) { sErr.hidden = true; sErr.textContent = ''; }
        /* a set ticked "must sign": the engineer draws too (kept for the next value in the queue while the engineer is the same) */
        var box = byId('ppclExeApSign');
        if (box) {
            box.hidden = !needsApSig(it);
            if (!box.hidden) { requestAnimationFrame(function () { fitPad('ppclExeApPad'); }); }
        }
    }
    function needsApSig(it) { return !!(it && it.setId && D.sigSets && D.sigSets[it.setId]); }
    function openQueue(items) {
        queue = items.slice();
        items.forEach(function (n) { needInfo[n.paramId] = n; });
        showCurrent();
        if (typeof window.openWccModal === 'function') { window.openWccModal('ppclExeApprove'); }
    }
    window.ppclExeAskApproval = function (btn) {
        var pid = btn.getAttribute('data-p');
        var it = D.state === 'checks' && !btn.hasAttribute('data-earlier') ? infoFromInput(pid) : needInfo[pid];
        if (!it) { return; }
        pending = null;
        openQueue([it]);
    };
    window.ppclExeCloseApproval = function () {
        queue = []; pending = null;
        var pw = byId('ppclExeApPassword');
        if (pw) { pw.value = ''; }
        window.ppclExeClearPad('ppclExeApPad');
        if (typeof window.closeWccModal === 'function') { window.closeWccModal('ppclExeApprove'); }
    };
    window.ppclExeSubmitApproval = function () {
        var it = queue[0];
        if (!it) { window.ppclExeCloseApproval(); return; }
        var err = byId('ppclExeApError');
        if (needsApSig(it) && !padDrawn('ppclExeApPad')) { err.textContent = tr('ppcl.execute.js_sign_engineer'); err.hidden = false; return; }
        var body = { action: 'approve', paramId: it.paramId, engineer: byId('ppclExeApEngineer').value,
                     password: byId('ppclExeApPassword').value, reason: byId('ppclExeApReason').value };
        if (needsApSig(it)) { body.signature = padPng('ppclExeApPad'); }
        /* a value of the set on screen, or one of an earlier set (the "Earlier sets" panel): only the first carries this
           set's readings and is refreshed in place - an earlier one is not among this set's fields, and judging it threw
           after the server had approved (found 2026-10-28); the page reloads to show it */
        var current = D.state === 'checks' && (!it.setId || it.setId === D.setId) && !earlier[it.paramId];
        if (current) { body.set = D.set; body.readings = readings(); }
        var btn = byId('ppclExeApSubmit');
        btn.disabled = true;
        post(body).then(function (j) {
            btn.disabled = false;
            byId('ppclExeApPassword').value = '';
            if (!j.ok) { err.textContent = j.error || tr('ppcl.execute.err_server'); err.hidden = false; return; }
            dirty = false;
            if (current) {
                var now = judge(params[it.paramId], readings()[it.paramId]);
                approved[it.paramId] = { value: now.av, by: j.approver };
                refresh(it.paramId);
                showHistory(j.history);
            } else {
                reloadAfter = true;
            }
            toast(tr('ppcl.execute.approved_by', { name: j.approver }), 'success');
            queue.shift();
            if (queue.length) { showCurrent(); return; }
            var then = pending;
            window.ppclExeCloseApproval();
            if (then === 'complete') { window.ppclExeCompleteSet(); }
            else if (then === 'register') { window.ppclExeRegister(); }
            else if (D.state === 'signoff' || reloadAfter) { toRun(); }
        });
    };

    /* ------------------------------------------------------------------ X-10: send it to an engineer, withdraw, measure again */
    /* back to the run, not a plain reload: a run started from the form has no resume=1 in its address, and a reload
       landed the operator on "You have an unfinished checklist here" after every send, withdraw or approval (2026-10-28) */
    function toRun() { location.href = D.runUrl || location.href; }
    function afterSave(fn) { clearTimeout(timer); save(false).then(fn); }
    window.ppclExeSendRequest = function () {
        var it = queue[0];
        if (!it) { return; }
        var err = byId('ppclExeSendError');
        err.hidden = true; err.textContent = '';
        var body = { action: 'request', paramId: it.paramId, note: byId('ppclExeSendNote').value };
        if (D.state === 'checks' && (!it.setId || it.setId === D.setId) && !earlier[it.paramId]) { body.set = D.set; body.readings = readings(); }
        var btn = byId('ppclExeSendBtn');
        btn.disabled = true;
        post(body).then(function (j) {
            btn.disabled = false;
            if (!j.ok) { err.textContent = j.error || tr('ppcl.execute.err_server'); err.hidden = false; return; }
            dirty = false;
            toast(tr('ppcl.ovq.js_sent'), 'success');
            byId('ppclExeSendNote').value = '';
            queue.shift();
            if (queue.length) { showCurrent(); return; }
            var then = pending;
            window.ppclExeCloseApproval();
            if (then === 'complete') { window.ppclExeCompleteSet(); }   /* a value that waits does not stop the set */
            else { toRun(); }
        });
    };
    window.ppclExeWithdrawRequest = function (btn) {
        var id = parseInt(btn.getAttribute('data-request') || '0', 10);
        if (!id) { return; }
        btn.disabled = true;
        afterSave(function () {
            post({ action: 'withdraw_request', requestId: id }).then(function (j) {
                if (!j.ok) { btn.disabled = false; showErrors([j.error || tr('ppcl.execute.err_server')]); return; }
                toast(tr('ppcl.ovq.js_withdrawn'), 'success');
                toRun();
            });
        });
    };
    var rm = null;
    window.ppclExeRemeasureOpen = function (btn) {
        var n = earlier[btn.getAttribute('data-p')];
        if (!n) { return; }
        rm = n;
        byId('ppclExeRmLabel').textContent = n.label + (n.setName ? ' · ' + n.setName : '');
        byId('ppclExeRmOld').textContent = tr('ppcl.execute.approve_value', { value: n.value + (n.unit ? ' ' + n.unit : ''), min: fmt(n.min), max: fmt(n.max) });
        var box = byId('ppclExeRmInputs');
        while (box.firstChild) { box.removeChild(box.firstChild); }
        var count = n.sampleCount > 1 ? n.sampleCount : 1;
        for (var i = 0; i < count; i++) {
            var lab = document.createElement('label');
            lab.textContent = count > 1 ? tr('ppcl.execute.sample_n', { n: i + 1 }) : n.label;
            var inp = document.createElement('input');
            inp.type = 'number'; inp.step = 'any'; inp.inputMode = 'decimal';
            inp.setAttribute('data-rm', String(i));
            lab.appendChild(inp);
            box.appendChild(lab);
        }
        var sign = byId('ppclExeRmSign');
        sign.hidden = !n.sign;
        window.ppclExeClearPad('ppclExeRmPad');
        var err = byId('ppclExeRmError');
        err.hidden = true; err.textContent = '';
        if (typeof window.openWccModal === 'function') { window.openWccModal('ppclExeRemeasure'); }
        if (n.sign) { requestAnimationFrame(function () { fitPad('ppclExeRmPad'); }); }
        var first = box.querySelector('input');
        if (first) { first.focus(); }
    };
    window.ppclExeCloseRemeasure = function () {
        rm = null;
        window.ppclExeClearPad('ppclExeRmPad');
        if (typeof window.closeWccModal === 'function') { window.closeWccModal('ppclExeRemeasure'); }
    };
    window.ppclExeSubmitRemeasure = function () {
        var n = rm;
        if (!n) { return; }
        var err = byId('ppclExeRmError');
        var vals = Array.prototype.map.call(byId('ppclExeRmInputs').querySelectorAll('input[data-rm]'), function (x) { return x.value; });
        if (vals.some(blank)) { err.textContent = tr('ppcl.ovq.js_remeasure_empty'); err.hidden = false; return; }
        if (n.sign && !padDrawn('ppclExeRmPad')) { err.textContent = tr('ppcl.execute.js_sign_set'); err.hidden = false; return; }
        var reading = n.sampleCount > 1 ? { value: '', samples: vals } : { value: vals[0] };
        var body = { action: 'remeasure', set: n.set, paramId: n.paramId, reading: reading };
        if (n.sign) { body.signature = padPng('ppclExeRmPad'); }
        var btn = byId('ppclExeRmSubmit');
        btn.disabled = true;
        afterSave(function () {
            post(body).then(function (j) {
                btn.disabled = false;
                if (!j.ok) { err.textContent = (j.errors && j.errors[0]) || j.error || tr('ppcl.execute.err_server'); err.hidden = false; return; }
                toast(tr('ppcl.ovq.js_remeasured'), 'success');
                window.ppclExeCloseRemeasure();
                toRun();   /* the new value: in limits now, or listed again to be asked about */
            });
        });
    };

    /* ------------------------------------------------------------------ step 1: the cascade */
    window.ppclExeCascade = function (sel) {
        var f = sel.form;
        if (!f) { return; }
        if (sel.name === 'building') { var l = f.querySelector('[name="line"]'); if (l) { l.value = ''; } }
        var p = f.querySelector('[name="process"]');
        if (p) { p.value = ''; p.disabled = true; }
        f.submit();
    };

    /* ------------------------------------------------------------------ the signature pads (OP-12) */
    /* one per canvas.ppcl-exe-pad: the set's (ppclExeSetPad), the record's (ppclExePad), the engineer's (ppclExeApPad,
       inside the dialog: sized when it is shown). Ink is dark on the light pad in both themes, like People & Competence. */
    var pads = {};
    function makePad(c) {
        var ctx = c.getContext('2d');
        var pad = { canvas: c, ctx: ctx, drawn: false, w: 0 };
        var drawing = false, last = null;
        function at(e) { var r = c.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; }
        c.addEventListener('pointerdown', function (e) { drawing = true; last = at(e); try { c.setPointerCapture(e.pointerId); } catch (x) {} e.preventDefault(); });
        c.addEventListener('pointermove', function (e) {
            if (!drawing) { return; }
            var q = at(e);
            ctx.beginPath(); ctx.moveTo(last.x, last.y); ctx.lineTo(q.x, q.y); ctx.stroke();
            last = q; pad.drawn = true; e.preventDefault();
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) { c.addEventListener(t, function () { drawing = false; }); });
        return pad;
    }
    /* size the bitmap to the box it is shown in; a hidden canvas (width 0) waits until it is shown, a drawing is kept */
    function fitPad(id) {
        var pad = pads[id];
        if (!pad || pad.drawn) { return; }
        var r = pad.canvas.getBoundingClientRect();
        if (r.width < 2 || Math.abs(r.width - pad.w) <= 1) { return; }
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        pad.canvas.width = Math.max(1, Math.round(r.width * dpr));
        pad.canvas.height = Math.max(1, Math.round(r.height * dpr));
        pad.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        pad.ctx.lineWidth = 2.4; pad.ctx.lineCap = 'round'; pad.ctx.lineJoin = 'round';
        pad.ctx.strokeStyle = '#111827';
        pad.w = r.width;
    }
    function padDrawn(id) { return !!(pads[id] && pads[id].drawn); }
    function padPng(id) { return padDrawn(id) ? pads[id].canvas.toDataURL('image/png') : ''; }
    function focusPad(id) { var p = pads[id]; if (p) { p.canvas.scrollIntoView({ block: 'center', behavior: 'smooth' }); } }
    function initPads() {
        document.querySelectorAll('canvas.ppcl-exe-pad').forEach(function (c) {
            if (!c.id || !c.getContext) { return; }
            pads[c.id] = makePad(c);
            fitPad(c.id);
        });
        window.addEventListener('resize', function () { Object.keys(pads).forEach(fitPad); });
    }
    window.ppclExeClearPad = function (id) {
        var pad = pads[id];
        if (!pad) { return; }
        pad.ctx.clearRect(0, 0, pad.canvas.width, pad.canvas.height);
        pad.drawn = false;
    };
    window.ppclExeClearSignature = function () { window.ppclExeClearPad('ppclExePad'); };

    /* ------------------------------------------------------------------ my pin (OP-15) */
    window.ppclExePin = function (btn) {
        var want = btn.getAttribute('aria-pressed') !== 'true';
        btn.disabled = true;
        post({ action: 'pin', pinned: want }).then(function (j) {
            btn.disabled = false;
            if (!j.ok) { toast(j.error || tr('ppcl.execute.err_server'), 'error'); return; }
            var on = !!j.pinned;
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            btn.classList.toggle('is-pinned', on);
            var txt = btn.querySelector('.ppcl-exe-pin-text');
            if (txt) { txt.textContent = tr(on ? 'ppcl.execute.unpin' : 'ppcl.execute.pin'); }
            toast(tr(on ? 'ppcl.execute.pinned_ok' : 'ppcl.execute.unpinned_ok'), 'success');
        });
    };

    /* ------------------------------------------------------------------ start */
    function init() {
        var checks = byId('ppclExeChecks');
        var signoff = byId('ppclExeSignoff');
        [checks, signoff].forEach(function (f) {
            if (!f) { return; }
            f.addEventListener('submit', function (e) { e.preventDefault(); });
            var on = function (e) {
                var el = e.target;
                if (checks && el.hasAttribute && el.hasAttribute('data-p')) { refresh(el.getAttribute('data-p')); }
                schedule();
            };
            f.addEventListener('input', on);
            f.addEventListener('change', on);
        });
        if (checks) { refreshAll(); }
        initPads();
        var eng = byId('ppclExeApEngineer');
        if (eng) { eng.addEventListener('change', function () { window.ppclExeClearPad('ppclExeApPad'); }); }
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden' && dirty) { clearTimeout(timer); save(true); } });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
