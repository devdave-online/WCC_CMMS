package com.example.wcc_companion_app.ui.components

import android.content.res.Configuration
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material.icons.rounded.Tune
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccTokens
import com.example.wcc_companion_app.ui.theme.glassControl

data class RailFilterChip(
    val id: String,
    val label: String
)

enum class RailFilterDomain {
    EQUIPMENT,
    TOOLINGS,
    INVENTORY
}

/**
 * Compact search pill — sits under the shrinked MMM category icons, above the cards.
 * Layout padding is owned by [MmmLayout]; this composable is only the control itself.
 * Tap opens [RailFilterSheet] for content-aware criteria.
 * CA-27: a glass pill; the accent ring and the "12/322" count show while a filter is on.
 */
@Composable
fun RailFilterStrip(
    domain: RailFilterDomain,
    query: String,
    chipId: String?,
    matchCount: Int,
    totalCount: Int,
    onOpenSetup: () -> Unit,
    onClear: () -> Unit,
    modifier: Modifier = Modifier
) {
    val isLandscape =
        LocalConfiguration.current.orientation == Configuration.ORIENTATION_LANDSCAPE
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val active = query.isNotBlank() || chipId != null
    val hint = ModuleText.s(when (domain) {
        RailFilterDomain.EQUIPMENT -> R.string.ui_filter_search_equipment
        RailFilterDomain.TOOLINGS -> R.string.ui_filter_search_tooling
        RailFilterDomain.INVENTORY -> R.string.ui_filter_search_parts
    })
    val summary = buildString {
        if (query.isNotBlank()) append(ModuleText.s(R.string.ui_filter_query, query))
        if (chipId != null) {
            if (isNotEmpty()) append(" · ")
            append(chipId.uppercase())
        }
        if (isEmpty()) append(hint)
    }
    val shape = RoundedCornerShape(50)
    val interaction = remember { MutableInteractionSource() }

    Row(
        modifier = modifier
            .then(
                if (isLandscape) Modifier
                    .widthIn(max = 320.dp)
                    .padding(start = 112.dp, end = 12.dp)
                else Modifier
                    .fillMaxWidth()
                    .padding(horizontal = WccTokens.space2xl) // 24 dp — M3 side margin
            )
            .pressScale(interaction)
            .height(WccTokens.searchBarHeight)
            .glassControl(glass, shape)
            .then(if (active) Modifier.border(1.dp, primary.copy(alpha = 0.55f), shape) else Modifier)
            .clickable(indication = null, interactionSource = interaction, onClick = onOpenSetup)
            .padding(start = WccTokens.spaceLg, end = 6.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(WccTokens.spaceMd)
    ) {
        Icon(Icons.Rounded.Search, contentDescription = null, tint = if (active) primary else glass.text2, modifier = Modifier.size(22.dp))
        Text(
            summary,
            modifier = Modifier.weight(1f),
            style = type.body,
            color = if (active) glass.text else glass.text3,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis
        )
        Text(
            if (!active || matchCount == totalCount) "$totalCount" else "$matchCount/$totalCount",
            style = type.chip,
            color = if (active) primary else glass.text2,
        )
        if (active) {
            Box(
                modifier = Modifier
                    .size(WccTokens.touchMin)
                    .clickable(
                        indication = null,
                        interactionSource = remember { MutableInteractionSource() },
                        onClick = onClear
                    ),
                contentAlignment = Alignment.Center
            ) {
                Icon(Icons.Rounded.Close, contentDescription = ModuleText.s(R.string.ui_filter_cd_clear), tint = glass.text2, modifier = Modifier.size(20.dp))
            }
        } else {
            Box(Modifier.size(WccTokens.touchMin), contentAlignment = Alignment.Center) {
                Icon(Icons.Rounded.Tune, contentDescription = ModuleText.s(R.string.ui_filter_cd_open), tint = glass.text2, modifier = Modifier.size(22.dp))
            }
        }
    }
}

/**
 * Content-aware filter setup. Equipment ≠ parts ≠ tooling.
 * Dismiss: Back / tap scrim (no header X).
 */
@Composable
fun RailFilterSheet(
    domain: RailFilterDomain,
    query: String,
    chipId: String?,
    chips: List<RailFilterChip>,
    matchCount: Int,
    totalCount: Int,
    onQueryChange: (String) -> Unit,
    onChipSelect: (String?) -> Unit,
    onDismiss: () -> Unit,
    onApply: () -> Unit = onDismiss
) {
    val focus = LocalFocusManager.current
    val keyboard = LocalSoftwareKeyboardController.current
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val title = ModuleText.s(when (domain) {
        RailFilterDomain.EQUIPMENT -> R.string.ui_filter_title_equipment
        RailFilterDomain.TOOLINGS -> R.string.ui_filter_title_tooling
        RailFilterDomain.INVENTORY -> R.string.ui_filter_title_parts
    })
    val placeholder = ModuleText.s(when (domain) {
        RailFilterDomain.EQUIPMENT -> R.string.ui_filter_hint_equipment
        RailFilterDomain.TOOLINGS -> R.string.ui_filter_hint_tooling
        RailFilterDomain.INVENTORY -> R.string.ui_filter_hint_parts
    })
    val helper = ModuleText.s(when (domain) {
        RailFilterDomain.EQUIPMENT -> R.string.ui_filter_helper_equipment
        RailFilterDomain.TOOLINGS -> R.string.ui_filter_helper_tooling
        RailFilterDomain.INVENTORY -> R.string.ui_filter_helper_parts
    })

    // Shared modal shell: full-bleed dark scrim (orbiter not readable underneath),
    // content-sized sheet (no empty voids).
    WccDetailModal(onDismiss = onDismiss) {
        WccDetailHeader(eyebrow = ModuleText.s(R.string.ui_filter_eyebrow), title = title, subtitle = null)
        Text(helper, style = type.small, color = glass.text2, modifier = Modifier.padding(top = 10.dp, bottom = 4.dp))

        OutlinedTextField(
            value = query,
            onValueChange = onQueryChange,
            modifier = Modifier
                .fillMaxWidth()
                .padding(top = 8.dp),
            singleLine = true,
            shape = RoundedCornerShape(50),
            placeholder = { Text(placeholder, style = type.body) },
            leadingIcon = {
                Icon(Icons.Rounded.Search, contentDescription = null)
            },
            trailingIcon = {
                if (query.isNotEmpty()) {
                    IconButton(onClick = { onQueryChange("") }) {
                        Icon(Icons.Rounded.Close, contentDescription = ModuleText.s(R.string.ui_filter_clear))
                    }
                }
            },
            colors = OutlinedTextFieldDefaults.colors(
                focusedContainerColor = glass.control,
                unfocusedContainerColor = glass.control,
                unfocusedBorderColor = glass.hairline,
                focusedBorderColor = primary,
            ),
            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
            keyboardActions = KeyboardActions(
                onDone = {
                    focus.clearFocus()
                    keyboard?.hide()
                    onApply()
                }
            )
        )

        if (chips.isNotEmpty()) {
            WccEyebrow(
                ModuleText.s(when (domain) {
                    RailFilterDomain.EQUIPMENT -> R.string.ui_filter_group_criticality
                    RailFilterDomain.INVENTORY -> R.string.ui_filter_group_stock_health
                    else -> R.string.ui_filter_group_filters
                }),
                modifier = Modifier.padding(top = 16.dp, bottom = 8.dp)
            )
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    .horizontalScroll(rememberScrollState()),
                horizontalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                chips.forEach { chip ->
                    val selected = chipId == chip.id
                    val shape = RoundedCornerShape(50)
                    val interaction = remember { MutableInteractionSource() }
                    Box(
                        modifier = Modifier
                            .height(40.dp)
                            .pressScale(interaction)
                            .then(
                                if (selected) Modifier
                                    .background(primary.copy(alpha = if (glass.isDark) 0.28f else 0.14f), shape)
                                    .border(1.dp, primary.copy(alpha = 0.6f), shape)
                                else Modifier.glassControl(glass, shape, hairline = true)
                            )
                            .clickable(interaction, indication = null) { onChipSelect(if (selected) null else chip.id) }
                            .padding(horizontal = 16.dp),
                        contentAlignment = Alignment.Center
                    ) {
                        Text(chip.label, style = type.chip, color = if (selected) glass.text else glass.text2, maxLines = 1)
                    }
                }
            }
        }

        Text(
            if (query.isBlank() && chipId == null) {
                ModuleText.s(R.string.ui_filter_none, totalCount)
            } else {
                ModuleText.s(R.string.ui_filter_match, matchCount, totalCount)
            },
            style = type.small,
            color = glass.text2,
            modifier = Modifier.padding(top = 14.dp, bottom = 10.dp)
        )

        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            val clearInteraction = remember { MutableInteractionSource() }
            Box(
                modifier = Modifier
                    .weight(1f)
                    .height(52.dp)
                    .pressScale(clearInteraction)
                    .glassControl(glass, RoundedCornerShape(50), hairline = true)
                    .clickable(clearInteraction, indication = null) {
                        onQueryChange("")
                        onChipSelect(null)
                    },
                contentAlignment = Alignment.Center
            ) {
                Text(ModuleText.s(R.string.ui_filter_clear), style = type.button, color = glass.text)
            }
            WccPrimaryButton(
                label = ModuleText.s(R.string.ui_filter_apply),
                onClick = {
                    focus.clearFocus()
                    keyboard?.hide()
                    onApply()
                },
                modifier = Modifier.weight(1.15f),
                height = 52.dp
            )
        }
    }
}
