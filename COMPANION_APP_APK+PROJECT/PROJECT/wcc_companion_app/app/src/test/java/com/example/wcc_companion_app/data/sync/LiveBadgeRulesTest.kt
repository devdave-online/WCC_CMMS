package com.example.wcc_companion_app.data.sync

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** CA-54: the chip says Live only when the data really came; a plant that answers with nothing is "Not updated". */
class LiveBadgeRulesTest {

    private fun state(online: Boolean = true, queued: Int = 0, refused: Int = 0, late: Int = 0, syncing: Boolean = false, notUpdating: Boolean = false) =
        LiveBadgeRules.state(online, OfflineReason.PLANT_UNREACHABLE, queued, refused, late, syncing, notUpdating)

    @Test fun liveWhenTheDataCame() {
        assertEquals(LiveBadgeState.Live, state())
    }

    @Test fun aRefreshThatBroughtNothingIsNotLive() {
        assertEquals(LiveBadgeState.Offline(OfflineReason.NOT_UPDATING), state(notUpdating = true))
        assertEquals(LiveBadgeState.OfflineUnsynced(2, OfflineReason.NOT_UPDATING), state(notUpdating = true, queued = 2))
    }

    @Test fun theOrderOfWhatTheChipSays() {
        assertEquals("a refusal first", LiveBadgeState.Conflict(1), state(refused = 1, notUpdating = true, online = false))
        assertEquals(LiveBadgeState.Syncing(3), state(syncing = true, queued = 3, notUpdating = true))
        assertEquals("no link before no data", LiveBadgeState.Offline(OfflineReason.PLANT_UNREACHABLE), state(online = false, notUpdating = true))
        assertEquals(LiveBadgeState.OfflineUnsynced(1, OfflineReason.PLANT_UNREACHABLE), state(online = false, queued = 1))
        assertEquals(LiveBadgeState.Syncing(1), state(queued = 1))
        assertEquals(LiveBadgeState.Kept(2), state(late = 2))
    }

    @Test fun aRefreshCountsOnlyWhenTheListsCame() {
        assertTrue(LiveBadgeRules.refreshed(true, true, null))
        assertTrue(LiveBadgeRules.refreshed(true, true, true))
        assertFalse(LiveBadgeRules.refreshed(false, true, true))
        assertFalse(LiveBadgeRules.refreshed(true, false, null))
        assertFalse("asked for and not sent", LiveBadgeRules.refreshed(true, true, false))
    }
}
