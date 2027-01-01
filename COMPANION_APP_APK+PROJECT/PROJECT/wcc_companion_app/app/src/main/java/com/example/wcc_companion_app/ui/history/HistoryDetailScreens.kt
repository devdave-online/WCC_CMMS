package com.example.wcc_companion_app.ui.history

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.data.remote.models.TicketActionDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.remote.models.formatPartsList
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccDetailModal
import com.example.wcc_companion_app.ui.inventory.InventoryViewModel
import com.example.wcc_companion_app.ui.tickets.ActionTimelineCard
import com.example.wcc_companion_app.ui.tickets.TicketViewModel

@Composable
fun HistoryEventDetailScreen(
    ticket: TicketDto,
    onClose: () -> Unit,
    ticketViewModel: TicketViewModel = hiltViewModel()
) {
    var actions by remember { mutableStateOf<List<TicketActionDto>>(emptyList()) }
    var equipName by remember { mutableStateOf<String?>(null) }
    var comments by remember { mutableStateOf<List<com.example.wcc_companion_app.data.remote.models.TicketCommentDto>>(emptyList()) }
    // CA-48: a comment written here (queued when offline); a new epoch reads the comments again
    var commentsEpoch by remember { mutableStateOf(0) }
    var commentDraft by remember { mutableStateOf("") }
    var sending by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }

    LaunchedEffect(ticket.ticket_id) {
        equipName = ticketViewModel.fetchEquipmentName(ticket.equip_id)
        actions = ticketViewModel.fetchTicketActions(ticket.ticket_id)
    }
    LaunchedEffect(ticket.ticket_id, commentsEpoch) {
        comments = ticketViewModel.fetchTicketComments(ticket.ticket_id)
    }

    WccDetailModal(onDismiss = onClose) {
        WccDetailHeader(
            eyebrow = ModuleText.s(R.string.ui_hist_closed_event),
            title = ticket.ticket_id
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_tkt_equipment), equipName ?: "EQ-${ticket.equip_id}")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_pic), com.example.wcc_companion_app.ui.tickets.TicketPic.shown(ticket) ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_hist_fault),
            ticket.fault_desc ?: ModuleText.s(R.string.ui_search_no_description),
            showDivider = false
        )
        Spacer(modifier = Modifier.height(12.dp))
        WccEyebrow(ModuleText.s(R.string.ui_hist_timeline))
        Spacer(modifier = Modifier.height(8.dp))
        if (actions.isEmpty()) {
            Text(ModuleText.s(R.string.ui_tkt_no_actions), style = LocalWccType.current.small, color = LocalWccGlass.current.text2)
        } else {
            androidx.compose.foundation.layout.Column(verticalArrangement = androidx.compose.foundation.layout.Arrangement.spacedBy(8.dp)) {
                actions.forEach { ActionTimelineCard(it) }
            }
        }
        // CA-41 / web X-09: a closed ticket's comments, those that came after close-out marked so (as on the web)
        Spacer(modifier = Modifier.height(12.dp))
        WccEyebrow(ModuleText.s(R.string.ui_hist_comments))
        Spacer(modifier = Modifier.height(8.dp))
        if (comments.isNotEmpty()) {
            androidx.compose.foundation.layout.Column(verticalArrangement = androidx.compose.foundation.layout.Arrangement.spacedBy(8.dp)) {
                comments.forEach { com.example.wcc_companion_app.ui.tickets.CommentBubble(it) }
            }
            Spacer(modifier = Modifier.height(10.dp))
        }
        // CA-48 (web X-09 Q13): a note added to a closed ticket from the floor - kept, marked "after close-out"
        com.example.wcc_companion_app.ui.tickets.CommentComposer(
            draft = commentDraft,
            sending = sending,
            errorText = errorText,
            onDraftChange = { commentDraft = it; errorText = null },
            onSend = {
                val text = commentDraft.trim()
                if (text.isEmpty()) {
                    errorText = ModuleText.s(R.string.ui_tkt_comment_empty)
                } else {
                    sending = true
                    ticketViewModel.addComment(
                        ticketId = ticket.ticket_id,
                        text = text,
                        onComplete = { sending = false; commentDraft = ""; commentsEpoch++ },
                        onError = { msg -> sending = false; errorText = msg },
                    )
                }
            }
        )
    }
}

@Composable
fun HistoryWoDetailScreen(
    wo: WorkOrderDto,
    onClose: () -> Unit,
    inventoryViewModel: InventoryViewModel = hiltViewModel()
) {
    val catalog by inventoryViewModel.parts.collectAsState()
    // Ensure catalog is loaded so part_id resolves to names (user: part naming is OK)
    LaunchedEffect(Unit) {
        if (catalog.isEmpty()) inventoryViewModel.loadParts()
    }
    val partsLabel = remember(wo.parts_list, catalog) {
        formatPartsList(wo.parts_list, catalog)
    }

    WccDetailModal(onDismiss = onClose) {
        WccDetailHeader(
            eyebrow = ModuleText.s(R.string.ui_hist_completed_wo),
            title = "WO-${wo.wo_id}"
        )
        Text(
            wo.title,
            style = LocalWccType.current.cardTitleSmall,
            color = LocalWccGlass.current.text,
            modifier = Modifier.padding(bottom = 8.dp)
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_hist_description), wo.description ?: ModuleText.s(R.string.ui_search_no_description))
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_tkt_equipment),
            wo.equip_name ?: wo.equipment_id?.toString() ?: "—"
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_scheduled), wo.scheduled_date ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_completed), wo.completed_date ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_hist_parts),
            partsLabel,
            showDivider = false
        )
    }
}
