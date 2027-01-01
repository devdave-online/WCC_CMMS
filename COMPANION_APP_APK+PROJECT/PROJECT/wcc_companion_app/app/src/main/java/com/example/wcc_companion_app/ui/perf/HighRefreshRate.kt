package com.example.wcc_companion_app.ui.perf

import android.app.Activity
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.view.Display

/**
 * CA-28 (David 2026-10-21: "run this at 60-120 fps/hz"): ask the display for its fastest refresh
 * rate while the app is being touched, and let it drop back when it is not ("balanced").
 *
 * Android only votes for a high rate on its own when content moves or resizes (and only on API 35+),
 * and this app's backgrounds redraw in place, so on a 120 Hz Samsung / Galaxy Tab panel the app
 * could run at 60 Hz the whole time. [boost] pins the highest mode of the CURRENT resolution
 * (never a resolution change) via WindowManager.LayoutParams.preferredDisplayModeId (API 23+);
 * [RELEASE_AFTER_MS] after the last boost the preference is cleared again (mode id 0 = no
 * preference), so a static screen does not keep a 120 Hz panel - and the battery - at full rate.
 *
 * The user's own "Motion smoothness: Standard" and battery saver still cap it: then the fastest
 * mode is the 60 Hz one and this is a no-op. On a display with a single mode (the emulator) it
 * does nothing at all.
 */
class HighRefreshRate(private val activity: Activity) {

    private val handler = Handler(Looper.getMainLooper())
    private var bestModeId = 0          // 0 = unknown / nothing faster than the current mode
    private var boosted = false
    private var releaseAtMs = 0L        // uptime at which the boost may end

    private val release = object : Runnable {
        override fun run() {
            val left = releaseAtMs - SystemClock.uptimeMillis()
            if (left <= 0) setPreferredMode(0) else handler.postDelayed(this, left)
        }
    }

    /** Re-read the display's modes (start-up, rotation, a display change). */
    fun refreshModes() {
        bestModeId = fastestModeId()
        if (boosted) setPreferredMode(bestModeId)
    }

    /** Called on every touch event: the high rate stays until [RELEASE_AFTER_MS] after the last one. Cheap. */
    fun boost() = holdFor(RELEASE_AFTER_MS)

    /**
     * Keep the high rate for at least [ms] from now - for motion that runs without a finger (the
     * cold-start intro, sign-in steps, a module change after the switcher closes). Never shortens a
     * longer hold already running.
     */
    fun holdFor(ms: Long) {
        if (bestModeId == 0) return
        releaseAtMs = maxOf(releaseAtMs, SystemClock.uptimeMillis() + ms)
        if (!boosted) {
            setPreferredMode(bestModeId)
            handler.postDelayed(release, ms)
        }
    }

    private fun setPreferredMode(modeId: Int) {
        boosted = modeId != 0
        val window = activity.window ?: return
        val lp = window.attributes
        if (lp.preferredDisplayModeId == modeId) return
        lp.preferredDisplayModeId = modeId
        window.attributes = lp
    }

    private fun fastestModeId(): Int {
        val display: Display = (if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) activity.display
            else @Suppress("DEPRECATION") activity.windowManager.defaultDisplay) ?: return 0
        val current = display.mode
        val sameSize = display.supportedModes
            .filter { it.physicalWidth == current.physicalWidth && it.physicalHeight == current.physicalHeight }
        val best = sameSize.maxByOrNull { it.refreshRate } ?: return 0
        val slowest = sameSize.minOf { it.refreshRate }
        // only worth pinning when the panel has a choice (60 / 90 / 120 ...): a single-rate display -> no-op
        return if (best.refreshRate > slowest + 1f) best.modeId else 0
    }

    companion object {
        /** How long after the last touch the high rate is kept (covers the fling / snap / transition that follows). */
        const val RELEASE_AFTER_MS = 2_500L
    }
}

/** The activity's [HighRefreshRate], for composables that animate without a finger (provided by MainActivity). */
val LocalHighRefreshRate = androidx.compose.runtime.staticCompositionLocalOf<HighRefreshRate?> { null }

/**
 * Keeps the display at its fastest rate while [active] (an intro, a sign-in step sequence, a module
 * change, a sheet growing); when it turns false the usual [HighRefreshRate.RELEASE_AFTER_MS] tail
 * follows. A no-op on single-rate displays and where nothing provides [LocalHighRefreshRate].
 */
@androidx.compose.runtime.Composable
fun HighRefreshWhile(active: Boolean) {
    val booster = LocalHighRefreshRate.current ?: return
    if (!active) return
    androidx.compose.runtime.DisposableEffect(booster) {
        onDispose { booster.boost() }               // the normal tail after the motion
    }
    androidx.compose.runtime.LaunchedEffect(booster) {
        while (true) {
            booster.holdFor(1_000L)
            kotlinx.coroutines.delay(500L)
        }
    }
}
