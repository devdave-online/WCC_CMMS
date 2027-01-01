package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.data.repository.AuthRepository
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/**
 * Who owns queued work, and when it was done (companion CA-04).
 *
 * The owner is the signed-in account (normalised), so one person's offline work is never sent
 * under the next person's sign-in. "Made at" is on the SERVER's clock: the phone's clock can be
 * off by minutes, and the ticket lifecycle compares phone and PC entries (David 2026-10-20: keep
 * both, show when each was made).
 */
object QueueClock {

    /** server time - phone time, from the last response's Date header; null until measured. */
    @Volatile
    var serverOffsetMs: Long? = null
        private set

    /** Called by the network layer with a response's Date header (RFC 1123). */
    fun observeServerDate(httpDate: String?, phoneNowMs: Long = System.currentTimeMillis()) {
        val server = parseHttpDate(httpDate) ?: return
        serverOffsetMs = server - phoneNowMs
    }

    /** Now, on the server's clock (the phone's own clock until an offset is known). */
    fun serverNow(phoneNowMs: Long = System.currentTimeMillis()): Long = phoneNowMs + (serverOffsetMs ?: 0L)

    /** ISO-8601 UTC, for the X-Client-Made-At header. */
    fun iso(ms: Long): String =
        SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.ROOT).apply { timeZone = TimeZone.getTimeZone("UTC") }.format(Date(ms))

    fun parseHttpDate(s: String?): Long? {
        val t = s?.trim()?.takeIf { it.isNotEmpty() } ?: return null
        return runCatching {
            SimpleDateFormat("EEE, dd MMM yyyy HH:mm:ss zzz", Locale.US).apply { timeZone = TimeZone.getTimeZone("GMT") }.parse(t)?.time
        }.getOrNull()
    }

    /** The account a queued row belongs to: the signed-in username, trimmed and lower-case. */
    fun ownerOf(username: String?): String? = username?.trim()?.lowercase(Locale.ROOT)?.takeIf { it.isNotEmpty() }
}

/** The account the phone's queue belongs to right now, or null when nobody is signed in. */
fun AuthRepository.queueOwner(): String? = QueueClock.ownerOf(signedInUser())   // CA-12: a paired phone has no password
