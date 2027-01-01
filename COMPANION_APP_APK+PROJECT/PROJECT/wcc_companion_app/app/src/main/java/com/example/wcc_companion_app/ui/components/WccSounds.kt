package com.example.wcc_companion_app.ui.components

import android.content.Context
import android.media.AudioAttributes
import android.media.SoundPool
import com.example.wcc_companion_app.ui.theme.WccModule
import java.io.File
import java.io.FileOutputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.ConcurrentHashMap
import kotlin.math.PI
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.ln
import kotlin.math.max
import kotlin.math.sin
import kotlin.math.sqrt
import kotlin.random.Random

/**
 * Module sounds (DR-01 v2, grill Q19/Q24/Q38): a tick per step, a confirm on switching, the
 * hold-counter ticks — each module with its own character (CMMS metallic, PPR mechanical clack,
 * PPCL clean beep, PCM soft chime). On by default, switchable in Profile next to haptics.
 *
 * The sounds are the prototype's WebAudio recipes (Desktop\COMPAPP_MENU_PROP.html, `Sfx`)
 * synthesised once into tiny WAV files and played through SoundPool, which keeps latency low
 * and never runs out of AudioTracks. They follow the phone's media volume / silent mode.
 */
object WccSounds {
    enum class Kind { TICK, HOLD, CONFIRM, FAST, REJECT, OPEN }
    private enum class Timbre { METAL, CLACK, BEEP, CHIME }

    @Volatile private var enabled = true
    private var pool: SoundPool? = null
    private val ids = ConcurrentHashMap<String, Int>()
    private val loaded = ConcurrentHashMap.newKeySet<Int>()

    fun setEnabled(value: Boolean) { enabled = value }
    fun isEnabled(): Boolean = enabled

    private fun timbreOf(m: WccModule) = when (m) {
        WccModule.CMMS -> Timbre.METAL
        WccModule.PPR -> Timbre.CLACK
        WccModule.PPCL -> Timbre.BEEP
        WccModule.PCM -> Timbre.CHIME
    }

    /** Builds every sound into the cache dir and loads it. Call once, off the main thread is fine. */
    fun init(context: Context, soundOn: Boolean) {
        enabled = soundOn
        if (pool != null) return
        val sp = SoundPool.Builder()
            .setMaxStreams(4)
            .setAudioAttributes(
                AudioAttributes.Builder()
                    .setUsage(AudioAttributes.USAGE_ASSISTANCE_SONIFICATION)
                    .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                    .build()
            ).build()
        sp.setOnLoadCompleteListener { _, id, status -> if (status == 0) loaded += id }
        pool = sp
        val dir = File(context.cacheDir, "wcc_sfx").apply { mkdirs() }
        Thread {
            for (m in WccModule.entries) for (k in Kind.entries) {
                val key = "${m.code}_${k.name}"
                val f = File(dir, "$key.wav")
                if (!f.exists() || f.length() < 64) writeWav(f, synth(timbreOf(m), k))
                ids[key] = sp.load(f.absolutePath, 1)
            }
        }.apply { isDaemon = true }.start()
    }

    fun play(module: WccModule, kind: Kind) {
        if (!enabled) return
        val sp = pool ?: return
        val id = ids["${module.code}_${kind.name}"] ?: return
        if (id in loaded) sp.play(id, 1f, 1f, 1, 0, 1f)
    }

    // ── synthesis: a small port of the prototype's WebAudio graph ──

    private const val RATE = 22_050

    private class Mix(seconds: Double) {
        val buf = FloatArray((seconds * RATE).toInt() + 1)

        /** Oscillator with an exponential pitch glide and an exponential attack/decay envelope. */
        fun tone(type: Char, f0: Double, f1: Double, dur: Double, gain: Double, delay: Double = 0.0, attack: Double = 0.004) {
            val start = (delay * RATE).toInt()
            val n = (dur * RATE).toInt()
            var phase = 0.0
            for (i in 0 until n) {
                val t = i.toDouble() / RATE
                val f = f0 * exp(ln(max(20.0, f1) / f0) * (t / dur))
                phase += 2 * PI * f / RATE
                val env = if (t < attack) 0.0001 * exp(ln(gain / 0.0001) * (t / attack))
                          else gain * exp(ln(0.0001 / gain) * ((t - attack) / (dur - attack)))
                val v = when (type) {
                    's' -> sin(phase)
                    't' -> 2.0 / PI * kotlin.math.asin(sin(phase))
                    else -> if (sin(phase) >= 0) 1.0 else -1.0
                }
                val j = start + i
                if (j < buf.size) buf[j] += (v * env).toFloat()
            }
        }

        /** Fading white noise through an RBJ biquad, optionally sweeping its frequency. */
        fun noise(dur: Double, filter: Char, freq: Double, gain: Double, delay: Double = 0.0, f1: Double? = null) {
            val start = (delay * RATE).toInt()
            val n = (dur * RATE).toInt()
            var x1 = 0.0; var x2 = 0.0; var y1 = 0.0; var y2 = 0.0
            val rnd = Random(start * 31 + n)
            for (i in 0 until n) {
                val t = i.toDouble() / n
                val fc = if (f1 != null) freq * exp(ln(f1 / freq) * t) else freq
                val w = 2 * PI * fc.coerceAtMost(RATE / 2.2) / RATE
                val q = 0.707
                val alpha = sin(w) / (2 * q)
                val c = cos(w)
                val (b0, b1, b2) = when (filter) {
                    'l' -> Triple((1 - c) / 2, 1 - c, (1 - c) / 2)
                    'h' -> Triple((1 + c) / 2, -(1 + c), (1 + c) / 2)
                    else -> Triple(alpha, 0.0, -alpha)                    // band-pass
                }
                val a0 = 1 + alpha; val a1 = -2 * c; val a2 = 1 - alpha
                val x = (rnd.nextDouble() * 2 - 1) * (1 - t)
                val y = (b0 * x + b1 * x1 + b2 * x2 - a1 * y1 - a2 * y2) / a0
                x2 = x1; x1 = x; y2 = y1; y1 = y
                val j = start + i
                if (j < buf.size) buf[j] += (y * gain).toFloat()
            }
        }
    }

    private fun synth(timbre: Timbre, kind: Kind): FloatArray {
        val mx = Mix(0.6)
        when (kind) {
            Kind.OPEN -> { mx.noise(0.24, 'b', 420.0, 0.22, f1 = 2600.0); return mx.buf }
            Kind.REJECT -> { mx.tone('q', 180.0, 170.0, 0.08, 0.05); mx.tone('q', 180.0, 170.0, 0.08, 0.05, 0.11); return mx.buf }
            else -> Unit
        }
        val tick = kind == Kind.TICK || kind == Kind.HOLD
        val q = when (kind) { Kind.HOLD -> 0.75; Kind.FAST -> 1.12; else -> 1.0 }
        when (timbre) {
            Timbre.METAL -> if (tick) { mx.tone('t', 2200 * q, 1500 * q, 0.05, 0.07); mx.noise(0.02, 'h', 5000.0, 0.05) }
                            else { mx.tone('t', 880 * q, 880 * q, 0.09, 0.08); mx.tone('t', 1320 * q, 1320 * q, 0.16, 0.08, 0.08); mx.noise(0.03, 'h', 6000.0, 0.04, 0.08) }
            Timbre.CLACK -> if (tick) { mx.noise(0.035, 'l', 900 * q, 0.35); mx.tone('q', 130 * q, 90 * q, 0.03, 0.045) }
                            else { mx.noise(0.035, 'l', 900.0, 0.35); mx.noise(0.035, 'l', 1100.0, 0.35, 0.07); mx.tone('q', 196 * q, 196 * q, 0.14, 0.035, 0.12) }
            Timbre.BEEP -> if (tick) mx.tone('s', 1320 * q, 1320 * q, 0.045, 0.08)
                           else { mx.tone('s', 1046.5 * q, 1046.5 * q, 0.08, 0.08); mx.tone('s', 1568 * q, 1568 * q, 0.16, 0.08, 0.08) }
            Timbre.CHIME -> if (tick) { mx.tone('s', 988 * q, 988 * q, 0.18, 0.06, 0.0, 0.012); mx.tone('s', 1976 * q, 1976 * q, 0.12, 0.022, 0.0, 0.012) }
                            else listOf(659.3, 830.6, 987.8).forEachIndexed { i, f ->
                                mx.tone('s', f * q, f * q, 0.32, 0.06, i * 0.07, 0.012)
                                mx.tone('s', f * 2 * q, f * 2 * q, 0.2, 0.015, i * 0.07, 0.012)
                            }
        }
        return mx.buf
    }

    /** 16-bit mono PCM WAV, trimmed after the last audible sample. */
    private fun writeWav(f: File, pcm: FloatArray) {
        var last = pcm.size - 1
        while (last > 0 && kotlin.math.abs(pcm[last]) < 1e-4f) last--
        val n = (last + 1 + RATE / 100).coerceAtMost(pcm.size)
        val data = ByteBuffer.allocate(n * 2).order(ByteOrder.LITTLE_ENDIAN)
        for (i in 0 until n) data.putShort((pcm[i].coerceIn(-1f, 1f) * 32767 * 0.9f).toInt().toShort())
        val h = ByteBuffer.allocate(44).order(ByteOrder.LITTLE_ENDIAN)
        h.put("RIFF".toByteArray()); h.putInt(36 + n * 2); h.put("WAVE".toByteArray())
        h.put("fmt ".toByteArray()); h.putInt(16); h.putShort(1); h.putShort(1); h.putInt(RATE); h.putInt(RATE * 2); h.putShort(2); h.putShort(16)
        h.put("data".toByteArray()); h.putInt(n * 2)
        FileOutputStream(f).use { it.write(h.array()); it.write(data.array()) }
    }

    /** RMS of a kind's synthesis — used by the unit test to prove every sound is audible. */
    internal fun rmsFor(module: WccModule, kind: Kind): Double {
        val b = synth(timbreOf(module), kind)
        var s = 0.0
        for (v in b) s += v * v
        return sqrt(s / b.size)
    }
}
