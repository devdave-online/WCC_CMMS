/* The label designer's preview (OP-114): draws the label at the printer's own dots, moves an element by mouse, finger or
   arrow keys, sizes it at its corner, and names what lies outside the label. The number fields of _eam/inc_zpl_designer.php
   are the source of truth: every action here writes them, and the picture is drawn from them. Where a text breaks is
   js/label-flow.js, the twin of the rule that prints. */
'use strict';
(function () {
    var $ = function (id) { return document.getElementById(id); };
    var num = function (id) { return parseInt($(id).value, 10) || 0; };
    var clamp = function (v, lo, hi) { return Math.max(lo, Math.min(hi, v)); };
    var F = window.wccLabelFlow, KEY = 'eam.inc_zpl_designer.';
    var nodes = new Map();      /* element key => its node, kept between drawings so that focus and drag survive */
    var scale = 1, selected = null, drag = null, ruler = null, wired = false;

    /* ---------------------------------------------------------------- sizes */
    function dpi() { return parseInt(($('ls_dpi') || {}).value, 10) || 203; }
    function symbology() { return ($('ls_symbology') || $('labelSymbology') || {}).value === 'datamatrix' ? 'datamatrix' : 'qrcode'; }
    function pad() { return F.dots(2, dpi()); }
    function codeSide() { return F.codeModules(window.WCC_ZPL_SAMPLE_CODE, symbology()) * Math.max(1, num('zpl_qr_size')); }
    window.zplDpi = dpi;
    window.zplPad = pad;
    window.zplCodeDots = codeSide;
    window.zplCodeModules = function () { return F.codeModules(window.WCC_ZPL_SAMPLE_CODE, symbology()); };

    /* ---------------------------------------------------------------- the elements: what they are called, where they stand */
    function sample(src) {
        var known = { oem_serial: 'SN-12345', name: '2101 - SEW Line', line_name: '2101 - SEW Line', old_code: '2101', sub_segment_id: '1A01', ws_code: '1', pu_c: 'A', line_num: '01',
            asset_uuid: window.WCC_ZPL_SAMPLE_CODE };
        var words = { equip_name: 'sample_machine_name', workshop_name: 'sample_plant', plant_name: 'sample_plant', location: 'sample_location', products_built: 'sample_products' };
        return known[src] || (words[src] ? t(KEY + words[src]) : '[' + src + ']');
    }
    function rowName(row, i) {
        var sel = row.querySelector('.zf-source'), custom = sel.value === '__custom' ? row.querySelector('.zf-custom-src').value : '';
        return t(KEY + 'field_name', { n: i + 1, name: custom || (sel.options[sel.selectedIndex] || {}).text || '' });
    }
    /* the inputs of a text, field or footer, under the same names */
    function textInputs(row) {
        return row ? { x: row.querySelector('.zf-x'), y: row.querySelector('.zf-y'), w: row.querySelector('.zf-w'), fs: row.querySelector('.zf-font') }
            : { x: $('zpl_footer_x'), y: $('zpl_footer_y'), w: $('zpl_footer_w'), fs: $('zpl_footer_size') };
    }
    function textElement(key, name, row, f, text, layout, W, around) {
        var footer = !row;
        /* the old way is drawn by the same rule, in the strip it is printed in: the printer decides those breaks itself */
        var r = F.linesOf(layout, f, text, W, pad(), around, footer) || oldWay(layout, f, text, W, footer);
        var fs = r[0], align = r[2], x0 = Infinity, x1 = -Infinity, y1 = 0;
        var lines = r[1].map(function (l) {
            var ink = Math.ceil(F.units(l[3], fs) / 1000), x = align === 'R' ? l[0] + l[2] - ink : align === 'C' ? l[0] + Math.round((l[2] - ink) / 2) : l[0];
            x0 = Math.min(x0, x); x1 = Math.max(x1, x + ink); y1 = Math.max(y1, l[1] + fs);
            return { x: x, y: l[1], w: ink, text: l[3] };
        });
        var y = Math.max(0, parseInt(f.y, 10) || 0), ink0 = lines.length ? x0 : r[3][0], inkW = lines.length ? x1 - x0 : 20;
        if (!lines.length) y1 = y + fs;
        var box = f.box ? { x: Math.min(r[3][0], ink0), y: y, w: Math.max(r[3][1], inkW), h: y1 - y } : { x: ink0, y: y, w: inkW, h: y1 - y };
        /* a box typed to reach the edge ends at the edge; only the text itself can then stand outside */
        return { key: key, kind: 'text', name: name, row: row, f: f, fs: fs, align: align, area: r[3], ink: { x: ink0, w: inkW }, lines: lines, box: box };
    }
    function oldWay(layout, f, text, W, footer) {
        var align = { left: 'L', center: 'C', right: 'R' }[f.align] || null, y = parseInt(f.y, 10) || 0, fs = Math.max(8, parseInt(f.font_size, 10) || 24), a;
        if (footer) {
            a = F.strip(W, pad(), layout, false, 0, 0);
            return [fs, F.breakText(text, a[0], y, a[1], fs, []), align || 'C', a];
        }
        var shrink = f.overflow === 'shrink', x = Math.max(0, parseInt(f.x, 10) || 0);
        a = align ? F.strip(W, pad(), layout, !!f.fit_logo, y, shrink ? fs : fs * 2) : [x, Math.max(20, W - x)];
        var len = Math.max(1, Array.from(text).length);
        if (shrink && len * fs * 0.48 > a[1]) fs = Math.max(8, Math.floor(a[1] / (len * 0.48)));
        var lines = shrink ? [[a[0], y, a[1], text]] : F.breakText(text, a[0], y, a[1], fs, []).slice(0, 2);
        return [fs, lines, align || 'L', a];
    }
    function elements() {
        var W = zplLabelDots(), layout = zplLayout(), out = [], around = F.obstacles(layout, window.WCC_ZPL_SAMPLE_CODE, symbology());
        if (layout.logo.enabled) {
            out.push({ key: 'logo', kind: 'logo', name: t(KEY + 'tab_logo'), printed: !!layout.logo.hex,
                box: { x: num('zpl_logo_x'), y: num('zpl_logo_y'), w: num('zpl_logo_w') || 100, h: num('zpl_logo_h') || 50 } });
        }
        if (layout.qr.enabled) out.push({ key: 'qr', kind: 'qr', name: t(KEY + 'tab_qr'), printed: true, box: { x: num('zpl_qr_x'), y: num('zpl_qr_y'), w: codeSide(), h: codeSide() } });
        document.querySelectorAll('.zpl-field-row').forEach(function (row, i) {
            var f = layout.fields[i], e = textElement(row, rowName(row, i), row, f, (f.prefix || '') + sample(f.source), layout, W, around);
            e.printed = true;
            out.push(e);
        });
        if (layout.footer.enabled && layout.footer.text.trim() !== '') {
            var foot = textElement('footer', t(KEY + 'tab_footer'), null, layout.footer, layout.footer.text, layout, W, around);
            foot.printed = true;
            out.push(foot);
        }
        return out;
    }
    function find(key) { return elements().find(function (e) { return e.key === key; }) || null; }
    function outside(e) {
        var b = e.box, W = zplLabelDots(), H = zplLabelDotsH(), x = b.x, w = b.w;
        return e.printed && (x < 0 || b.y < 0 || x + w > W || b.y + b.h > H);
    }

    /* ---------------------------------------------------------------- drawing */
    function inkWidth(text) {
        ruler = ruler || document.createElement('canvas').getContext('2d');
        ruler.font = '700 100px "Arial Narrow", Arial, "Liberation Sans", sans-serif';
        return ruler.measureText(text).width || 1;
    }
    function put(node, b) {
        node.style.left = b.x + 'px'; node.style.top = b.y + 'px'; node.style.width = Math.max(4, b.w) + 'px'; node.style.height = Math.max(4, b.h) + 'px';
    }
    function draw() {
        var canvas = $('zplPreviewCanvas');
        if (!canvas || !$('ls_label_w')) return;
        wire(canvas);
        var W = zplLabelDots(), H = zplLabelDotsH(), els = elements(), seen = new Set();
        canvas.style.width = W + 'px';
        canvas.style.height = H + 'px';
        fit();
        els.forEach(function (e, i) {
            var n = nodes.get(e.key);
            seen.add(e.key);
            if (!n) {
                n = document.createElement('div');
                n.tabIndex = 0;
                n.setAttribute('role', 'button');
                n.wccKey = e.key;
                nodes.set(e.key, n);
            }
            if (n.parentNode !== canvas) {   /* the Tab key goes through them in this order */
                var after = els.slice(i + 1).map(function (x) { return nodes.get(x.key); }).find(function (x) { return x && x.parentNode === canvas; });
                canvas.insertBefore(n, after || null);
            }
            var out = outside(e);
            n.className = 'zpl-el zpl-prev-' + e.kind + (e.key === selected ? ' is-selected' : '') + (out ? ' is-outside' : '') + (e.f && e.f.box ? ' has-box' : '');
            n.setAttribute('aria-label', place(e));
            put(n, e.box);
            var kids = [];
            if (e.kind === 'logo') {
                var img = e.printed && window.currentLogoImg && window.currentLogoImg.src;
                n.classList.toggle('has-image', !!img);
                n.style.backgroundImage = img ? 'url("' + window.currentLogoImg.src + '")' : '';
                if (!img) kids.push(document.createTextNode(t(KEY + (e.printed ? 'logo_stored' : 'no_logo'))));
            }
            (e.lines || []).forEach(function (l) {
                var s = document.createElement('span');
                s.className = 'zpl-prev-line';
                s.textContent = l.text;
                s.style.left = (l.x - e.box.x) + 'px';
                s.style.top = (l.y - e.box.y) + 'px';
                s.style.fontSize = e.fs + 'px';
                s.style.transform = 'scaleX(' + (l.w / (inkWidth(l.text) * e.fs / 100)) + ')';   /* as wide as the rule counts it */
                kids.push(s);
            });
            if (sizable(e)) {
                var grip = document.createElement('span');
                grip.className = 'zpl-el-grip';
                grip.title = t(KEY + (e.kind === 'text' ? 'grip_text' : 'grip'));
                kids.push(grip);
            }
            n.replaceChildren.apply(n, kids);
        });
        nodes.forEach(function (n, k) { if (!seen.has(k)) { n.remove(); nodes.delete(k); if (selected === k) selected = null; } });
        canvas.querySelectorAll('.zpl-prev-probe').forEach(function (p) { p.remove(); });
        zplRenderLengthProbe(canvas, W, H);
        document.querySelectorAll('.zpl-field-row').forEach(function (r) { r.classList.toggle('is-selected', r === selected); zplPaintBox(r); });
        paintFooterBox();
        var flows = $('zpl_logo_flow').checked;   /* text that flows around the logo needs no strip beside it */
        $('zpl_logo_reserve').disabled = flows;
        document.querySelectorAll('.zpl-field-row .zf-fit-logo:not(.zf-box)').forEach(function (b) { b.disabled = flows; });
        warn(els.filter(outside));
        hud(els);
    }
    window.renderZplPreview = draw;

    /* the whole label is shown, small ones larger; a drag is counted in dots whatever the scale */
    function fit() {
        var wrap = $('zplPreviewWrap'), canvas = $('zplPreviewCanvas'), sizer = $('zplPreviewSizer');
        var cs = getComputedStyle(wrap), room = wrap.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
        if (room <= 0) return;
        var W = zplLabelDots(), H = zplLabelDotsH();
        scale = Math.min(room / W, 2, Math.max(0.2, 460 / H));
        canvas.style.transform = 'scale(' + scale + ')';
        canvas.style.setProperty('--zpl-inv', 1 / scale);
        sizer.style.width = (W * scale) + 'px';
        sizer.style.height = (H * scale) + 'px';
    }
    /* a logo is converted again at its new size, for which its picture is needed */
    function sizable(e) { return e.kind !== 'logo' || (e.printed && !!window.currentLogoImg); }
    function place(e) { return t(KEY + 'place', { name: e.name, x: e.box.x, y: e.box.y, w: e.box.w, h: e.box.h }); }
    function hud(els) {
        var e = els.find(function (x) { return x.key === selected; }), text = e ? place(e) : '';
        if ($('zplHud').textContent !== text) $('zplHud').textContent = text;
    }
    var warned = '';
    function warn(list) {
        var box = $('zplOutside'), sign = list.map(function (e) { return e.name; }).join('\n');
        if (sign === warned) return;
        warned = sign;
        box.replaceChildren.apply(box, list.map(function (e) {
            var d = document.createElement('div'), s = document.createElement('span'), b = document.createElement('button');
            s.textContent = t(KEY + 'outside', { name: e.name });
            b.type = 'button';
            b.className = 'pill-btn pill-sm';
            b.textContent = t(KEY + 'bring_back');
            b.setAttribute('aria-label', t(KEY + 'bring_back_name', { name: e.name }));
            b.addEventListener('click', function () { bringBack(e.key); });
            d.append(s, b);
            return d;
        }));
    }

    /* ---------------------------------------------------------------- moving and sizing; "was" is the element when it began */
    function move(was, dx, dy) {
        var W = zplLabelDots(), H = zplLabelDotsH(), b = was.box, y = clamp(b.y + dy, 0, Math.max(0, H - b.h));
        if (was.kind !== 'text') {
            var id = was.kind === 'logo' ? 'zpl_logo_' : 'zpl_qr_';
            $(id + 'x').value = clamp(b.x + dx, 0, Math.max(0, W - b.w));
            $(id + 'y').value = y;
            return;
        }
        var i = textInputs(was.row);
        i.y.value = y;
        if (!dx) return;
        var own = was.f.box, w = own ? parseInt(was.row ? was.f.w : was.f.max_width, 10) || 0 : 0, ax = was.area[0], aw = was.area[1], iw = Math.min(W, was.ink.w);
        if (own && w > 0) {
            i.x.value = clamp(ax + dx, 0, Math.max(0, W - w));
        } else if (was.align === 'L') {
            i.x.value = clamp(ax + dx, 0, Math.max(0, W - iw));
            i.w.value = '';
        } else if (was.align === 'R') {
            i.x.value = own ? ax : 0;
            i.w.value = clamp(ax + aw + dx, iw, W) - (own ? ax : 0);
        } else {   /* centred: the widest box with the new middle */
            var mid2 = clamp(2 * ax + aw + 2 * dx, iw, 2 * W - iw), bw = Math.min(mid2, 2 * W - mid2);
            i.x.value = Math.floor((mid2 - bw) / 2);
            i.w.value = bw;
        }
        setBox(was.row, true);
    }
    function size(was, dx, dy, state) {
        var W = zplLabelDots(), H = zplLabelDotsH(), b = was.box;
        var by = Math.abs(dx) >= Math.abs(dy) ? dx : dy;
        if (!sizable(was)) return;
        if (was.kind === 'logo') {
            var w = clamp(b.w + (by === dx ? dx : Math.round(dy * b.w / b.h)), 16, Math.max(16, Math.min(W - b.x, Math.floor((H - b.y) * b.w / b.h))));
            $('zpl_logo_target_w').value = w;
            $('zpl_logo_w').value = w;
            $('zpl_logo_h').value = Math.max(1, Math.round(w * b.h / b.w));
            state.logo = true;
        } else if (was.kind === 'qr') {
            var one = b.w / Math.max(1, was.size);
            $('zpl_qr_size').value = clamp(Math.round((b.w + by) / one), 1, 10);
        } else {
            /* a text: sideways its width, up and down its letters - one of the two per drag */
            if (!state.axis && Math.max(Math.abs(dx), Math.abs(dy)) * scale >= 4) state.axis = Math.abs(dx) >= Math.abs(dy) ? 'w' : 'fs';
            var i = textInputs(was.row);
            if (state.axis === 'w') {
                i.x.value = b.x;
                i.w.value = clamp(b.w + dx, 20, Math.max(20, W - b.x));
                setBox(was.row, true);
            } else if (state.axis === 'fs') {
                i.fs.value = clamp(was.fs + Math.round(dy / Math.max(1, was.lines.length)), 8, 400);
            }
        }
    }
    function snapshot(key) { var e = find(key); if (e && e.kind === 'qr') e.size = num('zpl_qr_size'); return e; }

    /* Back into the label: smaller if it is larger than the label, then moved. */
    function bringBack(key) {
        var W = zplLabelDots(), H = zplLabelDotsH(), e = snapshot(key);
        if (!e) return;
        if (e.kind === 'qr') {
            while (num('zpl_qr_size') > 1 && codeSide() > Math.min(W, H)) $('zpl_qr_size').value = num('zpl_qr_size') - 1;
        } else if (e.kind === 'logo' && sizable(e) && (e.box.w > W || e.box.h > H)) {
            var w = Math.max(8, Math.floor(Math.min(W, H * e.box.w / e.box.h)));
            $('zpl_logo_target_w').value = w;
            $('zpl_logo_w').value = w;
            $('zpl_logo_h').value = Math.max(1, Math.min(H, Math.round(w * e.box.h / e.box.w)));
            zplReconvertLogo();
        } else if (e.kind === 'text') {
            var i = textInputs(e.row), left = clamp(parseInt(i.x.value, 10) || 0, 0, Math.max(0, W - 20)), wide = parseInt(i.w.value, 10) || 0;
            if (e.f.box || !e.f.align) {   /* placed by its X; every other text is inside sideways */
                if (wide > W) { wide = W; i.w.value = W; }
                i.x.value = e.f.box && wide > 0 ? Math.min(left, W - wide) : clamp(left, 0, Math.max(0, W - Math.min(W, e.ink.w)));
            }
            /* flowing around an obstacle, a text can need another height at each letter size */
            for (var fs = Math.max(8, parseInt(i.fs.value, 10) || 24); fs >= 8; fs--) {
                i.fs.value = fs;
                for (var y = Math.max(0, Math.min(parseInt(i.y.value, 10) || 0, H - 8)); y >= 0; y = y > 0 ? Math.max(0, y - Math.max(4, e.box.y + e.box.h - H)) : -1) {
                    i.y.value = y;
                    e = find(key);
                    if (!outside(e)) { fs = 0; break; }
                }
            }
        }
        e = snapshot(key);
        if (e.kind !== 'text') move(e, 0, 0);
        select(key);
        draw();
        var n = nodes.get(key);
        if (n) n.focus({ preventScroll: true });
    }

    /* ---------------------------------------------------------------- a text's own box */
    function setBox(row, on) {
        if (row) row.dataset.box = on ? '1' : '0'; else $('zpl_footer_box').checked = on;
    }
    /** The row's switch, or (typed) a number typed into X or Width: the text is placed by them from now on. */
    window.zplFieldBox = function (el, typed) {
        var row = el.closest('.zpl-field-row');
        if (!typed && row.dataset.box !== '1') {   /* switched on: it stays where it is */
            var e = find(row);
            row.querySelector('.zf-x').value = e.area[0];
            row.querySelector('.zf-w').value = '';
        }
        setBox(row, typed || row.dataset.box !== '1');
        draw();
    };
    window.zplFooterBox = function (on) { $('zpl_footer_box').checked = !!on; draw(); };
    window.zplPaintBox = function (row) {
        var on = row.dataset.box === '1', b = row.querySelector('.zf-box'), free = on || !row.dataset.align;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        [[row.querySelector('.zf-x'), free], [row.querySelector('.zf-w'), on]].forEach(idle);
    };
    function paintFooterBox() { var on = $('zpl_footer_box').checked; [[$('zpl_footer_x'), on], [$('zpl_footer_w'), on]].forEach(idle); }
    function idle(p) {
        p[0].classList.toggle('is-idle', !p[1]);
        if (p[1]) p[0].removeAttribute('title'); else p[0].title = t(KEY + 'not_used');
    }
    window.zplRemoveField = function (btn) { btn.closest('.zpl-field-row').remove(); draw(); };

    /* ---------------------------------------------------------------- mouse, finger, keys */
    function select(key) {
        if (selected === key) return;
        selected = key;
        var tab = key === 'logo' ? 'tab_logo' : key === 'qr' ? 'tab_qr' : key === 'footer' ? 'tab_footer' : key ? 'tab_fields' : '';
        if (tab && !$(tab).classList.contains('active')) zplSwitchTab(tab, document.querySelector('.zpl-tab[data-on-click*="' + tab + '"]'));
    }
    function wire(canvas) {
        if (wired) return;
        wired = true;
        canvas.addEventListener('pointerdown', function (e) {
            var n = e.target.closest('.zpl-el');
            if (!n || e.button > 0 || drag) return;
            e.preventDefault();
            n.focus({ preventScroll: true });
            select(n.wccKey);
            drag = { id: e.pointerId, x: e.clientX, y: e.clientY, grip: !!e.target.closest('.zpl-el-grip'), was: snapshot(n.wccKey), state: {} };
            canvas.setPointerCapture(e.pointerId);
            draw();
        });
        canvas.addEventListener('pointermove', function (e) {
            if (!drag || e.pointerId !== drag.id) return;
            var dx = Math.round((e.clientX - drag.x) / scale), dy = Math.round((e.clientY - drag.y) / scale);
            if (!drag.moved && !dx && !dy) return;
            drag.moved = true;
            (drag.grip ? size : move)(drag.was, dx, dy, drag.state);
            draw();
        });
        function end(e) {
            if (!drag || e.pointerId !== drag.id) return;
            var d = drag;
            drag = null;
            if (d.state.logo) zplReconvertLogo();
            zplSyncJustifyButtons();
            draw();
        }
        canvas.addEventListener('pointerup', end);
        canvas.addEventListener('pointercancel', end);
        canvas.addEventListener('focusin', function (e) {
            var n = e.target.closest('.zpl-el');
            if (n && n.wccKey !== selected) { select(n.wccKey); draw(); }
        });
        canvas.addEventListener('keydown', function (e) {
            var n = e.target.closest('.zpl-el'), d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
            if (!n || !d || e.ctrlKey || e.altKey || e.metaKey) return;
            e.preventDefault();
            var step = e.shiftKey ? 10 : 1;
            move(snapshot(n.wccKey), d[0] * step, d[1] * step);
            zplSyncJustifyButtons();
            draw();
        });
        new ResizeObserver(fit).observe($('zplPreviewWrap'));
    }

    /* ---------------------------------------------------------------- opening a layout */
    /** The stored logo as a picture again, so that it is seen, and can be sized and turned without a new upload. */
    var opened = 0;   /* the picture of a layout opened before this one comes too late */
    window.zplLogoFromHex = function (logo) {
        var turn = ++opened;
        window.currentLogoImg = null;
        var hex = String(logo.hex || '').replace(/\s+/g, ''), row = parseInt(logo.bytesPerRow, 10) || 0, w = parseInt(logo.width, 10) || 0;
        if (!row || !w || !/^[0-9a-f]+$/i.test(hex) || hex.length % (row * 2)) return;
        var h = hex.length / (row * 2), c = document.createElement('canvas'), ctx = c.getContext('2d');
        c.width = w; c.height = h;
        var d = ctx.createImageData(w, h);
        for (var y = 0; y < h; y++) for (var x = 0; x < w; x++) {
            var black = (parseInt(hex.substr((y * row + (x >> 3)) * 2, 2), 16) >> (7 - (x & 7))) & 1, i = (y * w + x) * 4;
            d.data[i] = d.data[i + 1] = d.data[i + 2] = black ? 0 : 255;
            d.data[i + 3] = 255;
        }
        ctx.putImageData(d, 0, 0);
        var img = new Image();
        img.onload = function () { if (turn === opened && !window.currentLogoImg) { window.currentLogoImg = img; draw(); } };
        img.src = c.toDataURL('image/png');
    };
    /** A label without a layout: the code starts in the right-hand corner, inside the label. */
    window.zplPlaceNewCode = function () { $('zpl_qr_x').value = Math.max(0, zplLabelDots() - codeSide() - 10); };
})();
