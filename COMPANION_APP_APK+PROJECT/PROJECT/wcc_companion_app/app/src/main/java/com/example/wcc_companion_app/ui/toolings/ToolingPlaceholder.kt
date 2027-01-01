package com.example.wcc_companion_app.ui.toolings

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Construction
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.graphics.Color
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords

/** [registryMissing]: the server said `meta.table_exists == false` (CA-08); otherwise the registry is just empty. */
data class ToolingPlaceholder(val id: String = "toolings-placeholder", val registryMissing: Boolean = false)

/** A tooling's status in its colour: in use (sky), available (green), repair (amber), retired (grey). */
internal fun toolingStatusColor(status: String?): Color {
    val s = status?.lowercase().orEmpty()
    return when {
        "repair" in s || "maint" in s || "service" in s -> Color(0xFFF59E0B)
        "use" in s || "loan" in s || "out" in s -> Color(0xFF0EA5E9)
        "retire" in s || "scrap" in s || "inactive" in s || "lost" in s -> Color(0xFF6B7280)
        else -> Color(0xFF22C55E)
    }
}

/**
 * A tooling on the rail, or the empty card while there are none (CA-27 "Hero, refined"; CA-08 wording).
 */
@Composable
fun ToolingMmmItem(
    isFocused: Boolean,
    tooling: ToolingDto? = null,
    onOpen: (ToolingDto) -> Unit = {},
    registryMissing: Boolean = false,
    /** CA-73 (David's grill, 10 Dec): the app's scanner from the tool card; a tool's barcode or tag opens its page */
    onScan: (() -> Unit)? = null,
) {
    if (tooling == null) {
        val hue = if (registryMissing) Color(0xFFF59E0B) else MaterialTheme.colorScheme.primary
        val model = remember(registryMissing, hue) {
            HeroModel(
                icon = Icons.Rounded.Construction,
                hue = hue,
                title = ModuleText.s(R.string.rail_toolings),   // the rail's own title
                body = ToolingsEmptyState.railText(registryMissing),
                pills = listOf(PillSpec(ToolingsEmptyState.railBadge(registryMissing), hue)),
            )
        }
        RailItemScaffold(model, emptyList(), isFocused)
        return
    }

    // the colour keys on the server's status (none = green, as "Active"), never on the translated fallback
    val serverStatus = tooling.status?.takeIf { it.isNotBlank() }
    val hue = toolingStatusColor(serverStatus)
    val status = serverStatus?.let(StatusWords::toolingWord) ?: ModuleText.s(R.string.ui_tool_card_status_active)
    val model = remember(tooling, hue) {
        val code = listOf(tooling.tooling_code, tooling.barcode, tooling.asset_tag).firstOrNull { !it.isNullOrBlank() }
        HeroModel(
            icon = Icons.Rounded.Construction,
            hue = hue,
            id = code ?: ModuleText.s(R.string.ui_tool_card_no_code),
            title = tooling.tooling_name ?: ModuleText.s(R.string.ui_tool_card_untitled),
            body = tooling.location?.takeIf { it.isNotBlank() },
            pills = listOfNotNull(
                PillSpec(status, hue),
                tooling.category?.takeIf { it.isNotBlank() }?.let { PillSpec(it, hue, plain = true) },
            ),
            facts = listOfNotNull(
                tooling.location?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_tool_card_location) to it },
                tooling.category?.takeIf { it.isNotBlank() }?.let { ModuleText.s(R.string.ui_tool_card_category) to it },
                tooling.barcode?.takeIf { it.isNotBlank() && it != code }?.let { ModuleText.s(R.string.ui_tool_card_barcode) to it },
                tooling.asset_tag?.takeIf { it.isNotBlank() && it != code }?.let { ModuleText.s(R.string.ui_tool_card_asset_tag) to it },
            ),
        )
    }
    val primary = MaterialTheme.colorScheme.primary
    val actions = listOfNotNull(
        OrbiterAction(Icons.Rounded.Info, ModuleText.s(R.string.ui_tool_card_details), { onOpen(tooling) }, hue),
        onScan?.let { OrbiterAction(Icons.Rounded.QrCodeScanner, ModuleText.s(R.string.ui_tool_card_scan), it, primary) },
    )
    RailItemScaffold(model, actions, isFocused)
}
