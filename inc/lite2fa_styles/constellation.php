<?php


require_once __DIR__ . '/../../inc/i18n.php';   /* __() / __e() below - loaded here, not assumed */
require_once __DIR__ . '/../../inc/csp.php';   /* WCC_CN - the nonce this file's markup carries */
/**
 * CONSTELLATION - a star chart, and your sequence drawn across it as a light path.
 *
 * The first attempt at this was scattered points joined by a nearest-neighbour web, and it read
 * as accidental: noise with no centre, no boundary and no rhythm. A constellation has to look
 * COMPOSED or it is just dots.
 *
 * So the chart has a frame. Two concentric rings with tick marks give it a centre and an edge;
 * the nine symbols sit on two shells - six outer, three inner - at even angles with a small
 * fixed offset each, which is regular enough to look drawn and irregular enough not to look
 * like a clock face. Every star is the same size, because they are all equally targets and a
 * larger one would be a hint.
 *
 * The web is gone. What connects the stars is the thing that should: the path you are entering,
 * drawn leg by leg as a beam with a spark running along each new segment, while the stars you
 * did not choose fall back so the path is the only thing lit.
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

/* Positions, in percent of the field. Computed rather than hand-typed so the two shells stay
   concentric, and offset per index so the result is a chart rather than a dial. */
$pc_points = [];
$pc_outer_jitter = [5, -6, 4, -3, 7, -5];
$pc_outer_radius = [0, 2, -2, 1, -1, 2];
for ($i = 0; $i < 6; $i++) {
    $a = deg2rad($i * 60 - 90 + $pc_outer_jitter[$i]);
    $r = 40 + $pc_outer_radius[$i];
    $pc_points[] = [50 + $r * cos($a), 50 + $r * sin($a)];
}
$pc_inner_jitter = [-8, 6, -4];
$pc_inner_radius = [1, -1, 0];
for ($i = 0; $i < 3; $i++) {
    $a = deg2rad($i * 120 - 30 + $pc_inner_jitter[$i]);
    $r = 19 + $pc_inner_radius[$i];
    $pc_points[] = [50 + $r * cos($a), 50 + $r * sin($a)];
}

/* Dust: fixed, so the sky is the same every time. mt_srand keeps it deterministic without
   hand-typing forty coordinates. */
mt_srand(20260923);
$pc_dust = [];
for ($i = 0; $i < 46; $i++) {
    $pc_dust[] = [mt_rand(2, 98), mt_rand(2, 98), mt_rand(6, 16) / 10, mt_rand(10, 40) / 100];
}
mt_srand();
?>
<style nonce="<?= WCC_CN ?>">
    .pc-wrap { position: relative; display: flex; flex-direction: column; align-items: center; }
    .alien-title {
        color: #38bdf8; letter-spacing: 4px; text-transform: uppercase; font-size: .9em;
        margin-bottom: 6px; text-shadow: 0 0 10px rgba(56,189,248,.5);
        transition: color .3s ease, text-shadow .3s ease;
    }

    .pc-chart {
        position: relative;
        width: min(480px, 88vw);
        aspect-ratio: 1 / 1;
        margin: 4px 0;
    }

    /* the nebula the chart sits in - gives the composition a centre */
    .pc-chart::before {
        content: ''; position: absolute; inset: -12%; border-radius: 50%;
        background: radial-gradient(circle at 50% 50%,
            rgba(56,189,248,.09) 0%, rgba(56,189,248,.035) 38%, transparent 68%);
        pointer-events: none;
    }

    .pc-dust { position: absolute; inset: 0; pointer-events: none; }
    .pc-dust i {
        position: absolute; border-radius: 50%; background: #cbd5e1;
        animation: pcDust 9s ease-in-out infinite;
    }
    @keyframes pcDust { 0%,100% { opacity: var(--o); } 50% { opacity: calc(var(--o) * 2.2); } }

    /* the frame: two rings and a tick ring, which is what makes it read as a chart */
    .pc-frame { position: absolute; inset: 0; pointer-events: none; }
    .pc-frame svg { width: 100%; height: 100%; overflow: visible; }
    .pc-ring-outer { fill: none; stroke: rgba(56,189,248,.16); stroke-width: .35; }
    .pc-ring-inner { fill: none; stroke: rgba(56,189,248,.10); stroke-width: .3; }
    .pc-ticks line  { stroke: rgba(56,189,248,.18); stroke-width: .4; }
    .pc-cross line  { stroke: rgba(56,189,248,.06); stroke-width: .3; }

    /* the path: a beam, not a hairline */
    .pc-beam {
        fill: none; stroke: #10b981; stroke-width: 1.1; stroke-linecap: round; stroke-linejoin: round;
        filter: drop-shadow(0 0 3px rgba(16,185,129,.95));
        vector-effect: non-scaling-stroke;
    }
    .pc-spark { fill: #eafff6; filter: drop-shadow(0 0 4px rgba(16,185,129,1)); opacity: 0; }

    .pc-star {
        position: absolute; width: 60px; height: 60px; margin: -30px 0 0 -30px;
        border-radius: 50%; background: #0f172a; border: 1px solid rgba(56,189,248,.3);
        cursor: pointer; display: flex; align-items: center; justify-content: center;
        box-shadow: inset 0 0 10px rgba(0,0,0,.5);
        transition: border-color .3s ease, box-shadow .3s ease, background .3s ease, opacity .4s ease;
        animation: pcTwinkle 7s ease-in-out infinite;
        animation-delay: calc(var(--i, 0) * -0.77s);
        z-index: 2;
    }
    /* light only - a target that drifts is a target you have to chase */
    @keyframes pcTwinkle {
        0%, 100% { border-color: rgba(56,189,248,.22); box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(56,189,248,0); }
        45%      { border-color: rgba(125,211,252,.55); box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 14px rgba(56,189,248,.3); }
    }
    .pc-star:hover { border-color: #7dd3fc; box-shadow: inset 0 0 10px rgba(0,0,0,.5), 0 0 22px rgba(56,189,248,.55); background: #101f36; }
    .pc-star.selected {
        animation: none; border-color: #10b981; background: #0c1f1a; opacity: 1 !important;
        box-shadow: inset 0 0 12px rgba(16,185,129,.28), 0 0 30px rgba(16,185,129,.8);
    }
    .pc-star.failed {
        animation: none; border-color: #ef4444 !important; opacity: 1 !important;
        box-shadow: inset 0 0 12px rgba(239,68,68,.25), 0 0 28px rgba(239,68,68,.85) !important;
    }
    /* once a path is being drawn, the rest of the sky recedes so the path is the subject */
    .pc-chart.drawing .pc-star:not(.selected) { opacity: .34; }

    .pc-dots { display: flex; gap: 15px; margin-top: 2px; }
    .dot { width: 9px; height: 9px; border-radius: 50%; background: rgba(56,189,248,.2); transition: all .3s; }
    .dot.filled { background: #10b981; box-shadow: 0 0 10px rgba(16,185,129,.8); }
    .dot.failed { background: #ef4444; box-shadow: 0 0 15px rgba(239,68,68,.8); }

    .forgot-link { margin-top: 20px; color: #64748b; font-size: .8em; cursor: pointer; transition: color .2s; }
    .forgot-link:hover { color: #cbd5e1; }

    .pc-wrap.done { transition: opacity .9s ease, transform .9s ease; opacity: 0; transform: scale(.9); }

    @media (prefers-reduced-motion: reduce) {
        .pc-star, .pc-dust i { animation: none !important; }
        .pc-wrap.done { transition: opacity .2s ease; transform: none; }
    }
</style>

<div class="pc-wrap" id="pcWrap">
    <div class="alien-title"><?= __e('inc.constellation.awaiting_authorization') ?></div>

    <div class="pc-chart" id="pcChart">
        <div class="pc-dust" aria-hidden="true">
            <?php foreach ($pc_dust as $d): ?>
                <i data-cn="<?= WCC_CN ?>" data-css="left: <?= $d[0] ?>%; top: <?= $d[1] ?>%; width: <?= $d[2] ?>px; height: <?= $d[2] ?>px; --o: <?= $d[3] ?>;"></i>
            <?php endforeach; ?>
        </div>

        <div class="pc-frame" aria-hidden="true">
            <svg viewBox="0 0 100 100" preserveAspectRatio="none">
                <circle class="pc-ring-outer" cx="50" cy="50" r="46"/>
                <circle class="pc-ring-inner" cx="50" cy="50" r="27"/>
                <g class="pc-cross">
                    <line x1="4" y1="50" x2="96" y2="50"/>
                    <line x1="50" y1="4" x2="50" y2="96"/>
                </g>
                <g class="pc-ticks">
                    <?php for ($t = 0; $t < 24; $t++):
                        $a = deg2rad($t * 15);
                        $x1 = 50 + 46 * cos($a); $y1 = 50 + 46 * sin($a);
                        $len = ($t % 6 === 0) ? 4.5 : 2.2;
                        $x2 = 50 + (46 - $len) * cos($a); $y2 = 50 + (46 - $len) * sin($a); ?>
                        <line x1="<?= round($x1, 2) ?>" y1="<?= round($y1, 2) ?>" x2="<?= round($x2, 2) ?>" y2="<?= round($y2, 2) ?>"/>
                    <?php endfor; ?>
                </g>
            </svg>
        </div>

        <svg class="pc-lines" viewBox="0 0 100 100" preserveAspectRatio="none"
             data-cn="<?= WCC_CN ?>" data-css="position:absolute; inset:0; width:100%; height:100%; overflow:visible; pointer-events:none; z-index:1;"
             aria-hidden="true">
            <polyline class="pc-beam" id="pcBeam" points=""></polyline>
            <circle class="pc-spark" id="pcSpark" r="1.1" cx="0" cy="0"></circle>
        </svg>

        <?php foreach ($display_set as $idx => $s):
            $p = $pc_points[$idx] ?? [50, 50]; ?>
            <button class="pc-star" data-cn="<?= WCC_CN ?>" data-css="--i: <?= (int)$idx ?>; left: <?= round((float)$p[0], 3) ?>%; top: <?= round((float)$p[1], 3) ?>%;"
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

    var chosen = [];

    function stars() { return Array.prototype.slice.call(document.querySelectorAll('.pc-star')); }
    function chart() { return document.getElementById('pcChart'); }
    function beam()  { return document.getElementById('pcBeam'); }
    function spark() { return document.getElementById('pcSpark'); }

    function pt(el) { return { x: parseFloat(el.style.left), y: parseFloat(el.style.top) }; }

    function drawBeam() {
        beam().setAttribute('points', chosen.map(function (el) {
            var c = pt(el); return c.x + ',' + c.y;
        }).join(' '));
    }

    /** A spark runs the leg that was just drawn, from the previous star to the new one. */
    function runSpark(from, to) {
        var s = spark();
        if (!s || WccPasscode.reduced()) { return; }
        s.getAnimations().forEach(function (a) { a.cancel(); });
        s.animate([
            { cx: from.x, cy: from.y, opacity: 0 },
            { opacity: 1, offset: .15 },
            { opacity: 1, offset: .8 },
            { cx: to.x, cy: to.y, opacity: 0 }
        ], { duration: 340, easing: 'cubic-bezier(.3,.7,.3,1)' });
    }

    return {
        nodes: stars,

        onSelect: function (ev) {
            var prev = chosen.length ? pt(chosen[chosen.length - 1]) : null;
            chosen.push(ev.el);
            chart().classList.add('drawing');
            drawBeam();
            if (prev) { runSpark(prev, pt(ev.el)); }

            if (WccPasscode.reduced() || chosen.length < 2) { return; }
            var b = beam();
            var len = b.getTotalLength ? b.getTotalLength() : 0;
            if (!len) { return; }
            b.animate([
                { strokeDasharray: len, strokeDashoffset: len * .34 },
                { strokeDasharray: len, strokeDashoffset: 0 }
            ], { duration: 320, easing: 'cubic-bezier(.3,.9,.3,1)' });
        },

        onDeselect: function (el) {
            chosen = chosen.filter(function (c) { return c !== el; });
            drawBeam();
            if (!chosen.length) { chart().classList.remove('drawing'); }
        },

        /* The path whips red and snaps, the sky is blown out, and the symbols come back on
           different stars - so a remembered SHAPE is no longer the same answer. */
        /* The path snaps, then the stars TRADE SEATS in full view - no fade to nothing, no
           empty sky. Each one flies an arc to its new position so the swap is followable. */
        onFail: function (ns) {
            var b = beam();
            var field = chart();

            /* the seats, which stay put - it is the symbols that move between them */
            var seats = ns.map(function (n) {
                return { left: n.style.left, top: n.style.top, i: n.style.getPropertyValue('--i') };
            });
            var shuffled = WccPasscode.reshuffle(seats);

            var takeSeats = function () {
                ns.forEach(function (n, k) {
                    n.style.left = shuffled[k].left;
                    n.style.top = shuffled[k].top;
                    n.style.setProperty('--i', shuffled[k].i);
                });
                chosen = [];
                drawBeam();
                field.classList.remove('drawing');
            };

            if (WccPasscode.reduced()) { takeSeats(); return Promise.resolve(); }

            var snap = b.animate([
                { stroke: '#10b981', strokeWidth: 1.1, opacity: 1 },
                { stroke: '#ef4444', strokeWidth: 2.6, opacity: 1, offset: .35 },
                { stroke: '#ef4444', strokeWidth: .4, opacity: 0 }
            ], { duration: 440, easing: 'cubic-bezier(.6,0,.9,.3)', fill: 'forwards' }).finished;

            return snap.then(function () {
                /* FIRST - where each star is before it moves */
                var firsts = new Map();
                ns.forEach(function (n) { firsts.set(n, n.getBoundingClientRect()); });
                ns.forEach(function (n) { n.style.animation = 'none'; n.style.transition = 'none'; });

                takeSeats();

                /* INVERT + PLAY - one arc each, always visible */
                var flights = ns.map(function (n, k) {
                    var last = n.getBoundingClientRect();
                    var first = firsts.get(n);
                    var dx = first.left - last.left;
                    var dy = first.top - last.top;

                    /* bow the path away from the centre, so nine flights do not cross in a knot */
                    var box = field.getBoundingClientRect();
                    var mx = (first.left + last.left) / 2 + n.offsetWidth / 2 - box.left - box.width / 2;
                    var my = (first.top + last.top) / 2 + n.offsetHeight / 2 - box.top - box.height / 2;
                    var mag = Math.hypot(mx, my) || 1;
                    var bow = 30 + Math.random() * 34;

                    return n.animate([
                        { transform: 'translate(' + dx + 'px,' + dy + 'px) scale(1)', offset: 0 },
                        { transform: 'translate(' + (dx / 2 + mx / mag * bow) + 'px,' + (dy / 2 + my / mag * bow) + 'px) scale(1.14)', offset: .46 },
                        { transform: 'translate(0,0) scale(1)', offset: 1 }
                    ], {
                        duration: 800,
                        delay: k * 36,
                        easing: 'cubic-bezier(.16,1.28,.3,1)',
                        fill: 'backwards'
                    }).finished;
                });

                return Promise.all(flights);
            }).then(function () {
                ns.forEach(function (n) {
                    n.getAnimations().forEach(function (a) { a.cancel(); });
                    n.style.transform = ''; n.style.transition = ''; n.style.animation = '';
                });
                b.getAnimations().forEach(function (a) { a.cancel(); });
                b.style.stroke = ''; b.style.strokeWidth = ''; b.style.opacity = '';
            });
        },


        /* The path holds and brightens, and the chart flares once behind it. */
        onSuccess: function (ns) {
            var wrap = document.getElementById('pcWrap');
            var b = beam();

            if (WccPasscode.reduced()) {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 250); });
            }

            var pulse = b.animate([
                { strokeWidth: 1.1, stroke: '#10b981', filter: 'drop-shadow(0 0 3px rgba(16,185,129,.95))' },
                { strokeWidth: 2.8, stroke: '#eafff6', filter: 'drop-shadow(0 0 10px rgba(16,185,129,1))', offset: .45 },
                { strokeWidth: 1.8, stroke: '#10b981', filter: 'drop-shadow(0 0 7px rgba(16,185,129,1))' }
            ], { duration: 560, easing: 'ease-out', fill: 'forwards' }).finished;

            var flare = ns.map(function (n, i) {
                return n.animate([
                    { boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 0 rgba(16,185,129,0)' },
                    { boxShadow: 'inset 0 0 12px rgba(16,185,129,.3), 0 0 30px rgba(16,185,129,.9)', offset: .5 },
                    { boxShadow: 'inset 0 0 10px rgba(0,0,0,.5), 0 0 6px rgba(16,185,129,.3)' }
                ], { duration: 440, delay: 150 + i * 24, easing: 'ease-out', fill: 'forwards' }).finished;
            });

            return Promise.all([pulse].concat(flare)).then(function () {
                wrap.classList.add('done');
                return new Promise(function (r) { setTimeout(r, 700); });
            });
        }
    };
})();
</script>
