package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.theme.localSubtitle
import com.example.wcc_companion_app.ui.theme.localTitle
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.R
import androidx.activity.compose.BackHandler
import androidx.compose.animation.animateColorAsState
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.animateDpAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Lock
import androidx.compose.material.icons.filled.SwapVert
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.CompositingStrategy
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.util.VelocityTracker
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.ui.modules.ModuleSwitchRules
import com.example.wcc_companion_app.ui.theme.WccModule
import kotlinx.coroutines.delay
import kotlin.math.abs
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.floor
import kotlin.math.hypot
import kotlin.math.roundToInt
import kotlin.math.sin
import kotlin.math.sqrt

/** Whether this account may open a module, as the server answered (see ModuleViewModel). */
enum class ModuleAccess { CHECKING, ALLOWED, DENIED, UNREACHABLE }

/** The switcher's numbers — the approved prototype's constants (Desktop\COMPAPP_MENU_PROP.html, `K`). */
object KnobSpec {
    const val HOLD_MS = HOLD_TO_TRIGGER_MS          // 3-2-1 on a main-menu icon
    const val FAST_HOLD_MS = 1_500                  // keep holding: the backwards favourite counter
    const val CHIP_HOLD_MS = 1_500                  // top-bar module chip hold
    const val IDLE_CLOSE_MS = 8_000L
    val SLOP = 8.dp
    val COMMIT = 56.dp
    const val ANGLE_STEP_DEG = 40f
    const val SPRING_K = 170f                       // critically damped snap, no bounce
    const val FRICTION = 4.2f                       // fling decay per second
    const val FLING_STOP = 1.1f                     // items/s handed over to the snap
}

/**
 * The switcher's shared state. The host keeps [fastTarget] current; the main menu's hold drives
 * [preview] during the favourite counter (the background fades toward it) and asks for the
 * switch through [fastSwitchRequests]; the open switcher reports the module on its beam.
 */
@Stable
class ModuleKnobState {
    var isOpen by mutableStateOf(false)
        private set
    var reason by mutableStateOf("")
        private set
    var fastTarget by mutableStateOf<WccModule?>(null)
    var preview by mutableStateOf<WccModule?>(null)
        private set
    var previewFraction by mutableFloatStateOf(0f)
        private set
    var beamModule by mutableStateOf<WccModule?>(null)
    var fastSwitchRequests by mutableIntStateOf(0)
        private set

    fun open(reason: String) {
        this.reason = reason
        clearPreview()
        isOpen = true
    }

    fun close() {
        isOpen = false
        beamModule = null
    }

    fun setPreview(module: WccModule?, fraction: Float) {
        preview = module
        previewFraction = fraction
    }

    fun clearPreview() = setPreview(null, 0f)

    fun requestFastSwitch() {
        fastSwitchRequests++
    }
}

private enum class SpinMode { REST, DRAG, FLING, SPRING }
private enum class Gesture { UNDECIDED, SPIN, SIDE, BULB, SCRUB }

/**
 * The module switcher — the approved prototype in the app's own language: module discs (the main
 * menu's disc rules) orbit a plain half-circle on one screen edge; the focused one sits level with
 * the circle, its name beside it. Swipe ↕ to browse (free spin, snaps, loops endlessly), swipe away
 * from the circle to enter, into it to close; a vertical swipe on the circle is the fast switch;
 * the TikTok-style dots can be scrubbed. Back or 8 s untouched closes it. No taps.
 */
@Composable
fun ModuleKnobOverlay(
    state: ModuleKnobState,
    current: WccModule,
    ring: List<WccModule>,
    favourites: List<WccModule>,
    access: Map<WccModule, ModuleAccess>,
    isDark: Boolean,
    bulbOnLeft: Boolean,
    onEnter: (WccModule) -> Unit,
    onFastSwitch: () -> Unit,
    onDismiss: () -> Unit,
) {
    val haptic = LocalHapticFeedback.current
    val context = LocalContext.current
    val density = LocalDensity.current
    val fg = MaterialTheme.colorScheme.onSurface
    val fg2 = MaterialTheme.colorScheme.onSurfaceVariant
    val discFill = if (isDark) Color(0xFF0E1421) else Color(0xFFECF1F7)
    val veil = if (isDark) Color(0xFF0A0F1A).copy(alpha = 0.78f) else Color(0xFFF1F5F9).copy(alpha = 0.80f)

    var pos by remember { mutableFloatStateOf(0f) }
    var vel by remember { mutableFloatStateOf(0f) }
    var target by remember { mutableIntStateOf(0) }
    var spin by remember { mutableStateOf(SpinMode.REST) }
    var push by remember { mutableFloatStateOf(0f) }            // side-swipe preview, px
    // CA-28: a plain timestamp, not State - writing State on every pointer event restarted the idle
    // effect (cancel + relaunch) 60-120 times a second while spinning
    val lastActivity = remember { longArrayOf(System.nanoTime()) }
    val currentOnDismiss by rememberUpdatedState(onDismiss)
    var message by remember { mutableStateOf<String?>(null) }
    var sideHint by remember { mutableStateOf(ModuleSwitchRules.Swipe.NONE) }
    val dotsBlink = remember { Animatable(1f) }

    BackHandler(onBack = onDismiss)
    // closes KnobSpec.IDLE_CLOSE_MS after the last touch, exactly as before - but the first-run pick waits for the person
    LaunchedEffect(Unit) {
        if (!ModuleSwitchRules.closesWhenIdle(state.reason)) return@LaunchedEffect
        while (true) {
            val idleMs = (System.nanoTime() - lastActivity[0]) / 1_000_000L
            if (idleMs >= KnobSpec.IDLE_CLOSE_MS) { currentOnDismiss(); break }
            delay(KnobSpec.IDLE_CLOSE_MS - idleMs)
        }
    }

    // physics: fling with friction, then a critically damped snap to the nearest module
    LaunchedEffect(Unit) {
        var last = withFrameNanos { it }
        while (true) {
            withFrameNanos { now ->
                val dt = ((now - last) / 1e9f).coerceAtMost(0.05f)
                last = now
                when (spin) {
                    SpinMode.FLING -> {
                        pos += vel * dt
                        vel *= exp(-KnobSpec.FRICTION * dt)
                        if (abs(vel) < KnobSpec.FLING_STOP) { spin = SpinMode.SPRING; target = pos.roundToInt() }
                    }
                    SpinMode.SPRING -> {
                        val k = KnobSpec.SPRING_K
                        val x = pos - target
                        vel += (-k * x - 2 * sqrt(k) * vel) * dt
                        pos += vel * dt
                        if (abs(x) < 0.001f && abs(vel) < 0.01f) { pos = target.toFloat(); vel = 0f; spin = SpinMode.REST }
                    }
                    else -> Unit
                }
            }
        }
    }

    // CA-28: derived - they change when the beam moves to another module, not every frame of a spin
    // (reading `pos` here recomposed and re-measured the whole switcher 60-120 times a second)
    val beam by remember { derivedStateOf { pos.roundToInt() } }
    val beamModule by remember(ring) { derivedStateOf { ModuleSwitchRules.beamModule(ring, pos) } }
    var lastBeam by remember { mutableIntStateOf(0) }
    LaunchedEffect(beam) {
        if (beam != lastBeam) {
            WccSounds.play(beamModule, WccSounds.Kind.TICK)
            WccHaptics.select(haptic, context)
            if (ModuleSwitchRules.wrapped(lastBeam, beam, ring.size)) {
                dotsBlink.snapTo(1f); dotsBlink.animateTo(0.25f, tween(160)); dotsBlink.animateTo(1f, tween(290))
            }
            lastBeam = beam
            message = null
        }
        state.beamModule = beamModule
    }
    LaunchedEffect(Unit) {
        WccSounds.play(current, WccSounds.Kind.OPEN)
        WccHaptics.navigate(haptic, context)
    }

    fun refuse(m: WccModule) {
        WccSounds.play(m, WccSounds.Kind.REJECT)
        WccHaptics.reject(haptic, context)
        message = ModuleText.s(R.string.mod_knob_no_access, m.localTitle)
    }

    BoxWithConstraints(modifier = Modifier.fillMaxSize().background(veil)) {
        val wPx = constraints.maxWidth.toFloat()
        val hPx = constraints.maxHeight.toFloat()
        val tablet = maxWidth >= 600.dp && maxHeight >= 600.dp || minOf(maxWidth, maxHeight) >= 600.dp
        val land = maxWidth > maxHeight
        var rDp = if (tablet) 255f else 176f
        var dDp = if (tablet) 330f else 232f
        val discDp = if (tablet) 80f else if (land) 52f else 64f
        if (land) {
            // short screen: smaller circle, but the orbit always clears it — circle radius + half a
            // focused disc + 12 dp (portrait meets this exactly: 116 + 48 + 12 = 176)
            dDp = minOf(dDp, maxHeight.value * 0.42f)
            rDp = maxOf(dDp / 2 + discDp * 0.75f + 12f, minOf(rDp, maxHeight.value / 2 - 72f))
        }
        val r = with(density) { rDp.dp.toPx() }
        val d = with(density) { dDp.dp.toPx() }
        val cx = if (bulbOnLeft) 0f else wPx
        val cy = hPx / 2f
        val stepPx = r * Math.toRadians(KnobSpec.ANGLE_STEP_DEG.toDouble()).toFloat()
        val slop = with(density) { KnobSpec.SLOP.toPx() }
        val commit = with(density) { KnobSpec.COMMIT.toPx() }
        val dotsY = with(density) { (maxHeight - if (land) 58.dp else 108.dp).toPx() }
        val segW = with(density) { 16.dp.toPx() }
        val segOn = with(density) { 36.dp.toPx() }
        val gap = with(density) { 6.dp.toPx() }
        val beamAccent by animateColorAsState(beamModule.accent(isDark), label = "knob_beam")

        // where each dot's centre sits (active segment wider), for scrubbing
        fun dotCentres(active: Int): List<Float> {
            val total = segOn + segW * (ring.size - 1) + gap * (ring.size - 1)
            var x = wPx / 2 - total / 2
            return ring.indices.map { i -> val w = if (i == active) segOn else segW; val c = x + w / 2; x += w + gap; c }
        }

        Box(
            modifier = Modifier
                .fillMaxSize()
                .pointerInput(bulbOnLeft, ring, r, d) {
                    awaitEachGesture {
                        val down = awaitFirstDown(requireUnconsumed = false)
                        down.consume()
                        lastActivity[0] = System.nanoTime()
                        val p0 = down.position
                        val onBulb = hypot(p0.x - cx, p0.y - cy) < d / 2
                        val onDots = abs(p0.y - dotsY) < with(density) { 26.dp.toPx() } &&
                            abs(p0.x - wPx / 2) < with(density) { 90.dp.toPx() }
                        var g = if (onDots) Gesture.SCRUB else Gesture.UNDECIDED
                        val vt = VelocityTracker()
                        vt.addPosition(down.uptimeMillis, p0)
                        var prevY = p0.y
                        var done = false
                        fun scrub(x: Float) {
                            val centres = dotCentres(ModuleSwitchRules.mod(pos.roundToInt(), ring.size))
                            val i = centres.indices.minByOrNull { abs(centres[it] - x) } ?: 0
                            target = ModuleSwitchRules.scrubTarget(pos, i, ring.size); spin = SpinMode.SPRING
                        }
                        if (g == Gesture.SCRUB) scrub(p0.x)
                        while (true) {
                            val ev = awaitPointerEvent()
                            val ch = ev.changes.firstOrNull { it.id == down.id } ?: break
                            ch.consume()
                            lastActivity[0] = System.nanoTime()
                            val dx = ch.position.x - p0.x
                            val dy = ch.position.y - p0.y
                            if (!ch.pressed) break
                            vt.addPosition(ch.uptimeMillis, ch.position)
                            if (g == Gesture.UNDECIDED && hypot(dx, dy) > slop) {
                                g = when {
                                    onBulb && ModuleSwitchRules.isVertical(dx, dy) -> Gesture.BULB
                                    ModuleSwitchRules.isVertical(dx, dy) -> Gesture.SPIN
                                    else -> Gesture.SIDE
                                }
                                if (g == Gesture.SPIN) spin = SpinMode.DRAG
                            }
                            when (g) {
                                Gesture.SCRUB -> scrub(ch.position.x)
                                Gesture.SPIN -> { pos -= (ch.position.y - prevY) / stepPx }
                                Gesture.BULB -> if (abs(dy) > commit && !done) { done = true; onFastSwitch() }
                                Gesture.SIDE -> {
                                    push = (if (bulbOnLeft) dx else -dx).coerceIn(-commit, commit)
                                    sideHint = ModuleSwitchRules.sideSwipe(dx, bulbOnLeft, commit)
                                }
                                else -> Unit
                            }
                            prevY = ch.position.y
                        }
                        when (g) {
                            Gesture.SPIN -> { vel = (-vt.calculateVelocity().y / stepPx).coerceIn(-14f, 14f); spin = SpinMode.FLING }
                            Gesture.SIDE -> {
                                push = 0f
                                when (sideHint) {
                                    ModuleSwitchRules.Swipe.ENTER -> {
                                        val m = ModuleSwitchRules.beamModule(ring, pos)
                                        if (access[m] == ModuleAccess.DENIED) refuse(m) else onEnter(m)
                                    }
                                    ModuleSwitchRules.Swipe.CLOSE -> { WccHaptics.select(haptic, context); onDismiss() }
                                    else -> Unit
                                }
                                sideHint = ModuleSwitchRules.Swipe.NONE
                            }
                            else -> Unit
                        }
                    }
                }
        ) {
            // the track
            Canvas(modifier = Modifier.fillMaxSize()) {
                drawArc(
                    color = fg.copy(alpha = 0.16f),
                    startAngle = if (bulbOnLeft) -90f else 90f, sweepAngle = 180f, useCenter = false,
                    topLeft = Offset(cx - r, cy - r), size = Size(2 * r, 2 * r),
                    style = Stroke(width = 1.5.dp.toPx())
                )
            }
            // the circle: the fast-switch pad
            val ft = state.fastTarget
            Box(
                modifier = Modifier
                    .layout { m, _ ->
                        val p = m.measure(Constraints.fixed(d.roundToInt(), d.roundToInt()))
                        layout(p.width, p.height) { p.place((cx - d / 2).roundToInt(), (cy - d / 2).roundToInt()) }
                    }
                    .background(discFill, CircleShape)
                    .border(BorderStroke(2.dp, beamAccent), CircleShape)
            ) {
                Column(
                    modifier = Modifier.layout { m, c ->
                        val p = m.measure(Constraints())
                        val x = (if (bulbOnLeft) 0.75f else 0.25f) * c.maxWidth - p.width / 2f
                        layout(c.maxWidth, c.maxHeight) { p.place(x.roundToInt(), (c.maxHeight - p.height) / 2) }
                    },
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(4.dp)
                ) {
                    // the smaller landscape circle leaves ~80 dp of visible half: one size down there
                    Icon(Icons.Default.SwapVert, contentDescription = null, tint = beamAccent, modifier = Modifier.size(if (land && !tablet) 24.dp else 30.dp))
                    Text(ModuleText.s(R.string.mod_knob_fast_switch), fontSize = if (land && !tablet) 11.sp else 13.sp, fontWeight = FontWeight.Black, color = fg)
                    Text(if (ft != null) "→ ${ft.code.uppercase()}" else "—", fontSize = 11.sp, color = fg2)
                }
            }
            // module discs on the orbit (endless: the nearest copies of the 4 modules)
            // CA-28: the spin position is read only in the layout / layer / draw lambdas below, so a
            // spin or fling moves and redraws the discs without recomposing the switcher every frame.
            // Same geometry as before: discAlpha / discScale by distance, angle step, the side push.
            /** Disc [kk]'s centre x, y and size in px for the CURRENT spin position. */
            fun discGeometry(kk: Int): FloatArray {
                val off = kk - pos
                val ad = abs(off)
                val ang = Math.toRadians((off * KnobSpec.ANGLE_STEP_DEG).toDouble())
                val px = cx + (if (bulbOnLeft) 1 else -1) * (cos(ang).toFloat() * r + if (ad < 0.5f) push * 0.6f else 0f)
                val py = cy + sin(ang).toFloat() * r
                val sizePx = with(density) { (discDp * ModuleSwitchRules.discScale(ad)).dp.toPx() }
                return floatArrayOf(px, py, sizePx)
            }
            fun discFocus(kk: Int): Float = (1f - abs(kk - pos)).coerceIn(0f, 1f)
            val base by remember { derivedStateOf { floor(pos).toInt() - 2 } }
            for (kk in base..base + 5) {
              androidx.compose.runtime.key(kk) {
                val m = ring[ModuleSwitchRules.mod(kk, ring.size)]
                val denied = access[m] == ModuleAccess.DENIED
                val accent = m.accent(isDark)
                // (a disc beyond alpha 0 used to be skipped; now its layer simply draws nothing)
                Box(
                    modifier = Modifier
                        .layout { mm, _ ->
                            val (px, py, sizePx) = discGeometry(kk)
                            val p = mm.measure(Constraints.fixed(sizePx.roundToInt(), sizePx.roundToInt()))
                            layout(p.width, p.height) { p.place((px - sizePx / 2).roundToInt(), (py - sizePx / 2).roundToInt()) }
                        }
                        .graphicsLayer { alpha = ModuleSwitchRules.discAlpha(abs(kk - pos)) }
                        // the disc + its ring, as .background(CircleShape) + .border(CircleShape) drew them
                        .drawBehind {
                            val bw = (1f + discFocus(kk)).dp.toPx()
                            val rad = size.minDimension / 2f
                            drawCircle(discFill, rad)
                            drawCircle(accent, rad - bw / 2f, style = Stroke(bw))
                        },
                    contentAlignment = Alignment.Center
                ) {
                    // fixed 42 dp, scaled to 32 + 10 f dp in the layer; the tint's 0.5 + 0.5 f alpha per draw
                    Icon(
                        if (denied) Icons.Default.Lock else m.icon,
                        contentDescription = m.localSubtitle,
                        tint = accent,
                        modifier = Modifier
                            .size(42.dp)
                            .graphicsLayer {
                                val f = discFocus(kk)
                                val s = (32f + 10f * f) / 42f
                                scaleX = s
                                scaleY = s
                                alpha = 0.5f + 0.5f * f
                                compositingStrategy = CompositingStrategy.ModulateAlpha
                            }
                    )
                }
                // the label shows near focus; this flips when crossing it, not every frame
                val showLabel by remember(kk) { derivedStateOf { abs(kk - pos) < 0.99f } }
                if (showLabel) {
                    val sub = buildList {
                        add(m.code.uppercase())
                        if (m == current) add(ModuleText.s(R.string.mod_knob_tag_current))
                        if (m in favourites) add(ModuleText.s(R.string.mod_knob_tag_favourite))
                        if (denied) add(ModuleText.s(R.string.mod_knob_tag_no_access))
                        if (access[m] == ModuleAccess.UNREACHABLE) add(ModuleText.s(R.string.mod_knob_tag_offline))
                    }.joinToString(" · ") { it.replace(' ', ' ') } // breaks only between tags
                    Column(
                        modifier = Modifier
                            .layout { mm, _ ->
                                // bounded by the room between the disc and the far screen edge, so a
                                // long subtitle ("· offline") wraps instead of running off-screen
                                val (px, py, sizePx) = discGeometry(kk)
                                val gapPx = sizePx / 2 + 14.dp.toPx()
                                val room = (if (bulbOnLeft) wPx - px - gapPx else px - gapPx) - 8.dp.toPx()
                                val p = mm.measure(Constraints(maxWidth = room.roundToInt().coerceAtLeast(0)))
                                val x = if (bulbOnLeft) px + gapPx else px - gapPx - p.width
                                layout(p.width, p.height) { p.place(x.roundToInt(), (py - p.height / 2f).roundToInt()) }
                            }
                            .graphicsLayer { alpha = discFocus(kk) * ModuleSwitchRules.discAlpha(abs(kk - pos)) },
                        horizontalAlignment = if (bulbOnLeft) Alignment.Start else Alignment.End
                    ) {
                        // CA-82 (Redmi A5, 10 Dec): "Maintenance" broke as "Maintenan / ce" on a 360 dp phone - one line, smaller
                        androidx.compose.foundation.text.BasicText(
                            m.localTitle,
                            style = androidx.compose.ui.text.TextStyle(fontSize = 22.sp, fontWeight = FontWeight.Black, color = fg),
                            maxLines = 1,
                            softWrap = false,
                            overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
                            autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(minFontSize = 13.sp, maxFontSize = 22.sp, stepSize = 1.sp),
                        )
                        Text(sub, fontSize = 12.sp, fontWeight = FontWeight.Medium, color = fg2)
                    }
                }
              }
            }
            // header
            Column(
                modifier = Modifier.fillMaxWidth().padding(top = if (land) 40.dp else 92.dp),
                horizontalAlignment = Alignment.CenterHorizontally
            ) {
                Text(
                    if (state.reason == "first") ModuleText.s(R.string.mod_knob_pick) else ModuleText.s(R.string.mod_knob_switch),
                    fontSize = 20.sp, fontWeight = FontWeight.Black, color = fg
                )
                Text(
                    if (favourites.size == 2) ModuleText.s(R.string.mod_knob_favourites, favourites.joinToString(" · ") { it.code.uppercase() })
                    else ModuleText.s(R.string.mod_knob_first_hint),
                    fontSize = 13.sp, color = fg2, modifier = Modifier.padding(top = 3.dp)
                )
            }
            // TikTok-style progress dots (scrub them to jump)
            val activeDot = ModuleSwitchRules.mod(beam, ring.size)
            Row(
                modifier = Modifier
                    .layout { m, c ->
                        val p = m.measure(Constraints())
                        layout(c.maxWidth, c.maxHeight) { p.place(((wPx - p.width) / 2).roundToInt(), (dotsY - p.height / 2f).roundToInt()) }
                    }
                    .graphicsLayer { alpha = dotsBlink.value },   // read in the layer (CA-28)
                horizontalArrangement = Arrangement.spacedBy(6.dp),
                verticalAlignment = Alignment.CenterVertically
            ) {
                ring.forEachIndexed { i, m ->
                    val on = i == activeDot
                    val w by animateDpAsState(if (on) 36.dp else 16.dp, label = "dot_w")
                    Box(
                        Modifier.width(w).height(6.dp).background(
                            if (on) m.accent(isDark) else fg.copy(alpha = if (isDark) 0.22f else 0.18f),
                            RoundedCornerShape(3.dp)
                        )
                    )
                }
            }
            // hint
            val (inArrow, outArrow) = if (bulbOnLeft) "←" to "→" else "→" to "←"
            val hint = message ?: when {
                sideHint == ModuleSwitchRules.Swipe.ENTER ->
                    if (access[beamModule] == ModuleAccess.DENIED) ModuleText.s(R.string.mod_knob_no_access, beamModule.localTitle)
                    else ModuleText.s(R.string.mod_knob_let_go_enter, beamModule.localTitle)
                sideHint == ModuleSwitchRules.Swipe.CLOSE -> ModuleText.s(R.string.mod_knob_let_go_close)
                access[beamModule] == ModuleAccess.DENIED -> ModuleText.s(R.string.mod_knob_no_access, beamModule.localTitle)
                else -> ModuleText.s(R.string.mod_knob_hint, outArrow, inArrow)
            }
            Text(
                hint,
                textAlign = TextAlign.Center,
                fontSize = 12.sp,
                fontWeight = FontWeight.Medium,
                color = if (message != null) MaterialTheme.colorScheme.error else fg2,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = 18.dp)
                    .layout { m, c ->
                        val p = m.measure(c)
                        val y = hPx - (if (land) 26.dp else 62.dp).toPx()
                        layout(p.width, p.height) { p.place(0, (y - p.height / 2f).roundToInt()) }
                    }
            )
        }
    }
}
