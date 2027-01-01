package com.example.wcc_companion_app.ui.workorders

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.RadioButtonUnchecked
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.PartConsumptionDto
import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderTasks
import com.example.wcc_companion_app.data.remote.models.parsePartsList
import com.example.wcc_companion_app.data.repository.AccountRights
import com.example.wcc_companion_app.data.repository.ServerSteps
import com.example.wcc_companion_app.data.repository.WorkOrderCompletion
import com.example.wcc_companion_app.data.repository.WorkOrderCycleRepository.TickResult
import com.example.wcc_companion_app.data.repository.WorkOrderSteps
import com.example.wcc_companion_app.data.repository.WorkOrderTiming
import com.example.wcc_companion_app.data.sync.QueueClock
import com.example.wcc_companion_app.data.sync.QueueText
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccFormError
import com.example.wcc_companion_app.ui.components.WccFormSheet
import com.example.wcc_companion_app.ui.components.WccQtyStepper
import com.example.wcc_companion_app.ui.equipment.ProductionAwarenessViewModel
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.ppr.wbFieldColors
import com.example.wcc_companion_app.ui.rails.RailText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.toneText
import com.example.wcc_companion_app.ui.tickets.TicketViewModel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * Floor WO execution overlay — mirrors `_maint/wo_takeover.php`:
 * Start Work → notes + optional parts → Complete.
 * CA-49: the app's glass look, every text in en.json.
 */
@Composable
fun WorkOrderExecutionScreen(
    wo: WorkOrderDto,
    onDismiss: () -> Unit,
    /** with the server's warning about it (gate_notice), or null - CA-55 */
    onCompleted: (String?) -> Unit,
    workOrderViewModel: WorkOrderViewModel = hiltViewModel(),
    ticketViewModel: TicketViewModel = hiltViewModel(),
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    com.example.wcc_companion_app.ui.components.KeepScreenOn()
    val pulse by productionVm.pulse.collectAsState()
    var detail by remember { mutableStateOf(wo) }
    var notes by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf("") }   // CA-89
    var isBusy by remember { mutableStateOf(false) }
    var errorText by remember { mutableStateOf<String?>(null) }
    com.example.wcc_companion_app.ui.components.HapticOnError(errorText)
    val inventory by ticketViewModel.inventory.collectAsState()
    val scope = rememberCoroutineScope()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    // part_id -> qty for both planned + free-searched extras
    var consumeQty by remember { mutableStateOf<Map<Int, Int>>(emptyMap()) }
    // Planned part ids (from WO parts_list) — shown with "plan N" caption
    var plannedQty by remember { mutableStateOf<Map<Int, Int>>(emptyMap()) }
    // Extra parts added via search (not on the original WO plan)
    var extraPartIds by remember { mutableStateOf<Set<Int>>(emptySet()) }
    var partQuery by remember { mutableStateOf("") }
    // CA-55: the order's tasks, ticked here before Complete (web section 11, David: "No skips anywhere, pc or phone")
    // CA-103: what was ticked and typed earlier on this order comes back (kept per person, until Complete)
    val draft = remember(wo.wo_id) { workOrderViewModel.drafts.read(wo.wo_id) }
    // CA-104 (David 19 Dec 2026, wo-learning-time-plan.md): each tick with its time, and what the server has of them
    var steps by remember(wo.wo_id) { mutableStateOf(draft?.steps ?: WorkOrderSteps()) }
    val ticked = steps.ticked
    // "Warn and ask reason" (19 Dec): faster than the tasks' minutes goes with a reason, never refused for it
    var fastReason by androidx.compose.runtime.saveable.rememberSaveable(wo.wo_id) { mutableStateOf("") }
    var askFastReason by remember(wo.wo_id) { mutableStateOf(false) }
    var gateNotice by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(wo.wo_id) {
        draft?.let { d ->
            if (notes.isBlank()) notes = d.notes
            if (fastReason.isBlank()) fastReason = d.fastReason
            if (d.fastReason.isNotBlank()) askFastReason = true
        }
    }
    var finished by remember(wo.wo_id) { mutableStateOf(false) }
    LaunchedEffect(steps, notes, fastReason) {
        if (!finished) workOrderViewModel.drafts.write(wo.wo_id, WorkOrderDraft(steps, notes, System.currentTimeMillis(), fastReason))
    }
    val granted by workOrderViewModel.granted.collectAsState()

    LaunchedEffect(wo.wo_id) {
        ticketViewModel.refreshReferenceData()
        productionVm.refresh()
        val fresh = workOrderViewModel.fetchWorkOrderDetail(wo.wo_id)
        if (fresh != null) detail = fresh
        val planned = parsePartsList(fresh?.parts_list ?: wo.parts_list)
        plannedQty = planned.toMap()
        // Seed planned at qty 0; tech raises qty for what they actually used
        consumeQty = planned.associate { it.first to 0 }
        extraPartIds = emptySet()
        partQuery = ""
    }

    val status = detail.status ?: wo.status ?: "Scheduled"
    val isStarted = status.equals("In Progress", true) || detail.started_at != null
    // CA-55 / web X-13: a Missed order is closed on the server, as a completed or cancelled one
    val isLocked = status.equals("Completed", true) || status.equals("Cancelled", true) || status.equals("Missed", true)
    // CA-108: closed because another order includes its work; "Cancelled" would say nobody does it
    val coveredBy = detail.covered_by_wo_id?.takeIf { status.equals("Cancelled", true) }
    val statusText = coveredBy?.let { ModuleText.s(R.string.ui_wo_covered_by, "WO-$it") } ?: StatusWords.orderWord(status)
    val tasks = remember(detail.checklist_data) { WorkOrderTasks.parse(detail.checklist_data) }
    val taskRuns = remember(tasks) { WorkOrderTasks.byLevel(tasks) }
    LaunchedEffect(detail) { steps = steps.merge(ServerSteps.of(tasks, detail.timing, QueueClock.serverNow())) }
    // The order's clock (19 Dec): from the server's start, on the server's time (QueueClock), once a second
    val startMs = remember(detail) {
        detail.timing?.let { WorkOrderTiming.moment(it.started_at, it.server_now, QueueClock.serverNow()) }
            ?: WorkOrderTiming.startMillis(detail.started_at)
    }
    var nowMs by remember { mutableLongStateOf(QueueClock.serverNow()) }
    LaunchedEffect(isStarted, isLocked, startMs) {
        while (isStarted && !isLocked && startMs != null) {
            nowMs = QueueClock.serverNow()
            delay(1000L - nowMs % 1000L)
        }
    }
    val stepSecs = remember(startMs, steps) { WorkOrderTiming.stepSecs(startMs, steps.tickedAt.filterKeys { it in steps.ticked }) }
    // CA-55: its assignee or a supervisor completes it (AccountRights); the server still decides
    val mayComplete = AccountRights.canCompleteOrder(granted, detail.assigned_to, workOrderViewModel.myUserId())

    val landscape =
        LocalConfiguration.current.orientation ==
            android.content.res.Configuration.ORIENTATION_LANDSCAPE

    WccFormSheet(onDismiss = onDismiss, wide = landscape, fitContent = true) {
        // Single scroll column (incl. actions) so landscape never clips
        // description / parts under a fixed footer button.
        Column(
            modifier = Modifier
                .weight(1f, fill = false)
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(start = 20.dp, end = 20.dp, top = 20.dp, bottom = 12.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            WccDetailHeader(
                eyebrow = ModuleText.s(R.string.ui_wo_eyebrow),
                title = detail.title.ifBlank { wo.title },
                subtitle = "WO-${detail.wo_id}",
            )
            // CA-107 (web OP-106): read before anything else on the order, also without a connection
            detail.safety_note?.trim()?.takeIf { it.isNotEmpty() }?.let { SafetyNote(it) }
            // Separate rows so long equip names never split mid-phrase after the status.
            Text(ModuleText.s(R.string.ui_wo_status, statusText), style = type.value, color = glass.text)
            // CA-108: another order includes this work - nobody has to do it twice
            if (coveredBy != null) Text(ModuleText.s(R.string.ui_wo_covered_note), style = type.small, color = glass.text2)
            Text(
                detail.equip_name ?: wo.equip_name ?: ModuleText.s(R.string.ui_search_unassigned_equipment),
                style = type.small,
                maxLines = 2,
                color = glass.text2
            )
            detail.scheduled_date?.let {
                Text(ModuleText.s(R.string.ui_wo_scheduled, it), style = type.small, color = glass.text2)
            }
            val accent = toneText(MaterialTheme.colorScheme.primary, glass.isDark)
            detail.started_at?.let {
                Text(ModuleText.s(R.string.ui_wo_started, it), style = type.small, color = accent)
            }
            if (isStarted && !isLocked && startMs != null) {
                Text(
                    ModuleText.s(R.string.ui_wo_clock, WorkOrderTiming.clock((nowMs - startMs) / 1000L)),
                    style = type.value,
                    color = accent
                )
            }
            if (draft?.hasInput == true && !isLocked) {
                Text(ModuleText.s(R.string.ui_tkt_draft_restored), style = type.small, color = glass.text2)
            }
            // Planner est + logged labour (web capacity / labour_entries)
            val estH = detail.estimated_hours
            val labMin = detail.labour_minutes
            val labCost = detail.labour_total
            if (estH != null && estH > 0) {
                Text(ModuleText.s(R.string.ui_wo_est_labour, "%.1f".format(estH)), style = type.small, color = glass.text2)
            }
            if ((labMin != null && labMin > 0) || (labCost != null && labCost > 0)) {
                val minPart = if (labMin != null && labMin > 0) ModuleText.s(R.string.ui_tkt_min, labMin) else null
                val costPart = if (labCost != null && labCost > 0) {
                    ModuleText.s(R.string.ui_wo_cost, "%.2f".format(labCost))
                } else null
                Text(
                    ModuleText.s(R.string.ui_wo_logged_labour, listOfNotNull(minPart, costPart).joinToString(" · ")),
                    style = type.small,
                    color = accent
                )
            }
            detail.priority?.takeIf { it.isNotBlank() }?.let { prio ->
                Text(ModuleText.s(R.string.ui_wo_priority, StatusWords.priorityBadge(prio)), style = type.small, color = glass.text2)
            }
            detail.due_date?.takeIf { it.isNotBlank() }?.let { due ->
                Text(ModuleText.s(R.string.ui_wo_due, due), style = type.small, color = glass.text2)
            }
            // Offline / multi-tech conflict banner
            if (detail.sync_state.equals("CONFLICT", true) ||
                !detail.conflict_message.isNullOrBlank()
            ) {
                WccFormError(detail.conflict_message?.let(QueueText::show) ?: ModuleText.s(R.string.ui_wo_conflict))
            } else if (detail.sync_state.equals("DIRTY", true)) {
                Text(
                    ModuleText.s(R.string.ui_wo_queued),
                    style = type.small,
                    color = toneText(WccStatus.Amber, glass.isDark)
                )
            }

            // CA-55: a qualification warning from Start - the work goes ahead, the server recorded it
            gateNotice?.let { Text(it, style = type.small, color = toneText(WccStatus.Amber, glass.isDark)) }

            pulse?.takeIf { it.available }?.let { p ->
                ProductionPulseChip(
                    pulse = p,
                    compact = landscape,
                    assetLine = detail.equip_name ?: wo.equip_name
                )
            }

            // CA-108: what a combined order holds, and the orders it replaced
            detail.levels.orEmpty().mapNotNull { it.name?.takeIf(String::isNotBlank) }.takeIf { it.size > 1 }?.let { names ->
                Text(ModuleText.s(R.string.ui_wo_levels, names.joinToString(" · ")), style = type.small, color = glass.text2)
            }
            detail.covers?.takeIf { it.isNotEmpty() }?.let { covers ->
                val today = java.time.LocalDate.now()
                Text(
                    (listOf(ModuleText.s(R.string.ui_wo_covers)) + covers.map { c ->
                        ModuleText.data(listOfNotNull("WO-${c.wo_id}", c.title?.takeIf(String::isNotBlank), RailText.day(c.scheduled_date, today)).joinToString(" · "))
                    }).joinToString("\n"),
                    style = type.small,
                    color = glass.text2
                )
            }

            WccEyebrow(ModuleText.s(R.string.ui_wo_description), modifier = Modifier.padding(top = 6.dp))
            Text(
                detail.description ?: wo.description ?: ModuleText.s(R.string.ui_search_no_description),
                style = type.body,
                color = glass.text
            )

            // ── TASKS (CA-55): every one ticked before Complete, as on the PC ──
            if (tasks.isNotEmpty()) {
                WccEyebrow(
                    ModuleText.s(R.string.ui_wo_tasks, tasks.count { it.index in ticked }, tasks.size),
                    modifier = Modifier.padding(top = 6.dp)
                )
                taskRuns.forEach { (level, run) ->
                    // CA-108: a combined order's tasks stand under the level they belong to, with how many are done
                    level?.let { name ->
                        Text(
                            name + " · " + ModuleText.data("${run.count { it.index in ticked }}/${run.size}"),
                            style = type.value,
                            color = accent,
                            modifier = Modifier.padding(top = 6.dp).semantics { heading() }
                        )
                    }
                    run.forEach { t ->
                        TaskRow(
                            task = t,
                            done = t.index in ticked,
                            tookMins = stepSecs[t.index]?.let(WorkOrderTiming::minutesUp),
                            enabled = isStarted && !isLocked && !isBusy,
                            onToggle = {
                                val at = QueueClock.serverNow()
                                val done = t.index !in steps.ticked
                                steps = if (done) steps.tick(t.index, at) else steps.takeBack(t.index)
                                errorText = null
                                workOrderViewModel.sendTick(detail.wo_id, t.index, done, at) { result ->
                                    when (result) {
                                        is TickResult.Taken -> {
                                            steps = steps.confirm(t.index, done)
                                            // its times count from here on: another person may have ticked first
                                            result.timing?.let { steps = steps.merge(ServerSteps.of(emptyList(), it, QueueClock.serverNow())) }
                                        }
                                        // another person's tick: it comes back with the server's copy, and the server says why
                                        is TickResult.NotYours -> scope.launch {
                                            steps = steps.confirm(t.index, false)
                                            errorText = result.message
                                            workOrderViewModel.fetchWorkOrderDetail(detail.wo_id)?.let { detail = it }
                                        }
                                        TickResult.OrderPast -> scope.launch {
                                            workOrderViewModel.fetchWorkOrderDetail(detail.wo_id)?.let { detail = it }
                                        }
                                        TickResult.Local -> Unit
                                    }
                                }
                            }
                        )
                    }
                }
            }

            // ── PARTS: planned list + free search for unplanned allocations ──
            WccEyebrow(ModuleText.s(R.string.ui_wo_parts_used), modifier = Modifier.padding(top = 6.dp))
            Text(ModuleText.s(R.string.ui_wo_parts_hint), style = type.small, color = glass.text2)

            // Planned rows. CA-55 / web OP-101 A: more than the stock shows is warned and sent - the server keeps it and warns
            plannedQty.forEach { (partId, plan) ->
                val inv = inventory.find { it.part_id == partId }
                val name = inv?.part_name ?: ModuleText.s(R.string.ui_wo_part_n, partId)
                val stock = (inv?.stock_level ?: 0).coerceAtLeast(0)
                val qty = consumeQty[partId] ?: 0
                PartQtyRow(
                    name = name,
                    detail = ModuleText.s(R.string.ui_wo_plan_stock, plan, stock),
                    warning = if (qty > stock) ModuleText.s(R.string.ui_tkt_only_in_stock, stock) else null,
                    qty = qty,
                    max = MAX_QTY,
                    enabled = isStarted && !isLocked && !isBusy,
                    onChange = { n -> consumeQty = consumeQty + (partId to n.coerceIn(0, MAX_QTY)) }
                )
            }

            // Extra (search-added) rows
            extraPartIds.forEach { partId ->
                val inv = inventory.find { it.part_id == partId }
                if (inv == null) return@forEach
                val stock = inv.stock_level.coerceAtLeast(0)
                val qty = consumeQty[partId] ?: 1
                PartQtyRow(
                    name = inv.part_name,
                    detail = ModuleText.s(R.string.ui_wo_extra_stock, inv.internal_code, stock),
                    warning = if (qty > stock) ModuleText.s(R.string.ui_tkt_only_in_stock, stock) else null,
                    qty = qty,
                    max = MAX_QTY,
                    enabled = isStarted && !isLocked && !isBusy,
                    onChange = { n ->
                        if (n <= 0) {
                            extraPartIds = extraPartIds - partId
                            consumeQty = consumeQty - partId
                        } else {
                            consumeQty = consumeQty + (partId to n.coerceAtMost(MAX_QTY))
                        }
                    }
                )
            }

            if (plannedQty.isEmpty() && extraPartIds.isEmpty()) {
                Text(ModuleText.s(R.string.ui_wo_no_planned), style = type.small, color = glass.text3)
            }

            // Free-text search — same idea as takeover / web wo_takeover
            if (isStarted && !isLocked) {
                val matches = remember(partQuery, inventory, consumeQty) {
                    if (partQuery.length < 2) emptyList()
                    else inventory.filter { p ->
                        // CA-55 / web OP-101 B: every part but Obsolete, also one the stock shows empty
                        !p.isObsolete &&
                            (p.part_name.contains(partQuery, true) ||
                                p.internal_code.contains(partQuery, true)) &&
                            !consumeQty.containsKey(p.part_id)
                    }.take(5)
                }

                OutlinedTextField(
                    value = partQuery,
                    onValueChange = { partQuery = it },
                    modifier = Modifier.fillMaxWidth(),
                    label = { Text(ModuleText.s(R.string.ui_tkt_search_parts)) },
                    placeholder = { Text(ModuleText.s(R.string.ui_wo_search_hint)) },
                    singleLine = true,
                    shape = RoundedCornerShape(16.dp),
                    colors = wbFieldColors(),
                    enabled = !isBusy
                )

                matches.forEach { p ->
                    PartSearchHit(
                        part = p,
                        onAdd = {
                            extraPartIds = extraPartIds + p.part_id
                            consumeQty = consumeQty + (p.part_id to 1)
                            partQuery = ""
                        }
                    )
                }
            }

            // "Warn and ask reason" (19 Dec): asked once Complete finds it faster than the tasks' minutes
            val fastNow = if (isStarted && !isLocked && startMs != null) {
                WorkOrderCompletion.fast(tasks, (nowMs - startMs) / 1000L)
            } else null
            if (isStarted && !isLocked && askFastReason) {
                fastNow?.let {
                    Text(
                        ModuleText.s(R.string.ui_wo_fast_warn, it.actualMins, it.expectedMins),
                        style = type.small,
                        color = toneText(WccStatus.Amber, glass.isDark)
                    )
                }
                OutlinedTextField(
                    value = fastReason,
                    onValueChange = { fastReason = it.take(MAX_REASON); errorText = null },
                    modifier = Modifier.fillMaxWidth(),
                    label = { Text(ModuleText.s(R.string.ui_wo_fast_reason)) },
                    minLines = 2,
                    shape = RoundedCornerShape(16.dp),
                    colors = wbFieldColors()
                )
            }

            if (isStarted && !isLocked) {
                OutlinedTextField(
                    value = notes,
                    onValueChange = { notes = it; errorText = null },
                    modifier = Modifier.fillMaxWidth(),
                    label = { Text(ModuleText.s(R.string.ui_wo_notes)) },
                    minLines = if (landscape) 2 else 3,
                    shape = RoundedCornerShape(16.dp),
                    colors = wbFieldColors()
                )

                val evidence by workOrderViewModel.observeEvidence(detail.wo_id)
                    .collectAsState(initial = emptyList())
                com.example.wcc_companion_app.ui.components.PhotoEvidenceStrip(
                    items = evidence,
                    onAddUri = { uri, mime ->
                        workOrderViewModel.addEvidence(detail.wo_id, uri, mime)
                    },
                    onRemove = { id -> workOrderViewModel.removeEvidence(id) },
                )
            }

            if (isLocked) {
                Text(ModuleText.s(R.string.ui_wo_locked, statusText), style = type.value, color = glass.text2)
            }
        }

        // Errors sit above the sticky CTA so they are never covered by the dock.
        errorText?.let { WccFormError(it, Modifier.padding(horizontal = 20.dp, vertical = 6.dp)) }
        // CA-55: someone else's order - its assignee or a supervisor completes it
        if (isStarted && !isLocked && !mayComplete) {
            Text(
                ModuleText.s(R.string.ui_wo_not_yours),
                style = type.small,
                color = glass.text2,
                modifier = Modifier.padding(horizontal = 20.dp, vertical = 6.dp)
            )
        }

        // Sticky CTA dock — never buried under notes/parts scroll
        if (!isLocked) {
            com.example.wcc_companion_app.ui.components.WccStickyActionBar {
                if (!isStarted) {
                    com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                        label = ModuleText.s(R.string.ui_wo_start),
                        onClick = {
                            isBusy = true
                            errorText = null
                            workOrderViewModel.startWorkOrder(
                                woId = detail.wo_id,
                                onComplete = { _, notice ->
                                    gateNotice = notice
                                    scope.launch {
                                        val fresh = workOrderViewModel.fetchWorkOrderDetail(detail.wo_id)
                                        if (fresh != null) detail = fresh
                                        isBusy = false
                                    }
                                },
                                onError = { msg ->
                                    isBusy = false
                                    errorText = msg
                                    // CA-108: it may have been covered, moved or closed meanwhile - show it as it is now
                                    scope.launch { workOrderViewModel.fetchWorkOrderDetail(detail.wo_id)?.let { detail = it } }
                                }
                            )
                        },
                        enabled = !isBusy,
                        loading = isBusy,
                        containerColor = MaterialTheme.colorScheme.primary,
                        height = 56.dp,
                        modifier = Modifier.weight(1f)
                    )
                } else {
                    com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                        label = ModuleText.s(R.string.ui_wo_complete),
                        onClick = {
                            // CA-55: the server's own checks, said before sending (it stays the judge)
                            val refusal = WorkOrderCompletion.check(
                                started = isStarted,
                                tasks = tasks,
                                done = ticked,
                                elapsedSecs = startMs?.let { (QueueClock.serverNow() - it) / 1000L }?.takeIf { it >= 0 },
                                notes = notes,
                                fastReason = fastReason,
                            )
                            if (refusal != null) {
                                if (refusal.problem == WorkOrderCompletion.Problem.FAST_REASON) askFastReason = true
                                errorText = completionProblem(refusal)
                            } else {
                                isBusy = true
                                errorText = null
                                val parts = consumeQty
                                    .filter { it.value > 0 }
                                    .map { PartConsumptionDto(part_id = it.key, qty = it.value) }
                                workOrderViewModel.completeWorkOrder(
                                    woId = detail.wo_id,
                                    notes = notes,
                                    parts = parts,
                                    ticks = if (tasks.isEmpty()) null else WorkOrderTasks.ticks(tasks, ticked, steps.tickedAt),
                                    fastReason = fastReason,
                                    onComplete = { notice ->
                                        isBusy = false
                                        finished = true
                                        workOrderViewModel.drafts.clear(detail.wo_id)   // CA-103: sent (or queued) - the draft goes
                                        onCompleted(notice)
                                    },
                                    onError = { msg, reason ->
                                        isBusy = false
                                        // the server's clock or targets may find it fast where the phone did not
                                        if (reason == "fast_reason_required") askFastReason = true
                                        errorText = msg
                                        if (reason == "closed") scope.launch {
                                            workOrderViewModel.fetchWorkOrderDetail(detail.wo_id)?.let { detail = it }
                                        }
                                    }
                                )
                            }
                        },
                        enabled = !isBusy && mayComplete,
                        loading = isBusy,
                        containerColor = WccStatus.Green,
                        height = 56.dp,
                        modifier = Modifier.weight(1f)
                    )
                }
            }
        }
    }
}

/** CA-107: the order's safety note, in the server's own lines; in the warning colour, above everything else. */
@Composable
private fun SafetyNote(note: String) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val tone = toneText(WccStatus.Amber, glass.isDark)
    val shape = RoundedCornerShape(16.dp)
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .background(WccStatus.Amber.copy(alpha = if (glass.isDark) 0.16f else 0.12f), shape)
            .border(1.5.dp, WccStatus.Amber.copy(alpha = 0.7f), shape)
            .padding(14.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        Icon(Icons.Rounded.Warning, contentDescription = null, tint = tone, modifier = Modifier.size(26.dp))
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(ModuleText.s(R.string.ui_wo_safety_title), style = type.value, color = tone, modifier = Modifier.semantics { heading() })
            Text(note, style = type.body, color = glass.text)
        }
    }
}

@Composable
private fun PartSearchHit(part: InventoryPartDto, onAdd: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 48.dp)
            .clickable(
                indication = null,
                interactionSource = remember { MutableInteractionSource() },
                onClick = onAdd
            )
            .padding(vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Icon(
            Icons.Rounded.Add,
            contentDescription = ModuleText.s(R.string.ui_wo_add_part),
            tint = toneText(MaterialTheme.colorScheme.primary, glass.isDark),
            modifier = Modifier.size(20.dp)
        )
        Spacer(modifier = Modifier.width(10.dp))
        Column(modifier = Modifier.weight(1f)) {
            Text(
                part.part_name,
                style = type.value,
                color = glass.text,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis
            )
            Text(
                ModuleText.s(R.string.ui_tkt_in_stock, part.internal_code, part.stock_level),
                style = type.small,
                color = glass.text2
            )
        }
    }
}

private const val MAX_QTY = 999
private const val MAX_REASON = 500   // the server's limit (web section 15)

/** CA-55: what the phone says when a Complete would be refused - the server's own checks, in their order. */
private fun completionProblem(r: WorkOrderCompletion.Refusal): String = when (r.problem) {
    WorkOrderCompletion.Problem.NOT_STARTED -> ModuleText.s(R.string.ui_wo_err_not_started)
    WorkOrderCompletion.Problem.TASKS_OPEN -> ModuleText.s(R.string.ui_wo_err_tasks_open)
    WorkOrderCompletion.Problem.FAST_REASON -> ModuleText.s(R.string.ui_wo_fast_reason_needed)
    WorkOrderCompletion.Problem.NOTES_REQUIRED -> ModuleText.s(R.string.ui_wo_notes_required)
}

/**
 * CA-55: one task of the order: a tap ticks it (and unticks it), its expected minutes below. [tookMins] (19 Dec): how
 * long this step took, from the tick before it, rounded up - shown once it is ticked here.
 */
@Composable
private fun TaskRow(task: WoTask, done: Boolean, tookMins: Int?, enabled: Boolean, onToggle: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 56.dp)
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .toggleable(value = done, enabled = enabled, role = Role.Checkbox, onValueChange = { onToggle() })
            .padding(horizontal = 12.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Icon(
            if (done) Icons.Rounded.CheckCircle else Icons.Rounded.RadioButtonUnchecked,
            contentDescription = null,
            tint = if (done) toneText(WccStatus.Green, glass.isDark) else glass.text3,
            modifier = Modifier.size(26.dp)
        )
        Spacer(modifier = Modifier.width(12.dp))
        Column(modifier = Modifier.weight(1f)) {
            Text(task.text.ifBlank { "—" }, style = type.value, color = if (done) glass.text2 else glass.text)
            val expected = if (task.expectedMins > 0) ModuleText.s(R.string.ui_tkt_min, task.expectedMins) else null
            val took = if (done && tookMins != null) ModuleText.s(R.string.ui_wo_step_took, tookMins) else null
            if (expected != null || took != null) {
                Text(listOfNotNull(expected, took).joinToString(" · "), style = type.small, color = glass.text3)
            }
        }
    }
}

@Composable
private fun PartQtyRow(
    name: String,
    detail: String,
    /** CA-55: more than the stock shows - still sent, the server keeps it and warns */
    warning: String? = null,
    qty: Int,
    max: Int,
    enabled: Boolean,
    onChange: (Int) -> Unit
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    // Stack label above steppers so long part names never crush the +/- controls.
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .padding(12.dp),
        verticalArrangement = Arrangement.spacedBy(6.dp)
    ) {
        Text(name, style = type.value, color = glass.text)
        Text(detail, style = type.small, color = glass.text2)
        warning?.let { Text(it, style = type.small, color = toneText(WccStatus.Amber, glass.isDark)) }
        Row(
            modifier = Modifier.fillMaxWidth(),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.End
        ) {
            WccQtyStepper(
                qty = qty,
                onChange = onChange,
                canDecrease = enabled && qty > 0,
                canIncrease = enabled && qty < max,
            )
        }
    }
}

// parsePartsList lives in data.remote.models.WorkOrderParts (shared with history detail)
