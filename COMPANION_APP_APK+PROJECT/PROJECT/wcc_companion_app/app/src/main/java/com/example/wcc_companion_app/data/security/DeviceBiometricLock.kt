package com.example.wcc_companion_app.data.security

import android.content.Context
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricManager.Authenticators
import androidx.biometric.BiometricPrompt
import androidx.core.content.ContextCompat
import androidx.fragment.app.FragmentActivity
import com.example.wcc_companion_app.R

/**
 * Device-local biometric / device-credential gate.
 *
 * - Preference + unlock state never leave the handset (no API, no Room, no plant DB).
 * - [processUnlocked] is **process memory only** (never SharedPreferences / never plant DB):
 *   - Set after successful bio/PIN or password login.
 *   - Cleared when the app truly backgrounds (MainActivity ON_STOP and
 *     **not** a configuration change) or on logout.
 *   - Survives portrait ↔ landscape: rotation destroys the Activity but keeps
 *     this process flag so the user is not re-prompted mid-shift.
 */
object DeviceBiometricLock {

    /** Authenticators: biometrics preferred, device PIN/pattern/password as fallback. */
    const val ALLOWED_AUTHENTICATORS =
        Authenticators.BIOMETRIC_WEAK or Authenticators.DEVICE_CREDENTIAL

    /**
     * Process-scoped unlock. Never persisted.
     * Cleared on real background / logout only — not on config change.
     */
    @Volatile
    var processUnlocked: Boolean = false
        private set

    fun markUnlocked() {
        processUnlocked = true
    }

    fun markLocked() {
        processUnlocked = false
    }

    // ── CA-46: the app's own trip to the camera / photo picker is not leaving the app ──
    // Opening the camera stops this activity; the lock used to engage, and coming back went through the lock screen,
    // which rebuilt the main screen: the open form - and the photo just taken - were lost.

    /** Longer than this at the camera / picker, and the return counts as coming back to the app (the lock asks). */
    const val OWN_TASK_GRACE_MS = 5 * 60_000L

    /** When the app itself sent the person to the camera / picker (elapsedRealtime), else null. */
    @Volatile
    private var awayForOwnTaskSince: Long? = null

    /** The app is about to open the camera or the photo picker. */
    fun leavingForOwnTask(now: Long = android.os.SystemClock.elapsedRealtime()) {
        awayForOwnTaskSince = now
    }

    /** The camera / picker did not open after all (no app for it): nothing to wait for. */
    fun ownTaskNotStarted() {
        awayForOwnTaskSince = null
    }

    /** The app left the screen (not a rotation): lock - unless it went to its own camera / picker, recently. */
    fun onAppStopped(now: Long = android.os.SystemClock.elapsedRealtime()) {
        val since = awayForOwnTaskSince
        if (since == null || now - since > OWN_TASK_GRACE_MS) {
            awayForOwnTaskSince = null
            processUnlocked = false
        }
    }

    /** The app is back on screen: back from its camera / picker in time keeps it unlocked; later, the lock asks. */
    fun onAppStarted(now: Long = android.os.SystemClock.elapsedRealtime()) {
        val since = awayForOwnTaskSince ?: return
        awayForOwnTaskSince = null
        if (now - since > OWN_TASK_GRACE_MS) processUnlocked = false
    }

    fun canAuthenticate(context: Context): Boolean {
        val mgr = BiometricManager.from(context)
        return when (mgr.canAuthenticate(ALLOWED_AUTHENTICATORS)) {
            BiometricManager.BIOMETRIC_SUCCESS -> true
            else -> false
        }
    }

    fun statusLabel(context: Context): String {
        val mgr = BiometricManager.from(context)
        return when (mgr.canAuthenticate(ALLOWED_AUTHENTICATORS)) {
            BiometricManager.BIOMETRIC_SUCCESS -> context.getString(R.string.biometric_status_ready)
            BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED -> context.getString(R.string.biometric_status_none_enrolled)
            BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE,
            BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE -> context.getString(R.string.biometric_status_no_hardware)
            BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED -> context.getString(R.string.biometric_status_update)
            else -> context.getString(R.string.biometric_status_unavailable)
        }
    }

    /**
     * Shows the system biometric sheet. [onSuccess] runs on main thread after auth.
     * Does not touch network or local DB.
     */
    fun prompt(
        activity: FragmentActivity,
        title: String = activity.getString(R.string.biometric_prompt_title),
        subtitle: String = activity.getString(R.string.biometric_prompt_subtitle),
        onSuccess: () -> Unit,
        onError: (String) -> Unit = {},
        onCancel: () -> Unit = {},
    ) {
        if (!canAuthenticate(activity)) {
            onError(statusLabel(activity))
            return
        }
        val executor = ContextCompat.getMainExecutor(activity)
        val prompt = BiometricPrompt(
            activity,
            executor,
            object : BiometricPrompt.AuthenticationCallback() {
                override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) {
                    markUnlocked()
                    onSuccess()
                }

                override fun onAuthenticationError(errorCode: Int, errString: CharSequence) {
                    if (errorCode == BiometricPrompt.ERROR_USER_CANCELED ||
                        errorCode == BiometricPrompt.ERROR_NEGATIVE_BUTTON ||
                        errorCode == BiometricPrompt.ERROR_CANCELED
                    ) {
                        onCancel()
                    } else {
                        onError(errString.toString())
                    }
                }

                override fun onAuthenticationFailed() {
                    // Wrong finger — system keeps sheet open; no-op.
                }
            }
        )
        val info = BiometricPrompt.PromptInfo.Builder()
            .setTitle(title)
            .setSubtitle(subtitle)
            .setAllowedAuthenticators(ALLOWED_AUTHENTICATORS)
            .build()
        prompt.authenticate(info)
    }
}
