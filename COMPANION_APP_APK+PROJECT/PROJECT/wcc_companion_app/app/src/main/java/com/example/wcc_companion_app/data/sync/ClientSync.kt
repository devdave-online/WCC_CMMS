package com.example.wcc_companion_app.data.sync

import java.util.UUID

/**
 * CA-55 (web contract section 10, step 13): what a queued send carries besides its own action id. One sync id per drain
 * of the queue, so the web rings one late-entry bell for everything one sync brought; and X-Client-Left-Unsent: 1 on an
 * entry that was still waiting when its owner signed out, which rings the bell however fresh it is.
 *
 * The drain sends one entry at a time under SyncCoordinator's lock, so it sets these around each send and the HTTP
 * client adds them to a request that carries X-Client-Action-Id (a queued send) - never to a live one.
 */
object ClientSync {
    const val SYNC_ID = "X-Client-Sync-Id"
    const val LEFT_UNSENT = "X-Client-Left-Unsent"
    const val ACTION_ID = "X-Client-Action-Id"

    @Volatile var syncId: String? = null
    @Volatile var leftUnsent: Boolean = false

    /** The server's format for ids: 8-64 of A-Za-z0-9 . _ : -, starting with a letter or digit. */
    fun newSyncId(): String = "sync-" + UUID.randomUUID()

    /** The extra headers for a request: none for a live send, which carries no action id. */
    fun headers(hasActionId: Boolean, syncId: String? = this.syncId, leftUnsent: Boolean = this.leftUnsent): Map<String, String> {
        if (!hasActionId) return emptyMap()
        val out = LinkedHashMap<String, String>()
        syncId?.let { out[SYNC_ID] = it }
        if (leftUnsent) out[LEFT_UNSENT] = "1"
        return out
    }

    /** An entry made before its owner's last sign-out was left unsent by it. */
    fun wasLeftUnsent(createdAt: Long, ownerSignedOutAt: Long): Boolean = ownerSignedOutAt > 0 && createdAt < ownerSignedOutAt
}
