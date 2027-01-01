package com.example.wcc_companion_app.ui.rails

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit

/**
 * CA-27 card facts in plain words (pure, unit-tested): "Today 08:42", "2 h 14 m", "Due tomorrow".
 * Times come from the server's own fields (report_date + report_time, due_date); nothing is guessed.
 * CA-17: the words and units are read in the app's current language on every call.
 */
internal object RailText {
    private val TIME: DateTimeFormatter = DateTimeFormatter.ofPattern("HH:mm")
    private val DAY_TIME: DateTimeFormatter = DateTimeFormatter.ofPattern("dd MMM HH:mm")
    private val DAY: DateTimeFormatter = DateTimeFormatter.ofPattern("dd MMM")

    /** "Today 08:42", "Yesterday 14:20", "18 Oct 07:11"; null when the moment is unknown. */
    fun reported(at: LocalDateTime?, now: LocalDateTime): String? {
        at ?: return null
        val d = at.toLocalDate()
        return when (d) {
            now.toLocalDate() -> ModuleText.s(R.string.ui_rt_today_at, at.format(TIME))
            now.toLocalDate().minusDays(1) -> ModuleText.s(R.string.ui_rt_yesterday_at, at.format(TIME))
            else -> at.format(DAY_TIME)
        }
    }

    /** How long since [at]: "45 m", "2 h 14 m", "3 d 6 h". Null when unknown or in the future. */
    fun openFor(at: LocalDateTime?, now: LocalDateTime): String? {
        at ?: return null
        val min = ChronoUnit.MINUTES.between(at, now)
        if (min < 0) return null
        return when {
            min < 60 -> ModuleText.s(R.string.ui_rt_open_minutes, min)
            min < 24 * 60 -> ModuleText.s(R.string.ui_rt_open_hours_minutes, min / 60, min % 60)
            else -> ModuleText.s(R.string.ui_rt_open_days_hours, min / (24 * 60), (min % (24 * 60)) / 60)
        }
    }

    /** A due / scheduled date: "Today", "Tomorrow", "Yesterday", or "22 Oct". Null when unreadable. */
    fun day(date: String?, today: LocalDate): String? {
        val d = date?.trim()?.take(10)?.let { runCatching { LocalDate.parse(it) }.getOrNull() } ?: return null
        return when (d) {
            today -> ModuleText.s(R.string.ui_rt_today)
            today.plusDays(1) -> ModuleText.s(R.string.ui_rt_tomorrow)
            today.minusDays(1) -> ModuleText.s(R.string.ui_rt_yesterday)
            else -> d.format(DAY)
        }
    }

    /** Plant · line · station, skipping the blanks. */
    fun place(vararg parts: String?): String = parts.filterNot { it.isNullOrBlank() }.joinToString(" · ")

    /** "2.5 h" / "1 h" from estimated hours; null when none. */
    fun hours(h: Double?): String? = h?.takeIf { it > 0 }?.let {
        ModuleText.s(R.string.ui_rt_hours, if (it % 1.0 == 0.0) it.toLong().toString() else "%.1f".format(it))
    }
}
