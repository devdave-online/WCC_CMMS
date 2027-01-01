package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.data.remote.models.WoTask
import com.example.wcc_companion_app.data.remote.models.WoTimingDto

/** What the server knows of an order's ticks: a ticked task's place -> when (null = done, time unknown). */
data class ServerSteps(
    val ticks: Map<Int, Long?>,
    /** The answer carried `timing`: this server keeps each tick, so a task it shows as open really is open. */
    val keepsTicks: Boolean,
) {
    companion object {
        /** [nowMs]: now on the server's clock (QueueClock), the moment `server_now` stands for. */
        fun of(tasks: List<WoTask>, timing: WoTimingDto?, nowMs: Long): ServerSteps {
            val done = tasks.filter { it.done }.associate { it.index to (null as Long?) }
            if (timing == null) return ServerSteps(done, keepsTicks = false)
            val timed = timing.steps.orEmpty().mapNotNull { s ->
                val i = s.task ?: return@mapNotNull null
                WorkOrderTiming.moment(s.ticked_at, timing.server_now, nowMs)?.let { i to it }
            }.toMap()
            return ServerSteps(done + timed, keepsTicks = true)
        }
    }
}

/**
 * CA-104: the ticks of one work order as this phone shows them, and which of them the server already has. A tick made
 * here counts until the server confirmed it; from then on the server's own state counts (another person, or the PC, may
 * have ticked a task or taken a tick back). Nothing ticked here is ever dropped unsent. Pure, so it is unit-tested.
 */
data class WorkOrderSteps(
    val ticked: Set<Int> = emptySet(),
    /** when, on the server's clock in ms - only ticks whose time is known */
    val tickedAt: Map<Int, Long> = emptyMap(),
    /** ticked here and confirmed by the server */
    val confirmed: Set<Int> = emptySet(),
    /** taken back here, not yet confirmed: stays open although the server's copy still has it ticked */
    val takenBack: Set<Int> = emptySet(),
) {
    fun tick(task: Int, at: Long): WorkOrderSteps =
        copy(ticked = ticked + task, tickedAt = tickedAt + (task to at), confirmed = confirmed - task, takenBack = takenBack - task)

    fun takeBack(task: Int): WorkOrderSteps =
        copy(ticked = ticked - task, tickedAt = tickedAt - task, confirmed = confirmed - task, takenBack = takenBack + task)

    /** The server took our tick (or its taking back) of [task]. An answer to an older tap changes nothing. */
    fun confirm(task: Int, completed: Boolean): WorkOrderSteps = when {
        completed && task in ticked -> copy(confirmed = confirmed + task)
        !completed && task in takenBack -> copy(takenBack = takenBack - task)
        else -> this
    }

    fun merge(server: ServerSteps): WorkOrderSteps {
        val mine = if (server.keepsTicks) ticked - confirmed else ticked
        val theirs = server.ticks.keys - takenBack
        val all = mine + theirs
        val at = all.mapNotNull { i -> (if (i in mine) tickedAt[i] ?: server.ticks[i] else server.ticks[i])?.let { i to it } }.toMap()
        return copy(ticked = all, tickedAt = at, confirmed = confirmed intersect all)
    }
}
