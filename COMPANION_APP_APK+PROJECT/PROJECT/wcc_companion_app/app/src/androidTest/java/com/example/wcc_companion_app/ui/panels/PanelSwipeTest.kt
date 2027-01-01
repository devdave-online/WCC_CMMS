package com.example.wcc_companion_app.ui.panels

import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeLeft
import androidx.compose.ui.test.swipeRight
import androidx.compose.ui.test.swipeUp
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * CA-53: on My Shift a sideways swipe that stayed inside a row closed the panel and opened that row's
 * ticket as well - the panel only watched the drag, so the row still took it as a press.
 */
@RunWith(AndroidJUnit4::class)
class PanelSwipeTest {

    @get:Rule val compose = createComposeRule()

    private var closed = 0
    private var opened = 0

    private fun myShift() = compose.setContent {
        PanelScaffold(isDark = true, title = "My Shift", edge = PanelEdge.START, onClose = { closed++ }) {
            repeat(30) { i -> PanelRow(title = "Ticket $i", subtitle = "Machine $i", onClick = { opened++ }) }
        }
    }

    @Test fun aSwipeBackInsideARowClosesThePanelAndOpensNothing() {
        myShift()
        compose.onNodeWithText("Ticket 2").performTouchInput { swipeLeft(startX = width * 0.8f, endX = width * 0.2f, durationMillis = 250) }
        compose.runOnIdle {
            assertEquals("closed", 1, closed)
            assertEquals("opened", 0, opened)
        }
    }

    @Test fun aSwipeTheOtherWayInsideARowOpensNothing() {
        myShift()
        compose.onNodeWithText("Ticket 2").performTouchInput { swipeRight(startX = width * 0.2f, endX = width * 0.8f, durationMillis = 250) }
        compose.runOnIdle {
            assertEquals("closed", 0, closed)
            assertEquals("opened", 0, opened)
        }
    }

    @Test fun aTapOnARowStillOpensIt() {
        myShift()
        compose.onNodeWithText("Ticket 2").performClick()
        compose.runOnIdle {
            assertEquals("opened", 1, opened)
            assertEquals("closed", 0, closed)
        }
    }

    @Test fun anUpwardSwipeStillScrollsThePanel() {
        myShift()
        val before = compose.onNodeWithText("Ticket 0").fetchSemanticsNode().boundsInRoot.top
        compose.onNodeWithText("Ticket 3").performTouchInput { swipeUp(startY = bottom, endY = top - 400f, durationMillis = 300) }
        compose.waitForIdle()
        val after = compose.onNodeWithText("Ticket 0").fetchSemanticsNode().boundsInRoot.top
        assertTrue("scrolled: $before -> $after", after < before - 100f)
        compose.runOnIdle {
            assertEquals("closed", 0, closed)
            assertEquals("opened", 0, opened)
        }
    }
}
