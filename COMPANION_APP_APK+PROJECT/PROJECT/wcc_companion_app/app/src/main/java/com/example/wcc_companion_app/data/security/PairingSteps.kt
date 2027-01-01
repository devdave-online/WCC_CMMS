package com.example.wcc_companion_app.data.security

/**
 * CA-12 / X-12: pairing in three steps, so a code the server refuses changes nothing.
 *
 * - [begin] seals the device key and points the app at the code's server. The saved password stays.
 * - [confirm] runs once the server accepted the key: only now is the password dropped (David: "after
 *   that only keep the secret key on device").
 * - [abandon] runs when the server refused the key or could not be reached: the key is forgotten and the
 *   server address goes back to what it was. The person is still signed in as before - on a phone that was
 *   already paired, with its own key again (CA-96).
 *
 * The step in progress is kept on disk, so a pairing cut short (the app killed mid-check) is undone at the
 * next start by [recoverInterrupted] - never left half-done with both a key and a password.
 */
class PairingSteps(
    private val device: PairedDevice,
    private val signIn: SavedSignIn,
    private val kv: SavedSignIn.Kv,
) {
    fun isPending(): Boolean = kv.get(PENDING) != null

    /** False when the Keystore could not seal the key (nothing changed). [serverUrl] is already normalized. */
    @Synchronized
    fun begin(serverUrl: String, token: String): Boolean {
        if (isPending()) abandon()
        // CA-96: on a phone that is already paired, its key is set aside (still sealed) until the server answers
        kv.put(mapOf(PENDING to "1", URL_BEFORE to kv.get(SERVER_URL), KEY_BEFORE to device.sealed()))
        if (!device.save(token)) {
            kv.put(mapOf(PENDING to null, URL_BEFORE to null, KEY_BEFORE to null))
            return false
        }
        kv.put(mapOf(SERVER_URL to serverUrl))
        return true
    }

    /**
     * The server accepted the new key. Returns the key it replaced (CA-96), so the server can be told to end
     * that pairing; null on a first pairing or when the same key was paired again.
     */
    @Synchronized
    fun confirm(): String? {
        if (!isPending()) return null
        val replaced = kv.get(KEY_BEFORE)?.let { device.open(it) }
        signIn.clear()
        kv.put(mapOf(API_KEY to null, PENDING to null, URL_BEFORE to null, KEY_BEFORE to null))
        return replaced?.takeIf { it != device.token() }
    }

    /** The new key is forgotten; a phone that was already paired gets its own key back (CA-96). */
    @Synchronized
    fun abandon() {
        if (!isPending()) return
        device.restore(kv.get(KEY_BEFORE))
        kv.put(mapOf(SERVER_URL to kv.get(URL_BEFORE), PENDING to null, URL_BEFORE to null, KEY_BEFORE to null))
    }

    /** At start: a pairing the app did not finish is undone. */
    fun recoverInterrupted() = abandon()

    companion object {
        const val SERVER_URL = "server_url"
        const val API_KEY = "api_key"
        const val PENDING = "pairing_pending"
        const val URL_BEFORE = "pairing_url_before"
        const val KEY_BEFORE = "pairing_key_before"
    }
}
