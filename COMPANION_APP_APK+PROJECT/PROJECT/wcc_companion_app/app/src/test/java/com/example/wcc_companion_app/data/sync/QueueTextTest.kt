package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.ppr.WorkBlockOutcome
import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.JsonObject
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-51: a sentence saved in English is shown in the app's language; the server's own words stay as they came. */
class QueueTextTest {

    init { EnglishModuleText.install() }

    private fun <T> translated(block: () -> T): T {
        ModuleText.install { id, args -> "text $id:${args.joinToString()}" }
        return try { block() } finally { EnglishModuleText.install() }
    }

    private fun filled(english: String) = english.replace("%1\$d", "503").replace("%1\$s", "Ana")

    @Test
    fun everySentenceReadsTheSameInEnglish() {
        for (s in QueueText.SENTENCES) {
            val text = filled(s.english)
            assertEquals(text, QueueText.show(text))
        }
    }

    @Test
    fun everySentenceComesFromItsOwnText() = translated {
        for (s in QueueText.SENTENCES) {
            val arg = when {
                "%1\$d" in s.english -> "503"
                "%1\$s" in s.english -> "Ana"
                else -> ""
            }
            assertEquals(s.english, "text ${s.id}:$arg", QueueText.show(filled(s.english)))
        }
    }

    @Test
    fun whatTheRulesWriteIsAllInTheTable() {
        val said = listOf(200, 401, 403, 423, 408, 425, 429, 500, 503, 409, 410, 422, 400, 404, 418)
            .map { OutboxRules.classify("HOLD", it, bodySuccess = false, serverMessage = null).message!! }
            .plus(OutboxRules.classify("HOLD", 409, bodySuccess = false, serverMessage = null, reason = OutboxRules.IN_PROGRESS).message!!)
            .plus(OutboxRules.notPermittedMessage("CLOSEOUT", 403, "Forbidden: insufficient permissions")!!)
            .plus(OutboxRules.notPermittedMessage("HOLD", 403, "Forbidden: insufficient permissions")!!)
            .plus(WorkBlockOutcome.afterClosed(WorkBlockOutcome.WB_HOURS, null, "u1").message!!)
            .plus(
                WorkBlockOutcome.afterClosed(
                    WorkBlockOutcome.WB_HOURS,
                    JsonObject().apply { addProperty("status", "closed"); addProperty("signedBy", "u2"); addProperty("signedByName", "Ana") },
                    "u1",
                ).message!!
            )
            .plus(WorkBlockOutcome.about(400, "This WorkBlock is voided")!!.message!!)
            .plus(WorkBlockOutcome.about(404, "WorkBlock not found")!!.message!!)
            .plus(WorkBlockOutcome.about(403, "Someone else opened this WorkBlock")!!.message!!)
            .plus(WorkBlockOutcome.about(403, "You are not on this line")!!.message!!)
        translated { said.forEach { assertTrue(it, QueueText.show(it).startsWith("text ")) } }
    }

    @Test
    fun theSentencesTheSendersWriteAreTheOnesInTheTable() {
        val data = File("src/main/java/com/example/wcc_companion_app/data")   // unit tests run in app/
        val source = listOf("sync/SyncCoordinator.kt", "ppr/WorkBlockPush.kt", "repository/WorkOrderCycleRepository.kt")
            .joinToString("\n") { File(data, it).readText(Charsets.UTF_8) }
        val written = listOf(
            R.string.ui_q_damaged_entry, R.string.ui_q_damaged_checklist, R.string.ui_q_cannot_send, R.string.ui_q_network,
            R.string.ui_q_file_missing, R.string.ui_q_upload_failed, R.string.ui_q_upload_error, R.string.ui_q_no_such_hour,
            R.string.ui_q_block_closed_checking, R.string.ui_q_wo_changed,
        )
        for (id in written) {
            val english = QueueText.SENTENCES.first { it.id == id }.english
            val literal = english.split(Regex("%1\\$[ds]")).joinToString("\\\$[^\"]*") { Regex.escape(it) }
            assertTrue(english, Regex("\"$literal\"").containsMatchIn(source))
        }
    }

    @Test
    fun theNumberAndTheNameCarryOver() = translated {
        assertEquals("text ${R.string.ui_q_problem}:500", QueueText.show("The server had a problem (HTTP 500) - will try again."))
        assertEquals("text ${R.string.ui_q_nd_closed_by}:Ana Maria", QueueText.show("Not delivered - the block was closed by Ana Maria."))
        assertEquals(
            "text ${R.string.ui_q_no_such_hour}:06:00–07:00, 07:00–08:00",
            QueueText.show("Not taken by the server: 06:00–07:00, 07:00–08:00 - the block has no such hour any more."),
        )
    }

    @Test
    fun theFixedNotDeliveredSentencesAreNotTakenForTheServersWords() = translated {
        assertEquals("text ${R.string.ui_q_nd_voided}:", QueueText.show("Not delivered - the block was voided."))
        assertEquals("text ${R.string.ui_q_nd_other}:You are not on this line", QueueText.show("Not delivered - You are not on this line"))
        assertEquals("text ${R.string.ui_q_nd_other}:line 1\nline 2", QueueText.show("Not delivered - line 1\nline 2"))
    }

    @Test
    fun theStatusInAChangedWorkOrderIsTranslatedToo() = translated {
        assertEquals(
            "text ${R.string.ui_q_wo_changed}:text ${R.string.ui_wo_st_in_progress}:",
            QueueText.show("Another tech changed this WO to In Progress while you were offline."),
        )
    }

    @Test
    fun theServersOwnWordsStayAsTheyCame() = translated {
        for (words in listOf(
            "Ticket is already taken over.",
            "Nu există acest tichet.",
            "",
            "Network error: timeout",
            "Upload failed HTTP abc",
            "The server was busy (HTTP 99999999999) - will try again.",
        )) {
            assertEquals(words, QueueText.show(words))
        }
    }
}
