package com.example.wcc_companion_app.ui.rails

import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import java.time.LocalDate
import java.time.LocalDateTime

/** CA-27: the card facts read the server's fields in plain words. */
class RailTextTest {
    init { EnglishModuleText.install() }   // CA-17: the card facts in English

    private val now = LocalDateTime.of(2026, 10, 21, 10, 56)

    @Test fun reportedSaysTodayYesterdayOrTheDate() {
        assertEquals("Today 08:42", RailText.reported(LocalDateTime.of(2026, 10, 21, 8, 42), now))
        assertEquals("Yesterday 14:20", RailText.reported(LocalDateTime.of(2026, 10, 20, 14, 20), now))
        assertEquals("18 Oct 07:11", RailText.reported(LocalDateTime.of(2026, 10, 18, 7, 11), now).let { it?.replace("Oct.", "Oct") })
        assertNull(RailText.reported(null, now))
    }

    @Test fun openForCountsMinutesHoursDays() {
        assertEquals("14 m", RailText.openFor(now.minusMinutes(14), now))
        assertEquals("2 h 14 m", RailText.openFor(now.minusMinutes(134), now))
        assertEquals("1 d 3 h", RailText.openFor(now.minusHours(27), now))
        assertNull(RailText.openFor(now.plusMinutes(5), now))     // a clock that runs ahead never shows "-5 m"
        assertNull(RailText.openFor(null, now))
    }

    @Test fun dueDaysAreWordsNearToday() {
        val today = LocalDate.of(2026, 10, 21)
        assertEquals("Today", RailText.day("2026-10-21", today))
        assertEquals("Tomorrow", RailText.day("2026-10-22 06:00:00", today))
        assertEquals("Yesterday", RailText.day("2026-10-20", today))
        assertNull(RailText.day("0000-00-00", today))
        assertNull(RailText.day(null, today))
    }

    @Test fun placeSkipsBlanks() {
        assertEquals("DEV Plant 1 · CNC Line 01", RailText.place("DEV Plant 1", "CNC Line 01", null))
        assertEquals("", RailText.place(null, " ", ""))
    }

    @Test fun hoursReadNaturally() {
        assertEquals("2.5 h", RailText.hours(2.5).let { it?.replace(',', '.') })
        assertEquals("1 h", RailText.hours(1.0))
        assertNull(RailText.hours(0.0))
    }
}
