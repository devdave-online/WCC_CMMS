package com.example.wcc_companion_app.ui.tickets

import android.content.res.Configuration
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.PauseCircle
import androidx.compose.material.icons.rounded.Schedule
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.PartConsumptionDto
import com.example.wcc_companion_app.data.remote.models.TakeoverRequestDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.repository.TicketHoldRules
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccFormAction
import com.example.wcc_companion_app.ui.components.WccFormChoice
import com.example.wcc_companion_app.ui.components.WccFormDropdown
import com.example.wcc_companion_app.ui.components.WccFormError
import com.example.wcc_companion_app.ui.components.WccFormSection
import com.example.wcc_companion_app.ui.components.WccFormSheet
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccQtyStepper
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.ppr.WbButtons
import com.example.wcc_companion_app.ui.ppr.WbError
import com.example.wcc_companion_app.ui.ppr.WbHint
import com.example.wcc_companion_app.ui.ppr.WbSheet
import com.example.wcc_companion_app.ui.ppr.wbFieldColors
import com.example.wcc_companion_app.ui.theme.*
import java.time.Duration
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/** A part chosen for consumption, with the quantity actually used. */
private data class SelectedPart(val part: InventoryPartDto, val qty: Int)

private val SQL_FMT: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
// Time is the value that matters here, so it gets the prominent slot and the date is
// demoted to a caption — a combined "dd MMM · HH:mm" clipped in the narrow field.
private val TIME_FMT: DateTimeFormatter = DateTimeFormatter.ofPattern("HH:mm")
private val DATE_FMT: DateTimeFormatter = DateTimeFormatter.ofPattern("dd MMM")

/** The server's fault types (kept and sent in English, as the web's form) and the words shown for them. */
private val FAULT_TYPES = listOf(
    "Mechanical" to R.string.ui_tkt_fault_mechanical,
    "Electrical" to R.string.ui_tkt_fault_electrical,
    "Pneumatic/Hydraulic" to R.string.ui_tkt_fault_pneumatic,
    "Software/Controls" to R.string.ui_tkt_fault_software,
    "Tooling/Fixture" to R.string.ui_tkt_fault_tooling,
    "Operator Error" to R.string.ui_tkt_fault_operator,
    "Other" to R.string.ui_tkt_other,
)

/**
 * Log Intervention — the app's mirror of the web's `_maint/takeover.php`.
 *
 * Fixes three real data-capture gaps against that reference:
 *  1. Start/End time were hardcoded to `now`, so `ticket_actions.action_start/action_end`
 *     were identical and every intervention recorded ZERO wrench time. They are now
 *     first-class, editable inputs with a live duration readout.
 *  2. `parts_consumed_data` was always empty, so stock was never decremented and no
 *     `inventory_ledger` row was written even though the backend supports both. Parts are
 *     now a real multi-line selection with quantities.
 *  3. No validation and no double-submit lock.
 *
 * Escalation drives the action mode: pick nobody and you can only Finish; pick someone
 * and you can only Escalate.
 *
 * CA-49: the app's glass look, every text in en.json.
 */
@OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
@Composable
fun TicketTakeoverScreen(
    ticket: TicketDto,
    onDismiss: () -> Unit,
    onComplete: () -> Unit,
    viewModel: TicketViewModel = hiltViewModel()
) {
    com.example.wcc_companion_app.ui.components.KeepScreenOn()
    val teamMembers by viewModel.teamMembers.collectAsState()
    val inventory by viewModel.inventory.collectAsState()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary

    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE

    // ── TIMING (the previously missing data) ──
    // The server rejects a start earlier than the ticket's report time (HTTP 422,
    // OP-75). Default the start to the LATER of "report time" and "now − 30 min" so a
    // freshly-reported ticket doesn't submit straight into a guaranteed rejection.
    val reportedAt = remember(ticket) { TakeoverTiming.reportedAt(ticket.report_date, ticket.report_time) }
    // CA-94 (X-15): what this person typed here before for this ticket - kept on the phone, never sent until finished
    val draft = remember(ticket.ticket_id) { viewModel.takeoverDrafts.read(ticket.ticket_id) }
    var endAt by remember { mutableStateOf(LocalDateTime.now()) }
    var startAt by remember {
        mutableStateOf(
            draft?.start?.let { runCatching { LocalDateTime.parse(it, SQL_FMT) }.getOrNull() }?.takeIf { !it.isAfter(endAt) }
                ?: TakeoverTiming.defaultStart(LocalDateTime.now(), reportedAt, endAt)
        )
    }
    var picking by remember { mutableStateOf<String?>(null) } // "start" | "end" | null

    // CA-30 / OP-71: a start before the report is a backfill - how and why; a start before the machine's
    // previous close is refused where the machine has that limit (TakeoverTiming.check, cached machine)
    val machine = com.example.wcc_companion_app.ui.components.LocalEquipmentLookup.current(ticket.equip_id)
    var backfillMode by remember { mutableStateOf(TakeoverTiming.BackfillMode.entries.firstOrNull { it.wire == draft?.backfillMode }) }
    var backfillReason by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(draft?.backfillReason.orEmpty()) }   // CA-89
    val startCheck = remember(startAt, reportedAt, machine) {
        TakeoverTiming.check(
            startAt, reportedAt, machine?.start_limit_effective,
            machine?.last_close?.ticket_id, TakeoverTiming.parseServerTime(machine?.last_close?.closed_at),
        )
    }

    val durationMinutes = remember(startAt, endAt) {
        Duration.between(startAt, endAt).toMinutes()
    }

    // ── CLASSIFICATION / DIAGNOSIS ──
    // CA-89: what was typed is kept if Android kills the app while it is in the background
    var faultType by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(draft?.faultType.orEmpty()) } // no default: force a deliberate choice
    var rootCause by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(draft?.rootCause.orEmpty()) }
    var actionTaken by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(draft?.actionTaken.orEmpty()) }

    // ── PARTS ──
    var partQuery by remember { mutableStateOf("") }
    var selectedParts by remember { mutableStateOf<List<SelectedPart>>(emptyList()) }

    // ── ESCALATION (drives which action is available) ──
    var escalatedTo by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf(draft?.escalatedTo) } // null: nobody
    val isEscalating = escalatedTo != null

    var isSubmitting by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }
    // CA-94 (X-15, DR-10): no "Save and put on hold" here any more - a ticket is held from its own Hold button
    com.example.wcc_companion_app.ui.components.HapticOnError(errorText)

    // CA-94: the parts of the draft come back once the parts list is here (by id; a part gone from the list is dropped)
    var partsRestored by remember { mutableStateOf(draft?.parts.isNullOrEmpty()) }
    LaunchedEffect(inventory) {
        if (!partsRestored && inventory.isNotEmpty()) {
            selectedParts = draft?.parts.orEmpty().mapNotNull { (id, q) -> inventory.firstOrNull { it.part_id == id }?.let { SelectedPart(it, q) } }
            partsRestored = true
        }
    }
    // CA-94: every change is kept at once (a paused job, the app closed, the phone restarted); finishing clears it
    var finished by remember { mutableStateOf(false) }
    LaunchedEffect(faultType, rootCause, actionTaken, startAt, escalatedTo, backfillMode, backfillReason, selectedParts, partsRestored) {
        if (!finished) viewModel.takeoverDrafts.write(ticket.ticket_id, TakeoverDraft(
            faultType = faultType, rootCause = rootCause, actionTaken = actionTaken, start = startAt.format(SQL_FMT),
            escalatedTo = escalatedTo, backfillMode = backfillMode?.wire, backfillReason = backfillReason,
            // parts not matched yet (no parts list offline): the draft's own stay
            parts = if (partsRestored) selectedParts.associate { it.part.part_id to it.qty } else draft?.parts.orEmpty(),
            savedAt = System.currentTimeMillis(),
        ))
    }

    LaunchedEffect(Unit) { viewModel.refreshReferenceData() }

    fun validate(): String? = when {
        faultType.isBlank() -> ModuleText.s(R.string.ui_tkt_err_fault_type)
        rootCause.isBlank() -> ModuleText.s(R.string.ui_tkt_err_root_cause)
        actionTaken.isBlank() -> ModuleText.s(R.string.ui_tkt_err_action)
        durationMinutes < 0 -> ModuleText.s(R.string.ui_tkt_err_end_before_start)
        startCheck is TakeoverTiming.StartCheck.BeforePreviousClose -> TakeoverTiming.previousCloseMessage(startCheck)
        startCheck == TakeoverTiming.StartCheck.NeedsBackfill && backfillMode == null ->
            reportedAt?.let { ModuleText.s(R.string.ui_tkt_err_before_report_at, TakeoverTiming.label(it, LocalDate.now())) }
                ?: ModuleText.s(R.string.ui_tkt_err_before_report)
        startCheck == TakeoverTiming.StartCheck.NeedsBackfill && !TakeoverTiming.reasonValid(backfillReason) ->
            ModuleText.s(R.string.ui_tkt_err_reason, TakeoverTiming.REASON_MAX)
        else -> null
    }

    fun submit(actionType: String) {
        val problem = validate()
        if (problem != null) { errorText = problem; return }
        errorText = null
        isSubmitting = true
        viewModel.submitTakeover(
            TakeoverRequestDto(
                ticket_id = ticket.ticket_id,
                tech_name = "", // filled by VM from the signed-in user
                action_start = startAt.format(SQL_FMT),
                action_end = endAt.format(SQL_FMT),
                fault_type = faultType,
                root_cause = rootCause,
                action_taken = actionTaken,
                // Same human-readable shape the web writes into ticket_actions.parts_used
                parts_used = if (selectedParts.isEmpty()) "None" else selectedParts.joinToString("; ") {
                    "ID: ${it.part.part_id} | ${it.part.part_name} (${it.part.internal_code}) x${it.qty}"
                },
                escalated_to = if (isEscalating) escalatedTo.orEmpty() else "None",
                action_type = actionType,
                // Actually consume stock — the backend decrements inventory_parts and
                // writes inventory_ledger from this list.
                parts_consumed_data = selectedParts.map {
                    PartConsumptionDto(part_id = it.part.part_id, qty = it.qty)
                },
                backfill_mode = if (startCheck == TakeoverTiming.StartCheck.NeedsBackfill) backfillMode?.wire else null,
                backfill_reason = if (startCheck == TakeoverTiming.StartCheck.NeedsBackfill) backfillReason.trim() else null,
                hold_reason = null,
                hold_explanation = null,
            ),
            // CA-94: the entry is saved (sent, or queued) - the draft has done its job
            onComplete = { finished = true; viewModel.takeoverDrafts.clear(ticket.ticket_id); onComplete() },
            onError = { msg -> isSubmitting = false; errorText = msg }
        )
    }

    WccFormSheet(onDismiss = onDismiss, wide = isLandscape) {
        // ── HEADER (dismiss: Back / tap outside — no in-header X) ──
        // In landscape it scrolls with the form: fixed, it left the form a thin band of the short screen.
        val wasOnHold = ticket.status.equals("HOLD", ignoreCase = true)
        val header = @Composable { pad: Modifier ->
            Column(pad) {
                WccDetailHeader(
                    eyebrow = ticket.ticket_id,
                    // Web labels HOLD reopen as "Resume Job" — same form, clearer intent.
                    title = ModuleText.s(if (wasOnHold) R.string.ui_tkt_resume_job else R.string.ui_tkt_log_intervention),
                    subtitle = if (wasOnHold) ModuleText.s(R.string.ui_tkt_was_on_hold) else null,
                )
            }
        }
        if (!isLandscape) header(Modifier.padding(start = 20.dp, end = 20.dp, top = 20.dp))

        Column(
            modifier = Modifier
                .weight(1f)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp, vertical = 12.dp)
        ) {
            if (isLandscape) header(Modifier.padding(start = 4.dp, end = 4.dp, top = 4.dp, bottom = 12.dp))
            // CA-94: say so when the form opens with what was typed before
            if (draft != null) Column(Modifier.padding(start = 4.dp, bottom = 8.dp)) { WbHint(ModuleText.s(R.string.ui_tkt_draft_restored)) }
            // Landscape has width but very little height, so the form splits into two
            // panes instead of becoming a scroll tunnel. Portrait stays one column.
            AdaptiveTwoPane(isLandscape = isLandscape, left = {
                // ── CONTEXT ──
                ContextCard(ticket)

                // ── TIMING ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_timing), primary) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        TimeField(
                            label = ModuleText.s(R.string.ui_tkt_start_time),
                            value = startAt,
                            modifier = Modifier.weight(1f),
                            onClick = { picking = "start" }
                        )
                        TimeField(
                            label = ModuleText.s(R.string.ui_tkt_end_time),
                            value = endAt,
                            modifier = Modifier.weight(1f),
                            onClick = { picking = "end" }
                        )
                    }

                    Spacer(modifier = Modifier.height(12.dp))

                    // Glove-friendly backdating: far faster than a picker on the floor.
                    WccEyebrow(ModuleText.s(R.string.ui_tkt_quick_set_start))
                    Spacer(modifier = Modifier.height(8.dp))
                    // Whole chips on as many lines as they need: a scrolling row cut the last one off at the edge.
                    FlowRow(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                        verticalArrangement = Arrangement.spacedBy(8.dp)
                    ) {
                        listOf(15, 30, 60, 120).forEach { mins ->
                            QuickChip(
                                if (mins < 60) ModuleText.s(R.string.ui_tkt_minus_min, mins)
                                else ModuleText.s(R.string.ui_tkt_minus_hour, mins / 60)
                            ) {
                                startAt = endAt.minusMinutes(mins.toLong())
                            }
                        }
                        QuickChip(ModuleText.s(R.string.ui_tkt_end_now)) { endAt = LocalDateTime.now() }
                    }

                    Spacer(modifier = Modifier.height(12.dp))
                    DurationBanner(durationMinutes)
                    BackfillBlock(
                        check = startCheck, reportedAt = reportedAt,
                        mode = backfillMode, onMode = { backfillMode = it },
                        reason = backfillReason,
                        onReason = { if (it.length <= TakeoverTiming.REASON_MAX) backfillReason = it },
                    )
                }

                // ── CLASSIFICATION ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_classification), WccStatus.Orange) {
                    WccFormDropdown(
                        label = ModuleText.s(R.string.ui_tkt_fault_type),
                        value = FAULT_TYPES.firstOrNull { it.first == faultType }?.let { ModuleText.s(it.second) }
                            ?: ModuleText.s(R.string.ui_tkt_select),
                        options = FAULT_TYPES.map { (wire, label) -> wire to ModuleText.s(label) },
                        onPick = { faultType = it },
                        isError = faultType.isBlank() && errorText != null,
                    )
                }

            }, right = {
                // ── DIAGNOSIS ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_diagnosis), WccStatus.Green) {
                    OutlinedTextField(
                        value = rootCause,
                        onValueChange = { rootCause = it },
                        label = { Text(ModuleText.s(R.string.ui_tkt_root_cause)) },
                        placeholder = { Text(ModuleText.s(R.string.ui_tkt_root_cause_hint)) },
                        isError = rootCause.isBlank() && errorText != null,
                        shape = RoundedCornerShape(16.dp),
                        colors = wbFieldColors(),
                        modifier = Modifier.fillMaxWidth()
                    )
                    Spacer(modifier = Modifier.height(10.dp))
                    OutlinedTextField(
                        value = actionTaken,
                        onValueChange = { actionTaken = it },
                        label = { Text(ModuleText.s(R.string.ui_tkt_action_taken)) },
                        placeholder = { Text(ModuleText.s(R.string.ui_tkt_action_hint)) },
                        isError = actionTaken.isBlank() && errorText != null,
                        minLines = if (isLandscape) 2 else 3,
                        shape = RoundedCornerShape(16.dp),
                        colors = wbFieldColors(),
                        modifier = Modifier.fillMaxWidth()
                    )
                }

                // ── PARTS CONSUMED ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_parts), WccStatus.Sky) {
                    val matches = remember(partQuery, inventory, selectedParts) {
                        if (partQuery.isBlank()) emptyList()
                        else inventory.filter { p ->
                            // CA-55 / web OP-101: every part but Obsolete; more than the stock shows warns below and is sent
                            !p.isObsolete &&
                                (p.part_name.contains(partQuery, true) ||
                                    p.internal_code.contains(partQuery, true)) &&
                                selectedParts.none { it.part.part_id == p.part_id }
                        }.take(4)
                    }

                    OutlinedTextField(
                        value = partQuery,
                        onValueChange = { partQuery = it },
                        label = { Text(ModuleText.s(R.string.ui_tkt_search_parts)) },
                        placeholder = { Text(ModuleText.s(R.string.ui_tkt_search_parts_hint)) },
                        shape = RoundedCornerShape(16.dp),
                        colors = wbFieldColors(),
                        modifier = Modifier.fillMaxWidth()
                    )

                    matches.forEach { p ->
                        Row(
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = 48.dp)
                                .clickable(
                                    indication = null,
                                    interactionSource = remember { MutableInteractionSource() }
                                ) {
                                    selectedParts = selectedParts + SelectedPart(p, 1)
                                    partQuery = ""
                                }
                                .padding(vertical = 8.dp),
                            verticalAlignment = Alignment.CenterVertically
                        ) {
                            Icon(
                                Icons.Rounded.Add,
                                contentDescription = null,
                                tint = toneText(primary, glass.isDark),
                                modifier = Modifier.size(20.dp)
                            )
                            Spacer(modifier = Modifier.width(10.dp))
                            Column(modifier = Modifier.weight(1f)) {
                                Text(
                                    p.part_name,
                                    style = type.value,
                                    color = glass.text,
                                    maxLines = 1,
                                    overflow = TextOverflow.Ellipsis
                                )
                                Text(
                                    ModuleText.s(R.string.ui_tkt_in_stock, p.internal_code, p.stock_level),
                                    style = type.small,
                                    color = glass.text2
                                )
                            }
                        }
                    }

                    if (selectedParts.isEmpty()) {
                        Text(
                            ModuleText.s(R.string.ui_tkt_no_parts),
                            style = type.small,
                            color = glass.text3,
                            modifier = Modifier.padding(top = 8.dp)
                        )
                    } else {
                        Spacer(modifier = Modifier.height(8.dp))
                        selectedParts.forEach { sel ->
                            val over = sel.qty > sel.part.stock_level
                            Row(
                                modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp),
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Column(modifier = Modifier.weight(1f)) {
                                    Text(
                                        sel.part.part_name,
                                        style = type.value,
                                        color = glass.text,
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis
                                    )
                                    Text(
                                        if (over) ModuleText.s(R.string.ui_tkt_only_in_stock, sel.part.stock_level)
                                        else ModuleText.s(R.string.ui_tkt_in_stock, sel.part.internal_code, sel.part.stock_level),
                                        style = type.small,
                                        color = if (over) toneText(WccStatus.Red, glass.isDark) else glass.text2
                                    )
                                }
                                WccQtyStepper(
                                    qty = sel.qty,
                                    onChange = { newQty ->
                                        selectedParts = if (newQty <= 0) {
                                            selectedParts.filterNot { it.part.part_id == sel.part.part_id }
                                        } else {
                                            selectedParts.map {
                                                if (it.part.part_id == sel.part.part_id) it.copy(qty = newQty) else it
                                            }
                                        }
                                    }
                                )
                            }
                        }
                    }
                }

                // ── PHOTO EVIDENCE (offline-queued) ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_evidence), primary) {
                    val evidence by viewModel.observeEvidence(ticket.ticket_id)
                        .collectAsState(initial = emptyList())
                    com.example.wcc_companion_app.ui.components.PhotoEvidenceStrip(
                        items = evidence,
                        onAddUri = { uri, mime ->
                            viewModel.addEvidence(ticket.ticket_id, uri, mime)
                        },
                        onRemove = { id -> viewModel.removeEvidence(id) },
                        showTitle = false,
                    )
                }

                // ── ESCALATION ──
                WccFormSection(ModuleText.s(R.string.ui_tkt_sec_escalation), TicketStatusEscalated) {
                    val nobody = ModuleText.s(R.string.ui_tkt_no_escalation)
                    WccFormDropdown(
                        label = ModuleText.s(R.string.ui_tkt_escalate_to),
                        value = escalatedTo ?: nobody,
                        options = listOf("" to nobody) + teamMembers.map { it.full_name to it.full_name },
                        onPick = { escalatedTo = it.ifEmpty { null } },
                    )
                    Text(
                        escalatedTo?.let { ModuleText.s(R.string.ui_tkt_handing_over, it) }
                            ?: ModuleText.s(R.string.ui_tkt_nobody),
                        style = type.small,
                        color = glass.text2,
                        modifier = Modifier.padding(top = 8.dp)
                    )
                }
            })
        }

        // Validation / API errors above sticky CTAs (never covered by the dock).
        errorText?.let { WccFormError(it, Modifier.padding(horizontal = 16.dp, vertical = 6.dp)) }

        // ── STICKY ACTIONS (never scroll away) ──
        com.example.wcc_companion_app.ui.components.WccStickyActionBar {
            com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                label = ModuleText.s(if (isSubmitting && isEscalating) R.string.ui_tkt_escalating else R.string.ui_tkt_escalate),
                onClick = { submit("escalate") },
                enabled = isEscalating && !isSubmitting,
                loading = isSubmitting && isEscalating,
                containerColor = TicketStatusEscalated,
                height = if (isLandscape) 52.dp else 60.dp,
                modifier = Modifier.weight(1f)
            )
            com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                label = ModuleText.s(if (isSubmitting && !isEscalating) R.string.ui_tkt_saving else R.string.ui_tkt_finish),
                onClick = { submit("finish") },
                enabled = !isEscalating && !isSubmitting,
                loading = isSubmitting && !isEscalating,
                containerColor = WccSuccess,
                height = if (isLandscape) 52.dp else 60.dp,
                modifier = Modifier.weight(1f)
            )
        }
    }

    // ── TIME PICKER ──
    picking?.let { which ->
        val current = if (which == "start") startAt else endAt
        val state = rememberTimePickerState(
            initialHour = current.hour,
            initialMinute = current.minute,
            is24Hour = true
        )
        WbSheet(onDismiss = { picking = null }, wide = true) {
            Text(
                ModuleText.s(if (which == "start") R.string.ui_tkt_start_time else R.string.ui_tkt_end_time),
                style = type.panelTitle,
                color = glass.text
            )
            Box(Modifier.fillMaxWidth().padding(top = 8.dp), contentAlignment = Alignment.Center) {
                // a tint of the text colour: glass.control all but vanishes on the light sheet
                val colors = TimePickerDefaults.colors(
                    clockDialColor = glass.text.copy(alpha = 0.07f),
                    timeSelectorUnselectedContainerColor = glass.text.copy(alpha = 0.07f),
                )
                // the dial doesn't fit a landscape phone: the numbers are typed there
                if (isLandscape) TimeInput(state = state, colors = colors)
                else TimePicker(state = state, colors = colors)
            }
            WbButtons(
                cancel = ModuleText.s(R.string.ui_form_cancel), onCancel = { picking = null },
                confirm = ModuleText.s(R.string.ui_form_set), enabled = true,
                onConfirm = {
                    val updated = current.withHour(state.hour).withMinute(state.minute)
                    if (which == "start") startAt = updated else endAt = updated
                    picking = null
                },
            )
        }
    }
}

/** Ticket context — mirrors the web's ticket-info block (equipment + the issue). */
@Composable
private fun ContextCard(ticket: TicketDto) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val priorityColor = when (ticket.priority?.lowercase()) {
        "critical" -> StatusCriticalityCritical
        "high" -> StatusCriticalityHigh
        "low" -> StatusCriticalityLow
        else -> StatusCriticalityNormal
    }
    Column(
        Modifier
            .fillMaxWidth()
            .glassSurface(glass, RoundedCornerShape(20.dp), elevation = 4.dp, glow = priorityColor)
            .padding(14.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            WccEyebrow(ModuleText.s(R.string.ui_tkt_equipment_no, ticket.equip_id.toString()), modifier = Modifier.weight(1f))
            WccPill(StatusWords.priorityBadge(ticket.priority ?: "NORMAL"), priorityColor)
        }
        Spacer(modifier = Modifier.height(6.dp))
        Text(
            ticket.fault_desc ?: ModuleText.s(R.string.ui_search_no_description),
            style = type.cardTitleSmall,
            color = glass.text
        )
        val meta = listOfNotNull(
            ticket.announced_by?.let { ModuleText.s(R.string.ui_tkt_reported_by, it) },
            TicketPic.shown(ticket)?.let { ModuleText.s(R.string.ui_tkt_pic_name, it) },
            ticket.report_date
        )
        if (meta.isNotEmpty()) {
            Spacer(modifier = Modifier.height(4.dp))
            Text(meta.joinToString(" · "), style = type.small, color = glass.text2)
        }
    }
}

/**
 * Two panes side-by-side in landscape, one stacked column in portrait.
 *
 * A phone in landscape has ~1080px of height for a 95%-height dialog, which fits barely
 * one section — splitting across the abundant width keeps the whole form reachable.
 */
@Composable
private fun AdaptiveTwoPane(
    isLandscape: Boolean,
    left: @Composable ColumnScope.() -> Unit,
    right: @Composable ColumnScope.() -> Unit
) {
    if (isLandscape) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) { left() }
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) { right() }
        }
    } else {
        Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
            left()
            right()
        }
    }
}

@Composable
private fun TimeField(
    label: String,
    value: LocalDateTime,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val i = remember { MutableInteractionSource() }
    Column(
        modifier = modifier
            .pressScale(i)
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .clickable(i, indication = null, onClick = onClick)
            .padding(horizontal = 12.dp, vertical = 10.dp)
    ) {
        Text(label, style = type.small, color = glass.text2, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Spacer(modifier = Modifier.height(2.dp))
        Row(verticalAlignment = Alignment.CenterVertically) {
            Icon(
                Icons.Rounded.Schedule,
                contentDescription = null,
                tint = toneText(MaterialTheme.colorScheme.primary, glass.isDark),
                modifier = Modifier.size(16.dp)
            )
            Spacer(modifier = Modifier.width(6.dp))
            Text(value.format(TIME_FMT), style = type.number, maxLines = 1, color = glass.text)
        }
        // Own line so the month is never clipped by the narrow field.
        Text(value.format(DATE_FMT), style = type.small, maxLines = 1, color = glass.text2)
    }
}

/** The wrench time that was previously always zero. */
@Composable
private fun DurationBanner(minutes: Long) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val invalid = minutes < 0
    val hue = if (invalid) WccStatus.Red else MaterialTheme.colorScheme.primary
    val tone = toneText(hue, glass.isDark)
    val label = when {
        invalid -> ModuleText.s(R.string.ui_tkt_end_before_start)
        minutes < 60 -> ModuleText.s(R.string.ui_tkt_min, minutes.toInt())
        else -> ModuleText.s(R.string.ui_tkt_h_m, (minutes / 60).toInt(), (minutes % 60).toInt())
    }
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .background(hue.copy(alpha = if (glass.isDark) 0.16f else 0.10f), RoundedCornerShape(14.dp))
            .padding(horizontal = 14.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        WccEyebrow(ModuleText.s(R.string.ui_tkt_wrench_time), color = tone, modifier = Modifier.weight(1f))
        Text(label, style = type.cardTitleSmall, color = tone)
    }
}

@Composable
private fun QuickChip(text: String, onClick: () -> Unit) {
    val glass = LocalWccGlass.current
    val i = remember { MutableInteractionSource() }
    Box(
        modifier = Modifier
            .heightIn(min = 48.dp)
            .pressScale(i)
            .glassControl(glass, RoundedCornerShape(50), hairline = true)
            .clickable(i, indication = null, onClick = onClick)
            .padding(horizontal = 16.dp),
        contentAlignment = Alignment.Center
    ) {
        Text(text, style = LocalWccType.current.chip, color = toneText(MaterialTheme.colorScheme.primary, glass.isDark), maxLines = 1)
    }
}

/** CA-30 / OP-71: how a start before the report is recorded, or why the machine refuses it. */
@Composable
private fun BackfillBlock(
    check: TakeoverTiming.StartCheck,
    reportedAt: LocalDateTime?,
    mode: TakeoverTiming.BackfillMode?,
    onMode: (TakeoverTiming.BackfillMode) -> Unit,
    reason: String,
    onReason: (String) -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    when (check) {
        is TakeoverTiming.StartCheck.BeforePreviousClose -> {
            Spacer(modifier = Modifier.height(12.dp))
            WccFormError(TakeoverTiming.previousCloseMessage(check))
        }
        TakeoverTiming.StartCheck.NeedsBackfill -> {
            Spacer(modifier = Modifier.height(12.dp))
            Text(
                reportedAt?.let { ModuleText.s(R.string.ui_tkt_before_report_at, TakeoverTiming.label(it, LocalDate.now())) }
                    ?: ModuleText.s(R.string.ui_tkt_before_report),
                style = type.value,
                color = glass.text,
            )
            Spacer(modifier = Modifier.height(8.dp))
            // stacked, full width: both choices always visible and easy to hit with gloves
            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                WccFormChoice(
                    label = ModuleText.s(R.string.ui_tkt_move_report),
                    selected = mode == TakeoverTiming.BackfillMode.CORRECT_REPORT,
                    onClick = { onMode(TakeoverTiming.BackfillMode.CORRECT_REPORT) },
                )
                WccFormChoice(
                    label = ModuleText.s(R.string.ui_tkt_keep_report),
                    selected = mode == TakeoverTiming.BackfillMode.BACKFILL,
                    onClick = { onMode(TakeoverTiming.BackfillMode.BACKFILL) },
                )
            }
            Spacer(modifier = Modifier.height(8.dp))
            OutlinedTextField(
                value = reason,
                onValueChange = onReason,
                label = { Text(ModuleText.s(R.string.ui_tkt_reason_required)) },
                supportingText = { Text("${reason.trim().length} / ${TakeoverTiming.REASON_MAX}") },
                maxLines = 3,
                shape = RoundedCornerShape(16.dp),
                colors = wbFieldColors(),
                modifier = Modifier.fillMaxWidth(),
            )
        }
        TakeoverTiming.StartCheck.Ok -> Unit
    }
}
