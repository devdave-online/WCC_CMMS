package com.example.wcc_companion_app.ui.modules

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.toArgb
import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.remote.models.GamifiedTierDto
import com.example.wcc_companion_app.data.remote.models.PprBreakDto
import com.example.wcc_companion_app.data.remote.models.PprDashboardDto
import com.example.wcc_companion_app.data.remote.models.PprDashboardSummaryDto
import com.example.wcc_companion_app.data.remote.models.PprShiftDto
import com.example.wcc_companion_app.ui.components.ModuleAccess
import com.example.wcc_companion_app.ui.components.WccSounds
import com.example.wcc_companion_app.ui.components.holdSecondsLeft
import com.example.wcc_companion_app.ui.theme.KnobSlot
import com.example.wcc_companion_app.ui.theme.WccModule
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import java.time.LocalDateTime
import kotlin.math.max
import kotlin.math.min
import kotlin.math.pow

class ModuleSwitcherTest {

    init { EnglishModuleText.install() }   // CA-17: module texts in English

    // ── WccModule: the web launcher's dial and colours ──

    @Test fun dialPositionsMatchTheWebLauncher() {
        // index.php:638-657 — PPR top, CMMS right, PPCL bottom, PCM left.
        assertEquals(WccModule.PPR, WccModule.at(KnobSlot.TOP))
        assertEquals(WccModule.CMMS, WccModule.at(KnobSlot.RIGHT))
        assertEquals(WccModule.PPCL, WccModule.at(KnobSlot.BOTTOM))
        assertEquals(WccModule.PCM, WccModule.at(KnobSlot.LEFT))
        assertEquals(4, WccModule.entries.map { it.slot }.toSet().size)
    }

    @Test fun webHuesKept() {
        // index.php MODULES: ppr 170, pcm 0. PPCL is 275 by David's note (CA-15), not the web's 155.
        // CMMS is the app's old sky blue (#0EA5E9, hue 199) by David's grill answer Q22, not the launcher's 225.
        assertEquals(170, WccModule.PPR.hue)
        assertEquals(199, WccModule.CMMS.hue)
        assertEquals(Color(0xFF0EA5E9), WccModule.CMMS.accentDark)
        assertEquals(0, WccModule.PCM.hue)
        assertEquals(275, WccModule.PPCL.hue)
        assertEquals(Color(0xFF42F0D3), WccModule.PPR.accentDark) // the web's exact hsl(170 85% 60%)
    }

    @Test fun codesRoundTripAndFallBack() {
        WccModule.entries.forEach { assertEquals(it, WccModule.fromCode(it.code)) }
        assertEquals(WccModule.PCM, WccModule.fromCode("dtms"))   // index.php:930
        assertEquals(WccModule.PPR, WccModule.fromCode(" PPR "))
        assertEquals(WccModule.CMMS, WccModule.fromCode(null))
        assertEquals(WccModule.CMMS, WccModule.fromCode("nonsense"))
    }

    private fun lum(c: Color): Double {
        val argb = c.toArgb()
        fun ch(v: Int): Double { val s = v / 255.0; return if (s <= 0.03928) s / 12.92 else ((s + 0.055) / 1.055).pow(2.4) }
        return 0.2126 * ch(argb shr 16 and 0xFF) + 0.7152 * ch(argb shr 8 and 0xFF) + 0.0722 * ch(argb and 0xFF)
    }

    private fun contrast(a: Color, b: Color): Double {
        val x = lum(a); val y = lum(b)
        return (max(x, y) + 0.05) / (min(x, y) + 0.05)
    }

    @Test fun accentsReadOnTheHarshestSurfaces() {
        val elevatedDark = Color(0xFF1C2740)   // GlassElevatedDark
        val backgroundLight = Color(0xFFF1F5F9) // WccBackgroundLight
        WccModule.entries.forEach { m ->
            assertTrue("${m.code} dark ${contrast(m.accentDark, elevatedDark)}", contrast(m.accentDark, elevatedDark) >= 4.5)
            assertTrue("${m.code} light ${contrast(m.accentLight, backgroundLight)}", contrast(m.accentLight, backgroundLight) >= 4.5)
            assertTrue("${m.code} on-accent dark", contrast(m.onAccentDark, m.accentDark) >= 4.5)
            assertTrue("${m.code} on-accent light", contrast(m.onAccentLight, m.accentLight) >= 4.5)
        }
    }

    // ── Switcher rules (DR-01 v2, the approved prototype) ──

    private val R = ModuleSwitchRules
    private fun t(vararg p: Pair<WccModule, Long>) = WccModule.entries.associateWith { 0L } + p.toMap()

    @Test fun favouritesNeedTwoModulesWithTime() {
        assertEquals(emptyList<WccModule>(), R.favourites(t()))
        assertEquals(emptyList<WccModule>(), R.favourites(t(WccModule.CMMS to 600_000L)))   // one module is a habit, not a pair
        assertEquals(listOf(WccModule.CMMS, WccModule.PPR), R.favourites(t(WccModule.CMMS to 18_000_000L, WccModule.PPR to 7_200_000L, WccModule.PCM to 60_000L)))
    }

    @Test fun favouriteTiesFollowLauncherOrder() =
        assertEquals(listOf(WccModule.PPR, WccModule.CMMS), R.favourites(t(WccModule.CMMS to 5L, WccModule.PPR to 5L)))

    @Test fun firstPickWaitsForTheOpenBetaNotice() {
        assertTrue("first sign-in, notice accepted", ModuleSwitchRules.opensFirstPick(hasChosen = false, noticeOpen = false))
        assertFalse("behind the notice its idle close would run out", ModuleSwitchRules.opensFirstPick(hasChosen = false, noticeOpen = true))
        assertFalse("already picked on this phone", ModuleSwitchRules.opensFirstPick(hasChosen = true, noticeOpen = false))
    }

    @Test fun firstPickStaysOpenUntilChosen() {
        assertFalse("the first-run pick waits for the person", ModuleSwitchRules.closesWhenIdle("first"))
        assertTrue("the hold's switcher still closes when left alone", ModuleSwitchRules.closesWhenIdle("hold"))
    }

    @Test fun fastTargetRules() {
        val fav = listOf(WccModule.CMMS, WccModule.PPR)
        assertEquals(WccModule.PPR, R.fastTarget(WccModule.CMMS, fav, null)!!.module)                 // the other favourite
        assertEquals(WccModule.CMMS, R.fastTarget(WccModule.PPR, fav, null)!!.module)
        val top = R.fastTarget(WccModule.PCM, fav, WccModule.PPCL)!!
        assertEquals(WccModule.CMMS, top.module)                                                       // in neither → top favourite
        assertEquals(ModuleSwitchRules.FastTarget.Why.TOP_FAVOURITE, top.why)
        assertEquals(WccModule.PPCL, R.fastTarget(WccModule.CMMS, emptyList(), WccModule.PPCL)!!.module) // no favourites → previous
        assertNull(R.fastTarget(WccModule.CMMS, emptyList(), null))
        assertNull(R.fastTarget(WccModule.CMMS, emptyList(), WccModule.CMMS))                          // previous = current → nothing
    }

    @Test fun ringPutsFavouritesBesideTheBeam() {
        val time = t(WccModule.CMMS to 300L, WccModule.PPR to 120L, WccModule.PCM to 10L)
        val fav = R.favourites(time)
        // in a favourite: the other favourite next (below), the next most used above
        assertEquals(listOf(WccModule.CMMS, WccModule.PPR, WccModule.PPCL, WccModule.PCM), R.ringOrder(WccModule.CMMS, fav, time))
        // in neither: top favourite below, second above
        assertEquals(listOf(WccModule.PCM, WccModule.CMMS, WccModule.PPCL, WccModule.PPR), R.ringOrder(WccModule.PCM, fav, time))
        // no favourites: launcher order from the current module
        assertEquals(listOf(WccModule.PPCL, WccModule.PCM, WccModule.PPR, WccModule.CMMS), R.ringOrder(WccModule.PPCL, emptyList(), t()))
    }

    @Test fun endlessRing() {
        val ring = listOf(WccModule.CMMS, WccModule.PPCL, WccModule.PCM, WccModule.PPR)
        assertEquals(WccModule.CMMS, R.beamModule(ring, 0f))
        assertEquals(WccModule.PPR, R.beamModule(ring, -1f))
        assertEquals(WccModule.CMMS, R.beamModule(ring, 4.2f))
        assertEquals(WccModule.PCM, R.beamModule(ring, -6f))
    }

    @Test fun dotsResetOnTheSeam() {
        assertTrue(R.wrapped(3, 4, 4))      // last → first going forward
        assertTrue(R.wrapped(0, -1, 4))     // first → last going back
        assertFalse(R.wrapped(1, 2, 4))
        assertTrue(R.wrapped(7, 8, 4))
    }

    @Test fun scrubPicksTheNearestCopy() {
        assertEquals(2, R.scrubTarget(0f, 2, 4))
        assertEquals(-1, R.scrubTarget(0f, 3, 4))     // dot 4 is one step back, not three ahead
        assertEquals(6, R.scrubTarget(5f, 2, 4))
    }

    @Test fun sideSwipes() {
        assertEquals(ModuleSwitchRules.Swipe.ENTER, R.sideSwipe(80f, bulbOnLeft = true, commitPx = 56f))
        assertEquals(ModuleSwitchRules.Swipe.CLOSE, R.sideSwipe(-80f, bulbOnLeft = true, commitPx = 56f))
        assertEquals(ModuleSwitchRules.Swipe.ENTER, R.sideSwipe(-80f, bulbOnLeft = false, commitPx = 56f))   // mirrored
        assertEquals(ModuleSwitchRules.Swipe.NONE, R.sideSwipe(30f, bulbOnLeft = true, commitPx = 56f))
    }

    @Test fun countersTick() {
        assertEquals(3, R.holdDigit(1f, 3000)); assertEquals(2, R.holdDigit(0.6f, 3000)); assertEquals(1, R.holdDigit(0.01f, 3000))
        assertEquals("1.5", R.fastDigit(0f)); assertEquals("1.5", R.fastDigit(0.3f))
        assertEquals("1.0", R.fastDigit(0.4f)); assertEquals("0.5", R.fastDigit(0.8f)); assertEquals("0.5", R.fastDigit(1f))
    }

    @Test fun discRulesMatchTheMainMenu() {
        assertEquals(1.5f, R.discScale(0f), 1e-4f); assertEquals(1.0f, R.discScale(1f), 1e-4f); assertEquals(0.8f, R.discScale(3f), 1e-4f)
        assertEquals(1f, R.discAlpha(0f), 1e-4f); assertEquals(0f, R.discAlpha(2f), 1e-4f)     // the far copy is gone
    }

    @Test fun everySoundIsAudible() {
        WccModule.entries.forEach { m -> WccSounds.Kind.entries.forEach { k ->
            assertTrue("${m.code} $k", WccSounds.rmsFor(m, k) > 1e-4)
        } }
    }

    @Test fun accessDecision() {
        assertEquals(ModuleAccess.ALLOWED, moduleAccessFrom(200, listOf("ppr.view", "ppr.execute"), "ppr.view"))
        assertEquals(ModuleAccess.DENIED, moduleAccessFrom(200, listOf("ppr.reports"), "ppr.view"))
        assertEquals(ModuleAccess.DENIED, moduleAccessFrom(200, null, "ppr.view"))
        assertEquals(ModuleAccess.UNREACHABLE, moduleAccessFrom(401, null, "ppr.view")) // sign-in not accepted ≠ no access
        assertEquals(ModuleAccess.UNREACHABLE, moduleAccessFrom(403, null, "ppr.view")) // may be the session gate
        assertEquals(ModuleAccess.UNREACHABLE, moduleAccessFrom(null, null, "ppr.view"))
    }

    @Test fun holdDigitCountsThreeTwoOne() {
        assertEquals(3, holdSecondsLeft(1f))
        assertEquals(3, holdSecondsLeft(0.67f))
        assertEquals(2, holdSecondsLeft(0.66f))
        assertEquals(1, holdSecondsLeft(0.01f))
        assertEquals(1, holdSecondsLeft(0f))
    }

    // ── PPR shift clock: ppr_analytics_current_shift() ──

    private val shifts = listOf(
        // The dev server's three shifts (GET /api/ppr/shifts.php), listed out of order on purpose.
        PprShiftDto(id = "shift_night", name = "Night", code = "NIGHT", startTime = "22:00:00", endTime = "06:00:00", crossesMidnight = true, active = true),
        PprShiftDto(id = "shift_pm", name = "PM", code = "PM", startTime = "14:00:00", endTime = "22:00:00", crossesMidnight = false, active = true),
        PprShiftDto(id = "shift_am", name = "AM", code = "AM", startTime = "06:00:00", endTime = "14:00:00", crossesMidnight = false, active = true,
            breaks = listOf(PprBreakDto(name = "Pauza mica 1", startTime = "08:00:00", endTime = "08:05:00"))),
    )

    private fun at(s: String) = LocalDateTime.parse(s)

    @Test fun dayShift() {
        val c = PprShiftClock.current(shifts, at("2026-10-17T19:15"))!!
        assertEquals("shift_pm", c.shift.id)
        assertEquals(LocalDate.parse("2026-10-17"), c.businessDate)
        assertTrue(c.running)
        assertEquals(at("2026-10-17T22:00"), c.endsAt)
        assertEquals("2h 45m", PprShiftClock.leftLabel(at("2026-10-17T19:15"), c.endsAt!!))
    }

    @Test fun boundaryBelongsToTheNextShift() =
        assertEquals("shift_pm", PprShiftClock.current(shifts, at("2026-10-17T14:00"))!!.shift.id)

    @Test fun nightBeforeMidnightIsToday() {
        val c = PprShiftClock.current(shifts, at("2026-10-17T23:30"))!!
        assertEquals("shift_night", c.shift.id)
        assertEquals(LocalDate.parse("2026-10-17"), c.businessDate)
        assertEquals(at("2026-10-18T06:00"), c.endsAt)
    }

    @Test fun nightAfterMidnightIsTheDayItStarted() {
        val c = PprShiftClock.current(shifts, at("2026-10-18T02:10"))!!
        assertEquals("shift_night", c.shift.id)
        assertEquals(LocalDate.parse("2026-10-17"), c.businessDate)
        assertEquals(at("2026-10-18T06:00"), c.endsAt)
    }

    @Test fun endBeforeStartCountsAsCrossingEvenUnflagged() {
        val unflagged = listOf(PprShiftDto(id = "n", startTime = "22:00:00", endTime = "06:00:00", crossesMidnight = false, active = true))
        assertEquals(LocalDate.parse("2026-10-17"), PprShiftClock.current(unflagged, at("2026-10-18T01:00"))!!.businessDate)
    }

    @Test fun nothingRunningFallsBackToTheFirstShiftNotRunning() {
        val dayOnly = shifts.filter { it.id != "shift_night" }
        val c = PprShiftClock.current(dayOnly, at("2026-10-17T23:00"))!!
        assertEquals("shift_am", c.shift.id)   // first in clock order
        assertFalse(c.running)
        assertNull(c.endsAt)
    }

    @Test fun inactiveShiftsAreIgnored() {
        val pmOff = shifts.map { if (it.id == "shift_pm") it.copy(active = false) else it }
        assertFalse(PprShiftClock.current(pmOff, at("2026-10-17T19:15"))!!.running)
    }

    @Test fun noShiftsNoCurrent() = assertNull(PprShiftClock.current(emptyList(), at("2026-10-17T12:00")))

    // ── Rail items ──

    @Test fun runningShiftLeadsTheRail() {
        val items = ModuleRailItems.pprShifts(shifts, at("2026-10-17T19:15"))
        assertEquals(3, items.size)
        val first = items.first() as ModuleRailItem.Entry
        assertEquals("ppr-shift-shift_pm", first.key)
        assertTrue(first.highlight)
        assertEquals("NOW · 2h 45m left", first.badge)
        // The rest keep clock order: AM, then Night.
        assertEquals(listOf("ppr-shift-shift_am", "ppr-shift-shift_night"), items.drop(1).map { it.key })
        assertEquals(listOf("08:00–08:05  Pauza mica 1"), (items[1] as ModuleRailItem.Entry).lines)
    }

    @Test fun emptyBoardSaysSoInsteadOfShowingNothing() {
        val d = PprDashboardDto(status = "success", businessDate = "2026-10-17", shiftId = "shift_pm",
            logs = emptyList(), summary = PprDashboardSummaryDto(openCount = 0, behindHours = 0.0, totalQty = 0.0, avgUph = null))
        val items = ModuleRailItems.pprBoard(d, "PM", running = true)
        assertEquals(2, items.size)
        val head = items[0] as ModuleRailItem.Stats
        assertEquals(listOf("0", "0", "0", "—"), head.stats.map { it.second })
        assertTrue(items[1] is ModuleRailItem.Notice)
    }

    /** CA-37 (web OP-61, David 22 Oct "match the scope"): an empty board says whose blocks it looked at. */
    @Test fun anEmptyBoardSaysWhoseBlocksItLookedAt() {
        val d = PprDashboardDto(status = "success", businessDate = "2026-10-17", shiftId = "shift_pm", logs = emptyList(), summary = null)
        val all = ModuleRailItems.pprBoard(d, "PM", running = true)[1] as ModuleRailItem.Notice
        assertEquals("No open work blocks for this date and shift.", all.message)            // the web's ppr.dashboard.empty
        val mine = ModuleRailItems.pprBoard(d, "PM", running = true, scopedToMyProjects = true)[1] as ModuleRailItem.Notice
        assertEquals("No open work blocks in your projects.", mine.message)
    }

    @Test fun ladderInTierOrder() {
        val a = AchievementsDataDto(ladder = listOf(
            GamifiedTierDto(min = 200, tier = "Master", icon = "M", blurb = "Deep"),
            GamifiedTierDto(min = 0, tier = "Novice", icon = "N", blurb = "Start"),
            GamifiedTierDto(min = 20, tier = "Competent", icon = "C", blurb = ""),
        ))
        val items = ModuleRailItems.pcmLadder(a).map { it as ModuleRailItem.Entry }
        assertEquals(listOf("Novice", "Competent", "Master"), items.map { it.title })
        assertEquals(emptyList<String>(), items[1].lines)
    }

    @Test fun numbers() {
        assertEquals("—", ModuleRailItems.num(null))
        assertEquals("12", ModuleRailItems.num(12.0))
        assertEquals("12.5", ModuleRailItems.num(12.5))
        assertEquals("87%", ModuleRailItems.pct(0.87))
        assertEquals("87%", ModuleRailItems.pct(87.0))
    }
}
