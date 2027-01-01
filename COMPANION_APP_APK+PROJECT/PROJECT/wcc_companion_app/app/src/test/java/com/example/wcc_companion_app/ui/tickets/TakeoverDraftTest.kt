package com.example.wcc_companion_app.ui.tickets

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-94 (X-15): a take-over paused half-way keeps what was typed, on the phone only. */
class TakeoverDraftTest {

    private val typed = TakeoverDraft(
        faultType = "Mechanical", rootCause = "Belt worn", actionTaken = "Tensioned, waiting for a new belt",
        start = "2026-12-11 09:40:00", escalatedTo = null, backfillMode = "backfill", backfillReason = "started before the call",
        parts = mapOf(17 to 2, 40 to 1), savedAt = 1765440000000L,
    )

    @Test fun whatWasTypedSurvivesItsJson() {
        assertEquals(typed, TakeoverDraft.fromJson(typed.toJson().toString()))
    }

    @Test fun anEmptyFormIsNotKept() {
        assertTrue("only the default start: nothing typed", TakeoverDraft(start = "2026-12-11 09:40:00").isEmpty)
        assertNull(TakeoverDraft.fromJson(TakeoverDraft(start = "2026-12-11 09:40:00").toJson().toString()))
        assertTrue("one part picked is typing", !TakeoverDraft(parts = mapOf(17 to 1)).isEmpty)
        assertTrue("a person to escalate to is typing", !TakeoverDraft(escalatedTo = "technician002").isEmpty)
    }

    @Test fun aDamagedOrMissingDraftIsNoDraftAndAZeroQuantityIsDropped() {
        assertNull(TakeoverDraft.fromJson(null))
        assertNull(TakeoverDraft.fromJson("{not json"))
        val zero = TakeoverDraft.fromJson("""{"rootCause":"x","parts":[{"id":5,"qty":0},{"id":6,"qty":3}]}""")
        assertEquals(mapOf(6 to 3), zero!!.parts)
    }

    @Test fun aDraftGoesWhenItsTicketIsNoLongerLive() {
        val keys = listOf("technician001|TK-1", "technician001|TK-2", "technician002|TK-2", "technician001|TK-3")
        assertEquals(
            "only this person's, only tickets no longer live",
            listOf("technician001|TK-2"),
            TakeoverDraft.staleKeys(keys, "technician001", setOf("TK-1", "TK-3")),
        )
        assertEquals(emptyList<String>(), TakeoverDraft.staleKeys(keys, "technician001", setOf("TK-1", "TK-2", "TK-3")))
        assertEquals("a name that only starts the same is someone else", emptyList<String>(),
            TakeoverDraft.staleKeys(listOf("technician0012|TK-9"), "technician001", emptySet()))
    }

    @Test fun eachPersonHasTheirOwnDraftPerTicket() {
        assertNotEquals(TakeoverDraft.key("technician001", "TK-1"), TakeoverDraft.key("technician002", "TK-1"))
        assertNotEquals(TakeoverDraft.key("technician001", "TK-1"), TakeoverDraft.key("technician001", "TK-2"))
    }
}
