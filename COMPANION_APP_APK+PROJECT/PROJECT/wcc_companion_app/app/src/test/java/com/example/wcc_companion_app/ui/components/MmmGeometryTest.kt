package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-23: the rail's geometry on phones and tablets. */
class MmmGeometryTest {

    /** CA-92: a landscape card fades out as it slides under the top bar (bar ends at 88 dp; card 80 dp tall). */
    @Test fun aLandscapeCardFadesUnderTheTopBar() {
        assertEquals("its top edge below the bar: whole", 1f, MmmGeometry.underBarAlpha(208f, 40f, 88f), 0f)
        assertEquals("top edge exactly at the bar", 1f, MmmGeometry.underBarAlpha(128f, 40f, 88f), 0f)
        assertEquals("half way under", 0.5f, MmmGeometry.underBarAlpha(108f, 40f, 88f), 0.001f)
        assertEquals("the one above the focused card (172 up): gone", 0f, MmmGeometry.underBarAlpha(208f - 172f, 40f, 88f), 0f)
        assertEquals("not measured yet: shown", 1f, MmmGeometry.underBarAlpha(10f, 0f, 88f), 0f)
    }

    @Test fun phonesKeep320TabletsGetTheWideCard() {
        assertEquals(320f, MmmGeometry.itemSpacing(false, 411.4f, isTablet = false))   // Pixel 9a - unchanged
        assertEquals(320f, MmmGeometry.itemSpacing(false, 360f, isTablet = false))     // a small phone - never below 320
        assertEquals(320f, MmmGeometry.itemSpacing(false, 599f, isTablet = false))
        assertEquals(590f, MmmGeometry.itemSpacing(false, 800f, isTablet = true))      // Galaxy Tab 11: CA-27 "Wide card" (540 dp card)
        assertEquals(590f, MmmGeometry.itemSpacing(false, 1200f, isTablet = true))     // capped
        assertEquals(320f, MmmGeometry.itemSpacing(false, 400f, isTablet = true))      // a split-screen tablet window: never under 320
        assertEquals(172f, MmmGeometry.itemSpacing(true, 871f, isTablet = false))      // phone landscape (CA-27 prototype)
        assertEquals(224f, MmmGeometry.itemSpacing(true, 1280f, isTablet = true))      // tablet landscape
    }

    @Test fun rotationKeepsTheSameItem() {
        // portrait item 1 (320 dp along the rail) is item 1 in landscape (180), not item 2 (320 / 180 = 1.78)
        assertEquals(180f, MmmGeometry.convertScroll(320f, 320f, 180f))
        assertEquals(960f, MmmGeometry.convertScroll(360f, 180f, 480f))  // landscape item 2 -> tablet portrait item 2
        assertEquals(0f, MmmGeometry.convertScroll(0f, 320f, 180f))
        assertEquals(180f, MmmGeometry.convertScroll(330f, 320f, 180f))  // mid-drag: lands on the nearest item
        assertEquals(0f, MmmGeometry.convertScroll(500f, 0f, 180f))      // a broken saved spacing never divides by zero
    }

    @Test fun landscapeCardsSitInTheBandUnderTheChrome() {
        assertEquals(240f, MmmGeometry.landscapeCenter(true, 360f))     // phone: under the filter bar
        assertEquals(208f, MmmGeometry.landscapeCenter(false, 360f))    // phone: under the top bar
        assertEquals(436f, MmmGeometry.landscapeCenter(true, 752f))     // tablet
    }
}
