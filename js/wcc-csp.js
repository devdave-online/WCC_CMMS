/*
 * WCC — inline behaviour and inline styles under a strict Content-Security-Policy.
 *
 * Loaded FIRST in <head>, synchronously, with the page nonce:
 *     <script src="/js/wcc-csp.js" nonce="<?= WCC_CN ?>"></script>
 *
 * WHY. The policy forbids 'unsafe-inline' for scripts and styles (David, 2026-09-27: both, before
 * release). The application had 655 inline event handlers and 2,871 style attributes. Rewriting
 * each by hand into a named function or a CSS class would change behaviour at 3,500 sites - class
 * specificity differs from an inline style, and code that reveals an element by clearing
 * style.display stops working once display:none lives in a class. So the markup keeps its exact
 * meaning and only the attribute NAMES change:
 *
 *     onclick="openModal(5, this)"   ->  data-cn="<nonce>" data-on-click="openModal(5, this)"
 *     style="width:40%"              ->  data-cn="<nonce>" data-css="width:40%"
 *
 * STYLES are applied with el.style.cssText - the CSSOM, which CSP does not govern - so the
 * element ends up with exactly the inline style it had before, same specificity, same behaviour
 * when a script later clears it. A MutationObserver applies them as the parser inserts each node
 * (its callbacks run before the browser paints), and to anything a script inserts later.
 *
 * HANDLERS are run by a small interpreter for the subset of JavaScript the 655 handlers actually
 * use: calls, member access, literals, `this`, `event`, `return`, `;`, `if`, `&&`, `||`, `!`,
 * `typeof`, comparisons and assignments to a short list of element properties. There is NO eval
 * and no Function(): a name resolves to a function the PAGE defined (anything the browser
 * provides - eval, fetch, open, setTimeout - was on window before this file ran and is refused)
 * or to a small allow-list (confirm, alert, prompt, print, history.back, location).
 *
 * THE NONCE CHECK is what keeps this from being a way around the policy. An element's data-css or
 * data-on-* is honoured only when its data-cn equals this request's nonce, which the server writes
 * into each template on purpose. Markup that got into the page any other way - a stored value that
 * escaped its escaper - cannot know a nonce minted for a response that did not exist yet, so it
 * gets neither styles nor behaviour.
 *
 * _audit/csp/inline_inventory.php runs THIS file's parser under node to validate every handler in
 * the shipped markup, so the checker and the browser can never disagree about the grammar.
 */
(function (root) {
    'use strict';

    var isBrowser = typeof window !== 'undefined' && typeof document !== 'undefined';

    /* ------------------------------------------------------------------ tokenizer + parser */

    var PUNCT = ['===', '!==', '==', '!=', '&&', '||', '(', ')', '[', ']', '{', '}', ',', ';', '.', '=', '!', ':', '?', '<', '>', '+', '-'];

    /* JavaScript that the handler language deliberately does not have */
    var RESERVED = { 'new': 1, 'function': 1, 'var': 1, 'let': 1, 'const': 1, 'class': 1, 'delete': 1, 'void': 1,
        'in': 1, 'instanceof': 1, 'while': 1, 'for': 1, 'do': 1, 'switch': 1, 'try': 1, 'catch': 1, 'throw': 1,
        'with': 1, 'yield': 1, 'await': 1, 'import': 1, 'export': 1, 'debugger': 1, 'else': 1 };

    function tokenize(src) {
        var out = [], i = 0, n = src.length;
        while (i < n) {
            var c = src[i];
            if (/\s/.test(c)) { i++; continue; }
            if (c === '"' || c === "'") {
                var q = c, s = '', j = i + 1;
                for (; j < n && src[j] !== q; j++) {
                    if (src[j] === '\\' && j + 1 < n) {
                        /* every JS string escape. json_encode() writes \uXXXX for each non-ASCII
                           character and (JSON_HEX_*) for ' " < > & - handling only \n \t \r turned
                           O'Brien into Ou0027Brien in an edit form, and a save wrote it back. */
                        var e = src[++j], hex;
                        if (e === 'u' && src[j + 1] === '{') {
                            var close = src.indexOf('}', j + 2);
                            hex = close > j ? src.slice(j + 2, close) : '';
                            if (!/^[0-9a-fA-F]{1,6}$/.test(hex) || parseInt(hex, 16) > 0x10FFFF) { throw new Error('bad escape'); }
                            s += String.fromCodePoint(parseInt(hex, 16)); j = close;
                        } else if (e === 'u' || e === 'x') {
                            var len = e === 'u' ? 4 : 2;
                            hex = src.substr(j + 1, len);
                            if (hex.length !== len || !/^[0-9a-fA-F]+$/.test(hex)) { throw new Error('bad escape'); }
                            s += String.fromCharCode(parseInt(hex, 16)); j += len;
                        } else if (e === '\n') {
                            /* a line continuation adds nothing */
                        } else {
                            s += e === 'n' ? '\n' : e === 't' ? '\t' : e === 'r' ? '\r' : e === 'b' ? '\b'
                               : e === 'f' ? '\f' : e === 'v' ? '\v' : e === '0' ? '\0' : e;
                        }
                    } else { s += src[j]; }
                }
                if (j >= n) { throw new Error('unterminated string'); }
                out.push({ t: 'str', v: s }); i = j + 1; continue;
            }
            if (/[0-9]/.test(c) || (c === '.' && /[0-9]/.test(src[i + 1] || ''))) {
                /* no overlapping digit runs ([0-9]*\.?[0-9]+ backtracked): same tokens - 12, 1.5, .5, 1e3 */
                var m = /^(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:e[+-]?[0-9]+)?/i.exec(src.slice(i));
                out.push({ t: 'num', v: Number(m[0]) }); i += m[0].length; continue;
            }
            if (/[A-Za-z_$]/.test(c)) {
                var w = /^[A-Za-z_$][\w$]*/.exec(src.slice(i))[0];
                out.push({ t: 'id', v: w }); i += w.length; continue;
            }
            var p = null;
            for (var k = 0; k < PUNCT.length; k++) { if (src.substr(i, PUNCT[k].length) === PUNCT[k]) { p = PUNCT[k]; break; } }
            if (!p) { throw new Error('unexpected character ' + JSON.stringify(c)); }
            out.push({ t: 'p', v: p }); i += p.length;
        }
        return out;
    }

    function parse(src) {
        var toks = tokenize(src), pos = 0;
        function peek(v) { var t = toks[pos]; return t && (v === undefined || t.v === v) ? t : null; }
        function eat(v) { var t = toks[pos]; if (!t || (v !== undefined && t.v !== v)) { throw new Error('expected ' + (v || 'token') + (t ? ' at ' + JSON.stringify(t.v) : ' at end')); } pos++; return t; }

        /* a statement must end at ';', at '}' or at the end - "a b" is not JavaScript */
        function endOfStatement() {
            if (pos >= toks.length || peek(';') || peek('}')) { return; }
            throw new Error('expected ; before ' + JSON.stringify(toks[pos].v));
        }
        function program() {
            var body = [];
            while (pos < toks.length) {
                if (peek(';')) { pos++; continue; }
                var s = statement();
                body.push(s);
                if (s.type !== 'if') { endOfStatement(); }
            }
            return { type: 'prog', body: body };
        }
        function block() {
            if (peek('{')) {
                eat('{'); var b = [];
                while (!peek('}')) {
                    if (peek(';')) { pos++; continue; }
                    var s = statement(); b.push(s);
                    if (s.type !== 'if') { endOfStatement(); }
                }
                eat('}'); return { type: 'block', body: b };
            }
            return statement();
        }
        function statement() {
            var t = peek();
            if (t.t === 'id' && t.v === 'return') { pos++; var arg = (pos < toks.length && !peek(';') && !peek('}')) ? expr() : null; return { type: 'return', arg: arg }; }
            if (t.t === 'id' && t.v === 'if') {
                eat('if'); eat('('); var test = expr(); eat(')');
                var cons = block(), alt = null;
                /* `if (a) b(); else c()` - the ';' closes the branch, not the if */
                if (peek(';') && toks[pos + 1] && toks[pos + 1].v === 'else') { pos++; }
                if (peek('else')) { eat('else'); alt = block(); }
                return { type: 'if', test: test, cons: cons, alt: alt };
            }
            var e = expr();
            if (peek('=')) { eat('='); return { type: 'assign', target: e, value: expr() }; }
            return { type: 'expr', expr: e };
        }
        function expr() { return ternary(); }
        function ternary() {
            var t = or();
            if (peek('?')) { eat('?'); var a = expr(); eat(':'); var b = expr(); return { type: 'cond', test: t, a: a, b: b }; }
            return t;
        }
        function or() { var l = and(); while (peek('||')) { eat('||'); l = { type: 'or', l: l, r: and() }; } return l; }
        function and() { var l = cmp(); while (peek('&&')) { eat('&&'); l = { type: 'and', l: l, r: cmp() }; } return l; }
        function cmp() {
            var l = add();
            var t = peek();
            if (t && t.t === 'p' && ['===', '!==', '==', '!=', '<', '>'].indexOf(t.v) >= 0) { pos++; return { type: 'cmp', op: t.v, l: l, r: add() }; }
            return l;
        }
        function add() {
            var l = unary();
            while (peek('+') || peek('-')) { var op = eat().v; l = { type: 'bin', op: op, l: l, r: unary() }; }
            return l;
        }
        function unary() {
            if (peek('!')) { eat('!'); return { type: 'not', arg: unary() }; }
            if (peek('-')) { eat('-'); return { type: 'neg', arg: unary() }; }
            if (peek('typeof')) { eat('typeof'); return { type: 'typeof', arg: unary() }; }
            return postfix();
        }
        function postfix() {
            var e = primary();
            for (;;) {
                if (peek('.')) { eat('.'); e = { type: 'member', obj: e, prop: eat().v }; }
                else if (peek('[')) { eat('['); var k = expr(); eat(']'); e = { type: 'index', obj: e, key: k }; }
                else if (peek('(')) {
                    eat('('); var args = [];
                    while (!peek(')')) { args.push(expr()); if (!peek(')')) { eat(','); } }
                    eat(')'); e = { type: 'call', callee: e, args: args };
                } else { break; }
            }
            return e;
        }
        function primary() {
            var t = eat();
            if (t.t === 'str') { return { type: 'lit', v: t.v }; }
            if (t.t === 'num') { return { type: 'lit', v: t.v }; }
            if (t.t === 'id') {
                if (t.v === 'true') { return { type: 'lit', v: true }; }
                if (t.v === 'false') { return { type: 'lit', v: false }; }
                if (t.v === 'null') { return { type: 'lit', v: null }; }
                if (t.v === 'undefined') { return { type: 'lit', v: undefined }; }
                if (RESERVED[t.v]) { throw new Error('unsupported: ' + t.v); }
                return { type: 'name', v: t.v };
            }
            if (t.v === '(') { var e = expr(); eat(')'); return e; }
            if (t.v === '[') {
                var items = [];
                while (!peek(']')) { items.push(expr()); if (!peek(']')) { eat(','); } }
                eat(']'); return { type: 'array', items: items };
            }
            if (t.v === '{') {
                var props = [];
                while (!peek('}')) {
                    var key = eat(); if (key.t !== 'id' && key.t !== 'str') { throw new Error('object key'); }
                    eat(':'); props.push([key.v, expr()]);
                    if (!peek('}')) { eat(','); }
                }
                eat('}'); return { type: 'object', props: props };
            }
            throw new Error('unexpected ' + JSON.stringify(t.v));
        }
        return program();
    }

    /* ------------------------------------------------------------------ what may be touched */

    /* Globals that existed before any page script ran are the browser's, and are refused by name.
       Captured here because this file is the first script in <head>. */
    var BUILTIN = Object.create(null);
    if (isBrowser) { Object.getOwnPropertyNames(window).forEach(function (k) { BUILTIN[k] = true; }); }

    /* The small part of the browser a handler legitimately reaches. */
    var ALLOWED_GLOBALS = { confirm: 1, alert: 1, prompt: 1, document: 1, window: 1, location: 1, history: 1, console: 1, parseInt: 1, parseFloat: 1, Number: 1, String: 1, Math: 1 };

    /* Never readable or callable through a handler, on anything. */
    var FORBIDDEN_PROPS = { innerHTML: 1, outerHTML: 1, insertAdjacentHTML: 1, write: 1, writeln: 1, eval: 1, Function: 1,
        constructor: 1, __proto__: 1, prototype: 1, setTimeout: 1, setInterval: 1, fetch: 1, open: 1, cookie: 1,
        createElement: 1, appendChild: 1, insertBefore: 1, replaceWith: 1, srcdoc: 1, execCommand: 1,
        /* location.assign('javascript:...') would be a navigation the origin check never sees;
           call/apply/bind add nothing a handler needs and are the usual way to re-target a function */
        assign: 1, replace: 1, call: 1, apply: 1, bind: 1, defaultView: 1, ownerDocument: 1 };

    /* Element properties a handler may ASSIGN. Everything else is read-only here. */
    var ASSIGNABLE = { value: 1, checked: 1, disabled: 1, hidden: 1, selectedIndex: 1, textContent: 1, innerText: 1,
        className: 1, title: 1, open: 1, scrollTop: 1, scrollLeft: 1 };

    function isStyle(obj) { return isBrowser && obj instanceof CSSStyleDeclaration; }

    function resolveName(name, scope) {
        if (name === 'this') { return scope.self; }
        if (name === 'event') { return scope.event; }
        if (ALLOWED_GLOBALS[name]) { return window[name]; }
        if (BUILTIN[name]) { throw new Error('refused: ' + name + ' is a browser global'); }
        if (!(name in window)) { throw new Error('unknown name: ' + name + ' (page functions must be declared with function/var or assigned to window)'); }
        return window[name];
    }

    function getProp(obj, prop) {
        if (FORBIDDEN_PROPS[prop]) { throw new Error('refused property: ' + prop); }
        if (obj == null) { throw new Error('cannot read ' + prop + ' of ' + obj); }
        if (isBrowser && obj === window && BUILTIN[prop] && !ALLOWED_GLOBALS[prop] && prop !== 'print' && prop !== 'scrollTo') {
            throw new Error('refused: window.' + prop);
        }
        return obj[prop];
    }

    /* ------------------------------------------------------------------ evaluation */

    function ev(node, scope) {
        switch (node.type) {
            case 'lit': return node.v;
            case 'name': return resolveName(node.v, scope);
            case 'member': return getProp(ev(node.obj, scope), node.prop);
            case 'index': return getProp(ev(node.obj, scope), String(ev(node.key, scope)));
            case 'array': return node.items.map(function (x) { return ev(x, scope); });
            case 'object': { var o = {}; node.props.forEach(function (p) { o[p[0]] = ev(p[1], scope); }); return o; }
            case 'not': return !ev(node.arg, scope);
            case 'neg': return -ev(node.arg, scope);
            case 'typeof': {
                if (node.arg.type === 'name' && node.arg.v !== 'this' && node.arg.v !== 'event' && !(node.arg.v in window)) { return 'undefined'; }
                return typeof ev(node.arg, scope);
            }
            case 'and': return ev(node.l, scope) && ev(node.r, scope);
            case 'or': return ev(node.l, scope) || ev(node.r, scope);
            case 'cond': return ev(node.test, scope) ? ev(node.a, scope) : ev(node.b, scope);
            case 'bin': { var a = ev(node.l, scope), b = ev(node.r, scope); return node.op === '+' ? a + b : a - b; }
            case 'cmp': {
                var l = ev(node.l, scope), r = ev(node.r, scope);
                switch (node.op) {
                    case '===': return l === r; case '!==': return l !== r;
                    case '==': return l == r;   case '!=': return l != r;
                    case '<': return l < r;     case '>': return l > r;
                }
                return false;
            }
            case 'call': {
                var fn, self;
                if (node.callee.type === 'member' || node.callee.type === 'index') {
                    self = ev(node.callee.obj, scope);
                    var prop = node.callee.type === 'member' ? node.callee.prop : String(ev(node.callee.key, scope));
                    fn = getProp(self, prop);
                    if (self === scope.event && prop === 'stopPropagation') { scope.stop = true; return undefined; }
                    /* stopImmediatePropagation: stop NOW - the target's later listeners and every ancestor's
                       handler, exactly as from an inline handler (which was registered first) */
                    if (self === scope.event && prop === 'stopImmediatePropagation') { scope.stop = 'immediate'; self.stopImmediatePropagation(); return undefined; }
                } else {
                    fn = ev(node.callee, scope); self = scope.self;
                }
                if (typeof fn !== 'function') { throw new Error('not a function'); }
                if (fn === window.eval || fn === Function || fn === window.setTimeout || fn === window.setInterval) { throw new Error('refused call'); }   // eslint-disable-line no-eval -- a comparison, to REFUSE eval; never a call
                var args = node.args.map(function (x) { return ev(x, scope); });
                return fn.apply(self, args);
            }
        }
        throw new Error('cannot evaluate ' + node.type);
    }

    function assign(target, value, scope) {
        if (target.type === 'member') {
            var obj = ev(target.obj, scope), prop = target.prop;
            if (FORBIDDEN_PROPS[prop]) { throw new Error('refused assignment: ' + prop); }
            if (isStyle(obj)) { obj[prop] = value; return; }                       /* CSSOM: allowed */
            if (obj === window.location || (isBrowser && obj === window && prop === 'location')) {
                return navigate(String(value));
            }
            if (isBrowser && obj instanceof Element && ASSIGNABLE[prop]) { obj[prop] = value; return; }
            if (isBrowser && obj === window.location && prop === 'href') { return navigate(String(value)); }
            throw new Error('refused assignment: ' + prop);
        }
        if (target.type === 'name' && target.v === 'location') { return navigate(String(value)); }
        throw new Error('refused assignment');
    }

    /* Navigation from a handler stays on this site. */
    function navigate(url) {
        var u = new URL(url, window.location.href);
        if (u.origin !== window.location.origin) { throw new Error('refused off-site navigation'); }
        window.location.href = u.href;
    }

    function run(prog, scope) {
        var result;
        function exec(stmts) {
            for (var i = 0; i < stmts.length; i++) {
                var s = stmts[i];
                if (s.type === 'return') { result = s.arg ? ev(s.arg, scope) : undefined; return true; }
                if (s.type === 'if') {
                    var branch = ev(s.test, scope) ? s.cons : s.alt;
                    if (branch && exec(branch.type === 'block' ? branch.body : [branch])) { return true; }
                    continue;
                }
                if (s.type === 'assign') {
                    /* location.href = ... and window.location.href = ... */
                    if (s.target.type === 'member' && s.target.prop === 'href') {
                        var base = ev(s.target.obj, scope);
                        if (base === window.location) { navigate(String(ev(s.value, scope))); continue; }
                    }
                    assign(s.target, ev(s.value, scope), scope);
                    continue;
                }
                ev(s.expr, scope);
            }
            return false;
        }
        exec(prog.body);
        return result;
    }

    var cache = Object.create(null);
    function compile(src) {
        if (!(src in cache)) { cache[src] = parse(src); }
        return cache[src];
    }

    /* ------------------------------------------------------------------ browser wiring */

    /* Once per page. nav.php's fallback shell loads this too, for pages that print their own head;
       a second copy would register a second dispatcher and run every handler twice. */
    if (isBrowser && window.WCC && window.WCC.__cspRuntime) { isBrowser = false; }
    if (isBrowser) {
        var me = document.currentScript;
        var NONCE = (me && (me.nonce || me.getAttribute('nonce'))) || '';
        var WCC = window.WCC = window.WCC || {};
        WCC.cn = NONCE;
        WCC.__cspRuntime = true;

        var trusted = function (el) { return NONCE !== '' && el.getAttribute('data-cn') === NONCE; };

        /* FRAGMENTS. Markup this page fetches and inserts (user details, comments, audit lines) is
           written by a different response, which would mint its own nonce - and every handler and
           style in it would then be ignored, silently. So this page's own same-origin requests carry
           its nonce as X-WCC-CN, and inc/csp.php adopts it for that response. A custom header cannot
           be sent by a navigation, a form or another site without a CORS grant, and no WCC endpoint
           grants this one. */
        var sameOrigin = function (u) {
            try { return new URL(u, location.href).origin === location.origin; } catch (err) { return false; }
        };
        if (NONCE !== '' && window.fetch) {
            var nativeFetch = window.fetch;
            window.fetch = function (input, init) {
                var url = (input && typeof input === 'object' && 'url' in input) ? input.url : String(input);
                if (!sameOrigin(url)) { return nativeFetch.apply(this, arguments); }
                var opts = {};
                for (var k in (init || {})) { opts[k] = init[k]; }
                var headers = new Headers(opts.headers || (typeof Request !== 'undefined' && input instanceof Request ? input.headers : undefined));
                if (!headers.has('X-WCC-CN')) { headers.set('X-WCC-CN', NONCE); }
                opts.headers = headers;
                return nativeFetch.call(this, input, opts);
            };
        }
        /* A fragment's own <script> never runs: innerHTML inserts scripts inert. The About modal's
           whole support section was dead that way. This re-creates the ones that carry THIS page's
           nonce (which a fragment only has because the request above sent it) - never any other. */
        WCC.runFragmentScripts = function (rootEl) {
            if (!rootEl || NONCE === '') { return 0; }
            var list = rootEl.querySelectorAll('script:not([src])'), ran = 0;
            for (var i = 0; i < list.length; i++) {
                var old = list[i];
                if ((old.nonce || old.getAttribute('nonce')) !== NONCE) {
                    console.error('[wcc-csp] fragment script without this page\'s nonce not run', old);
                    continue;
                }
                var s = document.createElement('script');
                s.nonce = NONCE;
                s.textContent = old.textContent;
                old.parentNode.replaceChild(s, old);
                ran++;
            }
            return ran;
        };
        if (NONCE !== '' && window.XMLHttpRequest) {
            var xp = XMLHttpRequest.prototype, nativeOpen = xp.open, nativeSend = xp.send;
            xp.open = function (method, url) {
                this.__wccSame = sameOrigin(url);
                return nativeOpen.apply(this, arguments);
            };
            xp.send = function () {
                if (this.__wccSame && this.readyState === 1) {
                    try { this.setRequestHeader('X-WCC-CN', NONCE); } catch (err) { /* already sent */ }
                }
                return nativeSend.apply(this, arguments);
            };
        }

        /* While the strict policy is report-only, the development collector (data-collect) gets
           this page's violations - de-duplicated here and sent as ONE beacon when the page is
           left, instead of the browser's one-POST-per-violation (723 for a single page before the
           conversion). Clicks and opened modals are covered, because it runs for the whole visit. */
        var collectTo = me && me.getAttribute('data-collect');
        if (collectTo) {
            var seen = Object.create(null), batch = [];
            document.addEventListener('securitypolicyviolation', function (e) {
                var item = {
                    directive: e.effectiveDirective || e.violatedDirective || '',
                    blocked: String(e.blockedURI || 'inline').slice(0, 200),
                    source: String(e.sourceFile || '').replace(location.origin, '').slice(0, 200),
                    line: e.lineNumber || 0,
                    sample: String(e.sample || '').slice(0, 80)
                };
                var key = item.directive + '|' + item.blocked + '|' + item.source + '|' + item.line + '|' + item.sample;
                if (seen[key]) { seen[key].count++; return; }
                item.count = 1;
                seen[key] = item;
                if (batch.length < 2000) { batch.push(item); }
            }, true);
            var flush = function () {
                if (!batch.length) { return; }
                var body = JSON.stringify({ page: location.pathname + location.search, items: batch });
                batch = []; seen = Object.create(null);
                try { navigator.sendBeacon(collectTo, new Blob([body], { type: 'application/json' })); } catch (err) { /* nothing to do */ }
            };
            window.addEventListener('pagehide', flush);
            document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { flush(); } });
            WCC.flushCspReport = flush;
        }

        var hydrateOne = function (el) {
            if (el.nodeType !== 1 || !el.hasAttribute('data-css')) { return; }
            if (!trusted(el)) {
                if (!el.__wccWarned) { el.__wccWarned = true; console.error('[wcc-csp] data-css without this page\'s nonce ignored', el); }
                return;
            }
            el.style.cssText = el.getAttribute('data-css');
        };
        var hydrate = WCC.hydrateCss = function (rootEl) {
            if (!rootEl || rootEl.nodeType !== 1) { return; }
            hydrateOne(rootEl);
            var list = rootEl.querySelectorAll('[data-css]');
            for (var i = 0; i < list.length; i++) { hydrateOne(list[i]); }
        };

        new MutationObserver(function (records) {
            for (var i = 0; i < records.length; i++) {
                var r = records[i];
                if (r.type === 'attributes') { hydrateOne(r.target); continue; }
                for (var j = 0; j < r.addedNodes.length; j++) { hydrate(r.addedNodes[j]); }
            }
        }).observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-css'] });
        document.addEventListener('DOMContentLoaded', function () { hydrate(document.documentElement); });

        /* events: bubbling ones walk from the target up, as inline handlers did; the rest only on
           the target. Registered in the CAPTURE phase on window so a handler runs before the
           element's own listeners - where a parse-time inline handler used to run - and so a
           listener that stops propagation cannot hide it. */
        var BUBBLES = { click: 1, dblclick: 1, change: 1, input: 1, submit: 1, keyup: 1, keydown: 1, keypress: 1,
            mousedown: 1, mouseup: 1, mouseover: 1, mouseout: 1, contextmenu: 1, reset: 1, paste: 1, dragstart: 1,
            dragover: 1, drop: 1, dragend: 1, dragleave: 1, dragenter: 1, wheel: 1, touchstart: 1, touchend: 1 };
        var ONLY_TARGET = { focus: 1, blur: 1, load: 1, error: 1, mouseenter: 1, mouseleave: 1, scroll: 1, toggle: 1, invalid: 1 };

        var dispatch = function (e) {
            var attr = 'data-on-' + e.type;
            var start = e.target && e.target.nodeType === 1 ? e.target : (e.target && e.target.parentElement);
            if (!start || !start.closest) { return; }
            var chain = [];
            if (ONLY_TARGET[e.type]) { if (start.hasAttribute && start.hasAttribute(attr)) { chain.push(start); } }
            else { for (var el = start; el && el.nodeType === 1; el = el.parentElement) { if (el.hasAttribute(attr)) { chain.push(el); } } }
            var stopped = false;
            for (var i = 0; i < chain.length && !stopped; i++) {
                var node = chain[i];
                if (!trusted(node)) { console.error('[wcc-csp] ' + attr + ' without this page\'s nonce ignored', node); continue; }
                var src = node.getAttribute(attr);
                var scope = { self: node, event: e, stop: false };
                try {
                    var r = run(compile(src), scope);
                    if (r === false) { e.preventDefault(); }
                } catch (err) {
                    console.error('[wcc-csp] ' + attr + '="' + src + '": ' + (err && err.message ? err.message : err));
                }
                if (scope.stop === 'immediate') { stopped = true; }
                else if (scope.stop) {
                    stopped = true;
                    /* stop the event AFTER the target's own listeners have run, which is what
                       event.stopPropagation() in an inline handler used to do */
                    if (e.target && e.target.addEventListener) {
                        e.target.addEventListener(e.type, function (x) { x.stopPropagation(); }, { once: true });
                    }
                }
            }
        };
        Object.keys(BUBBLES).concat(Object.keys(ONLY_TARGET)).forEach(function (type) {
            window.addEventListener(type, dispatch, true);
        });

        WCC.run = function (src, self, event) { return run(compile(src), { self: self || null, event: event || null, stop: false }); };
    }

    /* node: the inventory validates every shipped handler with this very parser */
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { parse: parse, tokenize: tokenize };
    }
})(typeof window !== 'undefined' ? window : this);
