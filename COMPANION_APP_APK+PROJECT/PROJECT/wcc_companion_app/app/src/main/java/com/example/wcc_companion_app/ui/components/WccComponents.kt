package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import android.content.res.Configuration
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.TransformOrigin
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.boundsInWindow
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccMotion
import com.example.wcc_companion_app.ui.theme.WccTokens
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface

/**
 * CA-27: where the tapped rail card was (window coordinates), so the next detail sheet grows out of it
 * ("Polished" motion). MmmLayout sets it right before it opens an item; the sheet takes it once.
 */
object DetailOrigin {
    /** The focused rail card's bounds, kept current by [RailItemScaffold]. */
    @Volatile var focusedCard: Rect? = null
    @Volatile private var rect: Rect? = null
    @Volatile private var armedAt = 0L
    /** Called on a tap that opens the focused item; good for the next sheet within [VALID_MS]. */
    fun armFromFocused() { rect = focusedCard; armedAt = android.os.SystemClock.uptimeMillis() }
    fun set(r: Rect?) { rect = r; armedAt = android.os.SystemClock.uptimeMillis() }
    /** Once: a tap that opened a form instead of a sheet must not make a much later sheet grow from it. */
    fun take(): Rect? = rect.takeIf { android.os.SystemClock.uptimeMillis() - armedAt < VALID_MS }.also { rect = null }
    private const val VALID_MS = 800L
}

@Composable
fun WccGlassCard(
    modifier: Modifier = Modifier,
    accent: Color = MaterialTheme.colorScheme.primary,
    content: @Composable ColumnScope.() -> Unit
) {
    Column(
        modifier = modifier
            .fillMaxWidth()
            .glassSurface(LocalWccGlass.current, RoundedCornerShape(WccTokens.radiusXl), elevation = 8.dp, glow = accent)
            .padding(WccTokens.space2xl),
        content = content
    )
}

@Composable
fun WccSectionHeader(
    title: String,
    modifier: Modifier = Modifier,
    trailing: @Composable (() -> Unit)? = null
) {
    Row(modifier = modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
        WccEyebrow(title, Modifier.weight(1f), color = MaterialTheme.colorScheme.primary)
        trailing?.invoke()
    }
}

@Composable
fun WccStatusChip(
    label: String,
    color: Color,
    modifier: Modifier = Modifier
) {
    WccPill(label, color, modifier)
}

@Composable
fun WccStatTile(
    value: String,
    label: String,
    modifier: Modifier = Modifier
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        modifier = modifier
            .glassControl(glass, RoundedCornerShape(WccTokens.radiusMd), hairline = true)
            .padding(vertical = 14.dp, horizontal = 8.dp)
    ) {
        Text(value, style = type.number, color = glass.text, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Text(
            capitals(label),
            style = type.eyebrow,
            textAlign = TextAlign.Center,
            color = glass.text3,
            maxLines = 2,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.padding(top = 6.dp)
        )
    }
}

@Composable
fun WccEmptyState(
    message: String,
    modifier: Modifier = Modifier
) {
    Text(
        message,
        modifier = modifier.padding(vertical = WccTokens.spaceMd),
        style = LocalWccType.current.body,
        color = LocalWccGlass.current.text2,
    )
}

/**
 * Primary floor CTA — 56–60dp tall, glove-friendly, never buried in scroll.
 */
@Composable
fun WccPrimaryButton(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    loading: Boolean = false,
    containerColor: Color = MaterialTheme.colorScheme.primary,
    contentColor: Color = MaterialTheme.colorScheme.onPrimary,
    height: Dp = 56.dp
) {
    val haptic = androidx.compose.ui.platform.LocalHapticFeedback.current
    val interaction = remember { MutableInteractionSource() }
    Button(
        onClick = {
            WccHaptics.select(haptic)
            onClick()
        },
        enabled = enabled && !loading,
        interactionSource = interaction,
        modifier = modifier
            .fillMaxWidth()
            .height((height.value * LocalWccScale.current).dp)
            .defaultMinSize(minHeight = WccTokens.touchMin)
            .pressScale(interaction),
        shape = RoundedCornerShape(50),
        colors = ButtonDefaults.buttonColors(
            containerColor = containerColor,
            contentColor = contentColor,
            disabledContainerColor = containerColor.copy(alpha = 0.4f),
            disabledContentColor = contentColor.copy(alpha = 0.7f)
        ),
        elevation = ButtonDefaults.buttonElevation(defaultElevation = 2.dp, pressedElevation = 0.dp)
    ) {
        if (loading) {
            CircularProgressIndicator(modifier = Modifier.size(22.dp), strokeWidth = 2.dp, color = contentColor)
        } else {
            WccButtonLabel(
                label,
                color = androidx.compose.material3.LocalContentColor.current,
                fontScale = 1.07f,
            )
        }
    }
}

/** A pill button's words: one line that steps down to fit (a ticket id with its status, a long language), never cut. */
@Composable
fun WccButtonLabel(text: String, color: Color, modifier: Modifier = Modifier, fontScale: Float = 1f) {
    val base = LocalWccType.current.button
    val style = base.copy(fontSize = base.fontSize * fontScale, color = color, textAlign = TextAlign.Center)
    androidx.compose.foundation.text.BasicText(
        text = text,
        modifier = modifier,
        style = style,
        maxLines = 1,
        softWrap = false,
        overflow = TextOverflow.Ellipsis,
        autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
            minFontSize = androidx.compose.ui.unit.TextUnit(10f, androidx.compose.ui.unit.TextUnitType.Sp),
            maxFontSize = style.fontSize,
            stepSize = androidx.compose.ui.unit.TextUnit(1f, androidx.compose.ui.unit.TextUnitType.Sp),
        ),
    )
}

/**
 * Sticky bottom action dock — stays pinned under scrollable form content.
 * Use for takeover / closeout / WO complete so gloves never hunt for the CTA.
 */
@Composable
fun WccStickyActionBar(
    modifier: Modifier = Modifier,
    content: @Composable RowScope.() -> Unit
) {
    val glass = LocalWccGlass.current
    Box(
        modifier = modifier
            .fillMaxWidth()
            .background(glass.surfaceSolid)
    ) {
        Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .navigationBarsPadding()
                .padding(horizontal = WccTokens.spaceXl, vertical = WccTokens.spaceMd),
            horizontalArrangement = Arrangement.spacedBy(WccTokens.spaceMd),
            verticalAlignment = Alignment.CenterVertically,
            content = content
        )
    }
}

/**
 * Full-screen modal shell for detail / filter sub-menus.
 *
 * Rules (from screenshot QA + M3):
 *  - Scrim is full-bleed and dark enough to kill underlay chrome (orbiter, Live chip).
 *  - Sheet sizes to **content** (no empty 90% height voids) with a max height cap.
 *  - Dismiss: Back / tap scrim (no header X).
 *
 * CA-27: an opaque Glass-edge sheet (28 dp corners, light top edge, soft shadow), a grabber at the
 * top and "Back or tap outside to close" at the bottom; it grows out of the tapped card when the rail
 * passed its bounds ([DetailOrigin]), otherwise it fades in. Only alpha / scale / translation animate,
 * in the graphicsLayer.
 */
@Composable
fun WccDetailModal(
    onDismiss: () -> Unit,
    borderColor: Color = MaterialTheme.colorScheme.outline.copy(alpha = 0.4f),
    content: @Composable ColumnScope.() -> Unit
) {
    val config = LocalConfiguration.current
    val isLandscape = config.orientation == Configuration.ORIENTATION_LANDSCAPE
    val maxSheetH = (config.screenHeightDp * if (isLandscape) 0.92f else 0.86f).dp
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val origin = remember { DetailOrigin.take() }
    val progress = remember { Animatable(0f) }
    var sheetBounds by remember { mutableStateOf<Rect?>(null) }
    LaunchedEffect(sheetBounds) {
        if (sheetBounds != null || origin == null) {
            progress.animateTo(1f, tween(if (origin != null) WccMotion.SHEET_GROW_MS else 180, easing = WccMotion.Emphasized))
        }
    }
    val _unused = borderColor

    WccWindowDialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(
            usePlatformDefaultWidth = false,
            decorFitsSystemWindows = false
        )
    ) {
        HighRefreshWhileSheetGrows(progress.value < 1f)
        Box(modifier = Modifier.fillMaxSize()) {
            // Full-bleed scrim — must cover status + nav so underlay actions cannot read as active
            Box(
                modifier = Modifier
                    .fillMaxSize()
                    .graphicsLayer { alpha = progress.value }
                    .background(glass.scrim)
                    .clickable(
                        indication = null,
                        interactionSource = remember { MutableInteractionSource() },
                        onClick = onDismiss
                    )
            )
            Box(
                modifier = Modifier
                    .fillMaxSize()
                    .windowInsetsPadding(WindowInsets.systemBars)
                    .imePadding()
                    .padding(horizontal = 14.dp, vertical = 12.dp),
                contentAlignment = Alignment.Center
            ) {
                Column(
                    modifier = Modifier
                        .fillMaxWidth(if (isLandscape) 0.88f else 0.96f)
                        .then(if (isTabletLayout()) Modifier.widthIn(max = (640 * LocalWccScale.current).dp) else Modifier)
                        .wrapContentHeight()
                        .heightIn(max = maxSheetH)
                        .onGloballyPositioned { if (sheetBounds == null) sheetBounds = it.boundsInWindow() }
                        .graphicsLayer {
                            val b = sheetBounds
                            val p = progress.value
                            if (origin != null && b != null && b.width > 0f && b.height > 0f && p < 1f) {
                                transformOrigin = TransformOrigin(0f, 0f)
                                scaleX = lerp(origin.width / b.width, 1f, p)
                                scaleY = lerp(origin.height / b.height, 1f, p)
                                translationX = lerp(origin.left - b.left, 0f, p)
                                translationY = lerp(origin.top - b.top, 0f, p)
                                alpha = 1f
                            } else {
                                alpha = if (origin != null && b == null) 0f else if (origin == null) p else 1f
                            }
                        }
                        .glassSurface(glass, RoundedCornerShape(WccTokens.radiusXxl), elevation = 24.dp, fill = glass.surfaceSolid)
                        .clickable(
                            indication = null,
                            interactionSource = remember { MutableInteractionSource() },
                            onClick = { /* consume — do not dismiss when tapping sheet */ }
                        )
                ) {
                    Column(
                        modifier = Modifier
                            .graphicsLayer {
                                // the content arrives a beat after the sheet has grown
                                alpha = if (origin == null) 1f else ((progress.value - 0.35f) / 0.6f).coerceIn(0f, 1f)
                            }
                            .verticalScroll(rememberScrollState())
                            .padding(horizontal = 22.dp, vertical = 16.dp),
                    ) {
                        Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
                            Box(Modifier.padding(bottom = 12.dp).width(36.dp).height(4.dp).background(glass.text3.copy(alpha = 0.5f), RoundedCornerShape(2.dp)))
                        }
                        content()
                        Text(
                            ModuleText.s(R.string.ui_modal_close_hint),
                            style = type.small.copy(fontSize = type.small.fontSize * 0.92f),
                            color = glass.text3,
                            textAlign = TextAlign.Center,
                            modifier = Modifier.fillMaxWidth().padding(top = 16.dp, bottom = 2.dp)
                        )
                    }
                }
            }
        }
    }
}

private fun lerp(a: Float, b: Float, t: Float) = a + (b - a) * t

/** Keeps the display at its top rate while the sheet animates (CA-28 HighRefreshRate), a no-op otherwise. */
@Composable
private fun HighRefreshWhileSheetGrows(active: Boolean) {
    com.example.wcc_companion_app.ui.perf.HighRefreshWhile(active = active)
}

/** Dense label/value row for detail sub-menus (no sparse empty columns) [prototype .prow]. */
@Composable
fun WccDetailInfoRow(
    label: String,
    value: String,
    showDivider: Boolean = true
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(modifier = Modifier.fillMaxWidth()) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .padding(vertical = 10.dp),
            verticalAlignment = Alignment.Top
        ) {
            Text(label, modifier = Modifier.widthIn(min = 96.dp).padding(end = 12.dp), style = type.small, color = glass.text2)
            // isolated: the line stays aligned with the sheet in a right-to-left language, the value keeps its order
            Text(
                com.example.wcc_companion_app.ui.modules.ModuleText.data(value),
                modifier = Modifier.weight(1f),
                style = type.value,
                color = glass.text,
                textAlign = TextAlign.End
            )
        }
        if (showDivider) {
            Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
        }
    }
}

@Composable
fun WccDetailHeader(
    eyebrow: String,
    title: String,
    subtitle: String? = "Tap outside or Back to close"
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(modifier = Modifier.fillMaxWidth()) {
        WccEyebrow(eyebrow, color = MaterialTheme.colorScheme.primary)
        Text(
            title,
            style = type.cardTitle.copy(fontSize = type.cardTitle.fontSize * 1.1f),
            color = glass.text,
            modifier = Modifier.padding(top = 6.dp)
        )
        // the closing hint now sits at the bottom of every sheet; other subtitles stay under the title
        if (!subtitle.isNullOrBlank() && subtitle != "Tap outside or Back to close") {
            Text(subtitle, style = type.mono, color = glass.text2, modifier = Modifier.padding(top = 4.dp))
        }
        Spacer(Modifier.height(12.dp))
        Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
    }
}
