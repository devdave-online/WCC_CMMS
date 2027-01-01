package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.repository.WorkOrderCompletion.Problem
import com.example.wcc_companion_app.data.repository.WorkOrderCompletion.Refusal
import java.time.LocalDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** CA-55: the phone checks a completion as the server does (inc/workorders.php wcc_wo_completion_refusal), in its order. */
class WorkOrderCompletionTest {

    private val tasks = listOf(WoTask(0, "Check", 10, false), WoTask(1, "Grease", 5, false))

    @Test fun aGoodCompletionPasses() {
        assertNull(WorkOrderCompletion.check(true, tasks, setOf(0, 1), 15 * 60L, "Done"))
        assertNull("an order without tasks needs only a note", WorkOrderCompletion.check(true, emptyList(), emptySet(), 5L, "Done"))
    }

    @Test fun theChecksComeInTheServersOrder() {
        assertEquals(Refusal(Problem.NOT_STARTED), WorkOrderCompletion.check(false, tasks, emptySet(), null, ""))
        assertEquals(Refusal(Problem.TASKS_OPEN), WorkOrderCompletion.check(true, tasks, setOf(0), 1L, ""))
        assertEquals(Refusal(Problem.FAST_REASON, 8, 15), WorkOrderCompletion.check(true, tasks, setOf(0, 1), 8 * 60L, ""))
        assertEquals(Refusal(Problem.NOTES_REQUIRED), WorkOrderCompletion.check(true, tasks, setOf(0, 1), 20 * 60L, "  "))
    }

    @Test fun aReasonOnlyBelowTheExpectedMinutes() {
        assertNull(WorkOrderCompletion.check(true, tasks, setOf(0, 1), 15 * 60L, "x"))
        assertEquals(Problem.FAST_REASON, WorkOrderCompletion.check(true, tasks, setOf(0, 1), 15 * 60L - 1, "x")?.problem)
    }

    /** David 19 Dec 2026: "Warn and ask reason" - faster than the minutes goes, with a reason; never refused for it. */
    @Test fun fasterThanTheMinutesGoesWithAReason() {
        assertNull(WorkOrderCompletion.check(true, tasks, setOf(0, 1), 60L, "Done", fastReason = "Two of us on it"))
        assertEquals("a blank reason is none", Problem.FAST_REASON,
            WorkOrderCompletion.check(true, tasks, setOf(0, 1), 60L, "Done", fastReason = "   ")?.problem)
        assertEquals("the note is still needed", Problem.NOTES_REQUIRED,
            WorkOrderCompletion.check(true, tasks, setOf(0, 1), 60L, "", fastReason = "Two of us on it")?.problem)
    }

    @Test fun fastIsTheWholeMinutesSoFarAgainstTheTasks() {
        assertEquals(WorkOrderCompletion.Fast(14, 15), WorkOrderCompletion.fast(tasks, 15 * 60L - 1))
        assertNull(WorkOrderCompletion.fast(tasks, 15 * 60L))
        assertNull("no time known", WorkOrderCompletion.fast(tasks, null))
        assertNull("tasks still being measured have no minutes: no time check",
            WorkOrderCompletion.fast(listOf(WoTask(0, "New code", 0, false)), 1L))
    }

    @Test fun aTimeThePhoneCannotTellIsLeftToTheServer() {
        assertNull(WorkOrderCompletion.check(true, tasks, setOf(0, 1), null, "x"))
    }

    @Test fun theStartIsReadInTheServersForm() {
        val now = LocalDateTime.of(2026, 11, 11, 14, 30, 0)
        assertEquals(1800L, WorkOrderCompletion.elapsedSecs("2026-11-11 14:00:00", now))
        assertEquals(1800L, WorkOrderCompletion.elapsedSecs("2026-11-11T14:00:00", now))
        assertNull("in the future", WorkOrderCompletion.elapsedSecs("2026-11-11 15:00:00", now))
        assertNull(WorkOrderCompletion.elapsedSecs(null, now))
        assertNull(WorkOrderCompletion.elapsedSecs("yesterday", now))
        assertEquals("2026-11-11 14:30:00", WorkOrderCompletion.stamp(now))
    }
}
