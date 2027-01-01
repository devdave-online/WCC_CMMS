package com.example.wcc_companion_app.ui.tickets

import java.time.Duration
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale

/**
 * CA-41 / web X-09: the marks an entry (a ticket comment) carries, exactly as the web shows them
 * (inc/client_actions.php wcc_entry_marks_html): "made …, synced …" only when the phone sent it more than
 * 5 minutes after it was made, and "after close-out" / "after void" / ... whenever it reached the ticket after
 * that - "synced after ..." when it came from a phone.
 */
object EntryMarks {

    enum class After { CLOSED, VOIDED, COMPLETED, CANCELLED }

    data class Marks(
        /** when made and when synced, "d MMM HH:mm" - null unless it reached the server more than 5 min late */
        val madeSynced: Pair<String, String>? = null,
        val after: After? = null,
        /** made on a phone: the after-mark reads "synced after ..." */
        val fromPhone: Boolean = false,
    )

    private val TS = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
    private val SHOWN = DateTimeFormatter.ofPattern("d MMM HH:mm", Locale.getDefault())

    fun of(madeAt: String?, syncedAt: String?, afterState: String?): Marks {
        val made = parse(madeAt)
        val phone = !madeAt.isNullOrBlank()
        val synced = parse(syncedAt)
        val late = made != null && synced != null && Duration.between(made, synced).seconds > 300
        val after = when (afterState?.trim()?.lowercase()) {
            "closed" -> After.CLOSED
            "voided" -> After.VOIDED
            "completed" -> After.COMPLETED
            "cancelled" -> After.CANCELLED
            else -> null
        }
        return Marks(if (late) made!!.format(SHOWN) to synced!!.format(SHOWN) else null, after, phone)
    }

    private fun parse(s: String?): LocalDateTime? =
        s?.trim()?.takeIf { it.isNotEmpty() }?.let { runCatching { LocalDateTime.parse(it.replace('T', ' ').take(19), TS) }.getOrNull() }
}
