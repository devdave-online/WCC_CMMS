package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import android.content.Intent
import android.net.Uri
import android.widget.Toast
import androidx.compose.animation.core.Animatable
import androidx.compose.animation.core.LinearEasing
import androidx.compose.animation.core.tween
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.waitForUpOrCancellation
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.sizeIn
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.OpenInNew
import androidx.compose.material.icons.rounded.BugReport
import androidx.compose.material.icons.rounded.ChatBubble
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Favorite
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.BuildConfig
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText
import com.example.wcc_companion_app.ui.theme.glassControl
import kotlin.math.ceil
import kotlin.math.max
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** Hold duration before the About modal opens — the app-wide hold length. */
private const val HOLD_MS = HOLD_TO_TRIGGER_MS

/** Contact destinations for About chips (bug report + chat). */
private const val CONTACT_EMAIL = "davide.daviid@gmail.com"
private const val CONTACT_LINKEDIN_URL = "https://www.linkedin.com/in/david-csiki/"

private const val CONTACT_LINKEDIN_HANDLE = "david-csiki"

/**
 * Upper-right Profile control: shows version //~ about with a large hitbox.
 * Press-and-hold 3s drains a ring + countdown, then invokes [onHoldComplete].
 */
@Composable
fun ProfileAboutHoldControl(
    onHoldComplete: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val scope = rememberCoroutineScope()
    val view = LocalView.current
    val primary = MaterialTheme.colorScheme.primary
    val onSurface = MaterialTheme.colorScheme.onSurface

    val aboutA11y = ModuleText.s(R.string.ui_about_a11y)
    val progress = remember { Animatable(1f) } // 1 = full ring, 0 = empty
    var isHolding by remember { mutableStateOf(false) }
    var holdJob by remember { mutableStateOf<Job?>(null) }

    // Generous hitbox (~72dp tall, padded) so plant thumbs don't miss.
    Box(
        modifier = modifier
            .semantics {
                contentDescription = aboutA11y
            }
            .sizeIn(minWidth = 96.dp, minHeight = 72.dp)
            .clip(RoundedCornerShape(18.dp))
            .pointerInput(Unit) {
                awaitEachGesture {
                    awaitFirstDown(requireUnconsumed = false)
                    isHolding = true
                    holdJob?.cancel()
                    holdJob = scope.launch {
                        progress.snapTo(1f)
                        progress.animateTo(
                            targetValue = 0f,
                            animationSpec = tween(
                                durationMillis = HOLD_MS,
                                easing = LinearEasing
                            )
                        )
                        isHolding = false
                        @Suppress("DEPRECATION")
                        view.performHapticFeedback(
                            android.view.HapticFeedbackConstants.LONG_PRESS
                        )
                        onHoldComplete()
                        progress.snapTo(1f)
                    }
                    try {
                        waitForUpOrCancellation()
                    } finally {
                        if (holdJob?.isActive == true) {
                            holdJob?.cancel()
                            holdJob = null
                            isHolding = false
                            scope.launch { progress.snapTo(1f) }
                        }
                    }
                }
            }
            .padding(horizontal = 8.dp, vertical = 6.dp),
        contentAlignment = Alignment.CenterEnd
    ) {
        if (isHolding) {
            HoldCountdownRing(progress = { progress.value }, color = primary, totalMs = HOLD_MS)
        } else {
            // CA-27: a small glass pill, as the app's other quiet controls
            val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
            Text(
                text = ModuleText.s(R.string.ui_about_pill, BuildConfig.DISPLAY_VERSION),
                style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.chip,
                color = glass.text2,
                textAlign = TextAlign.End,
                maxLines = 1,
                modifier = Modifier
                    .glassControl(glass, RoundedCornerShape(50), hairline = true)
                    .padding(horizontal = 12.dp, vertical = 7.dp)
            )
        }
    }
}

/**
 * Friendly About / say-hi modal — open via hold on Profile //~ about.
 * Lint 2026-10-23: the app's glass card (as the beta disclaimer), every text from en.json.
 */
@Composable
fun AboutSoftwareDialog(
    onDismiss: () -> Unit,
) {
    val context = LocalContext.current
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val config = LocalConfiguration.current
    val isLandscape = config.screenWidthDp > config.screenHeightDp
    // Landscape was clipping the top of the dialog — cap height + scroll from the top.
    val maxDialogHeight = (config.screenHeightDp * 0.92f).dp

    WccWindowDialog(
        onDismissRequest = onDismiss,
        properties = DialogProperties(usePlatformDefaultWidth = false)
    ) {
        Column(
            modifier = Modifier
                .padding(horizontal = 16.dp, vertical = 12.dp)
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .heightIn(max = maxDialogHeight)
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .verticalScroll(rememberScrollState())
                .padding(start = 22.dp, end = 12.dp, top = 14.dp, bottom = 18.dp),
            verticalArrangement = Arrangement.spacedBy(10.dp)
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                WccIconTile(Icons.Rounded.Favorite, primary, size = 48.dp, glyph = 26.dp, modifier = Modifier.padding(top = 8.dp))
                Spacer(Modifier.weight(1f))
                IconButton(onClick = onDismiss) {
                    Icon(Icons.Rounded.Close, contentDescription = ModuleText.s(R.string.ui_profile_cd_close), tint = glass.text2)
                }
            }
            Column(Modifier.padding(end = 10.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                WccEyebrow(ModuleText.s(R.string.ui_about_edition, BuildConfig.DISPLAY_VERSION), color = toneText(primary, glass.isDark))
                Text(ModuleText.s(R.string.ui_about_title), style = type.panelTitle, color = glass.text)
                Text(ModuleText.s(R.string.ui_about_intro), style = type.small, color = glass.text2)
                WccFactGrid(
                    facts = listOf(
                        ModuleText.s(R.string.ui_about_meta_version) to BuildConfig.VERSION_NAME,
                        ModuleText.s(R.string.ui_about_meta_build) to BuildConfig.VERSION_CODE.toString(),
                        ModuleText.s(R.string.ui_about_meta_channel) to BuildConfig.CHANNEL,
                        ModuleText.s(R.string.ui_about_meta_edition) to BuildConfig.DISPLAY_VERSION,
                    ),
                    columns = if (isLandscape) 4 else 2,
                    modifier = Modifier.padding(top = 4.dp)
                )

                val emailOk = CONTACT_EMAIL.isNotBlank()
                val linkedInOk = CONTACT_LINKEDIN_URL.isNotBlank()
                if (emailOk || linkedInOk) {
                    WccEyebrow(ModuleText.s(R.string.ui_about_say_hi), modifier = Modifier.padding(top = 8.dp))
                    Text(ModuleText.s(R.string.ui_about_say_hi_body), style = type.small, color = glass.text2)
                    if (emailOk) {
                        val title = ModuleText.s(R.string.ui_about_bug_title)
                        AboutContactRow(
                            icon = Icons.Rounded.BugReport,
                            hue = WccStatus.Orange,
                            title = title,
                            subtitle = ModuleText.s(R.string.ui_about_bug_sub, CONTACT_EMAIL),
                            onClick = {
                                Toast.makeText(context, title, Toast.LENGTH_SHORT).show()
                                val intent = Intent(Intent.ACTION_SENDTO).apply {
                                    data = Uri.parse("mailto:$CONTACT_EMAIL")
                                    putExtra(Intent.EXTRA_SUBJECT, "WCC Companion ${BuildConfig.DISPLAY_VERSION}")
                                }
                                runCatching { context.startActivity(intent) }
                            }
                        )
                    }
                    if (linkedInOk) {
                        val title = ModuleText.s(R.string.ui_about_chat_title)
                        AboutContactRow(
                            icon = Icons.Rounded.ChatBubble,
                            hue = WccStatus.Blue,
                            title = title,
                            subtitle = ModuleText.s(R.string.ui_about_chat_sub, CONTACT_LINKEDIN_HANDLE),
                            onClick = {
                                Toast.makeText(context, title, Toast.LENGTH_SHORT).show()
                                val intent = Intent(Intent.ACTION_VIEW, Uri.parse(CONTACT_LINKEDIN_URL))
                                runCatching { context.startActivity(intent) }
                            }
                        )
                    }
                }
                WccPrimaryButton(
                    label = ModuleText.s(R.string.ui_about_got_it),
                    onClick = onDismiss,
                    modifier = Modifier.fillMaxWidth().padding(top = 6.dp),
                    height = 52.dp
                )
            }
        }
    }
}

/** A contact row: tinted icon tile, title, subtitle, as Profile's setting rows; the whole row is the target. */
@Composable
private fun AboutContactRow(
    icon: androidx.compose.ui.graphics.vector.ImageVector,
    hue: androidx.compose.ui.graphics.Color,
    title: String,
    subtitle: String,
    onClick: () -> Unit,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val shape = RoundedCornerShape(18.dp)
    val interaction = remember { MutableInteractionSource() }
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 64.dp)
            .pressScale(interaction)
            .glassControl(glass, shape, hairline = true)
            .clickable(interaction, indication = null, onClick = onClick)
            .padding(horizontal = 12.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        WccIconTile(icon, hue, size = 40.dp, glyph = 22.dp)
        Spacer(Modifier.width(14.dp))
        Column(Modifier.weight(1f)) {
            Text(title, style = type.cardTitleSmall, color = glass.text, maxLines = 1, overflow = TextOverflow.Ellipsis)
            Text(subtitle, style = type.small, color = glass.text2, maxLines = 2)
        }
        Icon(Icons.AutoMirrored.Rounded.OpenInNew, contentDescription = null, tint = glass.text3, modifier = Modifier.size(18.dp))
    }
}
