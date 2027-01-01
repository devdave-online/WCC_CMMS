package com.example.wcc_companion_app.ui.theme

import androidx.compose.animation.core.CubicBezierEasing
import androidx.compose.animation.core.Easing

/**
 * CA-27 "Polished" motion (David's pick) and the new flows, with the prototype's numbers
 * (Desktop\COMPAPP_VISUAL_PROP.html, `MOT.polished` and the FLOWS block).
 *
 * 120 Hz rule (CA-28, 8.3 ms a frame): everything here animates alpha / translation / scale in a
 * graphicsLayer or redraws in a draw lambda; nothing animated is read during composition.
 */
object WccMotion {
    /** Material emphasized / emphasized-accelerate. */
    val Emphasized: Easing = CubicBezierEasing(0.2f, 0f, 0f, 1f)
    val EmphasizedAccel: Easing = CubicBezierEasing(0.3f, 0f, 0.8f, 0.15f)

    /** Depth warp of the category rail: no bounce, ~350 ms (was damping 0.8 / stiffness 100). */
    const val WARP_DAMPING = 1f
    const val WARP_STIFFNESS = 220f

    /** Item cards rise in 24 dp while fading (was a 600 ms fade + a third-of-the-screen slide). */
    const val ITEMS_IN_MS = 300
    const val ITEMS_OUT_MS = 200
    const val ITEMS_RISE_DP = 24f

    /** Panels (My Shift, Search, Profile). */
    const val PANEL_IN_MS = 340
    const val PANEL_OUT_MS = 240

    /** The focused disc really breathes, scaled in its layer (today it was capped by its slot). */
    const val BREATHE_MS = 2600
    const val BREATHE_AMP = 0.025f

    /** Detail sheet grows out of the tapped card. */
    const val SHEET_GROW_MS = 340
    const val SHEET_CONTENT_DELAY_MS = 120
    const val SHEET_CONTENT_MS = 200

    /** Buttons press in. */
    const val PRESS_SCALE = 0.96f

    // ── the menu "assembles" (cold start, after sign-in, after a module change) ──
    const val ASSEMBLE_MS = 760
    const val ASSEMBLE_AFTER_SWITCH_MS = 620
    const val ASSEMBLE_STAGGER = 0.12f
    const val ASSEMBLE_WINDOW = 0.58f
    /** Discs start this much smaller and lower. */
    const val ASSEMBLE_FROM_SCALE = 0.86f
    const val ASSEMBLE_FROM_DY = 10f

    /**
     * Progress of disc [distance] steps away from the focused one when the whole assembly is at
     * [progress] (0..1): later discs start later, each takes [ASSEMBLE_WINDOW] of the run, emphasized.
     */
    fun assembleFor(progress: Float, distance: Int): Float {
        if (progress >= 1f) return 1f
        val p = ((progress - distance * ASSEMBLE_STAGGER) / ASSEMBLE_WINDOW).coerceIn(0f, 1f)
        return Emphasized.transform(p)
    }

    /** The top bar settles a little after the focused disc. */
    fun topBarFor(progress: Float): Float {
        if (progress >= 1f) return 1f
        return Emphasized.transform(((progress - 0.18f) / 0.6f).coerceIn(0f, 1f))
    }

    // ── module change "Glide" ──
    const val GHOST_OUT_MS = 180
    const val GHOST_TO_SCALE = 0.94f
    const val SWITCH_ASSEMBLE_DELAY_MS = 110
    const val CHIP_ROLL_MS = 320

    // ── cold start "Brand intro" ──
    /** The static splash icon hands over to the live orb, then the app arrives around it. */
    const val SPLASH_HANDOVER_MS = 200
    const val SPLASH_REVEAL_MS = 380
    const val ORB_SINK_MS = 520

    // ── sign-in ──
    const val SIGNIN_SUCCESS_HOLD_MS = 460
    const val SIGNIN_CARD_OUT_MS = 300
    const val SHAKE_MS = 380
    /** translationX in dp at each fifth of the shake (prototype @keyframes shake). */
    val SHAKE_DP = floatArrayOf(0f, -10f, 9f, -6f, 4f, 0f)

    /** The shake's offset at [t] (0..1): straight lines between the keyframes. */
    fun shakeAt(t: Float): Float {
        val stops = floatArrayOf(0f, 0.15f, 0.35f, 0.55f, 0.75f, 1f)
        if (t <= 0f || t >= 1f) return 0f
        val i = (1 until stops.size).first { t <= stops[it] }
        val f = (t - stops[i - 1]) / (stops[i] - stops[i - 1])
        return SHAKE_DP[i - 1] + (SHAKE_DP[i] - SHAKE_DP[i - 1]) * f
    }
}
