package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.data.remote.models.AchievementsResponseDto
import com.example.wcc_companion_app.data.remote.models.PpclBreakdownDto
import com.example.wcc_companion_app.data.remote.models.PpclOosDto
import com.example.wcc_companion_app.data.remote.models.PpclRecordsDto
import com.example.wcc_companion_app.data.remote.models.PprDayStatusDto
import com.example.wcc_companion_app.data.remote.models.PprHandoffDto
import com.example.wcc_companion_app.data.remote.models.PprScheduleDto
import com.google.gson.Gson
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * CA-21 / CA-22 / PCM against the server's REAL answers: X-07 test data on the dev server, fetched 2026-10-21
 * as technician001 (src/test/resources/x07, GET only). Hand-written fixtures copy what I believed the serializer
 * builds; these are what it built - they caught the pareto name, the issue rows and a doubled certificate key.
 */
class X07RealAnswersTest {

    init { EnglishModuleText.install() }

    private val gson = Gson()
    private fun <T> load(name: String, type: Class<T>): T =
        gson.fromJson(javaClass.classLoader!!.getResource("x07/$name.json")!!.readText(Charsets.UTF_8), type)
    private fun entries(items: List<ModuleRailItem>) = items.filterIsInstance<ModuleRailItem.Entry>()

    @Test fun workBlocksFromTheRealHandoff() {
        val rows = entries(ModuleRailItems.pprBlocks(load("ppr_handoff_19_am", PprHandoffDto::class.java), myUserId = "202"))
        assertEquals(listOf("X07 Line 1", "X07 Line 2"), rows.map { it.title })
        assertEquals(listOf("CLOSED", "CLOSED"), rows.map { it.status })
        assertEquals("X07 Bracket · X07 Test project", rows[0].subtitle)
        assertTrue(rows[0].lines.toString(), rows[0].lines.containsAll(listOf(
            "06:00 – 14:00", "Good 342 · scrap 1 · rework 0", "UPH 47.2", "You opened it", "Closed by supervisor001")))
    }

    @Test fun handoverDowntimeAndIssuesFromTheRealHandoff() {
        val items = entries(ModuleRailItems.pprHandover(load("ppr_handoff_19_am", PprHandoffDto::class.java), running = false))
        val dt = items.single { it.status == "DOWNTIME" }
        assertEquals("Equipment / breakdown", dt.title)               // the reason's name, not its code
        assertEquals("EQP", dt.subtitle)
        assertEquals(listOf("30 min", "2×"), dt.lines)
        val issue = items.first { it.status == "ISSUE" }
        assertEquals("X07 Line 1", issue.title)
        assertEquals("06:00 – 07:00", issue.subtitle)
        assertTrue(issue.lines.toString(), issue.lines.contains("UPH 45"))
    }

    @Test fun linesOnThisShiftFromTheRealDayStatus() {
        val rows = entries(ModuleRailItems.pprLines(load("ppr_daystatus", PprDayStatusDto::class.java), "shift_am", "AM"))
        assertEquals(listOf("X07 Line 1", "X07 Line 2"), rows.map { it.title }.filter { it.startsWith("X07") })
        val l1 = rows.first { it.title == "X07 Line 1" }
        assertEquals("UPCOMING", l1.status)
        assertEquals("the badge is the app's word, not the server's code", "PLANNED", l1.badge)
        assertTrue(l1.lines.toString(), l1.lines.containsAll(listOf("Planned, nothing closed yet", "Plan 400 · closed 0")))
    }

    @Test fun planFromTheRealSchedule() {
        val rows = entries(ModuleRailItems.pprPlan(load("ppr_schedule_shift_am", PprScheduleDto::class.java), myLineId = null))
        val bracket = rows.first { it.title == "X07 Bracket" }
        assertEquals("X07 Line 1 · X07L1", bracket.subtitle)
        assertTrue(bracket.lines.toString(), bracket.lines.contains("Plan 400"))
        assertTrue(bracket.lines.toString(), bracket.lines.any { it.startsWith("Per hour: 50 · 50") })
    }

    @Test fun recordsQualityAndCountsFromTheRealPpcl() {
        val recs = entries(ModuleRailItems.ppclRecords(load("ppcl_records", PpclRecordsDto::class.java), since = "2026-10-14"))
        assertEquals(listOf("FAIL", "PASS", "PASS"), recs.map { it.status })
        assertEquals("X07 Torque check", recs[0].title)
        assertEquals("PPCL-09031 · X07 Line A", recs[0].subtitle)
        assertTrue(recs[0].lines.toString(), recs[0].lines.containsAll(listOf("X07 Product", "Lot X07-LOT-3", "By Technician 001",
            "2026-10-21 21:41")))                                       // not the raw "2026-10-21T21:41:00+03:00"
        assertEquals(listOf("FAIL", "PASS", "PASS"), recs.map { it.badge })   // the app's words (English here)
        assertTrue(recs[0].highlight)

        val oos = entries(ModuleRailItems.ppclQuality(load("ppcl_oos", PpclOosDto::class.java), "2026-10-21")).single()
        assertEquals("FAIL", oos.status)
        assertTrue(oos.lines.toString(), oos.lines.containsAll(listOf("1 value out of limits", "Lot X07-LOT-3", "2026-10-21 21:41")))

        val byLine = entries(ModuleRailItems.ppclBreakdown(load("ppcl_byline", PpclBreakdownDto::class.java), byProcess = false, since = "2026-10-14"))
        val a = byLine.single { it.title == "X07 Line A" }
        assertEquals("2 records · 1 pass · 1 fail", a.lines.first())
        assertEquals("50%", a.badge)
        val byProc = entries(ModuleRailItems.ppclBreakdown(load("ppcl_byprocess", PpclBreakdownDto::class.java), byProcess = true, since = "2026-10-14"))
        assertEquals(setOf("X07 Torque check", "X07 Visual check"), byProc.map { it.title }.toSet())
    }

    @Test fun theRecordDetailReadsTheRealFailedRecord() {
        val rec = load("ppcl_records", PpclRecordsDto::class.java).records!!.first()      // PPCL-09031, torque 15 Nm
        val d = PpclRecordDetail.from(rec)
        assertEquals("FAIL", d.status)
        assertEquals("FAIL", d.statusLabel)
        val readings = d.sections.flatMap { it.readings }
        val torque = readings.single { it.label == "Torque" }
        assertEquals("15 Nm", torque.value)
        assertEquals("FAIL", torque.status)
        assertTrue(torque.outOfLimits.toString(), torque.outOfLimits!!.contains("approved by Engineer 001"))
        assertEquals("Yes", readings.single { it.label == "Leak free" }.value)     // the app's word for the server's "Yes"
    }

    @Test fun twoCertificatesWithTheSameNameStayTwoCards() {
        val data = load("pcm_achievements", AchievementsResponseDto::class.java).data!!
        val certs = entries(ModuleRailItems.pcmCerts(data, java.time.LocalDate.parse("2026-10-21")))
        assertEquals(2, certs.size)
        assertEquals("one key per card", 2, certs.map { it.key }.toSet().size)
        assertEquals(listOf("Expiring", "Expired"), certs.map { it.badge })       // in the app's language, not the server's English label
        assertEquals(listOf("EXPIRING", "EXPIRED"), certs.map { it.status })
        assertTrue(certs[0].lines.toString(), certs[0].lines.contains("Expires 2026-11-10"))
        assertTrue(certs[1].lines.toString(), certs[1].lines.contains("Expired 2026-10-11"))   // not "Expires" for a past date
    }
}
