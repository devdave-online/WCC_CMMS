package com.example.wcc_companion_app.data.sync

/**
 * Top-bar connection chip — plant link + outbox + multi-tech conflicts.
 * "Online" means plant server reachable (LAN), not mere cellular internet.
 */
enum class OfflineReason {
    NO_NETWORK,
    CELLULAR,
    PLANT_UNREACHABLE,
    /** CA-54: the plant answers, but its last refresh sent no data (refused or failed): what the phone shows may be old. */
    NOT_UPDATING,
}

sealed class LiveBadgeState {
    data object Live : LiveBadgeState()
    data class Offline(val reason: OfflineReason = OfflineReason.NO_NETWORK) : LiveBadgeState()
    data class OfflineUnsynced(
        val count: Int,
        val reason: OfflineReason = OfflineReason.NO_NETWORK,
    ) : LiveBadgeState()
    data class Syncing(val remaining: Int = 0) : LiveBadgeState()
    /** Local edits clash with server — tech must keep or discard. */
    data class Conflict(val count: Int) : LiveBadgeState()
    /** CA-43: work the server kept after a change (nothing wrong, nothing changed) - a note to read in the Sync queue. */
    data class Kept(val count: Int) : LiveBadgeState()
}

object LiveBadgeRules {

    /**
     * The chip's state. A refusal needs its owner's eyes first; then a sync in progress; then no plant link; then
     * (CA-54) a plant that answers but sent no data on the last refresh - "Live" only when the data really came.
     */
    fun state(
        online: Boolean,
        reason: OfflineReason,
        queued: Int,
        refused: Int,
        late: Int,
        syncing: Boolean,
        notUpdating: Boolean,
    ): LiveBadgeState = when {
        refused > 0 -> LiveBadgeState.Conflict(refused)
        syncing -> LiveBadgeState.Syncing(queued)
        !online && queued > 0 -> LiveBadgeState.OfflineUnsynced(queued, reason)
        !online -> LiveBadgeState.Offline(reason)
        notUpdating && queued > 0 -> LiveBadgeState.OfflineUnsynced(queued, OfflineReason.NOT_UPDATING)
        notUpdating -> LiveBadgeState.Offline(OfflineReason.NOT_UPDATING)
        queued > 0 -> LiveBadgeState.Syncing(queued)
        late > 0 -> LiveBadgeState.Kept(late)
        else -> LiveBadgeState.Live
    }

    /** CA-54: a refresh counts only when the tickets and work orders came (and the reference data, when it was asked for). */
    fun refreshed(ticketsOk: Boolean, ordersOk: Boolean, referencesOk: Boolean?): Boolean =
        ticketsOk && ordersOk && referencesOk != false
}
