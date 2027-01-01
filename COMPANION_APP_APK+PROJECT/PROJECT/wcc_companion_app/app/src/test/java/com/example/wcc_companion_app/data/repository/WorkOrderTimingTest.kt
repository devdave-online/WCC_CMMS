package com.example.wcc_companion_app.data.repository

import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** Work-order step times (David 19 Dec 2026): seconds, used as minutes rounded up; each step from the tick before it. */
class WorkOrderTimingTest {

    @Test fun minutesAreRoundedUp() {
        assertEquals(0, WorkOrderTiming.minutesUp(0))
        assertEquals(0, WorkOrderTiming.minutesUp(-5))
        assertEquals(1, WorkOrderTiming.minutesUp(1))
        assertEquals(1, WorkOrderTiming.minutesUp(60))
        assertEquals("61 s is 2 min", 2, WorkOrderTiming.minutesUp(61))
        assertEquals(30, WorkOrderTiming.minutesUp(29 * 60L + 1))
    }

    @Test fun theClockReads() {
        assertEquals("0:00", WorkOrderTiming.clock(0))
        assertEquals("0:05", WorkOrderTiming.clock(5))
        assertEquals("12:34", WorkOrderTiming.clock(12 * 60L + 34))
        assertEquals("1:02:03", WorkOrderTiming.clock(3723))
        assertEquals("never below zero", "0:00", WorkOrderTiming.clock(-9))
    }

    @Test fun eachStepRunsFromTheTickBeforeIt() {
        val start = 1_000_000L
        val steps = WorkOrderTiming.stepSecs(start, mapOf(0 to start + 300_000, 1 to start + 1_200_000, 2 to start + 1_800_000))
        assertEquals(mapOf(0 to 300L, 1 to 900L, 2 to 600L), steps)
    }

    @Test fun theTicksCountInTheOrderTheyWereMade() {
        val start = 0L
        // the third task ticked first: it runs from the start, the first from that tick
        val steps = WorkOrderTiming.stepSecs(start, mapOf(0 to 500_000L, 2 to 200_000L))
        assertEquals(200L, steps[2])
        assertEquals(300L, steps[0])
    }

    @Test fun withNoStartTheFirstTickOnlyStartsTheChain() {
        val steps = WorkOrderTiming.stepSecs(null, mapOf(0 to 100_000L, 1 to 160_000L))
        assertNull(steps[0])
        assertEquals(60L, steps[1])
    }

    @Test fun aTickBeforeTheStartCountsZero() {
        assertEquals(mapOf(0 to 0L), WorkOrderTiming.stepSecs(10_000L, mapOf(0 to 5_000L)))
    }

    /** CA-104: against the server's own now, so a phone in another time zone counts the same. */
    @Test fun aServerTimeIsReadAgainstTheServersNow() {
        assertEquals(1_000_000_000L - 1_800_000L, WorkOrderTiming.moment("2026-12-24 00:40:00", "2026-12-24 01:10:00", 1_000_000_000L))
        assertNull(WorkOrderTiming.moment(null, "2026-12-24 01:10:00", 5L))
        assertNull(WorkOrderTiming.moment("2026-12-24 00:40:00", null, 5L))
    }

    @Test fun theStartIsReadInTheServersForm() {
        val utc = ZoneId.of("UTC")
        assertEquals(0L, WorkOrderTiming.startMillis("1970-01-01 00:00:00", utc))
        assertEquals(90_000L, WorkOrderTiming.startMillis("1970-01-01T00:01:30", utc))
        assertNull(WorkOrderTiming.startMillis("yesterday", utc))
        assertNull(WorkOrderTiming.startMillis(null, utc))
    }
}
