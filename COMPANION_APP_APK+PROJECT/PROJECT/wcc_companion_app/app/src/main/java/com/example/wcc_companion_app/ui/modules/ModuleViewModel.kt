package com.example.wcc_companion_app.ui.modules

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto
import com.example.wcc_companion_app.data.remote.models.jsonText
import com.example.wcc_companion_app.data.remote.serverMessage
import com.example.wcc_companion_app.ui.components.ModuleAccess
import com.example.wcc_companion_app.ui.theme.WccModule
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import retrofit2.Response
import java.time.LocalDate
import java.time.LocalDateTime
import javax.inject.Inject

/**
 * Module knob access + the PPR / PPCL / PCM rails (DR-01). Everything here is a read; the
 * module rails are fetched when the module is entered and on the menu's refresh swipe, and
 * held in memory only (no Room — the CMMS outbox and caches are untouched).
 */
@HiltViewModel
class ModuleViewModel @Inject constructor(
    private val api: WccApiService,
    private val usageStore: com.example.wcc_companion_app.data.repository.ModuleUsageStore,
    private val authRepository: com.example.wcc_companion_app.data.repository.AuthRepository,
    private val ppcl: com.example.wcc_companion_app.data.ppcl.PpclRepository,
    localeController: com.example.wcc_companion_app.data.locale.LocaleController,
) : ViewModel() {

    // CA-17: the cards' texts are resolved when they are built (ModuleText); this view model outlives the
    // activity a language change recreates, so the modules already loaded are rebuilt in the new language
    private val loadedModules = java.util.concurrent.ConcurrentHashMap.newKeySet<WccModule>()

    init {
        viewModelScope.launch {
            localeController.locale.drop(1).collect { loadedModules.toList().forEach { load(it) } }
        }
        // CA-67: a checklist sent, or refused, while its card is on screen - the Checklists cards read again
        viewModelScope.launch {
            ppcl.queueChanges().drop(1).collect { if (WccModule.PPCL in loadedModules) loadPpclEntry() }
        }
    }

    // ── time spent per module (favourites), per user on this phone ──

    private fun userKey(): String =
        authRepository.getCachedUsername() ?: authRepository.getCredentials()?.first ?: "unknown"

    private val _usage = MutableStateFlow(usageStore.timeMs(userKey()))
    val usage: StateFlow<Map<WccModule, Long>> = _usage.asStateFlow()

    private val _previous = MutableStateFlow(usageStore.previous(userKey()))
    val previous: StateFlow<WccModule?> = _previous.asStateFlow()

    private var activeModule: WccModule? = null
    private var activeSince: Long? = null

    /** The app is in front showing [module]: time from now on counts for it. */
    fun foreground(module: WccModule) {
        flush()
        activeModule = module
        activeSince = android.os.SystemClock.elapsedRealtime()
    }

    /** The app left the screen: stop counting. */
    fun background() {
        flush()
        activeSince = null
    }

    /** Books the time counted so far (also called every minute, so a killed process loses little). */
    fun flush() {
        val since = activeSince
        val m = activeModule
        if (since != null && m != null) {
            val now = android.os.SystemClock.elapsedRealtime()
            usageStore.addTime(userKey(), m, now - since)
            activeSince = now
        }
        _usage.value = usageStore.timeMs(userKey())
    }

    /** A switch happened: remember where we came from (the fast switch's fallback). */
    fun onSwitched(from: WccModule, to: WccModule) {
        if (from == to) return
        usageStore.setPrevious(userKey(), from)
        usageStore.markChosen(userKey())
        _previous.value = from
    }

    fun hasChosenModule(): Boolean = usageStore.hasChosen(userKey())
    fun markChosen() = usageStore.markChosen(userKey())

    override fun onCleared() {
        flush()
        super.onCleared()
    }

    private val _access = MutableStateFlow(
        mapOf(
            WccModule.CMMS to ModuleAccess.ALLOWED,
            // PCM has no access check on the server (no JSON API); its rail shows only the
            // signed-in person's own record, so it is always offered.
            WccModule.PCM to ModuleAccess.ALLOWED,
            WccModule.PPR to ModuleAccess.CHECKING,
            WccModule.PPCL to ModuleAccess.CHECKING,
        )
    )
    val access: StateFlow<Map<WccModule, ModuleAccess>> = _access.asStateFlow()

    /** Rail cards per category id ("ppr_shifts", …). A missing key = still loading. */
    private val _rails = MutableStateFlow<Map<String, List<ModuleRailItem>>>(emptyMap())
    val rails: StateFlow<Map<String, List<ModuleRailItem>>> = _rails.asStateFlow()

    /**
     * The raw answers behind the rails, for My Shift (CA-19) - the same fetches, never a second
     * request. A null field = not loaded yet; [pprCurrent] null after a load = PPR has no shifts.
     */
    internal data class ShiftData(
        val pprLoaded: Boolean = false,
        val pprCurrent: PprShiftClock.Current? = null,
        val pprShiftsFailed: Fetched.Failed? = null,
        val pprBoard: Fetched<com.example.wcc_companion_app.data.remote.models.PprDashboardDto>? = null,
        val ppclRecords: Fetched<com.example.wcc_companion_app.data.remote.models.PpclRecordsDto>? = null,
        val ppclOos: Fetched<com.example.wcc_companion_app.data.remote.models.PpclOosDto>? = null,
    )

    private val _shift = MutableStateFlow(ShiftData())
    internal val shift: StateFlow<ShiftData> = _shift.asStateFlow()

    /** CA-22: the full record behind a Records or Quality card - from the records already loaded, no new
     *  request. null when the card is not a record, or the record is older than that list. */
    internal fun ppclRecordFor(cardKey: String): PpclRecordDetail? {
        val id = when {
            cardKey.startsWith("ppcl-rec-") -> cardKey.removePrefix("ppcl-rec-")
            cardKey.startsWith("ppcl-oos-") -> cardKey.removePrefix("ppcl-oos-")
            else -> return null
        }
        val recs = (_shift.value.ppclRecords as? Fetched.Ok)?.value?.records.orEmpty()
        return recs.firstOrNull { it.jsonText("id") == id || it.jsonText("recordNumber") == id }
            ?.let { PpclRecordDetail.from(it) }
    }

    /** CA-21: the WorkBlocks rail's blocks, as last loaded (a card opens its block). */
    @Volatile private var lastHandoff: com.example.wcc_companion_app.data.remote.models.PprHandoffDto? = null

    /** CA-21: the block behind a WorkBlocks card, or null when the card is not a block. */
    internal fun pprBlockFor(cardKey: String): com.example.wcc_companion_app.ui.ppr.WorkBlockRef? {
        if (!cardKey.startsWith("ppr-wb-") || cardKey == ModuleRailItems.PPR_WB_START) return null
        val id = cardKey.removePrefix("ppr-wb-")
        val h = lastHandoff ?: return null
        val b = (h.open.orEmpty() + h.closed.orEmpty()).firstOrNull { it.jsonText("id") == id } ?: return null
        return com.example.wcc_companion_app.ui.ppr.WorkBlockRef(
            logId = id,
            lineId = b.jsonText("lineId") ?: return null,
            shiftId = b.jsonText("shiftId") ?: return null,
            businessDate = b.jsonText("businessDate") ?: return null,
        )
    }

    /** CA-21: an open block of this phone's user - its card says "Log hours" instead of "Details". */
    internal fun pprBlockIsOpen(cardKey: String): Boolean =
        lastHandoff?.open.orEmpty().any { "ppr-wb-" + it.jsonText("id") == cardKey }

    /**
     * CA-42: this user may log the open block (their own, or they may continue other people's - the server's rule,
     * [com.example.wcc_companion_app.data.ppr.WorkBlockAccess]); a colleague's block card then offers Details, not "Log hours".
     */
    internal fun pprBlockIsMine(cardKey: String): Boolean {
        val b = lastHandoff?.open.orEmpty().firstOrNull { "ppr-wb-" + it.jsonText("id") == cardKey } ?: return false
        val u = (_moduleMe.value[WccModule.PPR] as? Fetched.Ok)?.value?.user ?: return true   // not known yet: the server decides
        val projects = if (u.allProjects == true || u.projectIds == null) null else u.projectIds.toSet()
        return com.example.wcc_companion_app.data.ppr.WorkBlockAccess.canChange(b, u.id, u.permissions.orEmpty().toSet(), projects)
    }

    /** CA-21: the account may log production (ppr.execute) - the start card is shown only then. */
    private fun canLogPpr(): Boolean =
        (_moduleMe.value[WccModule.PPR] as? Fetched.Ok)?.value?.user?.permissions.orEmpty().contains("ppr.execute")

    /** CA-37: PPR shows this user only some projects (null projectIds or allProjects = every project). */
    private fun pprScopedToMyProjects(): Boolean {
        val u = (_moduleMe.value[WccModule.PPR] as? Fetched.Ok)?.value?.user ?: return false
        return u.allProjects != true && u.projectIds != null
    }

    /** CA-21: after a start or a close, the PPR menus read the server again. */
    fun reloadPpr() = load(WccModule.PPR)

    /** PCM: who is Responsible / Accountable for the machine last scanned or picked in Search. */
    private val _raci = MutableStateFlow<ModuleShift.RaciView?>(null)
    internal val raci: StateFlow<ModuleShift.RaciView?> = _raci.asStateFlow()
    private var raciJob: kotlinx.coroutines.Job? = null

    /**
     * Asks two audiences - people who can take a ticket and people it can be escalated to - so an
     * Accountable manager who never takes tickets still shows. Anyone in neither is not returned by
     * the server (get_team.php has no "everyone" audience).
     */
    fun loadRaci(equipId: Int, machine: String) {
        raciJob?.cancel()
        _raci.value = ModuleShift.RaciView.Loading(machine)
        raciJob = viewModelScope.launch {
            val pic = async { fetch { api.getTeamForEquipment(equipId, "ticket.pic") } }
            val esc = async { fetch { api.getTeamForEquipment(equipId, "ticket.escalation") } }
            val answers = listOf(pic.await(), esc.await())
            val ok = answers.filterIsInstance<Fetched.Ok<com.example.wcc_companion_app.data.remote.models.LegacyTeamResponseDto>>()
            _raci.value = if (ok.isEmpty()) {
                val f = answers.filterIsInstance<Fetched.Failed>().first()
                ModuleShift.RaciView.Failed(machine, ModuleRailItems.failed("raci", ModuleText.s(R.string.mod_what_raci), f).message)
            } else {
                ModuleShift.RaciView.Ready(machine, ModuleShift.raci(ok.flatMap { it.value.data.orEmpty() }))
            }
        }
    }

    fun clearRaci() {
        raciJob?.cancel()
        _raci.value = null
    }

    // ── Search in PPR / PPCL (CA-19) ──

    private val _search = MutableStateFlow(ModuleShift.SearchView())
    internal val search: StateFlow<ModuleShift.SearchView> = _search.asStateFlow()
    private var searchJob: kotlinx.coroutines.Job? = null
    private var scanJob: kotlinx.coroutines.Job? = null
    private var linesCache: List<ModuleShift.LineRow>? = null

    fun clearSearch() {
        searchJob?.cancel()
        scanJob?.cancel()
        linesCache = null
        _search.value = ModuleShift.SearchView()
    }

    private suspend fun pprLineRows(): Fetched<List<ModuleShift.LineRow>> {
        linesCache?.let { return Fetched.Ok(it) }
        return when (val f = fetch { api.pprLines() }) {
            is Fetched.Ok -> ModuleShift.lineRows(f.value.lines).also { linesCache = it }.let { Fetched.Ok(it) }
            is Fetched.Failed -> f
        }
    }

    /** Lines (matched on the phone - a short list) and products (the server's search). Blank = clear. */
    fun searchPpr(q: String) {
        searchJob?.cancel()
        if (q.trim().length < 2) { _search.update { it.copy(loading = false, error = null, lines = emptyList(), products = emptyList()) }; return }
        _search.update { it.copy(loading = true, error = null) }
        searchJob = viewModelScope.launch {
            val lines = async { pprLineRows() }
            val products = async { fetch { api.pprProducts(q.trim()) } }
            val l = lines.await()
            val p = products.await()
            _search.update {
                it.copy(
                    loading = false,
                    lines = (l as? Fetched.Ok)?.value?.let { all -> ModuleShift.linesMatching(all, q) }.orEmpty(),
                    products = (p as? Fetched.Ok)?.value?.products?.let { rows -> ModuleShift.productRows(rows) }.orEmpty(),
                    error = listOf(l, p).filterIsInstance<Fetched.Failed>().firstOrNull()
                        ?.let { f -> ModuleRailItems.failed("ppr-search", "PPR", f).message },
                )
            }
        }
    }

    /** What is open on one line on this shift, from the board My Shift already holds. */
    internal fun focusPprLine(title: String, lines: List<ModuleShift.LineRow>, note: String? = null) {
        val logs = (_shift.value.pprBoard as? Fetched.Ok)?.value?.logs
        val blocks = ModuleShift.blocksOn(logs, lines.map { it.id }.toSet())
        _search.update { it.copy(focus = ModuleShift.LineFocus(title, lines, blocks, note), note = null) }
    }

    /** A scanned machine: its CMMS line -> the PPR line(s) linked to it -> what is open there now. */
    fun scanPpr(code: String) {
        scanJob?.cancel()     // its own job: the debounced text search must not cancel a scan
        _search.update { it.copy(loading = true, error = null, note = null) }
        scanJob = viewModelScope.launch {
            val look = fetch { api.scanLookup(code) }
            val data = (look as? Fetched.Ok)?.value?.data
            val hits = data?.hits.orEmpty().map { it.kind to it.data }
            val machine = ModuleShift.machineOf(hits)
            when {
                look is Fetched.Failed -> _search.update { it.copy(loading = false, error = ModuleRailItems.failed("scan", "\"$code\"", look).message) }
                machine == null -> _search.update { it.copy(loading = false, note = ModuleText.s(R.string.ui_search_scan_not_machine, code)) }
                else -> when (val l = pprLineRows()) {
                    is Fetched.Failed -> _search.update { it.copy(loading = false, error = ModuleRailItems.failed("ppr-lines", ModuleText.s(R.string.mod_what_ppr_lines), l).message) }
                    is Fetched.Ok -> {
                        val linked = ModuleShift.linesForCmmsLine(l.value, ModuleShift.cmmsLineOf(hits))
                        _search.update { it.copy(loading = false) }
                        focusPprLine(machine.second, linked,
                            if (linked.isEmpty()) ModuleText.s(R.string.mod_search_line_not_set_up) else null)
                    }
                }
            }
        }
    }

    /** Checklist records matching a lot, record number, line ... (also a scanned lot label). */
    fun searchPpcl(q: String) {
        searchJob?.cancel()
        if (q.trim().length < 2) { _search.update { it.copy(loading = false, error = null, records = emptyList()) }; return }
        _search.update { it.copy(loading = true, error = null) }
        searchJob = viewModelScope.launch {
            when (val r = fetch { api.ppclSearch(q.trim()) }) {
                is Fetched.Ok -> _search.update { it.copy(loading = false, records = ModuleShift.records(r.value.records)) }
                is Fetched.Failed -> _search.update { it.copy(loading = false, records = emptyList(), error = ModuleRailItems.failed("ppcl-search", ModuleText.s(R.string.mod_what_records), r).message) }
            }
        }
    }

    /** PPR's and PPCL's own "who am I" answers - the switcher's access check and Profile's access card. */
    private val _moduleMe = MutableStateFlow<Map<WccModule, Fetched<ModuleMeResponseDto>>>(emptyMap())
    internal val moduleMe: StateFlow<Map<WccModule, Fetched<ModuleMeResponseDto>>> = _moduleMe.asStateFlow()

    /** Ask PPR and PPCL whether this sign-in may view them. Called when the knob or Profile opens. */
    fun refreshAccess() {
        viewModelScope.launch {
            val ppr = async { fetch { api.pprMe() } }
            val ppcl = async { fetch { api.ppclMe() } }
            val p = ppr.await()
            val q = ppcl.await()
            _moduleMe.update { it + mapOf(WccModule.PPR to p, WccModule.PPCL to q) }
            _access.update { it + mapOf(WccModule.PPR to accessOf(p, "ppr.view"), WccModule.PPCL to accessOf(q, "ppcl.view")) }
        }
    }

    // same outcomes as before: a network failure has no code (UNREACHABLE), a 2xx without a body is DENIED
    private fun accessOf(f: Fetched<ModuleMeResponseDto>, perm: String): ModuleAccess = when (f) {
        is Fetched.Ok -> moduleAccessFrom(200, f.value.user?.permissions, perm)
        is Fetched.Failed -> moduleAccessFrom(f.httpCode, null, perm)
    }

    fun load(module: WccModule) {
        if (module != WccModule.CMMS) loadedModules += module
        when (module) {
            WccModule.CMMS -> Unit
            WccModule.PPR -> loadPpr()
            WccModule.PPCL -> loadPpcl()
            WccModule.PCM -> loadPcm()
        }
    }

    private fun publish(vararg entries: Pair<String, List<ModuleRailItem>>) {
        _rails.update { it + entries }
    }

    private fun loadPpr() {
        viewModelScope.launch {
            // CA-21: the WorkBlocks rail needs who I am (my blocks marked, the start card for ppr.execute). After a
            // cold start straight into PPR neither the knob nor Profile has asked yet - the start card never showed.
            if (_moduleMe.value[WccModule.PPR] !is Fetched.Ok) {
                val me = fetch { api.pprMe() }
                _moduleMe.update { it + (WccModule.PPR to me) }
                _access.update { it + (WccModule.PPR to accessOf(me, "ppr.view")) }
            }
            val now = LocalDateTime.now()
            when (val shifts = fetch { api.pprShifts() }) {
                is Fetched.Failed -> {
                    val f = ModuleRailItems.failed("ppr", ModuleText.s(R.string.mod_what_ppr_shifts), shifts)
                    publish(PPR_SHIFTS to listOf(f), PPR_BOARD to listOf(f), PPR_HANDOVER to listOf(f),
                        PPR_PLAN to listOf(f), PPR_LINES to listOf(f), PPR_BLOCKS to listOf(f))
                    _shift.update { it.copy(pprLoaded = true, pprCurrent = null, pprShiftsFailed = shifts, pprBoard = null) }
                }
                is Fetched.Ok -> {
                    val list = shifts.value.shifts.orEmpty()
                    publish(PPR_SHIFTS to ModuleRailItems.pprShifts(list, now))
                    val cur = PprShiftClock.current(list, now)
                    if (cur == null) {
                        val none = ModuleRailItem.Notice("ppr-noshift", ModuleGlyph.INFO, ModuleText.s(R.string.mod_ppr_no_shift_title), ModuleText.s(R.string.mod_ppr_no_shift_msg))
                        publish(PPR_BOARD to listOf(none), PPR_HANDOVER to listOf(none),
                            PPR_PLAN to listOf(none), PPR_LINES to listOf(none), PPR_BLOCKS to listOf(none))
                        _shift.update { it.copy(pprLoaded = true, pprCurrent = null, pprShiftsFailed = null, pprBoard = null) }
                        return@launch
                    }
                    val date = cur.businessDate.toString()
                    val id = cur.shift.id.orEmpty()
                    val name = cur.shift.name ?: id
                    val board = async { fetch { api.pprDashboard(date, id) } }
                    val hand = async { fetch { api.pprHandoff(date, id) } }
                    val plan = async { fetch { api.pprSchedule(date, id) } }        // CA-21
                    val day = async { fetch { api.pprDayStatus(date) } }            // CA-21
                    val boardAnswer = board.await()
                    _shift.update { it.copy(pprLoaded = true, pprCurrent = cur, pprShiftsFailed = null, pprBoard = boardAnswer) }
                    val handAnswer = hand.await()
                    lastHandoff = (handAnswer as? Fetched.Ok)?.value   // CA-21: the blocks behind the WorkBlocks cards
                    // PPR assigns no line to a person: "my line" = the line of my own open WorkBlock
                    val me = (_moduleMe.value[WccModule.PPR] as? Fetched.Ok)?.value?.user?.id
                    val myLine = (handAnswer as? Fetched.Ok)?.value?.open.orEmpty()
                        .firstOrNull { me != null && it.jsonText("openedBy") == me }?.jsonText("lineId")
                    publish(
                        PPR_BOARD to when (val b = boardAnswer) {
                            is Fetched.Ok -> ModuleRailItems.pprBoard(b.value, name, cur.running, scopedToMyProjects = pprScopedToMyProjects())
                            is Fetched.Failed -> listOf(ModuleRailItems.failed("ppr-board", ModuleText.s(R.string.mod_what_board), b))
                        },
                        PPR_HANDOVER to when (val h = handAnswer) {
                            is Fetched.Ok -> ModuleRailItems.pprHandover(h.value, cur.running)
                            is Fetched.Failed -> listOf(ModuleRailItems.failed("ppr-handover", ModuleText.s(R.string.mod_what_handover), h))
                        },
                        PPR_BLOCKS to (if (canLogPpr()) listOf(ModuleRailItems.pprStartCard()) else emptyList()) + when (val h = handAnswer) {
                            is Fetched.Ok -> ModuleRailItems.pprBlocks(h.value, me)
                            is Fetched.Failed -> listOf(ModuleRailItems.failed("ppr-blocks", ModuleText.s(R.string.mod_what_blocks), h))
                        },
                        PPR_PLAN to when (val p = plan.await()) {
                            is Fetched.Ok -> ModuleRailItems.pprPlan(p.value, myLine)
                            is Fetched.Failed -> listOf(ModuleRailItems.failed("ppr-plan", ModuleText.s(R.string.mod_what_plan), p))
                        },
                        PPR_LINES to when (val d = day.await()) {
                            is Fetched.Ok -> ModuleRailItems.pprLines(d.value, id, name)
                            is Fetched.Failed -> listOf(ModuleRailItems.failed("ppr-lines", ModuleText.s(R.string.mod_what_lines), d))
                        },
                    )
                }
            }
        }
    }

    private fun loadPpcl() {
        viewModelScope.launch {
            val today = LocalDate.now()
            val weekAgo = today.minusDays(7)
            val oos = async { fetch { api.ppclOos(today.toString()) } }
            val recs = async { fetch { api.ppclRecords(weekAgo.toString()) } }
            val byLine = async { fetch { api.ppclBreakdown("by-line", weekAgo.toString()) } }        // CA-22
            val byProc = async { fetch { api.ppclBreakdown("by-process", weekAgo.toString()) } }     // CA-22
            launch { loadPpclEntry() }                                                                 // CA-22
            val oosAnswer = oos.await()
            val recsAnswer = recs.await()
            _shift.update { it.copy(ppclOos = oosAnswer, ppclRecords = recsAnswer) }
            publish(
                PPCL_BY_LINE to when (val b = byLine.await()) {
                    is Fetched.Ok -> ModuleRailItems.ppclBreakdown(b.value, byProcess = false, since = weekAgo.toString())
                    is Fetched.Failed -> listOf(ModuleRailItems.failed("ppcl-by-line", ModuleText.s(R.string.mod_what_by_line), b))
                },
                PPCL_BY_PROCESS to when (val b = byProc.await()) {
                    is Fetched.Ok -> ModuleRailItems.ppclBreakdown(b.value, byProcess = true, since = weekAgo.toString())
                    is Fetched.Failed -> listOf(ModuleRailItems.failed("ppcl-by-process", ModuleText.s(R.string.mod_what_by_process), b))
                },
                PPCL_QUALITY to when (val o = oosAnswer) {
                    is Fetched.Ok -> ModuleRailItems.ppclQuality(o.value, today.toString())
                    is Fetched.Failed -> listOf(ModuleRailItems.failed("ppcl-quality", ModuleText.s(R.string.mod_what_quality), o))
                },
                PPCL_RECORDS to when (val r = recsAnswer) {
                    is Fetched.Ok -> ModuleRailItems.ppclRecords(r.value, weekAgo.toString())
                    is Fetched.Failed -> listOf(ModuleRailItems.failed("ppcl-records", ModuleText.s(R.string.mod_what_records), r))
                },
            )
        }
    }

    /** CA-22: what the Checklists / Approvals cards were built from (a card opens its draft or request). */
    @Volatile private var ppclQueue: List<com.example.wcc_companion_app.data.ppcl.PpclRequest> = emptyList()
    @Volatile private var ppclQueued: Set<String> = emptySet()

    /** CA-22: Checklists (start + this phone's drafts) and Approvals (the engineer's queue + the operator's requests). */
    private suspend fun loadPpclEntry() {
        val perms = (_moduleMe.value[WccModule.PPCL] as? Fetched.Ok)?.value?.user?.permissions?.toSet() ?: ppcl.permissions()
        val store = ppcl.store()
        val mine = ppcl.mine() ?: ppcl.mineKept()
        val approver = "ppcl.override.approve" in perms || "ppcl.audit.view" in perms
        val queue = if (approver) ppcl.queue() else null
        ppclQueue = queue?.second.orEmpty()
        ppclQueued = ppcl.inOutbox()
        publish(
            PPCL_RUN to com.example.wcc_companion_app.ui.ppcl.PpclRailItems.checklists(store, ppcl.drafts(), ppclQueued, mine, canStart = "ppcl.execute" in perms,
                refused = ppcl.refused()),
            PPCL_APPROVALS to com.example.wcc_companion_app.ui.ppcl.PpclRailItems.approvals(queue?.second, queue?.first ?: false, approver && queue == null, mine),
        )
    }

    /** CA-22: after a checklist closes, a start, a request or a decision, the two entry menus read again. */
    fun reloadPpclEntry() { viewModelScope.launch { loadPpclEntry() } }

    /** CA-22: the draft behind a Checklists card - null for the start card and for one already in the sync queue. */
    internal fun ppclDraftFor(cardKey: String): String? {
        if (!cardKey.startsWith(com.example.wcc_companion_app.ui.ppcl.PpclRailItems.DRAFT)) return null
        return cardKey.removePrefix(com.example.wcc_companion_app.ui.ppcl.PpclRailItems.DRAFT).takeIf { it !in ppclQueued }
    }

    /** CA-22: the request behind an engineer's queue card, when this engineer may decide it. */
    internal fun ppclRequestFor(cardKey: String): com.example.wcc_companion_app.data.ppcl.PpclRequest? =
        ppclQueue.firstOrNull { com.example.wcc_companion_app.ui.ppcl.PpclRailItems.QUEUE + it.id == cardKey && it.canDecide }

    private fun loadPcm() {
        viewModelScope.launch {
            when (val a = fetch { api.getProfileAchievements() }) {
                is Fetched.Ok -> {
                    val data = a.value.data
                    if (data == null) {
                        val f = ModuleRailItems.failed("pcm", ModuleText.s(R.string.mod_what_pcm), Fetched.Failed(200, a.value.message))
                        publish(PCM_SKILLS to listOf(f), PCM_CERTS to listOf(f), PCM_LADDER to listOf(f))
                    } else {
                        publish(
                            PCM_SKILLS to ModuleRailItems.pcmSkills(data),
                            PCM_CERTS to ModuleRailItems.pcmCerts(data, LocalDate.now()),
                            PCM_LADDER to ModuleRailItems.pcmLadder(data),
                        )
                    }
                }
                is Fetched.Failed -> {
                    val f = ModuleRailItems.failed("pcm", ModuleText.s(R.string.mod_what_pcm), a)
                    publish(PCM_SKILLS to listOf(f), PCM_CERTS to listOf(f), PCM_LADDER to listOf(f))
                }
            }
        }
    }

    private suspend fun <T> fetch(call: suspend () -> Response<T>): Fetched<T> = try {
        val r = call()
        val body = r.body()
        if (r.isSuccessful && body != null) Fetched.Ok(body) else Fetched.Failed(r.code(), r.serverMessage())
    } catch (_: Exception) {
        Fetched.Failed(null, null)
    }

    companion object {
        const val PPR_SHIFTS = "ppr_shifts"
        const val PPR_BOARD = "ppr_board"
        const val PPR_HANDOVER = "ppr_handover"
        const val PPCL_QUALITY = "ppcl_quality"
        const val PPCL_RECORDS = "ppcl_records"
        const val PPR_PLAN = "ppr_plan"                 // CA-21
        const val PPR_LINES = "ppr_lines"               // CA-21
        const val PPR_BLOCKS = "ppr_blocks"             // CA-21
        const val PPCL_BY_LINE = "ppcl_by_line"         // CA-22
        const val PPCL_BY_PROCESS = "ppcl_by_process"   // CA-22
        const val PPCL_RUN = "ppcl_run"                 // CA-22 entry
        const val PPCL_APPROVALS = "ppcl_approvals"     // CA-22 entry (web X-10)
        const val PCM_SKILLS = "pcm_skills"
        const val PCM_CERTS = "pcm_certs"
        const val PCM_LADDER = "pcm_ladder"
    }
}
