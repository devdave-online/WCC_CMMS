package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-27: the cold-start hand-off plays once per process, never after a rotation. */
class BrandIntroTest {

    @Test fun theHandOffPlaysOncePerProcessAndNeverOnARotation() {
        // one test: BrandIntro is a process-wide object, so the order is the point
        assertEquals(BrandIntro.Mode.NONE, BrandIntro.modeFor(freshLaunch = false))   // a rotation first: nothing, and nothing used up
        assertEquals(BrandIntro.Mode.FULL, BrandIntro.modeFor(freshLaunch = true))    // the process's first screen
        assertEquals(BrandIntro.Mode.NONE, BrandIntro.modeFor(freshLaunch = false))   // rotating it
        assertEquals(BrandIntro.Mode.REVEAL, BrandIntro.modeFor(freshLaunch = true))  // a warm start later
    }

    @Test fun onlyTheStartScreenWaitsAndTheReleaseFreesBoth() {
        BrandIntro.hold("main")
        assertTrue(BrandIntro.holdMenu)
        assertFalse(BrandIntro.holdLogin)
        BrandIntro.releaseScreen()
        assertFalse(BrandIntro.holdMenu)

        BrandIntro.hold("login")
        assertTrue(BrandIntro.holdLogin)
        assertTrue(BrandIntro.loginOrbHidden)
        BrandIntro.releaseScreen()
        assertFalse(BrandIntro.holdLogin)
        assertTrue(BrandIntro.loginOrbHidden)          // the sign-in orb shows only when the flying one lands
        BrandIntro.landOrb()
        assertFalse(BrandIntro.loginOrbHidden)
    }
}
