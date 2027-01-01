package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.data.remote.models.PprShiftDto
import java.time.Duration
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.LocalTime

/**
 * Which PPR shift is running — the app's copy of `ppr_analytics_current_shift()`
 * (inc/ppr_analytics.php:519). No endpoint serves it (CA-16), so the rule is mirrored:
 * active shifts in clock order (start time, then name), first match wins; a shift crosses
 * midnight when flagged or when it ends at/before it starts; after midnight its business
 * date is the day it started. With nothing running, the web falls back to the first shift
 * with running = false, and so does this.
 */
internal object PprShiftClock {

    data class Current(
        val shift: PprShiftDto,
        val businessDate: LocalDate,
        val running: Boolean,
        /** When the running shift ends; null when nothing is running. */
        val endsAt: LocalDateTime?,
    )

    fun activeInClockOrder(shifts: List<PprShiftDto>): List<PprShiftDto> =
        shifts.filter { it.active != false && parse(it.startTime) != null && parse(it.endTime) != null }
            .sortedWith(compareBy<PprShiftDto>({ parse(it.startTime) }, { it.name.orEmpty() }))

    fun current(shifts: List<PprShiftDto>, now: LocalDateTime): Current? {
        val ordered = activeInClockOrder(shifts)
        val t = now.toLocalTime()
        for (s in ordered) {
            val a = parse(s.startTime)!!
            val b = parse(s.endTime)!!
            val cross = s.crossesMidnight == true || !b.isAfter(a)
            if (cross) {
                if (!t.isBefore(a)) return Current(s, now.toLocalDate(), true, now.toLocalDate().plusDays(1).atTime(b))
                if (t.isBefore(b)) return Current(s, now.toLocalDate().minusDays(1), true, now.toLocalDate().atTime(b))
            } else if (!t.isBefore(a) && t.isBefore(b)) {
                return Current(s, now.toLocalDate(), true, now.toLocalDate().atTime(b))
            }
        }
        val first = ordered.firstOrNull() ?: return null
        return Current(first, now.toLocalDate(), false, null)
    }

    /** "2h 05m", "45m" — whole minutes left, never negative. */
    fun leftLabel(now: LocalDateTime, endsAt: LocalDateTime): String {
        val m = Duration.between(now, endsAt).toMinutes().coerceAtLeast(0)
        return if (m >= 60) "%dh %02dm".format(m / 60, m % 60) else "${m}m"
    }

    /** "06:00" from "06:00:00"; the raw text if it doesn't parse. */
    fun hhmm(s: String?): String = parse(s)?.let { "%02d:%02d".format(it.hour, it.minute) } ?: s.orEmpty()

    private fun parse(s: String?): LocalTime? =
        s?.trim()?.takeIf { it.isNotEmpty() }?.let { runCatching { LocalTime.parse(it) }.getOrNull() }
}
