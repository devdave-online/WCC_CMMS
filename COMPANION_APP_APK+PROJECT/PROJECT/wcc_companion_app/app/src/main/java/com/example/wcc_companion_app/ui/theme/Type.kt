package com.example.wcc_companion_app.ui.theme

import androidx.compose.material3.Typography
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.sp
import androidx.compose.ui.unit.em
import androidx.compose.runtime.Composable
import androidx.compose.ui.text.style.TextDirection

val Typography = Typography(
    displaySmall = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Black,
        fontSize = 32.sp,
        lineHeight = 38.sp,
        letterSpacing = (-0.5).sp
    ),
    headlineMedium = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Black,
        fontSize = 26.sp,
        lineHeight = 32.sp
    ),
    headlineSmall = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Bold,
        fontSize = 22.sp,
        lineHeight = 28.sp
    ),
    titleLarge = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Bold,
        fontSize = 20.sp,
        lineHeight = 26.sp
    ),
    titleMedium = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.SemiBold,
        fontSize = 16.sp,
        lineHeight = 22.sp
    ),
    bodyLarge = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Normal,
        fontSize = 16.sp,
        lineHeight = 24.sp,
        letterSpacing = 0.2.sp
    ),
    bodyMedium = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Normal,
        fontSize = 14.sp,
        lineHeight = 20.sp
    ),
    labelLarge = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Bold,
        fontSize = 14.sp,
        lineHeight = 18.sp,
        letterSpacing = 0.4.sp
    ),
    labelMedium = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Bold,
        fontSize = 12.sp,
        lineHeight = 16.sp,
        letterSpacing = 0.5.sp
    ),
    labelSmall = TextStyle(
        fontFamily = FontFamily.Default,
        fontWeight = FontWeight.Bold,
        fontSize = 10.sp,
        lineHeight = 14.sp,
        letterSpacing = 0.6.sp
    )
)

/** Monospace for ticket IDs / WO-# / asset tags. */
val MonoIdStyle = TextStyle(
    fontFamily = FontFamily.Monospace,
    fontWeight = FontWeight.Bold,
    fontSize = 15.sp,
    lineHeight = 20.sp,
    letterSpacing = 0.sp
)

// ── CA-27 type styles (David 2026-10-21: the user picks in Profile; Inter the default) ──────────────

/**
 * Inter, when its static font files are bundled as res/font/inter_regular|medium|semibold|bold.ttf.
 * Looked up by name so the app builds without them; until they ship, [TypeStyle.INTER] uses the phone's
 * Roboto with the same refined weights.
 */
@Composable
fun rememberInterFamily(): FontFamily? {
    val context = androidx.compose.ui.platform.LocalContext.current
    return androidx.compose.runtime.remember(context) {
        val res = context.resources
        fun id(name: String) = res.getIdentifier(name, "font", context.packageName)
        val ids = listOf("inter_regular" to FontWeight.Normal, "inter_medium" to FontWeight.Medium,
            "inter_semibold" to FontWeight.SemiBold, "inter_bold" to FontWeight.Bold)
            .map { (n, w) -> id(n) to w }
        if (ids.any { it.first == 0 }) null
        else FontFamily(ids.map { (i, w) -> androidx.compose.ui.text.font.Font(i, w) })
    }
}

/** Material type scale for Roboto refined / Inter: 4 weights instead of Black everywhere. */
fun refinedTypography(family: FontFamily): Typography = Typography(
    displaySmall = TextStyle(fontFamily = family, fontWeight = FontWeight.Bold, fontSize = 32.sp, lineHeight = 38.sp, letterSpacing = (-0.6).sp),
    headlineMedium = TextStyle(fontFamily = family, fontWeight = FontWeight.Bold, fontSize = 28.sp, lineHeight = 34.sp, letterSpacing = (-0.5).sp),
    headlineSmall = TextStyle(fontFamily = family, fontWeight = FontWeight.SemiBold, fontSize = 22.sp, lineHeight = 28.sp, letterSpacing = (-0.3).sp),
    titleLarge = TextStyle(fontFamily = family, fontWeight = FontWeight.SemiBold, fontSize = 20.sp, lineHeight = 26.sp, letterSpacing = (-0.25).sp),
    titleMedium = TextStyle(fontFamily = family, fontWeight = FontWeight.SemiBold, fontSize = 16.sp, lineHeight = 22.sp),
    bodyLarge = TextStyle(fontFamily = family, fontWeight = FontWeight.Normal, fontSize = 16.sp, lineHeight = 24.sp),
    bodyMedium = TextStyle(fontFamily = family, fontWeight = FontWeight.Normal, fontSize = 14.sp, lineHeight = 20.sp),
    bodySmall = TextStyle(fontFamily = family, fontWeight = FontWeight.Normal, fontSize = 13.sp, lineHeight = 18.sp),
    labelLarge = TextStyle(fontFamily = family, fontWeight = FontWeight.SemiBold, fontSize = 15.sp, lineHeight = 20.sp, letterSpacing = 0.1.sp),
    labelMedium = TextStyle(fontFamily = family, fontWeight = FontWeight.SemiBold, fontSize = 12.sp, lineHeight = 16.sp, letterSpacing = 0.4.sp),
    labelSmall = TextStyle(fontFamily = family, fontWeight = FontWeight.Bold, fontSize = 11.sp, lineHeight = 14.sp, letterSpacing = 0.6.sp),
)

/**
 * The semantic styles the CA-27 components use (prototype classes in brackets). With [TypeStyle.ROBOTO_BLACK]
 * the weights go back to today's Black / Bold so the user's "original look" choice covers the new screens too.
 * Sizes already include the tablet factor [scale] (×1.12 on a tablet).
 */
@androidx.compose.runtime.Immutable
data class WccType(
    val family: FontFamily,
    /** Rail title under the focused disc [.tt]. */
    val railTitle: TextStyle,
    /** My Shift / Search / Profile heading [.phd]. */
    val panelTitle: TextStyle,
    /** Item card title [.ptitle]. */
    val cardTitle: TextStyle,
    /** Landscape / compact card title. */
    val cardTitleSmall: TextStyle,
    /** Card body [.pbody]. */
    val body: TextStyle,
    /** Secondary lines, list subtitles. */
    val small: TextStyle,
    /** Uppercase eyebrow / fact label [.plabel] - uppercase it at the call site. */
    val eyebrow: TextStyle,
    /** Fact value [.pval]. */
    val value: TextStyle,
    /** Status pill text [.pill] - uppercase at the call site. */
    val pill: TextStyle,
    /** IDs: TK-…, WO-…, asset tags [.pid]. */
    val mono: TextStyle,
    /** Big figures in tiles [.pstat b]. */
    val number: TextStyle,
    /** Buttons [.pbtn]. */
    val button: TextStyle,
    /** Top bar chip text. */
    val chip: TextStyle,
)

fun wccType(style: TypeStyle, inter: FontFamily?, scale: Float): WccType {
    val black = style == TypeStyle.ROBOTO_BLACK
    val family = if (style == TypeStyle.INTER && inter != null) inter else FontFamily.Default
    fun w(refined: FontWeight, today: FontWeight) = if (black) today else refined
    val tnum = "tnum"
    return WccType(
        family = family,
        railTitle = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Black), fontSize = (24 * scale).sp, lineHeight = (29 * scale).sp, letterSpacing = if (black) 0.sp else (-0.02).em),
        panelTitle = TextStyle(fontFamily = family, fontWeight = w(FontWeight.Bold, FontWeight.Black), fontSize = (28 * scale).sp, lineHeight = (32 * scale).sp, letterSpacing = if (black) 0.sp else (-0.02).em),
        cardTitle = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Black), fontSize = (20 * scale).sp, lineHeight = (25.6f * scale).sp, letterSpacing = if (black) 0.sp else (-0.012).em),
        cardTitleSmall = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Black), fontSize = (17 * scale).sp, lineHeight = (22 * scale).sp),
        body = TextStyle(fontFamily = family, fontWeight = FontWeight.Normal, fontSize = (15 * scale).sp, lineHeight = (21.75f * scale).sp),
        small = TextStyle(fontFamily = family, fontWeight = FontWeight.Normal, fontSize = (13 * scale).sp, lineHeight = (18 * scale).sp),
        eyebrow = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Bold), fontSize = (11 * scale).sp, lineHeight = (14 * scale).sp, letterSpacing = 0.07.em),
        value = TextStyle(fontFamily = family, fontWeight = w(FontWeight.Medium, FontWeight.Bold), fontSize = (14 * scale).sp, lineHeight = (19 * scale).sp),
        pill = TextStyle(fontFamily = family, fontWeight = w(FontWeight.Bold, FontWeight.Black), fontSize = (11 * scale).sp, lineHeight = (14 * scale).sp, letterSpacing = 0.06.em),
        mono = TextStyle(fontFamily = FontFamily.Monospace, fontWeight = FontWeight.Medium, fontSize = (13 * scale).sp, lineHeight = (17.5f * scale).sp, letterSpacing = 0.01.em),
        number = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Black), fontSize = (26 * scale).sp, lineHeight = (29 * scale).sp, letterSpacing = if (black) 0.sp else (-0.02).em, fontFeatureSettings = tnum),
        button = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Black), fontSize = (15 * scale).sp, lineHeight = (20 * scale).sp),
        chip = TextStyle(fontFamily = family, fontWeight = w(FontWeight.SemiBold, FontWeight.Bold), fontSize = (13 * scale).sp, lineHeight = (16 * scale).sp, fontFeatureSettings = tnum),
    ).naturalDirection()
}

/**
 * CA-49: Compose forces every paragraph right-to-left in an RTL layout unless the style says otherwise, which
 * turned server text around ("3-Axis Machining Centre 01" read "Axis Machining Centre 01-3"). Each text now
 * takes its direction from its own first letter; IDs and times are always left-to-right.
 */
private fun TextStyle.natural() = copy(textDirection = TextDirection.Content)

private fun WccType.naturalDirection() = copy(
    railTitle = railTitle.natural(),
    panelTitle = panelTitle.natural(),
    cardTitle = cardTitle.natural(),
    cardTitleSmall = cardTitleSmall.natural(),
    body = body.natural(),
    small = small.natural(),
    eyebrow = eyebrow.natural(),
    value = value.natural(),
    pill = pill.natural(),
    mono = mono.copy(textDirection = TextDirection.Ltr),
    number = number.natural(),
    button = button.natural(),
    chip = chip.natural(),
)

fun Typography.naturalDirection() = copy(
    displayLarge = displayLarge.natural(),
    displayMedium = displayMedium.natural(),
    displaySmall = displaySmall.natural(),
    headlineLarge = headlineLarge.natural(),
    headlineMedium = headlineMedium.natural(),
    headlineSmall = headlineSmall.natural(),
    titleLarge = titleLarge.natural(),
    titleMedium = titleMedium.natural(),
    titleSmall = titleSmall.natural(),
    bodyLarge = bodyLarge.natural(),
    bodyMedium = bodyMedium.natural(),
    bodySmall = bodySmall.natural(),
    labelLarge = labelLarge.natural(),
    labelMedium = labelMedium.natural(),
    labelSmall = labelSmall.natural(),
)

val LocalWccType = androidx.compose.runtime.staticCompositionLocalOf { wccType(TypeStyle.DEFAULT, null, 1f) }
