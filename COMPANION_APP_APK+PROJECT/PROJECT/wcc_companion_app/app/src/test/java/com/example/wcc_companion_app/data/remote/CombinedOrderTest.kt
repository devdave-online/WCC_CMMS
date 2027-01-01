package com.example.wcc_companion_app.data.remote

import com.example.wcc_companion_app.data.local.entity.LocalWorkOrderEntity
import com.example.wcc_companion_app.data.remote.models.CompanionWoResponseDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderTasks
import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** CA-107 and CA-108 (web section 19.2): the safety note, the levels of a combined order, and "covered by". */
class CombinedOrderTest {
    private val combined = """{"status":"success","data":{"wo_id":5190,"title":"Quarterly check","status":"Scheduled",
        "scheduled_date":"2026-12-25","safety_note":"Lock out the press.\nWear gloves.","covered_by_wo_id":null,
        "levels":[{"level_id":1,"name":"L1 Autonomous","own":false},{"level_id":2,"name":"L2 Preventive","own":true}],
        "covers":[{"wo_id":5186,"title":"Weekly check","scheduled_date":"2027-01-04"}],
        "checklist_data":"[{\"task_desc\":\"Clean\",\"level_id\":1,\"level_name\":\"L1 Autonomous\"},{\"task_desc\":\"Oil\",\"level_id\":1,\"level_name\":\"L1 Autonomous\"},{\"task_desc\":\"Replace belt\",\"level_id\":2,\"level_name\":\"L2 Preventive\"}]"}}"""

    private fun order(json: String) = Gson().fromJson(json, CompanionWoResponseDto::class.java).data!!

    @Test fun aCombinedOrderIsReadWhole() {
        val wo = order(combined)
        assertEquals("Lock out the press.\nWear gloves.", wo.safety_note)
        assertNull(wo.covered_by_wo_id)
        assertEquals(listOf("L1 Autonomous", "L2 Preventive"), wo.levels!!.map { it.name })
        assertEquals(5186, wo.covers!!.single().wo_id)
        val runs = WorkOrderTasks.byLevel(WorkOrderTasks.parse(wo.checklist_data))
        assertEquals(listOf("L1 Autonomous", "L2 Preventive"), runs.map { it.first })
        assertEquals("a task keeps its place in the whole list", listOf(listOf(0, 1), listOf(2)), runs.map { r -> r.second.map { it.index } })
    }

    @Test fun anOrdinaryOrderAndAnOlderServerHaveNoHeadingsAndNoNote() {
        val wo = order("""{"status":"success","data":{"wo_id":1,"title":"Check","checklist_data":"[{\"task_desc\":\"A\"},{\"task_desc\":\"B\"}]"}}""")
        assertNull(wo.safety_note); assertNull(wo.levels); assertNull(wo.covers); assertNull(wo.covered_by_wo_id)
        val runs = WorkOrderTasks.byLevel(WorkOrderTasks.parse(wo.checklist_data))
        assertEquals(1, runs.size); assertNull(runs[0].first); assertEquals(2, runs[0].second.size)
        assertEquals(0, WorkOrderTasks.byLevel(emptyList()).size)
    }

    @Test fun aLevelThatComesBackGetsItsHeadingAgain() {
        val tasks = WorkOrderTasks.parse("""[{"task_desc":"A","level_name":"L1"},{"task_desc":"B","level_name":"L2"},{"task_desc":"C","level_name":"L1"}]""")
        assertEquals(listOf("L1", "L2", "L1"), WorkOrderTasks.byLevel(tasks).map { it.first })
    }

    /** Offline the order comes from the phone's own copy: the note and the level headings must be in it. */
    @Test fun thePhonesOwnCopyKeepsTheNoteTheLevelsAndTheCover() {
        val copy = LocalWorkOrderEntity.fromDto(order(combined)).toDto()
        assertEquals("Lock out the press.\nWear gloves.", copy.safety_note)
        assertEquals(2, WorkOrderTasks.byLevel(WorkOrderTasks.parse(copy.checklist_data)).size)
        assertEquals(5190, LocalWorkOrderEntity.fromDto(order("""{"status":"success","data":{"wo_id":5186,"title":"Weekly check","status":"Cancelled","covered_by_wo_id":"5190"}}""")).toDto().covered_by_wo_id)
    }
}
