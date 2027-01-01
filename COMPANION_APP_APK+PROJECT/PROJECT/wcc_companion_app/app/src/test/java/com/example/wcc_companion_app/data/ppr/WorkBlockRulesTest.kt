package com.example.wcc_companion_app.data.ppr

import com.example.wcc_companion_app.data.sync.OutboxRules
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.LocalDateTime

/**
 * CA-21: David's WorkBlock choices (CA-34, 22 Oct) and the server's own rules, on the server's real X-07 blocks
 * (src/test/resources/x07: x07_wb_1 Line 1 / Bracket, x07_wb_2 Line 2 / Housing, both closed on 19 Oct AM by
 * supervisor001 = user 312).
 */
class WorkBlockRulesTest {

    private fun closed(): List<JsonObject> {
        val text = javaClass.classLoader!!.getResource("x07/ppr_handoff_19_am.json")!!.readText(Charsets.UTF_8)
        return JsonParser.parseString(text).asJsonObject["closed"].asJsonArray.map { it.asJsonObject.deepCopy() }
    }
    private fun line1() = closed().filter { it.text("lineId") == "line_0a7b3f1f654d" }
    private val shiftStart = LocalDateTime.parse("2026-10-19T06:00")

    @Test fun aNewBlockStartsAtThisShiftsLastCloseOnTheLine() {
        val p = WorkBlockStart.plan(shiftStart, line1(), productId = "prod_eaa13c11581b")
        assertEquals(LocalDateTime.parse("2026-10-19T14:00"), p.startAt)       // x07_wb_1 closed at 14:00
        assertFalse("same product - no changeover asked", p.productChange)
    }

    @Test fun anotherProductIsAProductChangeThatAsksTheChangeover() {
        val p = WorkBlockStart.plan(shiftStart, line1(), productId = "prod_7981db3417e4")
        assertTrue(p.productChange)
        assertEquals("prod_eaa13c11581b", p.previousProductId)
    }

    @Test fun noCloseYetStartsAtTheShiftStart() {
        val p = WorkBlockStart.plan(shiftStart, emptyList(), productId = "prod_eaa13c11581b")
        assertEquals(shiftStart, p.startAt)
        assertFalse(p.productChange)
        val openOrVoided = line1().map { it.deepCopy().apply { addProperty("status", "open") } } +
            line1().map { it.deepCopy().apply { addProperty("voided", true) } }
        assertEquals("open or voided blocks do not count", shiftStart, WorkBlockStart.plan(shiftStart, openOrVoided, "x").startAt)
        assertEquals(LocalDateTime.parse("2026-10-21T22:00"), WorkBlockStart.shiftStart(LocalDate.parse("2026-10-21"), "22:00:00"))
    }

    @Test fun theChangeoverGoesInTheHourThatHoldsTheStart() {
        val slot = WorkBlockStart.slotHolding(line1().single(), LocalDateTime.parse("2026-10-19T08:30"))
        assertEquals("2026-10-19 08:00:00", slot?.text("hourStart"))
        assertNull(WorkBlockStart.slotHolding(line1().single(), LocalDateTime.parse("2026-10-19T15:00")))
        assertNull("before the first hour", WorkBlockStart.slotHolding(line1().single(), LocalDateTime.parse("2026-10-19T05:30")))
    }

    @Test fun anHourSentMoreThan20MinutesAfterItEndedGetsTheHint() {
        assertFalse(BackfillHint.willBeMarked("2026-10-19 07:00:00", LocalDateTime.parse("2026-10-19T07:20")))
        assertTrue(BackfillHint.willBeMarked("2026-10-19 07:00:00", LocalDateTime.parse("2026-10-19T07:21")))
    }

    @Test fun aCloseCarriesTheMomentItWasPressed() {
        val b = WorkBlockClose.body("log_1", LocalDateTime.parse("2026-10-22T13:47:05"))
        assertEquals(mapOf("id" to "log_1", "action" to "close", "endAt" to "2026-10-22 13:47:05"), b)
    }

    @Test fun aCloseIsHeldWhileScrapIsNotExplainedPartByPart() {
        val b = line1().single()
        assertEquals(emptyList<String>(), WorkBlockClose.unexplainedScrap(b))
        val run = b.getAsJsonArray("hours")[2].asJsonObject.getAsJsonArray("segments")[0].asJsonObject
        run.addProperty("scrapQty", 2)
        run.add("scrapItems", JsonParser.parseString("""[{"qty":1,"codeId":"sc_dim","note":"burr"},{"qty":1,"codeId":"sc_vis","note":""}]"""))
        assertEquals(listOf("08:00–09:00"), WorkBlockClose.unexplainedScrap(b))
    }

    @Test fun hoursForABlockSomeoneElseClosedAreKeptAsNotDelivered() {
        val current = line1().single()                                           // closed by supervisor001 (312)
        val mine = WorkBlockOutcome.afterClosed(WorkBlockOutcome.WB_HOURS, current, myUserId = "202")
        assertEquals(OutboxRules.Verdict.REFUSED, mine.verdict)
        assertEquals("Not delivered - the block was closed by supervisor001.", mine.message)
        assertEquals("my own close, answer lost: done", OutboxRules.Verdict.SENT,
            WorkBlockOutcome.afterClosed(WorkBlockOutcome.WB_CLOSE, current, myUserId = "312").verdict)
        assertEquals("hours after my own close cannot go either", OutboxRules.Verdict.REFUSED,
            WorkBlockOutcome.afterClosed(WorkBlockOutcome.WB_HOURS, current, myUserId = "312").verdict)
        assertTrue(WorkBlockOutcome.isClosedRefusal(400, "Closed WorkBlocks cannot be edited"))
        assertEquals(OutboxRules.Verdict.REFUSED, WorkBlockOutcome.about(400, "Cannot modify voided WorkBlock")?.verdict)
        assertEquals(OutboxRules.Verdict.REFUSED, WorkBlockOutcome.about(404, "Log not found")?.verdict)
        assertNull(WorkBlockOutcome.about(503, "busy"))
    }

    /** PPR's 403s about the block are final; the sign-in's own 403s stay with the general rules (they pass). */
    @Test fun aBlockThatIsNotMineToChangeIsNotRetriedForever() {
        assertEquals(OutboxRules.Verdict.REFUSED,
            WorkBlockOutcome.about(403, "You cannot change a WorkBlock someone else opened (needs ppr.blocks.others)")?.verdict)
        assertEquals("Not delivered - This line is locked to another project",
            WorkBlockOutcome.about(403, "This line is locked to another project")?.message)
        assertEquals(OutboxRules.Verdict.REFUSED, WorkBlockOutcome.about(403, "You cannot change a WorkBlock that is not in your project")?.verdict)
        assertNull(WorkBlockOutcome.about(403, "This account must change its password first: sign in on the web."))
        assertNull(WorkBlockOutcome.about(403, "Permission denied: ppr.execute"))
        assertEquals("the general rule for that one", OutboxRules.Verdict.REFUSED,
            OutboxRules.classify(WorkBlockOutcome.WB_HOURS, 403, false, "Permission denied: ppr.execute").verdict)
    }

    @Test fun nowIsTheServersWallClockAndKeepsGoingOffline() {
        PprClock.restore(null)
        assertTrue(PprClock.observe("2026-10-22 22:00:00", phoneNowMs = 1_000_000L))
        assertEquals(LocalDateTime.parse("2026-10-22T22:01:30"), PprClock.now(phoneNowMs = 1_090_000L))
        assertFalse(PprClock.observe("not a time", phoneNowMs = 5L))
        assertEquals("a bad reading keeps the last offset", LocalDateTime.parse("2026-10-22T22:01:30"), PprClock.now(phoneNowMs = 1_090_000L))
    }
}
