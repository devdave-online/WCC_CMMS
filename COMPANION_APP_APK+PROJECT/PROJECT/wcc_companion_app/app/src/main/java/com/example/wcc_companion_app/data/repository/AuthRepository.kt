package com.example.wcc_companion_app.data.repository

import android.content.Context
import com.example.wcc_companion_app.data.remote.ServerAddress
import com.example.wcc_companion_app.data.security.KeystoreSecretCipher
import com.example.wcc_companion_app.data.security.PairedDevice
import com.example.wcc_companion_app.data.security.PairingSteps
import com.example.wcc_companion_app.data.security.SavedSignIn
import com.example.wcc_companion_app.data.sync.queueOwner
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class AuthRepository @Inject constructor(
    @ApplicationContext context: Context
) {
    private val prefs = context.getSharedPreferences("wcc_prefs", Context.MODE_PRIVATE)

    fun saveApiKey(key: String) {
        prefs.edit().putString("api_key", key).apply()
    }

    fun getApiKey(): String? {
        return prefs.getString("api_key", null)
    }

    fun saveServerUrl(url: String) {
        prefs.edit().putString("server_url", url).apply()
    }

    fun getServerUrl(): String? {
        val saved = prefs.getString("server_url", "")
        // CA-06: an address saved before HTTPS-only is upgraded once, in place
        val upgraded = ServerAddress.upgradeSaved(saved)
        if (upgraded != saved) prefs.edit().putString("server_url", upgraded).apply()
        return upgraded
    }

    private val prefsKv = object : SavedSignIn.Kv {
        override fun get(key: String): String? = prefs.getString(key, null)
        override fun put(values: Map<String, String?>) {
            val e = prefs.edit()
            values.forEach { (k, v) -> if (v == null) e.remove(k) else e.putString(k, v) }
            e.apply()
        }
    }

    /** CA-10: the password is kept only sealed by the Android Keystore (data/security/SavedSignIn.kt). */
    private val savedSignIn = SavedSignIn(prefsKv, KeystoreSecretCipher())

    /** CA-12 / X-12: a paired phone keeps only its sealed device key (data/security/PairedDevice.kt). */
    private val pairedDevice = PairedDevice(prefsKv, KeystoreSecretCipher(PairedDevice.KEY_ALIAS))

    fun setCredentials(user: String, pass: String) = savedSignIn.save(user, pass)

    fun getCredentials(): Pair<String, String>? = savedSignIn.read()

    /** CA-12: the device key when this phone is paired; every request then sends X-WCC-Device instead of a password. */
    fun deviceToken(): String? = pairedDevice.token()

    fun isPaired(): Boolean = deviceToken() != null

    private val pairing = PairingSteps(pairedDevice, savedSignIn, prefsKv).also { it.recoverInterrupted() }

    /**
     * CA-12 / X-12: start pairing this phone (data/security/PairingSteps.kt). The key is sealed; the password
     * stays until the server accepts the key ([confirmPairing]), or the pairing is undone ([abandonPairing]).
     * False when the Keystore could not seal it (nothing changed).
     */
    fun pair(serverUrl: String, token: String): Boolean =
        pairing.begin(ServerAddress.normalize(serverUrl), token)

    /**
     * The server accepted the key: the phone now keeps only the device key, no password. Returns the key this
     * pairing replaced on a phone that was already paired (CA-96), for the server to end that pairing.
     */
    fun confirmPairing(): String? {
        val replaced = pairing.confirm()
        _pairingLost.value = false
        return replaced
    }

    /** The server refused the key, or could not be reached: forget it; the phone is as it was before. */
    fun abandonPairing() {
        pairing.abandon()
        _pairingLost.value = false
    }

    /** CA-12: true once the server said this phone's pairing is gone (unknown or revoked key). The UI asks to pair again. */
    private val _pairingLost = kotlinx.coroutines.flow.MutableStateFlow(false)
    val pairingLost: kotlinx.coroutines.flow.StateFlow<Boolean> = _pairingLost

    /** The server refused the device key (401 "not paired, or its pairing was revoked"): forget it. */
    fun onPairingRevoked() {
        if (pairing.isPending()) return        // the pair screen is checking this key; it reports the refusal itself
        if (pairedDevice.token() == null) return
        pairedDevice.clear()
        _pairingLost.value = true
    }

    fun pairingLostSeen() { _pairingLost.value = false }

    /** Whether any request can be authenticated: a paired device key, or (until pairing) the saved sign-in. */
    fun canAuthenticate(): Boolean = isPaired() || getCredentials() != null

    /**
     * Who is signed in, for the queue's owner (CA-11): the saved user name, or - on a paired phone, which keeps
     * no password - the user name its /me answer cached.
     */
    fun signedInUser(): String? = getCredentials()?.first ?: if (isPaired()) getCachedUsername() else null

    /** Returns true if we have stored credentials (or a paired device key) + server URL (auto-login candidate) */
    fun hasSession(): Boolean {
        return canAuthenticate() && !getServerUrl().isNullOrBlank()
    }

    fun logout() {
        // CA-55 (web X-09 step 13): what this person leaves unsent is marked so when it is sent at their next sign-in
        queueOwner()?.let { prefs.edit().putLong(LEFT_UNSENT_AT + it, System.currentTimeMillis()).apply() }
        prefs.edit().remove("api_key").remove("me_permissions")
            .remove(PairingSteps.PENDING).remove(PairingSteps.URL_BEFORE).apply()
        savedSignIn.clear()
        pairedDevice.clear()           // CA-12: signing out on a paired phone forgets its key; pair again to return
        _granted.value = null          // the next person's rights come from their own /me
    }

    /** When [owner] last signed out on this phone (0: never) - their queued work from before it was left unsent. */
    fun signedOutAt(owner: String?): Long = owner?.let { prefs.getLong(LEFT_UNSENT_AT + it, 0L) } ?: 0L

    // ── Theme hard-lock (local only; survives restarts; not cleared on logout) ──

    fun isDarkTheme(): Boolean = prefs.getBoolean("theme_dark", false)

    fun setDarkTheme(dark: Boolean) {
        prefs.edit().putBoolean("theme_dark", dark).apply()
    }

    fun toggleDarkTheme(): Boolean {
        val next = !isDarkTheme()
        setDarkTheme(next)
        return next
    }

    // ── Locale hard-lock (local only; survives restarts; not cleared on logout) ──

    fun getAppLocaleTag(): String = prefs.getString("app_locale", "en") ?: "en"

    companion object {
        private const val LEFT_UNSENT_AT = "left_unsent_at:"

        /** The picked language for code that runs before injection (MainActivity.attachBaseContext, CA-17). */
        fun storedLocaleTag(context: Context): String =
            context.getSharedPreferences("wcc_prefs", Context.MODE_PRIVATE).getString("app_locale", "en") ?: "en"
    }

    fun setAppLocaleTag(tag: String) {
        prefs.edit().putString("app_locale", tag).apply()
    }

    // ── Floor prefs (local only; survive restarts; not cleared on logout) ──

    fun isHapticsEnabled(): Boolean = prefs.getBoolean("haptics_enabled", true)

    fun setHapticsEnabled(enabled: Boolean) {
        prefs.edit().putBoolean("haptics_enabled", enabled).apply()
        // Keep process-wide gate in sync for call sites that only pass Context sometimes.
        com.example.wcc_companion_app.ui.components.WccHaptics.setEnabled(enabled)
    }

    /**
     * The module the rail and theme are in (WccModule code). Device-local like the web
     * launcher's localStorage `wcc-module` ("Locked to device"); survives sign-out.
     */
    fun getSelectedModuleCode(): String? =
        prefs.getString("selected_module", null)?.takeIf { it.isNotBlank() }

    fun setSelectedModuleCode(code: String) {
        prefs.edit().putString("selected_module", code).apply()
    }

    /** Module sounds (DR-01 v2), switchable in Profile next to haptics (grill Q24). OFF until the user
     *  turns them on (David, CA-24 grill 2026-10-21); anyone who already set the switch keeps their choice. */
    fun isSoundEnabled(): Boolean = prefs.getBoolean("sound_enabled", false)

    fun setSoundEnabled(enabled: Boolean) {
        prefs.edit().putBoolean("sound_enabled", enabled).apply()
        com.example.wcc_companion_app.ui.components.WccSounds.setEnabled(enabled)
    }

    /** Which screen edge the module switcher's circle sits on (grill Q9: a user setting). */
    fun isKnobOnLeft(): Boolean = prefs.getBoolean("knob_bulb_left", true)

    fun setKnobOnLeft(left: Boolean) {
        prefs.edit().putBoolean("knob_bulb_left", left).apply()
    }

    fun getLastRailCategoryId(): String? =
        prefs.getString("last_rail_category_id", null)?.takeIf { it.isNotBlank() }

    fun setLastRailCategoryId(id: String) {
        prefs.edit().putString("last_rail_category_id", id).apply()
    }

    /** Cached identity from last successful GET /me — offline My Shift matching. */
    fun cacheUserIdentity(
        userId: Int?,
        username: String?,
        fullName: String?,
    ) {
        prefs.edit()
            .apply {
                if (userId != null) putInt("cached_user_id", userId) else remove("cached_user_id")
                putString("cached_username", username)
                putString("cached_full_name", fullName)
            }
            .apply()
    }

    fun getCachedUserId(): Int? =
        if (prefs.contains("cached_user_id")) prefs.getInt("cached_user_id", -1).takeIf { it >= 0 }
        else null

    fun getCachedUsername(): String? =
        prefs.getString("cached_username", null)?.takeIf { it.isNotBlank() }

    fun getCachedFullName(): String? =
        prefs.getString("cached_full_name", null)?.takeIf { it.isNotBlank() }

    fun clearCachedUserIdentity() {
        prefs.edit()
            .remove("cached_user_id")
            .remove("cached_username")
            .remove("cached_full_name")
            .apply()
    }

    // ── Biometric app lock (DEVICE LOCAL ONLY — never API / Room / plant DB) ──
    // Preference lives in SharedPreferences on this handset. Enabling it does not
    // change server auth; it only gates opening the already-stored session on-device.

    fun isBiometricLockEnabled(): Boolean = prefs.getBoolean("biometric_lock", false)

    fun setBiometricLockEnabled(enabled: Boolean) {
        prefs.edit().putBoolean("biometric_lock", enabled).apply()
    }

    // ── Open Beta 1.0.0 (local only) ──

    fun isBetaDisclaimerAccepted(): Boolean =
        prefs.getBoolean("ob_1_0_0_disclaimer_ok", false)

    fun setBetaDisclaimerAccepted(accepted: Boolean) {
        prefs.edit().putBoolean("ob_1_0_0_disclaimer_ok", accepted).apply()
    }

    fun isBetaBannerDismissed(): Boolean =
        prefs.getBoolean("ob_1_0_0_banner_dismissed", false)

    fun setBetaBannerDismissed(dismissed: Boolean) {
        prefs.edit().putBoolean("ob_1_0_0_banner_dismissed", dismissed).apply()
    }

    // ── CA-31 / X-11: what this account may do (GET /api/v1/me `permissions`, data/repository/AccountRights.kt) ──

    private fun readGranted(): Set<String>? =
        prefs.getString("me_permissions", null)?.split('\n')?.filter { it.isNotBlank() }?.toSet()

    private val _granted = kotlinx.coroutines.flow.MutableStateFlow(readGranted())

    /** null = not known yet, or a server from before X-11: the app offers the action and the server decides. */
    val granted: kotlinx.coroutines.flow.StateFlow<Set<String>?> = _granted

    /** Kept across restarts so an offline start still knows; a null answer keeps the last known one. */
    fun setGrantedPermissions(perms: Set<String>?) {
        if (perms == null) return
        prefs.edit().putString("me_permissions", perms.sorted().joinToString("\n")).apply()
        _granted.value = perms
    }
}
