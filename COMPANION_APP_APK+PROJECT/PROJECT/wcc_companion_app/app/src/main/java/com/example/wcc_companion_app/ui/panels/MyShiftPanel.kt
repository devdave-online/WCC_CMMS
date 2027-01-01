package com.example.wcc_companion_app.ui.panels

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.text.style.TextAlign
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.components.LocalEquipmentLookup
import com.example.wcc_companion_app.ui.components.WccTileLabel
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.rails.RailText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.equipment.ProductionAwarenessViewModel
import com.example.wcc_companion_app.ui.profile.ProfileViewModel
import com.example.wcc_companion_app.ui.theme.TicketStatusEscalated
import com.example.wcc_companion_app.ui.theme.TicketStatusHold
import com.example.wcc_companion_app.ui.theme.TicketStatusOpen
import com.example.wcc_companion_app.ui.theme.TicketStatusPending

/**
 * Rail-START: "what am I on right now".
 *
 * Identity comes from the **same** [ProfileViewModel] / `GET me` payload as Profile
 * (name, username, user_id) — refreshed every time this panel opens.
 *
 * - MY ACTIVE TICKETS: live statuses where pic matches username OR full name.
 * - MY WORK ORDERS: Scheduled / In Progress with assigned_to == my user_id only (Missed is closed, CA-55).
 * - OPEN FLOOR: all live tickets on the board (same pool as the Tickets rail).
 */
@Composable
fun MyShiftPanel(
    isDark: Boolean,
    tickets: List<TicketDto>,
    workOrders: List<WorkOrderDto>,
    onOpenTicket: (TicketDto) -> Unit,
    onOpenWorkOrder: (WorkOrderDto) -> Unit = {},
    onClose: () -> Unit,
    profileViewModel: ProfileViewModel = hiltViewModel(),
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    // Same request stack as Profile: GET /me (+ achievements if Profile loads them).
    val profileData by profileViewModel.userProfile.collectAsState()
    val pulse by productionVm.pulse.collectAsState()
    LaunchedEffect(Unit) {
        profileViewModel.refresh()
        productionVm.refresh()
    }

    // Field keys mirror UserProfileView (name / full_name / username / user_id).
    val userName = profileData?.get("username")?.toString()?.takeIf { it.isNotBlank() }
    val fullName = profileData?.get("name")?.toString()?.takeIf { it.isNotBlank() }
        ?: profileData?.get("full_name")?.toString()?.takeIf { it.isNotBlank() }
    val userId = (profileData?.get("user_id") as? Number)?.toInt()
        ?: (profileData?.get("id") as? Number)?.toInt()

    // PIC may be username or full display name depending on which path wrote the row.
    val identities = remember(userName, fullName) {
        listOfNotNull(userName, fullName)
            .map { it.trim().lowercase() }
            .filter { it.isNotEmpty() }
            .toSet()
    }
    val displayName = fullName?.takeIf { it.isNotBlank() }
        ?: userName?.takeIf { it.isNotBlank() }

    val liveStatuses = setOf("OPEN", "PENDING", "ESCALATED", "HOLD")
    val myTickets = remember(tickets, identities) {
        tickets.filter { t ->
            val st = t.status?.uppercase() ?: "OPEN"
            if (st !in liveStatuses) return@filter false
            val pic = t.pic?.trim()?.lowercase() ?: return@filter false
            pic in identities
        }.sortedWith(
            compareBy(
                { t ->
                    when (t.status?.uppercase()) {
                        "ESCALATED" -> 0
                        "OPEN" -> 1
                        "PENDING" -> 2
                        "HOLD" -> 3
                        else -> 4
                    }
                },
                { t ->
                    when (t.priority?.uppercase()) {
                        "CRITICAL", "HIGH" -> 0
                        "MEDIUM" -> 1
                        "LOW" -> 2
                        else -> 3
                    }
                }
            )
        )
    }

    // tickets list is already only live statuses from TicketViewModel — floor count = size.
    val openTickets = remember(tickets) {
        tickets.filter {
            val st = it.status?.uppercase() ?: "OPEN"
            st in liveStatuses
        }
    }
    val escalated = remember(tickets) {
        tickets.count { it.status.equals("ESCALATED", ignoreCase = true) }
    }
    val onHold = remember(tickets) {
        tickets.count { it.status.equals("HOLD", ignoreCase = true) }
    }

    // Strict assignment: never show someone else's WO when we know userId.
    val myWos = remember(workOrders, userId) {
        if (userId == null) emptyList()
        else workOrders.filter { wo ->
            val st = wo.status ?: ""
            // CA-55 / web X-13: Missed is closed on the server
            val active = st.equals("In Progress", true) || st.equals("Scheduled", true)
            active && wo.assigned_to == userId
        }.sortedBy { it.scheduled_date }
    }
    // CA-109: what is due, and on its own what is planned for later days
    val today = com.example.wcc_companion_app.ui.workorders.rememberToday()
    val (myDue, myLater) = remember(myWos, today) {
        com.example.wcc_companion_app.ui.workorders.WorkOrderDays.split(myWos, today)
    }

    PanelScaffold(
        isDark = isDark,
        title = ModuleText.s(R.string.mod_panel_my_shift),
        subtitle = displayName?.let { ModuleText.s(R.string.mod_panel_signed_in_as, it) } ?: ModuleText.s(R.string.ui_myshift_not_signed_in),
        edge = PanelEdge.START,
        onClose = onClose
    ) {
        // ── AT A GLANCE ──
        Row(Modifier.height(androidx.compose.foundation.layout.IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            StatTile(isDark, myTickets.size.toString(), ModuleText.s(R.string.ui_myshift_stat_my_tickets), Modifier.weight(1f))
            StatTile(isDark, openTickets.size.toString(), ModuleText.s(R.string.ui_myshift_stat_open_floor), Modifier.weight(1f))
            StatTile(isDark, escalated.toString(), ModuleText.s(R.string.ui_myshift_stat_escalated), Modifier.weight(1f), valueColor = if (escalated > 0) TicketStatusEscalated else null)
            StatTile(isDark, onHold.toString(), ModuleText.s(R.string.ui_myshift_stat_on_hold), Modifier.weight(1f))
        }

        pulse?.takeIf { it.available }?.let { p ->
            ProductionPulseChip(pulse = p, compact = false)
        }

        PanelCard(isDark, ModuleText.s(R.string.ui_myshift_active_tickets_n, myTickets.size)) {
            if (myTickets.isEmpty()) {
                PanelEmpty(
                    if (identities.isEmpty()) ModuleText.s(R.string.ui_myshift_no_identity)
                    else ModuleText.s(R.string.ui_myshift_no_tickets)
                )
            } else {
                Column {
                    myTickets.forEachIndexed { i, ticket ->
                        if (i > 0) PanelDivider()
                        TicketRow(isDark, ticket) { onOpenTicket(ticket) }
                    }
                }
            }
        }

        PanelCard(isDark, ModuleText.s(R.string.ui_myshift_work_orders_n, myDue.size)) {
            if (myDue.isEmpty()) {
                PanelEmpty(
                    if (userId == null) ModuleText.s(R.string.ui_myshift_no_profile)
                    else ModuleText.s(R.string.ui_myshift_no_wos)
                )
            } else {
                WorkOrderRows(myDue, onOpenWorkOrder)
            }
        }

        if (myLater.isNotEmpty()) {
            PanelCard(isDark, ModuleText.s(R.string.ui_myshift_wo_later_n, myLater.size)) {
                WorkOrderRows(myLater, onOpenWorkOrder)
            }
        }
    }
}

@Composable
private fun WorkOrderRows(orders: List<WorkOrderDto>, onOpen: (WorkOrderDto) -> Unit) {
    Column {
        orders.forEachIndexed { i, wo ->
            if (i > 0) PanelDivider()
            PanelRow(
                title = wo.title.ifBlank { ModuleText.s(R.string.ui_myshift_work_order) },
                id = "WO-${wo.wo_id}",
                subtitle = listOfNotNull(wo.status?.let(StatusWords::orderWord), wo.equip_name?.let(ModuleText::data), wo.scheduled_date?.let(ModuleText::data)).joinToString(" · "),
                dot = woDot(wo.status),
                onClick = { onOpen(wo) },
            )
        }
    }
}

/** A figure tile: the number large (tabular), its label small above nothing else; glass. */
@Composable
internal fun StatTile(
    isDark: Boolean,
    value: String,
    label: String,
    modifier: Modifier = Modifier,
    valueColor: androidx.compose.ui.graphics.Color? = null,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Top,     // the figures line up across a row
        modifier = modifier
            .fillMaxHeight()
            .glassSurface(glass, RoundedCornerShape((18 * LocalWccScale.current).dp), elevation = 6.dp)
            .padding(vertical = 14.dp, horizontal = 6.dp)
    ) {
        com.example.wcc_companion_app.ui.components.WccTileValue(
            value,
            color = valueColor?.let { toneText(it, glass.isDark) } ?: glass.text
        )
        WccTileLabel(label, Modifier.padding(top = 6.dp))
    }
}

private fun woDot(status: String?) = when {
    status.equals("In Progress", true) -> androidx.compose.ui.graphics.Color(0xFF3B82F6)
    status.equals("Missed", true) -> TicketStatusEscalated
    else -> TicketStatusPending
}

/** One of my tickets: status dot, ID, the machine (or the fault), how long it has been open. */
@Composable
private fun TicketRow(isDark: Boolean, ticket: TicketDto, onClick: () -> Unit) {
    val st = ticket.status?.uppercase() ?: "OPEN"
    val color = when (st) {
        "ESCALATED" -> TicketStatusEscalated
        "HOLD" -> TicketStatusHold
        "PENDING" -> TicketStatusPending
        else -> TicketStatusOpen
    }
    val machine = LocalEquipmentLookup.current(ticket.equip_id)?.equip_name
    val reported = com.example.wcc_companion_app.ui.tickets.TakeoverTiming.reportedAt(ticket.report_date, ticket.report_time)
    PanelRow(
        title = machine ?: ticket.fault_desc?.takeIf { it.isNotBlank() } ?: StatusWords.ticketBadge(st),
        id = ticket.ticket_id,
        subtitle = if (machine != null) ticket.fault_desc else StatusWords.ticketWord(st),
        dot = color,
        trailing = RailText.openFor(reported, java.time.LocalDateTime.now()),
        onClick = onClick,
    )
}
