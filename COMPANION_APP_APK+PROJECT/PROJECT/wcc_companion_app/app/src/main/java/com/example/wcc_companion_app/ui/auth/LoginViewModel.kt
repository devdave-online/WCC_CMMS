package com.example.wcc_companion_app.ui.auth

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.example.wcc_companion_app.data.remote.ServerAddress
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.sync.NetworkMonitor
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import java.net.SocketTimeoutException
import java.net.UnknownHostException
import javax.inject.Inject

@HiltViewModel
class LoginViewModel @Inject constructor(
    private val authRepository: AuthRepository,
    private val apiService: WccApiService,
    private val networkMonitor: NetworkMonitor,
    /** /login.php without following its redirect to the hub page (CA-28). */
    @javax.inject.Named("signIn") private val signInApi: WccApiService,
) : ViewModel() {

    private val _isLoading = MutableStateFlow(false)
    val isLoading: StateFlow<Boolean> = _isLoading.asStateFlow()

    private val _loginSuccess = MutableStateFlow(false)
    val loginSuccess: StateFlow<Boolean> = _loginSuccess.asStateFlow()

    private val _errorMessage = MutableStateFlow<String?>(null)
    val errorMessage: StateFlow<String?> = _errorMessage.asStateFlow()

    /** CA-27: the step the sign-in is on, named on the button (null = not signing in). */
    enum class Step { REACHING, SIGNING_IN, CHECKING }
    private val _step = MutableStateFlow<Step?>(null)
    val step: StateFlow<Step?> = _step.asStateFlow()

    /** CA-27: the signed-in person's name for the green "Welcome, …" (from GET /me). */
    private val _welcomeName = MutableStateFlow<String?>(null)
    val welcomeName: StateFlow<String?> = _welcomeName.asStateFlow()

    /**
     * CA-72 (found on the Redmi, 10 Dec): the address typed on the sign-in screen is kept when the person goes to
     * "Pair this phone" - only Connect saved it, so a first pairing by pasted code said "Set the server address first".
     */
    fun rememberServer(serverUrl: String) {
        if (serverUrl.isBlank()) return
        authRepository.saveServerUrl(ServerAddress.normalize(serverUrl))
        networkMonitor.refreshNow()
    }

    fun login(serverUrl: String, username: String, pass: String) {
        viewModelScope.launch {
            _isLoading.value = true
            _errorMessage.value = null
            _step.value = Step.REACHING
            
            // 1. Normalize and Save URL - always https (CA-06)
            val normalizedUrl = ServerAddress.normalize(serverUrl)
            authRepository.saveServerUrl(normalizedUrl)
            // Re-probe plant host immediately with the new URL (watchdog).
            networkMonitor.refreshNow()

            // 2. Set credentials for Basic Auth
            authRepository.setCredentials(username, pass)
            
            try {
                // First, login to get the PHP session cookie (for legacy endpoints)
                _step.value = Step.SIGNING_IN
                try {
                    signInApi.loginForm(username, pass)
                } catch (e: Exception) {
                    // Ignore strictly, even if it fails we still try v1 auth
                }

                _step.value = Step.CHECKING
                val response = apiService.getCurrentUser()
                if (response.isSuccessful) {
                    authRepository.saveApiKey(username) 
                    authRepository.setGrantedPermissions(com.example.wcc_companion_app.data.repository.AccountRights.fromMe(response.body()?.data))
                    _welcomeName.value = response.body()?.data?.get("name")?.toString()?.takeIf { it.isNotBlank() }
                    _loginSuccess.value = true
                } else {
                    val code = response.code()
                    _errorMessage.value = when (code) {
                        404 -> ModuleText.s(R.string.ui_login_err_not_found)
                        401 -> ModuleText.s(R.string.ui_login_err_invalid)
                        else -> ModuleText.s(R.string.ui_login_err_code, code.toString(), response.message())
                    }
                    authRepository.logout()
                }
            } catch (e: Exception) {
                _errorMessage.value = when (e) {
                    is UnknownHostException -> ModuleText.s(R.string.ui_login_err_no_server)
                    is SocketTimeoutException -> ModuleText.s(R.string.ui_login_err_timeout)
                    else -> ModuleText.s(R.string.ui_login_err_connection, e.localizedMessage.orEmpty())
                }
                authRepository.logout()
            } finally {
                _step.value = null
                _isLoading.value = false
            }
        }
    }

    fun clearError() {
        _errorMessage.value = null
    }

    /**
     * Display form of last saved plant URL for the login field
     * (strips trailing /api/v1/ so the user sees host/IP).
     */
    fun savedServerUrlDisplay(): String {
        val raw = authRepository.getServerUrl()?.trim().orEmpty()
        if (raw.isBlank()) return ""
        return raw
            .removeSuffix("/")
            .removeSuffix("/api/v1")
            .removeSuffix("/api/v1/")
            .removePrefix("http://")
            .removePrefix("https://")
            .trimEnd('/')
    }

    /** Last known username (session or api key cache) — never password. */
    fun savedUsernameHint(): String {
        return authRepository.getCredentials()?.first
            ?: authRepository.getApiKey().orEmpty()
    }
}
