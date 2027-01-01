package com.example.wcc_companion_app.ui.tickets

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Engineering
import androidx.compose.material.icons.rounded.Inventory2
import androidx.compose.material.icons.rounded.Schedule
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.CloseoutRequestDto
import com.example.wcc_companion_app.data.remote.models.TicketActionDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.formatPartsUsedField
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccFormError
import com.example.wcc_companion_app.ui.components.WccFormSheet
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.components.WccStickyActionBar
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.toneText

@Composable
fun TicketCloseoutScreen(
    ticket: TicketDto,
    onDismiss: () -> Unit,
    onComplete: () -> Unit,
    viewModel: TicketViewModel = hiltViewModel()
) {
    com.example.wcc_companion_app.ui.components.KeepScreenOn()
    var actions by remember { mutableStateOf<List<TicketActionDto>>(emptyList()) }
    var isLoading by remember { mutableStateOf(true) }
    var isSubmitting by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }
    com.example.wcc_companion_app.ui.components.HapticOnError(errorText)
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    LaunchedEffect(ticket.ticket_id) {
        actions = viewModel.fetchTicketActions(ticket.ticket_id)
        isLoading = false
    }

    WccFormSheet(onDismiss = onDismiss, fitContent = true) {
        // one scroll, only the action stays: a fixed header left the timeline no room on a landscape phone
        Column(
            Modifier
                .weight(1f, fill = false)
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(start = 22.dp, end = 22.dp, top = 22.dp, bottom = 12.dp)
        ) {
            WccDetailHeader(
                eyebrow = ticket.ticket_id,
                title = ModuleText.s(R.string.ui_tkt_close_title),
                subtitle = null,
            )
            Spacer(Modifier.height(14.dp))
            Column(
                Modifier
                    .fillMaxWidth()
                    .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
                    .padding(14.dp)
            ) {
                Text(
                    ModuleText.s(R.string.ui_tkt_close_ids, ticket.ticket_id, ticket.equip_id.toString()),
                    style = type.value,
                    color = glass.text
                )
                Text(
                    ModuleText.s(R.string.ui_tkt_close_issue, ticket.fault_desc.orEmpty()),
                    style = type.small,
                    color = toneText(WccStatus.Red, glass.isDark),
                    modifier = Modifier.padding(top = 4.dp)
                )
            }

            Spacer(Modifier.height(14.dp))
            WccEyebrow(ModuleText.s(R.string.ui_tkt_timeline))
            Spacer(Modifier.height(10.dp))

            if (isLoading) {
                CircularProgressIndicator(modifier = Modifier.align(Alignment.CenterHorizontally))
            } else if (actions.isEmpty()) {
                Text(ModuleText.s(R.string.ui_tkt_no_actions), style = type.small, color = glass.text2)
            } else {
                Column(
                    modifier = Modifier.fillMaxWidth(),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    actions.forEach { action ->
                        ActionTimelineCard(action)
                    }
                }
            }
        }

        errorText?.let { WccFormError(it, Modifier.padding(horizontal = 22.dp, vertical = 8.dp)) }

        WccStickyActionBar {
            WccPrimaryButton(
                label = ModuleText.s(R.string.ui_tkt_close_confirm),
                onClick = {
                    isSubmitting = true
                    errorText = null
                    viewModel.submitCloseout(
                        CloseoutRequestDto(
                            ticket_id = ticket.ticket_id,
                            supervisor = "" // ViewModel fills this
                        ),
                        onComplete = {
                            isSubmitting = false
                            onComplete()
                        },
                        onError = { msg ->
                            isSubmitting = false
                            errorText = msg
                        }
                    )
                },
                enabled = !isSubmitting && !isLoading,
                loading = isSubmitting,
                height = 60.dp,
                modifier = Modifier.weight(1f)
            )
        }
    }
}

@Composable
fun ActionTimelineCard(action: TicketActionDto) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val isEscalated = !action.escalated_to.isNullOrBlank() && action.escalated_to != "None"
    // API sometimes returns null ends (zero-minute hold rows, partial data).
    val startLabel = action.action_start?.take(16)?.replace('T', ' ') ?: "—"
    val endLabel = action.action_end?.let { e ->
        if (e.length >= 8) e.takeLast(8).take(5) else e
    } ?: "—"

    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(14.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp)
    ) {
        TimelineLine(Icons.Rounded.Engineering, if (isEscalated) WccStatus.Red else primary) {
            Text(action.tech_name ?: ModuleText.s(R.string.ui_tkt_unknown), style = type.value, color = glass.text)
        }
        TimelineLine(Icons.Rounded.Schedule, WccStatus.Grey) {
            Text("$startLabel - $endLabel", style = type.mono, color = glass.text2)
        }
        Text(
            ModuleText.s(R.string.ui_tkt_action_taken_line, action.action_taken ?: "—"),
            style = type.small,
            color = glass.text
        )
        val partsUsedLabel = formatPartsUsedField(action.parts_used)
        if (partsUsedLabel != "—") {
            TimelineLine(Icons.Rounded.Inventory2, WccStatus.Sky) {
                Text(ModuleText.s(R.string.ui_tkt_parts_used_line, partsUsedLabel), style = type.small, color = glass.text2)
            }
        }
        if (isEscalated) {
            val tone = toneText(WccStatus.Red, glass.isDark)
            Row(
                Modifier
                    .fillMaxWidth()
                    .background(WccStatus.Red.copy(alpha = if (glass.isDark) 0.16f else 0.10f), RoundedCornerShape(12.dp))
                    .padding(horizontal = 10.dp, vertical = 8.dp),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Icon(Icons.Rounded.Warning, contentDescription = null, tint = tone, modifier = Modifier.size(16.dp))
                Spacer(Modifier.width(8.dp))
                Text(ModuleText.s(R.string.ui_tkt_escalated_to_line, action.escalated_to.orEmpty()), style = type.small, color = tone)
            }
        }
    }
}

@Composable
private fun TimelineLine(icon: ImageVector, hue: Color, content: @Composable () -> Unit) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Icon(icon, contentDescription = null, tint = toneText(hue, LocalWccGlass.current.isDark), modifier = Modifier.size(16.dp))
        Spacer(Modifier.width(8.dp))
        content()
    }
}
