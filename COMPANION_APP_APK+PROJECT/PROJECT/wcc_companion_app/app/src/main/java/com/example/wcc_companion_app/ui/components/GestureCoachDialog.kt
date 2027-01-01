package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import android.content.Context
import android.content.res.Configuration
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.*
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.rotate
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassSurface

/**
 * CA-07 (David: "no edge + app has clear instructions for navigation"): how to get around, in plain
 * words, for the orientation the phone is in. It only explains the gestures; it never changes them.
 * Opened from the top bar's ? and once by itself on a new install ([NavGuidePrefs]).
 */
internal object NavGuide {
    enum class Glyph { BROWSE, OPEN, MY_SHIFT, SEARCH, PROFILE, MODULE, SYNC, BACK }
    /** [upright]: the icon is turned a quarter, for a landscape rail and cards that run up/down. */
    data class Step(val glyph: Glyph, val title: String, val body: String, val upright: Boolean = false)

    /** The steps match MmmLayout's gestures: portrait = the rail runs left/right, landscape = up/down. */
    fun steps(isLandscape: Boolean): List<Step> = if (isLandscape) listOf(
        step(Glyph.BROWSE, R.string.ui_guide_browse_title, R.string.ui_guide_browse_body_landscape).copy(upright = true),
        step(Glyph.OPEN, R.string.ui_guide_open_title, R.string.ui_guide_open_body_landscape).copy(upright = true),
        step(Glyph.MY_SHIFT, R.string.ui_guide_my_shift_title, R.string.ui_guide_my_shift_body_landscape),
        step(Glyph.SEARCH, R.string.ui_guide_search_title, R.string.ui_guide_search_body_landscape),
        step(Glyph.PROFILE, R.string.ui_guide_profile_title, R.string.ui_guide_profile_body_landscape),
        module(), sync(), back(),
    ) else listOf(
        step(Glyph.BROWSE, R.string.ui_guide_browse_title, R.string.ui_guide_browse_body_portrait),
        step(Glyph.OPEN, R.string.ui_guide_open_title, R.string.ui_guide_open_body_portrait),
        step(Glyph.MY_SHIFT, R.string.ui_guide_my_shift_title, R.string.ui_guide_my_shift_body_portrait),
        step(Glyph.SEARCH, R.string.ui_guide_search_title, R.string.ui_guide_search_body_portrait),
        step(Glyph.PROFILE, R.string.ui_guide_profile_title, R.string.ui_guide_profile_body_portrait),
        module(), sync(), back(),
    )

    private fun module() = step(Glyph.MODULE, R.string.ui_guide_module_title, R.string.ui_guide_module_body)
    private fun sync() = step(Glyph.SYNC, R.string.ui_guide_sync_title, R.string.ui_guide_sync_body)
    private fun back() = step(Glyph.BACK, R.string.ui_guide_back_title, R.string.ui_guide_back_body)

    /** CA-17: the texts are read on every call, so the guide is in the language the app is in now. */
    private fun step(glyph: Glyph, @StringRes title: Int, @StringRes body: Int) =
        Step(glyph, ModuleText.s(title), ModuleText.s(body))
}

/** "Seen the navigation guide" (wcc_prefs): a new install opens it once by itself. */
internal object NavGuidePrefs {
    private const val PREFS = "wcc_prefs"
    private const val KEY = "nav_guide_seen"
    fun seen(context: Context): Boolean =
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getBoolean(KEY, false)
    fun markSeen(context: Context) {
        context.getSharedPreferences(PREFS, Context.MODE_PRIVATE).edit().putBoolean(KEY, true).apply()
    }
}

@Composable
fun GestureCoachDialog(onDismiss: () -> Unit) {
    val context = LocalContext.current
    val isLandscape = LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val close = { NavGuidePrefs.markSeen(context); onDismiss() }

    WccWindowDialog(onDismissRequest = close, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 24.dp)
                .widthIn(max = if (isLandscape) 720.dp else 520.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(start = 22.dp, end = 22.dp, top = 22.dp, bottom = 18.dp)
        ) {
            WccEyebrow(ModuleText.s(R.string.ui_guide_eyebrow))
            Spacer(Modifier.height(4.dp))
            Text(ModuleText.s(R.string.ui_guide_title), style = type.panelTitle, color = glass.text)
            Spacer(Modifier.height(6.dp))
            Text(
                ModuleText.s(R.string.ui_guide_intro),
                style = type.body, color = glass.text2
            )
            Spacer(Modifier.height(14.dp))
            val steps = NavGuide.steps(isLandscape)
            Column(
                modifier = Modifier
                    .weight(1f, fill = false)
                    .verticalScroll(rememberScrollState()),
            ) {
                if (isLandscape) {
                    // two columns: the guide fits the wide screen without scrolling
                    steps.chunked(2).forEach { pair ->
                        Row(horizontalArrangement = Arrangement.spacedBy(18.dp)) {
                            pair.forEach { NavStepRow(it, Modifier.weight(1f)) }
                            if (pair.size == 1) Spacer(Modifier.weight(1f))
                        }
                    }
                } else {
                    steps.forEach { NavStepRow(it) }
                }
            }
            Spacer(Modifier.height(12.dp))
            WccPrimaryButton(label = ModuleText.s(R.string.ui_guide_got_it), onClick = close, modifier = Modifier.fillMaxWidth(), height = 52.dp)
        }
    }
}

@Composable
private fun NavStepRow(step: NavGuide.Step, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val (icon, hue) = glyph(step.glyph)
    Row(modifier.padding(vertical = 7.dp), verticalAlignment = Alignment.Top) {
        WccIconTile(icon, hue, size = 40.dp, glyph = 22.dp, modifier = Modifier.rotate(if (step.upright) 90f else 0f))
        Spacer(Modifier.width(14.dp))
        Column(Modifier.weight(1f)) {
            Text(step.title, style = type.cardTitleSmall, color = glass.text, maxLines = 1)
            Text(step.body, style = type.small, color = glass.text2, modifier = Modifier.padding(top = 2.dp))
        }
    }
}

private fun glyph(g: NavGuide.Glyph): Pair<ImageVector, Color> = when (g) {
    NavGuide.Glyph.BROWSE -> Icons.Rounded.SwapHoriz to Color(0xFF3B82F6)
    NavGuide.Glyph.OPEN -> Icons.Rounded.ViewCarousel to Color(0xFF0EA5E9)
    NavGuide.Glyph.MY_SHIFT -> Icons.Rounded.Today to Color(0xFF22C55E)
    NavGuide.Glyph.SEARCH -> Icons.Rounded.Search to Color(0xFF8B5CF6)
    NavGuide.Glyph.PROFILE -> Icons.Rounded.AccountCircle to Color(0xFFF59E0B)
    NavGuide.Glyph.MODULE -> Icons.Rounded.Apps to Color(0xFFEA580C)
    NavGuide.Glyph.SYNC -> Icons.Rounded.Sync to Color(0xFF22C55E)
    NavGuide.Glyph.BACK -> Icons.Rounded.Undo to Color(0xFF6B7280)
}
