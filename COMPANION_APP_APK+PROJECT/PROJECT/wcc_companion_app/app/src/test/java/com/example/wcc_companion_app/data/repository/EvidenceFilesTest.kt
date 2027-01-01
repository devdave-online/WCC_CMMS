package com.example.wcc_companion_app.data.repository

import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-100: a sent photo's file leaves the phone; a photo still waiting, or one being copied in right now, stays. */
class EvidenceFilesTest {

    private val now = 10_000_000_000L
    private val old = now - 2 * EvidenceFiles.MIN_AGE_MS

    @Test fun onlyOldFilesWithNoRowGo() {
        val files = listOf(
            "sent-1.jpg" to old,            // uploaded by an older build: row gone, file left
            "waiting-2.jpg" to old,         // still queued (row kept)
            "new-3.jpg" to now - 1_000L,    // being copied in: no row yet, seconds old
            "sent-4.jpg.shrink" to old,     // a shrink cut short, its photo long gone
        )
        assertEquals(listOf("sent-1.jpg", "sent-4.jpg.shrink"), EvidenceFiles.stale(files, setOf("waiting-2"), now))
    }

    @Test fun theIdIsTheNameBeforeTheFirstDot() {
        assertEquals("abc-123", EvidenceFiles.mediaIdOf("abc-123.jpg.shrink"))
        assertEquals("abc-123", EvidenceFiles.mediaIdOf("abc-123.png"))
    }

    @Test fun aHeldPpclPhotoStaysHoweverOld() {
        assertEquals(emptyList<String>(), EvidenceFiles.stale(listOf("held-9.jpg" to 0L), setOf("held-9"), now))
    }
}
