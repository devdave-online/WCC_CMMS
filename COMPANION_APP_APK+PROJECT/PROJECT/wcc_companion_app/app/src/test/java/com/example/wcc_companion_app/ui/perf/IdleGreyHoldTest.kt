package com.example.wcc_companion_app.ui.perf

import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-95: waking from the grey never shows full colour for a frame before the fade back starts. */
class IdleGreyHoldTest {

    @Test fun theFrameOfTheTouchKeepsTheGreyThatWasShown() {
        assertEquals("the touch: the clock says 0, the fade has not started yet", 0.6f, IdleGreyHold.shown(0f, 0f, 0.6f), 0f)
    }

    @Test fun theFadeTakesOverFromTheSameValueAndThenGoesToColour() {
        assertEquals("the fade's first frame (lastShown already cleared)", 0.6f, IdleGreyHold.shown(0f, 0.6f, 0f), 0f)
        assertEquals("half way back", 0.3f, IdleGreyHold.shown(0f, 0.3f, 0f), 0f)
        assertEquals("colour", 0f, IdleGreyHold.shown(0f, 0f, 0f), 0f)
    }

    @Test fun whileIdleTheClockLeads() {
        assertEquals(0.4f, IdleGreyHold.shown(0.4f, 0f, 0.4f), 0f)
        assertEquals("going grey again during a fade-back: the larger wins", 0.5f, IdleGreyHold.shown(0.2f, 0.5f, 0.2f), 0f)
    }
}
