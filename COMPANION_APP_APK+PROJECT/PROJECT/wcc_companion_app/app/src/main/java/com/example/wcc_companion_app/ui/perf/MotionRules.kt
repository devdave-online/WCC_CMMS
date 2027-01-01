package com.example.wcc_companion_app.ui.perf

/**
 * CA-57 (David's grill, 6 Dec 2026): when nobody touches the app, its decorative motion winds down so an idle phone
 * draws nothing. 15 s after the last touch (CA-90, David 10 Dec: 5 s greyed too fast) everything drops to half the screen's rate ([idleFps], CA-59: 30 fps looked
 * dead on a 120 Hz phone), and a thin grey fades in over the whole screen and deepens (CA-60). The motion keeps its
 * full speed, then over 1 s (CA-59, was 5 s) eases down to 35% of it 5 s before the timer: the phone's own
 * screen timeout, or a custom one picked in Profile. It never stops (David, 7 Dec: a stopped wave looked bad); past
 * that point it keeps drifting at [RESTING_SPEED], [RESTING_FPS] frames a second. A phone timeout over 5 minutes asks
 * once for a custom timer, and rests at 60 s otherwise. "Still" keeps everything motionless; the grey still comes.
 * A touch wakes it all (the touch itself acts as usual), and the colour comes back over [COLOUR_BACK_MS] (CA-61).
 */
object MotionRules {
    const val IDLE_AFTER_MS = 15_000L
    /** The idle stage lasts at least this long before the resting pace, so the grey can be seen (CA-90). */
    const val MIN_IDLE_STAGE_MS = 5_000L
    const val SLOW_MS = 1_000L
    const val BEFORE_TIMER_MS = 5_000L
    const val ASK_ABOVE_MS = 5 * 60_000L
    const val CAP_STOP_MS = 60_000L
    const val FADE_IN_MS = 600L
    /** CA-61 (David, 6 Dec): after a touch the colour comes back over 2 s, not at once. */
    const val COLOUR_BACK_MS = 2_000
    /** The grey's strength when it has just faded in (about 8% of a 15% veil); it deepens to 1 at the stop. */
    const val GREY_START = 0.53f
    const val FULL_FPS = 120
    /** The idle rate on a 60 Hz screen, and the lowest idle rate anywhere. */
    const val IDLE_FPS = 30

    /** David (7 Dec): past the timer's point the waves never stop; they drift at 35% of their normal speed (10% barely moved). */
    const val RESTING_SPEED = 0.35f
    /** ...at 30 frames a second: at 35% of the speed each step is still smaller than full speed's at 60 fps. */
    const val RESTING_FPS = 30

    /** Idle never runs faster than this, however fast the screen. */
    const val IDLE_FPS_MAX = 60

    /** CA-59 (David, 6 Dec): idle runs at half the screen's top rate - 60 on a 120 Hz phone, 30 on a 60 Hz one. */
    fun idleFps(topHz: Float): Int = Math.round(topHz / 2f).coerceIn(IDLE_FPS, IDLE_FPS_MAX)

    /** The custom timers Profile offers (David: a fixed list; CA-90: 15 s went - it ended before the grey began). */
    val CHOICES_MS = listOf(30_000L, 60_000L, 120_000L, 300_000L, 600_000L)

    /**
     * What to draw now: [fps] 120 (every frame), the idle rate, or 0 (nothing changes: sleep until a touch, or for [wakeInMs]);
     * [speed] 1 = normal motion, 0 = stood still; [grey] 0..1, the idle veil's strength.
     */
    data class Frame(val fps: Int, val speed: Float, val grey: Float, val wakeInMs: Long?)

    /** How long after the last touch the motion is at its resting pace (35% of its speed; Still: none). */
    fun stopAfterMs(phoneTimeoutMs: Long, customMs: Long?): Long {
        val stop = when {
            customMs != null -> customMs - BEFORE_TIMER_MS
            phoneTimeoutMs > ASK_ABOVE_MS -> CAP_STOP_MS
            else -> phoneTimeoutMs - BEFORE_TIMER_MS
        }
        return stop.coerceAtLeast(IDLE_AFTER_MS + MIN_IDLE_STAGE_MS)
    }

    /** Ask once for a custom timer when the phone's screen stays on over 5 minutes - again only if that changes. */
    fun shouldAsk(phoneTimeoutMs: Long, customMs: Long?, askedForMs: Long): Boolean =
        customMs == null && phoneTimeoutMs > ASK_ABOVE_MS && askedForMs != phoneTimeoutMs

    fun frame(idleMs: Long, stopMs: Long, still: Boolean, idleFps: Int = IDLE_FPS): Frame {
        if (idleMs < IDLE_AFTER_MS) {
            return if (still) Frame(0, 0f, 0f, IDLE_AFTER_MS - idleMs) else Frame(FULL_FPS, 1f, 0f, null)
        }
        if (idleMs >= stopMs) {
            // resting: full grey; the waves drift on at 35% of their speed (Still: nothing to draw until a touch)
            return if (still) Frame(0, 0f, 1f, null) else Frame(RESTING_FPS, RESTING_SPEED, 1f, null)
        }
        val since = idleMs - IDLE_AFTER_MS
        val ramp = since.toFloat() / (stopMs - IDLE_AFTER_MS)
        val fade = (since.toFloat() / FADE_IN_MS).coerceAtMost(1f)
        val grey = fade * (GREY_START + (1f - GREY_START) * ramp)
        val slowFrom = maxOf(IDLE_AFTER_MS, stopMs - SLOW_MS)
        val speed = when {
            still -> 0f
            idleMs < slowFrom -> 1f
            else -> 1f - (1f - RESTING_SPEED) * (idleMs - slowFrom).toFloat() / (stopMs - slowFrom)
        }
        return Frame(idleFps, speed, grey, null)
    }

    /** "15 s" or "2 min", in the app's words; a screen that never turns off (a day or more) is "∞". */
    fun label(ms: Long, secs: (Int) -> String, mins: (Int) -> String): String = when {
        ms >= 86_400_000L -> "∞"
        ms >= 60_000L && ms % 60_000L == 0L -> mins((ms / 60_000L).toInt())
        else -> secs((ms / 1_000L).toInt())
    }

    /** An infinite tween with RepeatMode.Reverse, read off the motion clock: [from] at 0, [to] after [durationMs]. */
    fun pingPong(timeS: Float, durationMs: Int, from: Float, to: Float, ease: (Float) -> Float): Float {
        val p = (timeS * 1000f / durationMs) % 2f
        val tri = if (p < 1f) p else 2f - p
        return from + (to - from) * ease(tri)
    }

    /** An infinite linear tween with RepeatMode.Restart, read off the motion clock. */
    fun loop(timeS: Float, durationMs: Int, from: Float, to: Float): Float =
        from + (to - from) * ((timeS * 1000f / durationMs) % 1f)
}
