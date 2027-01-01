package com.example.wcc_companion_app.data.ppcl

import android.content.Context
import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.data.local.WccDatabase
import com.example.wcc_companion_app.data.remote.WccApiService
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import retrofit2.Response
import java.lang.reflect.Proxy

/**
 * CA-22: a PPCL checklist on the phone, end to end - the real repository and Room queue, a stand-in server answering
 * with store.php's and the X-10 endpoint's own keys (as in the X-07 data). Nothing here reaches a real server; the
 * app's own sign-in data is never read (own prefs file, sign-in state passed in).
 *
 * X07 Torque check on X07 Line A: Torque 0-10 Nm, Leak free (yes/no); Diameter 3 samples 1-2 mm.
 */
@RunWith(AndroidJUnit4::class)
class PpclRepositoryTest {

    private val ctx = InstrumentationRegistry.getInstrumentation().targetContext
    private val db = Room.inMemoryDatabaseBuilder(ctx, WccDatabase::class.java).build()
    private val prefs = ctx.getSharedPreferences("ppcl_run_test", Context.MODE_PRIVATE).apply { edit().clear().commit() }

    @After fun close() {
        db.close()
        prefs.edit().clear().commit()
    }

    private val store = JsonParser.parseString("""{"status":"success","serverTime":"2026-10-28T13:40:00+02:00","store":{
        "processes":[{"id":"x07_cfg1","name":"X07 Torque check","revision":1,"assignedLineIds":["x07_la"],"parameterSets":[
          {"id":"s1","name":"Set 1","order":0,"requireSignature":false,"parameters":[
            {"id":"p_num","label":"Torque","type":"number","required":true,"unit":"Nm","min":0,"max":10,"sampleCount":1,"order":0},
            {"id":"p_yes","label":"Leak free","type":"yesno","required":true,"order":1}]},
          {"id":"s2","name":"Set 2","order":1,"requireSignature":false,"parameters":[
            {"id":"p_samp","label":"Diameter","type":"number","required":true,"unit":"mm","min":1,"max":2,"sampleCount":3,"order":0}]}]}],
        "productionLines":[{"id":"x07_la","name":"X07 Line A","code":"X07A","active":true}],"buildings":[]}}""").asJsonObject

    /** the operator's own requests (view=mine), as the endpoint answers them */
    private var mine = listOf<String>()
    private val posted = mutableListOf<JsonObject>()
    private var drained = 0

    private fun request(id: Int, status: String, value: String) = """{"request_id":$id,"status":"$status","attempt":1,
        "requested_at":"2026-10-28 13:45:00","expires_at":"2026-10-28 22:00:00","escalated":false,"requester":{"name":"Tech One"},
        "process":{"id":"x07_cfg1","name":"X07 Torque check"},"line":{"id":"x07_la","name":"X07 Line A"},"set":{"id":"s1","name":"Set 1"},
        "param":{"id":"p_num","label":"Torque"},"value":"$value","value_display":"$value","min":0,"max":10,"unit":"Nm","must_sign":false,
        "can_decide":false${if (status == "approved") ""","decided_by_name":"Eng One","decision_reason":"ok"""" else ""}}"""

    private val api = Proxy.newProxyInstance(WccApiService::class.java.classLoader, arrayOf(WccApiService::class.java)) { _, m, args ->
        when (m.name) {
            "ppclStore" -> Response.success(store)
            "ppclApprovals" -> Response.success(JsonParser.parseString("""{"status":"success","data":{"requests":[${mine.joinToString(",")}]}}""").asJsonObject)
            "ppclApprovalAction" -> {
                val b = args[0] as JsonObject
                posted += b
                Response.success(JsonParser.parseString("""{"status":"success","data":{"request":${request(b.get("request_id")?.asInt ?: 900, "withdrawn", "12")}}}""").asJsonObject)
            }
            else -> throw UnsupportedOperationException(m.name)
        }
    } as WccApiService

    private var paired = true
    private fun repo(owner: String = "technician001") = PpclRepository(api, prefs, db.pendingOpDao(), isPaired = { paired }, owner = { owner }, drain = { drained++ })

    private fun filled(r: PpclRepository, torque: String): PpclRun {
        val run = r.start("x07_cfg1", "x07_la")
        val f = run.with("s1", "p_num", PpclReading(torque)).with("s1", "p_yes", PpclReading("Yes"))
            .with("s2", "p_samp", PpclReading(samples = listOf("1.3", "1.4", "1.6"))).copy(batch = "X07-LOT-4")
        r.save(f)
        return f
    }

    /** A draft lives on the phone; registering queues ONE record (its own id - a resend is no second record). */
    @Test fun aDraftIsKeptAndRegisteringQueuesOneRecord() = runBlocking {
        val r = repo()
        val c = r.store()!!.configs.single()
        val run = filled(r, "8")
        assertEquals(listOf(run), r.drafts())
        assertTrue("the record is not on the server yet: its photos wait", r.recordWaits(run.id))

        assertEquals(PpclRepository.Registered.Missing(listOf(PpclRegister.Missing.Batch)), r.register(c, run.copy(batch = ""), emptyList()))
        assertEquals(0, db.pendingOpDao().getAllOpenOrdered().size)

        paired = false
        assertEquals("a password session cannot register (the server refuses it): nothing is queued", PpclRepository.Registered.NotPaired, r.register(c, run, emptyList()))
        assertEquals(0, db.pendingOpDao().getAllOpenOrdered().size)
        paired = true
        assertEquals(PpclRepository.Registered.Queued, r.register(c, run, emptyList()))
        assertEquals("a second tap queues nothing more", PpclRepository.Registered.Queued, r.register(c, run, emptyList()))
        val ops = db.pendingOpDao().getAllOpenOrdered()
        assertEquals(1, ops.size)
        assertEquals("ppcl:${run.id}", ops[0].ticketId); assertEquals(PpclRepository.PPCL_RECORD, ops[0].type); assertEquals("technician001", ops[0].owner)
        val body = JsonParser.parseString(ops[0].payloadJson).asJsonObject
        assertEquals(run.id, body.get("id").asString)
        assertEquals("8", body.getAsJsonObject("readings").getAsJsonObject("s1").getAsJsonObject("p_num").get("value").asString)
        assertEquals(setOf(run.id), r.inOutbox())
        assertEquals(1, drained)

        assertTrue("the draft stays until the server has the record", r.draft(run.id) != null)
        r.registered(run.id)
        assertTrue(r.drafts().isEmpty())
        assertFalse("now the photos go", r.recordWaits(run.id))
    }

    /** Out of limits: registered only once an engineer approved that very value (the server finds the approval itself). */
    @Test fun anOutOfLimitValueWaitsForTheEngineersApprovalOfThatValue() = runBlocking {
        val r = repo()
        val c = r.store()!!.configs.single()
        val run = filled(r, "12.0")
        assertEquals(PpclRepository.Registered.Missing(listOf(PpclRegister.Missing.Approval("s1", "p_num"), PpclRegister.Missing.Reaction)),
            r.register(c, run, r.mine()!!))
        mine = listOf(request(568, "approved", "11"))
        assertEquals("an approval of another value does not count", PpclRepository.Registered.Missing(listOf(PpclRegister.Missing.Approval("s1", "p_num"), PpclRegister.Missing.Reaction)),
            r.register(c, run, r.mine()!!))
        mine = listOf(request(567, "approved", "12"))
        assertEquals(PpclRepository.Registered.Missing(listOf(PpclRegister.Missing.Reaction)), r.register(c, run, r.mine()!!))
        assertEquals(PpclRepository.Registered.Queued, r.register(c, run.copy(reaction = "re-torqued"), r.mine()!!))
        assertEquals(1, db.pendingOpDao().getAllOpenOrdered().size)
    }

    /** A shared phone: each person sees only their own checklists and requests (CA-11). */
    @Test fun aColleagueOnTheSamePhoneSeesNoneOfMyChecklists() = runBlocking {
        val mineRun = filled(repo(), "8")
        mine = listOf(request(570, "pending", "12"))
        repo().mine()
        val other = repo("engineer001")
        assertTrue(other.drafts().isEmpty())
        assertTrue("my kept requests are not theirs", other.mineKept().isEmpty())
        assertEquals(listOf(mineRun.id), repo().drafts().map { it.id })
        assertEquals(1, repo().mineKept().size)
    }

    /** Throwing a checklist away withdraws what still waits for an engineer, and only that. */
    @Test fun throwingAChecklistAwayWithdrawsItsWaitingRequests() = runBlocking {
        val r = repo()
        val run = filled(r, "12")
        mine = listOf(request(570, "pending", "12"), request(571, "approved", "12"))
        r.discard(run)
        assertEquals(listOf(570), posted.map { it.get("request_id").asInt })
        assertEquals("withdraw", posted.single().get("action").asString)
        assertTrue(r.drafts().isEmpty())
        assertEquals(0, db.pendingOpDao().getAllOpenOrdered().size)
    }
}
