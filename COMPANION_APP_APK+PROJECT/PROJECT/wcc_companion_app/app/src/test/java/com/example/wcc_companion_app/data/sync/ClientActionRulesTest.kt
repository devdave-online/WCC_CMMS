package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.data.remote.parseServerMessage
import com.example.wcc_companion_app.data.remote.parseServerReason
import com.example.wcc_companion_app.data.sync.OutboxRules.Verdict
import com.example.wcc_companion_app.ui.tickets.EntryMarks
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-41: the web's X-09 rules for offline comments and photos (inc/client_actions.php). The server takes the app's
 * action id once; its refusals carry a machine-readable reason the app decides on - never the text, which may change.
 * David locked it on the board 28 Oct 12:36.
 */
class ClientActionRulesTest {

    // the server's own answers (inc/client_actions.php:112-124)
    private val busy = """{"status":"error","reason":"in_progress","message":"This action is being processed - send it again in a moment."}"""
    private val notYours = """{"status":"error","reason":"other_account","message":"This action id belongs to another account; it is not taken for you."}"""

    @Test fun theReasonIsReadFromTheRefusal() {
        assertEquals("in_progress", parseServerReason(busy))
        assertEquals("other_account", parseServerReason(notYours))
        assertEquals("This action is being processed - send it again in a moment.", parseServerMessage(busy))
        assertNull("no reason", parseServerReason("""{"status":"error","message":"Comment text is required."}"""))
        assertNull("a hold reason is text, not a code", parseServerReason("""{"hold_reason":"Waiting for Parts","reason":"Waiting for Parts"}"""))
        assertNull(parseServerReason("<html>502</html>"))
    }

    @Test fun anActionStillBeingProcessedIsSentAgainNotRefused() {
        val o = OutboxRules.classify("COMMENT", 409, false, "This action is being processed - send it again in a moment.", reason = "in_progress")
        assertEquals(Verdict.RETRY, o.verdict)
        assertEquals(Verdict.RETRY, OutboxRules.classify("PHOTO", 409, false, null, reason = "in_progress").verdict)
    }

    @Test fun anotherAccountsIdAndAnyOther409StayRefused() {
        assertEquals(Verdict.REFUSED, OutboxRules.classify("COMMENT", 409, false, "This action id belongs to another account; it is not taken for you.", "other_account").verdict)
        assertEquals("the text alone decides nothing", Verdict.REFUSED,
            OutboxRules.classify("COMMENT", 409, false, "This action is being processed - send it again in a moment.", reason = null).verdict)
        assertEquals(Verdict.REFUSED, OutboxRules.classify("PHOTO", 422, false, "X-Client-Action-Id must be 8 to 64 letters", "bad_action_id").verdict)
    }

    @Test fun aPhotoFollowsTheSameRulesAsTheActions() {
        assertEquals(Verdict.SENT, OutboxRules.classify("PHOTO", 200, true, null).verdict)
        assertEquals("unknown ticket: refused for good", Verdict.REFUSED, OutboxRules.classify("PHOTO", 404, false, "Ticket not found").verdict)
        assertEquals("server down: tried again", Verdict.RETRY, OutboxRules.classify("PHOTO", 503, false, null).verdict)
    }

    // ── the marks under a comment (inc/client_actions.php wcc_entry_marks_html) ──

    @Test fun aPhoneCommentSyncedLateSaysWhenItWasMadeAndSynced() {
        val m = EntryMarks.of(madeAt = "2026-10-28 10:05:00", syncedAt = "2026-10-28 10:40:00", afterState = null)
        assertTrue(m.madeSynced != null)
        assertTrue(m.madeSynced!!.first.endsWith("10:05") && m.madeSynced!!.second.endsWith("10:40"))
        assertNull("5 minutes is not late", EntryMarks.of("2026-10-28 10:05:00", "2026-10-28 10:10:00", null).madeSynced)
        assertNull("made on the PC: no made / synced", EntryMarks.of(null, "2026-10-28 10:40:00", null).madeSynced)
    }

    @Test fun aCommentAfterCloseOutIsMarkedSoAndSaysSyncedWhenFromAPhone() {
        val phone = EntryMarks.of("2026-10-28 10:05:00", "2026-10-28 10:06:00", "closed")
        assertEquals(EntryMarks.After.CLOSED, phone.after); assertTrue(phone.fromPhone)
        val pc = EntryMarks.of(null, "2026-10-28 10:06:00", "voided")
        assertEquals(EntryMarks.After.VOIDED, pc.after); assertFalse(pc.fromPhone)
        assertNull(EntryMarks.of(null, null, null).after)
        assertNull("an unknown state is no mark", EntryMarks.of(null, null, "archived").after)
    }

    @Test fun theAuthorIsShownByNameNotByTheBadgeStamp() {
        val c = com.example.wcc_companion_app.data.remote.models.TicketCommentDto(user_name = "DEV-0201", user_display_name = "Technician 001")
        assertEquals("Technician 001", c.author)
        assertEquals("no account matches: the stamp as stored", "DEV-0201", c.copy(user_display_name = null).author)
        assertEquals("DEV-0201", c.copy(user_display_name = " ").author)
    }
}
