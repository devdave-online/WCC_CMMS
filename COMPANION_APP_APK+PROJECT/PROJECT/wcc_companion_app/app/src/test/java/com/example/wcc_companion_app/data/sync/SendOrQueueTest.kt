package com.example.wcc_companion_app.data.sync

import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-101: a comment / take-over / hold / close-out sent online and then queued (its answer was lost) keeps ONE id,
 * so the server recognises the repeat instead of saving it twice.
 */
class SendOrQueueTest {

    private val stamp = ActionStamp("op-1", 1_765_500_000_000L)

    @Test fun aLostAnswerQueuesTheSameActionUnderTheSameId() = runBlocking {
        val sent = mutableListOf<ActionStamp>()
        val queued = mutableListOf<ActionStamp>()
        val r = SendOrQueue.run<String>(stamp, { s -> sent += s; error("socket timeout") }, { s -> queued += s })
        assertNull(r)
        assertEquals(listOf(stamp), sent)
        assertEquals("the queued copy is the same action", listOf(stamp), queued)
    }

    @Test fun anAnsweredSendIsNotQueued() = runBlocking {
        val queued = mutableListOf<ActionStamp>()
        val r = SendOrQueue.run(stamp, { s -> "sent ${s.opId}" }, { s -> queued += s })
        assertEquals("sent op-1", r)
        assertTrue(queued.isEmpty())
    }

    @Test fun aCancelledSendIsNotQueued() {
        val queued = mutableListOf<ActionStamp>()
        var cancelled = false
        try {
            runBlocking { SendOrQueue.run<String>(stamp, { throw CancellationException("left the screen") }, { s -> queued += s }) }
        } catch (_: CancellationException) {
            cancelled = true
        }
        assertTrue(cancelled)
        assertTrue(queued.isEmpty())
    }

    @Test fun eachNewActionHasItsOwnId() {
        assertNotEquals(ActionStamp.new().opId, ActionStamp.new().opId)
        assertEquals(QueueClock.iso(stamp.madeAtServer), stamp.madeAtIso)
    }
}
