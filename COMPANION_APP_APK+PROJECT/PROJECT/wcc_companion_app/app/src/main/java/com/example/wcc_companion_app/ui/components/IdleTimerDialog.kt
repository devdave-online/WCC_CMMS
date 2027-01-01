package com.example.wcc_companion_app.ui.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.perf.MotionRules
import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

/** "15 s" / "2 min" in the app's words (CA-57). */
fun idleTimerLabel(ms: Long): String =
    MotionRules.label(ms, { ModuleText.s(R.string.ui_secs, it) }, { ModuleText.s(R.string.ui_tkt_min, it) })

/**
 * CA-57: pick the idle timer. From Profile, [phoneTimeoutMs] offers the phone's own screen timeout first and the
 * button closes; when the app asks (a phone timeout over 5 minutes), [keepLabel] is the "stop after 60 s" answer.
 * [onPick] gets the custom timer in ms, or null for the phone's own.
 */
@Composable
fun IdleTimerDialog(
    intro: String,
    phoneTimeoutMs: Long?,
    selectedMs: Long?,
    onPick: (Long?) -> Unit,
    onDismiss: () -> Unit,
    keepLabel: String? = null,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val options: List<Pair<Long?, String>> = buildList {
        if (phoneTimeoutMs != null) add(null to ModuleText.s(R.string.ui_idle_timer_phone, idleTimerLabel(phoneTimeoutMs)))
        MotionRules.CHOICES_MS.forEach { add(it to idleTimerLabel(it)) }
    }
    WccWindowDialog(onDismissRequest = onDismiss, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 24.dp)
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(start = 20.dp, end = 20.dp, top = 22.dp, bottom = 16.dp)
        ) {
            Text(ModuleText.s(R.string.ui_idle_timer_title), style = type.panelTitle, color = glass.text)
            Text(intro, style = type.small, color = glass.text2, modifier = Modifier.padding(top = 4.dp, bottom = 12.dp))
            Column(
                modifier = Modifier.fillMaxWidth().heightIn(max = 440.dp).verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(6.dp)
            ) {
                options.forEach { (ms, label) ->
                    val selected = keepLabel == null && ms == selectedMs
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
                            .clickable { onPick(ms) }
                            .padding(horizontal = 14.dp, vertical = 12.dp),
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(label, style = type.cardTitleSmall, color = glass.text, modifier = Modifier.weight(1f))
                        if (selected) Icon(Icons.Rounded.CheckCircle, contentDescription = null,
                            tint = toneText(primary, glass.isDark), modifier = Modifier.size(22.dp))
                    }
                }
            }
            WccPrimaryButton(
                label = keepLabel ?: ModuleText.s(R.string.ui_langpicker_ok),
                onClick = onDismiss,
                modifier = Modifier.fillMaxWidth().padding(top = 14.dp),
                height = 52.dp
            )
        }
    }
}
