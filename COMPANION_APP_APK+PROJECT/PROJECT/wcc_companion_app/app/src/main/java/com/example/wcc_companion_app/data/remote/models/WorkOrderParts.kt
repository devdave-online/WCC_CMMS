package com.example.wcc_companion_app.data.remote.models

import com.google.gson.JsonElement
import com.google.gson.JsonParser
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText

/** One part of an order; [taken] (web section 16): how many left the shelf, only when fewer than [qty]. */
data class PartLine(val id: Int, val qty: Int, val taken: Int? = null)

/**
 * Parse WO `parts_list` JSON from the server.
 * Accepts either `[1,2]` or `[{"part_id":1,"qty":2}]`.
 */
fun parsePartLines(raw: String?): List<PartLine> {
    if (raw.isNullOrBlank()) return emptyList()
    val list = runCatching { JsonParser.parseString(raw) }.getOrNull()?.takeIf { it.isJsonArray }?.asJsonArray ?: return emptyList()
    fun JsonElement?.int(): Int? = this?.takeIf { it.isJsonPrimitive }?.asString?.trim()?.toDoubleOrNull()?.toInt()
    return list.mapNotNull { el ->
        if (el.isJsonObject) {
            val o = el.asJsonObject
            val id = o.get("part_id").int() ?: o.get("id").int() ?: 0
            val qty = o.get("qty").int() ?: 1
            if (id > 0) PartLine(id, qty, o.get("taken").int()?.takeIf { it in 0 until qty }) else null
        } else el.int()?.let { PartLine(it, 1) }
    }
}

fun parsePartsList(raw: String?): List<Pair<Int, Int>> = parsePartLines(raw).map { it.id to it.qty }

/**
 * Human-readable parts line for detail modals.
 * Resolves names from inventory catalog when available.
 * Example: "Air Filter Panel G4 ×4 · Bearing 6205 ×2"
 */
fun formatPartsList(
    raw: String?,
    catalog: List<InventoryPartDto> = emptyList()
): String {
    val items = parsePartLines(raw)
    if (items.isEmpty()) {
        // Avoid dumping raw JSON if parse failed but string looks like JSON
        val trimmed = raw?.trim().orEmpty()
        if (trimmed.isEmpty()) return "—"
        if (trimmed.startsWith("[") || trimmed.startsWith("{")) return "—"
        return trimmed
    }
    return items.joinToString(" · ") { (id, qty, taken) ->
        val inv = catalog.find { it.part_id == id }
        val label = when {
            inv == null -> ModuleText.s(R.string.ui_wo_part_n, id)
            inv.internal_code.isNotBlank() -> "${inv.part_name} (${inv.internal_code})"
            else -> inv.part_name
        }
        val line = if (qty != 1) "$label ×$qty" else label
        if (taken != null) "$line (${ModuleText.s(R.string.ui_wo_part_taken, taken)})" else line   // CA-106
    }
}

/**
 * Ticket-action `parts_used` may be human text ("Filter x2; Seal x1") from the app/web,
 * or legacy JSON like parts_list. Never show raw JSON brackets in UI.
 */
fun formatPartsUsedField(
    raw: String?,
    catalog: List<InventoryPartDto> = emptyList()
): String {
    val trimmed = raw?.trim().orEmpty()
    if (trimmed.isEmpty() || trimmed.equals("None", ignoreCase = true)) return "—"
    if (trimmed.startsWith("[") || trimmed.startsWith("{")) {
        return formatPartsList(trimmed, catalog)
    }
    return trimmed
}
