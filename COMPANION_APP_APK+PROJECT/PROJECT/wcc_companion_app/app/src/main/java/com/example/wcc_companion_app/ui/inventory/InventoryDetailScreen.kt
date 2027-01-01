package com.example.wcc_companion_app.ui.inventory

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccDetailModal

@Composable
fun InventoryDetailScreen(
    part: InventoryPartDto,
    onClose: () -> Unit
) {
    val status = classifyStock(part)

    WccDetailModal(
        onDismiss = onClose,
        borderColor = status.color.copy(alpha = 0.4f)
    ) {
        WccDetailHeader(
            eyebrow = ModuleText.s(R.string.ui_part_detail),
            title = part.part_name
        )
        com.example.wcc_companion_app.ui.ppr.Notice(status.label, status.color)
        Spacer(modifier = Modifier.height(12.dp))

        WccDetailInfoRow(ModuleText.s(R.string.ui_part_code), part.internal_code.ifBlank { "—" })
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_part_stock),
            "${part.stock_level}${part.uom?.let { " $it" } ?: ""}"
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_part_minimum), part.minimum_threshold?.toString() ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_maximum), part.maximum_stock?.toString() ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_part_lifecycle), part.lifecycle_status ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_part_condition), part.part_condition ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_card_location), binLocation(part))
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_card_oem),
            listOfNotNull(part.oem_name, part.oem_part_number).joinToString(" · ").ifBlank { "—" }
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_hist_description), part.standardized_desc ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_part_unit_cost), part.cost_per_unit ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_part_auto_reorder),
            ModuleText.s(if (part.auto_reorder == 1) R.string.mod_rec_value_yes else R.string.mod_rec_value_no),
            showDivider = false
        )
    }
}
