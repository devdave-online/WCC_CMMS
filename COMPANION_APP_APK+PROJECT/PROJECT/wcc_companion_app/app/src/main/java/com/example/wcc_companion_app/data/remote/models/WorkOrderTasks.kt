package com.example.wcc_companion_app.data.remote.models

import com.google.gson.JsonElement
import com.google.gson.JsonParser

/**
 * CA-55: one task of a work order, as the server snapshots a checklist into the order (inc/workorders.php:103-105,
 * `checklist_data`: a JSON list of {task_desc, expected_time_mins, completed}). [index] is its place in that list:
 * the ticks go back by it (inc/workorders.php wcc_wo_tasks_with_ticks).
 */
data class WoTask(
    val index: Int,
    val text: String,
    val expectedMins: Int,
    val done: Boolean,
    /** CA-108: the maintenance level this task belongs to in a combined order; null in an ordinary one. */
    val level: String? = null,
)

/** A tick sent with Complete. Only the tick is read: a task's words and time stay the order's (web contract section 11). */
data class WoTick(
    val completed: Boolean,
    /** CA-104: when it was ticked (ISO, server clock); null = unknown, the task is done without a measured time. */
    val ticked_at: String? = null,
)

object WorkOrderTasks {

    /** The order's tasks; none for an order without a list, or with one the phone cannot read. */
    fun parse(checklistData: String?): List<WoTask> {
        if (checklistData.isNullOrBlank()) return emptyList()
        val list = runCatching { JsonParser.parseString(checklistData) }.getOrNull()
            ?.takeIf { it.isJsonArray }?.asJsonArray ?: return emptyList()
        return list.mapIndexedNotNull { i, e ->
            val o = e?.takeIf { it.isJsonObject }?.asJsonObject ?: return@mapIndexedNotNull null
            WoTask(
                index = i,
                text = o.get("task_desc").text()?.trim().orEmpty(),
                expectedMins = o.get("expected_time_mins").text()?.toDoubleOrNull()?.toInt()?.coerceAtLeast(0) ?: 0,
                done = o.get("completed").flag(),
                level = o.get("level_name").text()?.trim()?.takeIf { it.isNotEmpty() },
            )
        }
    }

    /**
     * CA-108: the order's tasks in runs of one level, in the list's own order - each run gets a heading when its level
     * has a name. An ordinary order is one run without a name.
     */
    fun byLevel(tasks: List<WoTask>): List<Pair<String?, List<WoTask>>> {
        val runs = mutableListOf<Pair<String?, MutableList<WoTask>>>()
        tasks.forEach { t ->
            if (runs.isEmpty() || runs.last().first != t.level) runs += t.level to mutableListOf(t) else runs.last().second += t
        }
        return runs
    }

    /** The ticks by the list's own places: an entry the phone skipped as unreadable still holds its place. */
    fun ticks(tasks: List<WoTask>, done: Set<Int>, tickedAt: Map<Int, Long> = emptyMap()): List<WoTick> {
        val size = (tasks.maxOfOrNull { it.index } ?: -1) + 1
        return List(size) { i ->
            WoTick(i in done, if (i in done) tickedAt[i]?.let(com.example.wcc_companion_app.data.sync.QueueClock::iso) else null)
        }
    }

    /** What the server measures a completion against: the sum of the tasks' expected minutes. */
    fun expectedMinutes(tasks: List<WoTask>): Int = tasks.sumOf { it.expectedMins }

    private fun JsonElement?.text(): String? = this?.takeIf { it.isJsonPrimitive }?.asString

    /** PHP's !empty(): true, "1", 1 are ticked; false, "", "0", 0, null are not. */
    private fun JsonElement?.flag(): Boolean {
        val p = this?.takeIf { it.isJsonPrimitive }?.asJsonPrimitive ?: return false
        return when {
            p.isBoolean -> p.asBoolean
            p.isNumber -> p.asDouble != 0.0
            else -> p.asString.let { it.isNotEmpty() && it != "0" && !it.equals("false", true) }
        }
    }
}
