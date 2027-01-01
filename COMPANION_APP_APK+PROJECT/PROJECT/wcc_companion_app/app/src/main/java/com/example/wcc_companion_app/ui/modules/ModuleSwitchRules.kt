package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.ui.theme.WccModule
import kotlin.math.abs
import kotlin.math.ceil
import kotlin.math.max
import kotlin.math.roundToInt

/**
 * The module switcher's rules (DR-01 v2), free of Compose so they are unit-tested.
 * Built 1-1 from the approved prototype (Desktop\COMPAPP_MENU_PROP.html, companion board CA-18/CA-20).
 */
internal object ModuleSwitchRules {

    /** Launcher order — ties and the no-favourites ring follow it (PPR, CMMS, PPCL, PCM). */
    val ORDER: List<WccModule> = WccModule.entries

    /**
     * The two favourites: the modules with the most all-time time spent (per user on this
     * phone). None until TWO modules have time — one module alone is a habit, not a pair.
     */
    fun favourites(timeMs: Map<WccModule, Long>): List<WccModule> {
        val used = ORDER.filter { (timeMs[it] ?: 0L) > 0L }
            .sortedWith(compareByDescending<WccModule> { timeMs[it] ?: 0L }.thenBy { ORDER.indexOf(it) })
        return if (used.size >= 2) used.take(2) else emptyList()
    }

    data class FastTarget(val module: WccModule, val why: Why) {
        enum class Why { OTHER_FAVOURITE, TOP_FAVOURITE, PREVIOUS_MODULE }
    }

    /**
     * Where a fast switch goes (grill Q13–Q15, Q32): in one favourite → the other; in neither →
     * the top favourite; no favourites → the previous module; nothing → null.
     */
    fun fastTarget(current: WccModule, favourites: List<WccModule>, previous: WccModule?): FastTarget? {
        if (favourites.size == 2) {
            return if (current in favourites) {
                FastTarget(favourites.first { it != current }, FastTarget.Why.OTHER_FAVOURITE)
            } else {
                FastTarget(favourites[0], FastTarget.Why.TOP_FAVOURITE)
            }
        }
        if (previous != null && previous != current) return FastTarget(previous, FastTarget.Why.PREVIOUS_MODULE)
        return null
    }

    /**
     * The switcher's ring as it opens: index 0 sits on the beam (the current module), index 1 is
     * the next one down, index 3 the one above. The favourites sit right beside the beam (grill
     * Q13 "favourites beside the beam"): in a favourite → the other one below and the next most
     * used above; in neither → the top favourite below and the second above. Without favourites
     * the launcher order, starting at the current module.
     */
    fun ringOrder(current: WccModule, favourites: List<WccModule>, timeMs: Map<WccModule, Long>): List<WccModule> {
        val byUse = compareByDescending<WccModule> { timeMs[it] ?: 0L }.thenBy { ORDER.indexOf(it) }
        val others = ORDER.filter { it != current }
        if (favourites.size == 2) {
            return if (current in favourites) {
                val other = favourites.first { it != current }
                val rest = others.filter { it != other }.sortedWith(byUse)
                listOf(current, other, rest[1], rest[0])
            } else {
                val rest = others.filter { it !in favourites }
                listOf(current, favourites[0], rest[0], favourites[1])
            }
        }
        val i = ORDER.indexOf(current)
        return List(ORDER.size) { k -> ORDER[(i + k) % ORDER.size] }
    }

    fun mod(n: Int, m: Int): Int = ((n % m) + m) % m

    /** The module on the beam for a (possibly endless, negative) ring position. */
    fun beamModule(ring: List<WccModule>, pos: Float): WccModule = ring[mod(pos.roundToInt(), ring.size)]

    /** The first counter's digit: 3, 2, 1 while [progress] drains from 1 to 0. */
    fun holdDigit(progress: Float, totalMs: Int): Int = max(1, ceil(progress * totalMs / 1000.0).toInt())

    /** The second (favourite) counter's digit while [k] runs 0 → 1: "1.5", "1.0", "0.5". */
    fun fastDigit(k: Float): String {
        val n = ceil((1f - k.coerceIn(0f, 1f)) * 3f).toInt().coerceAtLeast(1)
        return "%.1f".format(java.util.Locale.ROOT, n / 2.0)
    }

    /** Disc rules shared with the main menu: size 1.5 → 0.8 and a fade, by distance from the beam. */
    fun discScale(distance: Float): Float = (1.5f - distance * 0.5f).coerceIn(0.8f, 1.5f)
    fun discAlpha(distance: Float): Float = (1f - distance * 0.5f).coerceIn(0f, 1f)

    /** True when the beam moved across the ring's seam: the TikTok-style dots reset to the first. */
    fun wrapped(prevBeam: Int, newBeam: Int, size: Int): Boolean {
        val a = mod(prevBeam, size)
        val b = mod(newBeam, size)
        return (newBeam > prevBeam && a == size - 1 && b == 0) || (newBeam < prevBeam && a == 0 && b == size - 1)
    }

    /** The ring position to settle on when the dot [dotIndex] is scrubbed: the nearest copy. */
    fun scrubTarget(pos: Float, dotIndex: Int, size: Int): Int {
        val cur = pos.roundToInt()
        var t = cur - mod(cur, size) + dotIndex
        if (t - pos > size / 2f) t -= size
        if (pos - t > size / 2f) t += size
        return t
    }

    enum class Swipe { NONE, ENTER, CLOSE }

    /** A sideways swipe on the list: away from the circle enters, into it closes. */
    fun sideSwipe(dx: Float, bulbOnLeft: Boolean, commitPx: Float): Swipe {
        val away = if (bulbOnLeft) dx else -dx
        return when {
            away > commitPx -> Swipe.ENTER
            away < -commitPx -> Swipe.CLOSE
            else -> Swipe.NONE
        }
    }

    /**
     * First sign-in: the switcher opens for the person to pick (grill Q39), but never behind the Open Beta notice -
     * its idle close would run out while they read, and closing counts as picked.
     */
    fun opensFirstPick(hasChosen: Boolean, noticeOpen: Boolean): Boolean = !hasChosen && !noticeOpen

    /** The switcher closes itself when left alone, except the first-run pick: that one waits until the person chooses. */
    fun closesWhenIdle(reason: String): Boolean = reason != "first"

    /** True when a drag is mostly vertical. */
    fun isVertical(dx: Float, dy: Float): Boolean = abs(dy) >= abs(dx)
}
