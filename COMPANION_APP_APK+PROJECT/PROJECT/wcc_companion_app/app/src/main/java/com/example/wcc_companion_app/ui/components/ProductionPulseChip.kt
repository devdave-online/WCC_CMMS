package com.example.wcc_companion_app.ui.components

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.ShowChart
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.repository.ProductionAwarenessRepository
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.toneText

/** The pulse's headline, from the numbers the two health answers gave. Without them: "online", never a made-up 0. */
internal fun pulseLabel(p: ProductionAwarenessRepository.ProductionPulse): String = when {
    p.mesOk && p.mesCounted && p.openLogs > 0 ->
        if (p.openLogs == 1) ModuleText.s(R.string.ui_pulse_activity_one) else ModuleText.s(R.string.ui_pulse_activity_many, p.openLogs)
    p.mesOk && p.mesCounted ->
        if (p.mesLines == 1) ModuleText.s(R.string.ui_pulse_exec_one) else ModuleText.s(R.string.ui_pulse_exec_many, p.mesLines)
    p.mesOk -> ModuleText.s(R.string.ui_pulse_prod_online)
    else -> ModuleText.s(R.string.ui_pulse_proc_online)
}

internal fun pulseDetail(p: ProductionAwarenessRepository.ProductionPulse): String = listOfNotNull(
    if (!p.mesOk) null
    else if (p.mesCounted) ModuleText.s(R.string.ui_pulse_mes_counts, p.mesLines, p.openLogs)
    else ModuleText.s(R.string.ui_pulse_mes_online),
    if (!p.ppclOk) null
    else if (p.ppclCounted) ModuleText.s(R.string.ui_pulse_qual_counts, p.ppclRecords, p.ppclLines)
    else ModuleText.s(R.string.ui_pulse_qual_online),
).joinToString(" · ")

/**
 * Compact read-only MES/QUAL pulse chip (plant health endpoints).
 * [compact] = one-line for rail cards; full = title + detail for modals.
 * CA-27: a tinted glass strip with a rounded chart icon (no emoji); red while logs are open.
 */
@Composable
fun ProductionPulseChip(
    pulse: ProductionAwarenessRepository.ProductionPulse,
    modifier: Modifier = Modifier,
    compact: Boolean = false,
    assetLine: String? = null,
) {
    if (!pulse.available) return

    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val hue = if (pulse.openLogs > 0) Color(0xFFEF4444) else MaterialTheme.colorScheme.primary
    val fg = toneText(hue, glass.isDark)
    val shape = RoundedCornerShape(if (compact) 14.dp else 18.dp)

    Row(
        modifier = modifier
            .fillMaxWidth()
            .background(hue.copy(alpha = if (glass.isDark) 0.12f else 0.08f), shape)
            .border(1.dp, hue.copy(alpha = 0.28f), shape)
            .padding(horizontal = if (compact) 12.dp else 14.dp, vertical = if (compact) 8.dp else 12.dp),
        verticalAlignment = if (compact) Alignment.CenterVertically else Alignment.Top
    ) {
        Icon(Icons.Rounded.ShowChart, null, tint = fg, modifier = Modifier.size(if (compact) 18.dp else 20.dp))
        Spacer(Modifier.width(10.dp))
        Column(Modifier.fillMaxWidth()) {
            if (!compact) {
                WccEyebrow(ModuleText.s(R.string.ui_pulse_title))
                Spacer(modifier = Modifier.height(3.dp))
            }
            Text(
                text = pulseLabel(pulse),
                style = if (compact) type.small else type.cardTitleSmall,
                color = fg,
                maxLines = if (compact) 1 else 2,
                overflow = TextOverflow.Ellipsis
            )
            if (!compact) {
                Text(pulseDetail(pulse), style = type.small, color = glass.text2, modifier = Modifier.padding(top = 2.dp))
            }
            if (!compact) {
                assetLine?.takeIf { it.isNotBlank() }?.let { line ->
                    Text(ModuleText.s(R.string.ui_pulse_asset_line, line), style = type.small, color = glass.text3, modifier = Modifier.padding(top = 2.dp))
                }
            }
        }
    }
}
