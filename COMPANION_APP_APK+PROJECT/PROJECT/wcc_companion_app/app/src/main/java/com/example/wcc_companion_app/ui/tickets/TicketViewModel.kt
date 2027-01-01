package com.example.wcc_companion_app.ui.tickets

import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.*
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.repository.EvidenceRepository
import com.example.wcc_companion_app.data.repository.ReferenceCacheRepository
import com.example.wcc_companion_app.data.repository.TicketCycleRepository
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import com.example.wcc_companion_app.data.sync.SyncScheduler
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class TicketViewModel @Inject constructor(
    private val apiService: WccApiService,
    private val authRepository: AuthRepository,
    private val ticketRepo: TicketCycleRepository,
    private val referenceRepo: ReferenceCacheRepository,
    private val syncCoordinator: SyncCoordinator,
    private val evidenceRepo: EvidenceRepository,
    private val syncScheduler: SyncScheduler,
    /** CA-94: the take-over's typing, kept per ticket on this phone */
    val takeoverDrafts: TakeoverDraftStore,
) : ViewModel() {

    /** CA-31 / X-11: offer Close only with closeout_tickets. Unknown (no /me answer yet) offers it: the
     *  server still refuses with a plain reason, and an offline close-out is kept, never lost. */
    val canSignOff: StateFlow<Boolean> = authRepository.granted.map {
        com.example.wcc_companion_app.data.repository.AccountRights.canSignOff(it)
    }.stateIn(viewModelScope, SharingStarted.Eagerly,
        com.example.wcc_companion_app.data.repository.AccountRights.canSignOff(authRepository.granted.value))

    /** CA-38 / OP-64: offer Hold only with hold_tickets (unknown offers it, like Close). */
    /** CA-55: what the server says after a save, in the person's language (AppShell shows it). */
    private val _notices = kotlinx.coroutines.flow.MutableSharedFlow<String>(extraBufferCapacity = 4)
    val notices: kotlinx.coroutines.flow.SharedFlow<String> = _notices

    val canHold: StateFlow<Boolean> = authRepository.granted.map {
        com.example.wcc_companion_app.data.repository.AccountRights.canHold(it)
    }.stateIn(viewModelScope, SharingStarted.Eagerly,
        com.example.wcc_companion_app.data.repository.AccountRights.canHold(authRepository.granted.value))

    /** Always from Room — survives offline. */
    val tickets: StateFlow<List<TicketDto>> = ticketRepo.liveTickets.stateIn(
        viewModelScope,
        SharingStarted.WhileSubscribed(5_000),
        emptyList()
    )

    private val _isLoading = MutableStateFlow(false)
    val isLoading: StateFlow<Boolean> = _isLoading.asStateFlow()

    private val _teamMembers = MutableStateFlow<List<TeamMemberDto>>(emptyList())
    val teamMembers: StateFlow<List<TeamMemberDto>> = _teamMembers.asStateFlow()

    /** Inventory for takeover parts picker — Room-backed with network refresh. */
    val inventory: StateFlow<List<InventoryPartDto>> = referenceRepo.parts.stateIn(
        viewModelScope,
        SharingStarted.WhileSubscribed(5_000),
        emptyList()
    )

    init {
        // CA-28: no pulls here any more - AppShell's boot sync (a frame later) pulls the tickets and
        // parts into Room, which this ViewModel already shows; the team list waits for the sign-in
        // (refreshTeam), where it used to be asked first and always answered 401.
        syncCoordinator.start()
    }

    /** The technicians list (a session endpoint): after the boot sync has signed in. */
    fun refreshTeam() {
        viewModelScope.launch {
            try {
                val teamResponse = apiService.getTeamMembers("technical")
                if (teamResponse.isSuccessful) {
                    teamResponse.body()?.data?.let { _teamMembers.value = it }
                }
            } catch (_: Exception) {
                // keep the last list
            }
        }
    }

    fun refreshReferenceData() {
        viewModelScope.launch {
            try {
                val teamResponse = apiService.getTeamMembers("technical")
                if (teamResponse.isSuccessful) {
                    teamResponse.body()?.data?.let { _teamMembers.value = it }
                }
                referenceRepo.pullParts()
            } catch (_: Exception) {
                // Keep local parts
            }
        }
    }

    fun loadTickets() {
        viewModelScope.launch {
            _isLoading.value = true
            try {
                ticketRepo.pullActiveTickets()
            } finally {
                _isLoading.value = false
            }
        }
    }

    fun submitTakeover(
        request: TakeoverRequestDto,
        onComplete: () -> Unit,
        onError: (String) -> Unit = {}
    ) {
        viewModelScope.launch {
            ticketRepo.submitTakeover(
                request = request,
                onComplete = { notice ->
                    notice?.let { _notices.tryEmit(it) }
                    onComplete()
                },
                onError = onError
            )
        }
    }

    fun submitHold(
        request: HoldRequestDto,
        onComplete: () -> Unit,
        onError: (String) -> Unit = {}
    ) {
        viewModelScope.launch {
            ticketRepo.submitHold(request, onComplete, onError)
        }
    }

    fun submitCloseout(
        request: CloseoutRequestDto,
        onComplete: () -> Unit,
        onError: (String) -> Unit = {}
    ) {
        viewModelScope.launch {
            ticketRepo.submitCloseout(request, onComplete, onError)
        }
    }

    /**
     * CA-79 (Redmi A5, 10 Dec): null = the server could not be asked (offline), which is not "no actions" - the
     * ticket page said "No actions logged yet" and "Not started" for a ticket already worked on.
     */
    suspend fun fetchTicketActionsOrNull(ticketId: String): List<TicketActionDto>? = if (!ticketRepo.isOnlineNow()) null else try {
        // offline: answer at once (each call waited up to 15 s, the page loaded about 30 s)
        val response = apiService.getTicketActions(ticketId)
        if (response.isSuccessful) response.body()?.data ?: emptyList() else null
    } catch (e: Exception) {
        if (e is kotlinx.coroutines.CancellationException) throw e
        null
    }

    /** CA-79: null = the server could not be asked (offline), which is not "no comments". */
    suspend fun fetchTicketCommentsOrNull(ticketId: String): List<TicketCommentDto>? = if (!ticketRepo.isOnlineNow()) null else try {
        val response = apiService.getTicketComments(ticketId)
        if (response.isSuccessful && response.body()?.status == "success") response.body()?.data ?: emptyList() else null
    } catch (e: Exception) {
        if (e is kotlinx.coroutines.CancellationException) throw e
        null
    }

    suspend fun fetchTicketActions(ticketId: String): List<TicketActionDto> {
        return try {
            val response = apiService.getTicketActions(ticketId)
            if (response.isSuccessful) {
                response.body()?.data ?: emptyList()
            } else {
                emptyList()
            }
        } catch (e: Exception) {
            emptyList()
        }
    }

    suspend fun fetchEquipmentName(equipId: Int): String? {
        // CA-79: the phone's own copy first offline (it has every machine), the server's word when it answers
        if (!ticketRepo.isOnlineNow()) return referenceRepo.storedEquipmentName(equipId)
        return try {
            val response = apiService.getEquipment(equipId)
            if (response.isSuccessful) response.body()?.data?.equip_name ?: referenceRepo.storedEquipmentName(equipId)
            else referenceRepo.storedEquipmentName(equipId)
        } catch (e: Exception) {
            if (e is kotlinx.coroutines.CancellationException) throw e
            referenceRepo.storedEquipmentName(equipId)
        }
    }

    /** CA-76: this person's comments on the ticket that wait in the Sync queue (shown as "Not sent yet"). */
    suspend fun pendingComments(ticketId: String): List<String> = ticketRepo.pendingComments(ticketId)

    /** The signed-in person as the ticket's comments name them. */
    fun myName(): String? = authRepository.getCachedFullName() ?: authRepository.getCachedUsername()

    suspend fun fetchTicketComments(ticketId: String): List<TicketCommentDto> {
        return try {
            val response = apiService.getTicketComments(ticketId)
            if (response.isSuccessful && response.body()?.status == "success") {
                response.body()?.data ?: emptyList()
            } else {
                emptyList()
            }
        } catch (e: Exception) {
            emptyList()
        }
    }

    fun addComment(
        ticketId: String,
        text: String,
        onComplete: () -> Unit,
        onError: (String) -> Unit = {}
    ) {
        viewModelScope.launch {
            ticketRepo.addComment(ticketId, text, onComplete, onError)
        }
    }

    fun observeEvidence(ticketId: String): Flow<List<PendingMediaEntity>> =
        evidenceRepo.observeForTicket(ticketId)

    fun addEvidence(ticketId: String, uri: Uri, mimeType: String) {
        viewModelScope.launch {
            try {
                evidenceRepo.enqueueFromUri("TICKET", ticketId, uri, mimeType)
                syncScheduler.enqueueOutboxDrain()
            } catch (e: Exception) {
                android.util.Log.e("WccEvidence", "Ticket photo enqueue failed", e)
            }
        }
    }

    fun removeEvidence(mediaId: String) {
        viewModelScope.launch { evidenceRepo.deleteLocal(mediaId) }
    }

    fun keepLocalConflict(ticketId: String) {
        viewModelScope.launch { ticketRepo.keepLocalOnConflict(ticketId) }
    }

    fun discardLocalConflict(ticketId: String) {
        viewModelScope.launch { ticketRepo.discardLocalOnConflict(ticketId) }
    }
}
