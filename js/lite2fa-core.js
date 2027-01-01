/**
 * The visual passcode, minus the looks.
 *
 * Selecting symbols, tracking the sequence, posting it, and deciding what happens next is the
 * same job whichever way the challenge is drawn. It lives here once so that a new style is a
 * stylesheet and three callbacks rather than a third copy of the logic that decides whether
 * somebody gets into the plant.
 *
 * A style provides window.WccPasscodeStyle before this file runs, with whichever of these it
 * wants - every one is optional, and anything missing simply does not happen:
 *
 *   nodes()                 the selectable elements, in rail order (default: [data-icon])
 *   onSelect(el, index)     a symbol was chosen; index is 0, 1 or 2
 *   onDeselect(el)          a chosen symbol was un-chosen
 *   onFail(nodes)           the sequence was wrong. Return a Promise; the rail resets after it
 *   onSuccess(nodes)        the sequence was right. Return a Promise; the redirect follows it
 *   onReset(nodes)          put the style back to its resting state
 *
 * The contract every style must honour in its markup: each selectable element carries data-icon
 * and data-color, and calls WccPasscode.select(this). Three elements with class `dot` show
 * progress, and `.alien-title` is the status line.
 */
(function () {
    'use strict';

    var attempt = [];
    var busy = false;

    var style = window.WccPasscodeStyle || {};
    var endpoint = (window.WCC_PASSCODE_ENDPOINT || 'lite_2fa.php');
    var next = (window.WCC_PASSCODE_NEXT || '/hub.php');

    /**
     * A reshuffle in which EVERY symbol moves.
     *
     * The styles all used `sort(function () { return Math.random() - 0.5; })`, which is not a
     * shuffle - it is a comparator that lies to the sort algorithm, and with nine items it
     * leaves 2.33 of them in their exact original seat on average, against 1.00 for a uniform
     * shuffle. Two consequences, and the second is the one that matters:
     *
     *   - it looked like nothing happened, because a third of the symbols had not moved;
     *   - the reshuffle exists to defeat positional memory after a wrong guess, and a shuffle
     *     that routinely leaves symbols where they were does not defeat much.
     *
     * Sattolo's algorithm instead: the same loop as Fisher-Yates but drawing strictly BELOW the
     * cursor, which yields a uniformly random single cycle - so no element can land on itself,
     * and every symbol is guaranteed to change seat. Randomness comes from crypto where it is
     * available, because this is a security control and not a card trick.
     *
     * @param {number} n  how many seats
     * @returns {number[]} seat i receives the element that was at result[i]
     */
    function derange(n) {
        var idx = [];
        for (var i = 0; i < n; i++) { idx.push(i); }
        if (n < 2) { return idx; }

        for (var k = n - 1; k > 0; k--) {
            var j = randomBelow(k);          /* strictly < k - this is what forbids fixed points */
            var t = idx[k]; idx[k] = idx[j]; idx[j] = t;
        }
        return idx;
    }

    /** An integer in [0, bound), unbiased, from crypto when the browser offers it. */
    function randomBelow(bound) {
        if (bound <= 0) { return 0; }
        try {
            if (window.crypto && window.crypto.getRandomValues) {
                var limit = Math.floor(0x100000000 / bound) * bound;   /* reject above this */
                var a = new Uint32Array(1);
                do { window.crypto.getRandomValues(a); } while (a[0] >= limit);
                return a[0] % bound;
            }
        } catch (e) { /* fall through */ }
        return Math.floor(Math.random() * bound);
    }

    function reduced() {
        try {
            return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        } catch (e) { return false; }
    }

    function nodes() {
        if (typeof style.nodes === 'function') { return style.nodes(); }
        return Array.prototype.slice.call(document.querySelectorAll('[data-icon]'));
    }

    function title(text, color, glow) {
        var t = document.querySelector('.alien-title');
        if (!t) { return; }
        t.innerText = text;
        t.style.color = color;
        t.style.textShadow = '0 0 ' + (glow || 10) + 'px ' + color;
    }

    function dots() {
        return Array.prototype.slice.call(document.querySelectorAll('.dot'));
    }

    function paintDots() {
        dots().forEach(function (d, i) {
            d.classList.toggle('filled', i < attempt.length);
        });
    }

    /** A style's hook may return a promise, or nothing at all. Both are fine. */
    function hook(name, arg) {
        try {
            var r = typeof style[name] === 'function' ? style[name](arg) : null;
            return (r && typeof r.then === 'function') ? r : Promise.resolve();
        } catch (e) {
            /* A broken animation must never be the reason somebody cannot sign in. */
            console.error('[passcode] ' + name + ' failed', e);
            return Promise.resolve();
        }
    }

    /**
     * A hook, but it cannot hold the page forever.
     *
     * The success hooks resolve on Web Animations `.finished`, and an animation in a HIDDEN
     * document never advances - `document.timeline.currentTime` stays at 0 and every animation
     * sits at playState "running" indefinitely. So a user who answers correctly and then switches
     * tab before the flourish completes is left on the challenge screen, signed in, with nothing
     * happening. Observed exactly that way: AUTHORIZED on screen, 28 animations frozen, no
     * redirect.
     *
     * The animation is decoration; the redirect is the feature. Whichever finishes first wins.
     */
    function hookWithin(name, arg, ms) {
        return Promise.race([
            hook(name, arg),
            new Promise(function (resolve) { setTimeout(resolve, ms); })
        ]);
    }

    /**
     * The challenge is closed for a while. Say so, count it down, and open again by itself.
     *
     * A lockout that only changes two words of a heading, stops animating and keeps accepting
     * clicks is indistinguishable from a bug - which is exactly how it was read the day it was
     * written. The page is visibly inert here, and it tells you when it will not be.
     */
    function lockOut(message, seconds) {
        var wrap = document.querySelector('.pc-wrap');
        if (wrap) { wrap.classList.add('locked'); }
        busy = true;                                 /* clicks do nothing while it holds */

        var note = document.getElementById('pcLockNote');
        if (!note) {
            note = document.createElement('div');
            note.id = 'pcLockNote';
            note.className = 'pc-locknote';
            var t = document.querySelector('.alien-title');
            if (t && t.parentNode) { t.parentNode.insertBefore(note, t.nextSibling); }
        }

        var left = seconds;
        var paint = function () {
            if (left > 0) {
                var m = Math.floor(left / 60), s = left % 60;
                note.textContent = (message || 'Too many attempts.')
                    + '  ' + (m > 0 ? m + 'm ' : '') + s + 's';
            } else {
                note.textContent = '';
            }
        };
        paint();

        if (left <= 0) {
            /* the server gave no window - let them try again rather than stranding them */
            if (wrap) { wrap.classList.remove('locked'); }
            reset();
            return;
        }

        var tick = setInterval(function () {
            left--;
            paint();
            if (left <= 0) {
                clearInterval(tick);
                if (wrap) { wrap.classList.remove('locked'); }
                if (note) { note.remove(); }
                reset();
            }
        }, 1000);
    }

    function reset() {
        attempt = [];
        busy = false;
        dots().forEach(function (d) { d.classList.remove('filled', 'failed'); });
        nodes().forEach(function (n) { n.classList.remove('selected', 'failed'); });
        title('AWAITING AUTHORIZATION', '#38bdf8', 10);
        return hook('onReset', nodes());
    }

    /**
     * One tap per symbol: the cell already wears the colour it was enrolled in.
     *
     * A passcode is a symbol, a colour and a position - three things the server compares - but the
     * user RECOGNISES the colour rather than supplying it. An intermediate version made them pick
     * the colour from a swatch row after each tap, on the reasoning that a displayed colour
     * carries no information. It was the wrong trade: it turned recognition into recall, doubled
     * the gesture, and asked somebody to click a green arrow when they had enrolled a red one.
     *
     * The colour still costs an attacker the full 8^3, because what the server stores is the pair
     * triple and nothing outside this session reveals which colours were chosen.
     */
    function select(el) {
        if (busy || !el) { return; }

        var icon = el.dataset.icon;
        var color = el.dataset.color;

        var at = -1;
        for (var i = 0; i < attempt.length; i++) {
            if (attempt[i].icon === icon) { at = i; break; }
        }
        if (at !== -1) {
            attempt.splice(at, 1);
            el.classList.remove('selected');
            paintDots();
            hook('onDeselect', el);
            return;
        }

        if (attempt.length >= 3) { return; }

        attempt.push({ icon: icon, color: color });
        el.classList.add('selected');
        paintDots();
        hook('onSelect', { el: el, index: attempt.length - 1 });

        if (attempt.length === 3) {
            busy = true;
            verify();
        }
    }

    function verify() {
        fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'attempt=' + encodeURIComponent(JSON.stringify(attempt))
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.status === 'success') {
                    title('AUTHORIZED', '#10b981', 15);
                    /* 2500 ms is well past every style's success animation (the longest is
                       about 1.2 s) and short enough that a frozen one is not a dead end. */
                    return hookWithin('onSuccess', nodes(), 2500).then(function () {
                        window.location.href = next;
                    });
                }

                title(data.status === 'throttled' ? 'LOCKED OUT' : 'DENIED', '#ef4444', 15);

                nodes().forEach(function (n) {
                    if (n.classList.contains('selected')) { n.classList.add('failed'); }
                });
                dots().forEach(function (d) {
                    if (d.classList.contains('filled')) { d.classList.add('failed'); }
                });

                /* Throttled is not a wrong answer. There is nothing to re-shuffle and re-arming
                   would invite attempts that cannot succeed - but SAYING NOTHING is how this
                   looked broken: the reshuffle simply did not happen and the page sat there.
                   So it says how long, counts down, and lets itself back in. */
                if (data.status === 'throttled') {
                    lockOut(data.message, parseInt(data.retry_after, 10) || 0);
                    return;
                }

                return hookWithin('onFail', nodes(), 3000).then(reset);   /* same reason */
            })
            .catch(function (e) {
                console.error('[passcode]', e);
                title('CONNECTION LOST', '#f59e0b', 15);
                setTimeout(reset, 1200);
            });
    }

    window.WccPasscode = {
        select: select,
        reset: reset,
        reduced: reduced,
        nodes: nodes,
        sequence: function () { return attempt.slice(); },
        /** Re-seat a list so that nothing keeps its place. Every style uses this. */
        reshuffle: function (arr) {
            var order = derange(arr.length);
            return order.map(function (from) { return arr[from]; });
        }
    };

    /* Styles that need to lay themselves out do it once the DOM is up. */
    document.addEventListener('DOMContentLoaded', function () { hook('onReady', nodes()); });
})();
