package com.example.wcc_companion_app.data.remote.models

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-55: a work order's tasks as the server snapshots them, and the ticks sent back by their place in the list. */
class WorkOrderTasksTest {

    private val stored = """[{"task_desc":"Check the oil","expected_time_mins":"10","completed":false},
        {"task_desc":"Grease the ways","expected_time_mins":5,"completed":false}]"""

    @Test fun theServersListReads() {
        val tasks = WorkOrderTasks.parse(stored)
        assertEquals(listOf(WoTask(0, "Check the oil", 10, false), WoTask(1, "Grease the ways", 5, false)), tasks)
        assertEquals(15, WorkOrderTasks.expectedMinutes(tasks))
    }

    @Test fun noListOrADamagedOneIsNoTasks() {
        assertTrue(WorkOrderTasks.parse(null).isEmpty())
        assertTrue(WorkOrderTasks.parse("").isEmpty())
        assertTrue(WorkOrderTasks.parse("not json").isEmpty())
        assertTrue(WorkOrderTasks.parse("""{"task_desc":"x"}""").isEmpty())
    }

    @Test fun anUnreadableEntryKeepsItsPlaceForTheTicks() {
        val tasks = WorkOrderTasks.parse("""[{"task_desc":"A"}, "junk", {"task_desc":"C","expected_time_mins":3}]""")
        assertEquals(listOf(0, 2), tasks.map { it.index })
        assertEquals(listOf(WoTick(true), WoTick(false), WoTick(true)), WorkOrderTasks.ticks(tasks, setOf(0, 2)))
        assertEquals("a missing time is none", 0, tasks[0].expectedMins)
    }

    @Test fun aTickIsReadAsPhpReadsIt() {
        val tasks = WorkOrderTasks.parse("""[{"completed":true},{"completed":1},{"completed":"1"},{"completed":"0"},{"completed":0},{"completed":""},{}]""")
        assertEquals(listOf(true, true, true, false, false, false, false), tasks.map { it.done })
    }

    @Test fun noTasksSendNoTicks() {
        assertTrue(WorkOrderTasks.ticks(emptyList(), emptySet()).isEmpty())
    }
}
