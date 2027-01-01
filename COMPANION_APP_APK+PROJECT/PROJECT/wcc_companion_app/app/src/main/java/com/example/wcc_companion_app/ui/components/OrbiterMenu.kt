package com.example.wcc_companion_app.ui.components

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.WccTokens
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

data class OrbiterAction(
    val icon: ImageVector,
    val label: String,
    val onClick: () -> Unit,
    /** The action's meaning (Close out = closed green, Hold = hold grey): tints a secondary action's icon. */
    val color: androidx.compose.ui.graphics.Color? = null
)

/**
 * The action dock under a rail card. CA-27 "Labelled" (David: "labeled but keep visual style … human
 * centric design across the whole compapp"; then "make it fit our styling" for the grey Hold disc):
 * the first action is the card's main one, a labelled pill in the module colour; any other action is a
 * labelled glass pill, its icon tinted with its meaning. Every action says what it does, nothing
 * looks disabled when it is not, and there is no bubble around the buttons.
 *
 * The dock keeps its space when the card is not focused (it fades and drops 8 dp instead of
 * collapsing), so a card never changes height or jumps while the rail moves. The fade is read only in
 * graphicsLayers, so it costs no recomposition per frame. CA-63 (David, 7 Dec): each button fades itself
 * together with its own shadow; a fade of the whole dock was drawn as one picture cut to the dock's box, so the
 * button's shadow showed as a hard rectangle for 0.1 s and then jumped to its soft place.
 */
@Composable
fun OrbiterMenu(
    actions: List<OrbiterAction>,
    visible: Boolean,
    /**
     * CA-87 (Redmi A5 landscape, 10 Dec): two buttons stacked instead of side by side - beside a phone's landscape card
     * they left it "TL…", "…" (Toolings with Details + Scan a tool).
     */
    stacked: Boolean = false,
) {
    if (actions.isEmpty()) return
    val k = LocalWccScale.current
    val shown = animateFloatAsState(if (visible) 1f else 0f, tween(180), label = "dock")
    val dock = Modifier
        .padding(horizontal = WccTokens.spaceMd)
        .padding(top = 2.dp, bottom = WccTokens.spaceSm)
        .graphicsLayer { translationY = (1f - shown.value) * 8.dp.toPx() }   // no alpha here: see above
    val fade = { shown.value }
    val gap = (12 * k).dp
    if (stacked && actions.size > 1) {
        Column(
            modifier = dock.width(IntrinsicSize.Max),
            verticalArrangement = Arrangement.spacedBy(gap),
        ) {
            actions.forEachIndexed { i, a ->
                OrbiterButton(a, enabled = visible, main = i == 0, modifier = Modifier.fillMaxWidth(), fade = fade)
            }
        }
        return
    }
    if (actions.size == 2) {
        // whole when they fit, else both step down together ([buttonSplit], CA-50): sharing by label length left
        // Malayalam's "Hold" as "..." beside a long "Resume"
        Layout(
            content = {
                OrbiterButton(actions[0], enabled = visible, main = true, fade = fade)
                OrbiterButton(actions[1], enabled = visible, main = false, fade = fade)
            },
            modifier = dock,
        ) { (a, b), c ->
            val space = gap.roundToPx()
            val wa = a.maxIntrinsicWidth(c.maxHeight)
            val wb = b.maxIntrinsicWidth(c.maxHeight)
            // unbounded (an intrinsic pass): the natural widths, never arithmetic on Infinity
            val chrome = ((BUTTON_START + BUTTON_ICON + BUTTON_ICON_GAP + BUTTON_END) * k).dp.roundToPx()
            val (sa, sb) = if (c.hasBoundedWidth) buttonSplit((c.maxWidth - space).coerceAtLeast(0), wa, wb, chrome) else wa to wb
            val pa = a.measure(Constraints(maxWidth = sa))
            val pb = b.measure(Constraints(maxWidth = sb))
            val h = maxOf(pa.height, pb.height)
            layout(pa.width + space + pb.width, h) {
                pa.placeRelative(0, (h - pa.height) / 2)
                pb.placeRelative(pa.width + space, (h - pb.height) / 2)
            }
        }
        return
    }
    Row(
        modifier = dock,
        horizontalArrangement = Arrangement.spacedBy(gap),
        verticalAlignment = Alignment.CenterVertically
    ) {
        // the room is shared by how long each label is; a pill takes only what it needs of its share
        actions.forEachIndexed { i, a ->
            OrbiterButton(a, enabled = visible, main = i == 0, modifier = Modifier.weight(a.label.length + 8f, fill = false), fade = fade)
        }
    }
}

private const val BUTTON_START = 18
private const val BUTTON_ICON = 23
private const val BUTTON_ICON_GAP = 9
private const val BUTTON_END = 22

/**
 * The widths two card buttons get on one row of [available] px: whole when they fit; otherwise the words share what the
 * icon and padding of each ([chrome]) leave, by their lengths, so both step down to about the same size (CA-50).
 */
internal fun buttonSplit(available: Int, first: Int, second: Int, chrome: Int): Pair<Int, Int> {
    if (first + second <= available) return first to second
    val words = first + second - 2 * chrome
    val room = (available - 2 * chrome).coerceAtLeast(0)
    val a = chrome + if (words > 0) (room.toLong() * (first - chrome) / words).toInt() else room / 2
    return a to (available - a).coerceAtLeast(0)
}

@Composable
fun OrbiterButton(
    action: OrbiterAction,
    enabled: Boolean = true,
    main: Boolean = true,
    modifier: Modifier = Modifier,
    /** the dock's fade, applied by the layer that casts the button's shadow (CA-63) */
    fade: (() -> Float)? = null,
) {
    val k = LocalWccScale.current
    val glass = LocalWccGlass.current
    val primary = MaterialTheme.colorScheme.primary
    val onPrimary = MaterialTheme.colorScheme.onPrimary
    val interaction = remember { MutableInteractionSource() }
    val shape = RoundedCornerShape(50)
    // 56 dp tall (the prototype's .pbtn; gloves get the whole pill as the target, and it is wider than tall)
    val height = (56 * k).dp
    Row(
        modifier = modifier
            .height(height)
            .widthIn(min = height)
            .pressScale(interaction)
            .then(
                if (main) Modifier
                    .then(
                        if (fade == null) Modifier.shadow(10.dp, shape, ambientColor = primary, spotColor = primary)
                        else Modifier.graphicsLayer {
                            // Modifier.shadow(10.dp, shape) plus the fade, on the one layer
                            shadowElevation = 10.dp.toPx()
                            this.shape = shape
                            clip = true
                            ambientShadowColor = primary
                            spotShadowColor = primary
                            alpha = fade()
                        }
                    )
                    .background(primary, shape)
                else Modifier.glassSurface(glass, shape, elevation = 8.dp, alpha = fade)
            )
            .clickable(
                interactionSource = interaction,
                indication = null,
                enabled = enabled,
                role = Role.Button,
                onClick = action.onClick
            )
            .padding(start = (BUTTON_START * k).dp, end = (BUTTON_END * k).dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.Center
    ) {
        Icon(
            imageVector = action.icon,
            contentDescription = null,
            tint = when {
                main -> onPrimary
                // a grey meaning (Hold) would vanish on dark glass: the secondary text colour instead
                glass.isDark && action.color == com.example.wcc_companion_app.ui.theme.WccStatus.Grey -> glass.text2
                else -> toneText(action.color ?: primary, glass.isDark)
            },
            modifier = Modifier.size((BUTTON_ICON * k).dp)
        )
        Spacer(Modifier.width((BUTTON_ICON_GAP * k).dp))
        WccButtonLabel(action.label, if (main) onPrimary else glass.text, Modifier.weight(1f, fill = false))
    }
}
