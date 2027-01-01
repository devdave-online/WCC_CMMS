package com.example.wcc_companion_app.data.security

import com.example.wcc_companion_app.data.remote.MergingCookieJar
import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import okhttp3.Cookie
import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-12 / X-12: pairing per docs/COMPANION_APP_CHANGES.md 6. The code is the web's QR JSON; the token
 * shape is the server's own check (inc/devices.php:19). The phone keeps only the sealed token.
 */
class PairingTest {

    init { EnglishModuleText.install() }

    private val token = "WCD-17-" + "0123456789abcdef".repeat(3)          // 48 lowercase hex

    private fun code(wcc: String = "pair", v: String = "1", url: String = "https://wcc.plant.local", tok: String = token) =
        """{"wcc":"$wcc","v":$v,"url":"$url","token":"$tok"}"""

    @Test fun whatIsWrongIsSaidInPlainWords() {
        fun reason(text: String) = (PairingCode.parse(text) as PairingCode.Parsed.Bad).reason
        assertEquals("Nothing was scanned.", reason(""))
        assertEquals("Set the server address first, or scan the QR code instead.", reason(token))
        assertEquals("This is not a WCC pairing code.", reason("https://example.com"))
        assertEquals("This is not a WCC pairing code.", reason(code(wcc = "login")))
        assertEquals("This pairing code is from a newer WCC version. Update the app.", reason(code(v = "2")))
        assertEquals("The pairing code has no secure (https) server address.", reason(code(url = "http://wcc.plant.local")))
        assertEquals("The pairing code is damaged. Pair again on the web.", reason(code(tok = "WCD-17-abc")))
    }

    @Test fun theWebsQrCodePairs() {
        val r = PairingCode.parse(code())
        assertEquals(PairingCode.Parsed.Ok(PairingCode.Pairing("https://wcc.plant.local", token)), r)
        assertEquals("https://wcc.plant.local",
            (PairingCode.parse(code(url = "https://wcc.plant.local/")) as PairingCode.Parsed.Ok).pairing.serverUrl)
    }

    @Test fun anythingElseIsRefusedWithAReason() {
        assertTrue(PairingCode.parse("") is PairingCode.Parsed.Bad)
        assertTrue(PairingCode.parse("https://example.com") is PairingCode.Parsed.Bad)          // some other QR
        assertTrue(PairingCode.parse(code(wcc = "login")) is PairingCode.Parsed.Bad)
        assertTrue(PairingCode.parse(code(v = "2")) is PairingCode.Parsed.Bad)                 // a newer format
        assertTrue(PairingCode.parse(code(url = "http://wcc.plant.local")) is PairingCode.Parsed.Bad)   // https only (CA-06)
        assertTrue(PairingCode.parse(code(tok = "WCD-17-abc")) is PairingCode.Parsed.Bad)      // damaged
        assertTrue(PairingCode.parse(code(tok = token.uppercase().replace("WCD", "WCD"))) is PairingCode.Parsed.Bad)  // the server wants lowercase hex
        assertTrue(PairingCode.parse(code(tok = "WCD-x7-" + "0".repeat(48))) is PairingCode.Parsed.Bad)          // numeric device id only
    }

    @Test fun aBareTokenPairsWithTheAddressAlreadySet() {
        assertEquals(PairingCode.Parsed.Ok(PairingCode.Pairing("https://wcc.plant.local/api/v1/", token)),
            PairingCode.parse(token, knownServerUrl = "https://wcc.plant.local/api/v1/"))
        assertTrue(PairingCode.parse(token, knownServerUrl = null) is PairingCode.Parsed.Bad)
        assertTrue(PairingCode.parse(token, knownServerUrl = "http://wcc.plant.local") is PairingCode.Parsed.Bad)
    }

    // ── the sealed device key ──

    private class MapKv(val m: MutableMap<String, String> = mutableMapOf()) : SavedSignIn.Kv {
        override fun get(key: String) = m[key]
        override fun put(values: Map<String, String?>) = values.forEach { (k, v) -> if (v == null) m.remove(k) else m[k] = v }
    }
    private class FakeCipher(var broken: Boolean = false) : SecretCipher {
        override fun encrypt(plain: String): String { if (broken) error("keystore"); return "v1:" + plain.reversed() }
        override fun decrypt(sealed: String): String? = if (sealed.startsWith("v1:")) sealed.removePrefix("v1:").reversed() else null
    }

    @Test fun theDeviceKeyIsKeptSealedOnly() {
        val kv = MapKv()
        assertTrue(PairedDevice(kv, FakeCipher()).save(token))
        assertFalse("never in plain text", kv.m.values.any { it.contains(token) })
        assertEquals(token, PairedDevice(kv, FakeCipher()).token())              // a new run opens it
        PairedDevice(kv, FakeCipher()).clear()
        assertNull(PairedDevice(kv, FakeCipher()).token())
    }

    @Test fun whenTheKeystoreFailsPairingFailsAndNothingIsStored() {
        val kv = MapKv()
        assertFalse(PairedDevice(kv, FakeCipher(broken = true)).save(token))
        assertTrue(kv.m.isEmpty())
    }

    // ── the password goes only once the server accepted the key (X-12) ──

    private fun signedIn(kv: MapKv): SavedSignIn = SavedSignIn(kv, FakeCipher()).also {
        it.save("technician001", "pw")
        kv.m[PairingSteps.SERVER_URL] = "https://old.plant.local"
        kv.m[PairingSteps.API_KEY] = "k"
    }
    private fun steps(kv: MapKv, cipher: FakeCipher = FakeCipher()) =
        PairingSteps(PairedDevice(kv, cipher), SavedSignIn(kv, FakeCipher()), kv)

    @Test fun aRefusedCodeLeavesThePhoneAsItWas() {
        val kv = MapKv(); signedIn(kv)
        val s = steps(kv)
        assertTrue(s.begin("https://wcc.plant.local", token))
        assertEquals("the password stays while the server checks", "technician001" to "pw", SavedSignIn(kv, FakeCipher()).read())
        assertEquals("https://wcc.plant.local", kv.m[PairingSteps.SERVER_URL])
        s.abandon()
        assertNull(PairedDevice(kv, FakeCipher()).token())
        assertEquals("technician001" to "pw", SavedSignIn(kv, FakeCipher()).read())
        assertEquals("https://old.plant.local", kv.m[PairingSteps.SERVER_URL])
        assertFalse(s.isPending())
    }

    @Test fun anAcceptedKeyDropsThePassword() {
        val kv = MapKv(); signedIn(kv)
        val s = steps(kv)
        assertTrue(s.begin("https://wcc.plant.local", token))
        s.confirm()
        assertEquals(token, PairedDevice(kv, FakeCipher()).token())
        assertNull(SavedSignIn(kv, FakeCipher()).read())
        assertFalse("no sealed password left on disk", kv.m.containsKey(SavedSignIn.PASS_SEALED))
        assertNull(kv.m[PairingSteps.API_KEY])
        assertEquals("https://wcc.plant.local", kv.m[PairingSteps.SERVER_URL])
        s.abandon()                                                     // nothing pending any more
        assertEquals(token, PairedDevice(kv, FakeCipher()).token())
    }

    @Test fun aPairingCutShortIsUndoneAtTheNextStart() {
        val kv = MapKv(); signedIn(kv)
        assertTrue(steps(kv).begin("https://wcc.plant.local", token))
        steps(kv).recoverInterrupted()                                  // a new run of the app
        assertNull(PairedDevice(kv, FakeCipher()).token())
        assertEquals("technician001" to "pw", SavedSignIn(kv, FakeCipher()).read())
        assertEquals("https://old.plant.local", kv.m[PairingSteps.SERVER_URL])
    }

    @Test fun aKeystoreFailureChangesNothing() {
        val kv = MapKv(); signedIn(kv)
        val before = kv.m.toMap()
        assertFalse(steps(kv, FakeCipher(broken = true)).begin("https://wcc.plant.local", token))
        assertEquals(before, kv.m)
    }

    // ── CA-96: pairing again on a phone that is already paired ──

    private val oldToken = "WCD-16-" + "fedcba9876543210".repeat(3)

    private fun paired(kv: MapKv) {
        assertTrue(PairedDevice(kv, FakeCipher()).save(oldToken))
        kv.m[PairingSteps.SERVER_URL] = "https://old.plant.local"
    }

    @Test fun aRefusedCodeOnAPairedPhoneKeepsItsKey() {
        val kv = MapKv(); paired(kv)
        val s = steps(kv)
        assertTrue(s.begin("https://wcc.plant.local", token))
        assertFalse("the old key is set aside sealed, never in plain text", kv.m.values.any { it.contains(oldToken) })
        s.abandon()
        assertEquals("still paired as before", oldToken, PairedDevice(kv, FakeCipher()).token())
        assertEquals("https://old.plant.local", kv.m[PairingSteps.SERVER_URL])
        assertFalse(s.isPending())
        assertFalse("nothing set aside is left behind", kv.m.containsKey(PairingSteps.KEY_BEFORE))
    }

    @Test fun aPairingCutShortOnAPairedPhoneKeepsItsKey() {
        val kv = MapKv(); paired(kv)
        assertTrue(steps(kv).begin("https://wcc.plant.local", token))
        steps(kv).recoverInterrupted()                                  // a new run of the app
        assertEquals(oldToken, PairedDevice(kv, FakeCipher()).token())
        assertEquals("https://old.plant.local", kv.m[PairingSteps.SERVER_URL])
    }

    @Test fun anAcceptedNewKeyNamesTheOneItReplaced() {
        val kv = MapKv(); paired(kv)
        val s = steps(kv)
        assertTrue(s.begin("https://wcc.plant.local", token))
        assertEquals("the old key, for the server to end its pairing", oldToken, s.confirm())
        assertEquals(token, PairedDevice(kv, FakeCipher()).token())
        assertFalse(kv.m.containsKey(PairingSteps.KEY_BEFORE))
        assertNull("nothing pending: nothing replaced", s.confirm())
    }

    @Test fun aFirstPairingOrTheSameKeyReplacesNothing() {
        val kv = MapKv(); signedIn(kv)
        val s = steps(kv)
        assertTrue(s.begin("https://wcc.plant.local", token))
        assertNull(s.confirm())
        assertTrue(s.begin("https://wcc.plant.local", token))          // the same code scanned again
        assertNull(s.confirm())
        assertEquals(token, PairedDevice(kv, FakeCipher()).token())
    }

    // ── no session cookie on a paired phone (spec 6) ──

    @Test fun aPairedPhoneSendsNoSessionCookie() {
        var paired = false
        val jar = MergingCookieJar(clock = { 0L }, quiet = { paired })
        val url = "https://wcc.plant.local/api/v1/me".toHttpUrl()
        val sid = Cookie.Builder().name("PHPSESSID").value("abc").domain("wcc.plant.local").path("/").build()
        jar.saveFromResponse(url, listOf(sid))
        assertEquals(1, jar.loadForRequest(url).size)
        paired = true
        assertTrue(jar.loadForRequest(url).isEmpty())
        jar.saveFromResponse(url, listOf(sid))
        assertTrue(jar.loadForRequest(url).isEmpty())
        paired = false
        assertTrue("the old session was dropped when pairing began", jar.loadForRequest(url).isEmpty())
    }
}
