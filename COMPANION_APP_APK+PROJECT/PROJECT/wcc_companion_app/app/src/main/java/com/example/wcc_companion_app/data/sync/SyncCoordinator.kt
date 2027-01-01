package com.example.wcc_companion_app.data.sync

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.dao.PendingMediaDao
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.dao.TicketDao
import com.example.wcc_companion_app.data.local.dao.WorkOrderDao
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.ppr.WorkBlockOutcome
import com.example.wcc_companion_app.data.ppr.WorkBlockPush
import com.example.wcc_companion_app.data.ppr.WorkBlockStore
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.AddCommentRequestDto
import com.example.wcc_companion_app.data.remote.models.CloseoutRequestDto
import com.example.wcc_companion_app.data.remote.models.CompanionWoRequestDto
import com.example.wcc_companion_app.data.remote.models.HoldRequestDto
import com.example.wcc_companion_app.data.remote.models.TakeoverRequestDto
import com.example.wcc_companion_app.data.remote.serverAnswer
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.repository.EvidenceRepository
import com.example.wcc_companion_app.data.repository.ReferenceCacheRepository
import com.example.wcc_companion_app.data.repository.TicketCycleRepository
import com.example.wcc_companion_app.data.repository.WorkOrderCycleRepository
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.Gson
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.MultipartBody
import okhttp3.RequestBody.Companion.asRequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import retrofit2.Response
import java.io.File
import javax.inject.Inject
import javax.inject.Singleton

/**
 * Pulls tickets / WOs / reference tables; drains outbox + evidence when Live.
 * Owns [LiveBadgeState]. Foreground loop + WorkManager both call [syncNow].
 *
 * CA-04 (David 2026-10-20 - "data is never lost and is synced once online; keep both"):
 * - the queue belongs to an OWNER; a session sends only its own account's work, and another
 *   person's waits on the phone until they sign in again (sign-out no longer deletes it);
 * - nothing is held back as a guessed conflict - every action is sent and the server decides;
 *   a refusal keeps the action on the phone, shown with the server's reason ([OutboxRules]);
 * - a send cut off by the app being killed goes back into the queue.
 */
@OptIn(ExperimentalCoroutinesApi::class)
@Singleton
class SyncCoordinator @Inject constructor(
    private val ticketRepo: TicketCycleRepository,
    private val workOrderRepo: WorkOrderCycleRepository,
    private val referenceRepo: ReferenceCacheRepository,
    private val evidenceRepo: EvidenceRepository,
    private val pendingOpDao: PendingOpDao,
    private val pendingMediaDao: PendingMediaDao,
    private val ticketDao: TicketDao,
    private val workOrderDao: WorkOrderDao,
    private val apiService: WccApiService,
    private val authRepository: AuthRepository,
    private val networkMonitor: NetworkMonitor,
    private val syncScheduler: SyncScheduler,
    /** /login.php without following its redirect to the hub page (CA-28). */
    @javax.inject.Named("signIn") private val signInApi: WccApiService,
    /** CA-21: the phone's copy of PPR WorkBlocks; every answer to a WorkBlock send replaces it. */
    private val workBlocks: WorkBlockStore,
    /** CA-22: PPCL checklists filled on the phone - the draft goes once the server has its record. */
    private val ppcl: com.example.wcc_companion_app.data.ppcl.PpclRepository,
    /** CA-22: the session cookies - forgotten at sign-out with everything else that belonged to the person. */
    private val cookieJar: okhttp3.CookieJar,
) {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val mutex = Mutex()
    private val gson = Gson()

    private val _syncing = MutableStateFlow(false)

    /** Whose queue the phone is working on: the signed-in account (null = nobody signed in). */
    private val _owner = MutableStateFlow(authRepository.queueOwner())
    val owner: StateFlow<String?> = _owner.asStateFlow()

    /** Re-read the signed-in account (after a sign-in or sign-out). */
    fun refreshOwner() {
        _owner.value = authRepository.queueOwner()
    }

    /** One-shot UI events (failed drain → snackbar with Retry). */
    private val _syncEvents = MutableSharedFlow<SyncUiEvent>(extraBufferCapacity = 4)
    val syncEvents: SharedFlow<SyncUiEvent> = _syncEvents.asSharedFlow()

    private data class Queue(val actions: Int, val photos: Int, val refused: Int, val late: Int = 0)

    private val myQueue: Flow<Queue> = _owner.flatMapLatest { owner ->
        if (owner == null) flowOf(Queue(0, 0, 0))
        else combine(
            pendingOpDao.observeUnsyncedCount(owner),
            evidenceRepo.observePendingCount(owner),
            pendingOpDao.observeRefusedCount(owner),
            evidenceRepo.observeRefusedCount(owner),   // CA-41: a refused photo needs its owner's eyes too
            pendingOpDao.observeKeptLateCount(owner),  // CA-43: kept after a change - a note, not a refusal
        ) { a, p, r, rp, late -> Queue(a, p, r + rp, late) }
    }

    /**
     * CA-69: what the server said about work it accepted, for the person to read once (e.g. a checklist above today's
     * limit). A channel keeps it until the app shows it, even when the queue was sent in the background.
     */
    private val _notices = kotlinx.coroutines.channels.Channel<String>(capacity = 16)
    val notices: Flow<String> = _notices.receiveAsFlow()

    /**
     * CA-93 / X-17: after Sign Out on a paired phone (the key is already forgotten), tell the server to end that pairing,
     * so My Profile no longer lists the phone. Best effort: offline or a failure leaves it for the person to remove in
     * My Profile, as the sign-out dialog says. 200 and 401 (already gone) are both done.
     */
    fun unpairInBackground(deviceKey: String) {
        scope.launch {
            val code = runCatching { kotlinx.coroutines.withTimeout(10_000) { apiService.unpairDevice(deviceKey).code() } }.getOrNull()
            android.util.Log.i("WccPairing", "Sign-out unpair: " + (code?.toString() ?: "not reached"))
        }
    }

    /** CA-54: the plant answered but the last refresh brought no data (refused or failed) - the phone's lists may be old. */
    private val _notUpdating = MutableStateFlow(false)
    val notUpdating: StateFlow<Boolean> = _notUpdating.asStateFlow()

    val badgeState: StateFlow<LiveBadgeState> = combine(
        networkMonitor.isOnline,
        networkMonitor.plantLink,
        myQueue,
        _syncing,
        _notUpdating,
    ) { online, link, q, syncing, notUpdating ->
        // a refusal needs its owner's eyes ("needs attention"); the badge opens the outbox
        LiveBadgeRules.state(online, link.toOfflineReason(), q.actions + q.photos, q.refused, q.late, syncing, notUpdating)
    }.stateIn(scope, SharingStarted.Eagerly, LiveBadgeState.Live)

    private fun PlantLink.toOfflineReason(): OfflineReason = when (this) {
        PlantLink.CELLULAR -> OfflineReason.CELLULAR
        PlantLink.PLANT_UNREACHABLE -> OfflineReason.PLANT_UNREACHABLE
        PlantLink.NO_NETWORK, PlantLink.ONLINE -> OfflineReason.NO_NETWORK
    }

    private var started = false
    private var periodicJob: Job? = null

    fun start() {
        refreshOwner()
        if (started) return
        started = true
        // CA-28: WorkManager's first getInstance() initialises its own database and job scheduler -
        // tens of ms that used to land on the main thread inside the first frame
        scope.launch { syncScheduler.ensurePeriodic() }
        scope.launch {
            networkMonitor.isOnline.collect { online ->
                if (online && authRepository.canAuthenticate()) {
                    // CA-28: at boot this fired right next to AppShell's own full sync - two full pulls
                    // back to back. Back online after a real outage, the last full sync is old and this runs.
                    syncNow(pullReferences = true, skipIfFreshMs = AUTO_SYNC_FRESH_MS)
                }
            }
        }
        periodicJob?.cancel()
        periodicJob = scope.launch {
            while (isActive) {
                delay(PERIODIC_MS)
                if (networkMonitor.checkOnline() && authRepository.canAuthenticate()) {
                    syncNow(pullReferences = false)
                }
            }
        }
    }

    /**
     * Live chip tap / boot resync / WorkManager.
     * @param pullReferences also refresh equip/parts/toolings
     */
    // CA-28: runs on IO whoever calls it - from AppShell it used to run on the main thread, so its
    // loops, the outbox's Gson parsing and the mapping all competed with drawing frames
    // [skipIfFreshMs] > 0 (automatic syncs only): a full sync that finished that recently is good
    // enough - nothing is pulled again (CA-28). A tap on the badge / Retry always syncs (0).
    suspend fun syncNow(pullReferences: Boolean = true, skipIfFreshMs: Long = 0L): Boolean =
        withContext(Dispatchers.IO) { syncNowLocked(pullReferences, skipIfFreshMs) }

    @Volatile private var lastFullSyncOkMs = 0L

    private suspend fun syncNowLocked(pullReferences: Boolean, skipIfFreshMs: Long): Boolean = mutex.withLock {
        if (skipIfFreshMs > 0 && android.os.SystemClock.elapsedRealtime() - lastFullSyncOkMs < skipIfFreshMs) return true
        refreshOwner()
        val me = _owner.value ?: return false
        if (!authRepository.canAuthenticate()) return false
        if (!networkMonitor.checkOnline()) {
            val queue = pendingQueueSize(me)
            if (queue > 0) {
                _syncEvents.tryEmit(
                    SyncUiEvent.Failed(
                        message = ModuleText.s(R.string.ui_sync_plant_offline, queue),
                        pendingCount = queue,
                    )
                )
            }
            return false
        }

        _syncing.value = true
        return try {
            try {
                // CA-12: a paired phone sends its device key on every request - no /login.php session to refresh
                val creds = if (authRepository.isPaired()) null else authRepository.getCredentials()
                if (creds != null) signInApi.loginForm(creds.first, creds.second)
            } catch (_: Exception) { /* continue */ }

            // rows from before v5 belong to whoever is signed in now; interrupted sends go back in
            pendingOpDao.claimUnowned(me)
            pendingMediaDao.claimUnowned(me)
            pendingOpDao.resetInFlight(me)
            pendingMediaDao.resetInFlight(me)

            val failedBefore = countFailed(me)
            // CA-55 (web X-09 step 13): one sync id for everything this drain sends - the web's late-entry bell groups by it
            ClientSync.syncId = ClientSync.newSyncId()
            try {
                drainOutbox(me)
                drainMedia(me)
            } finally {
                ClientSync.syncId = null
                ClientSync.leftUnsent = false
            }
            // CA-54: a pull the server refused, or that failed, refreshed nothing - never "refreshed" or Live on old data
            val ticketsOk = ticketRepo.pullActiveTickets()
            val ordersOk = workOrderRepo.pullActiveWorkOrders()
            // (a closed-tickets request used to sit here and its answer was thrown away - every sync,
            // every 90 s; History pulls its own, CA-28)
            val referencesOk = if (pullReferences) referenceRepo.pullAll() else null
            val refreshed = LiveBadgeRules.refreshed(ticketsOk, ordersOk, referencesOk)
            _notUpdating.value = !refreshed
            if (pullReferences && refreshed) lastFullSyncOkMs = android.os.SystemClock.elapsedRealtime()
            val failedAfter = countFailed(me)
            val remaining = pendingQueueSize(me)
            if (failedAfter > failedBefore || (remaining > 0 && failedAfter > 0)) {
                _syncEvents.tryEmit(
                    SyncUiEvent.Failed(
                        message = ModuleText.s(R.string.ui_sync_incomplete, remaining),
                        pendingCount = remaining,
                    )
                )
            }
            refreshed
        } catch (e: Exception) {
            android.util.Log.w("WccSync", "Sync failed", e)
            val remaining = pendingQueueSize(me)
            _syncEvents.tryEmit(
                SyncUiEvent.Failed(
                    message = ModuleText.s(R.string.ui_sync_failed),
                    pendingCount = remaining,
                )
            )
            false
        } finally {
            _syncing.value = false
        }
    }

    private suspend fun pendingQueueSize(me: String): Int =
        pendingOpDao.getPendingOrdered(me).size + pendingMediaDao.getPendingOrdered(me).size

    private suspend fun countFailed(me: String): Int =
        pendingOpDao.getPendingOrdered(me).count { it.status == "FAILED" } +
            pendingMediaDao.getPendingOrdered(me).count { it.status == "FAILED" }

    /** The signed-in person's unsent actions + photos (the sign-out warning). */
    suspend fun unsentCount(): Int {
        val me = authRepository.queueOwner() ?: return 0
        return pendingOpDao.countUnsent(me) + pendingMediaDao.countUnsent(me)
    }

    /** Acknowledged refusals kept on this phone (CA-04): the badge opens the queue while any exist. */
    suspend fun keptCount(): Int {
        val me = authRepository.queueOwner() ?: return 0
        return pendingOpDao.countKept(me)
    }

    private suspend fun drainOutbox(me: String) {
        val ops = pendingOpDao.getPendingOrdered(me)
        val undecided = mutableSetOf<String>()      // records whose earlier action is still RETRY
        for (op in ops) {
            if (OutboxRules.mustWait(op.ticketId, undecided)) continue

            pendingOpDao.updateStatus(op.opId, "IN_FLIGHT")
            // CA-55: work left waiting when its owner signed out says so (X-Client-Left-Unsent)
            ClientSync.leftUnsent = ClientSync.wasLeftUnsent(op.createdAt, authRepository.signedOutAt(op.owner))
            val outcome = try {
                pushOp(op)
            } catch (e: Exception) {
                // network: back in the queue, stop here (the rest would fail the same way)
                android.util.Log.w("WccSync", "Could not send ${op.type}", e)
                pendingOpDao.updateStatus(
                    op.opId,
                    "PENDING",
                    error = "Network error",
                    retryInc = 1
                )
                return
            }

            // CA-104: a tick leaves on any final answer and never holds back the order's Complete
            if (op.type == OutboxRules.WO_TICK) {
                if (OutboxRules.tickDone(outcome.verdict, op.retryCount)) pendingOpDao.delete(op.opId)
                else pendingOpDao.updateStatus(op.opId, "FAILED", error = outcome.message, retryInc = 1)
                continue
            }

            when (outcome.verdict) {
                OutboxRules.Verdict.SENT -> {
                    pendingOpDao.delete(op.opId)
                    applyLocalAfterSuccess(op.type, op.ticketId)
                }
                OutboxRules.Verdict.REFUSED -> {
                    // kept and shown - never deleted; the local copy goes back to the server's view
                    pendingOpDao.updateStatus(op.opId, "REFUSED", error = outcome.message)
                    markEntityClean(op.ticketId)
                }
                OutboxRules.Verdict.RETRY -> {
                    pendingOpDao.updateStatus(op.opId, "FAILED", error = outcome.message, retryInc = 1)
                    undecided += op.ticketId
                }
                OutboxRules.Verdict.KEPT -> {
                    // CA-43: the server kept it with the record and changed nothing - never sent again; the row stays
                    // as a note for its owner (its after_state, said in the app's words) until they tap "Got it"
                    pendingOpDao.updateStatus(op.opId, "KEPT", error = outcome.afterState)
                    applyServerState(op.ticketId, outcome.afterState, outcome.statusNow)
                }
            }
        }
    }

    /** After a refusal: let the next pull replace the local copy with the server's (it is no longer "dirty"). */
    private suspend fun markEntityClean(entityKey: String) {
        if (entityKey.startsWith("wb:")) return   // CA-21: the block copy is always the server's own; nothing to reset
        if (entityKey.startsWith("ppcl:")) return // CA-22: the checklist stays a draft on the phone; nothing to reset
        if (entityKey.startsWith("wo:")) {
            val woId = entityKey.removePrefix("wo:").toIntOrNull() ?: return
            val w = workOrderDao.getById(woId) ?: return
            // CA-55: a refused completion leaves the order open - the phone shows it as the server still has it
            val status = if (w.status.equals("Completed", true)) w.baseServerStatus ?: "In Progress" else w.status
            workOrderDao.upsert(w.copy(status = status, syncState = "CLEAN", conflictMessage = null))
        } else {
            val t = ticketDao.getById(entityKey) ?: return
            ticketDao.upsert(t.copy(syncState = "CLEAN", conflictMessage = null))
        }
    }

    /**
     * CA-43: a queued action came too late - the phone takes the SERVER's state instead of what the action would have
     * done (a late take-over must not show a closed ticket as PENDING, a late start a completed order as In Progress).
     */
    private suspend fun applyServerState(entityKey: String, afterState: String?, statusNow: String?) {
        if (entityKey.startsWith("wb:") || entityKey.startsWith("ppcl:")) return
        if (entityKey.startsWith("wo:")) {
            val woId = entityKey.removePrefix("wo:").toIntOrNull() ?: return
            // completed / cancelled / missed: no longer an order to work on - off the phone's active list
            if (afterState in OutboxRules.ORDER_PAST) workOrderDao.delete(woId) else markEntityClean(entityKey)
            return
        }
        if (OutboxRules.ticketPast(afterState, statusNow)) {
            ticketDao.delete(entityKey)                  // closed / voided: off the active lists, as after a close-out
            return
        }
        val t = ticketDao.getById(entityKey) ?: return
        val now = statusNow?.trim()?.takeIf { it.isNotEmpty() }
        ticketDao.upsert(
            t.copy(
                status = now ?: t.baseServerStatus ?: t.status,
                baseServerStatus = now ?: t.baseServerStatus,
                syncState = "CLEAN",
                conflictMessage = null,
            )
        )
    }

    private suspend fun applyLocalAfterSuccess(type: String, entityKey: String) {
        when (type) {
            "CLOSEOUT" -> ticketDao.delete(entityKey)
            "TAKEOVER", "RESUME" -> {
                val t = ticketDao.getById(entityKey)
                if (t != null) {
                    ticketDao.upsert(
                        t.copy(
                            status = "PENDING",
                            syncState = "CLEAN",
                            baseServerStatus = "PENDING",
                            conflictMessage = null,
                            lastServerAt = System.currentTimeMillis(),
                        )
                    )
                }
            }
            "HOLD", "TAKEOVER_HOLD" -> {
                val t = ticketDao.getById(entityKey)
                if (t != null) {
                    ticketDao.upsert(
                        t.copy(
                            status = "HOLD",
                            syncState = "CLEAN",
                            baseServerStatus = "HOLD",
                            conflictMessage = null,
                            lastServerAt = System.currentTimeMillis(),
                        )
                    )
                }
            }
            "WO_START" -> {
                val woId = entityKey.removePrefix("wo:").toIntOrNull() ?: return
                val w = workOrderDao.getById(woId)
                if (w != null) {
                    workOrderDao.upsert(
                        w.copy(
                            status = "In Progress",
                            syncState = "CLEAN",
                            baseServerStatus = "In Progress",
                            conflictMessage = null,
                            lastServerAt = System.currentTimeMillis(),
                        )
                    )
                }
            }
            "WO_COMPLETE" -> {
                val woId = entityKey.removePrefix("wo:").toIntOrNull() ?: return
                workOrderDao.delete(woId)
            }
            // CA-22: the record is on the server - the checklist's draft goes
            com.example.wcc_companion_app.data.ppcl.PpclRepository.PPCL_RECORD -> {
                ppcl.registered(entityKey.removePrefix("ppcl:"))
                evidenceRepo.releaseHeldPpcl(entityKey.removePrefix("ppcl:"))   // its photos now join the queue
            }
            else -> {
                if (!entityKey.startsWith("wo:") && !entityKey.startsWith("wb:") && !entityKey.startsWith("ppcl:")) {
                    val t = ticketDao.getById(entityKey)
                    if (t != null) {
                        ticketDao.upsert(
                            t.copy(
                                syncState = "CLEAN",
                                conflictMessage = null,
                                lastServerAt = System.currentTimeMillis(),
                            )
                        )
                    }
                }
            }
        }
    }

    /** Send one queued action with its id and made-at time; the answer decides its fate. */
    private suspend fun pushOp(op: PendingTicketOpEntity): OutboxRules.Outcome {
        val id = op.opId
        val madeAt = QueueClock.iso(op.madeAtServer ?: op.createdAt)
        return when (op.type) {
            "COMMENT" -> {
                val resp = apiService.addTicketComment(gson.fromJson(op.payloadJson, AddCommentRequestDto::class.java), id, madeAt)
                judge(op.type, resp, resp.body()?.status, resp.body()?.message)
            }
            "TAKEOVER", "RESUME", "TAKEOVER_HOLD" -> {   // CA-38: TAKEOVER_HOLD = save the work, then hold
                val resp = apiService.submitTakeover(gson.fromJson(op.payloadJson, TakeoverRequestDto::class.java), id, madeAt)
                judge(op.type, resp, resp.body()?.get("status"), resp.body()?.get("message"), lateState(resp.body()), resp.body()?.get("status_now"))
                    .also { sayAfterSending(it, op.ticketId, resp.body()?.get("parts_notice")) }
            }
            "HOLD" -> {
                val resp = apiService.submitHold(gson.fromJson(op.payloadJson, HoldRequestDto::class.java), id, madeAt)
                judge(op.type, resp, resp.body()?.get("status"), resp.body()?.get("message"), lateState(resp.body()), resp.body()?.get("status_now"))
            }
            "CLOSEOUT" -> {
                val resp = apiService.submitCloseout(gson.fromJson(op.payloadJson, CloseoutRequestDto::class.java), id, madeAt)
                judge(op.type, resp, resp.body()?.get("status"), resp.body()?.get("message"), lateState(resp.body()), resp.body()?.get("status_now"))
            }
            "WO_START", "WO_COMPLETE", OutboxRules.WO_TICK -> {
                val resp = apiService.workOrderAction(gson.fromJson(op.payloadJson, CompanionWoRequestDto::class.java), id, madeAt)
                judge(op.type, resp, resp.body()?.status, resp.body()?.message, resp.body()?.afterState, resp.body()?.statusNow)
                    .also { sayAfterSending(it, "WO-" + op.ticketId.removePrefix("wo:"), resp.body()?.notice) }
            }
            // CA-21: the body was built when the operator pressed Save / Close (the close carrying its press time);
            // CA-45 (web X-09 step 11): the queued row's id and made time go with it - a resend is never applied twice
            WorkBlockOutcome.WB_HOURS, WorkBlockOutcome.WB_CLOSE -> {
                // a throw here would read as "network" and stop the whole drain at this row, for good
                val body = runCatching { com.google.gson.JsonParser.parseString(op.payloadJson).asJsonObject }.getOrNull()
                    ?: return OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "This saved entry is damaged - kept on the phone, not sent.")
                WorkBlockPush.send(
                    type = op.type,
                    body = body,
                    myUserId = authRepository.getCachedUserId()?.toString(),
                    change = { apiService.pprChangeLog(it, id, madeAt) },
                    fetch = { apiService.pprLog(it) },
                    adopt = { workBlocks.adopt(it) },
                )
            }
            // CA-22: a PPCL checklist, registered in one call with its own id - a resend is answered 409 "already
            // registered" (with its recordNumber): the server has it, done (inc/ppcl_execute.php:1816-1821)
            com.example.wcc_companion_app.data.ppcl.PpclRepository.PPCL_RECORD -> {
                val body = runCatching { com.google.gson.JsonParser.parseString(op.payloadJson).asJsonObject }.getOrNull()
                    ?: return OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "This saved checklist is damaged - kept on the phone, not sent.")
                val resp = apiService.ppclRegister(body)
                if (resp.code() == 409) {
                    val raw = runCatching { resp.errorBody()?.string() }.getOrNull()
                    if (raw?.contains("\"recordNumber\"") == true) return OutboxRules.Outcome(OutboxRules.Verdict.SENT, null)
                    return OutboxRules.classify(op.type, 409, false, com.example.wcc_companion_app.data.remote.parseServerMessage(raw),
                        com.example.wcc_companion_app.data.remote.parseServerReason(raw))
                }
                val outcome = judge(op.type, resp, resp.body()?.get("status")?.asString, resp.body()?.get("message")?.asString)
                // CA-69: accepted, but above the configuration's daily limit - the server marks it; say so once
                if (outcome.verdict == OutboxRules.Verdict.SENT) {
                    com.example.wcc_companion_app.data.ppcl.PpclRegister.overRate(resp.body())?.let { o ->
                        _notices.trySend(ModuleText.s(com.example.wcc_companion_app.R.string.mod_pc_over_rate, o.recordNumber, o.count, o.limit))
                    }
                }
                outcome
            }
            // an action this app version cannot send: keep it, say so (never drop it)
            else -> OutboxRules.Outcome(OutboxRules.Verdict.REFUSED, "This app version cannot send '${op.type}' - kept on the phone.")
        }
    }

    private fun lateState(body: Map<String, String>?): String? = OutboxRules.lateState(body)

    /**
     * CA-106: what the server says about an action it took from the queue (parts short on the shelf, a qualification) -
     * online its own screen says it; here the person is long somewhere else, so [record] names what it is about.
     */
    private fun sayAfterSending(outcome: OutboxRules.Outcome, record: String, notice: String?) {
        val text = notice?.trim()?.takeIf { it.isNotEmpty() } ?: return
        if (outcome.verdict == OutboxRules.Verdict.SENT) _notices.trySend("$record · $text")
    }

    private fun judge(
        type: String, resp: Response<*>, bodyStatus: String?, bodyMessage: String?,
        afterState: String? = null, statusNow: String? = null,
    ): OutboxRules.Outcome {
        val refusal = if (resp.isSuccessful) null else resp.serverAnswer()   // errorBody() reads once: message + reason together
        return OutboxRules.classify(
            type = type,
            httpCode = resp.code(),
            bodySuccess = bodyStatus == "success",
            serverMessage = if (resp.isSuccessful) bodyMessage else refusal?.message,
            reason = refusal?.reason,
            afterState = afterState,
            statusNow = statusNow,
        )
    }

    @Volatile private var orphanSweepDone = false

    private suspend fun drainMedia(me: String) {
        // CA-100: photo files whose row is gone (sent by builds before the fix) are freed, once per app run
        if (!orphanSweepDone) {
            orphanSweepDone = true
            runCatching { evidenceRepo.sweepOrphanFiles() }
                .onSuccess { if (it > 0) android.util.Log.i("WccEvidence", "Freed $it sent photo files") }
        }
        val pending = evidenceRepo.getPendingOrdered(me)
        for (media in pending) {
            // CA-55: a photo left waiting when its owner signed out says so (X-Client-Left-Unsent)
            ClientSync.leftUnsent = ClientSync.wasLeftUnsent(media.createdAt, authRepository.signedOutAt(media.owner))
            // CA-22: a PPCL photo goes to its record, so it waits until the record is on the server
            val ppclPhoto = media.parentType == EvidenceRepository.PPCL
            if (ppclPhoto && ppcl.recordWaits(media.parentId)) continue
            evidenceRepo.markInFlight(media.mediaId)
            try {
                val file = File(media.localPath)
                if (!file.exists()) {
                    evidenceRepo.markFailed(media.mediaId, "File missing")
                    continue
                }
                val body = file.asRequestBody(media.mimeType.toMediaTypeOrNull())
                val part = MultipartBody.Part.createFormData("file", file.name, body)
                if (ppclPhoto) {
                    val text = "text/plain".toMediaTypeOrNull()
                    val resp = apiService.ppclAttach("record".toRequestBody(text), media.parentId.toRequestBody(text), part, media.mediaId)
                    val status = runCatching { resp.body()?.get("status")?.asString }.getOrNull()
                    if (resp.isSuccessful && status == "success") {
                        evidenceRepo.markUploaded(media.mediaId, runCatching { resp.body()?.getAsJsonObject("attachment")?.get("url")?.asString }.getOrNull())
                        file.delete()
                    } else {
                        // "Record not found" (the record never reached the server) or a file it will not take: kept and shown
                        val o = judge(PHOTO, resp, status, null)
                        val why = o.message ?: "Upload failed HTTP ${resp.code()}"
                        if (o.verdict == OutboxRules.Verdict.REFUSED) evidenceRepo.markRefused(media.mediaId, why)
                        else evidenceRepo.markFailed(media.mediaId, why)
                    }
                    continue
                }
                val parentType = media.parentType.toRequestBody("text/plain".toMediaTypeOrNull())
                val parentId = media.parentId.toRequestBody("text/plain".toMediaTypeOrNull())
                val caption = (media.caption ?: "")
                    .toRequestBody("text/plain".toMediaTypeOrNull())
                val resp = apiService.uploadEvidence(
                    parentType, parentId, caption, part,
                    media.mediaId, QueueClock.iso(media.createdAt),
                )
                if (resp.isSuccessful && resp.body()?.status == "success") {
                    // a resend of a photo the server already has gets its first answer back (X-09): the same
                    evidenceRepo.markUploaded(media.mediaId, resp.body()?.url)
                    // delete local file
                    file.delete()
                } else {
                    // CA-41: the same rules as the actions - a final refusal (another account's id, an unknown
                    // ticket, a file the server will not take) is kept and shown, no longer retried forever
                    val o = judge(PHOTO, resp, resp.body()?.status, resp.body()?.message)
                    val why = o.message ?: "Upload failed HTTP ${resp.code()}"
                    if (o.verdict == OutboxRules.Verdict.REFUSED) evidenceRepo.markRefused(media.mediaId, why)
                    else evidenceRepo.markFailed(media.mediaId, why)
                }
            } catch (e: Exception) {
                android.util.Log.w("WccSync", "Could not upload a photo", e)
                evidenceRepo.markFailed(media.mediaId, "Upload error")
                return // stop on network
            }
        }
    }

    /**
     * Sign-out: drop the cached copies of server data. The unsent queue - actions AND photos -
     * stays on the phone for its owner and goes out the next time they sign in (CA-04).
     */
    suspend fun clearLocalData() {
        ticketRepo.clearAllLocal()
        workOrderRepo.clearAllLocal()
        referenceRepo.clearAll()
        workBlocks.clearAll()
        (cookieJar as? com.example.wcc_companion_app.data.remote.MergingCookieJar)?.clear()
        _owner.value = null
    }

    companion object {
        private const val PERIODIC_MS = 90_000L
        /** CA-41: a queued photo upload, for the outbox rules */
        private const val PHOTO = "PHOTO"
        /** An automatic full sync (boot, back online) is skipped when one finished this recently. */
        const val AUTO_SYNC_FRESH_MS = 60_000L
    }
}

/** UI-facing one-shots from [SyncCoordinator] (snackbar + Retry). */
sealed class SyncUiEvent {
    data class Failed(val message: String, val pendingCount: Int) : SyncUiEvent()
}
