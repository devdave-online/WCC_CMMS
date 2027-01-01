package com.example.wcc_companion_app.ui.components

import org.junit.Assert.assertEquals
import org.junit.Test

/** CA-99: a photo that leaves the queue while the form is open was sent - unless the person removed it. */
class EvidenceSentTest {

    @Test fun aPhotoThatLeftTheQueueWasSent() {
        assertEquals(1, EvidenceSent.newlySent(setOf("a", "b"), setOf("b"), emptySet()))
    }

    @Test fun aPhotoThePersonRemovedWasNotSent() {
        assertEquals(0, EvidenceSent.newlySent(setOf("a", "b"), setOf("b"), setOf("a")))
    }

    @Test fun aNewPhotoIsNotSentYet() {
        assertEquals(0, EvidenceSent.newlySent(setOf("a"), setOf("a", "c"), emptySet()))
        assertEquals("the first look at the form counts nothing", 0, EvidenceSent.newlySent(emptySet(), setOf("a"), emptySet()))
    }
}
