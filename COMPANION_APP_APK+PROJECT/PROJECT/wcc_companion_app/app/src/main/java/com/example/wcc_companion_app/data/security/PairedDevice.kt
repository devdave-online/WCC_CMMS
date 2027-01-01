package com.example.wcc_companion_app.data.security

/**
 * CA-12 / X-12: the paired phone's device key, kept only sealed by the Android Keystore - like the saved
 * password (CA-10), but with its own key. Once paired the phone keeps nothing else: no password.
 *
 * Every request then carries `X-WCC-Device: <token>`; the server accepts it everywhere the app goes
 * (OP-80 / X-08, 21 Oct). If the Keystore cannot seal the token, pairing fails and nothing is stored.
 */
class PairedDevice(private val kv: SavedSignIn.Kv, private val cipher: SecretCipher) {

    @Volatile private var opened: String? = null

    /** False when the token could not be sealed (nothing stored). */
    @Synchronized
    fun save(token: String): Boolean {
        val sealed = try { cipher.encrypt(token) } catch (_: Exception) { return false }
        kv.put(mapOf(SEALED to sealed))
        opened = token
        return true
    }

    fun token(): String? {
        opened?.let { return it }
        synchronized(this) {
            opened?.let { return it }
            val sealed = kv.get(SEALED) ?: return null
            return cipher.decrypt(sealed)?.also { opened = it }
        }
    }

    @Synchronized
    fun clear() {
        kv.put(mapOf(SEALED to null))
        opened = null
    }

    /** CA-96: the key as kept on disk (sealed), to set aside while a new pairing is checked. */
    fun sealed(): String? = kv.get(SEALED)

    /** CA-96: puts back a key set aside by [sealed]; null leaves the phone with no key. */
    @Synchronized
    fun restore(sealed: String?) {
        kv.put(mapOf(SEALED to sealed))
        opened = null
    }

    /** CA-96: opens a key set aside by [sealed] without making it this phone's key again. */
    fun open(sealed: String): String? = runCatching { cipher.decrypt(sealed) }.getOrNull()

    companion object {
        const val SEALED = "device_token_sealed"
        const val KEY_ALIAS = "wcc_device_token_v1"
    }
}
