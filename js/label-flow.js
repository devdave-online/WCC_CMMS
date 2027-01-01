/* Label text, line by line (OP-114): the twin of inc/label_flow.php, function for function, for the designer's preview.
   _audit/verify_label_designer.php runs both on the same texts and compares them: change one, change the other. */
'use strict';
(function (root) {
    var LETTERS = { 280: " !'|ijl.,:;I", 360: 'frt()[]{}/\\-`"*', 620: 'ABCDEFGHJKLNOPQRSTUVXYZ&#', 820: 'mwMW%@' }, MAP = {};
    Object.keys(LETTERS).forEach(function (u) { LETTERS[u].split('').forEach(function (c) { MAP[c] = Number(u); }); });

    function int(v) { return parseInt(v, 10) || 0; }
    /** Millimetres to printer dots, as PHP's round() does it. */
    function dots(mm, dpi) { return Math.round(mm * dpi / 25.4); }

    function units(s, fh) {
        var sum = 0;
        Array.from(s).forEach(function (c) {
            var o = c.codePointAt(0);
            sum += MAP[c] || (o < 128 ? 540 : (o < 0x2E80 ? 620 : 1000));
        });
        return sum * fh;
    }

    function codeModules(data, symbology) {
        var bytes = new TextEncoder().encode(data), i, n = 0;
        if (symbology === 'datamatrix') {
            var digit = function (b) { return b >= 48 && b <= 57; };
            for (i = 0; i < bytes.length; i++) {
                if (i + 1 < bytes.length && digit(bytes[i]) && digit(bytes[i + 1])) i++;
                n += bytes[i] > 127 ? 2 : 1;
            }
            var sides = [[3, 10], [5, 12], [8, 14], [12, 16], [18, 18], [22, 20], [30, 22], [36, 24], [44, 26], [62, 32], [86, 36], [114, 40], [144, 44], [174, 48], [204, 52]];
            for (i = 0; i < sides.length; i++) if (n <= sides[i][0]) return sides[i][1];
            return 64;
        }
        var caps = /^[0-9]*$/.test(data) ? [27, 48, 77, 111, 144, 178, 207, 259, 312, 364, 427, 489, 580, 621, 703]
            : /^[0-9A-Z $%*+\-./:]*$/.test(data) ? [16, 29, 47, 67, 87, 108, 125, 157, 189, 221, 259, 296, 352, 376, 426]
            : [11, 20, 32, 46, 60, 74, 86, 108, 130, 151, 177, 203, 241, 258, 292];
        for (i = 0; i < caps.length; i++) if (bytes.length <= caps[i]) return 21 + 4 * i;
        return 21 + 4 * caps.length;
    }

    function obstacles(layout, code, symbology) {
        var out = [];
        function add(e, w, h) {
            var m = Math.max(0, Math.min(200, int(e.margin))), x = int(e.x), y = int(e.y);
            out.push([x - m, y - m, x + w + m, y + h + m]);
        }
        var logo = layout.logo || {}, qr = layout.qr || {};
        if (logo.flow && logo.enabled && logo.hex) add(logo, Math.max(1, int(logo.width)), Math.max(1, int(logo.height)));
        if (qr.flow && qr.enabled) {
            var side = Math.max(codeModules(code, symbology), Math.min(200, int(qr.modules))) * Math.max(1, int(qr.size == null ? 4 : qr.size));
            add(qr, side, side);
        }
        return out;
    }

    function freePart(x, w, y, fh, obst) {
        var free = [[x, x + w]], next = null;
        obst.forEach(function (o) {
            var l = o[0], t = o[1], r = o[2], b = o[3], rest = [];
            if (t >= y + fh || b <= y || l >= x + w || r <= x) return;
            next = next === null ? b : Math.min(next, b);
            free.forEach(function (p) {
                if (r <= p[0] || l >= p[1]) { rest.push(p); return; }
                if (l > p[0]) rest.push([p[0], l]);
                if (r < p[1]) rest.push([r, p[1]]);
            });
            free = rest;
        });
        var best = [x, 0];
        free.forEach(function (p) {
            var size = p[1] - p[0];
            if (size > best[1] || (size === best[1] && p[0] < best[0])) best = [p[0], size];
        });
        return [best[0], best[1], next];
    }

    function breakText(text, x, y, w, fh, obst) {
        var lines = [];
        String(text).replace(/\r/g, '').replace(/\t/g, ' ').split('\n').forEach(function (para) {
            var words = para.split(' ').filter(function (s) { return s !== ''; });
            if (!words.length) { y += fh; return; }
            while (words.length) {
                var p = freePart(x, w, y, fh, obst), sw = p[1], next = p[2], line = '';
                while (words.length && units((line === '' ? '' : line + ' ') + words[0], fh) <= sw * 1000) line += (line === '' ? '' : ' ') + words.shift();
                if (line === '') {
                    if (next !== null && (sw < 3 * fh || units(words[0], fh) <= w * 1000)) { y = next; continue; }
                    var signs = Array.from(words[0]);
                    do { line += signs.shift(); } while (signs.length && units(line + signs[0], fh) <= sw * 1000);
                    if (signs.length) words[0] = signs.join(''); else words.shift();
                }
                lines.push([p[0], y, sw, line]);
                y += fh;
            }
        });
        return lines;
    }

    function flow(text, x, y, w, fh, obst, shrink) {
        fh = Math.max(8, fh);
        if (shrink) {
            for (var pass = 0; pass < 2; pass++) {
                for (var f = fh; f >= 8; f--) {
                    var lines = breakText(text, x, y, w, f, obst);
                    if (lines.length === 1 && (pass === 1 || lines[0][1] === y)) return [f, lines];
                }
            }
            fh = 8;
        }
        return [fh, breakText(text, x, y, w, fh, obst)];
    }

    /** wcc_label_justify_block() of _eam/label_lib.php: the whole label, or the strip beside the logo. */
    function strip(labelW, pad, layout, fitLogo, textY, textH) {
        var logo = layout.logo || {}, whole = [0, Math.max(20, labelW)];
        if ((!fitLogo && !logo.reserve) || !logo.enabled) return whole;
        var lx = int(logo.x), ly = int(logo.y), lw = int(logo.width), lh = int(logo.height);
        if (lw < 8) lw = 100;
        if (lh < 8) lh = 50;
        if (textH > 0 && (textY >= ly + lh || textY + textH <= ly)) return whole;
        var gap = Math.max(4, Math.round(pad * 0.5));
        if (lx + lw / 2 < labelW / 2) {
            var o = Math.max(0, lx + lw + gap);
            return [o, Math.max(20, labelW - o)];
        }
        return [0, Math.max(20, lx - gap)];
    }

    /** [letter height, lines, 'L' | 'C' | 'R', [left, width] of the area] - or null for a text printed the old way. */
    function linesOf(layout, f, text, labelW, pad, obst, footer) {
        var own = !!f.box;
        if (!own && !obst.length) return null;
        var align = { left: 'L', center: 'C', right: 'R' }[String(f.align || '').trim().toLowerCase()] || null;
        var y = Math.max(0, int(f.y)), fh = Math.max(8, int(f.font_size == null ? 24 : f.font_size)), x, w;
        var shrink = !footer && String(f.overflow || 'wrap').trim().toLowerCase() === 'shrink';
        if (own || (!footer && align === null)) {
            x = Math.max(0, int(f.x));
            w = own ? int(footer ? f.max_width : f.w) : 0;
            if (w <= 0) w = Math.max(20, labelW - x);
        } else {
            var flows = !!(layout.logo && layout.logo.flow), s = flows ? { logo: {} } : layout;
            var a = footer ? strip(labelW, pad, s, false, 0, 0) : strip(labelW, pad, s, !!f.fit_logo && !flows, y, shrink ? fh : fh * 2);
            x = a[0]; w = a[1];
        }
        var r = flow(text, x, y, w, fh, obst, shrink);
        return [r[0], r[1], align || (footer ? 'C' : 'L'), [x, w]];
    }

    var api = { dots: dots, units: units, codeModules: codeModules, obstacles: obstacles, breakText: breakText, flow: flow, strip: strip, linesOf: linesOf };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else root.wccLabelFlow = api;
})(typeof window === 'undefined' ? globalThis : window);
