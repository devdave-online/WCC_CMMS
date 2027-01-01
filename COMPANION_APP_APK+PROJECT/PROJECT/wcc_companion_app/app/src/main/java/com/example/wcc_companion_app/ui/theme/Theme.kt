package com.example.wcc_companion_app.ui.theme

import android.app.Activity
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.core.view.WindowCompat

private val DarkColorScheme = darkColorScheme(
    primary = WccPrimary,
    onPrimary = WccOnPrimary,
    primaryContainer = Color(0xFF0C4A6E),
    onPrimaryContainer = Color(0xFFE0F2FE),
    secondary = WccSecondary,
    background = WccBackgroundDark,
    surface = GlassSurfaceDark,
    surfaceVariant = GlassElevatedDark,
    onBackground = DarkGlass.text,
    onSurface = DarkGlass.text,
    onSurfaceVariant = DarkGlass.text2,
    outline = WccSecondary.copy(alpha = 0.35f),
    error = WccError,
    errorContainer = Color(0xFF7F1D1D)
)

// CA-27 "Brighter" light mode: the canvas is #F6F8FC → #E7EDF5 (was #E2E8F0 → #CBD5E1), ink text, white glass.
private val LightColorScheme = lightColorScheme(
    primary = WccPrimary,
    onPrimary = WccOnPrimary,
    primaryContainer = Color(0xFFE0F2FE),
    onPrimaryContainer = Color(0xFF0C4A6E),
    secondary = WccSecondary,
    background = WccCanvas.top(false),
    surface = GlassSurfaceLight,
    surfaceVariant = Color(0xFFF8FAFC),
    onBackground = LightGlass.text,
    onSurface = LightGlass.text,
    onSurfaceVariant = LightGlass.text2,
    outline = WccSecondary.copy(alpha = 0.35f),
    error = WccError
)

/**
 * [module] re-themes the whole app: every `colorScheme.primary` read takes the module's
 * accent (see [WccModule]). Status, criticality and error colours are deliberately NOT
 * module-tinted — a red PCM must not make an OPEN ticket look escalated.
 *
 * CA-27: also provides the glass tokens ([LocalWccGlass]), the tablet factor ([LocalWccScale]) and the
 * user's type style ([LocalWccType] + the Material typography), chosen in Profile.
 */
@Composable
fun WccTheme(
    darkTheme: Boolean = false,
    module: WccModule = WccModule.DEFAULT,
    content: @Composable () -> Unit
) {
    val base = if (darkTheme) DarkColorScheme else LightColorScheme
    val colorScheme = base.copy(
        primary = module.accent(darkTheme),
        onPrimary = module.onAccent(darkTheme),
        primaryContainer = module.container(darkTheme),
        onPrimaryContainer = if (darkTheme) WccTextPrimaryDark else WccTextPrimaryLight,
    )
    val view = LocalView.current
    if (!view.isInEditMode) {
        SideEffect {
            val window = (view.context as Activity).window
            // CA-27: the bars take the canvas's own top and bottom colours, so no band shows above or below
            window.statusBarColor = WccCanvas.top(darkTheme).toArgb()
            window.navigationBarColor = WccCanvas.barBottom(darkTheme).toArgb()
            WindowCompat.getInsetsController(window, view).isAppearanceLightStatusBars = !darkTheme
            WindowCompat.getInsetsController(window, view).isAppearanceLightNavigationBars = !darkTheme
        }
    }

    val context = LocalContext.current
    val typeStyle by remember(context) { AppearancePrefs.typeStyle(context) }.collectAsState()
    val inter = rememberInterFamily()
    val scale = wccScaleFor()
    val wccType = remember(typeStyle, inter, scale) { wccType(typeStyle, inter, scale) }
    val typography = remember(typeStyle, inter) {
        when {
            typeStyle == TypeStyle.ROBOTO_BLACK -> Typography
            typeStyle == TypeStyle.INTER && inter != null -> refinedTypography(inter)
            else -> refinedTypography(androidx.compose.ui.text.font.FontFamily.Default)
        }.naturalDirection()
    }

    CompositionLocalProvider(
        LocalWccGlass provides if (darkTheme) DarkGlass else LightGlass,
        LocalWccScale provides scale,
        LocalWccType provides wccType,
    ) {
        MaterialTheme(
            colorScheme = colorScheme,
            typography = typography,
            content = content
        )
    }
}
