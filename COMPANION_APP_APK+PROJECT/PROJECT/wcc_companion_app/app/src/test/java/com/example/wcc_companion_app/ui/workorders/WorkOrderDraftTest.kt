package com.example.wcc_companion_app.ui.workorders

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-103: ticked tasks and notes on a work order survive leaving it, per person and order, until Complete. */
class WorkOrderDraftTest {

    @Test fun whatWasTickedAndTypedSurvivesItsJson() {
        val d = WorkOrderDraft(ticked = setOf(0, 2), notes = "bearings quiet", savedAt = 42L)
        assertEquals(d, WorkOrderDraft.fromJson(d.toJson().toString()))
    }

    /** David 19 Dec 2026: each step's tick time and a fast reason survive leaving the order too. */
    @Test fun tickTimesAndTheFastReasonSurvive() {
        val d = WorkOrderDraft(ticked = setOf(0, 1), notes = "n", savedAt = 1L, tickedAt = mapOf(0 to 1_000L, 1 to 2_000L),
            fastReason = "Two of us on it")
        assertEquals(d, WorkOrderDraft.fromJson(d.toJson().toString()))
        assertEquals("a reason alone is worth keeping", false, WorkOrderDraft(fastReason = "x").isEmpty)
    }

    /** CA-104: a task taken back offline must not come back ticked from the server's older copy. */
    @Test fun aTaskTakenBackIsRememberedButNotAnnounced() {
        val d = WorkOrderDraft(takenBack = setOf(1), savedAt = 3L)
        assertEquals(false, d.isEmpty)
        assertEquals("nothing to say 'is back' about", false, d.hasInput)
        assertEquals(d, WorkOrderDraft.fromJson(d.toJson().toString()))
    }

    @Test fun aDraftFromBeforeStepTimesStillReads() {
        val d = WorkOrderDraft.fromJson("""{"ticked":[0,2],"notes":"old","savedAt":5}""")
        assertEquals(setOf(0, 2), d?.ticked)
        assertEquals(emptyMap<Int, Long>(), d?.tickedAt)
        assertEquals("", d?.fastReason)
    }

    @Test fun aTimeForATaskNoLongerTickedIsDropped() {
        val d = WorkOrderDraft.fromJson("""{"ticked":[0],"notes":"n","tickedAt":{"0":1000,"1":2000,"x":3,"2":-1}}""")
        assertEquals(mapOf(0 to 1000L), d?.tickedAt)
    }

    @Test fun anUntouchedOrderKeepsNoDraft() {
        assertTrue(WorkOrderDraft().isEmpty)
        assertTrue(WorkOrderDraft(notes = "   ").isEmpty)
        assertNull(WorkOrderDraft.fromJson(WorkOrderDraft().toJson().toString()))
    }

    @Test fun aDamagedDraftIsNoDraft() {
        assertNull(WorkOrderDraft.fromJson("{not json"))
        assertNull(WorkOrderDraft.fromJson(null))
        assertEquals("a bad tick is dropped, the rest kept", setOf(1),
            WorkOrderDraft.fromJson("""{"ticked":[1,"x",-3],"notes":""}""")?.ticked)
    }

    @Test fun aDraftGoesWhenItsOrderIsNoLongerLive() {
        val keys = listOf("technician001|5181", "technician001|5179", "technician002|5179", "technician0012|5179")
        assertEquals(listOf("technician001|5179"), WorkOrderDraft.staleKeys(keys, "technician001", setOf(5181)))
        assertEquals(emptyList<String>(), WorkOrderDraft.staleKeys(keys, "technician001", setOf(5181, 5179)))
    }

    @Test fun eachPersonHasTheirOwnDraftPerOrder() {
        assertTrue(WorkOrderDraft.key("technician001", 5181) != WorkOrderDraft.key("technician002", 5181))
        assertTrue(WorkOrderDraft.key("technician001", 5181) != WorkOrderDraft.key("technician001", 5179))
    }
}
