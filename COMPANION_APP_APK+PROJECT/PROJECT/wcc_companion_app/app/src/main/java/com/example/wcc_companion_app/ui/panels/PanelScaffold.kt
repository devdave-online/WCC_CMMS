package com.example.wcc_companion_app.ui.panels

import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.R
import android.content.res.Configuration
import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.ChevronRight
import androidx.compose.material.icons.rounded.KeyboardArrowDown
import androidx.compose.material.icons.rounded.KeyboardArrowLeft
import androidx.compose.material.icons.rounded.KeyboardArrowRight
import androidx.compose.material.icons.rounded.KeyboardArrowUp
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChange
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.isTabletLayout
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import kotlin.math.abs
import kotlin.math.hypot

/** Which end of the category rail a panel is entered from. */
enum class PanelEdge { START, END }

/**
 * Shared chrome for the rail-end panels (My Shift, Search).
 *
 * NO close button by design — this is a shop-floor app and a gloved hand cannot hit a
 * small target. A panel is dismissed by swiping back the way you came:
 *
 *   portrait  START (My Shift) entered swiping RIGHT -> close by swiping LEFT
 *             END   (Search)   entered swiping LEFT  -> close by swiping RIGHT
 *   landscape START entered swiping DOWN -> close by swiping UP
 *             END   entered swiping UP   -> close by swiping DOWN
 *
 * In landscape the close axis collides with the body's vertical scrolling, so there the
 * gesture only fires once the scroll has reached the matching boundary — the same
 * "overscroll to leave" rule UserProfileView already uses. Portrait has no conflict
 * (close is horizontal, scroll is vertical) so it fires anywhere on the panel.
 *
 * The system Back button remains a second, equally target-free way out.
 *
 * CA-27 look: the heading at panel-title size, the way back as a small pill (an arrow + words),
 * glass groups; on a tablet the content is a 640 dp column in the middle.
 */
@Composable
fun PanelScaffold(
    isDark: Boolean,
    title: String,
    subtitle: String? = null,
    edge: PanelEdge,
    onClose: () -> Unit,
    header: @Composable ColumnScope.() -> Unit = {},
    content: @Composable ColumnScope.() -> Unit
) {
    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    val scrollState = rememberScrollState()
    val glass = LocalWccGlass.current
    val type = LocalWccType.current

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(if (isDark) Color.Black.copy(alpha = 0.40f) else Color.White.copy(alpha = 0.45f))
            .swipeToClose(edge, isLandscape, scrollState, onClose),
        contentAlignment = Alignment.TopCenter
    ) {
        Column(
            modifier = Modifier
                .fillMaxHeight()
                .then(if (isTabletLayout()) Modifier.widthIn(max = 640.dp) else Modifier)
                .fillMaxWidth()
                .statusBarsPadding()
                .displayCutoutPadding()
                .navigationBarsPadding()
                .imePadding()
                .padding(horizontal = 20.dp)
        ) {
            Column(modifier = Modifier.padding(top = 18.dp, bottom = 18.dp)) {
                com.example.wcc_companion_app.ui.components.WccShortTitle(title)
                if (subtitle != null) {
                    Text(text = subtitle, style = type.small.copy(fontSize = type.small.fontSize * 1.08f), color = glass.text2, modifier = Modifier.padding(top = 4.dp))
                }
                // Replaces the close button: tells the user how to get out, without asking them to hit anything.
                SwipeHint(edge, isLandscape, Modifier.padding(top = 12.dp))
            }

            header()

            Column(
                modifier = Modifier
                    .fillMaxSize()
                    .verticalScroll(scrollState),
                verticalArrangement = Arrangement.spacedBy(16.dp)
            ) {
                content()
                Spacer(modifier = Modifier.height(32.dp))
            }
        }
    }
}

/** "‹ Swipe left to go back" as a small glass pill. */
@Composable
private fun SwipeHint(edge: PanelEdge, isLandscape: Boolean, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    val (icon, text) = when {
        isLandscape && edge == PanelEdge.START -> Icons.Rounded.KeyboardArrowUp to ModuleText.s(R.string.mod_panel_back_up)
        isLandscape -> Icons.Rounded.KeyboardArrowDown to ModuleText.s(R.string.mod_panel_back_down)
        edge == PanelEdge.START -> Icons.Rounded.KeyboardArrowLeft to ModuleText.s(R.string.mod_panel_back_left)
        else -> Icons.Rounded.KeyboardArrowRight to ModuleText.s(R.string.mod_panel_back_right)
    }
    Row(
        modifier = modifier
            .height(28.dp)
            .glassControl(glass, RoundedCornerShape(50), hairline = true)
            .padding(start = 6.dp, end = 12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Icon(icon, null, tint = glass.text2, modifier = Modifier.size(18.dp))
        Spacer(Modifier.width(4.dp))
        Text(text, style = LocalWccType.current.small.copy(fontSize = LocalWccType.current.small.fontSize * 0.92f), color = glass.text2, maxLines = 1)
    }
}

/**
 * Observes drags on the Initial pass, so the body can still scroll normally while we watch
 * for the dismiss gesture. In portrait a drag that is clearly sideways is taken (consumed):
 * it is the close swipe, not a press, and the row under the finger had opened on release
 * as well (CA-53). A vertical drag is never taken.
 */
private fun Modifier.swipeToClose(
    edge: PanelEdge,
    isLandscape: Boolean,
    scrollState: ScrollState,
    onClose: () -> Unit
): Modifier = this.pointerInput(edge, isLandscape) {
    val threshold = 120f
    val slop = viewConfiguration.touchSlop
    awaitEachGesture {
        awaitFirstDown(pass = PointerEventPass.Initial)
        var dx = 0f
        var dy = 0f
        var sideways: Boolean? = null    // decided once, when the finger has moved past the touch slop
        do {
            val event = awaitPointerEvent(pass = PointerEventPass.Initial)
            event.changes.firstOrNull()?.let { change ->
                dx += change.positionChange().x
                dy += change.positionChange().y
            }
            if (!isLandscape && sideways == null && hypot(dx, dy) > slop) sideways = abs(dx) > abs(dy)
            if (sideways == true) event.changes.forEach { it.consume() }
        } while (event.changes.any { it.pressed })

        val shouldClose = if (!isLandscape) {
            // Horizontal close swipe — never fights the vertical body scroll.
            if (edge == PanelEdge.START) dx < -threshold else dx > threshold
        } else {
            // Vertical close swipe — only past the matching scroll boundary.
            if (edge == PanelEdge.START) {
                dy < -threshold && scrollState.value >= scrollState.maxValue
            } else {
                dy > threshold && scrollState.value <= 0
            }
        }
        if (shouldClose) onClose()
    }
}

/**
 * A group inside a panel: its title as a small label above (a trailing "(n)" becomes a count pill),
 * then the content on one glass card.
 */
@Composable
fun PanelCard(
    isDark: Boolean,
    title: String,
    content: @Composable ColumnScope.() -> Unit
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val m = Regex("""^(.*?)\s*\((\d+)\)\s*$""").matchEntire(title)
    val label = m?.groupValues?.get(1) ?: title
    val count = m?.groupValues?.get(2)
    Column(Modifier.fillMaxWidth()) {
        Row(
            modifier = Modifier.padding(start = 4.dp, top = 6.dp, bottom = 10.dp),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp)
        ) {
            WccEyebrow(label)
            if (count != null) {
                Text(
                    count,
                    style = type.eyebrow,
                    color = glass.text2,
                    modifier = Modifier
                        .glassControl(glass, RoundedCornerShape(50), hairline = true)
                        .padding(horizontal = 8.dp, vertical = 2.dp)
                )
            }
        }
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape((20 * LocalWccScale.current).dp), elevation = 8.dp)
                .padding(horizontal = 16.dp, vertical = 12.dp),
            content = content
        )
    }
}

/** Empty-state line so a panel never renders as a blank void. */
@Composable
fun PanelEmpty(text: String) {
    Text(
        text = text,
        style = LocalWccType.current.body,
        color = LocalWccGlass.current.text2,
        modifier = Modifier.padding(vertical = 8.dp)
    )
}

/**
 * One line in a panel group: a status dot, an ID (mono) over a title, a trailing figure and a chevron
 * when it opens something. 56 dp tall at least, for gloves.
 */
@Composable
fun PanelRow(
    title: String,
    id: String? = null,
    subtitle: String? = null,
    dot: Color? = null,
    trailing: String? = null,
    trailingColor: Color? = null,
    subtitleLines: Int = 1,
    onClick: (() -> Unit)? = null,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 52.dp)
            .then(if (onClick != null) Modifier.clickable(indication = null, interactionSource = remember { MutableInteractionSource() }, onClick = onClick) else Modifier)
            .padding(vertical = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        if (dot != null) Box(Modifier.size(8.dp).background(dot, CircleShape))
        Column(Modifier.weight(1f)) {
            if (!id.isNullOrBlank()) Text(id, style = type.mono.copy(fontSize = type.mono.fontSize * 0.93f), color = glass.text2, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(title, style = type.value.copy(fontSize = type.value.fontSize * 1.07f), color = glass.text, maxLines = 2, overflow = TextOverflow.Ellipsis)
            if (!subtitle.isNullOrBlank()) Text(subtitle, style = type.small, color = glass.text2, maxLines = subtitleLines, overflow = TextOverflow.Ellipsis)
        }
        if (!trailing.isNullOrBlank()) Text(trailing, style = type.small, color = trailingColor ?: glass.text2, maxLines = 1)
        if (onClick != null) Icon(Icons.Rounded.ChevronRight, null, tint = glass.text3, modifier = Modifier.size(20.dp))
    }
}

/** A hairline between [PanelRow]s. */
@Composable
fun PanelDivider() {
    Box(Modifier.fillMaxWidth().height(1.dp).background(LocalWccGlass.current.hairline))
}
