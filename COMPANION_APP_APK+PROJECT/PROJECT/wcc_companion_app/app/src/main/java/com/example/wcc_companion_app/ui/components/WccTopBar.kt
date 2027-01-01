package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.core.FastOutSlowInEasing
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.animation.togetherWith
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
import androidx.compose.material.icons.outlined.DarkMode
import androidx.compose.material.icons.outlined.HelpOutline
import androidx.compose.material.icons.outlined.LightMode
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Person
import androidx.compose.material.icons.rounded.Sync
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.semantics
import kotlinx.coroutines.launch
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.locale.AppLocale
import com.example.wcc_companion_app.data.remote.models.FactoryHealthDto
import com.example.wcc_companion_app.data.sync.LiveBadgeState
import com.example.wcc_companion_app.data.sync.OfflineReason
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccError
import com.example.wcc_companion_app.ui.theme.WccMotion
import com.example.wcc_companion_app.ui.theme.WccSuccess
import com.example.wcc_companion_app.ui.theme.WccTokens
import com.example.wcc_companion_app.ui.theme.WccWarning
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.localTitle
import com.example.wcc_companion_app.ui.theme.toneText
import com.example.wcc_companion_app.ui.theme.glassSurface

/**
 * Persistent top bar - CA-27 "Calm" (David's pick, 2026-10-21):
 *   [● CMMS] [● Live | FH 100%]                [?] [☀] [T1]
 * One status pill holds the sync state and the factory health; the health part goes first when a long
 * state ("Offline · 1 unsynced") needs the room. Tapping the pill does what tapping Live always did.
 * Help, theme and the user's initials (Profile) are borderless glass buttons; language lives in Profile.
 * MMM gestures stay the only way to move the rail — this bar never replaces them.
 */
@Composable
fun WccTopBar(
    isDark: Boolean,
    liveBadge: LiveBadgeState = LiveBadgeState.Live,
    factoryHealth: FactoryHealthDto? = null,
    factoryHealthStale: Boolean = false,
    /** Kept for callers; the language picker moved into Profile (CA-27). */
    @Suppress("UNUSED_PARAMETER") currentLocale: AppLocale = AppLocale.ENGLISH,
    onToggleTheme: () -> Unit,
    onOpenProfile: () -> Unit,
    onResync: () -> Unit,
    /** Live chip: open outbox sheet when queue/conflict; otherwise resync. */
    onLiveBadgeClick: (() -> Unit)? = null,
    @Suppress("UNUSED_PARAMETER") onLocaleSelected: (AppLocale) -> Unit = {},
    /** When false, parent already applied status-bar insets (e.g. under Open Beta banner). */
    applyStatusBars: Boolean = true,
    /** The module the app is in (DR-01 v2): its chip leads the bar; holding it 1.5 s fast-switches. */
    module: com.example.wcc_companion_app.ui.theme.WccModule? = null,
    onModuleChipHold: () -> Unit = {},
    /** The signed-in person's initials for the Profile button ("T1"); a person icon until known. */
    initials: String? = null,
    /** CA-07: true once the menu is free (no switcher, no first-run notice): a new install sees the guide once. */
    autoOpenGuide: Boolean = false,
    modifier: Modifier = Modifier
) {
    var showCoach by remember { mutableStateOf(false) }
    val guideContext = LocalContext.current
    androidx.compose.runtime.LaunchedEffect(autoOpenGuide) {
        if (autoOpenGuide && !NavGuidePrefs.seen(guideContext)) {
            kotlinx.coroutines.delay(GUIDE_AUTO_DELAY_MS)
            showCoach = true
        }
    }
    val haptic = LocalHapticFeedback.current
    val context = LocalContext.current
    val isOnline = liveBadge is LiveBadgeState.Live || liveBadge is LiveBadgeState.Syncing || liveBadge is LiveBadgeState.Kept
    val glass = LocalWccGlass.current

    Row(
        modifier = modifier
            .fillMaxWidth()
            .then(if (applyStatusBars) Modifier.statusBarsPadding().displayCutoutPadding() else Modifier)
            .padding(horizontal = 12.dp, vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // The module chip and the status pill get what the three buttons leave (weight); inside the pill
        // the factory health is dropped first (StatusPill), never the buttons.
        TopBarChipRow(
            gap = 6.dp,
            required = if (module != null) 2 else 1,
            modifier = Modifier.weight(1f)
        ) {
            if (module != null) {
                ModuleChip(module = module, onHold = onModuleChipHold)
            }
            StatusPill(
                state = liveBadge,
                health = factoryHealth,
                healthStale = factoryHealthStale || !isOnline,
                onClick = {
                    WccHaptics.confirm(haptic, context)
                    if (onLiveBadgeClick != null) onLiveBadgeClick() else onResync()
                }
            )
        }

        Spacer(modifier = Modifier.width(4.dp))

        TopBarIcon(onClick = { showCoach = true }, contentDescription = stringResource(R.string.cd_help)) {
            Icon(Icons.Outlined.HelpOutline, contentDescription = null, tint = glass.text2, modifier = Modifier.size(22.dp))
        }
        Spacer(modifier = Modifier.width(6.dp))
        TopBarIcon(onClick = onToggleTheme, contentDescription = stringResource(R.string.cd_theme)) {
            Icon(
                imageVector = if (isDark) Icons.Outlined.LightMode else Icons.Outlined.DarkMode,
                contentDescription = null,
                tint = glass.text2,
                modifier = Modifier.size(22.dp)
            )
        }
        Spacer(modifier = Modifier.width(6.dp))
        AvatarButton(initials = initials, onClick = onOpenProfile, contentDescription = stringResource(R.string.cd_profile))
    }

    if (showCoach) {
        GestureCoachDialog(onDismiss = { showCoach = false })
    }
}

/** The menu settles before the guide opens by itself. */
private const val GUIDE_AUTO_DELAY_MS = 600L

/**
 * "● PPR" — the module the app is in. A 1.5 s hold fast-switches to the favourite (grill Q13);
 * the chip fills left to right while held, and letting go or moving early cancels it.
 * CA-27: the code rolls up to the new one after a module change ("Glide").
 */
@Composable
private fun ModuleChip(
    module: com.example.wcc_companion_app.ui.theme.WccModule,
    onHold: () -> Unit,
) {
    val accent = MaterialTheme.colorScheme.primary
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val fill = remember { androidx.compose.animation.core.Animatable(0f) }
    val scope = androidx.compose.runtime.rememberCoroutineScope()
    val shape = RoundedCornerShape(18.dp)
    Row(
        modifier = Modifier
            .height(36.dp)
            .glassControl(glass, shape)
            .drawBehind {
                drawRect(accent.copy(alpha = 0.18f), size = androidx.compose.ui.geometry.Size(size.width * fill.value, size.height))
            }
            .border(1.dp, accent.copy(alpha = 0.45f), shape)
            .pointerInput(module) {
                awaitEachGesture {
                    val down = awaitFirstDown(requireUnconsumed = false)
                    val job = scope.launch {
                        fill.snapTo(0f)
                        fill.animateTo(1f, tween(KnobSpec.CHIP_HOLD_MS, easing = LinearEasing))
                        fill.snapTo(0f)
                        onHold()
                    }
                    while (true) {
                        val ev = awaitPointerEvent()
                        val ch = ev.changes.firstOrNull { it.id == down.id } ?: break
                        if (!ch.pressed) break
                        if ((ch.position - down.position).getDistance() > viewConfiguration.touchSlop) break
                    }
                    if (job.isActive) { job.cancel(); scope.launch { fill.snapTo(0f) } }
                }
            }
            .semantics { contentDescription = ModuleText.s(R.string.ui_topbar_module_a11y, module.localTitle) }
            .padding(start = 12.dp, end = 13.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Box(Modifier.size(8.dp).background(accent, CircleShape))
        Spacer(Modifier.width(7.dp))
        AnimatedContent(
            targetState = module.code.uppercase(),
            transitionSpec = {
                (slideInVertically(tween(WccMotion.CHIP_ROLL_MS, easing = WccMotion.Emphasized)) { it * 8 / 10 } + fadeIn(tween(WccMotion.CHIP_ROLL_MS)))
                    .togetherWith(slideOutVertically(tween(WccMotion.CHIP_ROLL_MS / 2)) { -it / 2 } + fadeOut(tween(WccMotion.CHIP_ROLL_MS / 2)))
            },
            label = "module_code",
        ) { code ->
            Text(code, style = type.chip.copy(fontWeight = FontWeight.Bold, letterSpacing = 0.5.sp), color = accent, maxLines = 1)
        }
    }
}

/**
 * The sync state and the factory health in one pill: "● Live | FH 100%". The FH part is left out when
 * the pill is not given room for it (a long state on a phone), so the state text stays whole.
 */
@Composable
private fun StatusPill(
    state: LiveBadgeState,
    health: FactoryHealthDto?,
    healthStale: Boolean,
    onClick: () -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val statusColor = when (state) {
        is LiveBadgeState.Live -> WccSuccess
        is LiveBadgeState.Syncing -> WccWarning
        is LiveBadgeState.Conflict -> WccWarning
        is LiveBadgeState.Kept -> WccSuccess          // CA-43: nothing wrong - the server has it
        is LiveBadgeState.Offline,
        is LiveBadgeState.OfflineUnsynced -> WccError
    }
    val pulseTarget = when (state) {
        is LiveBadgeState.Syncing -> 0.4f
        is LiveBadgeState.OfflineUnsynced -> 0.35f
        is LiveBadgeState.Conflict -> 0.4f
        is LiveBadgeState.Offline -> 0.55f
        else -> 1f
    }
    // CA-28: the pulse runs only in the states that pulse and is read only while drawing the dot.
    // CA-57: on the app's motion clock, so it rests with the rest of the app when idle
    val pulse: State<Float> = if (pulseTarget != 1f) {
        com.example.wcc_companion_app.ui.perf.motionPingPong(
            1f, pulseTarget, if (state is LiveBadgeState.OfflineUnsynced) 550 else 700, FastOutSlowInEasing
        )
    } else {
        remember { mutableFloatStateOf(1f) }
    }
    val label = when (state) {
        is LiveBadgeState.Live -> stringResource(R.string.badge_live)
        is LiveBadgeState.Syncing -> stringResource(R.string.badge_syncing)
        is LiveBadgeState.Conflict -> stringResource(R.string.badge_conflict, state.count)
        is LiveBadgeState.Kept -> stringResource(R.string.ui_late_badge, state.count)
        is LiveBadgeState.OfflineUnsynced -> stringResource(R.string.badge_offline_unsynced, offlineLabel(state.reason), state.count)
        is LiveBadgeState.Offline -> offlineLabel(state.reason)
    }
    // CA-78 (Redmi A5, 10 Dec): on a 360 dp phone even the smallest step cut "Offline · 2 unsynced" to "Offline · 2 u…" -
    // then the count alone, which still says what matters
    val shortLabel = when (state) {
        is LiveBadgeState.OfflineUnsynced -> "${offlineLabel(state.reason)} · ${state.count}"
        else -> label
    }
    var useShort by remember(label) { mutableStateOf(false) }
    val shape = RoundedCornerShape(18.dp)
    val a11y = buildString {
        append(label)
        if (health != null) append(". ").append(healthA11y(health))
    }

    androidx.compose.ui.layout.Layout(
        modifier = Modifier
            .height(36.dp)
            .glassControl(glass, shape)
            .clickable(indication = null, interactionSource = remember { MutableInteractionSource() }, onClick = onClick)
            .semantics(mergeDescendants = true) { role = Role.Button; contentDescription = a11y }
            .padding(horizontal = 13.dp),
        content = {
            Row(verticalAlignment = Alignment.CenterVertically) {
                if (state is LiveBadgeState.Syncing) {
                    SyncSpinIcon(statusColor)
                } else {
                    Box(Modifier.size(8.dp).drawBehind { drawCircle(statusColor.copy(alpha = pulse.value)) })
                }
                Spacer(Modifier.width(8.dp))
                // a long state ("Offline · 2 unsynced") steps down to fit, it doesn't lose its last word
                androidx.compose.foundation.text.BasicText(
                    text = if (useShort) shortLabel else label,
                    style = type.chip.copy(color = glass.text),
                    maxLines = 1,
                    softWrap = false,
                    overflow = TextOverflow.Ellipsis,
                    onTextLayout = { r -> if (!useShort && r.hasVisualOverflow && shortLabel != label) useShort = true },
                    autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
                        minFontSize = 10.sp, maxFontSize = type.chip.fontSize, stepSize = 0.5.sp
                    ),
                )
            }
            if (health != null) {
                val band = when {
                    health.isHealthy -> WccSuccess
                    health.isDegraded -> WccWarning
                    else -> WccError
                }
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Spacer(Modifier.width(8.dp))
                    Box(Modifier.width(1.dp).height(14.dp).background(glass.hairline))
                    Spacer(Modifier.width(8.dp))
                    Text(
                        ModuleText.s(R.string.ui_topbar_fh, healthPct(health)),
                        style = type.chip,
                        color = toneText(band, glass.isDark).copy(alpha = if (healthStale) 0.55f else 1f),
                        maxLines = 1,
                    )
                }
            }
        },
        measurePolicy = StatusPillPolicy,
    )
}

/**
 * The status pill's layout: the state part always, the FH part only whole and only while the state text
 * still fits beside it. Intrinsics are answered directly (never by measuring with an unbounded width,
 * whose "infinity minus something" is not a valid Constraints width - the 21 Oct launch crash).
 */
private val StatusPillPolicy = object : androidx.compose.ui.layout.MeasurePolicy {
    override fun androidx.compose.ui.layout.MeasureScope.measure(
        measurables: List<androidx.compose.ui.layout.Measurable>,
        constraints: androidx.compose.ui.unit.Constraints,
    ): androidx.compose.ui.layout.MeasureResult {
        val bounded = constraints.hasBoundedWidth
        val maxW = constraints.maxWidth
        val loose = constraints.copy(minWidth = 0, minHeight = 0)
        val main = measurables[0]
        val fh = measurables.getOrNull(1)
        val mainW = main.maxIntrinsicWidth(constraints.maxHeight)
        val fhW = fh?.maxIntrinsicWidth(constraints.maxHeight) ?: 0
        val withFh = fh != null && (!bounded || mainW + fhW <= maxW)
        val mp = main.measure(loose.copy(maxWidth = if (withFh && bounded) mainW.coerceAtMost(maxW) else maxW))
        val fp = if (withFh) fh!!.measure(
            loose.copy(maxWidth = if (bounded) (maxW - mp.width).coerceAtLeast(0) else androidx.compose.ui.unit.Constraints.Infinity)
        ) else null
        val w = (mp.width + (fp?.width ?: 0)).coerceIn(constraints.minWidth, maxW)
        val h = maxOf(mp.height, fp?.height ?: 0).coerceIn(constraints.minHeight, constraints.maxHeight)
        return layout(w, h) {
            mp.placeRelative(0, (h - mp.height) / 2)
            fp?.placeRelative(mp.width, (h - fp.height) / 2)
        }
    }

    override fun androidx.compose.ui.layout.IntrinsicMeasureScope.maxIntrinsicWidth(
        measurables: List<androidx.compose.ui.layout.IntrinsicMeasurable>, height: Int,
    ): Int = measurables.sumOf { it.maxIntrinsicWidth(height) }

    override fun androidx.compose.ui.layout.IntrinsicMeasureScope.minIntrinsicWidth(
        measurables: List<androidx.compose.ui.layout.IntrinsicMeasurable>, height: Int,
    ): Int = measurables.firstOrNull()?.minIntrinsicWidth(height) ?: 0

    override fun androidx.compose.ui.layout.IntrinsicMeasureScope.maxIntrinsicHeight(
        measurables: List<androidx.compose.ui.layout.IntrinsicMeasurable>, width: Int,
    ): Int = measurables.maxOfOrNull { it.maxIntrinsicHeight(width) } ?: 0

    override fun androidx.compose.ui.layout.IntrinsicMeasureScope.minIntrinsicHeight(
        measurables: List<androidx.compose.ui.layout.IntrinsicMeasurable>, width: Int,
    ): Int = measurables.maxOfOrNull { it.minIntrinsicHeight(width) } ?: 0
}

private fun healthPct(h: FactoryHealthDto): String =
    if (h.health_pct == h.health_pct.toLong().toDouble()) "${h.health_pct.toLong()}%" else "${"%.1f".format(h.health_pct)}%"

private fun healthA11y(h: FactoryHealthDto): String =
    ModuleText.s(R.string.ui_topbar_fh_a11y, healthPct(h), bandWord(h), h.down_machines, h.total_machines, h.live_tickets)

/** The health band in the app language for screen readers; an unknown band is read as the server sent it. */
private fun bandWord(h: FactoryHealthDto): String = when {
    h.isHealthy -> ModuleText.s(R.string.ui_topbar_band_healthy)
    h.isDegraded -> ModuleText.s(R.string.ui_topbar_band_degraded)
    h.isCritical -> ModuleText.s(R.string.ui_topbar_band_critical)
    else -> h.band
}

/** The 34-language picker; opened from Profile since CA-27. Lint 2026-10-23: the app's glass dialog. */
@Composable
internal fun LanguagePickerDialog(
    current: AppLocale,
    onDismiss: () -> Unit,
    onSelect: (AppLocale) -> Unit,
) {
    // Full 34-locale catalog (web SoT) — native labels, scrollable.
    val options = AppLocale.ALL
    val glass = LocalWccGlass.current
    val type = com.example.wcc_companion_app.ui.theme.LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    WccWindowDialog(
        onDismissRequest = onDismiss,
        properties = androidx.compose.ui.window.DialogProperties(usePlatformDefaultWidth = false)
    ) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 24.dp)
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(start = 20.dp, end = 20.dp, top = 22.dp, bottom = 16.dp)
        ) {
            Text(stringResource(R.string.language_picker_title), style = type.panelTitle, color = glass.text)
            Text(
                text = ModuleText.s(R.string.ui_langpicker_count, options.size),
                style = type.small,
                color = glass.text2,
                modifier = Modifier.padding(top = 4.dp, bottom = 12.dp)
            )
            // opens on the chosen language (a row above it stays in view), not on English at the top
            val listState = androidx.compose.foundation.lazy.rememberLazyListState(
                initialFirstVisibleItemIndex = (options.indexOf(current) - 1).coerceAtLeast(0)
            )
            androidx.compose.foundation.lazy.LazyColumn(
                state = listState,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(max = 440.dp),
                verticalArrangement = Arrangement.spacedBy(6.dp)
            ) {
                items(options.size) { i ->
                    val locale = options[i]
                    val selected = locale == current
                    val shape = RoundedCornerShape(16.dp)
                    Row(
                        modifier = Modifier
                            .fillMaxWidth()
                            .clip(shape)   // the press highlight follows the rounded row (CA-64)
                            .then(
                                if (selected) Modifier
                                    .background(primary.copy(alpha = if (glass.isDark) 0.18f else 0.10f), shape)
                                    .border(1.dp, primary.copy(alpha = 0.55f), shape)
                                else Modifier
                            )
                            .clickable { onSelect(locale) }
                            .padding(horizontal = 12.dp, vertical = 10.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(locale.chipCode, style = type.chip, color = if (selected) toneText(primary, glass.isDark) else glass.text3,
                            modifier = Modifier.width(44.dp))
                        Column(modifier = Modifier.weight(1f)) {
                            Text(text = locale.nativeLabel, style = type.cardTitleSmall, color = glass.text, maxLines = 1)
                            Text(
                                text = if (locale.isRtl) ModuleText.s(R.string.ui_langpicker_rtl, locale.englishLabel) else locale.englishLabel,
                                style = type.small,
                                color = glass.text2,
                                maxLines = 1
                            )
                        }
                        if (selected) Icon(Icons.Rounded.CheckCircle, contentDescription = null, tint = toneText(primary, glass.isDark),
                            modifier = Modifier.size(22.dp))
                    }
                }
            }
            WccPrimaryButton(
                label = ModuleText.s(R.string.ui_langpicker_ok),
                onClick = onDismiss,
                modifier = Modifier.fillMaxWidth().padding(top = 14.dp),
                height = 52.dp
            )
        }
    }
}

/** The Syncing spinner: composed only while syncing, turned in the draw phase (no per-frame recomposition). */
@Composable
private fun SyncSpinIcon(tint: Color) {
    val spin = rememberInfiniteTransition(label = "sync_spin").animateFloat(
        initialValue = 0f,
        targetValue = 360f,
        animationSpec = infiniteRepeatable(animation = tween(900, easing = LinearEasing), repeatMode = RepeatMode.Restart),
        label = "sync_rot"
    )
    Icon(
        imageVector = Icons.Rounded.Sync,
        contentDescription = null,
        tint = tint,
        modifier = Modifier
            .size(16.dp)
            .graphicsLayer { rotationZ = spin.value }
    )
}

@Composable
private fun offlineLabel(reason: OfflineReason): String = when (reason) {
    OfflineReason.CELLULAR -> stringResource(R.string.badge_off_plant)
    OfflineReason.PLANT_UNREACHABLE -> stringResource(R.string.badge_offline)
    OfflineReason.NO_NETWORK -> stringResource(R.string.badge_offline)
    OfflineReason.NOT_UPDATING -> stringResource(R.string.badge_not_updated)
}

/** A borderless glass button (help, theme): 40 dp, the icon in the secondary text colour. */
@Composable
private fun TopBarIcon(
    onClick: () -> Unit,
    contentDescription: String,
    content: @Composable () -> Unit
) {
    val glass = LocalWccGlass.current
    val interaction = remember { MutableInteractionSource() }
    Box(
        modifier = Modifier
            .size(40.dp)
            .pressScale(interaction)
            .glassControl(glass, CircleShape)
            .clickable(indication = null, interactionSource = interaction, onClick = onClick)
            .semantics { role = Role.Button; this.contentDescription = contentDescription },
        contentAlignment = Alignment.Center
    ) { content() }
}

/** The Profile button: the person's initials on the module's soft accent (a person icon until known). */
@Composable
private fun AvatarButton(initials: String?, onClick: () -> Unit, contentDescription: String) {
    val accent = MaterialTheme.colorScheme.primary
    val glass = LocalWccGlass.current
    val interaction = remember { MutableInteractionSource() }
    Box(
        modifier = Modifier
            .size(40.dp)
            .pressScale(interaction)
            .clip(CircleShape)
            .background(accent.copy(alpha = if (glass.isDark) 0.16f else 0.12f))
            .border(1.5.dp, accent.copy(alpha = 0.55f), CircleShape)
            .clickable(indication = null, interactionSource = interaction, onClick = onClick)
            .semantics { role = Role.Button; this.contentDescription = contentDescription },
        contentAlignment = Alignment.Center
    ) {
        if (initials.isNullOrBlank()) Icon(Icons.Rounded.Person, null, tint = accent, modifier = Modifier.size(22.dp))
        else Text(initials, style = LocalWccType.current.chip.copy(fontWeight = FontWeight.Bold), color = accent, maxLines = 1)
    }
}

/** "Technician 001" → "T1", "Anna Kovács" → "AK": the first character of the first two words (leading zeros skipped). */
internal fun initialsOf(name: String?): String? {
    val words = name?.trim()?.split(Regex("\\s+"))?.filter { it.isNotBlank() }.orEmpty()
    if (words.isEmpty()) return null
    val first = words[0].first().uppercaseChar()
    val second = words.getOrNull(1)?.let { w -> w.trimStart('0').ifEmpty { w }.first().uppercaseChar() }
    return if (second != null) "$first$second" else "$first"
}

/**
 * Which top-bar chips to show (pure, unit-tested): the first [required] always (module chip, sync badge);
 * every later one only whole, only while everything before it fitted. Widths and [available] in px.
 */
internal object TopBarFit {
    fun keep(widths: List<Int>, available: Int, gap: Int, required: Int): List<Boolean> {
        var used = 0
        var stopped = false
        return widths.mapIndexed { i, w ->
            val need = w + if (i == 0) 0 else gap
            when {
                i < required -> { used += need; true }
                !stopped && used + need <= available -> { used += need; true }
                else -> { stopped = true; false }
            }
        }
    }
}

/**
 * The top bar's chip group: lays its children out left to right [gap] apart and leaves out, from the end,
 * those that do not fit ([TopBarFit]). The required ones are measured with what is left, so on a very
 * narrow screen the sync badge ellipsizes instead of running under the buttons.
 */
@Composable
private fun TopBarChipRow(
    gap: androidx.compose.ui.unit.Dp,
    required: Int,
    modifier: Modifier = Modifier,
    content: @Composable () -> Unit,
) {
    androidx.compose.ui.layout.Layout(content = content, modifier = modifier) { measurables, constraints ->
        val gapPx = gap.roundToPx()
        val max = constraints.maxWidth
        val natural = measurables.map { it.maxIntrinsicWidth(constraints.maxHeight) }
        val keep = TopBarFit.keep(natural, max, gapPx, required)
        var used = 0
        val placeables = measurables.mapIndexedNotNull { i, m ->
            if (!keep[i]) return@mapIndexedNotNull null
            val lead = if (used == 0) 0 else gapPx
            val room = (max - used - lead).coerceAtLeast(0)
            val p = m.measure(androidx.compose.ui.unit.Constraints(maxWidth = room, maxHeight = constraints.maxHeight))
            used += lead + p.width
            p
        }
        val height = placeables.maxOfOrNull { it.height } ?: 0
        // fill the slot the Row gave us and start at its left: a layout narrower than its min width gets centred
        val width = if (constraints.hasBoundedWidth) maxOf(constraints.minWidth, used.coerceAtMost(max)) else used
        layout(width, height) {
            var x = 0
            placeables.forEach { p ->
                p.placeRelative(x, (height - p.height) / 2)
                x += p.width + gapPx
            }
        }
    }
}
