package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Test

/**
 * The top bar on a 411 dp phone: the four buttons are fixed, the chips get the rest. A long sync badge
 * (fixed CA-04 wording) must hide the factory-health chip, never push the buttons off the screen.
 */
class TopBarFitTest {
    private val gap = 16          // 6 dp at 2.625
    private val room = 533        // ~203 dp left for the chips on the Pixel 9a

    @Test fun everythingFitsWhenLive() {
        // CMMS chip, "Live", "FH → 100%"
        assertEquals(listOf(true, true, true), TopBarFit.keep(listOf(170, 150, 180), room, gap, required = 2))
    }

    @Test fun aLongBadgeHidesTheHealthChip() {
        // "Offline · 1 unsynced" and "Conflict · 1": the badge stays, FH goes
        assertEquals(listOf(true, true, false), TopBarFit.keep(listOf(170, 383, 180), room, gap, required = 2))
        assertEquals(listOf(true, true, false), TopBarFit.keep(listOf(170, 252, 180), room, gap, required = 2))
    }

    @Test fun theModuleChipAndTheBadgeAreNeverDropped() {
        // even when they alone are too wide (the badge then ellipsizes in the layout)
        assertEquals(listOf(true, true, false), TopBarFit.keep(listOf(300, 400, 10), room, gap, required = 2))
        assertEquals(listOf(true, false), TopBarFit.keep(listOf(600, 10), room, gap, required = 1))
    }

    @Test fun aChipNeverReappearsAfterOneWasDropped() {
        // a narrow chip after a dropped wide one stays hidden too: the order on screen never shuffles
        assertEquals(listOf(true, true, false, false), TopBarFit.keep(listOf(170, 150, 400, 20), room, gap, required = 2))
    }

    @Test fun exactFitCounts() {
        assertEquals(listOf(true, true, true), TopBarFit.keep(listOf(200, 150, 151), room, gap, required = 2))   // 200+16+150+16+151 = 533
        assertEquals(listOf(true, true, false), TopBarFit.keep(listOf(200, 150, 152), room, gap, required = 2))
    }
}

/** CA-27: the Profile button shows the person's initials. */
class InitialsTest {
    @Test fun firstCharactersOfTheFirstTwoWords() {
        assertEquals("T1", initialsOf("Technician 001"))
        assertEquals("AK", initialsOf("anna Kovács"))
        assertEquals("D", initialsOf("  David  "))
        assertEquals("T0", initialsOf("Technician 000"))          // all zeros: the zero itself
        assertEquals(null, initialsOf("   "))
        assertEquals(null, initialsOf(null))
    }
}
