package com.example.wcc_companion_app.ui.rails

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleRailItem
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.workorders.WorkOrderDays
import java.time.LocalDate

/**
 * CA-27 "Title + live line" (David's pick): one line under each category title saying what is waiting
 * there, from the data the rails already hold. Pure, so it is unit-tested; nothing is fetched for it.
 * CA-17: the words are read in the app's current language on every call; the status codes stay English.
 */
internal object RailLive {
    private val LIVE = setOf("OPEN", "PENDING", "ESCALATED", "HOLD")

    /** "4 open · 1 escalated", "2 open", or "All clear". */
    fun tickets(statuses: List<String?>): String {
        val live = statuses.map { it?.uppercase() ?: "OPEN" }.filter { it in LIVE }
        val esc = live.count { it == "ESCALATED" }
        return when {
            live.isEmpty() -> ModuleText.s(R.string.ui_live_tickets_all_clear)
            esc > 0 -> ModuleText.s(R.string.ui_live_tickets_open_escalated, live.size, esc)
            else -> ModuleText.s(R.string.ui_live_tickets_open, live.size)
        }
    }

    /**
     * "1 overdue · 2 scheduled", "3 scheduled", or "No open work orders". [scheduled] = (status, scheduled date).
     * CA-109: orders planned for later days are counted on their own: "2 scheduled · 5 later", "None due today · 5 later".
     */
    fun workOrders(scheduled: List<Pair<String?, String?>>, today: LocalDate): String {
        // CA-55 / web X-13: a Missed order is closed and flagged on the server, no longer open work
        val open = scheduled.filter { (st, _) -> st.equals("Scheduled", true) || st.equals("In Progress", true) }
        if (open.isEmpty()) return ModuleText.s(R.string.ui_live_wo_none_open)
        val overdue = open.count { (st, d) -> WorkOrderDays.isOverdue(st, d, today) }
        val later = open.count { (st, d) -> WorkOrderDays.isLater(st, d, today) }
        val rest = open.size - overdue - later
        val due = when {
            overdue == 0 && rest == 0 -> ModuleText.s(R.string.ui_live_wo_none_due)
            overdue > 0 && rest > 0 -> ModuleText.s(R.string.ui_live_wo_overdue_scheduled, overdue, rest)
            overdue > 0 -> ModuleText.s(R.string.ui_live_wo_overdue, overdue)
            else -> ModuleText.s(R.string.ui_live_wo_scheduled, rest)
        }
        return if (later > 0) due + " · " + ModuleText.s(R.string.ui_live_wo_later, later) else due
    }

    fun machines(count: Int): String =
        if (count == 1) ModuleText.s(R.string.ui_live_machines_one) else ModuleText.s(R.string.ui_live_machines, count)

    /** Toolings: the count, or why there are none ([registryMissing] = the server said the table is missing). */
    fun toolings(count: Int, registryMissing: Boolean): String = when {
        count > 0 -> if (count == 1) ModuleText.s(R.string.ui_live_toolings_one) else ModuleText.s(R.string.ui_live_toolings, count)
        registryMissing -> ModuleText.s(R.string.ui_live_toolings_not_set_up)
        else -> ModuleText.s(R.string.ui_live_toolings_none)
    }

    /** "2 below minimum" or "All stocked". */
    fun parts(belowMinimum: Int, total: Int): String = when {
        total == 0 -> ModuleText.s(R.string.ui_live_parts_none)
        belowMinimum > 0 -> ModuleText.s(R.string.ui_live_parts_below_minimum, belowMinimum)
        else -> ModuleText.s(R.string.ui_live_parts_all_stocked)
    }

    /** History's line. A getter, not a const: it is read in the app's current language on each use. */
    val HISTORY: String get() = ModuleText.s(R.string.ui_live_history)

    /**
     * A module rail's line from its first card: a Stats card's first two figures ("Held 4 · Expiring 1"),
     * an Entry's title and badge ("Early shift · RUNNING"), a Notice's message ("Loading…").
     */
    fun module(items: List<ModuleRailItem>?): String? {
        val first = items?.firstOrNull() ?: return null
        return when (first) {
            is ModuleRailItem.Stats -> first.stats.take(2).joinToString(" · ") { (l, v) -> "$l $v" }.ifBlank { first.subtitle }
            is ModuleRailItem.Entry -> listOfNotNull(first.title, first.badge?.takeIf { it.isNotBlank() }).joinToString(" · ")
            is ModuleRailItem.Notice -> first.message.takeIf { it.length <= 40 } ?: first.title
        }
    }
}
