package com.example.wcc_companion_app.data.sync

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-43 (web X-09 steps 5-10): a queued take-over, hold, close-out or work-order start / complete that reaches the
 * server after the record was closed / voided / completed / cancelled / missed, or after a newer entry, is answered
 * 200 success with an after_state: kept with the record, nothing changed. The phone must not treat it as done
 * (it would show the closed ticket PENDING) nor as refused (nothing is wrong with it).
 */
class LateArrivalRulesTest {

    private fun ok(type: String, after: String?, now: String? = null) =
        OutboxRules.classify(type, 200, bodySuccess = true, serverMessage = "Kept with the ticket", afterState = after, statusNow = now)

    @Test fun aLateStateChangeIsKeptNotSentNorRefused() {
        val o = ok("TAKEOVER", "closed", "CLOSED")
        assertEquals(OutboxRules.Verdict.KEPT, o.verdict)
        assertEquals("closed", o.afterState); assertEquals("CLOSED", o.statusNow)
        listOf("RESUME", "TAKEOVER_HOLD", "HOLD", "CLOSEOUT", "WO_START", "WO_COMPLETE").forEach {
            assertEquals(it, OutboxRules.Verdict.KEPT, ok(it, "superseded").verdict)
        }
    }

    @Test fun onALiveRecordTheAnswerIsAPlainSuccess() {
        assertEquals("after_state null = the action happened", OutboxRules.Verdict.SENT, ok("TAKEOVER", null, "PENDING").verdict)
        assertEquals(OutboxRules.Verdict.SENT, ok("HOLD", "  ").verdict)
        assertEquals("a comment after close-out is added (marked) - it is not 'kept instead'",
            OutboxRules.Verdict.SENT, ok("COMMENT", "closed").verdict)
        assertEquals("a refusal stays a refusal", OutboxRules.Verdict.REFUSED,
            OutboxRules.classify("WO_START", 409, false, "closed", reason = "closed", afterState = "completed").verdict)
    }

    @Test fun aSecondSignOffAddedToAClosedTicketIsToldApart() {
        assertEquals(OutboxRules.ALSO_SIGNED, OutboxRules.lateState(mapOf("already_closed" to "true", "also_signed" to "true", "after_state" to "closed")))
        assertEquals("not added: only kept", "closed", OutboxRules.lateState(mapOf("also_signed" to "false", "after_state" to "closed")))
        assertNull(OutboxRules.lateState(mapOf("status" to "success")))
        assertNull(OutboxRules.lateState(null))
    }

    @Test fun aClosedOrVoidedTicketLeavesThePhonesActiveList() {
        assertTrue(OutboxRules.ticketPast("closed", null))
        assertTrue(OutboxRules.ticketPast("voided", null))
        assertTrue(OutboxRules.ticketPast(OutboxRules.ALSO_SIGNED, null))
        assertTrue("the server's own status decides too", OutboxRules.ticketPast("superseded", "closed"))
        assertFalse("superseded on a live ticket: it stays, in the server's state", OutboxRules.ticketPast("superseded", "HOLD"))
        assertEquals(setOf("completed", "cancelled", "missed"), OutboxRules.ORDER_PAST)
    }
}
