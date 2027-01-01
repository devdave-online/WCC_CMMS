package com.example.wcc_companion_app.ui.components

import android.content.res.Configuration
import androidx.compose.foundation.layout.*
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.boundsInWindow
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.layout.SubcomposeLayout
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * One rail item, every rail (CA-27): the hero card and its labelled dock.
 *
 * Portrait: the card is sized to its content (the styling standard's "no empty glass"), capped by the
 * band, and card + dock sit centred in the band under the shrunken category icons. The dock keeps its
 * space when not focused, so cards never change height while the rail moves.
 * Landscape: the card and the dock side by side, centred where MmmLayout puts the slot ("Under the bars").
 */
@Composable
fun RailItemScaffold(
    model: HeroModel,
    actions: List<OrbiterAction>,
    isFocused: Boolean,
    /** Rails without a search strip start under the shrunken icons (RailContainers cardTopClearance). */
    topClearance: Dp = 0.dp,
    /** Extra content at the bottom of the portrait card (e.g. the machine's production pulse). */
    footer: (@Composable ColumnScope.() -> Unit)? = null,
    /** Show [footer] beside the landscape card too (controls the card cannot work without, e.g. History's filter). */
    footerInLandscape: Boolean = false,
) {
    val isLandscape = LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    // an action that opens this item's detail lets the sheet grow out of the card (a form ignores it)
    @Suppress("NAME_SHADOWING")
    val actions = actions.map { a -> a.copy(onClick = { DetailOrigin.armFromFocused(); a.onClick() }) }
    if (isLandscape) {
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .windowInsetsPadding(WindowInsets.navigationBars)
                .wrapContentHeight(),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            HeroCardLandscape(
                model,
                Modifier
                    .weight(1f)
                    .padding(vertical = 8.dp)
                    .onGloballyPositioned { if (isFocused) DetailOrigin.focusedCard = it.boundsInWindow() },
                showFacts = isTabletLayout()
            )
            if (footer != null && footerInLandscape) {
                Spacer(Modifier.width(16.dp))
                Column(Modifier.width(300.dp)) { footer() }
            }
            if (actions.isNotEmpty()) {
                Spacer(Modifier.width(16.dp))
                // CA-87: a phone's landscape card needs the width; a tablet keeps them side by side
                OrbiterMenu(actions = actions, visible = isFocused, stacked = !isTabletLayout())
            }
        }
    } else {
        Column(
            modifier = Modifier
                .width(LocalMmmItemWidth.current)
                .fillMaxHeight()
                .padding(top = topClearance, bottom = 8.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.Center,
        ) {
            val columns = railFactColumns()
            val width = railCardWidth()
            // CA-75 (Redmi A5, 10 Dec): the full card when it fits the space left; on a short screen the compact one,
            // so the last facts are not cut to their labels (any row that still does not fit is left out whole)
            SubcomposeLayout(
                Modifier
                    .width(width)
                    .weight(1f, fill = false)
                    // CA-27: the detail sheet grows out of the focused card
                    .onGloballyPositioned { if (isFocused) DetailOrigin.focusedCard = it.boundsInWindow() }
            ) { c ->
                val loose = c.copy(minHeight = 0, maxHeight = Constraints.Infinity)
                var placeables = subcompose("full") {
                    HeroCard(model, Modifier.width(width), columns = columns, footer = footer)
                }.map { it.measure(loose) }
                if (c.hasBoundedHeight && (placeables.maxOfOrNull { it.height } ?: 0) > c.maxHeight) {
                    placeables = subcompose("compact") {
                        HeroCard(model, Modifier.width(width), columns = columns, footer = footer, compact = true)
                    }.map { it.measure(c.copy(minHeight = 0)) }
                }
                val w = placeables.maxOfOrNull { it.width } ?: 0
                val h = placeables.maxOfOrNull { it.height } ?: 0
                layout(w, h) { placeables.forEach { it.place(0, 0) } }
            }
            if (actions.isNotEmpty()) {
                Spacer(Modifier.height(12.dp))
                OrbiterMenu(actions = actions, visible = isFocused)
            }
        }
    }
}
