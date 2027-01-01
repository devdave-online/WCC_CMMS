package com.example.wcc_companion_app.ui.toolings

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.compose.runtime.Composable
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccDetailModal
import com.example.wcc_companion_app.ui.modules.StatusWords

/**
 * Tooling detail — same modal language as Equipment (content-sized, no empty void).
 * Dismiss: Back / tap scrim.
 */
@Composable
fun ToolingDetailScreen(
    tooling: ToolingDto,
    onClose: () -> Unit,
    /** CA-73: the name of the tool's machine (tooling.linked_equip_id) from the phone's machine list, when known */
    machineName: String? = null,
) {
    val name = tooling.tooling_name?.takeIf { it.isNotBlank() } ?: ModuleText.s(R.string.ui_tool_card_untitled)
    val code = listOfNotNull(tooling.tooling_code, tooling.barcode, tooling.asset_tag)
        .firstOrNull { !it.isNullOrBlank() } ?: "—"

    WccDetailModal(onDismiss = onClose) {
        WccDetailHeader(
            eyebrow = ModuleText.s(R.string.ui_tool_eyebrow),
            title = name
        )
        WccDetailInfoRow(ModuleText.s(R.string.ui_part_code), code)
        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_id), tooling.tooling_id?.toString() ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_card_barcode), tooling.barcode?.takeIf { it.isNotBlank() } ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_card_asset_tag), tooling.asset_tag?.takeIf { it.isNotBlank() } ?: "—")
        WccDetailInfoRow(ModuleText.s(R.string.ui_card_category), tooling.category?.takeIf { it.isNotBlank() } ?: "—")
        // CA-73: the machine this tool belongs to (web toolings.linked_equip_id), by the phone's own machine list
        tooling.linked_equip_id?.let { id ->
            WccDetailInfoRow(ModuleText.s(R.string.ui_card_machine), machineName?.takeIf { it.isNotBlank() } ?: "#$id")
        }
        WccDetailInfoRow(ModuleText.s(R.string.ui_tool_status), tooling.status?.takeIf { it.isNotBlank() }?.let(StatusWords::toolingWord) ?: "—")
        WccDetailInfoRow(
            ModuleText.s(R.string.ui_tool_card_location),
            tooling.location?.takeIf { it.isNotBlank() } ?: "—",
            showDivider = false
        )
    }
}
