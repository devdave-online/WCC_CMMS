package com.example.wcc_companion_app.data.security

/** Seals and opens a secret. On the phone: [KeystoreSecretCipher] (a key that never leaves the Android Keystore). */
interface SecretCipher {
    fun encrypt(plain: String): String
    /** null when the value cannot be opened (the key is gone, or the value was tampered with). */
    fun decrypt(sealed: String): String?
}

/**
 * CA-10: the saved sign-in. The password used to sit in plain text in wcc_prefs. It is now kept only
 * sealed by [cipher], and the user name stays in clear (the queue's owner is read from it).
 *
 * - A password saved before CA-10 is sealed the first time it is read, and the plain copy is removed.
 * - A seal that cannot be opened reads as "no saved sign-in": the person signs in again. Their queued
 *   work stays on the phone (CA-04 / CA-11).
 * - If the Keystore cannot seal a NEW password, it is not saved (never a new plain copy): the
 *   sign-in holds until the app restarts.
 * - Every request reads the credentials, so the opened value is kept in memory; Keystore work
 *   happens once per process, not once per call.
 *
 * David, 2026-10-21: this holds until QR pairing (CA-12); after pairing the phone keeps only its
 * encrypted device key and no password at all (team board X-12).
 */
class SavedSignIn(private val kv: Kv, private val cipher: SecretCipher) {

    /** The few prefs this needs; a null value in [put] removes the key. One [put] = one edit. */
    interface Kv {
        fun get(key: String): String?
        fun put(values: Map<String, String?>)
    }

    @Volatile private var opened: Pair<String, String>? = null

    @Synchronized
    fun save(user: String, pass: String) {
        val sealed = try { cipher.encrypt(pass) } catch (_: Exception) { null }
        kv.put(mapOf(USER to user, PASS_SEALED to sealed, PASS_PLAIN to null))
        opened = user to pass      // this run stays signed in either way; unsealed, it is just not kept on disk
    }

    fun read(): Pair<String, String>? {
        opened?.let { return it }
        return readSlow()
    }

    @Synchronized
    private fun readSlow(): Pair<String, String>? {
        opened?.let { return it }
        val user = kv.get(USER) ?: return null
        val sealed = kv.get(PASS_SEALED)
        if (sealed != null) {
            val pass = cipher.decrypt(sealed) ?: return null
            return (user to pass).also { opened = it }
        }
        val plain = kv.get(PASS_PLAIN) ?: return null
        // saved before CA-10: seal it now and drop the plain copy. If the Keystore fails, leave it as it
        // was (no new exposure) and try again on the next read.
        val nowSealed = try { cipher.encrypt(plain) } catch (_: Exception) { null }
        if (nowSealed != null) kv.put(mapOf(PASS_SEALED to nowSealed, PASS_PLAIN to null))
        return (user to plain).also { if (nowSealed != null) opened = it }
    }

    @Synchronized
    fun clear() {
        kv.put(mapOf(USER to null, PASS_SEALED to null, PASS_PLAIN to null))
        opened = null
    }

    companion object {
        const val USER = "session_user"
        /** The plain password key from before CA-10; only ever read (to migrate) and removed. */
        const val PASS_PLAIN = "session_pass"
        const val PASS_SEALED = "session_pass_sealed"
    }
}
