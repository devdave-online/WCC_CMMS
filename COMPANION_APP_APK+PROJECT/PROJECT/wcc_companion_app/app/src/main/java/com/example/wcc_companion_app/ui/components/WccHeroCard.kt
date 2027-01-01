package com.example.wcc_companion_app.ui.components

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccScale
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

/** One pill on a card. */
@Immutable
data class PillSpec(
    val text: String,
    val hue: Color,
    val dot: Boolean = true,
    val icon: ImageVector? = null,
    val plain: Boolean = false,
)

/**
 * What a rail card shows, whatever the rail (CA-27 "Hero, refined"): status pills on top, the round
 * status icon, the ID, the title (the machine / the job), a description, and a facts grid. Module
 * rails use [stats] (figure tiles) or [lines] instead of facts; parts use [big] for the stock figure.
 */
@Immutable
data class HeroModel(
    val icon: ImageVector,
    val hue: Color,
    val title: String,
    val id: String? = null,
    val body: String? = null,
    val pills: List<PillSpec> = emptyList(),
    val facts: List<Pair<String, String>> = emptyList(),
    /** Parts: the big stock figure and its caption ("0", "of 5 minimum"). */
    val big: Pair<String, String>? = null,
    /** Module Stats cards: (label, value). */
    val stats: List<Pair<String, String>>? = null,
    /** Module Entry cards: one line each. */
    val lines: List<String>? = null,
    /** An emoji in place of [icon] (PCM ladder tiers carry the web's own). */
    val emoji: String? = null,
    /** A closing caption under everything (module Stats footnotes). */
    val caption: String? = null,
)

/**
 * The widths two pills get on one row of [available] px (CA-39): both whole when they fit; otherwise the
 * shorter keeps its width (at most half) and the longer is cut to the rest. "NOT FULLY REGISTERED" beside
 * "CRIT A" used to be cut at half the row with room to spare.
 */
internal fun pillSplit(available: Int, first: Int, second: Int): Pair<Int, Int> {
    if (first + second <= available) return first to second
    val half = available / 2
    return if (first <= second) first.coerceAtMost(half).let { it to available - it }
    else second.coerceAtMost(half).let { available - it to it }
}

/**
 * A status beside a neutral pill (a category, which the card's facts repeat): the status stays whole and the neutral
 * one takes what is left, or goes when that is less than [smallest] (CA-50: a long status was cut in Tamil).
 */
internal fun statusFirstSplit(available: Int, status: Int, neutral: Int, smallest: Int): Pair<Int, Int> {
    if (status + neutral <= available) return status to neutral
    val whole = status.coerceAtMost(available)
    val rest = available - whole
    return whole to if (rest < smallest) 0 else rest
}

/** The top pills of a portrait card: the first at the start, the second at the end, split by [pillSplit] or [statusFirstSplit]. */
@Composable
private fun PillPair(first: PillSpec?, second: PillSpec?) {
    Layout(
        content = {
            first?.let { WccPill(it.text, it.hue, dot = it.dot, icon = it.icon, plain = it.plain) } ?: Spacer(Modifier)
            second?.let { WccPill(it.text, it.hue, dot = it.dot, icon = it.icon, plain = it.plain) } ?: Spacer(Modifier)
        },
        modifier = Modifier.fillMaxWidth(),
    ) { (a, b), c ->
        val gap = 8.dp.roundToPx()
        val wa = a.maxIntrinsicWidth(c.maxHeight)
        val wb = b.maxIntrinsicWidth(c.maxHeight)
        // unbounded (an intrinsic pass): report the natural width, never arithmetic on Infinity
        val width = if (c.hasBoundedWidth) c.maxWidth else wa + gap + wb
        val room = (width - gap).coerceAtLeast(0)
        val (sa, sb) = if (first != null && second?.plain == true) statusFirstSplit(room, wa, wb, 64.dp.roundToPx()) else pillSplit(room, wa, wb)
        val pa = a.measure(Constraints(maxWidth = sa))
        val pb = b.measure(Constraints(maxWidth = sb))
        val h = maxOf(pa.height, pb.height)
        layout(width, h) {
            pa.placeRelative(0, (h - pa.height) / 2)
            pb.placeRelative(width - pb.width, (h - pb.height) / 2)
        }
    }
}

/** Portrait hero card [prototype propCard, card = 'hero']. Sized to its content, capped by [maxHeight]. */
@Composable
fun HeroCard(
    model: HeroModel,
    modifier: Modifier = Modifier,
    columns: Int = 2,
    maxFacts: Int = columns * 2,
    footer: (@Composable ColumnScope.() -> Unit)? = null,
    /**
     * CA-75 (Redmi A5, 10 Dec): a short screen's card - smaller icon, tighter spacing - so every fact still fits
     * (the last row was cut to its labels). [RailItemScaffold] picks it only when the full card does not fit.
     */
    compact: Boolean = false,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val k = LocalWccScale.current
    val shape = RoundedCornerShape((28 * k).dp)
    Column(
        modifier = modifier
            .glassSurface(glass, shape, glow = model.hue)
            .padding(((if (compact) 16 else 20) * k).dp),
    ) {
        // CA-27: one card for every module - the status pills lead (top-left, as on a ticket), the same
        // icon and text sizes; a module's figures (stats) or rows (lines) take the facts grid's place.
        if (model.pills.isNotEmpty()) {
            PillPair(model.pills.getOrNull(0), model.pills.getOrNull(1))
            Spacer(Modifier.height(((if (compact) 10 else 18) * k).dp))
        } else Spacer(Modifier.height((4 * k).dp))

        Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
            if (compact) WccHeroIcon(model.icon, model.hue, size = (46 * k).dp, glyph = (23 * k).dp, emoji = model.emoji)
            else WccHeroIcon(model.icon, model.hue, size = (64 * k).dp, glyph = (31 * k).dp, emoji = model.emoji)
        }
        Spacer(Modifier.height(((if (compact) 8 else 14) * k).dp))
        model.id?.takeIf { it.isNotBlank() }?.let { CardText(it, type.mono, glass.text2, 1) }
        CardText(model.title, type.cardTitle, glass.text, 2, Modifier.padding(top = 4.dp))
        when {
            model.big != null -> Row(
                Modifier.fillMaxWidth().padding(top = 10.dp),
                horizontalArrangement = Arrangement.Center,
                verticalAlignment = Alignment.Bottom
            ) {
                Text(model.big.first, style = type.number.copy(fontSize = type.number.fontSize * 1.7f, lineHeight = type.number.fontSize * 1.75f), color = toneText(model.hue, glass.isDark))
                Spacer(Modifier.width(8.dp))
                Text(model.big.second, style = type.small, color = glass.text2, modifier = Modifier.padding(bottom = 6.dp))
            }
            !model.body.isNullOrBlank() -> CardText(model.body, type.body, glass.text2, 3, Modifier.padding(top = 8.dp))
        }
        model.stats?.let { stats ->
            val n = if (stats.size == 3) 3 else 2
            Spacer(Modifier.height((16 * k).dp))
            stats.chunked(n).forEachIndexed { r, row ->
                if (r > 0) Spacer(Modifier.height((10 * k).dp))
                Row(Modifier.height(IntrinsicSize.Min), horizontalArrangement = Arrangement.spacedBy((10 * k).dp)) {
                    row.forEach { (label, value) ->
                        Column(
                            Modifier.weight(1f)
                                .fillMaxHeight()
                                .glassControl(glass, RoundedCornerShape((16 * k).dp), hairline = true)
                                .padding(vertical = (12 * k).dp, horizontal = (8 * k).dp),
                            horizontalAlignment = Alignment.CenterHorizontally,
                            verticalArrangement = Arrangement.Top     // the figures line up across a row
                        ) {
                            WccTileValue(value)
                            WccTileLabel(label, Modifier.padding(top = 6.dp))
                        }
                    }
                    // a short last row stretches its tiles instead of leaving a gap (5 figures: 2 + 2 + 1 wide)
                }
            }
        }
        model.lines?.takeIf { it.isNotEmpty() }?.let { lines ->
            Spacer(Modifier.height((16 * k).dp))
            Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
            lines.forEachIndexed { i, l ->
                if (i > 0) Box(Modifier.fillMaxWidth().height(1.dp).background(glass.hairline))
                Text(l, style = type.value, color = glass.text, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.padding(vertical = (10 * k).dp))
            }
        }
        if (model.facts.isNotEmpty()) {
            Spacer(Modifier.height(((if (compact) 10 else 16) * k).dp))
            WccFactGrid(model.facts.take(maxFacts), columns)
        }
        model.caption?.takeIf { it.isNotBlank() }?.let { CardText(it, type.small, glass.text3, 2, Modifier.padding(top = (12 * k).dp)) }
        footer?.invoke(this)
    }
}

/**
 * How many facts fit beside the title on a tablet landscape card (CA-39): all of them while the title keeps
 * its whole width, or at least [titleShare] of the row; the facts give way first (Details shows them all).
 * A placeholder's "NOT FULLY REGISTERED" pill left "3-Axis ..." of the machine's name.
 */
internal fun landscapeFactCount(available: Int, title: Int, fact: Int, gap: Int, between: Int, facts: Int, titleShare: Float = 0.55f): Int {
    val keep = minOf(title, (available * titleShare).toInt())
    return (facts downTo 0).first { available - factsWidth(it, fact, gap, between) >= keep }
}

private fun factsWidth(n: Int, fact: Int, gap: Int, between: Int) = if (n == 0) 0 else gap + n * fact + (n - 1) * between

/** The ID + title + body of a tablet landscape card, and the facts at its end that [landscapeFactCount] keeps. */
@Composable
private fun HeadingAndFacts(heading: @Composable () -> Unit, facts: List<Pair<String, String>>, modifier: Modifier) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val k = LocalWccScale.current
    Layout(
        content = {
            Box { heading() }
            facts.forEach { (l, v) ->
                Column(Modifier.width((130 * k).dp)) {
                    WccEyebrow(l)
                    WccFactValue(v)
                }
            }
        },
        modifier = modifier,
    ) { ms, c ->
        val gap = (16 * k).dp.roundToPx()
        val between = (20 * k).dp.roundToPx()
        val fact = (130 * k).dp.roundToPx()
        val title = ms[0].maxIntrinsicWidth(c.maxHeight)
        val all = factsWidth(facts.size, fact, gap, between)
        // unbounded (an intrinsic pass): report the natural width, never arithmetic on Infinity
        val width = if (c.hasBoundedWidth) c.maxWidth else title + all
        val n = landscapeFactCount(width, title, fact, gap, between, facts.size)
        val used = factsWidth(n, fact, gap, between)
        val head = ms[0].measure(Constraints(maxWidth = (width - used).coerceAtLeast(0)))
        val shown = ms.drop(1).take(n).map { it.measure(Constraints.fixedWidth(fact)) }
        val h = maxOf(head.height, shown.maxOfOrNull { it.height } ?: 0)
        layout(width, h) {
            head.place(0, (h - head.height) / 2)
            var x = width - used + gap
            shown.forEach { it.place(x, (h - it.height) / 2); x += fact + between }
        }
    }
}

/** Landscape hero card [prototype propCardLand]: icon, ID + title + body, (tablet) two facts, pills. */
@Composable
fun HeroCardLandscape(
    model: HeroModel,
    modifier: Modifier = Modifier,
    showFacts: Boolean = false,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val k = LocalWccScale.current
    val shape = RoundedCornerShape((24 * k).dp)
    Row(
        modifier = modifier
            .glassSurface(glass, shape, glow = model.hue)
            .padding(horizontal = (18 * k).dp, vertical = (14 * k).dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy((16 * k).dp),
    ) {
        WccHeroIcon(model.icon, model.hue, size = (54 * k).dp, glyph = (28 * k).dp, emoji = model.emoji)
        val heading: @Composable () -> Unit = {
            Column {
                model.id?.takeIf { it.isNotBlank() }?.let { Text(it, style = type.mono, color = glass.text2, maxLines = 1, overflow = TextOverflow.Ellipsis) }
                Text(model.title, style = type.cardTitleSmall, color = glass.text, maxLines = 1, overflow = TextOverflow.Ellipsis)
                (model.big?.let { "${it.first} ${it.second}" } ?: model.body)?.takeIf { it.isNotBlank() }?.let {
                    Text(it, style = type.small, color = glass.text2, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.padding(top = 2.dp))
                }
            }
        }
        if (showFacts && model.facts.isNotEmpty()) {
            HeadingAndFacts(heading, model.facts.take(2), Modifier.weight(1f))
        } else {
            Box(Modifier.weight(1f)) { heading() }
        }
        model.stats?.let { stats ->
            Row(horizontalArrangement = Arrangement.spacedBy((18 * k).dp)) {
                stats.take(4).forEach { (l, v) ->
                    Column(horizontalAlignment = Alignment.CenterHorizontally) {
                        Text(v, style = type.number.copy(fontSize = type.number.fontSize * 0.85f), color = glass.text, maxLines = 1)
                        WccTileLabel(l, Modifier.widthIn(max = (96 * k).dp))
                    }
                }
            }
        }
        if (model.pills.isNotEmpty()) {
            Column(horizontalAlignment = Alignment.End, verticalArrangement = Arrangement.spacedBy(6.dp)) {
                model.pills.forEach { WccPill(it.text, it.hue, dot = it.dot, icon = it.icon, plain = it.plain) }
            }
        }
    }
}

/** Centre text helper re-exported for the panels. */
@Composable
fun HeroCaption(text: String, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    Text(text, modifier = modifier.fillMaxWidth(), style = LocalWccType.current.small, color = glass.text2, textAlign = TextAlign.Center)
}
