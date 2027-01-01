package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.data.repository.AccountRights
import com.example.wcc_companion_app.data.repository.TicketHoldRules
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-55: the web's new work-order rules (contract section 11) and a ticket voided on the PC (section 12, OP-99 G). */
class WorkOrderRulesCa55Test {

    @Test fun aQueuedCompletionTheServerRefusedIsARefusalItsOwnerSees() {
        val o = OutboxRules.classify("WO_COMPLETE", 200, bodySuccess = true, serverMessage = "Tick every task first.", afterState = "refused")
        assertEquals(OutboxRules.Verdict.REFUSED, o.verdict)
        assertEquals("the server's own words", "Tick every task first.", o.message)
        assertEquals(
            "The server did not accept this.",
            OutboxRules.classify("WO_COMPLETE", 200, bodySuccess = true, serverMessage = null, afterState = "refused").message,
        )
    }

    @Test fun aLateCompletionIsStillKept() {
        assertEquals(OutboxRules.Verdict.KEPT, OutboxRules.classify("WO_COMPLETE", 200, bodySuccess = true, serverMessage = null, afterState = "completed").verdict)
    }

    @Test fun aTicketVoidedOnThePcTakesAQueuedEntryAsKept() {
        for (type in listOf("TAKEOVER", "HOLD", "CLOSEOUT")) {
            val o = OutboxRules.classify(type, 200, bodySuccess = true, serverMessage = null, afterState = "voided", statusNow = "VOIDED")
            assertEquals(type, OutboxRules.Verdict.KEPT, o.verdict)
        }
        assertTrue(OutboxRules.ticketPast("voided", "VOIDED"))
        assertTrue("no action on a voided ticket", TicketHoldRules.cardActions("VOIDED", canCloseout = true, canHold = true).isEmpty())
    }

    @Test fun theAssigneeOrASupervisorCompletes() {
        assertTrue(AccountRights.canCompleteOrder(setOf("manage_work_orders"), assignedTo = 7, me = 7))
        assertFalse(AccountRights.canCompleteOrder(setOf("manage_work_orders"), assignedTo = 8, me = 7))
        assertTrue(AccountRights.canCompleteOrder(setOf("supervise_work_orders"), assignedTo = 8, me = 7))
        assertTrue("nobody holds it: Start makes it yours", AccountRights.canCompleteOrder(emptySet(), assignedTo = null, me = 7))
        assertTrue("rights unknown: the server decides", AccountRights.canCompleteOrder(null, assignedTo = 8, me = 7))
        assertTrue("own id unknown: the server decides", AccountRights.canCompleteOrder(emptySet(), assignedTo = 8, me = null))
    }
}
