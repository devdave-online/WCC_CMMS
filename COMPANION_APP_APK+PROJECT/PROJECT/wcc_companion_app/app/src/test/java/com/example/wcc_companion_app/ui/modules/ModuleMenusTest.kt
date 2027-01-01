package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.data.remote.models.PpclBreakdownDto
import com.example.wcc_companion_app.data.remote.models.PpclOosSummaryDto
import com.example.wcc_companion_app.data.remote.models.PprDayStatusDto
import com.example.wcc_companion_app.data.remote.models.PprHandoffDto
import com.example.wcc_companion_app.data.remote.models.PprScheduleDto
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-21 / CA-22: the new PPR and PPCL read menus. The dev database has no PPR or PPCL rows, so every
 * fixture copies the shape the server's serializer builds (file:line on each).
 */
class ModuleMenusTest {

    init { EnglishModuleText.install() }   // CA-17: module texts in English

    private fun json(s: String): JsonObject = JsonParser.parseString(s).asJsonObject
    private fun entries(items: List<ModuleRailItem>) = items.filterIsInstance<ModuleRailItem.Entry>()

    // ── PPR WorkBlocks: analytics.php?view=handoff open / closed rows (inc/ppr_core.php:3437-3493) ──

    private fun block(id: String, line: String, status: String, by: String, start: String, end: String? = null) = json(
        """{"id":"$id","lineId":"L-$line","lineName":"$line","productName":"Bracket","projectName":"P1","status":"$status",
            "startAt":"$start","endAt":${end?.let { "\"$it\"" } ?: "null"},"openedBy":"$by","openedByName":"User $by",
            "signedByName":${if (status == "closed") "\"Sup\"" else "null"},"goodQuantity":120,"scrapQuantity":3,
            "reworkQuantity":0,"uph":40.5}"""
    )

    @Test fun workBlocksListOpenFirstAndMarkMine() {
        val h = PprHandoffDto(
            closed = listOf(block("b1", "Line 1", "closed", "7", "2026-10-21 06:00:00", "2026-10-21 09:40:00")),
            open = listOf(block("b2", "Line 2", "open", "42", "2026-10-21 09:45:00"), block("b3", "Line 3", "open", "7", "2026-10-21 10:00:00")),
        )
        val rows = entries(ModuleRailItems.pprBlocks(h, myUserId = "42"))
        assertEquals(listOf("Line 2", "Line 3", "Line 1"), rows.map { it.title })     // open first, then closed
        assertEquals(listOf("OPEN", "OPEN", "CLOSED"), rows.map { it.badge })
        assertTrue(rows[0].highlight)
        assertTrue(rows[0].lines.contains("You opened it"))
        assertTrue(rows[0].lines.contains("Since 09:45"))
        assertFalse(rows[1].highlight)
        assertTrue(rows[1].lines.contains("Opened by User 7"))
        assertTrue(rows[2].lines.contains("06:00 – 09:40"))
        assertTrue(rows[2].lines.contains("Closed by Sup"))
        assertTrue(rows[2].lines.contains("Good 120 · scrap 3 · rework 0"))
    }

    /** CA-17: the card colour keys on [ModuleRailItem.Entry.status]; a translated badge must not change it. */
    @Test fun theStatusStaysLanguageFreeWhenTheBadgeIsTranslated() {
        ModuleText.install { _, _ -> "ÜBERSETZT" }
        try {
            val h = PprHandoffDto(
                closed = listOf(block("b1", "Line 1", "closed", "7", "2026-10-21 06:00:00", "2026-10-21 09:40:00")),
                open = listOf(block("b2", "Line 2", "open", "42", "2026-10-21 09:45:00")),
            )
            val blocks = entries(ModuleRailItems.pprBlocks(h, myUserId = "42"))
            assertEquals(listOf("ÜBERSETZT", "ÜBERSETZT"), blocks.map { it.badge })
            assertEquals(listOf("OPEN", "CLOSED"), blocks.map { it.status })
            val recs = entries(ModuleRailItems.ppclRecords(
                com.example.wcc_companion_app.data.remote.models.PpclRecordsDto(records = listOf(json("""{"id":"r1","overallStatus":"fail"}"""))),
                since = "2026-10-21",
            ))
            assertEquals("FAIL", recs.single().status)
            assertEquals("the result badge is translated too", "ÜBERSETZT", recs.single().badge)
            assertEquals("ÜBERSETZT", PpclRecordDetail.resultLabel("FAIL"))
            val yes = PpclRecordDetail.from(json("""{"parameterResults":[{"label":"Leak","type":"yesno","value":"Yes","status":"PASS"}]}"""))
            assertEquals("ÜBERSETZT", yes.sections.single().readings.single().value)
            assertEquals("PASS", yes.sections.single().readings.single().status)                // the colour key stays raw
        } finally {
            EnglishModuleText.install()
        }
    }

    @Test fun noWorkBlocksIsSaidPlainly() {
        val items = ModuleRailItems.pprBlocks(PprHandoffDto(open = emptyList(), closed = null), "42")
        assertTrue(items.single() is ModuleRailItem.Notice)
    }

    // ── PPR lines on this shift: schedule.php?action=dayStatus (inc/ppr_schedule.php:358-375) ──

    @Test fun onlyLinesRunningOnTheCurrentShiftAreListed() {
        val d = PprDayStatusDto(businessDate = "2026-10-21", lines = listOf(
            json("""{"id":"1","code":"L1","name":"Line 1","shifts":{"shift_am":{"status":"part_hit","source":"planner","expected":500,"good":200,"on":true},"shift_pm":{"status":"empty","expected":0,"good":0,"on":false}}}"""),
            json("""{"id":"2","code":"L2","name":"Line 2","shifts":{"shift_am":{"status":"empty","expected":0,"good":0,"on":false},"shift_pm":{"status":"upcoming","expected":300,"good":0,"on":true}}}"""),
            json("""{"id":"3","code":"L3","name":"Line 3","shifts":{"shift_am":{"status":"mismatch","expected":100,"good":60,"on":true}}}"""),
        ))
        val items = ModuleRailItems.pprLines(d, "shift_am", "Morning")
        val head = items.first() as ModuleRailItem.Stats
        assertEquals("2" to "Running" , head.stats[0].second to head.stats[0].first)
        val rows = entries(items)
        assertEquals(listOf("Line 1", "Line 3"), rows.map { it.title })            // Line 2 runs on the PM shift only
        assertTrue(rows[0].lines.contains("Plan met for some products"))
        assertTrue(rows[0].lines.contains("Plan 500 · closed 200"))
        assertTrue(rows[1].highlight)                                              // off plan
    }

    // ── PPR plan: schedule.php?businessDate&shiftId (inc/ppr_schedule.php:402-425) ──

    @Test fun thePlanPutsMyLineFirstAndSplitsItPerHour() {
        val s = PprScheduleDto(rows = listOf(
            json("""{"lineId":"1","lineCode":"L1","lineName":"Line 1","productId":"p1","productName":"Bracket","productCode":"BR","expectedQty":400,"sortOrder":0,"source":"planner","hourQty":[],"mixCuts":[],"notes":null}"""),
            json("""{"lineId":"2","lineCode":"L2","lineName":"Line 2","productId":"p2","productName":"Hinge","productCode":"HG","expectedQty":160,"sortOrder":0,"source":"planner","hourQty":[50,50,60],"mixCuts":[],"notes":"Rush order"}"""),
            json("""{"lineId":"3","lineCode":"L3","lineName":"Line 3","productId":"p3","productName":"Clip","productCode":"CL","expectedQty":90,"sortOrder":0,"source":"retro","hourQty":null,"mixCuts":[],"notes":null}"""),
        ))
        val rows = entries(ModuleRailItems.pprPlan(s, myLineId = "2"))
        assertEquals(listOf("Hinge", "Bracket", "Clip"), rows.map { it.title })
        assertEquals("YOUR LINE", rows[0].badge)
        assertTrue(rows[0].highlight)
        assertTrue(rows[0].lines.contains("Per hour: 50 · 50 · 60"))
        assertTrue(rows[0].lines.contains("Rush order"))
        assertNull(rows[1].badge)
        assertFalse(rows[1].lines.any { it.startsWith("Per hour") })              // no split given
        assertTrue(rows[2].lines.contains("Filled in after the shift"))
        assertTrue(entries(ModuleRailItems.pprPlan(PprScheduleDto(rows = emptyList()), null)).isEmpty())
    }

    // ── PPCL by line / by process: analytics.php (api/ppcl/analytics.php:77, 85, 126-133) ──

    @Test fun countsPerLineAndPerProcessWithPassRates() {
        val b = PpclBreakdownDto(
            summary = PpclOosSummaryDto(recordsScanned = 12, pass = 9, fail = 3),
            byLine = listOf(json("""{"lineId":"pl1","lineName":"Paint 1","total":10,"pass":8,"fail":2,"voided":0,"oos":2}"""),
                            json("""{"lineId":null,"lineName":null,"total":2,"pass":1,"fail":1,"voided":1,"oos":1}""")),
            byProcess = listOf(json("""{"processId":"pr1","processName":"Torque check","total":12,"pass":9,"fail":3,"oos":3}""")),
        )
        val lines = entries(ModuleRailItems.ppclBreakdown(b, byProcess = false, since = "2026-10-14"))
        assertEquals(listOf("Paint 1", "No line"), lines.map { it.title })
        assertEquals("80%", lines[0].badge)
        assertTrue(lines[0].lines.contains("10 records · 8 pass · 2 fail"))
        assertTrue(lines[1].lines.contains("1 voided"))
        val procs = entries(ModuleRailItems.ppclBreakdown(b, byProcess = true, since = "2026-10-14"))
        assertEquals("Torque check", procs.single().title)
        assertEquals("75%", procs.single().badge)
    }

    @Test fun aCountThatHitTheServersLimitIsFlagged() {
        val full = PpclBreakdownDto(summary = PpclOosSummaryDto(recordsScanned = 500, pass = 480, fail = 20), byLine = emptyList())
        assertTrue((ModuleRailItems.ppclBreakdown(full, false, "x").first() as ModuleRailItem.Stats).footnote!!.contains("500"))
        val part = PpclBreakdownDto(summary = PpclOosSummaryDto(recordsScanned = 499), byLine = emptyList())
        assertNull((ModuleRailItems.ppclBreakdown(part, false, "x").first() as ModuleRailItem.Stats).footnote)
    }

    // ── PPCL record detail: the registered payload (inc/ppcl_execute.php:1313-1400, readings 787-797) ──

    private val record = json("""{
        "id":"id_0a1b2c3d4e5f","recordNumber":"PPCL-00042","timestamp":"2026-10-21T10:15:00+03:00",
        "productionLineName":"Paint 1","filledBy":"Technician 001","registeredBy":"Technician 001",
        "batchOrLotNumber":"LOT-7","shift":"AM","notes":"","correctiveAction":"Re-torqued","overallStatus":"FAIL",
        "voided":false,"hierarchy":{"productName":"Hinge","processName":"Torque check"},
        "setResults":[{"setId":"set_0","setName":"Station A","overallStatus":"FAIL","filledBy":"Technician 001"},
                      {"setId":"set_1","setName":"Station B","overallStatus":"PASS","filledBy":"Operator 002"}],
        "parameterResults":[
          {"paramId":"t1","label":"Torque","type":"number","unit":"Nm","min":10,"max":12,"sampleCount":3,"samples":[12.5,12.4,12.6],
           "value":12.5,"status":"FAIL","comment":"","isSpecialCharacteristic":true,"setId":"set_0","setName":"Station A","lineOverrideApplied":false,
           "limitOverride":{"approved":true,"direction":"above","approvedByDisplayName":"Engineer 003","reason":"Within tool tolerance"}},
          {"paramId":"c1","label":"Visual OK","type":"yesno","value":"No","status":"FAIL","limitOverride":null,"setId":"set_0","setName":"Station A"},
          {"paramId":"k1","label":"Cap fitted","type":"checkbox","value":true,"status":"PASS","setId":"set_1","setName":"Station B"},
          {"paramId":"n1","label":"Gap","type":"number","unit":"mm","min":0.5,"max":null,"value":"","status":"N/A","setId":"set_1","setName":"Station B"}
        ]}""")

    @Test fun aRecordReadsAsHeaderPlusReadingsPerSet() {
        val d = PpclRecordDetail.from(record)
        assertEquals("Torque check", d.title)
        assertEquals("PPCL-00042", d.subtitle)
        assertEquals("FAIL", d.status)
        assertTrue(d.header.contains("Lot" to "LOT-7"))                     // batchOrLotNumber, not batchOrLot
        assertTrue(d.header.contains("Completed" to "2026-10-21 10:15"))    // timestamp - records carry no completedAt
        assertTrue(d.header.contains("Corrective action" to "Re-torqued"))
        assertFalse(d.header.any { it.first == "Registered by" })            // same person as filled by
        assertEquals(listOf("Station A", "Station B"), d.sections.map { it.name })
        assertEquals("Operator 002", d.sections[1].signedBy)

        val torque = d.sections[0].readings[0]
        assertEquals("12.5 Nm", torque.value)
        assertEquals("10 – 12 Nm", torque.limits)
        assertEquals("Samples: 12.5 · 12.4 · 12.6", torque.samples)
        assertEquals("Out of limits approved by Engineer 003 - Within tool tolerance", torque.outOfLimits)
        assertTrue(torque.special)

        val visual = d.sections[0].readings[1]
        assertEquals("No", visual.value)
        assertEquals("FAIL", visual.status)
        assertNull(visual.outOfLimits)                                      // a "No" is a fail, not out of limits

        assertEquals("Ticked", d.sections[1].readings[0].value)
        val gap = d.sections[1].readings[1]
        assertEquals("—", gap.value)
        assertEquals("≥ 0.5 mm", gap.limits)
    }

    /** CA-111 (web section 18): the story of a value that was out of its limits, in the server's order. */
    @Test fun aValuesHistoryReadsInOrder() {
        val d = PpclRecordDetail.from(json("""{"parameterResults":[
            {"label":"Torque","type":"number","unit":"Nm","value":9,"status":"PASS","historyMore":2,"history":[
              {"event":"reading","at":"2026-12-24T08:00:00+02:00","value":"12","unit":"Nm","status":"FAIL","direction":"above","min":0,"max":10,"again":false},
              {"event":"request","at":"2026-12-24T08:01:00+02:00","value":"12","unit":"Nm","requestId":7,"byUserId":"3","byName":"Operator 002","note":"Tool worn?"},
              {"event":"reject","at":"2026-12-24T08:05:00+02:00","value":"12","unit":"Nm","requestId":7,"byName":"Engineer 003","reason":"Change the tool","via":"queue"},
              {"event":"something_new","at":"2026-12-24T08:06:00+02:00","value":"12"},
              {"event":"reading","at":"2026-12-24T08:07:00+02:00","value":"11","unit":"Nm","status":"FAIL","min":0,"max":10,"again":false},
              {"event":"withdraw","at":"2026-12-24T08:08:00+02:00","value":"11","unit":"Nm","reason":"remeasured"},
              {"event":"reading","at":"2026-12-24T08:09:00+02:00","value":"9","unit":"Nm","status":"PASS","direction":null,"min":0,"max":10,"again":true}]},
            {"label":"Gap","type":"number","value":1,"status":"PASS"}]}"""))
        val (torque, gap) = d.sections[0].readings
        assertEquals(listOf(
            "Not OK: 12 Nm", "12 Nm sent to an engineer", "Rejected by Engineer 003: Change the tool", "Changed to 11 Nm: not OK",
            "The request for 11 Nm was withdrawn", "Measured again: 9 Nm, OK", "Values entered but not listed: 2",
        ), torque.history.map { it.text })
        assertEquals("Limits 0 – 10 Nm", torque.history[0].extra)
        assertEquals("2026-12-24 08:00", torque.history[0].at)
        assertEquals(ModuleText.data("Tool worn?"), torque.history[1].extra)
        assertEquals("measured again", torque.history[4].extra)
        assertEquals(listOf("FAIL", "ASK", "FAIL", "FAIL", null, "PASS", null), torque.history.map { it.tone })
        assertTrue("a value that was never out has none", gap.history.isEmpty())
    }

    /** CA-110 (web OP-111): the right to print records has a name, beside the right to see them. */
    @Test fun theRightToPrintRecordsHasAName() {
        assertEquals(listOf("View records", "Save records as PDF and send them to printers", "Void checklist records"),
            ModuleShift.abilities(listOf("ppcl.records.void", "ppcl.records.print", "ppcl.records.view"), "ppcl"))
    }

    @Test fun aRecordWithoutSetsOrReadingsStillOpens() {
        val d = PpclRecordDetail.from(json("""{"recordNumber":"PPCL-1","voided":true,"voidReason":"Wrong lot","overallStatus":"FAIL"}"""))
        assertTrue(d.voided)
        assertTrue(d.header.contains("Voided" to "Wrong lot"))
        assertTrue(d.sections.isEmpty())
    }
}
