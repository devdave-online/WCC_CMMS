package com.example.wcc_companion_app.data.security

import com.example.wcc_companion_app.data.security.SavedSignIn.Companion.PASS_PLAIN
import com.example.wcc_companion_app.data.security.SavedSignIn.Companion.PASS_SEALED
import com.example.wcc_companion_app.data.security.SavedSignIn.Companion.USER
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-10: the saved password lived in plain text in wcc_prefs. It is now kept only sealed (the
 * Android Keystore on the phone; a reversible fake here), and old plain copies are sealed on first read.
 */
class SavedSignInTest {

    private class MapKv(val m: MutableMap<String, String> = mutableMapOf()) : SavedSignIn.Kv {
        override fun get(key: String) = m[key]
        override fun put(values: Map<String, String?>) =
            values.forEach { (k, v) -> if (v == null) m.remove(k) else m[k] = v }
    }

    /** Stands in for the Keystore: reversible, counts calls, can be broken. */
    private class FakeCipher(var broken: Boolean = false, var keyLost: Boolean = false) : SecretCipher {
        var opens = 0
        override fun encrypt(plain: String): String {
            if (broken) throw IllegalStateException("keystore unavailable")
            return "v1:" + plain.reversed()
        }
        override fun decrypt(sealed: String): String? {
            opens++
            return if (keyLost || !sealed.startsWith("v1:")) null else sealed.removePrefix("v1:").reversed()
        }
    }

    @Test fun aNewSignInIsKeptSealedNeverPlain() {
        val kv = MapKv()
        SavedSignIn(kv, FakeCipher()).save("technician001", "s3cret!")
        assertFalse("no plain password on disk", kv.m.containsKey(PASS_PLAIN))
        assertNotEquals("s3cret!", kv.m[PASS_SEALED])
        assertFalse(kv.m.values.any { it.contains("s3cret!") })
        // a fresh process (new object, same prefs) opens it again
        assertEquals("technician001" to "s3cret!", SavedSignIn(kv, FakeCipher()).read())
    }

    @Test fun aPasswordSavedBeforeCa10IsSealedOnFirstRead() {
        val kv = MapKv(mutableMapOf(USER to "technician001", PASS_PLAIN to "old-pass"))
        assertEquals("technician001" to "old-pass", SavedSignIn(kv, FakeCipher()).read())
        assertFalse("the plain copy is gone", kv.m.containsKey(PASS_PLAIN))
        assertTrue(kv.m.containsKey(PASS_SEALED))
        assertEquals("technician001" to "old-pass", SavedSignIn(kv, FakeCipher()).read())
    }

    @Test fun aSealThatCannotBeOpenedMeansSignInAgain() {
        val kv = MapKv()
        SavedSignIn(kv, FakeCipher()).save("technician001", "s3cret!")
        assertNull(SavedSignIn(kv, FakeCipher(keyLost = true)).read())        // e.g. the Keystore key is gone
    }

    @Test fun theKeystoreIsOpenedOncePerRunNotPerRequest() {
        val kv = MapKv()
        SavedSignIn(kv, FakeCipher()).save("technician001", "s3cret!")
        val cipher = FakeCipher()
        val s = SavedSignIn(kv, cipher)
        repeat(100) { assertEquals("s3cret!", s.read()!!.second) }           // every request reads it
        assertEquals(1, cipher.opens)
    }

    @Test fun signOutRemovesEverySignInValue() {
        val kv = MapKv(mutableMapOf(PASS_PLAIN to "leftover", "theme_dark" to "true"))
        val s = SavedSignIn(kv, FakeCipher())
        s.save("technician001", "s3cret!")
        s.clear()
        assertNull(s.read())
        assertEquals(setOf("theme_dark"), kv.m.keys)                          // other settings stay
    }

    @Test fun whenTheKeystoreFailsNothingIsSavedInPlainText() {
        val kv = MapKv()
        val s = SavedSignIn(kv, FakeCipher(broken = true))
        s.save("technician001", "s3cret!")
        assertFalse(kv.m.values.any { it.contains("s3cret!") })
        assertEquals("this run stays signed in", "technician001" to "s3cret!", s.read())
        assertNull("the next run signs in again", SavedSignIn(kv, FakeCipher()).read())
    }
}
