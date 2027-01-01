package com.example.wcc_companion_app.data.ppr

import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-21: the phone builds what the PPR Hour board builds (inc/ppr_logs.php:1801-1931) and refuses what it refuses.
 * The block is the server's real X-07 WorkBlock x07_wb_1 (src/test/resources/x07, as served 2026-10-21),
 * re-opened in memory.
 */
class WorkBlockSaveTest {

    private fun block(status: String = "open"): JsonObject {
        val text = javaClass.classLoader!!.getResource("x07/ppr_handoff_19_am.json")!!.readText(Charsets.UTF_8)
        val b = JsonParser.parseString(text).asJsonObject["closed"].asJsonArray[0].asJsonObject.deepCopy()
        b.addProperty("status", status)
        return b
    }

    private val dt = listOf(ReasonCode("dt_eqp", "EQP", "Equipment / breakdown"), ReasonCode("dt_mat", "MAT", "Waiting material"))
    private val scrapCodes = setOf("sc_dim", "sc_vis")
    private val afterShift = LocalDateTime.parse("2026-10-19T15:00")

    private fun save(vararg h: HourEntry, log: JsonObject = block(), now: LocalDateTime = afterShift, ahead: Boolean = false) =
        WorkBlockSave.build(log, h.toList(), dt, scrapCodes, setOf("prod_7981db3417e4"), now, ahead)

    @Suppress("UNCHECKED_CAST")
    private fun hours(r: SaveResult) = (r as SaveResult.Ok).body["hours"] as List<Map<String, Any?>>
    @Suppress("UNCHECKED_CAST")
    private fun segs(h: Map<String, Any?>) = h["segments"] as List<Map<String, Any?>>

    @Test fun theBodyIsTheOneThePageBuilds() {
        val r = save(HourEntry("2026-10-19 06:00:00", good = 50.0, changeoverMin = 5.0, downtimeMin = 10.0, downtimeCodeId = "dt_mat", note = "material late"))
        val body = (r as SaveResult.Ok).body
        assertEquals("update", body["action"])                    // no action = CLOSE on the API
        assertEquals("x07_wb_1", body["id"])
        val h = hours(r).single()
        assertEquals("2026-10-19 07:00:00", h["hourEnd"])          // without it the API drops the hour, 200
        assertEquals("warn", h["flag"])                            // echoed: left out, it would be reset
        assertEquals("material late", h["note"])
        val s = segs(h)
        assertEquals(listOf("run", "changeover", "downtime"), s.map { it["type"] })
        assertEquals(50.0, s[0]["quantity"])
        assertEquals("prod_eaa13c11581b", s[0]["productId"])
        assertEquals(300, s[1]["durationSec"])
        assertEquals(mapOf("type" to "downtime", "codeId" to "dt_mat", "code" to "MAT", "name" to "Waiting material",
            "durationSec" to 600, "note" to ""), s[2])
    }

    /** CA-105 (web P3-283): 08:00 has 55 working minutes - its block's server took a 5-minute break out. */
    @Test fun changeoverAndStopsMustFitTheHoursWorkingTime() {
        fun eight(co: Double, stop: Double, good: Double = 1.0) =
            save(HourEntry("2026-10-19 08:00:00", good = good, changeoverMin = co, downtimeMin = stop, downtimeCodeId = "dt_eqp"))
        assertTrue("exactly full is fine", eight(25.0, 30.0) is SaveResult.Ok)
        assertEquals(SaveResult.Refused(SaveRefusal.OVER_HOUR, "08:00–09:00", entered = 56, working = 55), eight(25.0, 30.5))
        assertTrue("a full hour has 60", save(HourEntry("2026-10-19 06:00:00", changeoverMin = 30.0, downtimeMin = 30.0, downtimeCodeId = "dt_mat")) is SaveResult.Ok)
    }

    @Test fun anHourThatStandsOrHasNoWorkingTimeIsLeftToTheServer() {
        val log = block()
        val slot = log.getAsJsonArray("hours")[2].asJsonObject
        slot.addProperty("availableSeconds", 600)                // stored with a 15-minute stop
        val asStored = WorkBlockSave.entryOf(slot)
        assertTrue("saved as it stands", save(asStored, log = log) is SaveResult.Ok)
        assertEquals(SaveRefusal.OVER_HOUR, (save(asStored.copy(good = 28.0), log = log) as SaveResult.Refused).why)
        slot.remove("availableSeconds")
        assertTrue("no working time sent", save(asStored.copy(downtimeMin = 60.0, changeoverMin = 60.0), log = log) is SaveResult.Ok)
    }

    @Test fun aStoredStopIsReplacedOrDroppedLikeThePage() {
        // 08:00 holds run 27 + downtime 900 s (dt_eqp)
        val kept = segs(hours(save(HourEntry("2026-10-19 08:00:00", good = 27.0, downtimeMin = 20.0, downtimeCodeId = "dt_eqp"))).single())
        assertEquals(listOf("run", "downtime"), kept.map { it["type"] })
        assertEquals(1200, kept[1]["durationSec"])
        val dropped = segs(hours(save(HourEntry("2026-10-19 08:00:00", good = 27.0))).single())
        assertEquals("downtime 0 = no stop segment", listOf("run"), dropped.map { it["type"] })
    }

    @Test fun segmentsThePageDoesNotShowAreSentBack() {
        val log = block()
        val hour = log["hours"].asJsonArray[0].asJsonObject
        hour["segments"].asJsonArray.add(JsonParser.parseString(
            """{"type":"run","productId":"prod_7981db3417e4","quantity":5,"scrapQty":null,"reworkQty":null,"scrapItems":[]}"""))
        val s = segs(hours(save(HourEntry("2026-10-19 06:00:00", good = 40.0), log = log)).single())
        assertEquals(2, s.size)
        assertEquals("prod_7981db3417e4", s[1]["productId"])          // the second product of the hour survives
        assertEquals(5.0, s[1]["quantity"])
    }

    @Test fun scrapIsOneFindPerPartWithItsOwnTime() {
        val s = segs(hours(save(HourEntry("2026-10-19 06:00:00", good = 40.0, scrap = 2.0,
            finds = listOf(ScrapFind("sc_dim", "burr", "06:12"), ScrapFind("sc_vis", "scratch"))))).single())
        @Suppress("UNCHECKED_CAST") val items = s[0]["scrapItems"] as List<Map<String, Any?>>
        assertEquals(2, items.size)
        assertEquals(mapOf("qty" to 1, "codeId" to "sc_dim", "note" to "burr", "at" to "2026-10-19 06:12:00"), items[0])
        assertEquals("2026-10-19 06:01:00", items[1]["at"])               // page default: hour start + n minutes
    }

    @Test fun thePageRulesRefuseWhatTheApiWouldTake() {
        fun why(r: SaveResult) = (r as SaveResult.Refused).why
        assertEquals(SaveRefusal.DT_REASON, why(save(HourEntry("2026-10-19 06:00:00", downtimeMin = 10.0))))
        assertEquals("06:00–07:00", (save(HourEntry("2026-10-19 06:00:00", downtimeMin = 10.0)) as SaveResult.Refused).hour)
        assertEquals(SaveRefusal.DT_CODE, why(save(HourEntry("2026-10-19 06:00:00", downtimeMin = 10.0, downtimeCodeId = "dt_zzz"))))
        assertEquals(SaveRefusal.SCRAP_WHOLE, why(save(HourEntry("2026-10-19 06:00:00", scrap = 1.5))))
        assertEquals(SaveRefusal.MINUTES, why(save(HourEntry("2026-10-19 06:00:00", changeoverMin = 61.0))))
        assertEquals(SaveRefusal.QTY, why(save(HourEntry("2026-10-19 06:00:00", good = -1.0))))
        assertEquals(SaveRefusal.SCRAP_CODE, why(save(HourEntry("2026-10-19 06:00:00", scrap = 1.0, finds = listOf(ScrapFind("sc_zzz", "x"))))))
        assertEquals(SaveRefusal.FOUND_AT, why(save(HourEntry("2026-10-19 06:00:00", scrap = 1.0, finds = listOf(ScrapFind("sc_dim", "x", "07:30"))))))
        assertEquals(SaveRefusal.TEXT_200, why(save(HourEntry("2026-10-19 06:00:00", downtimeMin = 1.0, downtimeCodeId = "dt_eqp", downtimeNote = "n".repeat(201)))))
        assertEquals(SaveRefusal.PRODUCT, why(save(HourEntry("2026-10-19 06:00:00", productId = "prod_elsewhere"))))
    }

    @Test fun hoursMustBeTheBlocksOwnOnceAndBegun() {
        fun why(r: SaveResult) = (r as SaveResult.Refused).why
        assertEquals(SaveRefusal.HOUR, why(save(HourEntry("2026-10-19 05:00:00"))))
        assertEquals(SaveRefusal.HOUR, why(save(HourEntry("2026-10-19 06:00:00"), HourEntry("2026-10-19 06:00:00"))))
        val early = LocalDateTime.parse("2026-10-19T09:30")
        assertEquals(SaveRefusal.FUTURE, why(save(HourEntry("2026-10-19 10:00:00", good = 1.0), now = early)))
        assertTrue(save(HourEntry("2026-10-19 10:00:00", good = 1.0), now = early, ahead = true) is SaveResult.Ok)
        assertTrue("a begun hour is fine", save(HourEntry("2026-10-19 09:00:00", good = 1.0), now = early) is SaveResult.Ok)
    }

    @Test fun closedOrVoidedBlocksTakeNothing() {
        assertEquals(SaveRefusal.CLOSED, (save(HourEntry("2026-10-19 06:00:00"), log = block("closed")) as SaveResult.Refused).why)
        val voided = block().apply { addProperty("voided", true) }
        assertEquals(SaveRefusal.BLOCK, (save(HourEntry("2026-10-19 06:00:00"), log = voided) as SaveResult.Refused).why)
        val noHours = block().apply { add("hours", JsonArray()) }
        assertEquals(SaveRefusal.HOUR, (save(HourEntry("2026-10-19 06:00:00"), log = noHours) as SaveResult.Refused).why)
    }
}
