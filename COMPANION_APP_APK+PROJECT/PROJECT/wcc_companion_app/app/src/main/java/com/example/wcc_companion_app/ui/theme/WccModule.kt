package com.example.wcc_companion_app.ui.theme

import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Build
import androidx.compose.material.icons.rounded.Factory
import androidx.compose.material.icons.rounded.School
import androidx.compose.material.icons.rounded.Science
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector

/** Where a module sits on the knob — the web launcher's dial positions (index.php:638-657). */
enum class KnobSlot { TOP, RIGHT, BOTTOM, LEFT }

/**
 * The WCC modules the app can work in, mirroring the web launcher's `MODULES`
 * (index.php:708-733): same codes, names, dial positions and colour hues.
 *
 * Colours: the web derives every accent from one hue, `hsl(h 85% 60%)`. The app keeps the
 * hue and saturation and moves only the lightness, per mode, until text in the accent
 * reaches 4.5:1 on the app's harshest surface (dark: GlassElevatedDark #1C2740; light:
 * WccBackgroundLight #F1F5F9). PPR needs no change in dark mode, so it is the web's exact
 * #42F0D3. `onAccent` is whichever of white / ink reads better on the accent (all ≥ 4.9:1).
 * WccModuleTest re-checks every ratio, so a hand-edited value cannot slip below.
 *
 * PPCL is purple (hue 275) per David's DR-01 note; the web launcher has it green (155),
 * which sits next to PPR's 170 — open question CA-15 on the companion board.
 */
enum class WccModule(
    val code: String,
    val title: String,
    val subtitle: String,
    val icon: ImageVector,
    val slot: KnobSlot,
    val hue: Int,
    val accentDark: Color,
    val accentLight: Color,
    val onAccentDark: Color,
    val onAccentLight: Color,
    val containerDark: Color,
    val containerLight: Color,
) {
    PPR(
        code = "ppr", title = "Production", subtitle = "Production Performance",
        icon = Icons.Rounded.Factory, slot = KnobSlot.TOP, hue = 170,
        accentDark = Color(0xFF42F0D3), accentLight = Color(0xFF0A7B68),
        onAccentDark = INK, onAccentLight = Color.White,
        containerDark = Color(0xFF115F52), containerLight = Color(0xFFE3FDF8),
    ),
    // The app's old sky blue (David, DR-01 grill Q22): #0EA5E9 as before in dark mode; light mode
    // takes the same hue darkened to reach 4.5:1 (#0EA5E9 itself is only 2.5:1 on the light background).
    CMMS(
        code = "cmms", title = "Maintenance", subtitle = "Maintenance — CMMS",
        icon = Icons.Rounded.Build, slot = KnobSlot.RIGHT, hue = 199,
        accentDark = Color(0xFF0EA5E9), accentLight = Color(0xFF0A76A9),
        onAccentDark = INK, onAccentLight = Color.White,
        containerDark = Color(0xFF11465F), containerLight = Color(0xFFE3F4FD),
    ),
    PPCL(
        code = "ppcl", title = "Process", subtitle = "Process Parameters",
        icon = Icons.Rounded.Science, slot = KnobSlot.BOTTOM, hue = 275,
        accentDark = Color(0xFFBB6DF3), accentLight = Color(0xFFA134EF),
        onAccentDark = INK, onAccentLight = Color.White,
        containerDark = Color(0xFF3F115F), containerLight = Color(0xFFF2E3FD),
    ),
    PCM(
        code = "pcm", title = "People", subtitle = "People & Competence",
        icon = Icons.Rounded.School, slot = KnobSlot.LEFT, hue = 0,
        accentDark = Color(0xFFF25A5A), accentLight = Color(0xFFDE1212),
        onAccentDark = INK, onAccentLight = Color.White,
        containerDark = Color(0xFF5F1111), containerLight = Color(0xFFFDE3E3),
    );

    fun accent(dark: Boolean): Color = if (dark) accentDark else accentLight
    fun onAccent(dark: Boolean): Color = if (dark) onAccentDark else onAccentLight
    fun container(dark: Boolean): Color = if (dark) containerDark else containerLight

    companion object {
        /** CMMS is the module every account can open (index.php `$HUB_ALLOWED`). */
        val DEFAULT = CMMS

        /** Unknown or missing codes fall back to CMMS; the web's legacy "dtms" is PCM (index.php:930). */
        fun fromCode(code: String?): WccModule {
            val c = code?.trim()?.lowercase()
            if (c == "dtms") return PCM
            return entries.firstOrNull { it.code == c } ?: DEFAULT
        }

        fun at(slot: KnobSlot): WccModule = entries.first { it.slot == slot }

        /** Exact match only (stored data): unknown codes are null, not CMMS. */
        fun fromCodeOrNull(code: String?): WccModule? {
            val c = code?.trim()?.lowercase() ?: return null
            if (c == "dtms") return PCM
            return entries.firstOrNull { it.code == c }
        }
    }
}

/** Ink for text on light accents — the app's dark background. */
private val INK = Color(0xFF0A0F1A)

/** CA-17: the module's name in the app language ([WccModule.title] stays the English source, used in tests and logs). */
val WccModule.localTitle: String
    get() = com.example.wcc_companion_app.ui.modules.ModuleText.s(when (this) {
        WccModule.PPR -> com.example.wcc_companion_app.R.string.mod_module_ppr
        WccModule.CMMS -> com.example.wcc_companion_app.R.string.mod_module_cmms
        WccModule.PPCL -> com.example.wcc_companion_app.R.string.mod_module_ppcl
        WccModule.PCM -> com.example.wcc_companion_app.R.string.mod_module_pcm
    })

/** CA-17: the module's long name in the app language. */
val WccModule.localSubtitle: String
    get() = com.example.wcc_companion_app.ui.modules.ModuleText.s(when (this) {
        WccModule.PPR -> com.example.wcc_companion_app.R.string.mod_module_ppr_sub
        WccModule.CMMS -> com.example.wcc_companion_app.R.string.mod_module_cmms_sub
        WccModule.PPCL -> com.example.wcc_companion_app.R.string.mod_module_ppcl_sub
        WccModule.PCM -> com.example.wcc_companion_app.R.string.mod_module_pcm_sub
    })
