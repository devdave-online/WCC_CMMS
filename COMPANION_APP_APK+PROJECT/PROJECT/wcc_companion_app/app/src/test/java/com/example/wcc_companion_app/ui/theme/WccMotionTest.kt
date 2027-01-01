package com.example.wcc_companion_app.ui.theme

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-27: the menu assembly and the sign-in shake follow the prototype's timing rules. */
class WccMotionTest {

    @Test fun theFocusedDiscArrivesFirstAndEveryDiscEndsAtRest() {
        // at 30 % of the run the focused disc is well on its way, the one two steps out has not started
        assertTrue(WccMotion.assembleFor(0.3f, 0) > 0.5f)
        assertEquals(0f, WccMotion.assembleFor(0.2f, 2), 0f)
        assertTrue(WccMotion.assembleFor(0.5f, 1) < WccMotion.assembleFor(0.5f, 0))
        for (d in 0..4) assertEquals(1f, WccMotion.assembleFor(1f, d), 0f)   // nothing is left half-built
        assertEquals(0f, WccMotion.assembleFor(0f, 0), 0f)
    }

    @Test fun theTopBarSettlesAfterTheFocusedDisc() {
        assertEquals(0f, WccMotion.topBarFor(0.1f), 0f)
        assertTrue(WccMotion.topBarFor(0.5f) in 0.01f..0.99f)
        assertEquals(1f, WccMotion.topBarFor(1f), 0f)
    }

    @Test fun theShakeStartsAndEndsStill() {
        assertEquals(0f, WccMotion.shakeAt(0f), 0f)
        assertEquals(0f, WccMotion.shakeAt(1f), 0f)
        assertEquals(-10f, WccMotion.shakeAt(0.15f), 0.001f)   // the first, biggest swing
        assertEquals(9f, WccMotion.shakeAt(0.35f), 0.001f)
        assertTrue(kotlin.math.abs(WccMotion.shakeAt(0.9f)) < 4f) // dying out
    }
}
