package com.example.wcc_companion_app.data.repository

import android.media.ExifInterface
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-68: evidence photos at a size the plant network and the server take (PPCL: at most 8 MB). */
class EvidencePhotoShrinkTest {

    @Test fun aBigPhotoIsDecodedSmallEnoughForA4GbPhone() {
        assertEquals("12 MP (4000 px) decodes at half", 2, EvidencePhotoShrink.sampleFor(4000))
        assertEquals("50 MP (8160 px) at a quarter", 4, EvidencePhotoShrink.sampleFor(8160))
        assertEquals("a small one as it is", 1, EvidencePhotoShrink.sampleFor(1920))
        for (side in listOf(3000, 4000, 6000, 8160, 12000)) {
            assertTrue("decoded long side stays at most 1.5 x 2560 for $side", side / EvidencePhotoShrink.sampleFor(side) <= 3840)
        }
    }

    @Test fun theLongSideEndsAtMost2560AndThePhotoIsNeverEnlarged() {
        assertEquals(2560 to 1920, EvidencePhotoShrink.target(4000, 3000))
        assertEquals("portrait too", 1920 to 2560, EvidencePhotoShrink.target(3000, 4000))
        assertEquals("never enlarged", 2040 to 1530, EvidencePhotoShrink.target(2040, 1530))
    }

    @Test fun itIsTurnedUprightByItsOrientationTag() {
        assertEquals(90f, EvidencePhotoShrink.degrees(ExifInterface.ORIENTATION_ROTATE_90), 0f)
        assertEquals(180f, EvidencePhotoShrink.degrees(ExifInterface.ORIENTATION_ROTATE_180), 0f)
        assertEquals(270f, EvidencePhotoShrink.degrees(ExifInterface.ORIENTATION_ROTATE_270), 0f)
        assertEquals(0f, EvidencePhotoShrink.degrees(ExifInterface.ORIENTATION_NORMAL), 0f)
    }
}
