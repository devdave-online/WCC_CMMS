package com.example.wcc_companion_app.data.ppr

import com.google.gson.Gson
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-42: the gaps between the phone's WorkBlock entry and the web's Hour board, closed (David 28 Oct: "locked it").
 * Whose block, the hour's product, finds past the 50th part, the start time, the schedule's plan, unsent plan +
 * remarks, and until when an unsent hour still counts as on time.
 */
class WorkBlockGapsTest {

    private fun block(openedBy: String, projectId: String? = "proj_a") = JsonParser.parseString(
        """{"id":"log_1","status":"open","openedBy":"$openedBy"${projectId?.let { ",\"projectId\":\"$it\"" } ?: ""},"productId":"prod_a",
           "hours":[{"hourStart":"2026-10-28 07:00:00","hourEnd":"2026-10-28 08:00:00","segments":[{"type":"run","productId":"prod_a"}]}]}"""
    ).asJsonObject

    // ── whose block (inc/ppr_core.php ppr_actor_can_mutate_workblock) ──

    @Test fun aColleaguesBlockIsOnlyForThoseWhoMayContinueOthers() {
        assertTrue("my own block", WorkBlockAccess.canChange(block("u1"), "u1", emptySet(), null))
        assertFalse("a colleague's block", WorkBlockAccess.canChange(block("u2"), "u1", setOf("ppr.execute"), null))
        assertTrue("shift handover right", WorkBlockAccess.canChange(block("u2"), "u1", setOf("ppr.blocks.others"), null))
        assertTrue("a supervisor: any block", WorkBlockAccess.canChange(block("u2", projectId = "proj_x"), "u1", setOf("ppr.supervise"), setOf("proj_a")))
    }

    @Test fun aProjectTheyDoNotWorkInIsNeverTheirs() {
        assertFalse("even with the handover right", WorkBlockAccess.canChange(block("u2", "proj_x"), "u1", setOf("ppr.blocks.others"), setOf("proj_a")))
        assertFalse("even their own", WorkBlockAccess.canChange(block("u1", "proj_x"), "u1", emptySet(), setOf("proj_a")))
        assertTrue("null = every project", WorkBlockAccess.canChange(block("u2", "proj_x"), "u1", setOf("ppr.blocks.others"), null))
    }

    @Test fun aBlockWithoutAProjectIsOnlyItsOpeners() {
        assertTrue(WorkBlockAccess.canChange(block("u1", projectId = null), "u1", emptySet(), setOf("proj_a")))
        assertFalse(WorkBlockAccess.canChange(block("u2", projectId = null), "u1", setOf("ppr.blocks.others"), null))
        assertFalse("who I am not known", WorkBlockAccess.canChange(block("u1"), null, emptySet(), null))
    }

    // ── the hour's own product ──

    @Test fun anHourCanRunAnotherProductOfTheProject() {
        val r = WorkBlockSave.build(block("u1"), listOf(HourEntry("2026-10-28 07:00:00", productId = "prod_b", good = 30.0)),
            emptyList(), emptySet(), setOf("prod_a", "prod_b"), LocalDateTime.parse("2026-10-28T09:00"), canFillAhead = false)
        val hour = Gson().toJsonTree((r as SaveResult.Ok).body).asJsonObject.getAsJsonArray("hours")[0].asJsonObject
        assertEquals("prod_b", hour.text("productId"))
        assertEquals("prod_b", hour.getAsJsonArray("segments")[0].asJsonObject.text("productId"))
        assertEquals("not the project's: refused as the page does", SaveResult.Refused(SaveRefusal.PRODUCT),
            WorkBlockSave.build(block("u1"), listOf(HourEntry("2026-10-28 07:00:00", productId = "prod_z")),
                emptyList(), emptySet(), setOf("prod_a", "prod_b"), LocalDateTime.parse("2026-10-28T09:00"), canFillAhead = false))
    }

    // ── scrap finds past the 50th part ──

    @Test fun partsAfterTheFiftiethShareOneCategoryAndIssue() {
        val typed = (1..50).map { ScrapFind("sc_$it", "issue $it") }
        val rest = ScrapFind("sc_dim", "burr")
        val all = ScrapFinds.expand(typed, kept = emptyList(), parts = 60, rest = rest)
        assertEquals(60, all.size)
        assertEquals(typed, all.take(50))
        assertEquals(List(10) { rest }, all.drop(50))
        assertEquals("fewer parts: only those", typed.take(3), ScrapFinds.expand(typed, emptyList(), 3, rest))
    }

    @Test fun partsAfterTheFiftiethKeepWhatTheyHadUntilTheGroupIsSet() {
        val kept = (1..55).map { ScrapFind("sc_$it", "kept $it") }
        assertEquals(kept.drop(50), ScrapFinds.expand(kept.take(50), kept, 55, rest = null).drop(50))
        assertNull("they differ: no shared group to show", ScrapFinds.sharedRest(kept))
        val same = List(50) { ScrapFind("a", "x") } + List(5) { ScrapFind("sc_dim", "burr", at = "2026-10-28 07:5$it:00") }
        assertEquals("the same category and issue, whatever the times", ScrapFind("sc_dim", "burr"), ScrapFinds.sharedRest(same))
    }

    @Test fun sixtyExplainedPartsMakeSixtyFindsForTheServer() {
        val finds = ScrapFinds.expand((1..50).map { ScrapFind("sc_dim", "p$it") }, emptyList(), 60, ScrapFind("sc_dim", "rest"))
        val r = WorkBlockSave.build(block("u1"), listOf(HourEntry("2026-10-28 07:00:00", scrap = 60.0, finds = finds)),
            emptyList(), setOf("sc_dim"), setOf("prod_a"), LocalDateTime.parse("2026-10-28T09:00"), canFillAhead = false)
        val items = Gson().toJsonTree((r as SaveResult.Ok).body).asJsonObject.getAsJsonArray("hours")[0].asJsonObject
            .getAsJsonArray("segments")[0].asJsonObject.getAsJsonArray("scrapItems")
        assertEquals(60, items.size())
        assertEquals("rest", items[59].asJsonObject.text("note"))
    }

    // ── the start: typed, suggested, scheduled ──

    @Test fun theStartIsTypedAsTheFormShowsIt() {
        val at = LocalDateTime.parse("2026-10-28T12:35")
        assertEquals("2026-10-28 12:35", WorkBlockStart.shown(at))
        assertEquals(at, WorkBlockStart.typed(" 2026-10-28 12:35 "))
        assertEquals("with seconds too", at, WorkBlockStart.typed("2026-10-28 12:35:00"))
        assertNull(WorkBlockStart.typed("12:35"))
        assertNull(WorkBlockStart.typed("2026-13-28 12:35"))
    }

    @Test fun theSchedulesPlanForTheLineInThePlannersOrder() {
        val rows = JsonParser.parseString("""[
            {"lineId":"l1","productId":"p2","productCode":"HSG","productName":"Housing","expectedQty":240,"sortOrder":2},
            {"lineId":"l1","productId":"p1","productCode":"BRK","productName":"Bracket","expectedQty":400,"sortOrder":1},
            {"lineId":"l2","productId":"p1","expectedQty":99,"sortOrder":0},
            {"lineId":"l1","productId":"p9","expectedQty":10,"sortOrder":3}]""").asJsonArray.map { it.asJsonObject }
        val s = WorkBlockStart.scheduled(rows, "l1", productIds = setOf("p1", "p2"))
        assertEquals(listOf("p1", "p2"), s.map { it.productId })
        assertEquals(WorkBlockStart.Scheduled("p1", 400.0, "BRK · Bracket"), s.first())
    }

    // ── what is still on the phone ──

    @Test fun anUnsentPlanAndRemarksShowAsTheBlocks() {
        val unsent = Gson().toJsonTree(mapOf("id" to "log_1", "action" to "update", "planQuantity" to 400.0, "remarks" to "die change at 10")).asJsonObject
        val view = WorkBlockView.withUnsent(block("u1"), listOf(unsent))
        assertEquals(400.0, view.get("planQuantity").asDouble, 0.0)
        assertEquals("die change at 10", view.text("remarks"))
        assertTrue(view.flag("unsentHeader"))
        assertFalse("the server's copy is not changed", block("u1").has("remarks"))
    }

    @Test fun anUnsentHourIsOnTimeUntilTwentyMinutesAfterItEnds() {
        assertEquals(LocalDateTime.parse("2026-10-28T08:20"), BackfillHint.deadline("2026-10-28 08:00:00"))
        assertNull(BackfillHint.deadline(null))
    }
}
