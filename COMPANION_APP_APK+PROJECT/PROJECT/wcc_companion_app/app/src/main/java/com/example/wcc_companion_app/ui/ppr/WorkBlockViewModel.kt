package com.example.wcc_companion_app.ui.ppr

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.ppr.HourEntry
import com.example.wcc_companion_app.data.ppr.PprClock
import com.example.wcc_companion_app.data.ppr.ReasonCode
import com.example.wcc_companion_app.data.ppr.SaveRefusal
import com.example.wcc_companion_app.data.ppr.WorkBlockRepository
import com.example.wcc_companion_app.data.ppr.WorkBlockRepository.CloseOutcome
import com.example.wcc_companion_app.data.ppr.WorkBlockRepository.SaveOutcome
import com.example.wcc_companion_app.data.ppr.WorkBlockRepository.StartResult
import com.example.wcc_companion_app.data.ppr.WorkBlockSave
import com.example.wcc_companion_app.data.ppr.WorkBlockStart
import com.example.wcc_companion_app.data.ppr.text
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.google.gson.JsonObject
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import java.time.LocalDateTime
import javax.inject.Inject

/** CA-21: which block a WorkBlock screen shows (from a WorkBlocks card, or a block just started). */
data class WorkBlockRef(val logId: String, val lineId: String, val shiftId: String, val businessDate: String)

/**
 * CA-21: the WorkBlock screens - one block (its hours, saving an hour, the close) and the start form.
 * Every rule lives in [WorkBlockRepository] and data/ppr; this only turns its answers into words.
 */
@HiltViewModel
class WorkBlockViewModel @Inject constructor(private val repo: WorkBlockRepository) : ViewModel() {

    data class BlockUi(
        val ref: WorkBlockRef? = null,
        /** the block as this phone sees it (the server's copy + hours saved here, not sent yet) */
        val block: JsonObject? = null,
        val queued: List<PendingTicketOpEntity> = emptyList(),
        val offline: Boolean = false,
        /** the last outcome, in words */
        val message: String? = null,
        val downtimeCodes: List<ReasonCode> = emptyList(),
        val scrapCodes: List<ReasonCode> = emptyList(),
        val canFillAhead: Boolean = false,
        /** CA-42: false = a colleague's block this user may not continue - shown, not changed (the web's rule) */
        val canChange: Boolean = true,
        /** CA-42: the block's project products, for the hour's product */
        val products: List<WorkBlockRepository.Choice> = emptyList(),
    )

    private val _block = MutableStateFlow(BlockUi())
    val block: StateFlow<BlockUi> = _block.asStateFlow()
    private var queueJob: Job? = null

    fun open(ref: WorkBlockRef) {
        if (_block.value.ref == ref) return
        _block.value = BlockUi(ref = ref)
        queueJob?.cancel()
        queueJob = viewModelScope.launch {
            // every change of this block's queue (saved, sent, refused) redraws the phone's view of it
            repo.observeQueued(ref.logId).collect { ops ->
                _block.update { s ->
                    // CA-84 (Redmi A5, 10 Dec): once everything is sent, "Saved on this phone - sent when online" is no
                    // longer true - it stayed on screen after the hour had reached the server
                    val allSent = ops.none { it.status != "REFUSED" }
                    val saved = ModuleText.s(R.string.mod_wb_saved_phone)
                    s.copy(queued = ops, message = if (allSent && s.message?.startsWith(saved) == true) null else s.message)
                }
                refreshView()
            }
        }
        viewModelScope.launch {
            val load = repo.loadShift(ref.lineId, ref.shiftId, ref.businessDate)
            val log = repo.view(ref.logId)
            if (load is WorkBlockRepository.Load.Ok) repo.loadReference(log?.text("projectId"))
            _block.update { it.copy(offline = load !is WorkBlockRepository.Load.Ok) }
            refreshView()
        }
    }

    private suspend fun refreshView() {
        val ref = _block.value.ref ?: return
        val view = repo.view(ref.logId)
        _block.update {
            it.copy(block = view, downtimeCodes = repo.downtimeCodes(), scrapCodes = repo.scrapCodes(), canFillAhead = repo.canFillAhead(),
                canChange = view == null || repo.canChange(view),
                products = view?.text("projectId")?.let(repo::productChoices).orEmpty())
        }
    }

    /** Saves one hour; returns the refusal in words (the editor stays open), or null when it was saved. */
    suspend fun save(entry: HourEntry): String? {
        val ref = _block.value.ref ?: return null
        return when (val o = repo.saveHours(ref.logId, listOf(entry))) {
            is SaveOutcome.Queued -> {
                val text = ModuleText.s(R.string.mod_wb_saved_phone) +
                    if (o.backfilled.isEmpty()) "" else "\n" + ModuleText.s(R.string.mod_wb_backfill, o.backfilled.joinToString())
                _block.update { it.copy(message = text) }
                refreshView()
                null
            }
            is SaveOutcome.Refused -> refusal(o.why, o.hour, o.entered, o.working)
            SaveOutcome.NoServerTime -> ModuleText.s(R.string.mod_wb_no_server_time)
            SaveOutcome.NoBlock -> ModuleText.s(R.string.mod_wb_err_block)
            SaveOutcome.NotYours -> ModuleText.s(R.string.mod_wb_not_yours)
        }
    }

    /** CA-42: the block's plan and remarks after the start, as on the Hour board (queued like the hours). */
    suspend fun savePlan(plan: Double?, remarks: String): String? {
        val ref = _block.value.ref ?: return null
        return when (val o = repo.saveHours(ref.logId, emptyList(), plan, setPlan = plan != null, remarks = remarks)) {
            is SaveOutcome.Queued -> { _block.update { it.copy(message = ModuleText.s(R.string.mod_wb_saved_phone)) }; refreshView(); null }
            is SaveOutcome.Refused -> refusal(o.why, o.hour, o.entered, o.working)
            SaveOutcome.NoServerTime -> ModuleText.s(R.string.mod_wb_no_server_time)
            SaveOutcome.NoBlock -> ModuleText.s(R.string.mod_wb_err_block)
            SaveOutcome.NotYours -> ModuleText.s(R.string.mod_wb_not_yours)
        }
    }

    /** CA-42: the Hour board's "+1 overtime hour" - online, the server adds the slot. */
    fun addOvertime() {
        val ref = _block.value.ref ?: return
        viewModelScope.launch {
            val text = when (val o = repo.addOvertime(ref.logId)) {
                WorkBlockRepository.OvertimeOutcome.Added -> ModuleText.s(R.string.mod_wb_overtime_added)
                is WorkBlockRepository.OvertimeOutcome.Refused -> ModuleText.s(R.string.mod_wb_server_said, o.message ?: "?")
                WorkBlockRepository.OvertimeOutcome.NotYours -> ModuleText.s(R.string.mod_wb_not_yours)
                WorkBlockRepository.OvertimeOutcome.NotPaired -> ModuleText.s(R.string.mod_wb_needs_pairing)
                WorkBlockRepository.OvertimeOutcome.Offline -> ModuleText.s(R.string.mod_wb_needs_network)
            }
            _block.update { it.copy(message = text) }
            refreshView()
        }
    }

    fun close() {
        val ref = _block.value.ref ?: return
        viewModelScope.launch {
            val text = when (val o = repo.close(ref.logId)) {
                is CloseOutcome.Queued -> ModuleText.s(R.string.mod_wb_close_saved, o.endAt)
                is CloseOutcome.UnexplainedScrap -> ModuleText.s(R.string.mod_wb_err_scrap_reasons) + " (" + o.hours.joinToString() + ")"
                CloseOutcome.AlreadyQueued -> ModuleText.s(R.string.mod_wb_close_waiting)
                CloseOutcome.NotOpen -> ModuleText.s(R.string.mod_wb_err_closed)
                CloseOutcome.NoServerTime -> ModuleText.s(R.string.mod_wb_no_server_time)
                CloseOutcome.NoBlock -> ModuleText.s(R.string.mod_wb_err_block)
                CloseOutcome.NotYours -> ModuleText.s(R.string.mod_wb_not_yours)
            }
            _block.update { it.copy(message = text) }
            refreshView()
        }
    }

    fun dismissMessage() = _block.update { it.copy(message = null) }

    /** The hour's fields as the editor starts them: what is there now (on the phone). */
    fun entryFor(slot: JsonObject): HourEntry = WorkBlockSave.entryOf(slot)

    /** Now on the server's clock (null = never heard it). */
    fun serverNow(): LocalDateTime? = PprClock.now()

    fun myId(): String? = repo.myId()

    // ── start ──

    data class StartUi(
        val loading: Boolean = true,
        val choices: WorkBlockRepository.StartChoices? = null,
        val products: List<WorkBlockRepository.Choice> = emptyList(),
        val busy: Boolean = false,
        val error: String? = null,
        /** started: open this block; [changeover] = ask the changeover minutes first (a product change) */
        val started: WorkBlockRef? = null,
        val changeover: LocalDateTime? = null,
        /** CA-42: the shift and business date the block is for - the running ones unless the operator picks others */
        val shiftId: String? = null,
        val businessDate: String? = null,
        /** CA-42: the start as the form shows it ("yyyy-MM-dd HH:mm"), the server's suggestion until edited */
        val startText: String = "",
        /** CA-42: the schedule's plan for the line (chips that set product + plan, the first pre-filled) */
        val scheduled: List<WorkBlockStart.Scheduled> = emptyList(),
        /** bumps when a schedule pre-fill arrives, so the form applies it once */
        val prefill: WorkBlockStart.Scheduled? = null,
    )

    private val _start = MutableStateFlow(StartUi())
    val start: StateFlow<StartUi> = _start.asStateFlow()

    fun loadStart() {
        _start.value = StartUi()
        viewModelScope.launch {
            val c = repo.loadStartChoices()
            _start.value = if (c == null) StartUi(loading = false, error = ModuleText.s(R.string.mod_wb_needs_network))
                else StartUi(loading = false, choices = c, shiftId = c.shiftId, businessDate = c.businessDate)
        }
    }

    /** CA-42: the business dates the form offers - the running one and the six before it (the web takes any). */
    fun dates(): List<String> = _start.value.choices?.businessDate?.let { d ->
        runCatching { java.time.LocalDate.parse(d) }.getOrNull()?.let { day -> (0L..6L).map { day.minusDays(it).toString() } }
    }.orEmpty()

    fun chooseShift(shiftId: String) = _start.update { it.copy(shiftId = shiftId, startText = "", scheduled = emptyList()) }
    fun chooseDate(date: String) = _start.update { it.copy(businessDate = date, startText = "", scheduled = emptyList()) }
    fun editStart(text: String) = _start.update { it.copy(startText = text) }

    /**
     * CA-42: a line (and its project) chosen: the start the Hour board suggests, and the schedule's plan for it.
     * [productIds] = the project's products (a scheduled product the project cannot run is not offered).
     */
    fun lineChosen(lineId: String, productIds: Set<String>) {
        val s = _start.value
        val shiftId = s.shiftId ?: return
        val date = s.businessDate ?: return
        viewModelScope.launch {
            val suggested = repo.suggestStart(lineId, shiftId, date)
                ?: s.choices?.shifts?.firstOrNull { it.id == shiftId }?.startTime?.let { WorkBlockStart.shiftStart(java.time.LocalDate.parse(date), it) }
            val plan = repo.scheduled(date, shiftId, lineId, productIds).orEmpty()
            _start.update { it.copy(startText = suggested?.let(WorkBlockStart::shown).orEmpty(), scheduled = plan, prefill = plan.firstOrNull()) }
        }
    }

    fun prefillUsed() = _start.update { it.copy(prefill = null) }

    fun loadProducts(projectId: String, then: (Set<String>) -> Unit = {}) {
        viewModelScope.launch {
            _start.update { it.copy(products = emptyList()) }
            val p = repo.products(projectId)
            _start.update { it.copy(products = p.orEmpty(), error = if (p == null) ModuleText.s(R.string.mod_wb_needs_network) else it.error) }
            p?.let { then(it.map { c -> c.id }.toSet()) }
        }
    }

    fun startBlock(lineId: String, projectId: String, productId: String, plan: Double?) {
        val s = _start.value
        val c = s.choices ?: return
        val shift = c.shifts.firstOrNull { it.id == s.shiftId } ?: WorkBlockRepository.ShiftChoice(c.shiftId, c.shiftName, c.shiftStartTime)
        val date = s.businessDate ?: c.businessDate
        val startAt = s.startText.takeIf { it.isNotBlank() }?.let { WorkBlockStart.typed(it) ?: return run {
            _start.update { it.copy(error = ModuleText.s(R.string.mod_wb_err_start)) }
        } }
        _start.update { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val r = repo.start(WorkBlockRepository.StartRequest(lineId, projectId, productId, shift.id, date, shift.startTime, plan, startAt))
            _start.update {
                when (r) {
                    is StartResult.Started -> {
                        val id = r.log.text("id").orEmpty()
                        repo.loadReference(projectId)
                        it.copy(busy = false, started = WorkBlockRef(id, lineId, shift.id, date),
                            changeover = if (r.plan.productChange) r.plan.startAt else null)
                    }
                    is StartResult.AlreadyOpen -> it.copy(busy = false, error = ModuleText.s(R.string.mod_wb_err_line_busy) +
                        (r.openedByName?.let { n -> " ($n)" } ?: ""))
                    is StartResult.Refused -> it.copy(busy = false, error = ModuleText.s(R.string.mod_wb_server_said, r.message ?: "?"))
                    StartResult.NotPaired -> it.copy(busy = false, error = ModuleText.s(R.string.mod_wb_needs_pairing))
                    StartResult.Offline -> it.copy(busy = false, error = ModuleText.s(R.string.mod_wb_needs_network))
                }
            }
        }
    }

    /** David, CA-34 6b: the changeover minutes after a product change, saved in the hour that holds the start. */
    suspend fun saveChangeover(ref: WorkBlockRef, at: LocalDateTime, minutes: Double): String? {
        val entry = repo.changeoverEntry(ref.logId, at, minutes) ?: return ModuleText.s(R.string.mod_wb_err_hour)
        return when (val o = repo.saveHours(ref.logId, listOf(entry))) {
            is SaveOutcome.Queued -> null
            is SaveOutcome.Refused -> refusal(o.why, o.hour, o.entered, o.working)
            SaveOutcome.NoServerTime -> ModuleText.s(R.string.mod_wb_no_server_time)
            SaveOutcome.NoBlock -> ModuleText.s(R.string.mod_wb_err_block)
            SaveOutcome.NotYours -> ModuleText.s(R.string.mod_wb_not_yours)
        }
    }

    fun startHandled() = _start.update { it.copy(started = null, changeover = null) }

    companion object {
        /** The Hour board's own refusal words (web ppr.logging.err_*), per rule. */
        fun refusal(why: SaveRefusal, hour: String?, entered: Int = 0, working: Int = 0): String {
            val h = hour ?: "?"
            return when (why) {
                SaveRefusal.BLOCK -> ModuleText.s(R.string.mod_wb_err_block)
                SaveRefusal.CLOSED -> ModuleText.s(R.string.mod_wb_err_closed)
                SaveRefusal.PLAN -> ModuleText.s(R.string.mod_wb_err_plan)
                SaveRefusal.TEXT_500 -> ModuleText.s(R.string.mod_wb_err_text, 500)
                SaveRefusal.TEXT_200 -> ModuleText.s(R.string.mod_wb_err_text, 200)
                SaveRefusal.HOUR -> ModuleText.s(R.string.mod_wb_err_hour)
                SaveRefusal.FUTURE -> ModuleText.s(R.string.mod_wb_err_future, h)
                SaveRefusal.QTY -> ModuleText.s(R.string.mod_wb_err_qty, h)
                SaveRefusal.MINUTES -> ModuleText.s(R.string.mod_wb_err_minutes, h)
                SaveRefusal.SCRAP_WHOLE -> ModuleText.s(R.string.mod_wb_err_scrap_whole, h)
                SaveRefusal.DT_CODE -> ModuleText.s(R.string.mod_wb_err_dt_code, h)
                SaveRefusal.DT_REASON -> ModuleText.s(R.string.mod_wb_err_dt_reason, h)
                SaveRefusal.PRODUCT -> ModuleText.s(R.string.mod_wb_err_product_project)
                SaveRefusal.SCRAP_CODE -> ModuleText.s(R.string.mod_wb_err_scrap_code, h)
                SaveRefusal.FOUND_AT -> ModuleText.s(R.string.mod_wb_err_found_at, h)
                SaveRefusal.OVER_HOUR -> ModuleText.s(R.string.mod_wb_err_over_hour, h, entered, working)
            }
        }
    }
}
