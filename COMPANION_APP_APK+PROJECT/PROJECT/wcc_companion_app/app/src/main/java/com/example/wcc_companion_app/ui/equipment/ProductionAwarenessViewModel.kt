package com.example.wcc_companion_app.ui.equipment

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.repository.ProductionAwarenessRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch

@HiltViewModel
class ProductionAwarenessViewModel @Inject constructor(
    private val repo: ProductionAwarenessRepository,
) : ViewModel() {

    private val _pulse =
        MutableStateFlow<ProductionAwarenessRepository.ProductionPulse?>(null)
    val pulse: StateFlow<ProductionAwarenessRepository.ProductionPulse?> =
        _pulse.asStateFlow()

    fun refresh(force: Boolean = false) {
        viewModelScope.launch {
            _pulse.value = repo.pulse(force = force)
        }
    }
}
