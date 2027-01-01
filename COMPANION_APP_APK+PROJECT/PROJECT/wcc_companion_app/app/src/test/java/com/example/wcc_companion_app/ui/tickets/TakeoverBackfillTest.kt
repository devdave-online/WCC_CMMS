package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.ui.tickets.TakeoverTiming.StartCheck
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/** CA-30 / OP-71: the phone applies the server's backfill rules (inc/ticket_backfill.php), offline too. */
class TakeoverBackfillTest {

    private fun t(s: String) = LocalDateTime.parse(s)
    private val report = t("2026-10-21T10:00:30")

    @Test fun aStartBeforeTheReportMinuteNeedsAModeAndReason() {
        assertEquals(StartCheck.NeedsBackfill, TakeoverTiming.check(t("2026-10-21T09:50"), report, "none", null, null))
        assertEquals(StartCheck.Ok, TakeoverTiming.check(t("2026-10-21T10:00"), report, "none", null, null))   // same minute
        assertEquals(StartCheck.Ok, TakeoverTiming.check(t("2026-10-21T10:05"), report, null, null, null))
    }

    @Test fun theMachineLimitBlocksAStartBeforeItsPreviousClose() {
        val close = t("2026-10-21T08:30:45")
        val c = TakeoverTiming.check(t("2026-10-21T08:15"), report, "prev_close", "TK-17", close)
        assertEquals(StartCheck.BeforePreviousClose("TK-17", close), c)
        // the close minute itself and later are fine (still a backfill: before the report)
        assertEquals(StartCheck.NeedsBackfill, TakeoverTiming.check(t("2026-10-21T08:30"), report, "prev_close", "TK-17", close))
        // site / machine setting "none": no limit
        assertEquals(StartCheck.NeedsBackfill, TakeoverTiming.check(t("2026-10-21T08:15"), report, "none", "TK-17", close))
        // no earlier closed ticket: no limit
        assertEquals(StartCheck.NeedsBackfill, TakeoverTiming.check(t("2026-10-21T08:15"), report, "prev_close", null, null))
    }

    @Test fun aCloseAfterThisReportIsNotThePreviousCloseSoTheServerDecides() {
        // the machine's latest close happened after this ticket was reported: the server compares against an
        // earlier close the phone does not know, so the phone must not block
        val laterClose = t("2026-10-21T11:00")
        assertEquals(StartCheck.NeedsBackfill, TakeoverTiming.check(t("2026-10-21T09:00"), report, "prev_close", "TK-20", laterClose))
    }

    @Test fun theReasonIsOneTo200Characters() {
        assertFalse(TakeoverTiming.reasonValid("   "))
        assertTrue(TakeoverTiming.reasonValid("Paper log from the night shift"))
        assertTrue(TakeoverTiming.reasonValid("x".repeat(200)))
        assertFalse(TakeoverTiming.reasonValid("x".repeat(201)))
    }

    @Test fun theRefusalReadsLikeTheServers() {
        com.example.wcc_companion_app.ui.modules.EnglishModuleText.install()
        val m = TakeoverTiming.previousCloseMessage(StartCheck.BeforePreviousClose("TK-17", t("2026-10-21T14:05")))
        assertEquals("This repair cannot start before the previous repair on this machine was closed " +
            "(ticket TK-17, closed 2026-10-21 14:05). Start it at 14:05 or later, or correct the times.", m)
        assertEquals(t("2026-10-21T14:05:09"), TakeoverTiming.parseServerTime("2026-10-21 14:05:09"))
    }
}
