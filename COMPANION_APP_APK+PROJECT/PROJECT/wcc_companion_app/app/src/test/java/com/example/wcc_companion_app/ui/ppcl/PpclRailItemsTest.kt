package com.example.wcc_companion_app.ui.ppcl

import com.example.wcc_companion_app.data.ppcl.PpclReading
import com.example.wcc_companion_app.data.ppcl.PpclRequest
import com.example.wcc_companion_app.data.ppcl.PpclRun
import com.example.wcc_companion_app.data.ppcl.PpclStore
import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import com.example.wcc_companion_app.ui.modules.ModuleRailItem
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-22: the PPCL entry menus - Checklists (start + this phone's drafts) and Approvals (the engineer's queue, the
 * operator's own requests, web X-10). The configurations are the real X-07 store.php answer.
 */
class PpclRailItemsTest {

    init { EnglishModuleText.install() }

    private val store = PpclStore.parse(JsonParser.parseString(
        javaClass.classLoader!!.getResource("x07/ppcl_store.json")!!.readText(Charsets.UTF_8)).asJsonObject)!!

    private fun run(id: String, at: String, vararg r: Pair<Pair<String, String>, PpclReading>) =
        r.fold(PpclRun(id, "x07_cfg1", "x07_la", LocalDateTime.parse(at), shift = "Day")) { acc, (k, v) -> acc.with(k.first, k.second, v) }

    private fun req(id: Long, status: String, expires: String? = "2026-10-28 22:00:00", escalated: Boolean = false, canDecide: Boolean = true,
                    requested: String = "2026-10-28 14:00:00", process: String = "x07_cfg1", line: String = "x07_la") = PpclRequest(
        id = id, status = status, attempt = 1, requestedAt = requested, expiresAt = expires, escalated = escalated, requesterName = "Tech One",
        processId = process, processName = "X07 Torque check", lineId = line, lineName = "X07 Line A", setId = "s1", setName = "Set 1",
        paramId = "p_num", paramLabel = "Torque", value = "12", valueDisplay = "12", min = 0.0, max = 10.0, unit = "Nm", direction = "above",
        mustSign = false, note = "re-measured", firstRejection = null, canDecide = canDecide,
        decidedByName = if (status == "pending") null else "Eng One", decidedAt = null, decisionReason = if (status == "pending") null else "ok for now",
        withdrawReason = null,
    )

    private fun entries(items: List<ModuleRailItem>) = items.filterIsInstance<ModuleRailItem.Entry>()

    @Test fun theStartCardNeedsExecuteAndTheNewestDraftComesFirst() {
        val old = run("ca-old", "2026-10-28T08:00:00")
        val new = run("ca-new", "2026-10-28T13:00:00")
        val items = PpclRailItems.checklists(store, listOf(old, new), emptySet(), emptyList(), canStart = true)
        assertEquals(listOf(PpclRailItems.START, "ppcl-draft-ca-new", "ppcl-draft-ca-old"), items.map { it.key })

        val noRight = PpclRailItems.checklists(store, emptyList(), emptySet(), emptyList(), canStart = false)
        assertTrue("nothing to start or continue says why", noRight.single() is ModuleRailItem.Notice)
        assertEquals("a draft is still shown without the right", listOf("ppcl-draft-ca-old"),
            PpclRailItems.checklists(store, listOf(old), emptySet(), emptyList(), canStart = false).map { it.key })
    }

    /** CA-67: a checklist the server refused says so on its card, with the reason, and how to go on. */
    @Test fun aRefusedChecklistSaysSoWithTheServersReasonAndHowToGoOn() {
        val r = run("ca-ref", "2026-10-28T13:05:00")
        val why = "Fill it in again against the current revision."
        val c = entries(PpclRailItems.checklists(store, listOf(r), emptySet(), emptyList(), canStart = true, refused = mapOf("ca-ref" to why)))
            .single { it.key == "ppcl-draft-ca-ref" }
        assertEquals("REFUSED", c.badge)
        assertTrue(c.lines.toString(), c.lines.contains("Correct it and register again."))
        assertTrue(c.lines.toString(), c.lines.contains(why))
        val again = PpclRailItems.draft(store, r, queued = true, mine = emptyList(), refused = true, why = why)
        assertFalse("registered again: it waits, the refusal is gone", again.lines.contains(why))
        assertEquals(c.status, "ESCALATED")
    }

    /** CA-67: the cards rebuild when a checklist joins the queue, leaves it or is refused - not on every send step. */
    @Test fun theCardsFollowTheQueueButNotEachSendStep() {
        val states = com.example.wcc_companion_app.data.ppcl.PpclRepository.Companion::queueStates
        assertEquals(setOf("ppcl:a|waiting"), states(listOf("ppcl:a|PENDING")))
        assertEquals("sending is still waiting", states(listOf("ppcl:a|PENDING")), states(listOf("ppcl:a|IN_FLIGHT")))
        assertEquals("a retry is still waiting", states(listOf("ppcl:a|PENDING")), states(listOf("ppcl:a|FAILED")))
        assertEquals(setOf("ppcl:a|refused"), states(listOf("ppcl:a|REFUSED")))
        assertTrue("sent: it leaves the cards' view", states(listOf("ppcl:a|SENT")).isEmpty())
        assertEquals("a key with a bar in it keeps its key", setOf("ppcl:x|y|refused"), states(listOf("ppcl:x|y|REFUSED")))
    }

    @Test fun aDraftCardSaysHowFarItIsAndWhatWaits() {
        val r = run("ca-1", "2026-10-28T13:05:00", ("s1" to "p_num") to PpclReading("12"), ("s1" to "p_yes") to PpclReading("Yes"))
        val c = PpclRailItems.draft(store, r, queued = false, mine = listOf(req(1, "pending"), req(2, "pending", line = "x07_lb")))
        assertEquals("X07 Torque check", c.title)
        assertEquals("X07 Line A (X07A)", c.subtitle)
        assertTrue(c.lines.toString(), c.lines.contains("2 of 3 values filled"))
        assertTrue(c.lines.toString(), c.lines.contains("1 out of limits"))
        assertTrue("only this line's requests count", c.lines.contains("1 waiting for an engineer"))
        assertEquals("WAITING", c.badge); assertEquals("PENDING", c.status); assertTrue(c.highlight)

        val partSamples = run("ca-3", "2026-10-28T13:05:00", ("s1" to "p_num") to PpclReading("8"), ("s2" to "p_samp") to PpclReading(samples = listOf("1.3")))
        assertTrue("one sample of three is not a filled value",
            PpclRailItems.draft(store, partSamples, queued = false, mine = emptyList()).lines.contains("1 of 3 values filled"))
        val fresh = PpclRailItems.draft(store, run("ca-2", "2026-10-28T13:05:00"), queued = false, mine = emptyList())
        assertEquals("DRAFT", fresh.badge); assertEquals("OPEN", fresh.status)
    }

    @Test fun aRegisteredDraftWaitingToSendIsNotOfferedForEditing() {
        val r = run("ca-1", "2026-10-28T13:05:00", ("s1" to "p_num") to PpclReading("12"))
        val c = PpclRailItems.draft(store, r, queued = true, mine = listOf(req(1, "pending")))
        assertEquals("SENDING", c.badge); assertEquals("IN PROGRESS", c.status); assertFalse(c.highlight)
        assertTrue(c.lines.contains("Registered - waiting in the sync queue"))
        assertFalse(c.lines.any { it.contains("values filled") || it.contains("waiting for an engineer") })
    }

    @Test fun theEngineerSeesTheQueueSoonestToExpireFirstThenTheirOwnRequests() {
        val queue = listOf(req(10, "pending", expires = "2026-10-28 22:00:00"), req(11, "pending", expires = "2026-10-28 18:00:00", escalated = true))
        val mine = listOf(req(20, "approved", requested = "2026-10-28 09:00:00"), req(21, "pending", requested = "2026-10-28 08:00:00"))
        val items = PpclRailItems.approvals(queue, readOnly = false, queueFailed = false, mine = mine)
        assertEquals(listOf("ppcl-q-11", "ppcl-q-10", "ppcl-mine-21", "ppcl-mine-20"), items.map { it.key })
        val e = entries(items)
        assertEquals("ESCALATED", e[0].badge); assertEquals("ESCALATED", e[0].status)
        assertEquals("Torque: 12 Nm", e[1].title)
        assertTrue(e[1].lines.toString(), e[1].lines.containsAll(listOf("Limits: 0 – 10 Nm", "Asked by Tech One at 14:00", "Valid until 22:00", "“re-measured”")))
        assertEquals("APPROVED", e[3].badge); assertTrue(e[3].lines.contains("Eng One: ok for now"))
        assertFalse("the operator's own card does not repeat who asked", e[2].lines.any { it.startsWith("Asked by") })
    }

    @Test fun anEmptyOrUnreadableQueueIsSaidAndAReaderIsToldTheyCannotDecide() {
        assertEquals(listOf("ppcl-q-none"), PpclRailItems.approvals(emptyList(), false, false, emptyList()).map { it.key })
        val failed = PpclRailItems.approvals(null, false, queueFailed = true, mine = emptyList())
        assertTrue((failed.single() as ModuleRailItem.Notice).isError)
        assertEquals("my own request on the queue I can see is not shown twice", listOf("ppcl-q-1", "ppcl-mine-2"),
            PpclRailItems.approvals(listOf(req(1, "pending")), readOnly = true, queueFailed = false, mine = listOf(req(1, "pending"), req(2, "approved"))).map { it.key })
        assertEquals("not an approver, no requests", listOf("ppcl-mine-none"), PpclRailItems.approvals(null, false, false, emptyList()).map { it.key })
        val reader = entries(PpclRailItems.approvals(listOf(req(1, "pending", canDecide = false)), readOnly = true, queueFailed = false, mine = emptyList())).single()
        assertTrue(reader.lines.contains("You can see the queue; deciding needs the approve permission."))
        assertFalse(reader.highlight)
        assertEquals("REJECTED", PpclRailItems.request(req(3, "rejected"), PpclRailItems.MINE, false, true).badge)
        assertEquals("FAIL", PpclRailItems.request(req(3, "rejected"), PpclRailItems.MINE, false, true).status)
    }
}
