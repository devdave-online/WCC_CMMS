package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-28: photo thumbnails decode downsampled - never the full 12 MP bitmap for a 72 dp tile, never blurrier than the tile. */
class ThumbSampleSizeTest {

    @Test fun aCameraPhotoIsDecodedAtAnEighth() {
        // 4000 x 3000 (12 MP): short side 3000 -> /8 = 375 px, the last step that stays >= 216
        assertEquals(8, thumbSampleSize(3000, 216))
        assertEquals(4, thumbSampleSize(1080, 216))     // 270 px
    }

    @Test fun neverSmallerThanTheTile() {
        for (side in listOf(216, 300, 431, 432, 1000, 3000, 6000)) {
            val s = thumbSampleSize(side, 216)
            assertTrue("short side $side -> sample $s keeps ${side / s} px", side / s >= 216)
            assertTrue("short side $side -> sample $s is the largest step", side / (s * 2) < 216)
        }
    }

    @Test fun aSmallOrUnreadablePhotoIsNotDownsampled() {
        assertEquals(1, thumbSampleSize(100, 216))
        assertEquals(1, thumbSampleSize(-1, 216))        // bounds unreadable -> decode as is (and fail)
    }
}
