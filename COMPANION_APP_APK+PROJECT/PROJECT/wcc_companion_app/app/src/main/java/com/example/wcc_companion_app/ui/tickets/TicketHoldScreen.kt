package com.example.wcc_companion_app.ui.tickets

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.HoldRequestDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.repository.TicketHoldRules
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccFormDropdown
import com.example.wcc_companion_app.ui.components.WccFormError
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.ppr.WbSheet
import com.example.wcc_companion_app.ui.ppr.wbFieldColors

/** The hold reason in the app's language; the server keeps getting its exact English value (CA-38). */
internal fun holdReasonLabel(wire: String): String = when (wire) {
    "Waiting for Parts" -> ModuleText.s(R.string.ui_tkt_reason_parts)
    "Waiting for External Vendor" -> ModuleText.s(R.string.ui_tkt_reason_vendor)
    "Waiting for Production Clearance" -> ModuleText.s(R.string.ui_tkt_reason_clearance)
    "End of Shift / Handover" -> ModuleText.s(R.string.ui_tkt_reason_shift)
    "Other" -> ModuleText.s(R.string.ui_tkt_other)
    else -> wire
}

/** Why the explanation would be refused, in the app's language (TicketHoldRules decides, as the server does). */
internal fun holdExplanationProblem(text: String): String? {
    if (TicketHoldRules.explanationProblem(text) == null) return null
    val t = text.trim()
    return if (t.isEmpty()) ModuleText.s(R.string.ui_tkt_err_explanation_required)
    else ModuleText.s(R.string.ui_tkt_err_explanation_long, TicketHoldRules.EXPLANATION_MAX, t.codePointCount(0, t.length))
}

@Composable
fun TicketHoldScreen(
    ticket: TicketDto,
    onDismiss: () -> Unit,
    onComplete: () -> Unit,
    viewModel: TicketViewModel = hiltViewModel()
) {
    com.example.wcc_companion_app.ui.components.KeepScreenOn()
    // CA-38: the server's exact reasons (anything else is refused with 422)
    val reasons = TicketHoldRules.REASONS
    // a ticket already on hold: the same form changes its reason (the server answers reason_update)
    val alreadyHeld = ticket.status.equals("HOLD", ignoreCase = true)
    // CA-89: kept if Android kills the app while it is in the background
    var reason by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(reasons[0]) }
    var explanation by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf("") }
    var isSubmitting by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }
    // CA-38: at most 1000 characters, as the server counts them
    val count = explanation.trim().let { it.codePointCount(0, it.length) }

    // content-sized: two fields don't need a screen-tall sheet
    WbSheet(onDismiss = onDismiss) {
        WccDetailHeader(
            eyebrow = ticket.ticket_id,
            title = ModuleText.s(if (alreadyHeld) R.string.ui_tkt_hold_change else R.string.ui_tkt_hold_put),
            subtitle = null,
        )
        WccFormDropdown(
            label = ModuleText.s(R.string.ui_tkt_hold_reason),
            value = holdReasonLabel(reason),
            options = reasons.map { it to holdReasonLabel(it) },
            onPick = { reason = it },
        )
        OutlinedTextField(
            value = explanation,
            onValueChange = { explanation = it; errorText = null },
            label = { Text(ModuleText.s(R.string.ui_tkt_hold_explanation)) },
            supportingText = { Text("$count / ${TicketHoldRules.EXPLANATION_MAX}") },
            isError = count > TicketHoldRules.EXPLANATION_MAX,
            shape = RoundedCornerShape(16.dp),
            colors = wbFieldColors(),
            modifier = Modifier.fillMaxWidth(),
            minLines = 4
        )
        errorText?.let { WccFormError(it) }
        WccPrimaryButton(
            label = ModuleText.s(R.string.ui_tkt_hold_confirm),
            onClick = {
                holdExplanationProblem(explanation)?.let {
                    errorText = it
                    return@WccPrimaryButton
                }
                isSubmitting = true
                errorText = null
                viewModel.submitHold(
                    HoldRequestDto(
                        ticket_id = ticket.ticket_id,
                        reason = reason,
                        explanation = explanation.trim()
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
            enabled = !isSubmitting,
            loading = isSubmitting,
            modifier = Modifier.padding(top = 6.dp)
        )
    }
}
