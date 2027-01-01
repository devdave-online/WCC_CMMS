package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.models.TakeoverRequestDto
import com.example.wcc_companion_app.data.repository.TicketHoldRules.Action
import com.google.gson.Gson
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-38: the web's Hold rules (OP-64, docs/COMPANION_APP_CHANGES.md section 9) on the phone. David 28 Oct: "Yes, all
 * of it" - hold any open ticket, hidden without hold_tickets, explanation at most 1000, Save and hold.
 */
class TicketHoldRulesTest {

    @Test fun holdIsOfferedOnEveryOpenTicketToThoseWhoMayHold() {
        for (s in listOf("OPEN", "ESCALATED", "IN_PROGRESS")) {
            assertEquals(s, listOf(Action.TAKE_OVER, Action.HOLD), TicketHoldRules.cardActions(s, canCloseout = true, canHold = true))
        }
        assertEquals("pending: close out and hold", listOf(Action.CLOSE_OUT, Action.HOLD), TicketHoldRules.cardActions("PENDING", true, true))
        assertEquals("held: resume, or change the reason", listOf(Action.RESUME, Action.HOLD), TicketHoldRules.cardActions("hold", true, true))
        assertEquals(emptyList<Action>(), TicketHoldRules.cardActions("CLOSED", true, true))
        assertEquals(emptyList<Action>(), TicketHoldRules.cardActions("VOIDED", true, true))
    }

    @Test fun withoutHoldTicketsThereIsNoHold() {
        assertEquals(listOf(Action.TAKE_OVER), TicketHoldRules.cardActions("OPEN", true, canHold = false))
        assertEquals(listOf(Action.CLOSE_OUT), TicketHoldRules.cardActions("PENDING", true, canHold = false))
        assertEquals("no rights at all: a pending ticket offers nothing", emptyList<Action>(), TicketHoldRules.cardActions("PENDING", false, false))
        assertTrue(AccountRights.canHold(setOf("hold_tickets", "takeover_tickets")))
        assertFalse(AccountRights.canHold(setOf("takeover_tickets")))
        assertTrue("unknown (no /me answer yet) offers it; the server decides", AccountRights.canHold(null))
    }

    @Test fun theExplanationIsRequiredAndAtMost1000Characters() {
        assertEquals("Explanation is required.", TicketHoldRules.explanationProblem("   "))
        assertNull(TicketHoldRules.explanationProblem("x".repeat(1000)))
        assertNull("trimmed first, as the server does", TicketHoldRules.explanationProblem("  " + "x".repeat(1000) + "  "))
        assertEquals("At most 1000 characters (now 1001).", TicketHoldRules.explanationProblem("x".repeat(1001)))
        assertNull("characters, not UTF-16 units: 1000 emoji pass", TicketHoldRules.explanationProblem("🔧".repeat(1000)))
    }

    @Test fun theReasonsAreTheServersExactOnes() {
        assertEquals(listOf("Waiting for Parts", "Waiting for External Vendor", "Waiting for Production Clearance",
            "End of Shift / Handover", "Other"), TicketHoldRules.REASONS)
    }

    @Test fun saveAndHoldSendsTheHoldFieldsOnlyWhenItHolds() {
        val finish = TakeoverRequestDto("T1", "technician001", "2026-10-28 01:00:00", "2026-10-28 01:30:00", "Mech", "x", "y",
            "None", "None", "finish", emptyList())
        val plain = JsonParser.parseString(Gson().toJson(finish)).asJsonObject
        assertFalse("a normal take-over sends exactly what it did before", plain.has("hold_reason") || plain.has("hold_explanation"))
        val hold = JsonParser.parseString(Gson().toJson(finish.copy(action_type = "hold", hold_reason = "Waiting for Parts",
            hold_explanation = "bearing on order"))).asJsonObject
        assertEquals("hold", hold["action_type"].asString)
        assertEquals("Waiting for Parts", hold["hold_reason"].asString)
        assertEquals("None", hold["escalated_to"].asString)
    }
}
