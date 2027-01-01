package com.example.wcc_companion_app.ui.profile

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import android.content.res.Configuration
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.AutoAwesome
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.EmojiEvents
import androidx.compose.material.icons.filled.HelpOutline
import androidx.compose.material.icons.filled.MilitaryTech
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.Spa
import androidx.compose.material.icons.filled.Star
import androidx.compose.material.icons.filled.WorkspacePremium
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.layout
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChange
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.text.PlatformTextStyle
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.LineHeightStyle
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.remote.models.GamifiedTierDto
import com.example.wcc_companion_app.data.remote.models.ManualSkillDto
import com.example.wcc_companion_app.data.remote.models.ProficiencyDto
import com.example.wcc_companion_app.data.locale.AppLocale
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.modules.ModuleShift
import com.example.wcc_companion_app.ui.modules.ModuleText
import androidx.compose.material.icons.rounded.*
import kotlin.math.abs

@Composable
fun UserProfileView(
    profileData: Map<String, Any>?,
    achievements: AchievementsDataDto? = null,
    achievementsError: String? = null,
    onExitProfile: () -> Unit,
    onLogout: () -> Unit = {},
    hapticsEnabled: Boolean = true,
    onHapticsEnabledChange: (Boolean) -> Unit = {},
    soundEnabled: Boolean = true,
    onSoundEnabledChange: (Boolean) -> Unit = {},
    knobOnLeft: Boolean = true,
    onKnobOnLeftChange: (Boolean) -> Unit = {},
    biometricLockEnabled: Boolean = false,
    biometricAvailable: Boolean = false,
    biometricStatusLabel: String = "",
    onBiometricLockEnabledChange: (Boolean) -> Unit = {},
    onOpenMyWork: (() -> Unit)? = null,
    /** CA-19: in PPR / PPCL, what this account may do there (null in CMMS and PCM). */
    moduleAccess: com.example.wcc_companion_app.ui.modules.ModuleAccessView? = null,
    /** CA-04: the signed-in person's unsent actions + photos, for the sign-out warning. */
    unsentCount: suspend () -> Int = { 0 },
    /** CA-93: this phone signs in with its own key - signing out ends that pairing */
    isPaired: () -> Boolean = { false },
    onSyncNow: () -> Unit = {},
    /** CA-27: the app language lives in Profile now (the top bar went Calm). */
    currentLocale: AppLocale = AppLocale.ENGLISH,
    onLocaleSelected: (AppLocale) -> Unit = {},
    /** CA-12: pair this phone (PairScreen); the row shows only when the host gives it. */
    onPairPhone: (() -> Unit)? = null,
) {
    val scrollState = rememberScrollState()
    var showLanguage by remember { mutableStateOf(false) }
    var showNavGuide by remember { mutableStateOf(false) }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    var showLogoutDialog by remember { mutableStateOf(false) }
    var selectedProficiency by remember { mutableStateOf<ProficiencyDto?>(null) }
    var showHelp by remember { mutableStateOf(false) }
    var showAboutDialog by remember { mutableStateOf(false) }
    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE

    Box(
        modifier = Modifier
            .fillMaxSize()
            .pointerInput(isLandscape) {
                awaitEachGesture {
                    awaitFirstDown(pass = PointerEventPass.Initial)
                    var dragX = 0f
                    var dragY = 0f
                    do {
                        val event = awaitPointerEvent(pass = PointerEventPass.Initial)
                        val change = event.changes.firstOrNull()
                        if (change != null) {
                            dragX += change.positionChange().x
                            dragY += change.positionChange().y
                        }
                    } while (event.changes.any { it.pressed })

                    // Landscape: swipe LEFT closes Profile (entered via swipe RIGHT).
                    // Portrait: swipe UP at end of scroll closes (entered from top).
                    if (isLandscape) {
                        if (dragX < -120f && abs(dragX) > abs(dragY)) {
                            onExitProfile()
                        }
                    } else if (dragY < -100f && scrollState.value >= scrollState.maxValue) {
                        onExitProfile()
                    }
                }
            }
    ) {
        // CA-28: the avatar shrinks with the scroll (160 -> 60 dp over 400 px) and the hero's layout
        // follows it, exactly as before - but the scroll is read in the LAYOUT phase (Modifier.layout
        // below), not here: reading it here recomposed the whole Profile on every scroll frame.
        val shrinkRange = 400f
        fun avatarSizeNow(): Float =
            (160f - (scrollState.value / shrinkRange).coerceIn(0f, 1f) * 100f).coerceIn(60f, 160f)
        /** A square of [sideDp] dp, sized in the layout phase. */
        fun Modifier.squareNow(sideDp: () -> Float): Modifier = this.layout { measurable, _ ->
            val side = sideDp().dp.roundToPx()
            val p = measurable.measure(Constraints.fixed(side, side))
            layout(side, side) { p.place(0, 0) }
        }

        Column(
            modifier = Modifier
                .fillMaxSize()
                .verticalScroll(scrollState)
                .statusBarsPadding()
                .navigationBarsPadding()
                .padding(horizontal = 20.dp)
                .padding(bottom = 24.dp),
            horizontalAlignment = Alignment.CenterHorizontally
        ) {
            // the About control sits at the top of the page and scrolls with it (lint 2026-10-23: as a fixed
            // overlay it covered the cards once the page scrolled)
            Box(Modifier.fillMaxWidth().padding(top = 4.dp), contentAlignment = Alignment.TopEnd) {
                com.example.wcc_companion_app.ui.components.ProfileAboutHoldControl(
                    onHoldComplete = { showAboutDialog = true },
                )
            }

            // Premium hero: pulsing halo + dual-ring avatar
            // a State, read only while drawing the halo and in the shadow's layer (CA-28)
            // CA-57: on the app's motion clock, so it rests with the rest of the app when idle
            val heroPulse = com.example.wcc_companion_app.ui.perf.motionPingPong(0.55f, 1f, 1800, FastOutSlowInEasing)
            val primary = MaterialTheme.colorScheme.primary
            Box(contentAlignment = Alignment.Center) {
                Box(
                    modifier = Modifier
                        .squareNow { avatarSizeNow() + 28f }
                        // the halo: the radial brush inside the circle, as .background(brush, CircleShape) drew it
                        .drawBehind {
                            drawCircle(
                                Brush.radialGradient(
                                    listOf(primary.copy(alpha = 0.22f * heroPulse.value), Color.Transparent)
                                )
                            )
                        }
                )
                Box(
                    modifier = Modifier
                        .squareNow { avatarSizeNow() }
                        // = .shadow(12.dp, CircleShape, ambient/spot by the pulse), with the pulse read here
                        .graphicsLayer {
                            shadowElevation = 12.dp.toPx()
                            shape = CircleShape
                            clip = true
                            ambientShadowColor = primary.copy(alpha = 0.45f * heroPulse.value)
                            spotShadowColor = primary.copy(alpha = 0.35f * heroPulse.value)
                        }
                        .clip(CircleShape)
                        .background(
                            Brush.linearGradient(
                                listOf(
                                    primary,
                                    primary.copy(alpha = 0.55f),
                                    androidx.compose.ui.graphics.lerp(primary, Color.Black, 0.6f)
                                )
                            )
                        )
                        // CA-27 glass edge: a light top-to-bottom ring
                        .border(
                            BorderStroke(2.dp, Brush.verticalGradient(listOf(Color.White.copy(alpha = 0.55f), Color.White.copy(alpha = 0.08f)))),
                            CircleShape
                        ),
                    contentAlignment = Alignment.Center
                ) {
                    val initials = remember(profileData) {
                        com.example.wcc_companion_app.ui.components.initialsOf(profileData?.get("name")?.toString())
                    }
                    if (initials != null) {
                        Text(
                            initials,
                            style = type.number.copy(fontSize = 56.sp, lineHeight = 60.sp),
                            color = Color.White,
                            maxLines = 1,
                            modifier = Modifier.graphicsLayer {
                                val k = avatarSizeNow() / 160f
                                scaleX = k
                                scaleY = k
                            }
                        )
                    } else {
                        Icon(
                            Icons.Default.Person,
                            contentDescription = ModuleText.s(R.string.ui_profile_cd_avatar),
                            modifier = Modifier.squareNow { avatarSizeNow() * 0.55f },
                            tint = Color.White
                        )
                    }
                }
            }

            Spacer(modifier = Modifier.height(18.dp))

            Text(
                profileData?.get("name")?.toString() ?: "---",
                style = type.panelTitle,
                color = glass.text,
                textAlign = TextAlign.Center
            )
            // David: the account name the server knows this person by, under the name, above the badge
            profileData?.get("username")?.toString()?.takeIf { it.isNotBlank() }?.let { account ->
                Spacer(modifier = Modifier.height(4.dp))
                Text(account, style = type.value, color = glass.text2, maxLines = 1)
            }
            Spacer(modifier = Modifier.height(4.dp))
            Text(
                ModuleText.s(R.string.ui_profile_badge, profileData?.get("badge")?.toString() ?: "---"),
                style = type.mono,
                color = glass.text3
            )

            Spacer(modifier = Modifier.height(12.dp))

            com.example.wcc_companion_app.ui.components.WccPill(
                text = profileData?.get("role")?.toString()
                    ?: profileData?.get("role_name")?.toString()
                    ?: "---",
                hue = primary,
                dot = false,
            )

            Spacer(modifier = Modifier.height(28.dp))

            // The module the app is in leads (CA-19): its access, before the CMMS figures
            moduleAccess?.let { access ->
                ModuleAccessSection(access)
                Spacer(modifier = Modifier.height(24.dp))
            }

            // Floor-tech KPIs only (companion cannot announce/raise tickets):
            //  - Interventions = real ticket_actions you logged
            //  - Avg wrench   = mean duration of those sessions
            //  - Live as PIC  = open/pending/escalated/hold tickets with you as PIC
            //  - Closed out   = tickets you closed (closed_by)
            ProfileCard(title = ModuleText.s(R.string.ui_profile_card_performance)) {
                Column(verticalArrangement = Arrangement.spacedBy(16.dp)) {
                    Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = profileData?.get("interventions")?.toString() ?: "-",
                            label = ModuleText.s(R.string.ui_profile_stat_interventions)
                        )
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = profileData?.get("avg_wrench_time")?.toString() ?: "-",
                            label = ModuleText.s(R.string.ui_profile_stat_avg_wrench)
                        )
                    }
                    Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = profileData?.get("tickets_as_pic")?.toString() ?: "0",
                            label = ModuleText.s(R.string.ui_profile_stat_live_as_pic)
                        )
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = profileData?.get("tickets_closed")?.toString() ?: "-",
                            label = ModuleText.s(R.string.ui_profile_stat_tickets_closed)
                        )
                    }
                }
            }

            Spacer(modifier = Modifier.height(24.dp))

            // Career totals across full history (not shift-scoped).
            val life = achievements?.lifetime
            ProfileCard(title = ModuleText.s(R.string.ui_profile_card_lifetime)) {
                Column(verticalArrangement = Arrangement.spacedBy(16.dp)) {
                    Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = life?.tickets_worked?.toString() ?: "—",
                            label = ModuleText.s(R.string.ui_profile_stat_tickets_worked)
                        )
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = life?.total_wrench_label ?: "—",
                            label = ModuleText.s(R.string.ui_profile_stat_total_wrench)
                        )
                    }
                    Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = life?.tickets_closed?.toString() ?: "—",
                            label = ModuleText.s(R.string.ui_profile_stat_closed_out)
                        )
                        StatBox(
                            modifier = Modifier.weight(1f),
                            value = life?.work_orders_completed?.toString() ?: "—",
                            label = ModuleText.s(R.string.ui_profile_stat_wos_completed)
                        )
                    }
                }
            }

            Spacer(modifier = Modifier.height(24.dp))

            // ── ACHIEVEMENTS ──
            AchievementsSection(
                achievements = achievements,
                error = achievementsError,
                onOpenHelp = { showHelp = true },
                onSelect = { selectedProficiency = it }
            )

            Spacer(modifier = Modifier.height(24.dp))

            // ── CERTIFICATIONS ──
            CertificationsSection(
                skills = achievements?.manual_skills.orEmpty(),
                error = if (achievements == null) achievementsError else null
            )

            Spacer(modifier = Modifier.height(24.dp))

            // CA-27: how the app looks and speaks (David: "make [the font] an option inside the my
            // profile area, let users choose"); the language moved here from the top bar.
            val appContext = androidx.compose.ui.platform.LocalContext.current
            val typeStyle by com.example.wcc_companion_app.ui.theme.AppearancePrefs.typeStyle(appContext).collectAsState()
            ProfileCard(title = ModuleText.s(R.string.ui_profile_card_appearance)) {
                Column(verticalArrangement = Arrangement.spacedBy(14.dp)) {
                    Column {
                        Text(ModuleText.s(R.string.ui_profile_text_style_title), style = type.cardTitleSmall, color = glass.text)
                        Text(typeStyle.subtitle, style = type.small, color = glass.text2)
                    }
                    val inter = com.example.wcc_companion_app.ui.theme.rememberInterFamily()
                    Row(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        com.example.wcc_companion_app.ui.theme.TypeStyle.entries.forEach { option ->
                            TypeStyleTile(
                                option = option,
                                inter = inter,
                                selected = option == typeStyle,
                                onClick = { com.example.wcc_companion_app.ui.theme.AppearancePrefs.setTypeStyle(appContext, option) },
                                modifier = Modifier.weight(1f)
                            )
                        }
                    }
                    SettingDivider()
                    SettingRow(
                        icon = Icons.Rounded.Translate,
                        hue = Color(0xFF0EA5E9),
                        title = ModuleText.s(R.string.ui_profile_language_title),
                        subtitle = currentLocale.nativeLabel,
                        onClick = { showLanguage = true },
                    ) { SettingChevron() }
                    // CA-57 (David's grill, 6 Dec): the idle timer and the app's own motion switch, per phone
                    val motionSettings by com.example.wcc_companion_app.ui.perf.MotionPrefs.settings(appContext).collectAsState()
                    var showIdleTimer by remember { mutableStateOf(false) }
                    val phoneTimeoutMs = remember(showIdleTimer) {
                        com.example.wcc_companion_app.ui.perf.MotionPrefs.phoneTimeoutMs(appContext)
                    }
                    SettingRow(
                        icon = Icons.Rounded.Timer,
                        hue = Color(0xFF14B8A6),
                        title = ModuleText.s(R.string.ui_idle_timer_title),
                        subtitle = motionSettings.customMs?.let { com.example.wcc_companion_app.ui.components.idleTimerLabel(it) }
                            ?: ModuleText.s(R.string.ui_idle_timer_phone, com.example.wcc_companion_app.ui.components.idleTimerLabel(phoneTimeoutMs)),
                        onClick = { showIdleTimer = true },
                    ) { SettingChevron() }
                    SettingRow(
                        icon = Icons.Rounded.Waves,
                        hue = Color(0xFF6366F1),
                        title = ModuleText.s(R.string.ui_motion_title),
                        subtitle = ModuleText.s(if (motionSettings.still) R.string.ui_motion_still else R.string.ui_motion_moving),
                        onClick = { com.example.wcc_companion_app.ui.perf.MotionPrefs.setStill(appContext, !motionSettings.still) },
                    ) {
                        Switch(
                            checked = !motionSettings.still,
                            onCheckedChange = { com.example.wcc_companion_app.ui.perf.MotionPrefs.setStill(appContext, !it) },
                            colors = wccSwitchColors()
                        )
                    }
                    if (showIdleTimer) {
                        com.example.wcc_companion_app.ui.components.IdleTimerDialog(
                            intro = ModuleText.s(R.string.ui_idle_timer_hint),
                            phoneTimeoutMs = phoneTimeoutMs,
                            selectedMs = motionSettings.customMs,
                            onPick = { com.example.wcc_companion_app.ui.perf.MotionPrefs.setCustom(appContext, it) },
                            onDismiss = { showIdleTimer = false },
                        )
                    }
                    SettingRow(
                        icon = Icons.Rounded.Explore,
                        hue = Color(0xFF8B5CF6),
                        title = ModuleText.s(R.string.ui_profile_nav_guide_title),
                        subtitle = ModuleText.s(R.string.ui_profile_nav_guide_sub),
                        onClick = { showNavGuide = true },
                    ) { SettingChevron() }
                }
            }

            Spacer(modifier = Modifier.height(24.dp))

            ProfileCard(title = ModuleText.s(R.string.ui_profile_card_device)) {
                Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                    SettingRow(
                        icon = Icons.Rounded.Vibration,
                        hue = Color(0xFFF59E0B),
                        title = ModuleText.s(R.string.ui_profile_haptics_title),
                        subtitle = ModuleText.s(R.string.ui_profile_haptics_sub),
                        onClick = { onHapticsEnabledChange(!hapticsEnabled) },
                    ) {
                        Switch(checked = hapticsEnabled, onCheckedChange = onHapticsEnabledChange, colors = wccSwitchColors())
                    }
                    SettingRow(
                        icon = Icons.Rounded.MusicNote,
                        hue = Color(0xFF22C55E),
                        title = ModuleText.s(R.string.ui_profile_sounds_title),
                        subtitle = ModuleText.s(R.string.ui_profile_sounds_sub),
                        onClick = { onSoundEnabledChange(!soundEnabled) },
                    ) {
                        Switch(checked = soundEnabled, onCheckedChange = onSoundEnabledChange, colors = wccSwitchColors())
                    }
                    SettingRow(
                        icon = Icons.Rounded.Apps,
                        hue = Color(0xFFEA580C),
                        title = ModuleText.s(R.string.ui_profile_knob_left_title),
                        subtitle = ModuleText.s(R.string.ui_profile_knob_left_sub),
                        onClick = { onKnobOnLeftChange(!knobOnLeft) },
                    ) {
                        Switch(checked = knobOnLeft, onCheckedChange = onKnobOnLeftChange, colors = wccSwitchColors())
                    }
                    SettingRow(
                        icon = Icons.Rounded.Fingerprint,
                        hue = Color(0xFF3B82F6),
                        title = ModuleText.s(R.string.ui_profile_biometric_title),
                        subtitle = if (biometricAvailable) {
                            ModuleText.s(R.string.ui_profile_biometric_sub)
                        } else {
                            biometricStatusLabel.ifBlank {
                                ModuleText.s(R.string.ui_profile_biometric_unavailable)
                            }
                        },
                        onClick = if (biometricAvailable) ({ onBiometricLockEnabledChange(!(biometricLockEnabled && biometricAvailable)) }) else null,
                    ) {
                        Switch(
                            checked = biometricLockEnabled && biometricAvailable,
                            enabled = biometricAvailable,
                            onCheckedChange = onBiometricLockEnabledChange,
                            colors = wccSwitchColors()
                        )
                    }
                    if (onPairPhone != null) {
                        SettingRow(
                            icon = Icons.Rounded.QrCodeScanner,
                            hue = Color(0xFF0EA5E9),
                            title = ModuleText.s(R.string.ui_profile_pair_title),
                            subtitle = ModuleText.s(R.string.ui_profile_pair_sub),
                            onClick = onPairPhone,
                        ) { SettingChevron() }
                    }
                    if (onOpenMyWork != null) {
                        val myWorkInteraction = remember { MutableInteractionSource() }
                        Box(
                            modifier = Modifier
                                .fillMaxWidth()
                                .height(52.dp)
                                .pressScale(myWorkInteraction)
                                .background(primary.copy(alpha = if (glass.isDark) 0.16f else 0.10f), RoundedCornerShape(50))
                                .border(1.dp, primary.copy(alpha = 0.40f), RoundedCornerShape(50))
                                .clickable(myWorkInteraction, indication = null) { onOpenMyWork() },
                            contentAlignment = Alignment.Center
                        ) {
                            Text(ModuleText.s(R.string.ui_profile_open_my_work), style = type.button, color = toneText(primary, glass.isDark))
                        }
                    }
                    com.example.wcc_companion_app.ui.components.AppVersionFooter(
                        modifier = Modifier.fillMaxWidth()
                    )
                }
            }

            Spacer(modifier = Modifier.height(32.dp))

            val signOutInteraction = remember { MutableInteractionSource() }
            Box(
                modifier = Modifier
                    .widthIn(max = PROFILE_MAX_WIDTH)
                    .fillMaxWidth()
                    .height(56.dp)
                    .pressScale(signOutInteraction)
                    .background(Color(0xFFEF4444).copy(alpha = if (glass.isDark) 0.12f else 0.08f), RoundedCornerShape(50))
                    .border(1.dp, Color(0xFFEF4444).copy(alpha = 0.32f), RoundedCornerShape(50))
                    .clickable(signOutInteraction, indication = null) { showLogoutDialog = true },
                contentAlignment = Alignment.Center
            ) {
                Text(
                    text = ModuleText.s(R.string.ui_profile_sign_out),
                    style = type.button,
                    color = toneText(Color(0xFFEF4444), glass.isDark),
                )
            }

            Spacer(modifier = Modifier.height(100.dp))
        }

    }

    if (showLanguage) {
        com.example.wcc_companion_app.ui.components.LanguagePickerDialog(
            current = currentLocale,
            onDismiss = { showLanguage = false },
            onSelect = { showLanguage = false; onLocaleSelected(it) },
        )
    }
    if (showNavGuide) {
        com.example.wcc_companion_app.ui.components.GestureCoachDialog(onDismiss = { showNavGuide = false })
    }

    if (showAboutDialog) {
        com.example.wcc_companion_app.ui.components.AboutSoftwareDialog(
            onDismiss = { showAboutDialog = false }
        )
    }

    selectedProficiency?.let { prof ->
        ProficiencyDetailDialog(
            proficiency = prof,
            onDismiss = { selectedProficiency = null }
        )
    }

    if (showHelp) {
        AchievementsHelpDialog(
            ladder = achievements?.ladder.orEmpty(),
            onDismiss = { showHelp = false }
        )
    }

    if (showLogoutDialog) {
        // CA-04: say what happens to unsent work before signing out (it is kept, never deleted)
        var unsent by remember { mutableStateOf(0) }
        LaunchedEffect(Unit) { unsent = unsentCount() }
        val signOutGlass = LocalWccGlass.current
        val signOutType = LocalWccType.current
        com.example.wcc_companion_app.ui.ppr.WbSheet(onDismiss = { showLogoutDialog = false }) {
            Text(ModuleText.s(R.string.ui_signout_title), style = signOutType.panelTitle, color = signOutGlass.text)
            if (unsent > 0) {
                Text(
                    if (unsent == 1) ModuleText.s(R.string.ui_signout_unsent_one) else ModuleText.s(R.string.ui_signout_unsent_many, unsent),
                    style = signOutType.value,
                    color = toneText(com.example.wcc_companion_app.ui.theme.WccStatus.Orange, signOutGlass.isDark)
                )
                Text(
                    ModuleText.s(if (unsent == 1) R.string.ui_signout_stays_one else R.string.ui_signout_stays_many),
                    style = signOutType.small,
                    color = signOutGlass.text2
                )
            }
            Text(ModuleText.s(R.string.ui_signout_reconnect), style = signOutType.small, color = signOutGlass.text2)
            // CA-93 (Redmi, 11 Dec): on a paired phone the key goes - coming back needs a new code from My Profile
            if (remember { isPaired() }) {
                Text(ModuleText.s(R.string.ui_signout_unpair), style = signOutType.small, color = signOutGlass.text2)
            }
            if (unsent > 0) {
                // the safe way out comes first: send the work, then sign out
                com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                    label = ModuleText.s(R.string.ui_signout_sync_now),
                    onClick = { showLogoutDialog = false; onSyncNow() },
                    modifier = Modifier.fillMaxWidth().padding(top = 6.dp),
                    height = 52.dp
                )
                com.example.wcc_companion_app.ui.ppr.GlassButton(
                    ModuleText.s(R.string.ui_form_cancel),
                    Modifier.fillMaxWidth().height(52.dp),
                    { showLogoutDialog = false }
                )
                com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                    label = ModuleText.s(R.string.ui_signout_anyway),
                    onClick = { showLogoutDialog = false; onLogout() },
                    containerColor = com.example.wcc_companion_app.ui.theme.WccStatus.Red,
                    contentColor = Color.White,
                    modifier = Modifier.fillMaxWidth(),
                    height = 52.dp
                )
            } else {
                Row(horizontalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.fillMaxWidth().padding(top = 6.dp)) {
                    com.example.wcc_companion_app.ui.ppr.GlassButton(
                        ModuleText.s(R.string.ui_form_cancel),
                        Modifier.weight(1f).height(52.dp),
                        { showLogoutDialog = false }
                    )
                    com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                        label = ModuleText.s(R.string.ui_profile_sign_out),
                        onClick = { showLogoutDialog = false; onLogout() },
                        containerColor = com.example.wcc_companion_app.ui.theme.WccStatus.Red,
                        contentColor = Color.White,
                        modifier = Modifier.weight(1f),
                        height = 52.dp
                    )
                }
            }
        }
    }
}

@Composable
private fun AchievementsSection(
    achievements: AchievementsDataDto?,
    error: String?,
    onOpenHelp: () -> Unit,
    onSelect: (ProficiencyDto) -> Unit
) {
    val summary = achievements?.summary
    val list = achievements?.proficiencies.orEmpty()

    ProfileCard(
        title = ModuleText.s(R.string.ui_profile_card_achievements),
        trailing = {
            IconButton(onClick = onOpenHelp, modifier = Modifier.size(32.dp)) {
                Icon(
                    Icons.Default.HelpOutline,
                    contentDescription = ModuleText.s(R.string.ui_profile_cd_achievements_help),
                    tint = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.size(20.dp)
                )
            }
        }
    ) {
        if (error != null && achievements == null) {
            Text(
                error,
                color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f),
                fontSize = 13.sp
            )
            return@ProfileCard
        }

        if (summary != null && summary.proficiency_count > 0) {
            Text(
                buildString {
                    append(ModuleText.s(R.string.ui_profile_ach_unlocked, summary.proficiency_count))
                    // CA-17: the tier names stay as the server names them, as on the medals
                    if (summary.expert_count > 0) append(" · ${summary.expert_count} Expert")
                    if (summary.master_count > 0) append(" · ${summary.master_count} Master")
                },
                fontSize = 12.sp,
                fontWeight = FontWeight.SemiBold,
                color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f),
                modifier = Modifier.padding(bottom = 12.dp)
            )
        }

        if (list.isEmpty()) {
            Text(
                ModuleText.s(R.string.ui_profile_ach_empty),
                color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f),
                fontSize = 13.sp,
                lineHeight = 18.sp
            )
        } else {
            val isLandscape =
                LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
            val columns = if (isLandscape) 3 else 2
            Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                list.chunked(columns).forEach { row ->
                    Row(
                        horizontalArrangement = Arrangement.spacedBy(12.dp),
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        row.forEach { p ->
                            AchievementMedal(
                                proficiency = p,
                                modifier = Modifier.weight(1f),
                                compact = isLandscape,
                                onClick = { onSelect(p) }
                            )
                        }
                        repeat(columns - row.size) {
                            Spacer(modifier = Modifier.weight(1f))
                        }
                    }
                }
            }
        }
    }
}

/**
 * Dual-icon stack for achievements:
 *  - **Tier**: Material vector on a perfect circle (no hexagonal medal-emoji plate).
 *  - **Category**: Skill Configurator emoji on a satellite disc (uncut by tier clip).
 *  - **Rarity sheen**: every tier gets a grade of glow/shimmer (Novice → Master).
 */
@Composable
private fun DualIconBadge(
    tier: String,
    categoryIcon: String,
    tierColor: Color,
    bezelSize: Dp = 72.dp,
    satelliteSize: Dp = 32.dp,
    tierIconSize: Dp = 34.dp,
    categoryFontSp: Int = 15
) {
    val host = bezelSize + satelliteSize * 0.45f
    val disc = MaterialTheme.colorScheme.surface
    val tierKey = tier.trim().lowercase()
    val sheen = tierSheenSpec(tierKey)
    val emojiStyle = TextStyle(
        textAlign = TextAlign.Center,
        platformStyle = PlatformTextStyle(includeFontPadding = false),
        lineHeightStyle = LineHeightStyle(
            alignment = LineHeightStyle.Alignment.Center,
            trim = LineHeightStyle.Trim.Both
        )
    )

    // CA-57: on the app's motion clock, so it rests with the rest of the app when idle
    val shimmer = if (sheen.animated) {
        com.example.wcc_companion_app.ui.perf.motionPingPong(0.35f, 1f, sheen.periodMs, FastOutSlowInEasing).value
    } else {
        1f
    }

    Box(
        modifier = Modifier.size(host),
        contentAlignment = Alignment.Center
    ) {
        // Outer rarity halo (all tiers — intensity scales)
        Box(
            modifier = Modifier
                .size(bezelSize + sheen.haloExtra)
                .align(Alignment.Center)
                .shadow(
                    elevation = sheen.elevation,
                    shape = CircleShape,
                    ambientColor = tierColor.copy(alpha = sheen.glow * shimmer),
                    spotColor = tierColor.copy(alpha = sheen.glow * 0.85f * shimmer)
                )
                .background(
                    Brush.radialGradient(
                        listOf(
                            tierColor.copy(alpha = sheen.halo * shimmer),
                            Color.Transparent
                        )
                    ),
                    CircleShape
                )
        )

        // Perfect circular bezel — solid fill, tier-colored ring
        Box(
            modifier = Modifier
                .size(bezelSize)
                .align(Alignment.Center)
                .clip(CircleShape)
                .background(disc)
                .border(
                    BorderStroke(
                        width = sheen.ringWidth,
                        color = tierColor.copy(alpha = 0.75f + 0.25f * shimmer)
                    ),
                    CircleShape
                ),
            contentAlignment = Alignment.Center
        ) {
            // Soft inner wash
            Box(
                modifier = Modifier
                    .matchParentSize()
                    .background(
                        Brush.radialGradient(
                            listOf(
                                tierColor.copy(alpha = 0.12f + sheen.innerWash * shimmer),
                                Color.Transparent
                            )
                        )
                    )
            )
            // Specular diagonal sheen (Proficient+)
            if (sheen.specAlpha > 0f) {
                Box(
                    modifier = Modifier
                        .matchParentSize()
                        .background(
                            Brush.linearGradient(
                                colors = listOf(
                                    Color.Transparent,
                                    Color.White.copy(alpha = sheen.specAlpha * shimmer),
                                    Color.Transparent
                                ),
                                start = Offset.Zero,
                                end = Offset(220f, 220f)
                            )
                        )
                )
            }
            Icon(
                imageVector = tierMaterialIcon(tier),
                contentDescription = tier,
                tint = tierColor,
                modifier = Modifier.size(tierIconSize)
            )
        }

        // Category satellite — sibling of bezel so CircleShape clip never cuts it
        Box(
            modifier = Modifier
                .align(Alignment.BottomEnd)
                .size(satelliteSize)
                .shadow(4.dp, CircleShape, ambientColor = tierColor.copy(alpha = sheen.glow * 0.5f))
                .clip(CircleShape)
                .background(Color(0xFF0B1220))
                .border(
                    BorderStroke(2.dp, tierColor.copy(alpha = 0.85f + 0.15f * shimmer)),
                    CircleShape
                ),
            contentAlignment = Alignment.Center
        ) {
            Text(
                text = normalizeEmoji(categoryIcon, fallback = "⚙️"),
                style = emojiStyle.copy(fontSize = categoryFontSp.sp),
                maxLines = 1
            )
        }
    }
}

/** Per-tier rarity presentation — every rank feels graded, Master feels legendary. */
private data class TierSheenSpec(
    val glow: Float,
    val halo: Float,
    val haloExtra: Dp,
    val elevation: Dp,
    val ringWidth: Dp,
    val innerWash: Float,
    val specAlpha: Float,
    val animated: Boolean,
    val periodMs: Int
)

private fun tierSheenSpec(tierKey: String): TierSheenSpec = when (tierKey) {
    "master" -> TierSheenSpec(
        glow = 0.55f, halo = 0.28f, haloExtra = 14.dp, elevation = 14.dp,
        ringWidth = 3.5.dp, innerWash = 0.22f, specAlpha = 0.18f,
        animated = true, periodMs = 1400
    )
    "expert" -> TierSheenSpec(
        glow = 0.42f, halo = 0.20f, haloExtra = 10.dp, elevation = 10.dp,
        ringWidth = 3.dp, innerWash = 0.16f, specAlpha = 0.12f,
        animated = true, periodMs = 1600
    )
    "proficient" -> TierSheenSpec(
        glow = 0.32f, halo = 0.14f, haloExtra = 8.dp, elevation = 8.dp,
        ringWidth = 2.5.dp, innerWash = 0.12f, specAlpha = 0.06f,
        animated = true, periodMs = 2000
    )
    "competent" -> TierSheenSpec(
        glow = 0.24f, halo = 0.10f, haloExtra = 6.dp, elevation = 6.dp,
        ringWidth = 2.5.dp, innerWash = 0.10f, specAlpha = 0.04f,
        animated = false, periodMs = 0
    )
    "advanced" -> TierSheenSpec(
        glow = 0.28f, halo = 0.12f, haloExtra = 7.dp, elevation = 7.dp,
        ringWidth = 2.5.dp, innerWash = 0.11f, specAlpha = 0.05f,
        animated = false, periodMs = 0
    )
    else -> TierSheenSpec( // Novice
        glow = 0.14f, halo = 0.06f, haloExtra = 4.dp, elevation = 4.dp,
        ringWidth = 2.dp, innerWash = 0.06f, specAlpha = 0f,
        animated = false, periodMs = 0
    )
}

/** Clean circular tier glyphs — avoids Samsung medal emojis (hexagonal plates). */
private fun tierMaterialIcon(tier: String): ImageVector = when (tier.trim().lowercase()) {
    "master" -> Icons.Filled.WorkspacePremium
    "expert" -> Icons.Filled.AutoAwesome
    "proficient" -> Icons.Filled.EmojiEvents
    "competent" -> Icons.Filled.MilitaryTech
    "advanced" -> Icons.Filled.Star
    else -> Icons.Filled.Spa // Novice
}

@Composable
private fun AchievementMedal(
    proficiency: ProficiencyDto,
    modifier: Modifier = Modifier,
    compact: Boolean = false,
    onClick: () -> Unit
) {
    val tierColor = parseHexColor(proficiency.tier_color)
    var pressed by remember { mutableStateOf(false) }
    val scale by animateFloatAsState(
        targetValue = if (pressed) 0.97f else 1f,
        animationSpec = tween(80),
        label = "medal_press"
    )
    val isMaster = proficiency.tier.equals("Master", ignoreCase = true)
    val sheen = tierSheenSpec(proficiency.tier.trim().lowercase())
    val pad = if (compact) 10.dp else 14.dp
    val bezel = if (compact) 60.dp else 72.dp
    val sat = if (compact) 28.dp else 32.dp

    Surface(
        modifier = modifier
            .scale(scale)
            .shadow(
                elevation = sheen.elevation,
                shape = RoundedCornerShape(20.dp),
                ambientColor = tierColor.copy(alpha = sheen.glow),
                spotColor = tierColor.copy(alpha = sheen.glow * 0.85f)
            )
            .clickable(
                interactionSource = remember { MutableInteractionSource() },
                indication = null,
                onClick = {
                    pressed = true
                    onClick()
                    pressed = false
                }
            ),
        shape = RoundedCornerShape(20.dp),
        color = MaterialTheme.colorScheme.surface.copy(alpha = 0.55f),
        border = BorderStroke(
            width = if (isMaster) 2.dp else 1.5.dp,
            color = tierColor.copy(alpha = 0.45f + sheen.glow * 0.5f)
        )
    ) {
        Box(
            modifier = Modifier
                .background(
                    Brush.verticalGradient(
                        listOf(
                            tierColor.copy(alpha = 0.10f + sheen.halo),
                            Color.Transparent,
                            tierColor.copy(alpha = 0.04f + sheen.halo * 0.35f)
                        )
                    )
                )
                .padding(pad)
        ) {
            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                DualIconBadge(
                    tier = proficiency.tier,
                    categoryIcon = proficiency.category_icon,
                    tierColor = tierColor,
                    bezelSize = bezel,
                    satelliteSize = sat,
                    tierIconSize = if (compact) 28.dp else 34.dp,
                    categoryFontSp = if (compact) 13 else 15
                )

                Spacer(modifier = Modifier.height(if (compact) 6.dp else 10.dp))

                Text(
                    proficiency.skill_name,
                    fontWeight = FontWeight.Bold,
                    fontSize = if (compact) 12.sp else 13.sp,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis,
                    textAlign = TextAlign.Center,
                    color = MaterialTheme.colorScheme.onSurface,
                    lineHeight = 16.sp,
                    modifier = Modifier.fillMaxWidth()
                )

                Spacer(modifier = Modifier.height(4.dp))

                Text(
                    proficiency.tier.uppercase(),
                    fontWeight = FontWeight.Black,
                    fontSize = 11.sp,
                    color = tierColor,
                    letterSpacing = 0.6.sp
                )

                Text(
                    ModuleText.s(R.string.ui_profile_medal_hours, formatHours(proficiency.hours), proficiency.category),
                    fontSize = 10.sp,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.5f)
                )

                Spacer(modifier = Modifier.height(8.dp))

                if (isMaster || proficiency.next == null) {
                    Text(
                        ModuleText.s(R.string.ui_profile_medal_max_tier),
                        fontSize = 10.sp,
                        fontWeight = FontWeight.Bold,
                        color = tierColor.copy(alpha = 0.85f)
                    )
                } else {
                    val progress = proficiency.progress_01.toFloat().coerceIn(0f, 1f)
                    LinearProgressIndicator(
                        progress = { progress },
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(6.dp)
                            .clip(RoundedCornerShape(3.dp)),
                        color = tierColor,
                        trackColor = tierColor.copy(alpha = 0.15f),
                    )
                    Spacer(modifier = Modifier.height(4.dp))
                    Text(
                        ModuleText.s(
                            R.string.ui_profile_medal_next,
                            formatHours(proficiency.next.remaining_hours ?: 0.0),
                            normalizeEmoji(proficiency.next.tier_icon.orEmpty(), "◆"),
                            proficiency.next.tier.orEmpty()
                        ),
                        fontSize = 10.sp,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis,
                        color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f)
                    )
                }
            }
        }
    }
}

@Composable
private fun CertificationsSection(
    skills: List<ManualSkillDto>,
    error: String?
) {
    ProfileCard(title = ModuleText.s(R.string.ui_profile_card_certifications)) {
        if (skills.isEmpty()) {
            Text(
                error ?: ModuleText.s(R.string.ui_profile_certs_empty),
                color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.55f),
                fontSize = 13.sp
            )
        } else {
            Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                skills.forEach { skill ->
                    CertPlaque(skill)
                }
            }
        }
    }
}

/** PPR / PPCL access: role, project scope (PPR) and each permission in the server's own words. */
@Composable
private fun ModuleAccessSection(access: com.example.wcc_companion_app.ui.modules.ModuleAccessView) {
    ProfileCard(title = access.title) {
        // CA-27: the same type and colours as every other Profile card
        val glass = LocalWccGlass.current
        val type = LocalWccType.current
        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
            val head = listOfNotNull(access.role, access.scope).joinToString(" · ")
            if (head.isNotBlank()) {
                Text(head, style = type.cardTitleSmall, color = glass.text)
            }
            access.message?.let {
                Text(it, style = type.small, color = glass.text2)
            }
            access.abilities.forEach { a ->
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Icon(
                        Icons.Rounded.CheckCircle,
                        contentDescription = null,
                        tint = toneText(com.example.wcc_companion_app.ui.theme.WccStatus.Green, glass.isDark),
                        modifier = Modifier.size(18.dp)
                    )
                    Spacer(modifier = Modifier.width(10.dp))
                    Text(a, style = type.small, color = glass.text)
                }
            }
        }
    }
}

@Composable
private fun CertPlaque(skill: ManualSkillDto) {
    val stateColor = parseHexColor(skill.color)
    val expired = skill.state == "expired"
    Surface(
        modifier = Modifier.fillMaxWidth(),
        shape = RoundedCornerShape(14.dp),
        color = MaterialTheme.colorScheme.background.copy(alpha = 0.45f),
        border = BorderStroke(1.dp, stateColor.copy(alpha = 0.45f))
    ) {
        Row(
            modifier = Modifier.padding(12.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box(
                modifier = Modifier
                    .width(4.dp)
                    .height(40.dp)
                    .clip(RoundedCornerShape(2.dp))
                    .background(stateColor)
            )
            Spacer(modifier = Modifier.width(12.dp))
            Box(
                modifier = Modifier
                    .size(36.dp)
                    .clip(CircleShape)
                    .background(Color(0xFF1E293B).copy(alpha = 0.85f))
                    .border(BorderStroke(1.dp, stateColor.copy(alpha = 0.5f)), CircleShape),
                contentAlignment = Alignment.Center
            ) {
                Text("🛠️", fontSize = 16.sp)
            }
            Spacer(modifier = Modifier.width(12.dp))
            Column(modifier = Modifier.weight(1f)) {
                Text(
                    skill.name,
                    fontWeight = FontWeight.Bold,
                    fontSize = 14.sp,
                    maxLines = 2,
                    overflow = TextOverflow.Ellipsis,
                    textDecoration = if (expired) TextDecoration.LineThrough else null,
                    color = MaterialTheme.colorScheme.onSurface.copy(alpha = if (expired) 0.65f else 1f)
                )
                if (skill.state != "none") {
                    Text(
                        "${skill.icon} ${ModuleShift.certLine(skill)}".trim(),
                        fontSize = 11.sp,
                        fontWeight = FontWeight.SemiBold,
                        color = stateColor
                    )
                } else {
                    Text(
                        ModuleShift.certLine(skill),
                        fontSize = 11.sp,
                        color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.45f)
                    )
                }
            }
        }
    }
}

@Composable
private fun ProficiencyDetailDialog(
    proficiency: ProficiencyDto,
    onDismiss: () -> Unit
) {
    val tierColor = parseHexColor(proficiency.tier_color)
    WccWindowDialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false)
    ) {
        Surface(
            modifier = Modifier
                .fillMaxWidth(0.92f)
                .wrapContentHeight(),
            shape = RoundedCornerShape(28.dp),
            color = MaterialTheme.colorScheme.surface,
            border = BorderStroke(1.5.dp, tierColor.copy(alpha = 0.5f)),
            shadowElevation = 16.dp
        ) {
            Column(
                modifier = Modifier
                    .background(
                        Brush.verticalGradient(
                            listOf(tierColor.copy(alpha = 0.2f), Color.Transparent)
                        )
                    )
                    .padding(24.dp),
                horizontalAlignment = Alignment.CenterHorizontally
            ) {
                Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End) {
                    IconButton(onClick = onDismiss) {
                        Icon(Icons.Default.Close, contentDescription = ModuleText.s(R.string.ui_profile_cd_close))
                    }
                }

                DualIconBadge(
                    tier = proficiency.tier,
                    categoryIcon = proficiency.category_icon,
                    tierColor = tierColor,
                    bezelSize = 100.dp,
                    satelliteSize = 40.dp,
                    tierIconSize = 48.dp,
                    categoryFontSp = 18
                )

                Spacer(modifier = Modifier.height(16.dp))
                Text(
                    proficiency.skill_name,
                    style = MaterialTheme.typography.titleLarge,
                    fontWeight = FontWeight.Black,
                    textAlign = TextAlign.Center
                )
                Text(
                    "${proficiency.category} · ${proficiency.tier.uppercase()}",
                    color = tierColor,
                    fontWeight = FontWeight.Bold,
                    fontSize = 14.sp
                )
                Spacer(modifier = Modifier.height(8.dp))
                Text(
                    ModuleText.s(R.string.ui_profile_detail_hours_logged, formatHours(proficiency.hours)),
                    fontSize = 22.sp,
                    fontWeight = FontWeight.Black,
                    color = MaterialTheme.colorScheme.onSurface
                )

                Spacer(modifier = Modifier.height(16.dp))
                if (proficiency.next != null) {
                    LinearProgressIndicator(
                        progress = { proficiency.progress_01.toFloat().coerceIn(0f, 1f) },
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(10.dp)
                            .clip(RoundedCornerShape(5.dp)),
                        color = tierColor,
                        trackColor = tierColor.copy(alpha = 0.15f)
                    )
                    Spacer(modifier = Modifier.height(8.dp))
                    Text(
                        ModuleText.s(
                            R.string.ui_profile_detail_next,
                            formatHours(proficiency.next.remaining_hours ?: 0.0),
                            proficiency.next.tier_icon.toString(),
                            proficiency.next.tier.toString()
                        ),
                        fontSize = 13.sp,
                        color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.7f)
                    )
                } else {
                    Text(
                        ModuleText.s(R.string.ui_profile_detail_top_tier),
                        fontWeight = FontWeight.Bold,
                        color = tierColor
                    )
                }

                Spacer(modifier = Modifier.height(16.dp))
                Text(
                    proficiency.tier_blurb,
                    textAlign = TextAlign.Center,
                    fontSize = 14.sp,
                    color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.75f),
                    lineHeight = 20.sp
                )
                Spacer(modifier = Modifier.height(12.dp))
                Text(
                    ModuleText.s(R.string.ui_profile_detail_note),
                    textAlign = TextAlign.Center,
                    fontSize = 12.sp,
                    color = MaterialTheme.colorScheme.onSurface.copy(alpha = 0.5f),
                    lineHeight = 16.sp
                )
            }
        }
    }
}

@Composable
private fun AchievementsHelpDialog(
    ladder: List<GamifiedTierDto>,
    onDismiss: () -> Unit
) {
    val tiers = ladder.ifEmpty {
        listOf(
            GamifiedTierDto(200, "Master", "👑", "#eab308", ModuleText.s(R.string.ui_profile_tier_blurb_master)),
            GamifiedTierDto(100, "Expert", "💎", "#a855f7", ModuleText.s(R.string.ui_profile_tier_blurb_expert)),
            GamifiedTierDto(40, "Proficient", "🥇", "#3b82f6", ModuleText.s(R.string.ui_profile_tier_blurb_proficient)),
            GamifiedTierDto(20, "Competent", "🥈", "#10b981", ModuleText.s(R.string.ui_profile_tier_blurb_competent)),
            GamifiedTierDto(10, "Advanced", "🥉", "#f97316", ModuleText.s(R.string.ui_profile_tier_blurb_advanced)),
            GamifiedTierDto(0, "Novice", "🌱", "#94a3b8", ModuleText.s(R.string.ui_profile_tier_blurb_novice))
        )
    }
    val helpGlass = LocalWccGlass.current
    val helpType = LocalWccType.current
    com.example.wcc_companion_app.ui.ppr.WbSheet(onDismiss = onDismiss) {
        Text(ModuleText.s(R.string.ui_profile_help_title), style = helpType.panelTitle, color = helpGlass.text)
        Text(ModuleText.s(R.string.ui_profile_help_intro), style = helpType.small, color = helpGlass.text2)
        tiers.forEach { t ->
            val c = parseHexColor(t.color)
            val range = if (t.min == 0) ModuleText.s(R.string.ui_profile_help_under_10h)
                else ModuleText.s(R.string.ui_profile_help_min_hours, t.min)
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .glassControl(helpGlass, RoundedCornerShape(16.dp), hairline = true)
                    .padding(10.dp),
                verticalAlignment = Alignment.CenterVertically
            ) {
                Text(t.icon, fontSize = 22.sp)
                Spacer(modifier = Modifier.width(10.dp))
                Column {
                    Text("${t.tier} · $range", style = helpType.value, color = toneText(c, helpGlass.isDark))
                    Text(t.blurb, style = helpType.small, color = helpGlass.text2)
                }
            }
        }
        Text(ModuleText.s(R.string.ui_profile_help_certs_note), style = helpType.small, color = helpGlass.text2)
        com.example.wcc_companion_app.ui.components.WccPrimaryButton(
            label = ModuleText.s(R.string.ui_profile_help_got_it),
            onClick = onDismiss,
            modifier = Modifier.fillMaxWidth().padding(top = 6.dp),
            height = 52.dp
        )
    }
}

@Composable
private fun ProfileCard(
    title: String,
    trailing: @Composable (() -> Unit)? = null,
    content: @Composable () -> Unit
) {
    // CA-27 "Glass edge": the same surface as the rail cards, an eyebrow title, a hairline
    val glass = LocalWccGlass.current
    Column(
        modifier = Modifier
            .widthIn(max = PROFILE_MAX_WIDTH)
            .fillMaxWidth()
            .glassSurface(glass, RoundedCornerShape(24.dp), elevation = 8.dp)
            .padding(20.dp)
    ) {
        Row(
            modifier = Modifier.fillMaxWidth().heightIn(min = 24.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            com.example.wcc_companion_app.ui.components.WccEyebrow(title, modifier = Modifier.weight(1f))
            trailing?.invoke()
        }
        Spacer(modifier = Modifier.height(12.dp))
        Box(
            modifier = Modifier
                .fillMaxWidth()
                .height(1.dp)
                .background(glass.hairline)
        )
        Spacer(modifier = Modifier.height(14.dp))
        content()
    }
}

@Composable
private fun StatBox(modifier: Modifier = Modifier, value: String, label: String) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Top,     // the figures line up across a row
        modifier = modifier
            .fillMaxHeight()
            .glassControl(glass, RoundedCornerShape(18.dp), hairline = true)
            .padding(horizontal = 10.dp, vertical = 14.dp)
    ) {
        com.example.wcc_companion_app.ui.components.WccTileValue(value)
        Spacer(modifier = Modifier.height(2.dp))
        com.example.wcc_companion_app.ui.components.WccTileLabel(label)
    }
}

private fun parseHexColor(hex: String): Color {
    return try {
        val cleaned = hex.trim().removePrefix("#")
        val value = when (cleaned.length) {
            6 -> cleaned.toLong(16) or 0xFF000000L
            8 -> cleaned.toLong(16)
            else -> 0xFF94A3B8L
        }
        Color(value)
    } catch (_: Exception) {
        Color(0xFF94A3B8)
    }
}

private fun formatHours(h: Double): String {
    return if (h >= 10) h.toInt().toString()
    else String.format("%.1f", h).trimEnd('0').trimEnd('.')
}

/** Keep emoji displayable; strip empty / replacement chars. */
private fun normalizeEmoji(raw: String?, fallback: String): String {
    val t = raw?.trim().orEmpty()
    if (t.isEmpty() || t == "?" || t == "??" || t.contains('\uFFFD')) return fallback
    return t
}

/** CA-27: Profile's cards keep a readable width on a tablet, centred (the panels' rule). */
private val PROFILE_MAX_WIDTH = 640.dp

/** One settings line: a tinted icon tile, the title and its explanation, and a control at the end. */
@Composable
private fun SettingRow(
    icon: ImageVector,
    hue: Color,
    title: String,
    subtitle: String,
    onClick: (() -> Unit)? = null,
    trailing: @Composable () -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val interaction = remember { MutableInteractionSource() }
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 56.dp)
            .then(
                if (onClick != null) Modifier.clickable(interaction, indication = null, onClick = onClick)
                else Modifier
            ),
        verticalAlignment = Alignment.CenterVertically
    ) {
        com.example.wcc_companion_app.ui.components.WccIconTile(icon, hue, size = 40.dp, glyph = 22.dp)
        Spacer(modifier = Modifier.width(14.dp))
        Column(modifier = Modifier.weight(1f).padding(end = 12.dp)) {
            Text(title, style = type.cardTitleSmall, color = glass.text)
            Text(subtitle, style = type.small, color = glass.text2)
        }
        trailing()
    }
}

@Composable
private fun SettingChevron() {
    Icon(
        Icons.Rounded.ChevronRight,
        contentDescription = null,
        tint = LocalWccGlass.current.text3,
        modifier = Modifier.size(24.dp)
    )
}

@Composable
private fun SettingDivider() {
    Box(
        modifier = Modifier
            .fillMaxWidth()
            .height(1.dp)
            .background(LocalWccGlass.current.hairline)
    )
}

@Composable
private fun wccSwitchColors(): SwitchColors {
    val glass = LocalWccGlass.current
    val primary = MaterialTheme.colorScheme.primary
    return SwitchDefaults.colors(
        checkedThumbColor = Color.White,
        checkedTrackColor = primary,
        checkedBorderColor = Color.Transparent,
        uncheckedThumbColor = glass.text3,
        uncheckedTrackColor = glass.control,
        uncheckedBorderColor = glass.text3.copy(alpha = 0.5f),
    )
}

/** A text style to pick: "Aa" set in that style, its name under it; the chosen one is ringed. */
@Composable
private fun TypeStyleTile(
    option: com.example.wcc_companion_app.ui.theme.TypeStyle,
    inter: androidx.compose.ui.text.font.FontFamily?,
    selected: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val shape = RoundedCornerShape(18.dp)
    val interaction = remember { MutableInteractionSource() }
    val (family, weight) = when (option) {
        com.example.wcc_companion_app.ui.theme.TypeStyle.INTER ->
            (inter ?: androidx.compose.ui.text.font.FontFamily.Default) to FontWeight.SemiBold
        com.example.wcc_companion_app.ui.theme.TypeStyle.ROBOTO ->
            androidx.compose.ui.text.font.FontFamily.Default to FontWeight.Medium
        com.example.wcc_companion_app.ui.theme.TypeStyle.ROBOTO_BLACK ->
            androidx.compose.ui.text.font.FontFamily.Default to FontWeight.Black
    }
    Column(
        modifier = modifier
            .pressScale(interaction)
            .then(
                if (selected) Modifier
                    .background(primary.copy(alpha = if (glass.isDark) 0.18f else 0.10f), shape)
                    .border(1.5.dp, primary.copy(alpha = 0.7f), shape)
                else Modifier.glassControl(glass, shape, hairline = true)
            )
            .clickable(interaction, indication = null, role = androidx.compose.ui.semantics.Role.RadioButton, onClick = onClick)
            .padding(vertical = 12.dp, horizontal = 8.dp),
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Text(
            "Aa",
            fontFamily = family,
            fontWeight = weight,
            fontSize = 26.sp,
            lineHeight = 30.sp,
            color = if (selected) glass.text else glass.text2,
        )
        Spacer(modifier = Modifier.height(4.dp))
        Text(
            option.title,
            style = type.chip,
            color = if (selected) glass.text else glass.text2,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            textAlign = TextAlign.Center
        )
    }
}
