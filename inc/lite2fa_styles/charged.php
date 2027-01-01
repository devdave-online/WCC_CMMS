<?php


require_once __DIR__ . '/../../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * CHARGED RAIL - nine nodes on a line that is dead still until you touch it.
 *
 * The argument for this one: these nodes are targets you must hit in order, under a ten-attempt
 * limit. Anything that translates them makes the rail feel unstable and the aiming harder, so
 * the idle state moves nothing at all - the nodes breathe in LIGHT, out of phase with each
 * other, and hold their positions absolutely.
 *
 * Which leaves the motion budget for the things that actually happen. Choosing a symbol sends a
 * discharge racing out along the rail from the node you pressed. A wrong sequence throws every
 * node off the line and re-forms them in a new order. And the rail only sweeps end to end once:
 * at the moment you are let in.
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
        color: #38bdf8; letter-spacing: 4px; text-transform: uppercase; font-size: 0.9em;
        margin-bottom: 40px; text-shadow: 0 0 10px rgba(56, 189, 248, 0.5);
        transition: color .3s ease, text-shadow .3s ease;
    }

    .pc-rail {
        position: relative; display: flex; gap: 30px; align-items: center; justify-content: center;
        margin: 40px 0; transform: scale(1.1);
    }

    /* the conductor: dim, even, and completely still */
    .pc-rail::before {
        content: ''; position: absolute; top: 50%; left: -50px; right: -50px; height: 1px;
        margin-top: -0.5px;
        background: linear-gradient(90deg,
            rgba(56,189,248,0) 0%, rgba(56,189,248,.28) 10%,
            rgba(56,189,248,.28) 90%, rgba(56,189,248,0) 100%);
        box-shadow: 0 0 8px rgba(56,189,248,.25);
        z-index: 0;
    }

    /* the discharge: one element, re-fired from wherever the last node was pressed */
    .pc-arc {
        position: absolute; top: 50%; height: 1px; width: 0; margin-top: -0.5px;
        left: 50%; z-index: 0; opacity: 0; pointer-events: none;
        background: linear-gradient(90deg,
            rgba(125,211,252,0) 0%, rgba(224,242,254,1) 50%, rgba(125,211,252,0) 100%);
        box-shadow: 0 0 18px rgba(56,189,248,.95);
    }

    .pc-node {
        position: relative; z-index: 1; width: 60px; height: 60px; border-radius: 50%;
        background: #0f172a; border: 1px solid rgba(56,189,248,.3); cursor: pointer;
        display: flex; align-items: center; justify-content: center;
        box-shadow: inset 0 0 10px rgba(0,0,0,.5);
        /* colour and glow only - never position, never size */
        transition: border-color .25s ease, box-shadow .25s ease, background .25s ease;
        animation: pcBreathe 7s ease-in-out infinite;
        animation-delay: calc(var(--i, 0) * -0.78s);   /* out of phase, no travelling crest */
    }
    /* Light, not location: the hit area never moves. */
    @keyframes pcBreathe {
        0%, 100% { border-color: rgba(56,189,248,.24); box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(56,189,248,0); }
        50%      { border-color: rgba(56,189,248,.55); box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 12px rgba(56,189,248,.28); }
    }

    .pc-node:hover {
        border-color: #7dd3fc;
        box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 22px rgba(56,189,248,.55);
        background: #101f36;
    }
    .pc-node.selected {
        animation: none;
        border-color: #10b981;
        box-shadow: inset 0 0 12px rgba(16,185,129,.25), 0 0 26px rgba(16,185,129,.7);
        background: #0c1f1a;
    }
    .pc-node.failed {
        animation: none;
        border-color: #ef4444 !important;
        box-shadow: inset 0 0 12px rgba(239,68,68,.25), 0 0 26px rgba(239,68,68,.75) !important;
    }

    /* the ring a wrong answer throws off the rail */
    .pc-shock {
        position: absolute; top: 50%; left: 50%; width: 40px; height: 40px; margin: -20px 0 0 -20px;
        border-radius: 50%; border: 1px solid rgba(239,68,68,.9); opacity: 0;
        pointer-events: none; z-index: 0;
    }
    .pc-shock.fire { animation: pcShock 900ms cubic-bezier(.17,.89,.32,1) forwards; }
    @keyframes pcShock {
        0%   { opacity: .95; transform: scale(.2); border-width: 2px; box-shadow: 0 0 22px rgba(239,68,68,.75); }
        70%  { opacity: .30; }
        100% { opacity: 0;   transform: scale(14); border-width: .5px; box-shadow: 0 0 0 rgba(239,68,68,0); }
    }

    .pc-dots { margin-top: 50px; display: flex; gap: 15px; }
    .dot { width: 10px; height: 10px; border-radius: 50%; background: rgba(56,189,248,.2); transition: all .3s; }
    .dot.filled { background: #10b981; box-shadow: 0 0 10px rgba(16,185,129,.8); }
    .dot.failed { background: #ef4444; box-shadow: 0 0 15px rgba(239,68,68,.8); }

    .forgot-link { margin-top: 40px; color: #64748b; font-size: .8em; cursor: pointer; transition: color .2s; }
    .forgot-link:hover { color: #cbd5e1; }

    .pc-wrap.done { transition: opacity .9s ease, transform .9s ease; opacity: 0; transform: scale(.85) translateY(-40px); }

    @media (prefers-reduced-motion: reduce) {
        .pc-node, .pc-shock.fire { animation: none !important; }
        .pc-arc { display: none; }
        .pc-wrap.done { transition: opacity .2s ease; transform: none; }
    }
</style>

<div class="pc-wrap" id="pcWrap">
    <div class="alien-title"><?= __e('inc.charged.awaiting_authorization') ?></div>

    <div class="pc-rail" id="pcRail">
        <div class="pc-shock" id="pcShock" aria-hidden="true"></div>
        <div class="pc-arc" id="pcArc" aria-hidden="true"></div>
        <?php foreach ($display_set as $idx => $s): ?>
            <button class="pc-node" data-cn="<?= WCC_CN ?>" data-css="--i: <?= (int)$idx ?>;"
                    data-icon="<?= htmlspecialchars((string)$s['icon'], ENT_QUOTES, 'UTF-8') ?>"
                    data-color="<?= htmlspecialchars((string)$s['color'], ENT_QUOTES, 'UTF-8') ?>"
                    data-on-click="WccPasscode.select(this)">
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

    function rail()  { return document.getElementById('pcRail'); }
    function nodes() { return Array.prototype.slice.call(document.querySelectorAll('.pc-node')); }

    /** Energy races out from the node just pressed, toward both ends of the line. */
    function discharge(el, strength) {
        var arc = document.getElementById('pcArc');
        if (!arc || WccPasscode.reduced()) { return; }

        var r = rail().getBoundingClientRect();
        var b = el.getBoundingClientRect();
        var from = (b.left + b.width / 2) - r.left;

        arc.getAnimations().forEach(function (a) { a.cancel(); });
        arc.style.left = from + 'px';
        arc.style.width = '0px';

        var reach = Math.max(from, r.width - from) + 60;
        arc.animate([
            { width: '0px', marginLeft: '0px', opacity: 0.1 },
            { opacity: 0.35 + strength * 0.22, offset: 0.12 },
            { width: (reach * 2) + 'px', marginLeft: (-reach) + 'px', opacity: 0 }
        ], { duration: 520 + strength * 90, easing: 'cubic-bezier(.2,.75,.3,1)' });
    }

    return {
        nodes: nodes,

        onSelect: function (ev) { discharge(ev.el, ev.index); },

        /* The rail is thrown apart and re-formed in a new order. Out fast and accelerating,
           a beat of empty line, then back from where each node flew - overshooting and
           settling, filling from the edges inward. */
        /* A wrong sequence throws the rail apart and re-forms it in a new order - WITHOUT
           ever emptying it. Each symbol flies one continuous arc from its old seat to its new
           one, staggered so the rail ripples rather than jumping, and overshoots on landing. */
        onFail: function (ns) {
            var grid = rail();
            var shock = document.getElementById('pcShock');

            /* FIRST - where everything is now */
            var firsts = new Map();
            ns.forEach(function (n) { firsts.set(n, n.getBoundingClientRect()); });

            /* the breathing and the hover transition both fight a scripted transform */
            ns.forEach(function (n) { n.style.animation = 'none'; n.style.transition = 'none'; });

            /* LAST - reorder immediately; the animation carries them there */
            var shuffled = WccPasscode.reshuffle(ns);
            shuffled.forEach(function (n) { grid.appendChild(n); });

            if (WccPasscode.reduced()) {
                ns.forEach(function (n) { n.style.transition = ''; n.style.animation = ''; });
                return Promise.resolve();
            }

            if (shock) { shock.classList.remove('fire'); void shock.offsetWidth; shock.classList.add('fire'); }

            /* INVERT + PLAY - one flight each, never invisible */
            var flights = shuffled.map(function (n, k) {
                var last = n.getBoundingClientRect();
                var first = firsts.get(n);
                var dx = first.left - last.left;
                var dy = first.top - last.top;

                /* Thrown clear of the rail, not nudged along it. On a horizontal line an
                   adjacent swap is nearly invisible - David read the whole thing as "doesn't
                   trigger" - so every symbol leaves the line by at least its own height and
                   alternate ones go over the top of their neighbours. */
                var travel = Math.abs(dx);
                var up = (k % 2 === 0) ? -1 : 1;                 /* over and under, so paths cross */
                var lift = up * (96 + Math.min(150, travel * 0.42) + Math.random() * 34);
                var side = (dx === 0 ? (k % 2 ? 34 : -34) : (dx > 0 ? 30 : -30));

                return n.animate([
                    { transform: 'translate(' + dx + 'px, ' + dy + 'px) scale(1)', offset: 0 },
                    { transform: 'translate(' + (dx / 2 + side) + 'px, ' + (dy / 2 + lift) + 'px) scale(1.16)', offset: 0.46 },
                    { transform: 'translate(0px, 0px) scale(1)', offset: 1 }
                ], {
                    duration: 820,
                    delay: k * 38,
                    easing: 'cubic-bezier(.16,1.28,.3,1)',   /* overshoots, then settles */
                    fill: 'backwards'                        /* waits AT ITS OLD SEAT, not the new one */
                }).finished;
            });

            return Promise.all(flights).then(function () {
                ns.forEach(function (n) {
                    n.getAnimations().forEach(function (a) { a.cancel(); });
                    n.style.transition = ''; n.style.transform = ''; n.style.animation = '';
                });
                if (shock) { shock.classList.remove('fire'); }
            });
        },


        /* The one time the light travels the whole rail - and it means something. */
        onSuccess: function (ns) {
            var wrap = document.getElementById('pcWrap');
            if (WccPasscode.reduced()) {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 250); });
            }

            var fires = ns.map(function (n, i) {
                return n.animate([
                    { boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(16,185,129,0)', borderColor: 'rgba(56,189,248,.3)' },
                    { boxShadow: 'inset 0 0 12px rgba(16,185,129,.3), 0 0 30px rgba(16,185,129,.95)', borderColor: '#10b981', offset: 0.4 },
                    { boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 8px rgba(16,185,129,.35)', borderColor: 'rgba(16,185,129,.6)' }
                ], { duration: 420, delay: i * 28, easing: 'ease-out', fill: 'forwards' }).finished;
            });

            var arc = document.getElementById('pcArc');
            if (arc) {
                var w = document.getElementById('pcRail').getBoundingClientRect().width;
                arc.style.left = '0px';
                arc.animate([
                    { width: '0px', opacity: 0 },
                    { width: (w * 0.4) + 'px', opacity: 1, offset: 0.5 },
                    { width: (w + 120) + 'px', opacity: 0 }
                ], { duration: 560, easing: 'cubic-bezier(.3,.8,.2,1)' });
            }

            return Promise.all(fires).then(function () {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 700); });
            });
        }
    };
})();
</script>
