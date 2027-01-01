/*
 * Production Performance - the Hour board (_ppr/logging.php). Rebuild of 2026-10-13.
 *
 * What a form cannot do, and nothing else:
 *   - the hour matrix: while somebody types, every derived number (run minutes, parts per hour, pace, the block's
 *     output / scrap / downtime / OEE) is recomputed here EXACTLY the way the server computes it
 *     (inc/ppr_core.php ppr_recompute_hours, ppr_block_quality_and_oee, ppr_running_block_oee - a running block's OEE
 *     counts its logged hours only, OP-49 - ppr_running_block_pace - its pace counts the very same hours, OP-62 -
 *     ppr_compute_metrics, ppr_break_intersection_seconds). The server is the
 *     truth: a save sends only what was typed, the server recomputes, and its numbers replace these;
 *   - saving one hour or every changed hour as JSON to the same page (CSRF in the body);
 *   - the scrap finds dialog (one row per scrapped part: when, category, issue);
 *   - unsaved-changes guards (Close, Overtime and Archive save first), the 60-second reload that pauses while the
 *     tab is hidden or something is unsaved, filters of the start form, the batch-selection count.
 * Rendering uses textContent / createElement only; strings come from t() / tn().
 */
(function () {
    'use strict';

    var model = null;
    var ref = { downtime: [], scrap: [], products: [] };
    var hours = [];
    var dirty = {};
    var blockDirty = false;
    var busy = false;
    var loadWall = 0;
    var loadMs = 0;
    var findsHour = -1;

    /* ------------------------------------------------------------------ small helpers */
    var hasDom = typeof document !== 'undefined';
    function $(sel, root) { return hasDom ? (root || document).querySelector(sel) : null; }
    function $$(sel, root) { return hasDom ? Array.prototype.slice.call((root || document).querySelectorAll(sel)) : []; }
    function readJson(id) {
        var el = document.getElementById(id);
        if (!el) { return null; }
        try { return JSON.parse(el.textContent || 'null'); } catch (e) { return null; }
    }
    function numOrNull(v) {
        if (v === null || v === undefined || v === '') { return null; }
        var f = Number(v);
        return isFinite(f) ? f : null;
    }
    /** number_format(): grouped with ',', '.' decimals, an em dash for "no value" (ppr_analytics_num) */
    function fmt(v, dec) {
        if (v === null || v === undefined || v === '' || !isFinite(Number(v))) { return '—'; }
        var n = Number(v);
        var s = Math.abs(n).toFixed(dec || 0);
        var parts = s.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return (n < 0 && Number(s) !== 0 ? '-' : '') + parts.join('.');
    }
    /** a server wall-clock time ("Y-m-d H:i:s") as seconds; every time here is on that clock, never the browser's zone */
    function wall(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/.exec(String(s || ''));
        return m ? Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0)) / 1000 : NaN;
    }
    /* whole seconds, as the server counts (time()): with milliseconds the running block's OEE drifted from the server's
       by a few parts in a million whenever a computation took a millisecond - the parity check failed one run in three */
    function nowWall() { return loadWall + Math.floor((Date.now() - loadMs) / 1000); }
    function timeSec(s) {
        var p = String(s || '0:0:0').split(':');
        return (+p[0] || 0) * 3600 + (+p[1] || 0) * 60 + (+p[2] || 0);
    }
    function hhmm(sec) {
        var d = new Date(sec * 1000);
        return String(d.getUTCHours()).padStart(2, '0') + ':' + String(d.getUTCMinutes()).padStart(2, '0');
    }
    function toast(msg, type) { if (typeof showToast === 'function') { showToast(msg, type || 'success'); } }
    function csrf() { return (typeof wccCsrfToken === 'function') ? wccCsrfToken() : (window.WCC_CSRF || ''); }

    /* ------------------------------------------------------------------ the server's computation, mirrored */

    /** ppr_band_status() */
    function bandStatus(uph, min, max) {
        if (uph === null) { return 'none'; }
        if (min === null && max === null) { return 'none'; }
        if (min !== null && max !== null && min > max) { var x = min; min = max; max = x; }
        if (min !== null && uph < min) { return 'behind'; }
        if (max !== null && uph > max) { return 'above'; }
        return 'on';
    }
    /** the band's words, as _ppr/logging.php $bandKey: a target with nothing measured yet is not "No target" */
    function bandLabel(b) {
        var hasTarget = !!model && (numOrNull(model.targetUphMin) !== null || numOrNull(model.targetUphMax) !== null);
        return t(b === 'none' && hasTarget ? 'ppr.rpt.band.waiting' : 'ppr.rpt.band.' + b);
    }
    function productRange(pid) {
        var min = numOrNull(model.targetUphMin), max = numOrNull(model.targetUphMax);
        var r = (model.ranges && model.ranges[pid]) || null;
        if (!r) { ref.products.forEach(function (p) { if (p.id === pid) { r = p; } }); }
        if (r) {
            if (numOrNull(r.min) !== null) { min = numOrNull(r.min); }
            if (numOrNull(r.max) !== null) { max = numOrNull(r.max); }
        }
        return { min: min, max: max };
    }

    /** ppr_recompute_hours() for one hour of an open WorkBlock (full-hour window; available seconds from the server) */
    function computeHour(h) {
        var co = Math.max(0, Math.round((numOrNull(h.coMin) || 0) * 60)) + (h.extraCoSec || 0);
        var dt = Math.max(0, Math.round((numOrNull(h.dtMin) || 0) * 60)) + (h.extraDtSec || 0);
        var runs = [{ productId: h.productId, good: h.good, scrap: h.scrap, rework: h.rework }].concat(h.extraRuns || []);
        var good = 0, scrap = 0, rework = 0, hasGood = false, pid = '';
        runs.forEach(function (r) {
            var g = numOrNull(r.good), s = numOrNull(r.scrap), w = numOrNull(r.rework);
            if (g !== null) { hasGood = true; good += g; }
            if (s !== null) { scrap += s; }
            if (w !== null) { rework += w; }
            if (r.productId) { pid = r.productId; }
        });
        var avail = h.availableSeconds || 0;
        if (co + dt > avail) {
            if (co > avail) { co = avail; dt = 0; } else { dt = Math.max(0, avail - co); }
        }
        var net = Math.max(0, avail - co - dt);
        var qty = hasGood ? good : null;
        var uph = null, cycle = null;
        if (qty !== null && qty > 0 && net > 0) { uph = qty / (net / 3600); cycle = net / qty; }
        else if (qty !== null && qty === 0) { uph = 0; }
        var rng = productRange(pid);
        return {
            good: hasGood ? good : null,
            scrap: (scrap > 0 || hasGood) ? scrap : null,
            rework: (rework > 0 || hasGood) ? rework : null,
            co: co, dt: dt, avail: avail, net: net, uph: uph, cycle: cycle,
            band: qty === null ? 'none' : bandStatus(uph, rng.min, rng.max)
        };
    }
    /** what the server stored for an hour, in computeHour()'s shape */
    function serverHour(h) {
        return {
            good: numOrNull(h.goodQuantity), scrap: numOrNull(h.scrapQuantity), rework: numOrNull(h.reworkQuantity),
            co: h.changeoverSeconds || 0, dt: h.downtimeSeconds || 0, avail: h.availableSeconds || 0, net: h.netSeconds || 0,
            uph: numOrNull(h.uph), cycle: null, band: h.band || 'none'
        };
    }
    /** ppr_break_intersection_seconds() */
    function breakSeconds(a, b) {
        if (b <= a) { return 0; }
        var day = wall(model.businessDate + ' 00:00:00'), next = day + 86400, total = 0;
        (model.breaks || []).forEach(function (br) {
            var bs = timeSec(br.start), be = timeSec(br.end), wins = [];
            wins.push(be > bs ? [day + bs, day + be] : [day + bs, next + be]);
            if (model.cross && be > bs) { wins.push([next + bs, next + be]); }
            wins.forEach(function (w) {
                var is = Math.max(a, w[0]), ie = Math.min(b, w[1]);
                if (ie > is) { total += ie - is; }
            });
        });
        return Math.max(0, total);
    }
    /** ppr_running_block_cut(): now on the server's clock (whole seconds, as PHP's time()), or the Finished-at when earlier */
    function oeeCut() {
        var cut = Math.floor(nowWall());
        var end = model.endAt ? wall(model.endAt) : NaN;
        return (isFinite(end) && end < cut) ? end : cut;
    }
    /**
     * ppr_running_block_oee_hours() for one hour (OP-49, David 2026-10-14): a running block's OEE counts its LOGGED hours
     * only - one not filled in is left out even when it has passed - and of those only what has run: an hour not begun
     * is left out, the hour in progress counts up to the cut, as closing at that moment would store it. null = left out.
     */
    function oeeHour(h, c, cut) {
        if (!hourHasEntry(h, c)) { return null; }
        var hs = wall(h.hourStart), he = wall(h.hourEnd);
        if (!(hs < cut)) { return null; }
        if (he <= cut) { return { good: c.good, scrap: c.scrap, avail: c.avail, net: c.net }; }
        var ws = Math.max(hs, wall(model.startAt));
        var gross = Math.max(0, cut - ws);
        var avail = Math.max(0, gross - Math.min(gross, breakSeconds(ws, cut)));
        var co = c.co, dt = c.dt;   /* already capped to the whole hour; capping again to the part that ran is the same as capping once */
        if (co + dt > avail) {
            if (co > avail) { co = avail; dt = 0; } else { dt = Math.max(0, avail - co); }
        }
        return { good: c.good, scrap: c.scrap, avail: avail, net: Math.max(0, avail - co - dt) };
    }
    /** ppr_block_quality_and_oee() over the hours (the OEE over ppr_running_block_oee_hours()) + the live pace over the
        same hours to the same cut (ppr_running_block_pace(), OP-62) */
    function computeBlock() {
        var good = 0, scrap = 0, rework = 0, dt = 0, co = 0, hasAny = false, behind = 0;
        var oGood = 0, oScrap = 0, oAvail = 0, oNet = 0, cut = oeeCut();
        hours.forEach(function (h) {
            var c = h._c;
            if (c.good !== null) { good += c.good; hasAny = true; }
            if (c.scrap !== null) { scrap += c.scrap; }
            if (c.rework !== null) { rework += c.rework; }
            dt += c.dt; co += c.co;
            if (c.band === 'behind') { behind++; }
            var o = oeeHour(h, c, cut);
            if (o) {
                if (o.good !== null) { oGood += o.good; }
                if (o.scrap !== null) { oScrap += o.scrap; }
                oAvail += o.avail; oNet += o.net;
            }
        });
        var total = good + scrap, oTotal = oGood + oScrap;
        var min = numOrNull(model.targetUphMin), max = numOrNull(model.targetUphMax);
        var ideal = (min !== null && max !== null) ? (min + max) / 2 : (min !== null ? min : max);
        var quality = oTotal > 0 ? Math.max(0, Math.min(1, oGood / oTotal)) : null;
        var availability = oAvail > 0 ? Math.max(0, Math.min(1, oNet / oAvail)) : null;
        var performance = null;
        if (oNet > 0 && oTotal > 0) {
            var actual = oTotal / (oNet / 3600);
            performance = (ideal !== null && ideal > 0) ? Math.min(1, actual / ideal) : 1;
        }
        var oee = (availability !== null && performance !== null && quality !== null) ? Math.min(1, availability * performance * quality) : null;
        /* OP-62 (David 2026-10-15): the pace counts exactly the hours the OEE counts - begun and filled in, the hour in
           progress up to the cut - their parts over their run time (ppr_running_block_pace). No such hour, no pace. The
           output and downtime figures stay the sums of every hour. */
        var uph = (oGood > 0 && oNet > 0) ? oGood / (oNet / 3600) : null;
        var plan = numOrNull(($('#pprlPlan') || {}).value);
        return {
            good: hasAny ? good : null, plan: plan, attainment: (plan !== null && plan > 0) ? (hasAny ? good : 0) / plan : null,
            uph: uph, band: bandStatus(uph, min, max), behindHours: behind, scrap: scrap,
            scrapPct: total > 0 ? scrap / total : null, rework: rework, downtimeSeconds: dt, changeoverSeconds: co,
            oee: oee, oeeAvailability: availability, oeePerformance: performance, oeeQuality: quality
        };
    }

    /* ------------------------------------------------------------------ painting */
    function hourHasEntry(h, c) {
        if (c.good !== null) { return true; }
        if (c.scrap !== null && c.scrap > 0) { return true; }
        if (String(h.note || '').trim() !== '') { return true; }
        return c.dt > 0 || c.co > 0;
    }
    function hourStatus(h, c) {
        var t0 = nowWall(), s = wall(h.hourStart), e = wall(h.hourEnd);
        var state = t0 < s ? 'future' : (t0 < e ? 'current' : 'past');
        if (!h.editable && state === 'future') { return 'locked'; }
        if (state === 'current') { return 'now'; }
        if (h.backfilled) { return 'backfilled'; }
        if (hourHasEntry(h, c)) { return 'ok'; }
        return (state === 'past' && t0 > e + 1200) ? 'missing' : 'empty';
    }
    function findsIncomplete(h) {
        var n = Math.max(0, Math.round(numOrNull(h.scrap) || 0));
        if (n === 0) { return false; }
        for (var k = 0; k < n; k++) {
            var f = h.finds[k];
            if (!f || !String(f.codeId || '').trim() || !String(f.note || '').trim()) { return true; }
        }
        return false;
    }
    function rowOf(i) { return $('[data-pprl-matrix] tr[data-hour="' + i + '"]'); }
    function paintRow(i) {
        var h = hours[i], tr = rowOf(i);
        if (!tr) { return; }
        var c = h._c;
        var run = tr.querySelector('[data-c="run"]');
        if (run) { run.textContent = fmt(c.net / 60); }
        var b = tr.querySelector('[data-c="band"]');
        if (b) { b.className = 'ppr-band is-' + c.band; b.textContent = bandLabel(c.band); }
        var u = tr.querySelector('[data-c="uph"]');
        if (u) { u.textContent = t('ppr.rpt.uph', { n: fmt(c.uph, 1) }); }
        var st = tr.querySelector('[data-c="status"]');
        if (st) {
            var s = hourStatus(h, c);
            st.className = 'pcm-chip pprl-st is-' + s;
            st.textContent = t('ppr.logging.st_' + s);
        }
        var fb = tr.querySelector('[data-c="finds"]');
        if (fb) {
            var n = Math.max(0, Math.round(numOrNull(h.scrap) || 0));
            var bad = findsIncomplete(h);
            fb.hidden = n === 0;
            fb.classList.toggle('is-bad', bad);
            fb.textContent = tn(bad ? 'ppr.logging.finds_todo' : 'ppr.logging.finds', n);
        }
        var save = tr.querySelector('[data-pprl-save]');
        if (save) { save.disabled = !(dirty[i] && h.editable) || busy; }
        tr.classList.toggle('is-dirty', !!dirty[i]);
    }
    function setKv(name, text) { var el = $('[data-pprl-kpis] [data-kv="' + name + '"]'); if (el) { el.textContent = text; } }
    function paintKpis(k) {
        setKv('good', fmt(k.good));
        setKv('plan', (k.plan !== null && Number(k.plan) > 0)
            ? t('ppr.dashboard.k_output_plan', { plan: fmt(k.plan), pct: fmt((Number(k.attainment) || 0) * 100) })
            : t('ppr.dashboard.k_output_noplan'));
        setKv('uph', fmt(k.uph, 1));
        var b = $('[data-pprl-kpis] [data-kv="band"]');
        if (b) { b.className = 'ppr-band is-' + (k.band || 'none'); b.textContent = bandLabel(k.band || 'none'); }
        setKv('behind', tn('ppr.dashboard.k_below', k.behindHours || 0));
        setKv('scrap', fmt(k.scrap));
        setKv('scrapPct', k.scrapPct !== null ? t('ppr.dashboard.k_scrap_rate', { pct: fmt(k.scrapPct * 100, 1) }) : '—');
        setKv('dt', t('ppr.rpt.min', { n: fmt((k.downtimeSeconds || 0) / 60) }));
        setKv('co', t('ppr.dashboard.k_changeover', { n: fmt((k.changeoverSeconds || 0) / 60) }));
        setKv('oee', k.oee !== null ? t('ppr.rpt.pct', { n: fmt(k.oee * 100) }) : '—');
        var pc = function (v) { return v !== null && v !== undefined ? fmt(v * 100) : '—'; };
        setKv('apq', t('ppr.logging.apq', { a: pc(k.oeeAvailability), p: pc(k.oeePerformance), q: pc(k.oeeQuality) }));
    }
    function isDirty() { return blockDirty || Object.keys(dirty).length > 0; }
    function paintDirty() {
        var n = Object.keys(dirty).length;
        var el = $('#pprlDirty');
        if (el) { el.textContent = isDirty() ? tn('ppr.logging.unsaved', Math.max(n, 1)) : ''; }
        var all = $('#pprlSaveAll');
        if (all) { all.disabled = !isDirty() || busy; }
        hours.forEach(function (_, i) { paintRow(i); });
    }
    function recomputeAll() {
        hours.forEach(function (h) { h._c = computeHour(h); });
        paintKpis(computeBlock());
        paintDirty();
    }

    /* ------------------------------------------------------------------ the model */
    function adopt(m, keepDirty) {
        model = m;
        loadWall = wall(m.serverNow);
        loadMs = Date.now();
        var old = {};
        hours.forEach(function (h) { old[h.hourStart] = h; });
        hours = m.hours.map(function (h) {
            var mine = old[h.hourStart];
            if (keepDirty && mine && dirty[mine.i]) {
                /* typed and not saved yet: keep what was typed, take the server's clock-derived fields */
                mine.availableSeconds = h.availableSeconds;
                mine.editable = h.editable;
                mine.backfilled = h.backfilled;
                return mine;
            }
            h.finds = Array.isArray(h.finds) ? h.finds : [];
            h._c = serverHour(h);
            return h;
        });
    }
    function fillInputs(i) {
        var h = hours[i], tr = rowOf(i);
        if (!tr) { return; }
        var set = function (f, v) { var el = tr.querySelector('[data-f="' + f + '"]'); if (el) { el.value = v === null || v === undefined ? '' : String(v); } };
        set('product', h.productLabel || '');
        set('good', h.good);
        set('scrap', h.scrap === null || h.scrap === undefined ? '' : Math.round(Number(h.scrap)));
        set('rework', h.rework);
        set('coMin', Number(h.coMin) > 0 ? h.coMin : '');
        set('dtMin', Number(h.dtMin) > 0 ? h.dtMin : '');
        set('dtCode', h.dtCode || '');
        set('note', h.note || '');
        $$('[data-f]', tr).forEach(function (el) { el.disabled = !h.editable; });
    }
    function productIdFor(label) {
        var want = String(label || '').trim(), found = null;
        ref.products.forEach(function (p) { if (found === null && p.label === want) { found = p.id; } });
        return found;
    }
    function readRow(i, field, el) {
        var h = hours[i];
        if (field === 'product') {
            var id = productIdFor(el.value);
            el.setAttribute('aria-invalid', id === null ? 'true' : 'false');
            h._badProduct = id === null;
            if (id !== null) { h.productId = id; h.productLabel = el.value.trim(); }
        } else if (field === 'scrap') {
            h.scrap = el.value === '' ? null : el.value;
            var n = Math.max(0, Math.round(numOrNull(h.scrap) || 0));
            while (h.finds.length < n) { h.finds.push({ codeId: '', note: '', at: '' }); }
        } else {
            h[field] = el.value;
        }
        h._c = computeHour(h);
        dirty[i] = true;
        paintKpis(computeBlock());
        paintDirty();
    }

    /* ------------------------------------------------------------------ saving */
    function payloadHour(h) {
        var n = Math.max(0, Math.round(numOrNull(h.scrap) || 0));
        return {
            hourStart: h.hourStart, productId: h.productId,
            good: h.good === null || h.good === undefined ? '' : h.good,
            scrap: h.scrap === null || h.scrap === undefined ? '' : h.scrap,
            rework: h.rework === null || h.rework === undefined ? '' : h.rework,
            coMin: h.coMin === null || h.coMin === undefined ? '' : h.coMin,
            dtMin: h.dtMin === null || h.dtMin === undefined ? '' : h.dtMin,
            dtCode: h.dtCode || '', dtNote: h.dtNote || '', note: h.note || '',
            finds: h.finds.slice(0, n).map(function (f) { return { codeId: f.codeId || '', note: f.note || '', at: f.at || '' }; })
        };
    }
    /** @return Promise<boolean> */
    function save(indexes) {
        if (busy || !model) { return Promise.resolve(false); }
        var list = indexes.filter(function (i) { return hours[i] && hours[i].editable; });
        for (var k = 0; k < list.length; k++) {
            if (hours[list[k]]._badProduct) { toast(t('ppr.logging.err_product_pick'), 'error'); return Promise.resolve(false); }
        }
        if (!list.length && !blockDirty) { return Promise.resolve(true); }
        var body = { csrf: csrf(), action: 'save', id: model.id, hours: list.map(function (i) { return payloadHour(hours[i]); }) };
        if (blockDirty) {
            body.planQuantity = ($('#pprlPlan') || {}).value || '';
            body.remarks = ($('#pprlRemarks') || {}).value || '';
        }
        busy = true;
        paintDirty();
        return fetch(window.location.pathname, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().then(function (j) { return j; }, function () { return { ok: false }; });
        }).then(function (j) {
            busy = false;
            if (j && j.ok && j.model) {
                if (j.model.hours.length !== hours.length) {
                    try { sessionStorage.setItem('pprl_flash', t('ppr.logging.saved')); } catch (e) { /* per-tab only */ }
                    dirty = {}; blockDirty = false;
                    window.location.reload();
                    return true;
                }
                list.forEach(function (i) { delete dirty[i]; });
                blockDirty = false;
                adopt(j.model, true);
                list.forEach(function (i) { fillInputs(i); });
                paintKpis(isDirty() ? computeBlock() : j.model.kpis);
                paintDirty();
                toast(list.length > 0 ? tn('ppr.logging.saved_n', list.length) : t('ppr.logging.saved_block'));   /* only the plan or the remarks */
                return true;
            }
            paintDirty();
            toast((j && j.error) || t('ppr.logging.err_save'), 'error');
            return false;
        }, function () {
            busy = false;
            paintDirty();
            toast(t('ppr.logging.err_save'), 'error');
            return false;
        });
    }

    /* ------------------------------------------------------------------ scrap finds dialog */
    function openFinds(i) {
        var h = hours[i];
        if (!h) { return; }
        findsHour = i;
        var n = Math.max(0, Math.round(numOrNull(h.scrap) || 0));
        while (h.finds.length < n) { h.finds.push({ codeId: '', note: '', at: '' }); }
        var title = $('#pprlFindsTitle');
        if (title) { title.textContent = t('ppr.logging.finds_title_hour', { hour: hhmm(wall(h.hourStart)) + '–' + hhmm(wall(h.hourEnd)) }); }
        var host = $('#pprlFindsRows');
        host.textContent = '';
        for (var k = 0; k < n; k++) {
            var f = h.finds[k];
            var row = document.createElement('fieldset');
            row.className = 'pprl-find';
            row.setAttribute('data-find', String(k));
            var lg = document.createElement('legend');
            lg.textContent = t('ppr.logging.find_n', { n: k + 1 });
            row.appendChild(lg);
            var at = document.createElement('input');
            at.type = 'time';
            at.setAttribute('data-ff', 'at');
            at.setAttribute('aria-label', t('ppr.workblock.found_at'));
            var atSec = wall(f.at);
            at.value = isFinite(atSec) ? hhmm(atSec) : '';
            at.min = hhmm(wall(h.hourStart));
            var lab1 = document.createElement('label');
            lab1.textContent = t('ppr.workblock.found_at') + ' ';
            lab1.appendChild(at);
            var sel = document.createElement('select');
            sel.setAttribute('data-ff', 'codeId');
            var o0 = document.createElement('option');
            o0.value = '';
            o0.textContent = t('ppr.logging.pick_category');
            sel.appendChild(o0);
            ref.scrap.forEach(function (c) {
                var o = document.createElement('option');
                o.value = c.id;
                o.textContent = c.code + ' · ' + c.name;
                sel.appendChild(o);
            });
            sel.value = f.codeId || '';
            var lab2 = document.createElement('label');
            lab2.textContent = t('ppr.logging.category') + ' ';
            lab2.appendChild(sel);
            var note = document.createElement('input');
            note.type = 'text';
            note.maxLength = 200;
            note.setAttribute('data-ff', 'note');
            note.placeholder = t('ppr.logging.issue_ph');
            note.value = f.note || '';
            var lab3 = document.createElement('label');
            lab3.textContent = t('ppr.logging.issue') + ' ';
            lab3.appendChild(note);
            [lab1, lab2, lab3].forEach(function (el) { row.appendChild(el); });
            host.appendChild(row);
        }
        var err = $('#pprlFindsErr');
        if (err) { err.hidden = true; }
        var apply = $('#pprlFindsApply');
        if (apply) { apply.disabled = !h.editable; }
        if (typeof openWccModal === 'function') { openWccModal('pprlFindsModal'); }
    }
    function applyFinds() {
        var h = hours[findsHour];
        if (!h || !h.editable) { return; }
        var date = String(h.hourStart).slice(0, 10);
        $$('#pprlFindsRows [data-find]').forEach(function (row) {
            var k = Number(row.getAttribute('data-find'));
            var at = row.querySelector('[data-ff="at"]').value;
            h.finds[k] = {
                codeId: row.querySelector('[data-ff="codeId"]').value,
                note: row.querySelector('[data-ff="note"]').value.trim(),
                at: at ? date + ' ' + at + ':00' : ''
            };
        });
        dirty[findsHour] = true;
        if (typeof closeWccModal === 'function') { closeWccModal('pprlFindsModal'); }
        paintDirty();
        if (findsIncomplete(h)) { toast(t('ppr.logging.finds_incomplete'), 'warning'); }
    }

    /* ------------------------------------------------------------------ guarded form submits */
    function guardedSubmit(btn) {
        var form = document.getElementById(btn.getAttribute('data-pprl-submit'));
        if (!form) { return; }
        var go = function () {
            var msg = btn.getAttribute('data-confirm');
            if (msg && typeof openWccConfirm === 'function') {
                openWccConfirm(msg, function () { form.submit(); }, btn.getAttribute('data-confirm-btn') || undefined);
            } else {
                form.submit();
            }
        };
        if (!isDirty()) { go(); return; }
        save(Object.keys(dirty).map(Number)).then(function (ok) { if (ok) { go(); } });
    }

    /* ------------------------------------------------------------------ the 60-second reload */
    var autoLeft = 60, autoTimer = null;
    function autoShow() {
        var el = $('#pprlCountdown');
        if (!el) { return; }
        if (!autoTimer) { el.textContent = ''; return; }
        el.textContent = isDirty() ? t('ppr.logging.auto_paused') : t('ppr.dashboard.next_in', { n: autoLeft });
    }
    function autoTick() {
        var ae = document.activeElement;
        var typing = ae && ae.id !== 'pprlAuto' && /^(INPUT|SELECT|TEXTAREA)$/.test(ae.tagName);
        if (document.hidden || isDirty() || busy || typing || $('.wcc-modal.open')) { autoShow(); return; }
        autoLeft--;
        if (autoLeft <= 0) { clearInterval(autoTimer); autoTimer = null; window.location.reload(); return; }
        autoShow();
    }
    function autoSet(on) {
        try { sessionStorage.setItem('ppr_logging_auto', on ? '1' : '0'); } catch (e) { /* per-tab only */ }
        if (autoTimer) { clearInterval(autoTimer); autoTimer = null; }
        autoLeft = 60;
        if (on) { autoTimer = setInterval(autoTick, 1000); }
        autoShow();
    }

    /* ------------------------------------------------------------------ the start form and the overview */
    function filterProducts() {
        var proj = $('[data-pprl-project]'), sel = $('[data-pprl-product]'), q = $('[data-pprl-product-filter]');
        if (!sel) { return; }
        var pid = proj ? proj.value : '', needle = q ? q.value.trim().toLowerCase() : '';
        var firstVisible = null, selectedVisible = false;
        $$('option', sel).forEach(function (o) {
            var show = (!pid || o.getAttribute('data-project') === pid) && (!needle || o.textContent.toLowerCase().indexOf(needle) !== -1);
            o.hidden = !show;
            o.disabled = !show;
            if (show && firstVisible === null) { firstVisible = o; }
            if (show && o.selected) { selectedVisible = true; }
        });
        if (!selectedVisible && firstVisible) { firstVisible.selected = true; }
    }
    function pickScheduled(chip) {
        var sel = $('[data-pprl-product]'), plan = $('[data-pprl-plan]'), proj = $('[data-pprl-project]');
        var pid = chip.getAttribute('data-product');
        if (sel) {
            $$('option', sel).forEach(function (o) {
                if (o.value === pid) {
                    if (proj && o.getAttribute('data-project')) { proj.value = o.getAttribute('data-project'); }
                    var q = $('[data-pprl-product-filter]'); if (q) { q.value = ''; }
                    filterProducts();
                    o.selected = true;
                }
            });
        }
        if (plan) { plan.value = chip.getAttribute('data-qty') || ''; }
        $$('[data-pprl-sched]').forEach(function (c) { c.classList.toggle('is-on', c === chip); });
    }
    function batchCount() {
        var n = $$('[data-pprl-batch]').filter(function (c) { return c.checked; }).length;
        var el = $('[data-pprl-batch-count]');
        if (el) { el.textContent = n ? tn('ppr.logging.batch_n', n) : t('ppr.logging.batch_hint'); }
    }

    /* ------------------------------------------------------------------ wiring */
    if (hasDom) document.addEventListener('DOMContentLoaded', function () {
        var m = readJson('pprlModel');
        ref = readJson('pprlRef') || ref;
        if (m) {
            adopt(m, false);
            /* the mirror must agree with the server on what the server sent; say so in the console when it does not */
            hours.forEach(function (h) {
                var c = computeHour(h);
                if (Math.abs(c.net - h._c.net) > 1 || c.band !== h._c.band || (c.uph === null) !== (h._c.uph === null)
                    || (c.uph !== null && Math.abs(c.uph - h._c.uph) > 0.01)) {
                    console.warn('[ppr-logging] the recompute differs from the server for ' + h.hourStart, c, h._c);
                }
            });
            var table = $('[data-pprl-matrix]');
            if (table) {
                table.addEventListener('input', function (e) {
                    var el = e.target, tr = el.closest ? el.closest('tr[data-hour]') : null, f = el.getAttribute && el.getAttribute('data-f');
                    if (tr && f && f !== 'product') { readRow(Number(tr.getAttribute('data-hour')), f, el); }
                });
                table.addEventListener('change', function (e) {
                    var el = e.target, tr = el.closest ? el.closest('tr[data-hour]') : null, f = el.getAttribute && el.getAttribute('data-f');
                    if (tr && f) { readRow(Number(tr.getAttribute('data-hour')), f, el); }
                });
                table.addEventListener('click', function (e) {
                    var el = e.target, tr = el.closest ? el.closest('tr[data-hour]') : null;
                    if (!tr) { return; }
                    var i = Number(tr.getAttribute('data-hour'));
                    if (el.closest('[data-pprl-save]')) { save([i]); }
                    else if (el.closest('[data-pprl-finds]')) { openFinds(i); }
                });
            }
            ['#pprlPlan', '#pprlRemarks'].forEach(function (id) {
                var el = $(id);
                if (el) { el.addEventListener('input', function () { blockDirty = true; paintKpis(computeBlock()); paintDirty(); }); }
            });
            var all = $('#pprlSaveAll');
            if (all) { all.addEventListener('click', function () { save(Object.keys(dirty).map(Number)); }); }
            var apply = $('#pprlFindsApply');
            if (apply) { apply.addEventListener('click', applyFinds); }
            /* an hour that starts while the page is open becomes editable for its operator, as the server allows */
            setInterval(function () {
                if (!model || !model.canEdit) { return; }
                hours.forEach(function (h, i) {
                    if (!h.editable && nowWall() >= wall(h.hourStart)) {
                        h.editable = true;
                        var tr = rowOf(i);
                        if (tr) { tr.classList.remove('pprl-locked'); $$('[data-f]', tr).forEach(function (el) { el.disabled = false; }); }
                    }
                });
                paintDirty();
            }, 20000);
            window.addEventListener('beforeunload', function (e) {
                if (isDirty()) { e.preventDefault(); e.returnValue = ''; }
            });
            paintDirty();
        }
        $$('[data-pprl-submit]').forEach(function (btn) {
            btn.addEventListener('click', function () { guardedSubmit(btn); });
        });
        var proj = $('[data-pprl-project]');
        if (proj) { proj.addEventListener('change', filterProducts); }
        var pq = $('[data-pprl-product-filter]');
        if (pq) { pq.addEventListener('input', filterProducts); }
        if ($('[data-pprl-product]')) { filterProducts(); }
        $$('[data-pprl-sched]').forEach(function (chip) { chip.addEventListener('click', function () { pickScheduled(chip); }); });
        $$('[data-pprl-batch]').forEach(function (c) { c.addEventListener('change', batchCount); });

        var box = $('#pprlAuto');
        if (box) {
            var on = true;
            try { on = sessionStorage.getItem('ppr_logging_auto') !== '0'; } catch (e) { on = true; }
            box.checked = on;
            box.addEventListener('change', function () { autoSet(box.checked); });
            autoSet(on);
        }
        var flash = null;
        try { flash = sessionStorage.getItem('pprl_flash'); sessionStorage.removeItem('pprl_flash'); } catch (e) { flash = null; }
        if (flash) { toast(flash); }
    });

    /* for the unit check of the mirror (node), nothing in the page uses this */
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            setModel: function (m, r) { model = m; ref = r || ref; loadWall = wall(m.serverNow); loadMs = Date.now(); },
            computeHour: computeHour, breakSeconds: breakSeconds, bandStatus: bandStatus, wall: wall,
            computeBlockFrom: function (hs) { hours = hs.map(function (h) { h._c = computeHour(h); return h; }); return computeBlock(); }
        };
    }
}());
