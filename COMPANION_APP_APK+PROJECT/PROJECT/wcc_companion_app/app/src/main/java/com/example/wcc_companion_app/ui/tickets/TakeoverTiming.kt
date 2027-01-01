package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.time.temporal.ChronoUnit

/**
 * The take-over start-time rules, kept free of Compose so they can be unit-tested.
 *
 * Mirrors the server's floor in `inc/ticket_report_floor.php`: a take-over may not start in
 * an earlier MINUTE than the ticket was reported (`report_date` + `report_time`), and the
 * server refuses such a start with HTTP 422 rather than clamping it (OP-75). The server has
 * no `created_at` fallback, so neither do we: without a readable report date there is no
 * floor here, exactly as there is none there.
 */
internal object TakeoverTiming {

    /** How far back the start defaults to when the ticket is older than that. */
    const val DEFAULT_LOOKBACK_MINUTES = 30L

    private val DATE_RE = Regex("""^\d{4}-\d{2}-\d{2}$""")
    private val TIME_RE = Regex("""^(\d{1,2}):(\d{2})(?::(\d{2}))?$""")

    /**
     * The report moment, or null when the ticket carries no readable report date.
     * Like `wcc_ticket_reported_ts()`: a missing or malformed time counts as 00:00:00.
     */
    fun reportedAt(reportDate: String?, reportTime: String?): LocalDateTime? {
        val d = reportDate?.trim().orEmpty()
        if (!DATE_RE.matches(d) || d.startsWith("0000")) return null
        val date = runCatching { LocalDate.parse(d) }.getOrNull() ?: return null
        val t = reportTime?.trim().orEmpty()
        val m = TIME_RE.matchEntire(t) ?: return LocalDateTime.of(date, LocalTime.MIDNIGHT)
        val (h, min, s) = m.destructured
        val time = runCatching {
            LocalTime.of(h.toInt(), min.toInt(), s.ifEmpty { "0" }.toInt())
        }.getOrNull() ?: return null   // shaped like a time but impossible (25:00): no floor
        return LocalDateTime.of(date, time)
    }

    /**
     * The start the form opens with: the LATER of the report moment and now − 30 min, so a
     * freshly reported ticket does not submit straight into a guaranteed refusal. Never
     * after [end] (a report time in the future must not produce a negative duration).
     */
    fun defaultStart(now: LocalDateTime, reportedAt: LocalDateTime?, end: LocalDateTime): LocalDateTime {
        val lookback = now.minusMinutes(DEFAULT_LOOKBACK_MINUTES)
        val floored = if (reportedAt != null && reportedAt.isAfter(lookback)) reportedAt else lookback
        return if (floored.isAfter(end)) end else floored
    }

    /** True when [start] lies in an earlier minute than the report: the server would refuse it. */
    fun startsBeforeReport(start: LocalDateTime, reportedAt: LocalDateTime?): Boolean =
        reportedAt != null &&
            start.truncatedTo(ChronoUnit.MINUTES).isBefore(reportedAt.truncatedTo(ChronoUnit.MINUTES))

    // ── CA-30 / OP-71: a start before the report is accepted as a backfill (inc/ticket_backfill.php) ──

    /** How a start before the report is sent: move the report time to the start, or keep it and flag the entry. */
    enum class BackfillMode(val wire: String) { CORRECT_REPORT("correct_report"), BACKFILL("backfill") }

    const val REASON_MAX = 200

    sealed interface StartCheck {
        data object Ok : StartCheck
        /** Before the report minute: the form must ask how ([BackfillMode]) and why (a reason). */
        data object NeedsBackfill : StartCheck
        /** The machine's limit is "not before its previous close", and the start is earlier: refused. */
        data class BeforePreviousClose(val ticketId: String?, val closedAt: LocalDateTime) : StartCheck
    }

    /**
     * The server's checks, offline too. [limitEffective] and the last close come from the cached machine
     * (GET /api/v1/equipment: start_limit_effective, last_close). The server's "previous close" is the latest
     * close at or before THIS ticket's report (ticket_backfill.php:103-111) while last_close is the machine's
     * latest overall - so the phone blocks only when that close is at or before the report (then they are the
     * same); otherwise it lets the server decide. Minute precision, as the server compares (line 130).
     */
    fun check(
        start: LocalDateTime,
        reportedAt: LocalDateTime?,
        limitEffective: String?,
        lastCloseTicket: String?,
        lastCloseAt: LocalDateTime?,
    ): StartCheck {
        val s = start.truncatedTo(ChronoUnit.MINUTES)
        if (limitEffective == "prev_close" && lastCloseAt != null &&
            (reportedAt == null || !lastCloseAt.isAfter(reportedAt)) &&
            s.isBefore(lastCloseAt.truncatedTo(ChronoUnit.MINUTES))
        ) return StartCheck.BeforePreviousClose(lastCloseTicket, lastCloseAt)
        return if (startsBeforeReport(start, reportedAt)) StartCheck.NeedsBackfill else StartCheck.Ok
    }

    /** 1-200 characters after trimming, as the server requires. */
    fun reasonValid(reason: String): Boolean = reason.trim().length in 1..REASON_MAX

    /** The phone's own refusal, worded like the server's (ticket.backfill.before_previous_close). */
    fun previousCloseMessage(c: StartCheck.BeforePreviousClose): String {
        val at = c.closedAt.format(DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm"))
        val from = c.closedAt.format(TIME_ONLY)
        return c.ticketId?.let { ModuleText.s(R.string.ui_tkt_prev_close, it, at, from) }
            ?: ModuleText.s(R.string.ui_tkt_prev_close_no_ticket, at, from)
    }

    /** A server timestamp 'Y-m-d H:i:s' (closed_at), or null. */
    fun parseServerTime(s: String?): LocalDateTime? =
        s?.trim()?.takeIf { it.length >= 16 }?.let { runCatching { LocalDateTime.parse(it.take(19).replace(' ', 'T')) }.getOrNull() }

    /** The report moment as the refusal message shows it: the time, plus the date when it isn't [today]. */
    fun label(reportedAt: LocalDateTime, today: LocalDate): String =
        reportedAt.format(if (reportedAt.toLocalDate() == today) TIME_ONLY else DATE_AND_TIME)

    private val TIME_ONLY: DateTimeFormatter = DateTimeFormatter.ofPattern("HH:mm")
    private val DATE_AND_TIME: DateTimeFormatter = DateTimeFormatter.ofPattern("dd MMM HH:mm")
}
