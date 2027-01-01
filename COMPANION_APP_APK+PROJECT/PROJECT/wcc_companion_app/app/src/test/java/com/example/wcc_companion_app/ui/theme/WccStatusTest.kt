package com.example.wcc_companion_app.ui.theme

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** CA-27: the same status meaning gets the same colour in every module (the CMMS hues). */
class WccStatusTest {

    @Test fun moduleWordsGetTheCmmsHues() {
        assertEquals(TicketStatusEscalated, WccStatus.forWord("FAIL"))          // PPCL fail = an escalated ticket's red
        assertEquals(WccStatus.Red, WccStatus.forWord("OUT OF LIMITS"))
        assertEquals(WccStatus.Red, WccStatus.forWord("expired"))
        assertEquals(TicketStatusOpen, WccStatus.forWord("OPEN"))              // an open WorkBlock = an open ticket's blue
        assertEquals(TicketStatusClosed, WccStatus.forWord("CLOSED"))
        assertEquals(WccStatus.Green, WccStatus.forWord("PASS"))
        assertEquals(TicketStatusPending, WccStatus.forWord("EXPIRING"))
        assertEquals(WccStatus.Sky, WccStatus.forWord("IN_PROGRESS"))
    }

    @Test fun badgesWithExtrasStillReadTheirStatus() {
        assertEquals(WccStatus.Sky, WccStatus.forWord("NOW · 2 h 14 m left"))
        assertEquals(WccStatus.Grey, WccStatus.forWord("NOT RUNNING"))         // not "running"
        assertEquals(WccStatus.Sky, WccStatus.forWord("YOUR LINE"))
        assertEquals(WccStatus.Amber, WccStatus.forWord("PART MISMATCH"))   // a PPR line state
    }

    @Test fun wordsWithoutAStatusKeepTheModuleColour() {
        assertNull(WccStatus.forWord("92%"))
        assertNull(WccStatus.forWord("L3 EXPERT"))
        assertNull(WccStatus.forWord(""))
        assertNull(WccStatus.forWord(null))
        assertNull(WccStatus.forWord("OPENING SOON"))                          // a whole word only, not a prefix
    }
}
