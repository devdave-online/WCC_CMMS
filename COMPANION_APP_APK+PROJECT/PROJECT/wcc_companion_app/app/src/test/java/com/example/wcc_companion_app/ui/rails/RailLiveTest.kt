package com.example.wcc_companion_app.ui.rails

import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import com.example.wcc_companion_app.ui.modules.ModuleGlyph
import com.example.wcc_companion_app.ui.modules.ModuleRailItem
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import java.time.LocalDate

/** CA-27: the live line under each category title says what is waiting there. */
class RailLiveTest {
    init { EnglishModuleText.install() }   // CA-17: the live lines in English

    private val today = LocalDate.of(2026, 10, 21)

    @Test fun ticketsCountTheLiveOnesAndNameEscalations() {
        assertEquals("4 open · 1 escalated", RailLive.tickets(listOf("OPEN", "ESCALATED", "PENDING", "hold", "CLOSED")))
        assertEquals("2 open", RailLive.tickets(listOf("OPEN", null)))          // no status counts as open, as everywhere
        assertEquals("All clear", RailLive.tickets(listOf("CLOSED")))
        assertEquals("All clear", RailLive.tickets(emptyList()))
    }

    @Test fun workOrdersSplitOverdueFromScheduled() {
        val wos = listOf("Scheduled" to "2026-10-18", "In Progress" to "2026-10-21", "Scheduled" to "2026-10-22", "Completed" to "2026-10-01", "Missed" to "2026-10-25")
        // CA-55 / web X-13: Missed is closed, and an order in progress past its date is being worked on - not overdue
        // CA-109 (web OP-105): tomorrow's order is planned ahead, not today's work
        assertEquals("1 overdue · 1 scheduled · 1 later", RailLive.workOrders(wos, today))
        assertEquals("1 scheduled", RailLive.workOrders(listOf("Scheduled" to "2026-10-21"), today))
        assertEquals("None due today · 2 later", RailLive.workOrders(listOf("Scheduled" to "2026-10-22", "Scheduled" to "2026-12-20"), today))
        assertEquals("1 overdue · 1 later", RailLive.workOrders(listOf("Scheduled" to "2026-10-20", "Scheduled" to "2026-10-22"), today))
        assertEquals("1 scheduled", RailLive.workOrders(listOf("In Progress" to "2026-10-30"), today))   // started early: today's work
        assertEquals("1 overdue", RailLive.workOrders(listOf("Scheduled" to "2026-10-01"), today))
        assertEquals("No open work orders", RailLive.workOrders(listOf("Completed" to null), today))
        assertEquals("1 scheduled", RailLive.workOrders(listOf("Scheduled" to null), today))   // no date: not overdue
    }

    @Test fun countsReadNaturally() {
        assertEquals("322 machines", RailLive.machines(322))
        assertEquals("1 machine", RailLive.machines(1))
        assertEquals("3 toolings", RailLive.toolings(3, registryMissing = false))
        assertEquals("Not set up yet", RailLive.toolings(0, registryMissing = true))
        assertEquals("None registered yet", RailLive.toolings(0, registryMissing = false))
        assertEquals("2 below minimum", RailLive.parts(2, 1284))
        assertEquals("All stocked", RailLive.parts(0, 1284))
        assertEquals("No parts yet", RailLive.parts(0, 0))
    }

    @Test fun moduleLinesComeFromTheFirstCard() {
        assertEquals("Held 4 · Expiring 1", RailLive.module(listOf(ModuleRailItem.Stats("k", ModuleGlyph.CERT, "Certificates", "As of", listOf("Held" to "4", "Expiring" to "1", "Expired" to "0")))))
        assertEquals("Early shift · RUNNING", RailLive.module(listOf(ModuleRailItem.Entry("k", ModuleGlyph.SHIFT, "Early shift", badge = "RUNNING"))))
        assertEquals("Loading…", RailLive.module(listOf(ModuleRailItem.Notice("k", ModuleGlyph.INFO, "Shifts", "Loading…"))))
        assertNull(RailLive.module(null))
        assertNull(RailLive.module(emptyList()))
    }
}
