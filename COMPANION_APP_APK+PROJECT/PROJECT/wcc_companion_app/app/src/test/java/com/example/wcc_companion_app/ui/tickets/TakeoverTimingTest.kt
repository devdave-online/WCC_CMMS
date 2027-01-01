package com.example.wcc_companion_app.ui.tickets

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.LocalDateTime

/** The app's copy of inc/ticket_report_floor.php — every case is one the server decides the same way. */
class TakeoverTimingTest {

    private fun at(s: String): LocalDateTime = LocalDateTime.parse(s)

    // ── reportedAt: wcc_ticket_reported_ts() ──

    @Test fun reportDateAndTime() =
        assertEquals(at("2026-10-17T09:17:34"), TakeoverTiming.reportedAt("2026-10-17", "09:17:34"))

    @Test fun timeWithoutSeconds() =
        assertEquals(at("2026-10-17T09:17"), TakeoverTiming.reportedAt("2026-10-17", "09:17"))

    @Test fun singleDigitHour() =
        assertEquals(at("2026-10-17T09:05"), TakeoverTiming.reportedAt("2026-10-17", "9:05"))

    @Test fun singleDigitHourWithSeconds() =
        assertEquals(at("2026-10-17T09:05:30"), TakeoverTiming.reportedAt(" 2026-10-17 ", " 9:05:30 "))

    @Test fun missingTimeIsMidnight() =
        assertEquals(at("2026-10-17T00:00"), TakeoverTiming.reportedAt("2026-10-17", null))

    @Test fun malformedTimeIsMidnight() =
        assertEquals(at("2026-10-17T00:00"), TakeoverTiming.reportedAt("2026-10-17", "quarter past nine"))

    @Test fun impossibleTimeHasNoFloor() =
        assertNull(TakeoverTiming.reportedAt("2026-10-17", "25:00"))

    @Test fun missingDateHasNoFloor() {
        assertNull(TakeoverTiming.reportedAt(null, "09:17"))
        assertNull(TakeoverTiming.reportedAt("", "09:17"))
    }

    @Test fun zeroDateHasNoFloor() =
        assertNull(TakeoverTiming.reportedAt("0000-00-00", "09:17"))

    @Test fun datetimeInTheDateFieldHasNoFloor() =
        // The server's pattern is a bare Y-m-d; a created_at-shaped value is not a report date.
        assertNull(TakeoverTiming.reportedAt("2026-10-17 09:17:34", null))

    // ── startsBeforeReport: wcc_action_starts_before_report(), minute precision ──

    @Test fun sameMinuteIsAccepted() =
        // REST-created tickets carry seconds: a 09:17 start on a 09:17:34 report is the same minute.
        assertFalse(TakeoverTiming.startsBeforeReport(at("2026-10-17T09:17"), at("2026-10-17T09:17:34")))

    @Test fun earlierMinuteIsRefused() =
        assertTrue(TakeoverTiming.startsBeforeReport(at("2026-10-17T09:16:59"), at("2026-10-17T09:17")))

    @Test fun laterStartIsAccepted() =
        assertFalse(TakeoverTiming.startsBeforeReport(at("2026-10-17T10:00"), at("2026-10-17T09:17")))

    @Test fun noReportNoRefusal() =
        assertFalse(TakeoverTiming.startsBeforeReport(at("2000-01-01T00:00"), null))

    // ── defaultStart: the form must not open on a start the server will refuse ──

    private val now = at("2026-10-17T12:00")

    @Test fun freshTicketDefaultsToReportTime() {
        val reported = at("2026-10-17T11:50")
        val start = TakeoverTiming.defaultStart(now, reported, end = now)
        assertEquals(reported, start)
        assertFalse(TakeoverTiming.startsBeforeReport(start, reported))
    }

    @Test fun olderTicketDefaultsToThirtyMinutesAgo() =
        assertEquals(at("2026-10-17T11:30"), TakeoverTiming.defaultStart(now, at("2026-10-17T08:00"), end = now))

    @Test fun noReportDefaultsToThirtyMinutesAgo() =
        assertEquals(at("2026-10-17T11:30"), TakeoverTiming.defaultStart(now, null, end = now))

    @Test fun reportInTheFutureNeverPassesTheEnd() =
        // Clock skew: the report is stamped ahead of this phone. Start = end keeps the duration at 0, not negative.
        assertEquals(now, TakeoverTiming.defaultStart(now, at("2026-10-17T12:03"), end = now))

    // ── label ──

    @Test fun labelShowsTimeForToday() =
        assertEquals("09:17", TakeoverTiming.label(at("2026-10-17T09:17:34"), LocalDate.parse("2026-10-17")))

    @Test fun labelShowsDateForAnotherDay() =
        assertTrue(TakeoverTiming.label(at("2026-10-16T22:05"), LocalDate.parse("2026-10-17")).endsWith("22:05"))
}
