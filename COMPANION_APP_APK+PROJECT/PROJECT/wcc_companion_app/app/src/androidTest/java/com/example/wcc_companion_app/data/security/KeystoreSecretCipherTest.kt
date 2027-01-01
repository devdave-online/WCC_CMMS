package com.example.wcc_companion_app.data.security

import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Test
import org.junit.runner.RunWith
import java.security.KeyStore

/** CA-10 on a real Android Keystore (its own alias, so the app's saved sign-in is never touched). */
@RunWith(AndroidJUnit4::class)
class KeystoreSecretCipherTest {

    private val alias = "wcc_test_cipher_ca10"

    @After fun dropTestKey() {
        KeyStore.getInstance("AndroidKeyStore").apply { load(null) }.deleteEntry(alias)
    }

    @Test fun sealsAndOpens() {
        val c = KeystoreSecretCipher(alias)
        val sealed = c.encrypt("s3cret! ăîșț")
        assertFalse(sealed.contains("s3cret"))
        assertEquals("s3cret! ăîșț", c.decrypt(sealed))
        assertEquals("s3cret! ăîșț", KeystoreSecretCipher(alias).decrypt(sealed))   // a new run, same key
    }

    @Test fun everySealHasItsOwnIv() {
        val c = KeystoreSecretCipher(alias)
        assertNotEquals(c.encrypt("same"), c.encrypt("same"))
    }

    @Test fun anAlteredOrForeignValueDoesNotOpen() {
        val c = KeystoreSecretCipher(alias)
        val sealed = c.encrypt("s3cret!")
        val parts = sealed.split(':')
        val flipped = parts[2].let { (if (it[0] == 'A') 'B' else 'A') + it.substring(1) }
        assertNull(c.decrypt(parts[0] + ":" + parts[1] + ":" + flipped))   // the GCM tag catches it
        assertNull(c.decrypt("not-a-seal"))
        assertNull(c.decrypt("s3cret!"))                                    // an old plain value is not a seal
    }

    @Test fun aLostKeyMeansSignInAgain() {
        val sealed = KeystoreSecretCipher(alias).encrypt("s3cret!")
        dropTestKey()
        assertNull(KeystoreSecretCipher(alias).decrypt(sealed))
    }
}
