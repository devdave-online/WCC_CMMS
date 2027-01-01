package com.example.wcc_companion_app.ui.inventory

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.Inventory2
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.InventoryPartDto
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText

/** The stock state in one or two words for the pill; the full sentence goes under the figure. */
internal fun StockState.short(): String = when (this) {
    StockState.HEALTHY -> ModuleText.s(R.string.ui_card_stock_in_stock)
    StockState.APPROACHING -> ModuleText.s(R.string.ui_card_stock_low)
    StockState.REORDER -> ModuleText.s(R.string.ui_card_stock_reorder)
    StockState.NO_VENDOR -> ModuleText.s(R.string.ui_card_stock_no_supplier)
    StockState.OUT -> ModuleText.s(R.string.ui_card_stock_out_of_stock)
    StockState.OBSOLETE -> ModuleText.s(R.string.ui_card_stock_obsolete)
}

/**
 * A part on the rail (CA-27 "Hero, refined"): the stock state, the part code and name, the stock figure
 * big against its minimum, then the unit, bin and OEM part. Action: Details.
 */
@Composable
fun InventoryMmmItem(
    part: InventoryPartDto,
    isFocused: Boolean,
    onOpen: (InventoryPartDto) -> Unit
) {
    val status = classifyStock(part)
    val actions = listOf(OrbiterAction(Icons.Rounded.Info, ModuleText.s(R.string.ui_card_act_details), { onOpen(part) }, status.color))

    val model = remember(part, status) {
        val min = part.minimum_threshold
        HeroModel(
            icon = Icons.Rounded.Inventory2,
            hue = status.color,
            id = part.internal_code.ifBlank { null },
            title = part.part_name,
            big = part.stock_level.toString() to
                (if (min != null) ModuleText.s(R.string.ui_card_of_minimum, min) else ModuleText.s(R.string.ui_card_on_hand)),
            pills = listOfNotNull(
                PillSpec(status.short(), status.color),
                part.part_condition?.takeIf { it.isNotBlank() }?.let { PillSpec(it, status.color, plain = true) },
            ),
            facts = listOfNotNull(
                ModuleText.s(R.string.ui_card_bin) to binLocation(part),
                part.uom?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_unit) to it },
                part.oem_part_number?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_oem_part) to it },
                part.maximum_stock?.takeIf { it > 0 }?.let { ModuleText.s(R.string.ui_card_maximum) to it.toString() },
                part.oem_name?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_card_oem) to it },
                ModuleText.s(R.string.ui_card_state) to status.label,
            ),
        )
    }

    RailItemScaffold(model, actions, isFocused)
}
