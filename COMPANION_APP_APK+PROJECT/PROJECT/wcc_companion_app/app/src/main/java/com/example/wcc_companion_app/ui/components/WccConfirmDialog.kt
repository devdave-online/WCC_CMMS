package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.ui.perf.WccWindowDialog
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import androidx.compose.ui.window.Dialog
import androidx.compose.ui.window.DialogProperties
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface

/**
 * CA-27: a yes/no question in the app's own look (the glass card, two labelled pills) instead of the
 * stock Material dialog. [destructive] paints the confirm pill red (quit, discard).
 */
@Composable
fun WccConfirmDialog(
    title: String,
    message: String,
    confirmLabel: String,
    onConfirm: () -> Unit,
    dismissLabel: String,
    onDismiss: () -> Unit,
    destructive: Boolean = false,
) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    WccWindowDialog(onDismissRequest = onDismiss, properties = DialogProperties(usePlatformDefaultWidth = false)) {
        Column(
            modifier = Modifier
                .padding(horizontal = 24.dp)
                .widthIn(max = 440.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp), fill = glass.surfaceSolid)
                .padding(start = 22.dp, end = 22.dp, top = 24.dp, bottom = 18.dp)
        ) {
            Text(title, style = type.panelTitle, color = glass.text)
            Spacer(Modifier.height(8.dp))
            Text(message, style = type.body, color = glass.text2)
            Spacer(Modifier.height(22.dp))
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                val dismissInteraction = remember { MutableInteractionSource() }
                Box(
                    Modifier
                        .weight(1f)
                        .height(52.dp)
                        .pressScale(dismissInteraction)
                        .glassControl(glass, RoundedCornerShape(50), hairline = true)
                        .clickable(dismissInteraction, indication = null, onClick = onDismiss),
                    contentAlignment = Alignment.Center
                ) { Text(dismissLabel, style = type.button, color = glass.text) }
                val confirmInteraction = remember { MutableInteractionSource() }
                Box(
                    Modifier
                        .weight(1f)
                        .height(52.dp)
                        .pressScale(confirmInteraction)
                        .background(if (destructive) WccStatus.Red else MaterialTheme.colorScheme.primary, RoundedCornerShape(50))
                        .clickable(confirmInteraction, indication = null, onClick = onConfirm),
                    contentAlignment = Alignment.Center
                ) {
                    Text(
                        confirmLabel,
                        style = type.button,
                        color = if (destructive) Color.White else MaterialTheme.colorScheme.onPrimary
                    )
                }
            }
        }
    }
}
