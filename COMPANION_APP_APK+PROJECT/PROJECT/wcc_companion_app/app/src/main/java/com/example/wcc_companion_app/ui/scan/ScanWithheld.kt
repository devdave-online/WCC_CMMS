package com.example.wcc_companion_app.ui.scan

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText

/**
 * CA-31 / X-03: a scan answers only the kinds the person may see. api/companion/scan_lookup.php:39-40 lists
 * the others in `withheld` ("part", "tooling", "open_tickets", "open_work_orders") and sends them empty -
 * so an empty section is "not yours to see", not "none".
 */
object ScanWithheld {
    fun notPermitted(): String = ModuleText.s(R.string.ui_scan_not_permitted)

    fun parts(withheld: List<String>?) = withheld.orEmpty().contains("part")
    fun toolings(withheld: List<String>?) = withheld.orEmpty().contains("tooling")
    fun tickets(withheld: List<String>?) = withheld.orEmpty().contains("open_tickets")
    fun workOrders(withheld: List<String>?) = withheld.orEmpty().contains("open_work_orders")

    /** One line per hidden asset kind, for the matched-assets section. */
    fun assetNotes(withheld: List<String>?): List<String> = listOfNotNull(
        if (parts(withheld)) ModuleText.s(R.string.ui_scan_parts_not_permitted) else null,
        if (toolings(withheld)) ModuleText.s(R.string.ui_scan_toolings_not_permitted) else null,
    )
}
