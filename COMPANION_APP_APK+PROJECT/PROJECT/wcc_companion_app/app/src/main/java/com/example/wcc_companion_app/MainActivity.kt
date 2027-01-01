package com.example.wcc_companion_app

import android.os.Bundle
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.DarkMode
import androidx.compose.material.icons.outlined.LightMode
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import com.example.wcc_companion_app.ui.theme.glassControl
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import com.example.wcc_companion_app.ui.perf.idleActivity
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.rememberNavController
import androidx.navigation.compose.currentBackStackEntryAsState
import com.example.wcc_companion_app.data.remote.WccApiService
import com.example.wcc_companion_app.data.repository.AuthRepository
import com.example.wcc_companion_app.data.security.DeviceBiometricLock
import com.example.wcc_companion_app.data.sync.SyncCoordinator
import com.example.wcc_companion_app.ui.auth.BiometricGateScreen
import com.example.wcc_companion_app.ui.auth.LoginScreen
import com.example.wcc_companion_app.ui.auth.PairScreen
import com.example.wcc_companion_app.ui.shell.AppShell
import com.example.wcc_companion_app.ui.theme.WccModule
import com.example.wcc_companion_app.ui.theme.WccTheme
import dagger.hilt.android.AndroidEntryPoint
import javax.inject.Inject

/**
 * Process entry — theme/locale + login / biometric gate / main shell.
 * Biometric lock is device-local only (SharedPreferences + system prompt).
 */
@AndroidEntryPoint
class MainActivity : FragmentActivity() {

    @Inject
    lateinit var authRepository: AuthRepository

    @Inject
    lateinit var apiService: WccApiService

    @Inject
    lateinit var syncCoordinator: SyncCoordinator

    @Inject
    lateinit var localeController: com.example.wcc_companion_app.data.locale.LocaleController

    /** CA-28: the panel's fastest refresh rate while the app is touched, released when idle. */
    private val refreshRate = com.example.wcc_companion_app.ui.perf.HighRefreshRate(this)

    override fun dispatchTouchEvent(ev: android.view.MotionEvent): Boolean {
        refreshRate.boost()
        com.example.wcc_companion_app.ui.perf.MotionIdle.touched()   // CA-57
        return super.dispatchTouchEvent(ev)
    }

    /** CA-57: the phone's screen timeout is over 5 minutes and no idle timer was picked - ask once. */
    private val askIdleTimer = kotlinx.coroutines.flow.MutableStateFlow(false)

    private fun applyMotion() {
        val prefs = com.example.wcc_companion_app.ui.perf.MotionPrefs
        prefs.apply(this)
        askIdleTimer.value = com.example.wcc_companion_app.ui.perf.MotionRules.shouldAsk(
            prefs.phoneTimeoutMs(this), prefs.settings(this).value.customMs, prefs.askedFor(this)
        )
    }

    // CA-17: the app's language travels in the activity's context on every Android version (AppLanguage.wrap).
    // Runs before injection, so the pref is read directly.
    override fun attachBaseContext(newBase: android.content.Context) {
        super.attachBaseContext(com.example.wcc_companion_app.data.locale.AppLanguage.wrap(newBase, AuthRepository.storedLocaleTag(newBase)))
    }

    override fun onConfigurationChanged(newConfig: android.content.res.Configuration) {
        super.onConfigurationChanged(newConfig)
        refreshRate.refreshModes()
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        refreshRate.refreshModes()

        // Re-lock only when the app is actually leaving the foreground.
        // Configuration changes (portrait ↔ landscape) also fire ON_STOP, but the
        // process is still trusted — do NOT clear [DeviceBiometricLock.processUnlocked]
        // or the user gets a face/fingerprint prompt on every rotate.
        lifecycle.addObserver(LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_STOP) {
                if (isChangingConfigurations) return@LifecycleEventObserver
                if (authRepository.isBiometricLockEnabled() && authRepository.hasSession()) {
                    DeviceBiometricLock.onAppStopped()   // CA-46: not while at the app's own camera / picker
                }
            }
            if (event == Lifecycle.Event.ON_START) DeviceBiometricLock.onAppStarted()
            // CA-57: coming back counts as activity, and the phone's screen timeout may have changed meanwhile
            if (event == Lifecycle.Event.ON_RESUME) {
                com.example.wcc_companion_app.ui.perf.MotionIdle.touched()
                applyMotion()
            }
        })

        // Module sounds: synthesised once into the cache and loaded off the main thread.
        com.example.wcc_companion_app.ui.components.WccSounds.init(applicationContext, authRepository.isSoundEnabled())

        // CA-27 "Brand intro": the whole hand-off on a new process, a short navy fade on a warm start
        val introMode = com.example.wcc_companion_app.ui.components.BrandIntro.modeFor(freshLaunch = savedInstanceState == null)

        setContent {
            var isDarkTheme by remember {
                mutableStateOf(authRepository.isDarkTheme())
            }
            var appLocale by remember {
                mutableStateOf(localeController.current())
            }
            var module by remember {
                mutableStateOf(WccModule.fromCode(authRepository.getSelectedModuleCode()))
            }

            androidx.compose.runtime.CompositionLocalProvider(
                com.example.wcc_companion_app.ui.perf.LocalHighRefreshRate provides refreshRate
            ) {
            com.example.wcc_companion_app.ui.perf.MotionClock {
            WccTheme(darkTheme = isDarkTheme, module = module) {
                Surface(
                    modifier = Modifier.fillMaxSize(),
                    color = MaterialTheme.colorScheme.background
                ) {
                    androidx.compose.foundation.layout.Box(Modifier.fillMaxSize().idleActivity(), propagateMinConstraints = true) {
                    // CA-71: the idle grey over the signed-in app only (a colour filter, see IdleGrey)
                    com.example.wcc_companion_app.ui.perf.IdleGrey {
                    WccAppNavigation(
                        isDark = isDarkTheme,
                        onToggleTheme = {
                            isDarkTheme = authRepository.toggleDarkTheme()
                        },
                        appLocale = appLocale,
                        onLocaleSelected = { locale ->
                            localeController.setLocale(locale)
                            appLocale = locale
                            // Android 13+ restarts the activity in the new language itself
                            if (com.example.wcc_companion_app.data.locale.AppLanguage.activityRecreates) recreate()
                        },
                        module = module,
                        onModuleSelected = { next ->
                            authRepository.setSelectedModuleCode(next.code)
                            module = next
                        },
                        authRepository = authRepository,
                        apiService = apiService,
                        syncCoordinator = syncCoordinator,
                        introMode = introMode
                    )
                    }
                    }
                    val askIdle by askIdleTimer.collectAsState()
                    if (askIdle) {
                        val ctx = this@MainActivity
                        val phoneMs = com.example.wcc_companion_app.ui.perf.MotionPrefs.phoneTimeoutMs(ctx)
                        val answered = {
                            com.example.wcc_companion_app.ui.perf.MotionPrefs.setAskedFor(ctx, phoneMs)
                            askIdleTimer.value = false
                        }
                        com.example.wcc_companion_app.ui.components.IdleTimerDialog(
                            intro = com.example.wcc_companion_app.ui.modules.ModuleText.s(
                                R.string.ui_idle_ask_body,
                                com.example.wcc_companion_app.ui.components.idleTimerLabel(phoneMs)
                            ),
                            phoneTimeoutMs = null,
                            selectedMs = null,
                            onPick = { ms ->
                                answered()
                                com.example.wcc_companion_app.ui.perf.MotionPrefs.setCustom(ctx, ms)
                            },
                            onDismiss = answered,
                            keepLabel = com.example.wcc_companion_app.ui.modules.ModuleText.s(R.string.ui_idle_ask_keep),
                        )
                    }
                }
            }
            }
            }
        }
        // CA-28: once the first frame is up, the window's own background is pure overdraw - every
        // route paints the whole screen itself (Surface + ModuleBackground / WccWaveBackground). The
        // starting window / Android 12 splash keep their own background (CA-27's theme work).
        window.decorView.post { window.setBackgroundDrawable(null) }
    }
}

@Composable
fun WccAppNavigation(
    isDark: Boolean,
    onToggleTheme: () -> Unit,
    appLocale: com.example.wcc_companion_app.data.locale.AppLocale,
    onLocaleSelected: (com.example.wcc_companion_app.data.locale.AppLocale) -> Unit,
    module: WccModule,
    onModuleSelected: (WccModule) -> Unit,
    authRepository: AuthRepository,
    apiService: WccApiService,
    syncCoordinator: SyncCoordinator,
    introMode: com.example.wcc_companion_app.ui.components.BrandIntro.Mode = com.example.wcc_companion_app.ui.components.BrandIntro.Mode.NONE
) {
    val navController = rememberNavController()

    // After password login this process is already trusted.
    // Gate only when: session exists + lock enabled + not yet unlocked.
    fun startRoute(): String {
        if (!authRepository.hasSession()) return "login"
        if (authRepository.isBiometricLockEnabled() && !DeviceBiometricLock.processUnlocked) {
            return "biometric"
        }
        return "main"
    }

    val startDestination = remember { startRoute() }

    // CA-12: the server said this phone's key is unknown or revoked; the phone forgot it. Ask to pair again
    // (the queue stays on the phone, CA-11).
    val pairingLost by authRepository.pairingLost.collectAsState()
    LaunchedEffect(pairingLost) {
        if (pairingLost && navController.currentDestination?.route != "pair") {
            navController.navigate("pair") { popUpTo(0) { inclusive = true } }
        }
    }

    // CA-71 (David, 10 Dec): the idle grey runs only inside the app - not on sign-in, pairing or the unlock screen
    val route = navController.currentBackStackEntryAsState().value?.destination?.route
    LaunchedEffect(route) { com.example.wcc_companion_app.ui.perf.IdleGreyScope.inApp.value = route == "main" }

    Box(Modifier.fillMaxSize()) {
    NavHost(navController = navController, startDestination = startDestination) {
        composable("pair") {
            PairScreen(
                notice = if (pairingLost) "This phone's pairing was removed on the web. Pair it again." else null,
                onPaired = {
                    DeviceBiometricLock.markUnlocked()
                    navController.navigate("main") { popUpTo(0) { inclusive = true } }
                },
                onBack = {
                    authRepository.pairingLostSeen()
                    if (!navController.popBackStack()) {
                        if (authRepository.hasSession()) navController.navigate("main") { popUpTo(0) { inclusive = true } }
                        else navController.navigate("login") { popUpTo(0) { inclusive = true } }
                    }
                },
            )
        }
        composable("login") {
            Box {
                LoginScreen(
                    isDark = isDark,
                    onLoginSuccess = {
                        // Password login unlocks this process; bio still required next cold start.
                        DeviceBiometricLock.markUnlocked()
                        navController.navigate("main") {
                            popUpTo("login") { inclusive = true }
                        }
                    },
                    onPairPhone = { navController.navigate("pair") },
                )
                val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
                Box(
                    modifier = Modifier
                        .align(Alignment.TopEnd)
                        .statusBarsPadding()
                        .padding(top = 8.dp, end = 12.dp)
                        .size(40.dp)
                        .glassControl(glass, CircleShape)
                        .clickable(onClick = onToggleTheme),
                    contentAlignment = Alignment.Center
                ) {
                    Icon(
                        imageVector = if (isDark) Icons.Outlined.LightMode else Icons.Outlined.DarkMode,
                        contentDescription = com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.cd_theme),
                        tint = glass.text2,
                        modifier = Modifier.size(22.dp)
                    )
                }
            }
        }
        composable("biometric") {
            BiometricGateScreen(
                onUnlocked = {
                    navController.navigate("main") {
                        popUpTo("biometric") { inclusive = true }
                    }
                },
                showPasswordFallback = !authRepository.isPaired(),
                onUsePassword = {
                    DeviceBiometricLock.markLocked()
                    authRepository.logout()
                    navController.navigate("login") {
                        popUpTo(0) { inclusive = true }
                    }
                }
            )
        }
        composable("main") {
            // If user backgrounded while on main, re-lock and bounce to gate.
            MainShellWithReLock(
                authRepository = authRepository,
                onNeedBiometric = {
                    navController.navigate("biometric") {
                        popUpTo("main") { inclusive = true }
                    }
                }
            ) {
                AppShell(
                    isDark = isDark,
                    onToggleTheme = onToggleTheme,
                    appLocale = appLocale,
                    onLocaleSelected = onLocaleSelected,
                    module = module,
                    onModuleSelected = onModuleSelected,
                    authRepository = authRepository,
                    apiService = apiService,
                    syncCoordinator = syncCoordinator,
                    onPairPhone = { navController.navigate("pair") },
                    onLogout = {
                        DeviceBiometricLock.markLocked()
                        // CA-93 / X-17: the phone forgets its key at once, then the server is told to end that pairing
                        val key = authRepository.deviceToken()
                        authRepository.logout()
                        key?.let { syncCoordinator.unpairInBackground(it) }
                        navController.navigate("login") {
                            popUpTo("main") { inclusive = true }
                        }
                    }
                )
            }
        }
    }
    com.example.wcc_companion_app.ui.components.BrandIntroOverlay(mode = introMode, route = startDestination)
    }
}

/**
 * Watches lifecycle: if biometric lock is on and process was re-locked after a
 * real background (not rotation), send the user back to the gate on START.
 * [DeviceBiometricLock.processUnlocked] is the single in-memory source of truth.
 */
@Composable
private fun MainShellWithReLock(
    authRepository: AuthRepository,
    onNeedBiometric: () -> Unit,
    content: @Composable () -> Unit,
) {
    val lifecycleOwner = androidx.compose.ui.platform.LocalLifecycleOwner.current
    androidx.compose.runtime.DisposableEffect(lifecycleOwner, authRepository) {
        val obs = LifecycleEventObserver { _, event ->
            if (event == Lifecycle.Event.ON_START) {
                DeviceBiometricLock.onAppStarted()   // CA-46: the camera / picker return decided first (idempotent)
                if (authRepository.hasSession() &&
                    authRepository.isBiometricLockEnabled() &&
                    !DeviceBiometricLock.processUnlocked
                ) {
                    onNeedBiometric()
                }
            }
        }
        lifecycleOwner.lifecycle.addObserver(obs)
        onDispose { lifecycleOwner.lifecycle.removeObserver(obs) }
    }
    content()
}
