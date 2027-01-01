package com.example.wcc_companion_app.data.ppr

import com.example.wcc_companion_app.data.sync.OutboxRules
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import kotlinx.coroutines.runBlocking
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import retrofit2.Response

/**
 * CA-21: one queued WorkBlock action, sent and judged. The server's real X-07 block (x07_wb_1, Line 1, 06:00-14:00,
 * closed by supervisor001 = user 312) stands in for the server's copy; refusals carry the server's exact texts.
 */
class WorkBlockPushTest {

    private val block: JsonObject = run {
        val text = javaClass.classLoader!!.getResource("x07/ppr_handoff_19_am.json")!!.readText(Charsets.UTF_8)
        JsonParser.parseString(text).asJsonObject["closed"].asJsonArray.map { it.asJsonObject }
            .single { it.text("lineId") == "line_0a7b3f1f654d" }
    }
    private val id = block.text("id")!!

    private fun hours(vararg starts: String) = JsonParser.parseString(
        """{"id":"$id","action":"update","hours":[${starts.joinToString { s ->
            """{"hourStart":"2026-10-19 $s:00:00","hourEnd":"2026-10-19 ${"%02d".format(s.toInt() + 1)}:00:00","segments":[]}""" }}]}"""
    ).asJsonObject

    private fun close() = JsonParser.parseString("""{"id":"$id","action":"close","endAt":"2026-10-19 14:00:00"}""").asJsonObject
    private fun ok(log: JsonObject) = Response.success(JsonObject().apply { addProperty("status", "success"); add("log", log) })
    private fun refused(code: Int, message: String): Response<JsonObject> =
        Response.error(code, """{"status":"error","message":"$message"}""".toResponseBody(null))

    private class Server(val answer: Response<JsonObject>, val now: Response<JsonObject>? = null) {
        val sent = mutableListOf<JsonObject>(); val asked = mutableListOf<String>(); val adopted = mutableListOf<JsonObject>()
        suspend fun send(type: String, body: JsonObject, me: String? = "202") = WorkBlockPush.send(type, body, me,
            change = { sent += it; answer }, fetch = { asked += it; now!! }, adopt = { adopted += it })
    }

    @Test fun savedHoursGoAsTheyAreAndTheServersCopyIsKept() = runBlocking {
        val s = Server(ok(block))
        val o = s.send(WorkBlockOutcome.WB_HOURS, hours("08"))
        assertEquals(OutboxRules.Verdict.SENT, o.verdict)
        assertEquals("the body is not rebuilt on the way", hours("08"), s.sent.single())
        assertEquals(listOf(block), s.adopted)
    }

    @Test fun anHourTheServerSkippedInSilenceIsKeptAndShown() = runBlocking {
        val o = Server(ok(block)).send(WorkBlockOutcome.WB_HOURS, hours("08", "15"))   // the block ends at 14:00
        assertEquals(OutboxRules.Verdict.REFUSED, o.verdict)
        assertEquals("Not taken by the server: 15:00–16:00 - the block has no such hour any more.", o.message)
    }

    @Test fun aBodyThatDoesNotSayWhatItIsNeverLeaves() = runBlocking {
        val s = Server(ok(block))
        val noAction = hours("08").apply { remove("action") }
        assertEquals(OutboxRules.Verdict.REFUSED, s.send(WorkBlockOutcome.WB_HOURS, noAction).verdict)
        assertEquals("hours that would close the block", OutboxRules.Verdict.REFUSED,
            s.send(WorkBlockOutcome.WB_HOURS, hours("08").apply { addProperty("action", "close") }).verdict)
        assertTrue("no action = close on the server (R-01): nothing sent", s.sent.isEmpty())
    }

    @Test fun myOwnCloseWhoseAnswerWasLostIsDone() = runBlocking {
        val s = Server(refused(400, "Closed WorkBlocks cannot be edited"), now = ok(block))
        val o = s.send(WorkBlockOutcome.WB_CLOSE, close(), me = "312")
        assertEquals(OutboxRules.Verdict.SENT, o.verdict)
        assertEquals(listOf(id), s.asked)
        assertEquals(listOf(block), s.adopted)
    }

    @Test fun hoursForABlockAColleagueClosedAreKeptAsNotDelivered() = runBlocking {
        val o = Server(refused(400, "Closed WorkBlocks cannot be edited"), now = ok(block)).send(WorkBlockOutcome.WB_HOURS, hours("08"))
        assertEquals(OutboxRules.Verdict.REFUSED, o.verdict)
        assertEquals("Not delivered - the block was closed by supervisor001.", o.message)
    }

    @Test fun whenWhoClosedItCannotBeAskedItWaits() = runBlocking {
        val busy = Server(refused(400, "Closed WorkBlocks cannot be edited"), now = refused(503, "busy"))
        assertEquals(OutboxRules.Verdict.RETRY, busy.send(WorkBlockOutcome.WB_CLOSE, close(), me = "312").verdict)
        val gone = Server(refused(400, "Closed WorkBlocks cannot be edited"), now = refused(404, "WorkBlock not found"))
        assertEquals(OutboxRules.Verdict.REFUSED, gone.send(WorkBlockOutcome.WB_CLOSE, close(), me = "312").verdict)
    }

    @Test fun theOtherAnswersFollowTheRules() = runBlocking {
        assertEquals(OutboxRules.Verdict.REFUSED, Server(refused(403, "You cannot change a WorkBlock someone else opened (needs ppr.blocks.others)"))
            .send(WorkBlockOutcome.WB_HOURS, hours("08")).verdict)
        assertEquals(OutboxRules.Verdict.REFUSED, Server(refused(400, "Cannot modify voided WorkBlock")).send(WorkBlockOutcome.WB_HOURS, hours("08")).verdict)
        assertEquals(OutboxRules.Verdict.RETRY, Server(refused(503, "Server error")).send(WorkBlockOutcome.WB_HOURS, hours("08")).verdict)
        assertEquals("signed out: sent again after the next sign-in", OutboxRules.Verdict.RETRY,
            Server(refused(401, "Login required")).send(WorkBlockOutcome.WB_HOURS, hours("08")).verdict)
    }
}
