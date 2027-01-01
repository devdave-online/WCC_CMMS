package com.example.wcc_companion_app.ui.ppcl

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.ppcl.PpclConfig
import com.example.wcc_companion_app.data.ppcl.PpclJudge
import com.example.wcc_companion_app.data.ppcl.PpclParam
import com.example.wcc_companion_app.data.ppcl.PpclReading
import com.example.wcc_companion_app.data.ppcl.PpclRegister
import com.example.wcc_companion_app.data.ppcl.PpclRepository
import com.example.wcc_companion_app.data.ppcl.PpclRequest
import com.example.wcc_companion_app.data.ppcl.PpclRun
import com.example.wcc_companion_app.data.ppcl.PpclSet
import com.example.wcc_companion_app.data.ppcl.PpclStore
import com.example.wcc_companion_app.ui.modules.ModuleText
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * CA-22: a PPCL checklist on the phone - starting one, filling it (kept as a draft), asking an engineer's approval
 * for an out-of-limit value (web X-10), registering it (queued); and an engineer deciding a request from their phone.
 * Every rule lives in data/ppcl; this turns the answers into words.
 */
@HiltViewModel
class PpclRunViewModel @Inject constructor(
    private val repo: PpclRepository,
    private val evidence: com.example.wcc_companion_app.data.repository.EvidenceRepository,
) : ViewModel() {

    data class Ui(
        val loading: Boolean = true,
        val store: PpclStore? = null,
        val run: PpclRun? = null,
        val config: PpclConfig? = null,
        /** the operator's own requests (to show waiting / approved / rejected per value) */
        val mine: List<PpclRequest> = emptyList(),
        val message: String? = null,
        val missing: List<PpclRegister.Missing> = emptyList(),
        val busy: Boolean = false,
        /** the registration is queued: the screen closes */
        val registered: Boolean = false,
        val offline: Boolean = false,
        /** CA-67: the server refused this checklist's registration - its own words, in full (the card cuts them) */
        val refusedWhy: String? = null,
        /** CA-102: how many times Register was refused for what is missing - each time the form shows the list */
        val missingShown: Int = 0,
    )

    private val _ui = MutableStateFlow(Ui())
    val ui: StateFlow<Ui> = _ui.asStateFlow()

    /** The start form: the configurations and lines (fresh, or the phone's copy). */
    fun loadStore() {
        viewModelScope.launch {
            val s = repo.store()
            _ui.update { it.copy(loading = false, store = s, offline = s == null) }
        }
    }

    fun start(configId: String, lineId: String): String = repo.start(configId, lineId).id

    /** Opens a checklist (a draft on the phone) and the requests already asked for it. */
    fun open(runId: String) {
        val run = repo.draft(runId)
        _ui.update { it.copy(run = run, loading = true, registered = false, missing = emptyList(), message = null) }
        viewModelScope.launch {
            val s = repo.store()
            val mine = repo.mine() ?: repo.mineKept()
            val refused = repo.refused()
            _ui.update { it.copy(loading = false, store = s, config = s?.configs?.firstOrNull { c -> c.id == run?.configId }, mine = mine, offline = s == null,
                refusedWhy = run?.id?.takeIf { id -> id in refused }?.let { id -> refused[id]?.takeIf { w -> w.isNotBlank() } ?: ModuleText.s(R.string.mod_pc_refused_line) }) }
        }
    }

    /** Every change is kept at once: a draft survives the app being closed. */
    fun edit(change: (PpclRun) -> PpclRun) {
        val r = _ui.value.run ?: return
        val next = change(r)
        repo.save(next)
        _ui.update { it.copy(run = next, missing = emptyList()) }
    }

    fun setReading(set: PpclSet, p: PpclParam, r: PpclReading) = edit { it.with(set.id, p.id, r) }

    fun judged(set: PpclSet, p: PpclParam): PpclJudge.Result? {
        val c = _ui.value.config ?: return null
        val run = _ui.value.run ?: return null
        return PpclJudge.judge(c.effective(p, run.lineId), run.reading(set.id, p.id))
    }

    /** The server's clock (the plant's), for a date / time field's Now. */
    fun now(): java.time.LocalDateTime = repo.serverNow()

    fun ask(set: PpclSet, p: PpclParam, note: String) {
        val run = _ui.value.run ?: return
        _ui.update { it.copy(busy = true) }
        viewModelScope.launch {
            val text = when (val a = repo.ask(run, set, p, note)) {
                is PpclRepository.Asked.Ok -> ModuleText.s(R.string.mod_pc_asked)
                is PpclRepository.Asked.Refused -> askRefusal(a.reason, a.message)
                PpclRepository.Asked.NotPaired -> ModuleText.s(R.string.mod_pc_needs_pairing)
                PpclRepository.Asked.Offline -> ModuleText.s(R.string.mod_pc_needs_network)
            }
            val mine = repo.mine() ?: repo.mineKept()
            _ui.update { it.copy(busy = false, message = text, mine = mine) }
        }
    }

    fun refreshRequests() {
        viewModelScope.launch { repo.mine()?.let { m -> _ui.update { it.copy(mine = m) } } }
    }

    fun register() {
        val c = _ui.value.config ?: return
        val run = _ui.value.run ?: return
        _ui.update { it.copy(busy = true) }
        viewModelScope.launch {
            val mine = repo.mine() ?: repo.mineKept()
            when (val r = repo.register(c, run, mine)) {
                PpclRepository.Registered.Queued -> _ui.update { it.copy(busy = false, registered = true, mine = mine) }
                is PpclRepository.Registered.Missing -> _ui.update { it.copy(busy = false, missing = r.what, mine = mine, missingShown = it.missingShown + 1) }
                PpclRepository.Registered.NotPaired -> _ui.update { it.copy(busy = false, mine = mine, message = ModuleText.s(R.string.mod_pc_needs_pairing)) }
            }
        }
    }

    fun discard(onDone: () -> Unit) {
        val run = _ui.value.run ?: return onDone()
        viewModelScope.launch { repo.discard(run); evidence.deleteForPpcl(run.id); onDone() }
    }

    // ── photos: kept with the checklist, sent to its record once it is registered ──

    fun photos(runId: String): kotlinx.coroutines.flow.Flow<List<com.example.wcc_companion_app.data.local.entity.PendingMediaEntity>> =
        evidence.observeForPpcl(runId)

    fun addPhoto(uri: android.net.Uri, mimeType: String) {
        val run = _ui.value.run ?: return
        viewModelScope.launch {
            try {
                evidence.enqueueFromUri(com.example.wcc_companion_app.data.repository.EvidenceRepository.PPCL, run.id, uri, mimeType, held = true)
            } catch (e: Exception) {
                if (e is kotlinx.coroutines.CancellationException) throw e
                android.util.Log.e("WccEvidence", "PPCL photo enqueue failed", e)
            }
        }
    }

    fun removePhoto(mediaId: String) { viewModelScope.launch { evidence.deleteLocal(mediaId) } }

    fun dismissMessage() = _ui.update { it.copy(message = null) }

    // ── an engineer deciding ──

    data class DecideUi(val busy: Boolean = false, val error: String? = null, val done: PpclRequest? = null)

    private val _decide = MutableStateFlow(DecideUi())
    val decide: StateFlow<DecideUi> = _decide.asStateFlow()

    fun decide(r: PpclRequest, approve: Boolean, reason: String, signature: String?) {
        if (reason.isBlank()) { _decide.value = DecideUi(error = ModuleText.s(R.string.mod_pc_reason_needed)); return }
        if (reason.trim().codePointCount(0, reason.trim().length) > 200) { _decide.value = DecideUi(error = ModuleText.s(R.string.mod_pc_reason_too_long)); return }
        if (approve && r.mustSign && signature == null) { _decide.value = DecideUi(error = ModuleText.s(R.string.mod_pc_signature_needed)); return }
        _decide.value = DecideUi(busy = true)
        viewModelScope.launch {
            _decide.value = when (val d = repo.decide(r.id, approve, reason, signature)) {
                is PpclRepository.Decided.Ok -> DecideUi(done = d.request)
                is PpclRepository.Decided.Refused -> DecideUi(error = decideRefusal(d.reason, d.message))
                PpclRepository.Decided.Offline -> DecideUi(error = ModuleText.s(R.string.mod_pc_needs_network))
            }
        }
    }

    fun decideReset() { _decide.value = DecideUi() }

    companion object {
        /** The latest request for this value, if any (the same checklist, line, set, parameter and value). */
        fun requestFor(mine: List<PpclRequest>, run: PpclRun, set: PpclSet, p: PpclParam, approvalValue: String?): PpclRequest? =
            mine.filter { it.processId == run.configId && it.lineId == run.lineId && it.setId == set.id && it.paramId == p.id }
                .firstOrNull { approvalValue == null || it.value == approvalValue }

        /** The X-10 reasons in the app's words; anything else in the server's own (decided on the code, not the text). */
        fun askRefusal(reason: String?, message: String?): String = when (reason) {
            "already_waiting" -> ModuleText.s(R.string.mod_pc_already_waiting)
            "asked_twice" -> ModuleText.s(R.string.mod_pc_asked_twice)
            "not_out_of_limit" -> ModuleText.s(R.string.mod_pc_not_out_of_limit)
            "no_permission" -> ModuleText.s(R.string.mod_pc_no_permission)
            else -> ModuleText.s(R.string.mod_wb_server_said, message ?: reason ?: "?")
        }

        fun decideRefusal(reason: String?, message: String?): String = when (reason) {
            "expired" -> ModuleText.s(R.string.mod_pc_expired)
            "not_pending" -> ModuleText.s(R.string.mod_pc_not_pending)
            "same_engineer" -> ModuleText.s(R.string.mod_pc_same_engineer)
            "own_request" -> ModuleText.s(R.string.mod_pc_own_request)
            "signature_needed", "bad_signature" -> ModuleText.s(R.string.mod_pc_signature_needed)
            "reason_needed" -> ModuleText.s(R.string.mod_pc_reason_needed)
            "reason_too_long" -> ModuleText.s(R.string.mod_pc_reason_too_long)
            else -> ModuleText.s(R.string.mod_wb_server_said, message ?: reason ?: "?")
        }
    }
}
