package com.example.wcc_companion_app.ui.equipment

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccDetailModal

@Composable
fun EquipmentDetailScreen(
    equipment: EquipmentDto,
    openTickets: List<TicketDto> = emptyList(),
    onClose: () -> Unit,
    onOpenTicket: (TicketDto) -> Unit = {},
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    val pulse by productionVm.pulse.collectAsState()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    LaunchedEffect(equipment.equip_id) {
        productionVm.refresh()
    }

    WccDetailModal(onDismiss = onClose) {
        WccDetailHeader(
            eyebrow = ModuleText.s(R.string.ui_eq_eyebrow),
            title = equipment.equip_name
        )

        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_card_asset_tag), equipment.asset_uuid ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_type), equipment.equipment_type ?: "—")
        // CA-39 / web DR-06: a placeholder holds a line slot until the real machine arrives
        if (equipment.isPlaceholder) {
            WccDetailInfoRow(
                com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_equip_not_registered),
                com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_equip_placeholder_detail),
            )
        }
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_category), equipment.category ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_filter_group_criticality), equipment.criticality ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_card_oem),
            listOfNotNull(equipment.oem_brand, equipment.oem_model)
                .joinToString(" ")
                .ifBlank { "—" }
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_serial), equipment.oem_serial ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_tool_card_location),
            listOfNotNull(equipment.plant_name, equipment.line_name, equipment.station_name)
                .joinToString(" / ")
                .ifBlank { "—" },
            showDivider = pulse?.available != true
        )

        pulse?.let { p ->
            if (p.available) {
                Spacer(modifier = Modifier.height(12.dp))
                ProductionPulseChip(
                    pulse = p,
                    assetLine = equipment.line_name
                )
            }
        }

        Spacer(modifier = Modifier.height(16.dp))
        WccEyebrow(ModuleText.s(R.string.ui_eq_open_tickets))
        Spacer(modifier = Modifier.height(8.dp))
        if (openTickets.isEmpty()) {
            Text(ModuleText.s(R.string.ui_eq_no_open_tickets), style = type.small, color = glass.text2)
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                openTickets.forEach { t ->
                    Column(
                        modifier = Modifier
                            .fillMaxWidth()
                            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
                            .clickable(
                                indication = null,
                                interactionSource = remember { MutableInteractionSource() }
                            ) { onOpenTicket(t) }
                            .padding(12.dp)
                    ) {
                        Text(t.ticket_id, style = type.mono, color = glass.text)
                        Text(t.fault_desc ?: "", style = type.small, maxLines = 2, color = glass.text2)
                    }
                }
            }
        }
    }
}
