package com.example.wcc_companion_app.data.ppcl

import android.content.Context
import android.content.SharedPreferences
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.ppr.PprClock
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.parseServerMessage
import com.example.wcc_companion_app.data.remote.parseServerReason
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.sync.QueueClock
import com.example.wcc_companion_app.data.sync.SyncScheduler
import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import retrofit2.Response
import java.time.LocalDateTime
import java.time.OffsetDateTime
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

/** CA-22 / web X-10: an engineer's approval asked from the phone (api/companion/ppcl_approvals.php "R"). */
data class PpclRequest(
    val id: Long,
    /** pending | approved | rejected | expired | withdrawn */
    val status: String,
    val attempt: Int,
    val requestedAt: String?,
    val expiresAt: String?,
    val escalated: Boolean,
    val requesterName: String?,
    val processId: String, val processName: String?,
    val lineId: String, val lineName: String?,
    val setId: String, val setName: String?,
    val paramId: String, val paramLabel: String?,
    /** canonical: what a later registration must match */
    val value: String,
    val valueDisplay: String?,
    val min: Double?, val max: Double?, val unit: String?, val direction: String?,
    val mustSign: Boolean,
    val note: String?,
    /** a second ask: who rejected the first, when, why */
    val firstRejection: Triple<String?, String?, String?>?,
    val canDecide: Boolean,
    val decidedByName: String?, val decidedAt: String?, val decisionReason: String?,
    val withdrawReason: String?,
) {
    companion object {
        fun of(o: JsonObject): PpclRequest? {
            val id = o.num("request_id")?.toLong() ?: return null
            fun sub(k: String, f: String) = o.get(k).let { it?.obj()?.str(f) }
            return PpclRequest(
                id = id, status = o.str("status") ?: "pending", attempt = o.num("attempt")?.toInt() ?: 1,
                requestedAt = o.str("requested_at"), expiresAt = o.str("expires_at"), escalated = o.bool("escalated"),
                requesterName = sub("requester", "name"),
                processId = sub("process", "id").orEmpty(), processName = sub("process", "name"),
                lineId = sub("line", "id").orEmpty(), lineName = sub("line", "name"),
                setId = sub("set", "id").orEmpty(), setName = sub("set", "name"),
                paramId = sub("param", "id").orEmpty(), paramLabel = sub("param", "label"),
                value = o.raw("value").orEmpty(), valueDisplay = o.str("value_display"),
                min = o.num("min"), max = o.num("max"), unit = o.str("unit"), direction = o.str("direction"),
                mustSign = o.bool("must_sign"), note = o.str("note"),
                firstRejection = o.get("first_rejection")?.obj()?.let { Triple(it.str("by_name"), it.str("at"), it.str("reason")) },
                canDecide = o.bool("can_decide"),
                decidedByName = o.str("decided_by_name"), decidedAt = o.str("decided_at"), decisionReason = o.str("decision_reason"),
                withdrawReason = o.str("withdraw_reason"),
            )
        }

        fun list(answer: JsonObject?): List<PpclRequest> =
            answer?.get("data")?.obj()?.arr("requests")?.mapNotNull { (it as? JsonObject)?.let(::of) }.orEmpty()
    }
}

/**
 * CA-22: running a PPCL configuration on the phone, as David chose it (CA-22 grill, 21 Oct + 28 Oct):
 *  - configurations come from store.php and are kept for offline; a checklist is filled offline, as a draft on the phone;
 *  - an out-of-limit value is approved by an engineer FROM THEIR OWN PHONE (web X-10) - asked online, found by the
 *    server at registration;
 *  - the registration goes through the outbox (type PPCL_RECORD), with the record's own id so a resend never makes
 *    a second record.
 */
@Singleton
class PpclRepository internal constructor(
    private val api: WccApiService,
    private val prefs: SharedPreferences,
    private val pendingOpDao: PendingOpDao,
    private val isPaired: () -> Boolean,
    private val owner: () -> String?,
    private val drain: () -> Unit,
    /**
     * CA-85 (Redmi A5, 10 Dec): known offline = don't ask the server. Every PPCL screen tried the network first and
     * waited out its 15 s timeout before the kept copy: opening a checklist took about 27 s on the shop floor.
     */
    private val isOnline: () -> Boolean = { true },
) {
    @Inject constructor(
        @ApplicationContext context: Context,
        api: WccApiService,
        pendingOpDao: PendingOpDao,
        auth: AuthRepository,
        scheduler: SyncScheduler,
        network: com.example.wcc_companion_app.data.sync.NetworkMonitor,
    ) : this(
        api, context.getSharedPreferences(PREFS, Context.MODE_PRIVATE), pendingOpDao,
        isPaired = { auth.isPaired() },
        owner = { QueueClock.ownerOf(auth.signedInUser()) },
        drain = { scheduler.enqueueOutboxDrain() },
        isOnline = { network.checkOnline() },
    )

    // ── the configurations ──

    /** Fresh from the server (and kept), or the kept copy when offline; null = never loaded. */
    suspend fun store(): PpclStore? {
        val fresh = if (!isOnline()) null else try {
            val r = api.ppclStore()
            r.body()?.takeIf { r.isSuccessful && it.str("status") == "success" }
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            null
        }
        if (fresh != null) {
            prefs.edit().putString(KEY_STORE, fresh.toString()).apply()
            observeClock(fresh.str("serverTime"))
        }
        val text = fresh?.toString() ?: prefs.getString(KEY_STORE, null) ?: return null
        return runCatching { PpclStore.parse(JsonParser.parseString(text).asJsonObject) }.getOrNull()
    }

    /** The PPCL rights of the signed-in user (GET /api/ppcl/auth.php), kept for offline. */
    suspend fun permissions(): Set<String> {
        if (isOnline()) try {
            val me = api.ppclMe().body()?.user
            if (me != null) prefs.edit().putString(mineKey(KEY_PERMS), JsonArray().apply { me.permissions.orEmpty().forEach { add(it) } }.toString()).apply()
        } catch (e: Exception) {
            if (e is CancellationException) throw e
        }
        return runCatching { JsonParser.parseString(prefs.getString(mineKey(KEY_PERMS), "[]")).asJsonArray.map { it.asString }.toSet() }.getOrDefault(emptySet())
    }

    // ── drafts (the phone's own; the server keeps none for a phone) ──

    fun drafts(): List<PpclRun> = runCatching {
        JsonParser.parseString(prefs.getString(mineKey(KEY_DRAFTS), "[]")).asJsonArray.mapNotNull { (it as? JsonObject)?.let(PpclRun::fromJson) }
    }.getOrDefault(emptyList())

    fun draft(id: String): PpclRun? = drafts().firstOrNull { it.id == id }

    fun save(run: PpclRun) = writeDrafts(drafts().filter { it.id != run.id } + run)

    fun forget(id: String) = writeDrafts(drafts().filter { it.id != id })

    private fun writeDrafts(list: List<PpclRun>) {
        prefs.edit().putString(mineKey(KEY_DRAFTS), JsonArray().apply { list.forEach { add(it.toJson()) } }.toString()).apply()
    }

    /** A new checklist on [lineId], started now on the server's clock; its id is the record's id on the server. */
    fun start(configId: String, lineId: String): PpclRun {
        // CA-88 (Redmi A5, 10 Dec): no shift picked for the person - a night check started as "Day". The web's run page
        // starts empty too ("choose"); the shift is optional unless the configuration names its own (CA-65).
        val run = PpclRun("ca-" + UUID.randomUUID().toString(), configId, lineId, serverNow())
        save(run)
        return run
    }

    fun serverNow(): LocalDateTime = PprClock.now() ?: LocalDateTime.now(PpclRegister.SERVER_ZONE)

    // ── X-10: the engineer's approval from their own phone ──

    sealed interface Asked {
        data class Ok(val request: PpclRequest) : Asked
        /** [reason] = the server's code (already_waiting, asked_twice, not_out_of_limit, bad_value, ...) */
        data class Refused(val reason: String?, val message: String?) : Asked
        data object NotPaired : Asked
        data object Offline : Asked
    }

    /** Ask an engineer to approve the reading now on the phone (no server run: the value or samples go with it). */
    suspend fun ask(run: PpclRun, set: PpclSet, p: PpclParam, note: String): Asked {
        if (!isPaired()) return Asked.NotPaired
        val r = run.reading(set.id, p.id)
        val body = JsonObject().apply {
            addProperty("action", "request"); addProperty("process_id", run.configId); addProperty("line_id", run.lineId)
            addProperty("set_id", set.id); addProperty("param_id", p.id)
            if (p.sampleCount > 1) add("samples", JsonArray().apply { (0 until p.sampleCount).forEach { add(r.samples.getOrNull(it).orEmpty().trim()) } })
            else addProperty("value", r.value.trim())
            if (note.isNotBlank()) addProperty("note", note.trim())
        }
        return when (val a = post(body)) {
            null -> Asked.Offline
            else -> a.request?.let { Asked.Ok(it) } ?: Asked.Refused(a.reason, a.message)
        }
    }

    /** The operator's own requests (pending first, then the last 50), kept for offline. null = offline and never seen. */
    suspend fun mine(): List<PpclRequest>? = list("mine", mineKey(KEY_MINE))?.second

    /** The engineer's queue: (read only?, requests). null = offline / not an approver. */
    suspend fun queue(): Pair<Boolean, List<PpclRequest>>? = list("queue", null)

    fun mineKept(): List<PpclRequest> = runCatching { PpclRequest.list(JsonParser.parseString(prefs.getString(mineKey(KEY_MINE), "{}")).asJsonObject) }.getOrDefault(emptyList())

    sealed interface Decided {
        data class Ok(val request: PpclRequest) : Decided
        data class Refused(val reason: String?, val message: String?) : Decided
        data object Offline : Decided
    }

    /** An engineer approves or rejects: a reason always (at most 200), the drawing when the set must be signed. */
    suspend fun decide(id: Long, approve: Boolean, reason: String, signature: String?): Decided {
        val body = JsonObject().apply {
            addProperty("action", "decide"); addProperty("request_id", id); addProperty("decision", if (approve) "approve" else "reject")
            addProperty("reason", reason.trim())
            if (approve && signature != null) addProperty("signature", signature)
        }
        return when (val a = post(body)) {
            null -> Decided.Offline
            else -> a.request?.let { Decided.Ok(it) } ?: Decided.Refused(a.reason, a.message)
        }
    }

    /** The operator lets a waiting request go (e.g. the checklist is thrown away). False = not done (offline / refused). */
    suspend fun withdraw(id: Long): Boolean = post(JsonObject().apply { addProperty("action", "withdraw"); addProperty("request_id", id) })?.request != null

    /** Throws a checklist away: its waiting requests are withdrawn first (the page does the same on discard). */
    suspend fun discard(run: PpclRun) {
        (mine() ?: mineKept()).filter { it.status == "pending" && it.processId == run.configId && it.lineId == run.lineId }.forEach { withdraw(it.id) }
        forget(run.id)
    }

    /** The approvals granted for [run]'s readings: (setId, paramId, value) - what the server will find at registration. */
    fun approvedFor(run: PpclRun, requests: List<PpclRequest>): Set<Triple<String, String, String>> =
        requests.filter { it.status == "approved" && it.processId == run.configId && it.lineId == run.lineId }
            .map { Triple(it.setId, it.paramId, it.value) }.toSet()

    // ── registering (queued) ──

    sealed interface Registered {
        data object Queued : Registered
        data class Missing(val what: List<PpclRegister.Missing>) : Registered
        /** the server takes a phone's checklist only with the paired device key (a password session is refused: CSRF) */
        data object NotPaired : Registered
    }

    /** Queues the registration when nothing is missing; the draft stays until the server has the record. */
    suspend fun register(config: PpclConfig, run: PpclRun, requests: List<PpclRequest>): Registered {
        val missing = PpclRegister.missing(config, run, approvedFor(run, requests))
        if (missing.isNotEmpty()) return Registered.Missing(missing)
        if (!isPaired()) return Registered.NotPaired
        if (run.id in inOutbox()) return Registered.Queued   // a second tap: the same record is already waiting
        // CA-67: corrected after the server refused it - this registration replaces the refusal in the Sync queue
        pendingOpDao.getRefusedFor(key(run.id)).forEach { pendingOpDao.delete(it.opId) }
        val body = PpclRegister.body(config, run, serverNow())
        pendingOpDao.insert(
            PendingTicketOpEntity(
                opId = UUID.randomUUID().toString(), ticketId = key(run.id), type = PPCL_RECORD,
                payloadJson = body.toString(), status = "PENDING", owner = owner(), madeAtServer = QueueClock.serverNow(),
            )
        )
        drain()
        return Registered.Queued
    }

    /** The checklists whose registration waits in the outbox (or was refused there): "ppcl:<id>" keys. */
    suspend fun inOutbox(): Set<String> {
        val me = owner() ?: return emptySet()
        return pendingOpDao.getAllOpenOrdered().filter { it.owner == me && it.type == PPCL_RECORD }.map { it.ticketId.removePrefix("ppcl:") }.toSet()
    }

    /**
     * CA-67 (Redmi, 11 Dec): changes when a checklist joins the Sync queue, leaves it (sent) or is refused - the
     * Checklists cards follow (a refused one said "waiting in the sync queue" until the menu was opened again).
     * Waiting, sending and a retry count as one state, so a send does not rebuild the menu twice.
     */
    fun queueChanges(): kotlinx.coroutines.flow.Flow<Set<String>> = pendingOpDao.observeKeyStates(PPCL_RECORD)
        .map(::queueStates)
        .distinctUntilChanged()

    /** CA-67: the checklists the server refused, with its reason: record id -> message (the draft stays to correct). */
    suspend fun refused(): Map<String, String?> {
        val me = owner() ?: return emptyMap()
        return pendingOpDao.observeOps(me).first()
            .filter { it.type == PPCL_RECORD && it.status == "REFUSED" }
            .associate { it.ticketId.removePrefix("ppcl:") to it.lastError }
    }

    /** CA-22: a photo of this checklist waits while its record is not on the server yet (the draft stays until it is). */
    fun recordWaits(recordId: String): Boolean = draft(recordId) != null

    /** The registration is on the server (201, or 409 "already registered"): the draft goes. */
    fun registered(recordId: String) = forget(recordId)

    // ── helpers ──

    /** Each person's drafts, requests and rights are their own on a shared phone (CA-11): kept under the owner's name. */
    private fun mineKey(key: String): String = "$key:${owner() ?: "-"}"

    private class Answer(val request: PpclRequest?, val reason: String?, val message: String?)

    /** null = offline (no answer at all). */
    private suspend fun post(body: JsonObject): Answer? {
        if (!isOnline()) return null   // CA-85: offline at once
        val r: Response<JsonObject> = try {
            api.ppclApprovalAction(body, actionId = UUID.randomUUID().toString())
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            return null
        }
        if (r.isSuccessful) {
            val b = r.body()
            return Answer(b?.get("data")?.obj()?.get("request")?.obj()?.let(PpclRequest::of), null, b?.str("message"))
        }
        val raw = runCatching { r.errorBody()?.string() }.getOrNull()
        return Answer(null, parseServerReason(raw), parseServerMessage(raw))
    }

    private suspend fun list(view: String, keepAs: String?): Pair<Boolean, List<PpclRequest>>? {
        val b = if (!isOnline()) null else try {
            val r = api.ppclApprovals(view)
            r.body()?.takeIf { r.isSuccessful }
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            null
        }
        if (b == null) return keepAs?.let { false to mineKept() }
        keepAs?.let { prefs.edit().putString(it, b.toString()).apply() }
        return (b.get("data")?.obj()?.bool("read_only") ?: false) to PpclRequest.list(b)
    }

    /** store.php serverTime is ISO with offset; the server's clock is its wall time. */
    private fun observeClock(serverTime: String?) {
        val wall = serverTime?.let { runCatching { OffsetDateTime.parse(it).toLocalDateTime() }.getOrNull() } ?: return
        PprClock.observe(PprClock.format(wall))
    }

    companion object {
        /** CA-67: "key|status" rows -> what the Checklists cards show: waiting (sending, retry too) or refused. */
        internal fun queueStates(all: List<String>): Set<String> = all.mapNotNull { ks ->
            val key = ks.substringBeforeLast('|')
            when (ks.substringAfterLast('|')) {
                "PENDING", "IN_FLIGHT", "FAILED" -> "$key|waiting"
                "REFUSED" -> "$key|refused"
                else -> null
            }
        }.toSet()
        const val PREFS = "ppcl_run"
        const val PPCL_RECORD = "PPCL_RECORD"
        /** The queue's record key for a checklist: "ppcl:<record id>". */
        fun key(recordId: String) = "ppcl:$recordId"
        private const val KEY_STORE = "store"
        private const val KEY_PERMS = "permissions"
        private const val KEY_DRAFTS = "drafts"
        private const val KEY_MINE = "mine"
    }
}
