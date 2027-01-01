package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-07: the navigation guide says what MmmLayout really does, in each orientation. */
class NavGuideTest {
    init { EnglishModuleText.install() }   // CA-17: the guide's texts in English

    private fun body(landscape: Boolean, g: NavGuide.Glyph) = NavGuide.steps(landscape).single { it.glyph == g }.body

    @Test fun bothOrientationsCoverTheSameStepsInTheSameOrder() {
        assertEquals(NavGuide.steps(false).map { it.title }, NavGuide.steps(true).map { it.title })
        assertEquals(NavGuide.Glyph.values().toList(), NavGuide.steps(false).map { it.glyph })
    }

    @Test fun portraitDirectionsMatchTheRail() {
        // portrait: the rail runs left/right, "in" = up, "out" = down; past the start = My Shift
        assertTrue(body(false, NavGuide.Glyph.OPEN).contains("Swipe up"))
        assertTrue(body(false, NavGuide.Glyph.MY_SHIFT).contains("swiping right"))
        assertTrue(body(false, NavGuide.Glyph.SEARCH).contains("swiping left"))
        assertTrue(body(false, NavGuide.Glyph.PROFILE).contains("swipe down"))
    }

    @Test fun landscapeDirectionsMatchTheRail() {
        // landscape: the rail runs up/down, "in" = left, "out" = right
        assertTrue(body(true, NavGuide.Glyph.OPEN).contains("Swipe left"))
        assertTrue(body(true, NavGuide.Glyph.MY_SHIFT).contains("swiping down"))
        assertTrue(body(true, NavGuide.Glyph.SEARCH).contains("swiping up"))
        assertTrue(body(true, NavGuide.Glyph.PROFILE).contains("swipe right"))
    }

    @Test fun theBrowseAndOpenIconsPointTheWayTheRailRuns() {
        // the icons are left/right pictures: turned upright where the rail and the cards run up/down
        val turned = { landscape: Boolean -> NavGuide.steps(landscape).filter { it.upright }.map { it.glyph } }
        assertEquals(listOf(NavGuide.Glyph.BROWSE, NavGuide.Glyph.OPEN), turned(true))
        assertEquals(emptyList<NavGuide.Glyph>(), turned(false))
    }
}
