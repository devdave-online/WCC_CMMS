package com.example.wcc_companion_app.ui.sync

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import android.content.res.Configuration
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CloudUpload
import androidx.compose.material.icons.rounded.PhotoCamera
import androidx.compose.material.icons.rounded.Sync
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.sync.QueueText
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccIconTile
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.ppr.GlassButton
import com.example.wcc_companion_app.ui.ppr.WbButtons
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * Outbox transparency — pending ops + photo uploads, retry, honest errors.
 * Opened from the Live badge when there is queue or on demand.
 * CA-49: the app's glass look, every text in en.json.
 */
@Composable
fun OutboxSheet(
    onDismiss: () -> Unit,
    onRetry: () -> Unit,
    viewModel: OutboxViewModel = hiltViewModel(),
) {
    val loadedOps by viewModel.openOps.collectAsState()
    val loading = loadedOps == null
    val ops = loadedOps.orEmpty()
    val media by viewModel.openMedia.collectAsState()
    val othersWaiting by viewModel.othersWaiting.collectAsState()
    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    // CA-04: nothing leaves this list unless the server has it; a refusal stays, with its reason
    val toSend = ops.filter { it.status != "REFUSED" && it.status != "KEPT" }
    // CA-43: work the server kept after a change (closed, voided, superseded ...) - it has it, nothing changed
    val late = ops.filter { it.status == "KEPT" }
    val attention = ops.filter { it.status == "REFUSED" && it.acknowledgedAt == null }
    val kept = ops.filter { it.status == "REFUSED" && it.acknowledgedAt != null }
    val failedMedia = media.count { it.status == "FAILED" }
    val refusedMedia = media.count { it.status == "REFUSED" }   // CA-41: kept, not waiting
    val total = toSend.size + media.size - refusedMedia
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    WccWindowDialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false)
    ) {
        Column(
            modifier = Modifier
                // CA-23: phone-sized on a tablet (was ~750 dp in portrait), like the login card; phones
                // unchanged. The cap goes FIRST: after fillMaxWidth the width is already fixed and
                // widthIn can no longer narrow it.
                // Landscape takes the whole cap: 72% of 520 dp was a cramped 374 dp.
                .widthIn(max = 520.dp)
                .fillMaxWidth(if (isLandscape) 1f else 0.94f)
                .fillMaxHeight(if (isLandscape) 0.9f else 0.78f)
                .windowInsetsPadding(WindowInsets.systemBars)
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(18.dp)
        ) {
            val title = @Composable {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    WccIconTile(Icons.Rounded.CloudUpload, MaterialTheme.colorScheme.primary, size = 44.dp, glyph = 24.dp)
                    Spacer(modifier = Modifier.width(12.dp))
                    Column(modifier = Modifier.weight(1f)) {
                        com.example.wcc_companion_app.ui.components.WccShortTitle(ModuleText.s(R.string.outbox_title))
                        Text(
                            when {
                                loading -> ModuleText.s(R.string.ui_sync_checking)
                                attention.isNotEmpty() || refusedMedia > 0 ->
                                    ModuleText.s(R.string.ui_sync_refused_n, attention.size + refusedMedia)
                                late.isNotEmpty() && total == 0 -> stringResource(R.string.ui_late_subtitle, late.size)
                                total == 0 && kept.isNotEmpty() ->
                                    ModuleText.s(R.string.ui_sync_nothing_kept, kept.size)
                                total == 0 -> ModuleText.s(R.string.ui_sync_all_clear)
                                failedMedia > 0 || toSend.any { it.status == "FAILED" } ->
                                    ModuleText.s(R.string.ui_sync_waiting_retry, total)
                                else -> ModuleText.s(R.string.ui_sync_waiting, total)
                            },
                            style = type.small,
                            color = glass.text2
                        )
                    }
                }
            }
            // in landscape the title scrolls with the list: fixed, it left the rows a thin band of the short screen
            if (!isLandscape) {
                title()
                Spacer(modifier = Modifier.height(12.dp))
            }

            LazyColumn(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                if (isLandscape) item { title() }
                if (!loading && ops.isEmpty() && media.isEmpty()) {
                    item {
                        Text(
                            ModuleText.s(R.string.ui_sync_empty),
                            style = type.body,
                            color = glass.text2,
                            modifier = Modifier.padding(vertical = 24.dp)
                        )
                    }
                }
                if (attention.isNotEmpty()) {
                    item { SectionHeader(ModuleText.s(R.string.ui_sync_sec_attention, attention.size)) }
                    items(attention, key = { it.opId }) { op ->
                        OpRow(op, onSendAgain = { viewModel.sendAgain(op.opId) }, onGotIt = { viewModel.acknowledge(op.opId) })
                    }
                }
                if (late.isNotEmpty()) {
                    item { SectionHeader(stringResource(R.string.ui_late_section, late.size)) }
                    items(late, key = { it.opId }) { op -> LateRow(op, onGotIt = { viewModel.dismissKept(op.opId) }) }
                }
                if (toSend.isNotEmpty()) {
                    item { SectionHeader(ModuleText.s(R.string.ui_sync_sec_to_send, toSend.size)) }
                    items(toSend, key = { it.opId }) { op -> OpRow(op) }
                }
                if (media.isNotEmpty()) {
                    item { SectionHeader(ModuleText.s(R.string.ui_sync_sec_photos, media.size)) }
                    items(media, key = { it.mediaId }) { m ->
                        MediaRow(m, onSendAgain = { viewModel.sendPhotoAgain(m.mediaId) }, onRemove = { viewModel.removePhoto(m.mediaId) })
                    }
                }
                if (kept.isNotEmpty()) {
                    item { SectionHeader(ModuleText.s(R.string.ui_sync_sec_kept, kept.size)) }
                    items(kept, key = { it.opId }) { op -> OpRow(op, onSendAgain = { viewModel.sendAgain(op.opId) }) }
                }
                if (othersWaiting > 0) {
                    item {
                        Text(
                            if (othersWaiting == 1) ModuleText.s(R.string.ui_sync_others_one)
                            else ModuleText.s(R.string.ui_sync_others_many, othersWaiting),
                            style = type.small,
                            color = glass.text2,
                            modifier = Modifier.padding(top = 8.dp)
                        )
                    }
                }
            }

            Spacer(modifier = Modifier.height(12.dp))
            WbButtons(
                cancel = ModuleText.s(R.string.outbox_close),
                onCancel = onDismiss,
                confirm = ModuleText.s(R.string.outbox_retry),
                enabled = total > 0,
                onConfirm = onRetry,
            )
        }
    }
}

@Composable
private fun SectionHeader(title: String) {
    WccEyebrow(title, modifier = Modifier.padding(top = 6.dp, bottom = 2.dp))
}

/** Floor-readable outbox labels (Wave 1 offline harden). */
private fun humanOpType(type: String): String = when (type) {
    "WO_START" -> ModuleText.s(R.string.ui_sync_op_wo_start)
    "WO_COMPLETE" -> ModuleText.s(R.string.ui_sync_op_wo_complete)
    "WO_TICK" -> ModuleText.s(R.string.ui_sync_op_wo_tick)
    "TAKEOVER" -> ModuleText.s(R.string.ui_sync_op_takeover)
    "TAKEOVER_HOLD" -> ModuleText.s(R.string.ui_sync_op_takeover_hold)
    "RESUME" -> ModuleText.s(R.string.ui_sync_op_resume)
    "CLOSEOUT" -> ModuleText.s(R.string.ui_sync_op_closeout)
    "HOLD" -> ModuleText.s(R.string.ui_sync_op_hold)
    "COMMENT" -> ModuleText.s(R.string.ui_sync_op_comment)
    // CA-21 / CA-22 rows read "Wb hours", "Ppcl record" (found writing the phone chapter of the manual, CA-44)
    "WB_HOURS" -> ModuleText.s(R.string.ui_sync_op_wb_hours)
    "WB_CLOSE" -> ModuleText.s(R.string.mod_wb_close)
    "PPCL_RECORD" -> ModuleText.s(R.string.mod_pc_register)
    else -> type.replace('_', ' ').lowercase().replaceFirstChar { it.uppercase() }
}

/** retryCount counts failed sends (a refusal is not one). */
private fun failedTries(n: Int): String? = when {
    n <= 0 -> null
    n == 1 -> ModuleText.s(R.string.ui_sync_failed_one)
    else -> ModuleText.s(R.string.ui_sync_failed_many, n)
}

private fun humanOpTarget(ticketId: String): String = when {
    ticketId.startsWith("wo:") -> "WO-${ticketId.removePrefix("wo:")}"
    ticketId.startsWith("ticket:") -> ticketId.removePrefix("ticket:")
    else -> ticketId
}

/** One queue row's frame: an icon in the status hue, its name, its status pill, then its lines. */
@Composable
private fun QueueRow(icon: ImageVector, hue: Color, name: String, pill: String, content: @Composable () -> Unit) {
    val glass = LocalWccGlass.current
    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(12.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Icon(icon, contentDescription = null, tint = toneText(hue, glass.isDark), modifier = Modifier.size(18.dp))
            Spacer(modifier = Modifier.width(8.dp))
            Text(
                name,
                style = LocalWccType.current.value,
                color = glass.text,
                modifier = Modifier.weight(1f).padding(end = 8.dp)
            )
            WccPill(pill, hue)
        }
        content()
    }
}

@Composable
private fun OpRow(op: PendingTicketOpEntity, onSendAgain: (() -> Unit)? = null, onGotIt: (() -> Unit)? = null) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val statusColor = when (op.status) {
        "REFUSED" -> WccStatus.Red
        "FAILED", "IN_FLIGHT" -> WccStatus.Amber
        else -> MaterialTheme.colorScheme.primary
    }
    QueueRow(Icons.Rounded.Sync, statusColor, humanOpType(op.type), humanStatus(op.status)) {
        Spacer(modifier = Modifier.height(4.dp))
        Text(humanOpTarget(op.ticketId), style = type.mono, color = glass.text2)
        val err = op.lastError?.let(QueueText::show)
        val current = op.status == "REFUSED" || op.status == "FAILED"
        if (!err.isNullOrBlank() && !current) {
            // sent again by its owner: the old reply is history, not a live error
            Spacer(modifier = Modifier.height(4.dp))
            Text(
                ModuleText.s(R.string.ui_sync_earlier, err),
                style = type.small,
                color = glass.text3,
                maxLines = 3,
                overflow = TextOverflow.Ellipsis
            )
        } else if (!err.isNullOrBlank()) {
            val tone = toneText(WccStatus.Red, glass.isDark)
            Spacer(modifier = Modifier.height(4.dp))
            Row(verticalAlignment = Alignment.Top) {
                Icon(
                    Icons.Rounded.Warning,
                    contentDescription = null,
                    tint = tone,
                    modifier = Modifier.padding(top = 2.dp).size(14.dp)
                )
                Spacer(modifier = Modifier.width(6.dp))
                Text(err, style = type.small, color = tone, maxLines = 3, overflow = TextOverflow.Ellipsis)
            }
        }
        Text(
            listOfNotNull(ModuleText.s(R.string.ui_sync_done_at, formatAge(op.madeAtServer ?: op.createdAt)), failedTries(op.retryCount))
                .joinToString(" · "),
            style = type.small,
            color = glass.text3,
            modifier = Modifier.padding(top = 4.dp)
        )
        if (onSendAgain != null || onGotIt != null) {
            Row(
                horizontalArrangement = Arrangement.spacedBy(8.dp),
                modifier = Modifier.fillMaxWidth().padding(top = 8.dp)
            ) {
                if (onSendAgain != null) {
                    GlassButton(ModuleText.s(R.string.ui_sync_send_again), Modifier.weight(1f), onSendAgain)
                }
                if (onGotIt != null) {
                    WccPrimaryButton(
                        label = ModuleText.s(R.string.ui_guide_got_it),
                        onClick = onGotIt,
                        modifier = Modifier.weight(1f),
                        height = 48.dp,
                    )
                }
            }
        }
    }
}

/** CA-43: what the server said the record already was, in the app's words (the row keeps only the code). */
@Composable
private fun lateText(afterState: String?): String = stringResource(
    when (afterState) {
        "closed" -> R.string.ui_late_closed
        "voided" -> R.string.ui_late_voided
        "superseded" -> R.string.ui_late_superseded
        com.example.wcc_companion_app.data.sync.OutboxRules.ALSO_SIGNED -> R.string.ui_late_also_signed
        "completed" -> R.string.ui_late_completed
        "cancelled" -> R.string.ui_late_cancelled
        "missed" -> R.string.ui_late_missed
        else -> R.string.ui_late_other
    }
)

/** CA-43: a late action the server kept - not an error: it has it, and it changed nothing. */
@Composable
private fun LateRow(op: PendingTicketOpEntity, onGotIt: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    QueueRow(Icons.Rounded.CloudUpload, MaterialTheme.colorScheme.primary, humanOpType(op.type), stringResource(R.string.ui_late_pill)) {
        Spacer(modifier = Modifier.height(4.dp))
        Text(humanOpTarget(op.ticketId), style = type.mono, color = glass.text2)
        Spacer(modifier = Modifier.height(4.dp))
        Text(lateText(op.lastError), style = type.small, color = glass.text)
        Text(
            ModuleText.s(R.string.ui_sync_done_at, formatAge(op.madeAtServer ?: op.createdAt)),
            style = type.small,
            color = glass.text3,
            modifier = Modifier.padding(top = 4.dp)
        )
        WccPrimaryButton(
            label = ModuleText.s(R.string.ui_guide_got_it),
            onClick = onGotIt,
            modifier = Modifier.fillMaxWidth().padding(top = 8.dp),
            height = 48.dp,
        )
    }
}

/** Plain words for the queue states (CA-04). */
private fun humanStatus(status: String): String = when (status) {
    "PENDING" -> ModuleText.s(R.string.mod_pc_badge_waiting)
    "IN_FLIGHT" -> ModuleText.s(R.string.mod_pc_badge_queued)
    "FAILED" -> ModuleText.s(R.string.ui_sync_st_retry)
    "REFUSED" -> ModuleText.s(R.string.ui_sync_st_refused)
    else -> status
}

@Composable
private fun MediaRow(m: PendingMediaEntity, onSendAgain: () -> Unit = {}, onRemove: () -> Unit = {}) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val statusColor = when (m.status) {
        "FAILED", "REFUSED" -> WccStatus.Red
        "IN_FLIGHT" -> WccStatus.Amber
        else -> MaterialTheme.colorScheme.primary
    }
    // parentKey is the queue's own code ("TICKET:TK-1", "WO:35"): show what the person knows it by
    val target = if (m.parentType == "WO") "WO-${m.parentId}" else m.parentId
    QueueRow(Icons.Rounded.PhotoCamera, statusColor, ModuleText.s(R.string.ui_sync_photo, target), humanStatus(m.status)) {
        val err = m.lastError?.let(QueueText::show)
        if (!err.isNullOrBlank()) {
            Spacer(modifier = Modifier.height(4.dp))
            Text(err, style = type.small, color = toneText(WccStatus.Red, glass.isDark), maxLines = 2)
        }
        Text(
            listOfNotNull(ModuleText.s(R.string.ui_sync_queued_at, formatAge(m.createdAt)), failedTries(m.retryCount))
                .joinToString(" · "),
            style = type.small,
            color = glass.text3,
            modifier = Modifier.padding(top = 4.dp)
        )
        // CA-41: refused for good - not retried by itself; its owner sends it again or lets it go
        if (m.status == "REFUSED") {
            Row(
                horizontalArrangement = Arrangement.spacedBy(8.dp),
                modifier = Modifier.fillMaxWidth().padding(top = 8.dp)
            ) {
                GlassButton(ModuleText.s(R.string.ui_sync_send_again), Modifier.weight(1f), onSendAgain)
                GlassButton(ModuleText.s(R.string.ui_sync_remove), Modifier.weight(1f), onRemove)
            }
        }
    }
}

/** "14:05" today, "19 Oct 14:05" on another day - queued work can wait days for its owner. */
private fun formatAge(at: Long): String {
    val today = SimpleDateFormat("yyyyMMdd", Locale.ROOT).format(Date())
    val day = SimpleDateFormat("yyyyMMdd", Locale.ROOT).format(Date(at))
    val fmt = if (day == today) SimpleDateFormat("HH:mm", Locale.getDefault())
        else SimpleDateFormat("d MMM HH:mm", Locale.getDefault())
    return fmt.format(Date(at))
}
