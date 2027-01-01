package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.data.remote.models.TicketActionDto
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/**
 * CA-55 / web OP-95: a ticket's two clocks, as Active Tickets shows them. Its lifetime counts from when it was entered
 * (created_at); work started at the first real entry's start - a hold marker is not work and an entry without a usable
 * start and end counts nowhere (inc/kpi.php wcc_kpi_first_work_start) - or not at all yet.
 */
object TicketTimes {

    private val SQL = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

    fun parse(raw: String?): LocalDateTime? {
        val s = raw?.trim()?.replace('T', ' ')?.take(19)?.takeIf { it.length == 19 && !it.startsWith("0000-00-00") } ?: return null
        return runCatching { LocalDateTime.parse(s, SQL) }.getOrNull()
    }

    /** inc/kpi.php wcc_kpi_is_hold_marker: the entry a hold writes. */
    fun isHoldMarker(a: TicketActionDto): Boolean =
        a.root_cause?.trim().equals("On Hold", ignoreCase = true) ||
            a.action_taken?.contains("PLACED ON HOLD", ignoreCase = true) == true

    /** The first real work's start, or null while nobody has saved work. */
    fun firstWorkStart(actions: List<TicketActionDto>): LocalDateTime? = actions.asSequence()
        .filterNot(::isHoldMarker)
        .mapNotNull { a ->
            val start = parse(a.action_start) ?: return@mapNotNull null
            val end = parse(a.action_end) ?: return@mapNotNull null
            start.takeUnless { end.isBefore(start) }
        }
        .minOrNull()
}
