package com.example.wcc_companion_app.ui.toolings

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText

/**
 * CA-08: what the app says when no toolings come back. The server tells the two cases apart
 * (api/companion/toolings.php `meta.table_exists`); an empty list alone never means "not set up".
 * A server too old to send `meta` (null) is treated as "registry exists".
 * CA-17: the texts are getters, read in the app's current language on each use.
 */
object ToolingsEmptyState {
    val NOT_SET_UP: String get() = ModuleText.s(R.string.ui_tool_empty_not_set_up)
    val NONE_REGISTERED: String get() = ModuleText.s(R.string.ui_tool_empty_none_registered)

    /** True only when the server said so: `meta.table_exists == false`. */
    fun registryMissing(tableExists: Boolean?): Boolean = tableExists == false

    /** Search & Scan: a note only when nothing matched AND the registry is missing; otherwise no note. */
    fun searchNote(tableExists: Boolean?, matches: Int): String? =
        if (matches == 0 && registryMissing(tableExists)) NOT_SET_UP else null

    /** The Toolings rail's empty card. */
    fun railText(registryMissing: Boolean): String = if (registryMissing) NOT_SET_UP else NONE_REGISTERED

    /** The empty card's badge. */
    fun railBadge(registryMissing: Boolean): String =
        if (registryMissing) ModuleText.s(R.string.ui_tool_empty_badge_not_set_up) else ModuleText.s(R.string.ui_tool_empty_badge_empty)
}
