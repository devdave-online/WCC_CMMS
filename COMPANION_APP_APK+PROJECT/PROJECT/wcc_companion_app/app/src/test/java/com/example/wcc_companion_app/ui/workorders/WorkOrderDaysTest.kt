package com.example.wcc_companion_app.ui.workorders

import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate

/** CA-109 (web section 19.3): orders made ahead stay apart from what is due today or late. */
class WorkOrderDaysTest {
    private val today = LocalDate.of(2026, 12, 25)

    @Test fun onlyAScheduledOrderOfADayToComeIsLater() {
        assertTrue(WorkOrderDays.isLater("Scheduled", "2026-12-26", today))
        assertTrue(WorkOrderDays.isLater("scheduled", "2027-01-20 00:00:00", today))
        assertFalse("due today", WorkOrderDays.isLater("Scheduled", "2026-12-25", today))
        assertFalse("late", WorkOrderDays.isLater("Scheduled", "2026-12-24", today))
        assertFalse("somebody started it early", WorkOrderDays.isLater("In Progress", "2027-01-20", today))
        assertFalse("no day", WorkOrderDays.isLater("Scheduled", null, today))
        assertFalse("a day the phone cannot read is not hidden", WorkOrderDays.isLater("Scheduled", "soon", today))
        assertFalse(WorkOrderDays.isLater(null, "2027-01-20", today))
    }

    /** CA-113: overdue as the PC counts it; a started one past its day is running late instead. */
    @Test fun overdueMeansNobodyStartedItAndAStartedOneIsRunningLate() {
        assertTrue(WorkOrderDays.isOverdue("Scheduled", "2026-12-18", today))
        assertTrue(WorkOrderDays.isOverdue("Scheduled", "2026-12-24 00:00:00", today))
        assertFalse("due today", WorkOrderDays.isOverdue("Scheduled", "2026-12-25", today))
        assertFalse("somebody works on it", WorkOrderDays.isOverdue("In Progress", "2026-12-18", today))
        assertTrue(WorkOrderDays.isRunningLate("In Progress", "2026-12-18", today))
        assertFalse("its day is today", WorkOrderDays.isRunningLate("In Progress", "2026-12-25", today))
        assertFalse("nobody started it", WorkOrderDays.isRunningLate("Scheduled", "2026-12-18", today))
        for (closed in listOf("Completed", "Cancelled", "Missed", null)) {
            assertFalse(WorkOrderDays.isOverdue(closed, "2026-12-18", today))
            assertFalse(WorkOrderDays.isRunningLate(closed, "2026-12-18", today))
        }
        assertFalse("no day", WorkOrderDays.isOverdue("Scheduled", null, today))
    }

    @Test fun theListIsSplitInItsOwnOrderAndMovesAtMidnight() {
        val orders = listOf(
            WorkOrderDto(1, status = "Scheduled", scheduled_date = "2026-12-20"),
            WorkOrderDto(2, status = "Scheduled", scheduled_date = "2026-12-25"),
            WorkOrderDto(3, status = "Scheduled", scheduled_date = "2026-12-26"),
            WorkOrderDto(4, status = "Scheduled", scheduled_date = "2027-01-25"),
        )
        val (due, later) = WorkOrderDays.split(orders, today)
        assertEquals(listOf(1, 2), due.map { it.wo_id })
        assertEquals(listOf(3, 4), later.map { it.wo_id })
        assertEquals(listOf(1, 2, 3), WorkOrderDays.split(orders, today.plusDays(1)).first.map { it.wo_id })
    }
}
