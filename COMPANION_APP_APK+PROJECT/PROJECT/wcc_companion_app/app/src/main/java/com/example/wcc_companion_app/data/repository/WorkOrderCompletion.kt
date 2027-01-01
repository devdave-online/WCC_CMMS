package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.remote.models.WorkOrderTasks
import java.time.Duration
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter

/**
 * CA-55: what completing a work order takes, checked on the phone the way the server checks it
 * (inc/workorders.php wcc_wo_completion_refusal, same order): started, every task ticked, and a note.
 *
 * Faster than the tasks' minutes is no longer refused (David 19 Dec 2026, plan wo-learning-time-plan.md: "Warn and ask
 * reason", "Yes, warn here too"): the technician gives a short reason and the order goes. Until the web's contract
 * takes that reason, the server still refuses such a Complete and the phone shows its answer. An order whose tasks
 * have no minutes (still being measured) has no time check at all.
 */
object WorkOrderCompletion {

    enum class Problem { NOT_STARTED, TASKS_OPEN, FAST_REASON, NOTES_REQUIRED }

    data class Refusal(val problem: Problem, val actualMins: Int = 0, val expectedMins: Int = 0)

    /** Finished sooner than the tasks' minutes: [actualMins] whole minutes so far (rounded down), [expectedMins]. */
    data class Fast(val actualMins: Int, val expectedMins: Int)

    /** [elapsedSecs] from the start to now; null when the phone cannot tell, and then the server alone judges the time. */
    fun fast(tasks: List<WoTask>, elapsedSecs: Long?): Fast? {
        val expected = WorkOrderTasks.expectedMinutes(tasks)
        if (elapsedSecs == null || expected <= 0 || elapsedSecs >= expected * 60L) return null
        return Fast(actualMins = (elapsedSecs / 60).toInt(), expectedMins = expected)
    }

    /** [fastReason]: why it went faster than the tasks' minutes; needed only then. */
    fun check(
        started: Boolean,
        tasks: List<WoTask>,
        done: Set<Int>,
        elapsedSecs: Long?,
        notes: String,
        fastReason: String = "",
    ): Refusal? {
        if (!started) return Refusal(Problem.NOT_STARTED)
        if (tasks.any { it.index !in done }) return Refusal(Problem.TASKS_OPEN)
        fast(tasks, elapsedSecs)?.let { f ->
            if (fastReason.isBlank()) return Refusal(Problem.FAST_REASON, f.actualMins, f.expectedMins)
        }
        if (notes.isBlank()) return Refusal(Problem.NOTES_REQUIRED)
        return null
    }

    private val SQL = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")

    /**
     * Seconds from a start the server wrote ("2026-11-11 14:02:00", plant time) to [now]; null when unreadable or in the
     * future (a clock the phone cannot trust - the server decides then).
     */
    fun elapsedSecs(startedAt: String?, now: LocalDateTime): Long? {
        val raw = startedAt?.trim()?.replace('T', ' ')?.take(19) ?: return null
        val start = runCatching { LocalDateTime.parse(raw, SQL) }.getOrNull() ?: return null
        val secs = Duration.between(start, now).seconds
        return secs.takeIf { it >= 0 }
    }

    /** The plant-time stamp of a start made on the phone, in the server's own form. */
    fun stamp(now: LocalDateTime): String = now.format(SQL)
}
