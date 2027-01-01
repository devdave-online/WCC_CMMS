package com.example.wcc_companion_app.ui.workorders

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.BuildCircle
import androidx.compose.material.icons.rounded.Event
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.graphics.Color
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.sync.QueueText
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.rails.RailText
import com.example.wcc_companion_app.ui.rails.WorkOrderRailStyle
import java.time.LocalDate

// Status color palette matching the website's CSS classes
private val StatusScheduled = Color(0xFFF59E0B)  // Amber
private val StatusInProgress = Color(0xFF3B82F6)  // Blue
private val StatusOverdue = Color(0xFFEF4444)     // Red
private val StatusCompleted = Color(0xFF22C55E)   // Green
private val StatusCancelled = Color(0xFF6B7280)   // Grey

private fun isOverdue(status: String?, scheduledDate: String?): Boolean =
    WorkOrderDays.isOverdue(status, scheduledDate, LocalDate.now())

private fun getStatusColor(status: String?, scheduledDate: String?): Color = when {
    isOverdue(status, scheduledDate) -> StatusOverdue
    status == "Scheduled" -> StatusScheduled
    status == "In Progress" -> StatusInProgress
    status == "Completed" -> StatusCompleted
    else -> StatusCancelled
}

private fun getDisplayStatus(status: String?, scheduledDate: String?): String =
    if (isOverdue(status, scheduledDate)) ModuleText.s(R.string.ui_card_pill_overdue)
    else status?.let(StatusWords::orderBadge) ?: ModuleText.s(R.string.ui_card_pill_unknown)

/**
 * A work order on the rail (CA-27 "Hero, refined"): status + date pills, WO-number, title, scope, then the
 * machine, when it is due, the estimate and the priority. Queued / conflicting local edits keep their
 * own status (QUEUED / CONFLICT), as before. Action: Open.
 */
@Composable
fun WorkOrderMmmItem(
    wo: WorkOrderDto,
    isFocused: Boolean,
    onTakeover: (WorkOrderDto) -> Unit
) {
    val isConflict = wo.sync_state.equals("CONFLICT", true)
    val isDirty = wo.sync_state.equals("DIRTY", true)
    val statusColor = if (isConflict) StatusOverdue else getStatusColor(wo.status, wo.scheduled_date)
    val displayStatus = when {
        isConflict -> ModuleText.s(R.string.ui_card_pill_conflict)
        isDirty -> ModuleText.s(R.string.ui_card_pill_queued)
        else -> getDisplayStatus(wo.status, wo.scheduled_date)
    }
    val primary = MaterialTheme.colorScheme.primary
    val actions = listOf(OrbiterAction(Icons.Rounded.PlayArrow, ModuleText.s(R.string.ui_card_act_open), { onTakeover(wo) }, primary))

    val model = remember(wo, displayStatus, statusColor) {
        val today = LocalDate.now()
        val due = RailText.day(wo.due_date ?: wo.scheduled_date, today)
        HeroModel(
            icon = Icons.Rounded.BuildCircle,
            hue = statusColor,
            id = "WO-${wo.wo_id}",
            title = wo.title.ifBlank { ModuleText.s(R.string.ui_card_work_order) },
            body = wo.description?.takeIf { it.isNotBlank() } ?: wo.equip_name,
            pills = listOfNotNull(
                PillSpec(displayStatus, statusColor),
                due?.let {
                    val late = WorkOrderDays.isRunningLate(wo.status, wo.scheduled_date, today)
                    PillSpec(it, if (late) StatusOverdue else Color(0xFF3B82F6), dot = false, icon = Icons.Rounded.Event)
                },
            ),
            facts = listOfNotNull(
                wo.equip_name?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_machine) to it },
                due?.let { ModuleText.s(R.string.ui_card_due) to it },
                RailText.hours(wo.estimated_hours)?.let { ModuleText.s(R.string.ui_card_estimate) to it },
                wo.priority?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_priority) to StatusWords.priorityWord(it) },
                RailText.day(wo.scheduled_date, today)?.let { ModuleText.s(R.string.ui_card_scheduled) to it },
                wo.conflict_message?.takeIf { isConflict && it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_conflict) to QueueText.show(it) },
            ),
        )
    }

    RailItemScaffold(model, actions, isFocused, topClearance = WorkOrderRailStyle.cardTopClearance)
}
