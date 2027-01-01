package com.example.wcc_companion_app.data.ppr

import android.content.Context
import android.content.SharedPreferences
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.serverMessage
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.sync.QueueClock
import com.example.wcc_companion_app.data.sync.SyncScheduler
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.Gson
import com.google.gson.JsonArray
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.map
import retrofit2.Response
import kotlinx.coroutines.CancellationException
import java.time.LocalDate
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

/**
 * CA-21: WorkBlock entry on the phone, as David chose it (CA-34, 22 Oct):
 *  - a block is STARTED online only - the server makes its id (the start time: [WorkBlockStart]);
 *  - hours and the close are SAVED on the phone and sent by the queue (types WB_HOURS / WB_CLOSE, key "wb:<id>"),
 *    the close carrying the moment it was pressed, on the server's clock ([PprClock]);
 *  - the forms follow the web Hour board's own rules ([WorkBlockSave]); what they need (reason codes, products,
 *    permissions) is kept here for offline use.
 * Nothing here decides an answer from the server: [WorkBlockPush] does, in the queue.
 */
@Singleton
class WorkBlockRepository internal constructor(
    private val api: WccApiService,
    private val store: WorkBlockStore,
    private val pendingOpDao: PendingOpDao,
    private val prefs: SharedPreferences,
    private val isPaired: () -> Boolean,
    /** whose queue a saved entry joins (QueueClock.ownerOf the signed-in account) */
    private val owner: () -> String?,
    /** the signed-in user's id as PPR writes it, when the server has not said it yet */
    private val cachedUserId: () -> String?,
    private val drain: () -> Unit,
) {
    @Inject constructor(
        @ApplicationContext context: Context,
        api: WccApiService,
        store: WorkBlockStore,
        pendingOpDao: PendingOpDao,
        auth: AuthRepository,
        scheduler: SyncScheduler,
    ) : this(
        api, store, pendingOpDao, context.getSharedPreferences(PREFS, Context.MODE_PRIVATE),
        isPaired = { auth.isPaired() },
        owner = { QueueClock.ownerOf(auth.signedInUser()) },
        cachedUserId = { auth.getCachedUserId()?.toString() },
        drain = { scheduler.enqueueOutboxDrain() },
    )

    private val gson = Gson()

    /** CA-45: the action id of a start / overtime hour still waiting for its answer */
    private val attempts = com.example.wcc_companion_app.data.sync.ActionAttempts()

    init {
        if (prefs.contains(KEY_OFFSET)) PprClock.restore(prefs.getLong(KEY_OFFSET, 0L))
    }

    // ── reading ──

    fun observeShift(lineId: String, shiftId: String, businessDate: String): Flow<List<JsonObject>> =
        store.observeShift(lineId, shiftId, businessDate)

    /** The block as this phone sees it: the server's copy with the hours saved here and not sent yet laid over it. */
    suspend fun view(logId: String): JsonObject? = store.get(logId)?.let { WorkBlockView.withUnsent(it, unsentHours(logId)) }

    /** Everything of this block still on the phone: unsent, and refused (kept, with the server's reason). */
    fun observeQueued(logId: String): Flow<List<PendingTicketOpEntity>> {
        val me = owner() ?: return flowOf(emptyList())
        val key = WorkBlockOutcome.key(logId)
        return pendingOpDao.observeOps(me).map { ops -> ops.filter { it.ticketId == key } }
    }

    sealed interface Load {
        data object Ok : Load
        data object Offline : Load
        data class Refused(val message: String?) : Load
    }

    /** One line's blocks of a shift (open and closed) into the phone's copy - and the server's clock with them. */
    suspend fun loadShift(lineId: String, shiftId: String, businessDate: String): Load {
        val resp = try {
            api.pprLogs(lineId, shiftId, businessDate)
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            return Load.Offline
        }
        val body = resp.body()
        if (!resp.isSuccessful || body?.text("status") != "success") {
            return Load.Refused(if (resp.isSuccessful) body?.text("message") else resp.serverMessage())
        }
        observeClock(body.text("serverNow"))
        store.adoptShift(lineId, shiftId, businessDate, body.get("logs")?.takeIf { it.isJsonArray }?.asJsonArray?.mapNotNull { it as? JsonObject }.orEmpty())
        return Load.Ok
    }

    /** What the forms need, kept for offline: this user's PPR id and permissions, the reason codes, the project's products. */
    suspend fun loadReference(projectId: String?): Boolean = try {
        val edit = prefs.edit()
        var ok = true
        val me = api.pprMe()
        val user = me.body()?.user
        if (me.isSuccessful && user != null) {
            edit.putString(KEY_ME, user.id)
            edit.putString(KEY_PERMS, JsonArray().apply { user.permissions.orEmpty().forEach { add(it) } }.toString())
            // CA-42: the projects they work in (null projectIds = every project, inc/ppr_core.php ppr_user_from_cmms_row)
            if (user.allProjects == true || user.projectIds == null) edit.remove(KEY_PROJECTS)
            else edit.putString(KEY_PROJECTS, JsonArray().apply { user.projectIds.forEach { add(it) } }.toString())
        } else ok = false
        codes(api.pprDowntimeCodes())?.let { edit.putString(KEY_DT, it.toString()) } ?: run { ok = false }
        codes(api.pprScrapCodes())?.let { edit.putString(KEY_SCRAP, it.toString()) } ?: run { ok = false }
        if (projectId != null) {
            val p = api.pprProjectProducts(projectId)
            val list = p.body()?.getAsJsonArray("products")?.mapNotNull { it as? JsonObject }
            if (p.isSuccessful && list != null) keepProducts(edit, projectId, list) else ok = false
        }
        edit.apply()
        ok
    } catch (e: Exception) {
        if (e is CancellationException) throw e
        false   // offline, or not the server's JSON (a sign-in page in between)
    }

    fun downtimeCodes(): List<ReasonCode> = readCodes(KEY_DT)
    fun scrapCodes(): List<ReasonCode> = readCodes(KEY_SCRAP)
    fun canFillAhead(): Boolean = "ppr.supervise" in readStrings(KEY_PERMS)

    /**
     * CA-42: may this phone change [log] - fill its hours, its plan, close it ([WorkBlockAccess], the server's rule).
     * Before the server ever said who this user is, the server decides (the phone does not lock anyone out).
     */
    fun canChange(log: JsonObject): Boolean {
        val me = myId()
        if (me == null && !prefs.contains(KEY_PERMS)) return true
        val projects = prefs.getString(KEY_PROJECTS, null)?.let { readStrings(KEY_PROJECTS) }
        return WorkBlockAccess.canChange(log, me, readStrings(KEY_PERMS), projects)
    }

    /** The signed-in user's PPR id (who opened a block is compared with it). */
    fun myId(): String? = prefs.getString(KEY_ME, null) ?: cachedUserId()

    /** CA-42: the project's active products as the hour editor offers them, kept for offline. */
    fun productChoices(projectId: String): List<Choice> = runCatching {
        JsonParser.parseString(prefs.getString(KEY_PRODUCT_NAMES + projectId, null) ?: return emptyList()).asJsonArray.mapNotNull { e ->
            val o = e as? JsonObject ?: return@mapNotNull null
            Choice(o.text("id") ?: return@mapNotNull null, o.text("name") ?: o.text("id")!!)
        }
    }.getOrDefault(emptyList())

    /** A project's products: every id (the hour forms' product check) and the active ones with their names (the pickers). */
    private fun keepProducts(edit: SharedPreferences.Editor, projectId: String, list: List<JsonObject>) {
        edit.putString(KEY_PRODUCTS + projectId, JsonArray().apply { list.mapNotNull { it.text("id") }.forEach { add(it) } }.toString())
        edit.putString(KEY_PRODUCT_NAMES + projectId, JsonArray().apply {
            list.filter { !it.has("active") || it.flag("active") }.forEach { p ->
                val id = p.text("id") ?: return@forEach
                add(JsonObject().apply { addProperty("id", id); addProperty("name", productName(p, id)) })
            }
        }.toString())
    }

    private fun productName(p: JsonObject, id: String) = listOfNotNull(p.text("code"), p.text("name")).joinToString(" · ").ifEmpty { id }

    // ── start (online only) ──

    data class StartRequest(
        val lineId: String,
        val projectId: String,
        val productId: String,
        val shiftId: String,
        /** "Y-m-d" - always sent: the server's default is its calendar date, wrong for a night shift after midnight */
        val businessDate: String,
        /** the shift's start time, "HH:MM:SS" */
        val shiftStartTime: String?,
        val planQuantity: Double? = null,
        /** CA-42: the start the operator set; null = this shift's last close on the line, or the shift start */
        val startAt: java.time.LocalDateTime? = null,
    )

    sealed interface StartResult {
        /** [plan].productChange: ask the changeover minutes and save them in the first hour ([changeoverEntry]). */
        data class Started(val log: JsonObject, val plan: WorkBlockStart.Plan) : StartResult
        data class AlreadyOpen(val logId: String?, val openedByName: String?) : StartResult
        data class Refused(val message: String?) : StartResult
        /** PPR takes writes only with the paired-device key. */
        data object NotPaired : StartResult
        data object Offline : StartResult
    }

    suspend fun start(r: StartRequest): StartResult {
        if (!isPaired()) return StartResult.NotPaired
        when (val l = loadShift(r.lineId, r.shiftId, r.businessDate)) {   // this shift's closes, and the clock
            Load.Offline -> return StartResult.Offline
            is Load.Refused -> return StartResult.Refused(l.message)
            Load.Ok -> Unit
        }
        val date = runCatching { LocalDate.parse(r.businessDate) }.getOrNull() ?: return StartResult.Refused(ModuleText.s(R.string.mod_wb_not_business_date, r.businessDate))
        val shiftStart = WorkBlockStart.shiftStart(date, r.shiftStartTime) ?: return StartResult.Refused(ModuleText.s(R.string.mod_wb_no_shift_start))
        val planned = WorkBlockStart.plan(shiftStart, store.shift(r.lineId, r.shiftId, r.businessDate), r.productId)
        val plan = r.startAt?.let { planned.copy(startAt = it) } ?: planned
        val body = JsonObject().apply {
            addProperty("lineId", r.lineId); addProperty("projectId", r.projectId); addProperty("productId", r.productId)
            addProperty("shiftId", r.shiftId); addProperty("businessDate", r.businessDate)
            addProperty("startAt", PprClock.format(plan.startAt))
            r.planQuantity?.let { addProperty("planQuantity", it) }
        }
        // CA-45: the same start tried again (its answer lost) keeps its action id - the server answers it with the same block
        val attempt = "start:${r.lineId}:${r.shiftId}:${r.businessDate}"
        val resp = try {
            api.pprStartLog(body, attempts.idFor(attempt), com.example.wcc_companion_app.data.sync.QueueClock.iso(com.example.wcc_companion_app.data.sync.QueueClock.serverNow()))
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            return StartResult.Offline
        }
        attempts.done(attempt)
        val answer = if (resp.isSuccessful) resp.body() else resp.errorJson()
        val log = answer?.obj("log")
        if (resp.isSuccessful && answer?.text("status") == "success" && log != null) {
            store.adopt(log)
            return StartResult.Started(log, plan)
        }
        if (resp.code() == 409) {
            // R-04: a start whose answer was lost comes back as "the line already has an open block" - mine
            val id = answer?.text("logId")
            val mine = id?.let { mineAndOpen(it) }
            if (mine != null) return StartResult.Started(mine, plan)
            return StartResult.AlreadyOpen(id, answer?.text("openedByName"))
        }
        return StartResult.Refused(answer?.text("message"))
    }

    private suspend fun mineAndOpen(logId: String): JsonObject? {
        val r = try { api.pprLog(logId) } catch (e: Exception) { if (e is CancellationException) throw e; return null }
        val log = r.body()?.obj("log") ?: return null
        val me = prefs.getString(KEY_ME, null) ?: cachedUserId() ?: return null
        if (log.text("openedBy") != me || log.text("status") != "open" || log.flag("voided")) return null
        store.adopt(log)
        return log
    }

    /** David, CA-34 6b: after a product change, the changeover minutes go in the hour that holds the start. */
    suspend fun changeoverEntry(logId: String, startAt: java.time.LocalDateTime, minutes: Double): HourEntry? {
        val slot = view(logId)?.let { WorkBlockStart.slotHolding(it, startAt) } ?: return null
        return WorkBlockSave.entryOf(slot).copy(changeoverMin = minutes)
    }

    // ── save hours (queued) ──

    sealed interface SaveOutcome {
        /** [backfilled]: hours ("HH:mm–HH:mm") the server will mark "backfilled" - more than 20 min past their end. */
        data class Queued(val backfilled: List<String>) : SaveOutcome
        data class Refused(val why: SaveRefusal, val hour: String?, val entered: Int = 0, val working: Int = 0) : SaveOutcome
        /** The app has never heard the server's time: go online once (the hours' rules run on the server's clock). */
        data object NoServerTime : SaveOutcome
        data object NoBlock : SaveOutcome
        /** CA-42: a colleague's block, and this user may not continue other people's ([canChange]). */
        data object NotYours : SaveOutcome
    }

    suspend fun saveHours(
        logId: String,
        entries: List<HourEntry>,
        planQuantity: Double? = null, setPlan: Boolean = false,
        remarks: String? = null,
    ): SaveOutcome {
        val log = store.get(logId) ?: return SaveOutcome.NoBlock
        if (!canChange(log)) return SaveOutcome.NotYours
        val now = PprClock.now() ?: return SaveOutcome.NoServerTime
        val products = log.text("projectId")?.let { readStrings(KEY_PRODUCTS + it) }.orEmpty()
        return when (val r = WorkBlockSave.build(log, entries, downtimeCodes(), scrapCodes().map { it.id }.toSet(), products,
            now, canFillAhead(), planQuantity, setPlan, remarks)) {
            is SaveResult.Refused -> SaveOutcome.Refused(r.why, r.hour, r.entered, r.working)
            is SaveResult.Ok -> {
                enqueue(WorkBlockOutcome.WB_HOURS, logId, r.body)
                val sent = entries.map { WorkBlockSave.slotKey(it.hourStart) }.toSet()
                SaveOutcome.Queued(log.getAsJsonArray("hours")?.mapNotNull { it as? JsonObject }.orEmpty()
                    .filter { h -> h.text("hourStart")?.let(WorkBlockSave::slotKey) in sent && BackfillHint.willBeMarked(h.text("hourEnd"), now) }
                    .map { h -> "${h.text("hourStart")?.drop(11)?.take(5)}–${h.text("hourEnd")?.drop(11)?.take(5)}" })
            }
        }
    }

    // ── close (queued, at the press time) ──

    sealed interface CloseOutcome {
        data class Queued(val endAt: String) : CloseOutcome
        /** The server refuses a close while a scrapped part lacks its category and issue (R-13). */
        data class UnexplainedScrap(val hours: List<String>) : CloseOutcome
        data object AlreadyQueued : CloseOutcome
        data object NotOpen : CloseOutcome
        data object NoServerTime : CloseOutcome
        data object NoBlock : CloseOutcome
        data object NotYours : CloseOutcome
    }

    suspend fun close(logId: String): CloseOutcome {
        val pressed = PprClock.now()                 // the moment of the press - read first (David, CA-34 2)
        val log = store.get(logId) ?: return CloseOutcome.NoBlock
        if (log.text("status") != "open" || log.flag("voided")) return CloseOutcome.NotOpen
        if (!canChange(log)) return CloseOutcome.NotYours
        val key = WorkBlockOutcome.key(logId)
        if (pendingOpDao.getAllOpenOrdered().any { it.ticketId == key && it.type == WorkBlockOutcome.WB_CLOSE }) return CloseOutcome.AlreadyQueued
        val bad = WorkBlockClose.unexplainedScrap(WorkBlockView.withUnsent(log, unsentHours(logId)))
        if (bad.isNotEmpty()) return CloseOutcome.UnexplainedScrap(bad)
        pressed ?: return CloseOutcome.NoServerTime
        enqueue(WorkBlockOutcome.WB_CLOSE, logId, WorkBlockClose.body(logId, pressed))
        return CloseOutcome.Queued(PprClock.format(pressed))
    }

    // ── +1 overtime hour (online: the server adds the slot) ──

    sealed interface OvertimeOutcome {
        data object Added : OvertimeOutcome
        data class Refused(val message: String?) : OvertimeOutcome
        data object NotYours : OvertimeOutcome
        data object NotPaired : OvertimeOutcome
        data object Offline : OvertimeOutcome
    }

    /** CA-42: the Hour board's "+1 overtime hour" (PATCH action addOvertime, inc/ppr_logs.php:879-882): one more slot. */
    suspend fun addOvertime(logId: String): OvertimeOutcome {
        val log = store.get(logId) ?: return OvertimeOutcome.Refused(null)
        if (!canChange(log)) return OvertimeOutcome.NotYours
        if (!isPaired()) return OvertimeOutcome.NotPaired
        val body = JsonObject().apply { addProperty("id", logId); addProperty("action", "addOvertime") }
        // CA-45: tapped again after a lost answer, the same id - one more slot, never two
        val attempt = "overtime:$logId"
        val resp = try {
            api.pprChangeLog(body, attempts.idFor(attempt), com.example.wcc_companion_app.data.sync.QueueClock.iso(com.example.wcc_companion_app.data.sync.QueueClock.serverNow()))
        } catch (e: Exception) {
            if (e is CancellationException) throw e
            return OvertimeOutcome.Offline
        }
        attempts.done(attempt)
        val answer = if (resp.isSuccessful) resp.body() else resp.errorJson()
        val fresh = answer?.obj("log")
        if (resp.isSuccessful && answer?.text("status") == "success" && fresh != null) {
            store.adopt(fresh)
            return OvertimeOutcome.Added
        }
        return OvertimeOutcome.Refused(answer?.text("message"))
    }

    // ── the start form's choices (online) ──

    data class Choice(val id: String, val name: String)
    /** A line this user may log, with the projects it can run for them (empty = none: "no project you work in"). */
    data class LineChoice(val id: String, val name: String, val projects: List<Choice>)
    /** CA-42: a shift the start form offers (the web's Hour board takes any shift and date). */
    data class ShiftChoice(val id: String, val name: String, val startTime: String?)

    data class StartChoices(
        val shiftId: String,
        val shiftName: String,
        val shiftStartTime: String?,
        val businessDate: String,
        val lines: List<LineChoice>,
        /** every active shift, the running one first */
        val shifts: List<ShiftChoice> = emptyList(),
    )

    /**
     * Everything the start form offers, on the server's clock: the running shift (the web's rule, PprShiftClock),
     * the lines this user may log and, per line, the projects mapped to it that the user works in. null = offline.
     */
    suspend fun loadStartChoices(): StartChoices? = try {
        val shifts = api.pprShifts().body()?.shifts.orEmpty()
        val first = com.example.wcc_companion_app.ui.modules.PprShiftClock.activeInClockOrder(shifts).firstOrNull()
        // the server's time first: the shift and its business date follow the server's clock, not the phone's
        if (first?.id != null) {
            val c = api.pprShiftCountdown(first.id, LocalDate.now().toString())
            observeClock(c.body()?.text("serverNow"))
        }
        val now = PprClock.now() ?: java.time.LocalDateTime.now()
        val cur = com.example.wcc_companion_app.ui.modules.PprShiftClock.current(shifts, now)
        val me = api.pprMe().body()?.user
        val lines = api.pprLoggingLines().body()?.getAsJsonArray("lines")?.mapNotNull { it as? JsonObject }.orEmpty()
        val projects = api.pprProjects().body()?.getAsJsonArray("projects")?.mapNotNull { it as? JsonObject }.orEmpty()
            .associateBy({ it.text("id").orEmpty() }, { it.text("name") ?: it.text("id").orEmpty() })
        if (cur == null || me == null) null
        else {
            // projectIds null = every project (inc/ppr_core.php ppr_user_from_cmms_row)
            val mine = if (me.allProjects == true || me.projectIds == null) null else me.projectIds.toSet()
            StartChoices(
                shiftId = cur.shift.id.orEmpty(),
                shiftName = cur.shift.name ?: cur.shift.id.orEmpty(),
                shiftStartTime = cur.shift.startTime,
                businessDate = cur.businessDate.toString(),
                lines = lines.filter { it.text("id") != null && (!it.has("active") || it.flag("active")) }.map { l ->
                    val mapped = l.getAsJsonArray("mappedProjectIds")?.mapNotNull { e -> e.takeIf { it.isJsonPrimitive }?.asString }
                        ?.takeIf { it.isNotEmpty() } ?: listOfNotNull(l.text("projectId"))
                    LineChoice(
                        id = l.text("id")!!,
                        name = l.text("name") ?: l.text("code") ?: l.text("id")!!,
                        projects = mapped.filter { mine == null || it in mine }.map { Choice(it, projects[it] ?: it) },
                    )
                },
                shifts = (listOf(cur.shift) + com.example.wcc_companion_app.ui.modules.PprShiftClock.activeInClockOrder(shifts))
                    .distinctBy { it.id }.mapNotNull { s -> s.id?.let { ShiftChoice(it, s.name ?: it, s.startTime) } },
            )
        }
    } catch (e: Exception) {
        if (e is CancellationException) throw e
        null
    }

    /**
     * CA-42: the start the Hour board suggests (inc/ppr_core.php ppr_suggest_start): the line's latest close on any
     * shift or date, else the shift start. null = offline or refused (the form then falls back to the shift start).
     */
    suspend fun suggestStart(lineId: String, shiftId: String, businessDate: String): java.time.LocalDateTime? = try {
        val r = api.pprSuggestStart(lineId, shiftId, businessDate)
        r.body()?.takeIf { r.isSuccessful }?.let { b -> observeClock(b.text("serverNow")); parseTs(b.text("suggestedStartAt")) }
    } catch (e: Exception) {
        if (e is CancellationException) throw e
        null
    }

    /** CA-42: what the schedule plans for the line on this date + shift, for the start form's chips. null = offline. */
    suspend fun scheduled(businessDate: String, shiftId: String, lineId: String, productIds: Set<String>): List<WorkBlockStart.Scheduled>? = try {
        val r = api.pprSchedule(businessDate, shiftId)
        r.body()?.rows?.takeIf { r.isSuccessful }?.let { WorkBlockStart.scheduled(it, lineId, productIds) }
    } catch (e: Exception) {
        if (e is CancellationException) throw e
        null
    }

    /** A project's active products, for the start form (also kept for the hour forms' product check). */
    suspend fun products(projectId: String): List<Choice>? = try {
        val r = api.pprProjectProducts(projectId)
        val list = r.body()?.getAsJsonArray("products")?.mapNotNull { it as? JsonObject }?.takeIf { r.isSuccessful }
        list?.also { l -> prefs.edit().also { keepProducts(it, projectId, l) }.apply() }
            ?.filter { !it.has("active") || it.flag("active") }
            ?.mapNotNull { p -> p.text("id")?.let { Choice(it, productName(p, it)) } }
    } catch (e: Exception) {
        if (e is CancellationException) throw e
        null
    }

    // ── helpers ──

    private suspend fun unsentHours(logId: String): List<JsonObject> {
        val key = WorkBlockOutcome.key(logId)
        return pendingOpDao.getAllOpenOrdered()
            .filter { it.ticketId == key && it.type == WorkBlockOutcome.WB_HOURS }
            .mapNotNull { runCatching { JsonParser.parseString(it.payloadJson).asJsonObject }.getOrNull() }
    }

    private suspend fun enqueue(type: String, logId: String, body: Map<String, Any?>) {
        pendingOpDao.insert(
            PendingTicketOpEntity(
                opId = UUID.randomUUID().toString(),
                ticketId = WorkBlockOutcome.key(logId),
                type = type,
                payloadJson = gson.toJson(body),
                status = "PENDING",
                owner = owner(),
                madeAtServer = QueueClock.serverNow(),
            )
        )
        drain()
    }

    private fun observeClock(serverNow: String?) {
        if (PprClock.observe(serverNow)) PprClock.offsetMs?.let { prefs.edit().putLong(KEY_OFFSET, it).apply() }
    }

    /** Active codes as {id, code, name} - stored as plain JSON (no reflection: R8 renames fields between builds). */
    private fun codes(r: Response<JsonObject>): JsonArray? {
        val list = r.body()?.getAsJsonArray("codes")?.takeIf { r.isSuccessful } ?: return null
        return JsonArray().apply {
            list.mapNotNull { it as? JsonObject }
                .filter { c -> c.text("id") != null && (!c.has("active") || c.flag("active")) }
                .forEach { c -> add(JsonObject().apply {
                    addProperty("id", c.text("id")); addProperty("code", c.text("code").orEmpty()); addProperty("name", c.text("name").orEmpty())
                }) }
        }
    }

    private fun readCodes(key: String): List<ReasonCode> = runCatching {
        JsonParser.parseString(prefs.getString(key, null) ?: return emptyList()).asJsonArray.mapNotNull { e ->
            val c = e as? JsonObject ?: return@mapNotNull null
            ReasonCode(c.text("id") ?: return@mapNotNull null, c.text("code").orEmpty(), c.text("name").orEmpty())
        }
    }.getOrDefault(emptyList())

    private fun readStrings(key: String): Set<String> = runCatching {
        JsonParser.parseString(prefs.getString(key, null) ?: return emptySet()).asJsonArray.mapNotNull { it.asString }.toSet()
    }.getOrDefault(emptySet())

    private fun Response<*>.errorJson(): JsonObject? =
        runCatching { JsonParser.parseString(errorBody()!!.string()).asJsonObject }.getOrNull()

    private fun JsonObject.obj(k: String): JsonObject? = get(k)?.takeIf { it.isJsonObject }?.asJsonObject

    companion object {
        const val PREFS = "ppr_workblock"
        private const val KEY_OFFSET = "clock_offset_ms"
        private const val KEY_ME = "me_id"
        private const val KEY_PERMS = "permissions"
        private const val KEY_DT = "downtime_codes"
        private const val KEY_SCRAP = "scrap_codes"
        private const val KEY_PRODUCTS = "products_"
        private const val KEY_PRODUCT_NAMES = "product_names_"
        private const val KEY_PROJECTS = "project_ids"
    }
}
