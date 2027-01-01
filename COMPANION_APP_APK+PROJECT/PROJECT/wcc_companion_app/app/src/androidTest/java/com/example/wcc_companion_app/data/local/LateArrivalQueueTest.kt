package com.example.wcc_companion_app.data.local

import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * CA-43: a queued action the server kept after a change (KEPT) is never sent again, is shown to its owner as
 * needing a look, and only "Got it" removes it - on the real Room queue.
 */
@RunWith(AndroidJUnit4::class)
class LateArrivalQueueTest {

    private val db = Room.inMemoryDatabaseBuilder(InstrumentationRegistry.getInstrumentation().targetContext, WccDatabase::class.java).build()
    private val dao = db.pendingOpDao()

    @After fun close() = db.close()

    private fun op(id: String, status: String, owner: String = "technician001") = PendingTicketOpEntity(
        opId = id, ticketId = "TK-1", type = "TAKEOVER", payloadJson = "{}", status = status, owner = owner, lastError = if (status == "KEPT") "closed" else null,
    )

    @Test fun aKeptLateActionIsShownNotResentAndGoesOnlyWithGotIt() = runBlocking {
        dao.insert(op("late", "KEPT"))
        dao.insert(op("waiting", "PENDING"))
        dao.insert(op("refused", "REFUSED"))
        assertEquals("a kept note is never sent again", listOf("waiting"), dao.getPendingOrdered("technician001").map { it.opId })
        assertEquals("nor counted as unsent", 1, dao.countUnsent("technician001"))
        assertEquals("the badge shows the note", 1, dao.observeKeptLateCount("technician001").first())
        assertEquals("a note is not a refusal", 1, dao.observeRefusedCount("technician001").first())
        assertEquals("another person sees none of it", 0, dao.observeKeptLateCount("technician002").first())

        dao.dismissKept("refused")
        assertTrue("'Got it' on a kept note never removes a refusal", dao.observeOps("technician001").first().any { it.opId == "refused" })
        dao.dismissKept("late")
        assertEquals(listOf("waiting", "refused"), dao.observeOps("technician001").first().map { it.opId }.sorted().reversed())
        assertEquals(0, dao.observeKeptLateCount("technician001").first())
    }
}
