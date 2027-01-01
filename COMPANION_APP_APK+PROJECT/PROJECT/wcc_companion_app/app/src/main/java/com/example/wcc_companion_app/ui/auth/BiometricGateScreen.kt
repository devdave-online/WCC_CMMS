package com.example.wcc_companion_app.ui.auth

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Fingerprint
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.Icon
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.fragment.app.FragmentActivity
import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.security.DeviceBiometricLock

/**
 * Full-screen device lock gate before [AppShell].
 * Local only — does not call plant APIs or touch Room.
 */
@Composable
fun BiometricGateScreen(
    onUnlocked: () -> Unit,
    onUsePassword: () -> Unit,
    /** CA-12: a paired phone has no password - this fallback would only unpair it. The prompt's device PIN still works. */
    showPasswordFallback: Boolean = true,
) {
    val context = LocalContext.current
    val activity = context as? FragmentActivity
    var errorText by remember { mutableStateOf<String?>(null) }
    var promptNonce by remember { mutableStateOf(0) }

    fun launchPrompt() {
        // Already trusted this process (e.g. after rotation recreation) — skip sheet.
        if (DeviceBiometricLock.processUnlocked) {
            onUnlocked()
            return
        }
        val act = activity
        if (act == null) {
            errorText = context.getString(R.string.biometric_unavailable)
            return
        }
        errorText = null
        DeviceBiometricLock.prompt(
            activity = act,
            onSuccess = onUnlocked,
            onError = { errorText = it },
            onCancel = { errorText = context.getString(R.string.biometric_cancelled) },
        )
    }

    LaunchedEffect(promptNonce) {
        launchPrompt()
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(
                com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.isDark.let { dark ->
                    androidx.compose.ui.graphics.Brush.verticalGradient(
                        listOf(com.example.wcc_companion_app.ui.theme.WccCanvas.top(dark), com.example.wcc_companion_app.ui.theme.WccCanvas.bottom(dark))
                    )
                }
            )
            .statusBarsPadding()
            .padding(24.dp),
        contentAlignment = Alignment.Center
    ) {
        Column(
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(12.dp),
            modifier = Modifier.fillMaxWidth()
        ) {
            Box(
                modifier = Modifier
                    .size(88.dp)
                    .clip(CircleShape)
                    .background(MaterialTheme.colorScheme.primary.copy(alpha = 0.15f)),
                contentAlignment = Alignment.Center
            ) {
                Icon(
                    Icons.Rounded.Fingerprint,
                    contentDescription = null,
                    tint = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.size(48.dp)
                )
            }
            Spacer(modifier = Modifier.height(8.dp))
            Text(
                stringResource(R.string.biometric_gate_title),
                style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.panelTitle,
                color = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.text,
                textAlign = TextAlign.Center
            )
            Text(
                stringResource(R.string.biometric_gate_body),
                style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.body,
                color = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.text2,
                textAlign = TextAlign.Center,
                modifier = Modifier.padding(horizontal = 12.dp)
            )
            if (!errorText.isNullOrBlank()) {
                Text(
                    errorText!!,
                    style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.small,
                    color = com.example.wcc_companion_app.ui.theme.toneText(com.example.wcc_companion_app.ui.theme.WccStatus.Red, com.example.wcc_companion_app.ui.theme.LocalWccGlass.current.isDark),
                    textAlign = TextAlign.Center
                )
            }
            Spacer(modifier = Modifier.height(16.dp))
            com.example.wcc_companion_app.ui.components.WccPrimaryButton(
                label = stringResource(R.string.biometric_unlock),
                onClick = { promptNonce++ },
                modifier = Modifier.fillMaxWidth(),
                height = 52.dp,
            )
            if (showPasswordFallback) {
                com.example.wcc_companion_app.ui.ppr.GlassButton(
                    stringResource(R.string.biometric_use_password),
                    Modifier.fillMaxWidth(),
                    onUsePassword,
                )
            }
        }
    }
}
