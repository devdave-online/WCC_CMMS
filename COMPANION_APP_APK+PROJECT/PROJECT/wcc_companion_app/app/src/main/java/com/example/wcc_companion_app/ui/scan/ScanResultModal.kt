package com.example.wcc_companion_app.ui.scan

import android.content.res.Configuration
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Build
import androidx.compose.material.icons.rounded.ConfirmationNumber
import androidx.compose.material.icons.rounded.Inventory2
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material3.*
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.data.remote.models.ScanLookupDataDto
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccFormSheet
import com.example.wcc_companion_app.ui.components.WccIconTile
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccPrimaryButton
import com.example.wcc_companion_app.ui.components.WccStickyActionBar
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.equipment.ProductionAwarenessViewModel
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords
import com.example.wcc_companion_app.ui.ppr.GlassButton
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.toneText

/**
 * Consolidated scan result — shows what the DB resolved for a QR/DataMatrix,
 * plus open tickets (OT) and open work orders on matched equipment.
 *
 * Floor jump: if the scan resolves to exactly one actionable target, open it
 * immediately. Otherwise show a primary CTA strip for the best candidate.
 * CA-49: the app's glass look, every text in en.json.
 */
@Composable
fun ScanResultModal(
    result: ScanLookupDataDto,
    onDismiss: () -> Unit,
    onScanAgain: () -> Unit,
    onOpenEquipment: (EquipmentDto) -> Unit = {},
    onOpenPart: (InventoryPartDto) -> Unit = {},
    onOpenTicket: (TicketDto) -> Unit = {},
    onOpenWorkOrder: (WorkOrderDto) -> Unit = {},
    /** CA-73: a tool opens its page (its row did nothing before) */
    onOpenTooling: (ToolingDto) -> Unit = {},
    /** CA-40: the phone's ticket copy knows the "not in the list" flag; the scan lookup doesn't send it. */
    picUnlisted: (ticketId: String) -> Boolean = { false },
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    val pulse by productionVm.pulse.collectAsState()
    LaunchedEffect(result.code) {
        productionVm.refresh()
    }
    val hits = result.hits.orEmpty()
    val tickets = withPicFlags(result.open_tickets.orEmpty(), picUnlisted)
    val wos = result.open_work_orders.orEmpty()
    val equipmentHits = hits.mapNotNull { hitToEquipment(it.kind, it.data) }
    val partHits = hits.mapNotNull { hitToPart(it.kind, it.data) }
    val toolingHits = hits.mapNotNull { hitToTooling(it.kind, it.data) }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    // Prefer floor work over asset browse: ticket > WO > single equip/part.
    val primaryTicket = tickets.firstOrNull()
    val primaryWo = wos.firstOrNull()
    val primaryEquip = equipmentHits.singleOrNull()
    val primaryPart = partHits.singleOrNull()
    var didAutoJump by remember(result.code) { mutableStateOf(false) }

    LaunchedEffect(result.code, tickets.size, wos.size, equipmentHits.size, partHits.size, toolingHits.size) {
        if (didAutoJump) return@LaunchedEffect
        val actionables =
            tickets.size + wos.size +
                (if (tickets.isEmpty() && wos.isEmpty()) equipmentHits.size + partHits.size + toolingHits.size else 0)
        if (actionables != 1) return@LaunchedEffect
        didAutoJump = true
        when {
            tickets.size == 1 -> onOpenTicket(tickets[0])
            wos.size == 1 -> onOpenWorkOrder(wos[0])
            equipmentHits.size == 1 && partHits.isEmpty() -> onOpenEquipment(equipmentHits[0])
            partHits.size == 1 && equipmentHits.isEmpty() -> onOpenPart(partHits[0])
            toolingHits.size == 1 && equipmentHits.isEmpty() && partHits.isEmpty() -> onOpenTooling(toolingHits[0])
            else -> didAutoJump = false
        }
    }

    WccFormSheet(onDismiss = onDismiss, wide = isLandscape, fitContent = true) {
      // One scroll, only the footer stays: with its header fixed the short landscape screen had no room for the results.
      Column(
          modifier = Modifier
              .weight(1f, fill = false)
              .fillMaxWidth()
              .verticalScroll(rememberScrollState())
      ) {
        // Header
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .padding(start = 20.dp, end = 20.dp, top = 18.dp, bottom = 10.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            WccIconTile(Icons.Rounded.QrCodeScanner, MaterialTheme.colorScheme.primary, size = 44.dp, glyph = 24.dp)
            Spacer(modifier = Modifier.width(12.dp))
            Column(modifier = Modifier.weight(1f)) {
                com.example.wcc_companion_app.ui.components.WccShortTitle(ModuleText.s(R.string.ui_scan_result))
                Text(
                    result.code ?: "—",
                    style = type.mono,
                    color = glass.text2,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis
                )
            }
        }

        // Summary chips
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .horizontalScroll(rememberScrollState())
                .padding(horizontal = 20.dp),
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            val p = MaterialTheme.colorScheme.primary
            WccPill(ModuleText.s(R.string.ui_scan_n_equip, equipmentHits.size), p, dot = false, plain = true)
            WccPill(ModuleText.s(R.string.ui_scan_n_ot, tickets.size), p, dot = false, plain = true)
            WccPill(ModuleText.s(R.string.ui_scan_n_wo, wos.size), p, dot = false, plain = true)
            if (partHits.isNotEmpty()) WccPill(ModuleText.s(R.string.ui_scan_n_parts, partHits.size), p, dot = false, plain = true)
            if (toolingHits.isNotEmpty()) WccPill(ModuleText.s(R.string.ui_scan_n_tooling, toolingHits.size), p, dot = false, plain = true)
        }

        pulse?.takeIf { it.available }?.let { p ->
            Spacer(modifier = Modifier.height(10.dp))
            ProductionPulseChip(
                pulse = p,
                compact = true,
                assetLine = equipmentHits.firstOrNull()?.line_name,
                modifier = Modifier.padding(horizontal = 20.dp)
            )
        }

        Spacer(modifier = Modifier.height(10.dp))

        // Primary floor jump CTA when multiple hits — one-tap open best target.
        val jumpLabel = when {
            primaryTicket != null ->
                primaryTicket.status?.let { ModuleText.s(R.string.ui_scan_open_ticket, primaryTicket.ticket_id, StatusWords.ticketBadge(it)) }
                    ?: ModuleText.s(R.string.ui_scan_open_name, primaryTicket.ticket_id)
            primaryWo != null ->
                ModuleText.s(R.string.ui_scan_open_name, "WO-${primaryWo.wo_id}")
            primaryEquip != null && tickets.isEmpty() && wos.isEmpty() ->
                ModuleText.s(R.string.ui_scan_open_name, primaryEquip.equip_name)
            primaryPart != null && tickets.isEmpty() && wos.isEmpty() ->
                ModuleText.s(R.string.ui_scan_open_part, primaryPart.internal_code)
            else -> null
        }
        if (jumpLabel != null) {
            WccPrimaryButton(
                label = jumpLabel,
                onClick = {
                    when {
                        primaryTicket != null -> onOpenTicket(primaryTicket)
                        primaryWo != null -> onOpenWorkOrder(primaryWo)
                        primaryEquip != null -> onOpenEquipment(primaryEquip)
                        primaryPart != null -> onOpenPart(primaryPart)
                    }
                },
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = 16.dp),
                height = 52.dp
            )
            Spacer(modifier = Modifier.height(8.dp))
        }

        if (isLandscape) {
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = 16.dp),
                horizontalArrangement = Arrangement.spacedBy(12.dp),
                verticalAlignment = Alignment.Top
            ) {
                Column(
                    modifier = Modifier.weight(1f),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    MatchedAssetsSection(
                        equipmentHits = equipmentHits,
                        partHits = partHits,
                        toolingHits = toolingHits,
                        empty = hits.isEmpty(),
                        onOpenEquipment = onOpenEquipment,
                        onOpenPart = onOpenPart,
                        onOpenTooling = onOpenTooling,
                        withheld = result.withheld
                    )
                }
                Column(
                    modifier = Modifier.weight(1f),
                    verticalArrangement = Arrangement.spacedBy(10.dp)
                ) {
                    OpenTicketsSection(tickets, onOpenTicket, result.withheld)
                    OpenWorkOrdersSection(wos, onOpenWorkOrder, result.withheld)
                }
            }
        } else {
            Column(
                modifier = Modifier.padding(horizontal = 16.dp),
                verticalArrangement = Arrangement.spacedBy(10.dp)
            ) {
                MatchedAssetsSection(
                    equipmentHits = equipmentHits,
                    partHits = partHits,
                    toolingHits = toolingHits,
                    empty = hits.isEmpty(),
                    onOpenEquipment = onOpenEquipment,
                    onOpenPart = onOpenPart,
                    onOpenTooling = onOpenTooling,
                    withheld = result.withheld
                )
                OpenTicketsSection(tickets, onOpenTicket, result.withheld)
                OpenWorkOrdersSection(wos, onOpenWorkOrder, result.withheld)
            }
        }
        Spacer(modifier = Modifier.height(12.dp))
      }

        // Footer actions
        WccStickyActionBar {
            GlassButton(ModuleText.s(R.string.ui_scan_again), Modifier.weight(1f).height(52.dp), onScanAgain)
            WccPrimaryButton(label = ModuleText.s(R.string.ui_scan_done), onClick = onDismiss, modifier = Modifier.weight(1f), height = 52.dp)
        }
    }
}

@Composable
private fun MatchedAssetsSection(
    equipmentHits: List<EquipmentDto>,
    partHits: List<InventoryPartDto>,
    toolingHits: List<ToolingDto>,
    empty: Boolean,
    onOpenEquipment: (EquipmentDto) -> Unit,
    onOpenPart: (InventoryPartDto) -> Unit,
    onOpenTooling: (ToolingDto) -> Unit,
    withheld: List<String>? = null,
) {
    // CA-31: kinds this person may not see come back empty - say so, never "nothing matched"
    val hidden = ScanWithheld.assetNotes(withheld)
    SectionCard(
        title = ModuleText.s(R.string.ui_scan_sec_matched),
        icon = Icons.Rounded.Settings,
        accent = MaterialTheme.colorScheme.primary
    ) {
        hidden.forEach { EmptyLine(it) }
        when {
            empty && hidden.isNotEmpty() -> EmptyLine(ModuleText.s(R.string.ui_scan_no_equipment))
            empty -> EmptyLine(ModuleText.s(R.string.ui_scan_no_match))
            else -> {
                equipmentHits.forEach { eq ->
                    AssetRow(
                        icon = Icons.Rounded.Settings,
                        title = eq.equip_name,
                        subtitle = listOfNotNull(
                            eq.asset_uuid,
                            eq.criticality?.let { ModuleText.s(R.string.ui_card_pill_crit, it).uppercase() },
                            listOfNotNull(eq.plant_name, eq.line_name).joinToString(" · ").ifBlank { null }
                        ).joinToString(" · "),
                        badge = ModuleText.s(R.string.ui_scan_badge_eq),
                        onClick = { onOpenEquipment(eq) }
                    )
                }
                partHits.forEach { p ->
                    AssetRow(
                        icon = Icons.Rounded.Inventory2,
                        title = p.part_name,
                        subtitle = ModuleText.s(R.string.ui_scan_part_stock, p.internal_code, p.stock_level),
                        badge = ModuleText.s(R.string.ui_scan_badge_part),
                        onClick = { onOpenPart(p) }
                    )
                }
                toolingHits.forEach { t ->
                    AssetRow(
                        icon = Icons.Rounded.Build,
                        title = t.tooling_name?.takeIf { it.isNotBlank() } ?: t.tooling_code ?: ModuleText.s(R.string.ui_search_tooling),
                        // CA-73: the tool's status and place, not just "Tooling registry"
                        subtitle = listOfNotNull(
                            t.status?.takeIf { it.isNotBlank() }?.let(StatusWords::toolingWord),
                            t.location?.takeIf { it.isNotBlank() },
                        ).joinToString(" · ").ifBlank { ModuleText.s(R.string.ui_scan_tooling_registry) },
                        badge = ModuleText.s(R.string.ui_scan_badge_tool),
                        onClick = { onOpenTooling(t) }
                    )
                }
            }
        }
    }
}

@Composable
private fun OpenTicketsSection(
    tickets: List<TicketDto>,
    onOpenTicket: (TicketDto) -> Unit,
    withheld: List<String>? = null,
) {
    val hidden = ScanWithheld.tickets(withheld)     // CA-31
    SectionCard(
        title = ModuleText.s(R.string.ui_scan_sec_tickets),
        icon = Icons.Rounded.ConfirmationNumber,
        accent = WccStatus.Red,
        count = if (hidden) null else tickets.size
    ) {
        if (tickets.isEmpty()) {
            EmptyLine(if (hidden) ScanWithheld.notPermitted() else ModuleText.s(R.string.ui_scan_no_tickets))
        } else {
            tickets.forEach { t ->
                WorkRow(
                    id = t.ticket_id,
                    title = t.fault_desc ?: ModuleText.s(R.string.ui_search_no_description),
                    meta = listOfNotNull(
                        t.status?.let(StatusWords::ticketBadge),
                        t.priority?.let { ModuleText.s(R.string.ui_scan_priority, StatusWords.priorityBadge(it)) },
                        com.example.wcc_companion_app.ui.tickets.TicketPic.shown(t)?.let { ModuleText.s(R.string.ui_tkt_pic_name, it) }
                    ).joinToString(" · "),
                    statusColor = ticketStatusColor(t.status),
                    onClick = { onOpenTicket(t) }
                )
            }
        }
    }
}

@Composable
private fun OpenWorkOrdersSection(
    wos: List<WorkOrderDto>,
    onOpenWorkOrder: (WorkOrderDto) -> Unit,
    withheld: List<String>? = null,
) {
    val hidden = ScanWithheld.workOrders(withheld)  // CA-31
    SectionCard(
        title = ModuleText.s(R.string.ui_scan_sec_wos),
        icon = Icons.Rounded.Build,
        accent = WccStatus.Amber,
        count = if (hidden) null else wos.size
    ) {
        if (wos.isEmpty()) {
            EmptyLine(if (hidden) ScanWithheld.notPermitted() else ModuleText.s(R.string.ui_scan_no_wos))
        } else {
            wos.sortedBy { it.scheduled_date.orEmpty() }.forEach { wo ->   // CA-109: soonest first, later days last
                WorkRow(
                    id = "WO-${wo.wo_id}",
                    title = wo.title.ifBlank { ModuleText.s(R.string.ui_card_work_order) },
                    meta = listOfNotNull(
                        wo.status?.let(StatusWords::orderWord),
                        wo.scheduled_date?.let { ModuleText.s(R.string.ui_scan_due, it) },
                        wo.equip_name?.let(ModuleText::data)
                    ).joinToString(" · "),
                    statusColor = WccStatus.Amber,
                    onClick = { onOpenWorkOrder(wo) }
                )
            }
        }
    }
}

@Composable
private fun SectionCard(
    title: String,
    icon: ImageVector,
    accent: Color,
    count: Int? = null,
    content: @Composable ColumnScope.() -> Unit
) {
    val glass = LocalWccGlass.current
    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(20.dp), hairline = true)
            .padding(14.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            val tone = toneText(accent, glass.isDark)
            Icon(icon, contentDescription = null, tint = tone, modifier = Modifier.size(18.dp))
            Spacer(modifier = Modifier.width(8.dp))
            WccEyebrow(title, color = tone, modifier = Modifier.weight(1f))
            count?.let { WccPill("$it", accent, dot = false) }
        }
        Spacer(modifier = Modifier.height(10.dp))
        content()
    }
}

@Composable
private fun AssetRow(
    icon: ImageVector,
    title: String,
    subtitle: String,
    badge: String,
    onClick: (() -> Unit)?
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 48.dp)
            .then(
                if (onClick != null) Modifier.clickable(
                    indication = null,
                    interactionSource = remember { MutableInteractionSource() },
                    onClick = onClick
                ) else Modifier
            )
            .padding(vertical = 6.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        WccIconTile(icon, MaterialTheme.colorScheme.primary, size = 40.dp, glyph = 22.dp)
        Spacer(modifier = Modifier.width(10.dp))
        Column(modifier = Modifier.weight(1f).padding(end = 8.dp)) {
            Text(title, style = type.value, color = glass.text, maxLines = 2, overflow = TextOverflow.Ellipsis)
            if (subtitle.isNotBlank()) {
                Text(subtitle, style = type.small, color = glass.text2, maxLines = 2, overflow = TextOverflow.Ellipsis)
            }
        }
        WccPill(badge, MaterialTheme.colorScheme.primary, dot = false)
    }
}

@Composable
private fun WorkRow(
    id: String,
    title: String,
    meta: String,
    statusColor: Color,
    onClick: () -> Unit
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val i = remember { MutableInteractionSource() }
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .pressScale(i)
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .clickable(i, indication = null, onClick = onClick)
            .padding(12.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            // an id stays left-to-right, so it can't fill the row: in Arabic it ran into "Open"
            Text(id, style = type.mono, color = toneText(statusColor, glass.isDark))
            Spacer(Modifier.weight(1f))
            Text(ModuleText.s(R.string.ui_scan_open_row), style = type.chip, color = toneText(MaterialTheme.colorScheme.primary, glass.isDark))
        }
        Text(
            title,
            style = type.value,
            color = glass.text,
            maxLines = 2,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.padding(top = 4.dp)
        )
        if (meta.isNotBlank()) {
            Text(
                meta,
                style = type.small,
                color = glass.text2,
                modifier = Modifier.padding(top = 2.dp)
            )
        }
    }
    Spacer(modifier = Modifier.height(6.dp))
}

@Composable
private fun EmptyLine(text: String) {
    Text(text, style = LocalWccType.current.small, color = LocalWccGlass.current.text2)
}

private fun ticketStatusColor(status: String?): Color = when (status?.uppercase()) {
    "ESCALATED" -> WccStatus.Red
    "OPEN" -> WccStatus.Sky
    "PENDING" -> WccStatus.Amber
    "HOLD" -> WccStatus.Grey
    else -> WccStatus.Sky
}

/** CA-40: a scanned ticket takes the "not in the list" flag from the phone's copy when the lookup leaves it out. */
internal fun withPicFlags(tickets: List<TicketDto>, picUnlisted: (String) -> Boolean): List<TicketDto> =
    tickets.map { t -> if (!t.picUnlisted && picUnlisted(t.ticket_id)) t.copy(pic_unlisted = 1) else t }

internal fun hitToEquipment(kind: String?, data: Map<String, Any?>?): EquipmentDto? {
    if (kind != "equipment" || data == null) return null
    val id = (data["equip_id"] as? Number)?.toInt() ?: return null
    return EquipmentDto(
        equip_id = id,
        asset_uuid = data["asset_uuid"]?.toString(),
        equip_name = data["equip_name"]?.toString() ?: ModuleText.s(R.string.ui_tkt_equipment),
        category = data["category"]?.toString(),
        criticality = data["criticality"]?.toString(),
        equipment_type = data["equipment_type"]?.toString(),
        oem_brand = data["oem_brand"]?.toString(),
        oem_model = data["oem_model"]?.toString(),
        oem_serial = data["oem_serial"]?.toString(),
        plant_name = data["plant_name"]?.toString(),
        line_name = data["line_name"]?.toString(),
        station_name = data["station_name"]?.toString(),
        // CA-39: when the answer says so (a number or "0" / "1")
        is_placeholder = (data["is_placeholder"] as? Number)?.toInt() ?: data["is_placeholder"]?.toString()?.toDoubleOrNull()?.toInt(),
    )
}

/** CA-73: a scan hit of kind "tooling" (api/companion/scan_lookup.php: the tool's whole row) as the rail's tool. */
internal fun hitToTooling(kind: String?, data: Map<String, Any?>?): ToolingDto? {
    if (kind != "tooling" || data == null) return null
    fun num(k: String): Int? = (data[k] as? Number)?.toInt() ?: data[k]?.toString()?.trim()?.toDoubleOrNull()?.toInt()
    fun str(k: String): String? = data[k]?.toString()?.trim()?.takeIf { it.isNotEmpty() }
    val id = num("tooling_id") ?: return null
    return ToolingDto(
        tooling_id = id,
        tooling_name = str("tooling_name"),
        tooling_code = str("tooling_code"),
        barcode = str("barcode"),
        asset_tag = str("asset_tag"),
        category = str("category"),
        status = str("status"),
        location = str("location"),
        linked_equip_id = num("linked_equip_id")?.takeIf { it > 0 },
    )
}

internal fun hitToPart(kind: String?, data: Map<String, Any?>?): InventoryPartDto? {
    if (kind != "part" || data == null) return null
    val id = (data["part_id"] as? Number)?.toInt() ?: return null
    return InventoryPartDto(
        part_id = id,
        part_name = data["part_name"]?.toString() ?: ModuleText.s(R.string.ui_scan_part),
        internal_code = data["internal_code"]?.toString() ?: "",
        stock_level = (data["stock_level"] as? Number)?.toInt() ?: 0
    )
}
