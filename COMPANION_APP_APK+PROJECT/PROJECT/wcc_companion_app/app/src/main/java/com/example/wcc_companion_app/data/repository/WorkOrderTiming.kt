package com.example.wcc_companion_app.data.repository

import java.time.LocalDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale

/**
 * Work-order step times (plan wo-learning-time-plan.md, David 19 Dec 2026): one clock per order from Start, and each
 * step inside it timed from the previous tick (or the Start) to its own tick - "run per WO, each step inside the wo".
 * Kept in seconds, shown and used as whole minutes rounded UP ("time in seconds is the measured way, rounded up to
 * minutes"). Pure, so it is unit-tested. The server works the seconds out itself from the tick times (CA-104).
 */
object WorkOrderTiming {

    /** Whole minutes, rounded up: 1 s -> 1 min, 60 s -> 1 min, 61 s -> 2 min. Nothing (0 s or less) -> 0. */
    fun minutesUp(secs: Long): Int = if (secs <= 0) 0 else ((secs + 59) / 60).toInt()

    /** The running clock: 0:05, 12:34, 1:02:03. ASCII digits in every language, as the other times on the phone. */
    fun clock(secs: Long): String {
        val s = secs.coerceAtLeast(0)
        val h = s / 3600
        val m = (s % 3600) / 60
        val x = s % 60
        return if (h > 0) String.format(Locale.ROOT, "%d:%02d:%02d", h, m, x)
        else String.format(Locale.ROOT, "%d:%02d", m, x)
    }

    /**
     * Each ticked step's seconds, by its place in the order's list. The ticks are taken in the order they were made:
     * a step runs from the tick before it (or [startMs]) to its own tick, whatever its place in the list. With no
     * known start the first tick only starts the chain. A tick earlier than the one before it (a clock that moved)
     * counts 0, never less.
     */
    fun stepSecs(startMs: Long?, tickedAt: Map<Int, Long>): Map<Int, Long> {
        var prev = startMs
        val out = LinkedHashMap<Int, Long>()
        tickedAt.entries.sortedWith(compareBy({ it.value }, { it.key })).forEach { (index, at) ->
            prev?.let { out[index] = ((at - it) / 1000).coerceAtLeast(0) }
            prev = if (prev == null) at else maxOf(prev!!, at)
        }
        return out
    }

    private val SQL = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

    /** A start the server wrote ("2026-11-11 14:02:00", plant time) as a moment; null when unreadable. */
    fun startMillis(startedAt: String?, zone: ZoneId = ZoneId.systemDefault()): Long? {
        val raw = startedAt?.trim()?.replace('T', ' ')?.take(19) ?: return null
        val start = runCatching { LocalDateTime.parse(raw, SQL) }.getOrNull() ?: return null
        return start.atZone(zone).toInstant().toEpochMilli()
    }

    /**
     * A time the server wrote, as a moment on its clock, measured against its own `server_now` ([nowMs] = that same
     * now): the phone's time zone plays no part. Null when either is missing or unreadable.
     */
    fun moment(text: String?, serverNow: String?, nowMs: Long): Long? {
        val utc = java.time.ZoneOffset.UTC
        val at = startMillis(text, utc) ?: return null
        val now = startMillis(serverNow, utc) ?: return null
        return nowMs - (now - at)
    }
}
