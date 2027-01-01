package com.example.wcc_companion_app.data.repository

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.dao.TicketDao
import com.example.wcc_companion_app.data.local.entity.LocalTicketEntity
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.serverMessage
import com.example.wcc_companion_app.data.remote.models.AddCommentRequestDto
import com.example.wcc_companion_app.data.remote.models.CloseoutRequestDto
import com.example.wcc_companion_app.data.remote.models.HoldRequestDto
import com.example.wcc_companion_app.data.remote.models.TakeoverRequestDto
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.data.sync.NetworkMonitor
import com.example.wcc_companion_app.data.sync.OutboxRules
import com.example.wcc_companion_app.data.sync.QueueText
import com.example.wcc_companion_app.data.sync.SyncScheduler
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.Gson
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class TicketCycleRepository @Inject constructor(
    private val ticketDao: TicketDao,
    private val pendingOpDao: PendingOpDao,
    private val apiService: WccApiService,
    private val authRepository: AuthRepository,
    private val networkMonitor: NetworkMonitor,
    private val stockHelper: StockMutationHelper,
    private val syncScheduler: SyncScheduler,
    private val takeoverDrafts: com.example.wcc_companion_app.ui.tickets.TakeoverDraftStore,
) {
    private val gson = Gson()

    val liveTickets: Flow<List<TicketDto>> = ticketDao.observeLiveTickets().map { list ->
        list.map { it.toDto() }
    }.flowOn(Dispatchers.Default)                 // CA-28: map off the main thread

    val conflictCount: Flow<Int> = ticketDao.observeConflictCount()

    fun isOnlineNow(): Boolean = networkMonitor.checkOnline()

    /**
     * Pull active tickets from server into Room. Never wipes DIRTY/SYNCING/CONFLICT rows.
     * Marks CONFLICT when server drifted away from our base while we have local edits.
     */
    suspend fun pullActiveTickets(): Boolean {
        return try {
            val activeStatuses = listOf("OPEN", "PENDING", "ESCALATED", "HOLD")
            // CA-03: every page - one request stopped at 50 tickets per status (the server caps a page at 100).
            // CA-36: every status whole, or the phone's copy stays as it is
            val combined = com.example.wcc_companion_app.data.remote.fetchEveryStatus(activeStatuses) { status ->
                com.example.wcc_companion_app.data.remote.fetchAllV1Pages { page ->
                    apiService.getTickets(status = status, page = page, perPage = com.example.wcc_companion_app.data.remote.V1_PAGE_CAP)
                }
            } ?: return false

            for (server in combined) {
                val local = ticketDao.getById(server.ticket_id) ?: continue
                if (local.syncState == "DIRTY" || local.syncState == "SYNCING") {
                    val base = local.baseServerStatus
                    val serverStatus = server.status
                    if (base != null && serverStatus != null &&
                        !serverStatus.equals(base, ignoreCase = true) &&
                        !serverStatus.equals(local.status, ignoreCase = true)
                    ) {
                        ticketDao.upsert(
                            local.copy(
                                syncState = "CONFLICT",
                                conflictMessage =
                                    "Server moved this ticket to $serverStatus while you had offline changes (was $base).",
                            )
                        )
                    }
                }
            }

            val entities = combined
                .distinctBy { it.ticket_id }
                .map { LocalTicketEntity.fromDto(it, syncState = "CLEAN") }
            ticketDao.replaceLiveFromServer(entities)
            // CA-97: a take-over draft whose ticket is no longer live goes (only after a whole pull, CA-36)
            takeoverDrafts.keepOnly(entities.map { it.ticketId }.toSet() + ticketDao.getDirtyOrSyncingIds())
            true
        } catch (_: Exception) {
            false
        }
    }

    suspend fun applyLocalStatus(ticketId: String, status: String, syncState: String = "DIRTY") {
        val existing = ticketDao.getById(ticketId) ?: return
        ticketDao.upsert(
            existing.copy(
                status = status,
                syncState = syncState,
                conflictMessage = if (syncState == "CONFLICT") existing.conflictMessage else null,
                updatedLocallyAt = System.currentTimeMillis()
            )
        )
    }

    /**
     * CA-101: the server has the action; the phone's own bookkeeping after it never sends it again. (Before, a failure
     * here fell into the send's catch and queued the action a second time.)
     */
    private suspend fun afterSent(type: String, steps: suspend () -> Unit) {
        try {
            steps()
        } catch (e: kotlinx.coroutines.CancellationException) {
            throw e
        } catch (e: Exception) {
            android.util.Log.w("WccTickets", "$type sent; the phone's own update after it failed", e)
        }
    }

    suspend fun enqueueOp(
        ticketId: String,
        type: String,
        payload: Any,
        expectedBaseStatus: String? = null,
        /** CA-101: the action's own id and made-at time - the same as an online try of it carried */
        stamp: com.example.wcc_companion_app.data.sync.ActionStamp = com.example.wcc_companion_app.data.sync.ActionStamp.new(),
    ) {
        val base = expectedBaseStatus
            ?: ticketDao.getById(ticketId)?.baseServerStatus
            ?: ticketDao.getById(ticketId)?.status
        pendingOpDao.insert(
            PendingTicketOpEntity(
                opId = stamp.opId,
                ticketId = ticketId,
                type = type,
                payloadJson = gson.toJson(payload),
                status = "PENDING",
                expectedBaseStatus = base,
                // CA-04: whose work it is, and when it was done on the server's clock
                owner = com.example.wcc_companion_app.data.sync.QueueClock.ownerOf(authRepository.signedInUser()),
                madeAtServer = stamp.madeAtServer,
            )
        )
        syncScheduler.enqueueOutboxDrain()
    }

    suspend fun submitTakeover(
        request: TakeoverRequestDto,
        /** with the server's parts_notice (CA-55 / web X-13): what did not leave the shelf as entered, or null */
        onComplete: (String?) -> Unit,
        onError: (String) -> Unit
    ) {
        // The server writes the signed-in account's own name and ignores this field. It used to carry the API key -
        // in the request and in a queued action's payload on the phone (28 Oct, CA-38): the username now.
        val finalRequest = if (request.tech_name.isBlank()) {
            request.copy(tech_name = authRepository.getCachedUsername() ?: "Unknown User")
        } else request
        // CA-38: "Save and hold" saves the work and puts the ticket on hold - it stays on HOLD, not PENDING
        val after = if (finalRequest.action_type == HOLD_ACTION) "HOLD" else "PENDING"

        val stamp = com.example.wcc_companion_app.data.sync.ActionStamp.new()
        if (isOnlineNow()) {
            run {
                val response = com.example.wcc_companion_app.data.sync.SendOrQueue.run(stamp,
                    { s -> apiService.submitTakeover(finalRequest, s.opId, s.madeAtIso) },
                    { s -> saveTakeoverOffline(finalRequest, s) },
                ) ?: run { onComplete(null); return }
                val body = response.body()
                if (response.isSuccessful && body?.get("status") == "success") {
                    afterSent("TAKEOVER") {
                        if (finalRequest.parts_consumed_data.isNotEmpty()) {
                            stockHelper.applyConsumption(finalRequest.parts_consumed_data)
                        }
                        applyLocalStatus(finalRequest.ticket_id, after, "CLEAN")
                        pullActiveTickets()
                    }
                    onComplete(body["parts_notice"]?.takeIf { it.isNotBlank() })
                } else {
                    val m = body?.get("message") ?: response.serverMessage()
                    onError(OutboxRules.notPermittedMessage(takeoverOpType(finalRequest), response.code(), m)?.let(QueueText::show) ?: m ?: ModuleText.s(R.string.ui_err_submit_failed, response.code()))
                }
            }
        } else {
            saveTakeoverOffline(finalRequest, stamp)
            onComplete(null)
        }
    }

    private suspend fun saveTakeoverOffline(request: TakeoverRequestDto, stamp: com.example.wcc_companion_app.data.sync.ActionStamp) {
        if (request.parts_consumed_data.isNotEmpty()) {
            stockHelper.applyConsumption(request.parts_consumed_data)
        }
        val hold = request.action_type == HOLD_ACTION
        applyLocalStatus(request.ticket_id, if (hold) "HOLD" else "PENDING", "DIRTY")
        enqueueOp(request.ticket_id, takeoverOpType(request), request, stamp = stamp)
    }

    /** The queue's type for a take-over: TAKEOVER_HOLD when it also holds, so a sent one leaves the ticket on HOLD. */
    private fun takeoverOpType(request: TakeoverRequestDto) = if (request.action_type == HOLD_ACTION) "TAKEOVER_HOLD" else "TAKEOVER"

    suspend fun submitHold(
        request: HoldRequestDto,
        onComplete: () -> Unit,
        onError: (String) -> Unit
    ) {
        val stamp = com.example.wcc_companion_app.data.sync.ActionStamp.new()
        if (isOnlineNow()) {
            run {
                val response = com.example.wcc_companion_app.data.sync.SendOrQueue.run(stamp,
                    { s -> apiService.submitHold(request, s.opId, s.madeAtIso) },
                    { s -> saveHoldOffline(request, s) },
                ) ?: run { onComplete(); return }
                val body = response.body()
                if (response.isSuccessful && body?.get("status") == "success") {
                    afterSent("HOLD") {
                        applyLocalStatus(request.ticket_id, "HOLD", "CLEAN")
                        pullActiveTickets()
                    }
                    onComplete()
                } else {
                    val m = body?.get("message") ?: response.serverMessage()
                    onError(OutboxRules.notPermittedMessage("HOLD", response.code(), m)?.let(QueueText::show) ?: m ?: ModuleText.s(R.string.ui_err_hold_failed, response.code()))
                }
            }
        } else {
            saveHoldOffline(request, stamp)
            onComplete()
        }
    }

    private suspend fun saveHoldOffline(request: HoldRequestDto, stamp: com.example.wcc_companion_app.data.sync.ActionStamp) {
        applyLocalStatus(request.ticket_id, "HOLD", "DIRTY")
        enqueueOp(request.ticket_id, "HOLD", request, stamp = stamp)
    }

    suspend fun submitCloseout(
        request: CloseoutRequestDto,
        onComplete: () -> Unit,
        onError: (String) -> Unit
    ) {
        // CA-101: the server writes the signed-in account's own name and ignores this field. It carried the API key -
        // in the request and in a queued close-out on the phone (as take-over did before CA-38): the username now.
        val finalRequest = if (request.supervisor.isBlank()) {
            request.copy(supervisor = authRepository.getCachedUsername() ?: "Unknown User")
        } else request

        val stamp = com.example.wcc_companion_app.data.sync.ActionStamp.new()
        if (isOnlineNow()) {
            run {
                val response = com.example.wcc_companion_app.data.sync.SendOrQueue.run(stamp,
                    { s -> apiService.submitCloseout(finalRequest, s.opId, s.madeAtIso) },
                    { s -> saveCloseoutOffline(finalRequest, s) },
                ) ?: run { onComplete(); return }
                val body = response.body()
                if (response.isSuccessful && body?.get("status") == "success") {
                    afterSent("CLOSEOUT") { ticketDao.delete(finalRequest.ticket_id) }
                    onComplete()
                } else {
                    val m = body?.get("message") ?: response.serverMessage()
                    onError(OutboxRules.notPermittedMessage("CLOSEOUT", response.code(), m)?.let(QueueText::show) ?: m ?: ModuleText.s(R.string.ui_err_closeout_failed, response.code()))
                }
            }
        } else {
            saveCloseoutOffline(finalRequest, stamp)
            onComplete()
        }
    }

    private suspend fun saveCloseoutOffline(request: CloseoutRequestDto, stamp: com.example.wcc_companion_app.data.sync.ActionStamp) {
        val existing = ticketDao.getById(request.ticket_id)
        val nowIso = java.time.Instant.now().toString()
            .replace('T', ' ')
            .take(19)
        if (existing != null) {
            ticketDao.upsert(
                existing.copy(
                    status = "CLOSED",
                    closedAt = nowIso,
                    syncState = "DIRTY",
                    updatedLocallyAt = System.currentTimeMillis()
                )
            )
        } else {
            applyLocalStatus(request.ticket_id, "CLOSED", "DIRTY")
        }
        enqueueOp(request.ticket_id, "CLOSEOUT", request, stamp = stamp)
    }

    suspend fun addComment(
        ticketId: String,
        text: String,
        onComplete: () -> Unit,
        onError: (String) -> Unit
    ) {
        val payload = AddCommentRequestDto(ticket_id = ticketId, comment_text = text)
        val stamp = com.example.wcc_companion_app.data.sync.ActionStamp.new()
        if (isOnlineNow()) {
            val response = com.example.wcc_companion_app.data.sync.SendOrQueue.run(stamp,
                { s -> apiService.addTicketComment(payload, s.opId, s.madeAtIso) },
                { s -> enqueueOp(ticketId, "COMMENT", payload, stamp = s) },
            ) ?: run { onComplete(); return }
            val body = response.body()
            if (response.isSuccessful && body?.status == "success") {
                onComplete()
            } else {
                onError(body?.message ?: response.serverMessage() ?: ModuleText.s(R.string.ui_err_comment_failed, response.code()))
            }
        } else {
            enqueueOp(ticketId, "COMMENT", payload, stamp = stamp)
            onComplete()
        }
    }

    /**
     * CA-76 (Redmi A5, 10 Dec): this person's comments on [ticketId] still waiting in the Sync queue, oldest first.
     * Offline a sent comment was nowhere on the ticket, so it could be typed again.
     */
    suspend fun pendingComments(ticketId: String): List<String> {
        val me = com.example.wcc_companion_app.data.sync.QueueClock.ownerOf(authRepository.signedInUser()) ?: return emptyList()
        return pendingOpDao.getAllOpenOrdered()
            .filter { it.owner == me && it.type == "COMMENT" && it.ticketId == ticketId }
            .mapNotNull { op ->
                runCatching { gson.fromJson(op.payloadJson, AddCommentRequestDto::class.java).comment_text }.getOrNull()
                    ?.takeIf { it.isNotBlank() }
            }
    }

    /** Keep local offline edits; drop conflicting server view until next pull after resolve. */
    suspend fun keepLocalOnConflict(ticketId: String) {
        val t = ticketDao.getById(ticketId) ?: return
        ticketDao.upsert(
            t.copy(
                syncState = "DIRTY",
                conflictMessage = null,
                // Re-base so we don't re-flag until server moves again
                baseServerStatus = t.status,
            )
        )
        // Send the refused ones again (CA-04: REFUSED replaced CONFLICT)
        pendingOpDao.getRefusedFor(ticketId).forEach { pendingOpDao.resendAsNew(it.opId) }   // a new action id (CA-55)
        syncScheduler.enqueueOutboxDrain()
    }

    /**
     * Re-adopt the server's view of the ticket. CA-04 (David: "data is never lost"): the queued
     * actions are NOT deleted any more - they still go to the server, which keeps both.
     */
    suspend fun discardLocalOnConflict(ticketId: String) {
        ticketDao.delete(ticketId)
        if (isOnlineNow()) pullActiveTickets()
    }

    /** Sign-out: drop the cached tickets. The unsent queue stays for its owner (CA-04). */
    suspend fun clearAllLocal() {
        ticketDao.clearAll()
    }

    fun parsePayload(op: PendingTicketOpEntity): String = op.payloadJson

    fun gson(): Gson = gson

    private companion object {
        /** submit_takeover.php action_type that saves the work and holds the ticket (OP-64). */
        const val HOLD_ACTION = "hold"
    }
}
