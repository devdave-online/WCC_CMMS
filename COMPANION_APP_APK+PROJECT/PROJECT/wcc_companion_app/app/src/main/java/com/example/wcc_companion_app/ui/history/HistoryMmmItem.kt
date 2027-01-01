package com.example.wcc_companion_app.ui.history

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.BuildCircle
import androidx.compose.material.icons.rounded.History
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.TaskAlt
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.LocalEquipmentLookup
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.rails.HistoryRailStyle
import com.example.wcc_companion_app.ui.rails.RailText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.tickets.TakeoverTiming
import java.time.LocalDate
import java.time.LocalDateTime

private val Closed = Color(0xFF22C55E)

/** "2026-10-17 11:52:00" / ISO → a moment; null when unreadable. */
private fun parseMoment(s: String?): LocalDateTime? = s?.trim()?.takeIf { it.length >= 16 }
    ?.let { runCatching { LocalDateTime.parse(it.take(19).replace(' ', 'T')) }.getOrNull()
        ?: runCatching { LocalDateTime.parse(it.take(16).replace(' ', 'T')) }.getOrNull() }

/**
 * The History rail (CA-27 "Hero, refined"): the filter card first (closed events or completed work
 * orders), then one card per closed ticket / completed work order.
 */
@Composable
fun HistoryMmmItem(
    item: HistoryRailItem,
    isFocused: Boolean,
    onFilter: (HistoryFilter) -> Unit,
    onOpenEvent: (TicketDto) -> Unit,
    onOpenWo: (WorkOrderDto) -> Unit
) {
    when (item) {
        is HistoryRailItem.FilterCard -> FilterCard(item.mode, isFocused, onFilter)
        is HistoryRailItem.Event -> EventCard(item.ticket, isFocused, onOpenEvent)
        is HistoryRailItem.WorkOrder -> WoCard(item.wo, isFocused, onOpenWo)
    }
}

@Composable
private fun FilterCard(mode: HistoryFilter, isFocused: Boolean, onFilter: (HistoryFilter) -> Unit) {
    val primary = MaterialTheme.colorScheme.primary
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    // CA-64 (David, 7 Dec): the two explanations differ in length, so the card changed height at every switch.
    // Both are laid out on top of each other and only the chosen one shows: the card keeps the taller one's height.
    val model = remember(primary) {
        HeroModel(icon = Icons.Rounded.History, hue = primary, title = ModuleText.s(R.string.ui_card_history))
    }
    RailItemScaffold(
        model = model,
        actions = emptyList(),
        isFocused = isFocused,
        topClearance = HistoryRailStyle.cardTopClearance,
        footerInLandscape = true,
        footer = {
            Box(Modifier.fillMaxWidth().padding(top = 8.dp)) {
                FilterBody(ModuleText.s(R.string.ui_card_history_events_body), mode == HistoryFilter.EVENTS, type.body, glass.text2)
                FilterBody(ModuleText.s(R.string.ui_card_history_work_orders_body), mode == HistoryFilter.WORK_ORDERS, type.body, glass.text2)
            }
            Spacer(Modifier.height(18.dp))
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                Segment(ModuleText.s(R.string.ui_card_history_events), mode == HistoryFilter.EVENTS, Modifier.weight(1f)) { onFilter(HistoryFilter.EVENTS) }
                Segment(ModuleText.s(R.string.ui_card_history_work_orders), mode == HistoryFilter.WORK_ORDERS, Modifier.weight(1f)) { onFilter(HistoryFilter.WORK_ORDERS) }
            }
        },
    )
}

/** One filter's explanation; the other's stays laid out but unseen (and unread by TalkBack), so the card keeps its height. */
@Composable
private fun FilterBody(text: String, shown: Boolean, style: androidx.compose.ui.text.TextStyle, color: Color) {
    com.example.wcc_companion_app.ui.components.CardText(
        text, style, color, 3,
        if (shown) Modifier else Modifier.alpha(0f).clearAndSetSemantics { }
    )
}

/**
 * One of the two filter buttons: the module colour when chosen, glass otherwise; 52 dp for gloves. CA-64: clipped to
 * its pill before the press highlight, which was drawn as a square over the rounded button.
 */
@Composable
private fun Segment(label: String, selected: Boolean, modifier: Modifier, onClick: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val k = LocalWccScale.current
    val shape = RoundedCornerShape(50)
    Box(
        modifier = modifier
            .height((52 * k).dp)
            .clip(shape)
            .then(
                if (selected) Modifier.background(MaterialTheme.colorScheme.primary, shape)
                else Modifier.glassControl(glass, shape, hairline = true)
            )
            .clickable(onClick = onClick)
            .semantics { role = Role.Tab; this.selected = selected },
        contentAlignment = Alignment.Center
    ) {
        Text(label, style = type.button, color = if (selected) MaterialTheme.colorScheme.onPrimary else glass.text)
    }
}

@Composable
private fun EventCard(ticket: TicketDto, isFocused: Boolean, onOpen: (TicketDto) -> Unit) {
    val equipment = LocalEquipmentLookup.current(ticket.equip_id)
    val model = remember(ticket, equipment) {
        val now = LocalDateTime.now()
        val fault = ticket.fault_desc?.takeIf { it.isNotBlank() }
        HeroModel(
            icon = Icons.Rounded.TaskAlt,
            hue = Closed,
            id = ticket.ticket_id,
            title = equipment?.equip_name ?: fault ?: ModuleText.s(R.string.ui_card_closed_ticket),
            body = if (equipment != null) fault else null,
            pills = listOf(PillSpec(ModuleText.s(R.string.ui_card_pill_closed), Closed)),
            facts = listOfNotNull(
                RailText.reported(parseMoment(ticket.closed_at), now)?.let { ModuleText.s(R.string.ui_card_closed) to it },
                ticket.closed_by?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_by) to it },
                RailText.reported(TakeoverTiming.reportedAt(ticket.report_date, ticket.report_time), now)?.let { ModuleText.s(R.string.ui_card_reported) to it },
                com.example.wcc_companion_app.ui.tickets.TicketPic.fact(ticket)?.let { ModuleText.s(R.string.ui_card_pic) to it },
                equipment?.let { RailText.place(it.plant_name, it.line_name).takeIf(String::isNotBlank) }?.let { ModuleText.s(R.string.ui_card_line) to it },
                ticket.priority?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_priority) to StatusWords.priorityWord(it) },
            ),
        )
    }
    RailItemScaffold(model, listOf(OrbiterAction(Icons.Rounded.Info, ModuleText.s(R.string.ui_card_act_details), { onOpen(ticket) }, Closed)), isFocused,
        topClearance = HistoryRailStyle.cardTopClearance)
}

@Composable
private fun WoCard(wo: WorkOrderDto, isFocused: Boolean, onOpen: (WorkOrderDto) -> Unit) {
    val model = remember(wo) {
        val today = LocalDate.now()
        val mins = wo.labour_minutes
        HeroModel(
            icon = Icons.Rounded.BuildCircle,
            hue = Closed,
            id = "WO-${wo.wo_id}",
            title = wo.title.ifBlank { ModuleText.s(R.string.ui_card_work_order) },
            body = wo.equip_name,
            pills = listOf(PillSpec(StatusWords.orderBadge(wo.status ?: "Completed"), Closed)),
            facts = listOfNotNull(
                RailText.day(wo.completed_date, today)?.let { ModuleText.s(R.string.ui_card_completed) to it },
                wo.equip_name?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_machine) to it },
                mins?.takeIf { it > 0 }?.let {
                    ModuleText.s(R.string.ui_card_labour) to
                        (if (it >= 60) ModuleText.s(R.string.ui_card_labour_h_m, it / 60, it % 60) else ModuleText.s(R.string.ui_card_labour_m, it))
                },
                wo.priority?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_priority) to StatusWords.priorityWord(it) },
                RailText.day(wo.scheduled_date, today)?.let { ModuleText.s(R.string.ui_card_scheduled) to it },
                RailText.hours(wo.estimated_hours)?.let { ModuleText.s(R.string.ui_card_estimate) to it },
            ),
        )
    }
    RailItemScaffold(model, listOf(OrbiterAction(Icons.Rounded.Info, ModuleText.s(R.string.ui_card_act_details), { onOpen(wo) }, Closed)), isFocused,
        topClearance = HistoryRailStyle.cardTopClearance)
}
