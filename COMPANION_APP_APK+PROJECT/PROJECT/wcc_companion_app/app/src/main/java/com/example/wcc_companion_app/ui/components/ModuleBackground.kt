package com.example.wcc_companion_app.ui.components

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.tween
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.drawText
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.TextMeasurer
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.ui.theme.WccModule
import kotlin.math.PI
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.min
import kotlin.math.roundToInt
import kotlin.math.sin

/**
 * The module backgrounds (DR-01 v2, chosen in the prototype review 2026-10-17): CMMS keeps
 * today's XMB waves (WccWaveBackground, identical numbers); PPR conveyor belts, PPCL an
 * oscilloscope on a grid with limits, PCM a constellation of people — the "themed" set, made
 * subtle (every layer below the waves' middle ribbon). Ported 1-1 from the prototype's `BG`.
 *
 * Crossfades over 450 ms when [module] changes. [override] (the hold's favourite counter) mixes
 * the current module with the favourite by hand; when the switch lands on that favourite the
 * crossfade is skipped, so nothing flashes back.
 */
@Composable
fun ModuleBackground(
    isDark: Boolean,
    module: WccModule,
    override: Pair<WccModule, Float>? = null,
    /**
     * CA-28: false while something covers the menu (a dialog over its scrim, the scanner): the scene
     * holds still instead of redrawing at full rate underneath, competing with what is on top for
     * the same UI and render threads. Under the see-through slide-in panels it keeps moving.
     */
    animate: Boolean = true,
) {
    // CA-57: [0] the scene's time, [1] the motion clock's seconds last seen - both kept while drawing, not as state
    val clock = remember { FloatArray(2) }
    var from by remember { mutableStateOf(module) }
    var to by remember { mutableStateOf(module) }
    val mix = remember { Animatable(1f) }
    var lastOverride by remember { mutableStateOf<Pair<WccModule, Float>?>(null) }
    val fields = remember { mutableMapOf<WccModule, Constellation>() }
    val measurer = rememberTextMeasurer()

    // CA-57: steps with the app's motion clock - full speed while touched, half rate when idle, eased still at the
    // stop. Read while drawing: a listener stepped a frame after the clock and drew every tick twice.
    val motion = com.example.wcc_companion_app.ui.perf.LocalMotion.current
    LaunchedEffect(override) { if (override != null) lastOverride = override }
    LaunchedEffect(module) {
        if (module == to) return@LaunchedEffect
        val lo = lastOverride
        if (lo != null && lo.first == module && lo.second > 0.9f) {
            from = module; to = module; mix.snapTo(1f)          // the favourite counter already faded in
        } else {
            from = if (mix.value > 0.5f) to else from
            to = module
            mix.snapTo(0f)
            mix.animateTo(1f, tween(450))
        }
        lastOverride = null
    }

    // CA-27 "Brighter" light mode: the canvas is near-white (dark unchanged)
    val bgTop = com.example.wcc_companion_app.ui.theme.WccCanvas.top(isDark)
    val bgBottom = com.example.wcc_companion_app.ui.theme.WccCanvas.bottom(isDark)
    val vignette = com.example.wcc_companion_app.ui.theme.WccCanvas.vignette(isDark)
    val paths = remember { BgPaths() }

    // CA-28: this draws every frame, so nothing per frame may allocate what can be kept. The two
    // gradients are built once per size / theme (drawWithCache); the ribbons and the trace reuse
    // their Paths. The frame state (time, mix, override) is read only here, in the draw phase,
    // so the animation redraws without recomposing anything.
    Spacer(
        modifier = Modifier
            .fillMaxSize()
            .drawWithCache {
                val base = Brush.verticalGradient(listOf(bgTop, bgBottom))
                val vignetteBrush = Brush.radialGradient(
                    colors = listOf(Color.Transparent, vignette),
                    center = Offset(size.width * 0.5f, size.height * 0.42f),
                    radius = maxOf(size.width, size.height) * 0.75f
                )
                onDrawBehind {
                    drawRect(brush = base)
                    if (animate) {   // CA-28: held still while something covers the menu (no clock read, no redraw)
                        val s = motion.seconds
                        val dt = (s - clock[1]).coerceIn(0f, 0.05f)
                        clock[1] = s
                        if (dt > 0f) {
                            clock[0] += dt
                            fields.values.forEach { it.step(dt) }
                        }
                    }
                    val t = clock[0]
                    val ov = override
                    if (ov != null) {
                        drawModule(to, 1f - ov.second, t, isDark, fields, measurer, paths)
                        drawModule(ov.first, ov.second, t, isDark, fields, measurer, paths)
                    } else {
                        if (mix.value < 1f) drawModule(from, 1f - mix.value, t, isDark, fields, measurer, paths)
                        drawModule(to, mix.value, t, isDark, fields, measurer, paths)
                    }
                    drawRect(brush = vignetteBrush)
                }
            }
    )
}

/** Paths reused frame to frame (rewound, refilled) instead of allocated per frame (CA-28). */
private class BgPaths {
    val ribbons = Array(3) { Path() }
    val trace = Path()
}

private val beltRows = listOf(0.2f to 38f, 0.38f to 24f, 0.62f to 52f, 0.8f to 30f)

private fun DrawScope.drawModule(
    m: WccModule, a: Float, t: Float, dark: Boolean,
    fields: MutableMap<WccModule, Constellation>, measurer: TextMeasurer, paths: BgPaths,
) {
    if (a <= 0.003f) return
    val col = m.accent(dark)
    when (m) {
        WccModule.CMMS -> waves(t, col, a, paths)
        WccModule.PPR -> conveyor(t, col, a, dark)
        WccModule.PPCL -> scope(t, col, a, dark, measurer, paths.trace)
        WccModule.PCM -> fields.getOrPut(m) { Constellation() }.draw(this, col, a, t)
    }
}

/** CMMS: WccWaveBackground's three ribbons, same raw pixel numbers. */
private fun DrawScope.waves(t: Float, col: Color, a: Float, paths: BgPaths) {
    fun ribbon(path: Path, freq: Float, amp: Float, phase: Float, speed: Float, vOff: Float, sw: Float, al: Float) {
        path.rewind()
        val w = size.width; val h = size.height; val steps = 40
        val cy = h * 0.5f + vOff
        for (i in 0..steps) {
            val x = i * w / steps
            val tt = (x / w) * 2f * PI.toFloat() * freq
            val y = cy + amp * sin(tt - t * speed + phase) * sin(tt * 0.4f + t * 0.5f)
            if (i == 0) path.moveTo(x, y) else path.lineTo(x, y)
        }
        drawPath(path, col.copy(alpha = al * a), style = Stroke(width = sw))
    }
    ribbon(paths.ribbons[0], 0.35f, 220f, 0f, 0.5f, -size.height * 0.15f, 14f, 0.22f)
    ribbon(paths.ribbons[1], 0.45f, 260f, 3.5f, 0.4f, 0f, 18f, 0.13f)
    ribbon(paths.ribbons[2], 0.3f, 200f, 7f, 0.35f, size.height * 0.2f, 22f, 0.07f)
}

private fun mod(x: Float, m: Float) = ((x % m) + m) % m

/** PPR: four faint conveyor belts carrying parts, rollers turning. */
private fun DrawScope.conveyor(t: Float, col: Color, a: Float, dark: Boolean) {
    val dp = density
    val w = size.width
    beltRows.forEachIndexed { bi, (fy, spDp) ->
        val sp = spDp * dp
        val y = size.height * fy
        val bh = 26 * dp
        val edge = col.copy(alpha = 0.05f * a)
        drawLine(edge, Offset(0f, y - bh / 2), Offset(w, y - bh / 2), 1.2f * dp)
        drawLine(edge, Offset(0f, y + bh / 2), Offset(w, y + bh / 2), 1.2f * dp)
        val pitch = 34 * dp
        var x = -pitch + mod(t * sp, pitch)
        val ry = y + bh / 2 + 5 * dp
        val an = t * spDp / 4
        while (x < w + pitch) {
            drawCircle(edge, 4 * dp, Offset(x, ry), style = Stroke(1.2f * dp))
            drawLine(edge, Offset(x, ry), Offset(x + cos(an) * 4 * dp, ry + sin(an) * 4 * dp), 1.2f * dp)
            x += pitch
        }
        val span = w + 140 * dp
        for (i in 0 until 6) {
            val jitter = sin(bi * 12.9f + i * 7.3f) * 30 * dp
            val px = mod(i * span / 6 + jitter + t * sp, span) - 70 * dp
            val pw = (26 + ((bi + i) % 3) * 8) * dp
            drawRoundRect(
                col.copy(alpha = (if (dark) 0.08f else 0.11f) * a),
                topLeft = Offset(px, y - 8 * dp), size = Size(pw, 16 * dp), cornerRadius = CornerRadius(4 * dp)
            )
            drawLine(col.copy(alpha = 0.03f * a), Offset(px - 6 * dp, y), Offset(px - 6 * dp - sp * 0.9f, y), 2 * dp)
        }
    }
}

/** PPCL: a measurement grid, USL/LSL limits and a scrolling trace; a peak over the limit is flagged OOS. */
private fun DrawScope.scope(t: Float, col: Color, a: Float, dark: Boolean, measurer: TextMeasurer, path: Path) {
    val dp = density
    val grid = if (dark) Color(0xFF94A3B8) else Color(0xFF475569)
    val w = size.width; val h = size.height; val mid = h * 0.5f; val lim = h * 0.16f
    val cell = 24 * dp
    var gx = 0f; var i = 0
    while (gx < w) { drawLine(grid.copy(alpha = (if (i % 5 == 0) 0.045f else 0.022f) * a), Offset(gx, 0f), Offset(gx, h), 1f); gx += cell; i++ }
    var gy = mod(mid, cell);
    while (gy < h) {
        val major = mod(kotlin.math.abs(gy - mid), 120 * dp) < 1f
        drawLine(grid.copy(alpha = (if (major) 0.045f else 0.022f) * a), Offset(0f, gy), Offset(w, gy), 1f)
        gy += cell
    }
    val dash = PathEffect.dashPathEffect(floatArrayOf(6 * dp, 6 * dp))
    drawLine(col.copy(alpha = 0.14f * a), Offset(0f, mid - lim), Offset(w, mid - lim), 1f * dp, pathEffect = dash)
    drawLine(col.copy(alpha = 0.14f * a), Offset(0f, mid + lim), Offset(w, mid + lim), 1f * dp, pathEffect = dash)
    val label = TextStyle(fontSize = 10.sp, color = col.copy(alpha = 0.24f * a))
    drawLabel(measurer, "USL", w - 34 * dp, mid - lim - 16 * dp, label)
    drawLabel(measurer, "LSL", w - 34 * dp, mid + lim + 2 * dp, label)
    val xs = w - (mod(t, 6f) / 6f) * (w + 160 * dp) + 80 * dp
    path.rewind()
    var peakX = 0f; var peakY = Float.MAX_VALUE
    var x = 0f
    while (x <= w) {
        val xDp = x / dp
        val ph = xDp * 0.022f - t * 1.8f
        var y = mid + h * 0.085f * (sin(ph) + 0.35f * sin(ph * 2.7f + 1.3f) + 0.15f * sin(ph * 7.3f - t * 3f))
        val bump = h * 0.2f * exp(-((x - xs) / (14 * dp)).let { it * it })
        y -= bump
        if (bump > h * 0.05f && y < peakY) { peakY = y; peakX = x }
        if (x == 0f) path.moveTo(x, y) else path.lineTo(x, y)
        x += 3 * dp
    }
    drawPath(path, col.copy(alpha = 0.03f * a), style = Stroke(7 * dp))
    drawPath(path, col.copy(alpha = 0.12f * a), style = Stroke(1.6f * dp))
    if (peakY < mid - lim) {
        val amber = Color(0xFFF59E0B).copy(alpha = 0.45f * a)
        drawCircle(amber, 4 * dp, Offset(peakX, peakY))
        drawLabel(measurer, "OOS", peakX + 7 * dp, peakY - 16 * dp, TextStyle(fontSize = 10.sp, fontWeight = FontWeight.Bold, color = amber))
    }
}

/**
 * Text measured first, then placed: drawText(measurer, text, topLeft) lays out in the space LEFT
 * of topLeft, and a label near the right edge (the OOS peak scrolling out) got a negative width and
 * crashed the app (device test 2026-10-17). Measured text is clamped inside the canvas instead.
 */
private fun DrawScope.drawLabel(measurer: TextMeasurer, text: String, x: Float, y: Float, style: TextStyle) {
    val r = measurer.measure(text, style)
    val cx = x.coerceIn(0f, (size.width - r.size.width).coerceAtLeast(0f))
    val cy = y.coerceIn(0f, (size.height - r.size.height).coerceAtLeast(0f))
    drawText(r, topLeft = Offset(cx, cy))
}

/** PCM: points drifting and linking up like a network of people; one lights up now and then. */
private class Constellation {
    private var nodes: Array<FloatArray> = emptyArray()   // x, y, vx, vy in dp
    private var wDp = 0f; private var hDp = 0f
    private var pulses = mutableListOf<Pair<Int, Float>>() // node, start time
    private var lastPulse = 0f
    private var clock = 0f

    private fun seed(w: Float, h: Float) {
        wDp = w; hDp = h
        val n = min(64, (w * h / 13000f).roundToInt())
        nodes = Array(n) { i ->
            fun r(k: Float) = mod(sin(i * k) * 43758.5453f, 1f)
            floatArrayOf(r(91.7f) * w, r(12.3f) * h, (r(55.1f) - 0.5f) * 12f, (r(91.7f * 1.7f) - 0.5f) * 12f)
        }
        pulses.clear()
    }

    fun step(dt: Float) {
        clock += dt
        for (p in nodes) { p[0] = mod(p[0] + p[2] * dt, wDp); p[1] = mod(p[1] + p[3] * dt, hDp) }
    }

    fun draw(scope: DrawScope, col: Color, a: Float, t: Float) = with(scope) {
        val dp = density
        val w = size.width / dp; val h = size.height / dp
        if (nodes.isEmpty() || w != wDp || h != hDp) seed(w, h)
        // up to 64 nodes = 2,016 pairs per frame on a tablet: reject far pairs on the squared
        // distance and take the square root only for the few that get drawn (CA-28)
        for (i in nodes.indices) for (j in i + 1 until nodes.size) {
            val dx = nodes[i][0] - nodes[j][0]
            val dy = nodes[i][1] - nodes[j][1]
            val d2 = dx * dx + dy * dy
            if (d2 >= 14400f) continue
            val d = kotlin.math.sqrt(d2)
            drawLine(
                col.copy(alpha = (1 - d / 120f) * 0.09f * a),
                Offset(nodes[i][0] * dp, nodes[i][1] * dp), Offset(nodes[j][0] * dp, nodes[j][1] * dp), 1f * dp
            )
        }
        nodes.forEachIndexed { i, p -> drawCircle(col.copy(alpha = 0.26f * a), (1.8f + (i % 3) * 0.7f) * dp, Offset(p[0] * dp, p[1] * dp)) }
        if (clock - lastPulse > 1.6f && nodes.isNotEmpty()) {
            lastPulse = clock
            pulses.add((mod(sin(clock * 7.7f) * 999f, 1f) * nodes.size).toInt().coerceIn(0, nodes.size - 1) to clock)
        }
        pulses.removeAll { clock - it.second >= 1.2f }
        for ((i, t0) in pulses) {
            val k = (clock - t0) / 1.2f
            val p = nodes[i]
            drawCircle(col.copy(alpha = (1 - k) * 0.2f * a), (4 + k * 24) * dp, Offset(p[0] * dp, p[1] * dp), style = Stroke(1.5f * dp))
        }
    }
}
