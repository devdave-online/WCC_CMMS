package com.example.wcc_companion_app.ui.modules

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import com.example.wcc_companion_app.R
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.components.WccDetailHeader
import com.example.wcc_companion_app.ui.components.WccDetailInfoRow
import com.example.wcc_companion_app.ui.components.WccDetailModal
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccSectionHeader
import com.example.wcc_companion_app.ui.components.WccStatusChip
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.toneText

// CA-27: the app's one status palette (PASS = a closed ticket's green, FAIL = an escalated one's red)
private fun statusColor(s: String?): Color = WccStatus.forWord(s) ?: WccStatus.Grey

/** CA-22: one PPCL record, read-only, in the app's shared detail sheet. */
@Composable
fun PpclRecordDetailSheet(detail: PpclRecordDetail, onDismiss: () -> Unit) {
    WccDetailModal(onDismiss = onDismiss) {
        WccDetailHeader(eyebrow = ModuleText.s(R.string.mod_rec_eyebrow), title = detail.title, subtitle = detail.subtitle)
        Row(Modifier.padding(top = 10.dp), verticalAlignment = Alignment.CenterVertically) {
            // the verdict in the app language; the server code picks the colour
            detail.status?.let { WccStatusChip(detail.statusLabel ?: it, statusColor(it)) }
            if (detail.voided) {
                Spacer(Modifier.padding(start = 8.dp))
                WccStatusChip(ModuleText.s(R.string.mod_rec_h_voided), WccStatus.Grey)
            }
        }
        detail.header.forEachIndexed { i, (label, value) ->
            WccDetailInfoRow(label, value, showDivider = i < detail.header.lastIndex)
        }
        detail.sections.forEach { section ->
            Spacer(Modifier.height(16.dp))
            WccSectionHeader(
                title = listOfNotNull(section.name.uppercase(), section.signedBy?.let { ModuleText.s(R.string.mod_rec_set_by, it) }).joinToString(" · "),
                trailing = section.status?.let { s -> { WccStatusChip(section.statusLabel ?: s, statusColor(s)) } },
            )
            section.readings.forEachIndexed { i, r ->
                ReadingRow(r, showDivider = i < section.readings.lastIndex)
            }
        }
        if (detail.sections.isEmpty()) {
            Text(
                ModuleText.s(R.string.mod_rec_no_readings),
                style = LocalWccType.current.body,
                color = LocalWccGlass.current.text2,
                modifier = Modifier.padding(top = 16.dp),
            )
        }
    }
}

@Composable
private fun ReadingRow(r: PpclRecordDetail.Reading, showDivider: Boolean) {
    Column(Modifier.fillMaxWidth()) {
        WccDetailInfoRow(
            label = r.label + if (r.special) " ◆" else "",
            value = listOfNotNull(r.value, (r.statusLabel ?: r.status)?.takeIf { it.isNotBlank() }).joinToString("  ·  "),
            showDivider = false,
        )
        val notes = listOfNotNull(
            r.limits?.let { ModuleText.s(R.string.mod_rec_limits, it) },
            r.samples,
            r.comment,
        )
        if (notes.isNotEmpty()) {
            Text(notes.joinToString("   "), style = LocalWccType.current.small, color = LocalWccGlass.current.text2, modifier = Modifier.padding(bottom = 4.dp))
        }
        r.outOfLimits?.let {
            Text(it, style = LocalWccType.current.small, fontWeight = FontWeight.SemiBold,
                color = toneText(statusColor("FAIL"), LocalWccGlass.current.isDark),
                modifier = Modifier.padding(bottom = 6.dp))
        }
        if (r.history.isNotEmpty()) ValueHistory(r.history)
        if (showDivider) HorizontalDivider(thickness = 1.dp, color = LocalWccGlass.current.hairline)
    }
}

/** CA-111: a dot per step in the step's colour, what happened, then the limits / note / reason and the time. */
@Composable
private fun ValueHistory(lines: List<PpclRecordDetail.HistoryLine>) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Column(
        Modifier
            .fillMaxWidth()
            .padding(start = 4.dp, top = 2.dp, bottom = 10.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        WccEyebrow(ModuleText.s(R.string.mod_rec_hist_title))
        lines.forEach { l ->
            val tone = when (l.tone) {
                null -> null
                "ASK" -> toneText(WccStatus.Amber, glass.isDark)
                else -> toneText(statusColor(l.tone), glass.isDark)
            }
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                Box(Modifier.padding(top = 6.dp).size(8.dp).background(tone ?: glass.text3, CircleShape))
                Column(Modifier.weight(1f)) {
                    Text(l.text, style = type.small, fontWeight = FontWeight.SemiBold, color = tone ?: glass.text2)
                    val below = listOfNotNull(l.extra, l.at?.let(ModuleText::data)).joinToString(" · ")
                    if (below.isNotEmpty()) Text(below, style = type.small, color = glass.text2)
                }
            }
        }
    }
}
