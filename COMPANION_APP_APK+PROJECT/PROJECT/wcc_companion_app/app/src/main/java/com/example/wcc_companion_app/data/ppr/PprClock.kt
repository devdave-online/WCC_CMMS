package com.example.wcc_companion_app.data.ppr

import java.time.LocalDateTime
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter

/**
 * CA-21: PPR's "now" is the SERVER's wall clock - which hours may be filled, the backfilled flag, the close time
 * (WORKBLOCK_API.md 7.4: the phone's clock is never read by the server). Every logs answer carries `serverNow`
 * ("Y-m-d H:i:s", server wall time, no zone); the app keeps the difference to the phone's own clock and moves
 * on from there, so "now" stays right offline.
 */
object PprClock {

    private val TS: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

    /** server wall time (read as if UTC) minus phone epoch time; null until a logs answer was seen. */
    @Volatile var offsetMs: Long? = null
        private set

    /** From a logs answer's serverNow. Returns false when it does not parse (the offset is kept as it was). */
    fun observe(serverNow: String?, phoneNowMs: Long = System.currentTimeMillis()): Boolean {
        val wall = serverNow?.trim()?.let { runCatching { LocalDateTime.parse(it, TS) }.getOrNull() } ?: return false
        offsetMs = wall.toInstant(ZoneOffset.UTC).toEpochMilli() - phoneNowMs
        return true
    }

    /** Restores an offset kept from an earlier run (the phone may be offline now). */
    fun restore(offset: Long?) { if (offset != null) offsetMs = offset }

    /** Now on the server's wall clock, or null when the app has never heard the server's time. */
    fun now(phoneNowMs: Long = System.currentTimeMillis()): LocalDateTime? =
        offsetMs?.let { LocalDateTime.ofEpochSecond(Math.floorDiv(phoneNowMs + it, 1000L), 0, ZoneOffset.UTC) }

    fun format(t: LocalDateTime): String = t.format(TS)
}
