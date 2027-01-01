package com.example.wcc_companion_app.ui.toolings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.ToolingDto
import com.example.wcc_companion_app.data.repository.ReferenceCacheRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.stateIn
import javax.inject.Inject

/** CA-35: the Toolings rail, read from the phone's copy like Equipment (ToolingsRailLoader). */@HiltViewModel
class ToolingsViewModel @Inject constructor(
    private val referenceRepo: ReferenceCacheRepository,
    private val apiService: WccApiService,
) : ViewModel() {

    val toolings: StateFlow<List<ToolingDto>> =
        referenceRepo.toolings.stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), emptyList())

    private val _registryMissing = MutableStateFlow(false)
    /** CA-08: the server has no tooling registry at all (only asked while the copy is empty). */
    val registryMissing: StateFlow<Boolean> = _registryMissing.asStateFlow()

    /** After a sync (which fills the copy): an empty copy asks whether the registry exists. */
    suspend fun checkRegistry() {
        _registryMissing.value = ToolingsRailLoader.registryMissing(
            copyIsEmpty = { referenceRepo.toolingCount() == 0 },
            companion = { apiService.searchToolings(search = null) },
        )
    }
}
