package com.example.wcc_companion_app.ui.components

import androidx.compose.runtime.Composable
import androidx.compose.runtime.ReadOnlyComposable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.data.remote.models.EquipmentDto

/**
 * CA-27: a ticket card names its MACHINE (the thing a technician walks to), not only the ticket ID.
 * The shell provides the equipment it already holds (the Equipment rail's list); without it the card
 * falls back to the fault text as its title.
 */
val LocalEquipmentLookup = staticCompositionLocalOf<(Int) -> EquipmentDto?> { { null } }

/** True on a tablet (smallest width ≥ 600 dp). */
@Composable
@ReadOnlyComposable
fun isTabletLayout(): Boolean = LocalConfiguration.current.smallestScreenWidthDp >= 600

/**
 * The card inside its rail slot: a phone card is 16 dp narrower than its 320 dp slot so the next card
 * peeks in; a tablet card leaves 50 dp, so in the 590 dp "Wide card" slot it is 540 dp (prototype).
 */
@Composable
@ReadOnlyComposable
fun railCardWidth(slot: Dp = LocalMmmItemWidth.current): Dp = if (isTabletLayout()) slot - 50.dp else slot - 16.dp

/** Facts grid columns: 3 in a tablet's wide card, 2 on a phone. */
@Composable
@ReadOnlyComposable
fun railFactColumns(): Int = if (isTabletLayout()) 3 else 2
