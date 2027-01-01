package com.example.wcc_companion_app.data.remote

import okhttp3.Cookie
import okhttp3.CookieJar
import okhttp3.HttpUrl

/**
 * Companion CA-25: a cookie store that behaves like a browser's - one cookie per (name, domain, path),
 * the LATEST value wins, expired ones are dropped, and a request only gets the cookies that match it.
 *
 * The old store kept "the list of cookies the last reply set" per host and sent that list as-is.
 * The server's sign-in sets the session cookie TWICE in one reply - PHP starts a session (id A),
 * then the successful sign-in issues a fresh id (B) - so the store held [A, B] and every following
 * request sent "PHPSESSID=A; PHPSESSID=B". PHP reads the first: A, the discarded pre-sign-in
 * session. The app looked signed out (401 on the session endpoints - team list, toolings) until a
 * later sign-in happened to leave a single cookie. Seen in the server log 2026-10-21 (CA-28).
 *
 * In memory only, like the old one: a new process signs in again on its first sync.
 */
class MergingCookieJar(
    private val clock: () -> Long = System::currentTimeMillis,
    /** CA-12: true on a paired phone - its requests carry the device key and NO session cookie (spec 6). */
    private val quiet: () -> Boolean = { false },
) : CookieJar {

    private val store = LinkedHashMap<String, Cookie>()   // key: name | domain | path

    private fun key(c: Cookie) = "${c.name}|${c.domain}|${c.path}"

    @Synchronized
    override fun saveFromResponse(url: HttpUrl, cookies: List<Cookie>) {
        if (quiet()) { store.clear(); return }
        val now = clock()
        for (c in cookies) {
            val k = key(c)
            store.remove(k)                                // a newer value replaces (and re-orders) the old one
            if (c.expiresAt > now) store[k] = c            // Max-Age=0 / a past Expires = deletion
        }
    }

    @Synchronized
    override fun loadForRequest(url: HttpUrl): List<Cookie> {
        if (quiet()) { store.clear(); return emptyList() }
        val now = clock()
        store.values.removeAll { it.expiresAt <= now }
        return store.values.filter { it.matches(url) }
    }

    /**
     * CA-22: signing out forgets the session. It stayed in memory, and the next person signing in with a password
     * reached PPR / PPCL with the previous person's session (the app's own sign-in never replaced it) - a checklist
     * would have been registered under the wrong name. A paired phone sends no cookie and was not affected.
     */
    @Synchronized
    fun clear() = store.clear()
}
