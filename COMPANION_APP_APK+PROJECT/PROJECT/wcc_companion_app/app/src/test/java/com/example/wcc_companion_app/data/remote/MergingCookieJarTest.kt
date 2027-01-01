package com.example.wcc_companion_app.data.remote

import okhttp3.Cookie
import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-25: the server's sign-in sets PHPSESSID twice in one reply (session start, then the fresh id of the
 * signed-in session). The app must keep only the second, or it looks signed out (401) right after signing in.
 */
class MergingCookieJarTest {

    private val login = "https://localhost:9443/login.php".toHttpUrl()
    private val api = "https://localhost:9443/api/get_team.php?role=technical".toHttpUrl()
    private var now = System.currentTimeMillis()   // Cookie.parse stamps Max-Age from the real clock
    private val jar = MergingCookieJar(clock = { now })

    private fun cookie(header: String, url: okhttp3.HttpUrl = login) = Cookie.parse(url, header)!!

    /** CA-22: after signing out, the next person must not reach the server with the previous person's session. */
    @Test fun signingOutForgetsTheSession() {
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=engineersSession; path=/")))
        jar.clear()
        assertTrue(jar.loadForRequest(api).isEmpty())
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=techniciansSession; path=/")))
        assertEquals(listOf("techniciansSession"), jar.loadForRequest(api).map { it.value })
    }

    @Test fun theSignInsSecondSessionIdIsTheOneSent() {
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=preSignIn; path=/; HttpOnly"), cookie("PHPSESSID=signedIn; path=/; HttpOnly")))
        val sent = jar.loadForRequest(api)
        assertEquals(1, sent.size)
        assertEquals("signedIn", sent.single().value)
    }

    @Test fun aLaterReplyThatSetsAnotherCookieKeepsTheSession() {
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=signedIn; path=/")))
        jar.saveFromResponse(api, listOf(cookie("wcc_lang=en; path=/", api)))      // the old store dropped PHPSESSID here
        val sent = jar.loadForRequest(api).associate { it.name to it.value }
        assertEquals(mapOf("PHPSESSID" to "signedIn", "wcc_lang" to "en"), sent)
    }

    @Test fun expiredAndDeletedCookiesAreNotSent() {
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=signedIn; path=/"), cookie("short=1; path=/; Max-Age=60")))
        now += 61_000
        assertEquals(listOf("PHPSESSID"), jar.loadForRequest(api).map { it.name })
        jar.saveFromResponse(login, listOf(cookie("PHPSESSID=deleted; path=/; Max-Age=0")))   // sign-out deletes it
        assertTrue(jar.loadForRequest(api).isEmpty())
    }

    @Test fun aCookieOnlyGoesWhereItMatches() {
        jar.saveFromResponse(login, listOf(cookie("module=ppr; path=/_mes")))
        assertTrue(jar.loadForRequest(api).isEmpty())
        assertEquals(1, jar.loadForRequest("https://localhost:9443/_mes/ppr/api/ppr/shifts.php".toHttpUrl()).size)
    }
}
