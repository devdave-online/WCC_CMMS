package com.example.wcc_companion_app.ui.ppcl

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material3.Checkbox
import androidx.compose.material3.Icon
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.ppcl.PpclConfig
import com.example.wcc_companion_app.data.ppcl.PpclJudge
import com.example.wcc_companion_app.data.ppcl.PpclParam
import com.example.wcc_companion_app.data.ppcl.PpclReading
import com.example.wcc_companion_app.data.ppcl.PpclRegister
import com.example.wcc_companion_app.data.ppcl.PpclRequest
import com.example.wcc_companion_app.data.ppcl.PpclRun
import com.example.wcc_companion_app.data.ppcl.PpclSet
import com.example.wcc_companion_app.data.ppcl.PpclType
import com.example.wcc_companion_app.ui.components.WccConfirmDialog
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.components.WccSignaturePad
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.components.rememberSignatureState
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.ppr.GlassButton
import com.example.wcc_companion_app.ui.ppr.Notice
import com.example.wcc_companion_app.ui.ppr.NumField
import com.example.wcc_companion_app.ui.ppr.Picker
import com.example.wcc_companion_app.ui.ppr.TextField
import com.example.wcc_companion_app.ui.ppr.WbButtons
import com.example.wcc_companion_app.ui.ppr.WbError
import com.example.wcc_companion_app.ui.ppr.WbHint
import com.example.wcc_companion_app.ui.ppr.WbSheet
import com.example.wcc_companion_app.ui.ppr.fmt
import com.example.wcc_companion_app.ui.ppr.wbFieldColors
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccCanvas
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

/*
 * CA-22: PPCL on the phone. PpclStartDialog: pick the line and the configuration. PpclRunScreen: fill the checklist
 * (kept as a draft), ask an engineer for an out-of-limit value, register (queued). PpclDecideSheet: an engineer
 * approves or rejects a request from their own phone (web X-10). The app's look: the PPR screens' sheets and fields.
 */

// ── start one ──

@Composable
fun PpclStartDialog(onDismiss: () -> Unit, onStarted: (String) -> Unit, vm: PpclRunViewModel = hiltViewModel(key = "ppcl-start")) {
    LaunchedEffect(Unit) { vm.loadStore() }
    val ui by vm.ui.collectAsState()
    var buildingId by remember { mutableStateOf<String?>(null) }
    var lineId by remember { mutableStateOf<String?>(null) }
    var configId by remember { mutableStateOf<String?>(null) }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    WbSheet(onDismiss = onDismiss) {
        WccEyebrow(stringResource(R.string.mod_pc_eyebrow))
        Text(stringResource(R.string.mod_pc_start_title), style = type.panelTitle, color = glass.text)
        val s = ui.store
        if (ui.loading) WbHint(stringResource(R.string.mod_pc_loading))
        else if (s == null) WbError(stringResource(R.string.mod_pc_needs_network))
        else {
            if (s.buildings.size > 1) Picker(stringResource(R.string.mod_pc_building), s.buildings.map { it.id to it.name }, buildingId) {
                buildingId = it; lineId = null; configId = null
            }
            val lines = s.linesOf(buildingId).filter { l -> s.configsOn(l.id).isNotEmpty() }
            if (lines.isEmpty()) WbError(stringResource(R.string.mod_pc_no_lines))
            Picker(stringResource(R.string.mod_line), lines.map { it.id to it.label }, lineId) { lineId = it; configId = null }
            lineId?.let { l ->
                Picker(stringResource(R.string.mod_pc_config), s.configsOn(l).map { it.id to it.name }, configId) { configId = it }
            }
            WbHint(stringResource(R.string.mod_pc_start_hint))
        }
        WbButtons(cancel = stringResource(android.R.string.cancel), onCancel = onDismiss,
            confirm = stringResource(R.string.mod_pc_start_btn), enabled = lineId != null && configId != null) {
            onStarted(vm.start(configId!!, lineId!!))
        }
    }
}

// ── fill one ──

@Composable
fun PpclRunScreen(runId: String, onClose: () -> Unit, vm: PpclRunViewModel = hiltViewModel(key = "ppcl-run-$runId")) {
    LaunchedEffect(runId) { vm.open(runId) }
    val ui by vm.ui.collectAsState()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    var asking by remember { mutableStateOf<Pair<PpclSet, PpclParam>?>(null) }
    var confirmDiscard by remember { mutableStateOf(false) }
    val shortScreen = androidx.compose.ui.platform.LocalConfiguration.current.screenHeightDp < 520
    LaunchedEffect(ui.registered) { if (ui.registered) onClose() }

    WccWindowDialog(onDismissRequest = onClose, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Box(Modifier.fillMaxSize().background(Brush.verticalGradient(listOf(WccCanvas.top(glass.isDark), WccCanvas.bottom(glass.isDark))))) {
            Column(
                // the cap before the fill (after it, nothing narrows on a tablet)
                Modifier.align(Alignment.TopCenter).widthIn(max = 640.dp).fillMaxSize()
                    .statusBarsPadding().navigationBarsPadding().padding(horizontal = 20.dp).padding(top = 16.dp, bottom = 12.dp)
            ) {
                val c = ui.config
                val run = ui.run
                Row(verticalAlignment = Alignment.Top) {
                    Column(Modifier.weight(1f)) {
                        WccEyebrow(stringResource(R.string.mod_pc_eyebrow))
                        Text(c?.name ?: "", style = type.panelTitle, color = glass.text, modifier = Modifier.padding(top = 2.dp))
                        val line = ui.store?.lines?.firstOrNull { it.id == run?.lineId }
                        line?.let { Text(it.label, style = type.body, color = glass.text2, modifier = Modifier.padding(top = 2.dp)) }
                    }
                    val ci = remember { MutableInteractionSource() }
                    Box(Modifier.size(44.dp).pressScale(ci).glassControl(glass, CircleShape, hairline = true).clickable(ci, indication = null, onClick = onClose),
                        contentAlignment = Alignment.Center) { Icon(Icons.Rounded.Close, contentDescription = stringResource(R.string.outbox_close), tint = glass.text2) }
                }
                ui.message?.let { m ->
                    Text(m, style = type.body, color = glass.text, modifier = Modifier.padding(vertical = 8.dp).fillMaxWidth()
                        .glassControl(glass, RoundedCornerShape(16.dp), hairline = true).clickable { vm.dismissMessage() }.padding(14.dp))
                }
                if (run == null || c == null) {
                    if (ui.loading) WbHint(stringResource(R.string.mod_pc_loading))
                    else WbError(stringResource(if (run == null) R.string.mod_pc_gone else R.string.mod_pc_needs_network))
                    return@Column
                }
                // CA-102 (Redmi walk-through, 12 Dec): Register with something missing changed nothing in view - the list of
                // what is missing sits at the end of a long form. Each refused Register now brings that list into view.
                val formScroll = rememberScrollState()
                LaunchedEffect(ui.missingShown) {
                    if (ui.missingShown > 0) {
                        androidx.compose.runtime.withFrameNanos { }        // the list is laid out first
                        formScroll.animateScrollTo(formScroll.maxValue)
                    }
                }
                Column(Modifier.weight(1f).verticalScroll(formScroll).padding(top = 8.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    // CA-67: why the server refused it, in full, above what is to be corrected
                    ui.refusedWhy?.let { why ->
                        Card {
                            WccEyebrow(stringResource(R.string.ui_sync_st_refused))
                            Text(why, style = LocalWccType.current.small, color = toneText(WccStatus.Red, LocalWccGlass.current.isDark))
                            WbHint(stringResource(R.string.mod_pc_refused_line))
                        }
                    }
                    MetaCard(run, c, vm)
                    // the requests and the register attempt go down as values: a row redraws when they change
                    c.sets.forEach { set -> SetCard(set, run, ui.mine, showRequired = ui.missing.isNotEmpty(), vm = vm, onAsk = { p -> asking = set to p }) }
                    val overall = PpclJudge.overall(PpclRegister.judged(c, run).values.flatMap { it.values })
                    if (overall == PpclJudge.Status.FAIL) {
                        Card {
                            WccEyebrow(stringResource(R.string.mod_pc_reaction_title))
                            WbHint(stringResource(R.string.mod_pc_reaction_hint))
                            TextField(stringResource(R.string.mod_pc_reaction), run.reaction, { v -> vm.edit { it.copy(reaction = v) } })
                        }
                    }
                    PhotosCard(run.id, vm)
                    if (c.recordSignature) RecordSignOffCard(run, vm)
                    if (ui.missing.isNotEmpty()) MissingCard(ui.missing, c.sets)
                    // a phone on its side: the buttons scroll with the form, or they would leave room for one field
                    if (shortScreen) {
                        RunActions(ui.busy, onDiscard = { confirmDiscard = true }, vm = vm)
                        Spacer(Modifier.height(16.dp))   // the button's own glow, clear of the edge
                    }
                }
                if (!shortScreen) RunActions(ui.busy, onDiscard = { confirmDiscard = true }, vm = vm)
            }
        }
    }
    asking?.let { (set, p) -> AskSheet(set, p, vm, onDone = { asking = null }) }
    if (confirmDiscard) {
        WccConfirmDialog(
            title = stringResource(R.string.mod_pc_discard), message = stringResource(R.string.mod_pc_confirm_discard),
            confirmLabel = stringResource(R.string.mod_pc_discard),
            onConfirm = { confirmDiscard = false; vm.discard(onClose) },
            dismissLabel = stringResource(android.R.string.cancel), onDismiss = { confirmDiscard = false },
        )
    }
}

@Composable
private fun RunActions(busy: Boolean, onDiscard: () -> Unit, vm: PpclRunViewModel) {
    Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth().padding(top = 10.dp)) {
        GlassButton(stringResource(R.string.mod_pc_discard), Modifier.weight(1f), onClick = onDiscard)
        GlassButton(stringResource(R.string.mod_pc_refresh), Modifier.weight(1f)) { vm.refreshRequests() }
    }
    WccPrimaryButton(label = stringResource(R.string.mod_pc_register), onClick = { vm.register() }, enabled = !busy,
        modifier = Modifier.fillMaxWidth().padding(top = 10.dp), height = 56.dp)
}

@Composable
private fun Card(content: @Composable () -> Unit) {
    val glass = LocalWccGlass.current
    Column(Modifier.fillMaxWidth().glassSurface(glass, RoundedCornerShape(20.dp), elevation = 6.dp).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp)) { content() }
}

/** CA-51: the shift goes to the server as it is; only Day / Evening / Night are shown in the app's language. */
private fun shiftLabel(code: String): String = when (code) {
    "Day" -> ModuleText.s(R.string.mod_pc_shift_day)
    "Evening" -> ModuleText.s(R.string.mod_pc_shift_evening)
    "Night" -> ModuleText.s(R.string.mod_pc_shift_night)
    else -> code
}

@Composable
private fun MetaCard(run: PpclRun, config: PpclConfig, vm: PpclRunViewModel) = Card {
    WccEyebrow(stringResource(R.string.mod_pc_record))
    TextField(stringResource(R.string.mod_pc_batch), run.batch, { v -> vm.edit { it.copy(batch = v) } })
    // CA-65: the configuration's own shifts (required when it is checked per shift); a name off the list is not kept
    Picker(stringResource(R.string.mod_wb_shift), config.shifts.map { it to shiftLabel(it) }, run.shift.ifBlank { null }?.takeIf { it in config.shifts }) { v -> vm.edit { it.copy(shift = v) } }
    if (config.shiftScheduled) WbHint(stringResource(R.string.mod_pc_shift_required))
    TextField(stringResource(R.string.mod_pc_notes), run.notes, { v -> vm.edit { it.copy(notes = v) } })
    WbHint(stringResource(R.string.mod_pc_started, run.startedAt.toString().replace('T', ' ').take(16)))
}

@Composable
private fun SetCard(set: PpclSet, run: PpclRun, mine: List<PpclRequest>, showRequired: Boolean, vm: PpclRunViewModel, onAsk: (PpclParam) -> Unit) = Card {
    val type = LocalWccType.current
    val glass = LocalWccGlass.current
    Text(set.name, style = type.cardTitleSmall, color = glass.text)
    set.params.forEach { p ->
        val j = vm.judged(set, p)
        val req = j?.takeIf { it.needsApproval }?.let { PpclRunViewModel.requestFor(mine, run, set, p, it.approvalValue) }
        ParamRow(set, p, run.reading(set.id, p.id), j, req, showRequired, vm, onAsk)
    }
    if (set.mustSign) {
        WccEyebrow(stringResource(R.string.mod_pc_sign_set))
        val sig = rememberSignatureState()
        val signed = run.setSignatures[set.id] != null
        if (signed) WbHint(stringResource(R.string.mod_pc_signed))
        WccSignaturePad(sig, stringResource(R.string.mod_pc_sign_here))
        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            GlassButton(stringResource(R.string.mod_pc_sign_clear), Modifier.weight(1f)) { sig.clear(); vm.edit { it.copy(setSignatures = it.setSignatures - set.id) } }
            GlassButton(stringResource(R.string.mod_pc_sign_keep), Modifier.weight(1f)) {
                sig.toPngDataUrl()?.let { png -> vm.edit { it.copy(setSignatures = it.setSignatures + (set.id to png)) } }
            }
        }
    }
}

/** CA-66: the configuration's "sign off the record" - the person registering it draws their signature. */
@Composable
private fun RecordSignOffCard(run: PpclRun, vm: PpclRunViewModel) = Card {
    WccEyebrow(stringResource(R.string.mod_pc_sign_record))
    val sig = rememberSignatureState()
    if (!run.recordSignature.isNullOrBlank()) WbHint(stringResource(R.string.mod_pc_signed))
    WccSignaturePad(sig, stringResource(R.string.mod_pc_sign_here))
    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        GlassButton(stringResource(R.string.mod_pc_sign_clear), Modifier.weight(1f)) { sig.clear(); vm.edit { it.copy(recordSignature = null) } }
        GlassButton(stringResource(R.string.mod_pc_sign_keep), Modifier.weight(1f)) {
            sig.toPngDataUrl()?.let { png -> vm.edit { it.copy(recordSignature = png) } }
        }
    }
}

@Composable
private fun ParamRow(set: PpclSet, p: PpclParam, r: PpclReading, j: PpclJudge.Result?, req: PpclRequest?, showRequired: Boolean,
                     vm: PpclRunViewModel, onAsk: (PpclParam) -> Unit) {
    val type = LocalWccType.current
    val glass = LocalWccGlass.current
    Box(Modifier.fillMaxWidth().padding(top = 4.dp).height(1.dp).background(glass.hairline))
    Row(verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f)) {
            Text(p.label + if (p.required) " *" else "", style = type.value, color = glass.text)
            limits(p)?.let { Text(it, style = type.small, color = glass.text2) }
        }
        j?.let { StatusPill(it) }
    }
    if (p.helpText.isNotBlank()) WbHint(p.helpText)
    val put: (PpclReading) -> Unit = { vm.setReading(set, p, it) }
    when (p.type) {
        PpclType.NUMBER -> if (p.sampleCount > 1) {
            (0 until p.sampleCount).chunked(3).forEach { row ->
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    row.forEach { i ->
                        NumField(stringResource(R.string.mod_pc_sample_n, i + 1), r.samples.getOrNull(i).orEmpty(), { v ->
                            put(r.copy(samples = (0 until p.sampleCount).map { k -> if (k == i) v else r.samples.getOrNull(k).orEmpty() }))
                        }, Modifier.weight(1f))
                    }
                    repeat(3 - row.size) { Spacer(Modifier.weight(1f)) }
                }
            }
        } else NumField(stringResource(R.string.mod_pc_value), r.value, { put(r.copy(value = it)) }, Modifier.fillMaxWidth())
        PpclType.YESNO -> Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            listOf("Yes" to R.string.mod_pc_yes, "No" to R.string.mod_pc_no).forEach { (v, label) ->
                val on = r.value.equals(v, ignoreCase = true)
                Box(Modifier.weight(1f).height(44.dp)
                    .clip(RoundedCornerShape(50))   // the press highlight follows the pill (CA-64)
                    .then(if (on) Modifier.background(WccStatus.Sky.copy(alpha = 0.18f), RoundedCornerShape(50)) else Modifier.glassControl(glass, RoundedCornerShape(50), hairline = true))
                    .clickable { put(r.copy(value = v)) }, contentAlignment = Alignment.Center) {
                    Text(stringResource(label), style = type.button, color = if (on) toneText(WccStatus.Sky, glass.isDark) else glass.text)
                }
            }
        }
        PpclType.CHECKBOX -> Row(verticalAlignment = Alignment.CenterVertically) {
            Checkbox(checked = r.checked, onCheckedChange = { put(r.copy(checked = it)) })
            Text(stringResource(R.string.mod_pc_done), style = type.body, color = glass.text)
        }
        PpclType.SELECT -> Picker(stringResource(R.string.mod_pc_choose), p.options.map { it to it }, r.value.ifEmpty { null }) { put(r.copy(value = it)) }
        PpclType.DATE, PpclType.TIME, PpclType.DATETIME -> Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            val hint = when (p.type) { PpclType.DATE -> "YYYY-MM-DD"; PpclType.TIME -> "HH:MM"; else -> "YYYY-MM-DDTHH:MM" }
            OutlinedTextField(value = r.value, onValueChange = { put(r.copy(value = it)) }, singleLine = true, placeholder = { Text(hint) },
                shape = RoundedCornerShape(16.dp), colors = wbFieldColors(), modifier = Modifier.weight(1f))
            GlassButton(stringResource(R.string.mod_pc_now), Modifier.widthIn(min = 88.dp)) {
                val now = vm.now()
                put(r.copy(value = when (p.type) {
                    PpclType.DATE -> now.toLocalDate().toString()
                    PpclType.TIME -> now.toLocalTime().toString().take(5)
                    else -> now.toString().take(16)
                }))
            }
        }
        PpclType.TEXT -> TextField(stringResource(R.string.mod_pc_value), r.value, { put(r.copy(value = it)) })
        PpclType.TEXTAREA -> OutlinedTextField(value = r.value, onValueChange = { put(r.copy(value = it)) }, minLines = 3,
            label = { Text(stringResource(R.string.mod_pc_value)) }, shape = RoundedCornerShape(16.dp), colors = wbFieldColors(), modifier = Modifier.fillMaxWidth())
    }
    // an empty required value is said once the person tries to register, not on a fresh form
    j?.problem?.takeIf { it != PpclJudge.Problem.REQUIRED || showRequired }?.let {
        Text(problemText(it, p), style = type.small, color = toneText(WccStatus.Amber, glass.isDark))
    }
    if (j?.needsApproval == true) ApprovalLine(p, req, onAsk)
    var commenting by remember { mutableStateOf(r.comment.isNotBlank()) }
    if (commenting) TextField(stringResource(R.string.mod_pc_comment), r.comment, { put(r.copy(comment = it)) })
    else Text(stringResource(R.string.mod_pc_add_comment), style = type.small, color = toneText(WccStatus.Sky, glass.isDark),
        modifier = Modifier.clickable { commenting = true }.padding(vertical = 4.dp))
}

@Composable
private fun StatusPill(j: PpclJudge.Result) {
    val (text, hue) = when (j.status) {
        PpclJudge.Status.PASS -> stringResource(R.string.mod_pc_pass) to WccStatus.Green
        PpclJudge.Status.FAIL -> stringResource(R.string.mod_pc_fail) to WccStatus.Red
        PpclJudge.Status.NA -> stringResource(R.string.mod_pc_na) to WccStatus.Grey
    }
    WccPill(text, hue)
}

private fun limits(p: PpclParam): String? {
    if (p.type != PpclType.NUMBER) return null
    val u = p.unit.takeIf { it.isNotBlank() }?.let { " $it" }.orEmpty()
    return when {
        p.min != null && p.max != null -> "${fmt(p.min)} – ${fmt(p.max)}$u"
        p.min != null -> "≥ ${fmt(p.min)}$u"
        p.max != null -> "≤ ${fmt(p.max)}$u"
        else -> null
    }
}

private fun problemText(pr: PpclJudge.Problem, p: PpclParam): String = when (pr) {
    PpclJudge.Problem.REQUIRED -> ModuleText.s(R.string.mod_pc_required)
    PpclJudge.Problem.NOT_A_NUMBER -> ModuleText.s(R.string.mod_pc_not_a_number)
    PpclJudge.Problem.OFF_STEP -> ModuleText.s(R.string.mod_pc_off_step, fmt(p.step))
    PpclJudge.Problem.SAMPLES_INCOMPLETE -> ModuleText.s(R.string.mod_pc_all_samples, p.sampleCount)
    PpclJudge.Problem.TOO_LONG -> ModuleText.s(R.string.mod_wb_err_text, p.varLength ?: 2000)
    PpclJudge.Problem.NOT_AN_OPTION -> ModuleText.s(R.string.mod_pc_not_an_option)
    PpclJudge.Problem.NOT_YES_NO -> ModuleText.s(R.string.mod_pc_not_an_option)
    PpclJudge.Problem.BAD_DATE, PpclJudge.Problem.BAD_TIME, PpclJudge.Problem.BAD_DATETIME -> ModuleText.s(R.string.mod_pc_bad_time)
}

/** An out-of-limit value: its approval asked from an engineer's own phone (web X-10), and where that stands. */
@Composable
private fun ApprovalLine(p: PpclParam, req: PpclRequest?, onAsk: (PpclParam) -> Unit) {
    val type = LocalWccType.current
    val glass = LocalWccGlass.current
    val (text, hue) = when (req?.status) {
        "pending" -> ModuleText.s(R.string.mod_pc_waiting, req.expiresAt?.drop(11)?.take(5) ?: "?") to WccStatus.Amber
        "approved" -> ModuleText.s(R.string.mod_pc_approved_by, req.decidedByName ?: "?", req.decisionReason ?: "") to WccStatus.Green
        "rejected" -> ModuleText.s(R.string.mod_pc_rejected_by, req.decidedByName ?: "?", req.decisionReason ?: "") to WccStatus.Red
        "expired" -> ModuleText.s(R.string.mod_pc_request_expired) to WccStatus.Grey
        else -> ModuleText.s(R.string.mod_pc_needs_engineer) to WccStatus.Red
    }
    Text(text, style = type.small, color = toneText(hue, glass.isDark))
    if (req == null || req.status in setOf("expired", "withdrawn", "rejected")) {
        GlassButton(stringResource(R.string.mod_pc_ask_engineer), Modifier.fillMaxWidth()) { onAsk(p) }
    }
}

@Composable
private fun AskSheet(set: PpclSet, p: PpclParam, vm: PpclRunViewModel, onDone: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    var note by remember { mutableStateOf("") }
    WbSheet(onDismiss = onDone) {
        WccEyebrow(stringResource(R.string.mod_pc_eyebrow))
        Text(stringResource(R.string.mod_pc_ask_engineer), style = type.panelTitle, color = glass.text)
        WbHint(stringResource(R.string.mod_pc_ask_hint, p.label))
        TextField(stringResource(R.string.mod_pc_ask_note), note, { note = it })
        WbButtons(cancel = stringResource(android.R.string.cancel), onCancel = onDone, confirm = stringResource(R.string.mod_pc_ask_send), enabled = true) {
            vm.ask(set, p, note); onDone()
        }
    }
}

/** Photos of the record: kept with the checklist, uploaded to the record once it is registered (api/ppcl/attachments.php). */
@Composable
private fun PhotosCard(runId: String, vm: PpclRunViewModel) = Card {
    val photos by remember(runId) { vm.photos(runId) }.collectAsState(initial = emptyList())
    WccEyebrow(stringResource(R.string.mod_pc_photos))
    WbHint(stringResource(R.string.mod_pc_photos_hint))
    com.example.wcc_companion_app.ui.components.PhotoEvidenceStrip(items = photos, onAddUri = vm::addPhoto, onRemove = vm::removePhoto)
}

@Composable
private fun MissingCard(missing: List<PpclRegister.Missing>, sets: List<PpclSet>) = Card {
    val type = LocalWccType.current
    val glass = LocalWccGlass.current
    WccEyebrow(stringResource(R.string.mod_pc_missing_title))
    fun label(setId: String, paramId: String) = sets.firstOrNull { it.id == setId }?.params?.firstOrNull { it.id == paramId }?.label ?: paramId
    missing.forEach { m ->
        val t = when (m) {
            is PpclRegister.Missing.Reading -> ModuleText.s(R.string.mod_pc_missing_reading, label(m.setId, m.paramId))
            is PpclRegister.Missing.Approval -> ModuleText.s(R.string.mod_pc_missing_approval, label(m.setId, m.paramId))
            PpclRegister.Missing.Batch -> ModuleText.s(R.string.mod_pc_missing_batch)
            PpclRegister.Missing.Reaction -> ModuleText.s(R.string.mod_pc_missing_reaction)
            is PpclRegister.Missing.SetSignature -> ModuleText.s(R.string.mod_pc_missing_signature, sets.firstOrNull { it.id == m.setId }?.name ?: m.setId)
            PpclRegister.Missing.Shift -> ModuleText.s(R.string.mod_pc_missing_shift)
            PpclRegister.Missing.ShiftNotListed -> ModuleText.s(R.string.mod_pc_missing_shift_list)
            PpclRegister.Missing.RecordSignature -> ModuleText.s(R.string.mod_pc_missing_record_signature)
        }
        Text("• $t", style = type.small, color = toneText(WccStatus.Red, glass.isDark))
    }
}

// ── an engineer decides ──

@Composable
fun PpclDecideSheet(request: PpclRequest, onDone: () -> Unit, vm: PpclRunViewModel = hiltViewModel(key = "ppcl-decide-${request.id}")) {
    val ui by vm.decide.collectAsState()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    var reason by remember { mutableStateOf("") }
    val sig = rememberSignatureState()
    LaunchedEffect(ui.done) { if (ui.done != null) { vm.decideReset(); onDone() } }
    WbSheet(onDismiss = onDone, wide = true) {
        WccEyebrow(stringResource(R.string.mod_pc_approval_eyebrow))
        Text("${request.paramLabel ?: request.paramId}: ${request.valueDisplay ?: request.value} ${request.unit.orEmpty()}".trim(), style = type.panelTitle, color = glass.text)
        val lim = listOfNotNull(request.min?.let { fmt(it) }, request.max?.let { fmt(it) }).joinToString(" – ")
        if (lim.isNotBlank()) WbHint(stringResource(R.string.mod_pc_limits, "$lim ${request.unit.orEmpty()}".trim()))
        WbHint(listOfNotNull(request.processName, request.lineName, request.setName).joinToString(" · "))
        WbHint(stringResource(R.string.mod_pc_asked_by, request.requesterName ?: "?", request.requestedAt?.replace('T', ' ')?.take(16) ?: ""))
        request.note?.let { Notice(it, WccStatus.Sky) }
        request.firstRejection?.let { (by, _, why) -> Notice(ModuleText.s(R.string.mod_pc_first_rejection, by ?: "?", why ?: ""), WccStatus.Amber) }
        if (!request.canDecide) {
            WbError(stringResource(R.string.mod_pc_cannot_decide))
        } else {
            TextField(stringResource(R.string.mod_pc_decision_reason), reason, { reason = it })
            if (request.mustSign) {
                WccEyebrow(stringResource(R.string.mod_pc_sign_approval))
                WccSignaturePad(sig, stringResource(R.string.mod_pc_sign_here))
                GlassButton(stringResource(R.string.mod_pc_sign_clear), Modifier.fillMaxWidth()) { sig.clear() }
            }
            ui.error?.let { WbError(it) }
            Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth().padding(top = 6.dp)) {
                GlassButton(stringResource(R.string.mod_pc_reject), Modifier.weight(1f)) { vm.decide(request, false, reason, null) }
                WccPrimaryButton(label = stringResource(R.string.mod_pc_approve), onClick = { vm.decide(request, true, reason, sig.toPngDataUrl()) },
                    enabled = !ui.busy, modifier = Modifier.weight(1f), height = 52.dp)
            }
        }
    }
}
