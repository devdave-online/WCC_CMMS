package com.example.wcc_companion_app.ui.auth

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.repository.AccountRights
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.security.PairingCode
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.launch
import javax.inject.Inject

/**
 * CA-12 / X-12: pair this phone with the code the web shows once (My Profile -> Companion app).
 *
 * The key is sealed first, then the server's "who am I" confirms it and tells the phone whose it is (the
 * queue's owner, CA-11) and what that person may do (CA-31). Only then is the password dropped (X-12). If
 * the server refuses the key, the phone forgets it, stays as it was (a phone already paired keeps its own
 * key, CA-96), and says why.
 */
@HiltViewModel
class PairViewModel @Inject constructor(
    private val authRepository: AuthRepository,
    private val apiService: WccApiService,
    private val syncCoordinator: SyncCoordinator,
) : ViewModel() {

    sealed interface State {
        data object Idle : State
        data object Working : State
        data class Failed(val message: String) : State
        data class Done(val name: String?) : State
    }

    private val _state = MutableStateFlow<State>(State.Idle)
    val state: StateFlow<State> = _state

    fun pair(raw: String) {
        if (_state.value == State.Working) return
        val parsed = PairingCode.parse(raw, authRepository.getServerUrl())
        if (parsed is PairingCode.Parsed.Bad) { _state.value = State.Failed(parsed.reason); return }
        val p = (parsed as PairingCode.Parsed.Ok).pairing
        _state.value = State.Working
        viewModelScope.launch {
            if (!authRepository.pair(p.serverUrl, p.token)) {
                _state.value = State.Failed(ModuleText.s(R.string.ui_pair_err_store))
                return@launch
            }
            val answer = runCatching { apiService.getCurrentUser() }.getOrNull()
            when {
                answer == null -> {
                    authRepository.abandonPairing()
                    _state.value = State.Failed(ModuleText.s(R.string.ui_pair_err_unreachable))
                }
                answer.isSuccessful && answer.body()?.data != null -> {
                    val me = answer.body()!!.data!!
                    authRepository.cacheUserIdentity(
                        (me["user_id"] as? Number)?.toInt() ?: (me["id"] as? Number)?.toInt(),
                        me["username"]?.toString()?.takeIf { it.isNotBlank() },
                        (me["name"] ?: me["full_name"])?.toString()?.takeIf { it.isNotBlank() },
                    )
                    authRepository.setGrantedPermissions(AccountRights.fromMe(me))
                    // CA-96: pairing again on a paired phone ends the old pairing on the server, as Sign Out does
                    authRepository.confirmPairing()?.let { syncCoordinator.unpairInBackground(it) }
                    _state.value = State.Done((me["name"] ?: me["username"])?.toString())
                }
                else -> {
                    authRepository.abandonPairing()
                    _state.value = State.Failed(
                        when (answer.code()) {
                            401 -> ModuleText.s(R.string.ui_pair_err_unknown_code)
                            403 -> ModuleText.s(R.string.ui_pair_err_account)
                            429 -> ModuleText.s(R.string.ui_pair_err_too_many)
                            else -> ModuleText.s(R.string.ui_pair_err_refused, answer.code().toString())
                        }
                    )
                }
            }
        }
    }

    fun reset() { if (_state.value !is State.Working) _state.value = State.Idle }
}
