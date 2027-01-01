package com.example.wcc_companion_app.ui.sync

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.local.dao.PendingMediaDao
import com.example.wcc_companion_app.data.local.dao.PendingOpDao
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import com.example.wcc_companion_app.data.local.entity.PendingTicketOpEntity
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * The signed-in person's queue (CA-04): what is still to send, what the server refused (kept,
 * with its reason), and how much of other people's work waits on this phone for them.
 */
@OptIn(ExperimentalCoroutinesApi::class)
@HiltViewModel
class OutboxViewModel @Inject constructor(
    private val pendingOpDao: PendingOpDao,
    pendingMediaDao: PendingMediaDao,
    syncCoordinator: SyncCoordinator,
    private val evidence: com.example.wcc_companion_app.data.repository.EvidenceRepository,
    private val scheduler: com.example.wcc_companion_app.data.sync.SyncScheduler,
) : ViewModel() {

    private val owner = syncCoordinator.owner

    /** null until the first read - the sheet must not say "all clear" before it has looked. */
    val openOps: StateFlow<List<PendingTicketOpEntity>?> =
        owner.flatMapLatest { o -> if (o == null) flowOf(emptyList()) else pendingOpDao.observeOps(o) }
            .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), null)

    val openMedia: StateFlow<List<PendingMediaEntity>> =
        owner.flatMapLatest { o -> if (o == null) flowOf(emptyList()) else pendingMediaDao.observeOpenMedia(o) }
            .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), emptyList())

    /** Other accounts' unsent work - sent when THEY sign in on this phone, never under this one. */
    val othersWaiting: StateFlow<Int> =
        owner.flatMapLatest { o ->
            if (o == null) flowOf(0)
            else combine(pendingOpDao.observeOthersUnsent(o), pendingMediaDao.observeOthersUnsent(o)) { a, b -> a + b }
        }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), 0)

    /** "Got it": the refusal leaves the badge; the action stays on the phone. */
    fun acknowledge(opId: String) {
        viewModelScope.launch { pendingOpDao.acknowledge(opId, System.currentTimeMillis()) }
    }

    /** CA-43: "Got it" on a late action the server kept - the server has it, so the note may go. */
    fun dismissKept(opId: String) {
        viewModelScope.launch { pendingOpDao.dismissKept(opId) }
    }

    /** "Send again": back into the queue; the next sync sends it. */
    fun sendAgain(opId: String) {
        viewModelScope.launch { pendingOpDao.resendAsNew(opId) }
    }

    /** CA-41: a refused photo back into the queue - sent at once when online. */
    fun sendPhotoAgain(mediaId: String) {
        viewModelScope.launch { evidence.sendAgain(mediaId); scheduler.enqueueOutboxDrain() }
    }

    /** CA-41: the person lets a refused photo go - the file and its row leave the phone (their choice, never the app's). */
    fun removePhoto(mediaId: String) {
        viewModelScope.launch { evidence.deleteLocal(mediaId) }
    }
}
