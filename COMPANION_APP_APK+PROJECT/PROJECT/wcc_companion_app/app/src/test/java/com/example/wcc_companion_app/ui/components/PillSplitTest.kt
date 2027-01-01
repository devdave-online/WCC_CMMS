package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-39: "NOT FULLY REGISTERED" beside "CRIT A" was cut at half the card with room to spare. */
class PillSplitTest {

    @Test fun twoPillsThatFitKeepTheirWidths() {
        assertEquals(300 to 150, pillSplit(500, 300, 150))
        assertEquals(100 to 100, pillSplit(500, 100, 100))
    }

    @Test fun theShorterKeepsItsWidthAndTheLongerGetsTheRest() {
        assertEquals("a long first pill beside a short one", 350 to 150, pillSplit(500, 420, 150))
        assertEquals("a long second pill beside a short one", 120 to 380, pillSplit(500, 120, 600))
    }

    @Test fun twoLongPillsShareTheRowHalfAndHalf() {
        assertEquals(250 to 250, pillSplit(500, 400, 450))
        assertEquals(250 to 250, pillSplit(500, 450, 400))
    }

    @Test fun twoCardButtonsStepDownTogether() {
        assertEquals("both fit", 200 to 135, buttonSplit(400, 200, 135, 70))
        // words of 130 and 65 share the 160 left beside two chromes of 70: 106 and 53, the same 82 %
        assertEquals(176 to 124, buttonSplit(300, 200, 135, 70))
        assertEquals("the second the longer", 123 to 177, buttonSplit(300, 135, 200, 70))
        assertEquals("no room for words", 70 to 70, buttonSplit(140, 200, 135, 70))
    }

    @Test fun aNeutralPillGivesWayToTheStatusBesideIt() {
        assertEquals("both fit", 300 to 150, statusFirstSplit(500, 300, 150, 64))
        assertEquals("the status stays whole, the category takes the rest", 400 to 100, statusFirstSplit(500, 400, 200, 64))
        assertEquals("too little left: the category goes", 450 to 0, statusFirstSplit(500, 450, 200, 64))
        assertEquals("a status wider than the row is cut to it", 500 to 0, statusFirstSplit(500, 700, 200, 64))
    }

    // two facts of 130 after a 16 gap, 20 between them: 296 wide
    private fun facts(available: Int, title: Int) = landscapeFactCount(available, title, fact = 130, gap = 16, between = 20, facts = 2)

    @Test fun theFactsStayWhileTheNameFits() {
        assertEquals(2, facts(700, 200))
        assertEquals("a short name beside little room", 2, facts(400, 80))
    }

    @Test fun theFactsGiveWayBeforeTheMachinesName() {
        assertEquals("one fact goes so the name keeps 55% of the row", 1, facts(450, 260))
        assertEquals("both go on a very narrow card", 0, facts(250, 260))
    }
}
