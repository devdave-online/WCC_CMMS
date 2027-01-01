package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Add
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Remove
import androidx.compose.material.icons.rounded.Warning
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExposedDropdownMenuBox
import androidx.compose.material3.ExposedDropdownMenuDefaults
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.ppr.wbFieldColors
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

/*
 * CA-49: the parts of the technician's tall forms (take-over, hold, close-out, ticket details, work order),
 * the app's glass look in one place. The short sheets stay ui.ppr.WbSheet.
 */

/**
 * A tall glass form in the middle of the screen; [content] lays out its header, scroll and sticky actions.
 * [fitContent]: only as tall as it needs (no empty void under a short list), up to the same limit; its
 * scrolling part then takes `weight(1f, fill = false)`.
 */
@Composable
fun WccFormSheet(
    onDismiss: () -> Unit,
    wide: Boolean = false,
    fitContent: Boolean = false,
    content: @Composable ColumnScope.() -> Unit,
) {
    val glass = LocalWccGlass.current
    val maxHeight = (androidx.compose.ui.platform.LocalConfiguration.current.screenHeightDp * 0.95f).dp
    WccWindowDialog(onDismissRequest = onDismiss, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Column(
            modifier = Modifier
                .widthIn(max = if (wide) 960.dp else 640.dp)
                .fillMaxWidth(if (wide) 0.97f else 0.94f)
                .then(if (fitContent) Modifier.heightIn(max = maxHeight) else Modifier.fillMaxHeight(0.95f))
                .windowInsetsPadding(WindowInsets.systemBars)
                .imePadding()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid),
            content = content,
        )
    }
}

/** A titled group inside a form: a dot in the hue of its meaning, the eyebrow, then its fields. */
@Composable
fun WccFormSection(title: String, hue: Color, content: @Composable ColumnScope.() -> Unit) {
    val glass = LocalWccGlass.current
    Column(
        Modifier
            .fillMaxWidth()
            .glassControl(glass, RoundedCornerShape(20.dp), hairline = true)
            .padding(14.dp)
    ) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Box(Modifier.size(6.dp).background(hue, CircleShape))
            Spacer(Modifier.width(8.dp))
            WccEyebrow(title, color = toneText(hue, glass.isDark))
        }
        Spacer(Modifier.height(12.dp))
        content()
    }
}

/** A list field: shows [value], picks from [options] as (what is kept, what is shown). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun WccFormDropdown(
    label: String,
    value: String,
    options: List<Pair<String, String>>,
    onPick: (String) -> Unit,
    isError: Boolean = false,
) {
    var expanded by remember { mutableStateOf(false) }
    ExposedDropdownMenuBox(expanded = expanded, onExpandedChange = { expanded = it }) {
        OutlinedTextField(
            value = value, onValueChange = {}, readOnly = true, isError = isError,
            label = { Text(label) },
            trailingIcon = { ExposedDropdownMenuDefaults.TrailingIcon(expanded) },
            shape = RoundedCornerShape(16.dp), colors = wbFieldColors(),
            modifier = Modifier.fillMaxWidth().menuAnchor(),
        )
        ExposedDropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
            options.forEach { (kept, shown) ->
                DropdownMenuItem(text = { Text(shown) }, onClick = { onPick(kept); expanded = false })
            }
        }
    }
}

/** One of a few choices, always visible and easy to hit with gloves; the chosen one has the check. */
@Composable
fun WccFormChoice(label: String, selected: Boolean, onClick: () -> Unit) {
    val glass = LocalWccGlass.current
    val primary = MaterialTheme.colorScheme.primary
    val shape = RoundedCornerShape(16.dp)
    val i = remember { MutableInteractionSource() }
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = 52.dp)
            .pressScale(i)
            .then(
                if (selected) Modifier
                    .background(primary.copy(alpha = if (glass.isDark) 0.18f else 0.10f), shape)
                    .border(1.dp, primary.copy(alpha = 0.55f), shape)
                else Modifier.glassControl(glass, shape, hairline = true)
            )
            .clickable(i, indication = null, onClick = onClick)
            .padding(horizontal = 14.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Text(label, style = LocalWccType.current.value, color = glass.text, modifier = Modifier.weight(1f))
        if (selected) {
            Icon(Icons.Rounded.CheckCircle, contentDescription = null, tint = toneText(primary, glass.isDark), modifier = Modifier.size(22.dp))
        }
    }
}

/** A secondary action: a labelled glass pill with its icon tinted by meaning, as under the cards. */
@Composable
fun WccFormAction(
    icon: ImageVector,
    hue: Color,
    label: String,
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    onClick: () -> Unit,
) {
    val glass = LocalWccGlass.current
    val i = remember { MutableInteractionSource() }
    Row(
        modifier = modifier
            .heightIn(min = 52.dp)
            .alpha(if (enabled) 1f else 0.5f)
            .pressScale(i)
            .glassControl(glass, RoundedCornerShape(50), hairline = true)
            .clickable(i, indication = null, enabled = enabled, onClick = onClick)
            .padding(horizontal = 16.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.Center
    ) {
        Icon(icon, contentDescription = null, tint = toneText(hue, glass.isDark), modifier = Modifier.size(20.dp))
        Spacer(Modifier.width(8.dp))
        Text(label, style = LocalWccType.current.button, color = glass.text, textAlign = TextAlign.Center)
    }
}

/** A form's validation or server error, above its actions so nothing covers it. */
@Composable
fun WccFormError(text: String, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    val tone = toneText(WccStatus.Red, glass.isDark)
    Row(
        modifier = modifier
            .fillMaxWidth()
            .background(WccStatus.Red.copy(alpha = if (glass.isDark) 0.16f else 0.10f), RoundedCornerShape(14.dp))
            .padding(horizontal = 14.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically
    ) {
        Icon(Icons.Rounded.Warning, contentDescription = null, tint = tone, modifier = Modifier.size(18.dp))
        Spacer(Modifier.width(8.dp))
        Text(text, style = LocalWccType.current.small, color = tone)
    }
}

/** Large +/- targets, usable with gloves. */
@Composable
fun WccQtyStepper(qty: Int, onChange: (Int) -> Unit, canDecrease: Boolean = true, canIncrease: Boolean = true) {
    val glass = LocalWccGlass.current
    Row(verticalAlignment = Alignment.CenterVertically) {
        QtyButton(Icons.Rounded.Remove, ModuleText.s(R.string.ui_form_decrease), canDecrease) { onChange(qty - 1) }
        Text(
            qty.toString(),
            modifier = Modifier.widthIn(min = 36.dp).padding(horizontal = 6.dp),
            style = LocalWccType.current.cardTitleSmall,
            color = glass.text,
            textAlign = TextAlign.Center
        )
        QtyButton(Icons.Rounded.Add, ModuleText.s(R.string.ui_form_increase), canIncrease) { onChange(qty + 1) }
    }
}

@Composable
private fun QtyButton(icon: ImageVector, description: String, enabled: Boolean, onClick: () -> Unit) {
    val glass = LocalWccGlass.current
    val i = remember { MutableInteractionSource() }
    Box(
        modifier = Modifier
            .size(48.dp)
            .alpha(if (enabled) 1f else 0.4f)
            .pressScale(i)
            .glassControl(glass, CircleShape, hairline = true)
            .clickable(i, indication = null, enabled = enabled, onClick = onClick),
        contentAlignment = Alignment.Center
    ) {
        Icon(icon, contentDescription = description, tint = toneText(MaterialTheme.colorScheme.primary, glass.isDark), modifier = Modifier.size(22.dp))
    }
}
