package com.example.wcc_companion_app.data.repository

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Matrix
import android.media.ExifInterface
import java.io.File
import kotlin.math.roundToInt

/**
 * CA-68 (10 Dec): evidence photos at a size the plant network and the server take. A camera JPEG (12-50 MP, often
 * 3-12 MB) becomes at most [MAX_SIDE] px on its long side at JPEG [QUALITY], turned upright by its EXIF orientation;
 * PPCL refuses files over 8 MB and ticket evidence over 12 MB. Decoded at a reduced sample size first, so a 50 MP
 * photo never needs more than a few MB of memory on a 4 GB phone.
 */
internal object EvidencePhotoShrink {
    const val MAX_SIDE = 2560
    const val QUALITY = 85
    /** A photo already this small (and no larger than MAX_SIDE) is left as it is. */
    const val SMALL_BYTES = 1_500_000L

    /** The power-of-two sample size that keeps the decoded long side at most 1.5 x [MAX_SIDE]. */
    fun sampleFor(longSide: Int): Int {
        var sample = 1
        while (longSide / sample > MAX_SIDE * 3 / 2) sample *= 2
        return sample
    }

    /** The size [w] x [h] scaled so its long side is at most [MAX_SIDE] (never enlarged). */
    fun target(w: Int, h: Int): Pair<Int, Int> {
        val long = maxOf(w, h)
        if (long <= MAX_SIDE) return w to h
        val k = MAX_SIDE.toFloat() / long
        return (w * k).roundToInt().coerceAtLeast(1) to (h * k).roundToInt().coerceAtLeast(1)
    }

    fun degrees(exifOrientation: Int): Float = when (exifOrientation) {
        ExifInterface.ORIENTATION_ROTATE_90 -> 90f
        ExifInterface.ORIENTATION_ROTATE_180 -> 180f
        ExifInterface.ORIENTATION_ROTATE_270 -> 270f
        else -> 0f
    }

    /** Rewrites [file] smaller in place; false = left as it was (already small, or not readable as an image). */
    fun shrink(file: File): Boolean {
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(file.path, bounds)
        val w = bounds.outWidth
        val h = bounds.outHeight
        if (w <= 0 || h <= 0) return false
        if (maxOf(w, h) <= MAX_SIDE && file.length() <= SMALL_BYTES) return false
        val rotation = runCatching {
            degrees(ExifInterface(file.path).getAttributeInt(ExifInterface.TAG_ORIENTATION, ExifInterface.ORIENTATION_NORMAL))
        }.getOrDefault(0f)
        val decoded = BitmapFactory.decodeFile(file.path, BitmapFactory.Options().apply { inSampleSize = sampleFor(maxOf(w, h)) })
            ?: return false
        val (tw, th) = target(decoded.width, decoded.height)
        val scaled = if (tw != decoded.width || th != decoded.height) Bitmap.createScaledBitmap(decoded, tw, th, true) else decoded
        val upright = if (rotation != 0f) {
            Bitmap.createBitmap(scaled, 0, 0, scaled.width, scaled.height, Matrix().apply { postRotate(rotation) }, true)
        } else scaled
        val tmp = File(file.path + ".shrink")
        val ok = tmp.outputStream().use { upright.compress(Bitmap.CompressFormat.JPEG, QUALITY, it) }
        if (upright !== scaled) upright.recycle()
        if (scaled !== decoded) scaled.recycle()
        decoded.recycle()
        if (!ok || tmp.length() <= 0L) { tmp.delete(); return false }
        // a smaller file only: a re-encode that grew it keeps the original
        if (tmp.length() >= file.length() && maxOf(w, h) <= MAX_SIDE) { tmp.delete(); return false }
        // one rename replaces the original (never deleted first: a failed rename keeps the photo as it was)
        if (!tmp.renameTo(file)) { tmp.delete(); return false }
        return true
    }
}
