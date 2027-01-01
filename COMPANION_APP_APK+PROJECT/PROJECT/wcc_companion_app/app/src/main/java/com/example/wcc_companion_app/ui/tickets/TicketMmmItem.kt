package com.example.wcc_companion_app.ui.tickets

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Assignment
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.PlayArrow
import androidx.compose.material.icons.rounded.PriorityHigh
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.LocalEquipmentLookup
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.rails.RailText
import com.example.wcc_companion_app.ui.rails.TicketRailStyle
import com.example.wcc_companion_app.ui.theme.*
import java.time.LocalDateTime

/** Status → colour (Color.kt; the app's own status colours, David's pick). */
internal fun ticketStatusColor(status: String?) = when (status?.uppercase()) {
    "ESCALATED" -> TicketStatusEscalated
    "OPEN" -> TicketStatusOpen
    "CLOSED" -> TicketStatusClosed
    "PENDING" -> TicketStatusPending
    "HOLD" -> TicketStatusHold
    else -> TicketStatusOpen
}

internal fun ticketPriorityColor(priority: String?) = when (priority?.lowercase()) {
    "critical" -> StatusCriticalityCritical
    "high" -> StatusCriticalityHigh
    "low" -> StatusCriticalityLow
    else -> StatusCriticalityNormal
}

/**
 * A ticket on the rail (CA-27 "Hero, refined"): status + priority pills, the machine as the title, the
 * fault as the description, then when it was reported, who has it, who announced it and how long it
 * has been open. Actions as before (web parity, _maint/active_tickets.php):
 *   OPEN / ESCALATED → Take over · PENDING → Close out · HOLD → Resume (the same take-over form)
 * CA-31: Close out shows only for accounts with the closeout_tickets right ([canCloseout]).
 * CA-38 / OP-64: Hold on every open ticket (on a held one it changes the reason), with hold_tickets ([canHold]).
 */
@Composable
fun TicketMmmItem(
    ticket: TicketDto,
    isFocused: Boolean,
    onTakeover: (TicketDto) -> Unit,
    onCloseout: (TicketDto) -> Unit,
    onHold: (TicketDto) -> Unit,
    canCloseout: Boolean = true,
    canHold: Boolean = true,
) {
    val status = ticket.status?.uppercase() ?: "OPEN"
    val statusColor = ticketStatusColor(status)
    val priority = ticket.priority?.lowercase() ?: "normal"
    val priorityColor = ticketPriorityColor(priority)
    val urgent = priority == "high" || priority == "critical"
    val equipment = LocalEquipmentLookup.current(ticket.equip_id)

    val actions = com.example.wcc_companion_app.data.repository.TicketHoldRules.cardActions(status, canCloseout, canHold).map { a ->
        when (a) {
            com.example.wcc_companion_app.data.repository.TicketHoldRules.Action.TAKE_OVER ->
                OrbiterAction(Icons.Rounded.PlayArrow, ModuleText.s(R.string.ui_card_act_take_over), { onTakeover(ticket) }, TicketStatusOpen)
            com.example.wcc_companion_app.data.repository.TicketHoldRules.Action.RESUME ->
                OrbiterAction(Icons.Rounded.PlayArrow, ModuleText.s(R.string.ui_card_act_resume), { onTakeover(ticket) }, TicketStatusHold)
            com.example.wcc_companion_app.data.repository.TicketHoldRules.Action.CLOSE_OUT ->
                OrbiterAction(Icons.Rounded.CheckCircle, ModuleText.s(R.string.ui_card_act_close_out), { onCloseout(ticket) }, TicketStatusClosed)
            com.example.wcc_companion_app.data.repository.TicketHoldRules.Action.HOLD ->
                OrbiterAction(Icons.Rounded.Lock, ModuleText.s(R.string.ui_card_act_hold), { onHold(ticket) }, TicketStatusHold)
        }
    }

    val model = remember(ticket, equipment) {
        val now = LocalDateTime.now()
        val reportedAt = TakeoverTiming.reportedAt(ticket.report_date, ticket.report_time)
        val fault = ticket.fault_desc?.takeIf { it.isNotBlank() }
        HeroModel(
            icon = Icons.Rounded.Assignment,
            hue = statusColor,
            id = ticket.ticket_id,
            // the machine a technician walks to; without it, the fault itself is the title
            title = equipment?.equip_name ?: fault ?: ModuleText.s(R.string.ui_card_no_fault_description),
            body = if (equipment != null) fault ?: ModuleText.s(R.string.ui_card_no_fault_description) else null,
            pills = listOf(
                PillSpec(StatusWords.ticketBadge(status), statusColor),
                PillSpec(StatusWords.priorityBadge(priority), priorityColor, dot = !urgent, icon = if (urgent) Icons.Rounded.PriorityHigh else null),
            ),
            facts = listOfNotNull(
                RailText.reported(reportedAt, now)?.let { ModuleText.s(R.string.ui_card_reported) to it },
                ModuleText.s(R.string.ui_card_pic) to (TicketPic.fact(ticket) ?: "—"),
                ticket.announced_by?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_announced_by) to it },
                RailText.openFor(reportedAt, now)?.let { ModuleText.s(R.string.ui_card_open_for) to it },
                equipment?.let { RailText.place(it.plant_name, it.line_name).takeIf(String::isNotBlank) }?.let { ModuleText.s(R.string.ui_card_line) to it },
                equipment?.asset_uuid?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_asset) to it },
            ),
        )
    }

    RailItemScaffold(model, actions, isFocused, topClearance = TicketRailStyle.cardTopClearance)
}
