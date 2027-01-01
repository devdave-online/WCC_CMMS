package com.example.wcc_companion_app.data.sync

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-55 (web X-09 step 13): the sync id and the left-unsent mark go on queued sends only. */
class ClientSyncTest {

    @Test fun aQueuedSendCarriesBoth() {
        assertEquals(
            mapOf("X-Client-Sync-Id" to "sync-1", "X-Client-Left-Unsent" to "1"),
            ClientSync.headers(hasActionId = true, syncId = "sync-1", leftUnsent = true),
        )
        assertEquals(mapOf("X-Client-Sync-Id" to "sync-1"), ClientSync.headers(hasActionId = true, syncId = "sync-1", leftUnsent = false))
    }

    @Test fun aLiveSendCarriesNeither() {
        assertTrue(ClientSync.headers(hasActionId = false, syncId = "sync-1", leftUnsent = true).isEmpty())
    }

    @Test fun theSyncIdIsInTheServersFormat() {
        val id = ClientSync.newSyncId()
        assertTrue(id, Regex("^[A-Za-z0-9][A-Za-z0-9._:-]{7,63}$").matches(id))
    }

    @Test fun leftUnsentIsWhatWasMadeBeforeTheOwnersSignOut() {
        assertTrue(ClientSync.wasLeftUnsent(createdAt = 100, ownerSignedOutAt = 200))
        assertFalse(ClientSync.wasLeftUnsent(createdAt = 300, ownerSignedOutAt = 200))
        assertFalse("never signed out", ClientSync.wasLeftUnsent(createdAt = 100, ownerSignedOutAt = 0))
    }
}
