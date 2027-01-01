package com.example.wcc_companion_app.ui.perf

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-57 (David's grill, 6 Dec 2026): how the app's decorative motion winds down when nobody touches it. */
class MotionRulesTest {

    private val stop30 = MotionRules.stopAfterMs(phoneTimeoutMs = 30_000L, customMs = null)   // a 30 s phone: stops at 25 s

    @Test fun theTimerIsThePhonesOrTheCustomOneMinusFiveSeconds() {
        assertEquals(25_000L, stop30)
        assertEquals("never before 5 s of idle (CA-90)", 20_000L, MotionRules.stopAfterMs(30_000L, customMs = 15_000L))
        assertEquals(595_000L, MotionRules.stopAfterMs(30_000L, customMs = 600_000L))
        assertEquals("exactly 5 min is not over it", 295_000L, MotionRules.stopAfterMs(300_000L, null))
        assertEquals("never before the idle step", MotionRules.IDLE_AFTER_MS + MotionRules.MIN_IDLE_STAGE_MS, MotionRules.stopAfterMs(7_000L, null))
    }

    @Test fun aPhoneTimeoutOverFiveMinutesStopsAtSixtySecondsUnlessACustomTimerIsSet() {
        assertEquals(60_000L, MotionRules.stopAfterMs(600_000L, null))
        assertEquals(60_000L, MotionRules.stopAfterMs(Long.MAX_VALUE, null))
        assertEquals(115_000L, MotionRules.stopAfterMs(600_000L, customMs = 120_000L))
    }

    @Test fun itAsksOnceAndAgainOnlyWhenThePhonesTimeoutChanges() {
        assertTrue(MotionRules.shouldAsk(600_000L, customMs = null, askedForMs = -1L))
        assertFalse(MotionRules.shouldAsk(600_000L, customMs = null, askedForMs = 600_000L))
        assertTrue(MotionRules.shouldAsk(1_800_000L, customMs = null, askedForMs = 600_000L))
        assertFalse("a custom timer is an answer", MotionRules.shouldAsk(600_000L, customMs = 30_000L, askedForMs = -1L))
        assertFalse(MotionRules.shouldAsk(300_000L, customMs = null, askedForMs = -1L))
    }

    @Test fun touchedWithinFifteenSecondsIsFullMotion() {
        for (idle in listOf(0L, 7_500L, 14_999L)) {
            val f = MotionRules.frame(idle, stop30, still = false)
            assertEquals(MotionRules.FULL_FPS, f.fps)
            assertEquals(1f, f.speed, 0f)
            assertEquals(0f, f.grey, 0f)
        }
    }

    @Test fun atFifteenSecondsItDropsToTheIdleRateAndTheGreyFadesInThenDeepens() {
        val start = MotionRules.frame(15_000L, stop30, still = false)
        assertEquals(MotionRules.IDLE_FPS, start.fps)
        assertEquals(1f, start.speed, 0f)
        assertEquals("fades in from nothing", 0f, start.grey, 0f)
        val faded = MotionRules.frame(15_600L, 60_000L, still = false)   // a long idle stage: just the fade-in
        assertEquals(MotionRules.GREY_START, faded.grey, 0.02f)
        val late = MotionRules.frame(24_900L, stop30, still = false)
        assertTrue("deepens toward the stop", late.grey > 0.98f)
        assertTrue(MotionRules.frame(30_000L, 60_000L, false).grey > faded.grey)
    }

    @Test fun itKeepsFullSpeedThenEasesTo35PercentOverTheLastSecondFiveSecondsBeforeTheTimer() {
        assertEquals(1f, MotionRules.frame(23_999L, stop30, false).speed, 0f)
        assertEquals(0.675f, MotionRules.frame(24_500L, stop30, false).speed, 0.001f)
        assertEquals(0.35f, MotionRules.frame(24_999L, stop30, false).speed, 0.002f)
        // CA-59: a short timer no longer winds down from the moment idle starts (15 s timer: still at 10 s)
        assertEquals("lively until the last second", 1f, MotionRules.frame(21_000L, stop30, false).speed, 0f)
        // David (7 Dec): the waves never stop - past that point they drift at 35% of their speed, 30 fps
        for (late in listOf(25_000L, 600_000L)) {
            val resting = MotionRules.frame(late, stop30, false)
            assertEquals(MotionRules.RESTING_FPS, resting.fps)
            assertEquals(0.35f, resting.speed, 0f)
            assertEquals(1f, resting.grey, 0f)
            assertNull(resting.wakeInMs)
        }
    }

    @Test fun idleRunsAtHalfTheScreensRate() {
        assertEquals(60, MotionRules.idleFps(120f))
        assertEquals(60, MotionRules.idleFps(119.88f))
        assertEquals(45, MotionRules.idleFps(90f))
        assertEquals(30, MotionRules.idleFps(60f))
        assertEquals("never below 30", 30, MotionRules.idleFps(48f))
        assertEquals("never above 60", 60, MotionRules.idleFps(144f))
        assertEquals("the clock passes it on", 60, MotionRules.frame(17_000L, stop30, false, idleFps = 60).fps)
    }

    @Test fun stillNeverMovesButTheIdleGreyStillComes() {
        val active = MotionRules.frame(1_000L, stop30, still = true)
        assertEquals(0, active.fps)
        assertEquals("wakes when the idle step is due", 14_000L, active.wakeInMs)
        val idle = MotionRules.frame(18_000L, stop30, still = true)
        assertEquals(0f, idle.speed, 0f)
        assertTrue(idle.grey > 0f)
        assertEquals(0, MotionRules.frame(25_000L, stop30, still = true).fps)
    }

    @Test fun timersReadAsSecondsOrMinutes() {
        val l = { ms: Long -> MotionRules.label(ms, { "$it s" }, { "$it min" }) }
        assertEquals("15 s", l(15_000L))
        assertEquals("1 min", l(60_000L))
        assertEquals("90 s", l(90_000L))
        assertEquals("10 min", l(600_000L))
        assertEquals("a screen that never turns off", "∞", l(2_147_483_647L))
    }

    @Test fun theClockDrivenTweensKeepTheirCurveAndPeriod() {
        val linear = { x: Float -> x }
        assertEquals(1f, MotionRules.pingPong(0f, 700, 1f, 0.4f, linear), 1e-4f)
        assertEquals(0.4f, MotionRules.pingPong(0.7f, 700, 1f, 0.4f, linear), 1e-4f)
        assertEquals(0.7f, MotionRules.pingPong(1.05f, 700, 1f, 0.4f, linear), 1e-4f)
        assertEquals(1f, MotionRules.pingPong(1.4f, 700, 1f, 0.4f, linear), 1e-4f)
        assertEquals(180f, MotionRules.loop(11f, 22_000, 0f, 360f), 1e-3f)
        assertEquals(0f, MotionRules.loop(22f, 22_000, 0f, 360f), 1e-3f)
    }
}
