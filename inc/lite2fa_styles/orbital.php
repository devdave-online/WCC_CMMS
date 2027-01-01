<?php


require_once __DIR__ . '/../../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * ORBITAL - the symbols carried slowly around a ring, and never turned.
 *
 * Two things this style got wrong before, both reported by David on 2026-09-23:
 *
 *   "orbital after this weird re-load mangles the icons, they dont sit as they should, we need
 *    to make them easily identifyable for the user, so no icon rotation is allowed"
 *
 * It used to orbit by rotating a container and counter-rotating each symbol by the same amount
 * to keep it upright. That works right up until something interrupts one of the two animations -
 * and the failure animation interrupted both. The counter-rotation then restarted from its own
 * zero, out of phase with the ring, and every symbol sat at an angle. A symbol you cannot read
 * at a glance is not a symbol, it is a puzzle.
 *
 * So there is no rotation anywhere in this style now. The ring is a PATH, not a turntable: each
 * symbol's position is computed from its angle and written as a translate, one frame at a time.
 * Nothing can drift out of phase with anything, because nothing is rotating to begin with, and
 * an icon is always exactly the way up it was drawn.
 *
 * The ring also stops dead when the pointer enters it, so you are never aiming at a moving
 * target you did not choose to chase.
 *
 * Expects: $display_set (the nine), $wcc_login_next.
 */

/*
 * The rail comes from lite_2fa.php, which validates it before including any style. Declaring the
 * dependency here does two things: it tells PHPStan what $display_set is (all three styles were
 * level-3 failures without it, because the include chain is invisible to static analysis), and it
 * refuses rather than rendering a challenge nobody can answer - the exact failure mode that cost
 * David his own installation on 2026-09-22, when a truncated secret produced a rail of six.
 *
 * @var array<int,array{icon:string,color:string}> $display_set the nine-symbol rail
 */
if (!isset($display_set) || !is_array($display_set) || count($display_set) !== WCC_LITE2FA_RAIL) {
    throw new RuntimeException("passcode style included without a complete rail");
}
?>
<style nonce="<?= WCC_CN ?>">
    .pc-wrap { position: relative; display: flex; flex-direction: column; align-items: center; }
    .alien-title {
        color: #38bdf8; letter-spacing: 4px; text-transform: uppercase; font-size: .9em;
        margin-bottom: 8px; text-shadow: 0 0 10px rgba(56,189,248,.5);
        transition: color .3s ease, text-shadow .3s ease;
    }

    .pc-ring { position: relative; width: 400px; height: 400px; margin: 6px 0; }

    /* the track the symbols ride */
    .pc-track {
        position: absolute; inset: 44px; border-radius: 50%;
        border: 1px solid rgba(56,189,248,.16);
        box-shadow: 0 0 30px rgba(56,189,248,.07) inset;
    }
    /* a faint core, so the ring has a centre and the middle is not a hole */
    .pc-core {
        position: absolute; left: 50%; top: 50%; width: 130px; height: 130px;
        margin: -65px 0 0 -65px; border-radius: 50%; pointer-events: none;
        background: radial-gradient(circle, rgba(56,189,248,.075) 0%, transparent 70%);
    }

    .pc-node {
        position: absolute; left: 50%; top: 50%;
        width: 60px; height: 60px; margin: -30px 0 0 -30px;
        border-radius: 50%; background: #0f172a; border: 1px solid rgba(56,189,248,.3);
        cursor: pointer; display: flex; align-items: center; justify-content: center;
        box-shadow: inset 0 0 10px rgba(0,0,0,.5);
        transition: border-color .25s ease, box-shadow .25s ease, background .25s ease;
        /* position only - JS writes a translate each frame. No rotate, ever. */
        will-change: transform;
    }

    .pc-node:hover { border-color: #7dd3fc; box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 22px rgba(56,189,248,.55); background: #101f36; }
    /* Chosen: the same signal the other styles give, and nothing more. The symbol is never
       repeated anywhere on the page - see the note about the chamber this style used to have. */
    .pc-node.selected {
        border-color: #10b981; background: #0c1f1a;
        box-shadow: inset 0 0 12px rgba(16,185,129,.28), 0 0 28px rgba(16,185,129,.75);
    }
    .pc-node.failed {
        border-color: #ef4444 !important;
        box-shadow: inset 0 0 12px rgba(239,68,68,.25), 0 0 28px rgba(239,68,68,.85) !important;
    }

    .pc-dots { display: flex; gap: 15px; margin-top: 8px; }
    .dot { width: 9px; height: 9px; border-radius: 50%; background: rgba(56,189,248,.2); transition: all .3s; }
    .dot.filled { background: #10b981; box-shadow: 0 0 10px rgba(16,185,129,.8); }
    .dot.failed { background: #ef4444; box-shadow: 0 0 15px rgba(239,68,68,.8); }

    .forgot-link { margin-top: 22px; color: #64748b; font-size: .8em; cursor: pointer; transition: color .2s; }
    .forgot-link:hover { color: #cbd5e1; }

    .pc-wrap.done { transition: opacity .9s ease, transform .9s ease; opacity: 0; transform: scale(.85); }

    @media (prefers-reduced-motion: reduce) {
        .pc-wrap.done { transition: opacity .2s ease; transform: none; }
    }
</style>

<div class="pc-wrap" id="pcWrap">
    <div class="alien-title"><?= __e('inc.orbital.awaiting_authorization') ?></div>

    <div class="pc-ring" id="pcRing">
        <div class="pc-track"></div>
        <div class="pc-core" aria-hidden="true"></div>
        <?php foreach ($display_set as $idx => $s): ?>
            <button class="pc-node" data-slot="<?= (int)$idx ?>"
                    data-icon="<?= htmlspecialchars((string)$s['icon'], ENT_QUOTES, 'UTF-8') ?>"
                    data-color="<?= htmlspecialchars((string)$s['color'], ENT_QUOTES, 'UTF-8') ?>"
                    data-cn="<?= WCC_CN ?>" data-on-click="WccPasscode.select(this)">
                <?= wcc_icon($s['icon'], ['size' => 28, 'color' => $s['color']]) ?>
            </button>
        <?php endforeach; ?>
    </div>

    <div class="pc-dots">
        <div class="dot" id="dot-0"></div>
        <div class="dot" id="dot-1"></div>
        <div class="dot" id="dot-2"></div>
    </div>

    <a class="forgot-link" data-cn="<?= WCC_CN ?>" data-on-click="forgotVisualPasscode()"><?= __e('lite2fa.reset_pattern') ?></a>
</div>

<script nonce="<?= WCC_CN ?>">
window.WccPasscodeStyle = (function () {
    'use strict';

    var R = 156;                 /* orbit radius, px */
    var PERIOD = 72000;          /* one lap, ms - about five degrees a second */
    var drift = 0;               /* how far round the ring has carried, in turns */
    var running = true;          /* the rAF loop; suspended while a failure plays out */
    var lastT = null;
    var paused = false;          /* pointer is over the ring */

    function nodes() { return Array.prototype.slice.call(document.querySelectorAll('.pc-node')); }

    /** Where slot s sits, at the current drift. Position only - never an angle on the icon. */
    function place(slot, extraTurns) {
        var a = ((slot / 9) + drift + (extraTurns || 0)) * Math.PI * 2 - Math.PI / 2;
        return { x: Math.cos(a) * R, y: Math.sin(a) * R };
    }

    function paint() {
        nodes().forEach(function (n) {
            var p = place(parseInt(n.dataset.slot, 10), 0);
            n.style.transform = 'translate(' + p.x.toFixed(2) + 'px,' + p.y.toFixed(2) + 'px)';
        });
    }

    function frame(t) {
        if (lastT === null) { lastT = t; }
        var dt = t - lastT;
        lastT = t;
        if (running && !paused) {
            drift = (drift + dt / PERIOD) % 1;
            paint();
        }
        requestAnimationFrame(frame);
    }

    return {
        nodes: nodes,

        onReady: function () {
            paint();
            if (WccPasscode.reduced()) { return; }   /* placed, but never carried */

            var ring = document.getElementById('pcRing');
            ring.addEventListener('mouseenter', function () { paused = true; });
            ring.addEventListener('mouseleave', function () { paused = false; });
            requestAnimationFrame(frame);
        },

        onSelect: function (ev) {
            if (WccPasscode.reduced()) { return; }
            /* the feedback stays on the symbol, where it already is */
            ev.el.animate([
                { boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(16,185,129,0)' },
                { boxShadow: 'inset 0 0 14px rgba(16,185,129,.4), 0 0 40px rgba(16,185,129,1)', offset: .45 },
                { boxShadow: 'inset 0 0 12px rgba(16,185,129,.28), 0 0 28px rgba(16,185,129,.75)' }
            ], { duration: 420, easing: 'cubic-bezier(.2,1.3,.3,1)' });
        },

        /* A wrong sequence sends the ring round hard and re-seats the symbols - in ONE visible
           flight each, swung outward and back. Nothing fades out, nothing is replaced, and
           nothing turns: you can follow any symbol to the slot it ends up in. */
        onFail: function (ns) {
            var seats = ns.map(function (n) { return parseInt(n.dataset.slot, 10); });
            var shuffled = WccPasscode.reshuffle(seats);

            if (WccPasscode.reduced()) {
                ns.forEach(function (n, k) { n.dataset.slot = shuffled[k]; });
                paint();
                return Promise.resolve();
            }

            running = false;    /* the loop must not fight the flights */

            /* where each symbol is now, and where it is going - the ring also advances most of
               a turn during the flight, which is what makes it feel thrown rather than swapped */
            var SWING = 0.62;
            var flights = ns.map(function (n, k) {
                var from = place(seats[k], 0);
                var to = place(shuffled[k], SWING);

                /* Bow the path OUTSIDE the track, along the shorter way round.
                   Averaging the two angles directly is wrong at the wrap: a symbol going from
                   0.9 turns to 0.1 turns averages to 0.5 - the diametrically opposite side -
                   so it flew straight through the middle of the ring, passing within 19px of
                   the centre. Unwrapping the difference into (-0.5, 0.5] keeps the midpoint on
                   the short arc, where it belongs. */
                var a0 = seats[k] / 9;
                var a1 = shuffled[k] / 9 + SWING;
                var da = a1 - a0;
                da -= Math.round(da);                    /* shortest signed distance, in turns */
                var midA = (a0 + da / 2) * Math.PI * 2 - Math.PI / 2;
                var midR = R + 78 + Math.random() * 34;
                var mid = { x: Math.cos(midA) * midR, y: Math.sin(midA) * midR };

                return n.animate([
                    { transform: 'translate(' + from.x.toFixed(2) + 'px,' + from.y.toFixed(2) + 'px) scale(1)', offset: 0 },
                    { transform: 'translate(' + mid.x.toFixed(2) + 'px,' + mid.y.toFixed(2) + 'px) scale(1.14)', offset: .48 },
                    { transform: 'translate(' + to.x.toFixed(2) + 'px,' + to.y.toFixed(2) + 'px) scale(1)', offset: 1 }
                ], {
                    duration: 900,
                    delay: k * 34,
                    easing: 'cubic-bezier(.16,1.22,.3,1)',
                    /* BOTH, not backwards. `backwards` holds the start during the delay but
                       drops the end on finish - and the element then falls back to the inline
                       transform the paint loop last wrote, which is its OLD seat. Every symbol
                       snapped home and was then repainted into its new one: the second scramble
                       David saw. `both` holds the landing until paint() takes over below. */
                    fill: 'both'
                }).finished;
            });

            return Promise.all(flights).then(function () {
                /* hand the positions back to the loop, exactly where the flights left them.
                   Order matters: write the new inline transforms FIRST, then drop the
                   animations, so there is never a frame showing the old position. */
                drift = (drift + SWING) % 1;
                ns.forEach(function (n, k) { n.dataset.slot = shuffled[k]; });
                paint();
                ns.forEach(function (n) {
                    n.getAnimations().forEach(function (a) { a.cancel(); });
                });
                running = true;
            });
        },

        /* The ring fires in sequence and is drawn into the centre. */
        onSuccess: function (ns) {
            var wrap = document.getElementById('pcWrap');
            if (WccPasscode.reduced()) {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 250); });
            }

            running = false;

            var fire = ns.map(function (n, i) {
                return n.animate([
                    { borderColor: 'rgba(56,189,248,.3)', boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(16,185,129,0)' },
                    { borderColor: '#10b981', boxShadow: 'inset 0 0 12px rgba(16,185,129,.3), 0 0 34px rgba(16,185,129,.95)', offset: .45 },
                    { borderColor: 'rgba(16,185,129,.6)', boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 8px rgba(16,185,129,.35)' }
                ], { duration: 420, delay: i * 26, easing: 'ease-out', fill: 'forwards' }).finished;
            });

            return Promise.all(fire).then(function () {
                var pull = ns.map(function (n, k) {
                    var from = place(parseInt(n.dataset.slot, 10), 0);
                    return n.animate([
                        { transform: 'translate(' + from.x.toFixed(2) + 'px,' + from.y.toFixed(2) + 'px) scale(1)', opacity: 1 },
                        { transform: 'translate(0px,0px) scale(.2)', opacity: 0 }
                    ], { duration: 560, delay: k * 20, easing: 'cubic-bezier(.6,0,.3,1)', fill: 'forwards' }).finished;
                });
                return Promise.all(pull);
            }).then(function () {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 600); });
            });
        }
    };
})();
</script>
