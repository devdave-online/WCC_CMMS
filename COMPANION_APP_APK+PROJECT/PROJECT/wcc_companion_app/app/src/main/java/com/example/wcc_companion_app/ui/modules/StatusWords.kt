package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R

/**
 * CA-50: the words shown for the server's status and priority codes, in the app's language. The code stays the key
 * for colours and logic; only what is shown comes from here. Matching ignores case and `_`, the server's lists differ
 * ("In Progress", "in_progress"). A code the app does not know is shown as it always was.
 */
object StatusWords {

    private val TICKET_BADGE = mapOf(
        "OPEN" to R.string.ui_status_open,
        "HOLD" to R.string.ui_status_hold,
        "PENDING" to R.string.ui_status_pending,
        "ESCALATED" to R.string.ui_status_escalated,
        "CLOSED" to R.string.ui_status_closed,
        "VOIDED" to R.string.ui_status_voided,
    )

    private val TICKET_WORD = mapOf(
        "OPEN" to R.string.ui_status_word_open,
        "HOLD" to R.string.ui_status_word_hold,
        "PENDING" to R.string.ui_status_word_pending,
        "ESCALATED" to R.string.ui_status_word_escalated,
        "CLOSED" to R.string.ui_status_word_closed,
        "VOIDED" to R.string.ui_status_word_voided,
    )

    private val PRIORITY_BADGE = mapOf(
        "LOW" to R.string.ui_prio_badge_low,
        "NORMAL" to R.string.ui_prio_badge_normal,
        "HIGH" to R.string.ui_prio_badge_high,
        "CRITICAL" to R.string.ui_prio_badge_critical,
    )

    private val PRIORITY_WORD = mapOf(
        "LOW" to R.string.ui_prio_low,
        "NORMAL" to R.string.ui_prio_normal,
        "HIGH" to R.string.ui_prio_high,
        "CRITICAL" to R.string.ui_prio_critical,
    )

    private val ORDER_WORD = mapOf(
        "SCHEDULED" to R.string.ui_wo_st_scheduled,
        "IN PROGRESS" to R.string.ui_wo_st_in_progress,
        "COMPLETED" to R.string.ui_wo_st_completed,
        "CANCELLED" to R.string.ui_wo_st_cancelled,
        "MISSED" to R.string.ui_wo_st_missed,
    )

    private val ORDER_BADGE = mapOf(
        "SCHEDULED" to R.string.ui_wo_badge_scheduled,
        "IN PROGRESS" to R.string.ui_wo_badge_in_progress,
        "COMPLETED" to R.string.ui_wo_badge_completed,
        "CANCELLED" to R.string.ui_wo_badge_cancelled,
        "MISSED" to R.string.ui_wo_badge_missed,
    )

    private val TOOLING_WORD = mapOf(
        "AVAILABLE" to R.string.ui_tool_st_available,
        "IN USE" to R.string.ui_tool_st_in_use,
        "MAINTENANCE" to R.string.ui_tool_st_maintenance,
        "CALIBRATION DUE" to R.string.ui_tool_st_calibration_due,
        "RETIRED" to R.string.ui_tool_st_retired,
    )

    private fun shown(table: Map<String, Int>, code: String): String? =
        table[code.trim().uppercase().replace('_', ' ')]?.let { ModuleText.s(it) }

    /** "OPEN", on a pill or in a line of capitals. */
    fun ticketBadge(code: String): String = shown(TICKET_BADGE, code) ?: code.uppercase()

    /** "Open", in a sentence-case line. */
    fun ticketWord(code: String): String = shown(TICKET_WORD, code) ?: code.lowercase().replaceFirstChar(Char::uppercase)

    fun priorityBadge(code: String): String = shown(PRIORITY_BADGE, code) ?: code.uppercase()

    fun priorityWord(code: String): String = shown(PRIORITY_WORD, code) ?: code.replaceFirstChar(Char::uppercase)

    fun orderBadge(code: String): String = shown(ORDER_BADGE, code) ?: code.uppercase()

    fun orderWord(code: String): String = shown(ORDER_WORD, code) ?: code

    fun toolingWord(code: String): String = shown(TOOLING_WORD, code) ?: code
}
