/* WCC CMMS — client i18n. head.php injects WCC_LOCALE, WCC_I18N, WCC_I18N_FALLBACK. */
'use strict';

/* A date inside a right-to-left sentence keeps its order - the twin of wcc_rtl_date() in inc/i18n.php. */
function wccRtlDate(v) {
    return /^\d{4}-\d{2}(-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?)?$/.test(v) ? '\u2066' + v + '\u2069' : v;
}

function t(key, vars) {
    if (!key) return '';
    var dict = (typeof window.WCC_I18N === 'object' && window.WCC_I18N) ? window.WCC_I18N : {};
    var fb = (typeof window.WCC_I18N_FALLBACK === 'object' && window.WCC_I18N_FALLBACK) ? window.WCC_I18N_FALLBACK : {};
    var str = dict[key];
    if (str == null || str === '') str = fb[key];
    if (str == null || str === '') str = String(key);
    if (vars && typeof vars === 'object') {
        // One pass, longest name first — same rule as __() in inc/i18n.php.
        var names = Object.keys(vars).sort(function (a, b) { return b.length - a.length; });
        if (names.length) {
            var re = new RegExp(':(' + names.map(function (n) {
                return n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            }).join('|') + ')', 'g');
            var rtl = document.documentElement.dir === 'rtl';
            str = String(str).replace(re, function (m, n) { return rtl ? wccRtlDate(String(vars[n])) : String(vars[n]); });
        }
    }
    return str;
}

window.t = t;

/* A count in a sentence - the twin of __n() in inc/i18n.php: key.one for exactly 1, key.other otherwise. */
function tn(key, n, vars) {
    var v = { n: n };
    if (vars && typeof vars === 'object') { Object.keys(vars).forEach(function (k) { v[k] = vars[k]; }); }
    return t(key + (Number(n) === 1 ? '.one' : '.other'), v);
}
window.tn = tn;

/* Dates in the APP's language (WCC_LOCALE), not the browser's: month and weekday names come from the
   browser's own CLDR data through Intl. toLocaleString('default', ...) used the browser's language, so
   a German account on an English browser saw English months. */
function wccLocaleTag() {
    return window.WCC_LOCALE || (document.documentElement && document.documentElement.lang) || 'en';
}
window.wccWeekdayNames = function (style) {           /* Sunday first, like Date.getDay() */
    var opts = { weekday: style || 'short', timeZone: 'UTC' }, f;
    try { f = new Intl.DateTimeFormat(wccLocaleTag(), opts); } catch (e) { f = new Intl.DateTimeFormat('en', opts); }
    var out = [];
    for (var i = 0; i < 7; i++) { out.push(f.format(new Date(Date.UTC(2026, 8, 13 + i, 12)))); }   /* 2026-09-13: a Sunday */
    return out;
};
window.wccFormatDate = function (d, opts) {
    try { return d.toLocaleString(wccLocaleTag(), opts); } catch (e) { return d.toLocaleString('en', opts); }
};
