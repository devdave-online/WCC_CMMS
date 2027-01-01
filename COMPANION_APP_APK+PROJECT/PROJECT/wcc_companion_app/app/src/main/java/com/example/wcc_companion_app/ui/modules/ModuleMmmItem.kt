package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Dashboard
import androidx.compose.material.icons.rounded.ErrorOutline
import androidx.compose.material.icons.rounded.FactCheck
import androidx.compose.material.icons.rounded.Info
import androidx.compose.material.icons.rounded.OpenInFull
import androidx.compose.material.icons.rounded.Insights
import androidx.compose.material.icons.rounded.MilitaryTech
import androidx.compose.material.icons.rounded.Psychology
import androidx.compose.material.icons.rounded.Schedule
import androidx.compose.material.icons.rounded.SwapHoriz
import androidx.compose.material.icons.rounded.WorkspacePremium
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.graphics.vector.ImageVector
import com.example.wcc_companion_app.ui.components.HeroModel
import com.example.wcc_companion_app.ui.components.OrbiterAction
import com.example.wcc_companion_app.ui.components.PillSpec
import com.example.wcc_companion_app.ui.components.RailItemScaffold
import com.example.wcc_companion_app.ui.rails.TicketRailStyle
import com.example.wcc_companion_app.ui.theme.WccStatus

fun ModuleGlyph.icon(): ImageVector = when (this) {
    ModuleGlyph.SHIFT -> Icons.Rounded.Schedule
    ModuleGlyph.BOARD -> Icons.Rounded.Dashboard
    ModuleGlyph.HANDOVER -> Icons.Rounded.SwapHoriz
    ModuleGlyph.QUALITY -> Icons.Rounded.Insights
    ModuleGlyph.RECORD -> Icons.Rounded.FactCheck
    ModuleGlyph.SKILL -> Icons.Rounded.Psychology
    ModuleGlyph.CERT -> Icons.Rounded.WorkspacePremium
    ModuleGlyph.LADDER -> Icons.Rounded.MilitaryTech
    ModuleGlyph.INFO -> Icons.Rounded.Info
    ModuleGlyph.ERROR -> Icons.Rounded.ErrorOutline
}

/** Stand-in shown while a module rail's first fetch is still out. */
fun moduleLoadingItem(categoryTitle: String): ModuleRailItem =
    ModuleRailItem.Notice("loading-$categoryTitle", ModuleGlyph.INFO, categoryTitle, ModuleText.s(R.string.mod_loading))

/**
 * A PPR / PPCL / PCM rail card (CA-27 "Hero, refined"). Read-only (companion board CA-16): the one
 * action is [onOpen], "Details", for cards that have more behind them (a PPCL record, CA-22).
 * Stats cards show their figures as even tiles (three figures → three across, never a lopsided grid).
 */
@Composable
fun ModuleMmmItem(
    item: ModuleRailItem,
    isFocused: Boolean,
    onOpen: (() -> Unit)? = null,
    openLabel: String? = null,
    /** The action's icon; "Details" by default, as on the CMMS cards. */
    openIcon: androidx.compose.ui.graphics.vector.ImageVector = Icons.Rounded.Info,
) {
    val primary = MaterialTheme.colorScheme.primary
    val model = remember(item, primary) {
        when (item) {
            is ModuleRailItem.Stats -> HeroModel(
                icon = item.glyph.icon(), hue = primary, title = item.title, body = item.subtitle,
                stats = item.stats, caption = item.footnote,
            )
            is ModuleRailItem.Entry -> {
                // the badge is the card's status, coloured as CMMS colours the same meaning (WccStatus);
                // a badge without a status meaning (a tier, a pass rate) keeps the module colour
                val badge = item.badge?.takeIf { it.isNotBlank() }
                // the language-free status code first (CA-17 translates the badge), the badge as a fallback
                val hue = WccStatus.forWord(item.status ?: badge) ?: primary
                HeroModel(
                    icon = item.glyph.icon(), hue = hue, title = item.title, body = item.subtitle,
                    pills = listOfNotNull(badge?.let { PillSpec(it, hue) }),
                    lines = item.lines, emoji = item.emoji,
                )
            }
            is ModuleRailItem.Notice -> HeroModel(
                icon = item.glyph.icon(), hue = if (item.isError) WccStatus.Red else primary, title = item.title,
                body = item.message, lines = emptyList(),
            )
        }
    }
    val latestOpen = androidx.compose.runtime.rememberUpdatedState(onOpen)
    val actions = remember(onOpen != null, primary, openLabel, openIcon) {
        if (onOpen == null) emptyList()
        else listOf(OrbiterAction(openIcon, openLabel ?: ModuleText.s(R.string.ui_card_act_details), { latestOpen.value?.invoke() }, primary))
    }
    RailItemScaffold(model, actions, isFocused, topClearance = TicketRailStyle.cardTopClearance)
}
