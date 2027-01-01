package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.data.remote.models.CompanionWoRequestDto
import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.remote.models.WorkOrderTasks
import com.example.wcc_companion_app.data.sync.OutboxRules.Verdict
import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-104: a tick only brings the times in early - it never asks for review and never waits for ever. */
class WorkOrderTickRulesTest {

    private fun verdict(code: Int, ok: Boolean, reason: String? = null, after: String? = null) =
        OutboxRules.classify(OutboxRules.WO_TICK, code, ok, null, reason, after).verdict

    @Test fun everyFinalAnswerEndsATick() {
        listOf(verdict(200, true), verdict(200, true, after = "completed"), verdict(200, true, after = "refused"),
            verdict(422, false, "bad_task"), verdict(422, false, "unknown_action"), verdict(404, false, "not_found")
        ).forEach { assertTrue("$it", OutboxRules.tickDone(it, 0)) }
        assertEquals("a late tick is no note to read", Verdict.SENT, verdict(200, true, after = "completed"))
    }

    @Test fun aServerInTroubleGetsItAgainButNotForEver() {
        assertEquals(Verdict.RETRY, verdict(503, false))
        assertFalse(OutboxRules.tickDone(Verdict.RETRY, 0))
        assertTrue(OutboxRules.tickDone(Verdict.RETRY, 4))
    }

    /** Found on the emulator, 24 Dec: untick + tick offline sent only the tick, and the server kept the older time. */
    @Test fun aTickNeverSwallowsTheTakingBackBeforeIt() {
        assertFalse(OutboxRules.tickReplaces(completed = true, olderCompleted = false))
        assertTrue(OutboxRules.tickReplaces(completed = true, olderCompleted = true))
        assertTrue(OutboxRules.tickReplaces(completed = false, olderCompleted = true))
        assertTrue(OutboxRules.tickReplaces(completed = false, olderCompleted = false))
    }

    /** CA-106: parts that did not leave the shelf as entered are said after Complete, as after a take-over. */
    @Test fun aCompletesNoticesAreSaidTogether() {
        fun answer(json: String) = Gson().fromJson(json, com.example.wcc_companion_app.data.remote.models.CompanionWoResponseDto::class.java).notice
        assertEquals("Not qualified\nOnly 1 left the shelf", answer("""{"status":"success","gate_notice":"Not qualified","parts_notice":"Only 1 left the shelf"}"""))
        assertEquals("Only 1 left the shelf", answer("""{"status":"success","gate_notice":null,"parts_notice":"Only 1 left the shelf"}"""))
        assertEquals(null, answer("""{"status":"success","gate_notice":" "}"""))
    }

    @Test fun whatIsSentIsTheContracts() {
        val gson = Gson()
        assertEquals("""{"action":"tick","wo_id":5185,"task":0,"completed":false}""",
            gson.toJson(CompanionWoRequestDto(action = "tick", wo_id = 5185, task = 0, completed = false)))
        val tasks = listOf(WoTask(0, "a", 5, false), WoTask(1, "b", 5, false), WoTask(2, "c", 5, false))
        assertEquals("a time only for a ticked task whose time is known",
            """[{"completed":true,"ticked_at":"1970-01-01T00:01:00Z"},{"completed":false},{"completed":true}]""",
            gson.toJson(WorkOrderTasks.ticks(tasks, setOf(0, 2), mapOf(0 to 60_000L, 1 to 90_000L))))
    }
}
