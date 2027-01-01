package com.example.wcc_companion_app.ui.components

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.interaction.InteractionSource
import androidx.compose.foundation.interaction.collectIsPressedAsState
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.composed
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccMotion
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.toneText

/*
 * CA-27 building blocks (David's picks 2026-10-21: Hero refined cards, Glass edge, Rounded icons,
 * labelled actions in today's style). Shapes and numbers are the prototype's (COMPAPP_VISUAL_PROP.html).
 */

/** A status pill: tinted fill, a fine ring and a dot in the status hue; the text in the readable variant. */
@Composable
fun WccPill(
    text: String,
    hue: Color,
    modifier: Modifier = Modifier,
    dot: Boolean = true,
    icon: ImageVector? = null,
    /** A neutral pill (category, plain facts): no hue, sentence case. */
    plain: Boolean = false,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val k = LocalWccScale.current
    val shape = RoundedCornerShape(50)
    Row(
        modifier = modifier
            .height((26 * k).dp)
            .then(
                if (plain) Modifier.glassControl(glass, shape, hairline = true)
                else Modifier
                    .background(hue.copy(alpha = if (glass.isDark) 0.16f else 0.12f), shape)
                    .border(1.dp, hue.copy(alpha = if (glass.isDark) 0.32f else 0.28f), shape)
            )
            .padding(horizontal = (11 * k).dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        if (!plain && dot && icon == null) Box(Modifier.size(6.dp).background(hue, CircleShape))
        if (icon != null) Icon(icon, null, Modifier.size((15 * k).dp), tint = toneText(hue, glass.isDark))
        val style = if (plain) type.pill.copy(letterSpacing = type.pill.letterSpacing * 0.33f) else type.pill
        // a long language steps down before a word is cut (CA-50)
        androidx.compose.foundation.text.BasicText(
            text = if (plain) text else capitals(text),
            style = style.copy(color = if (plain) glass.text2 else toneText(hue, glass.isDark)),
            maxLines = 1,
            softWrap = false,
            overflow = TextOverflow.Ellipsis,
            autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
                minFontSize = androidx.compose.ui.unit.TextUnit(8f, androidx.compose.ui.unit.TextUnitType.Sp),
                maxFontSize = style.fontSize,
                stepSize = androidx.compose.ui.unit.TextUnit(0.5f, androidx.compose.ui.unit.TextUnitType.Sp),
            ),
        )
    }
}

/** Capitals in the app's language: Turkish keeps its dotted i, which a plain uppercase() drops (CA-50). */
@Composable
@androidx.compose.runtime.ReadOnlyComposable
internal fun capitals(text: String): String =
    text.uppercase(androidx.compose.ui.platform.LocalConfiguration.current.locales[0])

/** Uppercase label above a value (fact grids, sheet sections) [prototype .plabel]. */
@Composable
fun WccEyebrow(text: String, modifier: Modifier = Modifier, color: Color = LocalWccGlass.current.text3) {
    Text(capitals(text), modifier = modifier, style = LocalWccType.current.eyebrow, color = color, maxLines = 1, overflow = TextOverflow.Ellipsis)
}

/**
 * A short sheet or panel title: one line, stepping down to fit. Plain text wrapped two short words in the
 * fallback fonts of Hindi and Arabic despite plenty of room (CA-49).
 */
@Composable
fun WccShortTitle(text: String, modifier: Modifier = Modifier) {
    val style = LocalWccType.current.panelTitle
    androidx.compose.foundation.text.BasicText(
        text = text,
        modifier = modifier,
        style = style.copy(color = LocalWccGlass.current.text),
        overflow = TextOverflow.Ellipsis,
        softWrap = false,
        maxLines = 1,
        autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
            minFontSize = 16.sp, maxFontSize = style.fontSize, stepSize = 1.sp
        ),
    )
}

/**
 * A stat tile's figure (lint 2026-10-23): a word value such as "NIGHT" or "6h 07m" was cut to "NIG…";
 * it stays on one line and steps its size down (to 14 sp) until it fits the tile.
 */
@Composable
fun WccTileValue(text: String, modifier: Modifier = Modifier, color: Color = LocalWccGlass.current.text) {
    val style = LocalWccType.current.number
    androidx.compose.foundation.text.BasicText(
        text = text,
        modifier = modifier,
        style = style.copy(color = color, textAlign = TextAlign.Center),
        overflow = TextOverflow.Ellipsis,
        softWrap = false,
        maxLines = 1,
        autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
            minFontSize = 14.sp, maxFontSize = style.fontSize, stepSize = 1.sp
        ),
    )
}

/**
 * A stat tile's label (CA-17): other languages run longer than English ("DATENSÄTZE", "NICHT BESTANDEN"),
 * so the label is never cut to "DATENS…". Words wrap onto a second line, a single long word stays on one
 * line, and either way the size steps down (to 8 sp) until it fits.
 */
@Composable
fun WccTileLabel(text: String, modifier: Modifier = Modifier, color: Color = LocalWccGlass.current.text3) {
    val style = LocalWccType.current.eyebrow
    val upper = capitals(text)
    val lines = if (upper.trim().contains(' ')) 2 else 1
    androidx.compose.foundation.text.BasicText(
        text = upper,
        modifier = modifier,
        style = style.copy(color = color, textAlign = TextAlign.Center),
        overflow = TextOverflow.Ellipsis,
        softWrap = lines > 1,
        maxLines = lines,
        autoSize = androidx.compose.foundation.text.TextAutoSize.StepBased(
            minFontSize = 8.sp, maxFontSize = style.fontSize, stepSize = 0.5.sp
        ),
    )
}

/** Label / value pairs in [columns] columns, under a hairline [prototype .pfacts]. */
@Composable
fun WccFactGrid(facts: List<Pair<String, String>>, columns: Int, modifier: Modifier = Modifier) {
    if (facts.isEmpty()) return
    val glass = LocalWccGlass.current
    val k = LocalWccScale.current
    // CA-75 (Redmi A5, 10 Dec): on a small phone the card is capped by the space left, and its last row of facts was
    // cut in half - "ANNOUNCED BY" with no name under it. A row that does not fit whole is now left out (Details
    // shows every fact).
    Layout(
        content = {
            Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
            facts.chunked(columns).forEach { row ->
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy((16 * k).dp)) {
                    row.forEach { (label, value) ->
                        Column(Modifier.weight(1f)) {
                            WccEyebrow(label)
                            WccFactValue(value)
                        }
                    }
                    repeat(columns - row.size) { Spacer(Modifier.weight(1f)) }
                }
            }
        },
        modifier = modifier.fillMaxWidth(),
    ) { ms, c ->
        val top = (14 * k).dp.roundToPx()
        val gap = (12 * k).dp.roundToPx()
        val free = c.copy(minHeight = 0, maxHeight = Constraints.Infinity)
        val line = ms[0].measure(free)
        val shown = ArrayList<androidx.compose.ui.layout.Placeable>()
        var h = line.height + top
        for (i in 1 until ms.size) {
            val p = ms[i].measure(free)
            val add = (if (shown.isEmpty()) 0 else gap) + p.height
            if (c.hasBoundedHeight && h + add > c.maxHeight) break
            h += add
            shown += p
        }
        // unbounded (an intrinsic pass): the natural width, never arithmetic on Infinity
        val w = if (c.hasBoundedWidth) c.maxWidth else maxOf(line.width, shown.maxOfOrNull { it.width } ?: 0)
        if (shown.isEmpty()) return@Layout layout(w, 0) {}
        layout(w, h) {
            line.place(0, 0)
            var y = line.height + top
            shown.forEachIndexed { i, p ->
                if (i > 0) y += gap
                p.place(0, y)
                y += p.height
            }
        }
    }
}

/**
 * A fact's value; a line break puts a quieter note under it (CA-40: "Jane Doe" over "not in the list",
 * as the web shows it - one line cut the note to "not in…").
 */
@Composable
fun WccFactValue(value: String) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    Text(value.substringBefore('\n'), style = type.value, color = glass.text, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.padding(top = 3.dp))
    if ('\n' in value) {
        Text(value.substringAfter('\n'), style = type.small, color = glass.text2, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.padding(top = 1.dp))
    }
}

/** The round status icon of a hero card: a soft radial tint, a fine ring, the glyph in the readable hue. */
@Composable
fun WccHeroIcon(icon: ImageVector, hue: Color, size: Dp, glyph: Dp, modifier: Modifier = Modifier, emoji: String? = null) {
    val glass = LocalWccGlass.current
    Box(
        modifier = modifier
            .size(size)
            .background(
                Brush.radialGradient(listOf(hue.copy(alpha = if (glass.isDark) 0.30f else 0.20f), hue.copy(alpha = 0.05f))),
                CircleShape
            )
            .border(1.dp, hue.copy(alpha = 0.30f), CircleShape),
        contentAlignment = Alignment.Center
    ) {
        if (emoji != null) Text(emoji, fontSize = androidx.compose.ui.unit.TextUnit(glyph.value * 0.85f, androidx.compose.ui.unit.TextUnitType.Sp))
        else Icon(icon, null, Modifier.size(glyph), tint = toneText(hue, glass.isDark))
    }
}

/** A rounded-square icon tile (landscape / compact rows). */
@Composable
fun WccIconTile(icon: ImageVector, hue: Color, size: Dp, glyph: Dp, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    val shape = RoundedCornerShape(size * 0.33f)
    Box(
        modifier
            .size(size)
            .background(hue.copy(alpha = if (glass.isDark) 0.18f else 0.12f), shape)
            .border(1.dp, hue.copy(alpha = 0.28f), shape),
        contentAlignment = Alignment.Center
    ) { Icon(icon, null, Modifier.size(glyph), tint = toneText(hue, glass.isDark)) }
}

/** Buttons and cards press in a little (scale in the layer, no relayout). */
fun Modifier.pressScale(interaction: InteractionSource): Modifier = composed {
    val pressed by interaction.collectIsPressedAsState()
    val s by animateFloatAsState(if (pressed) WccMotion.PRESS_SCALE else 1f, tween(90), label = "press")
    this.graphicsLayer { scaleX = s; scaleY = s }
}

/** Centre-aligned text helper for cards. */
@Composable
internal fun CardText(text: String, style: androidx.compose.ui.text.TextStyle, color: Color, maxLines: Int, modifier: Modifier = Modifier, align: TextAlign = TextAlign.Center) {
    Text(text, modifier = modifier.fillMaxWidth(), style = style, color = color, maxLines = maxLines, overflow = TextOverflow.Ellipsis, textAlign = align)
}
