/* Plant map (OP-113): draws the tree api/plant_map.php sends. The rows of a branch are made when it is opened, so a plant
   of 5,000 machines shows at once. Names reach the page as text only (textContent). */
'use strict';
(function () {
    var MARKS = { open: 1, hold: 2, off: 4 }, STATE = 'wcc_plant_map';
    var tree = document.getElementById('pmapTree');
    if (!tree) return;
    var search = document.getElementById('pmapSearch'), count = document.getElementById('pmapCount'), at = document.getElementById('pmapAt');
    var markBtns = Array.prototype.slice.call(document.querySelectorAll('.pmap-mark'));
    var roots = [], total = 0, seq = 0;
    var open = new Set();          /* the branches the reader opened */
    var found = null;              /* while searching: {open, show, mark: the names to underline, n: how many}; null shows everything */
    var mark = '';

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    /* "Zürich" is found by "zurich" */
    function plain(s) { return String(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' '); }

    /* ---------------------------------------------------------------- the tree in memory */
    function branch(key, kind, name, sub, kids, machines, up) {
        var b = { key: key, kind: kind, name: name, sub: sub, kids: kids, up: up || '', text: plain(name + ' ' + sub), n: 0, lines: 0, st: { open: 0, hold: 0, off: 0 } };
        b.machines = machines.map(function (m) {
            return { id: m[0], name: m[1], code: m[2], type: m[3], st: m[4], text: plain(m[1] + ' ' + m[2] + ' ' + m[3]) };
        });
        b.machines.forEach(function (m) { b.n++; Object.keys(MARKS).forEach(function (k) { if (m.st & MARKS[k]) b.st[k]++; }); });
        kids.forEach(function (k) {
            b.n += k.n;
            if (k.kind === 'line') b.lines++;
            Object.keys(MARKS).forEach(function (s) { b.st[s] += k.st[s]; });
        });
        return b;
    }
    function build(d) {
        roots = d.workshops.map(function (w) {
            var kids = w.lines.map(function (l) { return branch('l' + l.id, 'line', l.name, '', [], l.machines); });
            if (w.machines.length) kids.push(branch('n' + w.id, 'noline', t('plant_map.no_line'), '', [], w.machines));
            return branch('w' + w.id, 'ws', w.name, w.location, kids, []);
        });
        if (d.machines.length) roots.push(branch('none', 'nows', t('plant_map.no_workshop'), '', [], d.machines));
        total = roots.reduce(function (n, r) { return n + r.n; }, 0);
        markBtns.forEach(function (b) {
            var k = b.getAttribute('data-mark');
            b.querySelector('b').textContent = roots.reduce(function (n, r) { return n + r.st[k]; }, 0);
        });
    }

    /* A branch or machine is found when its own text has every word, or when it completes what the branches above it
       already have ("hall a mill"). Everything above a hit is shown and open; under a found branch everything is shown. */
    function find(words) {
        var f = { open: new Set(), show: new Set(), mark: new Set(), n: 0 };
        function has(text) { return words.every(function (w) { return text.indexOf(w) !== -1; }); }
        function hit(own, above) { return has(own) || (has(above + ' ' + own) && !has(above)); }
        function walk(b, above, all) {
            var path = above + ' ' + b.text, any = false;
            var self = !mark && words.length > 0 && hit(b.text, above);
            if (self) { f.mark.add(b); f.n++; }
            b.machines.forEach(function (m) {
                var ok = (!mark || (m.st & MARKS[mark])) && (words.length === 0 || hit(m.text, path) || (mark && has(path)));
                if (ok) { if (words.length) f.mark.add(m); f.n++; any = true; }
                if (ok || self || all) f.show.add(m);
            });
            b.kids.forEach(function (k) { if (walk(k, path, self || all)) any = true; });
            if (any) f.open.add(b.key);
            if (any || self || all) f.show.add(b);
            return any || self;
        }
        roots.forEach(function (r) { walk(r, '', false); });
        return f;
    }

    /* ---------------------------------------------------------------- drawing */
    function isOpen(b) { return (found ? found.open : open).has(b.key); }
    function shown(x) { return !found || found.show.has(x); }
    function chips(box, st) {
        Object.keys(MARKS).forEach(function (k) {
            if (st[k]) box.appendChild(el('span', 'pmap-chip is-' + k, t('plant_map.n_' + k, { n: st[k] })));
        });
    }
    function machineRow(m) {
        var li = el('li', 'pmap-m' + (found && found.mark.has(m) ? ' is-hit' : '')), a = el('a');
        a.href = '/_eam/equipment.php?q=' + encodeURIComponent(m.code || m.name) + (m.code ? '' : '&per=250') + '#acc-' + m.id;
        a.appendChild(el('span', 'pmap-name', m.name)).dir = 'auto';
        a.appendChild(el('span', 'pmap-code', m.code));
        a.appendChild(el('span', 'pmap-type', m.type)).dir = 'auto';
        var st = a.appendChild(el('span', 'pmap-chips'));
        Object.keys(MARKS).forEach(function (k) { if (m.st & MARKS[k]) st.appendChild(el('span', 'pmap-chip is-' + k, t('plant_map.state.' + k))); });
        li.appendChild(a);
        return li;
    }
    function fill(b, ul) {
        var frag = document.createDocumentFragment();
        b.kids.forEach(function (k) { if (shown(k)) frag.appendChild(branchRow(k)); });
        b.machines.forEach(function (m) { if (shown(m)) frag.appendChild(machineRow(m)); });
        if (!b.kids.length && !b.machines.length) frag.appendChild(el('li', 'pmap-empty', t(b.kind === 'ws' ? 'plant_map.empty_workshop' : 'plant_map.empty_line')));
        ul.appendChild(frag);
        ul.wccFilled = true;
    }
    function branchRow(b) {
        var li = el('li', 'pmap-b is-' + b.kind + (found && found.mark.has(b) ? ' is-hit' : '')), id = 'pmapB' + (++seq);
        var btn = el('button', 'pmap-head'), ul = el('ul');
        btn.type = 'button';
        btn.setAttribute('aria-controls', id);
        ul.id = id;
        btn.appendChild(el('span', 'pmap-caret')).setAttribute('aria-hidden', 'true');
        btn.appendChild(el('span', 'pmap-name', b.name)).dir = 'auto';
        if (b.sub) btn.appendChild(el('span', 'pmap-sub', b.sub)).dir = 'auto';
        var box = btn.appendChild(el('span', 'pmap-chips'));
        if (b.kind === 'ws') box.appendChild(el('span', 'pmap-n', tn('plant_map.lines', b.lines)));
        box.appendChild(el('span', 'pmap-n', tn('plant_map.machines', b.n)));
        chips(box, b.st);
        li.appendChild(btn);
        li.appendChild(ul);
        btn.wccBranch = b;
        paint(btn, isOpen(b));
        return li;
    }
    function paint(btn, on) {
        var ul = btn.nextElementSibling;
        btn.setAttribute('aria-expanded', on ? 'true' : 'false');
        ul.hidden = !on;
        if (on && !ul.wccFilled) fill(btn.wccBranch, ul);
    }
    function toggle(btn, on) {
        var set = found ? found.open : open;
        if (on) set.add(btn.wccBranch.key); else set.delete(btn.wccBranch.key);
        paint(btn, on);
        remember();
    }
    function draw() {
        /* the text as it was typed comes first; its words apart only when nothing has it ("CNC Line 01" is one line) */
        var words = plain(search.value).split(/\s+/).filter(Boolean);
        found = (words.length || mark) ? find(words.length ? [words.join(' ')] : []) : null;
        if (found && !found.n && words.length > 1) found = find(words);
        redraw();
        count.textContent = !roots.length ? t('plant_map.empty')
            : !found ? tn('plant_map.total', total)
            : found.n ? tn('plant_map.found', found.n) : t('plant_map.found_none');
    }
    function redraw() {
        var frag = document.createDocumentFragment();
        roots.forEach(function (r) { if (shown(r)) frag.appendChild(branchRow(r)); });
        tree.replaceChildren(frag);
    }
    function all(on) {
        var set = found ? found.open : open;
        set.clear();
        if (on) roots.forEach(function (r) { set.add(r.key); r.kids.forEach(function (k) { set.add(k.key); }); });
        redraw();
        remember();
    }

    /* the view comes back when the reader returns from a machine's record */
    function remember() { wccSaveViewState(STATE, { open: Array.from(open), q: search.value, mark: mark, y: window.scrollY }); }
    function setMark(k) {
        mark = k;
        markBtns.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-mark') === k ? 'true' : 'false'); });
    }

    /* ---------------------------------------------------------------- mouse and keys */
    tree.addEventListener('click', function (e) {
        var btn = e.target.closest('.pmap-head');
        if (btn) toggle(btn, btn.getAttribute('aria-expanded') !== 'true');
    });
    tree.addEventListener('keydown', function (e) {
        if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
        var cur = e.target.closest('.pmap-head, .pmap-m a');
        if (!cur) return;
        var rtl = document.documentElement.dir === 'rtl', isHead = cur.classList.contains('pmap-head');
        var into = rtl ? 'ArrowLeft' : 'ArrowRight', out = rtl ? 'ArrowRight' : 'ArrowLeft', go = null;
        if (e.key === into) {
            if (!isHead) return;
            if (cur.getAttribute('aria-expanded') !== 'true') toggle(cur, true);
            else go = cur.nextElementSibling.querySelector('.pmap-head, .pmap-m a');
        } else if (e.key === out) {
            if (isHead && cur.getAttribute('aria-expanded') === 'true') toggle(cur, false);
            else { var up = cur.closest('li').parentElement.closest('.pmap-b'); go = up ? up.querySelector('.pmap-head') : null; }
        } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End') {
            var rows = Array.prototype.filter.call(tree.querySelectorAll('.pmap-head, .pmap-m a'), function (x) { return !x.closest('ul[hidden]'); });
            var i = rows.indexOf(cur);
            go = e.key === 'Home' ? rows[0] : e.key === 'End' ? rows[rows.length - 1] : rows[i + (e.key === 'ArrowDown' ? 1 : -1)];
        } else return;
        e.preventDefault();
        if (go) go.focus();
    });
    var wait = 0;
    search.addEventListener('input', function () { clearTimeout(wait); wait = setTimeout(function () { draw(); remember(); }, 150); });
    markBtns.forEach(function (b) {
        b.addEventListener('click', function () { var k = b.getAttribute('data-mark'); setMark(mark === k ? '' : k); draw(); remember(); });
    });
    document.getElementById('pmapOpenAll').addEventListener('click', function () { all(true); });
    document.getElementById('pmapCloseAll').addEventListener('click', function () { all(false); });
    document.getElementById('pmapPrint').addEventListener('click', function () { window.print(); });
    window.addEventListener('pagehide', function () { if (roots.length) remember(); });

    fetch('/api/plant_map.php', { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(function (r) {
        return r.json().then(function (d) { if (!r.ok || !d.ok) throw new Error(d.message || ''); return d; });
    }).then(function (d) {
        build(d);
        at.textContent = t('plant_map.as_of', { time: d.at });
        var was = wccLoadViewState(STATE);
        if (was) {
            if (Array.isArray(was.open)) open = new Set(was.open);
            if (typeof was.q === 'string' && !search.value) search.value = was.q;
            if (markBtns.some(function (b) { return b.getAttribute('data-mark') === was.mark; })) setMark(was.mark);
        } else if (roots.length === 1) {
            open.add(roots[0].key);
        }
        draw();
        if (was && was.y > 0) window.scrollTo(0, was.y);
    }).catch(function () {
        count.textContent = t('plant_map.err_load');
        count.classList.add('is-err');
    });
})();
