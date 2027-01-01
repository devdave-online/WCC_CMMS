package com.example.wcc_companion_app.data.remote

import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Request
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test

/**
 * Who each request is from (CA-12), and CA-96: a request that names its own device key (ending the pairing of
 * a key this phone no longer uses) keeps that key, carries nothing else, and its refusal leaves this phone's
 * own pairing alone. A real OkHttp client; the last step answers instead of the network.
 */
class AuthHeadersTest {

    private val newKey = "WCD-17-" + "0123456789abcdef".repeat(3)
    private val oldKey = "WCD-16-" + "fedcba9876543210".repeat(3)

    private var device: String? = null
    private var revoked = 0
    private var code = 200
    private var body = "{}"
    private val sent = mutableListOf<Request>()

    private val client = OkHttpClient.Builder()
        .addInterceptor(AuthHeaders.interceptor({ device }, { "api-key" }, { "technician001" to "pw" }, { revoked++ }))
        .addInterceptor { chain ->
            sent += chain.request()
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(code).message("-")
                .body(body.toResponseBody("application/json".toMediaType())).build()
        }
        .build()

    private fun call(ownKey: String? = null): Request {
        val b = Request.Builder().url("https://wcc.plant.local/api/companion/unpair.php")
        ownKey?.let { b.header(AuthHeaders.DEVICE, it) }
        client.newCall(b.build()).execute().close()
        return sent.last()
    }

    @Test fun aPairedPhoneSendsItsKeyAlone() {
        device = newKey
        val r = call()
        assertEquals(newKey, r.header(AuthHeaders.DEVICE))
        assertNull(r.header("Authorization"))
        assertNull(r.header("X-API-Key"))
    }

    @Test fun aPhoneNotPairedSendsItsSignIn() {
        val r = call()
        assertNull(r.header(AuthHeaders.DEVICE))
        assertEquals("api-key", r.header("X-API-Key"))
        assertNotNull(r.header("Authorization"))
    }

    @Test fun aRequestNamingItsOwnKeyKeepsThatKeyAlone() {
        device = newKey                                                  // paired again: the old key is ended
        val r = call(ownKey = oldKey)
        assertEquals(listOf(oldKey), r.headers(AuthHeaders.DEVICE))
        assertNull(r.header("Authorization"))
        assertNull(r.header("X-API-Key"))
        device = null                                                    // after Sign Out: no password goes along
        val s = call(ownKey = oldKey)
        assertEquals(listOf(oldKey), s.headers(AuthHeaders.DEVICE))
        assertNull(s.header("Authorization"))
        assertNull(s.header("X-API-Key"))
    }

    @Test fun itsRefusalLeavesThisPhonesPairingAlone() {
        device = newKey
        code = 401; body = """{"error":"This device is not paired, or its pairing was revoked."}"""
        call(ownKey = oldKey)
        assertEquals("the old key's 401 is not this phone's", 0, revoked)
        call()
        assertEquals("this phone's own 401 still is", 1, revoked)
    }
}
