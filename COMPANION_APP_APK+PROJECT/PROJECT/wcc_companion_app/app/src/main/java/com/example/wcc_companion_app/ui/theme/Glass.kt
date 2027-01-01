package com.example.wcc_companion_app.ui.theme

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * CA-27 "Glass edge" surfaces (David's pick, 2026-10-21): translucent glass with a 1 dp light top edge
 * and a soft shadow; the status colour becomes a corner glow + a pill instead of a coloured outline.
 * Values are the prototype's (Desktop\COMPAPP_VISUAL_PROP.html, `.screen` / `.screen.light`).
 */
@Immutable
data class WccGlass(
    val isDark: Boolean,
    /** Card glass (prototype --surf). */
    val surface: Color,
    /** Opaque sheet (prototype --surf-solid): detail sheets, dialogs. */
    val surfaceSolid: Color,
    /** Small controls: chips, icon buttons, stat tiles (prototype --ctl). */
    val control: Color,
    /** Their inset ring (prototype --ctl-b; transparent in dark). */
    val controlBorder: Color,
    /** Dividers and fine rings (prototype --hair). */
    val hairline: Color,
    val edgeTop: Color,
    val edgeBottom: Color,
    val text: Color,
    val text2: Color,
    val text3: Color,
    /** Shadow colour for [glassSurface]. */
    val shadow: Color,
    /** The full-screen scrim behind a detail sheet. */
    val scrim: Color,
)

val DarkGlass = WccGlass(
    isDark = true,
    surface = Color(0xE6131B2C),
    surfaceSolid = Color(0xFF141C2D),
    control = Color(0x0FFFFFFF),
    controlBorder = Color(0x00FFFFFF),
    hairline = Color(0x14FFFFFF),
    edgeTop = Color(0x26FFFFFF),
    edgeBottom = Color(0x0AFFFFFF),
    text = Color(0xFFF1F5F9),
    text2 = Color(0xFFA3B1C6),
    text3 = Color(0xFF6B7A90),
    shadow = Color(0xFF000000),
    scrim = Color(0xC203060C),
)

val LightGlass = WccGlass(
    isDark = false,
    surface = Color(0xE6FFFFFF),
    surfaceSolid = Color(0xFFFFFFFF),
    control = Color(0xBDFFFFFF),
    controlBorder = Color(0x120F172A),
    hairline = Color(0x140F172A),
    edgeTop = Color(0xFFFFFFFF),
    edgeBottom = Color(0x1A0F172A),
    text = Color(0xFF0B1324),
    text2 = Color(0xFF4A5870),
    text3 = Color(0xFF8592A6),
    shadow = Color(0xFF0F172A),
    scrim = Color(0x9E03060C),
)

/** "Brighter" light canvas (David's pick): #F6F8FC → #E7EDF5; dark is unchanged (#0A0F1D → #1E293B). */
object WccCanvas {
    fun top(dark: Boolean): Color = if (dark) Color(0xFF0A0F1D) else Color(0xFFF6F8FC)
    fun bottom(dark: Boolean): Color = if (dark) Color(0xFF1E293B) else Color(0xFFE7EDF5)
    fun vignette(dark: Boolean): Color = if (dark) Color(0xFF05070D).copy(alpha = 0.55f) else Color(0xFF64748B).copy(alpha = 0.09f)
    /** The canvas's bottom edge as it is drawn (bottom colour under the vignette), measured on screen: the nav bar's colour. */
    fun barBottom(dark: Boolean): Color = if (dark) Color(0xFF121A28) else Color(0xFFDEE4EE)
}

val LocalWccGlass = staticCompositionLocalOf { DarkGlass }

/** Tablet: text and targets ×1.12 (David's pick "Wide card"); phones 1. */
val LocalWccScale = staticCompositionLocalOf { 1f }

@Composable
@ReadOnlyComposable
fun wccScaleFor(): Float = if (LocalConfiguration.current.smallestScreenWidthDp >= 600) 1.12f else 1f

/**
 * Status hues on light surfaces: the same hue, darker, so text reaches 4.5:1 on white (prototype LIGHT_TEXT).
 * Fills and dots keep the original hue; only TEXT uses this.
 */
fun toneText(hue: Color, dark: Boolean): Color {
    if (dark) return hue
    return when (hue.value) {
        Color(0xFFEF4444).value -> Color(0xFFB91C1C)
        Color(0xFFEA580C).value -> Color(0xFFC2410C)
        Color(0xFFF59E0B).value -> Color(0xFFB45309)
        Color(0xFF22C55E).value -> Color(0xFF15803D)
        Color(0xFF3B82F6).value -> Color(0xFF1D4ED8)
        Color(0xFF0EA5E9).value -> Color(0xFF0369A1)
        Color(0xFF6B7280).value -> Color(0xFF4B5563)
        Color(0xFF8B5CF6).value -> Color(0xFF6D28D9)
        else -> hue
    }
}

/**
 * The glass card / sheet / tile recipe: soft shadow, translucent fill, an optional status glow from the
 * top-left corner, and a 1 dp border that is light at the top and fades towards the bottom.
 * Static (nothing here animates), so it costs one RenderNode outline + two draws per frame.
 */
fun Modifier.glassSurface(
    glass: WccGlass,
    shape: Shape,
    elevation: Dp = 14.dp,
    glow: Color? = null,
    fill: Color = glass.surface,
    /**
     * A fade of this surface and its shadow together, read while drawing. Fade a shadowed surface here, never with a
     * layer around it: a fading layer is drawn as one picture cut to its own box, and the shadow went square (CA-63).
     */
    alpha: (() -> Float)? = null,
): Modifier = this
    .then(
        if (alpha == null) Modifier.shadow(
            elevation = elevation,
            shape = shape,
            clip = false,
            ambientColor = glass.shadow.copy(alpha = if (glass.isDark) 0.45f else 0.12f),
            spotColor = glass.shadow.copy(alpha = if (glass.isDark) 0.55f else 0.16f),
        ) else Modifier.graphicsLayer {
            // the same shadow as Modifier.shadow, cast by the layer that fades, so it fades with it
            shadowElevation = elevation.toPx()
            this.shape = shape
            clip = false
            ambientShadowColor = glass.shadow.copy(alpha = if (glass.isDark) 0.45f else 0.12f)
            spotShadowColor = glass.shadow.copy(alpha = if (glass.isDark) 0.55f else 0.16f)
            this.alpha = alpha()
        }
    )
    .clip(shape)
    .background(fill)
    .then(
        if (glow == null) Modifier else Modifier.drawBehind {
            drawRect(
                Brush.radialGradient(
                    colors = listOf(glow.copy(alpha = if (glass.isDark) 0.17f else 0.10f), Color.Transparent),
                    center = Offset.Zero,
                    radius = size.width * 0.95f,
                )
            )
        }
    )
    .border(1.dp, Brush.verticalGradient(listOf(glass.edgeTop, glass.edgeBottom)), shape)

/**
 * A small control: the control fill + an inset ring. Buttons and chips use the control ring (none in
 * dark, a faint ink line in light); tiles and grouped lists pass [hairline] = true for the divider ring.
 */
fun Modifier.glassControl(glass: WccGlass, shape: Shape, hairline: Boolean = false): Modifier {
    val ring = if (hairline) glass.hairline else glass.controlBorder
    return this
        .clip(shape)
        .background(glass.control)
        .then(if (ring.alpha > 0f) Modifier.border(1.dp, ring, shape) else Modifier)
}
