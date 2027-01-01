package com.example.wcc_companion_app.ui.tickets

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.Send
import androidx.compose.material3.*
import androidx.compose.runtime.*
import android.content.res.Configuration
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.TicketCommentDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccFormError
import com.example.wcc_companion_app.ui.components.WccFormSheet
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.equipment.ProductionAwarenessViewModel
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.ppr.wbFieldColors
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.toneText
import com.example.wcc_companion_app.ui.theme.StatusCriticalityCritical
import com.example.wcc_companion_app.ui.theme.StatusCriticalityHigh
import com.example.wcc_companion_app.ui.theme.StatusCriticalityLow
import com.example.wcc_companion_app.ui.theme.StatusCriticalityNormal
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl

/**
 * Ticket inspection overlay — mirrors the expanded child-row on
 * `_maint/active_tickets.php`: fault, equipment, PIC, timeline, live comments.
 */
@Composable
fun TicketDetailScreen(
    ticket: TicketDto,
    onClose: () -> Unit,
    viewModel: TicketViewModel = hiltViewModel(),
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    com.example.wcc_companion_app.ui.components.KeepScreenOn()
    val pulse by productionVm.pulse.collectAsState()
    var equipName by remember { mutableStateOf<String?>(null) }
    var actions by remember {
        mutableStateOf<List<com.example.wcc_companion_app.data.remote.models.TicketActionDto>>(emptyList())
    }
    var comments by remember { mutableStateOf<List<TicketCommentDto>>(emptyList()) }
    var pendingComments by remember { mutableStateOf<List<String>>(emptyList()) }   // CA-76
    // CA-79: the server could not be asked (offline) - say so, never "none"
    var actionsUnknown by remember { mutableStateOf(false) }
    var commentsUnknown by remember { mutableStateOf(false) }
    var loading by remember { mutableStateOf(true) }
    var commentDraft by remember { mutableStateOf("") }
    var sending by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }
    var commentsEpoch by remember { mutableIntStateOf(0) }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val now = java.time.LocalDateTime.now()
    val lifetime = com.example.wcc_companion_app.ui.rails.RailText.openFor(TicketTimes.parse(ticket.created_at), now)
    val workStarted = if (loading) "…" else if (actionsUnknown) "—" else TicketTimes.firstWorkStart(actions)
        ?.let { com.example.wcc_companion_app.ui.rails.RailText.reported(it, now) }
        ?: ModuleText.s(R.string.ui_tkt_not_started)

    LaunchedEffect(ticket.ticket_id, commentsEpoch) {
        if (commentsEpoch == 0) loading = true
        if (commentsEpoch == 0) {
            equipName = viewModel.fetchEquipmentName(ticket.equip_id)
            val a = viewModel.fetchTicketActionsOrNull(ticket.ticket_id)
            actions = a.orEmpty()
            actionsUnknown = a == null
            productionVm.refresh()
        }
        val c = viewModel.fetchTicketCommentsOrNull(ticket.ticket_id)
        comments = c.orEmpty()
        commentsUnknown = c == null
        pendingComments = viewModel.pendingComments(ticket.ticket_id)
        loading = false
    }

    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE

    fun sendComment() {
        val text = commentDraft.trim()
        if (text.isEmpty()) {
            errorText = ModuleText.s(R.string.ui_tkt_comment_empty)
        } else {
            sending = true
            viewModel.addComment(
                ticketId = ticket.ticket_id,
                text = text,
                onComplete = {
                    sending = false
                    commentDraft = ""
                    commentsEpoch++
                },
                onError = { msg ->
                    sending = false
                    errorText = msg
                }
            )
        }
    }

    /** Fault, timeline and comments: the same in both orientations. */
    @Composable
    fun Story() {
        WccEyebrow(ModuleText.s(R.string.ui_tkt_fault_description))
        Text(
            text = ticket.fault_desc ?: ModuleText.s(R.string.ui_tkt_no_description_provided),
            style = type.body,
            color = glass.text
        )
        WccEyebrow(ModuleText.s(R.string.ui_tkt_timeline))
        if (loading) {
            LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
        } else if (actionsUnknown) {
            Text(ModuleText.s(R.string.ui_snack_offline), style = type.small, color = glass.text2)
        } else if (actions.isEmpty()) {
            Text(ModuleText.s(R.string.ui_tkt_no_actions_yet), style = type.small, color = glass.text2)
        } else {
            actions.forEach { ActionTimelineCard(it) }
        }
        WccEyebrow(ModuleText.s(R.string.ui_tkt_live_comments))
        if (!loading && commentsUnknown) {
            Text(ModuleText.s(R.string.ui_snack_offline), style = type.small, color = glass.text2)
        }
        if (!loading && !commentsUnknown && comments.isEmpty() && pendingComments.isEmpty()) {
            Text(ModuleText.s(R.string.ui_tkt_no_comments), style = type.small, color = glass.text2)
        } else {
            comments.forEach { CommentBubble(it) }
            // CA-76: still on this phone - shown, so nobody types it twice
            val me = viewModel.myName()
            pendingComments.forEach { PendingCommentBubble(me, it) }
        }
    }

    /** Id, status and priority, the production pulse. */
    @Composable
    fun Head() {
        WccDetailHeader(eyebrow = ModuleText.s(R.string.ui_tkt_inspection), title = ticket.ticket_id, subtitle = null)
        Spacer(modifier = Modifier.height(10.dp))
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            val status = (ticket.status ?: "OPEN").uppercase()
            WccPill(StatusWords.ticketBadge(status), WccStatus.forWord(status) ?: MaterialTheme.colorScheme.primary)
            val priority = (ticket.priority ?: "normal").uppercase()
            WccPill(
                StatusWords.priorityBadge(priority),
                when (priority) {
                    "CRITICAL" -> StatusCriticalityCritical
                    "HIGH" -> StatusCriticalityHigh
                    "LOW" -> StatusCriticalityLow
                    else -> StatusCriticalityNormal
                }
            )
        }
        pulse?.takeIf { it.available }?.let { p ->
            Spacer(modifier = Modifier.height(if (isLandscape) 6.dp else 10.dp))
            ProductionPulseChip(
                pulse = p,
                compact = isLandscape,
                assetLine = equipName
            )
        }
    }

    WccFormSheet(onDismiss = onClose, wide = isLandscape) {
        if (isLandscape) {
            // Two panes, each its own scroll: id + meta left, fault/timeline/comments right — both fully
            // usable without fighting the short height of landscape phones.
            Row(
                modifier = Modifier
                    .fillMaxSize()
                    .padding(horizontal = 16.dp),
                horizontalArrangement = Arrangement.spacedBy(12.dp)
            ) {
                Column(
                    modifier = Modifier
                        .weight(0.42f)
                        .fillMaxHeight()
                        .verticalScroll(rememberScrollState())
                        .padding(vertical = 14.dp),
                    verticalArrangement = Arrangement.spacedBy(8.dp)
                ) {
                    Head()
                    MetaGrid(
                        equipName = equipName,
                        equipId = ticket.equip_id,
                        pic = TicketPic.shown(ticket),
                        announcedBy = ticket.announced_by,
                        reportDate = ticket.report_date,
                        reportTime = ticket.report_time,
                        lifetime = lifetime,
                        workStarted = workStarted,
                    )
                }
                Column(
                    modifier = Modifier
                        .weight(0.58f)
                        .fillMaxHeight()
                        .verticalScroll(rememberScrollState())
                        .padding(vertical = 14.dp),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    Story()
                    // CA-48 (web X-09 Q13): a closed ticket takes a comment too - the server keeps it marked "after close-out"
                    CommentComposer(
                        draft = commentDraft,
                        sending = sending,
                        errorText = errorText,
                        onDraftChange = { commentDraft = it; errorText = null },
                        onSend = { sendComment() }
                    )
                }
            }
        } else {
            Column(
                Modifier
                    .weight(1f)
                    .fillMaxWidth()
                    .padding(start = 20.dp, end = 20.dp, top = 20.dp, bottom = 14.dp)
            ) {
                Head()
                Spacer(modifier = Modifier.height(12.dp))
                Column(
                    modifier = Modifier
                        .weight(1f, fill = true)
                        .fillMaxWidth()
                        .verticalScroll(rememberScrollState()),
                    verticalArrangement = Arrangement.spacedBy(12.dp)
                ) {
                    MetaGrid(
                        equipName = equipName,
                        equipId = ticket.equip_id,
                        pic = TicketPic.shown(ticket),
                        announcedBy = ticket.announced_by,
                        reportDate = ticket.report_date,
                        reportTime = ticket.report_time,
                        lifetime = lifetime,
                        workStarted = workStarted,
                    )
                    Story()
                }
                // CA-48 (web X-09 Q13): a closed ticket takes a comment too - the server keeps it marked "after close-out"
                Spacer(modifier = Modifier.height(10.dp))
                CommentComposer(
                    draft = commentDraft,
                    sending = sending,
                    errorText = errorText,
                    onDraftChange = { commentDraft = it; errorText = null },
                    onSend = { sendComment() }
                )
            }
        }
    }
}

@Composable
internal fun CommentComposer(
    draft: String,
    sending: Boolean,
    errorText: String?,
    onDraftChange: (String) -> Unit,
    onSend: () -> Unit
) {
    errorText?.let {
        WccFormError(it)
        Spacer(modifier = Modifier.height(6.dp))
    }
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        OutlinedTextField(
            value = draft,
            onValueChange = onDraftChange,
            modifier = Modifier.weight(1f),
            singleLine = true,
            shape = RoundedCornerShape(16.dp),
            colors = wbFieldColors(),
            placeholder = { Text(ModuleText.s(R.string.ui_tkt_comment_hint)) },
            enabled = !sending
        )
        val canSend = !sending && draft.isNotBlank()
        val primary = MaterialTheme.colorScheme.primary
        val i = remember { MutableInteractionSource() }
        Box(
            modifier = Modifier
                .size(52.dp)
                .alpha(if (canSend || sending) 1f else 0.5f)
                .pressScale(i)
                .background(primary, CircleShape)
                .clickable(i, indication = null, enabled = canSend, onClick = onSend),
            contentAlignment = Alignment.Center
        ) {
            if (sending) {
                CircularProgressIndicator(
                    modifier = Modifier.size(20.dp),
                    strokeWidth = 2.dp,
                    color = MaterialTheme.colorScheme.onPrimary
                )
            } else {
                Icon(
                    Icons.AutoMirrored.Rounded.Send,
                    contentDescription = ModuleText.s(R.string.ui_tkt_send),
                    tint = MaterialTheme.colorScheme.onPrimary
                )
            }
        }
    }
}

@Composable
private fun MetaGrid(
    equipName: String?,
    equipId: Int,
    pic: String?,
    announcedBy: String?,
    reportDate: String?,
    reportTime: String?,
    lifetime: String?,
    workStarted: String,
) {
    val glass = LocalWccGlass.current
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(horizontal = 14.dp, vertical = 4.dp)
    ) {
        WccDetailInfoRow(ModuleText.s(R.string.ui_tkt_equipment), equipName ?: "EQ-$equipId")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_pic), pic?.takeIf { it.isNotBlank() } ?: ModuleText.s(R.string.ui_tkt_unassigned))
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_announced_by), announcedBy ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_card_reported),
            listOfNotNull(reportDate, reportTime).joinToString(" ").ifBlank { "—" },
        )
        // CA-55 / web OP-95: the ticket's lifetime since it was entered, and when real work started (a hold is not work)
        WccDetailInfoRow(ModuleText.s(R.string.ui_tkt_lifetime), lifetime ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_tkt_work_started), workStarted, showDivider = false)
    }
}

/** A ticket comment, with its X-09 marks (CA-41) - also on a closed event's details. */
@Composable
internal fun PendingCommentBubble(author: String?, text: String) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(12.dp)
    ) {
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
            Text(text = author ?: "", style = type.value, color = glass.text)
            Text(
                text = ModuleText.s(R.string.mod_wb_hour_unsent),
                style = type.small,
                color = toneText(com.example.wcc_companion_app.ui.theme.WccStatus.Amber, glass.isDark)
            )
        }
        Spacer(modifier = Modifier.height(4.dp))
        Text(text = text, style = type.body, color = glass.text2)
    }
}

@Composable
internal fun CommentBubble(comment: TicketCommentDto) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(12.dp)
    ) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween
        ) {
            Text(
                text = comment.author ?: ModuleText.s(R.string.ui_tkt_unknown),
                style = type.value,
                color = glass.text
            )
            Text(
                text = ModuleText.data(comment.created_at?.take(16)?.replace('T', ' ') ?: ""),
                style = type.small,
                color = glass.text2
            )
        }
        Spacer(modifier = Modifier.height(4.dp))
        Text(text = comment.comment_text ?: "", style = type.body, color = glass.text)
        // CA-41 / web X-09: when it was written if it reached the ticket late, and if it came after close-out
        val marks = EntryMarks.of(comment.made_at, comment.created_at, comment.after_state)
        val words = listOfNotNull(
            marks.madeSynced?.let { (made, synced) -> ModuleText.s(R.string.ui_entry_made_synced, made, synced) },
            marks.after?.let { a -> ModuleText.s(afterText(a, marks.fromPhone)) },
        )
        if (words.isNotEmpty()) {
            Text(
                text = words.joinToString(" · "),
                style = type.small,
                color = glass.text2,
                modifier = Modifier.padding(top = 4.dp)
            )
        }
    }
}

private fun afterText(a: EntryMarks.After, fromPhone: Boolean): Int = when (a) {
    EntryMarks.After.CLOSED -> if (fromPhone) R.string.ui_entry_synced_after_closed else R.string.ui_entry_after_closed
    EntryMarks.After.VOIDED -> if (fromPhone) R.string.ui_entry_synced_after_voided else R.string.ui_entry_after_voided
    EntryMarks.After.COMPLETED -> if (fromPhone) R.string.ui_entry_synced_after_completed else R.string.ui_entry_after_completed
    EntryMarks.After.CANCELLED -> if (fromPhone) R.string.ui_entry_synced_after_cancelled else R.string.ui_entry_after_cancelled
}

@Composable
fun HorizontalDivider(modifier: Modifier = Modifier, alpha: Float = 0.1f) {
    Box(
        modifier = modifier
            .fillMaxWidth()
            .height(1.dp)
            .background(MaterialTheme.colorScheme.outline.copy(alpha = alpha))
    )
}
