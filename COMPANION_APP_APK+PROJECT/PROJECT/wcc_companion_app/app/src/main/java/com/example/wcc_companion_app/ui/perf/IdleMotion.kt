package com.example.wcc_companion_app.ui.perf

import android.content.Context
import android.os.SystemClock
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.Easing
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.tween
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.State
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.ColorFilter
import androidx.compose.ui.graphics.ColorMatrix
import androidx.compose.ui.graphics.Paint
import androidx.compose.ui.graphics.drawscope.drawIntoCanvas
import kotlin.math.roundToInt
import androidx.compose.ui.unit.dp
import androidx.compose.ui.composed
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withTimeoutOrNull

/** CA-57: when the app was last touched, and how its motion is set up ([MotionRules] decides what that means). */
object MotionIdle {
    @Volatile private var lastTouch = SystemClock.uptimeMillis()
    @Volatile private var sleeping = false
    private val wake = MutableStateFlow(0L)

    @Volatile var stopAfterMs: Long = 25_000L
        private set
    @Volatile var still: Boolean = false
        private set

    /** CA-59: half the screen's rate, as the clock measured it while touched (30 until it has). */
    @Volatile var idleFps: Int = MotionRules.IDLE_FPS
        internal set

    /** Any touch in any of the app's windows (and an open keyboard): cheap, called on every move. */
    fun touched() {
        lastTouch = SystemClock.uptimeMillis()
        if (sleeping) { sleeping = false; wake.value = wake.value + 1 }
    }

    fun touchStamp(): Long = lastTouch

    /** The motion is at its resting pace (35% of its speed): no new hints until the next touch. */
    fun resting(): Boolean = SystemClock.uptimeMillis() - lastTouch >= stopAfterMs

    /** Suspends until the next touch. */
    suspend fun awaitTouch() = sleep(lastTouch, null)

    fun configure(stopAfterMs: Long, still: Boolean) {
        this.stopAfterMs = stopAfterMs
        this.still = still
        wake.value = wake.value + 1
    }

    /** Sleeps until a touch or a new setup (or [timeoutMs]); returns at once if one came since [stamp]. */
    internal suspend fun sleep(stamp: Long, timeoutMs: Long?) {
        val seen = wake.value
        sleeping = true
        try {
            if (lastTouch != stamp) return
            if (timeoutMs == null) wake.first { it != seen }
            else withTimeoutOrNull(timeoutMs) { wake.first { it != seen } }
        } finally {
            sleeping = false
        }
    }
}

/**
 * Waits for the next 1/[fps] s slot on one grid shared by the whole app, so everything throttled (the clock, every
 * value of an idle hint) lands in the same frame - separate timers fell on alternate frames and filled them all.
 */
internal suspend fun awaitFrameSlot(fps: Int) {
    // in ns, so 60 fps is exactly 16.67 ms and keeps step with every 2nd frame of a 120 Hz screen (whole ms drifted)
    val period = 1_000_000_000L / fps
    val now = System.nanoTime()
    val waitNs = (now / period + 1) * period - now - 4_000_000L
    if (waitNs >= 1_000_000L) delay(waitNs / 1_000_000L)
}

/** CA-57: a frame clock that ticks at most [fps] times a second - for hints that play while the app is idle. */
class ThrottledFrameClock(
    private val base: androidx.compose.runtime.MonotonicFrameClock,
    private val fps: Int,
) : androidx.compose.runtime.MonotonicFrameClock {
    override suspend fun <R> withFrameNanos(onFrame: (frameTimeNanos: Long) -> R): R {
        awaitFrameSlot(fps)
        return base.withFrameNanos(onFrame)
    }

    companion object {
        /** [context]'s frame clock at the idle rate (or nothing to change, without one). */
        fun around(context: kotlin.coroutines.CoroutineContext): kotlin.coroutines.CoroutineContext =
            context[androidx.compose.runtime.MonotonicFrameClock]?.let { ThrottledFrameClock(it, MotionIdle.idleFps) }
                ?: kotlin.coroutines.EmptyCoroutineContext
    }
}

/** The app's decorative time: it runs at full speed, slows and stops as [MotionRules] says. [grey] is the idle veil. */
@Stable
class MotionTime internal constructor() {
    internal val secondsState = mutableFloatStateOf(0f)
    internal val greyState = mutableFloatStateOf(0f)
    val seconds: Float get() = secondsState.floatValue
    val grey: Float get() = greyState.floatValue
}

val LocalMotion = staticCompositionLocalOf { MotionTime() }

/** One clock for every decorative loop (waves, module scenes, glows, pulses), so an idle app truly draws nothing. */
@Composable
fun MotionClock(content: @Composable () -> Unit) {
    val motion = remember { MotionTime() }
    LaunchedEffect(Unit) {
        var last = -1L
        // CA-59: the screen's rate, read off the touched frames (every one is drawn): the shortest gap in 60 of them
        var shortest = Long.MAX_VALUE
        var counted = 0
        while (true) {
            val stamp = MotionIdle.touchStamp()
            val f = MotionRules.frame(
                SystemClock.uptimeMillis() - stamp, MotionIdle.stopAfterMs, MotionIdle.still, MotionIdle.idleFps
            )
            if (f.fps == 0) {
                motion.greyState.floatValue = f.grey
                last = -1L
                MotionIdle.sleep(stamp, f.wakeInMs)
                continue
            }
            val full = f.fps >= MotionRules.FULL_FPS
            if (!full) awaitFrameSlot(f.fps)   // the shared idle grid
            withFrameNanos { now ->
                if (last >= 0) {
                    val gap = now - last
                    // 0.1 s cap: room for a slow idle step, still no jump after a stall
                    motion.secondsState.floatValue += (gap / 1e9f).coerceAtMost(0.1f) * f.speed
                    if (full) {
                        if (gap in 3_000_000L..50_000_000L && gap < shortest) shortest = gap
                        if (++counted >= 60) {
                            if (shortest != Long.MAX_VALUE) MotionIdle.idleFps = MotionRules.idleFps(1e9f / shortest)
                            shortest = Long.MAX_VALUE
                            counted = 0
                        }
                    }
                }
                last = now
                motion.greyState.floatValue = f.grey
            }
        }
    }
    CompositionLocalProvider(LocalMotion provides motion, content = content)
}

/** rememberInfiniteTransition's reversing tween, driven by the motion clock (same curve, same period). */
@Composable
fun motionPingPong(from: Float, to: Float, durationMs: Int, easing: Easing = FastOutSlowInEasing): State<Float> {
    val m = LocalMotion.current
    return remember(m, from, to, durationMs, easing) {
        derivedStateOf { MotionRules.pingPong(m.seconds, durationMs, from, to, easing::transform) }
    }
}

/** rememberInfiniteTransition's restarting linear tween, driven by the motion clock. */
@Composable
fun motionLoop(from: Float, to: Float, durationMs: Int): State<Float> {
    val m = LocalMotion.current
    return remember(m, from, to, durationMs) { derivedStateOf { MotionRules.loop(m.seconds, durationMs, from, to) } }
}

private val VEIL_GREY = Color(0xFF7C838D)
private const val VEIL_MAX = 0.15f
/** At the deepest grey 70% of the colour is gone (David, 7 Dec: 35% left the menu items still blue on his phone). */
private const val DESATURATE_MAX = 0.70f
/** The grey's strength in steps of 1%: one colour filter kept per step instead of one made per frame. */
private const val GREY_STEPS = 100

/** CA-71 (David, 10 Dec): the idle grey runs only inside the app, never on the sign-in or pairing screens. */
object IdleGreyScope {
    /** set by the navigation: true while the signed-in app ("main") is on screen */
    val inApp = mutableStateOf(false)
}

/**
 * CA-57: the idle signal over the whole app - everything in [content] loses up to 70% of its colour (CA-60: the whole
 * screen, menu items and cards too) plus a thin grey edge vignette; at a touch the colour comes back over 2 s (CA-61).
 *
 * CA-71 (Redmi A5, Mali-G57, 10 Dec): the colour used to be taken out by a Saturation blend that reads back what is
 * already on screen; that phone's driver drew it as black smears over the buttons and fields, then nothing. Now the
 * content is drawn into one full-screen layer whose paint carries a plain colour matrix - what every graphics chip
 * and every Android version draws the same. While the app is awake nothing is layered at all.
 */
@Composable
fun IdleGrey(content: @Composable () -> Unit) {
    val amount = rememberIdleGreyAmount()
    Box(Modifier.fillMaxSize().idleGreyFilter(amount), propagateMinConstraints = true) {
        content()
        Spacer(
            Modifier
                .fillMaxSize()
                .drawWithCache {
                    val brush = Brush.radialGradient(
                        colors = listOf(Color.Transparent, VEIL_GREY),
                        center = Offset(size.width * 0.5f, size.height * 0.45f),
                        radius = maxOf(size.width, size.height) * 0.72f
                    )
                    onDrawBehind {
                        val a = amount()
                        if (a > 0f) drawRect(brush = brush, alpha = a * VEIL_MAX)
                    }
                }
        )
    }
}

/**
 * How grey this window is right now (0..1), read only while drawing: the clock's idle grey, and after a touch the
 * 2 s fade back (CA-61). Each window keeps its own fade-back; all follow the one idle clock.
 */
@Composable
internal fun rememberIdleGreyAmount(): () -> Float {
    val m = LocalMotion.current
    // The grey is read only while drawing (one frame per clock tick; a copy through an effect drew every tick twice).
    // Composition only sees idle <-> awake, so the fade-back at a touch can start from what was shown.
    val idle by remember(m) { derivedStateOf { m.grey > 0f } }
    val lastShown = remember { FloatArray(1) }
    val fadeOut = remember { Animatable(0f) }
    LaunchedEffect(idle) {
        if (!idle && lastShown[0] > 0f) {
            fadeOut.snapTo(lastShown[0])
            lastShown[0] = 0f
            fadeOut.animateTo(0f, tween(MotionRules.COLOUR_BACK_MS))
        } else {
            fadeOut.snapTo(0f)
        }
    }
    return remember(m) {
        {
            if (!IdleGreyScope.inApp.value) 0f else {
                val g = m.grey
                if (g > 0f) lastShown[0] = g
                IdleGreyHold.shown(g, fadeOut.value, lastShown[0])
            }
        }
    }
}

/**
 * CA-95 (Redmi A5, 11 Dec): at a touch the clock's grey drops to 0 at once, but the fade back to colour starts in an
 * effect - a frame later. That frame drew in full colour, then grey again, then the fade ("colour for a split
 * second"). Until the fade has taken over, the grey that was shown is held.
 */
internal object IdleGreyHold {
    fun shown(clockGrey: Float, fadeBack: Float, lastShown: Float): Float =
        maxOf(clockGrey, fadeBack, if (clockGrey == 0f) lastShown else 0f)
}

/** One colour filter per 1% step, shared by every window (made once, never per frame). */
private val GREY_PAINTS = arrayOfNulls<Paint>(GREY_STEPS + 1)

/**
 * Draws this node through the idle grey's colour filter (CA-71: a plain colour matrix every chip draws). [spill] lets
 * shadows drawn just outside the node into the layer too - a layer cut at the node's edge squared them (CA-58).
 */
internal fun Modifier.idleGreyFilter(amount: () -> Float, spill: androidx.compose.ui.unit.Dp = androidx.compose.ui.unit.Dp(0f)): Modifier =
    drawWithContent {
        val step = (amount() * GREY_STEPS).roundToInt().coerceIn(0, GREY_STEPS)
        if (step == 0) {
            drawContent()
        } else {
            val paint = GREY_PAINTS[step] ?: Paint().apply {
                colorFilter = ColorFilter.colorMatrix(
                    ColorMatrix().apply { setToSaturation(1f - DESATURATE_MAX * step / GREY_STEPS) }
                )
            }.also { GREY_PAINTS[step] = it }
            val s = spill.toPx()
            drawIntoCanvas { canvas ->
                canvas.saveLayer(Rect(-s, -s, size.width + s, size.height + s), paint)
                drawContent()
                canvas.restore()
            }
        }
    }

/** CA-57: a touch or an open keyboard in this window counts as activity (sheets are windows of their own). */
fun Modifier.idleActivity(): Modifier = composed {
    val view = androidx.compose.ui.platform.LocalView.current
    // CA-81 (Redmi A5, 10 Dec): the window itself is asked, once a second, whether the keyboard is up. Compose's
    // WindowInsets.isImeVisible stayed "visible" in a sheet's window that is never sent insets, so every open sheet
    // counted as an open keyboard: nothing went idle or grey while one was open.
    LaunchedEffect(view) {
        while (true) {
            val keyboard = androidx.core.view.ViewCompat.getRootWindowInsets(view)
                ?.isVisible(androidx.core.view.WindowInsetsCompat.Type.ime()) == true
            if (keyboard) MotionIdle.touched()
            delay(1_000L)
        }
    }
    pointerInput(Unit) {
        awaitPointerEventScope {
            while (true) {
                awaitPointerEvent(PointerEventPass.Initial)
                MotionIdle.touched()
            }
        }
    }
}

/** Compose's Dialog, with its touches and keyboard counted as activity (CA-57). */
@Composable
fun WccWindowDialog(
    onDismissRequest: () -> Unit,
    properties: DialogProperties = DialogProperties(),
    content: @Composable () -> Unit,
) {
    Dialog(onDismissRequest = onDismissRequest, properties = properties) {
        // CA-80 (David, 10 Dec): the idle grey covers sheets and dialogs too - they are windows of their own, and the
        // app behind one greyed while the sheet stayed in colour
        val grey = rememberIdleGreyAmount()
        Box(Modifier.idleActivity().idleGreyFilter(grey, spill = 64.dp), propagateMinConstraints = true) { content() }
    }
}

/** CA-57 settings, stored per phone in the app's prefs file (like the type style). */
object MotionPrefs {
    private const val FILE = "wcc_prefs"
    private const val KEY_TIMER = "idle_timer_ms"      // absent: the phone's own screen timeout
    private const val KEY_STILL = "motion_still"
    private const val KEY_ASKED = "idle_asked_for_ms"

    data class MotionSettings(val customMs: Long?, val still: Boolean)

    @Volatile private var state: MutableStateFlow<MotionSettings>? = null

    private fun prefs(context: Context) = context.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    fun settings(context: Context): StateFlow<MotionSettings> {
        state?.let { return it.asStateFlow() }
        synchronized(this) {
            state?.let { return it.asStateFlow() }
            val p = prefs(context)
            val s = MutableStateFlow(
                MotionSettings(p.getLong(KEY_TIMER, -1L).takeIf { it > 0L }, p.getBoolean(KEY_STILL, false))
            )
            state = s
            return s.asStateFlow()
        }
    }

    fun setCustom(context: Context, ms: Long?) {
        prefs(context).edit().apply { if (ms == null) remove(KEY_TIMER) else putLong(KEY_TIMER, ms) }.apply()
        settings(context)
        state?.let { it.value = it.value.copy(customMs = ms) }
        apply(context)
    }

    fun setStill(context: Context, still: Boolean) {
        prefs(context).edit().putBoolean(KEY_STILL, still).apply()
        settings(context)
        state?.let { it.value = it.value.copy(still = still) }
        apply(context)
    }

    fun askedFor(context: Context): Long = prefs(context).getLong(KEY_ASKED, -1L)

    fun setAskedFor(context: Context, ms: Long) { prefs(context).edit().putLong(KEY_ASKED, ms).apply() }

    /** The phone's Screen timeout (Settings > Display), in ms. */
    fun phoneTimeoutMs(context: Context): Long =
        android.provider.Settings.System.getInt(
            context.contentResolver, android.provider.Settings.System.SCREEN_OFF_TIMEOUT, 30_000
        ).toLong().let { if (it <= 0L) Long.MAX_VALUE else it }

    /** Hands the current setup to the clock; called on resume and after every change. */
    fun apply(context: Context) {
        val s = settings(context).value
        MotionIdle.configure(MotionRules.stopAfterMs(phoneTimeoutMs(context), s.customMs), s.still)
    }
}
