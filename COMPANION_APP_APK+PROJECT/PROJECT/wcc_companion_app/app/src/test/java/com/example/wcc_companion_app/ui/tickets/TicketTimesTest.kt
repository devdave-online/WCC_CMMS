package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.data.remote.models.TicketActionDto
import java.time.LocalDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** CA-55 / web OP-95: when real work on a ticket started, as the web reads it (inc/kpi.php wcc_kpi_first_work_start). */
class TicketTimesTest {

    private fun entry(start: String?, end: String?, rootCause: String? = null, action: String? = null) =
        TicketActionDto(action_start = start, action_end = end, root_cause = rootCause, action_taken = action)

    @Test fun theEarliestRealEntry() {
        val actions = listOf(
            entry("2026-11-11 10:00:00", "2026-11-11 10:30:00"),
            entry("2026-11-11 09:15:00", "2026-11-11 09:45:00"),
        )
        assertEquals(LocalDateTime.of(2026, 11, 11, 9, 15), TicketTimes.firstWorkStart(actions))
    }

    @Test fun aHoldIsNotWork() {
        val actions = listOf(
            entry("2026-11-11 08:00:00", "2026-11-11 08:00:00", rootCause = "On Hold"),
            entry("2026-11-11 08:05:00", "2026-11-11 08:05:00", action = "Parts ordered - PLACED ON HOLD"),
            entry("2026-11-11 11:00:00", "2026-11-11 11:20:00"),
        )
        assertEquals(LocalDateTime.of(2026, 11, 11, 11, 0), TicketTimes.firstWorkStart(actions))
    }

    @Test fun anUnusableEntryCountsNowhere() {
        val actions = listOf(
            entry(null, "2026-11-11 08:00:00"),
            entry("2026-11-11 08:00:00", null),
            entry("0000-00-00 00:00:00", "2026-11-11 08:00:00"),
            entry("2026-11-11 09:00:00", "2026-11-11 08:00:00"),   // ends before it starts
        )
        assertNull(TicketTimes.firstWorkStart(actions))
    }

    @Test fun nobodyHasWorkedYet() {
        assertNull(TicketTimes.firstWorkStart(emptyList()))
    }

    @Test fun theEnteredTimeReads() {
        assertEquals(LocalDateTime.of(2026, 11, 11, 7, 5, 30), TicketTimes.parse("2026-11-11 07:05:30"))
        assertEquals(LocalDateTime.of(2026, 11, 11, 7, 5, 30), TicketTimes.parse("2026-11-11T07:05:30"))
        assertNull(TicketTimes.parse("0000-00-00 00:00:00"))
        assertNull(TicketTimes.parse(""))
    }
}
