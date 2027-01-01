package com.example.wcc_companion_app.ui.ppr

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Text
import androidx.compose.material3.TextFieldColors
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.ppr.BackfillHint
import com.example.wcc_companion_app.data.ppr.HourEntry
import com.example.wcc_companion_app.data.ppr.ReasonCode
import com.example.wcc_companion_app.data.ppr.ScrapFind
import com.example.wcc_companion_app.data.ppr.ScrapFinds
import com.example.wcc_companion_app.data.ppr.WorkBlockView
import com.example.wcc_companion_app.data.ppr.WorkBlockOutcome
import com.example.wcc_companion_app.data.ppr.flag
import com.example.wcc_companion_app.data.ppr.text
import com.example.wcc_companion_app.data.sync.QueueText
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.components.WccConfirmDialog
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccCanvas
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText
import com.google.gson.JsonObject
import kotlinx.coroutines.launch
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/*
 * CA-21: the WorkBlock screens. WorkBlockScreen: one block - its hours, an hour's editor, the close.
 * WorkBlockStartDialog: start one. CA-27 look (lint 2026-10-23): the app's canvas, glass cards and
 * sheets, status pills, labelled pill buttons - the logic is CA-21's, unchanged.
 */

private val TS: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
internal fun hm(ts: String?) = ts?.drop(11)?.take(5).orEmpty()
private fun slotLabel(h: JsonObject) = "${hm(h.text("hourStart"))}–${hm(h.text("hourEnd"))}"
private fun JsonObject.num(k: String): Double? = get(k)?.takeIf { it.isJsonPrimitive }?.let { runCatching { it.asDouble }.getOrNull() }
internal fun fmt(v: Double?) = when { v == null -> "–"; v == Math.floor(v) -> v.toLong().toString(); else -> "%.1f".format(v) }
internal fun parseNum(s: String): Double? = s.trim().replace(',', '.').takeIf { it.isNotEmpty() }?.toDoubleOrNull()

// ── the app's look for these screens ──

/** A glass sheet in the middle of the screen, as every other sheet of the app. */
@Composable
internal fun WbSheet(onDismiss: () -> Unit, wide: Boolean = false, content: @Composable ColumnScope.() -> Unit) {
    val glass = LocalWccGlass.current
    WccWindowDialog(onDismissRequest = onDismiss, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 24.dp)
                .widthIn(max = if (wide) 640.dp else 520.dp)
                .fillMaxWidth()
                .imePadding()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .verticalScroll(rememberScrollState())
                .padding(start = 22.dp, end = 22.dp, top = 22.dp, bottom = 18.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp),
            content = content,
        )
    }
}

@Composable
internal fun wbFieldColors(): TextFieldColors {
    val glass = LocalWccGlass.current
    // no fill: a filled field showed a darker notch behind its floating label (CA-49 lint)
    return OutlinedTextFieldDefaults.colors(
        focusedContainerColor = Color.Transparent,
        unfocusedContainerColor = Color.Transparent,
        errorContainerColor = Color.Transparent,
        unfocusedBorderColor = glass.text3.copy(alpha = 0.45f),
        focusedBorderColor = MaterialTheme.colorScheme.primary,
    )
}

/** Cancel (glass) + the main action (filled), side by side - the app's dialog buttons. */
@Composable
internal fun WbButtons(cancel: String, onCancel: () -> Unit, confirm: String, enabled: Boolean, onConfirm: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth().padding(top = 6.dp)) {
        val i = remember { MutableInteractionSource() }
        Box(
            Modifier
                .weight(1f)
                .height(52.dp)
                .pressScale(i)
                .glassControl(glass, RoundedCornerShape(50), hairline = true)
                .clickable(i, indication = null, onClick = onCancel),
            contentAlignment = Alignment.Center
        ) {
            com.example.wcc_companion_app.ui.components.WccButtonLabel(cancel, glass.text, Modifier.padding(horizontal = 14.dp))
        }
        WccPrimaryButton(label = confirm, onClick = onConfirm, enabled = enabled, modifier = Modifier.weight(1f), height = 52.dp)
    }
}

@Composable
internal fun WbError(text: String) {
    Text(text, style = LocalWccType.current.value, color = toneText(WccStatus.Red, LocalWccGlass.current.isDark))
}

@Composable
internal fun WbHint(text: String) {
    Text(text, style = LocalWccType.current.small, color = LocalWccGlass.current.text2)
}

/** CA-42: a line of context over the hours (whose block it is), in the hue of its meaning. */
@Composable
internal fun Notice(text: String, hue: Color) {
    val glass = LocalWccGlass.current
    Text(
        text,
        style = LocalWccType.current.small,
        color = toneText(hue, glass.isDark),
        modifier = Modifier
            .padding(top = 8.dp)
            .fillMaxWidth()
            .background(hue.copy(alpha = if (glass.isDark) 0.16f else 0.10f), RoundedCornerShape(14.dp))
            .padding(horizontal = 14.dp, vertical = 10.dp)
    )
}

/** A secondary action: glass, labelled, beside the main one. */
@Composable
internal fun GlassButton(label: String, modifier: Modifier = Modifier, onClick: () -> Unit) {
    val glass = LocalWccGlass.current
    val i = remember { MutableInteractionSource() }
    Box(
        modifier
            .height(48.dp)
            .pressScale(i)
            .glassControl(glass, RoundedCornerShape(50), hairline = true)
            .clickable(i, indication = null, onClick = onClick),
        contentAlignment = Alignment.Center
    ) {
        com.example.wcc_companion_app.ui.components.WccButtonLabel(label, glass.text, Modifier.padding(horizontal = 14.dp))
    }
}

// ── one work block ──

@Composable
fun WorkBlockScreen(ref: WorkBlockRef, onClose: () -> Unit, vm: WorkBlockViewModel = hiltViewModel(key = "wb-${ref.logId}")) {
    LaunchedEffect(ref) { vm.open(ref) }
    val ui by vm.block.collectAsState()
    var editing by remember { mutableStateOf<JsonObject?>(null) }
    var confirmClose by remember { mutableStateOf(false) }
    var confirmOvertime by remember { mutableStateOf(false) }
    var editingPlan by remember { mutableStateOf(false) }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    WccWindowDialog(onDismissRequest = onClose, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Box(
            Modifier
                .fillMaxSize()
                .background(Brush.verticalGradient(listOf(WccCanvas.top(glass.isDark), WccCanvas.bottom(glass.isDark))))
        ) {
            Column(
                // the cap comes BEFORE the fill: after fillMaxSize it could not narrow anything (full width on a tablet)
                Modifier
                    .align(Alignment.TopCenter)
                    .widthIn(max = 640.dp)
                    .fillMaxSize()
                    .statusBarsPadding()
                    .navigationBarsPadding()
                    .padding(horizontal = 20.dp)
                    .padding(top = 16.dp, bottom = 12.dp)
            ) {
                val b = ui.block
                Row(verticalAlignment = Alignment.Top) {
                    Column(Modifier.weight(1f)) {
                        WccEyebrow(stringResource(R.string.mod_cat_ppr_blocks))
                        Text(b?.text("lineName") ?: b?.text("lineId") ?: "", style = type.panelTitle, color = glass.text,
                            modifier = Modifier.padding(top = 2.dp))
                        listOfNotNull(b?.text("productName"), b?.text("projectName")).joinToString(" · ").takeIf { it.isNotBlank() }?.let {
                            Text(it, style = type.body, color = glass.text2, modifier = Modifier.padding(top = 2.dp))
                        }
                        b?.text("startAt")?.let {
                            Text(stringResource(R.string.mod_wb_starts_at, it.take(16)), style = type.mono, color = glass.text3,
                                modifier = Modifier.padding(top = 4.dp))
                        }
                        // CA-42: the plan and remarks, as the Hour board shows them over the hours
                        listOfNotNull(
                            b?.get("planQuantity")?.takeIf { it.isJsonPrimitive }?.let { "${stringResource(R.string.mod_wb_plan_qty)}: ${fmt(runCatching { it.asDouble }.getOrNull())}" },
                            b?.text("remarks"),
                        ).joinToString(" · ").takeIf { it.isNotBlank() }?.let {
                            Text(it, style = type.small, color = glass.text2, modifier = Modifier.padding(top = 2.dp))
                        }
                    }
                    val ci = remember { MutableInteractionSource() }
                    Box(
                        Modifier
                            .size(44.dp)
                            .pressScale(ci)
                            .glassControl(glass, CircleShape, hairline = true)
                            .clickable(ci, indication = null, onClick = onClose),
                        contentAlignment = Alignment.Center
                    ) { Icon(Icons.Rounded.Close, contentDescription = stringResource(R.string.outbox_close), tint = glass.text2) }
                }
                Spacer(Modifier.height(12.dp))
                val unsent = ui.queued.count { it.status != "REFUSED" }
                if (unsent > 0) WccPill(stringResource(R.string.mod_wb_unsent, unsent), WccStatus.Amber)
                ui.queued.filter { it.status == "REFUSED" }.forEach { op ->
                    Text(op.lastError?.let(QueueText::show) ?: "", style = type.small, color = toneText(WccStatus.Red, glass.isDark), modifier = Modifier.padding(top = 4.dp))
                }
                ui.message?.let { m ->
                    Text(
                        m,
                        style = type.body,
                        color = glass.text,
                        modifier = Modifier
                            .padding(vertical = 8.dp)
                            .fillMaxWidth()
                            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
                            .clickable { vm.dismissMessage() }
                            .padding(14.dp)
                    )
                }
                if (b == null) {
                    // offline, and this phone never held a copy of the block
                    if (ui.offline) WbError(stringResource(R.string.mod_err_offline))
                    return@Column
                }
                val open = b.text("status") == "open"
                val now = vm.serverNow()
                // CA-42: whose block - a colleague's is shown, not changed, unless this user may continue it (the web's rule)
                val opener = b.text("openedByName") ?: b.text("openedBy")
                if (open && !ui.canChange) Notice(listOfNotNull(opener?.let { stringResource(R.string.mod_wb_opened_by, it) },
                    stringResource(R.string.mod_wb_not_yours)).joinToString(". "), WccStatus.Amber)
                else if (open && opener != null && b.text("openedBy") != vm.myId()) Notice(stringResource(R.string.mod_wb_behalf, opener), WccStatus.Sky)
                LazyColumn(Modifier.weight(1f).padding(top = 8.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    items(b.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }.orEmpty(), key = { it.text("hourStart").orEmpty() }) { h ->
                        val started = now != null && runCatching { !LocalDateTime.parse(h.text("hourStart"), TS).isAfter(now) }.getOrDefault(false)
                        val editable = open && ui.canChange && (started || ui.canFillAhead)
                        HourRow(h, now, open, onClick = if (editable) ({ editing = h }) else null)
                    }
                }
                if (open && ui.canChange) {
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth().padding(top = 10.dp)) {
                        GlassButton(stringResource(R.string.mod_wb_plan_remarks), Modifier.weight(1f)) { editingPlan = true }
                        GlassButton(stringResource(R.string.mod_wb_overtime), Modifier.weight(1f)) { confirmOvertime = true }
                    }
                    WccPrimaryButton(
                        label = stringResource(R.string.mod_wb_close),
                        onClick = { confirmClose = true },
                        modifier = Modifier.fillMaxWidth().padding(top = 10.dp),
                        height = 56.dp
                    )
                }
            }
        }
    }

    editing?.let { slot ->
        HourEditor(slot, vm, ui.downtimeCodes, ui.scrapCodes, ui.products, onDone = { editing = null })
    }
    if (editingPlan) ui.block?.let { PlanEditor(it, vm, onDone = { editingPlan = false }) }
    if (confirmOvertime) {
        WccConfirmDialog(
            title = stringResource(R.string.mod_wb_overtime),
            message = stringResource(R.string.mod_wb_confirm_overtime),
            confirmLabel = stringResource(R.string.mod_wb_overtime),
            onConfirm = { confirmOvertime = false; vm.addOvertime() },
            dismissLabel = stringResource(android.R.string.cancel),
            onDismiss = { confirmOvertime = false },
        )
    }
    if (confirmClose) {
        WccConfirmDialog(
            title = stringResource(R.string.mod_wb_close),
            message = stringResource(R.string.mod_wb_confirm_close),
            confirmLabel = stringResource(R.string.mod_wb_close),
            onConfirm = { confirmClose = false; vm.close() },
            dismissLabel = stringResource(android.R.string.cancel),
            onDismiss = { confirmClose = false },
        )
    }
}

@Composable
private fun HourRow(h: JsonObject, now: LocalDateTime?, blockOpen: Boolean, onClick: (() -> Unit)?) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val segs = h.getAsJsonArray("segments")?.mapNotNull { it as? JsonObject }.orEmpty()
    val run = segs.firstOrNull { (it.text("type") ?: "run") == "run" }
    val co = segs.filter { it.text("type") == "changeover" }.sumOf { it.num("durationSec") ?: 0.0 }
    val dt = segs.filter { it.text("type") == "downtime" }.sumOf { it.num("durationSec") ?: 0.0 }
    // the hour's state (WorkBlockView.hourState), and the colour CMMS gives the same meaning
    val (status, hue) = when (WorkBlockView.hourState(h, now, blockOpen)) {
        WorkBlockView.HourState.UNSENT -> stringResource(R.string.mod_wb_hour_unsent) to WccStatus.Amber
        WorkBlockView.HourState.BACKFILLED -> stringResource(R.string.mod_wb_st_backfilled) to WccStatus.Violet
        WorkBlockView.HourState.LOGGED -> stringResource(R.string.mod_wb_st_ok) to WccStatus.Green
        WorkBlockView.HourState.LATER -> stringResource(R.string.mod_wb_st_locked) to WccStatus.Grey
        WorkBlockView.HourState.NOW -> stringResource(R.string.mod_wb_st_now) to WccStatus.Sky
        WorkBlockView.HourState.EMPTY -> stringResource(R.string.mod_wb_st_empty) to WccStatus.Grey
    }
    val i = remember { MutableInteractionSource() }
    Column(
        Modifier
            .fillMaxWidth()
            .then(if (onClick != null) Modifier.pressScale(i) else Modifier)
            .glassSurface(glass, RoundedCornerShape(20.dp), elevation = 6.dp, glow = hue)
            .then(if (onClick != null) Modifier.clickable(i, indication = null, onClick = onClick) else Modifier)
            .padding(16.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(slotLabel(h), style = type.cardTitleSmall, color = glass.text, modifier = Modifier.weight(1f))
            WccPill(status, hue)
        }
        Text(stringResource(R.string.mod_ppr_good_scrap_rework, fmt(run?.num("quantity")), fmt(run?.num("scrapQty")), fmt(run?.num("reworkQty"))),
            style = type.small, color = glass.text2, modifier = Modifier.padding(top = 6.dp))
        if (co > 0) Text("${stringResource(R.string.mod_wb_co_min)}: ${fmt(co / 60)}", style = type.small, color = glass.text2)
        if (dt > 0) Text("${stringResource(R.string.mod_wb_dt_min)}: ${fmt(dt / 60)}", style = type.small, color = glass.text2)
        h.text("note")?.let { Text(it, style = type.small, color = glass.text3, modifier = Modifier.padding(top = 2.dp)) }
        // CA-42: an hour still on the phone - until when it reaches the server in time, or that it will show as late
        if (h.flag("unsent")) {
            val by = BackfillHint.deadline(h.text("hourEnd"))
            val text = if (by != null && now != null && now.isAfter(by)) stringResource(R.string.mod_wb_unsent_late)
                else by?.let { stringResource(R.string.mod_wb_unsent_by, it.toLocalTime().toString().take(5)) }
            text?.let { Text(it, style = type.small, color = toneText(WccStatus.Amber, glass.isDark), modifier = Modifier.padding(top = 4.dp)) }
        }
    }
}

/** CA-42: the block's plan and remarks after the start, as on the Hour board (queued like the hours). */
@Composable
private fun PlanEditor(block: JsonObject, vm: WorkBlockViewModel, onDone: () -> Unit) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    var plan by remember { mutableStateOf(block.get("planQuantity")?.takeIf { it.isJsonPrimitive }?.let { runCatching { fmt(it.asDouble) }.getOrNull() }.orEmpty()) }
    var remarks by remember { mutableStateOf(block.text("remarks").orEmpty()) }
    var error by remember { mutableStateOf<String?>(null) }
    var saving by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    WbSheet(onDismiss = onDone) {
        WccEyebrow(stringResource(R.string.mod_cat_ppr_blocks))
        Text(stringResource(R.string.mod_wb_plan_remarks), style = type.panelTitle, color = glass.text)
        NumField(stringResource(R.string.mod_wb_plan_qty), plan, { plan = it }, Modifier.fillMaxWidth())
        TextField(stringResource(R.string.mod_wb_remarks), remarks, { remarks = it })
        error?.let { WbError(it) }
        WbButtons(cancel = stringResource(android.R.string.cancel), onCancel = onDone, confirm = stringResource(R.string.mod_wb_save), enabled = !saving) {
            val p = parseNum(plan)
            if (plan.isNotBlank() && p == null) { error = ModuleText.s(R.string.mod_wb_err_plan); return@WbButtons }
            saving = true
            scope.launch {
                error = vm.savePlan(p, remarks)
                saving = false
                if (error == null) onDone()
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun CodePicker(label: String, codes: List<ReasonCode>, selected: String, none: String, onPick: (String) -> Unit) {
    var expanded by remember { mutableStateOf(false) }
    val shown = codes.firstOrNull { it.id == selected }?.let { c -> listOf(c.code, c.name).filter { it.isNotBlank() }.joinToString(" · ") } ?: none
    ExposedDropdownMenuBox(expanded = expanded, onExpandedChange = { expanded = it }) {
        OutlinedTextField(
            value = shown, onValueChange = {}, readOnly = true, label = { Text(label) },
            trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded) },
            shape = RoundedCornerShape(16.dp), colors = wbFieldColors(),
            modifier = Modifier.fillMaxWidth().menuAnchor(),
        )
        ExposedDropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
            DropdownMenuItem(text = { Text(none) }, onClick = { onPick(""); expanded = false })
            codes.forEach { c ->
                DropdownMenuItem(text = { Text(listOf(c.code, c.name).filter { it.isNotBlank() }.joinToString(" · ")) }, onClick = { onPick(c.id); expanded = false })
            }
        }
    }
}

@Composable
internal fun NumField(label: String, value: String, onChange: (String) -> Unit, modifier: Modifier = Modifier) =
    OutlinedTextField(value = value, onValueChange = onChange, label = { Text(label) }, singleLine = true,
        shape = RoundedCornerShape(16.dp), colors = wbFieldColors(),
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), modifier = modifier)

@Composable
internal fun TextField(label: String, value: String, onChange: (String) -> Unit, placeholder: String? = null) =
    OutlinedTextField(value = value, onValueChange = onChange, label = { Text(label) },
        placeholder = placeholder?.let { { Text(it) } },
        shape = RoundedCornerShape(16.dp), colors = wbFieldColors(), modifier = Modifier.fillMaxWidth())

@Composable
private fun HourEditor(
    slot: JsonObject, vm: WorkBlockViewModel, dtCodes: List<ReasonCode>, scrapCodes: List<ReasonCode>,
    products: List<com.example.wcc_companion_app.data.ppr.WorkBlockRepository.Choice>, onDone: () -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val start = remember(slot) { vm.entryFor(slot) }
    val label = slotLabel(slot)
    var good by remember(slot) { mutableStateOf(start.good?.let(::fmt).orEmpty()) }
    var scrap by remember(slot) { mutableStateOf(start.scrap?.let(::fmt).orEmpty()) }
    var rework by remember(slot) { mutableStateOf(start.rework?.let(::fmt).orEmpty()) }
    var co by remember(slot) { mutableStateOf(start.changeoverMin?.let(::fmt).orEmpty()) }
    var dt by remember(slot) { mutableStateOf(start.downtimeMin?.let(::fmt).orEmpty()) }
    var dtCode by remember(slot) { mutableStateOf(start.downtimeCodeId) }
    var dtNote by remember(slot) { mutableStateOf(start.downtimeNote) }
    var note by remember(slot) { mutableStateOf(start.note) }
    var finds by remember(slot) { mutableStateOf(start.finds) }
    // CA-42: the hour's product (the Hour board's per-hour product), and the parts after the 50th as one group
    var productId by remember(slot) { mutableStateOf(start.productId) }
    var rest by remember(slot) { mutableStateOf(ScrapFinds.sharedRest(start.finds)) }
    var error by remember(slot) { mutableStateOf<String?>(null) }
    var saving by remember { mutableStateOf(false) }
    val scope = rememberCoroutineScope()
    val now = vm.serverNow()
    val late = now != null && BackfillHint.willBeMarked(slot.text("hourEnd"), now)

    WbSheet(onDismiss = onDone, wide = true) {
        WccEyebrow(stringResource(R.string.mod_cat_ppr_blocks))
        Text(label, style = type.panelTitle, color = glass.text)
        if (late) Text(stringResource(R.string.mod_wb_backfill, label), style = type.small, color = toneText(WccStatus.Amber, glass.isDark))
        // the hour's own product, from the block's project (kept for offline); one product = nothing to pick
        val productOptions = products.map { it.id to it.name }.let { o ->
            if (productId != null && o.none { it.first == productId }) o + (productId!! to (slot.text("productName") ?: productId!!)) else o
        }
        if (productOptions.size > 1) Picker(stringResource(R.string.mod_wb_product_hour, label), productOptions, productId) { productId = it }
        NumField(stringResource(R.string.mod_wb_good_hour, label), good, { good = it }, Modifier.fillMaxWidth())
        NumField(stringResource(R.string.mod_wb_scrap_hour, label), scrap, { scrap = it }, Modifier.fillMaxWidth())
        NumField(stringResource(R.string.mod_wb_rework_hour, label), rework, { rework = it }, Modifier.fillMaxWidth())
        Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            NumField(stringResource(R.string.mod_wb_co_min), co, { co = it }, Modifier.weight(1f))
            NumField(stringResource(R.string.mod_wb_dt_min), dt, { dt = it }, Modifier.weight(1f))
        }
        CodePicker(stringResource(R.string.mod_wb_dt_reason), dtCodes, dtCode, stringResource(R.string.mod_wb_no_reason)) { dtCode = it }
        TextField(stringResource(R.string.mod_wb_reason_ph), dtNote, { dtNote = it })
        TextField(stringResource(R.string.mod_wb_note), note, { note = it })
        // one find per scrapped part: when it was found, its category and what was wrong (the close needs every one).
        // The first 50 one by one; the parts after them share one category and issue (CA-42 - it used to stop at 50).
        val parts = parseNum(scrap)?.takeIf { it >= 0 && it == Math.floor(it) && it <= 10_000 }?.toInt() ?: 0
        if (parts > 0) {
            Box(Modifier.fillMaxWidth().padding(vertical = 4.dp).height(1.dp).background(glass.hairline))
            WccEyebrow(stringResource(R.string.mod_wb_finds_title_hour, label))
            for (i in 0 until minOf(parts, ScrapFinds.ONE_BY_ONE)) {
                val f = finds.getOrNull(i) ?: ScrapFind()
                fun put(nf: ScrapFind) { finds = (0 until maxOf(parts, finds.size)).map { j -> if (j == i) nf else finds.getOrNull(j) ?: ScrapFind() } }
                Text(stringResource(R.string.mod_wb_find_n, i + 1), style = type.cardTitleSmall, color = glass.text)
                CodePicker(stringResource(R.string.mod_wb_category), scrapCodes, f.codeId, stringResource(R.string.mod_wb_pick_category)) { put(f.copy(codeId = it)) }
                TextField(stringResource(R.string.mod_wb_issue), f.note, { put(f.copy(note = it)) }, placeholder = stringResource(R.string.mod_wb_issue_ph))
                TextField(stringResource(R.string.mod_wb_found_at), f.at.let { a -> if (a.length >= 16) a.substring(11, 16) else a }, { put(f.copy(at = it)) },
                    placeholder = hm(slot.text("hourStart")))
            }
            if (parts > ScrapFinds.ONE_BY_ONE) {
                val r = rest ?: ScrapFind()
                Text(stringResource(R.string.mod_wb_finds_rest, ScrapFinds.ONE_BY_ONE + 1, parts), style = type.cardTitleSmall, color = glass.text)
                CodePicker(stringResource(R.string.mod_wb_category), scrapCodes, r.codeId, stringResource(R.string.mod_wb_pick_category)) { rest = r.copy(codeId = it) }
                TextField(stringResource(R.string.mod_wb_issue), r.note, { rest = r.copy(note = it) }, placeholder = stringResource(R.string.mod_wb_issue_ph))
            }
        }
        error?.let { WbError(it) }
        WbButtons(
            cancel = stringResource(android.R.string.cancel), onCancel = onDone,
            confirm = stringResource(R.string.mod_wb_save), enabled = !saving,
        ) {
            saving = true
            scope.launch {
                val entry = HourEntry(
                    hourStart = slot.text("hourStart").orEmpty(), productId = productId,
                    good = parseNum(good), scrap = parseNum(scrap), rework = parseNum(rework),
                    changeoverMin = parseNum(co), downtimeMin = parseNum(dt), downtimeCodeId = dtCode, downtimeNote = dtNote,
                    note = note, finds = ScrapFinds.expand(finds, start.finds, parts, rest),
                )
                error = vm.save(entry)
                saving = false
                if (error == null) onDone()
            }
        }
    }
}

// ── start one ──

/** Start a work block on a line of the running shift - online only (David, CA-34). [onStarted] opens it. */
@Composable
fun WorkBlockStartDialog(onDismiss: () -> Unit, onStarted: (WorkBlockRef) -> Unit, vm: WorkBlockViewModel = hiltViewModel(key = "wb-start")) {
    LaunchedEffect(Unit) { vm.loadStart() }
    val ui by vm.start.collectAsState()
    var lineId by remember { mutableStateOf<String?>(null) }
    var projectId by remember { mutableStateOf<String?>(null) }
    var productId by remember { mutableStateOf<String?>(null) }
    var plan by remember { mutableStateOf("") }
    var coMin by remember { mutableStateOf("") }
    var coError by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    // started without a product change: open it; with one, ask the changeover minutes first
    LaunchedEffect(ui.started, ui.changeover) {
        val s = ui.started ?: return@LaunchedEffect
        if (ui.changeover == null) { vm.startHandled(); onStarted(s) }
    }

    val started = ui.started
    val coAt = ui.changeover
    if (started != null && coAt != null) {
        WbSheet(onDismiss = {}) {
            WccEyebrow(stringResource(R.string.mod_cat_ppr_blocks))
            Text(stringResource(R.string.mod_wb_co_hour, coAt.toLocalTime().toString().take(5)), style = type.panelTitle, color = glass.text)
            WbHint(stringResource(R.string.mod_wb_product_change))
            NumField(stringResource(R.string.mod_wb_co_min), coMin, { coMin = it }, Modifier.fillMaxWidth())
            coError?.let { WbError(it) }
            WccPrimaryButton(
                label = stringResource(R.string.mod_wb_save),
                onClick = {
                    scope.launch {
                        coError = vm.saveChangeover(started, coAt, parseNum(coMin) ?: 0.0)
                        if (coError == null) { vm.startHandled(); onStarted(started) }
                    }
                },
                modifier = Modifier.fillMaxWidth().padding(top = 6.dp),
                height = 52.dp
            )
        }
        return
    }

    // CA-42: a line + project chosen (or the shift / date changed): the suggested start and the schedule's plan again
    LaunchedEffect(lineId, projectId, ui.shiftId, ui.businessDate, ui.products) {
        val l = lineId ?: return@LaunchedEffect
        if (projectId == null || ui.products.isEmpty()) return@LaunchedEffect
        vm.lineChosen(l, ui.products.map { it.id }.toSet())
    }
    // the schedule's first row pre-fills product and plan, as the Hour board's start form does
    LaunchedEffect(ui.prefill) {
        val s = ui.prefill ?: return@LaunchedEffect
        productId = s.productId; plan = fmt(s.quantity); vm.prefillUsed()
    }

    WbSheet(onDismiss = onDismiss) {
        WccEyebrow(stringResource(R.string.mod_cat_ppr_blocks))
        Text(stringResource(R.string.mod_wb_start_title), style = type.panelTitle, color = glass.text)
        val c = ui.choices
        if (c != null) {
            // the running shift and date unless picked otherwise (the Hour board takes any shift and date)
            // CA-83 (Redmi A5, 10 Dec): side by side on a 360 dp phone they broke words - "Afternoo / n shift", "2026-12 / -10"
            if (androidx.compose.ui.platform.LocalConfiguration.current.screenWidthDp < 400) {
                Picker(stringResource(R.string.mod_wb_shift), c.shifts.map { it.id to it.name }, ui.shiftId) { vm.chooseShift(it) }
                Picker(stringResource(R.string.mod_wb_date), vm.dates().map { it to it }, ui.businessDate) { vm.chooseDate(it) }
            } else Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                Box(Modifier.weight(1f)) { Picker(stringResource(R.string.mod_wb_shift), c.shifts.map { it.id to it.name }, ui.shiftId) { vm.chooseShift(it) } }
                Box(Modifier.weight(1f)) { Picker(stringResource(R.string.mod_wb_date), vm.dates().map { it to it }, ui.businessDate) { vm.chooseDate(it) } }
            }
            if (c.lines.isEmpty()) WbError(stringResource(R.string.mod_wb_no_lines))
            Picker(stringResource(R.string.mod_line), c.lines.map { it.id to it.name }, lineId) { id ->
                lineId = id; projectId = null; productId = null
                c.lines.firstOrNull { it.id == id }?.projects?.singleOrNull()?.let { p -> projectId = p.id; vm.loadProducts(p.id) }
            }
            val line = c.lines.firstOrNull { it.id == lineId }
            if (line != null && line.projects.isEmpty()) WbError(stringResource(R.string.mod_wb_no_project_for_line))
            if (line != null && line.projects.size > 1) {
                Picker(stringResource(R.string.mod_wb_project), line.projects.map { it.id to it.name }, projectId) { id ->
                    projectId = id; productId = null; vm.loadProducts(id)
                }
            }
            if (ui.scheduled.isNotEmpty()) {
                WbHint(stringResource(R.string.mod_wb_scheduled))
                ui.scheduled.forEach { s ->
                    WccPill("${s.label} · ${fmt(s.quantity)}", WccStatus.Sky, Modifier.clickable { productId = s.productId; plan = fmt(s.quantity) })
                }
            }
            if (projectId != null) Picker(stringResource(R.string.mod_product), ui.products.map { it.id to it.name }, productId) { productId = it }
            NumField(stringResource(R.string.mod_wb_plan_qty), plan, { plan = it }, Modifier.fillMaxWidth())
            if (ui.scheduled.isNotEmpty()) WbHint(stringResource(R.string.mod_wb_plan_from_schedule))
            if (lineId != null) {
                OutlinedTextField(value = ui.startText, onValueChange = vm::editStart, label = { Text(stringResource(R.string.mod_wb_start_field)) },
                    placeholder = { Text("2026-10-28 06:00") }, singleLine = true, shape = RoundedCornerShape(16.dp), colors = wbFieldColors(),
                    modifier = Modifier.fillMaxWidth())
                WbHint(stringResource(R.string.mod_wb_start_hint))
            }
        }
        ui.error?.let { WbError(it) }
        WbButtons(
            cancel = stringResource(android.R.string.cancel), onCancel = onDismiss,
            confirm = stringResource(R.string.mod_wb_start_btn),
            enabled = !ui.busy && lineId != null && projectId != null && productId != null,
        ) {
            vm.startBlock(lineId!!, projectId!!, productId!!, parseNum(plan))
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun Picker(label: String, options: List<Pair<String, String>>, selected: String?, onPick: (String) -> Unit) {
    var expanded by remember { mutableStateOf(false) }
    ExposedDropdownMenuBox(expanded = expanded, onExpandedChange = { expanded = it }) {
        OutlinedTextField(
            value = options.firstOrNull { it.first == selected }?.second.orEmpty(), onValueChange = {}, readOnly = true,
            label = { Text(label) }, trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded) },
            shape = RoundedCornerShape(16.dp), colors = wbFieldColors(),
            singleLine = true,   // CA-83: a long choice ends in "…" instead of breaking a word
            modifier = Modifier.fillMaxWidth().menuAnchor(),
        )
        ExposedDropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
            options.forEach { (id, name) -> DropdownMenuItem(text = { Text(name) }, onClick = { onPick(id); expanded = false }) }
        }
    }
}
