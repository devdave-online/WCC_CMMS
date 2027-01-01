package com.example.wcc_companion_app.ui.components

import androidx.compose.ui.geometry.Offset
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-22: a drawn signature as the server takes it - a PNG data URL of at most 200 KB (PPCL, web X-10). */
class SignatureImageTest {

    @Test fun theStrokesKeepTheirShapeAndSitInTheMiddle() {
        // a 300 x 300 pad into 600 x 200: scaled by 2/3, centred across (200 px of margin each side)
        val out = SignatureImage.fit(listOf(listOf(Offset(0f, 0f), Offset(300f, 300f))), 300f, 300f, 600, 200)
        assertEquals(1, out.size)
        val (a, b) = out[0]
        assertEquals(200f, a.first, 0.01f); assertEquals(0f, a.second, 0.01f)
        assertEquals(400f, b.first, 0.01f); assertEquals(200f, b.second, 0.01f)
    }

    @Test fun aTapIsNotALine() {
        assertTrue(SignatureImage.fit(listOf(listOf(Offset(5f, 5f))), 100f, 100f, 600, 200).isEmpty())
    }

    @Test fun theImageGoesAsADataUrlWithinTheServersCap() {
        assertEquals("data:image/png;base64,AQID", SignatureImage.dataUrl(byteArrayOf(1, 2, 3)))
        assertNull("over 200 KB: the server refuses it", SignatureImage.dataUrl(ByteArray(200 * 1024 + 1)))
        assertNull(SignatureImage.dataUrl(ByteArray(0)))
    }
}
