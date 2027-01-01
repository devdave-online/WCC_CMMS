package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.models.WoStepDto
import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.remote.models.WoTimingDto
import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-104: which ticks an order shows when the phone, the PC and other people tick the same one. */
class WorkOrderStepsTest {

    private fun server(vararg ticks: Pair<Int, Long?>, keeps: Boolean = true) = ServerSteps(mapOf(*ticks), keeps)

    @Test fun aTickMadeHereIsNeverDroppedUnsent() {
        val s = WorkOrderSteps().tick(0, 100L).tick(1, 200L).merge(server())
        assertEquals(setOf(0, 1), s.ticked)
        assertEquals(mapOf(0 to 100L, 1 to 200L), s.tickedAt)
    }

    @Test fun onceConfirmedTheServersStateCounts() {
        val s = WorkOrderSteps().tick(0, 100L).confirm(0, true)
        assertEquals("another person ticked first: that time stands", mapOf(0 to 50L), s.merge(server(0 to 50L)).tickedAt)
        assertEquals("taken back on the PC", emptySet<Int>(), s.merge(server()).ticked)
        assertEquals("an old server says nothing about ticks", setOf(0), s.merge(server(keeps = false)).ticked)
    }

    @Test fun aTaskTakenBackHereStaysOpenUntilTheServerKnows() {
        val s = WorkOrderSteps().tick(0, 100L).confirm(0, true).takeBack(0)
        assertEquals(emptySet<Int>(), s.merge(server(0 to 100L)).ticked)
        assertEquals("known: a new tick by someone else shows", setOf(0), s.confirm(0, false).merge(server(0 to 900L)).ticked)
        assertEquals("ticked again here", mapOf(0 to 300L), s.tick(0, 300L).merge(server(0 to 100L)).tickedAt)
    }

    @Test fun anAnswerToAnOlderTapChangesNothing() {
        val s = WorkOrderSteps().tick(0, 100L).takeBack(0)
        assertEquals(s, s.confirm(0, true))
        val again = s.tick(0, 300L)
        assertEquals(again, again.confirm(0, false))
    }

    @Test fun othersTicksShowWithTheirTimes() {
        val s = WorkOrderSteps().tick(1, 200L).merge(server(0 to 100L, 2 to null))
        assertEquals(setOf(0, 1, 2), s.ticked)
        assertEquals("done with no known time", mapOf(0 to 100L, 1 to 200L), s.tickedAt)
    }

    @Test fun theServersAnswerIsReadByPlace() {
        val timing = WoTimingDto(server_now = "2026-12-24 01:00:00", steps = listOf(WoStepDto(0, "2026-12-24 00:59:00"), WoStepDto(1, null)))
        val tasks = listOf(WoTask(0, "a", 5, true), WoTask(1, "b", 5, false), WoTask(2, "c", 5, true))
        assertEquals(ServerSteps(mapOf(0 to 40_000L, 2 to null), true), ServerSteps.of(tasks, timing, 100_000L))
        assertEquals(ServerSteps(mapOf(0 to null, 2 to null), false), ServerSteps.of(tasks, null, 100_000L))
    }
}
