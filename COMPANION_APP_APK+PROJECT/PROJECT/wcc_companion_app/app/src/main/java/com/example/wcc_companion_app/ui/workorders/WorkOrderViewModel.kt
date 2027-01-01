package com.example.wcc_companion_app.ui.workorders

import android.net.Uri
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import com.example.wcc_companion_app.data.remote.models.PartConsumptionDto
import com.example.wcc_companion_app.data.remote.models.WoTick
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.repository.EvidenceRepository
import com.example.wcc_companion_app.data.repository.WorkOrderCycleRepository
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import com.example.wcc_companion_app.data.sync.SyncScheduler
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import javax.inject.Inject

@HiltViewModel
class WorkOrderViewModel @Inject constructor(
    private val workOrderRepo: WorkOrderCycleRepository,
    private val syncCoordinator: SyncCoordinator,
    private val evidenceRepo: EvidenceRepository,
    private val syncScheduler: SyncScheduler,
    private val authRepository: AuthRepository,
    /** CA-103: ticks and notes kept on the phone until Complete */
    val drafts: WorkOrderDraftStore,
) : ViewModel() {

    /** CA-55: whose order it is decides who may complete it - the assignee or a supervisor (AccountRights). */
    val granted: StateFlow<Set<String>?> = authRepository.granted

    fun myUserId(): Int? = authRepository.getCachedUserId()

    /** Room-backed — survives off-plant / process death. */
    val workOrders: StateFlow<List<WorkOrderDto>> = workOrderRepo.liveWorkOrders.stateIn(
        viewModelScope,
        SharingStarted.WhileSubscribed(5_000),
        emptyList()
    )

    private val _isLoading = MutableStateFlow(false)
    val isLoading: StateFlow<Boolean> = _isLoading.asStateFlow()

    init {
        // CA-28: the boot sync pulls the work orders into Room (shown via liveWorkOrders) a frame later
        syncCoordinator.start()
    }

    fun loadWorkOrders() {
        viewModelScope.launch {
            _isLoading.value = true
            try {
                workOrderRepo.pullActiveWorkOrders()
            } finally {
                _isLoading.value = false
            }
        }
    }

    fun startWorkOrder(
        woId: Int,
        onComplete: (WorkOrderDto?, String?) -> Unit = { _, _ -> },
        onError: (String) -> Unit = {}
    ) {
        viewModelScope.launch {
            workOrderRepo.startWorkOrder(woId, onComplete, onError)
        }
    }

    fun completeWorkOrder(
        woId: Int,
        notes: String,
        parts: List<PartConsumptionDto>,
        ticks: List<WoTick>?,
        fastReason: String?,
        onComplete: (String?) -> Unit,
        onError: (String, String?) -> Unit = { _, _ -> }
    ) {
        viewModelScope.launch {
            workOrderRepo.completeWorkOrder(woId, notes, parts, ticks, fastReason, onComplete, onError)
        }
    }

    /** CA-104: a tick goes to the server (or its queue) even when the order is left right after the tap. */
    fun sendTick(woId: Int, task: Int, completed: Boolean, at: Long, onResult: (WorkOrderCycleRepository.TickResult) -> Unit) {
        viewModelScope.launch {
            val result = withContext(NonCancellable) { workOrderRepo.sendTick(woId, task, completed, at) }
            onResult(result)
        }
    }

    suspend fun fetchWorkOrderDetail(woId: Int): WorkOrderDto? =
        workOrderRepo.fetchDetail(woId)

    fun observeEvidence(woId: Int): Flow<List<PendingMediaEntity>> =
        evidenceRepo.observeForWorkOrder(woId)

    fun addEvidence(woId: Int, uri: Uri, mimeType: String) {
        viewModelScope.launch {
            try {
                evidenceRepo.enqueueFromUri("WO", woId.toString(), uri, mimeType)
                syncScheduler.enqueueOutboxDrain()
            } catch (e: Exception) {
                android.util.Log.e("WccEvidence", "WO photo enqueue failed", e)
            }
        }
    }

    fun removeEvidence(mediaId: String) {
        viewModelScope.launch { evidenceRepo.deleteLocal(mediaId) }
    }
}
