package com.example.wcc_companion_app.ui.components

import android.graphics.Bitmap
import android.graphics.Paint
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.gestures.detectDragGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshots.SnapshotStateList
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import com.example.wcc_companion_app.ui.theme.LocalWccGlass
import com.example.wcc_companion_app.ui.theme.LocalWccType
import java.io.ByteArrayOutputStream

/**
 * CA-22: a signature drawn with a finger - a set's, the record's, an approving engineer's (PPCL, web X-10). What the
 * server takes is a PNG data URL of at most 200 KB (api/ppcl/records.php, api/companion/ppcl_approvals.php).
 */
class SignatureState {
    internal val strokes: SnapshotStateList<List<Offset>> = mutableStateListOf()
    internal var size: IntSize = IntSize.Zero

    val isEmpty: Boolean get() = strokes.none { it.size > 1 }
    fun clear() = strokes.clear()

    /** The drawing as the server takes it, or null when nothing was drawn. */
    fun toPngDataUrl(): String? {
        if (isEmpty || size.width == 0 || size.height == 0) return null
        val out = SignatureImage.fit(strokes.toList(), size.width.toFloat(), size.height.toFloat(), SignatureImage.WIDTH, SignatureImage.HEIGHT)
        val bmp = Bitmap.createBitmap(SignatureImage.WIDTH, SignatureImage.HEIGHT, Bitmap.Config.ARGB_8888)
        val canvas = android.graphics.Canvas(bmp)
        canvas.drawColor(android.graphics.Color.WHITE)
        val paint = Paint().apply {
            color = android.graphics.Color.BLACK; strokeWidth = 4f; style = Paint.Style.STROKE
            strokeCap = Paint.Cap.ROUND; strokeJoin = Paint.Join.ROUND; isAntiAlias = true
        }
        out.forEach { s -> for (i in 1 until s.size) canvas.drawLine(s[i - 1].first, s[i - 1].second, s[i].first, s[i].second, paint) }
        val bytes = ByteArrayOutputStream().use { bmp.compress(Bitmap.CompressFormat.PNG, 100, it); it.toByteArray() }
        bmp.recycle()
        return SignatureImage.dataUrl(bytes)
    }
}

/** The pure part of a signature: fitting the strokes into the image, and the data URL. */
object SignatureImage {
    const val WIDTH = 600
    const val HEIGHT = 200
    /** The server's cap (inc/ppcl_execute.php, 200 KB per signature). */
    const val MAX_BYTES = 200 * 1024

    /** The strokes scaled from the pad ([w] x [h] px) into [tw] x [th], keeping their shape, centred. */
    fun fit(strokes: List<List<Offset>>, w: Float, h: Float, tw: Int, th: Int): List<List<Pair<Float, Float>>> {
        val k = minOf(tw / w, th / h)
        val dx = (tw - w * k) / 2f
        val dy = (th - h * k) / 2f
        return strokes.filter { it.size > 1 }.map { s -> s.map { p -> (p.x * k + dx) to (p.y * k + dy) } }
    }

    fun dataUrl(png: ByteArray): String? =
        if (png.isEmpty() || png.size > MAX_BYTES) null else "data:image/png;base64," + java.util.Base64.getEncoder().encodeToString(png)
}

@Composable
fun rememberSignatureState(): SignatureState = remember { SignatureState() }

/** The pad: draw with a finger; [hint] shows until the first stroke. Takes every drag (no scrolling through it). */
@Composable
fun WccSignaturePad(state: SignatureState, hint: String, modifier: Modifier = Modifier) {
    val glass = LocalWccGlass.current
    val ink = if (glass.isDark) Color.White else Color(0xFF0F172A)
    Box(
        modifier
            .fillMaxWidth()
            .height(150.dp)
            .background(glass.control, RoundedCornerShape(16.dp))
            .border(1.dp, glass.hairline, RoundedCornerShape(16.dp))
            .onSizeChanged { state.size = it }
            .pointerInput(state) {
                var current = mutableListOf<Offset>()
                detectDragGestures(
                    onDragStart = { o -> current = mutableListOf(o); state.strokes.add(current.toList()) },
                    onDrag = { change, _ ->
                        change.consume()
                        current.add(change.position)
                        state.strokes[state.strokes.lastIndex] = current.toList()
                    },
                )
            },
        contentAlignment = Alignment.Center,
    ) {
        if (state.isEmpty) Text(hint, style = LocalWccType.current.small, color = glass.text3, modifier = Modifier.padding(12.dp))
        Canvas(Modifier.matchParentSize()) {
            state.strokes.forEach { s ->
                if (s.size < 2) return@forEach
                val p = Path().apply { moveTo(s[0].x, s[0].y); for (i in 1 until s.size) lineTo(s[i].x, s[i].y) }
                drawPath(p, ink, style = Stroke(width = 3.dp.toPx(), cap = StrokeCap.Round, join = StrokeJoin.Round))
            }
        }
    }
}
