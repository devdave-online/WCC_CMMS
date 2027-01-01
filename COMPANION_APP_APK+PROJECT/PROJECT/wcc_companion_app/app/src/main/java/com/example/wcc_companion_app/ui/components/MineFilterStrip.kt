package com.example.wcc_companion_app.ui.components

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccMotion
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.workorders.WorkOrderView

/**
 * All | Mine toggle for Tickets / Work Orders rails — large floor-friendly segments.
 */
@Composable
fun MineFilterStrip(
    mineOnly: Boolean,
    mineCount: Int,
    totalCount: Int,
    onMineOnlyChange: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
) {
    WccSegmented(
        options = listOf(ModuleText.s(R.string.ui_mine_all, totalCount), ModuleText.s(R.string.ui_mine_mine, mineCount)),
        selected = if (mineOnly) 1 else 0,
        onSelect = { onMineOnlyChange(it == 1) },
        modifier = modifier
            .fillMaxWidth()
            .padding(horizontal = 14.dp, vertical = 8.dp),
    )
}

/**
 * CA-109: the Work Orders rail - All | Mine of what is due, and Later (orders planned for days to come) when there are
 * any. Without any it is the same two segments as the Tickets rail.
 */
@Composable
fun WorkOrderFilterStrip(
    view: WorkOrderView,
    dueCount: Int,
    mineCount: Int,
    laterCount: Int,
    onViewChange: (WorkOrderView) -> Unit,
    modifier: Modifier = Modifier,
) {
    WccSegmented(
        options = listOfNotNull(
            ModuleText.s(R.string.ui_mine_all, dueCount),
            ModuleText.s(R.string.ui_mine_mine, mineCount),
            if (laterCount > 0) ModuleText.s(R.string.ui_mine_later, laterCount) else null,
        ),
        selected = view.ordinal,
        onSelect = { onViewChange(WorkOrderView.entries[it]) },
        modifier = modifier
            .fillMaxWidth()
            .padding(horizontal = 14.dp, vertical = 8.dp),
    )
}

private val LABEL_SIDE = 6.dp
private const val MIN_LABEL_SP = 10f

/**
 * CA-27 glass segmented control: a pill track with a filled thumb that glides to the chosen segment
 * (the thumb moves in placement only; nothing re-measures while it slides).
 */
@Composable
internal fun WccSegmented(
    options: List<String>,
    selected: Int,
    onSelect: (Int) -> Unit,
    modifier: Modifier = Modifier,
    height: Dp = 52.dp,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val thumbAt by animateFloatAsState(selected.toFloat(), tween(WccMotion.PANEL_IN_MS, easing = WccMotion.Emphasized), label = "seg_thumb")
    BoxWithConstraints(
        modifier
            .height(height)
            .glassControl(glass, RoundedCornerShape(50))
            .padding(4.dp)
    ) {
        val segW = maxWidth / options.size
        // CA-109: a third of the width is narrow for the longer languages - the size steps down until every
        // label fits, and all of them share it, so no segment looks smaller than its neighbour
        val measurer = rememberTextMeasurer()
        val room = with(LocalDensity.current) { (segW - LABEL_SIDE * 2).toPx() }
        val labelStyle = remember(options, room, type.button, measurer) {
            generateSequence(type.button.fontSize.value) { it - 1f }
                .takeWhile { it >= MIN_LABEL_SP }
                .map { type.button.copy(fontSize = it.sp) }
                .firstOrNull { style -> options.all { measurer.measure(it, style, softWrap = false, maxLines = 1).size.width <= room } }
                ?: type.button.copy(fontSize = MIN_LABEL_SP.sp)
        }
        Box(
            Modifier
                .width(segW)
                .fillMaxHeight()
                .offset { IntOffset((thumbAt * segW.toPx()).toInt(), 0) }
                .background(primary.copy(alpha = if (glass.isDark) 0.30f else 0.16f), RoundedCornerShape(50))
                .border(1.dp, primary.copy(alpha = 0.55f), RoundedCornerShape(50))
        )
        Row(Modifier.fillMaxSize()) {
            options.forEachIndexed { i, label ->
                val interaction = remember { MutableInteractionSource() }
                Box(
                    Modifier
                        .weight(1f)
                        .fillMaxHeight()
                        .semantics { this.selected = i == selected }
                        .pressScale(interaction)
                        .clickable(interaction, indication = null, role = Role.Tab) { onSelect(i) },
                    contentAlignment = Alignment.Center
                ) {
                    val ink = if (i == selected) glass.text else glass.text2
                    Text(label, style = labelStyle, color = ink, maxLines = 1, overflow = TextOverflow.Ellipsis, textAlign = TextAlign.Center)
                }
            }
        }
    }
}
