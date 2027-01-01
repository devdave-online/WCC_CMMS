package com.example.wcc_companion_app.ui.auth

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Link
import androidx.compose.material.icons.rounded.QrCodeScanner
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.hilt.navigation.compose.hiltViewModel
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.components.WccEyebrow
import com.example.wcc_companion_app.ui.components.WccIconTile
import com.example.wcc_companion_app.ui.components.WccWaveBackground
import com.example.wcc_companion_app.ui.components.pressScale
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.scan.ScannerScreen
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import com.example.wcc_companion_app.ui.theme.WccStatus
import com.example.wcc_companion_app.ui.theme.glassControl
import com.example.wcc_companion_app.ui.theme.glassSurface
import com.example.wcc_companion_app.ui.theme.toneText

/**
 * CA-12 / X-12: pair this phone with the code from the web (My Profile -> Companion app): scan the QR, or paste
 * the code. After pairing the phone keeps only its sealed device key - no password - and every request proves
 * itself with it. CA-27: the sign-in screen's glass card, the steps numbered, one main button (scan).
 */
@Composable
fun PairScreen(
    onPaired: () -> Unit,
    onBack: () -> Unit,
    notice: String? = null,
    viewModel: PairViewModel = hiltViewModel(),
) {
    val state by viewModel.state.collectAsState()
    var scanning by remember { mutableStateOf(false) }
    var pasted by remember { mutableStateOf("") }
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    val working = state is PairViewModel.State.Working

    LaunchedEffect(state) { if (state is PairViewModel.State.Done) onPaired() }

    if (scanning) {
        ScannerScreen(
            onCodeScanned = { raw -> scanning = false; viewModel.pair(raw) },
            onClose = { scanning = false },
            title = ModuleText.s(R.string.ui_pair_scan_code),
        )
        return
    }

    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
        WccWaveBackground(glass.isDark)
        Column(
            modifier = Modifier
                .statusBarsPadding()
                .navigationBarsPadding()
                .imePadding()
                .padding(24.dp)
                .widthIn(max = 520.dp)
                .fillMaxWidth()
                .glassSurface(glass, RoundedCornerShape(28.dp))
                .verticalScroll(rememberScrollState())
                .padding(start = 24.dp, end = 24.dp, top = 26.dp, bottom = 16.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            WccIconTile(Icons.Rounded.Link, primary, size = 56.dp, glyph = 30.dp)
            Spacer(Modifier.height(14.dp))
            WccEyebrow(ModuleText.s(R.string.ui_pair_eyebrow))
            Text(ModuleText.s(R.string.ui_pair_title), style = type.panelTitle, color = glass.text, modifier = Modifier.padding(top = 4.dp))
            notice?.let {
                Text(
                    it,
                    style = type.value,
                    color = toneText(WccStatus.Red, glass.isDark),
                    textAlign = TextAlign.Center,
                    modifier = Modifier.padding(top = 10.dp)
                )
            }

            Column(Modifier.fillMaxWidth().padding(top = 18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                PairStep(1, ModuleText.s(R.string.ui_pair_step_1))
                PairStep(2, ModuleText.s(R.string.ui_pair_step_2))
                PairStep(3, ModuleText.s(R.string.ui_pair_step_3))
            }

            // the one main action: scan
            val scanInteraction = remember { MutableInteractionSource() }
            Row(
                modifier = Modifier
                    .padding(top = 22.dp)
                    .fillMaxWidth()
                    .height(56.dp)
                    .pressScale(scanInteraction)
                    .background(if (working) primary.copy(alpha = 0.5f) else primary, RoundedCornerShape(50))
                    .clickable(scanInteraction, indication = null, enabled = !working) { viewModel.reset(); scanning = true },
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.Center
            ) {
                Icon(Icons.Rounded.QrCodeScanner, null, tint = MaterialTheme.colorScheme.onPrimary, modifier = Modifier.size(23.dp))
                Spacer(Modifier.width(9.dp))
                Text(ModuleText.s(R.string.ui_pair_scan_code), style = type.button, color = MaterialTheme.colorScheme.onPrimary)
            }

            // the fallback: paste the code printed under the QR
            Text(
                ModuleText.s(R.string.ui_pair_paste_hint),
                style = type.small,
                color = glass.text2,
                modifier = Modifier.padding(top = 18.dp, bottom = 8.dp)
            )
            OutlinedTextField(
                value = pasted,
                onValueChange = { pasted = it; viewModel.reset() },
                placeholder = { Text(ModuleText.s(R.string.ui_pair_code_placeholder), style = type.body, color = glass.text3) },
                singleLine = false,
                maxLines = 4,
                textStyle = type.mono.copy(color = glass.text),
                shape = RoundedCornerShape(16.dp),
                colors = OutlinedTextFieldDefaults.colors(
                    focusedContainerColor = glass.control,
                    unfocusedContainerColor = glass.control,
                    unfocusedBorderColor = glass.hairline,
                    focusedBorderColor = primary,
                ),
                modifier = Modifier.fillMaxWidth(),
            )
            val pasteInteraction = remember { MutableInteractionSource() }
            val canPaste = pasted.isNotBlank() && !working
            Box(
                modifier = Modifier
                    .padding(top = 10.dp)
                    .fillMaxWidth()
                    .height(52.dp)
                    .pressScale(pasteInteraction)
                    .glassControl(glass, RoundedCornerShape(50), hairline = true)
                    .clickable(pasteInteraction, indication = null, enabled = canPaste) { viewModel.pair(pasted) },
                contentAlignment = Alignment.Center
            ) {
                Text(ModuleText.s(R.string.ui_pair_with_code), style = type.button, color = if (canPaste) glass.text else glass.text3)
            }

            when (val s = state) {
                PairViewModel.State.Working -> Row(Modifier.padding(top = 14.dp), verticalAlignment = Alignment.CenterVertically) {
                    CircularProgressIndicator(color = primary, strokeWidth = 2.5.dp, modifier = Modifier.size(18.dp))
                    Spacer(Modifier.width(10.dp))
                    Text(ModuleText.s(R.string.ui_pair_working), style = type.small, color = glass.text2)
                }
                is PairViewModel.State.Failed -> Text(
                    s.message,
                    style = type.value,
                    color = toneText(WccStatus.Red, glass.isDark),
                    textAlign = TextAlign.Center,
                    modifier = Modifier.padding(top = 14.dp)
                )
                else -> Unit
            }

            Text(
                ModuleText.s(R.string.ui_pair_not_now),
                style = type.button,
                color = glass.text2,
                modifier = Modifier
                    .padding(top = 12.dp)
                    .clickable(onClick = onBack)
                    .padding(horizontal = 16.dp, vertical = 10.dp)
            )
        }
    }
}

/** One numbered step: a small accent disc with the number, the words beside it. */
@Composable
private fun PairStep(n: Int, text: String) {
    val glass = LocalWccGlass.current
    val type = LocalWccType.current
    val primary = MaterialTheme.colorScheme.primary
    Row(verticalAlignment = Alignment.Top) {
        Box(
            Modifier
                .size(26.dp)
                .background(primary.copy(alpha = if (glass.isDark) 0.22f else 0.12f), CircleShape)
                .border(1.dp, primary.copy(alpha = 0.4f), CircleShape),
            contentAlignment = Alignment.Center
        ) { Text("$n", style = type.chip, color = toneText(primary, glass.isDark)) }
        Spacer(Modifier.width(12.dp))
        Text(text, style = type.body, color = glass.text, modifier = Modifier.padding(top = 2.dp))
    }
}
