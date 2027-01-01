package com.example.wcc_companion_app.data.ppr

import android.content.Context
import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.data.local.WccDatabase
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto
import com.example.wcc_companion_app.data.remote.models.ModuleUserDto
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import kotlinx.coroutines.runBlocking
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import retrofit2.Response
import java.lang.reflect.Proxy

/**
 * CA-21: WorkBlock entry, end to end on the phone - the real repository and Room tables, a stand-in server answering
 * with the server's own keys (WORKBLOCK_API.md 3.2, as in the X-07 blocks). Nothing here reaches a real server, and the
 * app's own sign-in data is never read (own prefs file, sign-in state passed in).
 *
 * The shift: 2026-10-22, 06:00-14:00, Line 1. A block of product P1 was closed at 08:00; the server's time is 10:30.
 */
@RunWith(AndroidJUnit4::class)
class WorkBlockRepositoryTest {

    private val ctx = InstrumentationRegistry.getInstrumentation().targetContext
    private val db = Room.inMemoryDatabaseBuilder(ctx, WccDatabase::class.java).build()
    private val prefs = ctx.getSharedPreferences("ppr_workblock_test", Context.MODE_PRIVATE).apply { edit().clear().commit() }

    @After fun close() {
        db.close()
        prefs.edit().clear().commit()
    }

    private fun hours(product: String) = (6..13).joinToString(",") { h ->
        """{"hourStart":"2026-10-22 ${"%02d".format(h)}:00:00","hourEnd":"2026-10-22 ${"%02d".format(h + 1)}:00:00","productId":"$product","note":"","flag":"none",
            "segments":[{"type":"run","productId":"$product","quantity":null,"scrapQty":null,"reworkQty":null,"scrapItems":[]}]}"""
    }
    private fun block(id: String, status: String, product: String, startAt: String, endAt: String?, openedBy: String = "202") = JsonParser.parseString(
        """{"id":"$id","lineId":"line_1","projectId":"proj_1","productId":"$product","shiftId":"shift_am","businessDate":"2026-10-22",
            "startAt":"$startAt","endAt":${endAt?.let { "\"$it\"" } ?: "null"},"status":"$status","voided":false,"openedBy":"$openedBy",
            "signedBy":${if (status == "closed") "\"312\"" else "null"},"hours":[${hours(product)}]}"""
    ).asJsonObject

    private val closedP1 = block("log_c1", "closed", "prod_p1", "2026-10-22 06:00:00", "2026-10-22 08:00:00")
    private var opened: JsonObject = block("log_new", "open", "prod_p2", "2026-10-22 08:00:00", null)
    private var startAnswer: () -> Response<JsonObject> = { Response.success(201, JsonObject().apply { addProperty("status", "success"); add("log", opened) }) }
    private val calls = mutableListOf<String>()
    private val startBodies = mutableListOf<JsonObject>()
    private var drained = 0
    /** the user's PPR project scope as /api/ppr/auth.php says it (null = every project) */
    private var meProjects: List<String>? = null
    /** CA-42: the user's PPR permissions as /api/ppr/auth.php says them */
    private var mePerms = listOf("ppr.view", "ppr.execute")
    private val changeBodies = mutableListOf<JsonObject>()
    /** CA-45: the action id each start / change was sent with */
    private val startIds = mutableListOf<String?>()
    private val changeIds = mutableListOf<String?>()

    /** A success answer; a value that is JSON text (an object or a list) goes in as JSON, any other as a string. */
    private fun ok(vararg kv: Pair<String, String>) = Response.success(JsonObject().apply {
        addProperty("status", "success")
        kv.forEach { (k, v) -> if (v.startsWith("{") || v.startsWith("[")) add(k, JsonParser.parseString(v)) else addProperty(k, v) }
    })

    private val api = Proxy.newProxyInstance(WccApiService::class.java.classLoader, arrayOf(WccApiService::class.java)) { _, m, args ->
        calls += m.name
        when (m.name) {
            "pprLogs" -> ok("serverNow" to "2026-10-22 10:30:00", "logs" to "[$closedP1]")
            "pprStartLog" -> { startBodies += args[0] as JsonObject; startIds += args[1] as String?; startAnswer() }
            "pprLog" -> ok("log" to opened.toString())
            "pprMe" -> Response.success(ModuleMeResponseDto("success", ModuleUserDto(id = "202", permissions = mePerms, projectIds = meProjects)))
            // CA-42: +1 overtime hour answers the block with one more slot; the suggested start; the schedule's plan
            "pprChangeLog" -> { changeBodies += args[0] as JsonObject; changeIds += args[1] as String?
                ok("log" to opened.deepCopy().apply { getAsJsonArray("hours").add(JsonParser.parseString(
                    """{"hourStart":"2026-10-22 14:00:00","hourEnd":"2026-10-22 15:00:00","productId":"prod_p2","segments":[]}""")) }.toString()) }
            "pprSuggestStart" -> ok("suggestedStartAt" to "2026-10-21 23:40:00", "serverNow" to "2026-10-22 10:30:00")
            "pprSchedule" -> Response.success(com.example.wcc_companion_app.data.remote.models.PprScheduleDto("success", "2026-10-22", "shift_am",
                JsonParser.parseString("""[{"lineId":"line_1","productId":"prod_p1","productCode":"BRK","productName":"Bracket","expectedQty":400,"sortOrder":1},
                    {"lineId":"line_2","productId":"prod_p2","expectedQty":240,"sortOrder":1}]""").asJsonArray.map { it.asJsonObject }))
            "pprDowntimeCodes" -> ok("codes" to """[{"id":"dt_eqp","code":"EQP","name":"Equipment / breakdown","active":1}]""")
            "pprScrapCodes" -> ok("codes" to """[{"id":"sc_dim","code":"DIM","name":"Dimension","active":1},{"id":"sc_old","code":"OLD","name":"Old","active":0}]""")
            "pprProjectProducts" -> ok("products" to """[{"id":"prod_p1"},{"id":"prod_p2"}]""")
            "pprShifts" -> Response.success(com.example.wcc_companion_app.data.remote.models.PprShiftsResponseDto("success", listOf(
                com.example.wcc_companion_app.data.remote.models.PprShiftDto(id = "shift_am", name = "Morning", startTime = "06:00:00", endTime = "14:00:00", active = true),
                com.example.wcc_companion_app.data.remote.models.PprShiftDto(id = "shift_pm", name = "Afternoon", startTime = "14:00:00", endTime = "22:00:00", active = true),
                com.example.wcc_companion_app.data.remote.models.PprShiftDto(id = "shift_nt", name = "Night", startTime = "22:00:00", endTime = "06:00:00", active = true),
            )))
            "pprShiftCountdown" -> ok("serverNow" to "2026-10-22 10:30:00")
            "pprLoggingLines" -> ok("lines" to """[
                {"id":"line_1","code":"L1","name":"Line 1","active":true,"projectId":"proj_1","mappedProjectIds":["proj_1","proj_9"]},
                {"id":"line_2","code":"L2","name":"Line 2","active":false,"projectId":"proj_1","mappedProjectIds":["proj_1"]},
                {"id":"line_3","code":"L3","name":"Line 3","active":true,"projectId":"proj_9","mappedProjectIds":["proj_9"]}]""")
            "pprProjects" -> ok("projects" to """[{"id":"proj_1","name":"Brackets"},{"id":"proj_9","name":"Other"}]""")
            else -> throw UnsupportedOperationException(m.name)
        }
    } as WccApiService

    private fun repo(paired: Boolean = true) = WorkBlockRepository(
        api, WorkBlockStore(db.workBlockDao()), db.pendingOpDao(), prefs,
        isPaired = { paired }, owner = { "technician001" }, cachedUserId = { "202" }, drain = { drained++ },
    )

    private val p2 = WorkBlockRepository.StartRequest("line_1", "proj_1", "prod_p2", "shift_am", "2026-10-22", "06:00:00")

    /** The start form: the shift running on the SERVER's clock (10:30 = Morning), active lines, only my projects. */
    @Test fun theStartFormOffersTheRunningShiftAndOnlyMyProjects() = runBlocking {
        meProjects = listOf("proj_1")
        val c = repo().loadStartChoices()!!
        assertEquals("shift_am", c.shiftId); assertEquals("2026-10-22", c.businessDate); assertEquals("06:00:00", c.shiftStartTime)
        assertEquals("an inactive line is not offered", listOf("line_1", "line_3"), c.lines.map { it.id })
        assertEquals(listOf(WorkBlockRepository.Choice("proj_1", "Brackets")), c.lines[0].projects)
        assertEquals("a line of no project of mine: offered, says why it cannot be logged", emptyList<WorkBlockRepository.Choice>(), c.lines[1].projects)
        meProjects = null                                                     // null = every project
        assertEquals(listOf("proj_1", "proj_9"), repo().loadStartChoices()!!.lines[0].projects.map { it.id })
    }

    @Test fun anUnpairedPhoneStartsNothingAndAsksNothing() = runBlocking {
        assertEquals(WorkBlockRepository.StartResult.NotPaired, repo(paired = false).start(p2))
        assertTrue(calls.isEmpty())
    }

    @Test fun aNewBlockStartsAtThisShiftsLastCloseAndAProductChangeAsksTheChangeover() = runBlocking {
        val r = repo().start(p2) as WorkBlockRepository.StartResult.Started
        assertEquals("2026-10-22 08:00:00", startBodies.single().text("startAt"))
        assertEquals("the business date is always sent", "2026-10-22", startBodies.single().text("businessDate"))
        assertTrue(r.plan.productChange)
        val co = repo().changeoverEntry("log_new", r.plan.startAt, 12.0)!!
        assertEquals("2026-10-22 08:00:00", co.hourStart)
        assertEquals(12.0, co.changeoverMin!!, 0.0)
    }

    @Test fun aStartWhoseAnswerWasLostIsMyOwnOpenBlock() = runBlocking {
        startAnswer = { Response.error(409, """{"status":"error","message":"This line already has an open WorkBlock — use another line","logId":"log_new","openedByName":"technician001"}""".toResponseBody(null)) }
        assertTrue(repo().start(p2) is WorkBlockRepository.StartResult.Started)
        opened = block("log_new", "open", "prod_p2", "2026-10-22 08:00:00", null, openedBy = "77")
        assertEquals(WorkBlockRepository.StartResult.AlreadyOpen("log_new", "technician001"), repo().start(p2))
    }

    /** CA-45 (web X-09 step 11): a start tried again after a lost answer is the same action - the server answers it with its block. */
    @Test fun aStartTriedAgainAfterALostAnswerKeepsItsActionId() = runBlocking {
        val repo = repo()
        startAnswer = { throw java.io.IOException("the answer was lost") }
        assertEquals(WorkBlockRepository.StartResult.Offline, repo.start(p2))
        startAnswer = { Response.success(201, JsonObject().apply { addProperty("status", "success"); add("log", opened) }) }
        assertTrue(repo.start(p2) is WorkBlockRepository.StartResult.Started)
        assertEquals(2, startIds.size)
        assertTrue("sent with an action id", startIds[0]!!.isNotBlank())
        assertEquals("the retry is the same action", startIds[0], startIds[1])
        repo.start(p2)
        assertTrue("answered: a new start is a new action", startIds[2] != startIds[1])
        repo.addOvertime("log_new")
        assertTrue("an overtime hour carries its own id", changeIds.single()!!.isNotBlank() && changeIds.single() != startIds[2])
    }

    @Test fun hoursAreSavedOnThePhoneAndQueuedForTheServer() = runBlocking {
        val repo = repo()
        repo.start(p2); repo.loadReference("proj_1")
        val saved = repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 06:00:00", good = 40.0)))
        assertEquals("ended 07:00, sent after 07:20: the server will mark it", WorkBlockRepository.SaveOutcome.Queued(listOf("06:00–07:00")), saved)
        assertEquals(WorkBlockRepository.SaveOutcome.Refused(SaveRefusal.FUTURE, "11:00–12:00"),
            repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 11:00:00", good = 5.0))))
        val op = db.pendingOpDao().getAllOpenOrdered().single()
        assertEquals("wb:log_new", op.ticketId); assertEquals(WorkBlockOutcome.WB_HOURS, op.type); assertEquals("technician001", op.owner)
        val body = JsonParser.parseString(op.payloadJson).asJsonObject
        assertEquals("update", body.text("action"))
        assertEquals("2026-10-22 07:00:00", body.getAsJsonArray("hours")[0].asJsonObject.text("hourEnd"))
        assertEquals(1, drained)
        assertEquals("the phone shows its own entry", 40.0,
            repo.view("log_new")!!.getAsJsonArray("hours")[0].asJsonObject.getAsJsonArray("segments")[0].asJsonObject["quantity"].asDouble, 0.0)
    }

    @Test fun aCloseWaitsForEveryScrappedPartsReasonThenGoesAtThePressTime() = runBlocking {
        val repo = repo()
        repo.start(p2); repo.loadReference("proj_1")
        repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 09:00:00", good = 40.0, scrap = 1.0)))
        assertEquals(WorkBlockRepository.CloseOutcome.UnexplainedScrap(listOf("09:00–10:00")), repo.close("log_new"))
        assertEquals("an inactive scrap code is not offered", listOf("sc_dim"), repo.scrapCodes().map { it.id })
        repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 09:00:00", good = 40.0, scrap = 1.0, finds = listOf(ScrapFind("sc_dim", "burr")))))
        val closed = repo.close("log_new") as WorkBlockRepository.CloseOutcome.Queued
        assertTrue("server time, not the phone's: ${closed.endAt}", closed.endAt.startsWith("2026-10-22 10:3"))
        assertEquals(WorkBlockRepository.CloseOutcome.AlreadyQueued, repo.close("log_new"))
        val ops = db.pendingOpDao().getAllOpenOrdered()
        assertEquals(listOf(WorkBlockOutcome.WB_HOURS, WorkBlockOutcome.WB_HOURS, WorkBlockOutcome.WB_CLOSE), ops.map { it.type })
        val close = JsonParser.parseString(ops.last().payloadJson).asJsonObject
        assertEquals("close", close.text("action")); assertEquals(closed.endAt, close.text("endAt"))
    }

    /** CA-42: a colleague's block is shown, not changed - nothing reaches the queue - unless this user may continue it. */
    @Test fun aColleaguesBlockIsNotChangedFromThisPhone() = runBlocking {
        opened = block("log_new", "open", "prod_p2", "2026-10-22 08:00:00", null, openedBy = "77")
        val repo = repo()
        repo.start(p2); repo.loadReference("proj_1")
        assertEquals(false, repo.canChange(repo.view("log_new")!!))
        assertEquals(WorkBlockRepository.SaveOutcome.NotYours, repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 09:00:00", good = 40.0))))
        assertEquals(WorkBlockRepository.CloseOutcome.NotYours, repo.close("log_new"))
        assertEquals(WorkBlockRepository.OvertimeOutcome.NotYours, repo.addOvertime("log_new"))
        assertTrue("nothing queued", db.pendingOpDao().getAllOpenOrdered().isEmpty())
        assertTrue("nothing sent", changeBodies.isEmpty())
        mePerms = listOf("ppr.view", "ppr.execute", "ppr.blocks.others")   // shift handover
        repo.loadReference("proj_1")
        assertTrue(repo.saveHours("log_new", listOf(HourEntry(hourStart = "2026-10-22 09:00:00", good = 40.0))) is WorkBlockRepository.SaveOutcome.Queued)
    }

    /** CA-42: +1 overtime hour goes to the server at once and the phone's copy gets the new slot. */
    @Test fun anOvertimeHourAddsASlotToThePhonesCopy() = runBlocking {
        val repo = repo()
        repo.start(p2); repo.loadReference("proj_1")
        assertEquals(WorkBlockRepository.OvertimeOutcome.Added, repo.addOvertime("log_new"))
        assertEquals("addOvertime", changeBodies.single().text("action"))
        assertEquals(9, repo.view("log_new")!!.getAsJsonArray("hours").size())
        assertEquals(WorkBlockRepository.OvertimeOutcome.NotPaired, repo(paired = false).addOvertime("log_new"))
    }

    /** CA-42: the start the Hour board suggests (the line's latest close, any shift) and the schedule's plan for the line. */
    @Test fun theStartFormGetsTheSuggestedStartAndTheSchedulesPlan() = runBlocking {
        val repo = repo()
        assertEquals(java.time.LocalDateTime.parse("2026-10-21T23:40"), repo.suggestStart("line_1", "shift_am", "2026-10-22"))
        assertEquals(listOf(WorkBlockStart.Scheduled("prod_p1", 400.0, "BRK · Bracket")),
            repo.scheduled("2026-10-22", "shift_am", "line_1", setOf("prod_p1", "prod_p2")))
        assertEquals("every active shift, the running one first", listOf("shift_am", "shift_pm", "shift_nt"),
            repo.loadStartChoices()!!.shifts.map { it.id })
    }
}
