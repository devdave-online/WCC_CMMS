package com.example.wcc_companion_app.ui.auth

import androidx.compose.animation.*
import androidx.compose.animation.core.*
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Person
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material.icons.rounded.Visibility
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.components.BrandIntro
import com.example.wcc_companion_app.ui.components.WccBrandOrb
import com.example.wcc_companion_app.ui.components.WccHaptics
import com.example.wcc_companion_app.ui.components.WccPill
import com.example.wcc_companion_app.ui.components.WccWaveBackground
import com.example.wcc_companion_app.ui.components.brandIntroLoginOrb
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.perf.HighRefreshWhile
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccMotion
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.toneText
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch

/**
 * The sign-in screen. CA-27 "Brand intro": a glass card that rises in (after the cold-start orb lands
 * on its orb), a button that names the real steps (LoginViewModel.Step), a green "Welcome, …" before
 * the card steps back into the menu, and a shake + red field for a wrong password.
 */
@Composable
fun LoginScreen(
    isDark: Boolean,
    viewModel: LoginViewModel = hiltViewModel(),
    onLoginSuccess: () -> Unit,
    /** CA-12: sign this phone in by pairing instead of a password (PairScreen). */
    onPairPhone: () -> Unit = {},
) {
    // Prefill last plant URL (and username if still cached) so reconnect is one-tap.
    // Password is never prefilled.
    val savedUrl = remember {
        viewModel.savedServerUrlDisplay()
    }
    val savedUser = remember {
        viewModel.savedUsernameHint()
    }
    var serverUrl by remember { mutableStateOf(savedUrl) }
    var username by remember { mutableStateOf(savedUser) }
    var password by remember { mutableStateOf("") }
    var passwordVisible by remember { mutableStateOf(false) }
    // Open server settings automatically when no URL is known yet.
    var showSettings by remember { mutableStateOf(savedUrl.isBlank()) }
    var showIpWarning by remember { mutableStateOf(false) }

    val loginSuccess by viewModel.loginSuccess.collectAsState()
    val isLoading by viewModel.isLoading.collectAsState()
    val errorMessage by viewModel.errorMessage.collectAsState()
    val step by viewModel.step.collectAsState()
    val welcomeName by viewModel.welcomeName.collectAsState()

    val focusManager = LocalFocusManager.current
    val haptic = LocalHapticFeedback.current
    val context = LocalContext.current
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val red = Color(0xFFEF4444)
    val green = Color(0xFF22C55E)

    // the card: rises in, shakes on a wrong password, steps back after the welcome (all in its layer)
    val enter = remember { Animatable(0f) }
    val shake = remember { Animatable(1f) }
    val leave = remember { Animatable(0f) }
    HighRefreshWhile(active = enter.isRunning || shake.isRunning || leave.isRunning)
    LaunchedEffect(Unit) {
        val fromIntro = BrandIntro.holdLogin
        snapshotFlow { BrandIntro.holdLogin }.first { !it }
        if (fromIntro) delay(160)
        enter.animateTo(1f, tween(420, easing = WccMotion.Emphasized))
    }
    LaunchedEffect(errorMessage) {
        if (errorMessage != null) {
            WccHaptics.reject(haptic, context)
            shake.snapTo(0f)
            shake.animateTo(1f, tween(WccMotion.SHAKE_MS, easing = LinearEasing))
        }
    }
    LaunchedEffect(loginSuccess) {
        if (loginSuccess) {
            WccHaptics.confirm(haptic, context)
            delay(WccMotion.SIGNIN_SUCCESS_HOLD_MS.toLong())
            leave.animateTo(1f, tween(WccMotion.SIGNIN_CARD_OUT_MS, easing = WccMotion.EmphasizedAccel))
            onLoginSuccess()
        }
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .pointerInput(Unit) {
                detectTapGestures(onTap = { focusManager.clearFocus() })
            },
        contentAlignment = Alignment.Center
    ) {
        // Full-bleed background; content respects system bars + IME.
        WccWaveBackground(isDark)

        Column(
            modifier = Modifier
                .statusBarsPadding()
                .navigationBarsPadding()
                .imePadding()
                .padding(24.dp)
                // CA-23: a phone-sized card on tablets (was ~750 dp wide); phones are unchanged
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .wrapContentHeight()
                .graphicsLayer {
                    val e = enter.value
                    val l = leave.value
                    alpha = (e.coerceIn(0f, 1f) * (1f - l)).coerceIn(0f, 1f)
                    translationY = (1f - e) * 18.dp.toPx()
                    translationX = WccMotion.shakeAt(shake.value).dp.toPx()
                    val k = 1f - 0.04f * l
                    scaleX = k
                    scaleY = k
                }
                .glassSurface(glass, RoundedCornerShape(28.dp))
                .verticalScroll(rememberScrollState())
                .padding(start = 24.dp, end = 24.dp, top = 30.dp, bottom = 18.dp),
            horizontalAlignment = Alignment.CenterHorizontally
        ) {
            // Brand: the live glass orb (the cold-start orb lands here)
            Box(
                Modifier
                    .brandIntroLoginOrb()
                    .graphicsLayer { alpha = if (BrandIntro.loginOrbHidden) 0f else 1f }
            ) {
                WccBrandOrb(size = 84.dp, animated = true)
            }
            Text(
                text = "WCC",
                style = type.panelTitle.copy(fontSize = 34.sp, lineHeight = 38.sp),
                color = toneText(primary, glass.isDark),
                modifier = Modifier.padding(top = 8.dp)
            )
            Text(
                text = "Workshop Control Center",
                style = type.body,
                color = glass.text2,
                modifier = Modifier.padding(top = 4.dp)
            )
            WccPill(
                text = ModuleText.s(R.string.ui_login_open_beta, com.example.wcc_companion_app.BuildConfig.DISPLAY_VERSION),   // was a hard-coded OB1.0.0 (CA-13)
                hue = primary,
                plain = true,
                modifier = Modifier.padding(top = 10.dp)
            )

            // Error Display
            val displayError = errorMessage ?: if (showIpWarning) ModuleText.s(R.string.ui_login_ip_missing) else null
            AnimatedVisibility(visible = displayError != null) {
                displayError?.let {
                    Text(
                        text = it,
                        color = toneText(red, glass.isDark),
                        style = type.value,
                        textAlign = TextAlign.Center,
                        modifier = Modifier.padding(top = 14.dp)
                    )
                }
            }

            // Inputs (dimmed while signing in)
            val wrongPassword = errorMessage?.contains("password", ignoreCase = true) == true
            val fieldColors = OutlinedTextFieldDefaults.colors(
                focusedContainerColor = glass.control,
                unfocusedContainerColor = glass.control,
                errorContainerColor = glass.control,
                unfocusedBorderColor = glass.hairline,
                focusedBorderColor = primary,
                errorBorderColor = red,
            )
            Column(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(top = 22.dp)
                    .graphicsLayer { alpha = if (isLoading) 0.55f else 1f },
                verticalArrangement = Arrangement.spacedBy(14.dp)
            ) {
                OutlinedTextField(
                    value = username,
                    onValueChange = { username = it; viewModel.clearError() },
                    placeholder = { Text(stringResource(R.string.login_username), color = glass.text3) },
                    leadingIcon = { Icon(Icons.Rounded.Person, contentDescription = null, tint = glass.text2) },
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth(),
                    shape = RoundedCornerShape(16.dp),
                    textStyle = type.body.copy(fontSize = 16.sp, color = glass.text),
                    colors = fieldColors
                )
                OutlinedTextField(
                    value = password,
                    onValueChange = { password = it; viewModel.clearError() },
                    placeholder = { Text(stringResource(R.string.login_password), color = glass.text3) },
                    leadingIcon = { Icon(Icons.Rounded.Lock, contentDescription = null, tint = if (wrongPassword) toneText(red, glass.isDark) else glass.text2) },
                    visualTransformation = if (passwordVisible) VisualTransformation.None else PasswordVisualTransformation(),
                    trailingIcon = {
                        IconButton(onClick = { passwordVisible = !passwordVisible }) {
                            Icon(
                                imageVector = if (passwordVisible) Icons.Rounded.VisibilityOff else Icons.Rounded.Visibility,
                                contentDescription = null,
                                tint = glass.text3
                            )
                        }
                    },
                    isError = wrongPassword,
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth(),
                    shape = RoundedCornerShape(16.dp),
                    textStyle = type.body.copy(fontSize = 16.sp, color = glass.text),
                    colors = fieldColors
                )
            }

            // Action button: names the step it is on; green with the person's name once in
            val buttonInteraction = remember { MutableInteractionSource() }
            val enabled = !isLoading && !loginSuccess && username.isNotBlank()
            Box(
                modifier = Modifier
                    .padding(top = 24.dp)
                    .fillMaxWidth()
                    .height(56.dp)
                    .pressScale(buttonInteraction)
                    .background(
                        when {
                            loginSuccess -> green
                            enabled || isLoading -> primary
                            else -> primary.copy(alpha = 0.38f)
                        },
                        RoundedCornerShape(50)
                    )
                    .clickable(buttonInteraction, indication = null, enabled = enabled) {
                        focusManager.clearFocus()
                        if (serverUrl.isBlank()) {
                            showIpWarning = true
                        } else {
                            showIpWarning = false
                            viewModel.login(serverUrl, username, password)
                        }
                    },
                contentAlignment = Alignment.Center
            ) {
                AnimatedContent(
                    targetState = when {
                        loginSuccess -> 2
                        isLoading -> 1
                        else -> 0
                    },
                    transitionSpec = { fadeIn(tween(160)) togetherWith fadeOut(tween(120)) },
                    label = "signin_button"
                ) { phase ->
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        when (phase) {
                            2 -> {
                                Icon(Icons.Rounded.CheckCircle, null, tint = Color(0xFF04210F), modifier = Modifier.size(22.dp))
                                Spacer(Modifier.width(8.dp))
                                Text(
                                    welcomeName?.let { ModuleText.s(R.string.ui_login_welcome_name, it) } ?: ModuleText.s(R.string.ui_login_welcome),
                                    style = type.button.copy(fontSize = 17.sp),
                                    color = Color(0xFF04210F),
                                    maxLines = 1
                                )
                            }
                            1 -> {
                                CircularProgressIndicator(color = MaterialTheme.colorScheme.onPrimary, strokeWidth = 2.5.dp, modifier = Modifier.size(20.dp))
                                Spacer(Modifier.width(10.dp))
                                Text(ModuleText.s(R.string.ui_login_connecting), style = type.button.copy(fontSize = 17.sp), color = MaterialTheme.colorScheme.onPrimary)
                            }
                            else -> Text(ModuleText.s(R.string.ui_login_connect), style = type.button.copy(fontSize = 17.sp), color = MaterialTheme.colorScheme.onPrimary)
                        }
                    }
                }
            }
            // the step, in words, under the button (keeps its height so nothing jumps)
            Text(
                text = when (step) {
                    LoginViewModel.Step.REACHING -> ModuleText.s(R.string.ui_login_step_reaching)
                    LoginViewModel.Step.SIGNING_IN -> ModuleText.s(R.string.ui_login_step_signing_in)
                    LoginViewModel.Step.CHECKING -> ModuleText.s(R.string.ui_login_step_checking)
                    null -> ""
                },
                style = type.small,
                color = glass.text2,
                modifier = Modifier
                    .padding(top = 8.dp)
                    .heightIn(min = 18.dp)
            )

            // CA-12: the other way in - pair this phone (a glass pill, under the main button)
            val pairInteraction = remember { MutableInteractionSource() }
            Row(
                modifier = Modifier
                    .padding(top = 6.dp)
                    .fillMaxWidth()
                    .height(52.dp)
                    .pressScale(pairInteraction)
                    .glassControl(glass, RoundedCornerShape(50), hairline = true)
                    .clickable(pairInteraction, indication = null, enabled = !isLoading && !loginSuccess) {
                        viewModel.rememberServer(serverUrl)   // CA-72: the address typed here goes with the pairing
                        onPairPhone()
                    },
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.Center
            ) {
                Icon(Icons.Rounded.QrCodeScanner, contentDescription = null, tint = toneText(primary, glass.isDark), modifier = Modifier.size(22.dp))
                Spacer(Modifier.width(9.dp))
                Text(ModuleText.s(R.string.ui_login_pair_phone), style = type.button, color = glass.text)
            }

            // Collapsible Configuration
            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                Row(
                    modifier = Modifier
                        .clickable { showSettings = !showSettings }
                        .padding(10.dp),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    Icon(
                        imageVector = Icons.Rounded.Settings,
                        contentDescription = null,
                        modifier = Modifier.size(18.dp),
                        tint = glass.text2
                    )
                    Spacer(modifier = Modifier.width(6.dp))
                    Text(
                        text = if (showSettings) ModuleText.s(R.string.ui_login_hide_server_settings) else ModuleText.s(R.string.ui_login_server_settings),
                        style = type.small.copy(fontWeight = androidx.compose.ui.text.font.FontWeight.Medium),
                        color = glass.text2
                    )
                }

                AnimatedVisibility(visible = showSettings) {
                    OutlinedTextField(
                        value = serverUrl,
                        onValueChange = { serverUrl = it; showIpWarning = false },
                        label = { Text(ModuleText.s(R.string.ui_login_server_url_label)) },
                        placeholder = { Text(ModuleText.s(R.string.ui_login_server_url_hint)) },
                        singleLine = true,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(top = 6.dp),
                        textStyle = type.small.copy(color = glass.text),
                        shape = RoundedCornerShape(14.dp),
                        colors = OutlinedTextFieldDefaults.colors(
                            focusedContainerColor = Color.Transparent,
                            unfocusedContainerColor = Color.Transparent,
                            unfocusedBorderColor = glass.hairline,
                            focusedBorderColor = primary,
                        )
                    )
                }
            }
        }
    }
}
