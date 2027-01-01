package com.example.wcc_companion_app.ui.panels

import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material3.OutlinedTextFieldDefaults
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.ui.modules.ModuleText
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * Rail-END panel: global search + QR/DataMatrix scan across equipment, parts, toolings.
 * Local filter: tickets / work orders already in memory.
 */
@Composable
internal fun SearchPanel(
    isDark: Boolean,
    tickets: List<TicketDto>,
    workOrders: List<WorkOrderDto>,
    apiService: WccApiService,
    onOpenTicket: (TicketDto) -> Unit,
    onOpenEquipment: (EquipmentDto) -> Unit = {},
    onOpenPart: (InventoryPartDto) -> Unit = {},
    /** CA-73: a tool found by typing or scanning opens its page (both rows did nothing before) */
    onOpenTooling: (ToolingDto) -> Unit = {},
    onOpenWorkOrder: (WorkOrderDto) -> Unit = {},
    onClose: () -> Unit,
    // People & Competence (CA-19): Search finds machines, and a machine shows who is responsible
    module: com.example.wcc_companion_app.ui.theme.WccModule = com.example.wcc_companion_app.ui.theme.WccModule.CMMS,
    raci: com.example.wcc_companion_app.ui.modules.ModuleShift.RaciView? = null,
    onMachine: ((equipId: Int, name: String) -> Unit)? = null,
) {
    val pcmMode = module == com.example.wcc_companion_app.ui.theme.WccModule.PCM && onMachine != null
    /** PCM: a lookup's machine goes to the RACI card instead of the CMMS scan modal. True = handled. */
    fun routeMachine(data: com.example.wcc_companion_app.data.remote.models.ScanLookupDataDto, code: String): Boolean {
        if (!pcmMode) return false
        val m = com.example.wcc_companion_app.ui.modules.ModuleShift.machineOf(data.hits.orEmpty().map { it.kind to it.data })
        if (m != null) onMachine?.invoke(m.first, m.second)
        return m != null
    }
    var query by androidx.compose.runtime.saveable.rememberSaveable { mutableStateOf("") } // survives rotation
    var parts by remember { mutableStateOf<List<InventoryPartDto>>(emptyList()) }
    var equipment by remember { mutableStateOf<List<EquipmentDto>>(emptyList()) }
    var toolings by remember { mutableStateOf<List<ToolingDto>>(emptyList()) }
    var remoteError by remember { mutableStateOf<String?>(null) }
    var isSearching by remember { mutableStateOf(false) }
    var toolingsNote by remember { mutableStateOf<String?>(null) }

    var showScanner by remember { mutableStateOf(false) }
    var scanStatus by remember { mutableStateOf<String?>(null) }
    var isLookingUp by remember { mutableStateOf(false) }
    var scanSummary by remember { mutableStateOf<String?>(null) }
    var scanResult by remember {
        mutableStateOf<com.example.wcc_companion_app.data.remote.models.ScanLookupDataDto?>(null)
    }
    val scope = rememberCoroutineScope()
    val focusManager = LocalFocusManager.current
    val keyboard = LocalSoftwareKeyboardController.current

    val q = query.trim()

    val matchedTickets = remember(q, tickets) {
        if (q.length < 2) emptyList() else tickets.filter {
            it.ticket_id.contains(q, true) ||
                (it.fault_desc?.contains(q, true) == true) ||
                (it.pic?.contains(q, true) == true)
        }
    }
    val matchedWos = remember(q, workOrders) {
        if (q.length < 2) emptyList() else workOrders.filter {
            it.title.contains(q, true) ||
                (it.equip_name?.contains(q, true) == true) ||
                "WO-${it.wo_id}".contains(q, true)
        }
    }

    LaunchedEffect(q) {
        if (q.length < 2) {
            parts = emptyList()
            equipment = emptyList()
            toolings = emptyList()
            remoteError = null
            toolingsNote = null
            isSearching = false
            return@LaunchedEffect
        }
        isSearching = true
        delay(350)
        remoteError = null
        try {
            if (pcmMode) {
                // machines only: parts and toolings mean nothing in People & Competence
                val eqResp = apiService.searchEquipment(search = q)
                equipment = if (eqResp.isSuccessful) eqResp.body()?.data.orEmpty() else emptyList()
                isSearching = false
                return@LaunchedEffect
            }
            val partsResp = apiService.getInventory(search = q)
            parts = if (partsResp.isSuccessful) partsResp.body()?.data.orEmpty() else emptyList()

            val eqResp = apiService.searchEquipment(search = q)
            equipment = if (eqResp.isSuccessful) eqResp.body()?.data.orEmpty() else emptyList()

            val tResp = apiService.searchToolings(search = q)
            if (tResp.isSuccessful) {
                toolings = tResp.body()?.data.orEmpty()
                // CA-08: "not set up" only when the server says the table is missing, not on every empty result
                toolingsNote = com.example.wcc_companion_app.ui.toolings.ToolingsEmptyState
                    .searchNote(tResp.body()?.meta?.table_exists, toolings.size)
            } else {
                toolings = emptyList()
                toolingsNote = ModuleText.s(R.string.ui_search_toolings_unavailable)
            }
        } catch (e: Exception) {
            parts = emptyList()
            equipment = emptyList()
            toolings = emptyList()
            remoteError = ModuleText.s(R.string.ui_search_offline_local)
        }
        isSearching = false
    }

    Box(modifier = Modifier.fillMaxSize()) {
        PanelScaffold(
            isDark = isDark,
            title = if (pcmMode) ModuleText.s(R.string.ui_search_title_machines) else ModuleText.s(R.string.ui_search_title),
            subtitle = if (pcmMode) ModuleText.s(R.string.ui_search_subtitle_machines)
                else ModuleText.s(R.string.ui_search_subtitle),
            edge = PanelEdge.END,
            onClose = onClose,
            header = {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    OutlinedTextField(
                        value = query,
                        onValueChange = { query = it },
                        modifier = Modifier.weight(1f),
                        singleLine = true,
                        shape = RoundedCornerShape(50),
                        placeholder = { Text(if (pcmMode) ModuleText.s(R.string.ui_search_hint_machines) else ModuleText.s(R.string.ui_search_hint)) },
                        leadingIcon = { Icon(Icons.Rounded.Search, contentDescription = null) },
                        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                        // CA-27: a glass pill
                        colors = OutlinedTextFieldDefaults.colors(
                            focusedContainerColor = LocalWccGlass.current.surface,
                            unfocusedContainerColor = LocalWccGlass.current.surface,
                            unfocusedBorderColor = LocalWccGlass.current.hairline,
                            focusedBorderColor = MaterialTheme.colorScheme.primary,
                        )
                    )
                    Spacer(modifier = Modifier.width(12.dp))
                    Surface(
                        modifier = Modifier
                            .size(56.dp)
                            .clickable(
                                indication = null,
                                interactionSource = remember { MutableInteractionSource() },
                                onClick = {
                                    // Keyboard was covering the reticle / Close in portrait QA.
                                    focusManager.clearFocus(force = true)
                                    keyboard?.hide()
                                    scanStatus = null
                                    scanSummary = null
                                    val typed = query.trim()
                                    if (typed.length >= 2) {
                                        // Treat field text as a scanned code (same DB lookup + modal).
                                        scope.launch {
                                            isLookingUp = true
                                            scanStatus = ModuleText.s(R.string.ui_search_looking_up, typed)
                                            try {
                                                val resp = apiService.scanLookup(typed)
                                                val body = resp.body()
                                                if (resp.isSuccessful && body?.status == "success" && body.data != null) {
                                                    val data = body.data
                                                    val hits = data.hits.orEmpty()
                                                    if (hits.isEmpty()) {
                                                        scanSummary = ModuleText.s(R.string.ui_search_no_hit, typed)
                                                        scanStatus = null
                                                    } else if (pcmMode) {
                                                        scanSummary = if (routeMachine(data, typed)) null
                                                            else ModuleText.s(R.string.ui_search_not_machine, typed)
                                                        scanStatus = null
                                                    } else {
                                                        val ot = data.open_ticket_count
                                                            ?: data.open_tickets?.size ?: 0
                                                        val ow = data.open_wo_count
                                                            ?: data.open_work_orders?.size ?: 0
                                                        scanSummary =
                                                            ModuleText.s(R.string.ui_search_db_hit, hits.size, ot, ow)
                                                        scanStatus = null
                                                        scanResult = data
                                                    }
                                                } else {
                                                    scanStatus = body?.message ?: ModuleText.s(R.string.ui_search_lookup_failed)
                                                }
                                            } catch (_: Exception) {
                                                scanStatus = ModuleText.s(R.string.ui_search_lookup_offline, typed)
                                            }
                                            isLookingUp = false
                                        }
                                    } else {
                                        showScanner = true
                                    }
                                }
                            ),
                        // CA-27: the scan button is the module colour, filled (the one main action here)
                        shape = androidx.compose.foundation.shape.CircleShape,
                        color = MaterialTheme.colorScheme.primary,
                        shadowElevation = 6.dp
                    ) {
                        Box(contentAlignment = Alignment.Center) {
                            Icon(
                                Icons.Rounded.QrCodeScanner,
                                contentDescription = ModuleText.s(R.string.ui_search_scan_qr),
                                tint = MaterialTheme.colorScheme.onPrimary,
                                modifier = Modifier.size(26.dp)
                            )
                        }
                    }
                }
                Spacer(modifier = Modifier.height(16.dp))
            }
        ) {
            if (pcmMode && raci != null) RaciCard(isDark, raci)

            scanSummary?.let { summary ->
                PanelCard(isDark, ModuleText.s(R.string.ui_search_last_scan)) {
                    Text(summary, fontSize = 13.sp, color = MaterialTheme.colorScheme.onSurface)
                }
            }

            when {
                q.length < 2 && scanSummary == null && !(pcmMode && raci != null) ->
                    PanelEmpty(
                        if (pcmMode) ModuleText.s(R.string.ui_search_empty_machines)
                        else ModuleText.s(R.string.ui_search_empty)
                    )
                q.length < 2 -> Unit
                pcmMode -> {
                    if (isSearching) {
                        LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
                    }
                    remoteError?.let { PanelEmpty(it) }
                    if (equipment.isEmpty() && !isSearching) {
                        PanelEmpty(ModuleText.s(R.string.ui_search_no_machine, q))
                    } else if (equipment.isNotEmpty()) {
                        PanelCard(isDark, ModuleText.s(R.string.ui_search_machines_n, equipment.size)) {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                equipment.take(12).forEach { e ->
                                    ResultRow(
                                        primary = e.equip_name,
                                        secondary = listOfNotNull(e.asset_uuid, e.line_name)
                                            .joinToString(" · ").ifBlank { ModuleText.s(R.string.ui_search_no_asset_tag) },
                                        trailing = ModuleText.s(R.string.ui_search_who),
                                        onClick = {
                                            focusManager.clearFocus(force = true)
                                            keyboard?.hide()
                                            onMachine?.invoke(e.equip_id, e.equip_name)
                                        }
                                    )
                                }
                            }
                        }
                    }
                }
                else -> {
                    if (isSearching) {
                        LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
                    }
                    remoteError?.let { PanelEmpty(it) }

                    val total = matchedTickets.size + matchedWos.size +
                        equipment.size + parts.size + toolings.size
                    if (total == 0 && !isSearching) {
                        PanelEmpty(ModuleText.s(R.string.ui_search_no_matches, q))
                    }

                    if (matchedTickets.isNotEmpty()) {
                        PanelCard(isDark, ModuleText.s(R.string.ui_search_tickets_n, matchedTickets.size)) {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                matchedTickets.take(12).forEach { t ->
                                    ResultRow(
                                        primary = t.ticket_id,
                                        secondary = t.fault_desc ?: ModuleText.s(R.string.ui_search_no_description),
                                        trailing = StatusWords.ticketBadge(t.status ?: ""),
                                        onClick = { onOpenTicket(t) }
                                    )
                                }
                            }
                        }
                    }
                    if (matchedWos.isNotEmpty()) {
                        PanelCard(isDark, ModuleText.s(R.string.ui_search_work_orders_n, matchedWos.size)) {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                matchedWos.take(12).forEach { w ->
                                    ResultRow(
                                        primary = "WO-${w.wo_id} · ${w.title}",
                                        secondary = w.equip_name ?: ModuleText.s(R.string.ui_search_unassigned_equipment),
                                        trailing = StatusWords.orderWord(w.status ?: "")
                                    )
                                }
                            }
                        }
                    }
                    if (equipment.isNotEmpty()) {
                        PanelCard(isDark, ModuleText.s(R.string.ui_search_equipment_n, equipment.size)) {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                equipment.take(12).forEach { e ->
                                    ResultRow(
                                        primary = e.equip_name,
                                        secondary = listOfNotNull(e.asset_uuid, e.line_name)
                                            .joinToString(" · ").ifBlank { ModuleText.s(R.string.ui_search_no_asset_tag) },
                                        trailing = e.criticality ?: "",
                                        onClick = { onOpenEquipment(e) }
                                    )
                                }
                            }
                        }
                    }
                    if (parts.isNotEmpty()) {
                        PanelCard(isDark, ModuleText.s(R.string.ui_search_parts_n, parts.size)) {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                parts.take(12).forEach { p ->
                                    ResultRow(
                                        primary = p.part_name,
                                        secondary = p.internal_code.ifBlank { ModuleText.s(R.string.ui_search_no_code) },
                                        trailing = "x${p.stock_level}",
                                        onClick = { onOpenPart(p) }
                                    )
                                }
                            }
                        }
                    }
                    PanelCard(isDark, ModuleText.s(R.string.ui_search_toolings_n, toolings.size)) {
                        if (toolings.isEmpty()) {
                            PanelEmpty(toolingsNote ?: ModuleText.s(R.string.ui_search_no_tooling))
                        } else {
                            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                                toolings.take(12).forEach { t ->
                                    ResultRow(
                                        primary = t.tooling_name ?: ModuleText.s(R.string.ui_search_tooling),
                                        secondary = listOfNotNull(t.tooling_code, t.barcode, t.location)
                                            .joinToString(" · "),
                                        trailing = StatusWords.toolingWord(t.status ?: ""),
                                        onClick = { onOpenTooling(t) }
                                    )
                                }
                            }
                        }
                    }
                }
            }
        }

        if (showScanner) {
            com.example.wcc_companion_app.ui.scan.ScannerScreen(
                title = ModuleText.s(R.string.ui_search_scan_qr),
                statusMessage = scanStatus,
                isLookingUp = isLookingUp,
                onClose = { showScanner = false },
                onCodeScanned = { code ->
                    if (!isLookingUp) {
                        scope.launch {
                            isLookingUp = true
                            scanStatus = ModuleText.s(R.string.ui_search_looking_up, code)
                            try {
                                val resp = apiService.scanLookup(code)
                                val body = resp.body()
                                if (resp.isSuccessful && body?.status == "success" && body.data != null) {
                                    val data = body.data
                                    val hits = data.hits.orEmpty()
                                    if (hits.isEmpty()) {
                                        scanStatus = ModuleText.s(R.string.ui_search_scan_no_match, code)
                                        scanSummary = ModuleText.s(R.string.ui_search_no_hit, code)
                                    } else if (pcmMode) {
                                        if (routeMachine(data, code)) {
                                            scanStatus = null
                                            scanSummary = null
                                            showScanner = false
                                        } else {
                                            // stay on the camera: the person was after a machine
                                            scanStatus = ModuleText.s(R.string.ui_search_scan_not_machine, code)
                                        }
                                    } else {
                                        val ot = data.open_ticket_count
                                            ?: data.open_tickets?.size
                                            ?: 0
                                        val ow = data.open_wo_count
                                            ?: data.open_work_orders?.size
                                            ?: 0
                                        scanSummary =
                                            ModuleText.s(R.string.ui_search_db_hit, hits.size, ot, ow)
                                        scanStatus = null
                                        showScanner = false
                                        query = code
                                        scanResult = data
                                    }
                                } else {
                                    scanStatus = body?.message ?: ModuleText.s(R.string.ui_search_lookup_failed)
                                }
                            } catch (e: Exception) {
                                scanStatus = ModuleText.s(R.string.ui_search_lookup_offline, code)
                            }
                            isLookingUp = false
                        }
                    }
                }
            )
        }

        scanResult?.let { result ->
            com.example.wcc_companion_app.ui.scan.ScanResultModal(
                result = result,
                onDismiss = { scanResult = null },
                onScanAgain = {
                    scanResult = null
                    scanStatus = null
                    showScanner = true
                },
                onOpenEquipment = {
                    scanResult = null
                    onOpenEquipment(it)
                },
                onOpenPart = {
                    scanResult = null
                    onOpenPart(it)
                },
                onOpenTicket = {
                    scanResult = null
                    onOpenTicket(it)
                },
                onOpenWorkOrder = {
                    scanResult = null
                    onOpenWorkOrder(it)
                },
                onOpenTooling = {
                    scanResult = null
                    onOpenTooling(it)
                },
                picUnlisted = { id -> tickets.any { it.ticket_id == id && it.picUnlisted } }
            )
        }
    }
}

@Composable
private fun ResultRow(
    primary: String,
    secondary: String,
    trailing: String,
    onClick: (() -> Unit)? = null
) {
    // CA-27: the shared panel row
    PanelRow(title = primary, subtitle = secondary.ifBlank { null }, trailing = trailing.ifBlank { null },
        trailingColor = MaterialTheme.colorScheme.primary, onClick = onClick)
}

/** PCM: who is Responsible / Accountable for the machine (R and A only - the server sends no C or I). */
@Composable
private fun RaciCard(isDark: Boolean, raci: com.example.wcc_companion_app.ui.modules.ModuleShift.RaciView) {
    PanelCard(isDark, ModuleText.s(R.string.ui_search_raci_title, raci.machine)) {
        when (raci) {
            is com.example.wcc_companion_app.ui.modules.ModuleShift.RaciView.Loading ->
                LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
            is com.example.wcc_companion_app.ui.modules.ModuleShift.RaciView.Failed ->
                PanelEmpty(raci.message)
            is com.example.wcc_companion_app.ui.modules.ModuleShift.RaciView.Ready ->
                if (raci.people.isEmpty()) {
                    PanelEmpty(ModuleText.s(R.string.ui_search_raci_empty))
                } else {
                    Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                        raci.people.forEach { p ->
                            ResultRow(
                                primary = p.name,
                                secondary = listOfNotNull(
                                    if (p.raci == "R") ModuleText.s(R.string.ui_search_responsible) else ModuleText.s(R.string.ui_search_accountable),
                                    p.badge?.takeIf { it.isNotBlank() },
                                ).joinToString(" · "),
                                trailing = p.raci,
                            )
                        }
                    }
                }
        }
    }
}
