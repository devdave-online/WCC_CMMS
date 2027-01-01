package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-50: the server's codes keep their English on English screens, and every known one goes through the texts. */
class StatusWordsTest {

    init { EnglishModuleText.install() }

    private val ticketBadges = mapOf(
        "OPEN" to R.string.ui_status_open, "HOLD" to R.string.ui_status_hold, "PENDING" to R.string.ui_status_pending,
        "ESCALATED" to R.string.ui_status_escalated, "CLOSED" to R.string.ui_status_closed, "VOIDED" to R.string.ui_status_voided,
    )
    private val ticketWords = mapOf(
        "OPEN" to R.string.ui_status_word_open, "HOLD" to R.string.ui_status_word_hold, "PENDING" to R.string.ui_status_word_pending,
        "ESCALATED" to R.string.ui_status_word_escalated, "CLOSED" to R.string.ui_status_word_closed, "VOIDED" to R.string.ui_status_word_voided,
    )
    private val priorityBadges = mapOf(
        "low" to R.string.ui_prio_badge_low, "normal" to R.string.ui_prio_badge_normal,
        "high" to R.string.ui_prio_badge_high, "critical" to R.string.ui_prio_badge_critical,
    )
    private val priorityWords = mapOf(
        "low" to R.string.ui_prio_low, "normal" to R.string.ui_prio_normal,
        "high" to R.string.ui_prio_high, "critical" to R.string.ui_prio_critical,
    )
    private val orderWords = mapOf(
        "Scheduled" to R.string.ui_wo_st_scheduled, "In Progress" to R.string.ui_wo_st_in_progress, "Completed" to R.string.ui_wo_st_completed,
        "Cancelled" to R.string.ui_wo_st_cancelled, "Missed" to R.string.ui_wo_st_missed,
    )
    private val orderBadges = mapOf(
        "Scheduled" to R.string.ui_wo_badge_scheduled, "In Progress" to R.string.ui_wo_badge_in_progress, "Completed" to R.string.ui_wo_badge_completed,
        "Cancelled" to R.string.ui_wo_badge_cancelled, "Missed" to R.string.ui_wo_badge_missed,
    )
    private val toolingWords = mapOf(
        "Available" to R.string.ui_tool_st_available, "In Use" to R.string.ui_tool_st_in_use, "Maintenance" to R.string.ui_tool_st_maintenance,
        "Calibration Due" to R.string.ui_tool_st_calibration_due, "Retired" to R.string.ui_tool_st_retired,
    )

    @Test
    fun englishScreensSayWhatTheyAlwaysSaid() {
        ticketBadges.keys.forEach { assertEquals(it, StatusWords.ticketBadge(it)) }
        ticketWords.keys.forEach { assertEquals(it.lowercase().replaceFirstChar(Char::uppercase), StatusWords.ticketWord(it)) }
        priorityBadges.keys.forEach { assertEquals(it.uppercase(), StatusWords.priorityBadge(it)) }
        priorityWords.keys.forEach { assertEquals(it.replaceFirstChar(Char::uppercase), StatusWords.priorityWord(it)) }
        orderWords.keys.forEach { assertEquals(it, StatusWords.orderWord(it)) }
        orderBadges.keys.forEach { assertEquals(it.uppercase(), StatusWords.orderBadge(it)) }
        toolingWords.keys.forEach { assertEquals(it, StatusWords.toolingWord(it)) }
    }

    @Test
    fun theCaseOfTheCodeDoesNotMatter() {
        assertEquals("OPEN", StatusWords.ticketBadge("open"))
        assertEquals("Escalated", StatusWords.ticketWord("escalated"))
        assertEquals("HIGH", StatusWords.priorityBadge("High"))
        assertEquals("Critical", StatusWords.priorityWord("CRITICAL"))
        assertEquals("In Progress", StatusWords.orderWord("in_progress"))
        assertEquals("IN PROGRESS", StatusWords.orderBadge("IN PROGRESS"))
        assertEquals("Calibration Due", StatusWords.toolingWord("calibration_due"))
    }

    @Test
    fun aCodeTheAppDoesNotKnowIsShownAsItAlwaysWas() {
        assertEquals("REVIEW", StatusWords.ticketBadge("review"))
        assertEquals("Review", StatusWords.ticketWord("REVIEW"))
        assertEquals("URGENT", StatusWords.priorityBadge("urgent"))
        assertEquals("Urgent", StatusWords.priorityWord("urgent"))
        assertEquals("Paused", StatusWords.orderWord("Paused"))
        assertEquals("PAUSED", StatusWords.orderBadge("Paused"))
        assertEquals("Lost", StatusWords.toolingWord("Lost"))
        assertEquals("", StatusWords.ticketBadge(""))
        assertEquals("", StatusWords.orderWord(""))
    }

    @Test
    fun everyKnownCodeComesFromItsOwnText() {
        ModuleText.install { id, _ -> "text $id" }
        try {
            ticketBadges.forEach { (code, id) -> assertEquals("text $id", StatusWords.ticketBadge(code)) }
            ticketWords.forEach { (code, id) -> assertEquals("text $id", StatusWords.ticketWord(code)) }
            priorityBadges.forEach { (code, id) -> assertEquals("text $id", StatusWords.priorityBadge(code)) }
            priorityWords.forEach { (code, id) -> assertEquals("text $id", StatusWords.priorityWord(code)) }
            orderWords.forEach { (code, id) -> assertEquals("text $id", StatusWords.orderWord(code)) }
            orderBadges.forEach { (code, id) -> assertEquals("text $id", StatusWords.orderBadge(code)) }
            toolingWords.forEach { (code, id) -> assertEquals("text $id", StatusWords.toolingWord(code)) }
        } finally {
            EnglishModuleText.install()
        }
    }
}
