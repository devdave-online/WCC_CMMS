package com.example.wcc_companion_app.ui.components

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.TextUnit
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import kotlin.math.ceil
import kotlin.math.max

/** How long a press must be held to trigger a hold action (Profile → About, main menu → module knob). */
const val HOLD_TO_TRIGGER_MS = 3_000

/** Whole seconds still to hold, as the ring's digit shows them (3, 2, 1). [progress] runs 1 → 0. */
fun holdSecondsLeft(progress: Float, totalMs: Int = HOLD_TO_TRIGGER_MS): Int =
    max(1, ceil(progress * totalMs / 1000.0).toInt())

/**
 * The draining hold ring first drawn for Profile's "//~ about": a faint full track, the
 * remaining time as an arc from 12 o'clock, and the seconds left in the middle.
 * [progress] runs from 1 (just pressed) to 0 (triggered). It is a function, read only while drawing
 * the arc (CA-28): passing the animated value recomposed the caller every frame of the 3 s hold.
 */
@Composable
fun HoldCountdownRing(
    progress: () -> Float,
    color: Color,
    modifier: Modifier = Modifier,
    size: Dp = 56.dp,
    stroke: Dp = 3.5.dp,
    digitSize: TextUnit = 20.sp,
    totalMs: Int = HOLD_TO_TRIGGER_MS,
    showDigit: Boolean = true,
    /** Draw the arc counter-clockwise from 12 o'clock (the favourite counter that fills back). */
    reverse: Boolean = false,
) {
    Box(contentAlignment = Alignment.Center, modifier = modifier.size(size)) {
        Canvas(modifier = Modifier.size(size)) {
            val strokePx = stroke.toPx()
            val diam = this.size.minDimension - strokePx
            val topLeft = Offset((this.size.width - diam) / 2f, (this.size.height - diam) / 2f)
            val arcSize = Size(diam, diam)
            drawArc(
                color = color.copy(alpha = 0.18f),
                startAngle = -90f,
                sweepAngle = 360f,
                useCenter = false,
                topLeft = topLeft,
                size = arcSize,
                style = Stroke(width = strokePx, cap = StrokeCap.Round)
            )
            drawArc(
                color = color,
                startAngle = -90f,
                sweepAngle = (if (reverse) -360f else 360f) * progress().coerceIn(0f, 1f),
                useCenter = false,
                topLeft = topLeft,
                size = arcSize,
                style = Stroke(width = strokePx, cap = StrokeCap.Round)
            )
        }
        if (showDigit) {
            // recomposes when the whole second changes (3, 2, 1), not every frame
            val currentProgress by rememberUpdatedState(progress)
            val secondsLeft by remember(totalMs) { derivedStateOf { holdSecondsLeft(currentProgress(), totalMs) } }
            Text(
                text = "$secondsLeft",
                fontSize = digitSize,
                fontWeight = FontWeight.Black,
                color = color
            )
        }
    }
}
