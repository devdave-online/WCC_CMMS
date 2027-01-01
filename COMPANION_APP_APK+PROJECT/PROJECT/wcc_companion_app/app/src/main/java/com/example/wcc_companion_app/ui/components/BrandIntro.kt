package com.example.wcc_companion_app.ui.components

import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.requiredSize
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.layout.positionInWindow
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.perf.HighRefreshWhile
import com.example.wcc_companion_app.ui.theme.WccMotion
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * CA-27 "Brand intro" (David's pick for Loading & sign-in). The system splash (navy + the launcher's
 * orb, res/values-v31) hands over to the live orb on the same navy, then the app arrives around it:
 * signed in, the orb sinks into the focused menu icon while the menu assembles; signed out, it flies
 * to the sign-in screen's orb while the card rises. It never waits for data (~0.8 s in all).
 */
object BrandIntro {
    enum class Mode {
        /** The first screen of a new process: the whole hand-off. */
        FULL,
        /** The activity came back without the process dying (a warm start): the navy just fades away. */
        REVEAL,
        /** A rotation or a restore: nothing plays. */
        NONE,
    }

    /** The menu waits for the hand-off; AppShell's assemble starts when this clears. */
    var holdMenu by mutableStateOf(false)
        private set
    /** The sign-in card waits for the orb, then rises (LoginScreen reads it). */
    var holdLogin by mutableStateOf(false)
        private set
    /** The sign-in screen's own orb stays hidden while the flying one is on its way to it. */
    var loginOrbHidden by mutableStateOf(false)
        private set
    /** Where the sign-in screen's orb sits, in window pixels (LoginScreen reports it). */
    var loginOrb: Rect? = null

    private var playedInProcess = false

    /** Called once by the activity's first composition; [freshLaunch] = no saved state (not a rotation). */
    fun modeFor(freshLaunch: Boolean): Mode = when {
        !freshLaunch -> Mode.NONE
        playedInProcess -> Mode.REVEAL
        else -> Mode.FULL
    }.also { if (it == Mode.FULL) playedInProcess = true }

    internal fun hold(route: String) {
        holdMenu = route == "main"
        holdLogin = route == "login"
        loginOrbHidden = route == "login"
    }
    internal fun releaseScreen() { holdMenu = false; holdLogin = false }
    internal fun landOrb() { loginOrbHidden = false }

    /** The timeline, in ms from the app's first frame (the prototype's playCold). */
    internal const val HANDOVER_MS = WccMotion.SPLASH_HANDOVER_MS          // static launcher orb → live orb
    internal const val RELEASE_AT_MS = 260                                  // the screen starts arriving
    internal const val TRAVEL_MS = 560                                      // signed out: the orb flies to the card
    internal const val TOTAL_MS = RELEASE_AT_MS + TRAVEL_MS + 40
    /** The live orb's size on the navy; the system splash's icon circle is 192 dp. */
    internal val ORB_DP = 160.dp
    internal val SPLASH_ICON_DP = 288.dp
    internal val SPLASH_MASK_DP = 192.dp
}

/** Keeps the sign-in screen's orb position current for the flight (only while the intro may need it). */
fun Modifier.brandIntroLoginOrb(): Modifier = onGloballyPositioned { c ->
    if (BrandIntro.loginOrbHidden) {
        val p = c.positionInWindow()
        BrandIntro.loginOrb = Rect(p.x, p.y, p.x + c.size.width, p.y + c.size.height)
    }
}

/**
 * Drawn over the whole app on its first frame. [route] = the start destination ("main", "login",
 * "biometric"). Everything moves in graphicsLayer, from one clock; nothing recomposes per frame.
 */
@Composable
fun BrandIntroOverlay(mode: BrandIntro.Mode, route: String) {
    if (mode == BrandIntro.Mode.NONE) return
    var visible by remember { mutableStateOf(true) }
    if (!visible) return
    val clock = remember { Animatable(if (mode == BrandIntro.Mode.FULL) 0f else BrandIntro.RELEASE_AT_MS.toFloat()) }
    HighRefreshWhile(active = true)
    LaunchedEffect(Unit) {
        if (mode == BrandIntro.Mode.FULL) BrandIntro.hold(route)
        launch {
            if (mode == BrandIntro.Mode.FULL) delay(BrandIntro.RELEASE_AT_MS.toLong())
            BrandIntro.releaseScreen()
        }
        clock.animateTo(BrandIntro.TOTAL_MS.toFloat(), tween((BrandIntro.TOTAL_MS - clock.value).toInt(), easing = LinearEasing))
        BrandIntro.landOrb()
        visible = false
    }

    fun p(from: Int, len: Int): Float = ((clock.value - from) / len).coerceIn(0f, 1f)
    val navy = Color(0xFF0A0F1D)
    Box(
        Modifier
            .fillMaxSize()
            .graphicsLayer { alpha = 1f - WccMotion.Emphasized.transform(p(BrandIntro.RELEASE_AT_MS, WccMotion.SPLASH_REVEAL_MS)) }
            .background(navy)
    )
    if (mode != BrandIntro.Mode.FULL) return

    BoxWithConstraints(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
        val wPx = constraints.maxWidth.toFloat()
        val hPx = constraints.maxHeight.toFloat()
        // the system splash's icon, where the system drew it, so the first frame changes nothing
        Image(
            painter = painterResource(R.drawable.ic_launcher_foreground),
            contentDescription = null,
            modifier = Modifier
                .requiredSize(BrandIntro.SPLASH_MASK_DP)
                .graphicsLayer { alpha = 1f - p(0, BrandIntro.HANDOVER_MS) }
                .clip(CircleShape)
                .then(Modifier.requiredSize(BrandIntro.SPLASH_ICON_DP))
        )
        // the live orb takes over at the same spot, then moves with the screen that arrives
        Box(
            Modifier
                .size(BrandIntro.ORB_DP)
                .graphicsLayer {
                    val handover = p(0, BrandIntro.HANDOVER_MS)
                    when (route) {
                        "main" -> {
                            // sinks into the focused menu icon (the rail sits on the screen's centre)
                            val s = WccMotion.Emphasized.transform(p(BrandIntro.RELEASE_AT_MS, WccMotion.ORB_SINK_MS))
                            val k = 1f - 0.5f * s
                            scaleX = k; scaleY = k
                            alpha = handover * (1f - p(BrandIntro.RELEASE_AT_MS + 120, 420))
                        }
                        "login" -> {
                            // flies to the sign-in card's orb and becomes it
                            val target = BrandIntro.loginOrb
                            val s = WccMotion.Emphasized.transform(p(BrandIntro.RELEASE_AT_MS, BrandIntro.TRAVEL_MS))
                            if (target != null) {
                                translationX = s * (target.center.x - wPx / 2f)
                                translationY = s * (target.center.y - hPx / 2f)
                                val k = 1f + s * (target.width / BrandIntro.ORB_DP.toPx() - 1f)
                                scaleX = k; scaleY = k
                            }
                            alpha = handover * (if (target == null) 1f - p(BrandIntro.RELEASE_AT_MS, 380) else 1f)
                        }
                        else -> alpha = handover * (1f - p(BrandIntro.RELEASE_AT_MS, 380))
                    }
                }
        ) { WccBrandOrb(size = BrandIntro.ORB_DP, animated = true) }
    }
}
