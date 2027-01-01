package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.data.sync.OutboxRules.Verdict
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-04 - David 2026-10-20: "make sure that data is never lost and is synced once online";
 * two people changing the same thing: keep both. These pin what each server answer does.
 */
class OutboxRulesTest {

    private fun v(type: String, code: Int, ok: Boolean, msg: String? = null) = OutboxRules.classify(type, code, ok, msg)

    @Test fun acceptedIsSent() {
        assertEquals(Verdict.SENT, v("TAKEOVER", 200, true).verdict)
        assertEquals(Verdict.SENT, v("COMMENT", 201, true).verdict)
    }

    @Test fun undecidedAnswersRetryAndKeepTheAction() {
        // server down / overloaded / signed out: never lose it, try again later
        for (code in listOf(500, 502, 503, 504, 408, 429, 401, 403)) {
            assertEquals("HTTP $code", Verdict.RETRY, v("HOLD", code, false).verdict)
        }
        assertEquals(Verdict.RETRY, v("HOLD", 599, false).verdict)
        assertEquals(Verdict.RETRY, v("HOLD", 302, false).verdict)   // anything unexpected: keep trying
    }

    @Test fun aRealRefusalIsKeptWithTheServersOwnReason() {
        val r = v("TAKEOVER", 409, false, "Another technician already took over this ticket.")
        assertEquals(Verdict.REFUSED, r.verdict)
        assertEquals("Another technician already took over this ticket.", r.message)
        for (code in listOf(400, 404, 409, 410, 422)) {
            assertEquals("HTTP $code", Verdict.REFUSED, v("HOLD", code, false).verdict)
        }
        // a 200 whose body says error is the server's own "no"
        assertEquals(Verdict.REFUSED, v("COMMENT", 200, false, "Comment too long").verdict)
    }

    @Test fun everyVerdictExceptSentCarriesAPlainMessage() {
        for (code in listOf(200, 400, 401, 403, 404, 409, 410, 422, 423, 429, 500, 302)) {
            val r = v("HOLD", code, false)
            assertTrue("HTTP $code has a message", !r.message.isNullOrBlank())
        }
        assertNull(v("HOLD", 200, true).message)
    }

    /** OP-65 (web, 2026-10-21): sign-off is Supervisor / Admin only - a technician's queued close-out gets 403. */
    @Test fun aMissingPermissionIsAFinalRefusalButASessionStateIsNot() {
        // api_guard.php and api/v1/bootstrap.php word it with and without the full stop
        for (m in listOf("Forbidden: insufficient permissions.", "Forbidden: insufficient permissions")) {
            val r = v("CLOSEOUT", 403, false, m)
            assertEquals(m, Verdict.REFUSED, r.verdict)
            assertEquals("Your role cannot sign off tickets - a supervisor signs this one off.", r.message)
        }
        assertEquals("Your role is not allowed to do this on the server.", v("HOLD", 403, false, "Forbidden: insufficient permissions.").message)
        // inc/session_gate.php: fixable on the web, then the same action goes through
        assertEquals(Verdict.RETRY, v("CLOSEOUT", 403, false, "Change your password before continuing.").verdict)
        assertEquals(Verdict.RETRY, v("CLOSEOUT", 403, false, "Answer the picture passcode before continuing.").verdict)
        assertEquals(Verdict.RETRY, v("CLOSEOUT", 423, false, "This workstation is locked. Unlock it with your password.").verdict)
        // the online path never queues - it only gets the floor wording, and only for this case
        assertNull(OutboxRules.notPermittedMessage("CLOSEOUT", 409, "Forbidden: insufficient permissions."))
        assertNull(OutboxRules.notPermittedMessage("CLOSEOUT", 403, "Change your password before continuing."))
    }

    @Test fun alreadyDoneIsSentNotRefused() {
        // idempotent: the record is already where the action wanted it
        assertEquals(Verdict.SENT, v("CLOSEOUT", 409, false, "Ticket is already closed").verdict)
        assertEquals(Verdict.SENT, v("WO_COMPLETE", 422, false, "Work order already completed").verdict)
        // ...but only for those actions: an "already" on a take-over is a real refusal
        assertEquals(Verdict.REFUSED, v("TAKEOVER", 409, false, "Ticket is already closed").verdict)
    }

    @Test fun aLaterActionWaitsOnlyWhileAnEarlierOneIsUndecided() {
        assertTrue(OutboxRules.mustWait("OT-7", setOf("OT-7")))
        assertFalse(OutboxRules.mustWait("OT-8", setOf("OT-7")))
        assertFalse(OutboxRules.mustWait("OT-7", emptySet()))
    }

    // ── QueueClock ──

    @Test fun serverOffsetComesFromTheDateHeader() {
        val phoneNow = 1_760_985_600_000L                            // 2025-10-20T18:40:00Z
        QueueClock.observeServerDate("Mon, 20 Oct 2025 18:42:00 GMT", phoneNow)
        assertEquals(120_000L, QueueClock.serverOffsetMs)          // the server is 2 minutes ahead
        assertEquals(phoneNow + 120_000L, QueueClock.serverNow(phoneNow))
        QueueClock.observeServerDate("not a date", phoneNow)       // garbage never overwrites a good offset
        assertEquals(120_000L, QueueClock.serverOffsetMs)
        assertEquals("2025-10-20T18:42:00Z", QueueClock.iso(phoneNow + 120_000L))
    }

    @Test fun theOwnerIsTheSignedInUsernameNormalised() {
        assertEquals("technician001", QueueClock.ownerOf("  Technician001 "))
        assertNull(QueueClock.ownerOf(null))
        assertNull(QueueClock.ownerOf("   "))
    }
}
