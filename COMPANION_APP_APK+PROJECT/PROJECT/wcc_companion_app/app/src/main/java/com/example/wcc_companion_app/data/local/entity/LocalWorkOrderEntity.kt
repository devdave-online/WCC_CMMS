package com.example.wcc_companion_app.data.local.entity

import androidx.room.Entity
import androidx.room.PrimaryKey
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto

@Entity(tableName = "local_work_order")
data class LocalWorkOrderEntity(
    @PrimaryKey val woId: Int,
    val title: String,
    val description: String?,
    val equipmentId: Int?,
    val equipName: String?,
    val assignedTo: Int?,
    val status: String?,
    val scheduledDate: String?,
    val completedDate: String?,
    val completedBy: Int?,
    val startedAt: String?,
    val partsList: String?,
    val checklistData: String?,
    val estimatedHours: Double? = null,
    val priority: String? = null,
    val dueDate: String? = null,
    val labourTotal: Double? = null,
    val labourMinutes: Int? = null,
    /** CLEAN | DIRTY | SYNCING | CONFLICT */
    val syncState: String = "CLEAN",
    /** Server status when last CLEAN pull applied — conflict base. */
    val baseServerStatus: String? = null,
    val conflictMessage: String? = null,
    val updatedLocallyAt: Long = System.currentTimeMillis(),
    val lastServerAt: Long? = null,
    /** v11 (CA-107): read before START WORK, also without a connection. */
    val safetyNote: String? = null,
    /** v11 (CA-108): the order that includes this one's work. */
    val coveredByWoId: Int? = null,
) {
    fun toDto(): WorkOrderDto = WorkOrderDto(
        wo_id = woId,
        title = title,
        description = description,
        equipment_id = equipmentId,
        equip_name = equipName,
        assigned_to = assignedTo,
        status = status,
        scheduled_date = scheduledDate,
        completed_date = completedDate,
        completed_by = completedBy,
        started_at = startedAt,
        parts_list = partsList,
        checklist_data = checklistData,
        estimated_hours = estimatedHours,
        priority = priority,
        due_date = dueDate,
        labour_total = labourTotal,
        labour_minutes = labourMinutes,
        sync_state = syncState,
        conflict_message = conflictMessage,
        safety_note = safetyNote,
        covered_by_wo_id = coveredByWoId,
    )

    companion object {
        fun fromDto(
            dto: WorkOrderDto,
            syncState: String = "CLEAN",
            lastServerAt: Long? = System.currentTimeMillis(),
        ) = LocalWorkOrderEntity(
            woId = dto.wo_id,
            title = dto.title,
            description = dto.description,
            equipmentId = dto.equipment_id,
            equipName = dto.equip_name,
            assignedTo = dto.assigned_to,
            status = dto.status,
            scheduledDate = dto.scheduled_date,
            completedDate = dto.completed_date,
            completedBy = dto.completed_by,
            startedAt = dto.started_at,
            partsList = dto.parts_list,
            checklistData = dto.checklist_data,
            estimatedHours = dto.estimated_hours,
            priority = dto.priority,
            dueDate = dto.due_date,
            labourTotal = dto.labour_total,
            labourMinutes = dto.labour_minutes,
            syncState = syncState,
            baseServerStatus = dto.status,
            conflictMessage = null,
            lastServerAt = lastServerAt,
            safetyNote = dto.safety_note,
            coveredByWoId = dto.covered_by_wo_id,
        )
    }
}
