package com.example.wcc_companion_app.data.sync

import androidx.annotation.StringRes
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.modules.StatusWords

/**
 * CA-51: what the queue saved, shown in the app's language. The senders (OutboxRules, WorkBlockOutcome, SyncCoordinator
 * ...) keep writing these English sentences into the phone's database, so an item queued before an update or a language
 * change reads right too: here a saved sentence is matched back to its text. Anything else is the server's own words and
 * is shown as it came.
 */
object QueueText {

    /** A sentence as its sender writes it, with at most one `%1$d` or `%1$s`; QueueTextTest keeps it equal to [id]'s English. */
    internal class Sentence(val english: String, @StringRes val id: Int) {
        val number = "%1\$d" in english
    }

    internal val SENTENCES = listOf(
        Sentence("The server is still handling this - sent again in a moment.", R.string.ui_q_still_handling),
        Sentence("The server did not accept this.", R.string.ui_q_not_accepted),
        Sentence("Signed out on the server - sent again after the next sign-in.", R.string.ui_q_signed_out),
        Sentence("The server would not take this from this sign-in (HTTP 403) - will try again.", R.string.ui_q_forbidden),
        Sentence("The session is locked on the server (HTTP 423) - will try again.", R.string.ui_q_locked),
        Sentence("The server was busy (HTTP %1\$d) - will try again.", R.string.ui_q_busy),
        Sentence("The server had a problem (HTTP %1\$d) - will try again.", R.string.ui_q_problem),
        Sentence("Someone changed this in the meantime (HTTP 409).", R.string.ui_q_conflict),
        Sentence("This no longer exists on the server (HTTP 410).", R.string.ui_q_gone),
        Sentence("The server could not accept these details (HTTP 422).", R.string.ui_q_unprocessable),
        Sentence("The server refused this (HTTP %1\$d).", R.string.ui_q_refused),
        Sentence("Unexpected answer from the server (HTTP %1\$d) - will try again.", R.string.ui_q_unexpected),
        Sentence("Your role cannot sign off tickets - a supervisor signs this one off.", R.string.ui_q_role_signoff),
        Sentence("Your role is not allowed to do this on the server.", R.string.ui_q_role_not_allowed),
        Sentence("This saved entry is damaged - kept on the phone, not sent.", R.string.ui_q_damaged_entry),
        Sentence("This saved checklist is damaged - kept on the phone, not sent.", R.string.ui_q_damaged_checklist),
        Sentence("This app version cannot send '%1\$s' - kept on the phone.", R.string.ui_q_cannot_send),
        Sentence("Network error", R.string.ui_q_network),
        Sentence("File missing", R.string.ui_q_file_missing),
        Sentence("Upload failed HTTP %1\$d", R.string.ui_q_upload_failed),
        Sentence("Upload error", R.string.ui_q_upload_error),
        Sentence("Not taken by the server: %1\$s - the block has no such hour any more.", R.string.ui_q_no_such_hour),
        Sentence("The block was closed on the server; checking by whom - will try again.", R.string.ui_q_block_closed_checking),
        Sentence("Not delivered - the block was closed by %1\$s.", R.string.ui_q_nd_closed_by),
        Sentence("Not delivered - the block was already closed.", R.string.ui_q_nd_closed),
        Sentence("Not delivered - the block was voided.", R.string.ui_q_nd_voided),
        Sentence("Not delivered - the block is no longer on the server.", R.string.ui_q_nd_gone),
        Sentence("Not delivered - a colleague opened this block, and your role may not change other people's blocks.", R.string.ui_q_nd_colleague),
        // after the other "Not delivered" ones: the rest of this one is the server's own words
        Sentence("Not delivered - %1\$s", R.string.ui_q_nd_other),
        Sentence("Another tech changed this WO to %1\$s while you were offline.", R.string.ui_q_wo_changed),
    )

    private val ARG = Regex("%1\\$[ds]")
    private val PLAIN = SENTENCES.filterNot { ARG.containsMatchIn(it.english) }.associateBy { it.english }
    private val SHAPED = SENTENCES.filter { ARG.containsMatchIn(it.english) }.map { shape(it) to it }

    private fun shape(s: Sentence): Regex {
        val (before, after) = s.english.split(ARG)
        val arg = if (s.number) "(\\d{1,9})" else "(.+)"
        return Regex(Regex.escape(before) + arg + Regex.escape(after), RegexOption.DOT_MATCHES_ALL)
    }

    /** [stored] in the app's language, when it is one of ours. */
    fun show(stored: String): String {
        PLAIN[stored]?.let { return ModuleText.s(it.id) }
        for ((shape, s) in SHAPED) {
            val arg = shape.matchEntire(stored)?.groupValues?.get(1) ?: continue
            return when {
                s.number -> ModuleText.s(s.id, arg.toInt())
                s.id == R.string.ui_q_wo_changed -> ModuleText.s(s.id, StatusWords.orderWord(arg))
                else -> ModuleText.s(s.id, arg)
            }
        }
        return stored
    }
}
