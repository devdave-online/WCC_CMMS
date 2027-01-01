package com.example.wcc_companion_app.data.local

import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

/**
 * CA-41: a photo the server refuses for good (another account's id, an unknown ticket - web X-09) is no longer sent
 * again and again: it stops, stays in the outbox with the server's reason, and counts as "needs attention" until its
 * owner sends it again or removes it. The real Room tables (in memory).
 */
@RunWith(AndroidJUnit4::class)
class RefusedPhotoTest {

    private val db = Room.inMemoryDatabaseBuilder(InstrumentationRegistry.getInstrumentation().targetContext, WccDatabase::class.java).build()
    private val dao = db.pendingMediaDao()

    @After fun close() = db.close()

    private fun photo(id: String) = PendingMediaEntity(mediaId = id, parentType = "TICKET", parentId = "TK-1", parentKey = "TICKET:TK-1",
        localPath = "/data/evidence/$id.jpg", owner = "technician001")

    @Test fun aRefusedPhotoStopsButStaysInSightUntilItsOwnerActs() = runBlocking {
        dao.insert(photo("m-1")); dao.insert(photo("m-2"))
        dao.updateStatus("m-1", "REFUSED", error = "Ticket not found", retryInc = 1)

        assertEquals("not sent again by itself", listOf("m-2"), dao.getPendingOrdered("technician001").map { it.mediaId })
        assertEquals("still in the outbox, with the reason", listOf("m-1", "m-2"), dao.observeOpenMedia("technician001").first().map { it.mediaId })
        assertEquals("Ticket not found", dao.observeOpenMedia("technician001").first().first().lastError)
        assertEquals("needs its owner's eyes", 1, dao.observeRefusedCount("technician001").first())
        assertEquals("not counted as waiting", 1, dao.observePendingCount("technician001").first())

        dao.updateStatus("m-1", "PENDING")                                        // Send again
        assertEquals(listOf("m-1", "m-2"), dao.getPendingOrdered("technician001").map { it.mediaId })
        assertEquals(0, dao.observeRefusedCount("technician001").first())
    }
}
