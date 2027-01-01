package com.example.wcc_companion_app.ui.profile

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.repository.AuthRepository
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class ProfileViewModel @Inject constructor(
    private val apiService: WccApiService,
    private val authRepository: AuthRepository,
) : ViewModel() {

    private val _userProfile = MutableStateFlow<Map<String, Any>?>(null)
    val userProfile: StateFlow<Map<String, Any>?> = _userProfile.asStateFlow()

    private val _activeWorkOrders = MutableStateFlow<List<Map<String, Any>>>(emptyList())
    val activeWorkOrders: StateFlow<List<Map<String, Any>>> = _activeWorkOrders.asStateFlow()

    private val _achievements = MutableStateFlow<AchievementsDataDto?>(null)
    val achievements: StateFlow<AchievementsDataDto?> = _achievements.asStateFlow()

    private val _achievementsError = MutableStateFlow<String?>(null)
    val achievementsError: StateFlow<String?> = _achievementsError.asStateFlow()

    private val _isLoading = MutableStateFlow(true)
    val isLoading: StateFlow<Boolean> = _isLoading.asStateFlow()

    private val _loadError = MutableStateFlow<String?>(null)
    val loadError: StateFlow<String?> = _loadError.asStateFlow()

    private val _hapticsEnabled = MutableStateFlow(authRepository.isHapticsEnabled())
    val hapticsEnabled: StateFlow<Boolean> = _hapticsEnabled.asStateFlow()

    /** Device-local only — never synced to plant DB. */
    private val _biometricLockEnabled =
        MutableStateFlow(authRepository.isBiometricLockEnabled())
    val biometricLockEnabled: StateFlow<Boolean> = _biometricLockEnabled.asStateFlow()

    /** Module sounds (on by default) and which edge the module switcher's circle sits on. */
    private val _soundEnabled = MutableStateFlow(authRepository.isSoundEnabled())
    val soundEnabled: StateFlow<Boolean> = _soundEnabled.asStateFlow()

    private val _knobOnLeft = MutableStateFlow(authRepository.isKnobOnLeft())
    val knobOnLeft: StateFlow<Boolean> = _knobOnLeft.asStateFlow()

    fun setSoundEnabled(enabled: Boolean) {
        authRepository.setSoundEnabled(enabled)
        _soundEnabled.value = enabled
    }

    fun setKnobOnLeft(left: Boolean) {
        authRepository.setKnobOnLeft(left)
        _knobOnLeft.value = left
    }

    init {
        // Offline identity fallback for My Shift before /me returns.
        seedProfileFromCache()
        refresh()
    }

    fun setHapticsEnabled(enabled: Boolean) {
        authRepository.setHapticsEnabled(enabled)
        _hapticsEnabled.value = enabled
    }

    fun setBiometricLockEnabled(enabled: Boolean) {
        authRepository.setBiometricLockEnabled(enabled)
        _biometricLockEnabled.value = enabled
    }

    private fun seedProfileFromCache() {
        if (_userProfile.value != null) return
        val uid = authRepository.getCachedUserId()
        val user = authRepository.getCachedUsername()
        val name = authRepository.getCachedFullName()
        if (uid == null && user == null && name == null) return
        val map = mutableMapOf<String, Any>()
        if (uid != null) map["user_id"] = uid
        if (user != null) map["username"] = user
        if (name != null) map["name"] = name
        _userProfile.value = map
    }

    /**
     * Loads /me + achievements. Seeds nothing — empty states are honest.
     */
    fun refresh() {
        viewModelScope.launch {
            _isLoading.value = true
            _loadError.value = null
            _achievementsError.value = null
            try {
                val response = apiService.getCurrentUser()
                if (response.isSuccessful) {
                    val serverData = response.body()?.data
                    if (!serverData.isNullOrEmpty()) {
                        _userProfile.value = serverData
                        cacheIdentity(serverData)
                        authRepository.setGrantedPermissions(com.example.wcc_companion_app.data.repository.AccountRights.fromMe(serverData))   // CA-31
                        @Suppress("UNCHECKED_CAST")
                        val wos = serverData["active_work_orders"]
                        _activeWorkOrders.value = if (wos is List<*>) {
                            wos.filterIsInstance<Map<String, Any>>()
                        } else emptyList()
                    } else {
                        _loadError.value = ModuleText.s(R.string.ui_profile_err_no_data)
                    }
                } else {
                    _loadError.value = ModuleText.s(R.string.ui_profile_err_http, response.code().toString())
                }
            } catch (e: Exception) {
                if (_userProfile.value == null) {
                    _loadError.value = ModuleText.s(R.string.ui_profile_err_offline)
                }
            }

            try {
                val ach = apiService.getProfileAchievements()
                val body = ach.body()
                if (ach.isSuccessful && body?.status == "success" && body.data != null) {
                    _achievements.value = body.data
                } else {
                    _achievements.value = null
                    _achievementsError.value = body?.message ?: ModuleText.s(R.string.ui_profile_err_ach)
                }
            } catch (e: Exception) {
                // Malformed JSON / Gson cast must never crash profile open.
                _achievements.value = null
                _achievementsError.value = ModuleText.s(R.string.ui_profile_err_ach_offline)
            } finally {
                _isLoading.value = false
            }
        }
    }

    private fun cacheIdentity(data: Map<String, Any>) {
        val userId = (data["user_id"] as? Number)?.toInt()
            ?: (data["id"] as? Number)?.toInt()
        val username = data["username"]?.toString()?.takeIf { it.isNotBlank() }
        val fullName = data["name"]?.toString()?.takeIf { it.isNotBlank() }
            ?: data["full_name"]?.toString()?.takeIf { it.isNotBlank() }
        authRepository.cacheUserIdentity(userId, username, fullName)
    }
}
