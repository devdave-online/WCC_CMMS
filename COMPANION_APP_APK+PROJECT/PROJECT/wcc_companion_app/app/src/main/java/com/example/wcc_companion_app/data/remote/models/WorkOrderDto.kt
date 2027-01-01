package com.example.wcc_companion_app.data.remote.models

data class WorkOrderDto(
    val wo_id: Int,
    val title: String = "",
    val description: String? = null,
    val equipment_id: Int? = null,
    val equip_name: String? = null,
    val assigned_to: Int? = null,
    val status: String? = null,
    val scheduled_date: String? = null,
    val completed_date: String? = null,
    val completed_by: Int? = null,
    val started_at: String? = null,
    val parts_list: String? = null,
    val checklist_data: String? = null,
    /** Planner estimate (web capacity / estimated_hours column). */
    val estimated_hours: Double? = null,
    val priority: String? = null,
    val due_date: String? = null,
    /** Sum of labour_entries.cost for this WO (companion GET enrichment). */
    val labour_total: Double? = null,
    val labour_minutes: Int? = null,
    /** Local-only: CLEAN | DIRTY | SYNCING | CONFLICT */
    val sync_state: String? = null,
    val conflict_message: String? = null,
    /** CA-104: the order's step times; null from a server that does not keep them (and offline). */
    val timing: WoTimingDto? = null,
    /** CA-107 (web section 19.2): plain text with line breaks, read before START WORK; kept offline too. */
    val safety_note: String? = null,
    /** CA-108: closed (`Cancelled`) because that order includes its work; it can open again. */
    val covered_by_wo_id: Int? = null,
    /** CA-108: the levels a combined order holds, lowest first, and the orders it replaced; null offline. */
    val levels: List<WoLevelDto>? = null,
    val covers: List<WoCoveredDto>? = null,
)

data class WoLevelDto(
    val level_id: Int? = null,
    val name: String? = null,
    val own: Boolean? = null,
)

data class WoCoveredDto(
    val wo_id: Int,
    val title: String? = null,
    val scheduled_date: String? = null,
)

/** CA-104 (web section 15): the order's clock and ticks as the server has them, in plant time ("yyyy-MM-dd HH:mm:ss"). */
data class WoTimingDto(
    val server_now: String? = null,
    val started_at: String? = null,
    val expected_mins: Int? = null,
    val steps: List<WoStepDto>? = null,
    val fast_reason: String? = null,
)

data class WoStepDto(
    val task: Int? = null,
    val ticked_at: String? = null,
    val secs: Long? = null,
    val by: String? = null,
)

/** Companion WO action envelope */
data class CompanionWoRequestDto(
    val action: String,
    val wo_id: Int,
    val notes: String? = null,
    val parts_consumed: List<PartConsumptionDto>? = null,
    /** CA-55 (web section 11): the ticks by task index, [{"completed":true}, ...]; an order with tasks and none is refused. */
    val checklist_data: List<WoTick>? = null,
    /** Optional minutes when started_at missing (offline complete). */
    val duration_minutes: Int? = null,
    /** CA-104: action "tick" - the task's place in the list, ticked or taken back. */
    val task: Int? = null,
    val completed: Boolean? = null,
    /** CA-104: why a Complete came sooner than the tasks' minutes. */
    val fast_reason: String? = null,
)

data class CompanionWoResponseDto(
    val status: String,
    val message: String? = null,
    val data: WorkOrderDto? = null,
    /** CA-43 (web X-09 step 10): a queued start / complete that came after the order was completed / cancelled / missed */
    @com.google.gson.annotations.SerializedName("after_state") val afterState: String? = null,
    @com.google.gson.annotations.SerializedName("status_now") val statusNow: String? = null,
    /** CA-55: a qualification warning on Start / Complete (a block warns and records, never refuses), in the person's language. */
    val gate_notice: String? = null,
    /** CA-106: what did not leave the shelf as entered on Complete - the same key as a take-over's answer. */
    val parts_notice: String? = null,
) {
    /** What the server wants said after Start / Complete, or null. */
    val notice: String? get() = listOfNotNull(gate_notice, parts_notice).filter { it.isNotBlank() }.joinToString("\n").ifEmpty { null }
}
