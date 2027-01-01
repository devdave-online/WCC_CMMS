package com.example.wcc_companion_app.data.security

import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/**
 * CA-10: AES-256-GCM with a key generated inside the Android Keystore. The key cannot be exported:
 * a copied wcc_prefs file is useless on any other phone, or after the app is reinstalled.
 *
 * The key does not ask for the user's fingerprint, because the background sync must be able to read
 * it. The app's own biometric lock (DeviceBiometricLock) still guards the screen.
 *
 * Sealed format: "v1:" + base64(IV) + ":" + base64(ciphertext + GCM tag).
 */
class KeystoreSecretCipher(private val alias: String = ALIAS) : SecretCipher {

    private fun key(): SecretKey {
        val ks = KeyStore.getInstance(PROVIDER).apply { load(null) }
        (ks.getKey(alias, null) as? SecretKey)?.let { return it }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, PROVIDER)
        gen.init(
            KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build()
        )
        return gen.generateKey()
    }

    override fun encrypt(plain: String): String {
        val c = Cipher.getInstance(TRANSFORMATION)
        c.init(Cipher.ENCRYPT_MODE, key())                       // the Keystore picks a fresh random IV
        val ct = c.doFinal(plain.toByteArray(Charsets.UTF_8))
        return "v1:" + b64(c.iv) + ":" + b64(ct)
    }

    override fun decrypt(sealed: String): String? = try {
        val parts = sealed.split(':')
        if (parts.size != 3 || parts[0] != "v1") null
        else {
            val c = Cipher.getInstance(TRANSFORMATION)
            c.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, unb64(parts[1])))
            String(c.doFinal(unb64(parts[2])), Charsets.UTF_8)
        }
    } catch (_: Exception) {
        null                                                     // key gone, or the value was altered
    }

    private fun b64(b: ByteArray) = Base64.encodeToString(b, Base64.NO_WRAP)
    private fun unb64(s: String) = Base64.decode(s, Base64.NO_WRAP)

    companion object {
        const val ALIAS = "wcc_saved_sign_in_v1"
        private const val PROVIDER = "AndroidKeyStore"
        private const val TRANSFORMATION = "AES/GCM/NoPadding"
    }
}
