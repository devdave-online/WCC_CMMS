package com.example.wcc_companion_app.data.ppcl

import com.example.wcc_companion_app.data.ppcl.PpclJudge.Oos
import com.example.wcc_companion_app.data.ppcl.PpclJudge.Problem
import com.example.wcc_companion_app.data.ppcl.PpclJudge.Status
import com.example.wcc_companion_app.ui.modules.EnglishModuleText
import com.google.gson.JsonParser
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDateTime

/**
 * CA-22: running a PPCL configuration on the phone - the configuration as store.php serves it (the real X-07 answer),
 * the server's judging mirrored, what is missing before registering, and the register body (inc/ppcl_execute.php).
 */
class PpclRunTest {

    init { EnglishModuleText.install() }

    private val store = PpclStore.parse(JsonParser.parseString(
        javaClass.classLoader!!.getResource("x07/ppcl_store.json")!!.readText(Charsets.UTF_8)).asJsonObject)!!
    private val torque = store.configs.single { it.id == "x07_cfg1" }
    private fun p(type: PpclType, min: Double? = null, max: Double? = null, step: Double? = null, samples: Int = 1, required: Boolean = true,
                  options: List<String> = emptyList(), varLength: Int? = null) =
        PpclParam("p", "P", type, required, min = min, max = max, step = step, sampleCount = samples, options = options, varLength = varLength)

    // ── the configuration as the server shapes it ──

    @Test fun theStoreGivesSetsInOrderAndTheLinesTheyRunOn() {
        assertEquals(listOf("s1", "s2"), torque.sets.map { it.id })
        assertEquals(listOf("p_num", "p_yes"), torque.sets[0].params.map { it.id })
        assertEquals(3, torque.sets[1].params.single().sampleCount)
        assertTrue(store.configs.single { it.id == "x07_cfg3" }.sets.single().mustSign)
        assertEquals("X07 Line A (X07A)", store.lines.first { it.id == "x07_la" }.label)
        assertEquals(setOf("x07_cfg1", "x07_cfg2", "x07_cfg3"), store.configsOn("x07_la").map { it.id }.toSet())
        assertEquals(1, torque.revision)
    }

    @Test fun aConfigurationWithoutSetsIsOneMainSet() {
        val o = JsonParser.parseString("""{"status":"success","store":{"processes":[{"id":"c","name":"C","parameterSets":null,
            "parameters":[{"id":"b","label":"B","type":"number","order":1},{"id":"a","label":"A","type":"bogus","order":0}],
            "assignedLineIds":["l"],"lineParamOverrides":{"l":{"b":{"min":5,"max":null,"unit":"bar"}}}}],
            "productionLines":[{"id":"l","name":"L","code":"","active":true}],"buildings":[]}}""").asJsonObject
        val c = PpclStore.parse(o)!!.configs.single()
        assertEquals("main", c.sets.single().id)
        assertEquals("Main checks", c.sets.single().name)
        assertEquals(listOf("a", "b"), c.sets.single().params.map { it.id })
        assertEquals("an unknown type is text", PpclType.TEXT, c.sets.single().params[0].type)
        val b = c.effective(c.sets.single().params[1], "l")
        assertEquals(5.0, b.min!!, 0.0); assertEquals("bar", b.unit)
        assertNull("a null limit removes nothing (there was none)", b.max)
    }

    // ── judging (ppcl_exe_judge) ──

    @Test fun aNumberPassesFailsOrIsMalformed() {
        val n = p(PpclType.NUMBER, min = 0.0, max = 10.0)
        assertEquals(Status.PASS, PpclJudge.judge(n, PpclReading("10")).status)
        val r = PpclJudge.judge(n, PpclReading("12.50"))
        assertEquals(Status.FAIL, r.status); assertEquals(Oos.ABOVE, r.oos); assertEquals("12.5", r.approvalValue); assertTrue(r.needsApproval)
        assertEquals("a decimal comma is not a number", Problem.NOT_A_NUMBER, PpclJudge.judge(n, PpclReading("1,5")).problem)
        assertEquals(Problem.NOT_A_NUMBER, PpclJudge.judge(n, PpclReading("5 Nm")).problem)
        assertEquals(Problem.REQUIRED, PpclJudge.judge(n, PpclReading("  ")).problem)
        assertEquals(Status.NA, PpclJudge.judge(n.copy(required = false), PpclReading("")).status)
    }

    @Test fun theStepGridStartsAtTheMinimum() {
        val s = p(PpclType.NUMBER, min = 0.1, max = 5.0, step = 0.25)
        assertEquals(Status.PASS, PpclJudge.judge(s, PpclReading("1.35")).status)
        assertEquals("on a grid from zero, not from the minimum", Problem.OFF_STEP, PpclJudge.judge(s, PpclReading("1.25")).problem)
        assertEquals(Problem.OFF_STEP, PpclJudge.judge(s, PpclReading("1.3")).problem)
    }

    @Test fun everySampleIsJudgedNotTheirMean() {
        val d = p(PpclType.NUMBER, min = 1.0, max = 2.0, samples = 3)
        // mean 1.8 is inside, but 2.5 is above: FAIL, bound to every sample in order
        val r = PpclJudge.judge(d, PpclReading(samples = listOf("1.5", "2.5", "1.4")))
        assertEquals(Status.FAIL, r.status); assertEquals("1.5;2.5;1.4", r.approvalValue)
        assertEquals(Oos.BOTH, PpclJudge.judge(d, PpclReading(samples = listOf("0.5", "2.5", "1.4"))).oos)
        assertEquals(Problem.SAMPLES_INCOMPLETE, PpclJudge.judge(d, PpclReading(samples = listOf("1.5", "", "1.4"))).problem)
        assertEquals(Status.PASS, PpclJudge.judge(d, PpclReading(samples = listOf("1.3", "1.4", "1.6"))).status)
    }

    @Test fun theOtherTypes() {
        val yn = p(PpclType.YESNO)
        assertEquals(Status.PASS, PpclJudge.judge(yn, PpclReading("Yes")).status)
        val no = PpclJudge.judge(yn, PpclReading("No"))
        assertEquals(Status.FAIL, no.status); assertFalse("a No is never approved", no.needsApproval)
        assertEquals(Problem.REQUIRED, PpclJudge.judge(p(PpclType.CHECKBOX), PpclReading(checked = false)).problem)
        assertEquals(Problem.NOT_AN_OPTION, PpclJudge.judge(p(PpclType.SELECT, options = listOf("A", "B")), PpclReading("a")).problem)
        assertEquals(Problem.TOO_LONG, PpclJudge.judge(p(PpclType.TEXT, varLength = 3), PpclReading("abcd")).problem)
        assertEquals(Status.PASS, PpclJudge.judge(p(PpclType.DATETIME), PpclReading("2026-10-28T14:05")).status)
        assertEquals("no space, no zone", Problem.BAD_DATETIME, PpclJudge.judge(p(PpclType.DATETIME), PpclReading("2026-10-28 14:05")).problem)
        assertEquals(Problem.BAD_DATE, PpclJudge.judge(p(PpclType.DATE), PpclReading("2026-02-30")).problem)
        assertEquals(Problem.BAD_TIME, PpclJudge.judge(p(PpclType.TIME), PpclReading("24:00")).problem)
    }

    @Test fun theCanonicalValueIsThePhpOne() {
        assertEquals("12.5", PpclJudge.canon("12.50")); assertEquals("100", PpclJudge.canon("100"))
        assertEquals("10", PpclJudge.canon("1e1")); assertEquals("0", PpclJudge.canon("-0")); assertEquals("0.1", PpclJudge.canon(".1"))
    }

    // ── registering ──

    private val run = PpclRun("ca-test-1", "x07_cfg1", "x07_la", LocalDateTime.parse("2026-10-28T13:50"))
        .with("s1", "p_num", PpclReading("12", comment = "clamp pads replaced"))
        .with("s1", "p_yes", PpclReading("Yes"))
        .with("s2", "p_samp", PpclReading(samples = listOf("1.3", "1.4", "1.6")))
        .copy(batch = "X07-LOT-4", shift = "Day")

    @Test fun anOutOfLimitValueWaitsForItsApprovalAndAFailForItsReaction() {
        assertEquals(listOf(PpclRegister.Missing.Approval("s1", "p_num"), PpclRegister.Missing.Reaction), PpclRegister.missing(torque, run, emptySet()))
        val approved = setOf(Triple("s1", "p_num", "12"))
        assertEquals(listOf(PpclRegister.Missing.Reaction), PpclRegister.missing(torque, run, approved))
        assertTrue(PpclRegister.missing(torque, run.copy(reaction = "Part quarantined"), approved).isEmpty())
        assertEquals("an approval of another value does not count", listOf(PpclRegister.Missing.Approval("s1", "p_num")),
            PpclRegister.missing(torque, run.copy(reaction = "x").with("s1", "p_num", PpclReading("13")), approved))
    }

    @Test fun aMustSignSetNeedsTheFillersDrawingAndEveryRecordABatch() {
        val seal = store.configs.single { it.id == "x07_cfg3" }
        val r = PpclRun("r2", "x07_cfg3", "x07_la", LocalDateTime.parse("2026-10-28T13:50")).with("s1", "p_temp", PpclReading("200"))
        assertEquals(listOf(PpclRegister.Missing.Batch, PpclRegister.Missing.SetSignature("s1")), PpclRegister.missing(seal, r, emptySet()))
        assertTrue(PpclRegister.missing(seal, r.copy(batch = "B", setSignatures = mapOf("s1" to "data:image/png;base64,AA")), emptySet()).isEmpty())
    }

    @Test fun theRegisterBodyIsTheOneTheServerReads() {
        val b = PpclRegister.body(torque, run.copy(reaction = "Part quarantined", setSignatures = mapOf("s1" to "data:image/png;base64,AA")),
            LocalDateTime.parse("2026-10-28T14:10"))
        assertEquals("ca-test-1", b.str("id")); assertEquals("x07_cfg1", b.str("processId")); assertEquals("x07_la", b.str("lineId"))
        assertEquals(1, b.get("configRevision").asInt)
        val r = b.getAsJsonObject("readings")
        assertEquals("12", r.getAsJsonObject("s1").getAsJsonObject("p_num").str("value"))
        assertEquals("clamp pads replaced", r.getAsJsonObject("s1").getAsJsonObject("p_num").str("comment"))
        assertEquals(listOf("1.3", "1.4", "1.6"), r.getAsJsonObject("s2").getAsJsonObject("p_samp").getAsJsonArray("samples").map { it.asString })
        assertEquals(0, b.getAsJsonObject("approvals").size())
        val meta = b.getAsJsonObject("meta")
        assertEquals("X07-LOT-4", meta.str("batch")); assertEquals("Part quarantined", meta.str("reaction"))
        assertEquals("server time with its offset, no fraction", "2026-10-28T13:50:00+02:00", meta.str("startedAt"))
        assertEquals("2026-10-28T14:10:00+02:00", meta.str("completedAt"))
        assertFalse("no approver drawings (they would replace the engineer's)", b.has("approverSignatures"))
        assertFalse("a drawing of a set that is not signed off is not sent", b.has("setSignatures"))
    }

    // ── CA-65 / CA-66: the configuration's own shifts and the record's sign-off (store.php, ppcl_exe_device_rules) ──

    private fun one(extra: String) = PpclStore.parse(JsonParser.parseString("""{"status":"success","store":{"processes":[{"id":"c","name":"C",
        "parameters":[{"id":"a","label":"A","type":"text","required":false}],"assignedLineIds":["l"]$extra}],
        "productionLines":[{"id":"l","name":"L","code":"","active":true}],"buildings":[]}}""").asJsonObject)!!.configs.single()
    private val blank = PpclRun("r", "c", "l", LocalDateTime.parse("2026-12-10T22:00")).copy(batch = "B")

    @Test fun anOlderServerOrAPlainConfigurationKeepsTheStudioListAndTheShiftIsOptional() {
        for (c in listOf(one(""), one(""","shifts":{"list":["Day","Evening","Night","A","B","C"],"scheduled":false},"recordSignature":false"""))) {
            assertEquals(PpclRun.DEFAULT_SHIFTS, c.shifts)
            assertFalse(c.shiftScheduled); assertFalse(c.recordSignature)
            assertTrue("no shift is fine", PpclRegister.missing(c, blank, emptySet()).isEmpty())
            assertTrue(PpclRegister.missing(c, blank.copy(shift = "Night"), emptySet()).isEmpty())
            assertEquals("a name off the list is refused there too", listOf(PpclRegister.Missing.ShiftNotListed),
                PpclRegister.missing(c, blank.copy(shift = "night"), emptySet()))
        }
    }

    @Test fun aPerShiftConfigurationNeedsOneOfItsOwnShifts() {
        val c = one(""","shifts":{"list":["Early","Late","Weekend"],"scheduled":true}""")
        assertEquals(listOf("Early", "Late", "Weekend"), c.shifts)
        assertTrue(c.shiftScheduled)
        assertEquals(listOf(PpclRegister.Missing.Shift), PpclRegister.missing(c, blank, emptySet()))
        assertEquals("a draft started as Day before", listOf(PpclRegister.Missing.ShiftNotListed), PpclRegister.missing(c, blank.copy(shift = "Day"), emptySet()))
        assertTrue(PpclRegister.missing(c, blank.copy(shift = "Late"), emptySet()).isEmpty())
        assertEquals("Late", PpclRegister.body(c, blank.copy(shift = " Late "), LocalDateTime.parse("2026-12-10T22:30")).getAsJsonObject("meta").str("shift"))
        assertFalse("scheduled with an empty list is not a schedule", one(""","shifts":{"list":[],"scheduled":true}""").shiftScheduled)
    }

    @Test fun aRecordSignOffIsRequiredAndSentOnlyWhereTheConfigurationAsksIt() {
        val c = one(""","recordSignature":true""")
        assertTrue(c.recordSignature)
        assertEquals(listOf(PpclRegister.Missing.RecordSignature), PpclRegister.missing(c, blank, emptySet()))
        val signed = blank.copy(recordSignature = "data:image/png;base64,AA")
        assertTrue(PpclRegister.missing(c, signed, emptySet()).isEmpty())
        assertEquals("data:image/png;base64,AA", PpclRegister.body(c, signed, LocalDateTime.parse("2026-12-10T22:30")).str("signature"))
        assertFalse("not asked: not sent", PpclRegister.body(one(""), signed, LocalDateTime.parse("2026-12-10T22:30")).has("signature"))
    }

    /** CA-69: the server's 201 answer for PPCL-09039 on the Redmi, 11 Dec (the 7th X07 Shift check of a day, limit 6). */
    @Test fun aRegistrationAboveTheDailyLimitIsReadFromTheRecordInTheAnswer() {
        fun answer(over: String) = JsonParser.parseString("""{"status":"success","record":{"id":"ca-x","recordNumber":"PPCL-09039"$over},
            "recordNumber":"PPCL-09039","overallStatus":"PASS","statuses":{"p1":"PASS"},"message":"Record archived to MySQL"}""").asJsonObject
        assertEquals(PpclRegister.OverRate("PPCL-09039", 7, 6), PpclRegister.overRate(answer(""","overRate":{"flagged":true,"count":7,
            "expected":3,"allowance":2,"limit":6,"day":"2026-12-11","mode":"shift"}""")))
        assertNull("within the limit the record carries no overRate", PpclRegister.overRate(answer("")))
        assertNull(PpclRegister.overRate(answer(""","overRate":{"flagged":false,"count":3,"limit":6}""")))
        assertEquals("an allowance of 1.5 gives a limit of 4.5: shown as 4", 4,
            PpclRegister.overRate(answer(""","overRate":{"flagged":true,"count":5,"expected":3,"allowance":1.5,"limit":4.5}"""))!!.limit)
        assertNull("a refusal or an empty answer", PpclRegister.overRate(null))
    }

    @Test fun aSummerTimeIsSentWithItsOwnOffset() {
        assertEquals("2026-07-01T09:00:00+03:00", PpclRegister.iso(LocalDateTime.parse("2026-07-01T09:00")))
    }

    @Test fun aDraftSurvivesItsJson() {
        val d = run.copy(setSignatures = mapOf("s1" to "data:image/png;base64,AA"), reaction = "x")
        assertEquals(d, PpclRun.fromJson(d.toJson().toString()))
    }
}
