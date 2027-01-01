package com.example.wcc_companion_app.ui.equipment

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.EquipmentDto
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.ProductionPulseChip
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.rails.RailText

internal fun criticalityColor(c: String?): Color = when (c?.uppercase()) {
    "A" -> Color(0xFFEF4444)
    "B" -> Color(0xFFF59E0B)
    "C" -> Color(0xFF3B82F6)
    else -> Color(0xFF8B5CF6)
}

/**
 * A machine on the rail (CA-27 "Hero, refined"): criticality + category pills, the asset tag, the name,
 * where it stands, and its OEM / model / serial / type. The production pulse (MES) shows under the facts
 * when the plant reports one. Actions as before: details and scan.
 */
@Composable
fun EquipmentMmmItem(
    equipment: EquipmentDto,
    isFocused: Boolean,
    onOpen: (EquipmentDto) -> Unit,
    onScan: () -> Unit,
    productionVm: ProductionAwarenessViewModel = hiltViewModel(),
) {
    val accent = criticalityColor(equipment.criticality)
    val pulse by productionVm.pulse.collectAsState()
    LaunchedEffect(isFocused) {
        if (isFocused) productionVm.refresh()
    }

    val primary = MaterialTheme.colorScheme.primary
    val actions = listOf(
        OrbiterAction(Icons.Rounded.Info, ModuleText.s(R.string.ui_card_act_details), { onOpen(equipment) }, accent),
        OrbiterAction(Icons.Rounded.QrCodeScanner, ModuleText.s(R.string.ui_card_act_scan), onScan, primary),
    )

    val model = remember(equipment, accent) {
        val e = equipment
        HeroModel(
            icon = Icons.Rounded.Settings,
            hue = accent,
            id = e.asset_uuid ?: ModuleText.s(R.string.ui_card_no_asset_tag),
            title = e.equip_name,
            body = RailText.place(e.plant_name, e.line_name, e.station_name).ifBlank { null },
            pills = listOfNotNull(
                // CA-39: a placeholder is still a machine, just not fully registered
                if (e.isPlaceholder) PillSpec(ModuleText.s(R.string.ui_equip_not_registered), com.example.wcc_companion_app.ui.theme.WccStatus.Amber) else null,
                e.criticality?.let { PillSpec(ModuleText.s(R.string.ui_card_pill_crit, it), accent) },
                e.category?.takeIf { it.isNotBlank() }?.let { PillSpec(it, accent, plain = true) },
            ),
            facts = listOfNotNull(
                e.oem_brand?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_oem) to it },
                e.oem_model?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_model) to it },
                e.oem_serial?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_serial) to it },
                e.equipment_type?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_type) to it },
                e.station_name?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_station) to it },
                e.category?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_category) to it },
            ),
        )
    }

    RailItemScaffold(
        model = model,
        actions = actions,
        isFocused = isFocused,
        footer = pulse?.takeIf { it.available }?.let { p ->
            { ProductionPulseChip(pulse = p, compact = true, modifier = Modifier.fillMaxWidth().padding(top = 14.dp)) }
        },
    )
}
