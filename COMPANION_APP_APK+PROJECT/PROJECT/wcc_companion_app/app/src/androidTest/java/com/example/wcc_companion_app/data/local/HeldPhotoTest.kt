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
 * CA-22 fix (found while taking the manual's screenshots): a checklist's photo is held with its draft - it is not
 * queued work, so the top pill does not sit on "Syncing" while a draft has photos - and it joins the queue once the
 * checklist's record is on the server. On the real Room table.
 */
@RunWith(AndroidJUnit4::class)
class HeldPhotoTest {

    private val db = Room.inMemoryDatabaseBuilder(InstrumentationRegistry.getInstrumentation().targetContext, WccDatabase::class.java).build()
    private val dao = db.pendingMediaDao()

    @After fun close() = db.close()

    private fun photo(id: String, parent: String, status: String) = PendingMediaEntity(
        mediaId = id, parentType = parent.substringBefore(':'), parentId = parent.substringAfter(':'), parentKey = parent,
        localPath = "/x/$id.jpg", status = status, owner = "technician001",
    )

    @Test fun aChecklistPhotoWaitsWithItsDraftAndJoinsTheQueueWhenRegistered() = runBlocking {
        dao.insert(photo("p1", "PPCL:ca-1", "HELD"))
        dao.insert(photo("p2", "PPCL:ca-2", "HELD"))
        dao.insert(photo("t1", "TICKET:TK-1", "PENDING"))
        assertEquals("only the ticket photo is queued work", 1, dao.observePendingCount("technician001").first())
        assertEquals(listOf("t1"), dao.getPendingOrdered("technician001").map { it.mediaId })
        assertEquals("not listed in the Sync queue either", listOf("t1"), dao.observeOpenMedia("technician001").first().map { it.mediaId })

        assertEquals(1, dao.releaseHeld("PPCL:ca-1"))
        assertEquals("the registered checklist's photo is now sent", setOf("t1", "p1"), dao.getPendingOrdered("technician001").map { it.mediaId }.toSet())
        assertEquals("the other draft's photo still waits", "HELD", dao.getForParent("PPCL:ca-2").single().status)
    }
}
