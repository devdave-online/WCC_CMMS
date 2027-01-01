package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.dao.WorkOrderDao
import com.example.wcc_companion_app.data.local.entity.LocalWorkOrderEntity
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.CompanionWoRequestDto
import com.example.wcc_companion_app.data.remote.models.PartConsumptionDto
import com.example.wcc_companion_app.data.remote.models.WoTick
import com.example.wcc_companion_app.data.remote.models.WoTimingDto
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.remote.serverAnswer
import com.example.wcc_companion_app.data.remote.serverMessage
import com.example.wcc_companion_app.data.sync.ActionStamp
import com.example.wcc_companion_app.data.sync.NetworkMonitor
import com.example.wcc_companion_app.data.sync.OutboxRules
import com.example.wcc_companion_app.data.sync.QueueClock
import com.example.wcc_companion_app.data.sync.SendOrQueue
import com.example.wcc_companion_app.data.sync.SyncScheduler
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.Gson
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class WorkOrderCycleRepository @Inject constructor(
    private val workOrderDao: WorkOrderDao,
    private val pendingOpDao: PendingOpDao,
    private val apiService: WccApiService,
    private val networkMonitor: NetworkMonitor,
    private val stockHelper: StockMutationHelper,
    private val syncScheduler: SyncScheduler,
    private val authRepository: AuthRepository,
    private val workOrderDrafts: com.example.wcc_companion_app.ui.workorders.WorkOrderDraftStore,
) {
    private val gson = Gson()

    /** CA-104: whether this server keeps step times - learned from every order read; null = not known yet. */
    @Volatile private var keepsStepTimes: Boolean? = null
    /** One tick at a time: a quick tick / untick of one task must reach the server in the order it was tapped. */
    private val tickLock = Mutex()

    /** What became of a tick. Whatever it is, the tick stays on the phone and goes again with Complete. */
    sealed interface TickResult {
        data class Taken(val timing: WoTimingDto?) : TickResult
        /** The order was completed / cancelled / missed meanwhile. */
        data object OrderPast : TickResult
        /** Taking back was refused - the tick is another person's (`not_your_tick`); [message]: the server's words. */
        data class NotYours(val message: String?) : TickResult
        /** Queued, not taken, or a server without step times. */
        data object Local : TickResult
    }

    val liveWorkOrders: Flow<List<WorkOrderDto>> = workOrderDao.observeLive().map { list ->
        list.map { it.toDto() }
    }.flowOn(Dispatchers.Default)                 // CA-28: map off the main thread

    fun isOnlineNow(): Boolean = networkMonitor.checkOnline()

    suspend fun pullActiveWorkOrders(): Boolean {
        return try {
            // CA-55 / web X-13: Missed is closed on the server - no longer live work
            val statuses = listOf("Scheduled", "In Progress")
            // CA-03: every page - one request stopped at 50 work orders per status.
            // CA-36: every status whole, or the phone's copy stays as it is
            val combined = com.example.wcc_companion_app.data.remote.fetchEveryStatus(statuses) { status ->
                com.example.wcc_companion_app.data.remote.fetchAllV1Pages { page ->
                    apiService.getWorkOrders(status = status, page = page, perPage = com.example.wcc_companion_app.data.remote.V1_PAGE_CAP)
                }
            } ?: return false

            // Conflict detect for DIRTY rows before replace skips them
            for (server in combined) {
                val local = workOrderDao.getById(server.wo_id) ?: continue
                if (local.syncState == "DIRTY" || local.syncState == "SYNCING") {
                    val base = local.baseServerStatus
                    val serverStatus = server.status
                    if (base != null && serverStatus != null &&
                        !serverStatus.equals(base, ignoreCase = true) &&
                        !serverStatus.equals(local.status, ignoreCase = true)
                    ) {
                        workOrderDao.upsert(
                            local.copy(
                                syncState = "CONFLICT",
                                conflictMessage =
                                    "Another tech changed this WO to $serverStatus while you were offline.",
                            )
                        )
                    }
                }
            }

            val entities = combined
                .distinctBy { it.wo_id }
                .map { LocalWorkOrderEntity.fromDto(it, syncState = "CLEAN") }
            workOrderDao.replaceLiveFromServer(entities)
            // CA-103 (as CA-97): a work-order draft whose order is no longer live goes (only after a whole pull)
            workOrderDrafts.keepOnly(entities.map { it.woId }.toSet() + workOrderDao.getProtectedIds())
            true
        } catch (_: Exception) {
            false
        }
    }

    suspend fun startWorkOrder(
        woId: Int,
        onComplete: (WorkOrderDto?, String?) -> Unit,
        onError: (String) -> Unit,
    ) {
        val request = CompanionWoRequestDto(action = "start", wo_id = woId)
        if (isOnlineNow()) {
            try {
                val response = apiService.workOrderAction(request)
                val body = response.body()
                if (response.isSuccessful && body?.status == "success") {
                    body.data?.let {
                        workOrderDao.upsert(LocalWorkOrderEntity.fromDto(it, syncState = "CLEAN"))
                    } ?: applyLocalStart(woId, dirty = false)
                    pullActiveWorkOrders()
                    // CA-55: Start never overwrites the assignee - the caller reads the order back; a warning comes with it
                    onComplete(body.data, body.gate_notice?.takeIf { it.isNotBlank() })
                } else {
                    onError(body?.message ?: response.serverMessage() ?: ModuleText.s(R.string.ui_err_start_failed, response.code()))
                }
            } catch (_: Exception) {
                saveStartOffline(woId)
                onComplete(workOrderDao.getById(woId)?.toDto(), null)
            }
        } else {
            saveStartOffline(woId)
            onComplete(workOrderDao.getById(woId)?.toDto(), null)
        }
    }

    /**
     * CA-104: one task ticked ([completed]) or taken back, made at [at] (server clock). Sent at once with its own id;
     * offline, behind other queued work of this order, or without an answer it joins the queue. A lost tick costs
     * nothing - Complete carries every tick's time again - so no refusal of a tick is ever shown.
     */
    suspend fun sendTick(woId: Int, task: Int, completed: Boolean, at: Long): TickResult = tickLock.withLock {
        if (keepsStepTimes == false) return@withLock TickResult.Local
        val stamp = ActionStamp(UUID.randomUUID().toString(), at)
        val request = CompanionWoRequestDto(action = "tick", wo_id = woId, task = task, completed = completed)
        val online = isOnlineNow()
        // a Start still waiting must arrive before its ticks
        if (!online || myOpenOps(woId).isNotEmpty()) {
            queueTick(request, stamp)
            return@withLock TickResult.Local
        }
        val response = SendOrQueue.run(stamp,
            send = { s -> apiService.workOrderAction(request, s.opId, s.madeAtIso) },
            queue = { s -> queueTick(request, s) },
        ) ?: return@withLock TickResult.Local
        val body = response.body()
        val refusal = if (response.isSuccessful) null else response.serverAnswer()
        if (refusal?.reason == "unknown_action") {
            keepsStepTimes = false
            return@withLock TickResult.Local
        }
        val outcome = OutboxRules.classify(
            OutboxRules.WO_TICK, response.code(), body?.status == "success", refusal?.message ?: body?.message, refusal?.reason, body?.afterState,
        )
        when {
            outcome.verdict == OutboxRules.Verdict.RETRY -> { queueTick(request, stamp); TickResult.Local }
            outcome.verdict != OutboxRules.Verdict.SENT ->
                if (completed) TickResult.Local else TickResult.NotYours(refusal?.message ?: body?.message)
            body?.afterState in OutboxRules.ORDER_PAST -> TickResult.OrderPast
            else -> TickResult.Taken(body?.data?.timing)
        }
    }

    private suspend fun myOpenOps(woId: Int): List<PendingTicketOpEntity> {
        val me = QueueClock.ownerOf(authRepository.signedInUser())
        return pendingOpDao.getAllOpenOrdered().filter { it.ticketId == "wo:$woId" && it.owner == me }
    }

    /** A newer tick of a task takes the place of the waiting one it makes pointless (OutboxRules.tickReplaces). */
    private suspend fun queueTick(request: CompanionWoRequestDto, stamp: ActionStamp) {
        myOpenOps(request.wo_id)
            .filter { it.type == OutboxRules.WO_TICK && it.status != "IN_FLIGHT" }
            .filter { op ->
                val older = runCatching { gson.fromJson(op.payloadJson, CompanionWoRequestDto::class.java) }.getOrNull()
                older?.task == request.task && OutboxRules.tickReplaces(request.completed == true, older?.completed == true)
            }
            .forEach { pendingOpDao.delete(it.opId) }
        enqueueWoOp(request.wo_id, OutboxRules.WO_TICK, request, stamp)
        syncScheduler.enqueueOutboxDrain()
    }

    private suspend fun saveStartOffline(woId: Int) {
        applyLocalStart(woId, dirty = true)
        enqueueWoOp(woId, "WO_START", CompanionWoRequestDto(action = "start", wo_id = woId))
        syncScheduler.enqueueOutboxDrain()
    }

    private suspend fun applyLocalStart(woId: Int, dirty: Boolean) {
        val existing = workOrderDao.getById(woId)
        // plant time, in the server's own form (it was UTC): "too fast" is measured from it (CA-55)
        // CA-104: on the server's clock, as the queued Start says it - the first step is measured from it
        val now = WorkOrderCompletion.stamp(
            java.time.LocalDateTime.ofInstant(java.time.Instant.ofEpochMilli(QueueClock.serverNow()), java.time.ZoneId.systemDefault()))
        if (existing != null) {
            workOrderDao.upsert(
                existing.copy(
                    status = "In Progress",
                    startedAt = existing.startedAt ?: now,
                    syncState = if (dirty) "DIRTY" else "CLEAN",
                    updatedLocallyAt = System.currentTimeMillis(),
                )
            )
        }
    }

    suspend fun completeWorkOrder(
        woId: Int,
        notes: String,
        parts: List<PartConsumptionDto>,
        ticks: List<WoTick>?,
        fastReason: String?,
        onComplete: (String?) -> Unit,
        /** the server's words and its reason code */
        onError: (String, String?) -> Unit,
    ) {
        // CA-55 / web OP-101 A: more than the stock shows is warned on the form and sent, as the web keeps it
        val safeParts = parts.filter { it.qty > 0 && it.part_id > 0 }
        val request = CompanionWoRequestDto(
            action = "complete",
            wo_id = woId,
            notes = notes,
            parts_consumed = safeParts,
            checklist_data = ticks,
            fast_reason = fastReason?.trim()?.takeIf { it.isNotEmpty() },
        )
        if (isOnlineNow()) {
            try {
                // Without an action id on purpose: with one the server answers a refusal 200 "refused" and files it for
                // review, and "say why it was faster" is a question to the person holding the phone (CA-104)
                val response = apiService.workOrderAction(request)
                val body = response.body()
                if (response.isSuccessful && body?.status == "success") {
                    if (safeParts.isNotEmpty()) stockHelper.applyConsumption(safeParts)
                    workOrderDao.delete(woId)
                    onComplete(body.notice)
                } else {
                    // CA-55: a refusal's own words (not assigned, not started, tasks open, too fast, notes) in the person's language
                    val refusal = if (response.isSuccessful) null else response.serverAnswer()
                    onError(body?.message ?: refusal?.message ?: ModuleText.s(R.string.ui_err_complete_failed, response.code()), refusal?.reason)
                }
            } catch (_: Exception) {
                saveCompleteOffline(woId, request, safeParts)
                onComplete(null)
            }
        } else {
            saveCompleteOffline(woId, request, safeParts)
            onComplete(null)
        }
    }

    private suspend fun saveCompleteOffline(
        woId: Int,
        request: CompanionWoRequestDto,
        parts: List<PartConsumptionDto>,
    ) {
        if (parts.isNotEmpty()) stockHelper.applyConsumption(parts)
        val existing = workOrderDao.getById(woId)
        val now = java.time.Instant.now().toString().replace('T', ' ').take(19)
        if (existing != null) {
            workOrderDao.upsert(
                existing.copy(
                    status = "Completed",
                    completedDate = now,
                    syncState = "DIRTY",
                    updatedLocallyAt = System.currentTimeMillis(),
                )
            )
        }
        enqueueWoOp(woId, "WO_COMPLETE", request)
        syncScheduler.enqueueOutboxDrain()
    }

    private suspend fun enqueueWoOp(woId: Int, type: String, payload: Any, stamp: ActionStamp = ActionStamp.new()) {
        val local = workOrderDao.getById(woId)
        pendingOpDao.insert(
            PendingTicketOpEntity(
                opId = stamp.opId,
                ticketId = "wo:$woId",
                type = type,
                payloadJson = gson.toJson(payload),
                status = "PENDING",
                expectedBaseStatus = local?.baseServerStatus ?: local?.status,
                // CA-04: whose work it is, and when it was done on the server's clock
                owner = com.example.wcc_companion_app.data.sync.QueueClock.ownerOf(authRepository.signedInUser()),
                madeAtServer = stamp.madeAtServer,
            )
        )
    }

    suspend fun fetchDetail(woId: Int): WorkOrderDto? {
        if (isOnlineNow()) {
            try {
                val response = apiService.getWorkOrderDetail(woId)
                if (response.isSuccessful && response.body()?.status == "success") {
                    val data = response.body()?.data
                    if (data != null) {
                        keepsStepTimes = data.timing != null
                        val local = workOrderDao.getById(woId)
                        if (local?.syncState !in listOf("DIRTY", "SYNCING", "CONFLICT")) {
                            workOrderDao.upsert(LocalWorkOrderEntity.fromDto(data))
                        }
                        return data
                    }
                }
            } catch (_: Exception) { /* fall through */ }
        }
        return workOrderDao.getById(woId)?.toDto()
    }

    /**
     * Re-adopt the server's view of the work order. CA-04 (David: "data is never lost"): the
     * queued actions are NOT deleted any more - they still go to the server.
     */
    suspend fun discardLocalConflict(woId: Int) {
        workOrderDao.delete(woId)
        if (isOnlineNow()) pullActiveWorkOrders()
    }

    suspend fun clearAllLocal() {
        workOrderDao.clearAll()
    }
}
