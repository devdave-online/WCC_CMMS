package com.example.wcc_companion_app.ui.components

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.ui.modules.ModuleText
import com.example.wcc_companion_app.ui.theme.glassControl
import android.Manifest
import android.content.pm.PackageManager
import android.graphics.BitmapFactory
import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.AddAPhoto
import androidx.compose.material.icons.rounded.CheckCircle
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.PhotoLibrary
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import java.io.File
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/**
 * CA-46: the camera / photo picker is the app's own errand - the app lock must not engage for it (it threw away the
 * open form and the photo). If nothing opens, nothing is waited for.
 */
private inline fun launchOwnTask(launch: () -> Unit) {
    com.example.wcc_companion_app.data.security.DeviceBiometricLock.leavingForOwnTask()
    try {
        launch()
    } catch (e: android.content.ActivityNotFoundException) {
        com.example.wcc_companion_app.data.security.DeviceBiometricLock.ownTaskNotStarted()
        android.util.Log.w("WccEvidence", "No app for this photo action", e)
    }
}

/**
 * Floor photo evidence strip — camera / gallery → parent ViewModel queues offline upload.
 */
@Composable
fun PhotoEvidenceStrip(
    items: List<PendingMediaEntity>,
    onAddUri: (Uri, mimeType: String) -> Unit,
    onRemove: (mediaId: String) -> Unit,
    modifier: Modifier = Modifier,
    /** False where the strip's section already says "Evidence photos". */
    showTitle: Boolean = true,
) {
    val context = LocalContext.current
    var captureUri by remember { mutableStateOf<Uri?>(null) }

    // CA-99 (Redmi walk-through, 12 Dec): online a photo uploads within a second and its tile vanished - nothing said it
    // had gone to the server, so it could be added again. A photo that leaves the queue while the form is open (and
    // was not removed by the person) keeps a tile: a check and the queue's own word for an upload.
    val shown = remember { mutableSetOf<String>() }
    val removedByPerson = remember { mutableSetOf<String>() }
    var sentHere by remember { mutableIntStateOf(0) }
    val ids = items.map { it.mediaId }.toSet()
    LaunchedEffect(ids) {
        sentHere += EvidenceSent.newlySent(shown, ids, removedByPerson)
        shown.clear(); shown.addAll(ids)
    }

    // Prefer Photo Picker (Android 13+) — GetContent often fails to return a URI
    // on Samsung multi-select pickers when Done is pressed.
    val galleryLauncher = rememberLauncherForActivityResult(
        ActivityResultContracts.PickVisualMedia()
    ) { uri ->
        if (uri != null) {
            val mime = context.contentResolver.getType(uri) ?: "image/jpeg"
            android.util.Log.i("WccEvidence", "Gallery picked $uri mime=$mime")
            onAddUri(uri, mime)
        } else {
            android.util.Log.w("WccEvidence", "Gallery pick cancelled / null URI")
        }
    }

    val cameraLauncher = rememberLauncherForActivityResult(
        ActivityResultContracts.TakePicture()
    ) { ok ->
        val uri = captureUri
        if (ok && uri != null) onAddUri(uri, "image/jpeg")
    }

    val permissionLauncher = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestPermission()
    ) { granted ->
        if (granted) {
            val uri = createCaptureUri(context)
            captureUri = uri
            launchOwnTask { cameraLauncher.launch(uri) }
        }
    }

    fun startCamera() {
        val hasCam = ContextCompat.checkSelfPermission(
            context, Manifest.permission.CAMERA
        ) == PackageManager.PERMISSION_GRANTED
        if (hasCam) {
            val uri = createCaptureUri(context)
            captureUri = uri
            launchOwnTask { cameraLauncher.launch(uri) }
        } else {
            permissionLauncher.launch(Manifest.permission.CAMERA)
        }
    }

    Column(modifier = modifier.fillMaxWidth()) {
        val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
        val type = com.example.wcc_companion_app.ui.theme.LocalWccType.current
        if (showTitle) {
            Text(ModuleText.s(R.string.ui_ev_title), style = type.value, color = glass.text)
        }
        Text(ModuleText.s(R.string.ui_ev_sub), style = type.small, color = glass.text2)
        Spacer(Modifier.height(8.dp))
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .horizontalScroll(rememberScrollState()),
            horizontalArrangement = Arrangement.spacedBy(8.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            EvidenceActionChip(Icons.Rounded.AddAPhoto, ModuleText.s(R.string.ui_ev_camera)) { startCamera() }
            EvidenceActionChip(Icons.Rounded.PhotoLibrary, ModuleText.s(R.string.ui_ev_gallery)) {
                launchOwnTask {
                    galleryLauncher.launch(
                        PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)
                    )
                }
            }

            items.forEach { media ->
                Box(
                    modifier = Modifier
                        .size(72.dp)
                        .clip(RoundedCornerShape(12.dp))
                        .border(
                            1.dp,
                            MaterialTheme.colorScheme.outline.copy(alpha = 0.4f),
                            RoundedCornerShape(12.dp)
                        )
                ) {
                    LocalPhotoThumb(path = media.localPath)
                    Box(
                        modifier = Modifier
                            .align(Alignment.BottomCenter)
                            .fillMaxWidth()
                            .background(Color.Black.copy(alpha = 0.55f))
                            .padding(vertical = 2.dp)
                    ) {
                        Text(
                            text = when (media.status) {
                                "PENDING", "FAILED", "HELD" -> ModuleText.s(R.string.ui_ev_queued)
                                "IN_FLIGHT" -> "…"
                                "UPLOADED" -> ModuleText.s(R.string.ui_langpicker_ok)
                                "REFUSED" -> ModuleText.s(R.string.ui_sync_st_refused)
                                else -> media.status
                            },
                            color = Color.White,
                            fontSize = 9.sp,
                            modifier = Modifier.align(Alignment.Center)
                        )
                    }
                    IconButton(
                        onClick = { removedByPerson += media.mediaId; onRemove(media.mediaId) },
                        modifier = Modifier
                            .align(Alignment.TopEnd)
                            .size(28.dp)
                    ) {
                        Icon(
                            Icons.Rounded.Close,
                            contentDescription = ModuleText.s(R.string.ui_ev_remove),
                            tint = Color.White,
                            modifier = Modifier.size(16.dp)
                        )
                    }
                }
            }
            repeat(sentHere) { SentTile() }
        }
    }
}

/** CA-99: which photos left the queue by being sent (not removed by the person). Pure, for a unit test. */
internal object EvidenceSent {
    fun newlySent(before: Set<String>, now: Set<String>, removedByPerson: Set<String>): Int =
        before.count { it !in now && it !in removedByPerson }
}

/** CA-99: a photo sent while the form was open - its file is gone from the phone (CA-100), so a check stands in. */
@Composable
private fun SentTile() {
    val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
        modifier = Modifier
            .size(72.dp)
            .glassControl(glass, RoundedCornerShape(12.dp), hairline = true)
            .padding(4.dp)
    ) {
        Icon(
            Icons.Rounded.CheckCircle, contentDescription = null,
            tint = com.example.wcc_companion_app.ui.theme.toneText(com.example.wcc_companion_app.ui.theme.WccStatus.Green, glass.isDark),
        )
        Spacer(Modifier.height(4.dp))
        Text(ModuleText.s(R.string.ui_langpicker_ok), style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.small, color = glass.text, maxLines = 1)
    }
}

@Composable
private fun EvidenceActionChip(
    icon: ImageVector,
    label: String,
    onClick: () -> Unit,
) {
    val glass = com.example.wcc_companion_app.ui.theme.LocalWccGlass.current
    val interaction = androidx.compose.runtime.remember { androidx.compose.foundation.interaction.MutableInteractionSource() }
    Column(
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
        modifier = Modifier
            .size(72.dp)
            .pressScale(interaction)
            .glassControl(glass, RoundedCornerShape(16.dp), hairline = true)
            .clickable(interaction, indication = null, onClick = onClick)
            .padding(4.dp)
    ) {
        Icon(icon, contentDescription = null, tint = com.example.wcc_companion_app.ui.theme.toneText(MaterialTheme.colorScheme.primary, glass.isDark))
        Spacer(Modifier.height(4.dp))
        Text(label, style = com.example.wcc_companion_app.ui.theme.LocalWccType.current.small, color = glass.text, maxLines = 1)
    }
}

/** A thumbnail being decoded, decoded, or not decodable. */
private sealed interface Thumb {
    data object Loading : Thumb
    data object Failed : Thumb
    class Ready(val image: ImageBitmap) : Thumb
}

/**
 * CA-28: the camera's full-size JPEG (12 MP is ~48 MB as a bitmap) used to be decoded on the main
 * thread, during composition, for a 72 dp tile - a 100-300 ms freeze per photo when a takeover or
 * work-order screen opened. Now it is decoded off the main thread and downsampled to ~3x the tile.
 */
@Composable
private fun LocalPhotoThumb(path: String) {
    val thumb by produceState<Thumb>(initialValue = Thumb.Loading, path) {
        value = withContext(Dispatchers.IO) { decodeThumb(path, THUMB_TARGET_PX) }
    }
    when (val t = thumb) {
        is Thumb.Ready -> Image(
            bitmap = t.image,
            contentDescription = null,
            contentScale = ContentScale.Crop,
            modifier = Modifier.fillMaxSize()
        )
        // a plain tile while it decodes; "IMG" only when the file can't be read, as before
        else -> Box(
            modifier = Modifier
                .fillMaxSize()
                .background(MaterialTheme.colorScheme.surfaceVariant),
            contentAlignment = Alignment.Center
        ) {
            if (t is Thumb.Failed) Text(ModuleText.s(R.string.ui_ev_img), fontSize = 12.sp, fontWeight = FontWeight.Bold)
        }
    }
}

private const val THUMB_TARGET_PX = 216   // 72 dp tile x 3 (xxhdpi); Crop fills it either way

/**
 * The largest power-of-two step down that keeps the photo's SHORT side at or above [targetPx]
 * (BitmapFactory only honours powers of two). 4000x3000 -> 8 (500x375); a small photo -> 1.
 */
internal fun thumbSampleSize(shortSide: Int, targetPx: Int): Int {
    var sample = 1
    while (shortSide / (sample * 2) >= targetPx) sample *= 2
    return sample
}

private fun decodeThumb(path: String, targetPx: Int): Thumb = try {
    val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    BitmapFactory.decodeFile(path, bounds)
    val sample = thumbSampleSize(minOf(bounds.outWidth, bounds.outHeight), targetPx)
    val bmp = BitmapFactory.decodeFile(path, BitmapFactory.Options().apply { inSampleSize = sample })
    if (bmp != null) Thumb.Ready(bmp.asImageBitmap()) else Thumb.Failed
} catch (_: Exception) {
    Thumb.Failed
} catch (_: OutOfMemoryError) {
    Thumb.Failed
}

private fun createCaptureUri(context: android.content.Context): Uri {
    val dir = File(context.cacheDir, "evidence_capture").apply { mkdirs() }
    val file = File(dir, "cap_${System.currentTimeMillis()}.jpg")
    return FileProvider.getUriForFile(
        context,
        "${context.packageName}.fileprovider",
        file
    )
}
