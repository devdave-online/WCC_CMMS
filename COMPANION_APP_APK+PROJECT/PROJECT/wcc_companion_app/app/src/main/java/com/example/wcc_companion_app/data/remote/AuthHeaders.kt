package com.example.wcc_companion_app.data.remote

import okhttp3.Credentials
import okhttp3.Interceptor

/**
 * Who each request is from (CA-12 / X-12): a paired phone sends its device key alone; otherwise the API key
 * and the saved sign-in. Kept apart from Hilt (di/NetworkModule.kt) so a unit test can drive it.
 */
object AuthHeaders {
    const val DEVICE = "X-WCC-Device"

    fun interceptor(
        deviceToken: () -> String?,
        apiKey: () -> String?,
        credentials: () -> Pair<String, String>?,
        onPairingRevoked: () -> Unit,
    ): Interceptor = Interceptor { chain ->
        val original = chain.request()

        // CA-96: a request that names its own device key - ending the pairing of a key this phone no longer
        // uses (Sign Out, pairing again) - goes out as it is: never with this phone's key or password, and its
        // 401 says nothing about this phone's own pairing.
        if (original.header(DEVICE) != null) return@Interceptor chain.proceed(original)

        val requestBuilder = original.newBuilder()

        // CA-12 / X-12: a paired phone proves itself with its device key alone - no password, no API key
        // (docs/COMPANION_APP_CHANGES.md 6; accepted on every endpoint the app calls since 21 Oct).
        val device = deviceToken()
        if (device != null) {
            requestBuilder.header(DEVICE, device)
            val response = chain.proceed(requestBuilder.build())
            // "This device is not paired, or its pairing was revoked": the key is dead - forget it and
            // send the person to pair again. Nothing is retried; queued work stays on the phone.
            if (response.code == 401 &&
                response.peekBody(2048).string().contains("paired", ignoreCase = true)
            ) onPairingRevoked()
            return@Interceptor response
        }

        // 1. Try API Key
        apiKey()?.let { requestBuilder.addHeader("X-API-Key", it) }

        // 2. Try Basic Auth (for initial login or if no API key)
        credentials()?.let { (user, pass) -> requestBuilder.addHeader("Authorization", Credentials.basic(user, pass)) }

        chain.proceed(requestBuilder.build())
    }
}
