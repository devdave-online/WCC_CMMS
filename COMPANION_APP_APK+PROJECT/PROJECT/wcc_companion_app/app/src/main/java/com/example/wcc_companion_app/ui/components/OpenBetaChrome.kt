package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Science
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.BuildConfig
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface

/** Compact top strip: Open Beta channel + version for field support. CA-27: a slim glass strip. */
@Composable
fun OpenBetaBanner(
    onDismiss: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    Row(
        modifier = modifier
            .fillMaxWidth()
            .background(primary.copy(alpha = if (glass.isDark) 0.14f else 0.08f))
            .padding(start = 16.dp, end = 8.dp, top = 6.dp, bottom = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.SpaceBetween
    ) {
        Box(Modifier.size(6.dp).background(primary, CircleShape))
        Spacer(Modifier.width(10.dp))
        Column(modifier = Modifier.weight(1f)) {
            Text(ModuleText.s(R.string.ui_beta_title, BuildConfig.DISPLAY_VERSION), style = type.chip, color = glass.text)
            Text(ModuleText.s(R.string.ui_beta_banner_sub), style = type.small, color = glass.text2, maxLines = 1)
        }
        val interaction = remember { MutableInteractionSource() }
        Box(
            Modifier
                .height(36.dp)
                .pressScale(interaction)
                .glassControl(glass, RoundedCornerShape(50), hairline = true)
                .clickable(interaction, indication = null, onClick = onDismiss)
                .padding(horizontal = 14.dp),
            contentAlignment = Alignment.Center
        ) { Text(ModuleText.s(R.string.ui_beta_got_it), style = type.chip, color = glass.text) }
    }
}

/** First-run disclaimer for Open Beta 1.0.0 (in-app only). */
@Composable
fun OpenBetaDisclaimerDialog(
    onAccept: () -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    WccWindowDialog(
        onDismissRequest = { /* must accept */ },
        properties = DialogProperties(usePlatformDefaultWidth = false, dismissOnBackPress = false, dismissOnClickOutside = false)
    ) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 24.dp)
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(22.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            WccIconTile(Icons.Rounded.Science, MaterialTheme.colorScheme.primary, size = 48.dp, glyph = 26.dp)
            WccEyebrow(ModuleText.s(R.string.ui_beta_title, BuildConfig.DISPLAY_VERSION))
            Text(ModuleText.s(R.string.app_name), style = type.panelTitle, color = glass.text)
            Text(ModuleText.s(R.string.ui_beta_intro), style = type.value, color = glass.text)
            listOf(
                R.string.ui_beta_note_offline,
                R.string.ui_beta_note_safety,
                R.string.ui_beta_note_biometric,
                R.string.ui_beta_note_language,
            ).forEach { note ->
                Row(verticalAlignment = Alignment.Top) {
                    Box(Modifier.padding(top = 8.dp).size(5.dp).background(glass.text3, CircleShape))
                    Spacer(Modifier.width(10.dp))
                    Text(ModuleText.s(note), style = type.small, color = glass.text2)
                }
            }
            // the version code goes in as text (%s): a %d would print it in the language's own digits
            Text(
                ModuleText.s(R.string.ui_beta_build, BuildConfig.VERSION_NAME, BuildConfig.VERSION_CODE.toString(), BuildConfig.CHANNEL),
                style = type.mono,
                color = glass.text3
            )
            Spacer(Modifier.height(2.dp))
            WccPrimaryButton(label = ModuleText.s(R.string.ui_beta_accept), onClick = onAccept, modifier = Modifier.fillMaxWidth(), height = 52.dp)
        }
    }
}

@Composable
fun AppVersionFooter(modifier: Modifier = Modifier) {
    Text(
        text = ModuleText.s(R.string.ui_beta_footer, BuildConfig.DISPLAY_VERSION, BuildConfig.VERSION_NAME, BuildConfig.VERSION_CODE.toString()),
        modifier = modifier.padding(vertical = 4.dp),
        style = LocalWccType.current.small,
        color = LocalWccGlass.current.text3
    )
}
