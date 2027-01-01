package com.example.wcc_companion_app.ui.theme

import androidx.compose.ui.graphics.Color

/**
 * CA-27 (David: "inconsistencies between cmms style and other modules styles, fix please"): one status
 * palette for every module. The same meaning gets the same colour everywhere: a PPCL FAIL is the red
 * of an escalated ticket, an open WorkBlock the blue of an open ticket, a held certificate the green
 * of a closed one. These are the CMMS hues (TicketStatus*, priority, criticality), and the ones
 * [toneText] darkens for light mode.
 */
object WccStatus {
    val Red = Color(0xFFEF4444)
    val Orange = Color(0xFFEA580C)
    val Amber = Color(0xFFF59E0B)
    val Green = Color(0xFF22C55E)
    val Sky = Color(0xFF0EA5E9)
    val Blue = Color(0xFF3B82F6)
    val Grey = Color(0xFF6B7280)
    val Violet = Color(0xFF8B5CF6)

    // checked in this order: "NOT RUNNING" is off before it is running, "OUT OF LIMITS" bad before anything
    private val OFF = listOf("NOT RUNNING", "NOT STARTED", "VOIDED", "VOID", "CANCELLED", "CANCELED", "IDLE", "STOPPED", "INACTIVE", "OFF")
    private val BAD = listOf("OUT OF LIMITS", "OUT OF LIMIT", "OOS", "FAIL", "FAILED", "EXPIRED", "ISSUE", "DOWNTIME", "ESCALATED",
        "CRITICAL", "OVERDUE", "MISSED", "REJECTED", "ERROR", "BLOCKED", "SCRAP")
    private val WARN = listOf("MISMATCH", "EXPIRING", "PENDING", "ON HOLD", "HOLD", "BEHIND", "WARNING", "WARN", "DUE", "REVIEW", "CHANGEOVER")
    private val GOOD = listOf("PASS", "PASSED", "OK", "CLOSED", "COMPLETED", "DONE", "VALID", "HELD", "APPROVED", "CERTIFIED",
        "ON TRACK", "AHEAD")
    private val LIVE = listOf("IN PROGRESS", "OPEN", "RUNNING", "NOW", "SCHEDULED", "ACTIVE", "YOUR LINE", "LIVE", "STARTED")

    private fun has(w: String, k: String): Boolean =
        w == k || w.startsWith("$k ") || w.endsWith(" $k") || w.contains(" $k ")

    /**
     * The hue for a status word from any module ("FAIL", "OPEN", "NOW · 2 h left", "IN_PROGRESS"),
     * or null when the word carries no status (a tier, a percentage): then the card keeps its module colour.
     */
    fun forWord(word: String?): Color? {
        val w = word?.trim()?.uppercase()?.replace('_', ' ')?.replace(Regex("[·,:/()]"), " ")
            ?.replace(Regex("\\s+"), " ")?.trim() ?: return null
        if (w.isEmpty()) return null
        return when {
            OFF.any { has(w, it) } -> Grey
            BAD.any { has(w, it) } -> Red
            WARN.any { has(w, it) } -> Amber
            GOOD.any { has(w, it) } -> Green
            LIVE.any { has(w, it) } -> Sky
            else -> null
        }
    }
}
