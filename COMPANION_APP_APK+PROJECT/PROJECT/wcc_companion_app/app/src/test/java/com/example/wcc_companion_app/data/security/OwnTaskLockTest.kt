package com.example.wcc_companion_app.data.security

import org.junit.After
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-46: with the app lock on, the app's own trip to the camera / photo picker must not lock it (the lock screen
 * rebuilt the main screen and threw away the open form and the photo just taken). Leaving the app for real still
 * locks, and so does staying away at the camera longer than the grace.
 */
class OwnTaskLockTest {

    private val grace = DeviceBiometricLock.OWN_TASK_GRACE_MS

    @After fun reset() {
        DeviceBiometricLock.ownTaskNotStarted()
        DeviceBiometricLock.markLocked()
    }

    @Test fun aPhotoTripKeepsTheAppUnlocked() {
        DeviceBiometricLock.markUnlocked()
        DeviceBiometricLock.leavingForOwnTask(now = 1_000)
        DeviceBiometricLock.onAppStopped(now = 1_100)
        DeviceBiometricLock.onAppStarted(now = 31_000)
        assertTrue("back from the camera in time: the form is still there", DeviceBiometricLock.processUnlocked)
        DeviceBiometricLock.onAppStopped(now = 40_000)
        assertFalse("the next real leave locks again", DeviceBiometricLock.processUnlocked)
    }

    @Test fun reallyLeavingLocks() {
        DeviceBiometricLock.markUnlocked()
        DeviceBiometricLock.onAppStopped(now = 1_000)
        assertFalse(DeviceBiometricLock.processUnlocked)
    }

    @Test fun stayingAwayLongerThanTheGraceLocks() {
        DeviceBiometricLock.markUnlocked()
        DeviceBiometricLock.leavingForOwnTask(now = 1_000)
        DeviceBiometricLock.onAppStopped(now = 1_100)
        DeviceBiometricLock.onAppStarted(now = 1_000 + grace + 1)
        assertFalse(DeviceBiometricLock.processUnlocked)
    }

    @Test fun aCameraThatNeverOpenedLeavesNothingBehind() {
        DeviceBiometricLock.markUnlocked()
        DeviceBiometricLock.leavingForOwnTask(now = 1_000)
        DeviceBiometricLock.ownTaskNotStarted()
        DeviceBiometricLock.onAppStopped(now = 2_000)
        assertFalse("a later real leave still locks", DeviceBiometricLock.processUnlocked)
    }

    @Test fun aStaleTripDoesNotShieldALaterLeave() {
        DeviceBiometricLock.markUnlocked()
        DeviceBiometricLock.leavingForOwnTask(now = 1_000)
        DeviceBiometricLock.onAppStopped(now = 1_000 + grace + 1)
        assertFalse(DeviceBiometricLock.processUnlocked)
    }
}
