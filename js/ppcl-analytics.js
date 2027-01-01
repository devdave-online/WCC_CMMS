/* Process Parameters (PPCL) - the insight pages (_ppcl/coverage.php, _ppcl/analytics.php).
 *
 * Both pages are server-rendered GET forms that work without this file through their own button; this only
 * saves the click and draws the chart:
 *   1. In a form marked data-ppcl-autosubmit: a control with data-cascade="n" clears the selects of the form with
 *      a higher number (a new project empties family, product, configuration, set) and submits; data-autosubmit
 *      submits; data-clears="<name>" first unticks the boxes of that name (a new parameter type drops the
 *      chosen parameters).
 *   2. The parameter boxes (data-max): once that many are ticked the others are disabled.
 *   3. The chart: Chart.js (vendored, v4.5.1 - it injects no stylesheet; it sizes the canvas through the CSSOM,
 *      which the strict policy allows) from the JSON block #ppclAnData. Series colours are the theme's tokens
 *      --ppcl-s1..8 (css/ppcl-insight.css), read again when the theme changes. Every point is also a row of the
 *      table below the chart.
 * Text comes from the server already translated, or through t()/tn().
 */
(function () {
    'use strict';

    function num(el, attr) {
        var n = parseInt(el.getAttribute(attr), 10);
        return isNaN(n) ? null : n;
    }

    /* ---- 1. filters ---- */
    document.addEventListener('change', function (ev) {
        var el = ev.target;
        var form = el && el.form;
        if (!form || !form.hasAttribute('data-ppcl-autosubmit')) { return; }
        var level = num(el, 'data-cascade');
        if (level === null && !el.hasAttribute('data-autosubmit')) { return; }
        if (level !== null) {
            Array.prototype.forEach.call(form.querySelectorAll('select[data-cascade]'), function (s) {
                var k = num(s, 'data-cascade');
                if (k !== null && k > level) { s.value = ''; }
            });
        }
        var clears = el.getAttribute('data-clears');
        if (clears) {
            Array.prototype.forEach.call(form.querySelectorAll('input[type="checkbox"]'), function (b) {
                if (b.name === clears) { b.checked = false; }
            });
        }
        if (typeof form.requestSubmit === 'function') { form.requestSubmit(); } else { form.submit(); }
    });

    /* ---- 2. at most data-max parameters ---- */
    function capParams(group, recount) {
        var max = num(group, 'data-max') || 10;
        var boxes = group.querySelectorAll('input[type="checkbox"]');
        var on = 0;
        Array.prototype.forEach.call(boxes, function (b) { if (b.checked) { on++; } });
        Array.prototype.forEach.call(boxes, function (b) { b.disabled = !b.checked && on >= max; });
        var count = document.getElementById('ppclAnCount');
        if (recount && count && typeof window.t === 'function') { count.textContent = window.t('ppcl.analytics.n_selected', { n: on, max: max }); }
    }
    document.addEventListener('change', function (ev) {
        var group = ev.target && ev.target.closest ? ev.target.closest('.ppcl-an-plist') : null;
        if (group) { capParams(group, true); }
    });

    /* ---- 3. the chart ---- */
    var chart = null;

    function cssVar(el, name, fallback) {
        var v = getComputedStyle(el).getPropertyValue(name).trim();
        return v || fallback;
    }

    /* dates in the app's language and the server's time zone (the table's dates are the server's) */
    function dayFormatter(tz) {
        var loc = window.WCC_LOCALE || document.documentElement.lang || 'en';
        var opts = { day: 'numeric', month: 'short' };
        var f;
        try { f = new Intl.DateTimeFormat(loc, Object.assign({ timeZone: tz }, opts)); } catch (e) {
            try { f = new Intl.DateTimeFormat(loc, opts); } catch (e2) { f = new Intl.DateTimeFormat('en', opts); }
        }
        return function (ms) { return f.format(new Date(ms)); };
    }

    function draw() {
        var src = document.getElementById('ppclAnData');
        var canvas = document.getElementById('ppclAnChart');
        if (!src || !canvas || typeof window.Chart === 'undefined') { return; }
        var data;
        try { data = JSON.parse(src.textContent); } catch (e) { return; }
        if (!data || !Array.isArray(data.series)) { return; }
        if (chart) { chart.destroy(); chart = null; }

        var host = canvas.parentNode;
        var ink = cssVar(host, '--text-secondary', '#64748b');
        var grid = cssVar(host, '--panel-border', 'rgba(127,127,127,.25)');
        var ring = cssVar(host, '--pcm-sticky-bg', '#131c30');
        var warn = cssVar(host, '--warning', '#d97706');
        var rtl = document.documentElement.dir === 'rtl';
        var fmtDay = dayFormatter(data.tz);

        var datasets = [];
        data.series.forEach(function (s) {
            var color = cssVar(host, '--ppcl-s' + s.slot, '#3987e5');
            datasets.push({
                label: s.label, data: s.points, ppclKind: 'reading',
                borderColor: color, backgroundColor: color, borderWidth: 2, tension: 0,
                pointStyle: s.marker, pointBorderWidth: 2,
                pointRadius: function (ctx) { return ctx.raw && ctx.raw.o ? 6 : 4; },
                pointHoverRadius: 7,
                pointBorderColor: function (ctx) { return ctx.raw && ctx.raw.o ? warn : ring; }
            });
            [['min', s.minLabel], ['max', s.maxLabel]].forEach(function (lim) {
                if (!s[lim[0]] || !s[lim[0]].length) { return; }
                datasets.push({
                    label: lim[1], data: s[lim[0]], ppclKind: 'limit',
                    borderColor: color, borderWidth: 1, borderDash: [6, 4], stepped: 'after',
                    pointRadius: 0, pointHoverRadius: 0, fill: false
                });
            });
        });

        window.Chart.defaults.color = ink;
        window.Chart.defaults.borderColor = grid;
        window.Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        chart = new window.Chart(canvas, {
            type: 'line',
            data: { datasets: datasets },
            options: {
                responsive: true, maintainAspectRatio: false, animation: false,
                interaction: { mode: 'nearest', intersect: false },
                scales: {
                    x: { type: 'linear', reverse: rtl, grid: { display: false },
                         ticks: { maxTicksLimit: 8, callback: function (v) { return fmtDay(v); } } },
                    y: { position: rtl ? 'right' : 'left', grid: { color: grid } }
                },
                plugins: {
                    legend: { display: false },   /* the legend is the table under the chart: swatch, name, counts */
                    tooltip: {
                        filter: function (item) { return item.dataset.ppclKind === 'reading'; },
                        callbacks: {
                            title: function (items) { return items.length && items[0].raw ? items[0].raw.d : ''; },
                            label: function (item) { return item.dataset.label + ': ' + (item.raw ? item.raw.t : ''); }
                        }
                    }
                }
            }
        });
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('.ppcl-an-plist'), function (g) { capParams(g, false); });
        draw();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
    window.addEventListener('wcc:themechange', draw);
})();
