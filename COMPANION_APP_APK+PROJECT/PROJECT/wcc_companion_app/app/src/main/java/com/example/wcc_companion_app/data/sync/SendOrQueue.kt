package com.example.wcc_companion_app.data.sync

import java.util.UUID
import kotlin.coroutines.cancellation.CancellationException

/**
 * CA-101 (Redmi walk-through, 12 Dec): one action has one id and one made-at time from the moment it is made.
 * Online, a comment / take-over / hold / close-out used to go without them; when the answer was lost (weak plant
 * wifi) it was queued again under a NEW id, so the server could not tell it was the same action - a comment was
 * saved twice, a take-over came back as "Kept". Now the online send carries the stamp, and the queued copy keeps it.
 */
data class ActionStamp(val opId: String, val madeAtServer: Long) {
    val madeAtIso: String get() = QueueClock.iso(madeAtServer)

    companion object {
        fun new(): ActionStamp = ActionStamp(UUID.randomUUID().toString(), QueueClock.serverNow())
    }
}

object SendOrQueue {
    /**
     * Sends with [stamp]. If no answer comes back (the request failed on the way), the same action is queued under the
     * same [stamp] and null is returned. A cancelled caller is not queued.
     */
    suspend fun <T> run(stamp: ActionStamp, send: suspend (ActionStamp) -> T, queue: suspend (ActionStamp) -> Unit): T? =
        try {
            send(stamp)
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            queue(stamp)
            null
        }
}
