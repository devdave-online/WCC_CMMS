package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.data.remote.models.AchievementsDataDto
import com.example.wcc_companion_app.data.remote.models.ManualSkillDto
import com.example.wcc_companion_app.data.remote.models.PpclOosDto
import com.example.wcc_companion_app.data.remote.models.PpclOosSummaryDto
import com.example.wcc_companion_app.data.remote.models.PpclRecordsDto
import com.example.wcc_companion_app.data.remote.models.TeamMemberDto
import com.example.wcc_companion_app.ui.panels.clock
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate

/**
 * CA-19: My Shift per module, the certificate alerts, machine RACI by scan, and the PPCL rails.
 * Every fixture copies a shape the server sends today (the dev database has none of these rows,
 * so these tests are the only proof of the filled states until X-07's test data lands).
 */
class ModuleShiftTest {

    init { EnglishModuleText.install() }   // CA-17: module texts in English

    private fun json(s: String): JsonObject = JsonParser.parseString(s).asJsonObject

    // ── certificates: api/companion/profile_achievements.php manual_skills ──

    private fun cert(name: String, state: String, days: Int?, label: String = "") =
        ManualSkillDto(name = name, expiry_date = "2026-11-01", state = state, label = label, days = days)

    @Test fun certAlertsShowOnlyExpiredAndExpiringInTheServersOrder() {
        val alerts = ModuleShift.certAlerts(listOf(
            cert("Forklift", "expiring", 12, "Expires in 12 days"),
            cert("Crane", "valid", 200),
            cert("First aid", "expired", -3, "Expired 3 days ago"),
            cert("Welding", "expiring", 2),
            cert("Induction", "none", null),
            cert("Electrical", "expired", -40),
        ))
        // expired first, longest overdue first; then expiring, soonest first
        assertEquals(listOf("Electrical", "First aid", "Welding", "Forklift"), alerts.map { it.name })
        assertEquals(listOf(true, true, false, false), alerts.map { it.expired })
        assertEquals("Expired 3 days ago", alerts[1].label)
        assertEquals("Expires in 2 days", alerts[2].label)
    }

    @Test fun aCertificatesLineFollowsItsStateNotTheServersWords() {
        // the label is in the server's language: a German one must not reach an English screen
        fun line(state: String, days: Int?) = ModuleShift.certLine(cert("Crane", state, days, "Läuft bald ab")).replace("Nov.", "Nov")
        assertEquals("Expires today", line("expiring", 0))
        assertEquals("Expires in 1 day", line("expiring", 1))
        assertEquals("Expires in 19 days", line("expiring", 19))
        assertEquals("Expired 1 day ago", line("expired", -1))
        assertEquals("Expired 40 days ago", line("expired", -40))
        assertEquals("Valid until 1 Nov 2026", line("valid", 200))
        assertEquals("Does not expire", line("none", null))
        // the days left out: the plain word, never a made-up number
        assertEquals("Expiring", line("expiring", null))
        assertEquals("Expired", line("expired", null))
        // a state this app doesn't know yet keeps the server's words
        assertEquals("Läuft bald ab", line("suspended", null))
    }

    @Test fun aCertificateCardCountsOneDayInTheSingular() {
        val skills = listOf(cert("Crane", "expiring", 1), cert("Hoist", "expired", -1), cert("Hook", "valid", 200, "Gültig"))
        val cards = ModuleRailItems.pcmCerts(AchievementsDataDto(manual_skills = skills), LocalDate.parse("2026-10-31"))
            .filterIsInstance<ModuleRailItem.Entry>()
        assertTrue(cards[0].lines.toString(), "1 day left" in cards[0].lines)
        assertTrue(cards[1].lines.toString(), "1 day ago" in cards[1].lines)
        assertEquals("Valid until 1 Nov 2026", cards[2].badge?.replace("Nov.", "Nov"))
    }

    @Test fun aCertificateThatNeverExpiresIsHeldNotInTheRedOfExpired() {
        val card = ModuleRailItems.pcmCerts(AchievementsDataDto(manual_skills = listOf(cert("Induction", "none", null))), LocalDate.parse("2026-10-31"))
            .filterIsInstance<ModuleRailItem.Entry>().single()
        assertEquals("Does not expire", card.badge)
        assertEquals("HELD", card.status)
    }

    @Test fun noCertificatesNoAlerts() {
        assertTrue(ModuleShift.certAlerts(null).isEmpty())
        assertTrue(ModuleShift.certAlerts(listOf(cert("Crane", "valid", 90))).isEmpty())
    }

    // ── PPR: analytics.php?view=dashboard logs (ppr_log_row_enriched) ──

    private fun block(id: String, openedBy: String, name: String, status: String = "open") = json("""
        {"id":"$id","lineId":"L1","lineName":"Line 1","productName":"Bracket A","status":"$status",
         "openedBy":"$openedBy","openedByName":"$name","startAt":"2026-10-20 14:05:00",
         "goodQuantity":null,"totalQuantity":120,"scrapQuantity":3,"voided":false}""")

    @Test fun myWorkBlocksAreTheOnesOpenedByMyUserId() {
        val logs = listOf(block("b1", "201", "Technician 001"), block("b2", "305", "Operator 7"), block("b3", "201", "Technician 001", "closed"))
        val floor = ModuleShift.pprFloor(logs, "201")
        assertEquals(listOf("b1"), floor.mine.map { it.id })
        assertEquals(listOf("b2"), floor.others.map { it.id })          // closed b3 is not on the floor
        val mine = floor.mine.single()
        assertEquals("Line 1", mine.line)
        assertEquals(120.0, mine.good)                                   // goodQuantity null -> totalQuantity
        assertEquals(3.0, mine.scrap)
    }

    @Test fun withoutAUserIdNothingIsMine() {
        // a name match could claim a namesake's block, so no id = nothing claimed
        val floor = ModuleShift.pprFloor(listOf(block("b1", "201", "Technician 001")), null)
        assertTrue(floor.mine.isEmpty())
        assertEquals(1, floor.others.size)
    }

    // ── PPCL: records.php payloads (inc/ppcl_execute.php) ──

    private fun record(id: String, at: String, status: String, userId: String?, username: String = "technician001", key: String = "timestamp") = json("""
        {"id":"$id","recordNumber":"R-$id","$key":"$at","overallStatus":"$status","voided":false,
         "productionLineName":"Line 2","batchOrLotNumber":"LOT-9","filledBy":"Technician 001",
         ${userId?.let { "\"filledByUserId\":\"$it\",\"registeredByUserId\":\"$it\"," } ?: ""}
         "filledByUsername":"$username","hierarchy":{"processName":"Torque check","productName":"Bracket A"}}""")

    @Test fun todaysChecklistsAndMineById() {
        val today = LocalDate.parse("2026-10-20")
        val recs = listOf(
            record("1", "2026-10-20T09:00:00+03:00", "PASS", "201"),
            record("2", "2026-10-20T10:00:00+03:00", "FAIL", "305", "operator007"),
            record("3", "2026-10-19T23:59:00+03:00", "FAIL", "201"),               // yesterday
            record("4", "2026-10-20T11:00:00+03:00", "PASS", "201", key = "completedAt"),
        )
        val day = ModuleShift.ppclDay(recs, today, "201", "technician001")
        assertEquals(3, day.total)
        assertEquals(1, day.fail)
        assertEquals(listOf("1", "4"), day.mine.map { it.id })
        assertEquals("Torque check", day.mine[0].process)
        assertEquals("PASS", day.mine[0].status)
    }

    @Test fun usernameCountsOnlyWhenTheRecordHasNoId() {
        val today = LocalDate.parse("2026-10-20")
        // an id that is not mine wins over a matching username
        val notMine = record("1", "2026-10-20T09:00:00", "PASS", "305", "technician001")
        val legacy = record("2", "2026-10-20T09:30:00", "PASS", null, "technician001")
        val day = ModuleShift.ppclDay(listOf(notMine, legacy), today, "201", "Technician001")
        assertEquals(listOf("2"), day.mine.map { it.id })
    }

    // ── PPCL rails: the field names the server really sends ──

    @Test fun outOfLimitsRowsNameTheProcessAndCount() {
        // api/ppcl/analytics.php recentOos: one row per RECORD, no parameter name or value
        val o = PpclOosDto(
            status = "success",
            summary = PpclOosSummaryDto(recordsScanned = 4, pass = 3, fail = 1, voided = 0, oosFlags = 2, passRatePct = 75.0),
            recentOos = listOf(json("""{"recordId":"r9","recordNumber":"R-9","lineName":"Line 2","processName":"Torque check",
                "overallStatus":"FAIL","oosCount":2,"completedAt":"2026-10-20T10:00:00","batchOrLot":"LOT-9"}""")),
        )
        val row = ModuleRailItems.ppclQuality(o, "2026-10-20")[1] as ModuleRailItem.Entry
        assertEquals("Torque check", row.title)
        assertEquals("R-9 · Line 2", row.subtitle)
        assertEquals(listOf("2 values out of limits", "Lot LOT-9", "2026-10-20T10:00:00"), row.lines)
        assertEquals("FAIL", row.badge)
    }

    @Test fun recordRailReadsLotAndTimeFromThePayload() {
        val r = PpclRecordsDto(status = "success", records = listOf(record("1", "2026-10-20T09:00:00+03:00", "PASS", "201")), count = 1)
        val row = ModuleRailItems.ppclRecords(r, "2026-10-13")[0] as ModuleRailItem.Entry
        assertEquals(listOf("Bracket A", "Lot LOT-9", "2026-10-20 09:00", "By Technician 001"), row.lines)   // plant time, readable
    }

    // ── PCM: get_team.php?equip_id rows ──

    @Test fun raciKeepsRAndAClosestFirstAndMergesAudiences() {
        val pic = listOf(
            TeamMemberDto("Ana Pop", "B1", raci = "A", raci_rank = 2),
            TeamMemberDto("Dan Ion", "B2", raci = "R", raci_rank = 0),
            TeamMemberDto("Eva Mar", "B3"),                                 // no mark: not shown
        )
        val esc = listOf(
            TeamMemberDto("Ana Pop", "B1", raci = "A", raci_rank = 2),      // same person, second audience
            TeamMemberDto("Ion Vlad", "B4", raci = "A", raci_rank = 0),
        )
        val people = ModuleShift.raci(pic + esc)
        assertEquals(listOf("Dan Ion", "Ion Vlad", "Ana Pop"), people.map { it.name })   // rank, then R before A
        assertEquals(listOf("R", "A", "A"), people.map { it.raci })
    }

    @Test fun theScannedMachineIsTheFirstEquipmentHit() {
        // Gson gives JSON numbers as Double; a string id also occurs
        assertEquals(42 to "Press 4", ModuleShift.machineOf(listOf("part" to mapOf("part_id" to 1.0), "equipment" to mapOf("equip_id" to 42.0, "equip_name" to "Press 4"))))
        assertEquals(7 to "Machine 7", ModuleShift.machineOf(listOf("equipment" to mapOf("equip_id" to "7"))))
        assertNull(ModuleShift.machineOf(listOf("tooling" to mapOf("tooling_id" to 3.0))))
        assertNull(ModuleShift.machineOf(listOf("equipment" to mapOf("equip_name" to "No id"))))
    }

    // ── Profile: module access (api/ppr/auth.php, api/ppcl/auth.php user) ──

    @Test fun abilitiesUseTheServersWordsAndOrderAndKeepUnknownKeys() {
        // order follows inc/pcm_permissions.php, not the order the server lists the caps in
        val a = ModuleShift.abilities(listOf("ppr.reports", "ppcl.view", "ppr.view", "ppr.future.thing", "ppr.execute"), "ppr")
        assertEquals(listOf("Open Production Reporting", "Log production blocks", "Generate / view reports", "ppr.future.thing"), a)
        assertTrue(ModuleShift.abilities(null, "ppcl").isEmpty())
    }

    private fun me(vararg perms: String, all: Boolean? = null, none: Boolean? = null, projects: List<String>? = null) =
        Fetched.Ok(com.example.wcc_companion_app.data.remote.models.ModuleMeResponseDto(
            status = "success",
            user = com.example.wcc_companion_app.data.remote.models.ModuleUserDto(
                id = "201", username = "technician001", role = "technician", permissions = perms.toList(),
                projectIds = projects, allProjects = all, noProjects = none)))

    @Test fun accessCardStates() {
        val ppr = com.example.wcc_companion_app.ui.theme.WccModule.PPR
        val ppcl = com.example.wcc_companion_app.ui.theme.WccModule.PPCL
        assertNull(ModuleShift.accessView(com.example.wcc_companion_app.ui.theme.WccModule.CMMS, null))
        assertNull(ModuleShift.accessView(com.example.wcc_companion_app.ui.theme.WccModule.PCM, me("ppr.view")))
        assertEquals("Checking…", ModuleShift.accessView(ppr, null)!!.message)
        assertTrue(ModuleShift.accessView(ppr, Fetched.Failed(null, null))!!.message!!.contains("not reachable"))

        val all = ModuleShift.accessView(ppr, me("ppr.view", "ppr.execute", all = true))!!
        assertEquals("PRODUCTION ACCESS", all.title)
        assertEquals("Technician", all.role)
        assertEquals("All projects", all.scope)
        assertNull(all.message)
        assertEquals("2 projects", ModuleShift.accessView(ppr, me("ppr.view", projects = listOf("p1", "p2")))!!.scope)
        assertEquals("No project assigned yet", ModuleShift.accessView(ppr, me("ppr.view", none = true, projects = emptyList()))!!.scope)

        // PPR caps only: nothing in PPCL. The project fields are set on purpose: PPCL has no project
        // scope, so even a user that carries them must not show one (a fixture without them proved nothing)
        val q = ModuleShift.accessView(ppcl, me("ppr.view", all = true, projects = listOf("p1")))!!
        assertNull(q.scope)
        assertEquals("This account has no PPCL permissions.", q.message)
    }

    // ── Search in PPR / PPCL ──

    private fun line(id: String, name: String, cmms: String?, active: Boolean = true, code: String = "") = json("""
        {"id":"$id","code":"$code","name":"$name","active":$active,"sortOrder":1,"projectId":"pr1","projectName":"Brackets",
         "mappedProjectIds":[],"cmmsLineId":${cmms?.let { "\"$it\"" } ?: "null"},"cmmsWorkshopId":null,"workshopName":""}""")

    @Test fun aScannedMachineFindsItsPprLineThroughTheCmmsLineId() {
        val lines = ModuleShift.lineRows(listOf(line("L1", "Line 1", "12"), line("L2", "Line 2", null), line("L3", "Old line", "12", active = false)))
        assertEquals(listOf("L1", "L2"), lines.map { it.id })                       // inactive lines left out
        // scan_lookup's raw equipment row: Gson gives line_id as a Double
        val cmms = ModuleShift.cmmsLineOf(listOf("equipment" to mapOf("equip_id" to 4.0, "line_id" to 12.0)))
        assertEquals(12, cmms)
        assertEquals(listOf("L1"), ModuleShift.linesForCmmsLine(lines, cmms).map { it.id })
        assertTrue(ModuleShift.linesForCmmsLine(lines, null).isEmpty())
        assertNull(ModuleShift.cmmsLineOf(listOf("equipment" to mapOf("equip_id" to 4.0))))  // a machine on no line
    }

    @Test fun linesMatchNameCodeOrProjectFromTwoLetters() {
        val lines = ModuleShift.lineRows(listOf(line("L1", "Assembly A", null, code = "ASM-A"), line("L2", "Paint", null, code = "PNT")))
        assertEquals(listOf("L1"), ModuleShift.linesMatching(lines, "asm").map { it.id })
        assertEquals(listOf("L1", "L2"), ModuleShift.linesMatching(lines, "brack").map { it.id })   // project name
        assertTrue(ModuleShift.linesMatching(lines, "a").isEmpty())
    }

    @Test fun blocksOnALineAreTheShiftsOpenOnesThere() {
        val b1 = block("b1", "201", "Technician 001")                          // lineId L1
        val b2 = json("""{"id":"b2","lineId":"L2","lineName":"Line 2","status":"open","openedBy":"9","openedByName":"Op"}""")
        assertEquals(listOf("b1"), ModuleShift.blocksOn(listOf(b1, b2), setOf("L1")).map { it.id })
        assertTrue(ModuleShift.blocksOn(listOf(b1, b2), emptySet()).isEmpty())
    }

    @Test fun productRowsUseTheServersLabelAndRate() {
        val rows = ModuleShift.productRows(listOf(
            json("""{"id":"p1","name":"PN-100","code":"Bracket","label":"PN-100 · Bracket · Brackets","targetUph":null,"targetUphMin":75,"targetUphMax":90}"""),
            json("""{"id":"p2","name":"Cover","code":"","label":"","targetUphMin":60,"targetUphMax":null}"""),
            json("""{"id":"p3","name":"Clip","code":"C1","label":"Clip","targetUphMin":null,"targetUphMax":null}"""),
        ))
        assertEquals(listOf("PN-100 · Bracket · Brackets", "Cover", "Clip"), rows.map { it.label })
        assertEquals(listOf("75–90 UPH", "≥ 60 UPH", null), rows.map { it.uph })
    }

    @Test fun recordSearchRowsCarryTheLot() {
        val rows = ModuleShift.records(listOf(record("1", "2026-10-20T09:00:00", "FAIL", "201")))
        assertEquals("LOT-9", rows.single().lot)
        assertEquals("FAIL", rows.single().status)
    }

    @Test fun clockReadsBothServerTimeFormats() {
        assertEquals("14:05", clock("2026-10-20 14:05:00"))
        assertEquals("09:00", clock("2026-10-20T09:00:00+03:00"))
        assertNull(clock("2026-10-20"))
        assertNull(clock(null))
    }
}
