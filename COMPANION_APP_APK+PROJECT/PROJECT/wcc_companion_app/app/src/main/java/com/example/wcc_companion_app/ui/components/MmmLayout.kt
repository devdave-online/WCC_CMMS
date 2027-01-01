package com.example.wcc_companion_app.ui.components

import androidx.activity.compose.BackHandler
import androidx.compose.animation.*
import androidx.compose.animation.core.*
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.KeyboardArrowDown
import androidx.compose.material.icons.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.KeyboardArrowUp
import androidx.compose.material.icons.rounded.Refresh
import androidx.compose.material.icons.rounded.Swipe
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material.icons.rounded.SearchOff
import androidx.compose.material.icons.rounded.TaskAlt
import androidx.compose.material3.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.CompositingStrategy
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.theme.localTitle
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp
import androidx.compose.ui.zIndex
import com.example.wcc_companion_app.ui.modules.ModuleSwitchRules
import com.example.wcc_companion_app.ui.theme.WccError
import com.example.wcc_companion_app.ui.theme.WccModule
import com.example.wcc_companion_app.ui.theme.glassSurface
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlin.math.abs
import kotlin.math.roundToInt

data class MmmCategory(
    val id: String,
    val title: String,
    val icon: ImageVector,
    val description: String = "",
    val color: Color,
    /** CA-27: one live line under the title ("2 open · 1 escalated"), from data the rails already hold. */
    val live: String? = null,
)

enum class NavDepth {
    /** Panels reached off the ends of the category rail / depth axis. */
    MY_SHIFT, PROFILE, CATEGORY, ITEM, SEARCH;

    /** True for full-surface panels that own their own gestures (drag canvas disabled). */
    val isPanel: Boolean get() = this == PROFILE || this == MY_SHIFT || this == SEARCH
}

/** Idle coach lean direction (main menu only). Order is the cycle order. */
private enum class IdleCoachDir {
    LEFT, RIGHT, UP, DOWN
}

private const val NAV_WARN_DEBOUNCE_MS = 2_500L
/** The hold ring appears only after this, so an ordinary tap never flashes it. */
private const val HOLD_RING_DELAY_MS = 250L
/** How long the icon stays red after the shake (banner matches this). */
private const val WARN_RED_HOLD_MS = 2_200L
private const val IDLE_COACH_MS = 5_000L
private const val IDLE_LEAN_MS = 1_100
private const val IDLE_HOLD_MS = 400
private const val IDLE_GAP_MS = 320

/** Category focus scale range (original MMM feel). */
private const val CAT_SCALE_MAX = 1.5f
private const val CAT_SCALE_MIN = 0.8f
private const val CAT_DISC_BASE = 86f
/** Fixed vertical slot for the disc so growth is centered and never crops. */
private const val CAT_DISC_SLOT = CAT_DISC_BASE * CAT_SCALE_MAX // 129f

/**
 * Lets the host UI (top bar buttons) drive MM navigation from outside the gesture canvas.
 * Every gesture-reachable surface therefore also has a tap entry point, which is what
 * guarantees reachability regardless of orientation.
 */
@Stable
class MmmNavController {
    internal var requested by mutableStateOf<NavDepth?>(null)
        private set

    /** Jump category rail to this id (e.g. after scan → tickets). */
    internal var requestedCategoryId by mutableStateOf<String?>(null)
        private set

    /** Mirrors MmmLayout's live depth so host chrome (the top bar) can react to it. */
    var currentDepth by mutableStateOf(NavDepth.CATEGORY)
        internal set

    fun open(target: NavDepth) { requested = target }

    fun focusCategory(categoryId: String) {
        requestedCategoryId = categoryId
    }

    internal fun consume() { requested = null }

    internal fun consumeCategory() { requestedCategoryId = null }
}

@Composable
fun rememberMmmNavController(): MmmNavController = remember { MmmNavController() }

// ─────────────────────────────────────────────────────────────────────────────
// GESTURE TUNING — calibrated for gloved, industrial use.
//
// Why the rail used to bounce back and forth:
//   1. The snap spring ran at dampingRatio 0.85, which is UNDER-damped by definition:
//      the value overshoots the rest position and oscillates before settling. Android's
//      own default is Spring.DampingRatioNoBouncy (1.0) = critically damped, zero overshoot.
//   2. The commit threshold was spacing * 0.15 ≈ 24px ≈ 8.5dp on this device — which is
//      essentially Android's 8dp touch slop. Anything that registered as a drag at all
//      immediately flipped the index, so a gloved hand or machine vibration re-triggered it.
//
// References: Android ViewConfiguration (touch slop 8dp, minimum fling velocity 50dp/s);
// Compose spring defaults; Material motion (~300ms transitions, >400ms reads sluggish);
// industrial-HMI guidance to *lower* sensitivity to imprecise gloved input, not raise it.
// ─────────────────────────────────────────────────────────────────────────────

/**
 * The rail moves at 35% of finger travel instead of 1:1. This is the single biggest
 * anti-wobble lever: with 1:1 tracking every tremor, glove slip or machine vibration
 * moved the carousel by the same number of pixels, so the whole rail visibly shook.
 *
 * Tuned on the floor: 1.0 -> 0.45 -> 0.35, the last step being a further ~1.3x slowdown
 * to reach the agreed visual sweet spot.
 */
private const val DRAG_RESISTANCE = 0.35f

/**
 * Dead-zone before the rail moves at all. Android's touch slop (8dp) only decides
 * "is this a drag" — it is far too small to absorb a gloved hand on a vibrating machine,
 * so nothing moves until the finger has clearly committed.
 */
private const val DRAG_ACTIVATION_DP = 16f


/**
 * Deliberate-flick threshold. Android's 50dp/s minimum fling is tuned for a bare
 * fingertip on a handheld; on the floor that fires on accidental twitches, so this sits
 * well above it and only a real flick counts.
 */
private const val FLING_DP_PER_SECOND = 200f


/**
 * Decides the index to settle on.
 *
 * Settles on whichever item is ACTUALLY NEAREST the rail's resting position — the exact
 * same rounding the focus ring uses — so you always land on the icon that was
 * highlighted, no matter how far you dragged.
 *
 * This previously returned only `startIndex ± 1`. A long swipe that visually travelled
 * past two icons therefore left the rail sitting on start+2 while the snap target was
 * computed as start+1, and the menu animated *backwards* onto the icon you had already
 * scrolled past. Rounding to nearest removes the ±1 clamp entirely.
 *
 * Nearest-rounding also subsumes the old positional commit threshold: rounding flips at
 * exactly half an item, which is the same 0.5 rule, so there is no separate constant.
 */
private fun resolveTargetIndex(
    startIndex: Int,
    currentScroll: Float,
    spacing: Float,
    velocityDpPerSecond: Float,
    lastIndex: Int
): Int {
    val nearest = (currentScroll / spacing).roundToInt()

    // A fast flick that didn't travel far enough to change the nearest item still
    // advances one step. Guarded on `nearest == startIndex` so a long fast swipe isn't
    // pushed a further step past the icon it already landed on.
    val target = if (nearest == startIndex && abs(velocityDpPerSecond) >= FLING_DP_PER_SECOND) {
        if (velocityDpPerSecond > 0) startIndex + 1 else startIndex - 1
    } else {
        nearest
    }
    return target.coerceIn(0, lastIndex.coerceAtLeast(0))
}

/**
 * The width of one item card's slot on the rail (CA-23): 320 dp on a phone in portrait, wider on a
 * tablet. Item cards size themselves with this instead of a fixed 320 dp.
 */
val LocalMmmItemWidth = compositionLocalOf { 320.dp }

/** The rail's item geometry (CA-23) - pure, so it is unit-tested. All values in dp. */
internal object MmmGeometry {
    /**
     * The card slot along the rail. Portrait: a phone keeps 320 (its card is 304, so the next one peeks in);
     * a tablet gets the CA-27 "Wide card" slot, 590 on an 800 dp Galaxy Tab 11 (card 540), never under 320.
     * Landscape stacks the cards 172 apart on a phone, 224 on a tablet (CA-27 prototype).
     */
    fun itemSpacing(isLandscape: Boolean, screenWidthDp: Float, isTablet: Boolean = !isLandscape && screenWidthDp >= 600f): Float = when {
        isLandscape -> if (isTablet) 224f else 172f
        !isTablet -> 320f
        else -> (screenWidthDp * 0.7375f).coerceIn(320f, 590f)
    }

    /** Landscape: where the card's slot starts (after the shrunken rail) and its right margin. */
    const val LANDSCAPE_INSET = 112f
    const val LANDSCAPE_RIGHT = 24f

    /** A rail position taken at one spacing, as the same ITEM at another (rotation: 320 -> 180). */
    fun convertScroll(value: Float, fromSpacing: Float, toSpacing: Float): Float =
        if (fromSpacing <= 0f) 0f else (value / fromSpacing).roundToInt() * toSpacing

    /** Landscape: the focused card's centre - in the band under the filter bar (~120) or the top bar (~56). */
    fun landscapeCenter(hasFilter: Boolean, screenHeightDp: Float): Float =
        ((if (hasFilter) 120f else 56f) + screenHeightDp) / 2f

    /**
     * CA-92 (Redmi A5 landscape, 11 Dec): the card above the focused one reached into the top bar, its title over the
     * Live pill (CA-86 did this for the icons). A card is whole while its top edge is below [barBottomDp] and gone once
     * its centre reaches it.
     */
    fun underBarAlpha(centreDp: Float, halfHeightDp: Float, barBottomDp: Float): Float =
        if (halfHeightDp <= 0f) 1f else ((centreDp - barBottomDp) / halfHeightDp).coerceIn(0f, 1f)
}

@Composable
fun <T> MmmLayout(
    isDark: Boolean,
    categories: List<MmmCategory>,
    itemsProvider: (MmmCategory) -> List<T>,
    itemContent: @Composable (T, Boolean) -> Unit,
    onItemSelected: (T) -> Unit,
    onRefresh: () -> Unit = {},
    onLogout: () -> Unit = {},
    snackbarHostState: SnackbarHostState = remember { SnackbarHostState() },
    // Rail-end panels. Supplied as slots so MmmLayout stays generic over T while the
    // caller injects real data. Each receives an onClose callback (tap affordance).
    myShiftContent: @Composable (onClose: () -> Unit) -> Unit = {},
    searchContent: @Composable (onClose: () -> Unit) -> Unit = {},
    /**
     * Optional chrome above the item carousel (search / filter chips).
     * Host decides per category — Equipment / Toolings / Inventory show a filter bar;
     * Tickets / WOs / History leave this empty.
     */
    itemFilterBar: @Composable (MmmCategory) -> Unit = {},
    /**
     * When false, portrait item band starts higher (no reserved search-strip gap).
     * True only for Equipment / Toolings / Inventory.
     */
    hasItemFilterBar: (MmmCategory) -> Boolean = { false },
    /** CA-109: which list the filter shows. When it changes, the rail starts again at the first card. */
    itemsKey: Any? = null,
    // Lets the host drive navigation from the top bar (e.g. avatar -> Profile).
    navController: MmmNavController? = null,
    /**
     * Shared ProfileViewModel from the host (MainMmmScreen). Required so Profile and
     * My Shift always hit the same GET /me user — never a second orphan ViewModel.
     */
    profileViewModel: com.example.wcc_companion_app.ui.profile.ProfileViewModel? = null,
    /** Cold-start rail restore from prefs (category id, e.g. "tickets"). */
    initialCategoryId: String? = null,
    /** Persist last focused category when the rail settles. */
    onCategorySettled: (categoryId: String) -> Unit = {},
    /**
     * Holding any main-menu icon for [HOLD_TO_TRIGGER_MS] opens this module knob (DR-01).
     * Null = holds do nothing. The finger that completed the hold keeps steering the knob.
     */
    moduleKnob: ModuleKnobState? = null,
    /** The module the app is in — its sound ticks the 3-2-1 counter. */
    currentModule: WccModule = WccModule.DEFAULT,
    /** What draws behind the menu (the host's module background; CMMS keeps the XMB waves). */
    background: @Composable () -> Unit = { WccWaveBackground(isDark) },
    /** CA-19: Profile's access card for PPR / PPCL (null elsewhere), refreshed when Profile opens. */
    profileModuleAccess: com.example.wcc_companion_app.ui.modules.ModuleAccessView? = null,
    onProfileOpened: () -> Unit = {},
    /** CA-04: unsent work for the sign-out warning, and its "Sync now". */
    profileUnsentCount: suspend () -> Int = { 0 },
    /** CA-93: the sign-out dialog says a paired phone's pairing ends */
    profileIsPaired: () -> Boolean = { false },
    onProfileSyncNow: () -> Unit = {},
    /**
     * CA-27: the menu "assembles" (cold start, after sign-in, after a module change): 0..1, read only in
     * the per-disc graphicsLayer. The host runs it and shares it with the top bar; 1 = at rest.
     */
    introProgress: () -> Float = { 1f },
    /** CA-27: Profile's language row (the language moved there from the top bar). */
    profileLocale: com.example.wcc_companion_app.data.locale.AppLocale = com.example.wcc_companion_app.data.locale.AppLocale.ENGLISH,
    onProfileLocaleSelected: (com.example.wcc_companion_app.data.locale.AppLocale) -> Unit = {},
    /** CA-12: Profile's "Pair this phone" row (hidden when null). */
    onProfilePairPhone: (() -> Unit)? = null,
) {
    var depth by rememberSaveable { mutableStateOf(NavDepth.CATEGORY) }
    var isRefreshing by remember { mutableStateOf(false) }
    
    val scope = rememberCoroutineScope()
    val configuration = LocalConfiguration.current
    val haptic = LocalHapticFeedback.current
    val context = LocalContext.current
    val isLandscape = configuration.orientation == android.content.res.Configuration.ORIENTATION_LANDSCAPE
    val screenWidth = configuration.screenWidthDp.dp
    val screenHeight = configuration.screenHeightDp.dp
    val navSwipeWarn = androidx.compose.ui.res.stringResource(
        com.example.wcc_companion_app.R.string.nav_swipe_warn
    )

    // Debounce main-menu swipe WARN so rapid re-taps don't spam.
    var lastNavWarnAtMs by remember { mutableLongStateOf(0L) }
    var previousDepth by remember { mutableStateOf(depth) }
    /** Which category icon is shaking/red after a dead open-tap. */
    var warnIconIndex by remember { mutableIntStateOf(-1) }
    var warnBannerVisible by remember { mutableStateOf(false) }
    val warnShake = remember { Animatable(0f) }
    // One tick per index cross while dragging (not per pixel).
    var lastHapticCatIndex by remember { mutableIntStateOf(-1) }
    var lastHapticItemIndex by remember { mutableIntStateOf(-1) }

    // ── Hold an icon → module knob (DR-01): the held icon drains a ring like Profile's ──
    var holdIndex by remember { mutableIntStateOf(-1) }
    val holdProgress = remember { Animatable(1f) }
    // the second (favourite) counter after 3 s, and who it changes to
    var holdFavourite by remember { mutableStateOf<WccModule?>(null) }
    val fastProgress = remember { Animatable(0f) }

    // ── Idle coach: 5s quiet on main menu → lean + arrow L→R→U→D ──
    var lastInteractionMs by remember { mutableLongStateOf(System.currentTimeMillis()) }
    var coachActive by remember { mutableStateOf(false) }
    var coachDir by remember { mutableStateOf(IdleCoachDir.LEFT) }
    val coachTilt = remember { Animatable(0f) }      // rotationZ degrees
    val coachNudgeX = remember { Animatable(0f) }    // px
    val coachNudgeY = remember { Animatable(0f) }
    val coachArrowAlpha = remember { Animatable(0f) }

    fun bumpIdle() {
        lastInteractionMs = System.currentTimeMillis()
        coachActive = false
        scope.launch {
            coachTilt.snapTo(0f)
            coachNudgeX.snapTo(0f)
            coachNudgeY.snapTo(0f)
            coachArrowAlpha.snapTo(0f)
        }
    }

    /**
     * How long nobody has touched the app. David (7 Dec): a touch ANYWHERE counts (an empty spot, the top bar), not
     * only the menu's own gestures - a tap on an empty spot used to leave the hint playing.
     */
    fun quietMs(): Long = minOf(
        System.currentTimeMillis() - lastInteractionMs,
        android.os.SystemClock.uptimeMillis() - com.example.wcc_companion_app.ui.perf.MotionIdle.touchStamp()
    )

    fun isStillIdle(): Boolean {
        if (depth != NavDepth.CATEGORY) return false
        if (warnBannerVisible || warnIconIndex >= 0) return false
        return quietMs() >= IDLE_COACH_MS
    }

    /** Waits [ms] but gives up (false) as soon as the app is touched, so a playing hint stops at once. */
    suspend fun quietDelay(ms: Long): Boolean {
        val end = System.currentTimeMillis() + ms
        while (true) {
            val left = end - System.currentTimeMillis()
            if (left <= 0L) return true
            delay(minOf(left, 100L))
            if (!isStillIdle()) return false
        }
    }

    /**
     * Red shake + mid banner share one lifetime: banner stays while the icon is red.
     * Total ≈ shake (~450ms) + hold (WARN_RED_HOLD_MS).
     */
    LaunchedEffect(warnIconIndex) {
        if (warnIconIndex < 0) {
            warnShake.snapTo(0f)
            warnBannerVisible = false
            return@LaunchedEffect
        }
        bumpIdle()
        warnBannerVisible = true
        try {
            repeat(5) {
                warnShake.animateTo(14f, animationSpec = tween(45, easing = LinearEasing))
                warnShake.animateTo(-14f, animationSpec = tween(45, easing = LinearEasing))
            }
            warnShake.animateTo(0f, animationSpec = tween(50, easing = LinearEasing))
            // Keep red (and banner) for the same window
            delay(WARN_RED_HOLD_MS)
        } finally {
            warnBannerVisible = false
            if (warnIconIndex >= 0) {
                warnIconIndex = -1
            }
        }
    }

    // Subtle haptic on every depth / panel navigation.
    LaunchedEffect(depth) {
        val prev = previousDepth
        if (prev != depth) {
            bumpIdle()
            WccHaptics.navigate(haptic, context)
            previousDepth = depth
        }
    }

    // Idle coach loop — only main menu, pauses during red warn.
    LaunchedEffect(depth) {
        coachActive = false
        coachTilt.snapTo(0f)
        coachNudgeX.snapTo(0f)
        coachNudgeY.snapTo(0f)
        coachArrowAlpha.snapTo(0f)
        if (depth != NavDepth.CATEGORY) return@LaunchedEffect

        while (true) {
            // Wait until 5s idle
            while (true) {
                val remaining = IDLE_COACH_MS - quietMs()
                if (remaining <= 0L && depth == NavDepth.CATEGORY &&
                    !warnBannerVisible && warnIconIndex < 0
                ) break
                delay(remaining.coerceIn(80L, IDLE_COACH_MS))
                if (depth != NavDepth.CATEGORY) return@LaunchedEffect
            }
            if (!isStillIdle()) continue
            // CA-57: no hint once the app's motion has stopped (until the next touch); until then it runs at the
            // idle frame rate, like everything else that moves while nobody touches the phone
            if (com.example.wcc_companion_app.ui.perf.MotionIdle.resting()) {
                com.example.wcc_companion_app.ui.perf.MotionIdle.awaitTouch()
                lastInteractionMs = System.currentTimeMillis()   // the waking touch starts a fresh 5 s, not a hint at once
                continue
            }

            coachActive = true
            kotlinx.coroutines.withContext(com.example.wcc_companion_app.ui.perf.ThrottledFrameClock.around(coroutineContext)) {
            for (dir in IdleCoachDir.entries) {
                if (!isStillIdle() || com.example.wcc_companion_app.ui.perf.MotionIdle.resting()) break
                coachDir = dir
                val (tilt, nx, ny) = when (dir) {
                    IdleCoachDir.LEFT -> Triple(-14f, -18f, 0f)
                    IdleCoachDir.RIGHT -> Triple(14f, 18f, 0f)
                    IdleCoachDir.UP -> Triple(-6f, 0f, -18f)
                    IdleCoachDir.DOWN -> Triple(6f, 0f, 18f)
                }
                val ease = tween<Float>(IDLE_LEAN_MS, easing = FastOutSlowInEasing)
                // Lean in
                launch { coachTilt.animateTo(tilt, ease) }
                launch { coachNudgeX.animateTo(nx, ease) }
                launch { coachNudgeY.animateTo(ny, ease) }
                coachArrowAlpha.animateTo(0.55f, tween(400, easing = FastOutSlowInEasing))
                if (!quietDelay(IDLE_LEAN_MS.toLong() + IDLE_HOLD_MS)) break   // a touch: snap back now (below)
                // Settle
                val settle = tween<Float>(420, easing = FastOutSlowInEasing)
                launch { coachTilt.animateTo(0f, settle) }
                launch { coachNudgeX.animateTo(0f, settle) }
                launch { coachNudgeY.animateTo(0f, settle) }
                coachArrowAlpha.animateTo(0f, tween(280))
                if (!quietDelay(420L + IDLE_GAP_MS)) break
            }
            }
            coachActive = false
            coachTilt.snapTo(0f)
            coachNudgeX.snapTo(0f)
            coachNudgeY.snapTo(0f)
            coachArrowAlpha.snapTo(0f)
            // After a full cycle, require another full 5s idle (bump clock to "now")
            // so we don't immediately re-fire.
            if (isStillIdle()) {
                lastInteractionMs = System.currentTimeMillis()
            }
        }
    }
    
    // Core Scrolling State (Survives Rotation)
    val savedCategoryScroll = rememberSaveable { mutableFloatStateOf(0f) }
    val savedItemScroll = rememberSaveable { mutableFloatStateOf(0f) }
    var didRestoreLastRail by rememberSaveable { mutableStateOf(false) }
    var railPersistReady by remember { mutableStateOf(false) }
    
    val categorySpacing = 160f
    // Portrait cards grow with the screen - a tablet gets "the same layout, roomier" (CA-23); a phone
    // (411 dp wide) keeps exactly 320. Landscape stacks the cards vertically 180 apart, as before.
    val isTablet = configuration.smallestScreenWidthDp >= 600
    val itemSpacing = MmmGeometry.itemSpacing(isLandscape, screenWidth.value, isTablet)   // phone 320 / 172, Galaxy Tab 11 590 / 224
    // The item position is dp along the rail, so it is only meaningful with the spacing it was taken
    // at. Rotating changes the spacing (320 -> 180) and used to land on the NEXT item (CA-23): keep the
    // spacing with the saved position and convert by item index.
    val savedItemSpacing = rememberSaveable { mutableFloatStateOf(itemSpacing) }

    val categoryScroll = remember { Animatable(savedCategoryScroll.floatValue) }
    val itemScroll = remember {
        Animatable(MmmGeometry.convertScroll(savedItemScroll.floatValue, savedItemSpacing.floatValue, itemSpacing))
    }
    var itemScrollSpacing by remember { mutableFloatStateOf(itemSpacing) }   // the units itemScroll is in now
    LaunchedEffect(itemSpacing) {
        if (itemScrollSpacing != itemSpacing) {          // changed without a rebuild (window resize)
            itemScroll.snapTo(MmmGeometry.convertScroll(itemScroll.value, itemScrollSpacing, itemSpacing))
            itemScrollSpacing = itemSpacing
        }
        savedItemScroll.floatValue = itemScroll.value
        savedItemSpacing.floatValue = itemSpacing
    }

    // Cold start: restore last rail from prefs once (SavedState already covers rotation).
    LaunchedEffect(categories, initialCategoryId) {
        if (!didRestoreLastRail) {
            didRestoreLastRail = true
            if (savedCategoryScroll.floatValue == 0f && !initialCategoryId.isNullOrBlank()) {
                val idx = categories.indexOfFirst { it.id == initialCategoryId }
                if (idx > 0) {
                    val target = idx * categorySpacing
                    categoryScroll.snapTo(target)
                    savedCategoryScroll.floatValue = target
                }
            }
        }
        railPersistReady = true
    }
    
    // Focused Indices
    // Focus always lands on the NEAREST icon — plain rounding, no lag.
    //
    // An earlier version deliberately lagged this (only flipping at 65% of the way across)
    // to stop the focus ring oscillating at the midpoint. That fixed the flicker but broke
    // the more important expectation: the highlighted icon must be the one nearest centre.
    // Wobble is now prevented upstream instead — dead-zone, drag resistance and a
    // critically damped spring mean the rail no longer hovers on a boundary at all.
    val focusedCategoryIndex = remember {
        derivedStateOf {
            (categoryScroll.value / categorySpacing)
                .roundToInt()
                .coerceIn(0, (categories.size - 1).coerceAtLeast(0))
        }
    }
    
    val currentCategory = categories.getOrNull(focusedCategoryIndex.value) ?: categories.first()
    val items = itemsProvider(currentCategory)
    
    // CA-109: another list was picked (All / Mine / Later) - its first card, not the place in the list before.
    // Stands before the slide-back below, which then finds nothing to do.
    var shownItemsKey by remember { mutableStateOf(itemsKey) }
    LaunchedEffect(itemsKey) {
        if (shownItemsKey != itemsKey) {
            shownItemsKey = itemsKey
            itemScroll.snapTo(0f)
            savedItemScroll.floatValue = 0f
        }
    }

    // CA-67 (Redmi, 11 Dec): the focused card went away (a refused checklist registered again, a ticket closed
    // elsewhere) - the rail stayed past its last card and showed nothing; it slides back to the last one
    LaunchedEffect(items.size, itemSpacing) {
        val last = (items.size - 1) * itemSpacing
        if (items.isNotEmpty() && itemScroll.value > last + 1f) itemScroll.animateTo(last)
    }

    // CA-28: keyed on the size and spacing only - itemScroll.value as a key made the whole layout
    // recompose every scroll frame; the derived state below already tracks the scroll
    val focusedItemIndex = remember(items.size, itemSpacing) {
        derivedStateOf {
            if (items.isEmpty()) 0 else (itemScroll.value / itemSpacing).roundToInt().coerceIn(0, items.size - 1)
        }
    }
    
    // Smooth depth transitions.
    // The rail slides away along whichever axis the panel lives on, so the motion reads
    // the same in both orientations: MY_SHIFT sits before the rail START, SEARCH after
    // the rail END. Rail axis is X in portrait and Y in landscape.
    val warpOffsetY by animateDpAsState(
        targetValue = when (depth) {
            NavDepth.PROFILE -> if (isLandscape) 0.dp else (screenHeight / 2 + 100.dp)
            NavDepth.CATEGORY -> 0.dp
            NavDepth.ITEM -> if (isLandscape) 0.dp else -(screenHeight / 2 - 140.dp)
            NavDepth.MY_SHIFT -> if (isLandscape) (screenHeight / 2 + 100.dp) else 0.dp
            NavDepth.SEARCH -> if (isLandscape) -(screenHeight / 2 + 100.dp) else 0.dp
        },
        animationSpec = spring(dampingRatio = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_DAMPING, stiffness = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_STIFFNESS),
        label = "warp_y"
    )

    val warpOffsetX by animateDpAsState(
        targetValue = when (depth) {
            NavDepth.PROFILE -> if (isLandscape) -(screenWidth / 2 + 100.dp) else 0.dp
            NavDepth.CATEGORY -> 0.dp
            NavDepth.ITEM -> if (isLandscape) -(screenWidth / 2 - 140.dp) else 0.dp
            NavDepth.MY_SHIFT -> if (isLandscape) 0.dp else (screenWidth / 2 + 100.dp)
            NavDepth.SEARCH -> if (isLandscape) 0.dp else -(screenWidth / 2 + 100.dp)
        },
        animationSpec = spring(dampingRatio = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_DAMPING, stiffness = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_STIFFNESS),
        label = "warp_x"
    )
    
    val warpScale by animateFloatAsState(
        targetValue = if (depth == NavDepth.CATEGORY) 1f else 0.6f,
        animationSpec = spring(dampingRatio = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_DAMPING, stiffness = com.example.wcc_companion_app.ui.theme.WccMotion.WARP_STIFFNESS),
        label = "warp_scale"
    )

    // Gesture Accumulators
    var totalDragDepth by remember { mutableStateOf(0f) }
    var overscrollScroll by remember { mutableStateOf(0f) }

    // Drag start timestamp + density, used to derive fling velocity in dp/s on release.
    var dragStartMs by remember { mutableStateOf(0L) }
    val densityScale = androidx.compose.ui.platform.LocalDensity.current.density

    // Raw (undamped) finger travel along the rail, used only for the dead-zone test.
    var rawScrollTravel by remember { mutableStateOf(0f) }
    val activationPx = remember(densityScale) { DRAG_ACTIVATION_DP * densityScale }

    // Critically damped so it settles with NO overshoot, and deliberately slow: on a
    // shop floor a calm, readable settle beats a snappy one.
    val snapSpec = remember {
        spring<Float>(
            dampingRatio = Spring.DampingRatioNoBouncy,
            stiffness = Spring.StiffnessLow
        )
    }

    // Live snapshot of the focused category's items so the gesture detector does
    // NOT restart (and swallow an in-progress swipe) every time async data loads
    // or a refresh toggles. This is what made the first 2 categories feel sticky:
    // Tickets/Work Orders load asynchronously (size changes), the empty categories
    // never do. Reading through rememberUpdatedState keeps the detector alive.
    val currentItems by rememberUpdatedState(items)

    // ── BACK BUTTON HANDLER ──
    // Guaranteed escape hatch from EVERY surface, in either orientation, so a panel can
    // never trap the user if its exit gesture feels awkward on one axis.
    BackHandler(enabled = depth != NavDepth.CATEGORY) {
        depth = NavDepth.CATEGORY
    }

    // ── TAP-DRIVEN NAVIGATION (top bar) ──
    // Keep LaunchedEffect always composed (key on requested). Composing it only
    // inside `requested?.let { }` cancels the effect when consume() clears the
    // request and has caused profile-open races / crashes on some devices.
    val navRequest = navController?.requested
    LaunchedEffect(navRequest) {
        val target = navRequest ?: return@LaunchedEffect
        depth = target
        navController?.consume()
    }

    val catRequest = navController?.requestedCategoryId
    LaunchedEffect(catRequest) {
        val id = catRequest ?: return@LaunchedEffect
        val idx = categories.indexOfFirst { it.id == id }
        if (idx >= 0) {
            val target = idx * categorySpacing
            categoryScroll.snapTo(target)
            savedCategoryScroll.floatValue = target
            depth = NavDepth.CATEGORY
            onCategorySettled(id)
        }
        navController?.consumeCategory()
    }

    // Persist last focused rail for next cold start (after restore so we don't clobber prefs).
    LaunchedEffect(focusedCategoryIndex.value, railPersistReady) {
        if (!railPersistReady) return@LaunchedEffect
        val cat = categories.getOrNull(focusedCategoryIndex.value) ?: return@LaunchedEffect
        onCategorySettled(cat.id)
    }

    // Publish depth so the host can hide its chrome while a full-surface panel is open
    // (panels carry their own header + close button and would otherwise collide).
    LaunchedEffect(depth, navController) {
        navController?.currentDepth = depth
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .then(
                if (!depth.isPanel) {
                    Modifier.pointerInput(depth, isLandscape) {
                        detectDragGestures(
                            onDragStart = {
                                bumpIdle()
                                totalDragDepth = 0f
                                overscrollScroll = 0f
                                rawScrollTravel = 0f
                                dragStartMs = System.currentTimeMillis()
                                savedCategoryScroll.floatValue = categoryScroll.value
                                savedItemScroll.floatValue = itemScroll.value
                                lastHapticCatIndex = (categoryScroll.value / categorySpacing)
                                    .roundToInt()
                                    .coerceIn(0, (categories.size - 1).coerceAtLeast(0))
                                lastHapticItemIndex = if (currentItems.isEmpty()) {
                                    0
                                } else {
                                    (itemScroll.value / itemSpacing)
                                        .roundToInt()
                                        .coerceIn(0, currentItems.lastIndex)
                                }
                            },
                            onDrag = { change, dragAmount ->
                                change.consume()
                                // Any real finger motion resets idle coach
                                if (abs(dragAmount.x) + abs(dragAmount.y) > 0.5f) {
                                    lastInteractionMs = System.currentTimeMillis()
                                    if (coachActive) bumpIdle()
                                }

                                val rawScroll = if (isLandscape) dragAmount.y else dragAmount.x
                                val depthDrag = if (isLandscape) dragAmount.x else dragAmount.y

                                // Dead-zone, then resistance: the rail ignores small
                                // movement entirely and afterwards trails the finger at
                                // less than half speed, so tremor and vibration cannot
                                // shake it.
                                rawScrollTravel += rawScroll
                                val scrollDrag = if (abs(rawScrollTravel) < activationPx) {
                                    0f
                                } else {
                                    rawScroll * DRAG_RESISTANCE
                                }

                                if (scrollDrag != 0f && abs(rawScroll) > abs(depthDrag)) {
                                    // Scroll Drag — tick once each time focus index crosses
                                    scope.launch {
                                        if (depth == NavDepth.CATEGORY) {
                                            val newOffset = categoryScroll.value - scrollDrag
                                            if (newOffset < 0f) {
                                                overscrollScroll += scrollDrag
                                                categoryScroll.snapTo(0f)
                                            } else if (newOffset > (categories.size - 1) * categorySpacing) {
                                                overscrollScroll += scrollDrag
                                                categoryScroll.snapTo((categories.size - 1) * categorySpacing)
                                            } else {
                                                categoryScroll.snapTo(newOffset)
                                                overscrollScroll = 0f
                                            }
                                            val idx = (categoryScroll.value / categorySpacing)
                                                .roundToInt()
                                                .coerceIn(0, (categories.size - 1).coerceAtLeast(0))
                                            if (idx != lastHapticCatIndex) {
                                                lastHapticCatIndex = idx
                                                WccHaptics.navigate(haptic, context)
                                            }
                                        } else if (depth == NavDepth.ITEM && currentItems.isNotEmpty()) {
                                            val newOffset = itemScroll.value - scrollDrag
                                            if (newOffset < 0f) {
                                                overscrollScroll += scrollDrag
                                                itemScroll.snapTo(0f)
                                            } else if (newOffset > (currentItems.size - 1) * itemSpacing) {
                                                overscrollScroll += scrollDrag
                                                itemScroll.snapTo((currentItems.size - 1) * itemSpacing)
                                            } else {
                                                itemScroll.snapTo(newOffset)
                                                overscrollScroll = 0f
                                            }
                                            val idx = (itemScroll.value / itemSpacing)
                                                .roundToInt()
                                                .coerceIn(0, currentItems.lastIndex)
                                            if (idx != lastHapticItemIndex) {
                                                lastHapticItemIndex = idx
                                                WccHaptics.navigate(haptic, context)
                                            }
                                        }
                                    }
                                } else if (abs(depthDrag) > abs(rawScroll)) {
                                    // Depth Drag — only when the gesture is genuinely
                                    // perpendicular, so a rail drag sitting inside the
                                    // dead-zone can't leak into the depth accumulator.
                                    totalDragDepth += depthDrag
                                }
                            },
                            onDragEnd = {
                                // 1. Snap Scroll (With Momentum Threshold based on initial drag position)
                                // Fling velocity in dp/s, derived from how far the rail moved
                                // over how long the finger was down.
                                val elapsedSec =
                                    ((System.currentTimeMillis() - dragStartMs).coerceAtLeast(1L)) / 1000f

                                scope.launch {
                                    if (depth == NavDepth.CATEGORY) {
                                        val startIndex = (savedCategoryScroll.floatValue / categorySpacing).roundToInt()
                                        val delta = categoryScroll.value - savedCategoryScroll.floatValue
                                        val velocityDp = (delta / densityScale) / elapsedSec
                                        val targetIndex = resolveTargetIndex(
                                            startIndex = startIndex,
                                            currentScroll = categoryScroll.value,
                                            spacing = categorySpacing,
                                            velocityDpPerSecond = velocityDp,
                                            lastIndex = categories.size - 1
                                        )

                                        categoryScroll.animateTo(
                                            targetValue = targetIndex * categorySpacing,
                                            animationSpec = snapSpec
                                        )
                                        savedCategoryScroll.floatValue = targetIndex * categorySpacing
                                        // Subtle tick when the rail actually lands on a new category
                                        if (targetIndex != startIndex) {
                                            WccHaptics.navigate(haptic, context)
                                        }
                                    } else if (depth == NavDepth.ITEM && currentItems.isNotEmpty()) {
                                        val startIndex = (savedItemScroll.floatValue / itemSpacing).roundToInt()
                                        val delta = itemScroll.value - savedItemScroll.floatValue
                                        val velocityDp = (delta / densityScale) / elapsedSec
                                        val targetIndex = resolveTargetIndex(
                                            startIndex = startIndex,
                                            currentScroll = itemScroll.value,
                                            spacing = itemSpacing,
                                            velocityDpPerSecond = velocityDp,
                                            lastIndex = currentItems.size - 1
                                        )

                                        itemScroll.animateTo(
                                            targetValue = targetIndex * itemSpacing,
                                            animationSpec = snapSpec
                                        )
                                        savedItemScroll.floatValue = targetIndex * itemSpacing
                                        if (targetIndex != startIndex) {
                                            WccHaptics.navigate(haptic, context)
                                        }
                                    }
                                }

                                // 2. DEPTH AXIS — identical semantics in both orientations.
                                //    "in"  = portrait swipe UP    / landscape swipe LEFT
                                //    "out" = portrait swipe DOWN  / landscape swipe RIGHT
                                if (totalDragDepth < -150f) {
                                    if (depth == NavDepth.CATEGORY) {
                                        depth = NavDepth.ITEM
                                        scope.launch { itemScroll.snapTo(0f) }
                                    } else if (depth == NavDepth.ITEM && !isRefreshing) {
                                        // Deep-swipe inside a submenu refreshes it (both orientations).
                                        isRefreshing = true
                                        onRefresh()
                                        scope.launch { delay(1500); isRefreshing = false }
                                    }
                                } else if (totalDragDepth > 150f) {
                                    if (depth == NavDepth.ITEM) {
                                        depth = NavDepth.CATEGORY
                                    } else if (depth == NavDepth.CATEGORY) {
                                        // Pulling back out of the main menu opens Profile.
                                        depth = NavDepth.PROFILE
                                    }
                                }

                                // 3. RAIL-END OVERSCROLL — now active in BOTH orientations.
                                //    overscrollScroll is positive past the rail START and negative
                                //    past the rail END, whichever axis the rail is on:
                                //      portrait  : far-LEFT + swipe RIGHT -> MY_SHIFT
                                //                  far-RIGHT + swipe LEFT -> SEARCH
                                //      landscape : TOP + swipe DOWN       -> MY_SHIFT
                                //                  BOTTOM + swipe UP      -> SEARCH
                                if (depth == NavDepth.CATEGORY) {
                                    if (overscrollScroll > 80f && focusedCategoryIndex.value == 0) {
                                        depth = NavDepth.MY_SHIFT
                                    } else if (overscrollScroll < -80f && focusedCategoryIndex.value == categories.size - 1) {
                                        depth = NavDepth.SEARCH
                                    }
                                } else if (depth == NavDepth.ITEM) {
                                    val itemIdx = if (currentItems.isEmpty()) 0
                                                  else (itemScroll.value / itemSpacing).roundToInt().coerceIn(0, currentItems.size - 1)
                                    if (overscrollScroll < -80f && itemIdx == currentItems.size - 1 && !isRefreshing) {
                                        isRefreshing = true // Pulled past the end of the submenu list
                                        onRefresh()
                                        scope.launch { delay(1500); isRefreshing = false }
                                    }
                                }
                            }
                        )
                    }
                } else Modifier
            )
    ) {
        background()

        // Prefer host-injected ProfileViewModel (same instance as My Shift / MainMmmScreen).
        val resolvedProfileVm = profileViewModel
            ?: androidx.hilt.navigation.compose.hiltViewModel()
        val profileData by resolvedProfileVm.userProfile.collectAsState()
        val profileAchievements by resolvedProfileVm.achievements.collectAsState()
        val profileAchievementsError by resolvedProfileVm.achievementsError.collectAsState()
        val hapticsEnabled by resolvedProfileVm.hapticsEnabled.collectAsState()
        val soundEnabled by resolvedProfileVm.soundEnabled.collectAsState()
        val knobOnLeft by resolvedProfileVm.knobOnLeft.collectAsState()
        val biometricLockEnabled by resolvedProfileVm.biometricLockEnabled.collectAsState()
        val biometricAvailable = remember(context) {
            com.example.wcc_companion_app.data.security.DeviceBiometricLock.canAuthenticate(context)
        }
        val biometricStatusLabel = remember(context) {
            com.example.wcc_companion_app.data.security.DeviceBiometricLock.statusLabel(context)
        }

        // Re-fetch GET /me whenever Profile opens (same request My Shift uses).
        androidx.compose.runtime.LaunchedEffect(depth) {
            if (depth == NavDepth.PROFILE || depth == NavDepth.MY_SHIFT) {
                resolvedProfileVm.refresh()
            }
            if (depth == NavDepth.PROFILE) onProfileOpened()
        }

        // Profile enter/exit:
        //  - portrait: still from top (depth swipe is vertical "out")
        //  - landscape: swipe RIGHT opens Profile → slide in from LEFT;
        //               swipe LEFT closes → slide out to the left
        AnimatedVisibility(
            visible = depth == NavDepth.PROFILE,
            // CA-27 "Polished": 340 ms emphasized in, 240 ms out
            enter = fadeIn(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS)) + (
                if (isLandscape) slideInHorizontally(animationSpec = tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized)) { -it }
                else slideInVertically(animationSpec = tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized)) { -it }
            ),
            exit = fadeOut(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS)) + (
                if (isLandscape) slideOutHorizontally(animationSpec = tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel)) { -it }
                else slideOutVertically(animationSpec = tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel)) { -it }
            ),
            modifier = Modifier.fillMaxSize()
        ) {
            com.example.wcc_companion_app.ui.profile.UserProfileView(
                profileData = profileData,
                achievements = profileAchievements,
                achievementsError = profileAchievementsError,
                onExitProfile = { depth = NavDepth.CATEGORY },
                onLogout = onLogout,
                hapticsEnabled = hapticsEnabled,
                onHapticsEnabledChange = { resolvedProfileVm.setHapticsEnabled(it) },
                soundEnabled = soundEnabled,
                onSoundEnabledChange = { resolvedProfileVm.setSoundEnabled(it) },
                knobOnLeft = knobOnLeft,
                onKnobOnLeftChange = { resolvedProfileVm.setKnobOnLeft(it) },
                biometricLockEnabled = biometricLockEnabled,
                biometricAvailable = biometricAvailable,
                biometricStatusLabel = biometricStatusLabel,
                onBiometricLockEnabledChange = { enable ->
                    if (!enable) {
                        resolvedProfileVm.setBiometricLockEnabled(false)
                    } else {
                        // Prove biometrics work on this device before enabling (local only).
                        val act = context as? androidx.fragment.app.FragmentActivity
                        if (act != null && biometricAvailable) {
                            com.example.wcc_companion_app.data.security.DeviceBiometricLock.prompt(
                                activity = act,
                                title = com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_lock_enable_title),
                                subtitle = com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_lock_enable_sub),
                                onSuccess = {
                                    resolvedProfileVm.setBiometricLockEnabled(true)
                                    com.example.wcc_companion_app.data.security.DeviceBiometricLock
                                        .markUnlocked()
                                },
                            )
                        }
                    }
                },
                onOpenMyWork = { depth = NavDepth.MY_SHIFT },
                moduleAccess = profileModuleAccess,
                unsentCount = profileUnsentCount,
                isPaired = profileIsPaired,
                onSyncNow = onProfileSyncNow,
                currentLocale = profileLocale,
                onLocaleSelected = onProfileLocaleSelected,
                onPairPhone = onProfilePairPhone,
            )
        }

        // ── RAIL-START PANEL: MY SHIFT ──
        // Slides in from the rail START, so from the left in portrait and from the top
        // in landscape — matching the direction the user overscrolled from.
        AnimatedVisibility(
            visible = depth == NavDepth.MY_SHIFT,
            enter = fadeIn(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS)) + (if (isLandscape) slideInVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized), initialOffsetY = { -it })
                                          else slideInHorizontally(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized), initialOffsetX = { -it })),
            exit = fadeOut(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS)) + (if (isLandscape) slideOutVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel), targetOffsetY = { -it })
                                          else slideOutHorizontally(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel), targetOffsetX = { -it })),
            modifier = Modifier.fillMaxSize()
        ) {
            myShiftContent { depth = NavDepth.CATEGORY }
        }

        // ── RAIL-END PANEL: SEARCH & SCAN ──
        AnimatedVisibility(
            visible = depth == NavDepth.SEARCH,
            enter = fadeIn(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS)) + (if (isLandscape) slideInVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized), initialOffsetY = { it })
                                          else slideInHorizontally(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized), initialOffsetX = { it })),
            exit = fadeOut(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS)) + (if (isLandscape) slideOutVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel), targetOffsetY = { it })
                                          else slideOutHorizontally(tween(com.example.wcc_companion_app.ui.theme.WccMotion.PANEL_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel), targetOffsetX = { it })),
            modifier = Modifier.fillMaxSize()
        ) {
            searchContent { depth = NavDepth.CATEGORY }
        }

        AnimatedVisibility(
            visible = depth == NavDepth.ITEM,
            // CA-27 "Polished": the cards rise 24 dp while fading in (was a 600 ms fade + a third of the screen)
            enter = fadeIn(tween(com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_IN_MS)) + slideInVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_IN_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.Emphasized),
                initialOffsetY = { (com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_RISE_DP * densityScale).toInt() }),
            exit = fadeOut(tween(com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_OUT_MS)) + slideOutVertically(tween(com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_OUT_MS, easing = com.example.wcc_companion_app.ui.theme.WccMotion.EmphasizedAccel),
                targetOffsetY = { (com.example.wcc_companion_app.ui.theme.WccMotion.ITEMS_RISE_DP * 0.66f * densityScale).toInt() })
        ) {
            Box(modifier = Modifier.fillMaxSize()) {
                AnimatedVisibility(
                    visible = isRefreshing,
                    enter = fadeIn() + expandVertically(),
                    exit = fadeOut() + shrinkVertically(),
                    modifier = Modifier.align(if (isLandscape) Alignment.CenterEnd else Alignment.TopCenter).padding(if (isLandscape) PaddingValues(end = 40.dp) else PaddingValues(top = 80.dp))
                ) {
                    val rotation by rememberInfiniteTransition(label = "").animateFloat(
                        initialValue = 0f, targetValue = 360f,
                        animationSpec = infiniteRepeatable(tween(1000, easing = LinearEasing)), label = ""
                    )
                    Surface(
                        shape = CircleShape,
                        color = if (isDark) Color.Black.copy(alpha=0.6f) else Color.White.copy(alpha=0.6f),
                        border = BorderStroke(1.dp, MaterialTheme.colorScheme.primary.copy(alpha=0.5f))
                    ) {
                        Icon(
                            Icons.Rounded.Refresh,
                            contentDescription = com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_nav_refreshing),
                            tint = MaterialTheme.colorScheme.primary,
                            modifier = Modifier.padding(12.dp).rotate(rotation)
                        )
                    }
                }

                // Portrait chrome (M3-aligned):
                //  - Search bar lower under shrinked icons (not hugging the top bar)
                //  - M3 search height 56 dp; 8 dp gap to cards
                //  - Card fills remaining band; large orbiter docks at bottom (use all space)
                val hasFilter = hasItemFilterBar(currentCategory)
                val portraitSearchTop = 200.dp
                val portraitSearchHeight = 56.dp // Material 3 SearchBar
                val portraitItemTop = if (hasFilter) {
                    portraitSearchTop + portraitSearchHeight + 12.dp // ~268
                } else {
                    148.dp // under shrinked icons when no search strip
                }

                if (hasFilter) {
                    Box(
                        modifier = Modifier
                            .align(if (isLandscape) Alignment.TopStart else Alignment.TopCenter)
                            .zIndex(2f)
                            // landscape: below the top bar (status bar + 8 + 40 + 8 dp), not over its chips (CA-23)
                            .padding(top = if (isLandscape) 64.dp else portraitSearchTop)
                    ) {
                        itemFilterBar(currentCategory)
                    }
                }

                if (items.isEmpty()) {
                    val emptyGlass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
                    Box(
                        modifier = Modifier
                            .align(Alignment.Center)
                            .padding(horizontal = 48.dp)
                            .glassSurface(emptyGlass, RoundedCornerShape(24.dp), elevation = 8.dp)
                    ) {
                        val filtered = currentCategory.id in setOf("equipment", "toolings", "inventory")
                        Column(
                            horizontalAlignment = Alignment.CenterHorizontally,
                            modifier = Modifier.padding(horizontal = 28.dp, vertical = 24.dp)
                        ) {
                            com.example.wcc_companion_app.ui.components.WccIconTile(
                                if (filtered) Icons.Rounded.SearchOff
                                else Icons.Rounded.TaskAlt,
                                if (filtered) com.example.wcc_companion_app.ui.theme.WccStatus.Grey
                                else com.example.wcc_companion_app.ui.theme.WccStatus.Green,
                                size = 48.dp, glyph = 26.dp
                            )
                            Text(
                                if (filtered) com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_empty_filtered) else com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_empty_clear),
                                color = emptyGlass.text2,
                                style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.body,
                                textAlign = TextAlign.Center,
                                modifier = Modifier.padding(top = 14.dp)
                            )
                        }
                    }
                } else {
                    Surface(
                        modifier = Modifier.fillMaxSize(),
                        color = if (isDark) Color.Black.copy(alpha = 0.2f) else Color.White.copy(alpha = 0.15f)
                    ) {}

                    // Safe band under shrinked icons / search → above system nav bar.
                    // All portrait rails: TopCenter + fillMaxHeight so glass card can
                    // weight-fill under icons and orbiter docks above nav insets.
                    val stretchBand = !isLandscape
                    Box(
                        modifier = Modifier
                            .fillMaxSize()
                            .then(
                                if (isLandscape) Modifier
                                else Modifier
                                    .padding(top = portraitItemTop)
                                    .navigationBarsPadding()
                            )
                    ) {
                        // CA-92: where the chrome ends for a card - the top bar (~64 under the status bar), or the
                        // filter bar under it (~120)
                        val cardBarBottomDp = with(androidx.compose.ui.platform.LocalDensity.current) {
                            androidx.compose.foundation.layout.WindowInsets.statusBars.getTop(this).toDp().value
                        } + if (hasFilter) 120f else 64f
                        val focusIdx = focusedItemIndex.value
                        val composeFrom = (focusIdx - 2).coerceAtLeast(0)
                        val composeTo = (focusIdx + 2).coerceAtMost(items.lastIndex)
                        // CA-28: the scroll is read only in placement (offset) and the layer (scale / alpha),
                        // so swiping the cards no longer recomposes this layout every frame; and the key is
                        // OUTSIDE each card's box, so a step from one card to the next moves the four that
                        // stay instead of rebuilding all five.
                        for (index in composeFrom..composeTo) {
                          androidx.compose.runtime.key(index) {
                            val item = items[index]
                            val isFocused = focusIdx == index

                            // landscape: centred in the band under the chrome - the filter bar ends ~120 dp
                            // down (64 + 56), the top bar ~56 - not on the whole height, where the card met it
                            val landscapeCenter = MmmGeometry.landscapeCenter(hasFilter, screenHeight.value)

                            val landscapeRailInset = MmmGeometry.LANDSCAPE_INSET
                            val landscapeCardWidth = (screenWidth.value - (landscapeRailInset + MmmGeometry.LANDSCAPE_RIGHT))
                                .coerceAtLeast(280f)

                            val itemWidth = if (isLandscape) landscapeCardWidth.dp else itemSpacing.dp
                            // Landscape: the box is 92% of the screen tall with its card centred inside, so
                            // it is placed CENTRED on its slot. It used to start at the slot, which put the
                            // focused card at 0.96 H - 90 (low on a phone, near the bottom on a tablet).
                            val landscapeBoxHeight = screenHeight.value * 0.92f

                            // (the old `if (itemAlpha > 0.05f)` could never be false inside the ±2 window)
                                Box(
                                    modifier = Modifier
                                        .offset {
                                            val scrollOffset = if (isLandscape) landscapeCenter - (itemSpacing / 2) + (index * itemSpacing - itemScroll.value)
                                                               else (screenWidth.value / 2) - (itemSpacing / 2) + (index * itemSpacing - itemScroll.value)
                                            val xDp = if (isLandscape) landscapeRailInset else scrollOffset
                                            val yDp = if (isLandscape) scrollOffset + itemSpacing / 2f - landscapeBoxHeight / 2f else 0f
                                            IntOffset(xDp.dp.roundToPx(), yDp.dp.roundToPx())
                                        }
                                        .width(itemWidth)
                                        .then(
                                            if (isLandscape) {
                                                // Cap height so history/tall rows never paint under the
                                                // gesture nav bar (scale shrinks visual, not layout budget).
                                                Modifier
                                                    .height(landscapeBoxHeight.dp)
                                                    .navigationBarsPadding()
                                                    .wrapContentHeight(align = Alignment.CenterVertically)
                                            } else {
                                                Modifier.fillMaxHeight()
                                            }
                                        )
                                        .graphicsLayer {
                                            val distance = abs(itemScroll.value / itemSpacing - index)
                                            val itemScale = (1.0f - (distance * 0.15f)).coerceIn(0.7f, 1.0f)
                                            scaleX = itemScale
                                            scaleY = itemScale
                                            // CA-92: in landscape a card fades out as it slides under the top bar
                                            val underBar = if (!isLandscape) 1f else MmmGeometry.underBarAlpha(
                                                centreDp = landscapeCenter + (index * itemSpacing - itemScroll.value),
                                                halfHeightDp = size.height / density / 2f * itemScale,
                                                barBottomDp = cardBarBottomDp,
                                            )
                                            alpha = (1.0f - (distance * 0.3f)).coerceIn(0f, 1.0f) * underBar
                                            clip = isLandscape
                                        }
                                        .clickable(
                                            indication = null,
                                            interactionSource = remember { MutableInteractionSource() }
                                        ) {
                                            if (isFocused) {
                                                DetailOrigin.armFromFocused()   // CA-27: the sheet grows out of this card
                                                onItemSelected(item)
                                            } else {
                                                scope.launch { itemScroll.animateTo(index * itemSpacing) }
                                            }
                                        },
                                    contentAlignment = when {
                                        isLandscape -> Alignment.CenterStart
                                        stretchBand -> Alignment.TopCenter
                                        else -> Alignment.Center
                                    }
                                ) {
                                    CompositionLocalProvider(LocalMmmItemWidth provides itemWidth) {
                                        itemContent(item, isFocused)
                                    }
                                }
                          }
                        }
                    }
                }
            }
        }

        // Category rail (shrinks / slides when entering ITEM — old style, keep visible).
        // PERF: one shared breathe transition (was N infinite loops — one per category icon).
        // CA-28: a State, read only while drawing the disc - reading it here recomposed and re-measured
        // this whole layout every frame at rest, forever (and at full focus the disc is capped by its
        // 129 dp slot, so the breathe never even showed there).
        // CA-57: on the app's motion clock, so it rests with the rest of the app when idle
        val categoryBreathe = com.example.wcc_companion_app.ui.perf.motionPingPong(
            1f,
            1f + com.example.wcc_companion_app.ui.theme.WccMotion.BREATHE_AMP,
            com.example.wcc_companion_app.ui.theme.WccMotion.BREATHE_MS,
            FastOutSlowInEasing
        )
        val focusedCatIdx = focusedCategoryIndex.value

        Box(
            modifier = Modifier
                .fillMaxSize()
                // CA-28: read in placement, not composition (the depth spring ran ~150 full recompositions)
                .offset { IntOffset(warpOffsetX.roundToPx(), warpOffsetY.roundToPx()) }
                .graphicsLayer {
                    scaleX = warpScale
                    scaleY = warpScale
                    clip = false
                    // the module switcher owns the screen: the menu steps back behind it
                    alpha = if (moduleKnob?.isOpen == true) 0f else 1f
                }
        ) {
            // Virtualize category icons (±2).
            val catFrom = (focusedCatIdx - 2).coerceAtLeast(0)
            val catTo = (focusedCatIdx + 2).coerceAtMost(categories.lastIndex)

            // CA-28: everything that follows the rail's scroll is computed by these helpers, and they are
            // called ONLY from placement (offset {}), layer (graphicsLayer {}) and draw lambdas - never
            // during composition - so a category swipe redraws the discs instead of recomposing and
            // re-measuring this layout every frame.
            /** Disc [i]'s rail position in dp along the rail axis (same units as screenWidthDp / categorySpacing). */
            fun railOffsetDp(i: Int): Float = if (isLandscape) {
                (screenHeight.value / 2) - (categorySpacing / 2) + (i * categorySpacing - categoryScroll.value)
            } else {
                (screenWidth.value / 2) - (categorySpacing / 2) + (i * categorySpacing - categoryScroll.value)
            }
            fun railDistance(i: Int): Float = abs(categoryScroll.value / categorySpacing - i)
            fun railScale(i: Int): Float = (CAT_SCALE_MAX - (railDistance(i) * 0.5f)).coerceIn(CAT_SCALE_MIN, CAT_SCALE_MAX)
            fun railFocus(i: Int): Float = if (depth == NavDepth.CATEGORY) (1f - railDistance(i)).coerceIn(0f, 1f) else 0f
            // coachNudge* is in px — convert when placing the arrow.
            val density = androidx.compose.ui.platform.LocalDensity.current
            // CA-86 (Redmi A5 landscape, 10 Dec): a phone is ~360 dp tall in landscape, so the icon above the focused one
            // sat in the top bar, over the Live pill. The top bar ends ~64 dp under the status bar; an icon fades out as
            // it slides under it.
            val barBottomDp = with(density) { androidx.compose.foundation.layout.WindowInsets.statusBars.getTop(this).toDp().value } + 64f
            fun underBar(i: Int): Float = if (!isLandscape) 1f else
                ((railOffsetDp(i) + CAT_DISC_SLOT / 2f - barBottomDp) / (CAT_DISC_SLOT / 2f)).coerceIn(0f, 1f)

            // A quick tap on an icon (was a .clickable; the hold detector below replaced it).
            fun onCategoryDiscTap(index: Int) {
                bumpIdle()
                val focused = focusedCategoryIndex.value
                if (index == focused) {
                    // Always rumble on dead open-tap (re-fireable).
                    // Banner/red is debounced so rapid re-taps don't spam UI.
                    WccHaptics.warn(haptic, context)
                    warnIconIndex = index
                    val now = System.currentTimeMillis()
                    if (now - lastNavWarnAtMs >= NAV_WARN_DEBOUNCE_MS) {
                        lastNavWarnAtMs = now
                        warnBannerVisible = true
                    }
                } else {
                    WccHaptics.select(haptic, context)
                    scope.launch {
                        categoryScroll.animateTo(
                            targetValue = index * categorySpacing,
                            animationSpec = snapSpec,
                        )
                        savedCategoryScroll.floatValue = index * categorySpacing
                    }
                }
            }

            for (index in catFrom..catTo) {
              androidx.compose.runtime.key(index) {
                val category = categories[index]
                val isFocusedCatLayer = depth == NavDepth.CATEGORY
                // the title shows only near focus: this flips when crossing the threshold, not every frame
                val showTitle by remember(index, isFocusedCatLayer, categorySpacing) {
                    derivedStateOf { isFocusedCatLayer && abs(categoryScroll.value / categorySpacing - index) < 0.99f }
                }

                val primaryColor = MaterialTheme.colorScheme.primary
                val isWarnIcon = warnIconIndex == index && depth == NavDepth.CATEGORY
                val isCoachFocus = coachActive &&
                    depth == NavDepth.CATEGORY &&
                    index == focusedCatIdx &&
                    !isWarnIcon

                val bgColor = when {
                    isWarnIcon -> WccError.copy(alpha = 0.35f)
                    isDark -> Color.Black.copy(alpha = 0.15f)
                    else -> Color.White.copy(alpha = 0.25f)
                }
                // Original pre-scale glyph metrics (match first good MMM look), now as functions of the
                // focus so they can be evaluated where they are drawn:
                //   border alpha 0.2 + 0.8 f, border width 1 + f dp (3 dp warned), icon 32 + 10 f dp at
                //   alpha 0.5 + 0.5 f, disc CAT_DISC_BASE x scale x breathe (f > 0.5) x warn boost.
                val warnBoost = if (isWarnIcon) 1.06f else 1f
                /** The disc's visual diameter in dp - capped by its slot, exactly as `.size()` inside the slot was. */
                fun discDiameterDp(): Float =
                    (CAT_DISC_BASE * railScale(index) * warnBoost).coerceAtMost(CAT_DISC_SLOT)
                /** CA-27: the focused disc breathes in its layer (1.025 over 2.6 s), so the slot no longer caps it. */
                fun breatheScale(): Float {
                    val f = railFocus(index)
                    return if (f > 0.5f) 1f + (f * (categoryBreathe.value - 1f)) else 1f
                }

                Box(
                    modifier = Modifier
                        .offset {
                            val o = railOffsetDp(index)
                            val xDp = if (isLandscape) 80f else o
                            // Original vertical anchor (top of item column).
                            val yDp = if (isLandscape) o else (screenHeight.value / 2 - 60f)
                            val shakePx = if (isWarnIcon) warnShake.value else 0f
                            val coachNx = if (isCoachFocus) coachNudgeX.value else 0f
                            val coachNy = if (isCoachFocus) coachNudgeY.value else 0f
                            IntOffset(
                                xDp.dp.roundToPx() + shakePx.roundToInt() + coachNx.roundToInt(),
                                yDp.dp.roundToPx() + coachNy.roundToInt()
                            )
                        }
                        .width(categorySpacing.dp)
                        .wrapContentHeight()
                        // The one per-disc layer (alpha by distance, warn shake / coach tilt). CA-27's
                        // "assemble" adds its factors here.
                        .graphicsLayer {
                            // CA-27 assemble: discs arrive from the focused one outwards, smaller and lower
                            val ip = com.example.wcc_companion_app.ui.theme.WccMotion.assembleFor(introProgress(), abs(index - focusedCategoryIndex.value))
                            this.alpha = (1.0f - (railDistance(index) * 0.4f)).coerceIn(0.2f, 1.0f) * ip * underBar(index)
                            val sc = com.example.wcc_companion_app.ui.theme.WccMotion.ASSEMBLE_FROM_SCALE + (1f - com.example.wcc_companion_app.ui.theme.WccMotion.ASSEMBLE_FROM_SCALE) * ip
                            scaleX = sc
                            scaleY = sc
                            translationY = (1f - ip) * com.example.wcc_companion_app.ui.theme.WccMotion.ASSEMBLE_FROM_DY.dp.toPx()
                            rotationZ = when {
                                isWarnIcon -> warnShake.value * 0.6f
                                isCoachFocus -> coachTilt.value
                                else -> 0f
                            }
                            clip = false
                            // CA-58: fade each part on its own. As one picture (any alpha below 1) Android cut it
                            // to this 160 dp layer, so the focused glow (178 dp) was square until the snap landed.
                            compositingStrategy = CompositingStrategy.ModulateAlpha
                        }
                        .semantics {
                            onClick(label = category.title) {
                                if (depth == NavDepth.CATEGORY) onCategoryDiscTap(index)
                                true
                            }
                        }
                        // Tap, hold or swipe (DR-01 v2, built 1-1 from the approved prototype). A tap acts
                        // on release (scroll to / dead-open warn). A still finger runs the 3-2-1 counter.
                        // At 3 s, if there is a favourite to change to, a second counter fills BACKWARDS
                        // for 1.5 s in its colour and then switches; letting go or moving after 3 s opens
                        // the switcher instead (lift, then choose). Moving past touch slop before 3 s is a
                        // rail swipe, left unconsumed for the root drag detector; a hold let go early
                        // does nothing — notably not the "don't tap" warning the old clickable fired.
                        .pointerInput(depth, index, moduleKnob, currentModule) {
                            if (depth != NavDepth.CATEGORY) return@pointerInput
                            awaitEachGesture {
                                val down = awaitFirstDown(requireUnconsumed = false)
                                val slop = viewConfiguration.touchSlop
                                val tapTimeoutMs = viewConfiguration.longPressTimeoutMillis
                                // 0 first counter · 1 favourite counter · 2 switcher opened · 3 switched
                                var phase = 0
                                val holdJob = moduleKnob?.let { knob ->
                                    scope.launch {
                                        delay(HOLD_RING_DELAY_MS)
                                        bumpIdle()
                                        holdProgress.snapTo(1f - HOLD_RING_DELAY_MS.toFloat() / HOLD_TO_TRIGGER_MS)
                                        holdIndex = index
                                        var shown = holdSecondsLeft(holdProgress.value)
                                        holdProgress.animateTo(
                                            targetValue = 0f,
                                            animationSpec = tween(
                                                durationMillis = (HOLD_TO_TRIGGER_MS - HOLD_RING_DELAY_MS).toInt(),
                                                easing = LinearEasing
                                            )
                                        ) {
                                            val sec = holdSecondsLeft(value)
                                            if (sec != shown) {
                                                shown = sec
                                                WccSounds.play(currentModule, WccSounds.Kind.HOLD)
                                                WccHaptics.select(haptic, context)
                                            }
                                        }
                                        val fav = knob.fastTarget
                                        if (fav == null) {
                                            // nothing to change to: straight to the switcher
                                            phase = 2
                                            holdIndex = -1
                                            holdProgress.snapTo(1f)
                                            knob.open("hold")
                                            return@launch
                                        }
                                        phase = 1
                                        holdFavourite = fav
                                        WccSounds.play(fav, WccSounds.Kind.HOLD)
                                        WccHaptics.select(haptic, context)
                                        fastProgress.snapTo(0f)
                                        var shownFast = ModuleSwitchRules.fastDigit(0f)
                                        fastProgress.animateTo(
                                            targetValue = 1f,
                                            animationSpec = tween(durationMillis = KnobSpec.FAST_HOLD_MS, easing = LinearEasing)
                                        ) {
                                            knob.setPreview(fav, value)        // the background fades toward it
                                            val dgt = ModuleSwitchRules.fastDigit(value)
                                            if (dgt != shownFast) {
                                                shownFast = dgt
                                                WccSounds.play(fav, WccSounds.Kind.HOLD)
                                                WccHaptics.select(haptic, context)
                                            }
                                        }
                                        phase = 3
                                        holdIndex = -1
                                        holdFavourite = null
                                        holdProgress.snapTo(1f)
                                        fastProgress.snapTo(0f)
                                        knob.requestFastSwitch()
                                    }
                                }
                                var wasTap = false
                                try {
                                    while (true) {
                                        val event = awaitPointerEvent()
                                        val change = event.changes.firstOrNull { it.id == down.id } ?: break
                                        if (phase >= 1) {
                                            change.consume()   // past 3 s the rail stays still
                                            val moved = (change.position - down.position).getDistance() > slop * 1.5f
                                            if (phase == 1 && (!change.pressed || moved)) {
                                                // let go / moved during the favourite counter: choose in the switcher
                                                holdJob?.cancel()
                                                phase = 2
                                                moduleKnob?.clearPreview()
                                                holdIndex = -1
                                                holdFavourite = null
                                                scope.launch { holdProgress.snapTo(1f); fastProgress.snapTo(0f) }
                                                moduleKnob?.open("hold")
                                            }
                                            if (!change.pressed) break
                                            continue
                                        }
                                        if (!change.pressed) {
                                            wasTap = change.uptimeMillis - down.uptimeMillis < tapTimeoutMs
                                            break
                                        }
                                        if ((change.position - down.position).getDistance() > slop) break
                                    }
                                } finally {
                                    if (phase == 0 || phase == 1) {
                                        holdJob?.cancel()
                                        if (phase == 1) moduleKnob?.clearPreview()
                                        if (holdIndex == index) holdIndex = -1
                                        holdFavourite = null
                                        scope.launch { holdProgress.snapTo(1f); fastProgress.snapTo(0f) }
                                    }
                                }
                                if (wasTap) onCategoryDiscTap(index)
                            }
                        },
                    contentAlignment = Alignment.TopCenter
                ) {
                    Column(horizontalAlignment = Alignment.CenterHorizontally) {
                        // Fixed slot = max disc; disc grows by size inside → no top crop.
                        val isHeld = holdIndex == index
                        val fav = if (isHeld) holdFavourite else null
                        val ringColor = fav?.accent(isDark) ?: primaryColor
                        Box(
                            modifier = Modifier
                                .size(CAT_DISC_SLOT.dp)
                                .graphicsLayer {
                                    val b = breatheScale()
                                    scaleX = b
                                    scaleY = b
                                }
                                // CA-28: the disc is DRAWN at its animated diameter, centred in the fixed
                                // slot - the same circle .clip/.background/.border drew on a box of that
                                // size, but without re-measuring anything while it grows and shrinks.
                                // CA-27 "Glass edge" disc: a soft accent glow from the centre, a translucent
                                // fill and a ring that strengthens with focus (a soft shadow in light mode).
                                .drawBehind {
                                    val f = railFocus(index)
                                    val r = discDiameterDp().dp.toPx() / 2f
                                    val bw = (if (isWarnIcon) 3f else 1f + f).dp.toPx()
                                    val stroke = when {
                                        isHeld -> ringColor
                                        isWarnIcon -> WccError
                                        else -> primaryColor.copy(alpha = 0.16f + (0.64f * f))
                                    }
                                    if (isWarnIcon) {
                                        drawCircle(bgColor, r)
                                    } else if (isDark) {
                                        if (f > 0.01f) drawCircle(
                                            androidx.compose.ui.graphics.Brush.radialGradient(
                                                listOf(primaryColor.copy(alpha = 0.28f * f), Color.Transparent),
                                                center = center, radius = r * 1.38f
                                            ), r * 1.38f
                                        )
                                        drawCircle(
                                            androidx.compose.ui.graphics.Brush.radialGradient(
                                                listOf(primaryColor.copy(alpha = 0.20f * f + 0.03f), primaryColor.copy(alpha = 0.035f)),
                                                center = androidx.compose.ui.geometry.Offset(center.x, center.y - r * 0.24f), radius = r * 1.05f
                                            ), r
                                        )
                                    } else {
                                        drawCircle(
                                            androidx.compose.ui.graphics.Brush.radialGradient(
                                                listOf(Color(0xFF0F172A).copy(alpha = 0.05f + 0.08f * f), Color.Transparent),
                                                center = androidx.compose.ui.geometry.Offset(center.x, center.y + (4f + 8f * f).dp.toPx()), radius = r * 1.3f
                                            ), r * 1.3f, androidx.compose.ui.geometry.Offset(center.x, center.y + (4f + 8f * f).dp.toPx())
                                        )
                                        drawCircle(Color.White.copy(alpha = 0.5f + 0.2f * f), r)
                                        if (f > 0.01f) drawCircle(
                                            androidx.compose.ui.graphics.Brush.radialGradient(
                                                listOf(primaryColor.copy(alpha = 0.10f * f), Color.Transparent),
                                                center = androidx.compose.ui.geometry.Offset(center.x, center.y - r * 0.24f), radius = r
                                            ), r
                                        )
                                    }
                                    drawCircle(stroke, r - bw / 2f, style = Stroke(bw))
                                },
                            contentAlignment = Alignment.Center
                        ) {
                                if (isHeld) {
                                    // the rail is still during a hold: reading the focus here costs nothing
                                    val iconSizeNow = 32f + 10f * railFocus(index)
                                    val digit by remember(fav) {
                                        derivedStateOf {
                                            if (fav != null) ModuleSwitchRules.fastDigit(fastProgress.value)
                                            else "${holdSecondsLeft(holdProgress.value)}"
                                        }
                                    }
                                    Text(
                                        text = digit,
                                        fontSize = (iconSizeNow * (if (fav != null) 0.62f else 0.8f)).sp,
                                        fontWeight = FontWeight.Black,
                                        color = ringColor
                                    )
                                } else {
                                    // fixed 42 dp box, scaled to 32 + 10 f dp in the layer; the tint's
                                    // alpha 0.5 + 0.5 f applied per draw (ModulateAlpha), as the tint did
                                    Icon(
                                        category.icon,
                                        contentDescription = category.title,
                                        modifier = Modifier
                                            .size(42.dp)
                                            .graphicsLayer {
                                                val f = railFocus(index)
                                                val s = (32f + 10f * f) / 42f
                                                scaleX = s
                                                scaleY = s
                                                alpha = if (isWarnIcon) 1f else 0.5f + (0.5f * f)
                                                compositingStrategy = CompositingStrategy.ModulateAlpha
                                            },
                                        tint = if (isWarnIcon) WccError else primaryColor
                                    )
                                }
                            if (isHeld) {
                                val ringSize = discDiameterDp().dp + 16.dp
                                HoldCountdownRing(
                                    progress = { if (fav != null) fastProgress.value else holdProgress.value },
                                    color = ringColor,
                                    size = ringSize,
                                    stroke = 4.dp,
                                    showDigit = false,
                                    reverse = fav != null,
                                    modifier = Modifier.requiredSize(ringSize)
                                )
                            }
                        }

                        val favNow = if (holdIndex == index) holdFavourite else null
                        if (favNow != null) {
                            // "Changing to favourite / Production / Let go to choose another module"
                            Column(
                                horizontalAlignment = Alignment.CenterHorizontally,
                                // wider than the icon's 160 dp slot: one line each, centred on the icon
                                modifier = Modifier.padding(top = 12.dp).wrapContentWidth(unbounded = true)
                            ) {
                                Text(com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.mod_fav_changing), fontSize = 12.sp, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                Text(
                                    favNow.localTitle,
                                    // the rail is still during the favourite counter: read in composition
                                    fontSize = (16f * railScale(index)).sp,
                                    fontWeight = FontWeight.Black,
                                    color = favNow.accent(isDark)
                                )
                                Text(
                                    com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.mod_fav_let_go),
                                    fontSize = 12.sp,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    modifier = Modifier.padding(top = 10.dp)
                                )
                            }
                        } else if (showTitle) {
                            // Title grows with focus (titleMedium ~16sp x scale). CA-28: laid out once at
                            // the full 16 x 1.5 = 24 sp and scaled from its top centre in the layer, so a
                            // swipe no longer re-lays-out the text with a new font size every frame.
                            val titleMaxSp = 16f * CAT_SCALE_MAX
                            val railType = com.example.wcc_companion_app.ui.theme.LocalWccType.current.railTitle
                            // CA-17: a title never breaks inside a word (it split the joined Arabic letters of
                            // "التذاكر"): words wrap onto two lines, a single word stays on one, and either
                            // way the size steps down until it fits the slot. Measured once, scaled in the layer.
                            val titleLines = if (category.title.trim().contains(' ')) 2 else 1
                            androidx.compose.foundation.text.BasicText(
                                text = category.title,
                                style = railType.copy(
                                    fontSize = titleMaxSp.sp,
                                    lineHeight = 1.15.em,
                                    textAlign = TextAlign.Center,
                                    color = if (isWarnIcon) WccError else MaterialTheme.colorScheme.onSurface,
                                ),
                                maxLines = titleLines,
                                softWrap = titleLines > 1,
                                overflow = androidx.compose.ui.text.style.TextOverflow.Ellipsis,
                                autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
                                    minFontSize = 14.sp, maxFontSize = titleMaxSp.sp, stepSize = 1.sp
                                ),
                                modifier = Modifier
                                    .padding(top = 16.dp)
                                    .graphicsLayer {
                                        val s = railScale(index) / CAT_SCALE_MAX
                                        scaleX = s
                                        scaleY = s
                                        transformOrigin = TransformOrigin(0.5f, 0f)
                                        this.alpha = railFocus(index)
                                    },
                            )
                            // CA-27 "Title + live line": what is waiting in this category, from the rails' data
                            category.live?.takeIf { it.isNotBlank() }?.let { live ->
                                val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
                                Text(
                                    text = live,
                                    style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.small,
                                    color = glass.text2,
                                    maxLines = 1,
                                    textAlign = TextAlign.Center,
                                    modifier = Modifier
                                        .wrapContentWidth(unbounded = true)
                                        .padding(top = 6.dp)
                                        .graphicsLayer {
                                            val f = railFocus(index)
                                            this.alpha = f
                                            translationY = (1f - f) * 6.dp.toPx()
                                        }
                                )
                            }
                        }
                    }
                }
              }
            }

            // Coach arrows on the full-size rail layer — well clear of max disc radius (~65dp).
            // CA-28: shown/hidden when the fade crosses 0.02 (not re-composed every frame of it).
            val coachArrowShown by remember { derivedStateOf { coachArrowAlpha.value > 0.02f } }
            if (coachActive &&
                depth == NavDepth.CATEGORY &&
                warnIconIndex < 0 &&
                coachArrowShown
            ) {
                val arrowIcon = when (coachDir) {
                    IdleCoachDir.LEFT -> Icons.Rounded.KeyboardArrowLeft
                    IdleCoachDir.RIGHT -> Icons.Rounded.KeyboardArrowRight
                    IdleCoachDir.UP -> Icons.Rounded.KeyboardArrowUp
                    IdleCoachDir.DOWN -> Icons.Rounded.KeyboardArrowDown
                }
                // Gap from disc center to arrow center (dp). Max disc radius ≈ 65dp.
                val gapDp = 96f
                val (oxDp, oyDp) = when (coachDir) {
                    IdleCoachDir.LEFT -> -gapDp to 0f
                    IdleCoachDir.RIGHT -> gapDp to 0f
                    IdleCoachDir.UP, IdleCoachDir.DOWN -> 0f to -gapDp
                }
                val halfArrow = 22f
                Icon(
                    imageVector = arrowIcon,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.primary,
                    modifier = Modifier
                        .offset {
                            with(density) {
                                val focusScrollOff = railOffsetDp(focusedCatIdx)
                                val focusItemXDp = if (isLandscape) 80f else focusScrollOff
                                val focusItemYDp = if (isLandscape) focusScrollOff else (screenHeight.value / 2f - 60f)
                                val cx = focusItemXDp.dp.roundToPx() +
                                    (categorySpacing / 2f).dp.roundToPx() +
                                    coachNudgeX.value.roundToInt()
                                val cy = focusItemYDp.dp.roundToPx() +
                                    (CAT_DISC_SLOT / 2f).dp.roundToPx() +
                                    coachNudgeY.value.roundToInt()
                                IntOffset(
                                    cx + oxDp.dp.roundToPx() - halfArrow.dp.roundToPx(),
                                    cy + oyDp.dp.roundToPx() - halfArrow.dp.roundToPx()
                                )
                            }
                        }
                        .size(44.dp)
                        // the tint's alpha, applied per draw like the tint did
                        .graphicsLayer {
                            alpha = coachArrowAlpha.value
                            compositingStrategy = CompositingStrategy.ModulateAlpha
                        }
                        .zIndex(5f)
                )
            }
        }

        // Mid-screen swipe WARN — high contrast (bottom snackbar was too easy to miss).
        AnimatedVisibility(
            visible = warnBannerVisible && depth == NavDepth.CATEGORY,
            enter = fadeIn(tween(160)) + scaleIn(initialScale = 0.88f, animationSpec = tween(180)),
            exit = fadeOut(tween(220)) + scaleOut(targetScale = 0.92f, animationSpec = tween(200)),
            modifier = Modifier
                .align(Alignment.Center)
                .zIndex(40f)
                .padding(horizontal = 28.dp)
        ) {
            Surface(
                shape = RoundedCornerShape(22.dp),
                color = Color.Black.copy(alpha = 0.92f),
                border = BorderStroke(2.5.dp, WccError),
                shadowElevation = 16.dp,
                tonalElevation = 0.dp
            ) {
                Column(
                    modifier = Modifier
                        .padding(horizontal = 22.dp, vertical = 20.dp)
                        .widthIn(max = 340.dp),
                    horizontalAlignment = Alignment.CenterHorizontally
                ) {
                    Icon(
                        imageVector = Icons.Rounded.Warning,
                        contentDescription = null,
                        tint = WccError,
                        modifier = Modifier.size(36.dp)
                    )
                    Spacer(Modifier.height(10.dp))
                    Text(
                        text = navSwipeWarn,
                        color = Color.White,
                        fontWeight = FontWeight.Black,
                        fontSize = 16.sp,
                        lineHeight = 22.sp,
                        textAlign = TextAlign.Center
                    )
                    Spacer(Modifier.height(8.dp))
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Icon(
                            imageVector = Icons.Rounded.Swipe,
                            contentDescription = null,
                            tint = WccError.copy(alpha = 0.9f),
                            modifier = Modifier.size(18.dp)
                        )
                        Spacer(Modifier.width(6.dp))
                        Text(
                            text = com.example.wcc_companion_app.ui.modules.ModuleText.s(com.example.wcc_companion_app.R.string.ui_nav_swipe_dont_tap),
                            color = WccError,
                            fontWeight = FontWeight.Bold,
                            fontSize = 13.sp
                        )
                    }
                }
            }
        }

        // ── SNACKBAR HOST (Action Feedback) ──
        SnackbarHost(
            hostState = snackbarHostState,
            modifier = Modifier
                .align(Alignment.BottomCenter)
                .navigationBarsPadding()
                .padding(bottom = 16.dp)
        ) { data ->
            Surface(
                shape = RoundedCornerShape(16.dp),
                color = if (isDark) Color.Black.copy(alpha = 0.85f) else Color.White.copy(alpha = 0.9f),
                border = BorderStroke(1.dp, MaterialTheme.colorScheme.primary.copy(alpha = 0.3f)),
                shadowElevation = 8.dp
            ) {
                Text(
                    text = data.visuals.message,
                    modifier = Modifier.padding(horizontal = 24.dp, vertical = 14.dp),
                    color = MaterialTheme.colorScheme.onSurface,
                    style = MaterialTheme.typography.bodyMedium,
                    fontWeight = FontWeight.SemiBold
                )
            }
        }
    }
}
