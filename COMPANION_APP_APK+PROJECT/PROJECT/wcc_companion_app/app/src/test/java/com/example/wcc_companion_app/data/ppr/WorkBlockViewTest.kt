package com.example.wcc_companion_app.data.ppr

import com.google.gson.Gson
import com.google.gson.JsonElement
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-21: the phone's view of a block (the server's copy + the hours saved here, not sent yet) and an hour's round
 * trip through the edit form. On the server's real X-07 block x07_wb_1 (Line 1, 06:00-14:00): 08:00 holds a run and a
 * 15-minute downtime, 11:00 one scrapped part with its category and issue.
 */
class WorkBlockViewTest {

    private val server: JsonObject = run {
        val text = javaClass.classLoader!!.getResource("x07/ppr_handoff_19_am.json")!!.readText(Charsets.UTF_8)
        JsonParser.parseString(text).asJsonObject["closed"].asJsonArray.map { it.asJsonObject }
            .single { it.text("lineId") == "line_0a7b3f1f654d" }
    }
    private val open = server.deepCopy().apply { addProperty("status", "open") }
    private fun slot(log: JsonObject, hhmm: String) =
        log.getAsJsonArray("hours").map { it.asJsonObject }.single { it.text("hourStart") == "2026-10-19 $hhmm:00" }

    private fun save(vararg entries: HourEntry): JsonObject {
        val r = WorkBlockSave.build(open, entries.toList(),
            downtimeCodes = listOf(ReasonCode("dt_eqp", "EQP", "Equipment / breakdown")),
            scrapCodeIds = setOf("sc_dim"), projectProductIds = setOf("prod_eaa13c11581b"),
            serverNow = LocalDateTime.parse("2026-10-19T15:00"), canFillAhead = false)
        return Gson().toJsonTree((r as SaveResult.Ok).body).asJsonObject
    }

    private fun JsonObject.v(k: String): JsonElement? = get(k)?.takeIf { !it.isJsonNull }
    private fun seg(h: JsonObject, type: String) = h.getAsJsonArray("segments").map { it.asJsonObject }.single { (it.text("type") ?: "run") == type }

    @Test fun anHourSavedUntouchedGoesBackAsItWas() {
        for (hhmm in listOf("08:00", "11:00")) {
            val stored = slot(server, hhmm)
            val sent = save(WorkBlockSave.entryOf(stored)).getAsJsonArray("hours").single().asJsonObject
            for (k in listOf("productId", "quantity", "scrapQty", "reworkQty", "scrapItems"))
                assertEquals("$hhmm run $k", seg(stored, "run").v(k), seg(sent, "run").v(k))
            assertEquals(hhmm, stored.v("note"), sent.v("note"))
            assertEquals("$hhmm flag echoed", stored.v("flag"), sent.v("flag"))
            assertEquals(hhmm, stored.getAsJsonArray("segments").size(), sent.getAsJsonArray("segments").size())
        }
        val dt = seg(slot(server, "08:00"), "downtime")
        val sentDt = seg(save(WorkBlockSave.entryOf(slot(server, "08:00"))).getAsJsonArray("hours").single().asJsonObject, "downtime")
        for (k in listOf("codeId", "code", "name", "durationSec", "note")) assertEquals("downtime $k", dt.v(k), sentDt.v(k))
    }

    @Test fun theBlockShowsTheHoursSavedHereOverTheServersCopy() {
        val body = save(WorkBlockSave.entryOf(slot(server, "08:00")).copy(good = 30.0))
        val view = WorkBlockView.withUnsent(server, listOf(body))
        assertEquals(30.0, seg(slot(view, "08:00"), "run").v("quantity")!!.asDouble, 0.0)
        assertTrue(slot(view, "08:00").get("unsent").asBoolean)
        assertFalse("other hours untouched", slot(view, "09:00").has("unsent"))
        assertEquals("the server's copy is never changed", 27.0, seg(slot(server, "08:00"), "run").v("quantity")!!.asDouble, 0.0)
        val otherBlock = body.deepCopy().apply { addProperty("id", "x07_wb_2") }
        assertEquals("another block's hours are not laid over this one", server, WorkBlockView.withUnsent(server, listOf(otherBlock)))
    }

    /** 28 Oct, on the real sends: a closed block still showed NOW on the hour it was closed in. */
    @Test fun anHourChipSaysNowOrLaterOnlyWhileTheBlockIsOpen() {
        // the server's own shape for an empty hour and an hour with only a changeover (log_a07732a1c95c, 28 Oct)
        fun hour(segments: String, extra: String = "") = JsonParser.parseString(
            """{"hourStart":"2026-10-28 01:00:00","hourEnd":"2026-10-28 02:00:00","segments":$segments$extra}""").asJsonObject
        val empty = hour("""[{"type":"run","quantity":null,"scrapQty":null}]""")
        val at = { hhmm: String -> LocalDateTime.parse("2026-10-28T$hhmm") }
        assertEquals(WorkBlockView.HourState.NOW, WorkBlockView.hourState(empty, at("01:30"), blockOpen = true))
        assertEquals(WorkBlockView.HourState.LATER, WorkBlockView.hourState(empty, at("00:30"), blockOpen = true))
        assertEquals("closed: history", WorkBlockView.HourState.EMPTY, WorkBlockView.hourState(empty, at("01:30"), blockOpen = false))
        assertEquals(WorkBlockView.HourState.EMPTY, WorkBlockView.hourState(empty, at("00:30"), blockOpen = false))
        assertEquals("a changeover alone is an entry", WorkBlockView.HourState.LOGGED,
            WorkBlockView.hourState(hour("""[{"type":"run","quantity":null},{"type":"changeover","durationSec":720}]"""), at("01:30"), true))
        assertEquals(WorkBlockView.HourState.BACKFILLED, WorkBlockView.hourState(hour("""[{"type":"run","quantity":40}]""", ""","backfilled":true"""), at("01:30"), true))
        assertEquals(WorkBlockView.HourState.UNSENT, WorkBlockView.hourState(hour("""[{"type":"run","quantity":5}]""", ""","unsent":true"""), at("01:30"), true))
    }

    @Test fun theCloseCheckSeesScrapSavedHereAndNotSentYet() {
        assertEquals(emptyList<String>(), WorkBlockClose.unexplainedScrap(server))
        val body = save(WorkBlockSave.entryOf(slot(server, "09:00")).copy(scrap = 1.0))   // a scrapped part, no category / issue
        assertEquals(listOf("09:00–10:00"), WorkBlockClose.unexplainedScrap(WorkBlockView.withUnsent(server, listOf(body))))
    }
}
